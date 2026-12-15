<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** A single address book, with per-integration assignments and fresh delivery snapshots. */
final class C0DX_TGNotify_Recipient_Routing {
    /**
     * Legacy rows without assignments receive both integrations.
     * Once explicitly saved, both flags are required; missing or invalid flags fail closed.
     */
    public static function normalize( array $rows, bool $legacy = false ): array {
        $out = [];
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) || ! is_string( $row['id'] ?? null ) ) { continue; }
            $id = trim( $row['id'] );
            if ( ! self::valid_chat( $id ) ) { continue; }
            if ( isset( $out[$id] ) ) { continue; }
            $old = $legacy && ! array_key_exists( 'wc', $row ) && ! array_key_exists( 'cf7', $row );
            $out[$id] = [
                'id' => $id,
                'label' => is_string( $row['label'] ?? null ) ? sanitize_text_field( $row['label'] ) : '',
                'wc' => $old || self::enabled( $row['wc'] ?? false ),
                'cf7' => $old || self::enabled( $row['cf7'] ?? false ),
            ];
        }
        return array_values( $out );
    }

    /** Canonical explicit save format. An empty address book never falls back to legacy IDs. */
    public static function saved_book( array $rows ): array {
        return [ 'version' => 1, 'recipients' => self::normalize( $rows ) ];
    }

    public static function read_book( $stored, $legacy_ids ): array {
        if ( is_array( $stored ) && array_key_exists( 'version', $stored ) ) {
            return 1 === $stored['version'] && is_array( $stored['recipients'] ?? null )
                ? self::normalize( $stored['recipients'] ) : [];
        }
        // Only a missing or explicitly empty legacy list can inherit legacy IDs.
        if ( is_array( $stored ) && $stored ) { return self::normalize( $stored, true ); }
        if ( ! is_array( $stored ) && null !== $stored ) { return []; }
        return array_map( static fn( $id ) => [ 'id' => $id, 'label' => '', 'wc' => true, 'cf7' => true ],
            self::parse_ids( $legacy_ids ) );
    }

    /** Fresh persisted configuration, not a possibly stale per-request option cache. */
    public static function snapshot( string $source ) {
        global $wpdb;
        if ( ! in_array( $source, [ 'wc', 'cf7', 'test' ], true ) ) { return self::error(); }
        $previous = $wpdb->suppress_errors( true );
        try {
            $rows = $wpdb->get_results(
                "SELECT option_name,option_value FROM $wpdb->options WHERE option_name IN
                ('tgnotify_bot_token','tgnotify_chat_recipients','tgnotify_chat_ids')", ARRAY_A
            );
            if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) { return self::error(); }
        } finally {
            $wpdb->suppress_errors( $previous );
        }
        $options = array_column( $rows, 'option_value', 'option_name' );
        $token = defined( 'TGNOTIFY_BOT_TOKEN' ) && TGNOTIFY_BOT_TOKEN
            ? TGNOTIFY_BOT_TOKEN : ( $options['tgnotify_bot_token'] ?? '' );
        $token = is_string( $token ) ? $token : '';
        $fingerprint = self::fingerprint( $token );

        if ( defined( 'TGNOTIFY_CHAT_IDS' ) && TGNOTIFY_CHAT_IDS ) {
            $chats = self::parse_ids( TGNOTIFY_CHAT_IDS );
        } else {
            $stored = $options['tgnotify_chat_recipients'] ?? null;
            // Options contain a serialized array, never executable configuration objects.
            if ( is_string( $stored ) && is_serialized( $stored ) ) {
                $stored = @unserialize( $stored, [ 'allowed_classes' => false ] );
            }
            $book = self::read_book( $stored, $options['tgnotify_chat_ids'] ?? '' );
            $chats = [];
            foreach ( $book as $row ) {
                if ( 'test' === $source ? ( $row['wc'] || $row['cf7'] ) : $row[$source] ) {
                    $chats[] = $row['id'];
                }
            }
        }
        return [ 'token' => $token, 'fingerprint' => $fingerprint, 'chats' => $chats ];
    }

    public static function fingerprint( string $token ): ?string {
        if ( strlen( $token ) > 256 || ! preg_match( '/^[0-9]+:[A-Za-z0-9_-]+$/D', $token ) ) { return null; }
        return hash_hmac( 'sha256', 'tgnotify:token:v1:' . $token, wp_salt( 'auth' ) );
    }

    private static function enabled( $value ): bool {
        return in_array( $value, [ true, 1, '1' ], true );
    }

    private static function valid_chat( string $id ): bool {
        return 1 === preg_match( '/^(?:-?\d+|@[A-Za-z0-9_]{5,})$/D', $id );
    }

    private static function parse_ids( $value ): array {
        $parts = is_array( $value ) ? $value : ( is_string( $value ) ? preg_split( '/[\r\n,;]+/', $value ) : [] );
        $ids = [];
        foreach ( $parts as $part ) {
            if ( ! is_string( $part ) && ! is_int( $part ) ) { continue; }
            $id = trim( (string) $part );
            if ( self::valid_chat( $id ) ) { $ids[] = $id; }
        }
        return array_values( array_unique( $ids ) );
    }

    private static function error(): WP_Error {
        return new WP_Error( 'tgnotify_routing_unavailable', __( 'TGNotify recipient configuration is unavailable.', 'tgnotify' ) );
    }
}
