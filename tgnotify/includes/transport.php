<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Transport {
    /** Admit the prepared notification exactly once per event key; no legacy transport. */
    private function send_message_to_configured_chats( string $message, array $context = [],
        string $source = 'test', string $kind = 'test', ?string $event_key = null ) {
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
            return new WP_Error( 'tgnotify_queue_invalid_message', __( 'The notification is invalid.', 'tgnotify' ) );
        }

        if ( 'order' === ( $context['type'] ?? null ) ) {
            $source = 'wc';
            $kind = ! empty( $context['is_new_order'] ) ? 'new' : 'status';
            unset( $context['type'], $context['is_new_order'] );
            if ( 'new' === $kind ) {
                $event_key = hash( 'sha256', 'tgnotify:wc:new:' . $context['order_id'] );
            }
            // Status occurrence identity is deliberately provisional until the WooCommerce stage.
        }
        $event_key = $event_key ?? bin2hex( random_bytes( 32 ) );
        $mode = get_option( $this->option_prefix . 'send_async' ) ? 'async' : 'sync';
        $store = C0DX_TGNotify_Queue_Lifecycle::open_runtime();
        if ( is_wp_error( $store ) ) { return $store; }
        $admitted = $store->admit_configured( $event_key, $source, $kind, $mode, $message, $parse_mode, $context );
        if ( is_wp_error( $admitted ) ) { return $admitted; }
        $scheduled = C0DX_TGNotify_Queue_Lifecycle::ensure_schedule( $store );
        $warning = is_wp_error( $scheduled );
        if ( $warning ) { $this->record_delivery_error( 'scheduling' ); }
        if ( ! $admitted['created'] ) { return [ 'duplicate' => true ]; }
        if ( 'async' === $mode ) {
            return [ 'queued' => true, 'schedule_warning' => $warning ];
        }
        $result = ( new C0DX_TGNotify_Queue_Delivery( $store ) )->run_sync( $admitted['id'] );
        if ( is_wp_error( $result ) ) { return $result; }
        $sent = (int) ( $result['counts']['delivered'] ?? 0 );
        if ( 'success' !== ( $result['outcome'] ?? null ) ) {
            return new WP_Error( 'tgnotify_send_failed', sprintf(
                /* translators: %d: confirmed deliveries */
                __( 'Telegram delivery was not fully confirmed. Delivered: %d.', 'tgnotify' ), $sent
            ), [ 'sent' => $sent ] );
        }
        return [ 'sent' => $sent, 'schedule_warning' => $warning ];
    }
}
