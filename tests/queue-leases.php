<?php
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
require __DIR__ . '/../tgnotify/includes/queue-schema.php';
require __DIR__ . '/../tgnotify/includes/queue-store.php';
add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline', 'Test is offline' ) );
$checks = 0;
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
    echo "PASS: $label\n";
}
function submit( string $key, string $mode = 'async' ): string {
    global $store;
    $result = $store->admit( hash( 'sha256', $key ), 'cf7', 'submission', $mode, 'Sample', 'HTML', [ '101' ], str_repeat( 'a', 64 ) );
    if ( ! is_array( $result ) || ! $result['created'] ) { throw new RuntimeException( 'Admission failed' ); }
    return $result['id'];
}
function row( string $id ): array {
    global $wpdb, $table;
    return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%s", $id ), ARRAY_A );
}
function expire_lease( string $id ): void {
    global $wpdb, $table;
    $wpdb->query( $wpdb->prepare( "UPDATE $table SET lease_until=UNIX_TIMESTAMP()-1 WHERE id=%s", $id ) );
}
function race( string $action, string $value = '' ): array {
    $dir = sys_get_temp_dir() . '/tgnotify-lease-' . bin2hex( random_bytes( 8 ) );
    mkdir( $dir, 0700 );
    $children = [];
    try {
        for ( $i=0; $i<2; ++$i ) {
            $p = proc_open( [ PHP_BINARY, __DIR__ . '/queue-lease-worker.php', $dir, (string) $i, $action, $value ],
                [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', "$dir/$i.out", 'w' ], 2 => [ 'file', "$dir/$i.err", 'w' ] ], $pipes );
            if ( ! is_resource( $p ) ) { throw new RuntimeException( 'Could not start worker' ); }
            fclose( $pipes[0] );
            $children[$i] = $p;
        }
        $deadline = microtime( true ) + 20;
        while ( ! file_exists( "$dir/0.ready" ) || ! file_exists( "$dir/1.ready" ) ) {
            if ( microtime( true ) > $deadline ) { throw new RuntimeException( 'Writers did not reach barrier' ); }
            usleep( 10000 );
        }
        file_put_contents( "$dir/go", '1' );
        $results = [];
        foreach ( $children as $i => $p ) {
            $exit = proc_close( $p );
            unset( $children[$i] );
            if ( 0 !== $exit ) { throw new RuntimeException( 'Worker failed: ' . file_get_contents( "$dir/$i.err" ) ); }
            $results[] = json_decode( file_get_contents( "$dir/$i.out" ), true, 512, JSON_THROW_ON_ERROR );
        }
        return $results;
    } finally {
        foreach ( $children as $p ) { proc_terminate( $p ); proc_close( $p ); }
        foreach ( glob( "$dir/*" ) as $file ) { unlink( $file ); }
        rmdir( $dir );
    }
}

global $wpdb;
$store = C0DX_TGNotify_Queue_Store::open();
verify( $store instanceof C0DX_TGNotify_Queue_Store, 'open validated store' );
$table = C0DX_TGNotify_Queue_Schema::table_name();
$wpdb->suppress_errors( true );
$wpdb->query( "DELETE FROM $table" );
$reserved = hash( 'sha256', 'tgnotify:worker:lease:v1' );
verify( is_wp_error( $store->admit( $reserved, 'cf7', 'submission', 'async', 'Sample', 'HTML', ['101'], str_repeat( 'a', 64 ) ) ), 'reserved worker key cannot be admitted' );
$results = race( 'worker' );
$owners = array_values( array_filter( $results, 'is_string' ) );
verify( count( $owners ) === 1 && count( array_filter( $results, static fn($v) => null === $v ) ) === 1, 'parallel worker creation and acquisition has one owner' );
$worker = $owners[0];
$control = $wpdb->get_var( "SELECT id FROM $table WHERE state='control'" );
verify( (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) === 1 && row( (string) $control )['active_slot'] === null, 'one control row uses no capacity' );
verify( $store->acquire_worker() === null, 'live worker not displaced' );
verify( $store->renew_worker( $worker ) === true && $store->renew_worker( $worker ) === true, 'same-second renew succeeds' );
expire_lease( (string) $control );
verify( $store->renew_worker( $worker ) === false && $store->release_worker( $worker ) === false, 'expired worker cannot renew or release' );
$new_worker = $store->acquire_worker();
verify( is_string( $new_worker ) && $new_worker !== $worker, 'expired worker lease recovered with fresh token' );
verify( $store->release_worker( $worker ) === false && $store->renew_worker( $new_worker ) === true, 'stale worker cannot release replacement' );

$sync = submit( 'sync', 'sync' );
$async = submit( 'async' );
$before = row( $async );
verify( $store->claim( $async, 'async', $worker ) === null, 'stale worker cannot claim async job' );
verify( $store->claim( $async, 'sync' ) === null && $store->claim( $sync, 'async', $new_worker ) === null, 'mode mismatch cannot claim' );
$claim = $store->claim_next( $new_worker );
verify( is_array( $claim ) && (string) $claim['id'] === $async && $claim['state'] === 'processing', 'worker claims due async not sync' );
$owner = $claim['lease_owner'];
verify( $claim['payload'] === $before['payload'] && (int) $claim['lease_until'] > (int) $claim['created_at'], 'claim preserves payload and sets lease' );
verify( $store->claim( $async, 'async', $new_worker ) === null, 'claimed job cannot be claimed again' );
verify( $store->renew_job( $async, $owner, $new_worker ) === true && $store->renew_job( $async, $owner, $new_worker ) === true, 'job renewal idempotent in same second' );
verify( $store->renew_job( $async, str_repeat( '0', 64 ), $new_worker ) === false, 'wrong owner cannot renew job' );
verify( $store->renew_job( $async, $owner, $worker ) === false && $store->renew_job( $async, $owner ) === false, 'async renewal requires current background lease' );
verify( is_wp_error( $store->claim( '18446744073709551616', 'sync' ) ), 'out-of-range row id rejected' );
verify( $store->yield_job( $async, str_repeat( '0', 64 ), time() ) === false, 'wrong owner cannot yield job' );
$future = time() + 300;
verify( $store->yield_job( $async, $owner, $future ) === true, 'async job yielded with next attempt' );
verify( $store->claim_next( $new_worker ) === null && row( $async )['payload'] === $before['payload'], 'future job not claimed and payload preserved' );
$wpdb->query( $wpdb->prepare( "UPDATE $table SET next_attempt_at=UNIX_TIMESTAMP()-1 WHERE id=%s", $async ) );
$claim = $store->claim_next( $new_worker );
verify( is_array( $claim ) && $claim['lease_owner'] !== $owner, 'reclaim uses fresh owner token' );
verify( $store->yield_job( $async, $owner, time() ) === false, 'previous owner cannot change reclaimed job' );

$results = race( 'sync', $sync );
$owned = array_values( array_filter( $results, 'is_array' ) );
verify( count( $owned ) === 1 && isset( $owned[0]['lease_owner'] ) && count( array_filter( $results, static fn($v) => null === $v ) ) === 1, 'two sync claimants have one owner without background lease' );
$sync_owner = $owned[0]['lease_owner'];
verify( $store->renew_job( $sync, $sync_owner ) === true, 'sync renewal independent of background lease' );
verify( $store->yield_job( $sync, $sync_owner, time() ) === false, 'sync cannot be yielded for background retry' );
// The winning child has exited without releasing its claim.
expire_lease( $sync );
expire_lease( $async );
verify( $store->renew_job( $async, $claim['lease_owner'], $new_worker ) === false, 'expired job cannot renew' );
verify( $store->yield_job( $async, $claim['lease_owner'], time() ) === false, 'expired job cannot yield' );
verify( is_wp_error( $store->recover_abandoned( $worker ) ), 'stale worker cannot recover jobs' );
verify( $store->recover_abandoned( $new_worker ) === 2, 'recover both abandoned claims' );
$recovered = row( $async );
verify( $recovered['state'] === 'pending' && $recovered['payload'] === $before['payload'] && $recovered['lease_owner'] === null, 'abandoned async is pending with original checkpoint' );
$recovered = row( $sync );
verify( $recovered['state'] === 'terminal' && $recovered['payload'] === null && $recovered['active_slot'] === null && $recovered['safe_result'] === 'abandoned_unknown', 'abandoned sync terminal unknown and releases slot' );
$claim2 = $store->claim_next( $new_worker );
verify( is_array( $claim2 ) && $claim2['lease_owner'] !== $claim['lease_owner'], 'recovery enables fresh async claim' );
verify( $store->renew_job( $async, $claim['lease_owner'], $new_worker ) === false && $store->yield_job( $async, $claim['lease_owner'], time() ) === false, 'abandoned owner fenced after recovery' );

$cancel = submit( 'cancel' );
$expired = submit( 'expired' );
$c = $store->claim( $cancel, 'async', $new_worker );
$e = $store->claim( $expired, 'async', $new_worker );
$wpdb->query( $wpdb->prepare( "UPDATE $table SET cancel_requested=1 WHERE id=%s", $cancel ) );
$wpdb->query( $wpdb->prepare( "UPDATE $table SET expires_at=UNIX_TIMESTAMP()-1 WHERE id=%s", $expired ) );
verify( $store->renew_job( $cancel, $c['lease_owner'], $new_worker ) === false && $store->renew_job( $expired, $e['lease_owner'], $new_worker ) === false, 'cancelled or expired claim cannot renew' );
expire_lease( $cancel ); expire_lease( $expired );
verify( $store->recover_abandoned( $new_worker ) === 2, 'recover cancelled and expired processing jobs' );
verify( row( $cancel )['safe_result'] === 'cancelled_unknown' && row( $cancel )['payload'] === null && row( $cancel )['active_slot'] === null, 'cancelled abandoned job scrubbed' );
verify( row( $expired )['safe_result'] === 'expired_unknown' && row( $expired )['payload'] === null && row( $expired )['active_slot'] === null, 'expired abandoned job scrubbed' );
verify( row( $async )['state'] === 'processing' && row( $async )['lease_owner'] === $claim2['lease_owner'], 'recovery does not alter live lease' );
verify( $store->recover_abandoned( $new_worker ) === 0, 'recovery idempotent' );
verify( $store->release_worker( $new_worker ) === true && $store->release_worker( $new_worker ) === false, 'worker release ownership checked' );
verify( $store->renew_job( $async, $claim2['lease_owner'], $new_worker ) === false, 'released worker cannot renew a still-owned async job' );

$wpdb->query( 'SET autocommit=0' );
try { verify( is_wp_error( $store->acquire_worker() ), 'disabled autocommit refused' ); }
finally { $wpdb->query( 'ROLLBACK' ); $wpdb->query( 'SET autocommit=1' ); }
echo "Lease checks passed: $checks\n";
