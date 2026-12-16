<?php
/**
 * Plugin Name: c0dx: TGNotify
 * Plugin URI:  https://github.com/c0dx-dev/tgnotify
 * Update URI:  https://github.com/c0dx-dev/tgnotify
 * Description: Sends WooCommerce order and Contact Form 7 submission notifications to Telegram. Supports message templates with placeholders, multiple chat IDs, parse mode selection (HTML / MarkdownV2), asynchronous dispatching, i18n, and customization filters. Requires WordPress 6.8 or newer and PHP 8.0 or newer.
 * Version:     2.3.1-beta.2
 * Requires at least: 6.8
 * Requires PHP: 8.0
 * Author:      c0dx
 * Author URI:  https://c0dx.ru/
 * Text Domain: tgnotify
 * Domain Path: /languages
 * License:     MIT
 * License URI: https://opensource.org/licenses/MIT
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/updater.php';
C0DX_TGNotify_Updater::register();

require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/views/fields.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/woocommerce.php';
require_once __DIR__ . '/includes/cf7.php';
require_once __DIR__ . '/includes/formatter.php';
require_once __DIR__ . '/includes/transport.php';
require_once __DIR__ . '/includes/telegram-transport.php';
require_once __DIR__ . '/includes/queue.php';
require_once __DIR__ . '/includes/queue-schema.php';
require_once __DIR__ . '/includes/recipient-routing.php';
require_once __DIR__ . '/includes/queue-store.php';
require_once __DIR__ . '/includes/queue-delivery.php';
require_once __DIR__ . '/includes/queue-cron.php';
require_once __DIR__ . '/includes/queue-lifecycle.php';
require_once __DIR__ . '/includes/diagnostics.php';

add_action( 'before_woocommerce_init', static function() {
    if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
    }
} );

class C0DX_TGNotify {
    use C0DX_TGNotify_Settings;
    use C0DX_TGNotify_Admin;
    use C0DX_TGNotify_WooCommerce;
    use C0DX_TGNotify_CF7;
    use C0DX_TGNotify_Formatter;
    use C0DX_TGNotify_Transport;
    use C0DX_TGNotify_Queue;
    use C0DX_TGNotify_Diagnostics;

    private string $option_prefix = 'tgnotify_';
    private string $settings_group = 'tgnotify_settings';
    private string $settings_page_slug = 'tgnotify';
    private string $notice_transient_key = 'tgnotify_delivery_notice_v1';
    private string $about_file_path;

    public function __construct() {
        self::initialize_event_sources();
        $this->about_file_path = trailingslashit( plugin_dir_path( __FILE__ ) ) . 'about.html';

        add_action( 'init', [ $this, 'load_textdomain' ] );
        add_action( 'admin_menu', [ $this, 'add_admin_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
        add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), [ $this, 'plugin_action_links' ] );
        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'admin_post_tgnotify_save_test_message', [ $this, 'handle_test_message' ] );
        add_action( 'admin_post_tgnotify_clear_queue', [ $this, 'handle_clear_queue' ] );
        add_action( 'admin_post_tgnotify_send_test_order', [ $this, 'handle_send_test_order' ] );
        add_action( 'admin_post_tgnotify_send_test_cf7', [ $this, 'handle_send_test_cf7' ] );
        add_action( 'admin_notices', [ $this, 'render_stored_admin_notice' ] );

        add_action( 'wpcf7_mail_sent', [ $this, 'on_cf7_mail_sent' ], 10, 1 );

        if ( function_exists( 'wc_get_order' ) ) {
            add_action( 'woocommerce_before_order_object_save', [ $this, 'on_order_before_save' ], 999, 2 );
            add_action( 'woocommerce_new_order', [ $this, 'on_order_created_candidate' ], 10, 2 );
            add_action( 'woocommerce_after_order_object_save', [ $this, 'on_order_after_save' ], 1, 2 );
            add_filter( 'woocommerce_rest_pre_insert_shop_order_object', [ $this, 'on_rest_order_pre_insert' ], 999, 3 );
            add_action( 'woocommerce_rest_insert_shop_order_object', [ $this, 'on_rest_order_inserted' ], 999, 3 );
        }

        C0DX_TGNotify_Queue_Cron::register( [ $this, 'process_message_queue' ] );
        add_action( 'init', [ $this, 'maybe_repair_queue_schedule' ], 20 );
    }

    public function load_textdomain() {
        load_plugin_textdomain( 'tgnotify', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
    }

}

register_activation_hook( __FILE__, static function() {
    C0DX_TGNotify::initialize_event_sources();
    add_filter( 'cron_schedules', [ C0DX_TGNotify_Queue_Cron::class, 'schedules' ] );
    // A refused cutover does not prevent WordPress from activating the plugin.
    // The settings page and subsequent traffic expose/retry the scheduling failure.
    try {
        C0DX_TGNotify_Queue_Lifecycle::prepare();
    } catch ( Throwable $error ) {
        // A later ordinary request retries preparation; do not break activation.
    }
} );

add_action( 'plugins_loaded', function() {
    new C0DX_TGNotify();
} );
