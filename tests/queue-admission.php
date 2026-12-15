<?php
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) {
    exit( 1 );
}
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
function has_error( $r, string $code ): bool {
    return is_wp_error( $r ) && $r->get_error_code() === 'tgnotify_queue_' . $code;
}
function submit( string $key, string $text = 'Sample', array $chats = [ '101' ], string $mode = 'async' ) {
    global $store;
    return $store->admit( hash( 'sha256', $key ), 'cf7', 'submission', $mode, $text, 'HTML', $chats, str_repeat( 'a', 64 ) );
}
global $wpdb;
$store = C0DX_TGNotify_Queue_Store::open();
verify( $store instanceof C0DX_TGNotify_Queue_Store, 'open validated schema' );
$table = C0DX_TGNotify_Queue_Schema::table_name();
$wpdb->suppress_errors( true );
// Disposable test DB; clear fixtures from the schema suite.
verify( false !== $wpdb->query( "DELETE FROM $table" ), 'clear test fixtures' );

$r = submit( 'first', 'Тест 😀', [ '101', '-1001234567890', '@sample_channel', '101' ] );
verify( is_array( $r ) && $r['created'] && ctype_digit( $r['id'] ), 'register new event' );
$row = $wpdb->get_row( "SELECT * FROM $table WHERE active_slot=1", ARRAY_A );
$payload = json_decode( $row['payload'], true, 512, JSON_THROW_ON_ERROR );
verify( $payload['text'] === 'Тест 😀' && $payload['parse_mode'] === 'HTML' && $payload['version'] === 1, 'message snapshot' );
verify( array_column( $payload['recipients'], 'chat_id' ) === [ '101', '-1001234567890', '@sample_channel' ], 'unique recipients retained' );
verify( array_column( $payload['recipients'], 'attempts' ) === [ 0, 0, 0 ] && array_column( $payload['recipients'], 'state' ) === [ 'pending', 'pending', 'pending' ], 'independent initial delivery state' );
verify( $row['state'] === 'pending' && (int) $row['expires_at'] - (int) $row['created_at'] === 21600 && $row['next_attempt_at'] === $row['created_at'], 'initial state and database clock TTL' );
$dup = submit( 'first', 'Changed', [ '202' ], 'sync' );
verify( $dup === [ 'id' => $r['id'], 'created' => false ], 'duplicate event returns original identity' );
verify( $row === $wpdb->get_row( "SELECT * FROM $table WHERE active_slot=1", ARRAY_A ), 'duplicate preserves original row' );
verify( has_error( $store->admit( hash( 'sha256', 'first' ), 'test', 'test', 'sync', 'Sample', 'HTML', [ '101' ], str_repeat( 'a', 64 ) ), 'event_conflict' ), 'cross-source event key collision rejected' );
$r2 = submit( 'second', 'Тест 😀', [ '101' ], 'sync' );
verify( $r2['created'] && $r2['id'] !== $r['id'], 'same text distinct event and sync mode' );
$wc = $store->admit( hash( 'sha256', 'wc' ), 'wc', 'new', 'async', 'Order', 'MarkdownV2', [ '101' ], str_repeat( 'a', 64 ),
    [ 'order_id' => 42, 'to_status' => 'pending' ] );
verify( is_array( $wc ) && $wc['created'], 'WC minimal context accepted' );
$ctx = json_decode( $wpdb->get_var( "SELECT payload FROM $table WHERE source='wc'" ), true )['context'];
verify( $ctx === [ 'order_id' => 42, 'from_status' => null, 'to_status' => 'pending' ], 'WC context normalized' );
$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
verify( has_error( submit( 'empty', '' ), 'invalid_message' ), 'empty message rejected' );
verify( has_error( submit( 'bad-utf8', "\xFF" ), 'invalid_message' ), 'invalid UTF-8 rejected' );
verify( has_error( submit( 'no-chats', 'Sample', [] ), 'no_recipients' ), 'empty recipient list rejected' );
verify( has_error( submit( 'bad-chat', 'Sample', [ '101', 'invalid' ] ), 'invalid_recipient' ), 'invalid recipient rejects entire job' );
verify( has_error( submit( 'large', str_repeat( 'a', 65537 ) ), 'payload_limit' ), 'oversized raw text rejected' );
verify( has_error( submit( 'large-json', str_repeat( '😀', 6000 ) ), 'payload_limit' ), 'serialized byte limit checked' );
verify( has_error( submit( 'large-recipients', 'Sample', array_map( 'strval', range( 1, 1500 ) ) ), 'payload_limit' ), 'recipient-state size included in limit' );
verify( has_error( $store->admit( 'bad', 'cf7', 'submission', 'async', 'Sample', 'HTML', [ '101' ], str_repeat( 'a', 64 ) ), 'invalid_event' ), 'invalid key rejected' );
verify( has_error( $store->admit( hash( 'sha256', 'context' ), 'cf7', 'submission', 'async', 'Sample', 'HTML', [ '101' ], str_repeat( 'a', 64 ), [ 'unexpected' => 'value' ] ), 'invalid_context' ), 'unrecognized context rejected' );
verify( $count === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ), 'invalid submissions do not create rows' );

// Exact serialized size boundary with an ASCII message.
$minimal = json_encode( [ 'version' => 1, 'fingerprint' => str_repeat( 'a', 64 ), 'text' => '', 'parse_mode' => 'HTML', 'recipients' => [
    [ 'chat_id' => '101', 'state' => 'pending', 'attempts' => 0, 'next_attempt_at' => null ],
], 'context' => [] ], JSON_UNESCAPED_SLASHES );
$limit_text = str_repeat( 'x', C0DX_TGNotify_Queue_Store::MAX_PAYLOAD_BYTES - strlen( $minimal ) - C0DX_TGNotify_Queue_Store::RECIPIENT_RESERVE - C0DX_TGNotify_Queue_Store::SNAPSHOT_RESERVE );
verify( submit( 'at-limit', $limit_text )['created'], 'exact admission budget including reserved checkpoint bytes accepted' );
verify( has_error( submit( 'over-limit', $limit_text . 'x' ), 'payload_limit' ), 'one byte above limit rejected' );

$wpdb->query( 'SET autocommit=0' );
try {
    verify( has_error( submit( 'disabled-autocommit' ), 'transaction' ), 'disabled autocommit refused' );
} finally {
    $wpdb->query( 'ROLLBACK' );
    $wpdb->query( 'SET autocommit=1' );
}

// Force a real SQL INSERT failure after the reads have succeeded.
$invalid_insert = static function ( $sql ) {
    return preg_match( '/^INSERT INTO .*tgnotify_queue/i', $sql )
        ? preg_replace( '/event_key/', 'invalid_fixture_column', $sql, 1 ) : $sql;
};
add_filter( 'query', $invalid_insert );
$before_failure = $wpdb->get_results( "SELECT * FROM $table ORDER BY id", ARRAY_A );
$wpdb->suppress_errors( false );
try {
    $failed = submit( 'insert-failure' );
    verify( has_error( $failed, 'database' ), 'failed INSERT never reported as accepted' );
    verify( $wpdb->suppress_errors( true ) === false, 'error suppression restored after failed INSERT' );
} finally {
    remove_filter( 'query', $invalid_insert );
    $wpdb->suppress_errors( true );
}
verify( $before_failure === $wpdb->get_results( "SELECT * FROM $table ORDER BY id", ARRAY_A ), 'failed INSERT preserves all jobs' );

// Table absent, no implicit recreation.
$backup = $table . '_admission_backup';
verify( false !== $wpdb->query( "RENAME TABLE $table TO $backup" ), 'prepare missing store fixture' );
verify( has_error( submit( 'missing' ), 'database' ), 'database error not accepted' );
verify( false !== $wpdb->query( "RENAME TABLE $backup TO $table" ), 'restore store fixture' );

$prefix = $wpdb->prefix;
$wpdb->set_prefix( 'other_' );
try {
    verify( has_error( submit( 'wrong-site' ), 'site_changed' ), 'store cannot write after site context changes' );
} finally {
    $wpdb->set_prefix( $prefix );
}

// Parallel writers have independent PHP processes and database connections.
function race( string $key1, string $key2 ): array {
    $dir = sys_get_temp_dir() . '/tgnotify-race-' . bin2hex( random_bytes( 8 ) );
    mkdir( $dir, 0700 );
    $children = [];
    try {
        foreach ( [ $key1, $key2 ] as $i => $key ) {
            $p = proc_open( [ PHP_BINARY, __DIR__ . '/queue-admission-worker.php', $dir, (string) $i, $key ],
                [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $dir . '/' . $i . '.out', 'w' ], 2 => [ 'file', $dir . '/' . $i . '.err', 'w' ] ], $pipes );
            if ( ! is_resource( $p ) ) { throw new RuntimeException( 'Could not start worker' ); }
            fclose( $pipes[0] );
            $children[$i] = $p;
        }
        $deadline = microtime( true ) + 20;
        while ( ! file_exists( $dir . '/0.ready' ) || ! file_exists( $dir . '/1.ready' ) ) {
            if ( microtime( true ) > $deadline ) { throw new RuntimeException( 'Writers did not reach barrier' ); }
            usleep( 10000 );
        }
        file_put_contents( $dir . '/go', '1' );
        $results = [];
        foreach ( $children as $i => $p ) {
            $exit = proc_close( $p );
            unset( $children[$i] );
            if ( 0 !== $exit ) { throw new RuntimeException( 'Writer failed: ' . file_get_contents( $dir . '/' . $i . '.err' ) ); }
            $results[] = json_decode( file_get_contents( $dir . '/' . $i . '.out' ), true, 512, JSON_THROW_ON_ERROR );
        }
        return $results;
    } finally {
        foreach ( $children as $p ) { proc_terminate( $p ); proc_close( $p ); }
        foreach ( glob( $dir . '/*' ) as $file ) { unlink( $file ); }
        rmdir( $dir );
    }
}

$race = race( 'parallel-a', 'parallel-b' );
verify( $race[0]['created'] === true && $race[1]['created'] === true && $race[0]['id'] !== $race[1]['id'], 'parallel different events both accepted after slot collision' );
$race = race( 'parallel-same', 'parallel-same' );
verify( $race[0]['id'] === $race[1]['id'] && $race[0]['created'] !== $race[1]['created'], 'parallel same event registered exactly once' );

$occupied = (int) $wpdb->get_var( "SELECT COUNT(active_slot) FROM $table" );
for ( $i = $occupied; $i < C0DX_TGNotify_Queue_Store::CAPACITY - 1; ++$i ) {
    $fill = submit( 'fill-' . $i );
    if ( ! is_array( $fill ) || ! $fill['created'] ) { throw new RuntimeException( 'Fill failed' ); }
}
verify( (int) $wpdb->get_var( "SELECT COUNT(active_slot) FROM $table" ) === 199, 'one free slot before capacity race' );
$race = race( 'last-a', 'last-b' );
$created = count( array_filter( $race, static fn( $v ) => ( $v['created'] ?? false ) === true ) );
$full = count( array_filter( $race, static fn( $v ) => ( $v['error'] ?? '' ) === 'tgnotify_queue_full' ) );
verify( 1 === $created && 1 === $full, 'parallel last-slot admission: one accepted, one rejected' );
verify( (int) $wpdb->get_var( "SELECT COUNT(active_slot) FROM $table" ) === 200, 'strict capacity under concurrency' );
verify( has_error( submit( 'overflow' ), 'full' ), '201st event rejected' );
verify( submit( 'first' ) === [ 'id' => $r['id'], 'created' => false ], 'duplicate recognized even when full' );
$wpdb->update( $table, [ 'active_slot' => null, 'payload' => null, 'state' => 'terminal' ], [ 'id' => $r['id'] ] );
verify( submit( 'first' ) === [ 'id' => $r['id'], 'created' => false ], 'terminal event still deduplicated' );
verify( submit( 'after-release' )['created'], 'freed slot reused without deleting existing rows' );
verify( (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) === 201, 'terminal metadata retained separately from active capacity' );
echo "Admission checks passed: $checks\n";
