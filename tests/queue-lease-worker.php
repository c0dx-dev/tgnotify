<?php
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) {
    exit( 1 );
}
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
require __DIR__ . '/../tgnotify/includes/queue-schema.php';
require __DIR__ . '/../tgnotify/includes/queue-store.php';
add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline', 'Test is offline' ) );
$store = C0DX_TGNotify_Queue_Store::open();
if ( is_wp_error( $store ) ) { throw new RuntimeException( $store->get_error_code() ); }
[$script, $dir, $i, $action, $value] = $argv;
$armed = true;
add_filter( 'query', static function ( $sql ) use ( $dir, $i, &$armed ) {
    if ( $armed && preg_match( '/^UPDATE .*tgnotify_queue/i', $sql ) ) {
        $armed = false;
        file_put_contents( $dir . '/' . $i . '.ready', '1' );
        $deadline = microtime( true ) + 15;
        while ( ! file_exists( $dir . '/go' ) ) {
            if ( microtime( true ) > $deadline ) { throw new RuntimeException( 'Barrier timeout' ); }
            usleep( 10000 );
        }
    }
    return $sql;
} );
$result = 'worker' === $action ? $store->acquire_worker() : $store->claim( $value, 'sync' );
echo json_encode( is_wp_error( $result ) ? [ 'error' => $result->get_error_code() ] : $result, JSON_THROW_ON_ERROR );
