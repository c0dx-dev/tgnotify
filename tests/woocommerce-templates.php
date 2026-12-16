<?php
// Exercise only the affected WooCommerce template rendering on real order CRUD.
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

// Real order rendering, with transport intercepted.
sources( true, true, false );
add_filter( 'wc_order_statuses', static function( $statuses ) {
    $statuses['wc-processing'] = 'Localized & processing';
    return $statuses;
} );
$sample = new WC_Order();
$sample->set_created_via( 'admin' );
$sample->set_currency( 'USD' );
$sample->set_status( 'pending' );
$sample->set_customer_note( "Call <b> & {status}\nSecond line" );
update_option( 'tgnotify_order_template', '{event_title}|{status}|{from_status}|{to_status}|{customer_note}' );
$sample->save();
verify( count( $requests ) === 1 && $requests[0]['text'] === 'New order|Pending payment||pending|Call &lt;b&gt; &amp; {status}' . "\nSecond line", 'new event title, status label, escaped multiline note, no recursive replacement' );
$sample->update_status( 'processing' );
verify( count( $requests ) === 2 && $requests[1]['text'] === 'Order status changed|Localized &amp; processing|pending|processing|Call &lt;b&gt; &amp; {status}' . "\nSecond line", 'status event uses WC API label and legacy raw codes' );
verify( get_option( 'tgnotify_order_template' ) === '{event_title}|{status}|{from_status}|{to_status}|{customer_note}', 'template never rewritten' );
update_option( 'tgnotify_order_template', '{order_id}|{from_status}|{to_status}' );
$legacy = make_order();
$legacy->update_status( 'processing' );
verify( $requests[2]['text'] === $legacy->get_id() . '||pending' && $requests[3]['text'] === $legacy->get_id() . '|pending|processing', 'legacy template byte-compatible' );
update_option( 'tgnotify_order_template', '' );
$default = make_order();
$default->update_status( 'processing' );
verify( str_starts_with( $requests[4]['text'], '<b>New order #' . $default->get_id() . '</b>' ) &&
    str_starts_with( $requests[5]['text'], '<b>Order status changed #' . $default->get_id() . '</b>' ) &&
    str_contains( $requests[5]['text'], 'Status: Localized &amp; processing' ), 'default differentiates creation and status change' );
update_option( 'tgnotify_parse_mode', 'MarkdownV2' );
update_option( 'tgnotify_order_template', '{event_title} {status} {customer_note}' );
$markdown = new WC_Order();
$markdown->set_created_via( 'admin' );
$markdown->set_currency( 'USD' );
$markdown->set_status( 'processing' );
$markdown->set_customer_note( 'A_B! {status}' );
$markdown->save();
verify( $requests[6]['parse_mode'] === 'MarkdownV2' && $requests[6]['text'] === 'New order Localized & processing A\_B\! \{status\}', 'MarkdownV2 escapes note and preserves literal placeholder text' );
echo "WooCommerce template checks passed: $checks\n";
