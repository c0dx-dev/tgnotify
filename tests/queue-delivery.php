<?php
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
foreach ( [ 'queue-schema', 'recipient-routing', 'queue-store', 'telegram-transport', 'queue-delivery', 'queue-cron' ] as $part ) {
    require __DIR__ . '/../tgnotify/includes/' . $part . '.php';
}
$checks = 0;
$requests = [];
$replies = [];
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
    echo "PASS: $label\n";
}
function reply( int $code, array $data = [], array $headers = [] ): array {
    return [ 'response' => [ 'code' => $code ], 'body' => json_encode( $data ), 'headers' => $headers ];
}
function success(): array { return reply( 200, [ 'ok' => true, 'result' => [ 'message_id' => 1 ] ] ); }
function failure( int $code, ?int $delay = null ): array {
    return reply( $code, [ 'ok' => false, 'error_code' => $code, 'description' => 'SECRET-FIXTURE',
        'parameters' => null === $delay ? [] : [ 'retry_after' => $delay ] ] );
}
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
    global $requests, $replies;
    if ( ! str_starts_with( $url, 'https://api.telegram.org/' ) ) {
        return new WP_Error( 'offline', 'Test is offline' );
    }
    $requests[] = json_decode( $args['body'], true, 512, JSON_THROW_ON_ERROR )['chat_id'];
    return $replies ? array_shift( $replies ) : success();
}, PHP_INT_MAX, 3 );

global $wpdb;
$store = C0DX_TGNotify_Queue_Store::open();
verify( $store instanceof C0DX_TGNotify_Queue_Store, 'validated store' );
$table = C0DX_TGNotify_Queue_Schema::table_name();
$delivery = new C0DX_TGNotify_Queue_Delivery( $store );
$token = '123456:FakeSecret';
update_option( 'tgnotify_bot_token', $token );
update_option( 'tgnotify_chat_recipients', [] );
update_option( 'tgnotify_chat_ids', implode( "\n", array_merge( array_map( 'strval', range( 1, 7 ) ), [ '101','202','303' ] ) ) );
$wpdb->suppress_errors( true );
function reset_queue(): void {
    global $wpdb, $table, $requests, $replies;
    $wpdb->query( "DELETE FROM $table" );
    $requests = $replies = [];
}
function submit( string $name, array $chats = [ '101' ], string $mode = 'async', string $text = 'Sample' ): string {
    global $store;
    $r = $store->admit( hash( 'sha256', $name ), 'cf7', 'submission', $mode, $text, 'HTML', $chats, C0DX_TGNotify_Recipient_Routing::fingerprint( '123456:FakeSecret' ) );
    if ( ! is_array( $r ) || ! $r['created'] ) { throw new RuntimeException( 'Admission failed' ); }
    return $r['id'];
}
function row( string $id ): array {
    global $wpdb, $table;
    return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=CAST(%s AS UNSIGNED)", $id ), ARRAY_A );
}
function payload( string $id ): array { return json_decode( row( $id )['payload'], true, 32, JSON_THROW_ON_ERROR ); }
function result( string $id ): array { return json_decode( row( $id )['safe_result'], true, 32, JSON_THROW_ON_ERROR ); }
function tick(): array {
    global $delivery, $token;
    $r = $delivery->run_async();
    if ( is_wp_error( $r ) ) { throw new RuntimeException( $r->get_error_code() ); }
    return $r;
}
function make_due( string $id ): void {
    global $wpdb, $table;
    $p = payload( $id );
    foreach ( $p['recipients'] as &$r ) {
        if ( 'retry' === $r['state'] ) { $r['next_attempt_at'] = 1; }
    }
    unset( $r );
    $wpdb->update( $table, [ 'payload' => json_encode( $p, JSON_UNESCAPED_SLASHES ), 'next_attempt_at' => 1 ], [ 'id' => $id ] );
}
function assert_terminal( string $id, string $outcome ): void {
    $row = row( $id );
    verify( 'terminal' === $row['state'] && null === $row['payload'] && null === $row['active_slot'] &&
        null === $row['lease_owner'] && null === $row['lease_until'] && null !== $row['finished_at'], 'terminal scrub and release' );
    verify( result( $id )['outcome'] === $outcome, 'terminal outcome ' . $outcome );
    verify( ! preg_match( '/SECRET-FIXTURE|FakeSecret|Sample|chat_id|customer@example\.test/', $row['safe_result'] ), 'safe summary' );
}

reset_queue();
$id = submit( 'partial', ['101','202','303'] );
$replies = [ success(), failure( 500 ), failure( 403 ) ];
verify( tick()['requests'] === 3 && $requests === ['101','202','303'], 'one request per due recipient' );
$p = payload( $id );
verify( array_column( $p['recipients'], 'state' ) === ['delivered','retry','permanent_failed'], 'independent delivery state persisted' );
verify( array_column( $p['recipients'], 'attempts' ) === [1,1,1], 'attempts recorded' );
verify( row( $id )['state'] === 'pending' && (int) row( $id )['next_attempt_at'] >= time() + 28, 'retry delayed' );
verify( tick()['requests'] === 0, 'not due no HTTP' );
make_due( $id );
verify( tick()['requests'] === 1 && $requests === ['101','202','303','202'], 'only failed retryable recipient retried' );
assert_terminal( $id, 'partial' );
verify( result( $id )['counts']['delivered'] === 2 && result( $id )['counts']['permanent_failed'] === 1, 'partial counts' );

reset_queue();
$id = submit( 'unknown' );
$replies = [new WP_Error('timeout','SECRET-FIXTURE'), failure(500), failure(403)];
tick(); make_due($id); tick(); make_due($id); tick();
assert_terminal( $id, 'unknown' );
verify( count($requests) === 3 && result($id)['counts']['unknown'] === 1, 'three attempts, prior ambiguous outcome retained' );
verify( tick()['requests'] === 0, 'no fourth attempt' );
$id = submit( 'exhausted' );
$replies = [failure(500),failure(500),failure(500)];
tick(); make_due($id); tick(); make_due($id); tick();
assert_terminal( $id, 'unknown' );
verify( count($requests) === 6, 'third temporary failure terminal' );

reset_queue();
$id = submit( 'limited', ['101','202'] );
$other = submit( 'other', ['303'] );
$replies = [failure(429, 120)];
verify( tick()['requests'] === 1 && $requests === ['101'], '429 stops batch' );
verify( payload($id)['recipients'][0]['next_attempt_at'] >= time()+118, 'retry_after respected' );
verify( tick()['requests'] === 0, 'cooldown persists across worker release' );
$wpdb->query( "UPDATE $table SET next_attempt_at=1 WHERE state='control'" );
make_due($id);
verify( tick()['requests'] === 3 && count($requests) === 4, 'cooldown ends and all outstanding recipients sent' );
assert_terminal($id,'success'); assert_terminal($other,'success');

reset_queue();
$id = submit( 'ttl-rate-limit' );
$replies = [failure(429, 999999)];
tick();
assert_terminal($id,'expired');
verify( count($requests) === 1, 'delay beyond TTL never retried' );
$pending = submit('expired-pending');
$sync_pending = submit('expired-sync', ['101'], 'sync');
$wpdb->query( "UPDATE $table SET expires_at=1 WHERE state='pending'" );
verify( tick()['requests'] === 0, 'expiry cleanup works during cooldown' );
assert_terminal($pending,'expired'); assert_terminal($sync_pending,'expired');

reset_queue();
$id = submit('sync',['101','202'],'sync');
$replies = [failure(500),success()];
$r = $delivery->run_sync($id);
verify( is_array($r) && $r['outcome']==='partial' && $r['counts']['unknown']===1, 'sync partial result' );
assert_terminal($id,'partial');
verify(tick()['requests']===0 && count($requests)===2, 'sync never retried in background');
$id = submit('sync429',['101','202'],'sync');
$replies=[failure(429,120)];
$r=$delivery->run_sync($id);
verify(is_array($r) && $r['counts']['unsent']===1 && count($requests)===3, 'sync rate limit stops further requests');

reset_queue();
$id = submit('batch',array_map('strval',range(1,7)));
verify(tick()['requests']===5 && count($requests)===5, 'bounded batch of five requests');
verify(array_column(payload($id)['recipients'],'state')===['delivered','delivered','delivered','delivered','delivered','pending','pending'], 'budget yields without dropping recipients');
verify(tick()['requests']===2 && $requests===array_map('strval',range(1,7)), 'next batch sends remaining only');
assert_terminal($id,'success');

reset_queue();
$id=submit('checkpoint-failure');
$fail_begin=static function($sql) {
    return str_contains($sql, 'SET j.payload=') && str_contains($sql, 'j.cancel_requested=0') ? 'UPDATE invalid_fixture_table SET invalid_column=1' : $sql;
};
add_filter('query',$fail_begin);
$r=$delivery->run_async();
remove_filter('query',$fail_begin);
verify(is_wp_error($r) && !$requests, 'failed pre-HTTP checkpoint prevents request');
verify(payload($id)['recipients'][0]['attempts']===0,'failed checkpoint does not consume attempt');
$wpdb->update($table,['lease_until'=>1],['id'=>$id]);
verify(tick()['requests']===1,'recovery after pre-HTTP write failure');
assert_terminal($id,'success');

reset_queue();
$id=submit('post-http-failure',['101','202']);
$armed=true;
$fail_after=static function($sql) use (&$armed) {
    if ($armed && str_contains($sql,'SET j.payload=') && !str_contains($sql,'j.cancel_requested=0')) {
        $armed=false;
        return 'UPDATE invalid_fixture_table SET invalid_column=1';
    }
    return $sql;
};
add_filter('query',$fail_after);
$r=$delivery->run_async();
remove_filter('query',$fail_after);
verify(is_wp_error($r) && $requests===['101'], 'failed result write stops delivery');
verify(payload($id)['recipients'][0]['state']==='in_flight' && payload($id)['recipients'][0]['attempts']===1,'in-flight attempt durable');
$wpdb->update($table,['lease_until'=>1],['id'=>$id]);
verify(tick()['requests']===2 && $requests===['101','101','202'], 'ambiguous attempt recovered without resetting counter');
assert_terminal($id,'success');

reset_queue();
$id=submit('crash-exhausted');
$p=payload($id);
$p['recipients'][0]['state']='in_flight';
$p['recipients'][0]['attempts']=3;
$wpdb->update($table,['payload'=>json_encode($p,JSON_UNESCAPED_SLASHES),'state'=>'processing','lease_owner'=>str_repeat('a',64),'lease_until'=>1],['id'=>$id]);
verify(tick()['requests']===0,'exhausted interrupted attempt not sent');
assert_terminal($id,'unknown');

reset_queue();
$id=submit('corrupt');
$wpdb->update($table,['payload'=>'SECRET-FIXTURE'],['id'=>$id]);
verify(tick()['requests']===0,'corrupt payload not sent');
assert_terminal($id,'failed');

reset_queue();
// Use actual WP scheduling functions, with a disposable cron option.
_set_cron_array([]);
C0DX_TGNotify_Queue_Cron::register(static function(){});
$reject=static fn()=>false;
add_filter('pre_schedule_event',$reject);
verify(is_wp_error(C0DX_TGNotify_Queue_Cron::ensure()),'schedule refusal surfaced');
remove_filter('pre_schedule_event',$reject);
verify(true===C0DX_TGNotify_Queue_Cron::ensure(),'recurring schedule persisted');
$event=wp_get_scheduled_event(C0DX_TGNotify_Queue_Cron::HOOK);
verify($event->schedule===C0DX_TGNotify_Queue_Cron::SCHEDULE && (int)$event->interval===60,'actual interval');
verify(true===C0DX_TGNotify_Queue_Cron::ensure() && wp_next_scheduled(C0DX_TGNotify_Queue_Cron::HOOK)===$event->timestamp,'ensure idempotent');
wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
wp_schedule_single_event(time()+60,C0DX_TGNotify_Queue_Cron::HOOK);
verify(is_wp_error(C0DX_TGNotify_Queue_Cron::ensure()),'legacy single event requires explicit cutover');
wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
verify(true===C0DX_TGNotify_Queue_Cron::ensure(),'missing schedule recreated');
wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK);
$id=submit('cron');
verify(true===wp_schedule_event(time()-2,C0DX_TGNotify_Queue_Cron::SCHEDULE,C0DX_TGNotify_Queue_Cron::HOOK,[],true),'due recurring event scheduled');
$root=getenv('TGNOTIFY_WP_ROOT');
$mu=$root.'/wp-content/mu-plugins';
if(!is_dir($mu)){mkdir($mu,0755,true);}
putenv('TGNOTIFY_FIXTURE_PLUGIN_ROOT='.realpath(__DIR__.'/../tgnotify'));
$fixture=$mu.'/tgnotify-cron-fixture.php';
copy(__DIR__.'/queue-cron-fixture.php',$fixture);
delete_transient('doing_cron');
try {
    $p=proc_open([PHP_BINARY,$root.'/wp-cron.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($p)){throw new RuntimeException('cron process unavailable');}
    fclose($pipes[0]); $out=stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err=stream_get_contents($pipes[2]); fclose($pipes[2]);
    verify(proc_close($p)===0,'real wp-cron.php exits successfully');
    wp_cache_flush();
    assert_terminal($id,'success');
    $next=wp_get_scheduled_event(C0DX_TGNotify_Queue_Cron::HOOK);
    verify($next && $next->timestamp>time() && $next->schedule===C0DX_TGNotify_Queue_Cron::SCHEDULE,'WordPress reschedules next tick after execution');
} finally { unlink($fixture); wp_clear_scheduled_hook(C0DX_TGNotify_Queue_Cron::HOOK); }
echo "Delivery checks passed: $checks\n";
