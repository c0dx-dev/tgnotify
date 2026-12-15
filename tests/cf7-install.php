<?php
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user( (int) get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] )[0] );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline', 'Fixture offline' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true' );
foreach ( [ 'contact-form-7/wp-contact-form-7.php', 'tgnotify/tgnotify.php' ] as $file ) {
    $result = activate_plugin( $file );
    if ( is_wp_error( $result ) || ! is_plugin_active( $file ) ) {
        throw new RuntimeException( 'Cannot activate ' . $file . ( is_wp_error( $result ) ? ': ' . $result->get_error_code() : '' ) );
    }
}
if ( ! defined( 'WPCF7_VERSION' ) || WPCF7_VERSION !== getenv( 'TGNOTIFY_CF7_VERSION' ) ) {
    throw new RuntimeException( 'Unexpected Contact Form 7 version' );
}
echo 'Installed CF7 ' . WPCF7_VERSION . ' and packaged TGNotify' . "\n";
