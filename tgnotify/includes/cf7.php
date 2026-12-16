<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_CF7 {
    private ?SplObjectStorage $cf7_seen = null;

    /** Published form definitions only; never load stored submissions. */
    private function get_cf7_admin_forms(): array {
        if ( ! class_exists( 'WPCF7_ContactForm' ) || ! post_type_exists( 'wpcf7_contact_form' ) ) {
            return [];
        }
        return get_posts( [
            'post_type' => 'wpcf7_contact_form', 'post_status' => 'publish',
            'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC',
        ] );
    }

    private function get_cf7_form_fields( $form ): array {
        if ( ! $form instanceof WPCF7_ContactForm ) { return []; }
        $fields = [];
        foreach ( (array) $form->scan_form_tags() as $tag ) {
            $name = $tag->name ?? '';
            $type = $tag->basetype ?? '';
            // These are static message fields, not file uploads or validation controls.
            if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z][A-Za-z0-9_.:-]*$/D', $name ) ||
                ! is_string( $type ) || in_array( $type, [ 'file', 'quiz', 'captchar', 'captchac', 'captcha', 'recaptcha', 'response', 'submit', 'count' ], true ) ) {
                continue;
            }
            if ( ! array_key_exists( $name, $fields ) ) { $fields[$name] = $type; }
        }
        return $fields;
    }

    /** Test data only. Do not submit a form, invoke mail, or use configured default values. */
    private function cf7_test_payload( $requested ) {
        if ( null === $requested || '0' === $requested ) {
            return [
                'title' => $this->with_site_locale( static fn() => __( 'Test form', 'tgnotify' ) ),
                'fields' => [
                    'name' => $this->with_site_locale( static fn() => __( 'Alex Smith', 'tgnotify' ) ),
                    'email' => 'test@example.com',
                    'phone' => $this->with_site_locale( static fn() => __( '+1 202 555 0100', 'tgnotify' ) ),
                    'message' => $this->with_site_locale( static fn() => __( 'Hello! I would like to know the delivery time.', 'tgnotify' ) ),
                ],
            ];
        }
        $id = is_string( $requested ) && preg_match( '/^[1-9][0-9]*$/D', $requested ) ? (int) $requested : 0;
        $form = $id > 0 && (string) $id === $requested && class_exists( 'WPCF7_ContactForm' ) &&
            get_post_type( $id ) === 'wpcf7_contact_form' && get_post_status( $id ) === 'publish'
            ? WPCF7_ContactForm::get_instance( $id ) : null;
        if ( ! $form instanceof WPCF7_ContactForm ) {
            return new WP_Error( 'cf7_test_form', __( 'The selected CF7 form is no longer available. Reload the settings page.', 'tgnotify' ) );
        }
        $fields = [];
        foreach ( $this->get_cf7_form_fields( $form ) as $name => $type ) {
            $fields[$name] = match ( $type ) {
                'email' => 'test@example.com',
                'tel' => $this->with_site_locale( static fn() => __( '+1 202 555 0100', 'tgnotify' ) ),
                'url' => 'https://example.com/',
                'number', 'range' => '2',
                'date' => '2026-01-15',
                'acceptance' => '1',
                'checkbox', 'radio', 'select' => $this->with_site_locale( static fn() => __( 'Sample option', 'tgnotify' ) ),
                'textarea' => $this->with_site_locale( static fn() => __( "Sample text\nSecond line", 'tgnotify' ) ),
                default => $this->with_site_locale( static fn() => __( 'Sample text', 'tgnotify' ) ),
            };
        }
        return [ 'title' => sanitize_textarea_field( $form->title() ), 'fields' => $fields ];
    }

    public function on_cf7_mail_sent( $contact_form ) {
        if ( ! $this->is_cf7_notifications_enabled() ) {
            return;
        }

        if ( ! class_exists( 'WPCF7_Submission' ) ) {
            return;
        }
        $submission = WPCF7_Submission::get_instance();
        if ( ! $submission ) {
            return;
        }

        $form_id = method_exists( $contact_form, 'id' ) ? (int) $contact_form->id() : 0;
        $allowed_forms = $this->get_cf7_enabled_form_ids();
        if ( ! empty( $allowed_forms ) && ( $form_id <= 0 || ! in_array( $form_id, $allowed_forms, true ) ) ) {
            return;
        }

        $raw_data = $submission->get_posted_data();
        if ( empty( $raw_data ) || ! is_array( $raw_data ) ) {
            return;
        }

        $title = sanitize_textarea_field( $contact_form->title() );

        $sanitized_data = [];
        foreach ( $raw_data as $k => $v ) {
            if ( ! is_string( $k ) || '' === $k || str_starts_with( $k, '_' ) ) {
                continue;
            }

            if ( is_array( $v ) ) {
                $value = implode( ', ', array_map( 'sanitize_text_field', array_filter( $v, 'is_scalar' ) ) );
            } else {
                $value = sanitize_textarea_field( $v );
            }

            $sanitized_data[ $k ] = $value;
        }

        $parse_mode = get_option( $this->option_prefix . 'parse_mode', 'HTML' );
        if ( ! in_array( $parse_mode, [ 'HTML', 'MarkdownV2' ], true ) ) {
            $parse_mode = 'HTML';
        }

        $template = get_option( $this->option_prefix . 'cf7_template' );
        if ( ! is_string( $template ) || '' === $template ) {
            $template = $this->get_default_cf7_template( $parse_mode );
        }

        $message = $this->format_cf7_message( $template, $title, $sanitized_data, $parse_mode );
        $message = $this->apply_filters_safely( 'tgnotify_cf7_message', $message, $contact_form, $sanitized_data );
        if ( ! is_string( $message ) ) { return; }

        // A repeated callback for the same submission/form in this request is not a new event.
        $this->cf7_seen ??= new SplObjectStorage();
        $seen = $this->cf7_seen->contains( $submission ) ? $this->cf7_seen[$submission] : [];
        if ( isset( $seen[$form_id] ) ) { return; }
        $seen[$form_id] = true;
        $this->cf7_seen[$submission] = $seen;
        $this->send_message_to_configured_chats( $message, [], 'cf7', 'submission' );
    }
}
