<?php
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
foreach ( [ 'queue-schema', 'recipient-routing', 'queue-store', 'telegram-transport', 'queue-delivery', 'queue-cron', 'queue-lifecycle' ] as $part ) {
    require __DIR__ . '/../tgnotify/includes/' . $part . '.php';
}
$checks = 0;
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
    echo "PASS: $label\n";
}
global $wpdb;
$store = C0DX_TGNotify_Queue_Store::open();
verify( $store instanceof C0DX_TGNotify_Queue_Store, 'store ready' );
$table = C0DX_TGNotify_Queue_Schema::table_name();
$delivery = new C0DX_TGNotify_Queue_Delivery( $store );
$wpdb->suppress_errors( true );
$wpdb->query( "DELETE FROM $table" );
update_option( 'tgnotify_bot_token', '123456:FakeSecret' );
update_option( 'tgnotify_chat_recipients', [] );
update_option( 'tgnotify_chat_ids', "101\n202" );
$requests = [];
$clear_on_request = false;
add_filter( 'pre_http_request', static function( $pre, $args, $url ) {
    global $requests, $delivery, $clear_on_request;
    if ( ! str_starts_with( $url, 'https://api.telegram.org/' ) ) { return new WP_Error( 'offline', 'Test is offline' ); }
    $requests[] = json_decode( $args['body'], true )['chat_id'];
    if ( $clear_on_request ) {
        $clear_on_request = false;
        $r = $delivery->clear();
        if ( is_wp_error( $r ) ) { throw new RuntimeException( $r->get_error_code() ); }
    }
    return ['response'=>['code'=>200],'body'=>'{"ok":true,"result":{"message_id":1}}','headers'=>[]];
}, PHP_INT_MAX, 3 );
function submit( string $name ): string {
    global $store;
    $r = $store->admit_configured( hash('sha256',$name), 'cf7','submission','async','Sample customer@example.test','HTML' );
    if (!is_array($r) || !$r['created']) { throw new RuntimeException('Admission failed'); }
    return $r['id'];
}
function row( string $id ): array {
    global $wpdb,$table;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=CAST(%s AS UNSIGNED)",$id),ARRAY_A);
}
function tick(): array {
    global $delivery;
    $r=$delivery->run_async();
    if(is_wp_error($r)){throw new RuntimeException($r->get_error_code());}
    return $r;
}
function outcome(string $id): array { return json_decode(row($id)['safe_result'],true,32,JSON_THROW_ON_ERROR); }

$one=submit('one'); $two=submit('two');
$o=$store->overview();
if(is_wp_error($o)){throw new RuntimeException('overview: '.$o->get_error_code());}
verify($o['count']===2 && $o['due']===2 && $o['processing']===0 && !$o['capacity_warning'],'aggregate pending overview');
$worker=$store->acquire_worker();
$claimed=$store->claim($one,'async',$worker);
verify(is_array($claimed),'claim before clear');
$r=$delivery->clear();
verify(is_array($r) && $r['marked']===2 && $r['finished']===1,'clear marks processing and scrubs pending');
verify(row($one)['lease_owner']===$claimed['lease_owner'] && (int)row($one)['cancel_requested']===1,'processing owner remains intact');
verify(row($two)['payload']===null && outcome($two)['outcome']==='cancelled','pending cancelled and scrubbed');
verify($store->claim($two,'async',$worker)===null,'cleared pending cannot be claimed');
verify($store->checkpoint($claimed,'{}',$worker,true)===false,'cancel fences another request');
$three=submit('after-clear');
verify((int)row($three)['cancel_requested']===0,'new event unaffected');
$wpdb->update($table,['lease_until'=>1],['id'=>$one]);
verify($store->recover_abandoned($worker)===1 && row($one)['safe_result']==='cancelled_unknown','abandoned cancelled claim recovered');
verify($store->release_worker($worker)===true,'worker release');
verify(tick()['requests']===2 && outcome($three)['outcome']==='success','new notification delivered normally');

$four=submit('during-http'); $clear_on_request=true;
verify(tick()['requests']===1 && count($requests)===3,'clear during HTTP stops next request');
verify(outcome($four)['outcome']==='partial' && outcome($four)['counts']['delivered']===1 && outcome($four)['counts']['cancelled']===1,'in-flight acceptance preserved and remaining cancelled');
verify(row($four)['payload']===null && row($four)['active_slot']===null,'completed cancellation scrubs payload');
verify(!str_contains(row($four)['safe_result'],'customer@example.test'),'summary excludes message data');
$o=$store->overview();
if(is_wp_error($o)){throw new RuntimeException('overview: '.$o->get_error_code());}
verify($o['count']===0 && is_int($o['last_success']) && is_int($o['last_failure']),'independent success and failure timestamps');

for($i=0;$i<25;++$i){submit('batch-clear-'.$i);}
$r=$delivery->clear();
verify($r['marked']===25 && $r['finished']===20 && $store->overview()['cancelling']===5,'clear bounded immediate cleanup');
verify(tick()['requests']===0 && $store->overview()['count']===0,'next tick scrubs remaining cancelled rows without HTTP');
$active=submit('retained-active');
$wpdb->query("UPDATE $table SET finished_at=UNIX_TIMESTAMP()-86401 WHERE state='terminal'");
verify($store->prune()>0 && row($active)['state']==='pending','age pruning preserves active jobs');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE state='control'")===1,'pruning preserves control row');
for($i=0;$i<1010;++$i){
    $wpdb->insert($table,['event_key'=>hash('sha256','terminal-fixture-'.$i),'source'=>'test','kind'=>'test','mode'=>'sync','state'=>'terminal','created_at'=>time(),'finished_at'=>time(),'safe_result'=>'fixture']);
}
verify($store->prune()===10 && (int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE state='terminal'")===1000,'bounded terminal retention cap');
verify(row($active)['payload']!==null,'retention never drops active payload');

C0DX_TGNotify_Queue_Cron::register(static function(){});
wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
wp_schedule_single_event(time()+60,C0DX_TGNotify_Queue_Cron::HOOK);
$legacy=[['text'=>'Old pending message']];
set_transient('tgnotify_queue',$legacy,3600);
$r=C0DX_TGNotify_Queue_Lifecycle::prepare();
verify(is_wp_error($r)&&$r->get_error_code()==='tgnotify_legacy_queue_pending','legacy pending queue blocks switch');
verify(get_transient('tgnotify_queue')===$legacy && !wp_get_scheduled_event(C0DX_TGNotify_Queue_Cron::HOOK)->schedule,'legacy data and schedule left intact');
delete_transient('tgnotify_queue');
set_transient('tgnotify_queue_lock',1,60);
$r=C0DX_TGNotify_Queue_Lifecycle::prepare();
verify(is_wp_error($r)&&$r->get_error_code()==='tgnotify_legacy_queue_busy','legacy worker lock blocks switch');
delete_transient('tgnotify_queue_lock');
$r=C0DX_TGNotify_Queue_Lifecycle::prepare();
verify($r instanceof C0DX_TGNotify_Queue_Store,'explicit quiet cutover preparation');
$event=wp_get_scheduled_event(C0DX_TGNotify_Queue_Cron::HOOK);
verify($event->schedule===C0DX_TGNotify_Queue_Cron::SCHEDULE,'legacy single event replaced with recurrence');
verify(C0DX_TGNotify_Queue_Lifecycle::prepare() instanceof C0DX_TGNotify_Queue_Store &&
    wp_next_scheduled(C0DX_TGNotify_Queue_Cron::HOOK)===$event->timestamp,'repeated preparation preserves existing schedule');
verify(row($active)['payload']!==null,'preparation preserves durable queue');
wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);

// An explicit foreign transaction can retain @@autocommit=1.
verify(C0DX_TGNotify_Queue_Schema::transaction_boundary(),'autocommit session accepted');
$wpdb->query('START TRANSACTION');
verify((int)$wpdb->get_var('SELECT @@autocommit')===1,'explicit transaction retains autocommit flag');
verify(!C0DX_TGNotify_Queue_Schema::transaction_boundary(),'empty explicit transaction rejected');
$wpdb->query("UPDATE $table SET cancel_requested=1 WHERE id=CAST(" . $active . " AS UNSIGNED)");
$wpdb->query('SAVEPOINT foreign_savepoint');
verify(!C0DX_TGNotify_Queue_Schema::transaction_boundary(),'transaction with writes rejected');
$r=C0DX_TGNotify_Queue_Schema::ensure();
verify(is_wp_error($r)&&$r->get_error_code()==='tgnotify_schema_transaction','schema lifecycle refuses foreign transaction');
$r=$store->admit_configured(hash('sha256','foreign-txn'),'cf7','submission','sync','Sample','HTML');
verify(is_wp_error($r)&&$r->get_error_code()==='tgnotify_queue_transaction','admission refuses foreign transaction');
verify(is_wp_error($store->acquire_worker()),'worker acquisition refuses foreign transaction');
verify(false!==$wpdb->query('ROLLBACK TO SAVEPOINT foreign_savepoint'),'foreign savepoint preserved');
$wpdb->query('ROLLBACK');
verify((int)row($active)['cancel_requested']===0,'foreign write was not implicitly committed');
verify(C0DX_TGNotify_Queue_Schema::transaction_boundary(),'normal operation restored after rollback');
$wpdb->query('SET autocommit=0');
verify(!C0DX_TGNotify_Queue_Schema::transaction_boundary(),'disabled autocommit rejected');
$wpdb->query('SET autocommit=1');
echo "Maintenance checks passed: $checks\n";
