<?php
/**
 * POST /create-page: a signed create inserts the post as a real author-level user
 * (Ratesight_Publish_Identity), so a site rule that wp_die()s post inserts without a
 * logged-in administrator/editor/author no longer kills it. The previous current user is
 * put back after success, a WP_Error, a throw, and (via the create guard's shutdown
 * function) after exit() or a fatal error inside the insert.
 *
 * Drives the real create-page handler, the real Ratesight_Create_Guard and the real
 * Ratesight_Publish_Identity against in-memory WordPress stubs (same pattern as
 * test-create-breadcrumbs.php). The "site rule" is a wp_insert_post_data filter shaped like
 * the must-use plugin found on a client site. Child modes (this file run with an argument)
 * really exit() or hit a fatal error inside the insert and print the current user after the
 * guard's shutdown function ran.
 *
 * Run: php tests/test-create-as-author.php (exit 0 = pass).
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
function wp_die( $message = '' ) { throw new Rs_Test_Died( (string) $message ); }
// Users.
function get_current_user_id() { global $current; return $current; }
function wp_set_current_user( $id ) { global $current, $set_calls; $current = (int) $id; $set_calls[] = (int) $id; return (object) array( 'ID' => (int) $id ); }
function get_user_by( $field, $value ) { global $users; return $field === 'id' && isset( $users[ (int) $value ] ) ? $users[ (int) $value ] : false; }
function user_can( $user, $cap ) { return is_object( $user ) && in_array( $cap, $user->caps, true ); }
function get_users( $args ) { global $users; return array_values( array_filter( $users, static fn( $u ) => in_array( $args['role'], $u->roles, true ) ) ); }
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

// ---------------------------------------------------------------------------
// Child modes: a signed create whose insert ends the process inside the identity window.
// ---------------------------------------------------------------------------
if ( $mode !== '' ) {
	add_user( 1, 'siteadmin', 'administrator' );
	add_user( 7, 'ed7', 'editor' );
	add_filter( 'wp_insert_post_data', 'rs_site_rule' );
	$creator_mode = $mode; // exit | fatal
	signed_create( payload( 'child-' . $mode ) );
	echo "\nHANDLER-RETURNED\n";
	exit( 0 );
}

$failures = 0;
$checks   = 0;
function check_aa( string $name, bool $ok ): void {
	global $failures, $checks;
	$checks++;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}

// ---------------------------------------------------------------------------
// 1. Resolution order.
// ---------------------------------------------------------------------------
reset_users();
add_user( 1, 'siteadmin', 'administrator' );
add_user( 12, 'ed12', 'editor' );
add_user( 7, 'ed7', 'editor' );
add_user( 3, 'au3', 'author' );
add_user( 9, 'au9', 'author' );
add_user( 20, 'sub20', 'subscriber' );
$id = Ratesight_Publish_Identity::resolve();
check_aa( '(1a) setting never saved: lowest-ID editor (built-in default 1 is not a choice)', $id['id'] === 7 && $id['source'] === 'editor' && $id['admin_fallback'] === false );

$options['ratesight_post_author'] = 9;
$id = Ratesight_Publish_Identity::resolve();
check_aa( '(1b) saved Post Author setting (ratesight_post_author) wins when it can publish', $id['id'] === 9 && $id['source'] === 'setting' );

$options['ratesight_post_author'] = 1;
$id = Ratesight_Publish_Identity::resolve();
check_aa( '(1c) a saved administrator Post Author is an explicit choice: used, no last-resort note', $id['id'] === 1 && $id['source'] === 'setting' && Ratesight_Publish_Identity::label( $id ) === 'Created as user siteadmin (role administrator).' );

$options['ratesight_post_author'] = 99;
check_aa( '(1d) saved user that no longer exists falls through to the editor', Ratesight_Publish_Identity::resolve()['id'] === 7 );
$options['ratesight_post_author'] = 20;
check_aa( '(1e) saved user that cannot publish (subscriber) falls through to the editor', Ratesight_Publish_Identity::resolve()['id'] === 7 );
$options['ratesight_post_author'] = 0;
check_aa( '(1f) saved 0 falls through to the editor', Ratesight_Publish_Identity::resolve()['id'] === 7 );
unset( $options['ratesight_post_author'] );

$multisite = true;
$users[7]->spam = 1;
check_aa( '(1g) multisite: spam editor skipped, next editor by ID', Ratesight_Publish_Identity::resolve()['id'] === 12 );
$users[12]->deleted = 1;
check_aa( '(1h) multisite: deleted editor skipped, then lowest-ID author', Ratesight_Publish_Identity::resolve()['id'] === 3 );
$options['ratesight_post_author'] = 9;
$users[9]->other_site = true;
check_aa( '(1i) multisite: saved user who is not a member of this site falls through', Ratesight_Publish_Identity::resolve()['id'] === 3 );
reset_users();

add_user( 1, 'siteadmin', 'administrator' );
add_user( 9, 'au9', 'author' );
add_user( 4, 'au4', 'author' );
add_user( 5, 'con5', 'contributor' );
check_aa( '(1j) no editor: lowest-ID author, never the administrator', Ratesight_Publish_Identity::resolve()['id'] === 4 );
$users[4]->caps = array( 'edit_posts' ); // role kept, publish_posts removed
check_aa( '(1k) author whose publish_posts was removed is skipped', Ratesight_Publish_Identity::resolve()['id'] === 9 );

reset_users();
add_user( 6, 'admin6', 'administrator' );
add_user( 2, 'admin2', 'administrator' );
add_user( 5, 'con5', 'contributor' );
$id = Ratesight_Publish_Identity::resolve();
check_aa( '(1l) no editor or author at all: lowest-ID administrator as last resort', $id['id'] === 2 && $id['source'] === 'administrator' && $id['admin_fallback'] === true );
check_aa( '(1m) last-resort administrator label says so', Ratesight_Publish_Identity::label( $id ) === 'Created as administrator admin2 (ID 2) because no editor or author exists; choose a Post Author in Ratesight settings to change this.' );

reset_users();
add_user( 5, 'con5', 'contributor' );
add_user( 8, 'sub8', 'subscriber' );
check_aa( '(1n) nobody can publish: null', Ratesight_Publish_Identity::resolve() === null );

check_aa( '(1o) email-shaped login is never written: ID instead', Ratesight_Publish_Identity::label( array( 'id' => 14, 'login' => 'owner@client.example', 'role' => 'editor', 'admin_fallback' => false ) ) === 'Created as user ID 14 (role editor).' );
check_aa( '(1o2) email-shaped last-resort administrator: ID once, never the login', Ratesight_Publish_Identity::label( array( 'id' => 14, 'login' => 'owner@client.example', 'role' => 'administrator', 'admin_fallback' => true ) ) === 'Created as administrator ID 14 because no editor or author exists; choose a Post Author in Ratesight settings to change this.' );
check_aa( '(1p) plain login label', Ratesight_Publish_Identity::label( array( 'id' => 7, 'login' => 'ed7', 'role' => 'editor', 'admin_fallback' => false ) ) === 'Created as user ed7 (role editor).' );

// ---------------------------------------------------------------------------
// 2. Signed create through the real handler with the site rule active.
// ---------------------------------------------------------------------------
reset_users();
add_user( 1, 'siteadmin', 'administrator' );
add_user( 7, 'ed7', 'editor' );
add_user( 3, 'au3', 'author' );
$wp_filter = array();
add_filter( 'wp_insert_post_data', 'rs_site_rule' );

$current   = 0;
$set_calls = array();
$rule_seen = array();
$response  = signed_create( payload( 'aa-ok', array( 'post_author' => 1, 'author' => 1 ) ) );
$log_id    = Ratesight_Logger::$next;
$post_id   = $response->data['id'] ?? 0;
check_aa( '(2a) site rule no longer blocks a signed create: 200, post created', $response->status === 200 && $post_id > 0 && isset( $posts[ $post_id ] ) );
check_aa( '(2b) the insert ran as the editor (payload author fields ignored)', $rule_seen === array( 7 ) );
check_aa( '(2c) current user restored to 0 after success (set once, restored once)', $current === 0 && $set_calls === array( 7, 0 ) );
check_aa( '(2d) success row: pending, post id NULL (as before), notes state the identity and role', $rows[ $log_id ] === array( 'pending', null, 'Created as user ed7 (role editor).' ) );
check_aa( '(2e) post meta _rs_created_as_user = 7', ( $meta[ $post_id ]['_rs_created_as_user'] ?? null ) === 7 );
check_aa( '(2f) SEO/layout/title writers ran outside the identity window', ! str_contains( (string) json_encode( $rows ), 'SEO writer ran as the publish identity' ) );

$blocked = false;
try { rs_site_rule( array( 'post_type' => 'post' ) ); } catch ( Rs_Test_Died $e ) { $blocked = true; }
check_aa( '(2g) after the create the site rule blocks again (identity not left behind)', $blocked );

$current   = 42; // e.g. a cookie-authenticated user on the request
$set_calls = array();
add_user( 42, 'shopmgr', 'subscriber' );
signed_create( payload( 'aa-prev' ) );
check_aa( '(2h) a non-zero previous current user is put back', $current === 42 && $set_calls === array( 7, 42 ) );
$current = 0;

// WP_Error from the insert.
$creator_mode = 'wp_error';
$set_calls    = array();
$response     = signed_create( payload( 'aa-err' ) );
$log_id       = Ratesight_Logger::$next;
check_aa( '(2i) WP_Error: row failed with the reason and the acting user', $rows[ $log_id ] === array( 'failed', 0, 'Could not insert post: duplicate slug. Created as user ed7 (role editor).' ) );
check_aa( '(2j) WP_Error: response unchanged (500, error message), current user restored', $response->status === 500 && $response->data['message'] === 'Could not insert post: duplicate slug.' && $current === 0 && $set_calls === array( 7, 0 ) );

// Throw from the insert.
$creator_mode = 'throw';
$set_calls    = array();
$response     = signed_create( payload( 'aa-throw' ) );
$log_id       = Ratesight_Logger::$next;
check_aa( '(2k) throw: row failed with class, message and the acting user', $rows[ $log_id ] === array( 'failed', 0, 'Post creation threw RuntimeException: Database went away Created as user ed7 (role editor).' ) );
check_aa( '(2l) throw: generic 500, current user restored', $response->status === 500 && $response->data['message'] === 'Post creation failed. The reason is in the Activity Log on this site.' && $current === 0 && $set_calls === array( 7, 0 ) );
$creator_mode = 'ok';

// Nobody to act as: created exactly as before (no user) with a warning note.
reset_users();
add_user( 5, 'con5', 'contributor' );
$wp_filter = array(); // a site without the rule
$set_calls = array();
$before    = count( $posts );
$response  = signed_create( payload( 'aa-none' ) );
$log_id    = Ratesight_Logger::$next;
$none_id   = $response->data['id'] ?? 0;
check_aa( '(2m) no author-level user: created as before (200, same response keys), no user switch', $response->status === 200 && array_keys( $response->data ) === array( 'ok', 'created', 'updated', 'id', 'url', 'content_hash' ) && count( $posts ) === $before + 1 && $set_calls === array() && ! isset( $meta[ $none_id ]['_rs_created_as_user'] ) );
check_aa( '(2n) no author-level user: the row says no user and carries the warning note', $rows[ $log_id ] === array( 'pending', $none_id, 'Created as no user (no author-level user is available). | Created without a user: no author-level user is available to publish as. Create an editor or author user, or choose a Post Author in Ratesight settings; sites that block logged-out post creation will reject this.' ) );
add_filter( 'wp_insert_post_data', 'rs_site_rule' );
$rule_seen = array();
$response  = signed_create( payload( 'aa-none-rule' ) );
$log_id    = Ratesight_Logger::$next;
check_aa( '(2o) no user on a site that blocks logged-out creation: still blocked, as on main (no identity)', $response->status === 500 && $rule_seen === array( 0 ) && $set_calls === array() && str_starts_with( (string) $rows[ $log_id ][2], 'Post creation threw Rs_Test_Died' ) );
$wp_filter = array();

// ---------------------------------------------------------------------------
// 3. Unsigned / unauthenticated requests never get an identity.
// ---------------------------------------------------------------------------
reset_users();
add_user( 7, 'ed7', 'editor' );
$wp_filter = array(); // no site rule: the unsigned draft must still work exactly as before
$set_calls = array();
$rule_seen = array();
[ $auth, $response ] = unsigned_create( array( 'title' => 'Unsigned page', 'article' => 'x' ) );
$pid = $response->data['id'] ?? 0;
check_aa( '(3a) unsigned draft: created as before with no user switch and no created-as meta', $auth === true && $response->status === 200 && $set_calls === array() && ! isset( $meta[ $pid ]['_rs_created_as_user'] ) );
[ $auth ] = unsigned_create( array( 'title' => 'Bad sig', 'article' => 'x' ), array( 'x-ratesight-signature' => 'sha256=bad' ) );
check_aa( '(3b) invalid signature: refused before the handler, no user switch', $auth !== true && $set_calls === array() );
add_filter( 'wp_insert_post_data', 'rs_site_rule' );
$rule_seen = array();
[ $auth, $response ] = unsigned_create( array( 'title' => 'Unsigned blocked', 'article' => 'x' ) );
check_aa( '(3c) unsigned draft on a site with the rule: still blocked, never elevated', $auth === true && $response->status === 500 && $rule_seen === array( 0 ) && $set_calls === array() && str_starts_with( (string) $rows[ Ratesight_Logger::$next ][2], 'Post creation threw Rs_Test_Died' ) && ! str_contains( (string) $rows[ Ratesight_Logger::$next ][2], 'Created as user' ) && str_contains( (string) $rows[ Ratesight_Logger::$next ][2], 'Created as no user (unsigned draft).' ) );
$wp_filter = array();

// ---------------------------------------------------------------------------
// 4. Signed update of an existing post (same insert-data filter) and the deferred publish.
// ---------------------------------------------------------------------------
add_filter( 'wp_insert_post_data', 'rs_site_rule' );
$posts[ 950 ] = array( 'ID' => 950, 'post_name' => 'existing-post', 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Old', 'post_content' => 'old', 'post_excerpt' => '' );
$set_calls = array();
$rule_seen = array();
$response  = signed_create( payload( 'existing-post' ) );
check_aa( '(4a) signed update-by-slug: wp_update_post ran as the editor, user restored', $response->status === 200 && $response->data['updated'] === true && $rule_seen === array( 7 ) && $current === 0 && $set_calls === array( 7, 0 ) );

$set_calls = array();
$flip = static fn() => wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ), true );
Ratesight_Publish_Identity::run_for_created_post( $post_id, $flip );
check_aa( '(4b) deferred publish of a post created as a user: flipped as the identity, restored', $set_calls === array( 7, 0 ) && $current === 0 );
$set_calls = array();
$blocked = false;
try { Ratesight_Publish_Identity::run_for_created_post( $pid, static fn() => wp_update_post( array( 'ID' => $pid, 'post_status' => 'draft' ), true ) ); } catch ( Rs_Test_Died $e ) { $blocked = true; }
check_aa( '(4c) deferred publish of an unsigned draft (no created-as meta): no identity', $set_calls === array() && $blocked );
$wp_filter = array();

// ---------------------------------------------------------------------------
// 5. Guard: restore at shutdown, harmless when already restored, never undoes others.
// ---------------------------------------------------------------------------
Ratesight_Create_Guard::set_error_source( static fn() => null );
$rows[ 990 ] = array( 'pending', null, null );
$g = new Ratesight_Create_Guard( 990, false );
$current = 0;
$g->acting_as( 7, 'Created as user ed7.', 0 );
wp_set_current_user( 7 );
$g->begin( 'inserting the post' );
$g->on_shutdown();
check_aa( '(5a) request ended inside the window: shutdown puts user 0 back', $current === 0 );
check_aa( '(5b) died note names the acting user', str_starts_with( (string) $rows[990][2], 'Request ended before the post was finished, while inserting the post. Created as user ed7. memory_limit ' ) );

$g = new Ratesight_Create_Guard( 991, false );
$rows[ 991 ] = array( 'pending', null, null );
$g->acting_as( 7, 'Created as user ed7.', 0 );
wp_set_current_user( 7 );
wp_set_current_user( 0 );
$g->identity_restored();
wp_set_current_user( 55 ); // someone else logs a user in later in the request
$g->on_shutdown();
check_aa( '(5c) already restored: shutdown changes nothing', $current === 55 );

$g = new Ratesight_Create_Guard( 992, false );
$rows[ 992 ] = array( 'pending', null, null );
$g->acting_as( 7, 'Created as user ed7.', 0 );
wp_set_current_user( 55 ); // current user is no longer the acting user
$g->on_shutdown();
$g->on_shutdown();
check_aa( '(5d) current user is not the acting user: left alone; second shutdown call is a no-op', $current === 55 );
$g = new Ratesight_Create_Guard( 993, false );
$rows[ 993 ] = array( 'pending', null, null );
$g->note_identity( Ratesight_Publish_Identity::NO_USER_LABEL );
$g->begin( 'inserting the post' );
$g->on_shutdown();
check_aa( '(5e) died note of a signed create with no user says so', str_contains( (string) $rows[993][2], 'while inserting the post. Created as no user (no author-level user is available). memory_limit ' ) );
Ratesight_Create_Guard::set_error_source( null );
$current = 0;

// ---------------------------------------------------------------------------
// 6. Real child processes: exit() and a fatal error inside the insert.
// ---------------------------------------------------------------------------
$run_child = static function ( string $mode ) {
	$out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -n -d display_errors=0 -d log_errors=0 -d memory_limit=48M ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $mode ) . ' 2>&1' );
	preg_match_all( '/^ROW:(.+)$/m', $out, $m );
	$last = $m[1] ? json_decode( end( $m[1] ), true ) : array( 'no row', null, $out );
	return array( $last, $out );
};
if ( ! function_exists( 'shell_exec' ) || ! is_executable( PHP_BINARY ) ) {
	check_aa( 'child processes: php binary available', false );
} else {
	foreach ( array( 'exit', 'fatal' ) as $child ) {
		[ $row, $out ] = $run_child( $child );
		check_aa( "(6) child {$child}: inside the insert the user was the editor", str_contains( $out, 'USER-IN-INSERT:7' ) && ! str_contains( $out, 'HANDLER-RETURNED' ) );
		check_aa( "(6) child {$child}: after the guard's shutdown the user is 0 again", str_contains( $out, 'USER-AT-END:0' ) );
		check_aa( "(6) child {$child}: row failed and the note names the acting user", ( $row[0] ?? '' ) === 'failed' && str_contains( (string) $row[2], 'Created as user ed7 (role editor).' ) && ! str_contains( (string) $row[2], RS_CANARY ) );
	}
}

check_aa( 'canary never appears in any row', ! str_contains( (string) json_encode( $rows ), RS_CANARY ) );

echo PHP_EOL . ( $failures === 0 ? "ALL {$checks} CHECKS PASSED" : "{$failures} of {$checks} CHECKS FAILED" ) . PHP_EOL;
exit( $failures === 0 ? 0 : 1 );
