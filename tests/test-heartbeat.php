<?php
declare(strict_types=1);

define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'RATESIGHT_RELEASE_VERSION', '3.16.3-test' );

$options = array(
	'ratesight_auth_mode'      => 'observe_v2',
	'ratesight_webhook_secret' => 'fixture-secret-that-must-never-appear',
	'ratesight_indexnow_key'   => 'fixture-indexnow-key-that-must-never-appear',
);
$autoload    = array();
$requests    = array();
$oid         = '2';
$paired      = false;
$next        = array( 'response' => array( 'code' => 200 ), 'body' => '{"ok":true,"code":"wordpress_heartbeat_accepted"}' );
$throw_remote = false;
$throw_options = false;

function get_option( $key, $default = false ) { global $options; return $options[ $key ] ?? $default; }
function update_option( $key, $value, $autoload_flag = null ) { global $options, $autoload; $options[ $key ] = $value; $autoload[ $key ] = $autoload_flag; return true; }
function delete_option( $key ) { global $options, $deleted; $deleted[] = $key; unset( $options[ $key ] ); return true; }
$deleted = array();
function home_url( $path = '/' ) { return 'https://example.test/'; }
function untrailingslashit( $value ) { return rtrim( $value, '/' ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function apply_filters( $hook, $value ) { return $value; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function wp_remote_get() { throw new RuntimeException( 'unexpected GET' ); }
function wp_remote_post( $url, $args ) {
	global $requests, $next, $throw_remote;
	$requests[] = array( $url, $args );
	if ( $throw_remote ) throw new RuntimeException( 'transport exploded' );
	return $next;
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code']; }
function wp_remote_retrieve_body( $response ) { return $response['body']; }

class WP_REST_Server { const READABLE = 'GET'; }
class WP_REST_Request {}
class WP_REST_Response { public function __construct( public $data, public $status ) {} }
class WP_Error {}
class Ratesight_Options {
	public static function get( string $key ) { global $oid, $throw_options; if ( $throw_options ) throw new RuntimeException( 'options exploded' ); return $key === 'code_id' ? $oid : ''; }
	public static function secret_setting_status( string $key ): array { return array( 'configured' => false ); }
}
class Ratesight_OAuth_Client { public static function is_connected( string $service ) { return false; } }
class Ratesight_GSC_Client { public static function is_locked() { return false; } }
class Ratesight_GBP_Client { public static function is_locked() { return false; } }
class Ratesight_Bing_Client {
	public static function is_connected(): bool { return false; }
	public static function is_locked(): bool { return false; }
}
class Ratesight_Pairing {
	public static function status(): array { return array( 'supported' => true, 'contract' => 'ratesight-wordpress-pairing-v1', 'source' => 'dashboard', 'pairedAt' => '2026-12-01T00:00:00+00:00' ); }
	public static function is_connected(): bool { global $paired; return $paired; }
}

require __DIR__ . '/../includes/class-ratesight-request-auth.php';
require __DIR__ . '/../includes/class-ratesight-webhook-handler.php';
require __DIR__ . '/../includes/class-ratesight-heartbeat.php';
require __DIR__ . '/../includes/class-ratesight-crm-page-queue.php';

$failures = 0;
function check( $condition, $label ) { global $failures; echo ( $condition ? 'ok' : 'FAIL' ) . "     {$label}\n"; if ( ! $condition ) $failures++; }
function allow_next_beat(): void { global $options; $options[ Ratesight_Heartbeat::ATTEMPT_OPTION ] = time() - Ratesight_Heartbeat::MIN_INTERVAL - 1; }
function run_safely(): bool { try { Ratesight_Heartbeat::run(); return true; } catch ( \Throwable $e ) { return false; } }

// Not eligible: nothing is sent and nothing is stored.
Ratesight_Heartbeat::run();
check( count( $requests ) === 0 && ! isset( $options[ Ratesight_Heartbeat::ATTEMPT_OPTION ] ) && ! isset( $options[ Ratesight_Heartbeat::RECEIPT_OPTION ] ), 'a site that is not paired sends nothing and stores nothing' );
$throw_options = true;
check( run_safely() && count( $requests ) === 0 && ! isset( $options[ Ratesight_Heartbeat::ATTEMPT_OPTION ] ) && ! isset( $options[ Ratesight_Heartbeat::RECEIPT_OPTION ] ), 'an exception before the paired check on an unpaired site does not throw and stores no receipt' );
$throw_options = false;
$paired = true;
$oid    = 'not-a-number';
Ratesight_Heartbeat::run();
check( count( $requests ) === 0, 'a paired site without a numeric Ratesight id sends nothing' );
$oid = '2';
$secret = $options['ratesight_webhook_secret'];
$options['ratesight_webhook_secret'] = '';
Ratesight_Heartbeat::run();
check( count( $requests ) === 0, 'a site without the pairing secret sends nothing' );
$options['ratesight_webhook_secret'] = $secret;
check( Ratesight_Heartbeat::admin_line() === '', 'admin line is empty before any report' );

// A dashboard without the route yet: the client is shown nothing.
$accepted_answer = $next;
$next = array( 'response' => array( 'code' => 404 ), 'body' => '<html>Not found</html>' );
Ratesight_Heartbeat::run();
check( count( $requests ) === 1 && $options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['code'] === 'http_404' && $options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['last_accepted_at'] === null && Ratesight_Heartbeat::admin_line() === '', 'admin line stays empty while no report has ever been accepted' );
$next = $accepted_answer;
$requests = array();
unset( $options[ Ratesight_Heartbeat::ATTEMPT_OPTION ], $options[ Ratesight_Heartbeat::RECEIPT_OPTION ] );

// Paired: exactly one signed POST.
$before = time();
Ratesight_Heartbeat::run();
$after = time();
check( count( $requests ) === 1 && $requests[0][0] === 'https://dash.ratesight.com' . Ratesight_Heartbeat::ENDPOINT_ROUTE && Ratesight_Heartbeat::ENDPOINT_ROUTE === '/api/public/wordpress/heartbeats', 'a paired site sends one POST to the dashboard heartbeat route' );
$args = $requests[0][1];
$body = $args['body'];
$sent = json_decode( $body, true );
check( $args['timeout'] === 10 && $args['redirection'] === 0 && $args['headers']['Content-Type'] === 'application/json' && $args['headers']['Accept'] === 'application/json', 'transport matches the publication event call (timeout 10, no redirects, JSON headers)' );
check( is_array( $sent ) && array_keys( $sent ) === array( 'contract', 'oid', 'siteOrigin', 'sentAt', 'status' ), 'body has exactly the contract keys in order' );
check( $sent['contract'] === 'ratesight-wordpress-heartbeat-v1' && $sent['contract'] === Ratesight_Heartbeat::CONTRACT && $sent['oid'] === '2' && $sent['siteOrigin'] === 'https://example.test', 'body carries the contract, oid as a digit string and the site origin' );
$sent_time = strtotime( $sent['sentAt'] );
check( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000Z$/', $sent['sentAt'] ) === 1 && $sent_time >= $before && $sent_time <= $after, 'sentAt is ISO 8601 UTC with milliseconds and is the send time' );
$expected_status = json_decode( json_encode( Ratesight_Webhook_Handler::connection_status_body() ), true );
$route_status    = json_decode( json_encode( ( new Ratesight_Webhook_Handler() )->handle_connection_status( new WP_REST_Request() )->data ), true );
check( $sent['status'] === $expected_status && $sent['status'] === $route_status && $sent['status']['contract'] === 'ratesight-connection-status-v1', 'status equals the exact GET /connection-status body' );
check( str_contains( $body, 'https://example.test"' ) && ! str_contains( $body, '\\/' ), 'body is encoded with unescaped slashes' );
check( strlen( $body ) < 32768, 'body is under 32 KB (' . strlen( $body ) . ' bytes)' );
check( ! str_contains( $body, 'fixture-secret' ) && ! str_contains( $body, 'fixture-indexnow-key' ) && ! preg_match( '/(?:current|previous)_key_id|access_token|refresh_token|email|post_content/i', $body ), 'body carries no secret, key id, personal data or post content' );

// Signature headers are signed_headers over the exact body sent.
$h = $args['headers'];
$canonical = Ratesight_Request_Auth::canonical_request( 'POST', Ratesight_Heartbeat::ENDPOINT_ROUTE, array(), $h['X-Ratesight-Timestamp'], $h['X-Ratesight-Nonce'], hash( 'sha256', $body ) );
check( $h['X-Ratesight-Content-SHA256'] === hash( 'sha256', $body ) && $h['X-Ratesight-Signature'] === Ratesight_Request_Auth::signature( $secret, $canonical ) && $h['X-Ratesight-Key-Id'] === Ratesight_Request_Auth::key_id( $secret ) && $h['X-Ratesight-Auth-Version'] === Ratesight_Request_Auth::VERSION, 'signature headers verify against the exact body, method and route' );
check( ! in_array( $secret, $h, true ), 'the secret itself is never a header value' );

$receipt = $options[ Ratesight_Heartbeat::RECEIPT_OPTION ];
check( $receipt['accepted'] === true && $receipt['http_status'] === 200 && $receipt['code'] === 'wordpress_heartbeat_accepted' && $receipt['attempted_at'] >= $before, 'accepted answer is recorded in the receipt' );
check( $autoload[ Ratesight_Heartbeat::ATTEMPT_OPTION ] === false && $autoload[ Ratesight_Heartbeat::RECEIPT_OPTION ] === false, 'both options are stored with autoload off' );
$accepted_line = Ratesight_Heartbeat::admin_line();
check( $receipt['last_accepted_at'] === $receipt['attempted_at'] && $accepted_line === gmdate( 'M j, Y g:i a', $receipt['attempted_at'] ) . ' UTC', 'admin line shows the accepted check-in time' );

// Throttle.
Ratesight_Heartbeat::run();
Ratesight_Heartbeat::run();
check( count( $requests ) === 1, 'a second and third run inside 50 minutes send nothing' );
$options[ Ratesight_Heartbeat::ATTEMPT_OPTION ] = time() - 2999;
Ratesight_Heartbeat::run();
check( count( $requests ) === 1, 'a run 2999 seconds after the last attempt sends nothing' );
allow_next_beat();
Ratesight_Heartbeat::run();
check( count( $requests ) === 2, 'a run after 50 minutes sends again' );

// 404 from an older dashboard without the route.
allow_next_beat();
$earlier_accept = time() - 7200;
$options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['last_accepted_at'] = $earlier_accept;
$next = array( 'response' => array( 'code' => 404 ), 'body' => '<html>Not found</html>' );
check( run_safely() && count( $requests ) === 3, '404 does not throw' );
$receipt = $options[ Ratesight_Heartbeat::RECEIPT_OPTION ];
check( $receipt['accepted'] === false && $receipt['http_status'] === 404 && $receipt['code'] === 'http_404', '404 is recorded as http_404 and nothing else happens' );
Ratesight_Heartbeat::run();
check( count( $requests ) === 3, 'a failed report is not retried inside the window' );
check( $receipt['last_accepted_at'] === $earlier_accept && $receipt['attempted_at'] > $earlier_accept && Ratesight_Heartbeat::admin_line() === gmdate( 'M j, Y g:i a', $earlier_accept ) . ' UTC', 'after a failure the admin line still shows the last accepted time and no failure' );

// Other non-accepted answers.
allow_next_beat();
$next = array( 'response' => array( 'code' => 401 ), 'body' => '{"ok":false,"code":"wordpress_heartbeat_signature_invalid"}' );
check( run_safely() && $options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['accepted'] === false && $options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['code'] === 'wordpress_heartbeat_signature_invalid' && $options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['http_status'] === 401, 'a typed refusal is recorded with its code' );
allow_next_beat();
$next = array( 'response' => array( 'code' => 200 ), 'body' => '{"ok":true,"code":"something_else"}' );
check( run_safely() && $options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['accepted'] === false, 'HTTP 200 without the accepted code is not accepted' );
allow_next_beat();
$next = array( 'response' => array( 'code' => 500 ), 'body' => '{"code":["not","a","string"]}' );
check( run_safely() && $options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['code'] === 'http_500', 'a malformed answer is recorded by HTTP status' );

// Network error and a throwing transport.
allow_next_beat();
$next = new WP_Error();
check( run_safely() && $options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['code'] === 'network_error' && $options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['http_status'] === null && $options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['accepted'] === false, 'a network error does not throw and is recorded' );
allow_next_beat();
$throw_remote = true;
check( run_safely() && $options[ Ratesight_Heartbeat::RECEIPT_OPTION ]['code'] === 'internal_error', 'an exception inside the send is caught and recorded' );
$throw_remote = false;
$count = count( $requests );
Ratesight_Heartbeat::run();
check( count( $requests ) === $count, 'a thrown send still counts as the attempt for its window' );

// CRM pages waiting: read from an accepted answer only; the request itself is unchanged.
$waiting_option = Ratesight_CRM_Page_Queue::WAITING_OPTION;
check( ! array_key_exists( $waiting_option, $options ) && ! array_key_exists( $waiting_option, $autoload ) && ! in_array( $waiting_option, $deleted, true ), 'accepted answers without a waiting count never wrote or deleted the count' );
allow_next_beat();
$next = array( 'response' => array( 'code' => 200 ), 'body' => '{"ok":true,"code":"wordpress_heartbeat_accepted","crmPagesWaiting":3}' );
Ratesight_Heartbeat::run();
$sent_with_count = json_decode( end( $requests )[1]['body'], true );
check( ( $options[ $waiting_option ] ?? null ) === 3 && $autoload[ $waiting_option ] === false, 'an accepted answer with crmPagesWaiting stores the count, autoload off' );
check( array_keys( $sent_with_count ) === array( 'contract', 'oid', 'siteOrigin', 'sentAt', 'status' ) && end( $requests )[0] === 'https://dash.ratesight.com/api/public/wordpress/heartbeats', 'the heartbeat request keeps exactly its fields and its address' );
check( ( $sent_with_count['status']['crmPages'] ?? null ) === array( 'waiting' => 0, 'open' => 0, 'lastRunAt' => null, 'lastCode' => null ), 'the status report carries the queue state: counts, time and code only' );
allow_next_beat();
$next = array( 'response' => array( 'code' => 403 ), 'body' => '{"ok":false,"code":"refused","crmPagesWaiting":9}' );
Ratesight_Heartbeat::run();
check( $options[ $waiting_option ] === 3, 'an answer that was not accepted changes nothing about the count' );
allow_next_beat();
$next = array( 'response' => array( 'code' => 200 ), 'body' => '{"ok":true,"code":"wordpress_heartbeat_accepted","crmPagesWaiting":"7"}' );
Ratesight_Heartbeat::run();
check( ! array_key_exists( $waiting_option, $options ), 'a count that is not a whole number means nothing waits' );
$options[ $waiting_option ] = 4;
allow_next_beat();
$next = $accepted_answer;
Ratesight_Heartbeat::run();
check( ! array_key_exists( $waiting_option, $options ), 'an accepted answer without the field means nothing waits' );

// Registrations, read from source.
$root   = dirname( __DIR__ );
$wiring = file_get_contents( $root . '/includes/class-ratesight.php' );
preg_match( "/add_action\(\s*'ratesight_retry_pending',\s*array\(\s*'Ratesight_Publication_Events',\s*'drain'\s*\),\s*(\d+)\s*\)/", $wiring, $drain );
preg_match( "/add_action\(\s*'ratesight_retry_pending',\s*array\(\s*'Ratesight_Heartbeat',\s*'run'\s*\),\s*(\d+)\s*\)/", $wiring, $beat );
check( isset( $drain[1], $beat[1] ) && (int) $beat[1] > (int) $drain[1] && strpos( $wiring, "'Ratesight_Heartbeat'" ) > strpos( $wiring, "'Ratesight_Publication_Events', 'drain'" ), 'heartbeat runs on the existing hourly hook after the publication drain' );
$sources = '';
foreach ( array( 'ratesight.php', 'includes/class-ratesight.php', 'includes/class-ratesight-activator.php', 'includes/class-ratesight-heartbeat.php' ) as $file ) $sources .= file_get_contents( $root . '/' . $file );
check( ! preg_match( '/wp_schedule_(?:single_)?event\([^)]*heartbeat/i', $sources ) && ! str_contains( file_get_contents( $root . '/includes/class-ratesight-heartbeat.php' ), 'register_rest_route' ), 'no new cron schedule and no REST route' );
check( str_contains( file_get_contents( $root . '/ratesight.php' ), "'includes/class-ratesight-heartbeat.php'," ), 'the class file is loaded by the plugin' );
$handler = file_get_contents( $root . '/includes/class-ratesight-webhook-handler.php' );
check( (bool) preg_match( "/'heartbeat'\\s+=> array\\( 'supported' => true, 'contract' => Ratesight_Heartbeat::CONTRACT \\),/", substr( $handler, strpos( $handler, 'public function handle_capabilities' ) ) ), 'capabilities report heartbeat support with its contract' );
require __DIR__ . '/../includes/class-ratesight-installation.php';
$state = Ratesight_Installation::shared_state_inventory();
check( in_array( Ratesight_Heartbeat::ATTEMPT_OPTION, $state['options'], true ) && in_array( Ratesight_Heartbeat::RECEIPT_OPTION, $state['options'], true ), 'both options are in the shared-state inventory that uninstall deletes' );
$card = file_get_contents( $root . '/admin/partials/tab-connections-dashboard.php' );
check( str_contains( $card, 'Last check-in with Ratesight:' ) && strpos( $card, "if ( '' !== \$ratesight_last_check_in ) :" ) !== false && strpos( $card, "if ( '' !== \$ratesight_last_check_in ) :" ) < strpos( $card, 'Last check-in with Ratesight:' ) && ! str_contains( $card, 'not confirmed' ), 'connection card renders the check-in line only once one was accepted' );

// Route separation test: the dashboard paths this site posts to are never routes this site serves.
$outbound_paths = array( '/api/public/wordpress/heartbeats', '/api/public/wordpress/publication-events' );
check( Ratesight_Heartbeat::ENDPOINT_ROUTE === '/api/public/wordpress/heartbeats', 'the heartbeat signed route constant is exactly /api/public/wordpress/heartbeats' );
$policy_problems = array();
foreach ( array_keys( Ratesight_Request_Auth::ROUTE_POLICIES ) as $policy_route ) {
	if ( ! preg_match( '#^[A-Z]+ /ratesight/v1/[a-z0-9\-]+(?:/[a-z0-9\-]+)*$#', $policy_route ) || str_contains( $policy_route, 'api/public' ) || str_contains( $policy_route, 'heartbeat' ) || str_contains( $policy_route, 'publication-event' ) ) $policy_problems[] = $policy_route;
}
check( count( Ratesight_Request_Auth::ROUTE_POLICIES ) > 0 && $policy_problems === array(), 'every route this site serves is under /ratesight/v1 and none is a dashboard path' );
$registrations = 0;
$route_problems = array();
$plugin_files   = array( $root . '/ratesight.php', $root . '/uninstall.php' );
foreach ( array( 'includes', 'admin', 'public' ) as $directory ) {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $directory, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( $file->isFile() && $file->getExtension() === 'php' ) $plugin_files[] = $file->getPathname();
	}
}
foreach ( $plugin_files as $plugin_file ) {
	$source = file_get_contents( $plugin_file );
	if ( ! preg_match_all( '/register_rest_route\(\s*([^,]+),\s*([^,]+),/', $source, $calls, PREG_SET_ORDER ) ) continue;
	foreach ( $outbound_paths as $outbound_path ) {
		if ( str_contains( $source, $outbound_path ) ) $route_problems[] = basename( $plugin_file ) . ' registers routes and names ' . $outbound_path;
	}
	foreach ( $calls as $call ) {
		$registrations++;
		$resolved = array();
		foreach ( array( trim( $call[1] ), trim( $call[2] ) ) as $argument ) {
			if ( preg_match( '/^\'([^\']*)\'$/', $argument, $literal ) ) {
				$resolved[] = $literal[1];
			} elseif ( preg_match( '/^self::([A-Z_]+)$/', $argument, $constant ) && preg_match( '/const\s+' . $constant[1] . '\s*=\s*\'([^\']*)\'\s*;/', $source, $value ) ) {
				$resolved[] = $value[1];
			} else {
				$resolved[] = null;
			}
		}
		if ( $resolved[0] !== 'ratesight/v1' || ! is_string( $resolved[1] ) || ! preg_match( '#^/[a-z0-9\-]+(?:/[a-z0-9\-]+)*$#', $resolved[1] ) || str_contains( $resolved[1], 'heartbeat' ) || str_contains( $resolved[1], 'publication-event' ) ) {
			$route_problems[] = basename( $plugin_file ) . ': ' . trim( $call[1] ) . ' ' . trim( $call[2] );
		}
	}
}
check( $registrations >= 20 && $route_problems === array(), 'no registered REST route is or contains a dashboard heartbeat or publication-event path (' . $registrations . ' registrations read)' . ( $route_problems ? ': ' . implode( '; ', $route_problems ) : '' ) );
foreach ( array( 'includes/class-ratesight-heartbeat.php', 'includes/class-ratesight-publication-events.php' ) as $sender_file ) {
	check( ! str_contains( file_get_contents( $root . '/' . $sender_file ), 'register_rest_route' ), basename( $sender_file ) . ' registers no route' );
}

echo $failures ? "FAIL — {$failures} heartbeat checks\n" : "ALL HEARTBEAT CHECKS PASSED\n";
exit( $failures ? 1 : 0 );
