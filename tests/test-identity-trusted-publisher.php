<?php
/**
 * POST /create-page from the trusted publisher (the Ratesight CRM, admitted unsigned by
 * Ratesight_Request_Auth from its fixed address, with this site's CRM key when one is sent
 * or required) inserts the post as the same publish identity as a signed create, so a
 * must-use plugin rule that wp_die()s post inserts without a logged-in administrator,
 * editor or author no longer blocks it. A plain unsigned draft still gets no identity.
 * Every create path states the identity (or "no user" and why) on the Activity Log row:
 * success, WP_Error, throw, and the died note after wp_die()/exit/fatal (child processes).
 *
 * Same in-memory WordPress stubs as test-create-as-author.php.
 *
 * Run: php tests/test-identity-trusted-publisher.php (exit 0 = pass).
 */
define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'OBJECT', 'OBJECT' );

const RS_CANARY = 'CANARY-do-not-log-4c2e8d';

$mode      = $argv[1] ?? '';
$options   = array( 'ratesight_auth_mode' => 'observe_v2', 'ratesight_webhook_secret' => 'fixture-secret' );
$posts     = array();
$meta      = array(); // post id => key => value
$next_id   = 800;
$events    = array();
$rows      = array(); // log id => array( status, post_id, notes )
$wp_filter = array();
$users     = array(); // id => user object
$multisite = false;
$current   = 0;       // current user id
$set_calls = array(); // every wp_set_current_user() id
$creator_mode = 'ok';
$rule_seen    = array(); // current user ids the site rule saw
const RS_CRM_ADDR = '67.199.171.44';
$_SERVER['REMOTE_ADDR'] = '198.51.100.20';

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
function update_post_meta( $id, $key, $value ) { global $meta; $meta[ $id ][ $key ] = $value; }
function get_post_meta( $id, $key, $single = false ) { global $meta; return $meta[ $id ][ $key ] ?? ''; }
function wp_set_object_terms() {}
function get_sample_permalink( $id ) { global $posts; return array( 'https://example.test/%postname%/', $posts[ $id ]['post_name'] ); }
function wp_schedule_single_event( $time, $hook, $args ) { global $events; $events[] = array( $hook, $args ); }
function spawn_cron() {}
function get_term() { return null; }
// Minimal hook API.
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) { global $wp_filter; static $n = 0; $wp_filter[ $hook ][ $priority ][ 'cb' . ( ++$n ) ] = array( 'function' => $cb, 'accepted_args' => $args ); return true; }
function add_action( $hook, $cb, $priority = 10, $args = 1 ) { return add_filter( $hook, $cb, $priority, $args ); }
function remove_filter( $hook, $cb, $priority = 10 ) { global $wp_filter; foreach ( $wp_filter[ $hook ][ $priority ] ?? array() as $id => $entry ) { if ( $entry['function'] === $cb ) unset( $wp_filter[ $hook ][ $priority ][ $id ] ); } return true; }
function apply_filters( $hook, $value, ...$args ) { global $wp_filter; $by = $wp_filter[ $hook ] ?? array(); ksort( $by ); foreach ( $by as $cbs ) { foreach ( $cbs as $e ) { $value = call_user_func( $e['function'], $value, ...$args ); } } return $value; }
function do_action( $hook, ...$args ) { global $wp_filter; $by = $wp_filter[ $hook ] ?? array(); ksort( $by ); foreach ( $by as $cbs ) { foreach ( $cbs as $e ) { call_user_func_array( $e['function'], $args ); } } }
// wp_die() in tests throws so the parent process survives; children use real exit().
class Rs_Test_Died extends Exception {}
function wp_die( $message = '' ) {
	global $mode;
	if ( str_ends_with( (string) $mode, '-die' ) ) {
		// Like WordPress: the (guard-wrapped) handler runs, then the request ends.
		$handler = apply_filters( 'wp_die_json_handler', 'rs_test_die_handler' );
		call_user_func( $handler, $message );
		exit;
	}
	throw new Rs_Test_Died( (string) $message );
}
function rs_test_die_handler( $message ) { echo "\nDIED\n"; exit; }
// Users.
function get_current_user_id() { global $current; return $current; }
function wp_set_current_user( $id ) { global $current, $set_calls; $current = (int) $id; $set_calls[] = (int) $id; return (object) array( 'ID' => (int) $id ); }
function get_user_by( $field, $value ) { global $users; return $field === 'id' && isset( $users[ (int) $value ] ) ? $users[ (int) $value ] : false; }
function user_can( $user, $cap ) { return is_object( $user ) && in_array( $cap, $user->caps, true ); }
$get_users_args = array();
$stale_users    = array(); // returned by every get_users() call whatever the role (a stale/filtered query result)
function get_current_blog_id() { return 3; }
function get_users( $args ) {
	global $users, $get_users_args, $stale_users;
	$get_users_args[] = $args;
	$found = is_string( $args['role'] ?? null ) ? array_values( array_filter( $users, static fn( $u ) => in_array( $args['role'], $u->roles, true ) ) ) : array();
	return array_merge( $stale_users, $found );
}
function is_multisite() { global $multisite; return $multisite; }
function is_user_member_of_blog( $id ) { global $users; return empty( $users[ $id ]->other_site ); }
function add_user( int $id, string $login, string $role, array $extra = array() ): void {
	global $users;
	$caps = array(
		'administrator' => array( 'edit_posts', 'publish_posts', 'manage_options' ),
		'editor'        => array( 'edit_posts', 'publish_posts' ),
		'author'        => array( 'edit_posts', 'publish_posts' ),
		'contributor'   => array( 'edit_posts' ),
		'subscriber'    => array(),
	)[ $role ];
	$users[ $id ] = (object) array_merge( array( 'ID' => $id, 'user_login' => $login, 'roles' => array( $role ), 'caps' => $caps, 'spam' => 0, 'deleted' => 0 ), $extra );
}

/** The site rule: like the must-use plugin, posts need a logged-in administrator, editor or author. */
function rs_site_rule_allows(): bool {
	global $users, $current;
	$u = $users[ $current ] ?? null;
	return $u && array_intersect( array( 'administrator', 'editor', 'author' ), $u->roles );
}
function rs_site_rule( $data ) {
	global $rule_seen, $current;
	$rule_seen[] = $current;
	if ( ( $data['post_type'] ?? '' ) === 'post' && ! rs_site_rule_allows() ) {
		wp_die( 'Programmatic post creation is blocked.' );
	}
	return $data;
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
class Ratesight_Options {
	public static function get( string $key ) { return array( 'post_status' => 'publish', 'page_status' => 'publish' )[ $key ] ?? ''; }
	public static function option_name( string $key ) { return $key === 'post_author' ? 'ratesight_post_author' : ''; }
}
class Ratesight_Logger {
	const STATUS_PENDING = 'pending'; const STATUS_MODIFIED = 'modified'; const STATUS_FAILED = 'failed';
	public static int $next = 80;
	public static array $errors = array();
	public static function log_pending() { global $rows; $id = ++self::$next; $rows[ $id ] = array( 'pending', null, null ); self::emit( $id ); return $id; }
	public static function log_update( int $log_id, int $post_id, string $status, string $notes = '' ) {
		global $rows;
		$rows[ $log_id ] = array( $status, $post_id, $notes !== '' ? $notes : ( $rows[ $log_id ][2] ?? null ) );
		self::emit( $log_id );
	}
	public static function write_progress_note( int $log_id, ?string $notes, ?string $expected ): bool {
		global $rows;
		$ok = isset( $rows[ $log_id ] ) && $rows[ $log_id ][0] === 'pending' && $rows[ $log_id ][2] === $expected;
		if ( $ok ) $rows[ $log_id ][2] = $notes;
		self::emit( $log_id );
		return $ok;
	}
	public static function log_error( $message ) { self::$errors[] = $message; }
	private static function emit( int $id ) { global $rows, $mode; if ( $mode !== '' ) { echo "\nROW:" . json_encode( $rows[ $id ] ) . "\n"; flush(); } }
}
class Ratesight_Category_Handler { public function resolve() { return 0; } }
class Ratesight_Post_Creator {
	public function create( array $args ) {
		global $posts, $next_id, $creator_mode;
		$data = apply_filters( 'wp_insert_post_data', array( 'post_type' => $args['post_type'], 'post_title' => $args['title'] ) );
		if ( $creator_mode === 'wp_error' ) return new WP_Error( 'rs_insert_failed', 'Could not insert post: duplicate slug.' );
		if ( $creator_mode === 'throw' ) throw new RuntimeException( 'Database went away' );
		if ( $creator_mode === 'exit' || $creator_mode === 'fatal' ) {
			// Runs after the guard's shutdown function (registered later).
			register_shutdown_function( static function () { echo "\nUSER-AT-END:" . get_current_user_id() . "\n"; } );
			echo "\nUSER-IN-INSERT:" . get_current_user_id() . "\n";
			if ( $creator_mode === 'exit' ) exit;
			$a = array(); while ( true ) { $a[] = str_repeat( 'x', 1048576 ); } // real fatal: memory limit
		}
		$id = $next_id++;
		$posts[ $id ] = array( 'ID' => $id, 'post_name' => $args['slug'], 'post_type' => $data['post_type'], 'post_status' => 'draft', 'post_title' => $args['title'], 'post_content' => $args['article'], 'post_excerpt' => $args['summary'] );
		return $id;
	}
}
function wp_update_post( $args, $wp_error = false ) {
	global $posts;
	$p = $posts[ $args['ID'] ];
	apply_filters( 'wp_insert_post_data', array( 'post_type' => $p['post_type'] ) );
	$posts[ $args['ID'] ] = array_merge( $p, $args );
	return $args['ID'];
}
class Ratesight_SEO_Writer { public function write( $id, $title = null, $desc = null ) { global $current; if ( $current === 7 ) throw new LogicException( 'SEO writer ran as the publish identity' ); } }
class Ratesight_Layout_Writer { public function write( $id ) {} }
class Ratesight_Title_Writer { public function write( $id ) {} }
class Ratesight_Link_Manager { public static function reapply_manual_links() {} }
class Ratesight_Recovery_Log { public static function log() { return 'x'; } }

require __DIR__ . '/../includes/class-ratesight-request-auth.php';
require __DIR__ . '/../includes/class-ratesight-crm-publish.php';
require __DIR__ . '/../includes/class-ratesight-create-guard.php';
require __DIR__ . '/../includes/class-ratesight-publish-identity.php';
require __DIR__ . '/../includes/class-ratesight-webhook-handler.php';

function signed_create( array $payload ) {
	$body    = json_encode( $payload );
	$request = new WP_REST_Request( 'POST', '/ratesight/v1/create-page', $body, array( 'x-ratesight-signature' => 'sha256=' . hash_hmac( 'sha256', $body, 'fixture-secret' ) ) );
	$auth    = Ratesight_Request_Auth::authorize_mutation( $request );
	return $auth === true ? ( new Ratesight_Webhook_Handler() )->handle_request( $request ) : $auth;
}
function unsigned_create( array $payload, array $headers = array() ) {
	$request = new WP_REST_Request( 'POST', '/ratesight/v1/create-page', json_encode( $payload ), $headers );
	$auth    = Ratesight_Request_Auth::authorize_mutation( $request );
	return array( $auth, $auth === true ? ( new Ratesight_Webhook_Handler() )->handle_request( $request ) : null );
}
function payload( string $slug, array $extra = array() ): array {
	return array_merge( array( 'title' => 'Houston Movers', 'slug' => $slug, 'article' => '<p>' . RS_CANARY . '</p>', 'summary' => 'secret ' . RS_CANARY ), $extra );
}
function reset_users(): void {
	global $users, $multisite, $options;
	$users     = array();
	$multisite = false;
	unset( $options['ratesight_post_author'] );
}

function crm_create( array $payload, array $headers = array(), string $addr = RS_CRM_ADDR ) {
	global $options;
	$options['ratesight_unsigned_draft_window'] = $options['ratesight_trusted_publisher_window'] = array();
	$_SERVER['REMOTE_ADDR'] = $addr;
	try {
		[ $auth, $response ] = unsigned_create( $payload, $headers );
	} finally {
		$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
	}
	return array( $auth, $response );
}
function plain_unsigned( array $payload ) {
	global $options;
	$options['ratesight_unsigned_draft_window'] = array();
	return unsigned_create( $payload );
}
function last_row(): array { global $rows; return $rows[ Ratesight_Logger::$next ]; }
const ADMIN_TEXT = 'Created as administrator admin2 (ID 2) because no editor or author exists; choose a Post Author in Ratesight settings to change this.';

// ---------------------------------------------------------------------------
// Child modes: the insert ends the process inside the identity window, or the site rule
// really wp_die()s (WordPress-style: handler, then exit).
// ---------------------------------------------------------------------------
if ( $mode !== '' ) {
	add_filter( 'wp_insert_post_data', 'rs_site_rule' );
	if ( $mode === 'tp-exit' || $mode === 'tp-fatal' ) {
		add_user( 1, 'siteadmin', 'administrator' );
		add_user( 7, 'ed7', 'editor' );
		$creator_mode = substr( $mode, 3 );
		crm_create( payload( 'child-' . $mode ) );
	} elseif ( $mode === 'tp-none-die' ) {
		add_user( 5, 'con5', 'contributor' ); // nobody can publish: no identity, the rule kills it
		crm_create( payload( 'child-' . $mode ) );
	} elseif ( $mode === 'tp-ok-die' ) {
		add_user( 2, 'admin2', 'administrator' ); // identity available: the rule lets it through
		crm_create( payload( 'child-' . $mode ) );
	} elseif ( $mode === 'unsigned-die' ) {
		add_user( 7, 'ed7', 'editor' );
		plain_unsigned( array( 'title' => 'Unsigned page', 'article' => 'x' ) );
	}
	echo "\nHANDLER-RETURNED\n";
	exit( 0 );
}

$failures = 0;
$checks   = 0;
function check_tp( string $name, bool $ok ): void {
	global $failures, $checks;
	$checks++;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}

// ---------------------------------------------------------------------------
// 1. Trusted publisher with the site rule active, per site setup.
// ---------------------------------------------------------------------------
$setups = array(
	'only administrators' => array( static function () { add_user( 6, 'admin6', 'administrator' ); add_user( 2, 'admin2', 'administrator' ); add_user( 5, 'con5', 'contributor' ); }, 2, ADMIN_TEXT ),
	'editor present'      => array( static function () { add_user( 1, 'siteadmin', 'administrator' ); add_user( 12, 'ed12', 'editor' ); add_user( 7, 'ed7', 'editor' ); add_user( 3, 'au3', 'author' ); }, 7, 'Created as user ed7 (role editor).' ),
	'authors only'        => array( static function () { add_user( 1, 'siteadmin', 'administrator' ); add_user( 9, 'au9', 'author' ); add_user( 4, 'au4', 'author' ); }, 4, 'Created as user au4 (role author).' ),
	'setting saved'       => array( static function () { global $options; add_user( 1, 'siteadmin', 'administrator' ); add_user( 7, 'ed7', 'editor' ); add_user( 3, 'au3', 'author' ); $options['ratesight_post_author'] = 3; }, 3, 'Created as user au3 (role author).' ),
	'setting = admin'     => array( static function () { global $options; add_user( 1, 'siteadmin', 'administrator' ); add_user( 7, 'ed7', 'editor' ); $options['ratesight_post_author'] = 1; }, 1, 'Created as user siteadmin (role administrator).' ),
);
foreach ( $setups as $label => [ $setup, $uid, $text ] ) {
	reset_users();
	$setup();
	$wp_filter = array();
	add_filter( 'wp_insert_post_data', 'rs_site_rule' );
	$current   = 0;
	$set_calls = $rule_seen = array();
	[ $auth, $response ] = crm_create( payload( 'tp-' . sanitize_title( $label ) ) );
	$pid = (int) ( $response->data['id'] ?? 0 );
	$rid = (string) ( $response->data['request_id'] ?? '' );
	check_tp( "(1) {$label}: admitted as the trusted publisher, 200, post created", $auth === true && $response->status === 200 && ( $response->data['trusted_publisher'] ?? false ) === true && $pid > 0 );
	check_tp( "(1) {$label}: the site rule saw user {$uid} (not blocked)", $rule_seen === array( $uid ) );
	check_tp( "(1) {$label}: identity restored after success (set once, restored once)", $current === 0 && $set_calls === array( $uid, 0 ) );
	check_tp( "(1) {$label}: row note states the identity", last_row() === array( 'pending', $pid, 'Ratesight CRM post: created as a new post (request ' . $rid . '). ' . $text ) );
	check_tp( "(1) {$label}: _rs_created_as_user meta set (deferred publish uses an identity)", ( $meta[ $pid ]['_rs_created_as_user'] ?? null ) === $uid );
	check_tp( "(1) {$label}: post not forced to draft (status from the request/site setting)", ! isset( $meta[ $pid ]['_rs_request_status'] ) || $meta[ $pid ]['_rs_request_status'] !== 'draft' );
	$blocked = false;
	try { rs_site_rule( array( 'post_type' => 'post' ) ); } catch ( Rs_Test_Died $e ) { $blocked = true; }
	check_tp( "(1) {$label}: after the create the rule blocks again (identity not left behind)", $blocked );

	// Deferred publish / retry of this post under the same rule.
	$set_calls = array();
	$died      = false;
	try { Ratesight_Publish_Identity::run_for_created_post( $pid, static fn() => wp_update_post( array( 'ID' => $pid, 'post_status' => 'publish' ), true ) ); } catch ( Rs_Test_Died $e ) { $died = true; }
	check_tp( "(1) {$label}: deferred publish flips the status as the identity, restored", ! $died && $set_calls === array( $uid, 0 ) && $posts[ $pid ]['post_status'] === 'publish' );
}

// ---------------------------------------------------------------------------
// 2. Plain unsigned drafts never get an identity; notes say so.
// ---------------------------------------------------------------------------
reset_users();
add_user( 1, 'siteadmin', 'administrator' );
add_user( 7, 'ed7', 'editor' );
$wp_filter = array();
$set_calls = $rule_seen = array();
[ $auth, $response ] = plain_unsigned( array( 'title' => 'Unsigned ok', 'article' => 'x' ) );
$pid = (int) ( $response->data['id'] ?? 0 );
check_tp( '(2a) unsigned draft (no rule): created as before, no user switch, no created-as meta', $auth === true && $response->status === 200 && ( $response->data['unsigned_draft'] ?? false ) === true && $set_calls === array() && ! isset( $meta[ $pid ]['_rs_created_as_user'] ) );
check_tp( '(2b) unsigned draft success note: "Created as no user (unsigned draft)."', last_row() === array( 'pending', $pid, 'Unsigned request: created as a new draft only (request ' . $response->data['request_id'] . '). Created as no user (unsigned draft).' ) );
add_filter( 'wp_insert_post_data', 'rs_site_rule' );
$rule_seen = array();
[ $auth, $response ] = plain_unsigned( array( 'title' => 'Unsigned blocked', 'article' => 'x' ) );
check_tp( '(2c) unsigned draft with the rule: still blocked, never elevated', $auth === true && $response->status === 500 && $rule_seen === array( 0 ) && $set_calls === array() );
check_tp( '(2d) unsigned blocked note states no user', last_row()[0] === 'failed' && str_starts_with( (string) last_row()[2], 'Post creation threw Rs_Test_Died' ) && str_ends_with( (string) last_row()[2], ' Created as no user (unsigned draft).' ) );

// Not trusted: CRM address but a wrong key; a key from another address. Both plain drafts.
$options['ratesight_crm_publisher_key'] = 'right-key-fixture-0123456789abcdefghijkl';
$set_calls = $rule_seen = array();
[ $auth, $response ] = crm_create( array( 'title' => 'Wrong key', 'article' => 'x' ), array( 'x-ratesight-crm-key' => 'wrong-key-fixture' ) );
check_tp( '(2e) CRM address with a wrong CRM key: plain draft, no identity, still blocked', $auth === true && $response->status === 500 && $rule_seen === array( 0 ) && $set_calls === array() && str_ends_with( (string) last_row()[2], ' Created as no user (unsigned draft).' ) );
$rule_seen = array();
[ $auth, $response ] = crm_create( array( 'title' => 'Key elsewhere', 'article' => 'x' ), array(), '198.51.100.77' );
check_tp( '(2f) another address: plain draft, no identity', $auth === true && $rule_seen === array( 0 ) && $set_calls === array() );
$options['ratesight_crm_posts_hold'] = 1;
$rule_seen = array();
[ $auth, $response ] = crm_create( array( 'title' => 'Opted out', 'article' => 'x' ) );
check_tp( '(2g) site opted out of CRM publishing: plain draft, no identity', $auth === true && ( $response->data['trusted_publisher'] ?? false ) !== true && $rule_seen === array( 0 ) && $set_calls === array() );
unset( $options['ratesight_crm_posts_hold'], $options['ratesight_crm_publisher_key'] );
$wp_filter = array();

// ---------------------------------------------------------------------------
// 3. Trusted publisher: WP_Error and throw restore the user; notes state the identity.
// ---------------------------------------------------------------------------
reset_users();
add_user( 1, 'siteadmin', 'administrator' );
add_user( 7, 'ed7', 'editor' );
add_filter( 'wp_insert_post_data', 'rs_site_rule' );
$creator_mode = 'wp_error';
$set_calls    = array();
[ , $response ] = crm_create( payload( 'tp-err' ) );
check_tp( '(3a) trusted WP_Error: failed row names the identity, user restored', last_row() === array( 'failed', 0, 'Could not insert post: duplicate slug. Created as user ed7 (role editor).' ) && $response->status === 500 && $current === 0 && $set_calls === array( 7, 0 ) );
$creator_mode = 'throw';
$set_calls    = array();
[ , $response ] = crm_create( payload( 'tp-throw' ) );
check_tp( '(3b) trusted throw: failed row names the identity, user restored', last_row() === array( 'failed', 0, 'Post creation threw RuntimeException: Database went away Created as user ed7 (role editor).' ) && $response->status === 500 && $current === 0 && $set_calls === array( 7, 0 ) );
$creator_mode = 'ok';

// No author-level user at all.
reset_users();
add_user( 5, 'con5', 'contributor' );
$wp_filter = array();
$set_calls = array();
[ , $response ] = crm_create( payload( 'tp-none' ) );
$pid = (int) ( $response->data['id'] ?? 0 );
check_tp( '(3c) trusted, nobody can publish, no rule: created as before + no-user warning', $response->status === 200 && $set_calls === array() && last_row() === array( 'pending', $pid, 'Ratesight CRM post: created as a new post (request ' . $response->data['request_id'] . '). Created as no user (no author-level user is available). | ' . Ratesight_Publish_Identity::NO_USER_NOTE ) );
add_filter( 'wp_insert_post_data', 'rs_site_rule' );
[ , $response ] = crm_create( payload( 'tp-none-rule' ) );
check_tp( '(3d) trusted, nobody can publish, rule: blocked, note says no user', $response->status === 500 && str_ends_with( (string) last_row()[2], ' Created as no user (no author-level user is available).' ) );
$wp_filter = array();

// ---------------------------------------------------------------------------
// 4. Resolution details on real-WordPress query shapes.
// ---------------------------------------------------------------------------
reset_users();
add_user( 2, 'admin2', 'administrator' );
$get_users_args = array();
$id = Ratesight_Publish_Identity::resolve();
check_tp( '(4a) only an administrator: resolved via the last resort', $id['id'] === 2 && $id['admin_fallback'] === true && Ratesight_Publish_Identity::label( $id ) === ADMIN_TEXT );
$roles_asked = array_map( static fn( $a ) => $a['role'] ?? null, $get_users_args );
check_tp( '(4b) get_users asked editor, author, administrator in order, single role string each', $roles_asked === array( 'editor', 'author', 'administrator' ) );
check_tp( '(4c) get_users never uses role__in / capability, passes this blog id, orders by ID ascending', array_reduce( $get_users_args, static fn( $ok, $a ) => $ok && ! isset( $a['role__in'] ) && ! isset( $a['capability'] ) && ( $a['blog_id'] ?? null ) === 3 && $a['orderby'] === 'ID' && $a['order'] === 'ASC', true ) );

// A stale result without the role on this site is never used.
reset_users();
add_user( 4, 'au4', 'author' );
$stale_users = array( (object) array( 'ID' => 1, 'user_login' => 'ghost', 'roles' => array( 'subscriber' ), 'caps' => array( 'edit_posts', 'publish_posts' ), 'spam' => 0, 'deleted' => 0 ) );
$id = Ratesight_Publish_Identity::resolve();
check_tp( '(4d) get_users result whose roles lack the role is skipped (author 4 used, not stale ID 1)', $id['id'] === 4 && $id['role'] === 'author' );
$stale_users = array( (object) array( 'ID' => 1, 'user_login' => 'ghost' ) ); // no roles property at all
check_tp( '(4e) result with no roles property is skipped', Ratesight_Publish_Identity::resolve()['id'] === 4 );
$stale_users = array();

// Multisite: spam administrator skipped, next administrator.
reset_users();
$multisite = true;
add_user( 2, 'admin2', 'administrator', array( 'spam' => 1 ) );
add_user( 8, 'admin8', 'administrator' );
$id = Ratesight_Publish_Identity::resolve();
check_tp( '(4f) multisite only administrators: spam one skipped, next by ID', $id['id'] === 8 && $id['admin_fallback'] === true );
reset_users();

// ---------------------------------------------------------------------------
// 5. Real child processes.
// ---------------------------------------------------------------------------
$run_child = static function ( string $mode ) {
	$out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -n -d display_errors=0 -d log_errors=0 -d memory_limit=48M ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $mode ) . ' 2>&1' );
	preg_match_all( '/^ROW:(.+)$/m', $out, $m );
	$last = $m[1] ? json_decode( end( $m[1] ), true ) : array( 'no row', null, $out );
	return array( $last, $out );
};
if ( ! function_exists( 'shell_exec' ) || ! is_executable( PHP_BINARY ) ) {
	check_tp( 'child processes: php binary available', false );
} else {
	foreach ( array( 'tp-exit', 'tp-fatal' ) as $child ) {
		[ $row, $out ] = $run_child( $child );
		check_tp( "(5) {$child}: inside the insert the user was the editor", str_contains( $out, 'USER-IN-INSERT:7' ) && ! str_contains( $out, 'HANDLER-RETURNED' ) );
		check_tp( "(5) {$child}: after the guard's shutdown the user is 0 again", str_contains( $out, 'USER-AT-END:0' ) );
		check_tp( "(5) {$child}: died note names the identity", ( $row[0] ?? '' ) === 'failed' && str_contains( (string) $row[2], 'Created as user ed7 (role editor).' ) && ! str_contains( (string) $row[2], RS_CANARY ) );
	}
	[ $row, $out ] = $run_child( 'tp-none-die' );
	check_tp( '(5) trusted, no user, rule wp_die()s: died note says no user and wp_die', ( $row[0] ?? '' ) === 'failed' && str_contains( (string) $row[2], 'while inserting the post. Created as no user (no author-level user is available).' ) && str_contains( (string) $row[2], 'wp_die() ended the request' ) && str_contains( $out, 'DIED' ) );
	[ $row, $out ] = $run_child( 'unsigned-die' );
	check_tp( '(5) plain unsigned, rule wp_die()s: died note says "Created as no user (unsigned draft)."', ( $row[0] ?? '' ) === 'failed' && str_contains( (string) $row[2], 'while inserting the post. Created as no user (unsigned draft).' ) && str_contains( (string) $row[2], 'wp_die() ended the request' ) );
	[ $row, $out ] = $run_child( 'tp-ok-die' );
	check_tp( '(5) trusted, only an administrator, real wp_die rule: not blocked, handler returned', str_contains( $out, 'HANDLER-RETURNED' ) && ! str_contains( $out, 'DIED' ) && ( $row[0] ?? '' ) === 'pending' && str_contains( (string) $row[2], ADMIN_TEXT ) );
}

check_tp( 'canary never appears in any row', ! str_contains( (string) json_encode( $rows ), RS_CANARY ) );

echo PHP_EOL . ( $failures === 0 ? "ALL {$checks} CHECKS PASSED" : "{$failures} of {$checks} CHECKS FAILED" ) . PHP_EOL;
exit( $failures === 0 ? 0 : 1 );
