<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Admin {
    private function set_admin_notice( string $message, string $type = 'success' ): void {
        set_transient( $this->notice_transient_key, [
            'message' => $message,
            'type'    => $type,
        ], MINUTE_IN_SECONDS );
    }

    private function get_send_result_summary( $result, string $success_message ): string {
        if ( is_array( $result ) && ! empty( $result['queued'] ) ) {
            return ! empty( $result['schedule_warning'] )
                ? __( 'Notification accepted, but delivery scheduling could not be confirmed.', 'tgnotify' )
                : __( 'Notification added to the delivery queue.', 'tgnotify' );
        }

        if ( is_array( $result ) && isset( $result['sent'] ) ) {
            $summary = sprintf(
                /* translators: 1: success message, 2: number of destination chats */
                __( '%1$s Delivered to chats: %2$d.', 'tgnotify' ),
                $success_message,
                (int) $result['sent']
            );
            return ! empty( $result['schedule_warning'] )
                ? $summary . ' ' . __( 'Background maintenance scheduling could not be confirmed.', 'tgnotify' )
                : $summary;
        }

        return $success_message;
    }

    public function add_admin_menu() {
        $icon = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24"><path fill="black" fill-rule="evenodd" d="M2 10.5 22 2 17 22 10 15 6 19 7 12.5ZM7.9 12.1l1.5 2L18 5.5Z"/></svg>' );

        add_menu_page(
            __( 'c0dx: TGNotify', 'tgnotify' ),
            __( 'TGNotify', 'tgnotify' ),
            'manage_options',
            $this->settings_page_slug,
            [ $this, 'settings_page' ],
            $icon,
            81
        );
    }

    private function get_settings_page_url(): string {
        return admin_url( 'admin.php?page=' . $this->settings_page_slug );
    }

    public function plugin_action_links( array $links ): array {
        $settings_link = sprintf(
            '<a href="%1$s">%2$s</a>',
            esc_url( $this->get_settings_page_url() ),
            esc_html__( 'Settings', 'tgnotify' )
        );

        array_unshift( $links, $settings_link );
        return $links;
    }

    public function render_bot_token_field() {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $option_name = $this->option_prefix . 'bot_token';
        $value = (string) get_option( $option_name, '' );

        if ( defined( 'TGNOTIFY_BOT_TOKEN' ) && TGNOTIFY_BOT_TOKEN ) {
            printf(
                '<input type="password" id="tgnotify-bot-token" value="%1$s" class="regular-text" disabled autocomplete="new-password" />' .
                '<input type="hidden" name="%2$s" value="__TGNOTIFY_KEEP_EXISTING__" />' .
                '<p class="description">%3$s</p>',
                esc_attr( '••••••••••••' ),
                esc_attr( $option_name ),
                esc_html__( 'The token is defined by TGNOTIFY_BOT_TOKEN and is not shown in the interface.', 'tgnotify' )
            );
        } else {
            printf(
                '<input type="password" id="tgnotify-bot-token" name="%1$s" value="%2$s" class="regular-text" autocomplete="new-password" />' .
                '<p class="description">%3$s</p>',
                esc_attr( $option_name ),
                esc_attr( $value ),
                esc_html__( 'Token from BotFather, for example 123456:ABC-DEF...', 'tgnotify' )
            );
            echo '<p><button type="button" class="button" id="tgnotify-token-toggle" aria-controls="tgnotify-bot-token" aria-pressed="false" hidden>' .
                esc_html__( 'Show token', 'tgnotify' ) . '</button> ' .
                '<button type="button" class="button" id="tgnotify-token-copy" hidden>' .
                esc_html__( 'Copy token', 'tgnotify' ) . '</button> ' .
                '<span id="tgnotify-token-feedback" role="status" aria-live="polite"></span></p>';
        }

        echo '<p class="description">' .
            esc_html__( 'Create a bot and obtain a token:', 'tgnotify' ) .
            ' <a href="https://t.me/BotFather" target="_blank" rel="noopener noreferrer">@BotFather</a>.</p>';
    }

    public function render_chat_ids_field() {
        $option_name = $this->option_prefix . 'chat_recipients';
        $recipients = $this->get_chat_recipients();

        if ( empty( $recipients ) ) {
            $recipients[] = [
                'id'    => '',
                'label' => '',
                'wc' => true,
                'cf7' => true,
            ];
        }

        echo '<div id="tgnotify-chat-recipient-list" data-next-index="' .
            esc_attr( (string) count( $recipients ) ) . '">';

        foreach ( $recipients as $index => $recipient ) {
            $id = (string) ( $recipient['id'] ?? '' );
            $label = (string) ( $recipient['label'] ?? '' );

            echo '<div class="tgnotify-chat-recipient-row">';

            printf(
                '<input type="text" class="regular-text tgnotify-chat-id" name="%1$s[%2$d][id]" value="%3$s" placeholder="%4$s" autocomplete="off" />',
                esc_attr( $option_name ),
                (int) $index,
                esc_attr( $id ),
                esc_attr__( 'Chat ID', 'tgnotify' )
            );

            printf(
                '<input type="text" class="regular-text tgnotify-chat-label" name="%1$s[%2$d][label]" value="%3$s" placeholder="%4$s" />',
                esc_attr( $option_name ),
                (int) $index,
                esc_attr( $label ),
                esc_attr__( 'Description (name, channel, etc.)', 'tgnotify' )
            );

            echo '<span class="tgnotify-recipient-sources">';
            foreach ( [ 'wc' => 'WooCommerce', 'cf7' => 'CF7' ] as $source => $caption ) {
                printf( '<label><input type="checkbox" name="%1$s[%2$d][%3$s]" value="1" %4$s /> %5$s</label> ',
                    esc_attr( $option_name ), (int) $index, esc_attr( $source ),
                    checked( ! empty( $recipient[$source] ), true, false ), esc_html( $caption ) );
            }
            echo '</span>';

            echo '<button type="button" class="button button-link-delete tgnotify-remove-recipient">' .
                esc_html__( 'Remove', 'tgnotify' ) .
                '</button>';

            echo '</div>';
        }

        echo '</div>';

        echo '<p><button type="button" class="button" id="tgnotify-add-recipient">' .
            esc_html__( 'Add recipient', 'tgnotify' ) .
            '</button></p>';

        echo '<details class="tgnotify-bulk-import">';
        echo '<summary>' . esc_html__( 'Bulk Chat ID input', 'tgnotify' ) . '</summary>';
        echo '<p class="description">' .
            esc_html__( 'Enter IDs separated by newlines, commas or semicolons. Optionally use ID | Name.', 'tgnotify' ) .
            '</p>';
        printf( '<textarea id="tgnotify-chat-bulk" rows="4" class="large-text code" placeholder="%s"></textarea>', esc_attr( __( "200012345 | Alex\n-100123456789 | Work group", 'tgnotify' ) ) );
        echo '<p><button type="button" class="button" id="tgnotify-import-recipients">' .
            esc_html__( 'Convert to rows', 'tgnotify' ) .
            '</button></p>';
        echo '</details>';

        echo '<p class="description">' .
            esc_html__( 'A personal chat ID usually looks like 200012345. Group or channel IDs are negative and often start with -100, for example -100123456789. A public channel may also be specified as @channelusername.', 'tgnotify' ) .
            '</p>';

        echo '<p class="description">' .
            esc_html__( 'The description is used only in the administration area and is not sent to Telegram.', 'tgnotify' ) .
            '</p>';

        if ( defined( 'TGNOTIFY_CHAT_IDS' ) && TGNOTIFY_CHAT_IDS ) {
            echo '<p class="description"><strong>' .
                esc_html__( 'Note:', 'tgnotify' ) .
                '</strong> ' .
                esc_html__( 'The TGNOTIFY_CHAT_IDS constant overrides delivery recipients. The saved rows remain available as labels and fallback configuration.', 'tgnotify' ) .
                '</p>';
        }

        echo '<div id="tgnotify-chat-ids-feedback" class="notice notice-error" style="display:none;margin-top:8px;"><p></p></div>';
    }

    public function render_parse_mode_field() {
        $value = get_option( $this->option_prefix . 'parse_mode', 'HTML' );
        printf(
            '<select id="tgnotify-parse-mode" name="%1$s">' .
            '<option value="HTML" %2$s>HTML</option>' .
            '<option value="MarkdownV2" %3$s>MarkdownV2</option>' .
            '</select>',
            esc_attr( $this->option_prefix . 'parse_mode' ),
            selected( $value, 'HTML', false ),
            selected( $value, 'MarkdownV2', false )
        );
        echo '<p class="description">' . esc_html__( 'Determines how messages are formatted in Telegram. HTML uses tags; MarkdownV2 uses special characters and escaping.', 'tgnotify' ) . '</p>';
    }

    public function render_send_async_field() {
        $value = (bool) get_option( $this->option_prefix . 'send_async', false );
        printf(
            '<label><input type="checkbox" name="%1$s" value="1" %2$s /> %3$s</label>',
            esc_attr( $this->option_prefix . 'send_async' ),
            checked( $value, true, false ),
            esc_html__( 'Send in the background without waiting for Telegram in the current request.', 'tgnotify' )
        );
    }

    public function render_enable_wc_field() {
        $value = (bool) get_option( $this->option_prefix . 'enable_wc_notifications', true );
        printf(
            '<label><input type="checkbox" name="%1$s" value="1" %2$s /> %3$s</label>',
            esc_attr( $this->option_prefix . 'enable_wc_notifications' ),
            checked( $value, true, false ),
            esc_html__( 'Enable WooCommerce order notifications.', 'tgnotify' )
        );
    }

    public function render_enable_wc_status_field() {
        $value = (bool) get_option( $this->option_prefix . 'enable_wc_status_notifications', false );
        printf(
            '<label><input type="checkbox" name="%1$s" value="1" %2$s /> %3$s</label>',
            esc_attr( $this->option_prefix . 'enable_wc_status_notifications' ),
            checked( $value, true, false ),
            esc_html__( 'Also notify about subsequent order status changes.', 'tgnotify' )
        );
        echo '<p class="description">' . esc_html__( 'Only new status events are affected; accepted notifications remain in the queue.', 'tgnotify' ) . '</p>';
    }

    public function render_enable_cf7_field() {
        $value = (bool) get_option( $this->option_prefix . 'enable_cf7_notifications', true );
        printf(
            '<label><input type="checkbox" name="%1$s" value="1" %2$s /> %3$s</label>',
            esc_attr( $this->option_prefix . 'enable_cf7_notifications' ),
            checked( $value, true, false ),
            esc_html__( 'Enable Contact Form 7 notifications.', 'tgnotify' )
        );
    }

    public function render_cf7_forms_field() {
        $selected = $this->get_cf7_enabled_form_ids();

        if ( ! post_type_exists( 'wpcf7_contact_form' ) ) {
            echo '<p>' . esc_html__( 'Contact Form 7 is not installed or active.', 'tgnotify' ) . '</p>';
            return;
        }

        $forms = get_posts( [
            'post_type'      => 'wpcf7_contact_form',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ] );

        if ( empty( $forms ) ) {
            echo '<p>' . esc_html__( 'No forms available.', 'tgnotify' ) . '</p>';
            return;
        }

        echo '<input type="hidden" name="' . esc_attr( $this->option_prefix . 'cf7_enabled_forms' ) . '[]" value="" />';

        echo '<p>' . esc_html__( 'If no forms are selected, notifications are sent for all forms.', 'tgnotify' ) . '</p>';

        foreach ( $forms as $form ) {
            $form_id = (int) $form->ID;
            $form_title = get_the_title( $form_id );
            $is_checked = in_array( $form_id, $selected, true );

            printf(
                '<label style="display:block;margin-bottom:4px;"><input type="checkbox" name="%1$s[]" value="%2$d" %3$s /> %4$s (ID: %2$d)</label>',
                esc_attr( $this->option_prefix . 'cf7_enabled_forms' ),
                $form_id,
                checked( $is_checked, true, false ),
                esc_html( $form_title )
            );
        }
    }

    public function render_templates_section_intro() {
        echo '<p>' . esc_html__( 'Use placeholders that will be replaced with actual values.', 'tgnotify' ) . '</p>';
        echo '<p>' . esc_html__( 'Leave a template empty to use the default for the selected format. Existing custom templates are not converted when the format changes.', 'tgnotify' ) . '</p>';
        echo '<p>' . esc_html__( 'Telegram allows 4096 characters after formatting. Oversized messages are refused without truncation or splitting.', 'tgnotify' ) . '</p>';
        echo '<p><strong>' . esc_html__( 'Available placeholders', 'tgnotify' ) . '</strong></p>';
        echo '<ul>';
        echo '<li><code>{order_id}</code>, <code>{from_status}</code>, <code>{to_status}</code>, <code>{customer_name}</code>, <code>{phone}</code>, <code>{email}</code>, <code>{total}</code>, <code>{items}</code>, <code>{order_link}</code></li>';
        echo '<li><code>{form_title}</code>, <code>{all_fields}</code>, <code>{field_{field_name}}</code></li>';
        echo '</ul>';
    }

    public function render_order_template_field() {
        $value = get_option( $this->option_prefix . 'order_template', '' );
        $parse_mode = get_option( $this->option_prefix . 'parse_mode', 'HTML' );
        printf(
            '<textarea id="tgnotify-order-template" name="%1$s" rows="8" class="large-text code" placeholder="%3$s">%2$s</textarea>',
            esc_attr( $this->option_prefix . 'order_template' ),
            esc_textarea( $value ), esc_attr( $this->get_default_order_template( $parse_mode ) )
        );
        if ( 'MarkdownV2' === $parse_mode ) {
            echo '<p class="description">' . esc_html__( 'In MarkdownV2, escape reserved characters _ * [ ] ( ) ~ ` > # + - = | { } . ! with a backslash. Escape the backslash itself with another backslash.', 'tgnotify' ) . '</p>';
        }
    }

    public function render_cf7_template_field() {
        $value = get_option( $this->option_prefix . 'cf7_template', '' );
        $parse_mode = get_option( $this->option_prefix . 'parse_mode', 'HTML' );
        printf(
            '<textarea id="tgnotify-cf7-template" name="%1$s" rows="8" class="large-text code" placeholder="%3$s">%2$s</textarea>',
            esc_attr( $this->option_prefix . 'cf7_template' ),
            esc_textarea( $value ), esc_attr( $this->get_default_cf7_template( $parse_mode ) )
        );
        if ( 'MarkdownV2' === $parse_mode ) {
            echo '<p class="description">' . esc_html__( 'In MarkdownV2, escape reserved characters _ * [ ] ( ) ~ ` > # + - = | { } . ! with a backslash. Escape the backslash itself with another backslash.', 'tgnotify' ) . '</p>';
        }
    }

    public function render_stored_admin_notice() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $notice = get_transient( $this->notice_transient_key );
        if ( ! $notice || empty( $notice['message'] ) ) {
            return;
        }

        delete_transient( $this->notice_transient_key );

        $type = sanitize_html_class( $notice['type'] ?? 'info' );
        printf(
            '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
            esc_attr( $type ),
            esc_html( $notice['message'] )
        );
    }

    public function settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $last_error = $this->get_delivery_error();
        $about_content = $this->get_about_content();
        $queue_overview = $this->get_queue_status_overview();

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
                <div id="tgnotify-about-modal" class="tgnotify-modal" role="dialog" aria-modal="true" aria-labelledby="tgnotify-about-title" style="display:none;">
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
                <style>
                    .tgnotify-modal {
                        position: fixed;
                        top: 0;
                        left: 0;
                        right: 0;
                        bottom: 0;
                        z-index: 100000;
                    }
                    .tgnotify-modal__backdrop {
                        position: absolute;
                        inset: 0;
                        background: rgba(0,0,0,0.5);
                    }
                    .tgnotify-modal__dialog {
                        position: relative;
                        max-width: 860px;
                        margin: 60px auto;
                        background: #fff;
                        border-radius: 6px;
                        box-shadow: 0 20px 45px rgba(0,0,0,0.3);
                        max-height: calc(100vh - 120px);
                        display: flex;
                        flex-direction: column;
                    }
                    .tgnotify-modal__header {
                        display: flex;
                        align-items: center;
                        justify-content: space-between;
                        padding: 16px 20px;
                        border-bottom: 1px solid #e2e4e7;
                    }
                    .tgnotify-modal__body {
                        padding: 0 20px 20px;
                        overflow: auto;
                    }
                    .tgnotify-modal__close {
                        font-size: 26px;
                        line-height: 1;
                        color: #646970;
                    }
                    .tgnotify-modal__close:hover,
                    .tgnotify-modal__close:focus {
                        color: #1d2327;
                    }
                    .tgnotify-modal .tgnotify-about-content h1,
                    .tgnotify-modal .tgnotify-about-content h2 {
                        margin-top: 1.2em;
                    }
                    .tgnotify-modal .tgnotify-about-content pre {
                        background: #f6f7f7;
                        padding: 12px;
                        overflow: auto;
                        border-radius: 4px;
                    }
                    .tgnotify-invalid {
                        border-color: #d63638 !important;
                        box-shadow: 0 0 0 1px rgba(214, 54, 56, 0.2);
                    }
                    #tgnotify-chat-ids-feedback {
                        max-width: 760px;
                    }
                    .tgnotify-chat-recipient-row {
                        display: grid;
                        grid-template-columns: minmax(150px, 1fr) minmax(150px, 1fr) auto auto;
                        gap: 8px;
                        align-items: center;
                        max-width: 900px;
                        margin-bottom: 8px;
                    }
                    .tgnotify-chat-recipient-row .regular-text {
                        width: 100%;
                    }
                    .tgnotify-bulk-import {
                        max-width: 900px;
                        margin: 12px 0;
                        padding: 10px 12px;
                        border: 1px solid #c3c4c7;
                        background: #fff;
                    }
                    .tgnotify-bulk-import summary {
                        cursor: pointer;
                        font-weight: 600;
                    }
                    @media (max-width: 782px) {
                        .tgnotify-chat-recipient-row {
                            grid-template-columns: 1fr;
                        }
                        .tgnotify-chat-recipient-row .tgnotify-remove-recipient {
                            justify-self: start;
                        }
                    }
                </style>
                <script>
                ( function( $ ) {
                    $( function() {
                        var $modal = $( '#tgnotify-about-modal' );
                        var $openBtn = $( '#tgnotify-about-open' );

                        function closeModal() {
                            $modal.hide();
                            $openBtn.attr( 'aria-expanded', 'false' ).focus();
                            $( document.body ).removeClass( 'modal-open' );
                        }

                        $openBtn.on( 'click', function() {
                            $modal.show();
                            $openBtn.attr( 'aria-expanded', 'true' );
                            $( document.body ).addClass( 'modal-open' );
                            $modal.find( '.tgnotify-modal__dialog' ).focus();
                        } );

                        $modal.on( 'click', '[data-dismiss="modal"]', function() {
                            closeModal();
                        } );

                        $( document ).on( 'keyup', function( event ) {
                            if ( event.key === 'Escape' && $modal.is( ':visible' ) ) {
                                closeModal();
                            }
                        } );

                        var $token = $( '#tgnotify-bot-token' );
                        var $tokenToggle = $( '#tgnotify-token-toggle' );
                        var $tokenCopy = $( '#tgnotify-token-copy' );
                        var $tokenFeedback = $( '#tgnotify-token-feedback' );
                        if ( $token.length && ! $token.prop( 'disabled' ) && $tokenToggle.length ) {
                            var showToken = <?php echo wp_json_encode( __( 'Show token', 'tgnotify' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
                            var hideToken = <?php echo wp_json_encode( __( 'Hide token', 'tgnotify' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
                            var copied = <?php echo wp_json_encode( __( 'Token copied.', 'tgnotify' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
                            var copyFailed = <?php echo wp_json_encode( __( 'Could not copy the token. Show it and copy it manually.', 'tgnotify' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
                            var emptyToken = <?php echo wp_json_encode( __( 'No token to copy.', 'tgnotify' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
                            $tokenToggle.add( $tokenCopy ).prop( 'hidden', false );
                            $tokenToggle.on( 'click', function() {
                                var show = $token.attr( 'type' ) === 'password';
                                $token.attr( 'type', show ? 'text' : 'password' );
                                $tokenToggle.attr( 'aria-pressed', show ? 'true' : 'false' ).text( show ? hideToken : showToken );
                                $tokenFeedback.text( '' );
                            } );
                            $tokenCopy.on( 'click', function() {
                                var value = $token.val() || '';
                                if ( ! value ) { $tokenFeedback.text( emptyToken ); return; }
                                if ( navigator.clipboard && typeof navigator.clipboard.writeText === 'function' ) {
                                    navigator.clipboard.writeText( value ).then(
                                        function() { $tokenFeedback.text( copied ); },
                                        function() { $tokenFeedback.text( copyFailed ); }
                                    );
                                } else {
                                    $tokenFeedback.text( copyFailed );
                                }
                            } );
                            $token.on( 'input', function() { $tokenFeedback.text( '' ); } );
                        }

                        var $recipientList = $( '#tgnotify-chat-recipient-list' );
                        var $feedback = $( '#tgnotify-chat-ids-feedback' );
                        var recipientOptionName = <?php echo wp_json_encode( $this->option_prefix . 'chat_recipients', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
                        var deleteMessage = <?php echo wp_json_encode( __( 'Remove this recipient?', 'tgnotify' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
                        var invalidMessage = <?php echo wp_json_encode( __( 'Check the chat ID. Use a numeric ID, a negative group/channel ID or @channelusername.', 'tgnotify' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;

                        var chatIdPlaceholder = <?php echo wp_json_encode( __( 'Chat ID', 'tgnotify' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
                        var labelPlaceholder = <?php echo wp_json_encode( __( 'Description (name, channel, etc.)', 'tgnotify' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
                        var removeLabel = <?php echo wp_json_encode( __( 'Remove', 'tgnotify' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;

                        function createRecipientRow( id, label ) {
                            var index = parseInt( $recipientList.attr( 'data-next-index' ), 10 ) || 0;
                            $recipientList.attr( 'data-next-index', index + 1 );
                            var prefix = recipientOptionName + '[' + index + ']';
                            var $row = $( '<div>' ).addClass( 'tgnotify-chat-recipient-row' );
                            var $id = $( '<input>' ).attr( {
                                type: 'text', name: prefix + '[id]', placeholder: chatIdPlaceholder, autocomplete: 'off'
                            } ).addClass( 'regular-text tgnotify-chat-id' ).val( id );
                            var $label = $( '<input>' ).attr( {
                                type: 'text', name: prefix + '[label]', placeholder: labelPlaceholder
                            } ).addClass( 'regular-text tgnotify-chat-label' ).val( label );
                            var $sources = $( '<span>' ).addClass( 'tgnotify-recipient-sources' );
                            [ [ 'wc', 'WooCommerce' ], [ 'cf7', 'CF7' ] ].forEach( function( source ) {
                                var $checkbox = $( '<input>' ).attr( {
                                    type: 'checkbox', name: prefix + '[' + source[0] + ']', value: '1'
                                } ).prop( 'checked', true );
                                $sources.append( $( '<label>' ).append( $checkbox ).append( document.createTextNode( ' ' + source[1] ) ) );
                            } );
                            var $remove = $( '<button>' ).attr( 'type', 'button' )
                                .addClass( 'button button-link-delete tgnotify-remove-recipient' ).text( removeLabel );
                            return $row.append( $id, $label, $sources, $remove );
                        }

                        function isValidChatId( value ) {
                            return /^-?\d+$/.test( value ) || /^@[A-Za-z0-9_]{5,}$/.test( value );
                        }

                        function validateRecipientRows() {
                            var invalid = [];

                            $recipientList.find( '.tgnotify-chat-id' ).each( function() {
                                var $field = $( this );
                                var value = ( $field.val() || '' ).trim();

                                if ( value === '' ) {
                                    $field.removeClass( 'tgnotify-invalid' );
                                    return;
                                }

                                if ( ! isValidChatId( value ) ) {
                                    invalid.push( value );
                                    $field.addClass( 'tgnotify-invalid' );
                                } else {
                                    $field.removeClass( 'tgnotify-invalid' );
                                }
                            } );

                            if ( invalid.length ) {
                                $feedback.show().find( 'p' ).text(
                                    invalidMessage + ' ' + invalid.join( ', ' )
                                );
                                return false;
                            }

                            $feedback.hide().find( 'p' ).text( '' );
                            return true;
                        }

                        $( '#tgnotify-add-recipient' ).on( 'click', function() {
                            $recipientList.append( createRecipientRow( '', '' ) );
                            $recipientList.find( '.tgnotify-chat-id' ).last().focus();
                        } );

                        $recipientList.on( 'click', '.tgnotify-remove-recipient', function() {
                            if ( ! window.confirm( deleteMessage ) ) {
                                return;
                            }

                            $( this ).closest( '.tgnotify-chat-recipient-row' ).remove();

                            if ( ! $recipientList.children().length ) {
                                $recipientList.append( createRecipientRow( '', '' ) );
                            }

                            validateRecipientRows();
                        } );

                        $( '#tgnotify-import-recipients' ).on( 'click', function() {
                            var raw = $( '#tgnotify-chat-bulk' ).val() || '';
                            var parts = raw.split( /[\r\n,;]+/ );
                            var existing = {};

                            $recipientList.find( '.tgnotify-chat-id' ).each( function() {
                                var value = ( $( this ).val() || '' ).trim();
                                if ( value ) {
                                    existing[ value ] = true;
                                }
                            } );

                            parts.forEach( function( item ) {
                                item = item.trim();
                                if ( ! item ) {
                                    return;
                                }

                                var pair = item.split( '|' );
                                var id = ( pair.shift() || '' ).trim();
                                var label = pair.join( '|' ).trim();

                                if ( ! id || existing[ id ] ) {
                                    return;
                                }

                                var $emptyRow = $recipientList.find( '.tgnotify-chat-recipient-row' ).filter( function() {
                                    return ( $( this ).find( '.tgnotify-chat-id' ).val() || '' ).trim() === '';
                                } ).first();

                                if ( $emptyRow.length ) {
                                    $emptyRow.find( '.tgnotify-chat-id' ).val( id );
                                    $emptyRow.find( '.tgnotify-chat-label' ).val( label );
                                    $emptyRow.find( '.tgnotify-recipient-sources input' ).prop( 'checked', true );
                                } else {
                                    $recipientList.append( createRecipientRow( id, label ) );
                                }

                                existing[ id ] = true;
                            } );

                            $( '#tgnotify-chat-bulk' ).val( '' );
                            validateRecipientRows();
                        } );

                        $recipientList.on( 'input blur', '.tgnotify-chat-id', validateRecipientRows );

                        $( 'form[action="options.php"]' ).on( 'submit', function( event ) {
                            if ( ! validateRecipientRows() ) {
                                event.preventDefault();
                                $recipientList.find( '.tgnotify-invalid' ).first().focus();
                            }
                        } );

                        validateRecipientRows();
                    } );
                } )( window.jQuery );
                </script>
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
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:15px;">
                <?php wp_nonce_field( 'tgnotify_test_order', 'tgnotify_test_order_nonce' ); ?>
                <input type="hidden" name="action" value="tgnotify_send_test_order" />
                <?php submit_button( __( 'Send a test order', 'tgnotify' ), 'secondary', 'submit', false ); ?>
                <p class="description"><?php esc_html_e( 'Send sample order data using the current template.', 'tgnotify' ); ?></p>
            </form>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:15px;">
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

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:15px;">
                <?php wp_nonce_field( 'tgnotify_clear_queue', 'tgnotify_clear_queue_nonce' ); ?>
                <input type="hidden" name="action" value="tgnotify_clear_queue" />
                <?php submit_button( __( 'Clear message queue', 'tgnotify' ), 'secondary', 'submit', false ); ?>
            </form>

            <?php if ( $last_error ) : ?>
                <h3><?php esc_html_e( 'Recent delivery problem', 'tgnotify' ); ?></h3>
                <p><?php echo esc_html( wp_date( 'd.m.Y H:i:s', $last_error['at'] ) . ' — ' . $last_error['message'] ); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }

    public function handle_test_message() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html( __( 'Access denied.', 'tgnotify' ) ) );
        }

        check_admin_referer( 'tgnotify_test', 'tgnotify_test_nonce' );

        $msg = isset( $_POST['tgnotify_test_message'] ) ? sanitize_text_field( wp_unslash( $_POST['tgnotify_test_message'] ) ) : 'Test message';
        $res = $this->send_message_to_configured_chats( $msg );

        if ( is_wp_error( $res ) ) {
            $this->set_admin_notice( $res->get_error_message(), 'error' );
        } else {
            $summary = $this->get_send_result_summary( $res, __( 'Test sent.', 'tgnotify' ) );
            $this->set_admin_notice( $summary, ! empty( $res['schedule_warning'] ) ? 'warning' : 'success' );
        }

        $redirect = $this->get_settings_page_url();
        wp_safe_redirect( $redirect );
        exit;
    }

    public function handle_send_test_order() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html( __( 'Access denied.', 'tgnotify' ) ) );
        }

        check_admin_referer( 'tgnotify_test_order', 'tgnotify_test_order_nonce' );

        $parse_mode = get_option( $this->option_prefix . 'parse_mode', 'HTML' );
        if ( ! in_array( $parse_mode, [ 'HTML', 'MarkdownV2' ], true ) ) {
            $parse_mode = 'HTML';
        }

        $sample = [
            'order_id'      => 12345,
            'from_status'   => 'pending',
            'to_status'     => 'processing',
            'customer_name' => $this->with_site_locale( static fn() => __( 'Alex Smith', 'tgnotify' ) ),
            'phone'         => $this->with_site_locale( static fn() => __( '+1 202 555 0100', 'tgnotify' ) ),
            'email'         => 'test@example.com',
            'total'         => $this->with_site_locale( static fn() => __( '105.00 USD', 'tgnotify' ) ),
            'items'         => $this->with_site_locale( static fn() => __( "1 × Sample product\n2 × Accessory", 'tgnotify' ) ),
            'order_link'    => admin_url( 'edit.php?post_type=shop_order' ),
        ];

        $placeholders = [
            '{order_id}'      => $sample['order_id'],
            '{from_status}'   => $this->prepare_text_for_parse_mode( $sample['from_status'], $parse_mode ),
            '{to_status}'     => $this->prepare_text_for_parse_mode( $sample['to_status'], $parse_mode ),
            '{customer_name}' => $this->prepare_text_for_parse_mode( $sample['customer_name'], $parse_mode ),
            '{phone}'         => $this->prepare_text_for_parse_mode( $sample['phone'], $parse_mode ),
            '{email}'         => $this->prepare_text_for_parse_mode( $sample['email'], $parse_mode ),
            '{total}'         => $this->prepare_text_for_parse_mode( $sample['total'], $parse_mode ),
            '{items}'         => $this->prepare_text_for_parse_mode( $sample['items'], $parse_mode ),
            '{order_link}'    => $this->prepare_url_for_parse_mode( $sample['order_link'], $parse_mode ),
        ];

        $template = get_option( $this->option_prefix . 'order_template', '' );
        if ( ! is_string( $template ) || '' === $template ) { $template = $this->get_default_order_template( $parse_mode ); }
        $message  = strtr( $template, $placeholders );
        $message  = $this->apply_filters_safely( 'tgnotify_order_message', $message, null );

        $result = $this->send_message_to_configured_chats( $message, [], 'wc', 'test' );

        if ( is_wp_error( $result ) ) {
            $this->set_admin_notice( $result->get_error_message(), 'error' );
        } else {
            $summary = $this->get_send_result_summary( $result, __( 'Test order sent.', 'tgnotify' ) );
            $this->set_admin_notice( $summary, ! empty( $result['schedule_warning'] ) ? 'warning' : 'success' );
        }

        wp_safe_redirect( $this->get_settings_page_url() );
        exit;
    }

    public function handle_send_test_cf7() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html( __( 'Access denied.', 'tgnotify' ) ) );
        }

        check_admin_referer( 'tgnotify_test_cf7', 'tgnotify_test_cf7_nonce' );

        $parse_mode = get_option( $this->option_prefix . 'parse_mode', 'HTML' );
        if ( ! in_array( $parse_mode, [ 'HTML', 'MarkdownV2' ], true ) ) {
            $parse_mode = 'HTML';
        }

        $fields = [
            'name'    => $this->with_site_locale( static fn() => __( 'Alex Smith', 'tgnotify' ) ),
            'email'   => 'test@example.com',
            'phone'   => $this->with_site_locale( static fn() => __( '+1 202 555 0100', 'tgnotify' ) ),
            'message' => $this->with_site_locale( static fn() => __( 'Hello! I would like to know the delivery time.', 'tgnotify' ) ),
        ];

        $template = get_option( $this->option_prefix . 'cf7_template', '' );
        if ( ! is_string( $template ) || '' === $template ) { $template = $this->get_default_cf7_template( $parse_mode ); }
        $message = $this->format_cf7_message( $template, $this->with_site_locale( static fn() => __( 'Test form', 'tgnotify' ) ), $fields, $parse_mode );

        $message = $this->apply_filters_safely( 'tgnotify_cf7_message', $message, null, $fields );

        $result = $this->send_message_to_configured_chats( $message, [], 'cf7', 'test' );

        if ( is_wp_error( $result ) ) {
            $this->set_admin_notice( $result->get_error_message(), 'error' );
        } else {
            $summary = $this->get_send_result_summary( $result, __( 'CF7 test sent.', 'tgnotify' ) );
            $this->set_admin_notice( $summary, ! empty( $result['schedule_warning'] ) ? 'warning' : 'success' );
        }

        wp_safe_redirect( $this->get_settings_page_url() );
        exit;
    }

    private function get_about_content(): string {
        if ( empty( $this->about_file_path ) || ! file_exists( $this->about_file_path ) ) {
            return '';
        }

        // Only packaged, fixed paths; never derive a filesystem path from a request locale.
        $path = 'ru_RU' === determine_locale() ? $this->about_file_path : dirname( $this->about_file_path ) . '/about.en.html';
        if ( ! is_readable( $path ) ) { return ''; }
        $raw = file_get_contents( $path );
        if ( false === $raw ) {
            return '';
        }

        if ( preg_match( '/<main[^>]*>(.*)<\/main>/is', $raw, $matches ) ) {
            $raw = $matches[1];
        }

        return wp_kses_post( $raw );
    }
}
