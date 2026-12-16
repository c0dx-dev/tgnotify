<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Settings {
    public function register_settings() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        register_setting( $this->settings_group, $this->option_prefix . 'bot_token', [
            'type'              => 'string',
            'sanitize_callback' => [ $this, 'sanitize_bot_token' ],
            'default'           => '',
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'chat_recipients', [
            'type'              => 'array',
            'sanitize_callback' => [ $this, 'sanitize_chat_recipients' ],
            'default'           => [],
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'parse_mode', [
            'type'              => 'string',
            'sanitize_callback' => [ $this, 'sanitize_parse_mode' ],
            'default'           => 'HTML',
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'send_async', [
            'type'              => 'boolean',
            'sanitize_callback' => [ $this, 'sanitize_checkbox' ],
            'default'           => false,
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'event_sources_v1', [
            'type'              => 'array',
            'sanitize_callback' => [ $this, 'sanitize_event_sources' ],
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'cf7_enabled_forms', [
            'type'              => 'string',
            'sanitize_callback' => [ $this, 'sanitize_cf7_form_ids' ],
            'default'           => '',
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'order_template', [
            'type'              => 'string',
            'sanitize_callback' => [ $this, 'sanitize_template' ],
            'default'           => '',
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'cf7_template', [
            'type'              => 'string',
            'sanitize_callback' => [ $this, 'sanitize_template' ],
            'default'           => '',
        ] );

        add_settings_section(
            'tgnotify_general_section',
            __( 'General settings', 'tgnotify' ),
            '__return_null',
            $this->settings_page_slug
        );

        add_settings_field(
            'tgnotify_bot_token',
            __( 'Bot Token', 'tgnotify' ),
            [ $this, 'render_bot_token_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_chat_ids',
            __( 'Notification recipients', 'tgnotify' ),
            [ $this, 'render_chat_ids_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_parse_mode',
            __( 'Message formatting', 'tgnotify' ),
            [ $this, 'render_parse_mode_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_send_async',
            __( 'Background sending', 'tgnotify' ),
            [ $this, 'render_send_async_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_enable_wc_notifications',
            __( 'WooCommerce notifications', 'tgnotify' ),
            [ $this, 'render_enable_wc_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_enable_wc_status_notifications',
            __( 'WooCommerce status changes', 'tgnotify' ),
            [ $this, 'render_enable_wc_status_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_enable_cf7_notifications',
            __( 'Contact Form 7 notifications', 'tgnotify' ),
            [ $this, 'render_enable_cf7_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_cf7_forms_filter',
            __( 'Select CF7 forms for notifications', 'tgnotify' ),
            [ $this, 'render_cf7_forms_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_section(
            'tgnotify_templates_section',
            __( 'Message templates', 'tgnotify' ),
            [ $this, 'render_templates_section_intro' ],
            $this->settings_page_slug
        );

        add_settings_field(
            'tgnotify_order_template',
            __( 'WooCommerce order template', 'tgnotify' ),
            [ $this, 'render_order_template_field' ],
            $this->settings_page_slug,
            'tgnotify_templates_section'
        );

        add_settings_field(
            'tgnotify_cf7_template',
            __( 'CF7 message template', 'tgnotify' ),
            [ $this, 'render_cf7_template_field' ],
            $this->settings_page_slug,
            'tgnotify_templates_section'
        );
    }

    public function sanitize_bot_token( $value ): string {
        if ( '__TGNOTIFY_KEEP_EXISTING__' === $value || ! is_string( $value ) ) {
            return (string) get_option( $this->option_prefix . 'bot_token', '' );
        }

        return preg_replace( '/[^0-9A-Za-z:_-]/', '', trim( $value ) );
    }

    private function sanitize_single_chat_id( $value ): string {
        $value = is_scalar( $value ) ? trim( (string) $value ) : '';

        if ( preg_match( '/^-?\d+$/', $value ) ) {
            return $value;
        }

        if ( preg_match( '/^@[A-Za-z0-9_]{5,}$/', $value ) ) {
            return $value;
        }

        return '';
    }

    private function parse_chat_id_list( $value ): array {
        if ( is_array( $value ) ) {
            $value = implode( "\n", array_map( 'strval', $value ) );
        }

        if ( ! is_string( $value ) ) {
            return [];
        }

        $parts = preg_split( '/[\r\n,;]+/', $value ) ?: [];
        $ids = [];

        foreach ( $parts as $part ) {
            $id = $this->sanitize_single_chat_id( $part );
            if ( '' !== $id ) {
                $ids[] = $id;
            }
        }

        return array_values( array_unique( $ids ) );
    }

    public function sanitize_chat_ids( $value ): string {
        return implode( "\n", $this->parse_chat_id_list( $value ) );
    }

    public function sanitize_chat_recipients( $value ): array {
        // Missing/malformed submissions are not an explicit empty address book.
        if ( ! is_array( $value ) || ( array_key_exists( 'version', $value ) &&
            ( 1 !== $value['version'] || ! is_array( $value['recipients'] ?? null ) ) ) ) {
            $value = $this->get_chat_recipients();
        } elseif ( 1 === ( $value['version'] ?? null ) ) {
            // WordPress may sanitize twice when the option is first added.
            $value = $value['recipients'];
        }
        return C0DX_TGNotify_Recipient_Routing::saved_book( $value );
    }

    private function get_chat_recipients(): array {
        return C0DX_TGNotify_Recipient_Routing::read_book(
            get_option( $this->option_prefix . 'chat_recipients', [] ),
            get_option( $this->option_prefix . 'chat_ids', '' )
        );
    }

    private function get_configured_chat_ids(): array {
        if ( defined( 'TGNOTIFY_CHAT_IDS' ) && TGNOTIFY_CHAT_IDS ) {
            return $this->parse_chat_id_list( TGNOTIFY_CHAT_IDS );
        }
        return array_values( array_column( array_filter( $this->get_chat_recipients(),
            static fn( $row ) => $row['wc'] || $row['cf7'] ), 'id' ) );
    }

    public function sanitize_parse_mode( $value ): string {
        if ( ! is_string( $value ) ) {
            return 'HTML';
        }

        $normalized = strtoupper( trim( $value ) );

        if ( 'MARKDOWNV2' === $normalized ) {
            return 'MarkdownV2';
        }

        return 'HTML';
    }

    public function sanitize_checkbox( $value ): bool {
        return (bool) $value;
    }

    public function sanitize_template( $value ): string {
        if ( ! is_string( $value ) ) {
            return '';
        }
        // Store the administrator's template as text, not executable markup.
        // The textarea is escaped; HTML is sanitized only for delivery.
        // Do not run HTML entity normalization over MarkdownV2 source.
        return 1 === preg_match( '//u', $value ) ? str_replace( "\0", '', $value ) : '';
    }

    public function sanitize_cf7_form_ids( $value ): string {
        // Keep the existing persisted format: empty means all, otherwise newline-separated IDs.
        // The new explicit form distinguishes an intentional "all" from a missing selection.
        $previous = $this->normalize_cf7_form_ids( get_option( $this->option_prefix . 'cf7_enabled_forms', '' ) );
        if ( null === $value ) { return $previous; }
        if ( is_array( $value ) && ( array_key_exists( 'mode', $value ) || array_key_exists( 'ids', $value ) ) ) {
            if ( 'all' === ( $value['mode'] ?? null ) ) { return ''; }
            if ( 'selected' === ( $value['mode'] ?? null ) && is_array( $value['ids'] ?? null ) ) {
                $selected = $this->normalize_cf7_form_ids( $value['ids'] );
                if ( '' !== $selected ) { return $selected; }
            }
            add_settings_error( $this->option_prefix . 'cf7_enabled_forms', 'tgnotify_cf7_selection',
                __( 'Select at least one CF7 form or explicitly choose all forms. The previous selection was kept.', 'tgnotify' ) );
            return $previous;
        }
        // Keep compatibility with existing string and numeric-list callers.
        if ( ! is_string( $value ) && ! is_array( $value ) ) { return $previous; }
        return $this->normalize_cf7_form_ids( $value );
    }

    private function normalize_cf7_form_ids( $value ): string {
        if ( is_array( $value ) ) {
            $value = implode( "\n", array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
        }
        if ( ! is_string( $value ) ) { return ''; }
        $parts = preg_split( '/[\r\n,;]+/', $value ) ?: [];
        $ids = [];
        foreach ( $parts as $part ) {
            $part = trim( $part );
            if ( ! preg_match( '/^[0-9]+$/D', $part ) ) { continue; }
            $canonical = ltrim( $part, '0' );
            $id = (int) $canonical;
            if ( $id > 0 && (string) $id === $canonical ) { $ids[$id] = $id; }
        }
        return implode( "\n", $ids );
    }

    /** Standard notification text follows site language, not a customer's/admin's locale. */
    private function with_site_locale( callable $render ): string {
        $site_locale = get_option( 'WPLANG' );
        if ( false === $site_locale && is_multisite() ) {
            $site_locale = get_site_option( 'WPLANG' );
        }
        if ( false === $site_locale ) {
            $site_locale = defined( 'WPLANG' ) ? WPLANG : ( $GLOBALS['wp_local_package'] ?? 'en_US' );
        }
        $site_locale = is_string( $site_locale ) && '' !== $site_locale ? $site_locale : 'en_US';
        $switched = false;
        if ( determine_locale() !== $site_locale ) {
            $switched = switch_to_locale( $site_locale );
            if ( ! $switched && 'en_US' !== determine_locale() ) {
                // A missing core language pack must not select an arbitrary user language.
                $switched = switch_to_locale( 'en_US' );
            }
        }
        try {
            return $render();
        } finally {
            if ( $switched ) { restore_previous_locale(); }
        }
    }

    public function get_default_order_template( ?string $parse_mode = null ): string {
        $markdown = 'MarkdownV2' === ( $parse_mode ?? get_option( $this->option_prefix . 'parse_mode', 'HTML' ) );
        return $this->with_site_locale( static function() use ( $markdown ): string {
            // translators: Keep every placeholder, markup delimiter and Markdown escape intact.
            return $markdown
                ? __( "*{event_title} \\#{order_id}*\nStatus: {status}\nCustomer: {customer_name}\nPhone: {phone}\nE\\-mail: {email}\nTotal: {total}\nItems:\n{items}\nLink: {order_link}", 'tgnotify' )
                : __( "<b>{event_title} #{order_id}</b>\nStatus: {status}\nCustomer: {customer_name}\nPhone: {phone}\nE-mail: {email}\nTotal: {total}\nItems:\n{items}\nLink: {order_link}", 'tgnotify' );
        } );
    }

    public function get_default_cf7_template( ?string $parse_mode = null ): string {
        $markdown = 'MarkdownV2' === ( $parse_mode ?? get_option( $this->option_prefix . 'parse_mode', 'HTML' ) );
        return $this->with_site_locale( static function() use ( $markdown ): string {
            // translators: Keep placeholders and markup delimiters intact.
            return $markdown
                ? __( "*New CF7 submission*\nForm: {form_title}\n{all_fields}", 'tgnotify' )
                : __( "<b>New CF7 submission</b>\nForm: {form_title}\n{all_fields}", 'tgnotify' );
        } );
    }

    private function get_options(): array {
        $keys = [ 'bot_token', 'chat_ids', 'chat_recipients', 'parse_mode', 'send_async', 'order_template', 'cf7_template' ];
        $opts = [];
        foreach ( $keys as $k ) {
            $opts[ $k ] = get_option( $this->option_prefix . $k );
        }
        return $opts;
    }

    /**
     * The old WooCommerce master switch gated both event types. Migrate its
     * effective behavior, not the raw status checkbox. Store all three sources
     * together so there is no intermediate configuration with widened delivery.
     */
    private static function initial_event_sources(): array {
        $legacy = false;
        foreach ( [
            'enable_wc_notifications', 'enable_wc_status_notifications', 'enable_cf7_notifications',
            'bot_token', 'chat_ids', 'chat_recipients', 'parse_mode', 'send_async',
            'order_template', 'cf7_template', 'cf7_enabled_forms', 'queue_schema_version',
        ] as $key ) {
            if ( null !== get_option( 'tgnotify_' . $key, null ) ) {
                $legacy = true;
                break;
            }
        }
        // On ordinary upgrades the plugin may already be active without saved
        // settings. During clean activation WP has not added it to this list yet.
        $legacy = $legacy || in_array( plugin_basename( dirname( __DIR__ ) . '/tgnotify.php' ),
            (array) get_option( 'active_plugins', [] ), true );
        if ( ! $legacy ) {
            return [ 'wc_new' => false, 'wc_status' => false, 'cf7' => false ];
        }
        $wc = (bool) get_option( 'tgnotify_enable_wc_notifications', true );
        return [
            'wc_new'    => $wc,
            'wc_status' => $wc && (bool) get_option( 'tgnotify_enable_wc_status_notifications', false ),
            'cf7'       => (bool) get_option( 'tgnotify_enable_cf7_notifications', true ),
        ];
    }

    public static function initialize_event_sources(): void {
        if ( null === get_option( 'tgnotify_event_sources_v1', null ) ) {
            // Call before queue initialization, which creates a legacy-evidence
            // option even on a clean site. Never overwrite saved independent switches.
            add_option( 'tgnotify_event_sources_v1', self::initial_event_sources(), '', false );
        }
    }

    private function get_event_sources(): array {
        $value = get_option( $this->option_prefix . 'event_sources_v1', null );
        if ( null === $value ) {
            return self::initial_event_sources();
        }
        // An invalid persisted configuration must not enable an event.
        $sources = [ 'wc_new' => false, 'wc_status' => false, 'cf7' => false ];
        if ( is_array( $value ) ) {
            foreach ( $sources as $key => $unused ) {
                $sources[$key] = in_array( $value[$key] ?? null, [ true, 1, '1' ], true );
            }
        }
        return $sources;
    }

    public function sanitize_event_sources( $value ): array {
        // Hidden zero fields make all three switches explicit even without JS.
        // Missing/malformed submissions are not an instruction to enable/disable.
        if ( ! is_array( $value ) ) {
            return $this->get_event_sources();
        }
        $sources = [];
        foreach ( [ 'wc_new', 'wc_status', 'cf7' ] as $key ) {
            if ( ! array_key_exists( $key, $value ) ||
                ! in_array( $value[$key], [ true, false, 1, 0, '1', '0' ], true ) ) {
                return $this->get_event_sources();
            }
            $sources[$key] = in_array( $value[$key], [ true, 1, '1' ], true );
        }
        return $sources;
    }

    private function is_wc_new_notifications_enabled(): bool {
        return $this->get_event_sources()['wc_new'];
    }

    private function is_cf7_notifications_enabled(): bool {
        return $this->get_event_sources()['cf7'];
    }

    private function get_cf7_enabled_form_ids(): array {
        $raw = get_option( $this->option_prefix . 'cf7_enabled_forms', '' );

        $normalized = $this->normalize_cf7_form_ids( $raw );
        if ( '' === $normalized ) {
            return [];
        }

        $ids = preg_split( '/[\r\n]+/', $normalized );
        $ids = is_array( $ids ) ? array_filter( array_map( 'intval', $ids ) ) : [];
        return array_values( array_unique( $ids ) );
    }

    private function split_chat_ids( string $raw ): array {
        return $this->parse_chat_id_list( $raw );
    }
}
