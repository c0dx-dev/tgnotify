<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div class="card tgnotify-card tgnotify-update-status">
    <h2><?php esc_html_e( 'Plugin updates', 'tgnotify' ); ?></h2>
    <div class="tgnotify-spread tgnotify-update-channel"><span class="description"><?php esc_html_e( 'Update channel', 'tgnotify' ); ?></span><strong><?php echo esc_html( $channel ); ?></strong></div>
    <?php
    $state = match ( $status['state'] ) {
        'current' => 'success',
        'available', 'incompatible', 'no_package' => 'warning',
        'error' => 'error',
        default => 'neutral',
    };
    $icon = match ( $state ) {
        'success' => 'dashicons-yes-alt', 'warning' => 'dashicons-warning',
        'error' => 'dashicons-dismiss', default => 'dashicons-info-outline',
    };
    ?>
    <p class="tgnotify-state tgnotify-state--<?php echo esc_attr( $state ); ?>" role="status"><span class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span><span><?php echo esc_html( self::status_message( $status ) ); ?></span></p>
    <p class="description"><?php esc_html_e( 'Last check', 'tgnotify' ); ?></p>
    <p class="tgnotify-fact-value"><?php echo esc_html( $status['checked_at'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $status['checked_at'] ) : __( 'No data', 'tgnotify' ) ); ?></p>
    <p class="tgnotify-card-bottom tgnotify-actions"><a class="button" href="<?php echo esc_url( self::check_url( 'settings' ) ); ?>"><?php esc_html_e( 'Check for updates', 'tgnotify' ); ?></a>
        <?php $update_url = self::native_update_url( $status ); ?>
        <?php if ( '' !== $update_url ) : ?>
            <a class="button button-primary" id="tgnotify-update-now" href="<?php echo esc_url( $update_url ); ?>"><?php esc_html_e( 'Update now', 'tgnotify' ); ?></a>
        <?php endif; ?>
        <?php if ( 'available' === $status['state'] ) : ?>
            <a href="<?php echo esc_url( is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'Go to installed plugins', 'tgnotify' ); ?></a>
        <?php endif; ?>
        <a href="<?php echo esc_url( self::URI . '/releases' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'GitHub releases', 'tgnotify' ); ?></a>
    </p>
</div>
