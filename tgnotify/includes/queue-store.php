<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Durable delivery records. Open only at a controlled schema lifecycle boundary. */
final class C0DX_TGNotify_Queue_Store {
    public const CAPACITY = 200;
    public const MAX_PAYLOAD_BYTES = 65536;
    public const TTL = 21600;
    // Reserve room for per-recipient result fields and a later configuration fingerprint.
    public const RECIPIENT_RESERVE = 128;
    public const SNAPSHOT_RESERVE = 128;
    public const LEASE_SECONDS = 120;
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
        string $text, string $parse_mode, array $chats, string $fingerprint, array $context = [] ) {
        global $wpdb;
        if ( $this->db !== $wpdb || $this->table !== C0DX_TGNotify_Queue_Schema::table_name() ) {
            return self::error( 'site_changed' );
        }
        $kinds = [ 'wc' => [ 'new', 'status', 'test' ], 'cf7' => [ 'submission', 'test' ], 'test' => [ 'test' ] ];
        if ( self::worker_key() === $event_key || ! preg_match( '/^[a-f0-9]{64}$/D', $event_key ) ||
            ! isset( $kinds[$source] ) || ! in_array( $kind, $kinds[$source], true ) ||
            ! in_array( $mode, [ 'sync', 'async' ], true ) ) {
            return self::error( 'invalid_event' );
        }
        if ( ! self::valid_owner( $fingerprint ) ) { return self::error( 'invalid_fingerprint' ); }
        if ( ! C0DX_TGNotify_Queue_Schema::transaction_boundary() ) { return self::error( 'transaction' ); }
        $payload = self::encode_payload( $source, $kind, $text, $parse_mode, $chats, $context, $fingerprint );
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



    /** Admit from the same effective configuration used for delivery. */
    public function admit_configured( string $event_key, string $source, string $kind, string $mode,
        string $text, string $parse_mode, array $context = [] ) {
        $config = C0DX_TGNotify_Recipient_Routing::snapshot( $source );
        if ( is_wp_error( $config ) ) { return $config; }
        if ( null === $config['fingerprint'] ) { return self::error( 'invalid_fingerprint' ); }
        return $this->admit( $event_key, $source, $kind, $mode, $text, $parse_mode, $config['chats'],
            $config['fingerprint'], $context );
    }

    /** Acquire the single background-worker lease. Null means another worker owns it. */
    public function acquire_worker() {
        return $this->with_connection( function () {
            $key = self::worker_key();
            $condition = $this->worker_condition();
            $row = $this->db->get_row( $this->db->prepare(
                "SELECT state, source, kind, mode, active_slot FROM $this->table WHERE event_key=%s", $key
            ), ARRAY_A );
            if ( '' !== $this->db->last_error ) {
                return self::error( 'database' );
            }
            if ( null === $row ) {
                $this->db->query( $this->db->prepare(
                    "INSERT INTO $this->table (event_key,source,kind,mode,state,created_at)
                    VALUES (%s,'system','worker','async','control',UNIX_TIMESTAMP())", $key
                ) );
                // Concurrent creation and an ambiguous insert are resolved by inspecting the row.
                $row = $this->db->get_row( $this->db->prepare(
                    "SELECT state, source, kind, mode, active_slot FROM $this->table WHERE event_key=%s", $key
                ), ARRAY_A );
                if ( '' !== $this->db->last_error || null === $row ) {
                    return self::error( 'database' );
                }
            }
            if ( 'control' !== $row['state'] || 'system' !== $row['source'] ||
                'worker' !== $row['kind'] || 'async' !== $row['mode'] || null !== $row['active_slot'] ) {
                return self::error( 'worker_conflict' );
            }
            $owner = bin2hex( random_bytes( 32 ) );
            $changed = $this->db->query( $this->db->prepare(
                "UPDATE $this->table SET lease_owner=%s, lease_until=UNIX_TIMESTAMP()+%d
                WHERE $condition AND (lease_until IS NULL OR lease_until<=UNIX_TIMESTAMP())",
                $owner, self::LEASE_SECONDS, $key
            ) );
            return false === $changed ? self::error( 'database' ) : ( 1 === $changed ? $owner : null );
        } );
    }

    public function renew_worker( string $owner ) {
        return $this->worker_change( $owner, false );
    }

    public function release_worker( string $owner ) {
        return $this->worker_change( $owner, true );
    }

    private function worker_change( string $owner, bool $release ) {
        if ( ! self::valid_owner( $owner ) ) {
            return self::error( 'invalid_lease' );
        }
        return $this->with_connection( function () use ( $owner, $release ) {
            $set = $release ? 'lease_owner=NULL, lease_until=NULL' : 'lease_until=UNIX_TIMESTAMP()+' . self::LEASE_SECONDS;
            $where = $this->worker_condition() . ' AND lease_owner=%s AND lease_until>UNIX_TIMESTAMP()';
            $args = [ self::worker_key(), $owner ];
            return $this->change_owned( $set, $where, $args, ! $release );
        } );
    }

    /**
     * Claim a particular due job. Sync callers must supply the id of their newly admitted event.
     * Async claims additionally require the current background-worker token.
     * Returns the owned row, null when unavailable, or WP_Error.
     */
    public function claim( string $id, string $mode, ?string $worker = null ) {
        if ( ! self::valid_id( $id ) || ! in_array( $mode, [ 'sync', 'async' ], true ) ||
            ( 'async' === $mode && ! self::valid_owner( $worker ) ) ||
            ( 'sync' === $mode && null !== $worker ) ) {
            return self::error( 'invalid_lease' );
        }
        return $this->with_connection( function () use ( $id, $mode, $worker ) {
            return $this->claim_row( $id, $mode, $worker );
        } );
    }

    /** Oldest due asynchronous event, bounded re-selection on a lost race. */
    public function claim_next( string $worker ) {
        if ( ! self::valid_owner( $worker ) ) {
            return self::error( 'invalid_lease' );
        }
        return $this->with_connection( function () use ( $worker ) {
            for ( $attempt = 0; $attempt < self::SLOT_ATTEMPTS; ++$attempt ) {
                $id = $this->db->get_var(
                    "SELECT id FROM $this->table WHERE state='pending' AND mode='async'
                    AND active_slot IS NOT NULL AND cancel_requested=0
                    AND next_attempt_at<=UNIX_TIMESTAMP() AND expires_at>UNIX_TIMESTAMP()
                    ORDER BY next_attempt_at,id LIMIT 1"
                );
                if ( '' !== $this->db->last_error ) {
                    return self::error( 'database' );
                }
                if ( null === $id ) {
                    return null;
                }
                $row = $this->claim_row( (string) $id, 'async', $worker );
                if ( null !== $row ) {
                    return $row;
                }
                // Do not keep scanning with a stale worker token.
                $current = $this->worker_is_current( $worker );
                if ( true !== $current ) {
                    return is_wp_error( $current ) ? $current : null;
                }
            }
            return null;
        } );
    }

    private function claim_row( string $id, string $mode, ?string $worker ) {
        $owner = bin2hex( random_bytes( 32 ) );
        $join = '';
        $args = [];
        if ( 'async' === $mode ) {
            // The worker lease is checked in the same statement as the job claim.
            $join = $this->active_worker_join( true );
            $args = [ self::worker_key(), $worker ];
        }
        $args = array_merge( $args, [ $owner, self::LEASE_SECONDS, $id, $mode ] );
        $changed = $this->db->query( $this->db->prepare(
            "UPDATE $this->table j$join SET j.state='processing',j.lease_owner=%s,
            j.lease_until=UNIX_TIMESTAMP()+%d WHERE j.id=CAST(%s AS UNSIGNED) AND j.mode=%s AND j.state='pending'
            AND j.active_slot IS NOT NULL AND j.cancel_requested=0
            AND j.next_attempt_at<=UNIX_TIMESTAMP() AND j.expires_at>UNIX_TIMESTAMP()
            AND j.lease_owner IS NULL AND j.lease_until IS NULL", $args
        ) );
        if ( false === $changed ) {
            return self::error( 'database' );
        }
        if ( 1 !== $changed ) {
            return null;
        }
        $row = $this->db->get_row( $this->db->prepare(
            "SELECT * FROM $this->table WHERE " . $this->job_condition() .
            ' AND cancel_requested=0 AND expires_at>UNIX_TIMESTAMP()', $id, $owner
        ), ARRAY_A );
        return '' !== $this->db->last_error ? self::error( 'database' ) : $row;
    }

    /** Renew before starting another operation; async also requires the live worker lease. */
    public function renew_job( string $id, string $owner, ?string $worker = null ) {
        if ( ! self::valid_id( $id ) || ! self::valid_owner( $owner ) ||
            ( null !== $worker && ! self::valid_owner( $worker ) ) ) {
            return self::error( 'invalid_lease' );
        }
        return $this->with_connection( function () use ( $id, $owner, $worker ) {
            if ( null === $worker ) {
                return $this->change_owned( 'lease_until=UNIX_TIMESTAMP()+' . self::LEASE_SECONDS,
                    $this->job_condition() . " AND mode='sync' AND cancel_requested=0 AND expires_at>UNIX_TIMESTAMP()",
                    [ $id, $owner ], true );
            }
            $join = " JOIN $this->table w ON w.event_key=%s AND w.source='system'
                AND w.kind='worker' AND w.state='control' AND w.mode='async'
                AND w.active_slot IS NULL AND w.lease_owner=%s AND w.lease_until>UNIX_TIMESTAMP()";
            $where = "j.id=CAST(%s AS UNSIGNED) AND j.mode='async' AND j.state='processing'
                AND j.active_slot IS NOT NULL AND j.lease_owner=%s AND j.lease_until>UNIX_TIMESTAMP()
                AND j.cancel_requested=0 AND j.expires_at>UNIX_TIMESTAMP()";
            $args = [ self::worker_key(), $worker, $id, $owner ];
            $changed = $this->db->query( $this->db->prepare(
                "UPDATE $this->table j$join SET j.lease_until=UNIX_TIMESTAMP()+" . self::LEASE_SECONDS .
                " WHERE $where", $args
            ) );
            if ( false === $changed ) {
                return self::error( 'database' );
            }
            if ( 1 === $changed ) {
                return true;
            }
            $found = $this->db->get_var( $this->db->prepare(
                "SELECT j.id FROM $this->table j$join WHERE $where", $args
            ) );
            return '' !== $this->db->last_error ? self::error( 'database' ) : null !== $found;
        } );
    }

    /** Yield an async job, preserving its payload. The caller must checkpoint delivery state first. */
    public function yield_job( string $id, string $owner, int $next_attempt_at ) {
        if ( ! self::valid_id( $id ) || ! self::valid_owner( $owner ) || $next_attempt_at < 0 ) {
            return self::error( 'invalid_lease' );
        }
        return $this->with_connection( function () use ( $id, $owner, $next_attempt_at ) {
            $changed = $this->db->query( $this->db->prepare(
                "UPDATE $this->table SET state='pending',lease_owner=NULL,lease_until=NULL,
                next_attempt_at=GREATEST(UNIX_TIMESTAMP(),%d) WHERE " . $this->job_condition() .
                " AND mode='async' AND cancel_requested=0 AND expires_at>UNIX_TIMESTAMP()",
                $next_attempt_at, $id, $owner
            ) );
            return false === $changed ? self::error( 'database' ) : 1 === $changed;
        } );
    }

    /**
     * Recover a bounded batch of abandoned claims. The async payload is retained unchanged:
     * the later delivery state machine MUST reconcile in-flight recipients before another send.
     * Sync jobs are never converted to async; abandoned sync/expired/cancelled jobs are unknown.
     */
    public function recover_abandoned( string $worker ) {
        if ( ! self::valid_owner( $worker ) ) {
            return self::error( 'invalid_lease' );
        }
        return $this->with_connection( function () use ( $worker ) {
            $current = $this->worker_is_current( $worker );
            if ( true !== $current ) {
                return is_wp_error( $current ) ? $current : self::error( 'invalid_lease' );
            }
            $rows = $this->db->get_col(
                "SELECT id FROM $this->table WHERE state='processing' AND active_slot IS NOT NULL
                AND lease_until<=UNIX_TIMESTAMP() ORDER BY lease_until,id LIMIT 20"
            );
            if ( '' !== $this->db->last_error ) {
                return self::error( 'database' );
            }
            $recovered = 0;
            foreach ( $rows as $id ) {
                // Both the worker ownership and the expired row are checked atomically.
                $changed = $this->db->query( $this->db->prepare(
                    "UPDATE $this->table j JOIN $this->table w ON w.event_key=%s
                    AND w.state='control' AND w.source='system' AND w.kind='worker' AND w.mode='async'
                    AND w.active_slot IS NULL AND w.lease_owner=%s AND w.lease_until>UNIX_TIMESTAMP()
                    SET j.safe_result=CASE WHEN j.cancel_requested=1 THEN 'cancelled_unknown'
                        WHEN j.expires_at<=UNIX_TIMESTAMP() THEN 'expired_unknown'
                        WHEN j.mode='sync' THEN 'abandoned_unknown' ELSE j.safe_result END,
                    j.finished_at=CASE WHEN j.cancel_requested=1 OR j.expires_at<=UNIX_TIMESTAMP() OR j.mode='sync'
                        THEN UNIX_TIMESTAMP() ELSE NULL END,
                    j.payload=CASE WHEN j.cancel_requested=1 OR j.expires_at<=UNIX_TIMESTAMP() OR j.mode='sync'
                        THEN NULL ELSE j.payload END,
                    j.active_slot=CASE WHEN j.cancel_requested=1 OR j.expires_at<=UNIX_TIMESTAMP() OR j.mode='sync'
                        THEN NULL ELSE j.active_slot END,
                    j.next_attempt_at=CASE WHEN j.cancel_requested=1 OR j.expires_at<=UNIX_TIMESTAMP() OR j.mode='sync'
                        THEN NULL ELSE UNIX_TIMESTAMP() END,
                    j.state=CASE WHEN j.cancel_requested=1 OR j.expires_at<=UNIX_TIMESTAMP() OR j.mode='sync'
                        THEN 'terminal' ELSE 'pending' END,
                    j.lease_owner=NULL,j.lease_until=NULL
                    WHERE j.id=CAST(%s AS UNSIGNED) AND j.state='processing' AND j.active_slot IS NOT NULL
                    AND j.lease_until<=UNIX_TIMESTAMP()", self::worker_key(), $worker, (string) $id
                ) );
                if ( false === $changed ) {
                    return self::error( 'database' );
                }
                $recovered += $changed;
            }
            return $recovered;
        } );
    }


    /** DB time is the authority for due dates and expiry. */
    public function now() {
        return $this->with_connection( function () {
            $now = $this->db->get_var( 'SELECT UNIX_TIMESTAMP()' );
            return '' !== $this->db->last_error || null === $now ? self::error( 'database' ) : (int) $now;
        } );
    }

    /**
     * Compare-and-swap a recipient checkpoint. Beginning a request additionally
     * requires a live, non-cancelled job and (for async) the active worker.
     * A result may be saved after expiry/cancellation, but never by a stale owner.
     */
    public function checkpoint( array $row, string $payload, ?string $worker, bool $begin, ?string $diagnostic = null ) {
        $id = (string) $row['id'];
        $owner = $row['lease_owner'];
        if ( ! self::valid_id( $id ) || ! self::valid_owner( $owner ) ||
            strlen( $payload ) > self::MAX_PAYLOAD_BYTES || $payload === $row['payload'] ||
            ( null !== $diagnostic && 'token_changed' !== $diagnostic && ! preg_match( '/^retry:[0-9]{1,12}:[0-9]{1,12}:[0-9]{1,4}$/D', $diagnostic ) ) ||
            ( 'async' === $row['mode'] && ! self::valid_owner( $worker ) ) ||
            ( 'sync' === $row['mode'] && null !== $worker ) ) {
            return self::error( 'invalid_checkpoint' );
        }
        return $this->with_connection( function () use ( $row, $payload, $worker, $begin, $id, $owner, $diagnostic ) {
            $join = '';
            $args = [];
            if ( $begin && 'async' === $row['mode'] ) {
                $join = $this->active_worker_join( true );
                $args = [ self::worker_key(), $worker ];
            }
            $set = 'j.payload=%s,j.safe_result=' . ( null === $diagnostic ? 'NULL' : '%s' ) . ( $begin ? ',j.lease_until=UNIX_TIMESTAMP()+' . self::LEASE_SECONDS : '' );
            $where = "j.id=CAST(%s AS UNSIGNED) AND j.mode=%s AND j.state='processing'
                AND j.active_slot IS NOT NULL AND j.lease_owner=%s AND j.lease_until>UNIX_TIMESTAMP()
                AND BINARY j.payload=BINARY %s";
            if ( $begin ) {
                $where .= ' AND j.cancel_requested=0 AND j.expires_at>UNIX_TIMESTAMP()';
            }
            $args[] = $payload;
            if ( null !== $diagnostic ) { $args[] = $diagnostic; }
            $args = array_merge( $args, [ $id, $row['mode'], $owner, $row['payload'] ] );
            $changed = $this->db->query( $this->db->prepare(
                "UPDATE $this->table j$join SET $set WHERE $where", $args
            ) );
            return false === $changed ? self::error( 'database' ) : 1 === $changed;
        } );
    }

    /** Complete an owned row and erase its sensitive payload in the same statement. */
    public function finish( array $row, string $summary ) {
        return $this->with_connection( function () use ( $row, $summary ) {
            $changed = $this->db->query( $this->db->prepare(
                "UPDATE $this->table SET state='terminal',payload=NULL,active_slot=NULL,
                lease_owner=NULL,lease_until=NULL,next_attempt_at=NULL,finished_at=UNIX_TIMESTAMP(),safe_result=%s
                WHERE " . $this->job_condition() . " AND BINARY payload=BINARY %s",
                $summary, (string) $row['id'], $row['lease_owner'], $row['payload']
            ) );
            return false === $changed ? self::error( 'database' ) : 1 === $changed;
        } );
    }

    /** Pause the background worker after a rate limit; release/recovery do not erase this deadline. */
    public function cooldown( string $worker, int $seconds, string $fingerprint ) {
        if ( ! self::valid_owner( $worker ) || ! self::valid_owner( $fingerprint ) || $seconds < 0 || $seconds > self::TTL ) {
            return self::error( 'invalid_lease' );
        }
        return $this->with_connection( function () use ( $worker, $seconds, $fingerprint ) {
            $changed = $this->db->query( $this->db->prepare(
                "UPDATE $this->table SET next_attempt_at=GREATEST(CASE WHEN safe_result=%s THEN COALESCE(next_attempt_at,0)
                ELSE 0 END,UNIX_TIMESTAMP()+%d),safe_result=%s WHERE " . $this->worker_condition() .
                " AND lease_owner=%s AND lease_until>UNIX_TIMESTAMP()",
                $fingerprint, $seconds, $fingerprint, self::worker_key(), $worker
            ) );
            return false === $changed ? self::error( 'database' ) : ( 1 === $changed ? true : $this->worker_is_current( $worker ) );
        } );
    }

    /** A different current token must not inherit the previous bot's shared cooldown. */
    public function select_cooldown( string $worker, ?string $fingerprint ) {
        if ( ! self::valid_owner( $worker ) || ( null !== $fingerprint && ! self::valid_owner( $fingerprint ) ) ) {
            return self::error( 'invalid_lease' );
        }
        return $this->with_connection( function () use ( $worker, $fingerprint ) {
            if ( null === $fingerprint ) { return $this->worker_is_current( $worker ); }
            $changed = $this->db->query( $this->db->prepare(
                "UPDATE $this->table SET next_attempt_at=NULL,safe_result=NULL WHERE " . $this->worker_condition() .
                " AND lease_owner=%s AND lease_until>UNIX_TIMESTAMP() AND safe_result IS NOT NULL AND safe_result<>%s",
                self::worker_key(), $worker, $fingerprint
            ) );
            return false === $changed ? self::error( 'database' ) : ( 1 === $changed ? true : $this->worker_is_current( $worker ) );
        } );
    }

    private function active_worker_join( bool $respect_cooldown = false ): string {
        return " JOIN $this->table w ON w.event_key=%s AND w.source='system'
            AND w.kind='worker' AND w.state='control' AND w.mode='async'
            AND w.active_slot IS NULL AND w.lease_owner=%s AND w.lease_until>UNIX_TIMESTAMP()" .
            ( $respect_cooldown ? ' AND (w.next_attempt_at IS NULL OR w.next_attempt_at<=UNIX_TIMESTAMP())' : '' );
    }

    /** Expired pending rows, including a sync admission interrupted before its claim. */
    public function expired_pending( string $worker ) {
        return $this->with_connection( function () use ( $worker ) {
            $current = $this->worker_is_current( $worker );
            if ( true !== $current ) {
                return is_wp_error( $current ) ? $current : self::error( 'invalid_lease' );
            }
            $rows = $this->db->get_results(
                "SELECT * FROM $this->table WHERE state='pending' AND active_slot IS NOT NULL
                AND expires_at<=UNIX_TIMESTAMP() ORDER BY expires_at,id LIMIT 20", ARRAY_A
            );
            return '' !== $this->db->last_error ? self::error( 'database' ) : $rows;
        } );
    }

    public function finish_expired( array $row, string $summary, string $worker ) {
        return $this->with_connection( function () use ( $row, $summary, $worker ) {
            $join = $this->active_worker_join();
            $changed = $this->db->query( $this->db->prepare(
                "UPDATE $this->table j$join SET j.state='terminal',j.payload=NULL,j.active_slot=NULL,
                j.lease_owner=NULL,j.lease_until=NULL,j.next_attempt_at=NULL,j.finished_at=UNIX_TIMESTAMP(),j.safe_result=%s
                WHERE j.id=CAST(%s AS UNSIGNED) AND j.state='pending' AND j.active_slot IS NOT NULL
                AND j.expires_at<=UNIX_TIMESTAMP() AND BINARY j.payload=BINARY %s",
                self::worker_key(), $worker, $summary, (string) $row['id'], $row['payload']
            ) );
            return false === $changed ? self::error( 'database' ) : 1 === $changed;
        } );
    }


    /**
     * Mark only already visible active jobs. A processing owner's lease is
     * never deleted by clear; its next request is fenced by cancel_requested.
     */
    public function request_clear() {
        return $this->with_connection( function () {
            $cutoff = $this->db->get_var( "SELECT MAX(id) FROM $this->table WHERE active_slot IS NOT NULL" );
            if ( '' !== $this->db->last_error ) { return self::error( 'database' ); }
            if ( null === $cutoff ) { return 0; }
            $changed = $this->db->query( $this->db->prepare(
                "UPDATE $this->table SET cancel_requested=1 WHERE active_slot IS NOT NULL
                AND state IN ('pending','processing') AND cancel_requested=0 AND id<=CAST(%s AS UNSIGNED)",
                (string) $cutoff
            ) );
            return false === $changed ? self::error( 'database' ) : $changed;
        } );
    }

    /** Cancelled pending jobs cannot be claimed, even if a clear was interrupted. */
    public function cancelled_pending() {
        return $this->with_connection( function () {
            $rows = $this->db->get_results(
                "SELECT * FROM $this->table WHERE state='pending' AND active_slot IS NOT NULL
                AND cancel_requested=1 ORDER BY id LIMIT 20", ARRAY_A
            );
            return '' !== $this->db->last_error ? self::error( 'database' ) : $rows;
        } );
    }

    public function finish_cancelled( array $row, string $summary ) {
        return $this->with_connection( function () use ( $row, $summary ) {
            $changed = $this->db->query( $this->db->prepare(
                "UPDATE $this->table SET state='terminal',payload=NULL,active_slot=NULL,
                lease_owner=NULL,lease_until=NULL,next_attempt_at=NULL,finished_at=UNIX_TIMESTAMP(),safe_result=%s
                WHERE id=CAST(%s AS UNSIGNED) AND state='pending' AND active_slot IS NOT NULL
                AND cancel_requested=1 AND BINARY payload=BINARY %s",
                $summary, (string) $row['id'], $row['payload']
            ) );
            return false === $changed ? self::error( 'database' ) : 1 === $changed;
        } );
    }

    /** Read cancellation only while this exact job lease is still valid. */
    public function cancellation( array $row ) {
        return $this->with_connection( function () use ( $row ) {
            $flag = $this->db->get_var( $this->db->prepare(
                "SELECT cancel_requested FROM $this->table WHERE " . $this->job_condition(),
                (string) $row['id'], $row['lease_owner']
            ) );
            if ( '' !== $this->db->last_error ) { return self::error( 'database' ); }
            return null === $flag ? self::error( 'invalid_lease' ) : 1 === (int) $flag;
        } );
    }

    /**
     * Cheap idle gate. A negative snapshot can defer a concurrently admitted job
     * only until the next recurring tick. Retention must still run with no active jobs.
     */
    public function needs_worker() {
        return $this->with_connection( function () {
            $work = $this->db->get_var(
                "SELECT CASE
                    WHEN EXISTS(SELECT 1 FROM $this->table WHERE active_slot IS NOT NULL) THEN 1
                    WHEN EXISTS(SELECT 1 FROM $this->table WHERE state='terminal' AND active_slot IS NULL
                        AND finished_at<=UNIX_TIMESTAMP()-86400) THEN 1
                    WHEN EXISTS(SELECT id FROM $this->table WHERE state='terminal' AND active_slot IS NULL
                        ORDER BY finished_at DESC,id DESC LIMIT 1 OFFSET 1000) THEN 1
                    ELSE 0 END"
            );
            return '' !== $this->db->last_error || null === $work ? self::error( 'database' ) : 1 === (int) $work;
        } );
    }

    /** Bounded terminal-only retention; never touch an active or control row. */
    public function prune() {
        return $this->with_connection( function () {
            $deleted = $this->db->query(
                "DELETE FROM $this->table WHERE state='terminal' AND active_slot IS NULL
                AND finished_at<=UNIX_TIMESTAMP()-86400 ORDER BY finished_at,id LIMIT 100"
            );
            if ( false === $deleted ) { return self::error( 'database' ); }
            // Keep the newest 1000 summaries, with a bounded additional cleanup.
            $ids = $this->db->get_col(
                "SELECT id FROM $this->table WHERE state='terminal' AND active_slot IS NULL
                ORDER BY finished_at DESC,id DESC LIMIT 100 OFFSET 1000"
            );
            if ( '' !== $this->db->last_error ) { return self::error( 'database' ); }
            foreach ( $ids as $id ) {
                $changed = $this->db->query( $this->db->prepare(
                    "DELETE FROM $this->table WHERE id=CAST(%s AS UNSIGNED)
                    AND state='terminal' AND active_slot IS NULL", (string) $id
                ) );
                if ( false === $changed ) { return self::error( 'database' ); }
                $deleted += $changed;
            }
            return $deleted;
        } );
    }

    /** Aggregate diagnostics only; never return stored payload, tokens, ids or SQL. */
    public function overview() {
        return $this->with_connection( function () {
            $row = $this->db->get_row(
                "SELECT COUNT(*) AS `count`,
                COALESCE(SUM(state='pending' AND cancel_requested=0 AND expires_at>UNIX_TIMESTAMP()
                    AND next_attempt_at<=UNIX_TIMESTAMP()),0) AS `due`,
                COALESCE(SUM(state='pending' AND cancel_requested=0 AND expires_at>UNIX_TIMESTAMP()
                    AND next_attempt_at>UNIX_TIMESTAMP()),0) AS `delayed`,
                COALESCE(SUM(state='processing'),0) AS `processing`,
                COALESCE(SUM(cancel_requested=1),0) AS `cancelling`,
                COALESCE(SUM(expires_at<=UNIX_TIMESTAMP()),0) AS `expired`,
                COALESCE(SUM(safe_result='token_changed'),0) AS `blocked_token`,
                COALESCE(SUM(CASE WHEN safe_result LIKE 'retry:%' THEN
                    CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(safe_result,':',3),':',-1) AS UNSIGNED) >=
                    CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(safe_result,':',2),':',-1) AS UNSIGNED)+600
                    AND CAST(SUBSTRING_INDEX(safe_result,':',-1) AS UNSIGNED)>=2 ELSE 0 END),0) AS `repeated_failure_warning`,
                MIN(created_at) AS `oldest`,
                MIN(CASE WHEN state='pending' AND cancel_requested=0 AND expires_at>UNIX_TIMESTAMP()
                    THEN next_attempt_at ELSE NULL END) AS `earliest_attempt`
                FROM $this->table WHERE active_slot IS NOT NULL", ARRAY_A
            );
            if ( '' !== $this->db->last_error || ! is_array( $row ) ) { return self::error( 'database' ); }
            $last = $this->db->get_row(
                "SELECT MAX(CASE WHEN LEFT(safe_result,20)='{\"outcome\":\"success\"' THEN finished_at END) AS `last_success`,
                MAX(CASE WHEN safe_result IS NULL OR LEFT(safe_result,20)<>'{\"outcome\":\"success\"'
                    THEN finished_at END) AS `last_failure`
                FROM $this->table WHERE state='terminal' AND active_slot IS NULL", ARRAY_A
            );
            if ( '' !== $this->db->last_error || ! is_array( $last ) ) { return self::error( 'database' ); }
            $out = [];
            foreach ( array_merge( $row, $last ) as $key => $value ) { $out[$key] = null === $value ? null : (int) $value; }
            $out['capacity_warning'] = $out['count'] >= (int) (self::CAPACITY * 0.8);
            $out['repeated_failure_warning'] = $out['repeated_failure_warning'] > 0;
            $out['last_failure_reasons'] = [];
            if ( null !== $out['last_failure'] ) {
                $raw = $this->db->get_var(
                    "SELECT safe_result FROM $this->table WHERE state='terminal' AND active_slot IS NULL
                    AND (safe_result IS NULL OR LEFT(safe_result,20)<>'{\"outcome\":\"success\"')
                    ORDER BY finished_at DESC,id DESC LIMIT 1"
                );
                if ( '' !== $this->db->last_error ) { return self::error( 'database' ); }
                $decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
                $allowed = [ 'invalid_token', 'invalid_recipient', 'invalid_message', 'message_too_long', 'transport_error', 'transport_exception',
                    'malformed_response', 'rate_limited', 'server_error', 'request_timeout', 'bad_request', 'unauthorized',
                    'forbidden', 'not_found', 'client_error', 'unexpected_response', 'interrupted', 'attempts_exhausted',
                    'recipient_removed', 'token_changed', 'cleared', 'invalid_payload', 'cancelled_unknown', 'expired_unknown',
                    'abandoned_unknown', 'partial', 'failed', 'unknown', 'expired', 'cancelled' ];
                $reasons = is_array( $decoded ) ? ( $decoded['reasons'] ?? [ $decoded['reason'] ?? $decoded['outcome'] ?? '' ] ) : [ $raw ];
                if ( is_array( $reasons ) ) {
                    foreach ( $reasons as $reason ) {
                        if ( in_array( $reason, $allowed, true ) ) { $out['last_failure_reasons'][] = $reason; }
                    }
                }
            }
            return $out;
        } );
    }

    private static function worker_key(): string {
        return hash( 'sha256', 'tgnotify:worker:lease:v1' );
    }

    private function worker_condition(): string {
        return "event_key=%s AND source='system' AND kind='worker' AND mode='async' AND state='control' AND active_slot IS NULL";
    }

    private function job_condition(): string {
        return "id=CAST(%s AS UNSIGNED) AND state='processing' AND active_slot IS NOT NULL AND lease_owner=%s AND lease_until>UNIX_TIMESTAMP()";
    }

    private function worker_is_current( string $owner ) {
        return $this->exists_where( $this->worker_condition() . ' AND lease_owner=%s AND lease_until>UNIX_TIMESTAMP()',
            [ self::worker_key(), $owner ] );
    }

    private function exists_where( string $where, array $args ) {
        $id = $this->db->get_var( $this->db->prepare( "SELECT id FROM $this->table WHERE $where", $args ) );
        return '' !== $this->db->last_error ? self::error( 'database' ) : null !== $id;
    }

    private function change_owned( string $set, string $where, array $args, bool $allow_unchanged ) {
        $changed = $this->db->query( $this->db->prepare( "UPDATE $this->table SET $set WHERE $where", $args ) );
        if ( false === $changed ) {
            return self::error( 'database' );
        }
        // Renewing twice in the same DB second can legitimately affect zero rows.
        return 1 === $changed ? true : ( $allow_unchanged ? $this->exists_where( $where, $args ) : false );
    }

    private function with_connection( callable $operation ) {
        global $wpdb;
        if ( $this->db !== $wpdb || $this->table !== C0DX_TGNotify_Queue_Schema::table_name() ) {
            return self::error( 'site_changed' );
        }
        $previous = $this->db->suppress_errors( true );
        try {
            if ( ! C0DX_TGNotify_Queue_Schema::transaction_boundary() ) {
                return self::error( 'transaction' );
            }
            return $operation();
        } finally {
            $this->db->suppress_errors( $previous );
        }
    }

    private static function valid_id( string $id ): bool {
        return 1 === preg_match( '/^[1-9]\d{0,19}$/D', $id ) &&
            ( strlen( $id ) < 20 || strcmp( $id, '18446744073709551615' ) <= 0 );
    }

    private static function valid_owner( ?string $owner ): bool {
        return null !== $owner && 1 === preg_match( '/^[a-f0-9]{64}$/D', $owner );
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
        array $chats, array $context, string $fingerprint ) {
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
            $bytes += strlen( $chat ) + strlen( '{"chat_id":"","state":"pending","attempts":0,"next_attempt_at":null}' ) + 1 + self::RECIPIENT_RESERVE;
            if ( $bytes > self::MAX_PAYLOAD_BYTES ) {
                return self::error( 'payload_limit' );
            }
            $recipients[] = [ 'chat_id' => $chat, 'state' => 'pending', 'attempts' => 0, 'next_attempt_at' => null ];
        }
        // Persist only the minimal WC context, not arbitrary event data or credentials.
        if ( 'wc' === $source && 'test' !== $kind ) {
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
                'fingerprint' => $fingerprint,
                'text' => $text,
                'parse_mode' => $parse_mode,
                'recipients' => $recipients,
                'context' => $context,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
        } catch ( JsonException $error ) {
            return self::error( 'invalid_message' );
        }
        return strlen( $payload ) + self::SNAPSHOT_RESERVE + count( $recipients ) * self::RECIPIENT_RESERVE <= self::MAX_PAYLOAD_BYTES
            ? $payload : self::error( 'payload_limit' );
    }

    private static function valid_status( $status ): bool {
        return is_string( $status ) && 1 === preg_match( '/^[a-z0-9_-]{1,64}$/D', $status );
    }

    private static function error( string $reason ): WP_Error {
        return new WP_Error( 'tgnotify_queue_' . $reason, __( 'TGNotify could not register the notification.', 'tgnotify' ) );
    }
}
