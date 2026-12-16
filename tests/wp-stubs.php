<?php
// Lightweight WordPress API doubles for isolated plugin tests.
define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );

class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
class Test_Admin_Stop extends RuntimeException {}

function register_activation_hook( $file, $callback ) { $GLOBALS['activation_callback'] = $callback; }
function add_action( $tag, $callback, $priority = 10, $accepted = 1 ) {
    $GLOBALS['hooks'][$tag][] = [ $callback, $priority, $accepted ];
}
function add_filter( $tag, $callback, $priority = 10, $accepted = 1 ) {
    $GLOBALS['registered_filters'][$tag][] = [ $callback, $priority, $accepted ];
}
function has_filter( $tag ) { return isset( $GLOBALS['filters'][$tag] ); }
function apply_filters( $tag, $value, ...$args ) { return ($GLOBALS['filters'][$tag])( $value, ...$args ); }
function __( $text, $domain = '' ) { return $text; }
function determine_locale() { return 'en_US'; }
function is_multisite() { return false; }
function switch_to_locale( $locale ) { return false; }
function restore_previous_locale() { return false; }
function plugin_dir_path( $path ) { return dirname( $path ) . '/'; }
function plugin_basename( $path ) { return basename( dirname( $path ) ) . '/' . basename( $path ); }
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
function load_plugin_textdomain( ...$args ) { $GLOBALS['language_args'] = $args; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . $path; }
function add_menu_page( $title, $menu, $capability, $slug, ...$args ) { return 'toplevel_page_' . $slug; }
function plugins_url( $path, $plugin ) { return 'https://example.test/wp-content/plugins/' . basename( dirname( $plugin ) ) . '/' . $path; }
function wp_enqueue_code_editor( $args ) { return ( $GLOBALS['code_editor_enabled'] ?? false ) ? [ 'codemirror' => $args['codemirror'] + [ 'mode' => 'htmlmixed' ] ] : false; }
function wp_enqueue_style( ...$args ) { $GLOBALS['admin_assets'][] = array_merge( [ 'style' ], $args ); }
function wp_enqueue_script( ...$args ) { $GLOBALS['admin_assets'][] = array_merge( [ 'script' ], $args ); }
function wp_add_inline_script( ...$args ) { $GLOBALS['admin_assets'][] = array_merge( [ 'inline' ], $args ); return true; }
function current_user_can( $cap ) { return $GLOBALS['allowed'] && 'manage_options' === $cap; }
function wp_die( $message ) { throw new Test_Admin_Stop( 'permission' ); }
function check_admin_referer( $action, $field ) {
    $GLOBALS['nonce_checks'][] = [ $action, $field ];
    if ( ! $GLOBALS['valid_nonce'] ) { throw new Test_Admin_Stop( 'nonce' ); }
}
function wp_safe_redirect( $url ) {
    $GLOBALS['redirect'] = $url;
    throw new Test_Admin_Stop( 'redirect' );
}
function wp_unslash( $value ) { return stripslashes( $value ); }
function register_setting( $group, $name, $args ) { $GLOBALS['settings'][$name] = [ $group, $args ]; }
function add_settings_section( ...$args ) {}
function add_settings_field( ...$args ) {}
function add_settings_error( ...$args ) { $GLOBALS['settings_errors'][] = $args; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
function add_option( $key, $value, ...$args ) {
    if ( array_key_exists( $key, $GLOBALS['options'] ?? [] ) ) { return false; }
    $GLOBALS['options'][$key] = $value;
    return true;
}
function update_option( $key, $value, ...$args ) { $GLOBALS['options'][$key] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['options'][$key] ); return true; }
function get_transient( $key ) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient( $key, $value, $ttl ) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient( $key ) {
    $exists = isset( $GLOBALS['transients'][$key] );
    unset( $GLOBALS['transients'][$key] );
    return $exists;
}
function wp_next_scheduled( $hook ) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_single_event( $time, $hook ) { $GLOBALS['scheduled'][$hook] = $time; return true; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function wp_remote_post( $url, $args ) {
    $GLOBALS['requests'][] = [ 'url' => $url, 'args' => $args, 'body' => json_decode( $args['body'], true, 512, JSON_THROW_ON_ERROR ) ];
    if ( $GLOBALS['responses'] ) { return array_shift( $GLOBALS['responses'] ); }
    return [ 'code' => 200, 'body' => '{"ok":true,"result":{"message_id":1}}' ];
}
function wp_remote_retrieve_response_code( $response ) { return $response['code']; }
function wp_remote_retrieve_body( $response ) { return $response['body']; }
function sanitize_text_field( $value ) { return is_scalar( $value ) ? trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ) : ''; }
function sanitize_textarea_field( $value ) { return is_scalar( $value ) ? trim( strip_tags( (string) $value ) ) : ''; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false ); }
function esc_url( $value ) { return $value; }
function esc_url_raw( $value ) { return $value; }
// These doubles intentionally do not emulate the WordPress HTML sanitizer.
function wp_kses( $value, $tags ) { return $value; }
function wp_kses_post( $value ) { return $value; }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function absint( $value ) { return abs( (int) $value ); }

if ( ! in_array( '--without-wc', $argv, true ) ) {
    class WC_Order {
        public array $meta = [];
        public string $status = 'pending';
        public int $meta_saves = 0;
        public function get_id() { return 42; }
        public function get_status() { return $this->status; }
        public function get_items() { return [ new Test_Item() ]; }
        public function get_formatted_order_total() { return '<span>25.00 USD</span>'; }
        public function get_formatted_billing_full_name() { return 'Sample & Co'; }
        public function get_billing_first_name() { return 'Sample'; }
        public function get_billing_last_name() { return 'Customer'; }
        public function get_billing_phone() { return '5550100'; }
        public function get_billing_email() { return 'customer@example.test'; }
        public function get_customer_note() { return ''; }
        public function get_total() { return '25.00'; }
        public function get_currency() { return 'USD'; }
        public function get_edit_order_url() { return 'https://example.test/wp-admin/order/42'; }
        public function get_meta( $key, $single ) { return $this->meta[$key] ?? ''; }
        public function update_meta_data( $key, $value ) { $this->meta[$key] = $value; }
        public function delete_meta_data( $key ) { unset( $this->meta[$key] ); }
        public function save_meta_data() { ++$this->meta_saves; }
    }
    class Test_Item {
        public function get_quantity() { return 2; }
        public function get_name() { return 'Sample product'; }
    }
    function wc_get_order_status_name( $status ) { return [ 'pending' => 'Pending payment', 'processing' => 'Processing' ][$status] ?? $status; }
    function wc_get_order( $id ) { return $id === 42 ? $GLOBALS['order'] : null; }
    function wc_price( $total, $args ) { return number_format( $total, 2 ) . ' ' . $args['currency']; }
}
if ( ! in_array( '--without-cf7', $argv, true ) ) {
    class WPCF7_Submission {
        public static ?self $instance = null;
        public array $data = [];
        public static function get_instance() { return self::$instance; }
        public function get_posted_data() { return $this->data; }
    }
}
class Test_Form {
    public function id() { return 7; }
    public function title() { return 'Sample form'; }
}
