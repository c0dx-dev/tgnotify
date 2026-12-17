<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Admin {
    use C0DX_TGNotify_Admin_Fields;

    private string $admin_page_hook = '';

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

        $this->admin_page_hook = add_menu_page(
            __( 'c0dx: TGNotify', 'tgnotify' ),
            __( 'TGNotify', 'tgnotify' ),
            'manage_options',
            $this->settings_page_slug,
            [ $this, 'settings_page' ],
            $icon,
            81
        );
    }

    public function enqueue_admin_assets( string $hook_suffix ): void {
        if ( '' === $this->admin_page_hook || $hook_suffix !== $this->admin_page_hook ||
            ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $root = dirname( __DIR__ );
        $plugin_file = $root . '/tgnotify.php';
        $css = 'assets/css/admin.css';
        $js = 'assets/js/admin.js';
        wp_enqueue_style( 'tgnotify-admin', plugins_url( $css, $plugin_file ), [], (string) filemtime( $root . '/' . $css ) );
        // Honor the profile preference. Telegram fragments are not standalone HTML documents.
        $editor = wp_enqueue_code_editor( [
            'type' => 'text/html',
            'codemirror' => [
                'lint' => false, 'gutters' => [ 'CodeMirror-linenumbers' ],
                'lineWrapping' => true, 'autoCloseTags' => false, 'autoCloseBrackets' => false,
                'matchTags' => false,
            ],
        ] );
        $dependencies = $editor ? [ 'jquery', 'code-editor' ] : [ 'jquery' ];
        wp_enqueue_script( 'tgnotify-admin', plugins_url( $js, $plugin_file ), $dependencies, (string) filemtime( $root . '/' . $js ), true );

        // Only presentation strings and the option name, never credentials or recipients.
        $config = [
            'showToken' => __( 'Show token', 'tgnotify' ),
            'hideToken' => __( 'Hide token', 'tgnotify' ),
            'copied' => __( 'Token copied.', 'tgnotify' ),
            'copyFailed' => __( 'Could not copy the token. Show it and copy it manually.', 'tgnotify' ),
            'emptyToken' => __( 'No token to copy.', 'tgnotify' ),
            'recipientOptionName' => $this->option_prefix . 'chat_recipients',
            'deleteMessage' => __( 'Remove this recipient?', 'tgnotify' ),
            'invalidMessage' => __( 'Check the chat ID. Use a numeric ID, a negative group/channel ID or @channelusername.', 'tgnotify' ),
            'chatIdPlaceholder' => __( 'Chat ID', 'tgnotify' ),
            'labelPlaceholder' => __( 'Description (name, channel, etc.)', 'tgnotify' ),
            'removeLabel' => __( 'Remove', 'tgnotify' ),
            'description' => __( 'Description', 'tgnotify' ),
            'dirty' => __( 'Unsaved changes', 'tgnotify' ),
            'clean' => __( 'No unsaved changes', 'tgnotify' ),
            'discard' => __( 'The action uses saved settings. Continue and discard unsaved changes?', 'tgnotify' ),
            'clearQueue' => __( 'Cancel pending notifications? Requests already started cannot be recalled.', 'tgnotify' ),
            'restore' => __( 'Restore the default template? Save settings to apply the change.', 'tgnotify' ),
            'tagCopied' => __( 'Copied.', 'tgnotify' ),
            'tagCopyFailed' => __( 'Could not copy. Copy manually.', 'tgnotify' ),
            'codeEditor' => $editor ?: false,
            'templateDefaults' => [
                'HTML' => [
                    'tgnotify-order-template' => $this->get_default_order_template( 'HTML' ),
                    'tgnotify-cf7-template' => $this->get_default_cf7_template( 'HTML' ),
                ],
                'MarkdownV2' => [
                    'tgnotify-order-template' => $this->get_default_order_template( 'MarkdownV2' ),
                    'tgnotify-cf7-template' => $this->get_default_cf7_template( 'MarkdownV2' ),
                ],
            ],
        ];
        wp_add_inline_script( 'tgnotify-admin', 'window.tgnotifyAdminConfig = ' .
            wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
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

        require dirname( __DIR__ ) . '/views/settings.php';
    }

    /** Preserve message source; the shared delivery path validates and formats it. */
    private function get_test_message_input( $raw, $mode ) {
        if ( ! is_string( $raw ) || ( null !== $mode && ! is_string( $mode ) ) ) {
            return new WP_Error( 'tgnotify_queue_invalid_message', __( 'The notification is empty or invalid.', 'tgnotify' ) );
        }
        $message = wp_unslash( $raw );
        $mode = null === $mode ? null : wp_unslash( $mode );
        if ( '' === trim( $message ) || str_contains( $message, "\0" ) || 1 !== preg_match( '//u', $message ) ||
            ( null !== $mode && ! in_array( $mode, [ 'HTML', 'MarkdownV2' ], true ) ) ) {
            return new WP_Error( 'tgnotify_queue_invalid_message', __( 'The notification is empty or invalid.', 'tgnotify' ) );
        }
        return [ 'message' => str_replace( [ "\r\n", "\r" ], "\n", $message ), 'parse_mode' => $mode ];
    }

    public function handle_test_message() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html( __( 'Access denied.', 'tgnotify' ) ) );
        }

        check_admin_referer( 'tgnotify_test', 'tgnotify_test_nonce' );

        $input = $this->get_test_message_input( $_POST['tgnotify_test_message'] ?? null, $_POST['tgnotify_test_parse_mode'] ?? null );
        if ( is_wp_error( $input ) ) {
            $this->record_delivery_error( $input );
            $res = $input;
        } else {
            $res = $this->send_message_to_configured_chats( $input['message'], [], 'test', 'test', null, $input['parse_mode'] );
        }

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
            'customer_note' => $this->with_site_locale( static fn() => __( 'Please call before delivery.', 'tgnotify' ) ),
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
        ] + $this->wc_event_template_placeholders( $sample['from_status'], $sample['to_status'], $sample['customer_note'], $parse_mode );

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

        $requested = $_POST['tgnotify_cf7_test_form'] ?? null;
        if ( is_string( $requested ) ) { $requested = wp_unslash( $requested ); }
        $payload = $this->cf7_test_payload( $requested );
        if ( is_wp_error( $payload ) ) {
            $this->set_admin_notice( $payload->get_error_message(), 'error' );
            wp_safe_redirect( $this->get_settings_page_url() );
            exit;
        }
        $fields = $payload['fields'];

        $template = get_option( $this->option_prefix . 'cf7_template', '' );
        if ( ! is_string( $template ) || '' === $template ) { $template = $this->get_default_cf7_template( $parse_mode ); }
        $message = $this->format_cf7_message( $template, $payload['title'], $fields, $parse_mode );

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
