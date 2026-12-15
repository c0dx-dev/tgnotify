<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Explicit boundary for the first switch from the experimental transient queue. */
final class C0DX_TGNotify_Queue_Lifecycle {
    /**
     * Do not interpret absence of a transient lock as proof a legacy request ended.
     * Administrators must drain old queues in a quiet window before the first upgrade.
     */
    public static function preflight() {
        $legacy = get_transient( 'tgnotify_queue' );
        if ( false !== $legacy && [] !== $legacy ) {
            return new WP_Error( 'tgnotify_legacy_queue_pending',
                __( 'Old TGNotify queue data remains. Finish or explicitly clear it before switching delivery.', 'tgnotify' ) );
        }
        if ( get_transient( 'tgnotify_queue_lock' ) ) {
            return new WP_Error( 'tgnotify_legacy_queue_busy',
                __( 'An old TGNotify queue worker may still be active.', 'tgnotify' ) );
        }
        return true;
    }

    /** Call outside foreign transactions, with new cron schedule filter registered. */
    public static function prepare() {
        $ready = self::preflight();
        if ( true !== $ready ) { return $ready; }
        $store = C0DX_TGNotify_Queue_Store::open();
        if ( is_wp_error( $store ) ) { return $store; }
        $worker = $store->acquire_worker();
        if ( is_wp_error( $worker ) ) { return $worker; }
        if ( null === $worker ) {
            return new WP_Error( 'tgnotify_lifecycle_busy', __( 'TGNotify delivery is busy.', 'tgnotify' ) );
        }
        try {
            $ready = self::preflight();
            if ( true !== $ready ) { return $ready; }
            $event = wp_get_scheduled_event( C0DX_TGNotify_Queue_Cron::HOOK );
            if ( $event && ! $event->schedule ) {
                $removed = wp_clear_scheduled_hook( C0DX_TGNotify_Queue_Cron::HOOK, [], true );
                if ( false === $removed || is_wp_error( $removed ) ) {
                    return new WP_Error( 'tgnotify_cron_unavailable', __( 'TGNotify delivery scheduling is unavailable.', 'tgnotify' ) );
                }
            }
            $ready = C0DX_TGNotify_Queue_Cron::ensure();
            return true === $ready ? $store : $ready;
        } finally {
            $store->release_worker( $worker );
        }
    }
}
