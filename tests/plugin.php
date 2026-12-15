<?php
error_reporting( E_ALL );
set_error_handler( static function ( $severity, $message, $file, $line ) {
    if ( error_reporting() & $severity ) {
        throw new ErrorException( $message, 0, $severity, $file, $line );
    }
    return false;
} );
require __DIR__ . '/wp-stubs.php';
$plugin_dir = getenv( 'TGNOTIFY_TEST_PLUGIN_DIR' ) ?: __DIR__ . '/../tgnotify';
require $plugin_dir . '/tgnotify.php';

$checks = 0;
function expect( $condition, string $message ): void {
    global $checks;
    if ( ! $condition ) { throw new RuntimeException( $message ); }
    ++$checks;
}
function reset_state(): void {
    $GLOBALS['options'] = [
        'tgnotify_bot_token' => 'TEST:FAKE',
        'tgnotify_chat_recipients' => [ [ 'id' => '101', 'label' => 'Sample' ] ],
    ];
    foreach ( [ 'transients', 'scheduled', 'requests', 'responses', 'filters', 'settings', 'nonce_checks' ] as $key ) {
        $GLOBALS[$key] = [];
    }
    $GLOBALS['allowed'] = $GLOBALS['valid_nonce'] = true;
    $GLOBALS['redirect'] = '';
    $_POST = [];
    if ( class_exists( 'WC_Order' ) ) { $GLOBALS['order'] = new WC_Order(); }
    if ( class_exists( 'WPCF7_Submission' ) ) {
        WPCF7_Submission::$instance = new WPCF7_Submission();
        WPCF7_Submission::$instance->data = [ 'name' => 'Sample & Co', 'choice' => [ 'A', 'B' ], '_internal' => 'hidden' ];
    }
}
function invoke( string $name, ...$args ) {
    global $plugin;
    $method = new ReflectionMethod( $plugin, $name );
    if ( PHP_VERSION_ID < 80100 ) { $method->setAccessible( true ); }
    return $method->invoke( $plugin, ...$args );
}
function body( int $index = 0 ): array { return $GLOBALS['requests'][$index]['body']; }
function stop_at( string $expected, callable $call ): void {
    try { $call(); } catch ( Test_Admin_Stop $error ) {
        expect( $error->getMessage() === $expected, 'admin action stopped at ' . $expected );
        return;
    }
    throw new RuntimeException( 'admin action did not stop at ' . $expected );
}
reset_state();
$plugin = new C0DX_TGNotify();
foreach ( [
    'wpcf7_mail_sent' => [ 'on_cf7_mail_sent', 1 ],
    'woocommerce_order_status_changed' => [ 'on_order_status_changed', 4 ],
    'tgnotify_send_queued_messages' => [ 'process_message_queue', 1 ],
    'admin_post_tgnotify_save_test_message' => [ 'handle_test_message', 1 ],
    'admin_post_tgnotify_clear_queue' => [ 'handle_clear_queue', 1 ],
    'admin_post_tgnotify_send_test_order' => [ 'handle_send_test_order', 1 ],
    'admin_post_tgnotify_send_test_cf7' => [ 'handle_send_test_cf7', 1 ],
] as $hook => [$method, $accepted] ) {
    $entry = $GLOBALS['hooks'][$hook][0] ?? null;
    expect( $entry === [ [ $plugin, $method ], 10, $accepted ], 'registered hook ' . $hook );
}
expect( isset( $GLOBALS['hooks']['woocommerce_new_order'] ) === function_exists( 'wc_get_order' ), 'optional WooCommerce hook' );
expect( isset( $GLOBALS['hooks']['plugins_loaded'], $GLOBALS['hooks']['before_woocommerce_init'] ), 'bootstrap hooks' );
expect( isset( $GLOBALS['registered_filters']['plugin_action_links_tgnotify/tgnotify.php'] ), 'plugin action links' );
$plugin->load_textdomain();
expect( $GLOBALS['language_args'] === [ 'tgnotify', false, 'tgnotify/languages' ], 'language path' );
expect( str_contains( invoke( 'get_about_content' ), 'Telegram' ), 'bundled help' );

$GLOBALS['allowed'] = false;
$plugin->register_settings();
expect( $GLOBALS['settings'] === [], 'settings capability' );
$GLOBALS['allowed'] = true;
$plugin->register_settings();
foreach ( [ 'bot_token', 'chat_ids', 'chat_recipients', 'parse_mode', 'send_async', 'enable_wc_notifications', 'enable_cf7_notifications', 'cf7_enabled_forms', 'order_template', 'cf7_template', 'last_error' ] as $name ) {
    expect( ($GLOBALS['settings']['tgnotify_' . $name][0] ?? '') === 'tgnotify_settings', 'registered option ' . $name );
}
expect( $plugin->sanitize_bot_token( '__TGNOTIFY_KEEP_EXISTING__' ) === 'TEST:FAKE', 'keep existing token' );
expect( $plugin->sanitize_bot_token( ' 123:Ab-c_! ' ) === '123:Ab-c_', 'token normalization' );
expect( $plugin->sanitize_chat_ids( "101, -1001234567890; @sample_channel\n101\ninvalid" ) === "101\n-1001234567890\n@sample_channel", 'chat normalization' );
$rows = $plugin->sanitize_chat_recipients( [
    [ 'id' => '101', 'label' => '<b>Sample</b>' ],
    [ 'id' => '101', 'label' => 'Duplicate' ],
    [ 'id' => 'bad', 'label' => 'Invalid' ],
    [ 'id' => '-1001234567890', 'label' => 'Group' ],
] );
expect( $rows === [ [ 'id' => '101', 'label' => 'Sample' ], [ 'id' => '-1001234567890', 'label' => 'Group' ] ], 'named recipients' );
expect( get_option( 'tgnotify_chat_ids' ) === "101\n-1001234567890", 'recipient compatibility option' );
$GLOBALS['options']['tgnotify_chat_recipients'] = $rows;
expect( invoke( 'get_configured_chat_ids' ) === [ '101', '-1001234567890' ], 'effective recipients' );
$GLOBALS['options']['tgnotify_chat_recipients'] = [];
expect( invoke( 'get_configured_chat_ids' ) === [ '101', '-1001234567890' ], 'legacy list fallback' );
expect( $plugin->sanitize_parse_mode( 'markdownv2' ) === 'MarkdownV2', 'MarkdownV2 mode' );
expect( $plugin->sanitize_parse_mode( 'other' ) === 'HTML', 'default parse mode' );
expect( $plugin->sanitize_cf7_form_ids( [ '7', '8', '7', 'bad' ] ) === "7\n8", 'form selection normalization' );
expect( invoke( 'prepare_text_for_parse_mode', 'A & B', 'HTML' ) === 'A &amp; B', 'HTML field escaping' );
expect( invoke( 'prepare_text_for_parse_mode', 'A_B!', 'MarkdownV2' ) === 'A\_B\!', 'MarkdownV2 field escaping' );
expect( invoke( 'prepare_url_for_parse_mode', 'https://example.test/a-b', 'MarkdownV2' ) === 'https://example\.test/a\-b', 'MarkdownV2 URL escaping' );

reset_state();
$result = invoke( 'send_message_to_configured_chats', 'Sample' );
expect( $result === [ 'sent' => 1 ], 'synchronous result' );
expect( body() === [ 'chat_id' => '101', 'text' => 'Sample', 'parse_mode' => 'HTML', 'disable_web_page_preview' => true ], 'Telegram payload' );
expect( $GLOBALS['requests'][0]['args']['blocking'] === true && $GLOBALS['requests'][0]['args']['timeout'] === 15, 'HTTP settings' );
expect( $GLOBALS['requests'][0]['url'] === 'https://api.telegram.org/botTEST%3AFAKE/sendMessage', 'Telegram endpoint' );
$GLOBALS['options']['tgnotify_bot_token'] = '';
expect( invoke( 'do_send', [ '101' ], 'Sample', 'HTML' )->get_error_code() === 'tgnotify_no_token', 'missing token' );
$GLOBALS['options']['tgnotify_chat_recipients'] = [];
expect( invoke( 'send_message_to_configured_chats', 'Sample' )->get_error_code() === 'tgnotify_no_chat', 'missing recipient' );
expect( count( $GLOBALS['requests'] ) === 1, 'no request for missing settings' );

reset_state();
$GLOBALS['responses'] = [ [ 'code' => 200, 'body' => '{"ok":true}' ], [ 'code' => 403, 'body' => '{"ok":false,"description":"Forbidden"}' ] ];
$result = invoke( 'do_send', [ '101', '202' ], 'Sample', 'HTML' );
expect( is_wp_error( $result ) && $result->get_error_data() === [ 'failed_chats' => [ '202' ], 'sent' => 1 ], 'partial result' );
foreach ( [ new WP_Error( 'timeout', 'Synthetic timeout' ), [ 'code' => 200, 'body' => 'invalid' ], [ 'code' => 500, 'body' => '{"ok":false}' ] ] as $response ) {
    $GLOBALS['responses'] = [ $response ];
    expect( is_wp_error( invoke( 'do_send', [ '101' ], 'Sample', 'HTML' ) ), 'failed HTTP/API response' );
}
$GLOBALS['filters']['tgnotify_final_message'] = static fn( $text ) => $text . '!';
invoke( 'send_message_to_configured_chats', 'Sample' );
expect( body( count( $GLOBALS['requests'] ) - 1 )['text'] === 'Sample!', 'final message filter' );
$GLOBALS['filters']['tgnotify_final_message'] = static function () { throw new RuntimeException( 'Synthetic exception' ); };
expect( invoke( 'send_message_to_configured_chats', 'Sample' ) === [ 'sent' => 1 ], 'filter exception fallback' );

reset_state();
$GLOBALS['options']['tgnotify_send_async'] = true;
$GLOBALS['options']['tgnotify_chat_recipients'][] = [ 'id' => '202', 'label' => 'Second' ];
expect( invoke( 'send_message_to_configured_chats', 'Queued' ) === [ 'queued' => true, 'chat_count' => 2 ], 'queue admission' );
expect( count( invoke( 'get_queue' ) ) === 1 && !$GLOBALS['requests'], 'deferred transport' );
expect( invoke( 'get_queue_status_overview' )['count'] === 1 && wp_next_scheduled( 'tgnotify_send_queued_messages' ) > 0, 'queue overview' );
$GLOBALS['responses'] = [ [ 'code' => 200, 'body' => '{"ok":true}' ], [ 'code' => 500, 'body' => '{"ok":false}' ] ];
$plugin->process_message_queue();
$remaining = array_values( invoke( 'get_queue' ) );
expect( count( $remaining ) === 1 && $remaining[0]['chats'] === [ '202' ] && $remaining[0]['attempts'] === 1, 'retry only failed recipients' );
$plugin->process_message_queue();
expect( count( $GLOBALS['requests'] ) === 2, 'respect next attempt' );
$remaining[0]['next_attempt'] = time() - 1;
invoke( 'set_queue', $remaining );
$plugin->process_message_queue();
expect( body( 2 )['chat_id'] === '202' && invoke( 'get_queue' ) === [], 'successful retry completes job' );
invoke( 'enqueue_message', [ '101' ], 'Expired', 'HTML' );
$remaining = array_values( invoke( 'get_queue' ) );
$remaining[0]['created'] = time() - 21601;
invoke( 'set_queue', $remaining );
$plugin->process_message_queue();
expect( count( $GLOBALS['requests'] ) === 3 && invoke( 'get_queue' ) === [], 'expired job not sent' );

reset_state();
if ( class_exists( 'WPCF7_Submission' ) ) {
    $GLOBALS['options']['tgnotify_cf7_template'] = '{form_title}|{field_name}|{field_choice}|{all_fields}';
    $plugin->on_cf7_mail_sent( new Test_Form() );
    expect( count( $GLOBALS['requests'] ) === 1, 'CF7 submission sends' );
    expect( body()['text'] === "Sample form|Sample &amp; Co|A, B|name: Sample &amp; Co\r\nchoice: A, B", 'CF7 placeholders and fields' );
    $GLOBALS['options']['tgnotify_cf7_enabled_forms'] = '8';
    $plugin->on_cf7_mail_sent( new Test_Form() );
    expect( count( $GLOBALS['requests'] ) === 1, 'unselected form ignored' );
    $GLOBALS['options']['tgnotify_cf7_enabled_forms'] = '7';
    $plugin->on_cf7_mail_sent( new Test_Form() );
    expect( count( $GLOBALS['requests'] ) === 2, 'selected form sent' );
    $GLOBALS['options']['tgnotify_enable_cf7_notifications'] = false;
    $plugin->on_cf7_mail_sent( new Test_Form() );
    expect( count( $GLOBALS['requests'] ) === 2, 'CF7 disabled' );
} else {
    $plugin->on_cf7_mail_sent( new Test_Form() );
    expect( !$GLOBALS['requests'], 'CF7 absent' );
}

reset_state();
if ( class_exists( 'WC_Order' ) ) {
    $GLOBALS['options']['tgnotify_order_template'] = '{order_id}|{to_status}|{customer_name}|{items}|{total}|{order_link}';
    $plugin->on_order_created_fallback( 42 );
    expect( count( $GLOBALS['requests'] ) === 1, 'new order' );
    expect( body()['text'] === '42|pending|Sample &amp; Co|2 × Sample product|25.00 USD|https://example.test/wp-admin/order/42', 'WC placeholders' );
    expect( !empty( $GLOBALS['order']->meta['_tgnotify_sent'] ) && $GLOBALS['order']->meta_saves > 0, 'WC metadata via CRUD' );
    $plugin->on_order_created_fallback( 42 );
    expect( count( $GLOBALS['requests'] ) === 1, 'repeat new order hook after delivery' );
    $plugin->on_order_status_changed( 42, 'pending', 'on-hold', $GLOBALS['order'] );
    expect( count( $GLOBALS['requests'] ) === 2 && str_contains( body( 1 )['text'], '|on-hold|' ), 'status change sends' );
    $GLOBALS['options']['tgnotify_enable_wc_notifications'] = false;
    $plugin->on_order_status_changed( 42, 'on-hold', 'completed', $GLOBALS['order'] );
    expect( count( $GLOBALS['requests'] ) === 2, 'WC disabled' );
    reset_state();
    $GLOBALS['options']['tgnotify_send_async'] = true;
    $plugin->on_order_created_fallback( 42 );
    expect( count( invoke( 'get_queue' ) ) === 1 && !$GLOBALS['requests'], 'WC queue' );
    $plugin->process_message_queue();
    expect( !empty( $GLOBALS['order']->meta['_tgnotify_sent'] ) && invoke( 'get_queue' ) === [], 'WC finalization after delivery' );
} else {
    $plugin->on_order_created_fallback( 42 );
    expect( !$GLOBALS['requests'], 'WooCommerce absent' );
}

reset_state();
foreach ( [
    'handle_test_message' => [ 'tgnotify_test', 'tgnotify_test_nonce' ],
    'handle_send_test_order' => [ 'tgnotify_test_order', 'tgnotify_test_order_nonce' ],
    'handle_send_test_cf7' => [ 'tgnotify_test_cf7', 'tgnotify_test_cf7_nonce' ],
    'handle_clear_queue' => [ 'tgnotify_clear_queue', 'tgnotify_clear_queue_nonce' ],
] as $method => $nonce ) {
    $GLOBALS['allowed'] = false;
    $GLOBALS['nonce_checks'] = [];
    stop_at( 'permission', [ $plugin, $method ] );
    expect( !$GLOBALS['nonce_checks'] && !$GLOBALS['requests'], 'unauthorized action stops before side effects' );
    $GLOBALS['allowed'] = true;
    $GLOBALS['valid_nonce'] = false;
    stop_at( 'nonce', [ $plugin, $method ] );
    expect( $GLOBALS['nonce_checks'] === [ $nonce ] && !$GLOBALS['requests'], 'invalid nonce stops action' );
}
$GLOBALS['valid_nonce'] = true;
foreach ( [ 'handle_test_message', 'handle_send_test_order', 'handle_send_test_cf7' ] as $method ) {
    stop_at( 'redirect', [ $plugin, $method ] );
    expect( $GLOBALS['redirect'] === 'https://example.test/wp-admin/admin.php?page=tgnotify', 'test action redirect' );
}
expect( count( $GLOBALS['requests'] ) === 3, 'authorized synthetic tests' );
invoke( 'enqueue_message', [ '101' ], 'Sample', 'HTML' );
stop_at( 'redirect', [ $plugin, 'handle_clear_queue' ] );
expect( invoke( 'get_queue' ) === [], 'authorized queue clear' );

if ( in_array( '--constants', $argv, true ) ) {
    reset_state();
    define( 'TGNOTIFY_CHAT_IDS', '303,404,303' );
    define( 'TGNOTIFY_BOT_TOKEN', 'OVERRIDE:FAKE' );
    expect( invoke( 'get_configured_chat_ids' ) === [ '303', '404' ], 'constant recipient override' );
    invoke( 'send_message_to_configured_chats', 'Sample' );
    expect( body()['chat_id'] === '303' && count( $GLOBALS['requests'] ) === 2, 'constant delivery recipients' );
    expect( $GLOBALS['requests'][0]['url'] === 'https://api.telegram.org/botOVERRIDE%3AFAKE/sendMessage', 'constant token override' );
}
echo "Plugin checks passed: {$checks}\n";
