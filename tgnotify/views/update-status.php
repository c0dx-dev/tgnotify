<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div class="card tgnotify-update-status">
    <h2><?php esc_html_e( 'Plugin updates', 'tgnotify' ); ?></h2>
    <p><?php echo esc_html( sprintf( __( 'Installed version: %s', 'tgnotify' ), $version ) ); ?> &middot;
        <?php echo esc_html( sprintf( __( 'Update channel: %s', 'tgnotify' ), $channel ) ); ?></p>
    <p role="status"><?php echo esc_html( self::status_message( $status ) ); ?></p>
    <?php if ( $status['checked_at'] ) : ?>
        <p class="description"><?php echo esc_html( sprintf( __( 'Last check: %s', 'tgnotify' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $status['checked_at'] ) ) ); ?></p>
    <?php endif; ?>
    <p><a class="button" href="<?php echo esc_url( self::check_url( 'settings' ) ); ?>"><?php esc_html_e( 'Check for updates', 'tgnotify' ); ?></a>
        <?php if ( 'available' === $status['state'] ) : ?>
            <a href="<?php echo esc_url( is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'Go to installed plugins', 'tgnotify' ); ?></a>
        <?php endif; ?>
        <a href="<?php echo esc_url( self::URI . '/releases' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'GitHub releases', 'tgnotify' ); ?></a>
    </p>
</div>
