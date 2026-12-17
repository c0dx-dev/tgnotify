<?php
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
// These are producer fixtures, not a real WooCommerce/CF7 lifecycle test.
if ( ! in_array( '--without-wc', $argv, true ) ) {
    class WC_Order {
        public array $meta = [];
        public string $status = 'pending';
        public int $meta_saves = 0;
        public function get_id() { return 42; }
        public function get_status() { return $this->status; }
        public function get_items() { return [ new Test_Item() ]; }
        public function get_formatted_order_total() { return '<span>25.00 USD</span>'; }
        public function get_formatted_billing_full_name() { return 'Sample & Co'; }
        public function get_billing_first_name() { return 'Sample'; }
        public function get_billing_last_name() { return 'Customer'; }
        public function get_billing_phone() { return '5550100'; }
        public function get_billing_email() { return 'customer@example.test'; }
        public function get_total() { return '25.00'; }
        public function get_currency() { return 'USD'; }
        public function get_edit_order_url() { return 'https://example.test/wp-admin/order/42'; }
        public function get_meta( $key, $single ) { return $this->meta[$key] ?? ''; }
        public function update_meta_data( $key, $value ) { $this->meta[$key] = $value; }
        public function delete_meta_data( $key ) { unset( $this->meta[$key] ); }
        public function save_meta_data() { ++$this->meta_saves; }
    }
    class Test_Item {
        public function get_quantity() { return 2; }
        public function get_name() { return 'Sample product'; }
    }
    function wc_get_order( $id ) { return $id === 42 ? $GLOBALS['order'] : null; }
    function wc_price( $total, $args ) { return number_format( $total, 2 ) . ' ' . $args['currency']; }
}
if ( ! in_array( '--without-cf7', $argv, true ) ) {
    class WPCF7_Submission {
        public static ?self $instance = null;
        public array $data = [];
        public static function get_instance() { return self::$instance; }
        public function get_posted_data() { return $this->data; }
    }
}
class Test_Form {
    public function id() { return 7; }
    public function title() { return 'Sample form'; }
}

require __DIR__ . '/../tgnotify/tgnotify.php';
$plugin = new C0DX_TGNotify();
$checks = 0;
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
    echo "PASS: $label\n";
}
function call_private( string $name, ...$args ) {
    global $plugin;
    $method = new ReflectionMethod( $plugin, $name );
    if ( PHP_VERSION_ID < 80100 ) { $method->setAccessible( true ); }
    return $method->invoke( $plugin, ...$args );
}
global $wpdb;
$table = C0DX_TGNotify_Queue_Schema::table_name();
$wpdb->query("DELETE FROM $table");
delete_transient('tgnotify_queue'); delete_transient('tgnotify_queue_lock');
delete_transient('tgnotify_schedule_repair_v1');
wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
update_option('tgnotify_bot_token','123456:FakeSecret');
update_option('tgnotify_chat_recipients',[
    ['id'=>'101','label'=>'Woo','wc'=>true,'cf7'=>false],
    ['id'=>'202','label'=>'CF7','wc'=>false,'cf7'=>true],
    ['id'=>'303','label'=>'Both','wc'=>true,'cf7'=>true],
]);
update_option('tgnotify_chat_ids','999');
update_option('tgnotify_event_sources_v1',['wc_new'=>true,'wc_status'=>false,'cf7'=>true]);
update_option('tgnotify_cf7_enabled_forms','');
update_option('tgnotify_send_async',false);
update_option('tgnotify_parse_mode','HTML');
$requests=[];$responses=[];
add_filter('pre_http_request',static function($pre,$args,$url){
    global $requests,$responses;
    if(!str_starts_with($url,'https://api.telegram.org/')){return new WP_Error('offline','Offline');}
    $requests[]=['body'=>json_decode($args['body'],true),'url'=>$url,'args'=>$args];
    return array_shift($responses) ?? ['response'=>['code'=>200],'body'=>'{"ok":true,"result":{"message_id":1}}','headers'=>[]];
},PHP_INT_MAX,3);
function chats(): array {global $requests;return array_column(array_column($requests,'body'),'chat_id');}
function counts(): array {return call_private('get_queue_status_overview');}
function submission(): void {
    WPCF7_Submission::$instance=new WPCF7_Submission();
    WPCF7_Submission::$instance->data=['name'=>'Sample & Co','choice'=>['A','B'],'_internal'=>'hidden'];
}
function stored_job(string $source,string $kind): array {
    global $wpdb,$table;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE source=%s AND kind=%s ORDER BY id DESC LIMIT 1",$source,$kind),ARRAY_A);
}
$plugin->maybe_repair_queue_schedule();
verify(C0DX_TGNotify_Queue_Cron::is_scheduled(),'actual plugin repairs missing recurrence');
$requests=[];
$result=call_private('send_message_to_configured_chats','Sample');
verify(is_array($result)&&$result['sent']===3&&chats()===['101','202','303'],'generic test uses assigned union');
verify($requests[0]['body']['text']==='Sample'&&$requests[0]['args']['blocking']===true&&$requests[0]['args']['timeout']===15,'strict production transport');
verify(stored_job('test','test')['payload']===null,'sync result scrubbed');
$requests=[];
$before=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table");
foreach ([false,true] as $async) {
    update_option('tgnotify_send_async',$async);
    $r=call_private('send_message_to_configured_chats','<b>'.str_repeat('я',4097).'</b>');
    verify(is_wp_error($r)&&$r->get_error_code()==='tgnotify_message_too_long'&&!$requests
        &&(int)$wpdb->get_var("SELECT COUNT(*) FROM $table")===$before,'oversized formatted message refused before admission in both modes');
}
verify(get_option('tgnotify_delivery_error_v1')['reason']==='message_too_long','oversize diagnostic category');
update_option('tgnotify_send_async',false);
$r=call_private('send_message_to_configured_chats','<b>A</b><br />&copy; &nbsp;');
verify(is_array($r)&&$requests[0]['body']['text']==="<b>A</b>\n© \u{00A0}",'actual WordPress HTML entities and line break normalization');
$requests=[];
$format_filter=static fn($text)=>$text.'<br>&copy;';
add_filter('tgnotify_final_message',$format_filter);
$r=call_private('send_message_to_configured_chats','Filter');
remove_filter('tgnotify_final_message',$format_filter);
verify(is_array($r)&&$requests[0]['body']['text']==="Filter\n©",'final filter output still normalized');
$requests=[];
$length_filter=static fn($text)=>str_repeat('x',4097);
add_filter('tgnotify_final_message',$length_filter);
$r=call_private('send_message_to_configured_chats','Filter');
remove_filter('tgnotify_final_message',$length_filter);
verify(is_wp_error($r)&&$r->get_error_code()==='tgnotify_message_too_long'&&!$requests,'final filter cannot bypass size guard');
$requests=[];
update_option('tgnotify_parse_mode','MarkdownV2');
update_option('tgnotify_send_async',true);
$r=call_private('send_message_to_configured_chats','[label](https://example.test/)');
verify(is_array($r)&&$r['queued'],'complex Markdown left to Telegram parser');
$responses=array_fill(0,3,['response'=>['code'=>400],'body'=>'{"ok":false,"error_code":400,"description":"Bad Request: message is too long"}','headers'=>[]]);
do_action(C0DX_TGNotify_Queue_Cron::HOOK);
verify(count($requests)===3&&counts()['count']===0&&in_array('message_too_long',counts()['last_failure_reasons'],true),'API length refusal terminal for all recipients, reason retained');
do_action(C0DX_TGNotify_Queue_Cron::HOOK);
verify(count($requests)===3,'no retry after confirmed size refusal');
update_option('tgnotify_parse_mode','HTML');
update_option('tgnotify_send_async',false);
$requests=[];
$legacy=[['text'=>'Old pending message']];
set_transient('tgnotify_queue',$legacy,3600);
$r=call_private('send_message_to_configured_chats','Refused');
verify(is_wp_error($r)&&$r->get_error_code()==='tgnotify_legacy_queue_pending'&&!$requests,'legacy queue blocks actual producer');
verify(get_transient('tgnotify_queue')===$legacy,'legacy queue preserved');
delete_transient('tgnotify_queue');
$requests=[];
update_option('tgnotify_cf7_template','{form_title}|{field_name}|{field_choice}|{all_fields}');
submission();
$plugin->on_cf7_mail_sent(new Test_Form());
verify(chats()===['202','303'],'actual CF7 handler routes only CF7 recipients');
verify($requests[0]['body']['text']==="Sample form|Sample &amp; Co|A, B|name: Sample &amp; Co\r\nchoice: A, B",'CF7 placeholder compatibility');
$plugin->on_cf7_mail_sent(new Test_Form());
verify(count($requests)===2,'same CF7 submission callback deduplicated');
submission();$plugin->on_cf7_mail_sent(new Test_Form());
verify(count($requests)===4,'distinct identical CF7 submission remains distinct');
update_option('tgnotify_cf7_enabled_forms','8');
submission();$plugin->on_cf7_mail_sent(new Test_Form());
verify(count($requests)===4,'unselected form ignored');
update_option('tgnotify_cf7_enabled_forms','7');
update_option('tgnotify_event_sources_v1',['wc_new'=>true,'wc_status'=>false,'cf7'=>false]);
submission();$plugin->on_cf7_mail_sent(new Test_Form());
verify(count($requests)===4,'CF7 disabled');
update_option('tgnotify_event_sources_v1',['wc_new'=>true,'wc_status'=>false,'cf7'=>true]);
$requests=[];
// Regression: submitted data must not expand into a different field.
update_option('tgnotify_cf7_template','{field_first}|{field_first}|{field_blank}');
submission();
WPCF7_Submission::$instance->data=['first'=>'{field_second}','second'=>'PRIVATE','blank'=>''];
$plugin->on_cf7_mail_sent(new Test_Form());
verify(count($requests)===2&&$requests[0]['body']['text']==='{field_second}|{field_second}|','actual CF7 handler does not disclose unselected field');
$requests=[];
$before=(int)$wpdb->get_var("SELECT COUNT(*) FROM $table");
$invalid=static fn()=>['not a message'];
add_filter('tgnotify_cf7_message',$invalid);
submission();$plugin->on_cf7_mail_sent(new Test_Form());
remove_filter('tgnotify_cf7_message',$invalid);
verify(!$requests&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $table")===$before,'invalid CF7 filter fails closed without fatal or admission');
add_filter('tgnotify_final_message',$invalid);
$r=call_private('send_message_to_configured_chats','Filter');
remove_filter('tgnotify_final_message',$invalid);
verify(is_wp_error($r)&&$r->get_error_code()==='tgnotify_message_filter'&&!$requests&&(int)$wpdb->get_var("SELECT COUNT(*) FROM $table")===$before,'invalid final filter fails closed before queue');
verify(get_option('tgnotify_delivery_error_v1')['reason']==='filter','filter diagnostic category preserved');
update_option('tgnotify_cf7_template','');
update_option('tgnotify_parse_mode','MarkdownV2');
submission();
WPCF7_Submission::$instance->data=['name'=>"A_B! & C\nsecond"];
$plugin->on_cf7_mail_sent(new Test_Form());
verify(chats()===['202','303']&&$requests[0]['body']['parse_mode']==='MarkdownV2'
    &&str_contains($requests[0]['body']['text'],'*New CF7 submission*')
    &&str_contains($requests[0]['body']['text'],"A\\_B\\! & C\nsecond"),'CF7 default MarkdownV2 and multiline escaped fields');
$requests=[];
update_option('tgnotify_parse_mode','HTML');
submission();$plugin->on_cf7_mail_sent(new Test_Form());
verify(chats()===['202','303']&&str_contains($requests[0]['body']['text'],'<b>New CF7 submission</b>'),'CF7 default follows selected HTML format');
$requests=[];
update_option('tgnotify_cf7_template','{form_title}|{field_name}|{field_choice}|{all_fields}');
// Exercise WC routing through the facade with a status fixture; lifecycle is
// separately tested with installed WooCommerce rather than emulated CRUD.
$result=call_private('send_message_to_configured_chats','WC route',[
    'order_id'=>42,'from_status'=>'pending','to_status'=>'on-hold'
],'wc','status',hash('sha256','runtime-wc-status'));
verify(chats()===['101','303'],'WC source routes only WC recipients');
verify(is_array($result)&&$result['sent']===2,'WC status fixture confirmed sync');
verify(stored_job('wc','status')['payload']===null,'WC terminal fixture scrubbed');
$requests=[];
update_option('tgnotify_send_async',true);
submission();$plugin->on_cf7_mail_sent(new Test_Form());
verify(!$requests&&counts()['count']===1,'actual async producer accepts without HTTP');
$row=stored_job('cf7','submission');
verify($row['state']==='pending'&&$row['mode']==='async','actual async row persisted');
$responses=[['response'=>['code'=>200],'body'=>'{"ok":true,"result":{"message_id":1}}','headers'=>[]],
    ['response'=>['code'=>500],'body'=>'{"ok":false}','headers'=>[]]];
do_action(C0DX_TGNotify_Queue_Cron::HOOK);
verify(chats()===['202','303']&&counts()['count']===1,'actual hook sends partial and retains retry');
do_action(C0DX_TGNotify_Queue_Cron::HOOK);
verify(count($requests)===2,'actual hook respects retry deadline');
$wpdb->update($table,['next_attempt_at'=>1],['id'=>$row['id']]);
$payload=json_decode(stored_job('cf7','submission')['payload'],true);
$payload['recipients'][1]['next_attempt_at']=1;
$wpdb->update($table,['payload'=>json_encode($payload)],['id'=>$row['id']]);
do_action(C0DX_TGNotify_Queue_Cron::HOOK);
verify(chats()===['202','303','303']&&counts()['count']===0,'actual hook retries only failed recipient');
verify(stored_job('cf7','submission')['payload']===null,'completed async job scrubbed');
verify(false===get_transient('tgnotify_queue'),'no legacy queue writes');
$requests=[];
$context=['order_id'=>42,'from_status'=>'pending','to_status'=>'on-hold'];
$key=hash('sha256','runtime-wc-async-status');
$result=call_private('send_message_to_configured_chats','WC async route',$context,'wc','status',$key);
verify(!$requests&&!empty($result['queued'])&&counts()['count']===1,'WC async routing accepts without HTTP');
$result=call_private('send_message_to_configured_chats','WC async route',$context,'wc','status',$key);
verify(!empty($result['duplicate'])&&counts()['count']===1,'same status occurrence key not duplicated');
do_action(C0DX_TGNotify_Queue_Cron::HOOK);
verify(chats()===['101','303']&&counts()['count']===0,'WC async fixture delivered once');
$requests=[];
update_option('tgnotify_send_async',false);
$responses=[['response'=>['code'=>200],'body'=>'{"ok":true,"result":{"message_id":1}}','headers'=>[]],
    ['response'=>['code'=>403],'body'=>'{"ok":false,"description":"private test secret"}','headers'=>[]]];
$r=call_private('send_message_to_configured_chats','Partial',[],'cf7','test');
verify(is_wp_error($r)&&$r->get_error_data()['sent']===1,'sync partial delivery explicit');
verify(!str_contains($r->get_error_message(),'private test secret')&&!str_contains(json_encode(counts()),'private test secret'),'no raw response in diagnostics');
verify(in_array('forbidden',counts()['last_failure_reasons'],true),'safe terminal failure code exposed');
$wpdb->query('START TRANSACTION');
$before=count($requests);
$r=call_private('send_message_to_configured_chats','Transaction');
verify(is_wp_error($r)&&count($requests)===$before,'actual sync producer refuses foreign transaction');
$wpdb->query('ROLLBACK');
$requests=[];
update_option('tgnotify_send_async',true);
$r=call_private('send_message_to_configured_chats','Old bot',[],'cf7','test');
verify(!is_wp_error($r)&&$r['queued'],'test admitted for old bot');
update_option('tgnotify_bot_token','654321:OtherSecret');
do_action(C0DX_TGNotify_Queue_Cron::HOOK);
verify(!$requests&&counts()['blocked_token']===1,'token pause visible through runtime diagnostics');
update_option('tgnotify_bot_token','123456:FakeSecret');
$store=C0DX_TGNotify_Queue_Lifecycle::open_runtime();
verify((new C0DX_TGNotify_Queue_Delivery($store))->clear()['marked']===1,'safe clear cancels existing pending job');
verify(counts()['count']===0,'clear releases slot');
wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
delete_transient('tgnotify_schedule_repair_v1');
add_filter('pre_schedule_event',static fn()=>false,PHP_INT_MAX);
$r=call_private('send_message_to_configured_chats','Schedule failure');
verify(is_array($r)&&$r['queued']&&$r['schedule_warning']&&counts()['count']===1,'admission retained despite scheduling failure');
remove_all_filters('pre_schedule_event');
$plugin->maybe_repair_queue_schedule();
verify(C0DX_TGNotify_Queue_Cron::is_scheduled(),'missing schedule repaired without losing accepted work');
do_action(C0DX_TGNotify_Queue_Cron::HOOK);
verify(counts()['count']===0,'repaired worker delivers pending notification');

// Authorized actual admin actions; intercept the redirect after WordPress verifies capability/nonce.
wp_set_current_user((int)get_users(['role'=>'administrator','fields'=>'ID','number'=>1])[0]);
function admin_action(string $method,string $action,string $field,array $fields=[]): void {
    global $plugin;
    $_REQUEST=[$field=>wp_create_nonce($action)]+$fields;
    $_POST=$_REQUEST;
    $redirect=static function($url){throw new RuntimeException('fixture_redirect');};
    add_filter('wp_redirect',$redirect);
    try { $plugin->$method(); }
    catch (RuntimeException $e) { if($e->getMessage()!=='fixture_redirect'){throw $e;} }
    finally { remove_filter('wp_redirect',$redirect); }
}
update_option('tgnotify_send_async',false);
$requests=[];
admin_action('handle_send_test_order','tgnotify_test_order','tgnotify_test_order_nonce');
verify(chats()===['101','303']&&stored_job('wc','test')['payload']===null,'actual admin WC test source and synthetic kind');
$requests=[];
admin_action('handle_send_test_cf7','tgnotify_test_cf7','tgnotify_test_cf7_nonce');
verify(chats()===['202','303'],'actual admin CF7 test source');
$requests=[];
admin_action('handle_test_message','tgnotify_test','tgnotify_test_nonce',['tgnotify_test_message'=>'Sample']);
verify(chats()===['101','202','303'],'actual arbitrary test uses union');
update_option('tgnotify_send_async',true);
call_private('send_message_to_configured_chats','Clear me');
admin_action('handle_clear_queue','tgnotify_clear_queue','tgnotify_clear_queue_nonce');
verify(counts()['count']===0,'authorized actual admin clear cancels queue');

// Real Settings API sanitation, no stale legacy fallback on explicit removal.
require_once ABSPATH . 'wp-admin/includes/template.php';
$plugin->register_settings();
$custom_template="*A & B* <text>\\!\n{field_name}";
update_option('tgnotify_parse_mode','MarkdownV2');
update_option('tgnotify_cf7_template',$custom_template);
verify(get_option('tgnotify_cf7_template')===$custom_template,'actual WP saves Markdown source unchanged');
update_option('tgnotify_parse_mode','HTML');
verify(get_option('tgnotify_cf7_template')===$custom_template,'changing mode does not rewrite saved template');
$admin_id=get_current_user_id();
$subscriber=wp_insert_user(['user_login'=>'tgnotify-fixture-subscriber','user_pass'=>'synthetic-fixture','role'=>'subscriber']);
verify(!is_wp_error($subscriber),'subscriber fixture created');
wp_set_current_user($subscriber);
ob_start();$plugin->render_bot_token_field();$token_markup=ob_get_clean();
verify($token_markup===''&&!current_user_can('manage_options'),'unauthorized token renderer discloses nothing');
wp_set_current_user($admin_id);
ob_start();$plugin->render_bot_token_field();$token_markup=ob_get_clean();
verify(str_contains($token_markup,'type="password"')&&str_contains($token_markup,'id="tgnotify-token-toggle"')&&str_contains($token_markup,'id="tgnotify-token-copy"'),'authorized saved token initially masked with explicit controls');
update_option('tgnotify_bot_token',null);
verify(get_option('tgnotify_bot_token')==='123456:FakeSecret','omitted token preserves saved value');
update_option('tgnotify_bot_token',['invalid']);
verify(get_option('tgnotify_bot_token')==='123456:FakeSecret','malformed token does not erase saved value');
update_option('tgnotify_cf7_enabled_forms',"7\n8");
ob_start();$plugin->render_cf7_forms_field();$missing_form_markup=ob_get_clean();
verify(!str_contains($missing_form_markup,'name="tgnotify_cf7_enabled_forms'),'inactive CF7 field omitted');
update_option('tgnotify_cf7_enabled_forms',null);
verify(get_option('tgnotify_cf7_enabled_forms')==="7\n8",'actual WP sanitization preserves absent selection');
update_option('tgnotify_cf7_enabled_forms',['']);
verify(get_option('tgnotify_cf7_enabled_forms')==='','actual WP explicit empty form selection clears whitelist');
$explicit=[
    ['id'=>'202','label'=>'CF7','cf7'=>'1'],
    ['id'=>'303','label'=>'Disabled'],
];
update_option('tgnotify_chat_recipients',$explicit);
$book=get_option('tgnotify_chat_recipients');
verify($book===['version'=>1,'recipients'=>[
    ['id'=>'202','label'=>'CF7','wc'=>false,'cf7'=>true],
    ['id'=>'303','label'=>'Disabled','wc'=>false,'cf7'=>false],
]],'actual Settings API saves canonical flags');
verify(get_option('tgnotify_chat_ids')==='999','canonical save does not rewrite legacy list');
update_option('tgnotify_chat_recipients',null);
verify(get_option('tgnotify_chat_recipients')===$book,'omitted book preserves canonical assignments');
update_option('tgnotify_chat_recipients',['version'=>99,'recipients'=>[]]);
verify(get_option('tgnotify_chat_recipients')===$book,'malformed envelope preserves canonical assignments');
ob_start();
$plugin->render_chat_ids_field();
$markup=ob_get_clean();
verify(str_contains($markup,'tgnotify_chat_recipients[0][wc]')&&str_contains($markup,'tgnotify_chat_recipients[0][cf7]'),
    'actual recipient form renders independent source controls');
update_option('tgnotify_chat_recipients',[]);
$requests=[];
$r=call_private('send_message_to_configured_chats','Empty book');
verify(is_wp_error($r)&&$r->get_error_code()==='tgnotify_queue_no_recipients'&&!$requests,'explicit empty saved book refuses legacy fallback');
verify(get_option('tgnotify_chat_recipients')===['version'=>1,'recipients'=>[]],'empty book persists canonical envelope');
update_option('tgnotify_chat_recipients',$explicit);
$requests=[];
$r=call_private('send_message_to_configured_chats','Retry warning',[],'cf7','test');
verify(is_array($r)&&$r['queued'],'source-specific test queued for warning scenario');
$responses=[['response'=>['code'=>500],'body'=>'{"ok":false}','headers'=>[]]];
do_action(C0DX_TGNotify_Queue_Cron::HOOK);
$row=stored_job('cf7','test');
verify(count($requests)===1&&str_starts_with($row['safe_result'],'retry:'),'one actual retryable failure recorded');
$old=time()-601;
$payload=json_decode($row['payload'],true);
$payload['recipients'][0]['next_attempt_at']=1;
$wpdb->update($table,['created_at'=>$old,'next_attempt_at'=>1,'safe_result'=>"retry:$old:$old:1",'payload'=>json_encode($payload)],['id'=>$row['id']]);
verify(!counts()['repeated_failure_warning'],'old pending job with just one failure does not trigger warning');
$responses=[['response'=>['code'=>500],'body'=>'{"ok":false}','headers'=>[]]];
do_action(C0DX_TGNotify_Queue_Cron::HOOK);
verify(count($requests)===2&&counts()['repeated_failure_warning'],'two actual failures separated by ten simulated minutes trigger warning');
$row=stored_job('cf7','test');
$payload=json_decode($row['payload'],true);
$payload['recipients'][0]['next_attempt_at']=1;
$wpdb->update($table,['next_attempt_at'=>1,'payload'=>json_encode($payload)],['id'=>$row['id']]);
do_action(C0DX_TGNotify_Queue_Cron::HOOK);
verify(count($requests)===3&&counts()['count']===0&&!counts()['repeated_failure_warning'],'confirmed recovery clears active failure warning');
$problem=get_option('tgnotify_delivery_error_v1');
verify(is_array($problem)&&isset($problem['reason'],$problem['at'])&&count($problem)===2,'bounded diagnostic option contains only category and timestamp');
// A fresh instance must not display an expired diagnostic, or an unknown category.
$diagnostic_fixture=new C0DX_TGNotify();
$reader=new ReflectionMethod($diagnostic_fixture,'get_delivery_error');
if(PHP_VERSION_ID<80100){$reader->setAccessible(true);}
update_option('tgnotify_delivery_error_v1',['reason'=>'filter','at'=>time()-DAY_IN_SECONDS-1],false);
verify($reader->invoke($diagnostic_fixture)===null,'expired diagnostic is hidden after 24 hours');
update_option('tgnotify_delivery_error_v1',['reason'=>'synthetic private data','at'=>time()],false);
verify($reader->invoke($diagnostic_fixture)===null,'unknown diagnostic category is not rendered');
update_option('tgnotify_delivery_error_v1',$problem,false);
define('TGNOTIFY_BOT_TOKEN','654321:HiddenFixtureToken');
ob_start();$plugin->render_bot_token_field();$token_markup=ob_get_clean();
verify(!str_contains($token_markup,'HiddenFixtureToken')&&!str_contains($token_markup,'123456:FakeSecret')
    &&!str_contains($token_markup,'tgnotify-token-copy')&&!str_contains($token_markup,'tgnotify-token-toggle')
    &&str_contains($token_markup,'__TGNOTIFY_KEEP_EXISTING__'),'constant token and DB fallback remain undisclosed with no copy controls');
wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
echo "Runtime checks passed: $checks\n";
