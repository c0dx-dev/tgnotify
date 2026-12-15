<?php
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$real_wp = in_array( '--wordpress', $argv, true );
if ( $real_wp ) {
    if ( getenv( 'TGNOTIFY_DB_TEST' ) !== '1' ) { exit( 1 ); }
    require getenv( 'TGNOTIFY_WP_ROOT' ) . '/wp-load.php';
} else {
    define( 'ABSPATH', __DIR__ . '/' );
    class WP_Error {
        public function __construct( public string $code, public string $message ) {}
    }
    function is_wp_error( $r ) { return $r instanceof WP_Error; }
    function wp_remote_post( $url, $args ) { return fixture_http( $args, $url ); }
    function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? ''; }
    function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
    function wp_remote_retrieve_header( $r, $name ) { return $r['headers'][strtolower( $name )] ?? ''; }
}
$plugin_dir = getenv( 'TGNOTIFY_TEST_PLUGIN_DIR' ) ?: __DIR__ . '/../tgnotify';
require $plugin_dir . '/includes/telegram-transport.php';

$checks = 0;
$requests = [];
$fixture = null;
function fixture_http( $args, $url ) {
    global $requests, $fixture;
    $requests[] = [ $url, $args ];
    if ( $fixture instanceof Throwable ) { throw $fixture; }
    return $fixture;
}
if ( $real_wp ) {
    add_filter( 'pre_http_request', static fn( $pre, $args, $url ) => fixture_http( $args, $url ), PHP_INT_MAX, 3 );
}
function verify( bool $ok, string $label ): void {
    global $checks;
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    ++$checks;
}
function response( $code, $body, array $headers = [] ): array {
    return [ 'response' => [ 'code' => $code, 'message' => 'Synthetic' ], 'body' => $body, 'headers' => $headers ];
}
function api_error( int $http, int $api, array $parameters = [], array $headers = [] ): array {
    return response( $http, json_encode( [ 'ok' => false, 'error_code' => $api,
        'description' => 'SECRET-FIXTURE 123456:FakeSecret customer@example.test', 'parameters' => $parameters ] ), $headers );
}
function send( $reply, string $token = '123456:FakeSecret', string $chat = '-1001234567890',
    string $text = 'Тест 😀 customer@example.test', string $parse = 'HTML' ): array {
    global $fixture;
    $fixture = $reply;
    return C0DX_TGNotify_Telegram_Transport::send( $token, $chat, $text, $parse );
}
function check_result( array $result, string $outcome, string $reason, ?int $http, ?int $api, ?int $retry = null ): void {
    $expected = [ 'outcome' => $outcome, 'reason' => $reason, 'http_status' => $http,
        'api_code' => $api, 'retry_after' => $retry, 'timestamp' => $result['timestamp'] ?? null ];
    verify( $result === $expected, 'result contract: ' . $reason );
    verify( is_int( $result['timestamp'] ) && abs( time() - $result['timestamp'] ) <= 5, 'timestamp' );
    verify( ! preg_match( '/SECRET-FIXTURE|FakeSecret|customer@example\.test|1001234567890/', json_encode( $result ) ), 'no response/request secrets in result' );
}
$success = response( 200, '{"ok":true,"result":{"message_id":123,"text":"SECRET-FIXTURE"}}' );
check_result( send( $success ), 'delivered', 'accepted', 200, null );
verify( count( $requests ) === 1, 'one HTTP call' );
[$url, $args] = $requests[0];
verify( $url === 'https://api.telegram.org/bot123456%3AFakeSecret/sendMessage', 'fixed endpoint' );
verify( $args['timeout'] === 15 && $args['blocking'] === true && $args['redirection'] === 0 && $args['sslverify'] === true, 'HTTP policy' );
verify( $args['limit_response_size'] === 262144, 'bounded response size' );
verify( json_decode( $args['body'], true ) === [ 'chat_id' => '-1001234567890', 'text' => 'Тест 😀 customer@example.test',
    'parse_mode' => 'HTML', 'link_preview_options' => [ 'is_disabled' => true ] ], 'request snapshot' );
verify( $args['headers']['Content-Type'] === 'application/json; charset=utf-8', 'JSON content type' );
check_result( send( response( 200, '{"ok":true,"result":{"message_id":0}}' ), '123456:FakeSecret', '@sample_channel', 'Sample', 'MarkdownV2' ),
    'delivered', 'accepted', 200, null );
verify( json_decode( $requests[1][1]['body'], true )['parse_mode'] === 'MarkdownV2', 'MarkdownV2 retained' );

foreach ( [
    [ response( 200, '{"ok":true}' ), 'unknown', 'malformed_response', 200, null ],
    [ response( 200, '{"ok":1,"result":{"message_id":123}}' ), 'unknown', 'malformed_response', 200, null ],
    [ response( 200, '{"ok":"true","result":{"message_id":123}}' ), 'unknown', 'malformed_response', 200, null ],
    [ response( 200, '{"ok":true,"result":{"message_id":"123"}}' ), 'unknown', 'malformed_response', 200, null ],
    [ response( 200, '{"ok":true,"result":{"message_id":-1}}' ), 'unknown', 'malformed_response', 200, null ],
    [ response( 200, '{"ok":false}' ), 'unknown', 'malformed_response', 200, null ],
    [ response( 200, '{"ok":false,"error_code":true}' ), 'unknown', 'malformed_response', 200, null ],
    [ response( 200, 'SECRET-FIXTURE' ), 'unknown', 'malformed_response', 200, null ],
    [ response( 200, str_repeat( 'x', 262145 ) ), 'unknown', 'malformed_response', 200, null ],
    [ response( 201, $success['body'] ), 'unknown', 'unexpected_response', 201, null ],
    [ response( 302, $success['body'], ['location' => 'https://example.test/SECRET-FIXTURE'] ), 'unknown', 'unexpected_response', 302, null ],
    [ response( 403, $success['body'] ), 'permanent', 'forbidden', 403, null ],
    [ response( 'bogus', $success['body'] ), 'unknown', 'malformed_response', null, null ],
    [ api_error( 400, 400 ), 'permanent', 'bad_request', 400, 400 ],
    [ api_error( 401, 401 ), 'permanent', 'unauthorized', 401, 401 ],
    [ api_error( 403, 403 ), 'permanent', 'forbidden', 403, 403 ],
    [ api_error( 404, 404 ), 'permanent', 'not_found', 404, 404 ],
    [ api_error( 409, 409 ), 'permanent', 'client_error', 409, 409 ],
    [ api_error( 200, 400 ), 'permanent', 'bad_request', 200, 400 ],
    [ response( 408, '' ), 'unknown', 'request_timeout', 408, null ],
    [ response( 500, 'SECRET-FIXTURE' ), 'retryable', 'server_error', 500, null ],
    [ api_error( 200, 503 ), 'retryable', 'server_error', 200, 503 ],
    [ new WP_Error( 'http_request_failed', 'timeout SECRET-FIXTURE 123456:FakeSecret' ), 'unknown', 'transport_error', null, null ],
    [ new RuntimeException( 'SECRET-FIXTURE 123456:FakeSecret' ), 'unknown', 'transport_exception', null, null ],
] as [$reply, $outcome, $reason, $http, $api] ) {
    $before = count( $requests );
    check_result( send( $reply ), $outcome, $reason, $http, $api );
    verify( count( $requests ) === $before + 1, 'no internal retry' );
}

foreach ( [
    [ api_error( 429, 429, ['retry_after' => 45] ), 429, 429, 45 ],
    [ api_error( 200, 429, ['retry_after' => 80], ['retry-after' => '90'] ), 200, 429, 90 ],
    [ api_error( 429, 429, ['retry_after' => 90], ['retry-after' => '45'] ), 429, 429, 90 ],
    [ response( 429, 'bad body', ['retry-after' => '120'] ), 429, null, 120 ],
    [ response( 429, 'bad body', ['retry-after' => ['30', '75', 'invalid']] ), 429, null, 75 ],
    [ api_error( 429, 429, ['retry_after' => -5], ['retry-after' => 'SECRET-FIXTURE'] ), 429, 429, null ],
    [ api_error( 429, 429, ['retry_after' => true] ), 429, 429, null ],
    [ api_error( 429, 429, ['retry_after' => 1.5] ), 429, 429, null ],
    [ api_error( 429, 429, ['retry_after' => 0] ), 429, 429, 0 ],
    [ response( 429, '', ['retry-after' => '999999999999999999999999'] ), 429, null, 2147483647 ],
    [ response( 429, '{"ok":false,"error_code":429,"parameters":{"retry_after":999999999999999999999999}}' ), 429, 429, 2147483647 ],
    [ response( 429, '', ['retry-after' => 'Wed, 99 Dec 2026 12:00:00 GMT'] ), 429, null, null ],
] as [$reply, $http, $api, $delay] ) {
    check_result( send( $reply ), 'retryable', 'rate_limited', $http, $api, $delay );
}
$target = time() + 120;
$r = send( response( 429, '', ['retry-after' => gmdate( 'D, d M Y H:i:s', $target ) . ' GMT'] ) );
check_result( $r, 'retryable', 'rate_limited', 429, null, $target - $r['timestamp'] );
check_result( send( response( 429, '', ['retry-after' => 'Thu, 01 Jan 1970 00:00:00 GMT'] ) ), 'retryable', 'rate_limited', 429, null, 0 );
check_result( send( response( 503, '', ['retry-after' => '180'] ) ), 'retryable', 'server_error', 503, null, 180 );

$before = count( $requests );
check_result( send( $success, '' ), 'permanent', 'invalid_token', null, null );
check_result( send( $success, '123456:FakeSecret/extra' ), 'permanent', 'invalid_token', null, null );
check_result( send( $success, '123456:FakeSecret', 'bad' ), 'permanent', 'invalid_recipient', null, null );
check_result( send( $success, '123456:FakeSecret', '101', '' ), 'permanent', 'invalid_message', null, null );
check_result( send( $success, '123456:FakeSecret', '101', 'Sample', 'invalid' ), 'permanent', 'invalid_message', null, null );
check_result( send( $success, '123456:FakeSecret', '101', "\xFF" ), 'permanent', 'invalid_message', null, null );
verify( count( $requests ) === $before, 'invalid configuration never sends HTTP' );
foreach ( [
    [ str_repeat( 'я', 4096 ), 'HTML' ],
    [ str_repeat( '😀', 4096 ), 'HTML' ],
    [ '<b>' . str_repeat( '&amp;', 4096 ) . '</b>', 'HTML' ],
    [ '*' . str_repeat( '\\!', 4096 ) . '*', 'MarkdownV2' ],
    [ '[x](https://example.test/' . str_repeat( 'a', 5000 ) . ')', 'MarkdownV2' ],
] as [$message, $mode] ) {
    check_result( send( $success, '123456:FakeSecret', '101', $message, $mode ), 'delivered', 'accepted', 200, null );
}
$before = count( $requests );
foreach ( [
    [ str_repeat( 'a', 4097 ), 'HTML' ],
    [ '<b>' . str_repeat( 'я', 4097 ) . '</b>', 'HTML' ],
    [ str_repeat( '😀', 4097 ), 'HTML' ],
    [ '*' . str_repeat( '\\!', 4097 ) . '*', 'MarkdownV2' ],
] as [$message, $mode] ) {
    check_result( send( $success, '123456:FakeSecret', '101', $message, $mode ), 'permanent', 'message_too_long', null, null );
}
check_result( send( $success, '123456:FakeSecret', '101', '<b></b>' ), 'permanent', 'invalid_message', null, null );
verify( count( $requests ) === $before, 'provably oversized or empty formatted text never reaches HTTP' );
$api_limit = response( 400, '{"ok":false,"error_code":400,"description":"Bad Request: message is too long"}' );
check_result( send( $api_limit, '123456:FakeSecret', '101', '[label](https://example.test/)' , 'MarkdownV2' ), 'permanent', 'message_too_long', 400, 400 );
verify( count( $requests ) === $before + 1, 'API length refusal is terminal without internal retry' );
echo 'Transport checks passed: ' . $checks . ( $real_wp ? ' (WordPress HTTP API)' : ' (isolated)' ) . "\n";
