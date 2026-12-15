<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** One blocking Telegram API request, with a safe, normalized delivery result. */
final class C0DX_TGNotify_Telegram_Transport {
    public const TIMEOUT = 15;
    public const MAX_MESSAGE_CHARACTERS = 4096;
    private const MAX_RESPONSE_BYTES = 262144;
    // Saturation is safely beyond the queue lifetime. Never turn a huge delay into a short one.
    private const MAX_RETRY_AFTER = 2147483647;

    /**
     * The caller supplies the effective token (the same value checked against its snapshot).
     * No options, logs, retries, recipient changes or queue state are written here.
     * Result fields are safe to persist: outcome, reason, http_status, api_code, retry_after, timestamp.
     */
    public static function send( string $token, string $chat, string $text, string $parse_mode ): array {
        if ( strlen( $token ) > 256 || ! preg_match( '/^[0-9]+:[A-Za-z0-9_-]+$/D', $token ) ) {
            return self::result( 'permanent', 'invalid_token' );
        }
        if ( ! preg_match( '/^(?:-?\d+|@[A-Za-z0-9_]{5,})$/D', $chat ) ) {
            return self::result( 'permanent', 'invalid_recipient' );
        }
        $problem = self::message_problem( $text, $parse_mode );
        if ( null !== $problem ) { return self::result( 'permanent', $problem ); }
        try {
            $body = json_encode( [
                'chat_id' => $chat,
                'text' => $text,
                'parse_mode' => $parse_mode,
                'link_preview_options' => [ 'is_disabled' => true ],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
        } catch ( JsonException $error ) {
            return self::result( 'permanent', 'invalid_message' );
        }

        try {
            $response = wp_remote_post( 'https://api.telegram.org/bot' . rawurlencode( $token ) . '/sendMessage', [
                'headers' => [ 'Content-Type' => 'application/json; charset=utf-8' ],
                'body' => $body,
                'timeout' => self::TIMEOUT,
                'blocking' => true,
                'redirection' => 0,
                'sslverify' => true,
                'limit_response_size' => self::MAX_RESPONSE_BYTES,
            ] );
            if ( is_wp_error( $response ) ) {
                // A transport failure does not prove that Telegram did not accept the message.
                return self::result( 'unknown', 'transport_error' );
            }
            if ( ! is_array( $response ) ) {
                return self::result( 'unknown', 'malformed_response' );
            }
            return self::classify( $response );
        } catch ( Throwable $error ) {
            // HTTP hooks or the transport itself can throw. Never expose their messages or traces.
            return self::result( 'unknown', 'transport_exception' );
        }
    }

    /**
     * Conservative local preflight, not a second Telegram markup parser.
     * Complex Markdown (links/code/quotes) is left to the authoritative API.
     * Count Unicode code points, not bytes or UTF-16 offsets. Ignore controls
     * that the server may remove, and surrounding whitespace it may trim.
     */
    public static function message_problem( string $text, string $parse_mode ): ?string {
        if ( '' === trim( $text ) || ! in_array( $parse_mode, [ 'HTML', 'MarkdownV2' ], true ) ||
            1 !== preg_match( '//u', $text ) ) { return 'invalid_message'; }
        if ( 'HTML' === $parse_mode ) {
            $plain = html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        } else {
            // Escaped ASCII is literal. Unescaped structural tokens require
            // the Telegram parser; do not over-count hidden URL/language text.
            $complex = false;
            $plain = preg_replace_callback( '~\\\\[\x01-\x7e]|[\x60\[\]()>#]|[*_\~|]~', static function( $m ) use ( &$complex ) {
                if ( '\\' === $m[0][0] ) { return substr( $m[0], 1 ); }
                if ( in_array( $m[0], [ '*', '_', '~', '|' ], true ) ) { return ''; }
                $complex = true;
                return '';
            }, $text );
            if ( $complex || null === $plain ) { return null; }
        }
        // Empty markup/whitespace can be rejected locally. For unusual control
        // characters leave ambiguous emptiness to Telegram.
        if ( '' === trim( $plain ) ) { return 'invalid_message'; }
        // Keep ordinary LF, but disregard control/format characters that
        // Telegram may remove; this is deliberately a conservative bound.
        $plain = preg_replace( '/(?!\n)[\p{Cc}\p{Cf}]/u', '', $plain );
        $plain = preg_replace( '/^\s+|\s+$/u', '', $plain );
        if ( null === $plain ) { return 'invalid_message'; }
        if ( '' === $plain ) { return null; }
        $length = preg_match_all( '/./us', $plain );
        return $length > self::MAX_MESSAGE_CHARACTERS ? 'message_too_long' : null;
    }

    private static function classify( array $response ): array {
        $now = time();
        $http = self::status_code( wp_remote_retrieve_response_code( $response ) );
        $body = wp_remote_retrieve_body( $response );
        $decoded = null;
        if ( is_string( $body ) && strlen( $body ) <= self::MAX_RESPONSE_BYTES ) {
            try {
                $decoded = json_decode( $body, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING );
            } catch ( JsonException $error ) {
                // The HTTP status can still be useful when the body is malformed.
            }
        }
        $ok = is_array( $decoded ) ? ( $decoded['ok'] ?? null ) : null;
        $api = false === $ok ? self::status_code( $decoded['error_code'] ?? null ) : null;

        // A non-200 HTTP response must never be treated as delivered.
        // On HTTP 200, only a well-formed explicit API error can supply an error code.
        $code = 200 === $http ? $api : $http;
        if ( 200 === $http && true === $ok ) {
            $message = $decoded['result'] ?? null;
            // Telegram can return message_id=0 for a scheduled message. This means API
            // acceptance, not proof that the recipient has already seen the message.
            if ( is_array( $message ) && is_int( $message['message_id'] ?? null ) && $message['message_id'] >= 0 ) {
                return self::result( 'delivered', 'accepted', $http, null, null, $now );
            }
            return self::result( 'unknown', 'malformed_response', $http, null, null, $now );
        }

        if ( null === $code ) {
            return self::result( 'unknown', 'malformed_response', $http, $api, null, $now );
        }

        // Honor an explicit 429 from either error channel, even if a proxy rewrote the status.
        if ( 429 === $http || 429 === $api ) {
            $parameters = is_array( $decoded['parameters'] ?? null ) ? $decoded['parameters'] : [];
            $delay = self::seconds( $parameters['retry_after'] ?? null );
            $header = self::header_delay( wp_remote_retrieve_header( $response, 'retry-after' ), $now );
            return self::result( 'retryable', 'rate_limited', $http, $api, self::maximum( $delay, $header ), $now );
        }
        if ( $code >= 500 ) {
            return self::result( 'retryable', 'server_error', $http, $api,
                self::header_delay( wp_remote_retrieve_header( $response, 'retry-after' ), $now ), $now );
        }
        if ( 408 === $code ) {
            return self::result( 'unknown', 'request_timeout', $http, $api, null, $now );
        }
        if ( $code >= 400 ) {
            // Compare only known fixed API descriptions; never persist external error text.
            if ( 400 === $code && 400 === $api && is_string( $decoded['description'] ?? null ) &&
                in_array( strtolower( $decoded['description'] ), [ 'bad request: message is too long', 'bad request: text is too long', 'message is too long', 'text is too long' ], true ) ) {
                return self::result( 'permanent', 'message_too_long', $http, $api, null, $now );
            }
            $reasons = [ 400 => 'bad_request', 401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found' ];
            return self::result( 'permanent', $reasons[$code] ?? 'client_error', $http, $api, null, $now );
        }
        return self::result( 'unknown', 'unexpected_response', $http, $api, null, $now );
    }

    private static function status_code( $value ): ?int {
        if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^[1-5]\d{2}$/D', $value ) ) ) {
            $code = (int) $value;
            return $code >= 100 && $code <= 599 ? $code : null;
        }
        return null;
    }

    private static function seconds( $value ): ?int {
        if ( is_int( $value ) ) {
            return $value >= 0 ? min( $value, self::MAX_RETRY_AFTER ) : null;
        }
        if ( ! is_string( $value ) || ! preg_match( '/^\d+$/D', $value ) ) {
            return null;
        }
        $digits = ltrim( $value, '0' );
        $max = (string) self::MAX_RETRY_AFTER;
        if ( strlen( $digits ) > strlen( $max ) || ( strlen( $digits ) === strlen( $max ) && strcmp( $digits, $max ) > 0 ) ) {
            return self::MAX_RETRY_AFTER;
        }
        return (int) $digits;
    }

    private static function header_delay( $value, int $now ): ?int {
        $delay = null;
        foreach ( is_array( $value ) ? $value : [ $value ] as $part ) {
            if ( ! is_string( $part ) && ! is_int( $part ) ) {
                continue;
            }
            $part = trim( (string) $part );
            $seconds = self::seconds( $part );
            if ( null === $seconds && preg_match( '/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $part ) ) {
                $format = 'D, d M Y H:i:s \G\M\T';
                $date = DateTimeImmutable::createFromFormat( '!' . $format, $part, new DateTimeZone( 'UTC' ) );
                if ( $date && $date->format( $format ) === $part ) {
                    $seconds = (int) min( self::MAX_RETRY_AFTER, max( 0, $date->getTimestamp() - $now ) );
                }
            }
            $delay = self::maximum( $delay, $seconds );
        }
        return $delay;
    }

    private static function maximum( ?int $a, ?int $b ): ?int {
        return null === $a ? $b : ( null === $b ? $a : max( $a, $b ) );
    }

    private static function result( string $outcome, string $reason, ?int $http = null, ?int $api = null,
        ?int $retry_after = null, ?int $now = null ): array {
        return [
            'outcome' => $outcome,
            'reason' => $reason,
            'http_status' => $http,
            'api_code' => $api,
            'retry_after' => $retry_after,
            'timestamp' => $now ?? time(),
        ];
    }
}
