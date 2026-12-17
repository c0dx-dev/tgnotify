<?php
// Real WordPress admin action, queue and formatter; external Telegram HTTP intercepted.
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once WP_PLUGIN_DIR . '/tgnotify/tgnotify.php';
$checks = 0;
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
    echo "PASS: $label\n";
}
wp_set_current_user( (int) get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] )[0] );
$plugin = new C0DX_TGNotify();
verify( C0DX_TGNotify_Queue_Lifecycle::prepare() instanceof C0DX_TGNotify_Queue_Store, 'queue prepared' );
update_option( 'tgnotify_bot_token', '123456:FakeSecret' );
update_option( 'tgnotify_chat_recipients', C0DX_TGNotify_Recipient_Routing::saved_book( [
    ['id'=>'101','label'=>'Woo','wc'=>true,'cf7'=>false],
    ['id'=>'202','label'=>'CF7','wc'=>false,'cf7'=>true],
    ['id'=>'303','label'=>'Neither','wc'=>false,'cf7'=>false],
] ) );
update_option( 'tgnotify_event_sources_v1', ['wc_new'=>false,'wc_status'=>false,'cf7'=>false] );
update_option( 'tgnotify_order_template', '<b>Saved order</b> {order_id}' );
update_option( 'tgnotify_cf7_template', '{form_title}|{all_fields}' );
$requests = [];
$responses = [];
add_filter( 'pre_http_request', static function( $pre, $args, $url ) use ( &$requests, &$responses ) {
    if ( ! str_starts_with( $url, 'https://api.telegram.org/' ) ) { return new WP_Error( 'offline', 'Fixture offline' ); }
    $requests[] = json_decode( $args['body'], true, 32, JSON_THROW_ON_ERROR );
    return array_shift( $responses ) ?? ['response'=>['code'=>200],'body'=>'{"ok":true,"result":{"message_id":1}}','headers'=>[]];
}, PHP_INT_MAX, 3 );
$action = static function( array $fields ) use ( $plugin ) {
    $_REQUEST = $_POST = wp_slash( ['tgnotify_test_nonce'=>wp_create_nonce( 'tgnotify_test' )] + $fields );
    $redirect = static function() { throw new RuntimeException( 'fixture_redirect' ); };
    add_filter( 'wp_redirect', $redirect );
    try { $plugin->handle_test_message(); }
    catch ( RuntimeException $e ) { if ( 'fixture_redirect' !== $e->getMessage() ) { throw $e; } }
    finally { remove_filter( 'wp_redirect', $redirect ); }
    return get_transient( 'tgnotify_delivery_notice_v1' );
};
global $wpdb;
$table = C0DX_TGNotify_Queue_Schema::table_name();
$jobs = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE source='test' AND kind='test'" );
$last = static fn() => $wpdb->get_row( "SELECT * FROM $table WHERE source='test' AND kind='test' ORDER BY id DESC LIMIT 1", ARRAY_A );

update_option( 'tgnotify_send_async', false );
update_option( 'tgnotify_parse_mode', 'MarkdownV2' );
$notice = $action( ['tgnotify_test_message'=>"<b>A</b>\r\nB &amp; C<br />D",'tgnotify_test_parse_mode'=>'HTML'] );
verify( $notice['type'] === 'success' && array_column( $requests, 'chat_id' ) === ['101','202'] &&
    $requests[0]['text'] === "<b>A</b>\nB &amp; C\nD" && $requests[0]['parse_mode'] === 'HTML', 'HTML test preserves markup and multiline, uses saved recipient union' );
verify( get_option( 'tgnotify_parse_mode' ) === 'MarkdownV2' && $last()['payload'] === null, 'local format does not change settings, terminal payload scrubbed' );

$requests = [];
update_option( 'tgnotify_parse_mode', 'HTML' );
update_option( 'tgnotify_send_async', true );
$markdown = "*Bold*\nA\\_B\\! 😀";
$notice = $action( ['tgnotify_test_message'=>$markdown,'tgnotify_test_parse_mode'=>'MarkdownV2'] );
$row = $last();
$payload = json_decode( $row['payload'] ?? '', true );
verify( $notice['type'] === 'success' && !$requests && 'pending' === $row['state'] &&
    $payload['text'] === $markdown && $payload['parse_mode'] === 'MarkdownV2', 'background job snapshots the selected local format and exact Markdown source' );
verify( get_option( 'tgnotify_parse_mode' ) === 'HTML' && get_option( 'tgnotify_send_async' ), 'saved global settings unchanged on enqueue' );
do_action( C0DX_TGNotify_Queue_Cron::HOOK );
verify( array_column( $requests, 'chat_id' ) === ['101','202'] &&
    $requests[0]['text'] === $markdown && $requests[0]['parse_mode'] === 'MarkdownV2' &&
    $last()['payload'] === null, 'worker uses job format, not saved global HTML' );

foreach ( [false,true] as $async ) {
    update_option( 'tgnotify_send_async', $async );
    foreach ( ['HTML','MarkdownV2'] as $mode ) {
        // Count visible Unicode code points, not source markup or escape characters.
        foreach ( [4095,4096,4097] as $length ) {
            $requests = [];
            $before = $jobs();
            $text = 'HTML' === $mode ? '<b>' . str_repeat( 'я', $length ) . '</b>' : '*' . str_repeat( '\\!', $length ) . '*';
            $notice = $action( ['tgnotify_test_message'=>$text,'tgnotify_test_parse_mode'=>$mode] );
            $label = "$mode $length " . ( $async ? 'background' : 'sync' );
            if ( 4097 === $length ) {
                verify( $notice['type'] === 'error' && !$requests && $jobs() === $before &&
                    get_option( 'tgnotify_delivery_error_v1' )['reason'] === 'message_too_long', "$label locally refused before admission or HTTP" );
                continue;
            }
            if ( $async ) {
                verify( !$requests && $last()['state'] === 'pending', "$label queued without inline HTTP" );
                do_action( C0DX_TGNotify_Queue_Cron::HOOK );
            }
            verify( $notice['type'] === 'success' && $jobs() === $before + 1 &&
                array_column( $requests, 'chat_id' ) === ['101','202'] && $requests[0]['text'] === $text &&
                $requests[0]['parse_mode'] === $mode && $last()['payload'] === null, "$label accepted and delivered through fixture" );
        }
    }
}

update_option( 'tgnotify_send_async', false );
update_option( 'tgnotify_parse_mode', 'HTML' );
$requests = [];
$before = $jobs();
foreach ( [[], ['tgnotify_test_message'=>''], ['tgnotify_test_message'=>'  '],
    ['tgnotify_test_message'=>['bad']], ['tgnotify_test_message'=>"A\0B"],
    ['tgnotify_test_message'=>'Sample','tgnotify_test_parse_mode'=>['HTML']],
    ['tgnotify_test_message'=>'Sample','tgnotify_test_parse_mode'=>'bad']] as $fields ) {
    verify( $action( $fields )['type'] === 'error' && !$requests && $jobs() === $before, 'malformed test rejected without admission or HTTP' );
}
$filter = static fn( $text ) => str_repeat( 'x', 4097 );
add_filter( 'tgnotify_final_message', $filter );
$notice = $action( ['tgnotify_test_message'=>'Short','tgnotify_test_parse_mode'=>'HTML'] );
remove_filter( 'tgnotify_final_message', $filter );
verify( $notice['type'] === 'error' && !$requests && $jobs() === $before, 'final filter cannot bypass existing size guard' );

$complex = '[label](https://example.test/' . str_repeat( 'a', 5000 ) . ')';
$responses = array_fill( 0, 2, ['response'=>['code'=>400],'body'=>'{"ok":false,"error_code":400,"description":"Bad Request: message is too long"}','headers'=>[]] );
$notice = $action( ['tgnotify_test_message'=>$complex,'tgnotify_test_parse_mode'=>'MarkdownV2'] );
verify( $notice['type'] === 'error' && count( $requests ) === 2 &&
    get_option( 'tgnotify_delivery_error_v1' )['reason'] === 'message_too_long', 'complex source delegated to API, normalized refusal retained' );

$requests = [];
$notice = $action( ['tgnotify_test_message'=>'<b>Default</b>'] );
verify( $notice['type'] === 'success' && $requests[0]['parse_mode'] === 'HTML', 'omitted local mode falls back to saved format' );
$requests = [];
$send = new ReflectionMethod( $plugin, 'send_message_to_configured_chats' );
if ( PHP_VERSION_ID < 80100 ) { $send->setAccessible( true ); }
$result = $send->invoke( $plugin, '<b>Ordinary CF7 route</b>', [], 'cf7', 'test' );
verify( !is_wp_error( $result ) && array_column( $requests, 'chat_id' ) === ['202'] &&
    $requests[0]['parse_mode'] === 'HTML', 'other producer retains saved format and its source-specific routing' );
$requests = [];
$result = $send->invoke( $plugin, 'Sample', [], 'cf7', 'test', null, 'MarkdownV2' );
verify( is_wp_error( $result ) && !$requests, 'local override cannot be used for other producers' );
verify( get_option( 'tgnotify_order_template' ) === '<b>Saved order</b> {order_id}' &&
    get_option( 'tgnotify_cf7_template' ) === '{form_title}|{all_fields}' &&
    get_option( 'tgnotify_event_sources_v1' ) === ['wc_new'=>false,'wc_status'=>false,'cf7'=>false] &&
    get_option( 'tgnotify_parse_mode' ) === 'HTML', 'saved templates, global format and sources unaffected' );
echo "Arbitrary test message checks passed: $checks\n";
