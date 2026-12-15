<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Schema lifecycle for the per-site delivery store. */
final class C0DX_TGNotify_Queue_Schema {
    public const VERSION = 1;
    public const VERSION_OPTION = 'tgnotify_queue_schema_version';

    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'tgnotify_queue';
    }

    /**
     * The autocommit flag alone does not detect START TRANSACTION.
     * Probe a unique savepoint on the actual mysqli session, without committing,
     * rolling back, changing autocommit, reconnecting or touching other savepoints.
     * Outside a transaction the savepoint does not survive the statement (1305).
     * Unknown connections or unexpected errors fail closed.
     */
    public static function transaction_boundary(): bool {
        global $wpdb;
        $db = $wpdb->dbh;
        if ( ! $db instanceof mysqli ) { return false; }
        try {
            $result = @mysqli_query( $db, 'SELECT @@autocommit' );
            if ( ! $result instanceof mysqli_result ) { return false; }
            $row = $result->fetch_row();
            $result->free();
            if ( 1 !== (int) ( $row[0] ?? 0 ) ) { return false; }
            $name = 'tgnotify_probe_' . bin2hex( random_bytes( 16 ) );
            if ( true !== @mysqli_query( $db, 'SAVEPOINT ' . $name ) ) { return false; }
            try {
                if ( true === @mysqli_query( $db, 'RELEASE SAVEPOINT ' . $name ) ) {
                    return false;
                }
                return 1305 === mysqli_errno( $db );
            } catch ( mysqli_sql_exception $e ) {
                return 1305 === (int) $e->getCode();
            }
        } catch ( Throwable $e ) {
            return false;
        }
    }

    /**
     * Run at a schema lifecycle boundary, outside other plugins' transactions.
     * A version marker is not a substitute for checking the actual schema.
     * Return true or a safe WP_Error; never drop or truncate an existing table.
     */
    public static function ensure() {
        global $wpdb;
        if ( ! self::transaction_boundary() ) { return self::error( 'transaction' ); }
        $table = self::table_name();
        if ( strlen( $table ) > 64 || ! preg_match( '/^[A-Za-z0-9_]+$/D', $table ) ) {
            return self::error( 'invalid_table' );
        }

        $previous = $wpdb->suppress_errors( true );
        try {
            $version = get_option( self::VERSION_OPTION, false );
            if ( false !== $version && self::VERSION !== $version && (string) self::VERSION !== $version ) {
                return self::error( 'unsupported_version' );
            }

            $status = self::table_status( $table );
            if ( is_wp_error( $status ) ) {
                return $status;
            }
            if ( null === $status ) {
                // A missing previously installed store may indicate lost data.
                if ( false !== $version ) {
                    return self::error( 'missing_table' );
                }
                require_once ABSPATH . 'wp-admin/includes/upgrade.php';
                dbDelta( self::creation_sql( $table ) );
                // dbDelta's descriptive return value does not confirm success.
                $status = self::table_status( $table );
                if ( is_wp_error( $status ) ) {
                    return $status;
                }
                if ( null === $status ) {
                    return self::error( 'create_failed' );
                }
            }

            if ( ! self::matches( $table, $status ) ) {
                return self::error( 'incompatible_schema' );
            }
            if ( false === $version ) {
                update_option( self::VERSION_OPTION, self::VERSION, false );
                $saved = get_option( self::VERSION_OPTION, false );
                if ( self::VERSION !== $saved && (string) self::VERSION !== $saved ) {
                    return self::error( 'version_write_failed' );
                }
            }
            return true;
        } finally {
            $wpdb->suppress_errors( $previous );
        }
    }

    private static function error( string $reason ): WP_Error {
        return new WP_Error( 'tgnotify_schema_' . $reason, __( 'The TGNotify delivery table is unavailable or incompatible.', 'tgnotify' ) );
    }

    private static function creation_sql( string $table ): string {
        global $wpdb;
        $collate = $wpdb->get_charset_collate();
        return "CREATE TABLE $table (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
event_key char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
source varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
kind varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
mode varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
state varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
active_slot smallint(5) unsigned DEFAULT NULL,
payload mediumtext,
created_at bigint(20) unsigned NOT NULL,
expires_at bigint(20) unsigned DEFAULT NULL,
next_attempt_at bigint(20) unsigned DEFAULT NULL,
lease_until bigint(20) unsigned DEFAULT NULL,
finished_at bigint(20) unsigned DEFAULT NULL,
lease_owner char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
cancel_requested tinyint(1) unsigned NOT NULL DEFAULT 0,
safe_result text,
PRIMARY KEY  (id),
UNIQUE KEY event_key (event_key),
UNIQUE KEY active_slot (active_slot),
KEY due (state,mode,next_attempt_at,id),
KEY recovery (state,lease_until),
KEY cleanup (state,finished_at),
KEY expiry (state,expires_at)
) ENGINE=InnoDB $collate;";
    }

    private static function table_status( string $table ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
        return '' !== $wpdb->last_error ? self::error( 'inspect_failed' ) : $row;
    }

    private static function matches( string $table, array $status ): bool {
        global $wpdb;
        if ( 0 !== strcasecmp( (string) ( $status['Engine'] ?? '' ), 'InnoDB' ) ) {
            return false;
        }
        // MySQL 8 may omit integer display widths; they are not storage limits.
        $expected = [
            'id'               => [ 'bigint unsigned', 'NO', null, 'auto_increment' ],
            'event_key'        => [ 'char(64)', 'NO', 'ascii_bin', '' ],
            'source'           => [ 'varchar(16)', 'NO', 'ascii_bin', '' ],
            'kind'             => [ 'varchar(16)', 'NO', 'ascii_bin', '' ],
            'mode'             => [ 'varchar(16)', 'NO', 'ascii_bin', '' ],
            'state'            => [ 'varchar(16)', 'NO', 'ascii_bin', '' ],
            'active_slot'      => [ 'smallint unsigned', 'YES', null, '' ],
            'payload'          => [ 'mediumtext', 'YES', $status['Collation'], '' ],
            'created_at'       => [ 'bigint unsigned', 'NO', null, '' ],
            'expires_at'       => [ 'bigint unsigned', 'YES', null, '' ],
            'next_attempt_at'  => [ 'bigint unsigned', 'YES', null, '' ],
            'lease_until'      => [ 'bigint unsigned', 'YES', null, '' ],
            'finished_at'      => [ 'bigint unsigned', 'YES', null, '' ],
            'lease_owner'      => [ 'char(64)', 'YES', 'ascii_bin', '' ],
            'cancel_requested' => [ 'tinyint unsigned', 'NO', null, '' ],
            'safe_result'      => [ 'text', 'YES', $status['Collation'], '' ],
        ];
        // ensure() restricts the identifier to ASCII letters, digits and underscore.
        $columns = $wpdb->get_results( "SHOW FULL COLUMNS FROM $table", ARRAY_A );
        if ( '' !== $wpdb->last_error || count( (array) $columns ) !== count( $expected ) ) {
            return false;
        }
        foreach ( $columns as $column ) {
            $name = $column['Field'];
            $type = preg_replace( '/^(bigint|smallint|tinyint)\(\d+\)/', '$1', strtolower( $column['Type'] ) );
            $actual = [ $type, $column['Null'], $column['Collation'], $column['Extra'] ];
            if ( ! isset( $expected[$name] ) || $expected[$name] !== $actual ) {
                return false;
            }
            if ( 'cancel_requested' === $name && '0' !== (string) $column['Default'] ) {
                return false;
            }
            if ( 'YES' === $column['Null'] && null !== $column['Default'] ) {
                return false;
            }
        }

        $rows = $wpdb->get_results( "SHOW INDEX FROM $table", ARRAY_A );
        if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
            return false;
        }
        $indexes = [];
        foreach ( $rows as $row ) {
            if ( null !== $row['Sub_part'] || 'BTREE' !== strtoupper( $row['Index_type'] ) ||
                'A' !== $row['Collation'] || ( isset( $row['Visible'] ) && 'YES' !== $row['Visible'] ) ||
                ( isset( $row['Ignored'] ) && 'NO' !== $row['Ignored'] ) ) {
                return false;
            }
            $name = $row['Key_name'];
            $indexes[$name]['unique'] = 0 === (int) $row['Non_unique'];
            $indexes[$name]['columns'][(int) $row['Seq_in_index']] = $row['Column_name'];
        }
        foreach ( $indexes as &$index ) {
            ksort( $index['columns'] );
            $index['columns'] = array_values( $index['columns'] );
        }
        unset( $index );
        $required = [
            'PRIMARY'     => [ 'unique' => true, 'columns' => [ 'id' ] ],
            'event_key'   => [ 'unique' => true, 'columns' => [ 'event_key' ] ],
            'active_slot' => [ 'unique' => true, 'columns' => [ 'active_slot' ] ],
            'due'         => [ 'unique' => false, 'columns' => [ 'state', 'mode', 'next_attempt_at', 'id' ] ],
            'recovery'    => [ 'unique' => false, 'columns' => [ 'state', 'lease_until' ] ],
            'cleanup'     => [ 'unique' => false, 'columns' => [ 'state', 'finished_at' ] ],
            'expiry'      => [ 'unique' => false, 'columns' => [ 'state', 'expires_at' ] ],
        ];
        ksort( $indexes );
        ksort( $required );
        return $indexes === $required;
    }
}
