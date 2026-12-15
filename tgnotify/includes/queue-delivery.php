<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Bounded delivery using durable recipient checkpoints. */
final class C0DX_TGNotify_Queue_Delivery {
    public const MAX_ATTEMPTS = 3;
    private const MAX_REQUESTS = 5;
    private const MAX_JOBS = 20;
    private const START_BUDGET = 20;
    private const TERMINAL = [ 'delivered', 'permanent_failed', 'unknown', 'expired', 'unsent', 'cancelled' ];

    private $on_order_success;

    public function __construct( private C0DX_TGNotify_Queue_Store $store, ?callable $on_order_success = null ) {
        $this->on_order_success = $on_order_success;
    }

    /** Caller passes the newly accepted sync event id, never a duplicate admission. */
    public function run_sync( string $id ) {
        $start = hrtime( true );
        $row = $this->store->claim( $id, 'sync' );
        if ( ! is_array( $row ) ) {
            return is_wp_error( $row ) ? $row : self::error( 'unavailable' );
        }
        $requests = 0;
        return $this->process( $row, null, $start, $requests );
    }

    /** One bounded background tick; avoid leases and maintenance writes when idle. */
    public function run_async() {
        $start = hrtime( true );
        $needed = $this->store->needs_worker();
        if ( is_wp_error( $needed ) ) { return $needed; }
        if ( ! $needed ) { return [ 'requests' => 0, 'jobs' => 0, 'busy' => false ]; }
        $worker = $this->store->acquire_worker();
        if ( ! is_string( $worker ) ) {
            return is_wp_error( $worker ) ? $worker : [ 'requests' => 0, 'jobs' => 0, 'busy' => true ];
        }
        $requests = 0;
        $jobs = 0;
        try {
            $swept = $this->sweep_cancelled();
            if ( is_wp_error( $swept ) ) { return $swept; }
            $pruned = $this->store->prune();
            if ( is_wp_error( $pruned ) ) { return $pruned; }
            $recovered = $this->store->recover_abandoned( $worker );
            if ( is_wp_error( $recovered ) ) { return $recovered; }
            $expired = $this->store->expired_pending( $worker );
            if ( is_wp_error( $expired ) ) { return $expired; }
            foreach ( $expired as $row ) {
                $payload = self::decode( $row['payload'] );
                if ( null === $payload ) {
                    $summary = self::invalid_summary();
                } else {
                    self::stop_remaining( $payload, 'expired' );
                    $summary = self::summary( $payload );
                }
                $saved = $this->store->finish_expired( $row, self::encode( $summary ), $worker );
                if ( is_wp_error( $saved ) ) { return $saved; }
            }
            $current = C0DX_TGNotify_Recipient_Routing::snapshot( 'test' );
            if ( is_wp_error( $current ) ) { return $current; }
            $selected = $this->store->select_cooldown( $worker, $current['fingerprint'] );
            if ( true !== $selected ) { return is_wp_error( $selected ) ? $selected : self::error( 'ownership' ); }
            while ( $jobs < self::MAX_JOBS && $requests < self::MAX_REQUESTS && self::has_time( $start ) ) {
                if ( true !== $this->store->renew_worker( $worker ) ) { return self::error( 'ownership' ); }
                $row = $this->store->claim_next( $worker );
                if ( is_wp_error( $row ) ) { return $row; }
                if ( null === $row ) { break; }
                ++$jobs;
                $result = $this->process( $row, $worker, $start, $requests );
                if ( is_wp_error( $result ) ) { return $result; }
                if ( ! empty( $result['rate_limited'] ) ) { break; }
            }
            return [ 'requests' => $requests, 'jobs' => $jobs, 'busy' => false ];
        } finally {
            $this->store->release_worker( $worker );
        }
    }

    private function process( array $row, ?string $worker, $start, int &$requests ) {
        $payload = self::decode( $row['payload'] );
        if ( null === $payload ) {
            return $this->complete( $row, self::invalid_summary() );
        }
        $sync = 'sync' === $row['mode'];
        $rate_limited = false;
        $blocked_until = null;
        $now = $this->store->now();
        if ( is_wp_error( $now ) ) { return $now; }

        // A crash after the pre-HTTP checkpoint consumes an attempt. Never reset it.
        foreach ( $payload['recipients'] as &$recipient ) {
            if ( 'in_flight' === $recipient['state'] ) {
                $recipient['ambiguous'] = true;
                $recipient['reason'] = 'interrupted';
                $recipient['state'] = ! $sync && $recipient['attempts'] < self::MAX_ATTEMPTS ? 'retry' : 'unknown';
                $recipient['next_attempt_at'] = 'retry' === $recipient['state'] ? $now : null;
            }
        }
        unset( $recipient );

        foreach ( array_keys( $payload['recipients'] ) as $index ) {
            $cancel = $this->store->cancellation( $row );
            if ( is_wp_error( $cancel ) ) { return $cancel; }
            if ( $cancel ) { self::stop_remaining( $payload, 'cancelled', 'cleared' ); break; }
            $recipient = &$payload['recipients'][$index];
            if ( in_array( $recipient['state'], self::TERMINAL, true ) ) { unset( $recipient ); continue; }
            $now = $this->store->now();
            if ( is_wp_error( $now ) ) { return $now; }
            if ( $now >= (int) $row['expires_at'] ) { unset( $recipient ); self::stop_remaining( $payload, 'expired' ); break; }
            if ( ! self::has_time( $start ) || ( ! $sync && $requests >= self::MAX_REQUESTS ) ) {
                unset( $recipient );
                if ( $sync ) { self::stop_remaining( $payload, 'unsent' ); }
                break;
            }
            if ( null !== $recipient['next_attempt_at'] && $recipient['next_attempt_at'] > $now ) {
                unset( $recipient ); continue;
            }
            if ( $recipient['attempts'] >= ( $sync ? 1 : self::MAX_ATTEMPTS ) ) {
                $recipient['state'] = ! empty( $recipient['ambiguous'] ) ? 'unknown' : 'permanent_failed';
                $recipient['reason'] = 'attempts_exhausted';
                $recipient['next_attempt_at'] = null;
                unset( $recipient ); continue;
            }

            // Read fresh persisted options before each request, not the tick's initial token.
            $config = C0DX_TGNotify_Recipient_Routing::snapshot( $row['source'] );
            if ( is_wp_error( $config ) ) { return $config; }
            if ( ! in_array( $recipient['chat_id'], $config['chats'], true ) ) {
                $recipient['state'] = ! empty( $recipient['ambiguous'] ) ? 'unknown' : 'cancelled';
                $recipient['reason'] = 'recipient_removed';
                $recipient['next_attempt_at'] = null;
                unset( $recipient );
                continue;
            }
            if ( null === $config['fingerprint'] || ! hash_equals( $payload['fingerprint'], $config['fingerprint'] ) ) {
                unset( $recipient );
                $payload['blocked'] = 'token_changed';
                $row['safe_result'] = 'token_changed';
                if ( $sync ) {
                    self::stop_remaining( $payload, 'cancelled', 'token_changed' );
                } else {
                    $blocked_until = min( (int) $row['expires_at'], $now + 60 );
                }
                break;
            }
            unset( $payload['blocked'] );
            if ( 'token_changed' === $row['safe_result'] ) { $row['safe_result'] = null; }
            $token = $config['token'];

            // Persist in-flight before calling Telegram. No HTTP if the CAS fails.
            $recipient['state'] = 'in_flight';
            ++$recipient['attempts'];
            $recipient['next_attempt_at'] = null;
            if ( ! $sync && true !== $this->store->renew_worker( $worker ) ) { return self::error( 'ownership' ); }
            $saved = $this->save( $row, $payload, $worker, true );
            if ( true !== $saved ) { return is_wp_error( $saved ) ? $saved : self::error( 'ownership' ); }

            ++$requests;
            $result = C0DX_TGNotify_Telegram_Transport::send( $token, $recipient['chat_id'], $payload['text'], $payload['parse_mode'] );
            $now = $this->store->now();
            if ( is_wp_error( $now ) ) { return $now; }
            $recipient['reason'] = $result['reason'];
            $recipient['http_status'] = $result['http_status'];
            $recipient['api_code'] = $result['api_code'];
            $recipient['ambiguous'] = ! empty( $recipient['ambiguous'] ) || 'unknown' === $result['outcome'] ||
                'server_error' === $result['reason'];
            $delay = max( $recipient['attempts'] > 1 ? 60 : 30, $result['retry_after'] ?? 0 );
            if ( 'delivered' === $result['outcome'] ) {
                $recipient['state'] = 'delivered';
            } elseif ( 'permanent' === $result['outcome'] || $sync || $recipient['attempts'] >= self::MAX_ATTEMPTS ) {
                $recipient['state'] = $recipient['ambiguous'] ? 'unknown' : 'permanent_failed';
            } elseif ( $delay >= (int) $row['expires_at'] - $now ) {
                $recipient['state'] = $recipient['ambiguous'] ? 'unknown' : 'expired';
            } else {
                $recipient['state'] = 'retry';
                $recipient['next_attempt_at'] = $now + $delay;
            }
            // Only observed HTTP failures count; elapsed queue age alone is not evidence.
            if ( 'delivered' === $recipient['state'] ) {
                $row['safe_result'] = null;
            } elseif ( 'retry' === $recipient['state'] ) {
                $first = $now;
                $failures = 1;
                if ( is_string( $row['safe_result'] ) && preg_match( '/^retry:([0-9]+):[0-9]+:([0-9]+)$/D', $row['safe_result'], $m ) ) {
                    $first = (int) $m[1];
                    $failures = min( 9999, (int) $m[2] + 1 );
                }
                $row['safe_result'] = "retry:$first:$now:$failures";
            }
            if ( 'rate_limited' === $result['reason'] ) {
                $rate_limited = true;
                if ( ! $sync ) {
                    // Individual retries respect the full delay; site-wide cooldown is bounded by the job lifetime.
                    $cooled = $this->store->cooldown( $worker, min( $delay, C0DX_TGNotify_Queue_Store::TTL ), $config['fingerprint'] );
                    if ( true !== $cooled ) { return is_wp_error( $cooled ) ? $cooled : self::error( 'ownership' ); }
                }
            }
            unset( $recipient );
            $saved = $this->save( $row, $payload, $worker, false );
            if ( true !== $saved ) { return is_wp_error( $saved ) ? $saved : self::error( 'ownership' ); }
            if ( $rate_limited ) {
                if ( $sync ) { self::stop_remaining( $payload, 'unsent' ); }
                break;
            }
        }

        $now = $this->store->now();
        if ( is_wp_error( $now ) ) { return $now; }
        if ( $now >= (int) $row['expires_at'] ) { self::stop_remaining( $payload, 'expired' ); }
        $cancel = $this->store->cancellation( $row );
        if ( is_wp_error( $cancel ) ) { return $cancel; }
        if ( $cancel ) { self::stop_remaining( $payload, 'cancelled', 'cleared' ); }
        $due = [];
        foreach ( $payload['recipients'] as $recipient ) {
            if ( ! in_array( $recipient['state'], self::TERMINAL, true ) ) {
                $due[] = $recipient['next_attempt_at'] ?? $now;
            }
        }
        if ( ! $due || $sync ) {
            $summary = self::summary( $payload );
            $done = $this->complete( $row, $summary );
            return is_wp_error( $done ) ? $done : $done + [ 'rate_limited' => $rate_limited ];
        }
        $encoded = self::encode( $payload );
        if ( $encoded !== $row['payload'] ) {
            $saved = $this->save( $row, $payload, $worker, false );
            if ( true !== $saved ) { return is_wp_error( $saved ) ? $saved : self::error( 'ownership' ); }
        }
        $yielded = $this->store->yield_job( (string) $row['id'], $row['lease_owner'], max( min( $due ), $blocked_until ?? 0 ) );
        if ( true !== $yielded ) { return is_wp_error( $yielded ) ? $yielded : self::error( 'ownership' ); }
        return [ 'outcome' => 'pending', 'rate_limited' => $rate_limited ];
    }

    /** Mark existing jobs, then scrub a bounded batch of cancelled pending jobs. */
    public function clear() {
        $marked = $this->store->request_clear();
        if ( is_wp_error( $marked ) ) { return $marked; }
        $swept = $this->sweep_cancelled();
        if ( is_wp_error( $swept ) ) { return $swept; }
        return [ 'marked' => $marked, 'finished' => $swept ];
    }

    private function sweep_cancelled() {
        $rows = $this->store->cancelled_pending();
        if ( is_wp_error( $rows ) ) { return $rows; }
        $count = 0;
        foreach ( $rows as $row ) {
            $payload = self::decode( $row['payload'] );
            if ( null === $payload ) {
                $summary = self::invalid_summary();
            } else {
                self::stop_remaining( $payload, 'cancelled', 'cleared' );
                $summary = self::summary( $payload );
            }
            $saved = $this->store->finish_cancelled( $row, self::encode( $summary ) );
            if ( is_wp_error( $saved ) ) { return $saved; }
            if ( $saved ) { ++$count; }
        }
        return $count;
    }

    private function save( array &$row, array $payload, ?string $worker, bool $begin ) {
        $encoded = self::encode( $payload );
        $result = $this->store->checkpoint( $row, $encoded, $worker, $begin, $row['safe_result'] ?? null );
        if ( true === $result ) { $row['payload'] = $encoded; }
        return $result;
    }

    private function complete( array $row, array $summary ) {
        $saved = $this->store->finish( $row, self::encode( $summary ) );
        if ( true !== $saved ) { return is_wp_error( $saved ) ? $saved : self::error( 'ownership' ); }
        // Preserve the provisional legacy WooCommerce metadata behavior only after confirmed delivery.
        // The row is already terminal and scrubbed; stage 5 defines durable occurrence metadata.
        if ( $this->on_order_success && 'success' === $summary['outcome'] &&
            'async' === $row['mode'] && 'wc' === $row['source'] && 'test' !== $row['kind'] ) {
            $payload = self::decode( $row['payload'] );
            if ( null !== $payload ) { ( $this->on_order_success )( $payload['context'], $row['kind'] ); }
        }
        return $summary;
    }

    private static function has_time( $start ): bool {
        return ( hrtime( true ) - $start ) / 1000000000 < self::START_BUDGET;
    }

    private static function stop_remaining( array &$payload, string $state, ?string $reason = null ): void {
        foreach ( $payload['recipients'] as &$r ) {
            if ( ! in_array( $r['state'], self::TERMINAL, true ) ) {
                $r['state'] = 'in_flight' === $r['state'] || ! empty( $r['ambiguous'] ) ? 'unknown' : $state;
                $r['next_attempt_at'] = null;
                if ( null !== $reason ) { $r['reason'] = $reason; }
            }
        }
        unset( $r );
    }

    private static function invalid_summary(): array {
        return [ 'outcome' => 'failed', 'reason' => 'invalid_payload' ];
    }

    private static function summary( array $payload ): array {
        $counts = array_fill_keys( self::TERMINAL, 0 );
        $reasons = [];
        foreach ( $payload['recipients'] as $r ) {
            ++$counts[$r['state']];
            if ( isset( $r['reason'] ) && 'accepted' !== $r['reason'] ) { $reasons[$r['reason']] = true; }
        }
        $total = count( $payload['recipients'] );
        if ( isset( $payload['blocked'] ) ) { $reasons['token_changed'] = true; }
        return [
            'outcome' => $counts['delivered'] === $total ? 'success' : ( $counts['delivered'] > 0 ? 'partial' :
                ( $counts['unknown'] > 0 ? 'unknown' : ( $counts['expired'] === $total ? 'expired' : ( $counts['cancelled'] === $total ? 'cancelled' : 'failed' ) ) ) ),
            'counts' => $counts,
            'reasons' => array_keys( $reasons ),
        ];
    }

    private static function encode( array $value ): string {
        return json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
    }

    private static function decode( $raw ): ?array {
        if ( ! is_string( $raw ) || strlen( $raw ) > C0DX_TGNotify_Queue_Store::MAX_PAYLOAD_BYTES ) { return null; }
        try { $p = json_decode( $raw, true, 32, JSON_THROW_ON_ERROR ); }
        catch ( JsonException $e ) { return null; }
        if ( ! is_array( $p ) || 1 !== ( $p['version'] ?? null ) || ! is_string( $p['fingerprint'] ?? null ) ||
            ! preg_match( '/^[a-f0-9]{64}$/D', $p['fingerprint'] ) ||
            ( isset( $p['blocked'] ) && 'token_changed' !== $p['blocked'] ) || ! is_string( $p['text'] ?? null ) ||
            '' === trim( $p['text'] ) || ! in_array( $p['parse_mode'] ?? null, [ 'HTML', 'MarkdownV2' ], true ) ||
            ! is_array( $p['recipients'] ?? null ) || ! $p['recipients'] || ! is_array( $p['context'] ?? null ) ) { return null; }
        $seen = [];
        $reasons = [ 'accepted', 'invalid_token', 'invalid_recipient', 'invalid_message', 'transport_error', 'transport_exception',
            'malformed_response', 'rate_limited', 'server_error', 'request_timeout', 'bad_request', 'unauthorized', 'forbidden',
            'not_found', 'client_error', 'unexpected_response', 'interrupted', 'attempts_exhausted', 'recipient_removed', 'token_changed', 'cleared' ];
        foreach ( $p['recipients'] as $r ) {
            if ( ! is_array( $r ) || ! is_string( $r['chat_id'] ?? null ) ||
                ! preg_match( '/^(?:-?\d+|@[A-Za-z0-9_]{5,})$/D', $r['chat_id'] ) || isset( $seen[$r['chat_id']] ) ||
                ! in_array( $r['state'] ?? null, array_merge( self::TERMINAL, [ 'pending', 'in_flight', 'retry' ] ), true ) ||
                ! is_int( $r['attempts'] ?? null ) || $r['attempts'] < 0 || $r['attempts'] > self::MAX_ATTEMPTS ||
                ! array_key_exists( 'next_attempt_at', $r ) || ( null !== $r['next_attempt_at'] && ( ! is_int( $r['next_attempt_at'] ) || $r['next_attempt_at'] < 0 ) ) ||
                ( isset( $r['reason'] ) && ! in_array( $r['reason'], $reasons, true ) ) ) { return null; }
            $seen[$r['chat_id']] = true;
        }
        return $p;
    }

    private static function error( string $reason ): WP_Error {
        return new WP_Error( 'tgnotify_delivery_' . $reason, __( 'TGNotify could not complete the delivery operation.', 'tgnotify' ) );
    }
}
