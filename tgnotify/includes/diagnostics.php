<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Diagnostics {
    private string $delivery_error_option = 'tgnotify_delivery_error_v1';
    private ?array $current_delivery_error = null;

    /** Only fixed categories and timestamps; never persist external error text. */
    private function record_delivery_error( $error ): void {
        $code = is_wp_error( $error ) ? $error->get_error_code() : $error;
        $reason = match ( $code ) {
            'tgnotify_legacy_queue_pending' => 'legacy_pending',
            'tgnotify_legacy_queue_busy' => 'legacy_busy',
            'tgnotify_schema_transaction', 'tgnotify_queue_transaction' => 'transaction',
            'tgnotify_queue_full', 'tgnotify_queue_busy' => 'capacity',
            'tgnotify_queue_no_recipients', 'tgnotify_queue_invalid_fingerprint', 'tgnotify_routing_unavailable' => 'configuration',
            'tgnotify_queue_invalid_message', 'tgnotify_queue_payload_limit' => 'message',
            'tgnotify_message_too_long' => 'message_too_long',
            'tgnotify_cron_unavailable', 'tgnotify_lifecycle_busy', 'scheduling' => 'scheduling',
            'tgnotify_send_failed', 'delivery' => 'delivery',
            'filter', 'tgnotify_message_filter' => 'filter',
            'metadata' => 'metadata',
            default => is_string( $code ) && str_starts_with( $code, 'tgnotify_schema_' ) ? 'schema' : 'database',
        };
        $this->current_delivery_error = [ 'reason' => $reason, 'at' => time() ];
        global $wpdb;
        try {
            if ( isset( $wpdb ) && C0DX_TGNotify_Queue_Schema::transaction_boundary() ) {
                // Bounded single option, no event history. A later unrelated success does not erase it.
                $saved = update_option( $this->delivery_error_option, $this->current_delivery_error, false );
                if ( $saved || get_option( $this->delivery_error_option ) === $this->current_delivery_error ) { return; }
            }
        } catch ( Throwable $ignored ) {
            // Do not turn failed diagnostics into a failed business operation.
        }
        // If persistence is unavailable, emit at most one fixed category per request
        // to an explicitly enabled WordPress debug log. Never include SQL or data.
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
            static $logged = false;
            if ( ! $logged ) {
                $logged = true;
                error_log( 'TGNotify delivery: ' . $reason );
            }
        }
    }

    private function get_delivery_error(): ?array {
        $value = $this->current_delivery_error ?? get_option( $this->delivery_error_option, null );
        if ( ! is_array( $value ) || ! is_int( $value['at'] ?? null ) ||
            $value['at'] <= time() - DAY_IN_SECONDS || ! is_string( $value['reason'] ?? null ) ) { return null; }
        $messages = [
            'legacy_pending' => __( 'Old TGNotify queue data remains. Finish or explicitly clear it on the previous version before switching delivery.', 'tgnotify' ),
            'legacy_busy' => __( 'An old TGNotify queue worker may still be active.', 'tgnotify' ),
            'transaction' => __( 'Delivery was refused because the database transaction boundary was not safe.', 'tgnotify' ),
            'capacity' => __( 'Delivery queue is full or busy.', 'tgnotify' ),
            'configuration' => __( 'Bot token or recipients are missing or invalid for this integration.', 'tgnotify' ),
            'message' => __( 'The notification is invalid or exceeds the queue size limit.', 'tgnotify' ),
            'message_too_long' => __( 'Telegram message exceeds 4096 characters after formatting. Shorten the message template or select fewer fields.', 'tgnotify' ),
            'scheduling' => __( 'TGNotify delivery scheduling is unavailable.', 'tgnotify' ),
            'delivery' => __( 'Telegram delivery was not fully confirmed.', 'tgnotify' ),
            'filter' => __( 'A message filter failed.', 'tgnotify' ),
            'metadata' => __( 'Order notification metadata could not be saved.', 'tgnotify' ),
            'schema' => __( 'The TGNotify delivery table is unavailable or incompatible.', 'tgnotify' ),
            'database' => __( 'TGNotify could not complete a delivery operation.', 'tgnotify' ),
        ];
        return isset( $messages[$value['reason']] ) ? [ 'message' => $messages[$value['reason']], 'at' => $value['at'] ] : null;
    }
}
