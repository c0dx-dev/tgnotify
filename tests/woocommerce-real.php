<?php
if(PHP_SAPI!=='cli'||getenv('TGNOTIFY_DB_TEST')!=='1'){exit(1);}
require getenv('TGNOTIFY_WP_ROOT').'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/admin.php';
use Automattic\WooCommerce\Utilities\OrderUtil;
global $wpdb;
$mode=$argv[1]??'';
$checks=0;
function verify(bool $ok,string $label): void{
    global $checks;
    if(!$ok){throw new RuntimeException($label);}
    ++$checks;echo "PASS: $label\n";
}
verify(defined('WC_VERSION')&&WC_VERSION===getenv('TGNOTIFY_WC_VERSION'),'real pinned WooCommerce loaded');
verify(OrderUtil::custom_orders_table_usage_is_enabled()===($mode==='hpos'),'actual storage mode selected '.$mode);
echo 'WordPress '.get_bloginfo('version').', WooCommerce '.WC_VERSION.', DB '.$wpdb->get_var('SELECT VERSION()')."\n";
require __DIR__.'/../tgnotify/tgnotify.php';
$plugin=new C0DX_TGNotify();
$store=C0DX_TGNotify_Queue_Lifecycle::prepare();
verify($store instanceof C0DX_TGNotify_Queue_Store,'queue ready for actual order operations');
$table=C0DX_TGNotify_Queue_Schema::table_name();
$wpdb->query("DELETE FROM $table");
update_option('tgnotify_bot_token','123456:FakeSecret');
update_option('tgnotify_chat_recipients',C0DX_TGNotify_Recipient_Routing::saved_book([
    ['id'=>'101','label'=>'Woo','wc'=>true,'cf7'=>false],
    ['id'=>'202','label'=>'Both','wc'=>true,'cf7'=>true],
    ['id'=>'303','label'=>'CF7','wc'=>false,'cf7'=>true],
]));
update_option('tgnotify_enable_wc_notifications',true);
delete_option('tgnotify_enable_wc_status_notifications');
update_option('tgnotify_send_async',false);
update_option('tgnotify_parse_mode','HTML');
update_option('tgnotify_order_template','{order_id}|{from_status}|{to_status}|{customer_name}|{items}|{total}|{email}');
$requests=[];$replies=[];
add_filter('pre_http_request',static function($pre,$args,$url)use(&$requests,&$replies){
    if(!str_starts_with($url,'https://api.telegram.org/')){return new WP_Error('offline','Fixture offline');}
    $requests[]=json_decode($args['body'],true,32,JSON_THROW_ON_ERROR);
    return array_shift($replies)??['response'=>['code'=>200],'body'=>'{"ok":true,"result":{"message_id":1}}','headers'=>[]];
},PHP_INT_MAX,3);
add_filter('pre_wp_mail',static fn()=>true);
function order_meta(int $id,string $key){$o=new WC_Order($id);$o->read_meta_data(true);return $o->get_meta($key,true);}
function job_count(string $kind=''): int{
    global $wpdb,$table;
    return (int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE source='wc'".($kind!==''?$wpdb->prepare(" AND kind=%s",$kind):''));
}
function new_row(int $id): array{
    global $wpdb,$table;
    $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE event_key=%s",hash('sha256','tgnotify:wc:new:'.$id)),ARRAY_A);
    if(!is_array($row)){throw new RuntimeException('Missing new order row');}
    return $row;
}
function add_line(WC_Order $o,WC_Product $product,int $qty=2): void{
    $item=new WC_Order_Item_Product();
    $item->set_product($product);$item->set_quantity($qty);
    $item->set_subtotal(12.5*$qty);$item->set_total(12.5*$qty);
    $o->add_item($item);
}
function make_order(WC_Product $product,string $status='pending',string $via='admin'): WC_Order{
    $o=new WC_Order();
    $o->set_status($status);$o->set_created_via($via);
    $o->set_billing_first_name('Sample');$o->set_billing_last_name('Customer');
    $o->set_billing_email('customer@example.test');$o->set_currency('USD');
    add_line($o,$product);$o->set_total(25);
    $o->save();
    return $o;
}
$product=new WC_Product_Simple();
$product->set_name('Sample Product');$product->set_regular_price('12.50');$product->set_price('12.50');$product->set_virtual(true);$product->set_status('publish');$product->save();
$observations=[];
add_action('woocommerce_new_order',static function($id,$order)use(&$observations){
    // Fresh WC object, not the in-memory item list, at the exact early hook.
    $fresh=new WC_Order($id);
    $observations[$id]=['early_items'=>count($fresh->get_items()),'early_total'=>(string)$fresh->get_total()];
},20,2);
add_action('woocommerce_after_order_object_save',static function($order)use(&$observations){
    if(isset($observations[$order->get_id()])){
        $fresh=new WC_Order($order->get_id());
        $observations[$order->get_id()]['after_items']=count($fresh->get_items());
    }
},20);
$o=make_order($product);
$id=$o->get_id();
verify($observations[$id]['early_items']===0&&$observations[$id]['after_items']===1,'A21 reproduced: early datastore hook lacks persisted items; after-save complete');
verify(count($requests)===2&&array_column($requests,'chat_id')===['101','202'],'new manual CRUD order delivers only WC recipients');
verify(str_contains($requests[0]['text'],'2 × Sample Product')&&str_contains($requests[0]['text'],'25.00')&&str_contains($requests[0]['text'],'customer@example.test'),'new notification has saved items, total and billing');
verify(order_meta($id,'_tgnotify_new_event')&&order_meta($id,'_tgnotify_sent'),'accepted and delivered metadata persisted separately through WC CRUD');
verify(job_count('new')===1&&job_count('status')===0,'new event exactly one');
$o->save();$o->update_status('processing');$o->update_status('on-hold');
verify(count($requests)===2&&job_count('status')===0,'status notifications off by default; plain save silent');
update_option('tgnotify_enable_wc_status_notifications',true);
$o->update_status('processing');$o->update_status('on-hold');$o->update_status('processing');
verify(job_count('status')===3&&count($requests)===8,'each persisted transition including repeated target has separate event');
verify(str_contains($requests[2]['text'],'|on-hold|processing|')&&str_contains($requests[6]['text'],'|on-hold|processing|'),'same status pair in different saves is not permanently deduplicated');
$before=count($requests);
do_action('woocommerce_order_status_changed',$id,'on-hold','processing',$o);
do_action('woocommerce_new_order',$id,$o);
do_action('woocommerce_after_order_object_save',$o,$o->get_data_store());
$o->save();
verify(count($requests)===$before,'replayed isolated hooks and unchanged save cannot create duplicate');
verify(!order_meta($id,'_tgnotify_sent_statuses')&&!order_meta($id,'_tgnotify_skip_once_status'),'no legacy status suppression metadata written');
$before=job_count();
$direct=make_order($product,'processing');
verify(job_count()===$before+1,'creation directly in processing is one new event');
$draft=make_order($product,'checkout-draft','store-api');
verify(job_count()===$before+1,'checkout draft creation silent');
$draft->set_billing_first_name('Updated');$draft->save();
verify(job_count()===$before+1,'draft edits silent');
$draft->update_status('pending');
verify(job_count()===$before+2&&order_meta($draft->get_id(),'_tgnotify_new_event'),'draft exit yields exactly one new event');
$draft->update_status('processing');
verify(job_count()===$before+3,'separate post-placement status still notified');
$before=job_count();
$refund=new WC_Order_Refund();
$refund->set_parent_id($id);$refund->set_amount(1);$refund->save();
verify(job_count()===$before,'refund object is not new order');
update_option('tgnotify_enable_wc_notifications',false);
$disabled=make_order($product);
$disabled->update_status('processing');
verify(job_count()===$before,'disabled WC integration silent');
update_option('tgnotify_enable_wc_notifications',true);
$disabled->save();
verify(job_count()===$before,'enabling integration does not backfill old order');
$disabled->update_status('on-hold');
verify(job_count()===$before+1,'existing order status works without new-order marker');
// Legacy marker respected; legacy skip flags must not suppress a real status.
$disabled->update_meta_data('_tgnotify_sent',1);
$disabled->update_meta_data('_tgnotify_skip_once_status','processing');
$disabled->update_meta_data('_tgnotify_skip_processing_once',1);
$disabled->update_meta_data('_tgnotify_sent_statuses',['status:processing']);
$disabled->save_meta_data();
$disabled->update_status('processing');
verify(job_count()===$before+2,'legacy status flags do not suppress a real transition');

$before=job_count();
update_option('tgnotify_send_async',true);
$requests=[];
$async=make_order($product);$aid=$async->get_id();
verify(!$requests&&order_meta($aid,'_tgnotify_new_event')&&!order_meta($aid,'_tgnotify_sent'),'async accepted before HTTP, not delivered');
$row=new_row($aid);
verify($row['state']==='pending'&&json_decode($row['payload'],true)['context']['order_id']===$aid,'actual WC async row persisted');
$async->save();
verify(job_count()===$before+1,'repeated save before delivery not duplicated');
$replies=[['response'=>['code'=>200],'body'=>'{"ok":true,"result":{"message_id":1}}','headers'=>[]],
    ['response'=>['code'=>500],'body'=>'{"ok":false}','headers'=>[]]];
$plugin->process_message_queue();
verify(array_column($requests,'chat_id')===['101','202']&&!order_meta($aid,'_tgnotify_sent'),'partial delivery leaves delivered marker absent');
$row=new_row($aid);$p=json_decode($row['payload'],true);
verify(array_column($p['recipients'],'state')===['delivered','retry'],'recipient state preserved for real WC order');
$p['recipients'][1]['next_attempt_at']=1;
$wpdb->update($table,['payload'=>json_encode($p),'next_attempt_at'=>1],['id'=>$row['id']]);
$plugin->process_message_queue();
verify(array_column($requests,'chat_id')===['101','202','202']&&order_meta($aid,'_tgnotify_sent'),'async retry only outstanding recipient then delivered marker');
verify(new_row($aid)['payload']===null,'completed new order payload scrubbed');
$async->update_status('processing');
update_option('tgnotify_enable_wc_status_notifications',false);
$async->update_status('on-hold');
verify(job_count()===$before+2,'status option off prevents future admissions only');
$plugin->process_message_queue();
verify(count($requests)===5,'previously accepted status still delivered');
// After retention removes the queue tombstone, the accepted marker remains on order.
$wpdb->delete($table,['event_key'=>hash('sha256','tgnotify:wc:new:'.$aid)]);
$before=job_count();
$async->set_status('checkout-draft');$async->save();$async->update_status('pending');
verify(job_count()===$before,'persistent accepted marker prevents draft re-entry duplicate after tombstone removal');
update_option('tgnotify_send_async',false);
$requests=[];
$replies=[['response'=>['code'=>403],'body'=>'{"ok":false,"description":"synthetic"}','headers'=>[]]];
$failed=make_order($product);
verify(order_meta($failed->get_id(),'_tgnotify_new_event')&&!order_meta($failed->get_id(),'_tgnotify_sent'),'sync partial refusal keeps accepted marker, not delivered');
verify(new_row($failed->get_id())['state']==='terminal','sync failure terminal, order still saved');

// Classic checkout real create_order method (not a manually emitted hook).
wp_set_current_user((int)get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0]);
if(!WC()->session){WC()->initialize_session();}
if(!WC()->cart){WC()->initialize_cart();}
WC()->cart->empty_cart();WC()->session->set('order_awaiting_payment',null);
$cart_key=WC()->cart->add_to_cart($product->get_id(),2);WC()->cart->calculate_totals();
verify(is_string($cart_key)&&WC()->cart->get_cart_contents_count()===2,'classic cart contains two units before checkout');
$data=['billing_first_name'=>'Classic','billing_last_name'=>'Customer','billing_email'=>'classic@example.test',
    'billing_country'=>'US','billing_state'=>'CA','billing_address_1'=>'Example street','billing_city'=>'Example',
    'billing_postcode'=>'90001','payment_method'=>'','order_comments'=>''];
$requests=[];
$classic_id=WC_Checkout::instance()->create_order($data);
verify(!is_wp_error($classic_id)&&$classic_id>0,'real classic checkout creates order');
$classic=new WC_Order($classic_id);
verify(count($classic->get_items())===1&&count($requests)===2,'classic checkout emits one notification (items='.
    count($classic->get_items()).', requests='.count($requests).', status='.$classic->get_status().')');
verify(str_contains($requests[0]['text'],'2 × Sample Product')&&str_contains($requests[0]['text'],'25.00')&&str_contains($requests[0]['text'],'classic@example.test'),'classic checkout snapshot complete');
WC()->cart->empty_cart();WC()->session->set('order_awaiting_payment',null);

// Actual WC REST v3 route: controller creates before calculating totals and status.
$requests=[];
$r=new WP_REST_Request('POST','/wc/v3/orders');
$r->set_body_params(['status'=>'on-hold','billing'=>['first_name'=>'REST','last_name'=>'Customer','email'=>'rest@example.test'],
    'line_items'=>[['product_id'=>$product->get_id(),'quantity'=>2]]]);
$response=rest_do_request($r);
if($response->get_status()!==201){throw new RuntimeException('REST create status '.$response->get_status().' '.json_encode($response->get_data()));}
$rid=(int)$response->get_data()['id'];
verify(count($requests)===2&&job_count('new')>0,'real REST create coalesces intermediate saves into one notification');
verify(str_contains($requests[0]['text'],'|on-hold|')&&str_contains($requests[0]['text'],'25.00')&&str_contains($requests[0]['text'],'2 × Sample Product'),'REST notification has final status and total');
verify(order_meta($rid,'_tgnotify_new_event'),'REST accepted marker persisted');

// Store API changed in WC 10.8: GET now returns an unmaterialized draft
// (order_id=0) until POST. Earlier versions persist a draft on GET.
// In both cases only actual placement may create a notification.
$gateway=WC()->payment_gateways()->payment_gateways()['bacs'];
$gateway->update_option('enabled','yes');
$gateway->enabled='yes';
WC()->cart->empty_cart();WC()->session->set('order_awaiting_payment',null);
WC()->session->set('store_api_draft_order',null);
$key=WC()->cart->add_to_cart($product->get_id(),2);
WC()->cart->calculate_totals();
verify(is_string($key)&&WC()->cart->get_cart_contents_count()===2,'Blocks cart prepared');
$requests=[];
$before_blocks=job_count();
$get=new WP_REST_Request('GET','/wc/store/v1/checkout');
$get->set_header('Nonce',wp_create_nonce('wc_store_api'));
$draft_response=rest_do_request($get);
if($draft_response->get_status()!==200){throw new RuntimeException('Store API draft status '.$draft_response->get_status().' '.json_encode($draft_response->get_data()));}
$draft_data=$draft_response->get_data();
$bid=(int)$draft_data['order_id'];
verify($draft_data['status']==='checkout-draft'&&!$requests&&job_count()===$before_blocks,'actual Store API GET draft is silent');
if(version_compare(WC_VERSION,'10.8.0','<')){
    verify($bid>0&&(new WC_Order($bid))->get_status()==='checkout-draft','pre-10.8 Store API persists a draft on GET');
}else{
    verify($bid===0,'10.8+ Store API defers draft materialization to POST');
}
$billing=['first_name'=>'Blocks','last_name'=>'Customer','email'=>'blocks@example.test','phone'=>'5550100',
    'country'=>'US','state'=>'CA','address_1'=>'Example street','address_2'=>'','city'=>'Example','postcode'=>'90001','company'=>''];
$shipping=$billing;unset($shipping['email']);
$post=new WP_REST_Request('POST','/wc/store/v1/checkout');
$post->set_header('Nonce',wp_create_nonce('wc_store_api'));
$post->set_body_params(['billing_address'=>$billing,'shipping_address'=>$shipping,'payment_method'=>'bacs','payment_data'=>[],
    'customer_note'=>'','create_account'=>false]);
$response=rest_do_request($post);
if($response->get_status()!==200){throw new RuntimeException('Store API checkout status '.$response->get_status().' '.json_encode($response->get_data()));}
$placed_id=(int)$response->get_data()['order_id'];
verify($placed_id>0&&($bid===0||$placed_id===$bid),'actual Store API POST materializes or reuses the expected order');
$order=new WC_Order($placed_id);
verify(in_array($order->get_status(),['pending','on-hold','processing','completed'],true),'actual Store API POST places a valid non-draft order');
verify(count($requests)===2&&job_count()===$before_blocks+1&&order_meta($placed_id,'_tgnotify_new_event'),'Blocks placement emits exactly one new event with status option off');
verify(str_contains($requests[0]['text'],'2 × Sample Product')&&str_contains($requests[0]['text'],'25.00')&&str_contains($requests[0]['text'],'blocks@example.test'),'Blocks checkout has complete items, total and billing');

// Stale instances and nested saves are real CRUD operations. Run after the
// checkout fixtures so their state and counts remain independently testable.
update_option('tgnotify_enable_wc_status_notifications',true);
update_option('tgnotify_send_async',false);
$requests=[];
$race=make_order($product);
$race_id=$race->get_id();
$first=new WC_Order($race_id);
$stale=new WC_Order($race_id);
$before=job_count('status');
$first->update_status('processing');
$stale->update_status('processing');
verify(job_count('status')===$before+1,'second stale object saving the already persisted status is silent');
verify(count($requests)===4,'stale same-target save does not send duplicate HTTP');
$nested=new WC_Order($race_id);
$nested->set_status('on-hold');
$before=job_count('status');
$inside=false;
$nested_save=static function($order)use($nested,&$inside){
    if($order===$nested&&!$inside){
        $inside=true;
        $order->save();
    }
};
add_action('woocommerce_before_order_object_save',$nested_save,1000,1);
try{$nested->save();}finally{remove_action('woocommerce_before_order_object_save',$nested_save,1000);}
verify($inside&&(new WC_Order($race_id))->get_status()==='on-hold','nested same-object save really persisted status');
verify(job_count('status')===$before+1&&count($requests)===6,'nested same-transition saves produce one event');
$nested->update_status('processing');
verify(job_count('status')===$before+2&&count($requests)===8,'subsequent real transition still emits notification');

// Model a lost accepted-marker write without altering the durable row or HTTP.
// Normal async completion must repair the marker through WC CRUD.
update_option('tgnotify_send_async',true);
$requests=[];
$repair=make_order($product);
$repair_id=$repair->get_id();
$meta=new WC_Order($repair_id);
$meta->delete_meta_data('_tgnotify_new_event');
$meta->save_meta_data();
verify(!order_meta($repair_id,'_tgnotify_new_event')&&new_row($repair_id)['state']==='pending','fixture missing accepted marker with durable job intact');
$plugin->process_message_queue();
verify(count($requests)===2&&order_meta($repair_id,'_tgnotify_new_event')&&order_meta($repair_id,'_tgnotify_sent'),'normal async completion repairs missing accepted marker');
verify(new_row($repair_id)['payload']===null,'marker recovery preserves terminal scrub');

// Admission rejected before durable acceptance must not mark the order.
$book=get_option('tgnotify_chat_recipients');
update_option('tgnotify_chat_recipients',C0DX_TGNotify_Recipient_Routing::saved_book([]));
$before=job_count();
$rejected=make_order($product);
verify($rejected->get_id()>0&&(new WC_Order($rejected->get_id()))->get_status()==='pending','rejected notification does not prevent actual order save');
verify(job_count()===$before&&!order_meta($rejected->get_id(),'_tgnotify_new_event')&&!order_meta($rejected->get_id(),'_tgnotify_sent'),'no admission marker on rejected notification');
update_option('tgnotify_chat_recipients',$book);

// Format regression on real WooCommerce, both data stores.
update_option('tgnotify_send_async',false);
update_option('tgnotify_enable_wc_status_notifications',false);
update_option('tgnotify_order_template','');
update_option('tgnotify_parse_mode','MarkdownV2');
$requests=[];
$formatted=make_order($product);
verify(count($requests)===2&&$requests[0]['parse_mode']==='MarkdownV2'
    &&str_starts_with($requests[0]['text'],'*Новый заказ \\#'.$formatted->get_id().'*')
    &&str_contains($requests[0]['text'],'2 × Sample Product')
    &&str_contains($requests[0]['text'],'25\\.00')
    &&str_contains($requests[0]['text'],'customer@example\\.test'),'real WC default MarkdownV2 renders escaped order, price and email');
update_option('tgnotify_order_template','<b>{order_id}</b><br /><a href="{order_link}">Order</a> {total}');
update_option('tgnotify_parse_mode','HTML');
$requests=[];
$linked=make_order($product);
verify(count($requests)===2&&str_starts_with($requests[0]['text'],"<b>".$linked->get_id()."</b>\n<a href=\"")
    &&str_contains($requests[0]['text'],'">Order</a>')&&str_contains($requests[0]['text'],'25.00'),'real WC HTML formatted total and edit link with newline');
$before=job_count();
$requests=[];
update_option('tgnotify_order_template',str_repeat('x',4097));
$large=make_order($product);
verify($large->get_id()>0&&job_count()===$before&&!$requests&&!order_meta($large->get_id(),'_tgnotify_new_event'),'oversized WC notification rejected without breaking order creation or marking acceptance');
echo "WooCommerce checks passed ($mode): $checks\n";
wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
