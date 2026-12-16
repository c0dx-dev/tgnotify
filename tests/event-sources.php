<?php
// Only the changed settings contract; no queue regression or external delivery.
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once WP_PLUGIN_DIR . '/tgnotify/tgnotify.php';
wp_set_current_user( (int) get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] )[0] );
$checks = 0;
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
    echo "PASS: $label\n";
}
$option = 'tgnotify_event_sources_v1';
$legacy_keys = [
    'tgnotify_enable_wc_notifications', 'tgnotify_enable_wc_status_notifications', 'tgnotify_enable_cf7_notifications',
    'tgnotify_bot_token', 'tgnotify_chat_ids', 'tgnotify_chat_recipients', 'tgnotify_parse_mode', 'tgnotify_send_async',
    'tgnotify_order_template', 'tgnotify_cf7_template', 'tgnotify_cf7_enabled_forms', 'tgnotify_queue_schema_version',
];
$keys = array_merge( $legacy_keys, [ $option, 'active_plugins' ] );
$saved = [];
foreach ( $keys as $key ) { $saved[$key] = get_option( $key, null ); }
$disabled = [ 'wc_new' => false, 'wc_status' => false, 'cf7' => false ];
function reset_sources(): void {
    global $legacy_keys, $option;
    foreach ( array_merge( $legacy_keys, [ $option ] ) as $key ) { delete_option( $key ); }
}
try {
    update_option( 'active_plugins', [] );
    reset_sources();
    C0DX_TGNotify::initialize_event_sources();
    verify( get_option( $option ) === $disabled, 'clean installation starts with all events off' );
    update_option( 'tgnotify_queue_schema_version', 1 );
    C0DX_TGNotify::initialize_event_sources();
    verify( get_option( $option ) === $disabled, 'queue creation and reinitialization cannot change clean defaults' );

    reset_sources();
    update_option( 'active_plugins', [ 'tgnotify/tgnotify.php' ] );
    C0DX_TGNotify::initialize_event_sources();
    verify( get_option( $option ) === [ 'wc_new' => true, 'wc_status' => false, 'cf7' => true ],
        'existing active installation without saved settings preserves former defaults' );
    update_option( 'active_plugins', [] );

    // Each legacy checkbox can be absent, explicitly off or explicitly on.
    // The existing schema is evidence even when all three settings are absent.
    foreach ( [ null, '0', '1' ] as $wc ) {
        foreach ( [ null, '0', '1' ] as $status ) {
            foreach ( [ null, '0', '1' ] as $cf7 ) {
                reset_sources();
                update_option( 'tgnotify_queue_schema_version', 1 );
                foreach ( array_combine( array_slice( $legacy_keys, 0, 3 ), [ $wc, $status, $cf7 ] ) as $key => $value ) {
                    if ( null !== $value ) { update_option( $key, $value ); }
                }
                $expected = [
                    'wc_new' => (bool) ( $wc ?? true ),
                    'wc_status' => (bool) ( $wc ?? true ) && (bool) ( $status ?? false ),
                    'cf7' => (bool) ( $cf7 ?? true ),
                ];
                C0DX_TGNotify::initialize_event_sources();
                verify( get_option( $option ) === $expected,
                    'legacy effective sources ' . json_encode( [ $wc, $status, $cf7 ] ) );
            }
        }
    }
    reset_sources();
    update_option( 'tgnotify_bot_token', '123456:FakeSecret' );
    update_option( 'tgnotify_enable_wc_notifications', '0' );
    update_option( 'tgnotify_enable_wc_status_notifications', '1' );
    C0DX_TGNotify::initialize_event_sources();
    verify( get_option( $option ) === [ 'wc_new' => false, 'wc_status' => false, 'cf7' => true ],
        'pre-schema installation with token preserves effective legacy settings' );
    verify( get_option( 'tgnotify_bot_token' ) === '123456:FakeSecret' &&
        get_option( 'tgnotify_enable_wc_status_notifications' ) === '1', 'legacy settings and token not modified' );

    $plugin = new C0DX_TGNotify();
    $plugin->register_settings();
    $independent = [ 'wc_new' => false, 'wc_status' => true, 'cf7' => false ];
    update_option( $option, [ 'wc_new' => '0', 'wc_status' => '1', 'cf7' => '0' ] );
    verify( get_option( $option ) === $independent, 'actual Settings API stores independent status-only selection' );
    update_option( $option, null );
    verify( get_option( $option ) === $independent, 'omitted option preserves saved sources' );
    update_option( $option, [ 'wc_new' => '1', 'wc_status' => '0' ] );
    verify( get_option( $option ) === $independent, 'incomplete submission cannot change sources' );
    update_option( $option, [ 'wc_new' => '1', 'wc_status' => [ '1' ], 'cf7' => '1' ] );
    verify( get_option( $option ) === $independent, 'malformed submission cannot change sources' );
    C0DX_TGNotify::initialize_event_sources();
    verify( get_option( $option ) === $independent, 'repeat initialization preserves independent selection' );
    ob_start();
    $plugin->render_enable_wc_field();
    $plugin->render_enable_wc_status_field();
    $plugin->render_enable_cf7_field();
    $markup = ob_get_clean();
    verify( 3 === substr_count( $markup, 'type="hidden"' ) && 3 === substr_count( $markup, 'type="checkbox"' ) &&
        1 === substr_count( $markup, 'checked=' ) &&
        (bool) preg_match( '/type="checkbox" name="tgnotify_event_sources_v1\[wc_status\]" value="1"[^>]*checked=/', $markup ),
        'independent controls render saved status-only setting without JS' );
    update_option( $option, [ 'wc_new' => '0', 'wc_status' => '0', 'cf7' => '0' ] );
    verify( get_option( $option ) === $disabled, 'explicit all-off save succeeds' );
} finally {
    // Remove the test sanitizer before restoring absence or legacy fixtures.
    unregister_setting( 'tgnotify_settings', $option );
    foreach ( $saved as $key => $value ) {
        if ( null === $value ) { delete_option( $key ); }
        else { update_option( $key, $value ); }
    }
}
echo "Event source settings checks passed: $checks\n";
