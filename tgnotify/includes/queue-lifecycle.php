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
                __( 'Old TGNotify queue data remains. Finish or explicitly clear it on the previous version before switching delivery.', 'tgnotify' ) );
        }
        if ( get_transient( 'tgnotify_queue_lock' ) ) {
            return new WP_Error( 'tgnotify_legacy_queue_busy',
                __( 'An old TGNotify queue worker may still be active.', 'tgnotify' ) );
        }
        return true;
    }

    /** No runtime fallback; keep any incompatible legacy queue untouched. */
    public static function open_runtime() {
        $ready = self::preflight();
        return true === $ready ? C0DX_TGNotify_Queue_Store::open() : $ready;
    }

    /** Serialize only schedule repair, not ordinary admissions or sync claims. */
    public static function ensure_schedule( C0DX_TGNotify_Queue_Store $store ) {
        if ( C0DX_TGNotify_Queue_Cron::is_scheduled() ) { return true; }
        $worker = $store->acquire_worker();
        if ( is_wp_error( $worker ) ) { return $worker; }
        if ( null === $worker ) {
            return C0DX_TGNotify_Queue_Cron::is_scheduled() ? true :
                new WP_Error( 'tgnotify_lifecycle_busy', __( 'TGNotify delivery is busy.', 'tgnotify' ) );
        }
        try {
            $ready = self::preflight();
            if ( true !== $ready ) { return $ready; }
            // The first lookup may have populated this request's options cache
            // before a different worker repaired the schedule. Re-read inside
            // our lease before writing WordPress's shared cron option.
            // Core can store cron either in alloptions or as a separate entry.
            wp_cache_delete( 'alloptions', 'options' );
            wp_cache_delete( 'cron', 'options' );
            wp_cache_delete( 'notoptions', 'options' );
            if ( C0DX_TGNotify_Queue_Cron::is_scheduled() ) { return true; }
            $event = wp_get_scheduled_event( C0DX_TGNotify_Queue_Cron::HOOK );
            if ( $event && ! $event->schedule ) {
                $removed = wp_clear_scheduled_hook( C0DX_TGNotify_Queue_Cron::HOOK, [], true );
                if ( false === $removed || is_wp_error( $removed ) ) {
                    return new WP_Error( 'tgnotify_cron_unavailable', __( 'TGNotify delivery scheduling is unavailable.', 'tgnotify' ) );
                }
            }
            $ready = C0DX_TGNotify_Queue_Cron::ensure();
            return $ready;
        } finally {
            $store->release_worker( $worker );
        }
    }

    /** Call outside foreign transactions, with the new cron schedule filter registered. */
    public static function prepare() {
        $store = self::open_runtime();
        if ( is_wp_error( $store ) ) { return $store; }
        $ready = self::ensure_schedule( $store );
        return true === $ready ? $store : $ready;
    }
}
