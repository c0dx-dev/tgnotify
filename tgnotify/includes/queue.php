<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait C0DX_TGNotify_Queue {
    /** Repair a lost schedule on ordinary traffic, throttled after failure. */
    public function maybe_repair_queue_schedule(): void {
        try {
            if ( C0DX_TGNotify_Queue_Cron::is_scheduled() ||
                get_transient( 'tgnotify_schedule_repair_v1' ) ||
                ! C0DX_TGNotify_Queue_Schema::transaction_boundary() ) { return; }
            set_transient( 'tgnotify_schedule_repair_v1', 1, MINUTE_IN_SECONDS );
            $ready = C0DX_TGNotify_Queue_Lifecycle::prepare();
            if ( is_wp_error( $ready ) ) { $this->record_delivery_error( $ready ); }
        } catch ( Throwable $error ) {
            $this->record_delivery_error( 'scheduling' );
        }
    }

    public function handle_clear_queue() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Нет доступа' );
        }
        check_admin_referer( 'tgnotify_clear_queue', 'tgnotify_clear_queue_nonce' );
        $store = C0DX_TGNotify_Queue_Lifecycle::open_runtime();
        $result = is_wp_error( $store ) ? $store : ( new C0DX_TGNotify_Queue_Delivery( $store ) )->clear();
        if ( is_wp_error( $result ) ) {
            $this->record_delivery_error( $result );
            $this->set_admin_notice( $result->get_error_message(), 'error' );
        } else {
            $this->set_admin_notice( sprintf(
                /* translators: %d: number of cancellation requests */
                __( 'Cancellation requested for %d notifications. An HTTP request already started cannot be recalled.', 'tgnotify' ),
                (int) $result['marked']
            ), 'info' );
        }
        wp_safe_redirect( $this->get_settings_page_url() );
        exit;
    }

    public function process_message_queue(): void {
        try {
            $this->run_durable_queue_tick();
        } catch ( Throwable $error ) {
            $this->record_delivery_error( 'delivery' );
        }
    }

    private function run_durable_queue_tick(): void {
        $store = C0DX_TGNotify_Queue_Lifecycle::open_runtime();
        if ( is_wp_error( $store ) ) { $this->record_delivery_error( $store ); return; }
        $delivery = new C0DX_TGNotify_Queue_Delivery( $store, function( array $context, string $kind ): void {
            try {
                $this->finalize_queued_job( [ 'context' => $context + [
                    'type' => 'order', 'is_new_order' => 'new' === $kind,
                ] ] );
            } catch ( Throwable $error ) {
                $this->record_delivery_error( 'metadata' );
            }
        } );
        $result = $delivery->run_async();
        if ( is_wp_error( $result ) ) { $this->record_delivery_error( $result ); }
        $scheduled = C0DX_TGNotify_Queue_Lifecycle::ensure_schedule( $store );
        if ( is_wp_error( $scheduled ) ) { $this->record_delivery_error( 'scheduling' ); }
    }

    private function get_queue_status_overview(): array {
        $store = C0DX_TGNotify_Queue_Lifecycle::open_runtime();
        $result = is_wp_error( $store ) ? $store : $store->overview();
        $scheduled = C0DX_TGNotify_Queue_Cron::is_scheduled() ? wp_next_scheduled( C0DX_TGNotify_Queue_Cron::HOOK ) : null;
        if ( is_wp_error( $result ) ) {
            return [ 'error' => $result->get_error_message(), 'scheduled' => $scheduled ];
        }
        return $result + [ 'scheduled' => $scheduled ];
    }
}
