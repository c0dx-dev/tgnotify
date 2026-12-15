<?php
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
foreach ( [ 'queue-schema', 'recipient-routing', 'queue-store', 'telegram-transport', 'queue-delivery' ] as $part ) {
    require __DIR__ . '/../tgnotify/includes/' . $part . '.php';
}
$checks = 0;
$requests = [];
$replies = [];
$after_request = null;
const OLD_TOKEN = '123456:FakeSecret';
const NEW_TOKEN = '654321:OtherSecret';
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
    echo "PASS: $label\n";
}
function book( array $rows ): void {
    $out = [];
    foreach ( $rows as [$id, $wc, $cf7] ) {
        $out[] = [ 'id' => $id, 'label' => 'Sample', 'wc' => $wc, 'cf7' => $cf7 ];
    }
    update_option( 'tgnotify_chat_recipients', C0DX_TGNotify_Recipient_Routing::saved_book( $out ) );
}
function snapshot( string $source ): array {
    $r = C0DX_TGNotify_Recipient_Routing::snapshot( $source );
    if ( is_wp_error( $r ) ) { throw new RuntimeException( $r->get_error_code() ); }
    return $r;
}
function failure( int $code, int $delay = 0 ): array {
    return [ 'response' => [ 'code' => $code ], 'body' => json_encode( [
        'ok' => false, 'error_code' => $code, 'parameters' => [ 'retry_after' => $delay ],
    ] ), 'headers' => [] ];
}
add_filter( 'pre_http_request', static function( $pre, $args, $url ) {
    global $requests, $replies, $after_request;
    if ( ! str_starts_with( $url, 'https://api.telegram.org/' ) ) { return new WP_Error( 'offline', 'Test is offline' ); }
    $requests[] = [ 'url' => $url, 'chat' => json_decode( $args['body'], true )['chat_id'] ];
    if ( null !== $after_request ) { $callback = $after_request; $after_request = null; $callback(); }
    return $replies ? array_shift( $replies ) : [
        'response' => [ 'code' => 200 ], 'body' => '{"ok":true,"result":{"message_id":1}}', 'headers' => [],
    ];
}, PHP_INT_MAX, 3 );

global $wpdb;
$store = C0DX_TGNotify_Queue_Store::open();
verify( $store instanceof C0DX_TGNotify_Queue_Store, 'validated store' );
$table = C0DX_TGNotify_Queue_Schema::table_name();
$delivery = new C0DX_TGNotify_Queue_Delivery( $store );
$wpdb->suppress_errors( true );
function reset_queue(): void {
    global $wpdb, $table, $requests, $replies, $after_request;
    $wpdb->query( "DELETE FROM $table" );
    $requests = $replies = [];
    $after_request = null;
    update_option( 'tgnotify_bot_token', OLD_TOKEN );
    book( [['101',true,true],['202',true,true]] );
}
function submit( string $name, string $source = 'cf7', string $mode = 'async' ): string {
    global $store;
    $kind = 'wc' === $source ? 'new' : ( 'test' === $source ? 'test' : 'submission' );
    $context = 'wc' === $source ? ['order_id'=>42,'to_status'=>'pending'] : [];
    $r = $store->admit_configured( hash('sha256',$name), $source, $kind, $mode, 'Sample', 'HTML', $context );
    if ( ! is_array( $r ) || ! $r['created'] ) { throw new RuntimeException( is_wp_error($r) ? $r->get_error_code() : 'Admission failed' ); }
    return $r['id'];
}
function row( string $id ): array {
    global $wpdb, $table;
    return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=CAST(%s AS UNSIGNED)", $id ), ARRAY_A );
}
function payload( string $id ): array { return json_decode( row($id)['payload'], true, 32, JSON_THROW_ON_ERROR ); }
function summary( string $id ): array { return json_decode( row($id)['safe_result'], true, 32, JSON_THROW_ON_ERROR ); }
function due( string $id ): void {
    global $wpdb, $table;
    $p = payload($id);
    foreach ($p['recipients'] as &$r) { if ('retry' === $r['state']) { $r['next_attempt_at']=1; } }
    unset($r);
    $wpdb->update($table,['payload'=>json_encode($p,JSON_UNESCAPED_SLASHES),'next_attempt_at'=>1],['id'=>$id]);
}
function tick(): array {
    global $delivery;
    $r = $delivery->run_async();
    if ( is_wp_error($r) ) { throw new RuntimeException($r->get_error_code()); }
    return $r;
}
function chats(): array { global $requests; return array_column($requests,'chat'); }

reset_queue();
delete_option( 'tgnotify_chat_recipients' );
update_option( 'tgnotify_chat_ids', "101\n202,101" );
verify( snapshot('wc')['chats'] === ['101','202'] && snapshot('cf7')['chats'] === ['101','202'], 'legacy IDs receive both sources' );
update_option( 'tgnotify_chat_recipients', [['id'=>'303','label'=>'Legacy']] );
verify( snapshot('wc')['chats'] === ['303'] && snapshot('cf7')['chats'] === ['303'], 'legacy named recipients receive both' );
update_option( 'tgnotify_chat_recipients', [] );
verify( snapshot('wc')['chats'] === ['101','202'], 'legacy empty named list retains fallback' );
book( [['101',true,false],['202',false,true],['303',true,true],['404',false,false]] );
verify( snapshot('wc')['chats'] === ['101','303'], 'WC assignments' );
verify( snapshot('cf7')['chats'] === ['202','303'], 'CF7 assignments' );
verify( snapshot('test')['chats'] === ['101','202','303'], 'generic test uses assigned union' );
verify( C0DX_TGNotify_Recipient_Routing::normalize([['id'=>'101','wc'=>'false','cf7'=>'1']]) ===
    [['id'=>'101','label'=>'','wc'=>false,'cf7'=>true]], 'explicit flags fail closed' );
verify( C0DX_TGNotify_Recipient_Routing::normalize([['id'=>'101','wc'=>false,'cf7'=>false],['id'=>'101','wc'=>true,'cf7'=>true]]) ===
    [['id'=>'101','label'=>'','wc'=>false,'cf7'=>false]], 'duplicate address does not widen permissions' );
book([]);
verify( snapshot('wc')['chats'] === [] && snapshot('cf7')['chats'] === [], 'explicit empty book never falls back' );
$r=$store->admit_configured(hash('sha256','no-route'),'cf7','submission','async','Sample','HTML');
verify(is_wp_error($r) && $r->get_error_code()==='tgnotify_queue_no_recipients', 'no assigned recipients is explicit error');
update_option('tgnotify_chat_recipients',['version'=>2,'recipients'=>[['id'=>'101','wc'=>true,'cf7'=>true]]]);
verify(snapshot('cf7')['chats']===[],'unsupported book version fails closed');
update_option('tgnotify_chat_recipients','malformed');
verify(snapshot('wc')['chats']===[],'malformed stored book does not resurrect legacy IDs');

reset_queue();
book( [['101',true,false],['202',false,true],['303',true,true],['404',false,false]] );
$wc=submit('wc','wc');
$cf=submit('cf','cf7');
verify(array_column(payload($wc)['recipients'],'chat_id')===['101','303'] &&
    array_column(payload($cf)['recipients'],'chat_id')===['202','303'],'admission snapshots source-specific addresses');
verify(payload($wc)['fingerprint']===snapshot('wc')['fingerprint'] &&
    !str_contains(row($wc)['payload'],OLD_TOKEN),'keyed fingerprint only, no bot token');
verify(tick()['requests']===4 && chats()===['101','303','202','303'],'sources delivered to assigned recipients only');

reset_queue();
$id=submit('removed');
book([['101',true,true],['202',true,false],['303',true,true]]);
verify(tick()['requests']===1 && chats()===['101'],'removed CF7 assignment cancelled; new address never receives old message');
verify(summary($id)['outcome']==='partial' && summary($id)['counts']['cancelled']===1 &&
    in_array('recipient_removed',summary($id)['reasons'],true),'safe recipient cancellation summary');
$new=submit('new-after-contact-change');
verify(tick()['requests']===2 && chats()===['101','101','303'],'new event uses updated addresses');

reset_queue();
$id=submit('remove-after-success');
$replies=[failure(500)];
verify(tick()['requests']===2,'first partial delivery');
book([['202',true,true],['303',true,true]]);
due($id);
verify(tick()['requests']===0 && count($requests)===2,'revoked ambiguous recipient not retried; delivered recipient not repeated');
verify(summary($id)['counts']['unknown']===1 && summary($id)['counts']['delivered']===1,'prior unknown outcome preserved on revocation');

reset_queue();
$id=submit('change-token');
$original=payload($id);
update_option('tgnotify_bot_token',NEW_TOKEN);
$new=submit('new-bot');
verify(tick()['requests']===2 && chats()===['101','202'],'old bot job paused while new bot job delivered');
verify(row($id)['state']==='pending' && payload($id)['blocked']==='token_changed' &&
    array_column(payload($id)['recipients'],'attempts')===[0,0],'pause preserves attempts and active job');
verify(payload($id)['fingerprint']===$original['fingerprint'] && row($new)['state']==='terminal','snapshot unchanged and new job completed');
verify(tick()['requests']===0,'paused job not immediately spun');
update_option('tgnotify_bot_token',OLD_TOKEN);
due($id);
verify(tick()['requests']===2 && summary($id)['outcome']==='success','original token restored and job resumes');
verify(str_contains($requests[0]['url'],'654321%3AOtherSecret') && str_contains($requests[2]['url'],'123456%3AFakeSecret'),'actual HTTP uses the verified token');

reset_queue();
$id=submit('missing-token');
update_option('tgnotify_bot_token','');
verify(tick()['requests']===0 && payload($id)['blocked']==='token_changed','missing token pauses existing jobs');
$r=$store->admit_configured(hash('sha256','missing-token-new'),'cf7','submission','async','Sample','HTML');
verify(is_wp_error($r),'new job refused without valid token');
$wpdb->update($table,['expires_at'=>1],['id'=>$id]);
verify(tick()['requests']===0 && summary($id)['outcome']==='expired','paused job expires and payload scrubbed');
verify(in_array('token_changed',summary($id)['reasons'],true),'expiry retains safe reason');

reset_queue();
$id=submit('sync-token','cf7','sync');
update_option('tgnotify_bot_token',NEW_TOKEN);
$r=$delivery->run_sync($id);
verify(is_array($r) && $r['counts']['cancelled']===2 && !$requests,'sync mismatch cancels without background retry');
verify(tick()['requests']===0 && row($id)['state']==='terminal','sync remains terminal');

reset_queue();
$id=submit('mid-request-change');
$cached=get_option('tgnotify_chat_recipients');
$after_request=static function() {
    global $wpdb;
    $other=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
    $other->set_prefix($wpdb->prefix);
    $book=C0DX_TGNotify_Recipient_Routing::saved_book([['id'=>'101','wc'=>true,'cf7'=>true],['id'=>'202','wc'=>true,'cf7'=>false]]);
    if(1!==$other->update($wpdb->options,['option_value'=>maybe_serialize($book)],['option_name'=>'tgnotify_chat_recipients'])){
        throw new RuntimeException('external option update failed');
    }
};
verify(tick()['requests']===1 && chats()===['101'],'fresh DB read sees recipient revoked between HTTP requests');
verify(get_option('tgnotify_chat_recipients')===$cached,'original WP option cache still stale in test');
verify(summary($id)['counts']['cancelled']===1,'remaining delivery cancelled without resending first');
wp_cache_flush();

reset_queue();
$id=submit('mid-token-change');
$after_request=static function(){update_option('tgnotify_bot_token',NEW_TOKEN);};
verify(tick()['requests']===1 && chats()===['101'],'token change between recipients stops old job');
verify(payload($id)['recipients'][0]['state']==='delivered' && payload($id)['recipients'][1]['attempts']===0,'checkpoint and attempt budget preserved');
update_option('tgnotify_bot_token',OLD_TOKEN);
due($id);
verify(tick()['requests']===1 && chats()===['101','202'],'resume only outstanding recipient');

reset_queue();
$old=submit('old-rate-limit');
$replies=[failure(429,180)];
verify(tick()['requests']===1,'old bot rate limited');
update_option('tgnotify_bot_token',NEW_TOKEN);
$new=submit('different-bot-after-limit');
verify(tick()['requests']===2 && row($new)['state']==='terminal','new bot does not inherit old shared cooldown');
verify(payload($old)['recipients'][0]['next_attempt_at']>time(),'old recipient retains retry deadline');

reset_queue();
$id=submit('bad-fingerprint');
$p=payload($id); unset($p['fingerprint']);
$wpdb->update($table,['payload'=>json_encode($p)],['id'=>$id]);
verify(tick()['requests']===0 && summary($id)['reason']==='invalid_payload','missing fingerprint cannot authorize HTTP');

reset_queue();
$id=submit('db-config-failure');
$fail=static function($sql){return str_contains($sql,'SELECT option_name,option_value') ? 'SELECT invalid_column FROM invalid_fixture_table' : $sql;};
add_filter('query',$fail);
$r=$delivery->run_async();
remove_filter('query',$fail);
verify(is_wp_error($r) && !$requests && row($id)['state']==='pending','configuration read failure does not send or consume job');

define('TGNOTIFY_CHAT_IDS','707;808;707');
define('TGNOTIFY_BOT_TOKEN','987654:ConstantToken');
verify(snapshot('wc')['chats']===['707','808'] && snapshot('cf7')['chats']===['707','808'],'chat constant keeps common-list priority');
verify(snapshot('wc')['token']==='987654:ConstantToken' && snapshot('wc')['fingerprint']===C0DX_TGNotify_Recipient_Routing::fingerprint('987654:ConstantToken'),'token constant priority and matching fingerprint');
echo "Routing checks passed: $checks\n";
