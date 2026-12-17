<?php
// Actual Settings API, native plugin discovery and packaged UI fragments, no external HTTP.
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once WP_PLUGIN_DIR . '/tgnotify/tgnotify.php';
wp_set_current_user( (int) get_users( ['role'=>'administrator','fields'=>'ID','number'=>1] )[0] );
$plugin = new C0DX_TGNotify();
$plugin->register_settings();
$checks = 0;
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
    echo "PASS: $label\n";
}
$invoke = static function( string $name, ...$args ) use ( $plugin ) {
    $method = new ReflectionMethod( $plugin, $name );
    if ( PHP_VERSION_ID < 80100 ) { $method->setAccessible( true ); }
    return $method->invoke( $plugin, ...$args );
};
$capture = static function( callable $render ): string {
    ob_start(); $render(); return ob_get_clean();
};
$xpath = static function( string $markup ): DOMXPath {
    $dom = new DOMDocument();
    $dom->loadHTML( '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $markup . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );
    return new DOMXPath( $dom );
};
$option = 'tgnotify_event_sources_v1';
$before_sources = get_option( $option );
$before_active = get_option( 'active_plugins', [] );
$fixture = WP_PLUGIN_DIR . '/tgnotify-ui-test-fixture.php';
if ( file_exists( $fixture ) ) { throw new RuntimeException( 'fixture already exists' ); }
try {
    verify( $invoke( 'integration_state', false, 'woocommerce/woocommerce.php', 'woocommerce' ) === 'missing', 'missing integration is distinct' );
    verify( false !== file_put_contents( $fixture, "<?php\n/*\nPlugin Name: UI fixture only\nText Domain: woocommerce\n*/\n" ), 'fixture installed in disposable WordPress' );
    wp_clean_plugins_cache( false );
    verify( $invoke( 'integration_state', false, 'woocommerce/woocommerce.php', 'woocommerce' ) === 'inactive', 'installed inactive plugin recognized even with renamed basename' );
    update_option( 'active_plugins', array_merge( $before_active, [ basename( $fixture ) ] ) );
    verify( $invoke( 'integration_state', false, 'woocommerce/woocommerce.php', 'woocommerce' ) === 'unavailable', 'active metadata without runtime API is unavailable' );
    verify( $invoke( 'integration_state', true, 'woocommerce/woocommerce.php', 'woocommerce' ) === 'active', 'available runtime API takes precedence' );
    foreach ( ['missing'=>'Plugin not installed','inactive'=>'Plugin deactivated','unavailable'=>'Plugin unavailable','active'=>'Plugin active'] as $state=>$label ) {
        $markup = $capture( static fn() => $invoke( 'render_integration_state', $state ) );
        verify( str_contains( $markup, $label ) &&
            str_contains( $markup, 'tgnotify-state--' . ( $state === 'active' ? 'success' : 'error' ) ), 'explicit availability label and tone: ' . $state );
    }

    $saved = ['wc_new'=>false,'wc_status'=>true,'cf7'=>true];
    update_option( $option, $saved );
    $markup = $capture( static fn() => $invoke( 'render_notification_state', 'wc', true ) );
    verify( str_contains( $markup, 'tgnotify-state--success' ) && str_contains( $markup, '>Notifications enabled<' ), 'status-only WC counts as enabled' );
    $markup = $capture( static fn() => $invoke( 'render_notification_state', 'cf7', false ) );
    verify( str_contains( $markup, 'tgnotify-state--error' ) && str_contains( $markup, '>Sending unavailable<' ) &&
        ! str_contains( $markup, '>Notifications enabled<' ), 'saved CF7 on does not imply available sending' );
    $markup = $capture( static function() use ( $plugin ) {
        $plugin->render_enable_wc_field( false );
        $plugin->render_enable_wc_status_field( false );
        $plugin->render_enable_cf7_field( true );
    } );
    $dom = $xpath( $markup );
    verify( $dom->query( '//input[@type="checkbox" and @disabled]' )->length === 2 &&
        $dom->query( '//input[@type="checkbox" and @name="tgnotify_event_sources_v1[wc_status]" and @checked and @disabled]' )->length === 1,
        'unavailable controls disabled with saved check state visible' );
    // Reconstruct submitted successful controls, changing only the available CF7 setting.
    $submitted = [];
    foreach ( $dom->query( '//input[@name and not(@disabled)]' ) as $input ) {
        preg_match( '/^tgnotify_event_sources_v1\[(wc_new|wc_status|cf7)\]$/', $input->getAttribute( 'name' ), $key );
        if ( !$key ) { continue; }
        if ( $input->getAttribute( 'type' ) === 'hidden' ) {
            $submitted[$key[1]] = $input->getAttribute( 'value' );
        }
    }
    verify( $submitted === ['wc_new'=>'0','wc_status'=>'1','cf7'=>'0'], 'disabled inputs have explicit preserved hidden values' );
    update_option( $option, $submitted );
    verify( get_option( $option ) === ['wc_new'=>false,'wc_status'=>true,'cf7'=>false], 'real Settings API changes available flag without resetting unavailable ones' );
    $markup = $capture( static fn() => $invoke( 'render_notification_state', 'cf7', true ) );
    verify( str_contains( $markup, 'tgnotify-state--neutral' ) && str_contains( $markup, '>Notifications disabled<' ), 'active integration deliberately disabled is neutral' );
    update_option( $option, ['wc_new'=>'1','wc_status'=>'1'] );
    verify( get_option( $option ) === ['wc_new'=>false,'wc_status'=>true,'cf7'=>false], 'incomplete submission still rejected' );

    $markup = $capture( static fn() => $plugin->render_bot_token_field() );
    $dom = $xpath( $markup );
    verify( $dom->query( '//button[@id="tgnotify-token-toggle" and @aria-label="Show token" and @title="Show token" and @aria-pressed="false"]' )->length === 1 &&
        $dom->query( '//button[@id="tgnotify-token-copy" and @aria-label="Copy token" and @title="Copy token"]' )->length === 1 &&
        $dom->query( '//input[@id="tgnotify-bot-token" and @type="password"]' )->length === 1, 'token buttons keep native accessible labels and hidden value' );
} finally {
    update_option( $option, $before_sources );
    update_option( 'active_plugins', $before_active );
    if ( file_exists( $fixture ) ) { unlink( $fixture ); }
    wp_clean_plugins_cache( false );
}
echo "UI refinement checks passed: $checks\n";
