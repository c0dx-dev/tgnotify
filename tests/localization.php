<?php
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
$format = $argv[1] ?? '';
if ( ! in_array( $format, [ 'php', 'mo' ], true ) ) { exit( 1 ); }
$root = getenv( 'TGNOTIFY_WP_ROOT' );
// Keep setup variables out of WordPress's global bootstrap scope.
(static function( string $root ): void {
    $dir = $root . '/wp-content/languages';
    if ( ! is_dir( $dir ) && ! mkdir( $dir, 0755, true ) ) { throw new RuntimeException( 'Cannot create locale fixtures' ); }
    // WordPress only switches to installed core locales. Register two synthetic
    // core-language files before bootstrap; the plugin catalogs themselves are real
    // files extracted from the installable ZIP. No external language-pack downloads.
    $header = "Content-Type: text/plain; charset=UTF-8\n";
    $fixture = pack( 'V7', 0x950412de, 0, 1, 28, 36, 0, 0 ) .
        pack( 'V4', 0, 44, strlen( $header ), 45 ) . "\0" . $header . "\0";
    $created = [];
    foreach ( [ 'ru_RU', 'de_DE' ] as $fixture_locale ) {
        $file = $dir . '/' . $fixture_locale . '.mo';
        if ( ! file_exists( $file ) ) {
            if ( false === file_put_contents( $file, $fixture ) ) { throw new RuntimeException( 'Cannot write locale fixture' ); }
            $created[] = $file;
        }
    }
    register_shutdown_function( static function() use ( $created ) {
        foreach ( $created as $file ) { unlink( $file ); }
    } );
})( $root );
require $root . '/wp-load.php';
// CLI bootstrap does not load the admin Settings API; mirror the runtime fixture.
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once WP_PLUGIN_DIR . '/tgnotify/tgnotify.php';
$checks = 0;
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
    echo "PASS: $label\n";
}
$plugin = new C0DX_TGNotify();
add_filter( 'translation_file_format', static fn( $preferred, $domain ) => 'tgnotify' === $domain ? $format : $preferred, 10, 2 );
$plugin->load_textdomain();
$help = new ReflectionMethod( $plugin, 'get_about_content' );
if ( PHP_VERSION_ID < 80100 ) { $help->setAccessible( true ); }
$admin = (int) get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] )[0];
wp_set_current_user( $admin );
$option_keys = [ 'WPLANG', 'tgnotify_cf7_template', 'tgnotify_order_template', 'tgnotify_parse_mode' ];
$snapshot = [];
foreach ( $option_keys as $key ) { $snapshot[$key] = get_option( $key, false ); }
$previous_user_locale = get_user_meta( $admin, 'locale', true );
$initial_locale = determine_locale();
try {
    verify( 'en_US' === $initial_locale, 'fixture initially English (actual: ' . $initial_locale . ')' );
    verify( in_array( 'ru_RU', get_available_languages(), true ) && in_array( 'de_DE', get_available_languages(), true ), 'core recognizes fixture locales' );
    update_option( 'WPLANG', 'ru_RU' );
    update_user_meta( $admin, 'locale', 'en_US' );
    verify( 'en_US' === get_user_locale( $admin ) && 'Bot Token' === __( 'Bot Token', 'tgnotify' ), 'English profile interface' );
    verify( str_contains( $help->invoke( $plugin ), 'Notification recipients' ), 'English help' );
    $ru_order = $plugin->get_default_order_template( 'HTML' );
    $ru_cf7 = $plugin->get_default_cf7_template( 'MarkdownV2' );
    $event_method = new ReflectionMethod( $plugin, 'wc_event_template_placeholders' );
    if ( PHP_VERSION_ID < 80100 ) { $event_method->setAccessible( true ); }
    verify( $event_method->invoke( $plugin, null, 'processing', '', 'HTML' )['{event_title}'] === 'Новый заказ' &&
        $event_method->invoke( $plugin, 'pending', 'processing', '', 'HTML' )['{event_title}'] === 'Статус заказа изменён', 'event titles use site locale' );
    verify( str_starts_with( $ru_order, '<b>{event_title} #{order_id}</b>' ) && str_contains( $ru_order, 'Статус: {status}' ) && str_starts_with( $ru_cf7, '*Новая отправка CF7*' ), 'Russian site defaults despite English request' );
    verify( 'en_US' === determine_locale() && 'Bot Token' === __( 'Bot Token', 'tgnotify' ) && ! is_locale_switched(), 'site template generation restores caller locale' );
    update_user_meta( $admin, 'locale', 'ru_RU' );
    verify( switch_to_user_locale( $admin ), 'core switches to Russian profile' );
    verify( 'ru_RU' === determine_locale() && 'Токен бота' === __( 'Bot Token', 'tgnotify' ) && 'Получатели уведомлений' === __( 'Notification recipients', 'tgnotify' )
        && 'ID чата' === __( 'Chat ID', 'tgnotify' ) && 'Форматирование сообщений' === __( 'Message formatting', 'tgnotify' ), 'Russian terminology loaded from actual catalog' );
    verify( str_contains( $help->invoke( $plugin ), 'Конфиденциальность' ), 'Russian help' );
    $plugin->register_settings();
    global $wp_settings_fields;
    verify( 'Токен бота' === $wp_settings_fields['tgnotify']['tgnotify_general_section']['tgnotify_bot_token']['title']
        && 'Получатели уведомлений' === $wp_settings_fields['tgnotify']['tgnotify_general_section']['tgnotify_chat_ids']['title']
        && 'Форматирование сообщений' === $wp_settings_fields['tgnotify']['tgnotify_general_section']['tgnotify_parse_mode']['title'], 'actual settings labels localized' );
    // Exercise the real packaged view and the localized script configuration.
    $plugin->add_admin_menu();
    update_user_meta( $admin, 'syntax_highlighting', 'true' );
    $plugin->enqueue_admin_assets( 'plugins.php' );
    verify( ! wp_script_is( 'tgnotify-admin', 'enqueued' ) && ! wp_style_is( 'tgnotify-admin', 'enqueued' ), 'settings assets absent on other admin screens' );
    $plugin->enqueue_admin_assets( 'toplevel_page_tgnotify' );
    verify( wp_script_is( 'tgnotify-admin', 'enqueued' ) && wp_style_is( 'tgnotify-admin', 'enqueued' ), 'settings assets enqueued on actual menu hook' );
    $inline = wp_scripts()->get_data( 'tgnotify-admin', 'before' );
    $prefix = 'window.tgnotifyAdminConfig = ';
    // WP_Scripts casts its initial false data to an array before appending.
    // Do not assume the assignment occupies index zero.
    $assignments = array_values( array_filter( (array) $inline, static fn( $script ) =>
        is_string( $script ) && str_starts_with( trim( $script ), $prefix ) ) );
    verify( 1 === count( $assignments ) && str_ends_with( trim( $assignments[0] ), ';' ), 'one registered admin configuration assignment' );
    $config = json_decode( substr( trim( $assignments[0] ), strlen( $prefix ), -1 ), true, 512, JSON_THROW_ON_ERROR );
    verify( wp_script_is( 'code-editor', 'enqueued' ) && false === $config['codeEditor']['codemirror']['lint'] &&
        in_array( 'code-editor', wp_scripts()->registered['tgnotify-admin']->deps, true ), 'core editor enqueued only on settings screen' );
    verify( $config['showToken'] === __( 'Show token', 'tgnotify' ) && $config['chatIdPlaceholder'] === 'ID чата', 'actual translated admin script configuration' );
    $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=tgnotify';
    ob_start();
    $plugin->settings_page();
    $markup = ob_get_clean();
    verify( str_contains( $markup, 'id="tgnotify-bot-token"' ) && str_contains( $markup, 'id="tgnotify-about-modal"' ) &&
        str_contains( $markup, 'tgnotify-update-status' ) && str_contains( $markup, 'id="tgnotify-order-template"' ) &&
        str_contains( $markup, 'id="tgnotify-cf7-template"' ) && str_contains( $markup, 'tgnotify_send_test_order' ) &&
        ! str_contains( $markup, '<script>' ) && ! str_contains( $markup, '<style>' ), 'packaged settings and updater views render without embedded executable assets' );
    verify( str_contains( $markup, 'class="wrap tgnotify-admin"' ) &&
        strpos( $markup, 'tgnotify-delivery-title' ) < strpos( $markup, 'id="tgnotify-settings"' ) &&
        strpos( $markup, 'id="tgnotify-bot-token"' ) < strpos( $markup, 'id="tgnotify-chat-recipient-list"' ) &&
        strpos( $markup, 'id="tgnotify-chat-recipient-list"' ) < strpos( $markup, 'id="tgnotify-parse-mode"' ) &&
        strpos( $markup, 'id="tgnotify-order-template"' ) < strpos( $markup, 'id="tgnotify-cf7-template"' ), 'approved section order in packaged admin view' );
    verify( substr_count( $markup, 'action="options.php"' ) === 1 &&
        str_contains( $markup, 'form="tgnotify-settings"' ) && str_contains( $markup, 'form="tgnotify-test-order"' ) &&
        str_contains( $markup, 'form="tgnotify-test-cf7"' ) && str_contains( $markup, 'id="tgnotify-test-message"' ) &&
        str_contains( $markup, 'name="tgnotify_test_order_nonce"' ) && str_contains( $markup, 'name="tgnotify_test_cf7_nonce"' ) &&
        str_contains( $markup, 'name="tgnotify_test_nonce"' ) && str_contains( $markup, 'name="tgnotify_clear_queue_nonce"' ), 'settings and independently submitted admin action forms keep their nonce contracts' );
    verify( str_contains( $markup, '<dialog id="tgnotify-diagnostics-modal"' ) &&
        str_contains( $markup, 'id="tgnotify-import-modal"' ) && str_contains( $markup, 'id="tgnotify-chat-help"' ) &&
        str_contains( $markup, 'data-tgnotify-count="tgnotify-order-template"' ) &&
        str_contains( $markup, 'data-tag="{order_id}"' ) && str_contains( $markup, 'data-tag="{all_fields}"' ) &&
        str_contains( $markup, 'data-tag="{event_title}"' ) && str_contains( $markup, 'data-tag="{status}"' ) && str_contains( $markup, 'data-tag="{customer_note}"' ) &&
        str_contains( $markup, 'type="radio" name="tgnotify_send_async" value="0"' ) &&
        str_contains( $markup, 'type="radio" name="tgnotify_send_async" value="1"' ), 'native modal, editor controls and unchanged delivery option names' );
    verify( str_contains( $markup, '<textarea id="tgnotify-test-text" name="tgnotify_test_message"' ) &&
        str_contains( $markup, 'name="tgnotify_test_parse_mode"' ) &&
        str_contains( $markup, 'data-tgnotify-test-length="4095"' ) &&
        str_contains( $markup, 'data-tgnotify-test-length="4096"' ) &&
        str_contains( $markup, 'data-tgnotify-test-length="4097"' ) &&
        str_contains( $markup, 'data-tgnotify-test-example="unicode"' ) &&
        str_contains( $markup, 'data-tgnotify-test-example="clear"' ) &&
        ! str_contains( $markup, 'maxlength="4096"' ), 'separate arbitrary test format, multiline editor and explicit examples without source limit' );
    verify( ! str_contains( $markup, 'id="tgnotify-update-now"' ), 'no native update button without cached offer' );
    verify( str_contains( $markup, 'Уведомления WooCommerce и Contact Form 7 в Telegram' ) &&
        str_contains( $markup, 'Плагин не установлен' ) && str_contains( $markup, 'Отправка недоступна' ) &&
        str_contains( $markup, 'Уведомления включены' ) && str_contains( $markup, 'Уведомления отключены' ), 'approved subtitle and localized integration state labels' );
    verify( str_contains( $markup, 'tgnotify-delivery-times' ) && str_contains( $markup, 'tgnotify-update-channel' ) &&
        str_contains( $markup, 'data-clean-state=' ) && str_contains( $markup, 'tgnotify-state-text' ) &&
        str_contains( $markup, 'dashicons-visibility' ) && str_contains( $markup, 'dashicons-admin-page' ),
        'delivery hierarchy, save state and token icon controls rendered' );
    verify( $config['description'] === 'Псевдоним' && str_contains( $markup, 'Добавить в список' ) &&
        strpos( $markup, 'data-tgnotify-open="tgnotify-chat-help"' ) < strpos( $markup, 'id="tgnotify-chat-recipient-list"' ) &&
        str_contains( $markup, 'class="tgnotify-help-link-text"' ) && str_contains( $markup, 'https://t.me/getmyid_bot' ) &&
        str_contains( $markup, 'https://t.me/ShowJsonBot' ) && str_contains( $markup, 'Как узнать ID чата группы или канала' ), 'localized alias, bulk action and actionable chat help' );
    verify( str_contains( $markup, 'data-tgnotify-source-summary="wc"' ) &&
        str_contains( $markup, 'data-tgnotify-source-summary="cf7"' ) &&
        substr_count( $markup, 'data-tgnotify-template>' ) === 2 &&
        str_contains( $markup, 'Ограничение Telegram: 4096 символов' ), 'template state mirrors, editable enhancement hooks and Telegram limit' );
    verify( str_contains( $markup, 'История доставки' ) && str_contains( $markup, 'Планировщик' ) &&
        str_contains( $markup, 'Нет данных' ), 'diagnostic sections and explicit no-data values' );
    verify( str_contains( $markup, 'Источники уведомлений' ) && str_contains( $markup, 'Диагностика доставки' ) &&
        str_contains( $markup, 'Параметры отправки' ) && $config['dirty'] === 'Есть несохранённые изменения', 'new Russian layout and script strings in actual catalogs' );
    // Exercise native settings-result and delivery-result notices in the real packaged view.
    $previous_get = $_GET;
    $previous_errors = $GLOBALS['wp_settings_errors'] ?? [];
    try {
        $_GET['settings-updated'] = 'true';
        $GLOBALS['wp_settings_errors'] = [];
        add_settings_error( 'general', 'settings_updated', 'Synthetic save result', 'updated' );
        add_settings_error( 'tgnotify_cf7_enabled_forms', 'fixture_validation', 'Synthetic validation error', 'error' );
        add_settings_error( 'unrelated_plugin', 'fixture_other', 'Unrelated settings message', 'warning' );
        set_transient( 'tgnotify_delivery_notice_v1', ['message'=>'<script>synthetic</script> delivery', 'type'=>'warning'], 60 );
        ob_start(); $plugin->settings_page(); $notice_markup = ob_get_clean();
        $dom = new DOMDocument();
        $dom->loadHTML( '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $notice_markup . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );
        $xpath = new DOMXPath( $dom );
        $area = '//div[@class="tgnotify-action-notices"]';
        verify( $xpath->query( $area . '/div' )->length === 3 &&
            $xpath->query( $area . '/div[contains(@class,"inline") and contains(@class,"is-dismissible")]' )->length === 3,
            'own action results remain in dismissible inline notices inside the floating container' );
        verify( $xpath->query( $area . '/div[@id="setting-error-settings_updated" and contains(@class,"notice-success") and @role="status"]' )->length === 1 &&
            $xpath->query( $area . '/div[@id="setting-error-fixture_validation" and contains(@class,"notice-error") and @role="alert"]' )->length === 1 &&
            $xpath->query( $area . '/div[contains(@class,"notice-warning") and @role="alert"]' )->length === 1,
            'native save, validation and delivery result retain semantic tones' );
        verify( $xpath->query( $area . '//script' )->length === 0 && str_contains( $notice_markup, '&lt;script&gt;synthetic&lt;/script&gt;' ) &&
            false === get_transient( 'tgnotify_delivery_notice_v1' ), 'delivery message escaped and consumed only in TGNotify settings' );
        verify( $xpath->query( $area . '//div[@id="setting-error-fixture_other"]' )->length === 0 &&
            $xpath->query( '//div[@id="setting-error-fixture_other" and not(contains(@class,"inline"))]' )->length === 1,
            'unrelated settings message retains ordinary flow' );
        $_GET = $previous_get;
        $GLOBALS['wp_settings_errors'] = [];
        ob_start(); $plugin->settings_page(); $empty_markup = ob_get_clean();
        verify( ! str_contains( $empty_markup, 'tgnotify-action-notices' ), 'no empty floating notice container or repeated delivery result' );
    } finally {
        $_GET = $previous_get;
        $GLOBALS['wp_settings_errors'] = $previous_errors;
        delete_transient( 'tgnotify_delivery_notice_v1' );
    }
    update_option( 'WPLANG', '' );
    verify( str_starts_with( $plugin->get_default_order_template( 'MarkdownV2' ), '*{event_title} \#{order_id}*' )
        && str_starts_with( $plugin->get_default_cf7_template( 'HTML' ), '<b>New CF7 submission</b>' ), 'English site defaults despite Russian profile' );
    verify( 'ru_RU' === determine_locale() && 'Токен бота' === __( 'Bot Token', 'tgnotify' ), 'nested locale restoration retains Russian profile' );
    $custom = "*Сохранённый & custom* \!\n{all_fields}";
    update_option( 'tgnotify_cf7_template', $custom );
    update_option( 'tgnotify_order_template', '<b>Custom {order_id}</b>' );
    update_option( 'tgnotify_parse_mode', 'MarkdownV2' );
    verify( restore_previous_locale() === 'en_US', 'restore original request' );
    update_user_meta( $admin, 'locale', 'de_DE' );
    update_option( 'WPLANG', 'de_DE' );
    verify( switch_to_user_locale( $admin ), 'core switches to other profile' );
    verify( 'de_DE' === determine_locale() && 'Bot Token' === __( 'Bot Token', 'tgnotify' ) && str_contains( $help->invoke( $plugin ), 'Notification recipients' ), 'untranslated profile falls back to English' );
    verify( str_starts_with( $plugin->get_default_cf7_template( 'HTML' ), '<b>New CF7 submission</b>' ), 'untranslated site defaults to English' );
    verify( get_option( 'tgnotify_cf7_template' ) === $custom && '<b>Custom {order_id}</b>' === get_option( 'tgnotify_order_template' ), 'saved templates unchanged across locale switches' );
    verify( restore_previous_locale() === 'en_US', 'restore other profile' );
    verify( ! is_locale_switched(), 'no residual locale switch' );
} finally {
    restore_current_locale();
    foreach ( $snapshot as $key => $value ) {
        if ( false === $value ) { delete_option( $key ); } else { update_option( $key, $value ); }
    }
    if ( '' === $previous_user_locale ) { delete_user_meta( $admin, 'locale' ); } else { update_user_meta( $admin, 'locale', $previous_user_locale ); }
}
echo "WordPress localization checks passed ($format): $checks\n";
