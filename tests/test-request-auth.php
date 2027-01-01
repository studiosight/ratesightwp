<?php
define( 'ABSPATH', sys_get_temp_dir() . '/' );

class WP_Error {
	private string $code;
	public function __construct( string $code ) { $this->code = $code; }
	public function get_error_code(): string { return $this->code; }
}

$options = array();
$nonce_dir = sys_get_temp_dir() . '/ratesight-auth-test-' . getmypid();
mkdir( $nonce_dir );
function get_option( $name, $default = false ) { global $options; return $options[ $name ] ?? $default; }
function update_option( $name, $value ) { global $options; $options[ $name ] = $value; return true; }
function delete_option( $name ) { global $options; unset( $options[ $name ] ); return true; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_option( $name, $value ) {
	global $nonce_dir;
	$path = $nonce_dir . '/' . preg_replace( '/[^a-z0-9_-]/i', '_', $name );
	$handle = @fopen( $path, 'x' );
	if ( ! $handle ) return false;
	fwrite( $handle, (string) $value );
	fclose( $handle );
	return true;
}

class Auth_Request {
	public function __construct( public string $method, public string $route, public array $query, public string $body, public array $headers, public ?string $raw_query = null ) {}
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
	public function get_query_params() { return $this->query; }
	public function get_query_string() {
		if ( $this->raw_query !== null ) return $this->raw_query;
		$pairs = array();
		foreach ( $this->query as $key => $value ) foreach ( is_array( $value ) ? $value : array( $value ) as $item ) $pairs[] = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $item );
		return implode( '&', $pairs );
	}
	public function get_body() { return $this->body; }
	public function get_header( $name ) { return $this->headers[ strtolower( str_replace( '_', '-', $name ) ) ] ?? ''; }
}

require __DIR__ . '/../includes/class-ratesight-request-auth.php';
require __DIR__ . '/../includes/class-ratesight-crm-publish.php';
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';

$failures = 0;
$checks = 0;
function check_auth_case( string $name, bool $ok ): void {
	global $failures, $checks;
	$checks++;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}
function error_code( $result ): string { return $result instanceof WP_Error ? $result->get_error_code() : ''; }
function signed_request( string $secret, array $overrides = array() ): Auth_Request {
	$method = $overrides['method'] ?? 'POST';
	$route = $overrides['route'] ?? '/ratesight/v1/update-page';
	$query = $overrides['query'] ?? array( 'tag' => array( 'red', 'blue' ), 'space' => 'hello world', 'a' => 'first' );
	$body = $overrides['body'] ?? '{"url":"https://example.com/services/","meta_title":"Fixture Title"}';
	$timestamp = (string) ( $overrides['timestamp'] ?? time() );
	$nonce = $overrides['nonce'] ?? rtrim( strtr( base64_encode( random_bytes( 16 ) ), '+/', '-_' ), '=' );
	$digest = hash( 'sha256', $body );
	$key_id = $overrides['key_id'] ?? Ratesight_Request_Auth::key_id( $secret );
	$canonical = Ratesight_Request_Auth::canonical_request( $method, $route, $query, $timestamp, $nonce, $digest );
	$signature = $overrides['signature'] ?? Ratesight_Request_Auth::signature( $secret, $canonical );
	return new Auth_Request( $method, $route, $query, $body, array(
		'x-ratesight-auth-version' => Ratesight_Request_Auth::VERSION,
		'x-ratesight-key-id' => $key_id,
		'x-ratesight-timestamp' => $timestamp,
		'x-ratesight-nonce' => $nonce,
		'x-ratesight-content-sha256' => $overrides['digest'] ?? $digest,
		'x-ratesight-signature' => $signature,
	), $overrides['raw_query'] ?? null );
}
function legacy_request( string $secret, string $body = '{}', bool $signed = true ): Auth_Request {
	return new Auth_Request( 'POST', '/ratesight/v1/update-page', array(), $body, $signed
		? array( 'x-ratesight-signature' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ) )
		: array()
	);
}

$fixture = json_decode( file_get_contents( __DIR__ . '/fixtures/rs-hmac-v2.json' ), true );
$canonical = Ratesight_Request_Auth::canonical_request( $fixture['method'], $fixture['route'], $fixture['query'], $fixture['timestamp'], $fixture['nonce'], $fixture['bodyDigest'] );
check_auth_case( 'golden canonical query', Ratesight_Request_Auth::canonical_query( $fixture['query'] ) === $fixture['canonicalQuery'] );
check_auth_case( 'golden body digest', hash( 'sha256', $fixture['body'] ) === $fixture['bodyDigest'] );
check_auth_case( 'golden key id', Ratesight_Request_Auth::key_id( $fixture['secret'] ) === $fixture['keyId'] );
check_auth_case( 'golden canonical bytes', $canonical === $fixture['canonical'] );
check_auth_case( 'golden signature', Ratesight_Request_Auth::signature( $fixture['secret'], $canonical ) === $fixture['signature'] );
check_auth_case( 'raw repeated query keys preserve every value', Ratesight_Request_Auth::canonical_query_from_raw( 'tag=red&tag=blue&a=first' ) === 'a=first&tag=blue&tag=red' );
parse_str( 'tag=red&tag=blue&a=first', $collapsed_query );
check_auth_case( 'raw canonicalization avoids PHP parser value collapse', $collapsed_query['tag'] === 'blue' && Ratesight_Request_Auth::canonical_query_from_raw( 'tag=red&tag=blue&a=first' ) !== Ratesight_Request_Auth::canonical_query( $collapsed_query ) );
check_auth_case( 'bracket query grammar rejected', error_code( Ratesight_Request_Auth::canonical_query_from_raw( 'tag%5B%5D=red' ) ) === 'rs_query_grammar_unsupported' );
check_auth_case( 'plain-permalink transport route is excluded after matched route binding', Ratesight_Request_Auth::canonical_query_from_raw( 'rest_route=%2Fratesight%2Fv1%2Fauth-self-test', '/ratesight/v1/auth-self-test' ) === '' );
check_auth_case( 'arbitrary and repeated query values remain bound beside plain-permalink transport', Ratesight_Request_Auth::canonical_query_from_raw( 'rest_route=%2Fratesight%2Fv1%2Fupdate-page&tag=red&tag=blue', '/ratesight/v1/update-page' ) === 'tag=blue&tag=red' );
check_auth_case( 'only one matching transport pair is excluded and mismatched rest_route remains bound', Ratesight_Request_Auth::canonical_query_from_raw( 'rest_route=%2Fratesight%2Fv1%2Fupdate-page&rest_route=%2Fother', '/ratesight/v1/update-page' ) === 'rest_route=%2Fother' );

unset( $options['ratesight_auth_mode'], $options['ratesight_auth_ever_enforced'] );
check_auth_case( 'upgrade with no mode remains legacy compatible', Ratesight_Request_Auth::mode() === 'legacy' );
$options['ratesight_auth_mode'] = 'typo_v2';
check_auth_case( 'invalid mode fails safe to enforce', Ratesight_Request_Auth::mode() === 'enforce_v2' );
unset( $options['ratesight_auth_mode'] );
$options['ratesight_auth_ever_enforced'] = true;
check_auth_case( 'missing mode after enforcement cannot silently downgrade', Ratesight_Request_Auth::mode() === 'enforce_v2' );
$options['ratesight_auth_mode'] = 'legacy';
check_auth_case( 'stored legacy after enforcement cannot silently downgrade', Ratesight_Request_Auth::mode() === 'enforce_v2' );
check_auth_case( 'explicit rollback to observe remains available', Ratesight_Request_Auth::set_mode( 'observe_v2' ) === true && Ratesight_Request_Auth::mode() === 'observe_v2' );
check_auth_case( 'explicit legacy downgrade remains blocked', error_code( Ratesight_Request_Auth::set_mode( 'legacy' ) ) === 'rs_auth_mode_downgrade_blocked' );
unset( $options['ratesight_auth_ever_enforced'] );
check_auth_case( 'new install can enter observe mode', Ratesight_Request_Auth::set_mode( 'observe_v2' ) === true );
unset( $options['ratesight_webhook_secret'], $options['ratesight_auth_v2_readiness'] );
check_auth_case( 'enforcement refuses without a primary secret', error_code( Ratesight_Request_Auth::set_mode( 'enforce_v2' ) ) === 'rs_auth_enforce_secret_required' );
$options['ratesight_webhook_secret'] = $fixture['secret'];
$options['ratesight_auth_v2_readiness'] = array();
check_auth_case( 'enforcement refuses missing readiness proof', error_code( Ratesight_Request_Auth::set_mode( 'enforce_v2' ) ) === 'rs_auth_enforce_readiness_required' );
$options['ratesight_auth_v2_readiness'] = array( 'key_id' => Ratesight_Request_Auth::key_id( 'wrong-secret' ), 'completed_at' => time() );
check_auth_case( 'enforcement refuses readiness for the wrong key', error_code( Ratesight_Request_Auth::set_mode( 'enforce_v2' ) ) === 'rs_auth_enforce_readiness_required' );
$options['ratesight_auth_v2_readiness'] = array( 'key_id' => $fixture['keyId'], 'completed_at' => time() - Ratesight_Request_Auth::READINESS_TTL - 1 );
check_auth_case( 'enforcement refuses stale readiness proof', error_code( Ratesight_Request_Auth::set_mode( 'enforce_v2' ) ) === 'rs_auth_enforce_readiness_required' );
unset( $options['ratesight_auth_v2_readiness'] );
$options['ratesight_auth_mode'] = 'legacy';
$legacy_self_test = signed_request( $fixture['secret'], array( 'method' => 'GET', 'route' => '/ratesight/v1/auth-self-test', 'query' => array(), 'body' => '' ) );
check_auth_case( 'signed self-test cannot establish readiness outside observe or enforce', Ratesight_Request_Auth::authorize_read( $legacy_self_test ) === true && error_code( Ratesight_Request_Auth::handle_self_test( $legacy_self_test ) ) === 'rs_auth_readiness_mode_required' && empty( $options['ratesight_auth_v2_readiness'] ) );
$options['ratesight_auth_mode'] = 'observe_v2';
$options['ratesight_webhook_secret_previous'] = $fixture['previousSecret'];
$options['ratesight_webhook_secret_previous_expires'] = time() + 60;
$previous_self_test = signed_request( $fixture['previousSecret'], array( 'method' => 'GET', 'route' => '/ratesight/v1/auth-self-test', 'query' => array(), 'body' => '' ) );
check_auth_case( 'previous-key self-test cannot establish current readiness', Ratesight_Request_Auth::authorize_read( $previous_self_test ) === true && error_code( Ratesight_Request_Auth::handle_self_test( $previous_self_test ) ) === 'rs_auth_readiness_not_verified' && empty( $options['ratesight_auth_v2_readiness'] ) );
unset( $options['ratesight_webhook_secret_previous'], $options['ratesight_webhook_secret_previous_expires'] );
$ordinary_request = signed_request( $fixture['secret'] );
check_auth_case( 'ordinary verifier acceptance does not record operational readiness', Ratesight_Request_Auth::authorize_read( $ordinary_request ) === true && empty( $options['ratesight_auth_v2_readiness'] ) );
$forged_self_test = signed_request( $fixture['secret'], array( 'method' => 'GET', 'route' => '/ratesight/v1/auth-self-test', 'query' => array(), 'body' => '' ) );
check_auth_case( 'self-test handler cannot be called without prior verifier acceptance', error_code( Ratesight_Request_Auth::handle_self_test( $forged_self_test ) ) === 'rs_auth_readiness_not_verified' );
$readiness_headers = array_change_key_case( Ratesight_Request_Auth::signed_headers( $fixture['secret'], 'GET', '/ratesight/v1/auth-self-test' ), CASE_LOWER );
$readiness_request = new Auth_Request( 'GET', '/ratesight/v1/auth-self-test', array(), '', $readiness_headers, 'rest_route=%2Fratesight%2Fv1%2Fauth-self-test' );
check_auth_case( 'plain-permalink admin self-test passes verifier without recording readiness', Ratesight_Request_Auth::authorize_read( $readiness_request ) === true && empty( $options['ratesight_auth_v2_readiness'] ) );
check_auth_case( 'successful signed self-test handler records readiness', Ratesight_Request_Auth::handle_self_test( $readiness_request )['readiness'] === true && ( $options['ratesight_auth_v2_readiness']['key_id'] ?? '' ) === $fixture['keyId'] );
check_auth_case( 'self-test candidate is single use', error_code( Ratesight_Request_Auth::handle_self_test( $readiness_request ) ) === 'rs_auth_readiness_not_verified' );
check_auth_case( 'capabilities expose sanitized current readiness', Ratesight_Request_Auth::capability_auth()['readiness_current'] === true && Ratesight_Request_Auth::capability_auth()['readiness_expires'] !== null );
check_auth_case( 'current readiness permits enforce and latches', Ratesight_Request_Auth::set_mode( 'enforce_v2' ) === true && ! empty( $options['ratesight_auth_ever_enforced'] ) );
check_auth_case( 'enforced mode can roll back only to observe', Ratesight_Request_Auth::set_mode( 'observe_v2' ) === true && error_code( Ratesight_Request_Auth::set_mode( 'legacy' ) ) === 'rs_auth_mode_downgrade_blocked' );
check_auth_case( 'fresh proof permits re-enforcement after observe rollback', Ratesight_Request_Auth::set_mode( 'enforce_v2' ) === true );
check_auth_case( 'unknown transition is rejected', error_code( Ratesight_Request_Auth::set_mode( 'corrupt' ) ) === 'rs_auth_mode_invalid' );
$admin_source = file_get_contents( __DIR__ . '/../admin/class-ratesight-admin.php' );
check_auth_case( 'admin transition input cannot submit readiness proof', strpos( $admin_source, "_POST['readiness" ) === false && strpos( $admin_source, 'ratesight_auth_v2_readiness' ) === false );
check_auth_case( 'admin self-test signs server-side GET without creating content', strpos( $admin_source, "signed_headers( \$secret, 'GET', \$route )" ) !== false && strpos( $admin_source, 'wp_remote_get( $endpoint' ) !== false && strpos( $admin_source, "'[Ratesight Test] '" ) === false );
check_auth_case( 'admin self-test response never exposes the secret', strpos( $admin_source, "'secret' => \$secret" ) === false );

$valid = signed_request( $fixture['secret'] );
check_auth_case( 'valid v2 accepted', Ratesight_Request_Auth::authorize_mutation( $valid ) === true );
// 3.15.1: one decision per request object. WordPress re-runs the permission callback for every
// handler of the matched route (rest_send_allow_header); the repeat must not be judged as a replay.
$last_row_before_repeat = $options['ratesight_auth_audit'][ array_key_last( $options['ratesight_auth_audit'] ) ]['request_id'];
check_auth_case( 'the same request asked again gets the same decision and no second audit row', Ratesight_Request_Auth::authorize_mutation( $valid ) === true && Ratesight_Request_Auth::authorize_mutation( $valid ) === true && $options['ratesight_auth_audit'][ array_key_last( $options['ratesight_auth_audit'] ) ]['request_id'] === $last_row_before_repeat );
$moved = signed_request( $fixture['secret'] );
Ratesight_Request_Auth::authorize_mutation( $moved );
$moved->query = array( 'tag' => 'changed-after-the-check' );
check_auth_case( 'a request whose query changed after its decision is judged again', error_code( Ratesight_Request_Auth::authorize_mutation( $moved ) ) === 'rs_bad_signature' );
// A replay from the network is a new request object carrying the same headers.
check_auth_case( 'replayed nonce rejected', error_code( Ratesight_Request_Auth::authorize_mutation( clone $valid ) ) === 'rs_nonce_replayed' );
$tampered_same_object = signed_request( $fixture['secret'] );
Ratesight_Request_Auth::authorize_mutation( $tampered_same_object );
$tampered_same_object->body = '{"url":"https://example.com/other/","meta_title":"Changed after the check"}';
check_auth_case( 'a request whose body changed after its decision is judged again', error_code( Ratesight_Request_Auth::authorize_mutation( $tampered_same_object ) ) === 'rs_body_digest_mismatch' );

foreach ( array( 'method', 'route', 'query', 'body' ) as $field ) {
	$request = signed_request( $fixture['secret'] );
	if ( $field === 'method' ) $request->method = 'DELETE';
	if ( $field === 'route' ) $request->route = '/ratesight/v1/create-page';
	if ( $field === 'query' ) $request->query['a'] = 'changed';
	if ( $field === 'body' ) $request->body .= ' ';
	$expected = $field === 'body' ? 'rs_body_digest_mismatch' : 'rs_bad_signature';
	check_auth_case( "altered {$field} rejected", error_code( Ratesight_Request_Auth::authorize_mutation( $request ) ) === $expected );
}
check_auth_case( 'expired timestamp rejected', error_code( Ratesight_Request_Auth::authorize_mutation( signed_request( $fixture['secret'], array( 'timestamp' => time() - 301 ) ) ) ) === 'rs_timestamp_expired' );
check_auth_case( 'malformed nonce rejected', error_code( Ratesight_Request_Auth::authorize_mutation( signed_request( $fixture['secret'], array( 'nonce' => 'short' ) ) ) ) === 'rs_auth_headers_invalid' );
check_auth_case( 'unknown key rejected', error_code( Ratesight_Request_Auth::authorize_mutation( signed_request( 'wrong-secret' ) ) ) === 'rs_key_unknown' );
check_auth_case( 'bad signature rejected', error_code( Ratesight_Request_Auth::authorize_mutation( signed_request( $fixture['secret'], array( 'signature' => 'sha256=' . str_repeat( '0', 64 ) ) ) ) ) === 'rs_bad_signature' );
$plain_query_tamper = signed_request( $fixture['secret'], array( 'method' => 'GET', 'route' => '/ratesight/v1/update-page', 'query' => array( 'url' => 'https://example.com/' ), 'body' => '', 'raw_query' => 'rest_route=%2Fratesight%2Fv1%2Fupdate-page&url=https%3A%2F%2Fattacker.example%2F' ) );
check_auth_case( 'plain-permalink arbitrary query tampering remains signature-bound', error_code( Ratesight_Request_Auth::authorize_read( $plain_query_tamper ) ) === 'rs_bad_signature' );
check_auth_case( 'enforce mode rejects valid legacy signature', error_code( Ratesight_Request_Auth::authorize_mutation( legacy_request( $fixture['secret'] ) ) ) === 'rs_auth_version_required' );
check_auth_case( 'enforce mode rejects unsigned mutation', error_code( Ratesight_Request_Auth::authorize_mutation( legacy_request( $fixture['secret'], '{}', false ) ) ) === 'rs_auth_version_required' );
// 3.14.0: no mode accepts an unsigned or invalidly signed request, for mutations or reads.
function unsigned_request( string $method, string $route, string $body ): Auth_Request {
	return new Auth_Request( $method, $route, array(), $body, array() );
}
function bad_legacy_request( string $method, string $route, string $body ): Auth_Request {
	return new Auth_Request( $method, $route, array(), $body, array( 'x-ratesight-signature' => 'sha256=' . str_repeat( '0', 64 ) ) );
}
function good_legacy_request( string $secret, string $method, string $route, string $body ): Auth_Request {
	return new Auth_Request( $method, $route, array(), $body, array( 'x-ratesight-signature' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ) ) );
}
function last_auth_note(): string {
	global $options;
	$rows = $options['ratesight_auth_audit'] ?? array();
	return (string) ( $rows[ array_key_last( $rows ) ]['note'] ?? '' );
}
function last_auth_result(): string {
	global $options;
	$rows = $options['ratesight_auth_audit'] ?? array();
	return (string) ( $rows[ array_key_last( $rows ) ]['result'] ?? '' );
}
$mutation_routes = array();
$read_routes     = array();
foreach ( Ratesight_Request_Auth::ROUTE_POLICIES as $key => $route_policy ) {
	[ $route_method, $route_path ] = explode( ' ', $key, 2 );
	if ( $route_policy === 'signed_mutation' ) $mutation_routes[] = array( $route_method, $route_path );
	if ( $route_policy === 'signed_read' ) $read_routes[] = array( $route_method, $route_path );
}
check_auth_case( 'route policy table lists the protected mutation routes', count( $mutation_routes ) === 22 && in_array( array( 'POST', '/ratesight/v1/crm-publish' ), $mutation_routes, true ) && in_array( array( 'GET', '/ratesight/v1/crm-publish' ), $read_routes, true ) && in_array( array( 'POST', '/ratesight/v1/update-page' ), $mutation_routes, true ) );
foreach ( array( 'legacy', 'observe_v2', 'enforce_v2' ) as $matrix_mode ) {
	unset( $options['ratesight_auth_ever_enforced'] );
	$options['ratesight_auth_mode'] = $matrix_mode;
	if ( $matrix_mode === 'enforce_v2' ) $options['ratesight_auth_ever_enforced'] = true;
	$unsigned_mutations_rejected = true;
	$invalid_mutations_rejected  = true;
	foreach ( $mutation_routes as [ $route_method, $route_path ] ) {
		$body = $route_method === 'DELETE' ? '' : '{"url":"https://example.com/"}';
		if ( $route_method === 'POST' && $route_path === '/ratesight/v1/create-page' ) {
			// The single unsigned exception (new draft only) is covered separately below.
			$invalid = Ratesight_Request_Auth::authorize_mutation( bad_legacy_request( $route_method, $route_path, $body ) );
			if ( error_code( $invalid ) !== ( $matrix_mode === 'enforce_v2' ? 'rs_auth_version_required' : 'rs_bad_signature' ) ) $invalid_mutations_rejected = false;
			continue;
		}
		$unsigned = Ratesight_Request_Auth::authorize_mutation( unsigned_request( $route_method, $route_path, $body ) );
		$expected_unsigned = $matrix_mode === 'enforce_v2' ? 'rs_auth_version_required' : 'rs_signature_required';
		if ( error_code( $unsigned ) !== $expected_unsigned || last_auth_result() !== $expected_unsigned ) $unsigned_mutations_rejected = false;
		$invalid = Ratesight_Request_Auth::authorize_mutation( bad_legacy_request( $route_method, $route_path, $body ) );
		$expected_invalid = $matrix_mode === 'enforce_v2' ? 'rs_auth_version_required' : 'rs_bad_signature';
		if ( error_code( $invalid ) !== $expected_invalid ) $invalid_mutations_rejected = false;
	}
	check_auth_case( "{$matrix_mode}: every unsigned mutation route other than POST create-page is rejected and audited", $unsigned_mutations_rejected );
	$options['ratesight_unsigned_draft_window'] = array();
	$draft_request = unsigned_request( 'POST', '/ratesight/v1/create-page', '{"title":"t","article":"a"}' );
	$draft_result  = Ratesight_Request_Auth::authorize_mutation( $draft_request );
	if ( $matrix_mode === 'enforce_v2' ) {
		check_auth_case( 'enforce_v2: unsigned POST create-page rejected', error_code( $draft_result ) === 'rs_auth_version_required' && Ratesight_Request_Auth::unsigned_draft_request_id( $draft_request ) === null );
	} else {
		$draft_row = $options['ratesight_auth_audit'][ array_key_last( $options['ratesight_auth_audit'] ) ];
		check_auth_case( "{$matrix_mode}: unsigned POST create-page admitted only as an unsigned draft", $draft_result === true && Ratesight_Request_Auth::unsigned_draft_request_id( $draft_request ) === $draft_row['request_id'] );
		check_auth_case( "{$matrix_mode}: unsigned draft audited as unsigned_draft_accepted with request id and REMOTE_ADDR", $draft_row['result'] === 'unsigned_draft_accepted' && preg_match( '/^[a-f0-9]{20}$/', $draft_row['request_id'] ) === 1 && $draft_row['ip'] === '203.0.113.7' );
		$delete_draft = unsigned_request( 'DELETE', '/ratesight/v1/create-page', '' );
		// 3.15.1: POST plus the DELETE handler's Allow-header check is one request, one slot, one audit row.
		$options['ratesight_unsigned_draft_window'] = array();
		$once = unsigned_request( 'POST', '/ratesight/v1/create-page', '{"title":"once","article":"a"}' );
		$options['ratesight_auth_audit'] = array(); // the audit keeps 100 rows; count from empty so the row count is exact
		$once_results = array( Ratesight_Request_Auth::authorize_mutation( $once ), Ratesight_Request_Auth::authorize_mutation( $once ), Ratesight_Request_Auth::authorize_mutation( $once ) );
		check_auth_case( "{$matrix_mode}: one unsigned create-page checked three times uses one slot and one audit row", $once_results === array( true, true, true ) && count( $options['ratesight_unsigned_draft_window'] ) === 1 && count( $options['ratesight_auth_audit'] ) === 1 && $options['ratesight_auth_audit'][0]['result'] === 'unsigned_draft_accepted' );
		$options['ratesight_auth_audit'] = array();
		$signed_once = signed_request( $fixture['secret'], array( 'method' => 'GET', 'route' => '/ratesight/v1/connection-status', 'query' => array(), 'body' => '' ) );
		$signed_results = array( Ratesight_Request_Auth::authorize_read( $signed_once ), Ratesight_Request_Auth::authorize_read( $signed_once ) );
		check_auth_case( "{$matrix_mode}: one signed read checked twice is accepted twice with one audit row and no rs_nonce_replayed", $signed_results === array( true, true ) && count( $options['ratesight_auth_audit'] ) === 1 && $options['ratesight_auth_audit'][0]['result'] === 'v2_accepted' );

		// 3.15.1 + 3.15.2: trusted publisher (Ratesight CRM address + site setting + the site's CRM key).
		$options['ratesight_unsigned_draft_window'] = array();
		$options['ratesight_trusted_publisher_window'] = array();
		$options[ Ratesight_CRM_Publish::KEY_OPTION ] = str_repeat( 'k', 40 );
		$crm_key = $options[ Ratesight_CRM_Publish::KEY_OPTION ];
		$crm = static function ( string $title, string $key = '', string $via = 'query' ) {
			$request = unsigned_request( 'POST', '/ratesight/v1/create-page', json_encode( array( 'title' => $title, 'article' => 'a' ) ) );
			if ( $key !== '' && $via === 'query' ) $request->query['rs_crm_key'] = $key;
			if ( $key !== '' && $via === 'header' ) $request->headers['x-ratesight-crm-key'] = $key;
			return $request;
		};
		$publisher_address = Ratesight_Request_Auth::TRUSTED_PUBLISHER_ADDRESSES[0];
		$_SERVER['REMOTE_ADDR'] = $publisher_address;
		// 3.15.4 default: nothing stored. The CRM address alone publishes; no per-site setting, no key.
		unset( $options['ratesight_crm_posts_hold'], $options['ratesight_crm_key_required'], $options['ratesight_crm_publisher_trust'] );
		$options['ratesight_trusted_publisher_window'] = array();
		$default_on = $crm( 'crm default', '' );
		check_auth_case( "{$matrix_mode}: by default (nothing stored) the CRM address alone is the trusted publisher", Ratesight_Request_Auth::trusted_publisher_enabled() === true && Ratesight_Request_Auth::authorize_mutation( $default_on ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $default_on ) === true && last_auth_result() === 'trusted_publisher_accepted' );
		$default_wrong_key = $crm( 'crm default wrong key', 'not-the-key-not-the-key-not-the-key-1234' );
		check_auth_case( "{$matrix_mode}: by default a wrong key from the CRM address is still a draft (crm_key_invalid)", Ratesight_Request_Auth::authorize_mutation( $default_wrong_key ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $default_wrong_key ) === false && last_auth_note() === 'crm_key_invalid' );
		$options['ratesight_crm_publisher_trust'] = 0;
		$old_option = $crm( 'crm old option', '' );
		check_auth_case( "{$matrix_mode}: the old opt-in option is not read (0 stored by a 3.15.1 form save does not hold posts)", Ratesight_Request_Auth::authorize_mutation( $old_option ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $old_option ) === true );
		unset( $options['ratesight_crm_publisher_trust'] );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		$default_stranger = $crm( 'stranger default', '' );
		check_auth_case( "{$matrix_mode}: by default any other address is an unsigned draft only", Ratesight_Request_Auth::authorize_mutation( $default_stranger ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $default_stranger ) === false && last_auth_result() === 'unsigned_draft_accepted' );
		$_SERVER['REMOTE_ADDR'] = $publisher_address;
		$options['ratesight_crm_posts_hold'] = 1;
		$held = $crm( 'crm held', '' );
		check_auth_case( "{$matrix_mode}: a site that holds CRM posts gets a draft (crm_publish_off)", Ratesight_Request_Auth::trusted_publisher_enabled() === false && Ratesight_Request_Auth::authorize_mutation( $held ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $held ) === false && last_auth_note() === 'crm_publish_off' );
		$options['ratesight_trusted_publisher_window'] = array();
		$options['ratesight_unsigned_draft_window'] = array();
		$off = $crm( 'crm off', $crm_key );
		check_auth_case( "{$matrix_mode}: setting off, the CRM address with the key is still an unsigned draft only", Ratesight_Request_Auth::authorize_mutation( $off ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $off ) === false && last_auth_result() === 'unsigned_draft_accepted' && last_auth_note() === 'crm_publish_off' );
		$options['ratesight_crm_posts_hold'] = 0; $options['ratesight_crm_key_required'] = 1;
		$on = $crm( 'crm on', $crm_key );
		check_auth_case( "{$matrix_mode}: setting on, CRM address + key (query) is admitted as the trusted publisher and audited", Ratesight_Request_Auth::authorize_mutation( $on ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $on ) === true && last_auth_result() === 'trusted_publisher_accepted' && Ratesight_Request_Auth::unsigned_draft_request_id( $on ) !== null );
		check_auth_case( "{$matrix_mode}: a trusted publisher post does not use an unsigned draft slot", count( $options['ratesight_unsigned_draft_window'] ) === 1 && count( $options['ratesight_trusted_publisher_window'] ) === 1 );
		$on_header = $crm( 'crm header', $crm_key, 'header' );
		check_auth_case( "{$matrix_mode}: the key also works as the X-Ratesight-CRM-Key header", Ratesight_Request_Auth::authorize_mutation( $on_header ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $on_header ) === true );
		$no_key = $crm( 'crm no key' );
		check_auth_case( "{$matrix_mode}: CRM address without the key is a draft (crm_key_missing)", Ratesight_Request_Auth::authorize_mutation( $no_key ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $no_key ) === false && last_auth_result() === 'unsigned_draft_accepted' && last_auth_note() === 'crm_key_missing' );
		$bad_key = $crm( 'crm bad key', str_repeat( 'x', 40 ) );
		check_auth_case( "{$matrix_mode}: CRM address with a wrong key is a draft (crm_key_invalid)", Ratesight_Request_Auth::authorize_mutation( $bad_key ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $bad_key ) === false && last_auth_note() === 'crm_key_invalid' );
		$prefix_key = $crm( 'crm prefix key', substr( $crm_key, 0, 39 ) );
		check_auth_case( "{$matrix_mode}: a truncated key is not accepted", Ratesight_Request_Auth::authorize_mutation( $prefix_key ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $prefix_key ) === false );
		$body_key = unsigned_request( 'POST', '/ratesight/v1/create-page', json_encode( array( 'title' => 'body key', 'article' => 'a', 'rs_crm_key' => $crm_key ) ) );
		check_auth_case( "{$matrix_mode}: a key in the body is never read", Ratesight_Request_Auth::authorize_mutation( $body_key ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $body_key ) === false && last_auth_note() === 'crm_key_missing' );
		$saved_key = $options[ Ratesight_CRM_Publish::KEY_OPTION ];
		unset( $options[ Ratesight_CRM_Publish::KEY_OPTION ] );
		$empty_site = $crm( 'crm no site key', '' );
		$empty_site->query['rs_crm_key'] = '';
		$empty_any = $crm( 'crm site has no key', str_repeat( 'k', 40 ) );
		check_auth_case( "{$matrix_mode}: a site with no key never trusts (empty or any key)", Ratesight_Request_Auth::authorize_mutation( $empty_site ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $empty_site ) === false && Ratesight_Request_Auth::authorize_mutation( $empty_any ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $empty_any ) === false );
		$options[ Ratesight_CRM_Publish::KEY_OPTION ] = $saved_key;
		// 3.16.7: each of the publisher's five source addresses follows the same rules; the neighbours on either side do not.
		$saved_windows = array( $options['ratesight_unsigned_draft_window'], $options['ratesight_trusted_publisher_window'] );
		foreach ( array( '67.199.171.42', '67.199.171.43', '67.199.171.44', '67.199.171.45', '67.199.171.46' ) as $source_address ) {
			$options['ratesight_unsigned_draft_window'] = array(); $options['ratesight_trusted_publisher_window'] = array();
			$_SERVER['REMOTE_ADDR'] = $source_address;
			$options['ratesight_crm_key_required'] = 1;
			$source_no_key = $crm( 'crm source no key' );
			check_auth_case( "{$matrix_mode}: {$source_address}, key required and missing, is a draft (crm_key_missing)", Ratesight_Request_Auth::authorize_mutation( $source_no_key ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $source_no_key ) === false && last_auth_result() === 'unsigned_draft_accepted' && last_auth_note() === 'crm_key_missing' );
			$source_key = $crm( 'crm source key', $crm_key );
			check_auth_case( "{$matrix_mode}: {$source_address} with the key is the trusted publisher", Ratesight_Request_Auth::authorize_mutation( $source_key ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $source_key ) === true && last_auth_result() === 'trusted_publisher_accepted' );
			$options['ratesight_crm_key_required'] = 0;
			$source_open = $crm( 'crm source key not required' );
			check_auth_case( "{$matrix_mode}: {$source_address} without a key is trusted when the key is not required", Ratesight_Request_Auth::authorize_mutation( $source_open ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $source_open ) === true && last_auth_result() === 'trusted_publisher_accepted' );
		}
		foreach ( array( '67.199.171.41', '67.199.171.47' ) as $neighbour_address ) {
			$options['ratesight_unsigned_draft_window'] = array();
			$_SERVER['REMOTE_ADDR'] = $neighbour_address;
			$neighbour = $crm( 'neighbouring address' );
			$neighbour_key = $crm( 'neighbouring address key', $crm_key );
			check_auth_case( "{$matrix_mode}: neighbouring address {$neighbour_address} is not trusted, with or without the key (exact match only)", Ratesight_Request_Auth::authorize_mutation( $neighbour ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $neighbour ) === false && last_auth_result() === 'unsigned_draft_accepted' && Ratesight_Request_Auth::authorize_mutation( $neighbour_key ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $neighbour_key ) === false && last_auth_result() === 'unsigned_draft_accepted' );
		}
		$options['ratesight_crm_key_required'] = 1;
		$_SERVER['REMOTE_ADDR'] = $publisher_address;
		list( $options['ratesight_unsigned_draft_window'], $options['ratesight_trusted_publisher_window'] ) = $saved_windows;
		check_auth_case( "{$matrix_mode}: capabilities report the trusted publisher switch and the key requirement", Ratesight_Request_Auth::capability_auth()['trusted_publisher']['enabled'] === true && Ratesight_Request_Auth::capability_auth()['trusted_publisher']['addresses'] === Ratesight_Request_Auth::TRUSTED_PUBLISHER_ADDRESSES && Ratesight_Request_Auth::capability_auth()['trusted_publisher']['requires_key'] === true && Ratesight_Request_Auth::capability_auth()['trusted_publisher']['key_configured'] === true && Ratesight_Request_Auth::capability_auth()['trusted_publisher']['max'] === 500 );
		$trusted_other_routes_rejected = true;
		foreach ( array( array( 'DELETE', '/ratesight/v1/create-page' ), array( 'POST', '/ratesight/v1/update-page' ), array( 'POST', '/ratesight/v1/redirect' ), array( 'POST', '/ratesight/v1/trash-page' ), array( 'POST', '/ratesight/v1/plugin-update' ), array( 'POST', '/ratesight/v1/crm-publish' ) ) as $other ) {
			$other_request = unsigned_request( $other[0], $other[1], '{}' );
			$other_request->query['rs_crm_key'] = $crm_key;
			if ( error_code( Ratesight_Request_Auth::authorize_mutation( $other_request ) ) !== 'rs_signature_required' ) $trusted_other_routes_rejected = false;
		}
		$read_with_key = unsigned_request( 'GET', '/ratesight/v1/crm-publish', '' );
		$read_with_key->query['rs_crm_key'] = $crm_key;
		check_auth_case( "{$matrix_mode}: the CRM address + key gets no other unsigned route (crm-publish included)", $trusted_other_routes_rejected && error_code( Ratesight_Request_Auth::authorize_read( unsigned_request( 'GET', '/ratesight/v1/inbound-log', '' ) ) ) === 'rs_signature_required' && error_code( Ratesight_Request_Auth::authorize_read( $read_with_key ) ) === 'rs_signature_required' );
		check_auth_case( "{$matrix_mode}: an invalid signature from the CRM address is rejected", error_code( Ratesight_Request_Auth::authorize_mutation( bad_legacy_request( 'POST', '/ratesight/v1/create-page', '{}' ) ) ) === 'rs_bad_signature' );
		$_SERVER['HTTP_X_FORWARDED_FOR'] = $publisher_address;
		$_SERVER['HTTP_CF_CONNECTING_IP'] = $publisher_address;
		$_SERVER['HTTP_X_REAL_IP'] = $publisher_address;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		$spoof = $crm( 'spoof', $crm_key );
		$spoof->headers['x-forwarded-for'] = $publisher_address;
		check_auth_case( "{$matrix_mode}: the right key from another address is a draft (forwarding headers ignored, crm_key_wrong_source)", Ratesight_Request_Auth::authorize_mutation( $spoof ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $spoof ) === false && last_auth_result() === 'unsigned_draft_accepted' && last_auth_note() === 'crm_key_wrong_source' );
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_REAL_IP'] );
		$_SERVER['REMOTE_ADDR'] = $publisher_address;
		$options['ratesight_trusted_publisher_window'] = array_fill( 0, Ratesight_Request_Auth::TRUSTED_PUBLISHER_LIMIT, time() );
		$drafts_before = count( $options['ratesight_unsigned_draft_window'] );
		$flood = $crm( 'flood', $crm_key );
		check_auth_case( "{$matrix_mode}: past the limit per 24h a CRM post is still created, as a draft (crm_publish_limit)", Ratesight_Request_Auth::authorize_mutation( $flood ) === true && Ratesight_Request_Auth::is_trusted_publisher_request( $flood ) === false && Ratesight_Request_Auth::unsigned_draft_request_id( $flood ) !== null && last_auth_result() === 'unsigned_draft_accepted' && last_auth_note() === 'crm_publish_limit' && count( $options['ratesight_unsigned_draft_window'] ) === $drafts_before + 1 && count( $options['ratesight_trusted_publisher_window'] ) === Ratesight_Request_Auth::TRUSTED_PUBLISHER_LIMIT );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		$options['ratesight_crm_posts_hold'] = 1;
		$options['ratesight_trusted_publisher_window'] = array();
		unset( $options[ Ratesight_CRM_Publish::KEY_OPTION ] );
		$options['ratesight_unsigned_draft_window'] = array( time() ); // the one draft admitted at the top of this block

		check_auth_case( "{$matrix_mode}: unsigned DELETE create-page still rejected", error_code( Ratesight_Request_Auth::authorize_mutation( $delete_draft ) ) === 'rs_signature_required' && Ratesight_Request_Auth::unsigned_draft_request_id( $delete_draft ) === null );
		$bad_draft = bad_legacy_request( 'POST', '/ratesight/v1/create-page', '{}' );
		check_auth_case( "{$matrix_mode}: invalidly signed POST create-page is rejected, not downgraded to a draft", error_code( Ratesight_Request_Auth::authorize_mutation( $bad_draft ) ) === 'rs_bad_signature' && Ratesight_Request_Auth::unsigned_draft_request_id( $bad_draft ) === null );
		$signed_draft = good_legacy_request( $fixture['secret'], 'POST', '/ratesight/v1/create-page', '{"title":"t"}' );
		check_auth_case( "{$matrix_mode}: a signed create-page is not restricted to draft", Ratesight_Request_Auth::authorize_mutation( $signed_draft ) === true && Ratesight_Request_Auth::unsigned_draft_request_id( $signed_draft ) === null );
		$ok_until_limit = true;
		for ( $n = 1; $n < Ratesight_Request_Auth::UNSIGNED_DRAFT_LIMIT; $n++ ) {
			if ( Ratesight_Request_Auth::authorize_mutation( unsigned_request( 'POST', '/ratesight/v1/create-page', '{}' ) ) !== true ) $ok_until_limit = false;
		}
		check_auth_case( "{$matrix_mode}: unsigned drafts accepted up to the limit", $ok_until_limit && count( $options['ratesight_unsigned_draft_window'] ) === Ratesight_Request_Auth::UNSIGNED_DRAFT_LIMIT );
		$over = unsigned_request( 'POST', '/ratesight/v1/create-page', '{}' );
		check_auth_case( "{$matrix_mode}: unsigned draft over the limit returns 429 and is audited", error_code( Ratesight_Request_Auth::authorize_mutation( $over ) ) === 'rs_unsigned_draft_rate_limited' && last_auth_result() === 'rs_unsigned_draft_rate_limited' && Ratesight_Request_Auth::unsigned_draft_request_id( $over ) === null );
		$options['ratesight_unsigned_draft_window'] = array_fill( 0, Ratesight_Request_Auth::UNSIGNED_DRAFT_LIMIT, time() - Ratesight_Request_Auth::UNSIGNED_DRAFT_WINDOW - 1 );
		check_auth_case( "{$matrix_mode}: the limit window expires after 24h", Ratesight_Request_Auth::authorize_mutation( unsigned_request( 'POST', '/ratesight/v1/create-page', '{}' ) ) === true );
		check_auth_case( "{$matrix_mode}: capabilities report unsigned draft creation and its limit", Ratesight_Request_Auth::capability_auth()['unsigned_draft_create'] === true && Ratesight_Request_Auth::capability_auth()['unsigned_draft_limit']['max'] === 30 && Ratesight_Request_Auth::capability_auth()['unsigned_draft_limit']['window_seconds'] === 86400 );
	}
	check_auth_case( "{$matrix_mode}: every invalidly signed mutation route is rejected", $invalid_mutations_rejected );
	$unsigned_reads_rejected = true;
	foreach ( $read_routes as [ $route_method, $route_path ] ) {
		if ( ! is_wp_error( Ratesight_Request_Auth::authorize_read( unsigned_request( $route_method, $route_path, '' ) ) ) ) $unsigned_reads_rejected = false;
		if ( ! is_wp_error( Ratesight_Request_Auth::authorize_read( bad_legacy_request( $route_method, $route_path, '' ) ) ) ) $unsigned_reads_rejected = false;
	}
	check_auth_case( "{$matrix_mode}: unsigned and invalidly signed protected reads are rejected", $unsigned_reads_rejected );
	$legacy_mutation = Ratesight_Request_Auth::authorize_mutation( good_legacy_request( $fixture['secret'], 'POST', '/ratesight/v1/create-page', '{"title":"t","article":"a"}' ) );
	$legacy_read     = Ratesight_Request_Auth::authorize_read( good_legacy_request( $fixture['secret'], 'GET', '/ratesight/v1/connection-status', '' ) );
	if ( $matrix_mode === 'enforce_v2' ) {
		check_auth_case( 'enforce_v2: valid legacy mutation signature rejected', error_code( $legacy_mutation ) === 'rs_auth_version_required' );
		check_auth_case( 'enforce_v2: valid legacy read signature rejected', error_code( $legacy_read ) === 'rs_auth_version_required' );
	} else {
		check_auth_case( "{$matrix_mode}: valid legacy mutation signature accepted and audited", $legacy_mutation === true );
		check_auth_case( "{$matrix_mode}: valid legacy read signature accepted", $legacy_read === true );
	}
	check_auth_case( "{$matrix_mode}: valid v2 mutation accepted", Ratesight_Request_Auth::authorize_mutation( signed_request( $fixture['secret'] ) ) === true && last_auth_result() === 'v2_accepted' );
	check_auth_case( "{$matrix_mode}: valid v2 read accepted", Ratesight_Request_Auth::authorize_read( signed_request( $fixture['secret'], array( 'method' => 'GET', 'route' => '/ratesight/v1/connection-status', 'query' => array(), 'body' => '' ) ) ) === true );
	check_auth_case( "{$matrix_mode}: legacy signature over a different body rejected", error_code( Ratesight_Request_Auth::authorize_mutation( new Auth_Request( 'POST', '/ratesight/v1/update-page', array(), '{"x":2}', array( 'x-ratesight-signature' => 'sha256=' . hash_hmac( 'sha256', '{"x":1}', $fixture['secret'] ) ) ) ) ) === ( $matrix_mode === 'enforce_v2' ? 'rs_auth_version_required' : 'rs_bad_signature' ) );
}
$audit_results = array_column( $options['ratesight_auth_audit'] ?? array(), 'result' );
check_auth_case( 'no request is ever recorded as unsigned accepted or observed', ! in_array( 'legacy_unsigned_observed', $audit_results, true ) && ! in_array( 'legacy_unsigned_accepted', $audit_results, true ) );
check_auth_case( 'capabilities report unsigned requests are not accepted', Ratesight_Request_Auth::capability_auth()['unsigned_accepted'] === false );
check_auth_case( 'enforce_v2 capabilities report no unsigned draft creation', Ratesight_Request_Auth::capability_auth()['unsigned_draft_create'] === false );
$options['ratesight_crm_posts_hold'] = 0; $options['ratesight_crm_key_required'] = 1;
$_SERVER['REMOTE_ADDR'] = Ratesight_Request_Auth::TRUSTED_PUBLISHER_ADDRESSES[0];
$enforced_publisher = unsigned_request( 'POST', '/ratesight/v1/create-page', '{"title":"t","article":"a"}' );
check_auth_case( 'enforce_v2: the CRM address with the setting on is still rejected', error_code( Ratesight_Request_Auth::authorize_mutation( $enforced_publisher ) ) === 'rs_auth_version_required' && Ratesight_Request_Auth::is_trusted_publisher_request( $enforced_publisher ) === false && Ratesight_Request_Auth::capability_auth()['trusted_publisher']['enabled'] === false );
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$options['ratesight_crm_posts_hold'] = 1;
unset( $options['ratesight_crm_posts_hold'], $options['ratesight_crm_key_required'] );
check_auth_case( 'CRM publishing is on and the key optional unless stored otherwise, the limit is 500, and only the five publisher source addresses are listed', Ratesight_Request_Auth::trusted_publisher_enabled() === true && Ratesight_Request_Auth::trusted_publisher_key_required() === false && Ratesight_Request_Auth::TRUSTED_PUBLISHER_LIMIT === 500 && Ratesight_Request_Auth::capability_auth()['trusted_publisher']['requires_key'] === false && Ratesight_Request_Auth::TRUSTED_PUBLISHER_ADDRESSES === array( '67.199.171.42', '67.199.171.43', '67.199.171.44', '67.199.171.45', '67.199.171.46' ) && Ratesight_Request_Auth::capability_auth()['trusted_publisher']['addresses'] === array( '67.199.171.42', '67.199.171.43', '67.199.171.44', '67.199.171.45', '67.199.171.46' ) );
check_auth_case( 'unsigned draft limit is a named constant of 30 per 24h', Ratesight_Request_Auth::UNSIGNED_DRAFT_LIMIT === 30 && Ratesight_Request_Auth::UNSIGNED_DRAFT_WINDOW === 86400 );
$_SERVER['REMOTE_ADDR'] = 'not-an-ip';
Ratesight_Request_Auth::authorize_mutation( unsigned_request( 'POST', '/ratesight/v1/redirect', '{}' ) );
$ip_row = $options['ratesight_auth_audit'][ array_key_last( $options['ratesight_auth_audit'] ) ];
check_auth_case( 'audit ip is null when REMOTE_ADDR is not an address, and forwarding headers are ignored', $ip_row['ip'] === null && strpos( file_get_contents( __DIR__ . '/../includes/class-ratesight-request-auth.php' ), 'X_FORWARDED' ) === false );
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
unset( $options['ratesight_auth_ever_enforced'] );
$options['ratesight_auth_mode'] = 'legacy';
unset( $options['ratesight_webhook_secret'] );
check_auth_case( 'legacy mode without a secret still rejects', error_code( Ratesight_Request_Auth::authorize_mutation( unsigned_request( 'POST', '/ratesight/v1/create-page', '{}' ) ) ) === 'rs_secret_required' );
$options['ratesight_webhook_secret'] = $fixture['secret'];
$options['ratesight_auth_mode'] = 'enforce_v2';

$options['ratesight_webhook_secret_previous'] = $fixture['previousSecret'];
$options['ratesight_webhook_secret_previous_expires'] = time() + 60;
check_auth_case( 'previous key accepted during grace', Ratesight_Request_Auth::authorize_mutation( signed_request( $fixture['previousSecret'] ) ) === true );
$options['ratesight_webhook_secret_previous_expires'] = time() - 1;
check_auth_case( 'previous key rejected after grace', error_code( Ratesight_Request_Auth::authorize_mutation( signed_request( $fixture['previousSecret'] ) ) ) === 'rs_key_unknown' );

if ( function_exists( 'pcntl_fork' ) ) {
	$nonce = rtrim( strtr( base64_encode( random_bytes( 16 ) ), '+/', '-_' ), '=' );
	$children = array();
	for ( $i = 0; $i < 2; $i++ ) {
		$pid = pcntl_fork();
		if ( $pid === 0 ) exit( Ratesight_Request_Auth::authorize_mutation( signed_request( $fixture['secret'], array( 'nonce' => $nonce ) ) ) === true ? 0 : 1 );
		$children[] = $pid;
	}
	$accepted = 0;
	foreach ( $children as $pid ) { pcntl_waitpid( $pid, $status ); if ( pcntl_wexitstatus( $status ) === 0 ) $accepted++; }
	check_auth_case( 'parallel nonce claim accepts exactly one request', $accepted === 1 );
}

foreach ( glob( $nonce_dir . '/*' ) ?: array() as $file ) unlink( $file );
rmdir( $nonce_dir );
echo PHP_EOL . ( $failures === 0 ? "ALL {$checks} CHECKS PASSED" : "{$failures} of {$checks} CHECKS FAILED" ) . PHP_EOL;
exit( $failures === 0 ? 0 : 1 );
