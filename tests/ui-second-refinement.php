<?php
// Targeted actual WP markup and Settings API contracts; no transport or browser assertions.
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
$capture = static function( callable $render ): string {
    ob_start(); $render(); return ob_get_clean();
};
$xpath = static function( string $markup ): DOMXPath {
    $dom = new DOMDocument();
    $dom->loadHTML( '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $markup . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );
    return new DOMXPath( $dom );
};
$option = 'tgnotify_order_template';
$cf7 = 'tgnotify_cf7_template';
$keys = [$option, $cf7, 'tgnotify_parse_mode', 'tgnotify_chat_recipients', 'tgnotify_event_sources_v1'];
$saved = [];
foreach ( $keys as $key ) { $saved[$key] = get_option( $key, null ); }
try {
    update_option( 'tgnotify_parse_mode', 'HTML' );
    update_option( $option, '' );
    update_option( $cf7, '<b>Existing custom</b>' );
    $markup = $capture( static function() use ( $plugin ) {
        $plugin->render_order_template_field();
        $plugin->render_cf7_template_field();
    } );
    $dom = $xpath( $markup );
    $order = $dom->query( '//textarea[@name="tgnotify_order_template" and @data-tgnotify-template]' )->item( 0 );
    $form = $dom->query( '//textarea[@name="tgnotify_cf7_template" and @data-tgnotify-template]' )->item( 0 );
    verify( $order instanceof DOMElement && $order->textContent === '' &&
        $order->getAttribute( 'placeholder' ) === $plugin->get_default_order_template( 'HTML' ), 'no-JS fallback remains named empty template with standard placeholder' );
    verify( $form instanceof DOMElement && $form->textContent === '<b>Existing custom</b>', 'custom source renders escaped and unchanged' );
    verify( get_option( $option ) === '' && get_option( $cf7 ) === '<b>Existing custom</b>', 'rendering does not persist defaults' );
    update_option( 'tgnotify_parse_mode', 'MarkdownV2' );
    update_option( $option, '' );
    update_option( $cf7, '<b>Existing custom</b>' );
    verify( get_option( $option ) === '' && get_option( $cf7 ) === '<b>Existing custom</b>', 'saving other settings retains empty/default and custom semantics' );
    $custom = "*Custom* 😀\n{order_id}";
    update_option( $option, $custom );
    verify( get_option( $option ) === $custom, 'edited source saved exactly by Settings API' );
    update_option( $option, '' );
    verify( get_option( $option ) === '', 'reset sentinel retained by Settings API' );
    update_option( 'tgnotify_chat_recipients', ['version'=>1,'recipients'=>[
        ['id'=>'101','label'=>'Alias fixture','wc'=>true,'cf7'=>false],
    ]] );
    $markup = $capture( static fn() => $plugin->render_chat_ids_field() );
    $dom = $xpath( $markup );
    verify( $dom->query( '//div[contains(@class,"tgnotify-recipient-heading")]/span[1]' )->item(0)->textContent === 'Chat ID' &&
        $dom->query( '//div[contains(@class,"tgnotify-recipient-heading")]/span[2]' )->item(0)->textContent === 'Alias', 'header column order' );
    $row = $dom->query( '//div[contains(@class,"tgnotify-chat-recipient-row")]' )->item(0);
    verify( $dom->query( './label[1]/input', $row )->item(0)->getAttribute('name') === 'tgnotify_chat_recipients[0][id]' &&
        $dom->query( './label[2]/input', $row )->item(0)->getAttribute('name') === 'tgnotify_chat_recipients[0][label]', 'recipient row order and stored field names' );
    verify( $dom->query( '//button[@id="tgnotify-import-recipients"]' )->item(0)->textContent === 'Add to list' &&
        strpos( $markup, 'data-tgnotify-open="tgnotify-chat-help"' ) < strpos( $markup, 'id="tgnotify-chat-recipient-list"' ), 'bulk action and help location' );
    verify( str_contains( $markup, 'class="tgnotify-help-link-text"' ) &&
        str_contains( $markup, 'https://t.me/getmyid_bot' ) && str_contains( $markup, 'https://t.me/userinfobot' ) &&
        str_contains( $markup, 'https://t.me/ShowJsonBot' ) && str_contains( $markup, 'chat.id' ) &&
        ! str_contains( $markup, 'getUpdates' ) && ! str_contains( $markup, 'core.telegram.org/bots/api' ),
        'compact recipient help with separate icon/text and existing helper bots, no API guide' );
    update_option( 'tgnotify_event_sources_v1', ['wc_new'=>false,'wc_status'=>true,'cf7'=>false] );
    $method = new ReflectionMethod( $plugin, 'render_notification_state' );
    if ( PHP_VERSION_ID < 80100 ) { $method->setAccessible( true ); }
    $markup = $capture( static fn() => $method->invoke( $plugin, 'wc', true, true ) );
    verify( str_contains( $markup, 'data-tgnotify-source-summary="wc"' ) &&
        str_contains( $markup, '>Notifications enabled<' ), 'template summary reflects effective status-only WC setting' );
    $markup = $capture( static fn() => $method->invoke( $plugin, 'cf7', false, true ) );
    verify( str_contains( $markup, 'data-tgnotify-source-summary="cf7"' ) &&
        str_contains( $markup, '>Sending unavailable<' ), 'unavailable template summary never claims sending enabled' );
} finally {
    foreach ( $saved as $key => $value ) {
        if ( null === $value ) { delete_option( $key ); }
        else { update_option( $key, $value ); }
    }
}
echo "Second UI refinement checks passed: $checks\n";
