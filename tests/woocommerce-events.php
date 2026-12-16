<?php
// Exercise only the affected WooCommerce event gates on real order CRUD.
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once WP_PLUGIN_DIR . '/tgnotify/tgnotify.php';
use Automattic\WooCommerce\Utilities\OrderUtil;
$checks = 0;
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
    echo "PASS: $label\n";
}
verify( defined( 'WC_VERSION' ) && WC_VERSION === getenv( 'TGNOTIFY_WC_VERSION' ), 'pinned WooCommerce loaded' );
verify( OrderUtil::custom_orders_table_usage_is_enabled(), 'actual HPOS active' );
$plugin = new C0DX_TGNotify();
verify( C0DX_TGNotify_Queue_Lifecycle::prepare() instanceof C0DX_TGNotify_Queue_Store, 'queue available for real events' );
update_option( 'tgnotify_bot_token', '123456:FakeSecret' );
update_option( 'tgnotify_chat_recipients', C0DX_TGNotify_Recipient_Routing::saved_book( [
    [ 'id' => '101', 'label' => 'WC', 'wc' => true, 'cf7' => false ],
    [ 'id' => '202', 'label' => 'CF7', 'wc' => false, 'cf7' => true ],
] ) );
update_option( 'tgnotify_send_async', false );
update_option( 'tgnotify_parse_mode', 'HTML' );
update_option( 'tgnotify_order_template', '{order_id}|{from_status}|{to_status}' );
$requests = [];
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'pre_http_request', static function( $pre, $args, $url ) use ( &$requests ) {
    if ( ! str_starts_with( $url, 'https://api.telegram.org/' ) ) { return new WP_Error( 'offline', 'Fixture offline' ); }
    $requests[] = json_decode( $args['body'], true, 32, JSON_THROW_ON_ERROR );
    return [ 'response' => [ 'code' => 200 ], 'body' => '{"ok":true,"result":{"message_id":1}}', 'headers' => [] ];
}, PHP_INT_MAX, 3 );
function sources( bool $new, bool $status, bool $cf7 ): void {
    update_option( 'tgnotify_event_sources_v1', [ 'wc_new' => $new, 'wc_status' => $status, 'cf7' => $cf7 ] );
}
function event_count( string $kind ): int {
    global $wpdb;
    $table = C0DX_TGNotify_Queue_Schema::table_name();
    return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE source='wc' AND kind=%s", $kind ) );
}
function make_order( string $status = 'pending', string $via = 'admin' ): WC_Order {
    $order = new WC_Order();
    $order->set_created_via( $via );
    $order->set_currency( 'USD' );
    $order->set_status( $status );
    $order->set_billing_first_name( 'Sample' );
    $order->set_billing_email( 'customer@example.test' );
    $order->save();
    return $order;
}
foreach ( [ [false,false], [true,false], [false,true], [true,true] ] as [$new,$status] ) {
    // Alternate CF7 to ensure it has no effect on order delivery.
    sources( $new, $status, ! $status );
    $before = [ event_count( 'new' ), event_count( 'status' ), count( $requests ) ];
    $label = sprintf( 'new=%d status=%d', $new, $status );
    $order = make_order();
    verify( event_count( 'new' ) === $before[0] + (int) $new && event_count( 'status' ) === $before[1],
        "$label: initial creation is only a new-order event" );
    $order->update_status( 'processing' );
    verify( event_count( 'status' ) === $before[1] + (int) $status && event_count( 'new' ) === $before[0] + (int) $new,
        "$label: subsequent status is independent" );
    $order->save();
    do_action( 'woocommerce_order_status_changed', $order->get_id(), 'pending', 'processing', $order );
    verify( count( $requests ) === $before[2] + (int) $new + (int) $status,
        "$label: no duplicate after unchanged save or replay" );
}
sources( false, true, false );
$before = [ event_count( 'new' ), event_count( 'status' ) ];
$draft = make_order( 'checkout-draft', 'store-api' );
$draft->update_status( 'pending' );
verify( event_count( 'new' ) === $before[0] && event_count( 'status' ) === $before[1],
    'status-only mode does not turn checkout-draft exit into a status event' );
$draft->update_status( 'processing' );
verify( event_count( 'status' ) === $before[1] + 1, 'status after draft placement still delivered' );
verify( array_unique( array_column( $requests, 'chat_id' ) ) === [ '101' ], 'only WC recipients received events' );

sources( true, false, false );
update_option( 'tgnotify_send_async', true );
$before = event_count( 'new' );
$count = count( $requests );
$pending = make_order();
verify( event_count( 'new' ) === $before + 1 && count( $requests ) === $count, 'background order accepted before sending' );
global $wpdb;
$table = C0DX_TGNotify_Queue_Schema::table_name();
$key = hash( 'sha256', 'tgnotify:wc:new:' . $pending->get_id() );
$row = $wpdb->get_row( $wpdb->prepare( "SELECT state,payload FROM $table WHERE event_key=%s", $key ), ARRAY_A );
sources( false, false, false );
verify( is_array( $row ) && 'pending' === $row['state'] &&
    $row === $wpdb->get_row( $wpdb->prepare( "SELECT state,payload FROM $table WHERE event_key=%s", $key ), ARRAY_A ),
    'disabling a source leaves previously accepted job intact' );
make_order();
verify( event_count( 'new' ) === $before + 1, 'disabled source blocks only new jobs' );
echo "WooCommerce source checks passed: $checks\n";
