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
    'admin_enqueue_scripts' => [ 'enqueue_admin_assets', 1 ],
    'wpcf7_mail_sent' => [ 'on_cf7_mail_sent', 1 ],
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
expect( ! isset( $GLOBALS['hooks']['woocommerce_order_status_changed'] ), 'no unbound status callback' );
if ( function_exists( 'wc_get_order' ) ) {
    expect( $GLOBALS['hooks']['woocommerce_new_order'][0] === [ [ $plugin, 'on_order_created_candidate' ], 10, 2 ], 'new order candidate only' );
    expect( $GLOBALS['hooks']['woocommerce_before_order_object_save'][0] === [ [ $plugin, 'on_order_before_save' ], 999, 2 ], 'before save capture' );
    expect( $GLOBALS['hooks']['woocommerce_after_order_object_save'][0] === [ [ $plugin, 'on_order_after_save' ], 1, 2 ], 'after save delivery' );
}
expect( isset( $GLOBALS['hooks']['plugins_loaded'], $GLOBALS['hooks']['before_woocommerce_init'] ), 'bootstrap hooks' );
expect( isset( $GLOBALS['registered_filters']['plugin_action_links_tgnotify/tgnotify.php'] ), 'plugin action links' );
$plugin->load_textdomain();
expect( $GLOBALS['language_args'] === [ 'tgnotify', false, 'tgnotify/languages' ], 'language path' );
expect( str_contains( invoke( 'get_about_content' ), 'Telegram' ), 'bundled help' );

// Only the registered, authorized settings screen may enqueue its local assets.
$GLOBALS['admin_assets'] = [];
$plugin->enqueue_admin_assets( 'toplevel_page_tgnotify' );
expect( [] === $GLOBALS['admin_assets'], 'no assets before menu registration' );
$plugin->add_admin_menu();
$plugin->enqueue_admin_assets( 'plugins.php' );
$plugin->enqueue_admin_assets( '' );
expect( [] === $GLOBALS['admin_assets'], 'no assets on unrelated admin screens' );
$GLOBALS['allowed'] = false;
$plugin->enqueue_admin_assets( 'toplevel_page_tgnotify' );
expect( [] === $GLOBALS['admin_assets'], 'no assets without capability' );
$GLOBALS['allowed'] = true;
$plugin->enqueue_admin_assets( 'toplevel_page_tgnotify' );
$assets = $GLOBALS['admin_assets'];
expect( count( $assets ) === 3, 'one stylesheet, one script and localized config' );
expect( $assets[0] === [ 'style', 'tgnotify-admin', 'https://example.test/wp-content/plugins/tgnotify/assets/css/admin.css', [], (string) filemtime( $plugin_dir . '/assets/css/admin.css' ) ], 'local stylesheet and cache version' );
expect( $assets[1] === [ 'script', 'tgnotify-admin', 'https://example.test/wp-content/plugins/tgnotify/assets/js/admin.js', [ 'jquery' ], (string) filemtime( $plugin_dir . '/assets/js/admin.js' ), true ], 'local footer script and core jQuery dependency' );
expect( $assets[2][0] === 'inline' && $assets[2][1] === 'tgnotify-admin' && $assets[2][3] === 'before', 'config precedes script' );
$prefix = 'window.tgnotifyAdminConfig = ';
expect( str_starts_with( $assets[2][2], $prefix ), 'namespaced configuration' );
$config = json_decode( substr( $assets[2][2], strlen( $prefix ), -1 ), true, 512, JSON_THROW_ON_ERROR );
expect( count( $config ) === 21 && $config['recipientOptionName'] === 'tgnotify_chat_recipients' && $config['showToken'] === 'Show token', 'only expected presentation config' );
expect( ! str_contains( $assets[2][2], 'TEST:FAKE' ), 'no token in script config' );
expect( false === $config['codeEditor'] && isset( $config['templateDefaults']['HTML']['tgnotify-order-template'], $config['templateDefaults']['MarkdownV2']['tgnotify-cf7-template'] ), 'textarea fallback and format-specific defaults' );
$GLOBALS['code_editor_enabled'] = true;
$GLOBALS['admin_assets'] = [];
$plugin->enqueue_admin_assets( 'toplevel_page_tgnotify' );
$assets = $GLOBALS['admin_assets'];
$config = json_decode( substr( $assets[2][2], strlen( $prefix ), -1 ), true, 512, JSON_THROW_ON_ERROR );
expect( $assets[1][3] === [ 'jquery', 'code-editor' ] && false === $config['codeEditor']['codemirror']['lint'], 'native editor dependency and no document lint' );
$GLOBALS['code_editor_enabled'] = false;
$event = invoke( 'wc_event_template_placeholders', null, 'processing', 'Note <b> & {status}', 'HTML' );
expect( $event['{event_title}'] === 'New order' && $event['{status}'] === ( function_exists( 'wc_get_order_status_name' ) ? 'Processing' : 'processing' ) && $event['{customer_note}'] === 'Note &lt;b&gt; &amp; {status}', 'new event placeholders and escaping' );
$event = invoke( 'wc_event_template_placeholders', 'pending', 'processing', 'A_B!', 'MarkdownV2' );
expect( $event['{event_title}'] === 'Order status changed' && $event['{customer_note}'] === 'A\_B\!', 'status title and MarkdownV2 escaping' );


$GLOBALS['allowed'] = false;
$plugin->register_settings();
expect( $GLOBALS['settings'] === [], 'settings capability' );
$GLOBALS['allowed'] = true;
$plugin->register_settings();
foreach ( [ 'bot_token', 'chat_recipients', 'parse_mode', 'send_async', 'event_sources_v1', 'cf7_enabled_forms', 'order_template', 'cf7_template' ] as $name ) {
    expect( ($GLOBALS['settings']['tgnotify_' . $name][0] ?? '') === 'tgnotify_settings', 'registered option ' . $name );
}
expect( $plugin->sanitize_bot_token( '__TGNOTIFY_KEEP_EXISTING__' ) === 'TEST:FAKE', 'keep existing token' );
expect( $plugin->sanitize_bot_token( null ) === 'TEST:FAKE', 'omitted token is preserved' );
expect( $plugin->sanitize_bot_token( [] ) === 'TEST:FAKE', 'malformed token is preserved' );
expect( $plugin->sanitize_bot_token( '' ) === '', 'explicit token removal still allowed' );
$GLOBALS['allowed'] = false;
ob_start(); $plugin->render_bot_token_field(); $token_markup = ob_get_clean();
expect( '' === $token_markup, 'token renderer denies unauthorized access' );
$GLOBALS['allowed'] = true;
expect( $plugin->sanitize_bot_token( ' 123:Ab-c_! ' ) === '123:Ab-c_', 'token normalization' );
expect( $plugin->sanitize_chat_ids( "101, -1001234567890; @sample_channel\n101\ninvalid" ) === "101\n-1001234567890\n@sample_channel", 'chat normalization' );
$rows = $plugin->sanitize_chat_recipients( [
    [ 'id' => '101', 'label' => '<b>Sample</b>', 'wc' => '1' ],
    [ 'id' => '101', 'label' => 'Duplicate' ],
    [ 'id' => 'bad', 'label' => 'Invalid' ],
    [ 'id' => '-1001234567890', 'label' => 'Group', 'cf7' => '1' ],
] );
expect( $rows === [ 'version' => 1, 'recipients' => [
    [ 'id' => '101', 'label' => 'Sample', 'wc' => true, 'cf7' => false ],
    [ 'id' => '-1001234567890', 'label' => 'Group', 'wc' => false, 'cf7' => true ],
] ], 'canonical named recipients' );
expect( $plugin->sanitize_chat_recipients( $rows ) === $rows, 'idempotent sanitization' );
$GLOBALS['options']['tgnotify_chat_recipients'] = $rows;
expect( $plugin->sanitize_chat_recipients( null ) === $rows, 'omitted book preserved' );
expect( $plugin->sanitize_chat_recipients( ['version'=>99,'recipients'=>[]] ) === $rows, 'malformed envelope preserved' );
expect( false === get_option( 'tgnotify_chat_ids' ), 'no legacy option side effects' );
$GLOBALS['options']['tgnotify_chat_recipients'] = $rows;
expect( invoke( 'get_configured_chat_ids' ) === [ '101', '-1001234567890' ], 'effective recipients' );
$GLOBALS['options']['tgnotify_chat_ids'] = "101\n-1001234567890";
$GLOBALS['options']['tgnotify_chat_recipients'] = [];
expect( invoke( 'get_configured_chat_ids' ) === [ '101', '-1001234567890' ], 'legacy list fallback' );
$GLOBALS['options']['tgnotify_chat_recipients'] = $plugin->sanitize_chat_recipients( [] );
expect( invoke( 'get_configured_chat_ids' ) === [], 'explicitly empty book has no fallback' );
expect( $plugin->sanitize_parse_mode( 'markdownv2' ) === 'MarkdownV2', 'MarkdownV2 mode' );
expect( $plugin->sanitize_parse_mode( 'other' ) === 'HTML', 'default parse mode' );
expect( $plugin->sanitize_cf7_form_ids( [ '7', '8', '7', 'bad' ] ) === "7\n8", 'form selection normalization' );
$GLOBALS['options']['tgnotify_cf7_enabled_forms'] = "7\n8";
expect( $plugin->sanitize_cf7_form_ids( null ) === "7\n8", 'missing form setting preserves selection' );
expect( $plugin->sanitize_cf7_form_ids( [ '' ] ) === '', 'explicit empty form selection remains all forms' );
expect( $plugin->sanitize_cf7_form_ids( [ 'mode' => 'all', 'ids' => ['7'] ] ) === '', 'explicit all overrides stale checkboxes' );
expect( $plugin->sanitize_cf7_form_ids( [ 'mode' => 'selected', 'ids' => ['8','8','0','bad'] ] ) === '8', 'explicit selected canonical positive IDs' );
$GLOBALS['settings_errors'] = [];
expect( $plugin->sanitize_cf7_form_ids( [ 'mode' => 'selected' ] ) === "7\n8" &&
    count( $GLOBALS['settings_errors'] ) === 1, 'empty selected mode preserves prior whitelist with error' );
expect( $plugin->sanitize_cf7_form_ids( [ 'mode' => 'selected', 'ids' => ['0','bad',[]] ] ) === "7\n8", 'invalid IDs cannot turn whitelist into all' );
expect( $plugin->sanitize_cf7_form_ids( [ 'mode' => ['all'], 'ids' => ['9'] ] ) === "7\n8", 'malformed mode preserves selection' );
expect( $plugin->sanitize_cf7_form_ids( null ) === "7\n8", 'inactive/omitted forms preserve selection' );
$cf7_sample = invoke( 'cf7_test_payload', null );
expect( $cf7_sample['title'] === 'Test form' && $cf7_sample['fields']['email'] === 'test@example.com', 'generic synthetic fallback without form' );
expect( is_wp_error( invoke( 'cf7_test_payload', ['invalid'] ) ) && is_wp_error( invoke( 'cf7_test_payload', '9999' ) ), 'invalid form requests fail without generic fallback' );
expect( invoke( 'format_cf7_message', '{field_first}|{field_first}|{field_missing}', 'Form', [
    'first' => '{field_second}', 'second' => 'SECRET'
], 'HTML' ) === '{field_second}|{field_second}|{field_missing}', 'single pass preserves literal submitted placeholders' );
expect( invoke( 'format_cf7_message', '{field_a.b}|{field_ab}|{field_a:b}|{field_name}', 'Form', [
    'a.b' => 'Dot', 'a:b' => 'Colon', 'Name' => 'Case'
], 'HTML' ) === 'Dot|{field_ab}|Colon|Case', 'exact CF7 names and unambiguous legacy alias' );
expect( invoke( 'format_cf7_message', '{form_title}|{all_fields}|{field_blank}', '{field_name}', [
    'name' => '{field_blank}', '_private' => 'SECRET', 'blank' => ''
], 'HTML' ) === "{field_name}|name: {field_blank}\r\nblank: |", 'title and all_fields single pass with protective exclusions' );
expect( invoke( 'prepare_text_for_parse_mode', 'A & B', 'HTML' ) === 'A &amp; B', 'HTML field escaping' );
expect( invoke( 'prepare_text_for_parse_mode', 'A_B!', 'MarkdownV2' ) === 'A\_B\!', 'MarkdownV2 field escaping' );
expect( invoke( 'prepare_url_for_parse_mode', 'https://example.test/a-b', 'MarkdownV2' ) === 'https://example\.test/a\-b', 'MarkdownV2 URL escaping' );
expect( str_contains( $plugin->get_default_order_template( 'MarkdownV2' ), '\\#{order_id}' ) && str_contains( $plugin->get_default_order_template( 'MarkdownV2' ), 'E\\-mail' ), 'MarkdownV2 default order escapes static punctuation' );
expect( str_starts_with( $plugin->get_default_cf7_template( 'MarkdownV2' ), '*' ) && str_starts_with( $plugin->get_default_cf7_template( 'HTML' ), '<b>' ), 'mode-specific CF7 defaults' );
expect( $plugin->sanitize_template( "*A & B* <text>\\!" ) === "*A & B* <text>\\!", 'template source is not passed through HTML KSES' );
expect( invoke( 'prepare_html_message', '<b>A</b><BR />&copy; &amp; &apos;' ) === "<b>A</b>\n© &amp; &#039;", 'HTML line breaks and named entities normalized' );

reset_state();
$GLOBALS['filters']['tgnotify_final_message'] = static fn( $text ) => $text . '!';
expect( invoke( 'apply_filters_safely', 'tgnotify_final_message', 'Sample' ) === 'Sample!', 'final message filter' );
$GLOBALS['filters']['tgnotify_final_message'] = static function () { throw new RuntimeException( 'Synthetic exception' ); };
expect( invoke( 'apply_filters_safely', 'tgnotify_final_message', 'Sample' ) === 'Sample', 'filter exception fallback' );
foreach ( [ [], false, null, 123, new stdClass() ] as $invalid ) {
    $GLOBALS['filters']['tgnotify_final_message'] = static fn() => $invalid;
    expect( invoke( 'apply_filters_safely', 'tgnotify_final_message', 'Sample' ) === null, 'non-string filter result refused' );
}
if ( ! class_exists( 'WPCF7_Submission' ) ) {
    $plugin->on_cf7_mail_sent( new Test_Form() );
    expect( !$GLOBALS['requests'], 'CF7 absent' );
}
if ( ! class_exists( 'WC_Order' ) ) {
    $plugin->on_order_created_candidate( 42 );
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
$raw_test = "<b>A</b>\r\nB\\!";
$input = invoke( 'get_test_message_input', addslashes( $raw_test ), 'MarkdownV2' );
expect( $input === [ 'message' => "<b>A</b>\nB\\!", 'parse_mode' => 'MarkdownV2' ], 'test input preserves source and normalizes line endings' );
expect( invoke( 'get_test_message_input', 'Sample', null ) === ['message'=>'Sample','parse_mode'=>null], 'omitted local format uses saved mode' );
foreach ( [[null,null], [[],null], [' ',null], ["A\0B",null], ["\xFF",null], ['A',[]], ['A','bad']] as [$raw,$format] ) {
    expect( is_wp_error( invoke( 'get_test_message_input', $raw, $format ) ), 'invalid test input refused' );
}
// Successful admin actions and actual queue delivery are tested against WordPress/DB.

if ( in_array( '--constants', $argv, true ) ) {
    reset_state();
    define( 'TGNOTIFY_CHAT_IDS', '303,404,303' );
    define( 'TGNOTIFY_BOT_TOKEN', 'OVERRIDE:FAKE' );
    expect( invoke( 'get_configured_chat_ids' ) === [ '303', '404' ], 'constant recipient override' );
}
echo "Plugin checks passed: {$checks}\n";
