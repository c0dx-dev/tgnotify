<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_CF7 {
    private ?SplObjectStorage $cf7_seen = null;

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
        $all_fields_lines = [];
        foreach ( $raw_data as $k => $v ) {
            if ( ! is_string( $k ) || '' === $k || str_starts_with( $k, '_' ) ) {
                continue;
            }

            if ( is_array( $v ) ) {
                $value = implode( ', ', array_map( 'sanitize_text_field', $v ) );
            } else {
                $value = sanitize_textarea_field( $v );
            }

            $sanitized_data[ $k ] = $value;
            $all_fields_lines[] = $k . ': ' . $value;
        }

        $all_fields_text = implode( "\r\n", $all_fields_lines );

        $parse_mode = get_option( $this->option_prefix . 'parse_mode', 'HTML' );
        if ( ! in_array( $parse_mode, [ 'HTML', 'MarkdownV2' ], true ) ) {
            $parse_mode = 'HTML';
        }

        $title_prepared = $this->prepare_text_for_parse_mode( $title, $parse_mode );
        $all_fields_prepared = $this->prepare_text_for_parse_mode( $all_fields_text, $parse_mode );

        $template = get_option( $this->option_prefix . 'cf7_template' );
        if ( ! $template ) {
            $template = "<b>Новая отправка CF7</b>
Форма: {form_title}
{all_fields}";
        }

        $message = strtr( $template, [ '{form_title}' => $title_prepared, '{all_fields}' => $all_fields_prepared ] );

        foreach ( $sanitized_data as $k => $v ) {
            $placeholder_key = sanitize_key( $k );
            if ( '' === $placeholder_key ) {
                continue;
            }

            $prepared_value = $this->prepare_text_for_parse_mode( $v, $parse_mode );
            $message = str_replace( '{field_' . $placeholder_key . '}', $prepared_value, $message );
        }

        $message = $this->apply_filters_safely( 'tgnotify_cf7_message', $message, $contact_form, $sanitized_data );

        // A repeated callback for the same submission/form in this request is not a new event.
        $this->cf7_seen ??= new SplObjectStorage();
        $seen = $this->cf7_seen->contains( $submission ) ? $this->cf7_seen[$submission] : [];
        if ( isset( $seen[$form_id] ) ) { return; }
        $seen[$form_id] = true;
        $this->cf7_seen[$submission] = $seen;
        $this->send_message_to_configured_chats( $message, [], 'cf7', 'submission' );
    }
}
