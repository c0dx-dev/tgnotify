<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Durable delivery records. Open only at a controlled schema lifecycle boundary. */
final class C0DX_TGNotify_Queue_Store {
    public const CAPACITY = 200;
    public const MAX_PAYLOAD_BYTES = 65536;
    public const TTL = 21600;
    private const SLOT_ATTEMPTS = 5;

    private function __construct( private wpdb $db, private string $table ) {}

    /** Returns a store or WP_Error; never initialize schema inside another plugin's transaction. */
    public static function open() {
        global $wpdb;
        $ready = C0DX_TGNotify_Queue_Schema::ensure();
        return true === $ready ? new self( $wpdb, C0DX_TGNotify_Queue_Schema::table_name() ) : $ready;
    }

    /**
     * Register one event, with a snapshot of its original message and recipients.
     * Call outside an explicit transaction, with autocommit enabled.
     * The caller supplies a stable event key, not a hash of the message.
     * Returns ['id' => string, 'created' => bool] or a safe WP_Error.
     * A duplicate never modifies the original record or authorizes another delivery.
     */
    public function admit( string $event_key, string $source, string $kind, string $mode,
        string $text, string $parse_mode, array $chats, array $context = [] ) {
        global $wpdb;
        if ( $this->db !== $wpdb || $this->table !== C0DX_TGNotify_Queue_Schema::table_name() ) {
            return self::error( 'site_changed' );
        }
        $kinds = [ 'wc' => [ 'new', 'status' ], 'cf7' => [ 'submission' ], 'test' => [ 'test' ] ];
        if ( ! preg_match( '/^[a-f0-9]{64}$/D', $event_key ) ||
            ! isset( $kinds[$source] ) || ! in_array( $kind, $kinds[$source], true ) ||
            ! in_array( $mode, [ 'sync', 'async' ], true ) ) {
            return self::error( 'invalid_event' );
        }
        $payload = self::encode_payload( $source, $kind, $text, $parse_mode, $chats, $context );
        if ( is_wp_error( $payload ) ) {
            return $payload;
        }

        $previous = $this->db->suppress_errors( true );
        try {
            // Reject disabled autocommit. Explicit transactions remain a caller precondition.
            $clock = $this->db->get_row( 'SELECT UNIX_TIMESTAMP() AS now_utc, @@autocommit AS auto_commit', ARRAY_A );
            if ( '' !== $this->db->last_error || ! is_array( $clock ) || (int) $clock['now_utc'] <= 0 ) {
                return self::error( 'database' );
            }
            if ( 1 !== (int) $clock['auto_commit'] ) {
                return self::error( 'transaction' );
            }
            $now = (int) $clock['now_utc'];

            for ( $attempt = 0; $attempt < self::SLOT_ATTEMPTS; ++$attempt ) {
                $existing = $this->existing( $event_key, $source, $kind );
                if ( null !== $existing ) {
                    return $existing;
                }
                $slots = $this->db->get_col( $this->db->prepare(
                    "SELECT active_slot FROM $this->table WHERE active_slot BETWEEN 1 AND %d",
                    self::CAPACITY
                ) );
                if ( '' !== $this->db->last_error ) {
                    return self::error( 'database' );
                }
                $free = array_values( array_diff( range( 1, self::CAPACITY ), $slots ) );
                if ( ! $free ) {
                    // A concurrent producer may have admitted this very event.
                    return $this->existing( $event_key, $source, $kind ) ?? self::error( 'full' );
                }
                $slot = $free[0];
                $inserted = $this->db->insert( $this->table, [
                    'event_key' => $event_key,
                    'source' => $source,
                    'kind' => $kind,
                    'mode' => $mode,
                    'state' => 'pending',
                    'active_slot' => $slot,
                    'payload' => $payload,
                    'created_at' => $now,
                    'expires_at' => $now + self::TTL,
                    'next_attempt_at' => $now,
                ], [ '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%d' ] );
                $id = (string) $this->db->insert_id;
                if ( 1 === $inserted && preg_match( '/^[1-9]\d*$/D', $id ) ) {
                    return [ 'id' => $id, 'created' => true ];
                }

                // Reconcile an ambiguous write or a competing insert by stable key.
                // Do not infer success from a failed SQL statement or use INSERT IGNORE.
                $existing = $this->existing( $event_key, $source, $kind );
                if ( null !== $existing ) {
                    return $existing;
                }
                $occupied = $this->db->get_var( $this->db->prepare(
                    "SELECT id FROM $this->table WHERE active_slot = %d", $slot
                ) );
                if ( '' !== $this->db->last_error || null === $occupied ) {
                    return self::error( 'database' );
                }
                // The selected slot was taken. Retry a bounded number of times.
            }
            return $this->existing( $event_key, $source, $kind ) ?? self::error( 'busy' );
        } finally {
            $this->db->suppress_errors( $previous );
        }
    }

    private function existing( string $event_key, string $source, string $kind ) {
        $row = $this->db->get_row( $this->db->prepare(
            "SELECT id, source, kind FROM $this->table WHERE event_key = %s", $event_key
        ), ARRAY_A );
        if ( '' !== $this->db->last_error ) {
            return self::error( 'database' );
        }
        if ( null === $row ) {
            return null;
        }
        if ( $source !== $row['source'] || $kind !== $row['kind'] ) {
            return self::error( 'event_conflict' );
        }
        return [ 'id' => (string) $row['id'], 'created' => false ];
    }

    private static function encode_payload( string $source, string $kind, string $text, string $parse_mode,
        array $chats, array $context ) {
        if ( ! in_array( $parse_mode, [ 'HTML', 'MarkdownV2' ], true ) || '' === trim( $text ) ) {
            return self::error( 'invalid_message' );
        }
        if ( strlen( $text ) > self::MAX_PAYLOAD_BYTES ) {
            return self::error( 'payload_limit' );
        }
        if ( ! $chats ) {
            return self::error( 'no_recipients' );
        }
        $recipients = [];
        $seen = [];
        $bytes = 0;
        foreach ( $chats as $chat ) {
            if ( ! is_string( $chat ) || ! preg_match( '/^(?:-?\d+|@[A-Za-z0-9_]{5,})$/D', $chat ) ) {
                return self::error( 'invalid_recipient' );
            }
            if ( isset( $seen[$chat] ) ) {
                continue;
            }
            $seen[$chat] = true;
            // Each distinct address must fit within the serialized payload.
            $bytes += strlen( $chat ) + strlen( '{"chat_id":"","state":"pending","attempts":0,"next_attempt_at":null}' ) + 1;
            if ( $bytes > self::MAX_PAYLOAD_BYTES ) {
                return self::error( 'payload_limit' );
            }
            $recipients[] = [ 'chat_id' => $chat, 'state' => 'pending', 'attempts' => 0, 'next_attempt_at' => null ];
        }
        // Persist only the minimal WC context, not arbitrary event data or credentials.
        if ( 'wc' === $source ) {
            if ( array_diff( array_keys( $context ), [ 'order_id', 'from_status', 'to_status' ] ) ||
                ! is_int( $context['order_id'] ?? null ) || $context['order_id'] <= 0 ||
                ! self::valid_status( $context['to_status'] ?? null ) ||
                ( 'status' === $kind && ! self::valid_status( $context['from_status'] ?? null ) ) ||
                ( 'new' === $kind && null !== ( $context['from_status'] ?? null ) ) ) {
                return self::error( 'invalid_context' );
            }
            $context = [ 'order_id' => $context['order_id'], 'from_status' => $context['from_status'] ?? null,
                'to_status' => $context['to_status'] ];
        } elseif ( $context ) {
            return self::error( 'invalid_context' );
        }

        try {
            // ASCII JSON also works on older WordPress table character sets.
            $payload = json_encode( [
                'version' => 1,
                'text' => $text,
                'parse_mode' => $parse_mode,
                'recipients' => $recipients,
                'context' => $context,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
        } catch ( JsonException $error ) {
            return self::error( 'invalid_message' );
        }
        return strlen( $payload ) <= self::MAX_PAYLOAD_BYTES ? $payload : self::error( 'payload_limit' );
    }

    private static function valid_status( $status ): bool {
        return is_string( $status ) && 1 === preg_match( '/^[a-z0-9_-]{1,64}$/D', $status );
    }

    private static function error( string $reason ): WP_Error {
        return new WP_Error( 'tgnotify_queue_' . $reason, __( 'TGNotify could not register the notification.', 'tgnotify' ) );
    }
}
