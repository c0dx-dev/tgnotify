<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Transport {
    /** Admit the prepared notification exactly once per event key; no legacy transport. */
    private function send_message_to_configured_chats( ?string $message, array $context = [],
        string $source = 'test', string $kind = 'test', ?string $event_key = null ) {
        if ( null === $message ) {
            $this->record_delivery_error( 'filter' );
            return new WP_Error( 'tgnotify_message_filter', __( 'A message filter failed.', 'tgnotify' ) );
        }
        try {
            $result = $this->dispatch_notification( $message, $context, $source, $kind, $event_key );
        } catch ( Throwable $error ) {
            $result = new WP_Error( 'tgnotify_delivery_unavailable', __( 'TGNotify could not complete a delivery operation.', 'tgnotify' ) );
        }
        if ( is_wp_error( $result ) ) { $this->record_delivery_error( $result ); }
        return $result;
    }

    private function dispatch_notification( string $message, array $context, string $source, string $kind, ?string $event_key ) {
        $parse_mode = get_option( $this->option_prefix . 'parse_mode' );
        if ( ! in_array( $parse_mode, [ 'HTML', 'MarkdownV2' ], true ) ) {
            $parse_mode = 'HTML';
        }

        // When HTML is selected, sanitize the message with wp_kses to keep only safe tags accepted by Telegram.
        if ( 'HTML' === $parse_mode ) {
            $allowed_tags = [
                'b' => [],
                'strong' => [],
                'i' => [],
                'em' => [],
                'u' => [],
                'code' => [],
                'pre' => [],
                'a' => [ 'href' => [] ],
                'br' => [],
            ];
            $message = wp_kses( $message, $allowed_tags );
        }

        $message = $this->apply_filters_safely( 'tgnotify_final_message', $message );
        if ( ! is_string( $message ) ) {
            return new WP_Error( 'tgnotify_message_filter', __( 'A message filter failed.', 'tgnotify' ) );
        }

        $event_key = $event_key ?? bin2hex( random_bytes( 32 ) );
        $mode = get_option( $this->option_prefix . 'send_async' ) ? 'async' : 'sync';
        $store = C0DX_TGNotify_Queue_Lifecycle::open_runtime();
        if ( is_wp_error( $store ) ) { return $store; }
        $admitted = $store->admit_configured( $event_key, $source, $kind, $mode, $message, $parse_mode, $context );
        if ( is_wp_error( $admitted ) ) { return $admitted; }
        if ( 'wc' === $source && 'new' === $kind ) {
            // Record confirmed admission even when a previous request won the unique key.
            $this->record_wc_new_metadata( $context['order_id'], false );
        }
        try {
            $scheduled = C0DX_TGNotify_Queue_Lifecycle::ensure_schedule( $store );
            $warning = is_wp_error( $scheduled );
        } catch ( Throwable $error ) {
            $warning = true;
        }
        if ( $warning ) { $this->record_delivery_error( 'scheduling' ); }
        if ( ! $admitted['created'] ) { return [ 'duplicate' => true ]; }
        if ( 'async' === $mode ) {
            return [ 'queued' => true, 'schedule_warning' => $warning ];
        }
        $result = ( new C0DX_TGNotify_Queue_Delivery( $store ) )->run_sync( $admitted['id'] );
        if ( is_wp_error( $result ) ) { return $result; }
        $sent = (int) ( $result['counts']['delivered'] ?? 0 );
        if ( 'wc' === $source && 'new' === $kind ) {
            // Retry accepted metadata on normal completion, even if delivery failed.
            $this->record_wc_new_metadata( $context['order_id'], 'success' === ( $result['outcome'] ?? null ) );
        }
        if ( 'success' !== ( $result['outcome'] ?? null ) ) {
            return new WP_Error( 'tgnotify_send_failed', sprintf(
                /* translators: %d: confirmed deliveries */
                __( 'Telegram delivery was not fully confirmed. Delivered: %d.', 'tgnotify' ), $sent
            ), [ 'sent' => $sent ] );
        }
        return [ 'sent' => $sent, 'schedule_warning' => $warning ];
    }
}
