<?php
// Runs only against a disposable WordPress database.
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) {
    exit( 1 );
}
define( 'WP_INSTALLING', true );
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require __DIR__ . '/../tgnotify/includes/queue-schema.php';

$checks = 0;
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) {
        throw new RuntimeException( $label );
    }
    ++$checks;
    echo "PASS: $label\n";
}
function schema_error( $result, string $code ): bool {
    return is_wp_error( $result ) && $result->get_error_code() === 'tgnotify_schema_' . $code;
}

global $wpdb, $wp_version;
echo 'WordPress ' . $wp_version . ', DB ' . $wpdb->get_var( 'SELECT VERSION()' ) . "\n";
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline', 'Test is offline' ) );
wp_install( 'TGNotify schema test', 'schema_admin', 'admin@example.test', false, '', 'synthetic-password' );
wp_installing( false );
$wpdb->suppress_errors( true );
$table = C0DX_TGNotify_Queue_Schema::table_name();
$option = C0DX_TGNotify_Queue_Schema::VERSION_OPTION;
verify( $table === ( getenv('TGNOTIFY_DB_PREFIX') ?: 'tgtest_' ) . 'tgnotify_queue', 'site-specific table name' );
verify( get_option( $option, false ) === false, 'no preexisting schema marker' );
$r = C0DX_TGNotify_Queue_Schema::ensure();
verify( true === $r, 'create and validate schema' . ( is_wp_error( $r ) ? ': ' . $r->get_error_code() : '' ) );
verify( (int) get_option( $option ) === 1, 'schema version saved' );
$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM $wpdb->options WHERE option_name = %s", $option ) );
verify( is_string( $autoload ) && ! in_array( $autoload, wp_autoload_values_to_autoload(), true ), 'marker not autoloaded' );
verify( $wpdb->get_var( "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'" ) === 'InnoDB', 'InnoDB engine' );

function sample_row( string $key, ?int $slot, string $state = 'pending' ): array {
    return [
        'event_key' => hash( 'sha256', $key ),
        'source' => 'cf7',
        'kind' => 'submission',
        'mode' => 'async',
        'state' => $state,
        'active_slot' => $slot,
        'created_at' => 2200000000,
        'payload' => null === $slot ? null : wp_json_encode( [ 'text' => 'Тест 😀', 'version' => 1 ], JSON_UNESCAPED_UNICODE ),
    ];
}
$first = sample_row( 'first', 1 );
verify( $wpdb->insert( $table, $first ) === 1, 'insert notification including Unicode and post-2038 epoch' );
verify( $wpdb->get_var( "SELECT payload FROM $table WHERE active_slot=1" ) === $first['payload'], 'payload round trip' );
verify( $wpdb->get_var( "SELECT created_at FROM $table WHERE active_slot=1" ) === '2200000000', 'epoch round trip' );
verify( $wpdb->insert( $table, sample_row( 'first', 2 ) ) === false, 'unique event key enforced' );
verify( $wpdb->insert( $table, sample_row( 'another', 1 ) ) === false, 'unique active slot enforced' );
verify( $wpdb->insert( $table, sample_row( 'terminal1', null, 'terminal' ) ) === 1 &&
    $wpdb->insert( $table, sample_row( 'terminal2', null, 'terminal' ) ) === 1, 'multiple NULL active slots supported' );
verify( $wpdb->update( $table, [ 'active_slot' => null, 'state' => 'terminal', 'payload' => null ], [ 'active_slot' => 1 ] ) === 1 &&
    $wpdb->insert( $table, sample_row( 'third', 1 ) ) === 1, 'released slot reusable' );

$before = $wpdb->get_results( "SELECT * FROM $table ORDER BY id", ARRAY_A );
$ddl = [];
$record = static function ( $sql ) use ( &$ddl ) {
    if ( preg_match( '/^\s*(CREATE|ALTER|DROP|TRUNCATE)\b/i', $sql ) ) {
        $ddl[] = $sql;
    }
    return $sql;
};
add_filter( 'query', $record );
verify( true === C0DX_TGNotify_Queue_Schema::ensure(), 'idempotent ensure' );
verify( $ddl === [], 'existing schema no DDL' );
verify( $before === $wpdb->get_results( "SELECT * FROM $table ORDER BY id", ARRAY_A ), 'existing jobs unchanged' );
delete_option( $option );
verify( true === C0DX_TGNotify_Queue_Schema::ensure() && (int) get_option( $option ) === 1 && !$ddl, 'recover missing version marker without DDL' );
update_option( $option, 2, false );
verify( schema_error( C0DX_TGNotify_Queue_Schema::ensure(), 'unsupported_version' ) && !$ddl, 'refuse newer schema' );
verify( $before === $wpdb->get_results( "SELECT * FROM $table ORDER BY id", ARRAY_A ), 'refusal preserves jobs' );
update_option( $option, 1, false );
remove_filter( 'query', $record );

verify( $wpdb->query( "ALTER TABLE $table DROP INDEX active_slot" ) !== false, 'prepare incompatible index fixture' );
verify( schema_error( C0DX_TGNotify_Queue_Schema::ensure(), 'incompatible_schema' ), 'reject missing unique index' );
verify( $before === $wpdb->get_results( "SELECT * FROM $table ORDER BY id", ARRAY_A ), 'incompatible index does not erase jobs' );
verify( $wpdb->query( "ALTER TABLE $table ADD UNIQUE KEY active_slot (active_slot)" ) !== false, 'restore index fixture' );
verify( $wpdb->query( "ALTER TABLE $table ENGINE=MyISAM" ) !== false, 'prepare wrong engine fixture' );
verify( schema_error( C0DX_TGNotify_Queue_Schema::ensure(), 'incompatible_schema' ), 'reject non-InnoDB engine' );
verify( $wpdb->query( "ALTER TABLE $table ENGINE=InnoDB" ) !== false, 'restore engine fixture' );
verify( true === C0DX_TGNotify_Queue_Schema::ensure(), 'restored schema accepted' );

// Rename rather than destroy the populated table.
$backup = $table . '_backup';
verify( $wpdb->query( "RENAME TABLE $table TO $backup" ) !== false, 'prepare missing table fixture' );
verify( schema_error( C0DX_TGNotify_Queue_Schema::ensure(), 'missing_table' ), 'do not silently recreate missing installed table' );
verify( (int) $wpdb->get_var( "SELECT COUNT(*) FROM $backup" ) === count( $before ), 'backup jobs preserved' );
verify( $wpdb->query( "RENAME TABLE $backup TO $table" ) !== false, 'restore table' );

// A separate WP connection with DML-only grants, configured by the test runner.
$full = $wpdb;
$wpdb = new wpdb( 'tgnotify_dml', 'test-dml', DB_NAME, DB_HOST );
$wpdb->set_prefix( getenv('TGNOTIFY_DB_PREFIX') ?: 'tgtest_' );
$wpdb->suppress_errors( true );
wp_cache_flush();
verify( true === C0DX_TGNotify_Queue_Schema::ensure(), 'existing schema usable without CREATE/ALTER grants' );
$wpdb = $full;
verify( $wpdb->query( "RENAME TABLE $table TO $backup" ) !== false, 'prepare denied creation fixture' );
delete_option( $option );
wp_cache_flush();
$wpdb = new wpdb( 'tgnotify_dml', 'test-dml', DB_NAME, DB_HOST );
$wpdb->set_prefix( getenv('TGNOTIFY_DB_PREFIX') ?: 'tgtest_' );
$wpdb->suppress_errors( false );
verify( schema_error( C0DX_TGNotify_Queue_Schema::ensure(), 'create_failed' ), 'CREATE denied returns safe error' );
verify( get_option( $option, false ) === false, 'failed creation does not mark schema ready' );
verify( $wpdb->suppress_errors( true ) === false, 'original error suppression restored' );
$wpdb = $full;
verify( $wpdb->query( "RENAME TABLE $backup TO $table" ) !== false, 'restore populated table' );
wp_cache_flush();
verify( true === C0DX_TGNotify_Queue_Schema::ensure(), 'recover after denied creation' );
verify( $before === $wpdb->get_results( "SELECT * FROM $table ORDER BY id", ARRAY_A ), 'all original rows intact' );
echo "Schema checks passed: $checks\n";
