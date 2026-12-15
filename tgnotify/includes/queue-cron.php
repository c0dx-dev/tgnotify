<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Recurring schedule; register only when the durable backend is active. */
final class C0DX_TGNotify_Queue_Cron {
    public const HOOK = 'tgnotify_send_queued_messages';
    public const SCHEDULE = 'tgnotify_every_minute';
    public const INTERVAL = 60;

    public static function register( callable $callback ): void {
        add_filter( 'cron_schedules', [ self::class, 'schedules' ] );
        add_action( self::HOOK, $callback );
    }

    public static function schedules( array $schedules ): array {
        $schedules[self::SCHEDULE] = [ 'interval' => self::INTERVAL, 'display' => __( 'Every minute', 'tgnotify' ) ];
        return $schedules;
    }

    /** Idempotent check; old single-event schedules must be handled at cutover. */
    public static function ensure() {
        $event = wp_get_scheduled_event( self::HOOK );
        if ( $event ) {
            return self::valid( $event ) ? true : self::error();
        }
        $result = wp_schedule_event( time() + self::INTERVAL, self::SCHEDULE, self::HOOK, [], true );
        $event = wp_get_scheduled_event( self::HOOK );
        // Verify actual persisted schedule, including after a concurrent attempt.
        return $event && self::valid( $event ) ? true : self::error();
    }

    public static function is_scheduled(): bool {
        $event = wp_get_scheduled_event( self::HOOK );
        return $event && self::valid( $event );
    }

    private static function valid( $event ): bool {
        return self::SCHEDULE === $event->schedule && self::INTERVAL === (int) $event->interval;
    }

    private static function error(): WP_Error {
        return new WP_Error( 'tgnotify_cron_unavailable', __( 'TGNotify delivery scheduling is unavailable.', 'tgnotify' ) );
    }
}
