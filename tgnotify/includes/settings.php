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

        register_setting( $this->settings_group, $this->option_prefix . 'chat_ids', [
            'type'              => 'string',
            'sanitize_callback' => [ $this, 'sanitize_chat_ids' ],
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

        register_setting( $this->settings_group, $this->option_prefix . 'enable_wc_notifications', [
            'type'              => 'boolean',
            'sanitize_callback' => [ $this, 'sanitize_checkbox' ],
            'default'           => true,
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'enable_cf7_notifications', [
            'type'              => 'boolean',
            'sanitize_callback' => [ $this, 'sanitize_checkbox' ],
            'default'           => true,
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'cf7_enabled_forms', [
            'type'              => 'string',
            'sanitize_callback' => [ $this, 'sanitize_cf7_form_ids' ],
            'default'           => '',
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'order_template', [
            'type'              => 'string',
            'sanitize_callback' => [ $this, 'sanitize_template' ],
            'default'           => $this->get_default_order_template(),
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'cf7_template', [
            'type'              => 'string',
            'sanitize_callback' => [ $this, 'sanitize_template' ],
            'default'           => $this->get_default_cf7_template(),
        ] );

        register_setting( $this->settings_group, $this->option_prefix . 'last_error', [
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_textarea_field',
            'default'           => '',
        ] );

        add_settings_section(
            'tgnotify_general_section',
            __( 'Основные настройки', 'tgnotify' ),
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
            __( 'Chat ID(s)', 'tgnotify' ),
            [ $this, 'render_chat_ids_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_parse_mode',
            __( 'Parse Mode', 'tgnotify' ),
            [ $this, 'render_parse_mode_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_send_async',
            __( 'Асинхронная отправка', 'tgnotify' ),
            [ $this, 'render_send_async_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_enable_wc_notifications',
            __( 'Уведомления WooCommerce', 'tgnotify' ),
            [ $this, 'render_enable_wc_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_enable_cf7_notifications',
            __( 'Уведомления Contact Form 7', 'tgnotify' ),
            [ $this, 'render_enable_cf7_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_field(
            'tgnotify_cf7_forms_filter',
            __( 'Выберите формы CF7 для уведомлений', 'tgnotify' ),
            [ $this, 'render_cf7_forms_field' ],
            $this->settings_page_slug,
            'tgnotify_general_section'
        );

        add_settings_section(
            'tgnotify_templates_section',
            __( 'Шаблоны сообщений', 'tgnotify' ),
            [ $this, 'render_templates_section_intro' ],
            $this->settings_page_slug
        );

        add_settings_field(
            'tgnotify_order_template',
            __( 'Шаблон для заказов WooCommerce', 'tgnotify' ),
            [ $this, 'render_order_template_field' ],
            $this->settings_page_slug,
            'tgnotify_templates_section'
        );

        add_settings_field(
            'tgnotify_cf7_template',
            __( 'Шаблон для сообщений CF7', 'tgnotify' ),
            [ $this, 'render_cf7_template_field' ],
            $this->settings_page_slug,
            'tgnotify_templates_section'
        );
    }

    public function sanitize_bot_token( $value ): string {
        if ( '__TGNOTIFY_KEEP_EXISTING__' === $value ) {
            return (string) get_option( $this->option_prefix . 'bot_token', '' );
        }

        $value = is_string( $value ) ? trim( $value ) : '';
        return preg_replace( '/[^0-9A-Za-z:_-]/', '', $value );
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
        if ( ! is_array( $value ) ) {
            update_option( $this->option_prefix . 'chat_ids', '', false );
            return [];
        }

        $recipients = [];

        foreach ( $value as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }

            $id = $this->sanitize_single_chat_id( $row['id'] ?? '' );
            if ( '' === $id ) {
                continue;
            }

            $label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );

            if ( ! isset( $recipients[ $id ] ) ) {
                $recipients[ $id ] = [
                    'id'    => $id,
                    'label' => $label,
                ];
            }
        }

        $recipients = array_values( $recipients );
        $legacy_ids = array_map(
            static function( array $recipient ): string {
                return (string) $recipient['id'];
            },
            $recipients
        );

        update_option(
            $this->option_prefix . 'chat_ids',
            implode( "\n", $legacy_ids ),
            false
        );

        return $recipients;
    }

    private function get_chat_recipients(): array {
        $stored = get_option( $this->option_prefix . 'chat_recipients', [] );
        $recipients = $this->sanitize_chat_recipients_without_side_effects( $stored );

        if ( ! empty( $recipients ) ) {
            return $recipients;
        }

        $legacy_ids = $this->parse_chat_id_list(
            get_option( $this->option_prefix . 'chat_ids', '' )
        );

        return array_map(
            static function( string $id ): array {
                return [
                    'id'    => $id,
                    'label' => '',
                ];
            },
            $legacy_ids
        );
    }

    private function sanitize_chat_recipients_without_side_effects( $value ): array {
        if ( ! is_array( $value ) ) {
            return [];
        }

        $recipients = [];

        foreach ( $value as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }

            $id = $this->sanitize_single_chat_id( $row['id'] ?? '' );
            if ( '' === $id ) {
                continue;
            }

            if ( ! isset( $recipients[ $id ] ) ) {
                $recipients[ $id ] = [
                    'id'    => $id,
                    'label' => sanitize_text_field( (string) ( $row['label'] ?? '' ) ),
                ];
            }
        }

        return array_values( $recipients );
    }

    private function get_configured_chat_ids(): array {
        if ( defined( 'TGNOTIFY_CHAT_IDS' ) && TGNOTIFY_CHAT_IDS ) {
            return $this->parse_chat_id_list( TGNOTIFY_CHAT_IDS );
        }

        $recipients = $this->get_chat_recipients();
        $ids = array_map(
            static function( array $recipient ): string {
                return (string) ( $recipient['id'] ?? '' );
            },
            $recipients
        );

        return array_values( array_unique( array_filter( $ids ) ) );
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
        return wp_kses_post( $value );
    }

    public function sanitize_cf7_form_ids( $value ): string {
        if ( is_array( $value ) ) {
            $value = implode( "\n", array_map( 'strval', $value ) );
        }

        if ( ! is_string( $value ) ) {
            return '';
        }

        $ids = preg_split( '/[\r\n,;]+/', $value );
        $ids = is_array( $ids ) ? array_map( 'trim', $ids ) : [];
        $ids = array_filter( $ids, static function( $item ) {
            return preg_match( '/^[0-9]+$/', $item );
        } );

        if ( empty( $ids ) ) {
            return '';
        }

        $ids = array_unique( $ids );
        return implode( "\n", $ids );
    }

    public function get_default_order_template(): string {
        return "<b>Новый заказ #{order_id}</b>\nСтатус: {from_status} → {to_status}\nКлиент: {customer_name}\nТелефон: {phone}\nE-mail: {email}\nСумма: {total}\nТовары:\n{items}\nСсылка: {order_link}";
    }

    public function get_default_cf7_template(): string {
        return "<b>Новая отправка CF7</b>\nФорма: {form_title}\n{all_fields}";
    }

    private function get_options(): array {
        $keys = [ 'bot_token', 'chat_ids', 'chat_recipients', 'parse_mode', 'send_async', 'order_template', 'cf7_template', 'last_error' ];
        $opts = [];
        foreach ( $keys as $k ) {
            $opts[ $k ] = get_option( $this->option_prefix . $k );
        }
        return $opts;
    }

    private function is_wc_notifications_enabled(): bool {
        $value = get_option( $this->option_prefix . 'enable_wc_notifications', true );
        return (bool) $value;
    }

    private function is_cf7_notifications_enabled(): bool {
        $value = get_option( $this->option_prefix . 'enable_cf7_notifications', true );
        return (bool) $value;
    }

    private function get_cf7_enabled_form_ids(): array {
        $raw = get_option( $this->option_prefix . 'cf7_enabled_forms', '' );

        if ( is_array( $raw ) ) {
            $raw = implode( "\n", array_map( 'strval', $raw ) );
        }

        $normalized = $this->sanitize_cf7_form_ids( $raw );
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
