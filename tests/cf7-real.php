<?php
// Actual installed CF7 lifecycle. Only mail and external HTTP are simulated.
if ( PHP_SAPI !== 'cli' || getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

$checks = 0;
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
    echo "PASS: $label\n";
}
function cf7_jobs(): int {
    global $wpdb;
    $table = C0DX_TGNotify_Queue_Schema::table_name();
    return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE source='cf7' AND kind='submission'" );
}
function cf7_last_job(): array {
    global $wpdb;
    $table = C0DX_TGNotify_Queue_Schema::table_name();
    $row = $wpdb->get_row( "SELECT * FROM $table WHERE source='cf7' AND kind='submission' ORDER BY id DESC LIMIT 1", ARRAY_A );
    verify( is_array( $row ), 'CF7 queue row exists' );
    return $row;
}
function make_cf7_form( string $title ): int {
    $form = WPCF7_ContactForm::get_template( [ 'title' => $title, 'locale' => 'en_US' ] );
    $mail = $form->prop( 'mail' );
    $mail['recipient'] = 'admin@example.test';
    $mail['sender'] = 'Fixture <wordpress@example.test>';
    $mail['subject'] = 'Fixture [your-name]';
    $mail['body'] = "[your-name]\n[your-email]\n[choice]\n[notes]";
    $mail['additional_headers'] = 'Reply-To: [your-email]';
    $mail['attachments'] = '';
    $mail['use_html'] = false;
    $mail_2 = $form->prop( 'mail_2' );
    $mail_2['active'] = false;
    $form->set_properties( [
        'form' => "[text* your-name]\n[email* your-email]\n[checkbox choice \"A\" \"B\"]\n[textarea notes]\n[text secret]\n[acceptance consent]I agree[/acceptance]\n[submit \"Send\"]",
        'mail' => $mail,
        'mail_2' => $mail_2,
        'additional_settings' => '',
    ] );
    $form->save();
    verify( (int) $form->id() > 0 && get_post_type( $form->id() ) === 'wpcf7_contact_form', 'real form saved: ' . $title );
    return (int) $form->id();
}
function run_cf7_case( string $scenario ): void {
    global $wpdb;
    verify( defined( 'WPCF7_VERSION' ) && WPCF7_VERSION === getenv( 'TGNOTIFY_CF7_VERSION' ), 'pinned CF7 loaded' );
    verify( is_plugin_active( 'contact-form-7/wp-contact-form-7.php' ) && is_plugin_active( 'tgnotify/tgnotify.php' ), 'both plugins actually active' );
    verify( class_exists( 'C0DX_TGNotify' ) && post_type_exists( 'wpcf7_contact_form' ), 'normal plugin bootstrap completed' );
    echo 'WordPress ' . get_bloginfo( 'version' ) . ', CF7 ' . WPCF7_VERSION . ', PHP ' . PHP_VERSION . ', DB ' . $wpdb->get_var( 'SELECT VERSION()' ) . "\n";

    $requests = [];
    $mail_calls = 0;
    $mail_sent = 0;
    $mail_failed = 0;
    add_filter( 'pre_http_request', static function( $pre, $args, $url ) use ( &$requests ) {
        if ( ! str_starts_with( $url, 'https://api.telegram.org/' ) ) {
            return new WP_Error( 'offline', 'Fixture offline' );
        }
        $requests[] = json_decode( $args['body'], true, 32, JSON_THROW_ON_ERROR );
        return [ 'response' => [ 'code' => 200 ], 'body' => '{"ok":true,"result":{"message_id":1}}', 'headers' => [] ];
    }, PHP_INT_MAX, 3 );
    add_filter( 'pre_wp_mail', static function() use ( &$mail_calls, $scenario ) {
        ++$mail_calls;
        return 'mail-failed' !== $scenario;
    }, PHP_INT_MAX );
    add_action( 'wpcf7_mail_sent', static function() use ( &$mail_sent ) { ++$mail_sent; }, 20 );
    add_action( 'wpcf7_mail_failed', static function() use ( &$mail_failed ) { ++$mail_failed; }, 20 );
    if ( 'setup' === $scenario ) {
        wp_set_current_user( (int) get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] )[0] );
        $first = make_cf7_form( 'Fixture form' );
        $second = make_cf7_form( 'Excluded form' );
        update_option( 'tgnotify_fixture_cf7_forms', [ $first, $second ], false );
        $table = C0DX_TGNotify_Queue_Schema::table_name();
        $wpdb->query( "DELETE FROM $table" );
        verify( cf7_jobs() === 0, 'clean fixture queue' );
        update_option( 'tgnotify_bot_token', '123456:FakeSecret' );
        update_option( 'tgnotify_chat_recipients', C0DX_TGNotify_Recipient_Routing::saved_book( [
            [ 'id' => '101', 'label' => 'Woo', 'wc' => true, 'cf7' => false ],
            [ 'id' => '202', 'label' => 'Both', 'wc' => true, 'cf7' => true ],
            [ 'id' => '303', 'label' => 'CF7', 'wc' => false, 'cf7' => true ],
            [ 'id' => '404', 'label' => 'Disabled', 'wc' => false, 'cf7' => false ],
        ] ) );
        verify( C0DX_TGNotify_Queue_Lifecycle::prepare() instanceof C0DX_TGNotify_Queue_Store, 'queue prepared' );
        verify( ! $requests && 0 === $mail_calls, 'setup did not send anything' );
        return;
    }
    $ids = get_option( 'tgnotify_fixture_cf7_forms' );
    verify( is_array( $ids ) && count( $ids ) === 2, 'saved form fixtures available' );
    $id = (int) ( 'excluded' === $scenario ? $ids[1] : $ids[0] );
    $form = WPCF7_ContactForm::get_instance( $id );
    verify( $form instanceof WPCF7_ContactForm && (int) $form->id() === $id, 'actual persisted form loaded' );
    update_option( 'tgnotify_event_sources_v1', [ 'wc_new' => 'disabled' === $scenario, 'wc_status' => 'disabled' === $scenario, 'cf7' => 'disabled' !== $scenario ] );
    update_option( 'tgnotify_cf7_enabled_forms', in_array( $scenario, [ 'success', 'repeat', 'excluded' ], true ) ? (string) $ids[0] : '' );
    update_option( 'tgnotify_send_async', 'async' === $scenario );
    update_option( 'tgnotify_parse_mode', 'markdown' === $scenario ? 'MarkdownV2' : 'HTML' );
    $template = '{form_title}|{field_your-name}|{field_choice}|{field_notes}|{field_your-name}';
    if ( 'markdown' === $scenario ) { $template = '*{form_title}*' . "\n" . '{field_your-name} {field_choice}'; }
    if ( 'oversize' === $scenario ) { $template = str_repeat( 'я', 4097 ); }
    update_option( 'tgnotify_cf7_template', $template );

    wp_set_current_user( 0 );
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_USER_AGENT'] = 'TGNotify integration fixture';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
    $_SERVER['REMOTE_PORT'] = '43210';
    $_POST = wp_slash( [
        '_wpcf7' => (string) $id,
        '_wpcf7_version' => WPCF7_VERSION,
        '_wpcf7_locale' => 'en_US',
        '_wpcf7_unit_tag' => 'wpcf7-f' . $id . '-o1',
        '_wpcf7_container_post' => '0',
        '_internal_fixture' => 'PRIVATE_TECHNICAL_FIELD',
        'your-name' => 'markdown' === $scenario ? 'A_B! & Co' : 'Sample & Co',
        'your-email' => 'invalid' === $scenario ? 'not-an-email' : 'customer@example.test',
        'choice' => [ 'A', 'B' ],
        'notes' => "Line one\nLine two {field_secret}",
        'secret' => 'PRIVATE_UNSELECTED_FIELD',
        'consent' => '1',
    ] );
    if ( 'acceptance' === $scenario ) { unset( $_POST['consent'] ); }
    $_REQUEST = $_POST;
    if ( 'spam' === $scenario ) { add_filter( 'wpcf7_spam', '__return_true', PHP_INT_MAX ); }
    if ( 'abort' === $scenario ) {
        add_action( 'wpcf7_before_send_mail', static function( $form, &$abort ) { $abort = true; }, 10, 2 );
    }
    if ( 'skip' === $scenario ) { add_filter( 'wpcf7_skip_mail', '__return_true' ); }
    $before = cf7_jobs();
    verify( null === WPCF7_Submission::get_instance(), 'fresh request submission singleton' );
    $result = $form->submit();
    $expected = [
        'invalid' => 'validation_failed', 'acceptance' => 'acceptance_missing',
        'spam' => 'spam', 'abort' => 'aborted', 'mail-failed' => 'mail_failed',
    ][$scenario] ?? 'mail_sent';
    verify( ( $result['status'] ?? '' ) === $expected, 'actual CF7 status ' . $expected . ' (actual: ' . ( $result['status'] ?? 'missing' ) . ')' );
    verify( $mail_sent === ( 'mail_sent' === $expected ? 1 : 0 ) && $mail_failed === ( 'mail_failed' === $expected ? 1 : 0 ), 'actual CF7 success/failure hooks' );
    verify( $mail_calls === ( 'skip' !== $scenario && in_array( $expected, [ 'mail_sent', 'mail_failed' ], true ) ? 1 : 0 ), 'mail path or deliberate skip' );
    $deliver = 'mail_sent' === $expected && ! in_array( $scenario, [ 'excluded', 'disabled', 'oversize' ], true );
    verify( cf7_jobs() === $before + ( $deliver ? 1 : 0 ), 'expected durable event count' );
    if ( ! $deliver ) {
        verify( ! $requests, 'no Telegram delivery for excluded, rejected or oversized submission' );
        if ( 'oversize' === $scenario ) {
            verify( ( get_option( 'tgnotify_delivery_error_v1' )['reason'] ?? '' ) === 'message_too_long', 'oversize diagnostic without breaking CF7 submission' );
        }
        return;
    }
    if ( 'async' === $scenario ) {
        $row = cf7_last_job();
        verify( ! $requests && 'pending' === $row['state'] && is_string( $row['payload'] ), 'background submission accepted before delivery' );
        do_action( C0DX_TGNotify_Queue_Cron::HOOK );
    }
    verify( array_column( $requests, 'chat_id' ) === [ '202', '303' ], 'only assigned CF7 recipients get notification' );
    $text = $requests[0]['text'] ?? '';
    verify( $text === ( $requests[1]['text'] ?? null ), 'same message for both recipients' );
    if ( 'markdown' === $scenario ) {
        verify( $requests[0]['parse_mode'] === 'MarkdownV2' && $text === "*Fixture form*\nA\\_B\\! & Co A, B", 'actual CF7 MarkdownV2 fields escaped' );
    } else {
        verify( $requests[0]['parse_mode'] === 'HTML' && str_starts_with( $text, 'Fixture form|Sample &amp; Co|A, B|' ) &&
            str_contains( $text, "Line one\nLine two {field_secret}" ) && str_ends_with( $text, '|Sample &amp; Co' ), 'actual CF7 fields, multiline, multiple choices and single-pass placeholders' );
    }
    verify( ! str_contains( $text, 'PRIVATE_UNSELECTED_FIELD' ) && ! str_contains( $text, 'PRIVATE_TECHNICAL_FIELD' ), 'unselected and technical fields not disclosed' );
    $row = cf7_last_job();
    verify( 'terminal' === $row['state'] && null === $row['payload'], 'delivery completed and payload scrubbed' );
    // Replay only AFTER the genuine CF7 event, never simulate the initial event.
    do_action( 'wpcf7_mail_sent', $form );
    verify( cf7_jobs() === $before + 1 && count( $requests ) === 2, 'same-request hook replay suppressed' );
}
$scenario = $argv[1] ?? '';
if ( ! in_array( $scenario, [ 'setup', 'success', 'repeat', 'skip', 'invalid', 'acceptance', 'spam', 'abort', 'mail-failed', 'excluded', 'disabled', 'markdown', 'async', 'oversize' ], true ) ) { exit( 1 ); }
run_cf7_case( $scenario );
echo "CF7 checks passed ($scenario): $checks\n";
