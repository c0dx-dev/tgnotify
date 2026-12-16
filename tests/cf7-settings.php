<?php
// Actual CF7 form definitions, Settings API and authorized admin test action.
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
wp_set_current_user( (int) get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] )[0] );
$plugin = new C0DX_TGNotify();
$plugin->register_settings();
$invoke = static function( string $name, ...$args ) use ( $plugin ) {
    $method = new ReflectionMethod( $plugin, $name );
    if ( PHP_VERSION_ID < 80100 ) { $method->setAccessible( true ); }
    return $method->invoke( $plugin, ...$args );
};
verify( defined( 'WPCF7_VERSION' ) && WPCF7_VERSION === getenv( 'TGNOTIFY_CF7_VERSION' ), 'actual CF7 loaded' );
[$first, $second] = get_option( 'tgnotify_fixture_cf7_forms' );
$first = (int) $first;
$second = (int) $second;
$form = WPCF7_ContactForm::get_instance( $second );
verify( $form instanceof WPCF7_ContactForm && $first !== $second, 'real persisted form fixtures' );
$form->set_properties( [
    'form' => "[text* customer-name]\n[email* customer-email]\n[tel phone]\n[url website]\n[number quantity]\n[date visit]\n[checkbox choice \"A\" \"B\"]\n[textarea notes]\n[hidden hidden-field \"PRIVATE_DEFAULT\"]\n[file attachment]\n[quiz question \"Question|Answer\"]\n[acceptance consent]I agree[/acceptance]\n[submit \"Send\"]",
] );
$form->save();
$form = WPCF7_ContactForm::get_instance( $second );
$fields = $invoke( 'get_cf7_form_fields', $form );
verify( $fields['customer-name'] === 'text' && $fields['customer-email'] === 'email' &&
    $fields['choice'] === 'checkbox' && $fields['notes'] === 'textarea' && $fields['quantity'] === 'number', 'actual CF7 scan detects exact names and base types' );
verify( ! isset( $fields['attachment'] ) && ! isset( $fields['question'] ), 'file and validation tags excluded' );
update_option( 'tgnotify_cf7_enabled_forms', [ 'mode' => 'selected', 'ids' => [(string) $first] ] );
verify( get_option( 'tgnotify_cf7_enabled_forms' ) === (string) $first && $invoke( 'get_cf7_enabled_form_ids' ) === [$first], 'actual Settings API explicit selected' );
update_option( 'tgnotify_cf7_enabled_forms', [ 'mode' => 'selected' ] );
verify( get_option( 'tgnotify_cf7_enabled_forms' ) === (string) $first &&
    in_array( 'tgnotify_cf7_selection', array_column( get_settings_errors(), 'code' ), true ), 'empty selected refused with visible settings error' );
update_option( 'tgnotify_cf7_enabled_forms', [ 'mode' => 'selected', 'ids' => ['0','invalid'] ] );
verify( get_option( 'tgnotify_cf7_enabled_forms' ) === (string) $first, 'malformed selected retains whitelist' );
update_option( 'tgnotify_cf7_enabled_forms', null );
verify( get_option( 'tgnotify_cf7_enabled_forms' ) === (string) $first, 'omitted setting retains whitelist' );
update_option( 'tgnotify_cf7_enabled_forms', [ 'mode' => 'all', 'ids' => [(string) $first] ] );
verify( get_option( 'tgnotify_cf7_enabled_forms' ) === '' && $invoke( 'get_cf7_enabled_form_ids' ) === [], 'all includes future forms with unchanged storage semantics' );
$missing = 99999999;
update_option( 'tgnotify_cf7_enabled_forms', [ 'mode' => 'selected', 'ids' => [(string) $first, (string) $missing] ] );
ob_start();
$plugin->render_cf7_forms_field();
$markup = ob_get_clean();
$dom = new DOMDocument();
$dom->loadHTML( '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $markup . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );
$xpath = new DOMXPath( $dom );
verify( $xpath->query( '//input[@name="tgnotify_cf7_enabled_forms[mode]" and @value="all" and not(@checked)]' )->length === 1 &&
    $xpath->query( '//input[@name="tgnotify_cf7_enabled_forms[mode]" and @value="selected" and @checked]' )->length === 1,
    'actual explicit mode radio state' );
verify( $xpath->query( '//input[@name="tgnotify_cf7_enabled_forms[ids][]" and @value="' . $missing . '" and @checked]' )->length === 1 &&
    $xpath->query( '//input[@name="tgnotify_cf7_enabled_forms[ids][]" and @value="' . $first . '" and @checked]' )->length === 1,
    'actual UI preserves available and unavailable selected IDs' );
ob_start();
$invoke( 'render_cf7_field_picker' );
$markup = ob_get_clean();
verify( str_contains( $markup, 'name="tgnotify_cf7_test_form" form="tgnotify-test-cf7"' ) &&
    str_contains( $markup, 'data-tgnotify-cf7-tags="' . $second . '"' ) &&
    str_contains( $markup, 'data-tag="{field_customer-email}"' ) &&
    str_contains( $markup, 'data-tag="{field_your-name}"' ) &&
    ! str_contains( $markup, 'PRIVATE_DEFAULT' ) && ! str_contains( $markup, '{field_attachment}' ), 'form picker uses actual static names without configured values or file tags' );
$payload = $invoke( 'cf7_test_payload', (string) $second );
verify( $payload['title'] === 'Excluded form' && $payload['fields']['customer-email'] === 'test@example.com' &&
    $payload['fields']['quantity'] === '2' && $payload['fields']['visit'] === '2026-01-15' &&
    $payload['fields']['website'] === 'https://example.com/' && $payload['fields']['notes'] === "Sample text\nSecond line" &&
    $payload['fields']['choice'] === 'Sample option' && $payload['fields']['consent'] === '1', 'typed synthetic data, not a submission' );
verify( ! str_contains( json_encode( $payload ), 'PRIVATE_DEFAULT' ) &&
    ! isset( $payload['fields']['attachment'] ) && ! isset( $payload['fields']['your-name'] ), 'no configured default, upload or other form fields' );
verify( is_wp_error( $invoke( 'cf7_test_payload', (string) $missing ) ) &&
    is_wp_error( $invoke( 'cf7_test_payload', ['invalid'] ) ) &&
    $invoke( 'cf7_test_payload', null )['title'] === 'Test form', 'stale and malformed IDs refused, generic fallback retained' );

$requests = [];
$mail_calls = $submission_calls = 0;
add_filter( 'pre_wp_mail', static function() use ( &$mail_calls ) { ++$mail_calls; return true; }, PHP_INT_MAX );
add_action( 'wpcf7_mail_sent', static function() use ( &$submission_calls ) { ++$submission_calls; }, PHP_INT_MAX );
add_filter( 'pre_http_request', static function( $pre, $args, $url ) use ( &$requests ) {
    if ( ! str_starts_with( $url, 'https://api.telegram.org/' ) ) { return new WP_Error( 'offline', 'Fixture offline' ); }
    $requests[] = json_decode( $args['body'], true, 32, JSON_THROW_ON_ERROR );
    return [ 'response' => [ 'code' => 200 ], 'body' => '{"ok":true,"result":{"message_id":1}}', 'headers' => [] ];
}, PHP_INT_MAX, 3 );
$action = static function( $id ) use ( $plugin ) {
    $_POST = $_REQUEST = [
        'tgnotify_test_cf7_nonce' => wp_create_nonce( 'tgnotify_test_cf7' ),
        'tgnotify_cf7_test_form' => $id,
    ];
    $redirect = static function() { throw new RuntimeException( 'fixture_redirect' ); };
    add_filter( 'wp_redirect', $redirect );
    try { $plugin->handle_send_test_cf7(); }
    catch ( RuntimeException $e ) { if ( 'fixture_redirect' !== $e->getMessage() ) { throw $e; } }
    finally { remove_filter( 'wp_redirect', $redirect ); }
};
update_option( 'tgnotify_event_sources_v1', ['wc_new'=>false,'wc_status'=>false,'cf7'=>false] );
update_option( 'tgnotify_cf7_enabled_forms', (string) $first );
update_option( 'tgnotify_send_async', false );
update_option( 'tgnotify_parse_mode', 'HTML' );
$template = '{form_title}|{field_customer-email}|{field_notes}|{field_choice}';
update_option( 'tgnotify_cf7_template', $template );
$action( (string) $second );
verify( array_column( $requests, 'chat_id' ) === ['202','303'] &&
    $requests[0]['text'] === "Excluded form|test@example.com|Sample text\nSecond line|Sample option" &&
    $requests[1]['text'] === $requests[0]['text'], 'real authorized test uses selected form and saved template even when source/whitelist disabled' );
verify( get_option( 'tgnotify_cf7_enabled_forms' ) === (string) $first &&
    get_option( 'tgnotify_cf7_template' ) === $template &&
    $mail_calls === 0 && $submission_calls === 0 && null === WPCF7_Submission::get_instance(), 'test does not modify settings or send real CF7 mail/submission' );
$requests = [];
$action( (string) $missing );
verify( ! $requests, 'deleted form cannot trigger delivery' );
update_option( 'tgnotify_send_async', true );
$action( (string) $second );
verify( ! $requests, 'background synthetic test is not sent inline' );
do_action( C0DX_TGNotify_Queue_Cron::HOOK );
verify( array_column( $requests, 'chat_id' ) === ['202','303'] &&
    $mail_calls === 0 && $submission_calls === 0, 'background synthetic test follows saved delivery and routing' );
echo "CF7 settings checks passed: $checks\n";
