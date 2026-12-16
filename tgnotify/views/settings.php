<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<div class="wrap">
    <h1><?php esc_html_e( 'c0dx: TGNotify', 'tgnotify' ); ?></h1>

    <div class="notice notice-info tgnotify-queue-summary">
        <?php
        $queue_count = (int) ( $queue_overview['count'] ?? 0 );
        $earliest_attempt = $queue_overview['earliest_attempt'] ?? null;
        $scheduled_time = $queue_overview['scheduled'] ?? null;

        if ( isset( $queue_overview['error'] ) ) {
            echo '<p>' . esc_html( $queue_overview['error'] ) . '</p>';
        } elseif ( $queue_count > 0 ) {
            printf(
                '<p><strong>%s</strong> %s</p>',
                esc_html__( 'Message queue:', 'tgnotify' ),
                esc_html( sprintf( __( 'Notifications awaiting delivery: %d.', 'tgnotify' ), $queue_count ) )
            );
        } else {
            echo '<p>' . esc_html__( 'The message queue is empty.', 'tgnotify' ) . '</p>';
        }

        if ( ! isset( $queue_overview['error'] ) ) {
            printf( '<p>%s</p>', esc_html( sprintf(
                __( 'Ready: %1$d; delayed: %2$d; processing: %3$d; cancelling: %4$d; expired: %5$d.', 'tgnotify' ),
                (int) $queue_overview['due'], (int) $queue_overview['delayed'], (int) $queue_overview['processing'],
                (int) $queue_overview['cancelling'], (int) $queue_overview['expired']
            ) ) );
            if ( ! empty( $queue_overview['blocked_token'] ) ) {
                echo '<p><strong>' . esc_html( sprintf( __( '%d notifications paused because the bot token changed.', 'tgnotify' ), $queue_overview['blocked_token'] ) ) . '</strong></p>';
            }
            if ( ! empty( $queue_overview['capacity_warning'] ) ) {
                echo '<p><strong>' . esc_html__( 'Delivery queue is nearing capacity.', 'tgnotify' ) . '</strong></p>';
            }
            if ( ! empty( $queue_overview['repeated_failure_warning'] ) ) {
                echo '<p><strong>' . esc_html__( 'Repeated delivery failures have been observed over at least ten minutes.', 'tgnotify' ) . '</strong></p>';
            }
            foreach ( [ 'oldest' => __( 'Oldest queued notification: %s', 'tgnotify' ),
                'last_success' => __( 'Last confirmed successful notification: %s', 'tgnotify' ),
                'last_failure' => __( 'Last unsuccessful or incomplete notification: %s', 'tgnotify' ) ] as $key => $label ) {
                if ( ! empty( $queue_overview[$key] ) ) {
                    echo '<p>' . esc_html( sprintf( $label, wp_date( 'd.m.Y H:i:s', $queue_overview[$key] ) ) ) . '</p>';
                }
            }
            if ( ! empty( $queue_overview['last_failure_reasons'] ) ) {
                echo '<p>' . esc_html( sprintf( __( 'Last result codes: %s', 'tgnotify' ), implode( ', ', $queue_overview['last_failure_reasons'] ) ) ) . '</p>';
                if ( in_array( 'message_too_long', $queue_overview['last_failure_reasons'], true ) ) {
                    echo '<p>' . esc_html__( 'Telegram refused an oversized message. Shorten the template or select fewer fields.', 'tgnotify' ) . '</p>';
                }
            }
        }
        if ( $earliest_attempt ) {
            $formatted = wp_date( 'd.m.Y H:i:s', $earliest_attempt );
            echo '<p>' . sprintf( esc_html__( 'Next delivery attempt: %s', 'tgnotify' ), esc_html( $formatted ) ) . '</p>';
        } else {
            echo '<p>' . esc_html__( 'No delivery attempt is scheduled.', 'tgnotify' ) . '</p>';
        }

        if ( $scheduled_time ) {
            $formatted_schedule = wp_date( 'd.m.Y H:i:s', $scheduled_time );
            echo '<p>' . sprintf( esc_html__( 'Next cron event: %s', 'tgnotify' ), esc_html( $formatted_schedule ) ) . '</p>';
        } else {
            echo '<p>' . esc_html__( 'No WP-Cron event is scheduled for the queue.', 'tgnotify' ) . '</p>';
        }
        ?>
    </div>

    <?php if ( $about_content ) : ?>
        <p>
            <button type="button" class="button" id="tgnotify-about-open" aria-haspopup="dialog" aria-expanded="false" aria-controls="tgnotify-about-modal">
                <?php esc_html_e( 'Description and examples', 'tgnotify' ); ?>
            </button>
        </p>
        <div id="tgnotify-about-modal" class="tgnotify-modal" role="dialog" aria-modal="true" aria-labelledby="tgnotify-about-title">
            <div class="tgnotify-modal__backdrop" data-dismiss="modal"></div>
            <div class="tgnotify-modal__dialog" role="document" tabindex="-1">
                <div class="tgnotify-modal__header">
                    <h2 id="tgnotify-about-title"><?php esc_html_e( 'Description and examples', 'tgnotify' ); ?></h2>
                    <button type="button" class="button-link tgnotify-modal__close" data-dismiss="modal" aria-label="<?php esc_attr_e( 'Close', 'tgnotify' ); ?>">&times;</button>
                </div>
                <div class="tgnotify-modal__body">
                    <?php echo $about_content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php C0DX_TGNotify_Updater::render_status(); ?>

    <form method="post" action="options.php">
        <?php
            settings_fields( $this->settings_group );
            do_settings_sections( $this->settings_page_slug );
            submit_button( __( 'Save settings', 'tgnotify' ) );
        ?>
    </form>

    <hr />

    <h2><?php esc_html_e( 'Test actions', 'tgnotify' ); ?></h2>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tgnotify-test-source">
        <?php wp_nonce_field( 'tgnotify_test_order', 'tgnotify_test_order_nonce' ); ?>
        <input type="hidden" name="action" value="tgnotify_send_test_order" />
        <?php submit_button( __( 'Send a test order', 'tgnotify' ), 'secondary', 'submit', false ); ?>
        <p class="description"><?php esc_html_e( 'Send sample order data using the current template.', 'tgnotify' ); ?></p>
    </form>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tgnotify-test-source">
        <?php wp_nonce_field( 'tgnotify_test_cf7', 'tgnotify_test_cf7_nonce' ); ?>
        <input type="hidden" name="action" value="tgnotify_send_test_cf7" />
        <?php submit_button( __( 'Send a test CF7 form', 'tgnotify' ), 'secondary', 'submit', false ); ?>
        <p class="description"><?php esc_html_e( 'Send sample form data using the current CF7 template.', 'tgnotify' ); ?></p>
    </form>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <?php wp_nonce_field( 'tgnotify_test', 'tgnotify_test_nonce' ); ?>
        <input type="hidden" name="action" value="tgnotify_save_test_message" />
        <input type="text" name="tgnotify_test_message" class="regular-text" placeholder="<?php esc_attr_e( 'Test message', 'tgnotify' ); ?>" />
        <?php submit_button( __( 'Send test', 'tgnotify' ), 'secondary', 'submit', false ); ?>
    </form>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tgnotify-clear-queue">
        <?php wp_nonce_field( 'tgnotify_clear_queue', 'tgnotify_clear_queue_nonce' ); ?>
        <input type="hidden" name="action" value="tgnotify_clear_queue" />
        <?php submit_button( __( 'Clear message queue', 'tgnotify' ), 'secondary', 'submit', false ); ?>
    </form>

    <?php if ( $last_error ) : ?>
        <h3><?php esc_html_e( 'Recent delivery problem', 'tgnotify' ); ?></h3>
        <p><?php echo esc_html( wp_date( 'd.m.Y H:i:s', $last_error['at'] ) . ' — ' . $last_error['message'] ); ?></p>
    <?php endif; ?>
</div>
