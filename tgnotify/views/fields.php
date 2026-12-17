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
            printf( '<button type="button" class="button tgnotify-icon-button" id="tgnotify-token-toggle" aria-controls="tgnotify-bot-token" aria-pressed="false" aria-label="%1$s" title="%1$s" hidden><span class="dashicons dashicons-visibility" aria-hidden="true"></span></button>' .
                '<button type="button" class="button tgnotify-icon-button" id="tgnotify-token-copy" aria-label="%2$s" title="%2$s" hidden><span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>',
                esc_attr__( 'Show token', 'tgnotify' ), esc_attr__( 'Copy token', 'tgnotify' ) );
            echo '</div>' .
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
        echo '<div class="tgnotify-recipient-help"><button type="button" class="button-link" data-tgnotify-open="tgnotify-chat-help" aria-haspopup="dialog" aria-controls="tgnotify-chat-help"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span><span class="tgnotify-help-link-text">' .
            esc_html__( 'How to obtain a chat ID?', 'tgnotify' ) . '</span></button></div>';
        echo '<div class="tgnotify-recipient-heading" aria-hidden="true"><span>' . esc_html__( 'Chat ID', 'tgnotify' ) .
            '</span><span>' . esc_html__( 'Alias', 'tgnotify' ) . '</span><span>WooCommerce</span><span>CF7</span><span></span></div>';
        echo '<div id="tgnotify-chat-recipient-list" data-next-index="' . esc_attr( (string) count( $recipients ) ) . '">';
        foreach ( $recipients as $index => $recipient ) {
            echo '<div class="tgnotify-chat-recipient-row">';
            printf(
                '<label class="tgnotify-recipient-id"><span class="tgnotify-field-caption">%4$s</span><input type="text" class="regular-text tgnotify-chat-id" name="%1$s[%2$d][id]" value="%3$s" placeholder="%4$s" autocomplete="off" /></label>',
                esc_attr( $option_name ), (int) $index, esc_attr( (string) ( $recipient['id'] ?? '' ) ), esc_attr__( 'Chat ID', 'tgnotify' )
            );
            printf(
                '<label class="tgnotify-recipient-label"><span class="tgnotify-field-caption">%5$s</span><input type="text" class="regular-text tgnotify-chat-label" name="%1$s[%2$d][label]" value="%3$s" placeholder="%4$s" /></label>',
                esc_attr( $option_name ), (int) $index, esc_attr( (string) ( $recipient['label'] ?? '' ) ),
                esc_attr__( 'Alias (name, channel, etc.)', 'tgnotify' ), esc_html__( 'Alias', 'tgnotify' )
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
        echo '<p class="description">' . esc_html__( 'Enter chat IDs separated by newlines, commas or semicolons. To assign an alias at once, use the format ID | Alias.', 'tgnotify' ) . '</p>';
        printf( '<textarea id="tgnotify-chat-bulk" rows="6" class="large-text code" aria-label="%1$s" placeholder="%2$s"></textarea>',
            esc_attr__( 'Bulk Chat ID input', 'tgnotify' ), esc_attr( __( "200012345 | Alex\n-100123456789 | Work group", 'tgnotify' ) ) );
        echo '<p class="description">' . esc_html__( 'Existing recipients are not replaced. New rows have both assignments. Save settings to apply.', 'tgnotify' ) . '</p></div>';
        echo '<div class="tgnotify-modal__footer"><button type="button" class="button" data-tgnotify-close>' . esc_html__( 'Cancel', 'tgnotify' ) . '</button>' .
            '<button type="button" class="button button-primary" id="tgnotify-import-recipients">' . esc_html__( 'Add to list', 'tgnotify' ) . '</button></div></dialog>';
        echo '<p class="description">' . esc_html__( 'The alias is used only in the administration area and is not sent to Telegram.', 'tgnotify' ) . '</p>';
        echo '<dialog class="tgnotify-modal" id="tgnotify-chat-help" aria-labelledby="tgnotify-chat-help-title"><div class="tgnotify-modal__header"><h2 id="tgnotify-chat-help-title">' .
            esc_html__( 'How to obtain a chat ID?', 'tgnotify' ) . '</h2><button type="button" class="button-link" data-tgnotify-close aria-label="' .
            esc_attr__( 'Close', 'tgnotify' ) . '"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button></div><div class="tgnotify-modal__body"><p>' .
            esc_html__( 'Enter a chat ID for each recipient and select WooCommerce, CF7 or both. The optional alias is only used in the administration area.', 'tgnotify' ) .
            '</p><ul><li>' . esc_html__( 'Personal chat:', 'tgnotify' ) . ' <code>123456789</code></li><li>' .
            esc_html__( 'Group or channel:', 'tgnotify' ) . ' <code>-1001234567890</code></li><li>' .
            esc_html__( 'Public channel:', 'tgnotify' ) . ' <code>@channelusername</code></li></ul><p>' .
            esc_html__( 'Group and channel numeric IDs are negative and often begin with -100.', 'tgnotify' ) .
            '</p><h3>' . esc_html__( 'Finding your personal chat ID', 'tgnotify' ) . '</h3><p>' .
            sprintf( esc_html__( 'Start %1$s or %2$s in Telegram and send a message. The bot may show your user ID.', 'tgnotify' ),
                '<a href="https://t.me/getmyid_bot" target="_blank" rel="noopener noreferrer">@getmyid_bot</a>',
                '<a href="https://t.me/userinfobot" target="_blank" rel="noopener noreferrer">@userinfobot</a>' ) .
            '</p><h3>' . esc_html__( 'Finding a group or channel chat ID', 'tgnotify' ) . '</h3><p>' .
            sprintf( esc_html__( 'Forward a non-confidential test message from the group or channel to %s, or use the bot in a dedicated test chat. If the response includes the original chat metadata, find its chat.id and copy the full number, including the minus sign.', 'tgnotify' ),
                '<a href="https://t.me/ShowJsonBot" target="_blank" rel="noopener noreferrer">@ShowJsonBot</a>' ) .
            '</p><p>' . esc_html__( 'Third-party bots may be unavailable or unable to reveal the original chat ID. Never share your bot token or confidential messages with them.', 'tgnotify' ) .
            '</p><p>' . esc_html__( 'Your own notification bot must have permission to send to the recipient. For a personal chat, start your own bot first; for a channel, grant it permission to publish messages.', 'tgnotify' ) .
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

    /** UI-only availability: runtime APIs take precedence over installed metadata. */
    private function integration_state( bool $available, string $basename, string $domain ): string {
        if ( $available ) { return 'active'; }
        foreach ( get_plugins() as $file => $data ) {
            if ( $basename === $file || $domain === ( $data['TextDomain'] ?? '' ) ) {
                return is_plugin_active( $file ) ? 'unavailable' : 'inactive';
            }
        }
        return 'missing';
    }

    private function render_integration_state( string $state ): void {
        $text = match ( $state ) {
            'active' => __( 'Plugin active', 'tgnotify' ),
            'inactive' => __( 'Plugin deactivated', 'tgnotify' ),
            'unavailable' => __( 'Plugin unavailable', 'tgnotify' ),
            default => __( 'Plugin not installed', 'tgnotify' ),
        };
        printf( '<span class="tgnotify-state tgnotify-state--%1$s"><span class="dashicons %2$s" aria-hidden="true"></span>%3$s</span>',
            'active' === $state ? 'success' : 'error', 'active' === $state ? 'dashicons-yes-alt' : 'dashicons-dismiss', esc_html( $text ) );
    }

    private function render_notification_state( string $source, bool $available, bool $summary = false ): void {
        $saved = $this->get_event_sources();
        $enabled = 'wc' === $source ? ( $saved['wc_new'] || $saved['wc_status'] ) : $saved['cf7'];
        $state = ! $available ? 'error' : ( $enabled ? 'success' : 'neutral' );
        $icon = ! $available ? 'dashicons-dismiss' : ( $enabled ? 'dashicons-yes-alt' : 'dashicons-minus' );
        $label = ! $available ? __( 'Sending unavailable', 'tgnotify' ) : ( $enabled ? __( 'Notifications enabled', 'tgnotify' ) : __( 'Notifications disabled', 'tgnotify' ) );
        printf( '<%8$s class="tgnotify-state tgnotify-source-state tgnotify-state--%1$s" role="status" data-available="%2$s" data-enabled-label="%3$s" data-disabled-label="%4$s" data-pending-label="%5$s"%9$s><span class="dashicons %6$s" aria-hidden="true"></span><span class="tgnotify-state-text">%7$s</span></%8$s>',
            $state, $available ? '1' : '0', esc_attr__( 'Notifications enabled', 'tgnotify' ), esc_attr__( 'Notifications disabled', 'tgnotify' ),
            esc_attr__( 'Not saved', 'tgnotify' ), $icon, esc_html( $label ), $summary ? 'span' : 'p',
            $summary ? ' data-tgnotify-source-summary="' . esc_attr( $source ) . '"' : '' );
        if ( ! $available && ! $summary ) {
            echo '<p class="description">' . esc_html__( 'Activate the required plugin to use notifications. Saved settings are retained.', 'tgnotify' ) . '</p>';
        }
    }

    private function render_event_source( string $key, string $label, bool $available ): void {
        $name = $this->option_prefix . 'event_sources_v1[' . $key . ']';
        $enabled = $this->get_event_sources()[$key];
        // Disabled inputs do not submit. Preserve the existing value with the hidden field;
        // the complete three-key Settings API contract remains unchanged.
        printf(
            '<input type="hidden" name="%1$s" value="%4$s" /><label class="tgnotify-choice"><input type="checkbox" name="%1$s" value="1" %2$s %5$s /> %3$s</label>',
            esc_attr( $name ), checked( $enabled, true, false ), esc_html( $label ),
            ! $available && $enabled ? '1' : '0', disabled( $available, false, false )
        );
    }

    public function render_enable_wc_field( $available = true ) {
        $this->render_event_source( 'wc_new', __( 'New orders', 'tgnotify' ), false !== $available );
    }

    public function render_enable_wc_status_field( $available = true ) {
        $this->render_event_source( 'wc_status', __( 'Subsequent order status changes', 'tgnotify' ), false !== $available );
        echo '<p class="description">' . esc_html__( 'Only new status events are affected; accepted notifications remain in the queue.', 'tgnotify' ) . '</p>';
    }

    public function render_enable_cf7_field( $available = true ) {
        $this->render_event_source( 'cf7', __( 'Enable Contact Form 7 notifications.', 'tgnotify' ), false !== $available );
    }

    public function render_cf7_forms_field() {
        $selected = $this->get_cf7_enabled_form_ids();
        if ( ! class_exists( 'WPCF7_ContactForm' ) || ! post_type_exists( 'wpcf7_contact_form' ) ) {
            echo '<p>' . esc_html__( 'Contact Form 7 is not installed or active.', 'tgnotify' ) . '</p>';
            return;
        }
        $forms = $this->get_cf7_admin_forms();
        if ( empty( $forms ) ) {
            echo '<p>' . esc_html__( 'No forms available.', 'tgnotify' ) . '</p>';
            return;
        }

        $option = $this->option_prefix . 'cf7_enabled_forms';
        $mode = $selected ? 'selected' : 'all';
        printf( '<label class="tgnotify-cf7-form-choice"><input type="radio" name="%1$s[mode]" value="all" %2$s /> %3$s</label>',
            esc_attr( $option ), checked( $mode, 'all', false ), esc_html__( 'All forms (including future forms)', 'tgnotify' ) );
        printf( '<label class="tgnotify-cf7-form-choice"><input type="radio" name="%1$s[mode]" value="selected" %2$s /> %3$s</label>',
            esc_attr( $option ), checked( $mode, 'selected', false ), esc_html__( 'Only selected forms', 'tgnotify' ) );
        echo '<div id="tgnotify-cf7-form-choices">';
        $available = [];
        foreach ( $forms as $form ) {
            $form_id = (int) $form->ID;
            $available[] = $form_id;
            printf( '<label class="tgnotify-cf7-form-choice"><input type="checkbox" name="%1$s[ids][]" value="%2$d" %3$s /> %4$s (ID: %2$d)</label>',
                esc_attr( $option ), $form_id, checked( in_array( $form_id, $selected, true ), true, false ), esc_html( get_the_title( $form_id ) ) );
        }
        // Preserve previously selected IDs if a form was removed or unpublished.
        foreach ( array_diff( $selected, $available ) as $form_id ) {
            printf( '<label class="tgnotify-cf7-form-choice"><input type="checkbox" name="%1$s[ids][]" value="%2$d" checked /> %3$s (ID: %2$d)</label>',
                esc_attr( $option ), $form_id, esc_html__( 'Unavailable form', 'tgnotify' ) );
        }
        echo '</div>';
    }

    private function render_cf7_field_picker(): void {
        $forms = $this->get_cf7_admin_forms();
        if ( ! $forms ) { return; }
        echo '<p><label for="tgnotify-cf7-test-form">' . esc_html__( 'Form for placeholders and test', 'tgnotify' ) . '</label></p>';
        echo '<select id="tgnotify-cf7-test-form" name="tgnotify_cf7_test_form" form="tgnotify-test-cf7">';
        foreach ( $forms as $post ) {
            printf( '<option value="%1$d">%2$s (ID: %1$d)</option>', (int) $post->ID, esc_html( get_the_title( $post->ID ) ) );
        }
        echo '</select>';
        foreach ( $forms as $post ) {
            $id = (int) $post->ID;
            $fields = $this->get_cf7_form_fields( WPCF7_ContactForm::get_instance( $id ) );
            printf( '<div data-tgnotify-cf7-tags="%1$d"><p><strong>%2$s</strong></p><div class="tgnotify-tags">', $id, esc_html( get_the_title( $id ) ) );
            foreach ( $fields as $name => $type ) {
                $tag = '{field_' . $name . '}';
                printf( '<button type="button" class="button button-small tgnotify-copy-tag" data-tag="%1$s" title="%2$s"><code>%3$s</code></button>',
                    esc_attr( $tag ), esc_attr( $type ), esc_html( $tag ) );
            }
            if ( ! $fields ) { echo '<p class="description">' . esc_html__( 'No supported static fields found.', 'tgnotify' ) . '</p>'; }
            echo '</div></div>';
        }
        echo '<p class="description">' . esc_html__( 'Only statically detected fields are shown. Dynamic fields, files and validation controls are not included.', 'tgnotify' ) . '</p>';
    }

    public function render_templates_section_intro() {
        echo '<p>' . esc_html__( 'Use placeholders that will be replaced with actual values.', 'tgnotify' ) . '</p>';
        echo '<p>' . esc_html__( 'Leave a template empty to use the default for the selected format. Existing custom templates are not converted when the format changes.', 'tgnotify' ) . '</p>';
        echo '<p>' . esc_html__( 'Telegram allows 4096 characters after formatting. If the limit is exceeded, the notification is not sent. Messages are not truncated or split.', 'tgnotify' ) . '</p>';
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
            '<textarea id="tgnotify-order-template" name="%1$s" rows="12" class="large-text code" placeholder="%3$s" data-tgnotify-template>%2$s</textarea>',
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
            '<textarea id="tgnotify-cf7-template" name="%1$s" rows="8" class="large-text code" placeholder="%3$s" data-tgnotify-template>%2$s</textarea>',
            esc_attr( $this->option_prefix . 'cf7_template' ),
            esc_textarea( $value ), esc_attr( $this->get_default_cf7_template( $parse_mode ) )
        );
        if ( 'MarkdownV2' === $parse_mode ) {
            echo '<p class="description">' . esc_html__( 'In MarkdownV2, escape reserved characters _ * [ ] ( ) ~ ` > # + - = | { } . ! with a backslash. Escape the backslash itself with another backslash.', 'tgnotify' ) . '</p>';
        }
    }
}
