<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Admin_Fields {
    public function render_bot_token_field() {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $option_name = $this->option_prefix . 'bot_token';
        $value = (string) get_option( $option_name, '' );

        echo '<div class="tgnotify-token-line">';
        if ( defined( 'TGNOTIFY_BOT_TOKEN' ) && TGNOTIFY_BOT_TOKEN ) {
            printf(
                '<input type="password" id="tgnotify-bot-token" value="%1$s" class="regular-text" disabled autocomplete="new-password" />' .
                '<input type="hidden" name="%2$s" value="__TGNOTIFY_KEEP_EXISTING__" /></div>' .
                '<p class="description">%3$s</p>',
                esc_attr( '••••••••••••' ),
                esc_attr( $option_name ),
                esc_html__( 'The token is defined by TGNOTIFY_BOT_TOKEN and is not shown in the interface.', 'tgnotify' )
            );
        } else {
            printf(
                '<input type="password" id="tgnotify-bot-token" name="%1$s" value="%2$s" class="regular-text" autocomplete="new-password" />',
                esc_attr( $option_name ), esc_attr( $value )
            );
            echo '<button type="button" class="button" id="tgnotify-token-toggle" aria-controls="tgnotify-bot-token" aria-pressed="false" hidden>' .
                esc_html__( 'Show token', 'tgnotify' ) . '</button>' .
                '<button type="button" class="button" id="tgnotify-token-copy" hidden>' .
                esc_html__( 'Copy token', 'tgnotify' ) . '</button></div>' .
                '<p class="description">' . esc_html__( 'Token from BotFather, for example 123456:ABC-DEF...', 'tgnotify' ) . '</p>' .
                '<span id="tgnotify-token-feedback" role="status" aria-live="polite"></span>';
        }
        echo '<p class="description">' . esc_html__( 'Create a bot and obtain a token:', 'tgnotify' ) .
            ' <a href="https://t.me/BotFather" target="_blank" rel="noopener noreferrer">@BotFather</a>.</p>';
    }

    public function render_chat_ids_field() {
        $option_name = $this->option_prefix . 'chat_recipients';
        $recipients = $this->get_chat_recipients();
        if ( empty( $recipients ) ) {
            $recipients[] = [ 'id' => '', 'label' => '', 'wc' => true, 'cf7' => true ];
        }
        echo '<div class="tgnotify-recipient-heading" aria-hidden="true"><span>' . esc_html__( 'Description', 'tgnotify' ) .
            '</span><span>' . esc_html__( 'Chat ID', 'tgnotify' ) . '</span><span>WooCommerce</span><span>CF7</span><span></span></div>';
        echo '<div id="tgnotify-chat-recipient-list" data-next-index="' . esc_attr( (string) count( $recipients ) ) . '">';
        foreach ( $recipients as $index => $recipient ) {
            echo '<div class="tgnotify-chat-recipient-row">';
            printf(
                '<label class="tgnotify-recipient-label"><span class="tgnotify-field-caption">%5$s</span><input type="text" class="regular-text tgnotify-chat-label" name="%1$s[%2$d][label]" value="%3$s" placeholder="%4$s" /></label>',
                esc_attr( $option_name ), (int) $index, esc_attr( (string) ( $recipient['label'] ?? '' ) ),
                esc_attr__( 'Description (name, channel, etc.)', 'tgnotify' ), esc_html__( 'Description', 'tgnotify' )
            );
            printf(
                '<label class="tgnotify-recipient-id"><span class="tgnotify-field-caption">%4$s</span><input type="text" class="regular-text tgnotify-chat-id" name="%1$s[%2$d][id]" value="%3$s" placeholder="%4$s" autocomplete="off" /></label>',
                esc_attr( $option_name ), (int) $index, esc_attr( (string) ( $recipient['id'] ?? '' ) ), esc_attr__( 'Chat ID', 'tgnotify' )
            );
            foreach ( [ 'wc' => 'WooCommerce', 'cf7' => 'CF7' ] as $source => $caption ) {
                printf( '<label class="tgnotify-recipient-source"><input type="checkbox" name="%1$s[%2$d][%3$s]" value="1" %4$s /><span class="tgnotify-field-caption">%5$s</span></label>',
                    esc_attr( $option_name ), (int) $index, esc_attr( $source ),
                    checked( ! empty( $recipient[$source] ), true, false ), esc_html( $caption ) );
            }
            echo '<button type="button" class="button button-link-delete tgnotify-remove-recipient">' . esc_html__( 'Remove', 'tgnotify' ) . '</button></div>';
        }
        echo '</div><div class="tgnotify-actions"><button type="button" class="button" id="tgnotify-add-recipient">' .
            esc_html__( 'Add recipient', 'tgnotify' ) . '</button>';
        echo '<button type="button" class="button" data-tgnotify-open="tgnotify-import-modal" aria-haspopup="dialog" aria-controls="tgnotify-import-modal">' .
            esc_html__( 'Bulk Chat ID input', 'tgnotify' ) . '</button></div>';
        echo '<dialog class="tgnotify-modal" id="tgnotify-import-modal" aria-labelledby="tgnotify-import-title"><div class="tgnotify-modal__header"><h2 id="tgnotify-import-title">' .
            esc_html__( 'Bulk Chat ID input', 'tgnotify' ) . '</h2><button type="button" class="button-link" data-tgnotify-close aria-label="' .
            esc_attr__( 'Close', 'tgnotify' ) . '"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button></div><div class="tgnotify-modal__body">';
        echo '<p class="description">' . esc_html__( 'Enter IDs separated by newlines, commas or semicolons. Optionally use ID | Name.', 'tgnotify' ) . '</p>';
        printf( '<textarea id="tgnotify-chat-bulk" rows="6" class="large-text code" aria-label="%1$s" placeholder="%2$s"></textarea>',
            esc_attr__( 'Bulk Chat ID input', 'tgnotify' ), esc_attr( __( "200012345 | Alex\n-100123456789 | Work group", 'tgnotify' ) ) );
        echo '<p class="description">' . esc_html__( 'Existing recipients are not replaced. New rows have both assignments. Save settings to apply.', 'tgnotify' ) . '</p></div>';
        echo '<div class="tgnotify-modal__footer"><button type="button" class="button" data-tgnotify-close>' . esc_html__( 'Cancel', 'tgnotify' ) . '</button>' .
            '<button type="button" class="button button-primary" id="tgnotify-import-recipients">' . esc_html__( 'Convert to rows', 'tgnotify' ) . '</button></div></dialog>';
        echo '<div class="tgnotify-spread"><p class="description">' .
            esc_html__( 'The description is used only in the administration area and is not sent to Telegram.', 'tgnotify' ) . '</p>';
        echo '<button type="button" class="button-link" data-tgnotify-open="tgnotify-chat-help" aria-haspopup="dialog" aria-controls="tgnotify-chat-help">' .
            esc_html__( 'How to obtain a chat ID?', 'tgnotify' ) . '</button></div>';
        echo '<dialog class="tgnotify-modal" id="tgnotify-chat-help" aria-labelledby="tgnotify-chat-help-title"><div class="tgnotify-modal__header"><h2 id="tgnotify-chat-help-title">' .
            esc_html__( 'How to obtain a chat ID?', 'tgnotify' ) . '</h2><button type="button" class="button-link" data-tgnotify-close aria-label="' .
            esc_attr__( 'Close', 'tgnotify' ) . '"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button></div><div class="tgnotify-modal__body"><p>' .
            esc_html__( 'A personal chat ID usually looks like 200012345. Group or channel IDs are negative and often start with -100, for example -100123456789. A public channel may also be specified as @channelusername.', 'tgnotify' ) .
            '</p><p>' . esc_html__( 'Telegram bot must have access to the chat. Start a private chat with the bot first.', 'tgnotify' ) .
            '</p></div><div class="tgnotify-modal__footer"><button type="button" class="button" data-tgnotify-close>' . esc_html__( 'Close', 'tgnotify' ) . '</button></div></dialog>';
        if ( defined( 'TGNOTIFY_CHAT_IDS' ) && TGNOTIFY_CHAT_IDS ) {
            echo '<p class="description"><strong>' . esc_html__( 'Note:', 'tgnotify' ) . '</strong> ' .
                esc_html__( 'The TGNOTIFY_CHAT_IDS constant overrides delivery recipients. The saved rows remain available as labels and fallback configuration.', 'tgnotify' ) . '</p>';
        }
        echo '<div id="tgnotify-chat-ids-feedback" class="notice notice-error inline" role="alert"><p></p></div>';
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
            '<label class="tgnotify-choice"><input type="radio" name="%1$s" value="0" %2$s /> %3$s</label><p class="description">%4$s</p>' .
            '<label class="tgnotify-choice"><input type="radio" name="%1$s" value="1" %5$s /> %6$s</label><p class="description">%7$s %8$s</p>',
            esc_attr( $this->option_prefix . 'send_async' ),
            checked( $value, false, false ),
            esc_html__( 'Synchronous sending', 'tgnotify' ),
            esc_html__( 'Sends in the current request without automatic retries.', 'tgnotify' ),
            checked( $value, true, false ),
            esc_html__( 'Background sending', 'tgnotify' ),
            esc_html__( 'Send in the background without waiting for Telegram in the current request.', 'tgnotify' ),
            esc_html__( 'Uses WP-Cron, with possible delays and limited retries.', 'tgnotify' )
        );
    }

    public function render_enable_wc_field() {
        $value = (bool) get_option( $this->option_prefix . 'enable_wc_notifications', true );
        printf(
            '<label class="tgnotify-choice"><input type="checkbox" name="%1$s" value="1" %2$s /> %3$s</label>',
            esc_attr( $this->option_prefix . 'enable_wc_notifications' ),
            checked( $value, true, false ),
            esc_html__( 'Enable WooCommerce order notifications.', 'tgnotify' )
        );
    }

    public function render_enable_wc_status_field() {
        $value = (bool) get_option( $this->option_prefix . 'enable_wc_status_notifications', false );
        printf(
            '<label class="tgnotify-choice"><input type="checkbox" name="%1$s" value="1" %2$s /> %3$s</label>',
            esc_attr( $this->option_prefix . 'enable_wc_status_notifications' ),
            checked( $value, true, false ),
            esc_html__( 'Also notify about subsequent order status changes.', 'tgnotify' )
        );
        echo '<p class="description">' . esc_html__( 'Only new status events are affected; accepted notifications remain in the queue.', 'tgnotify' ) . '</p>';
    }

    public function render_enable_cf7_field() {
        $value = (bool) get_option( $this->option_prefix . 'enable_cf7_notifications', true );
        printf(
            '<label class="tgnotify-choice"><input type="checkbox" name="%1$s" value="1" %2$s /> %3$s</label>',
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
                '<label class="tgnotify-cf7-form-choice"><input type="checkbox" name="%1$s[]" value="%2$d" %3$s /> %4$s (ID: %2$d)</label>',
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
            '<textarea id="tgnotify-order-template" name="%1$s" rows="12" class="large-text code" placeholder="%3$s">%2$s</textarea>',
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
}
