<?php
// Verify the real core nonce/URL and actual card without network or installation.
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
$admin = (int) get_users( ['role'=>'administrator','fields'=>'ID','number'=>1] )[0];
wp_set_current_user( $admin );
$plugin = 'tgnotify/tgnotify.php';
$version = '99.0.0';
$candidate = [
    'version'=>$version, 'new_version'=>$version, 'plugin'=>$plugin,
    'package'=>'https://github.com/c0dx-dev/tgnotify/releases/download/v99.0.0/tgnotify.zip',
    'requires'=>'6.8','requires_php'=>'8.0','tgnotify_channel'=>'stable',
    'tgnotify_prerelease'=>false,'tgnotify_digest'=>str_repeat( 'a', 64 ),
];
$cache = ['status'=>'available','checked_at'=>time(),'release'=>$candidate,'code'=>200];
set_site_transient( 'tgnotify_update_stable_v2', $cache, DAY_IN_SECONDS );
set_site_transient( 'update_plugins', (object) ['response'=>[$plugin=>(object) $candidate],'last_checked'=>time()] );
$http = 0;
add_filter( 'pre_http_request', static function() use ( &$http ) {
    ++$http;
    return new WP_Error( 'offline', 'Fixture offline' );
}, PHP_INT_MAX );
$render = static function(): string {
    ob_start();
    C0DX_TGNotify_Updater::render_status();
    return ob_get_clean();
};
$get_button = static function( string $markup ) {
    $dom = new DOMDocument();
    $dom->loadHTML( '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $markup . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );
    return $dom->getElementById( 'tgnotify-update-now' );
};
$markup = $render();
$button = $get_button( $markup );
verify( $button instanceof DOMElement && trim( $button->textContent ) === 'Update now', 'actual compatible offer renders native update button' );
$url = $button->getAttribute( 'href' );
parse_str( parse_url( $url, PHP_URL_QUERY ), $query );
verify( parse_url( $url, PHP_URL_PATH ) === parse_url( admin_url( 'update.php' ), PHP_URL_PATH ) &&
    $query['action'] === 'upgrade-plugin' && $query['plugin'] === $plugin &&
    wp_verify_nonce( $query['_wpnonce'], 'upgrade-plugin_' . $plugin ) !== false, 'actual core upgrade endpoint and nonce' );
verify( str_contains( $markup, 'Check for updates' ) && str_contains( $markup, 'GitHub releases' ), 'existing actions retained' );
delete_site_transient( 'update_plugins' );
$markup = $render();
verify( null === $get_button( $markup ) && str_contains( $markup, 'WordPress has not offered the update' ), 'GitHub-only report has no false install action' );
foreach ( ['tgnotify_channel'=>'testing','requires'=>'100.0','tgnotify_digest'=>'bad','package'=>'https://example.test/invalid.zip','new_version'=>'2.3.0'] as $key=>$bad ) {
    set_site_transient( 'update_plugins', (object) ['response'=>[$plugin=>(object) array_merge( $candidate, [$key=>$bad] )],'last_checked'=>time()] );
    verify( null === $get_button( $render() ), 'invalid native offer hidden: ' . $key );
}
set_site_transient( 'update_plugins', (object) ['response'=>[$plugin=>(object) $candidate],'last_checked'=>time()] );
foreach ( ['current','incompatible','error','unchecked'] as $state ) {
    $fixture = $cache;
    $fixture['status'] = $state;
    $fixture['release'] = null;
    set_site_transient( 'tgnotify_update_stable_v2', $fixture, DAY_IN_SECONDS );
    verify( null === $get_button( $render() ), 'no action in cache state ' . $state );
}
set_site_transient( 'tgnotify_update_stable_v2', $cache, DAY_IN_SECONDS );
$subscriber = wp_insert_user( ['user_login'=>'update_fixture_subscriber','user_pass'=>'synthetic-fixture','role'=>'subscriber'] );
verify( ! is_wp_error( $subscriber ), 'subscriber fixture created' );
wp_set_current_user( $subscriber );
verify( $render() === '', 'no updater card or link without update permission' );
$core = ['plugins_page'=>'core link'];
verify( apply_filters( 'update_plugin_complete_actions', $core, $plugin ) === $core, 'no settings return for subscriber' );
wp_set_current_user( $admin );
update_option( 'active_plugins', [$plugin] );
$actions = apply_filters( 'update_plugin_complete_actions', $core, $plugin );
verify( $actions['plugins_page'] === 'core link' && str_contains( $actions['tgnotify_settings'], admin_url( 'admin.php?page=tgnotify' ) ), 'native completion filter preserves core and adds settings return' );
verify( apply_filters( 'update_plugin_complete_actions', $core, 'other/plugin.php' ) === $core, 'unrelated updates untouched' );
update_option( 'active_plugins', [] );
verify( apply_filters( 'update_plugin_complete_actions', $core, $plugin ) === $core, 'no settings return if inactive' );
verify( $http === 0, 'card rendering never requests network' );
delete_site_transient( 'tgnotify_update_stable_v2' );
delete_site_transient( 'update_plugins' );
echo "Update UI checks passed: $checks\n";
