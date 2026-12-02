<?php
/**
 * POST /create-page step 5: the configured parent category term may come back from
 * get_term() as a WP_Error (e.g. invalid_taxonomy), null or false. The handler must not
 * read ->name off a WP_Error (PHP warning "Undefined property: WP_Error::$name").
 *
 * Drives the real create-page handler against in-memory WordPress stubs (same pattern as
 * test-create-died-note.php). Any PHP warning or notice fails the test.
 *
 * Run: php tests/test-parent-category-wp-error.php (exit 0 = pass).
 */
define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'OBJECT', 'OBJECT' );

$options   = array( 'ratesight_auth_mode' => 'observe_v2', 'ratesight_webhook_secret' => 'fixture-secret' );
$posts     = array();
$next_id   = 700;
$warnings  = array();
$term_mode = 'valid';
$term_calls = array();
$resolve_calls = array();
$_SERVER['REMOTE_ADDR'] = '198.51.100.21';

set_error_handler( static function ( int $no, string $msg, string $file = '', int $line = 0 ) {
	global $warnings;
	$warnings[] = "{$msg} (" . basename( $file ) . ":{$line})";
	return true;
} );

function get_option( $name, $default = false ) { global $options; return array_key_exists( $name, $options ) ? $options[ $name ] : $default; }
function update_option( $name, $value ) { global $options; $options[ $name ] = $value; return true; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function sanitize_textarea_field( $v ) { return trim( (string) $v ); }
function sanitize_title( $v ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $v ) ), '-' ); }
function sanitize_file_name( $v ) { return (string) $v; }
function sanitize_key( $v ) { return strtolower( (string) $v ); }
function esc_url_raw( $v ) { return (string) $v; }
function wp_kses_post( $v ) { return (string) $v; }
function post_type_exists( $t ) { return true; }
function home_url( $p = '/' ) { return 'https://example.test' . $p; }
function wp_generate_password( $n ) { return str_repeat( 'x', $n ); }
function get_page_by_path( $slug, $output, $types ) {
	global $posts;
	foreach ( $posts as $p ) {
		if ( $p['post_name'] === $slug && in_array( $p['post_type'], (array) $types, true ) ) return (object) $p;
	}
	return null;
}
function get_post( $id ) { global $posts; return isset( $posts[ $id ] ) ? (object) $posts[ $id ] : null; }
function wp_update_post( $args ) { global $posts; $posts[ $args['ID'] ] = array_merge( $posts[ $args['ID'] ], $args ); return $args['ID']; }
function update_post_meta() {}
function wp_set_object_terms() {}
function get_sample_permalink( $id ) { global $posts; return array( 'https://example.test/%postname%/', $posts[ $id ]['post_name'] ); }
function wp_schedule_single_event() {}
function spawn_cron() {}
function get_term( $id ) {
	global $term_mode, $term_calls;
	$term_calls[] = $id;
	switch ( $term_mode ) {
		case 'valid': return (object) array( 'term_id' => $id, 'name' => 'Moving Tips' );
		case 'wp_error': return new WP_Error( 'invalid_taxonomy', 'Invalid taxonomy.' );
		case 'false': return false;
		default: return null;
	}
}

class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
class WP_REST_Server { const READABLE = 'GET'; const CREATABLE = 'POST'; const DELETABLE = 'DELETE'; }
class WP_REST_Response { public function __construct( public $data, public $status ) {} }
class WP_REST_Request {
	public function __construct( private string $method, private string $route, private string $body, private array $headers = array() ) {}
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
	public function get_body() { return $this->body; }
	public function get_json_params() { return json_decode( $this->body, true ); }
	public function get_body_params() { return array(); }
	public array $query = array();
	public function get_query_params() { return $this->query; }
	public function get_header( $name ) { return $this->headers[ strtolower( str_replace( '_', '-', $name ) ) ] ?? ''; }
}
class Ratesight_Options { public static function get( string $key ) { return array( 'post_status' => 'publish', 'page_status' => 'publish', 'parent_category' => '7' )[ $key ] ?? ''; } }
class Ratesight_Logger {
	const STATUS_PENDING = 'pending'; const STATUS_MODIFIED = 'modified'; const STATUS_FAILED = 'failed';
	public static int $next = 60;
	public static function log_pending() { return ++self::$next; }
	public static function log_update() {}
	public static function log_error() {}
}
class Ratesight_Category_Handler {
	public function resolve( $child, $parent_id, $parent_name ) { global $resolve_calls; $resolve_calls[] = array( $child, $parent_id, $parent_name ); return 12; }
}
class Ratesight_Post_Creator {
	public function create( array $args ) {
		global $posts, $next_id;
		$id = $next_id++;
		$posts[ $id ] = array( 'ID' => $id, 'post_name' => $args['slug'], 'post_type' => $args['post_type'], 'post_status' => 'draft', 'post_title' => $args['title'], 'post_content' => $args['article'], 'post_excerpt' => $args['summary'] );
		return $id;
	}
}
class Ratesight_SEO_Writer { public function write() {} }
class Ratesight_Layout_Writer { public function write() {} }
class Ratesight_Title_Writer { public function write() {} }
class Ratesight_Link_Manager { public static function reapply_manual_links() {} }
class Ratesight_Recovery_Log { public static function log() { return 'x'; } }

require __DIR__ . '/../includes/class-ratesight-request-auth.php';
require __DIR__ . '/../includes/class-ratesight-crm-publish.php';
require __DIR__ . '/../includes/class-ratesight-create-guard.php';
require __DIR__ . '/../includes/class-ratesight-webhook-handler.php';

$failures = 0;
$checks   = 0;
function check_parent( string $name, bool $ok ): void {
	global $failures, $checks;
	$checks++;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}
function create_with( string $mode, string $slug, array $extra = array() ) {
	global $term_mode, $term_calls, $resolve_calls, $warnings;
	$term_mode = $mode;
	$term_calls = $resolve_calls = $warnings = array();
	$body    = json_encode( array_merge( array( 'title' => 'Houston Moving Checklist', 'slug' => $slug, 'article' => '<p>x</p>', 'child_category' => 'Houston' ), $extra ) );
	$request = new WP_REST_Request( 'POST', '/ratesight/v1/create-page', $body, array( 'x-ratesight-signature' => 'sha256=' . hash_hmac( 'sha256', $body, 'fixture-secret' ) ) );
	$auth    = Ratesight_Request_Auth::authorize_mutation( $request );
	return $auth === true ? ( new Ratesight_Webhook_Handler() )->handle_request( $request ) : $auth;
}

// (a) Valid configured term: its name is the effective parent.
$r = create_with( 'valid', 'checklist-valid' );
check_parent( '(a) valid term: 200 created', $r->status === 200 && ( $r->data['ok'] ?? false ) === true );
check_parent( '(a) valid term: get_term asked for the configured id once', $term_calls === array( 7 ) );
check_parent( '(a) valid term: category resolved with the term name', $resolve_calls === array( array( 'Houston', 7, 'Moving Tips' ) ) );
check_parent( '(a) valid term: no warnings', $warnings === array() );

// (b) get_term returns WP_Error (invalid_taxonomy): no warning, '' and the flow continues.
$r = create_with( 'wp_error', 'checklist-wperror' );
check_parent( '(b) WP_Error: no PHP warning or notice', $warnings === array() );
if ( $warnings ) echo '       warnings: ' . implode( ' | ', $warnings ) . PHP_EOL;
check_parent( '(b) WP_Error: effective parent is empty', $resolve_calls === array( array( 'Houston', 7, '' ) ) );
check_parent( '(b) WP_Error: post still created (200)', $r->status === 200 && ( $r->data['ok'] ?? false ) === true );

// (c) get_term returns null / false: ''.
$r = create_with( 'null', 'checklist-null' );
check_parent( '(c) null: effective parent empty, 200, no warnings', $resolve_calls === array( array( 'Houston', 7, '' ) ) && $r->status === 200 && $warnings === array() );
$r = create_with( 'false', 'checklist-false' );
check_parent( '(c) false: effective parent empty, 200, no warnings', $resolve_calls === array( array( 'Houston', 7, '' ) ) && $r->status === 200 && $warnings === array() );

// (d) Payload parent_category given: get_term not consulted, payload value used.
$r = create_with( 'wp_error', 'checklist-payload', array( 'parent_category' => 'Local Guides' ) );
check_parent( '(d) payload parent: get_term not called', $term_calls === array() );
check_parent( '(d) payload parent: category resolved with the payload value', $resolve_calls === array( array( 'Houston', 7, 'Local Guides' ) ) && $r->status === 200 && $warnings === array() );

echo PHP_EOL . ( $failures === 0 ? "ALL {$checks} CHECKS PASSED" : "{$failures} of {$checks} CHECKS FAILED" ) . PHP_EOL;
exit( $failures === 0 ? 0 : 1 );
