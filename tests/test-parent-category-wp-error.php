<?php
/**
 * POST /create-page step 5: the configured parent category term may come back from
 * get_term() as a WP_Error (e.g. invalid_taxonomy), null or false. The handler must not
 * read ->name off a WP_Error (PHP warning "Undefined property: WP_Error::$name").
 *
 * When that Settings parent cannot be found as a post category, the Activity Log row for the
 * created post gets a note naming the ID and the Publishing tab URL (checks marked (n)). On the
 * Ratesight CRM (trusted publisher) and unsigned-draft paths the note is appended to the row's own
 * message, not wiped by it (checks marked (u)).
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
$settings_parent = '7';
$log_notes = array();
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
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . $path; }
function get_term( $id, $taxonomy = '' ) {
	global $term_mode, $term_calls;
	$term_calls[] = array( $id, $taxonomy );
	switch ( $term_mode ) {
		case 'valid': return (object) array( 'term_id' => $id, 'name' => 'Moving Tips' );
		// Like WP: a term in another taxonomy comes back null when 'category' is asked for.
		case 'other_tax': return $taxonomy === 'category' ? null : (object) array( 'term_id' => $id, 'name' => 'A Tag' );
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
class Ratesight_Options { public static function get( string $key ) { return array( 'post_status' => 'publish', 'page_status' => 'publish', 'parent_category' => $GLOBALS['settings_parent'] )[ $key ] ?? ''; } }
class Ratesight_Logger {
	const STATUS_PENDING = 'pending'; const STATUS_MODIFIED = 'modified'; const STATUS_FAILED = 'failed';
	public static int $next = 60;
	public static function log_pending() { return ++self::$next; }
	public static function log_update( $log_id = 0, $post_id = 0, $status = '', $notes = '' ) { global $log_notes; $log_notes[] = array( (int) $post_id, (string) $notes ); }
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
function create_with( string $mode, string $slug, array $extra = array(), string $parent = '7' ) {
	global $term_mode, $term_calls, $resolve_calls, $warnings, $settings_parent, $log_notes;
	$term_mode = $mode;
	$settings_parent = $parent;
	$term_calls = $resolve_calls = $warnings = $log_notes = array();
	$body    = json_encode( array_merge( array( 'title' => 'Houston Moving Checklist', 'slug' => $slug, 'article' => '<p>x</p>', 'child_category' => 'Houston' ), $extra ) );
	$request = new WP_REST_Request( 'POST', '/ratesight/v1/create-page', $body, array( 'x-ratesight-signature' => 'sha256=' . hash_hmac( 'sha256', $body, 'fixture-secret' ) ) );
	$auth    = Ratesight_Request_Auth::authorize_mutation( $request );
	return $auth === true ? ( new Ratesight_Webhook_Handler() )->handle_request( $request ) : $auth;
}

// (a) Valid configured term: its name is the effective parent.
$r = create_with( 'valid', 'checklist-valid' );
check_parent( '(a) valid term: 200 created', $r->status === 200 && ( $r->data['ok'] ?? false ) === true );
check_parent( '(a) valid term: get_term asked for the configured id once', $term_calls === array( array( 7, 'category' ) ) );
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

// Activity Log note when the Settings parent cannot be found as a post category.
const FIX_URL = 'https://example.test/wp-admin/admin.php?page=ratesight&tab=seo-pages';
function parent_note( int $post_id ): ?string {
	global $log_notes;
	foreach ( $log_notes as [ $pid, $n ] ) {
		if ( str_contains( $n, 'Parent category set in Settings' ) ) return $pid === $post_id ? $n : 'WRONG POST ID ' . $pid;
	}
	return null;
}
function no_parent_note(): bool {
	global $log_notes;
	foreach ( $log_notes as [ , $n ] ) { if ( str_contains( $n, 'Parent category set in Settings' ) ) return false; }
	return true;
}
$expected_note = 'Parent category set in Settings (ID 7) was not found as a post category — the post was filed without a parent. Fix: on the Publishing tab (' . FIX_URL . '), choose a parent category.';
foreach ( array( 'null' => 'missing term', 'wp_error' => 'WP_Error', 'false' => 'false', 'other_tax' => 'term in another taxonomy' ) as $mode => $label ) {
	$r = create_with( $mode, 'note-' . str_replace( '_', '-', $mode ) );
	$pid = (int) ( $r->data['id'] ?? 0 );
	check_parent( "(n) {$label}: 200 created", $r->status === 200 && ( $r->data['ok'] ?? false ) === true && $pid > 0 );
	check_parent( "(n) {$label}: note on the row with the post id, ID and settings URL", parent_note( $pid ) === $expected_note );
	check_parent( "(n) {$label}: filed without a parent (empty name, settings id passed through)", $resolve_calls === array( array( 'Houston', 7, '' ) ) );
	check_parent( "(n) {$label}: get_term called once with 'category'", $term_calls === array( array( 7, 'category' ) ) && $warnings === array() );
}
$r = create_with( 'valid', 'note-valid' );
check_parent( '(n) valid category: no note', $r->status === 200 && no_parent_note() );
$r = create_with( 'null', 'note-payload', array( 'parent_category' => 'Local Guides' ) );
check_parent( '(n) payload parent_category given: no note', $r->status === 200 && no_parent_note() && $term_calls === array() );
$r = create_with( 'null', 'note-unset', array(), '' );
check_parent( '(n) no Settings parent (unset): no note, get_term not called, 200', $r->status === 200 && no_parent_note() && $term_calls === array() );
$r = create_with( 'null', 'note-zero', array(), '0' );
check_parent( '(n) Settings parent 0: no note, get_term not called, 200', $r->status === 200 && no_parent_note() && $term_calls === array() && $resolve_calls === array( array( 'Houston', 0, '' ) ) );

// (u) CRM (trusted publisher) and unsigned-draft paths: their own log_update must keep the parent note.
function unsigned_with( string $mode, string $title, string $addr ) {
	global $term_mode, $term_calls, $resolve_calls, $warnings, $settings_parent, $log_notes, $options;
	$term_mode = $mode;
	$settings_parent = '7';
	$term_calls = $resolve_calls = $warnings = $log_notes = array();
	$options['ratesight_unsigned_draft_window'] = $options['ratesight_trusted_publisher_window'] = array();
	$_SERVER['REMOTE_ADDR'] = $addr;
	$request = new WP_REST_Request( 'POST', '/ratesight/v1/create-page', json_encode( array( 'title' => $title, 'article' => '<p>x</p>', 'child_category' => 'Houston' ) ) );
	$auth    = Ratesight_Request_Auth::authorize_mutation( $request );
	$_SERVER['REMOTE_ADDR'] = '198.51.100.21';
	return $auth === true ? ( new Ratesight_Webhook_Handler() )->handle_request( $request ) : $auth;
}
function final_row_notes( int $post_id ): ?string {
	global $log_notes;
	if ( ! $log_notes ) return null;
	[ $pid, $n ] = end( $log_notes );
	return $pid === $post_id ? $n : 'WRONG POST ID ' . $pid;
}
$paths = array(
	'CRM'      => array( Ratesight_Request_Auth::TRUSTED_PUBLISHER_ADDRESSES[0], 'trusted_publisher', 'Ratesight CRM post: created as a new post (request %s).' ),
	'unsigned' => array( '198.51.100.22', 'unsigned_draft', 'Unsigned request: created as a new draft only (request %s).' ),
);
foreach ( $paths as $label => [ $addr, $flag, $format ] ) {
	$r   = unsigned_with( 'null', "Parent Missing {$label}", $addr );
	$pid = (int) ( $r->data['id'] ?? 0 );
	$own = sprintf( $format, (string) ( $r->data['request_id'] ?? '' ) );
	check_parent( "(u) {$label}: missing Settings parent, 200 on the {$label} path", $r instanceof WP_REST_Response && $r->status === 200 && ( $r->data[ $flag ] ?? false ) === true && $pid > 0 && $warnings === array() );
	check_parent( "(u) {$label}: final row notes keep the path message first and the parent note", final_row_notes( $pid ) === $own . ' | ' . $expected_note );
	$r   = unsigned_with( 'valid', "Parent Valid {$label}", $addr );
	$pid = (int) ( $r->data['id'] ?? 0 );
	$own = sprintf( $format, (string) ( $r->data['request_id'] ?? '' ) );
	check_parent( "(u) {$label}: valid parent, final row notes equal the path message exactly", $r instanceof WP_REST_Response && ( $r->data[ $flag ] ?? false ) === true && final_row_notes( $pid ) === $own && no_parent_note() );
}

// (d) Payload parent_category given: get_term not consulted, payload value used.
$r = create_with( 'wp_error', 'checklist-payload', array( 'parent_category' => 'Local Guides' ) );
check_parent( '(d) payload parent: get_term not called', $term_calls === array() );
check_parent( '(d) payload parent: category resolved with the payload value', $resolve_calls === array( array( 'Houston', 7, 'Local Guides' ) ) && $r->status === 200 && $warnings === array() );

echo PHP_EOL . ( $failures === 0 ? "ALL {$checks} CHECKS PASSED" : "{$failures} of {$checks} CHECKS FAILED" ) . PHP_EOL;
exit( $failures === 0 ? 0 : 1 );
