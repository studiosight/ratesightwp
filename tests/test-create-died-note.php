<?php
/**
 * POST /create-page: when creation dies or throws, the pending Activity Log row says why.
 *
 * Drives the real create-page handler and the real Ratesight_Create_Guard against
 * in-memory WordPress stubs (same pattern as test-unsigned-draft-create.php), and runs
 * small child PHP processes that really die (fatal error, memory limit, time limit, exit)
 * with an armed guard to prove the shutdown note is written.
 *
 * Run: php tests/test-create-died-note.php (exit 0 = pass).
 */
define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'OBJECT', 'OBJECT' );

const RS_CANARY = 'CANARY-do-not-log-7f3a91';

$options = array( 'ratesight_auth_mode' => 'observe_v2', 'ratesight_webhook_secret' => 'fixture-secret' );
$posts   = array();
$next_id = 500;
$events  = array();
$writes  = array();
$log     = array(); // log_update calls: array( log_id, post_id, status, note )
$creator_mode = 'ok';
$seo_mode     = 'ok';
$schedule_mode = 'ok';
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
function wp_update_post( $args ) { global $posts, $writes; $writes[] = array( 'update', $args ); $posts[ $args['ID'] ] = array_merge( $posts[ $args['ID'] ], $args ); return $args['ID']; }
function update_post_meta( $id, $key, $value ) { global $writes; $writes[] = array( 'meta', $id, $key, $value ); }
function wp_set_object_terms() {}
function get_sample_permalink( $id ) { global $posts; return array( 'https://example.test/%postname%/', $posts[ $id ]['post_name'] ); }
function wp_schedule_single_event( $time, $hook, $args ) {
	global $events, $schedule_mode;
	if ( $schedule_mode === 'throw' ) throw new RuntimeException( 'cron option write failed' );
	$events[] = array( $hook, $args );
}
function spawn_cron() {}
function get_term() { return null; }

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
class Ratesight_Options { public static function get( string $key ) { return array( 'post_status' => 'publish', 'page_status' => 'publish' )[ $key ] ?? ''; } }
class Ratesight_Logger {
	const STATUS_PENDING = 'pending'; const STATUS_MODIFIED = 'modified'; const STATUS_FAILED = 'failed';
	public static int $next = 40;
	public static array $errors = array();
	public static function log_pending() { return ++self::$next; }
	public static function log_update( int $log_id, int $post_id, string $status, string $notes = '' ) { global $log; $log[] = array( $log_id, $post_id, $status, $notes ); }
	public static function log_error( $message ) { self::$errors[] = $message; }
}
class Ratesight_Category_Handler { public function resolve() { return 0; } }
class Ratesight_Post_Creator {
	public function create( array $args ) {
		global $posts, $next_id, $creator_mode;
		if ( $creator_mode === 'wp_error' ) return new WP_Error( 'rs_insert_failed', 'Could not insert post: duplicate slug.' );
		if ( $creator_mode === 'throw' ) throw new RuntimeException( 'Database went away in /var/www/html/wp-includes/class-wpdb.php on line 2140' );
		$id = $next_id++;
		$posts[ $id ] = array( 'ID' => $id, 'post_name' => $args['slug'], 'post_type' => $args['post_type'], 'post_status' => 'draft', 'post_title' => $args['title'], 'post_content' => $args['article'], 'post_excerpt' => $args['summary'] );
		return $id;
	}
}
class Ratesight_SEO_Writer { public function write( $id, $title = null, $desc = null ) { global $writes, $seo_mode; if ( $seo_mode === 'throw' ) throw new LogicException( 'SEO plugin bailed' ); $writes[] = array( 'seo', $id, $title, $desc ); } }
class Ratesight_Layout_Writer { public function write( $id ) { global $writes; $writes[] = array( 'layout', $id ); } }
class Ratesight_Title_Writer { public function write( $id ) { global $writes; $writes[] = array( 'title', $id ); } }
class Ratesight_Link_Manager { public static function reapply_manual_links() {} }
class Ratesight_Recovery_Log { public static $calls = 0; public static function log() { self::$calls++; return 'x'; } }

require __DIR__ . '/../includes/class-ratesight-request-auth.php';
require __DIR__ . '/../includes/class-ratesight-crm-publish.php';
require __DIR__ . '/../includes/class-ratesight-create-guard.php';
require __DIR__ . '/../includes/class-ratesight-webhook-handler.php';

$failures = 0;
$checks   = 0;
function check_died( string $name, bool $ok ): void {
	global $failures, $checks;
	$checks++;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}
function signed_create( array $payload ) {
	$body    = json_encode( $payload );
	$request = new WP_REST_Request( 'POST', '/ratesight/v1/create-page', $body, array( 'x-ratesight-signature' => 'sha256=' . hash_hmac( 'sha256', $body, 'fixture-secret' ) ) );
	$auth    = Ratesight_Request_Auth::authorize_mutation( $request );
	return $auth === true ? ( new Ratesight_Webhook_Handler() )->handle_request( $request ) : $auth;
}
function payload( string $slug ): array {
	return array( 'title' => 'Houston Senior Moving Guide', 'slug' => $slug, 'article' => '<p>' . RS_CANARY . '</p>', 'summary' => 'secret ' . RS_CANARY, 'meta_title' => RS_CANARY );
}
function failed_rows(): array { global $log; return array_values( array_filter( $log, static fn( $r ) => $r[2] === 'failed' ) ); }
$all_notes = static function () { global $log; return implode( "\n", array_map( static fn( $r ) => $r[3], $log ) ) . "\n" . implode( "\n", Ratesight_Logger::$errors ); };

// (a) Success path: same response shape, no failed row, guard disarmed.
$log = array();
$response = signed_create( payload( 'senior-guide-ok' ) );
$id       = $response->data['id'] ?? 0;
check_died( '(a) success: 200 with the unchanged response keys', $response->status === 200 && array_keys( $response->data ) === array( 'ok', 'created', 'updated', 'id', 'url', 'content_hash' ) && $response->data['ok'] === true && $response->data['url'] === 'https://example.test/senior-guide-ok/' );
check_died( '(a) success: no Activity Log row is updated by the handler or the guard', $log === array() );
check_died( '(a) success: the deferred publish is scheduled with the pending log id', end( $events )[0] === 'ratesight_deferred_publish' && end( $events )[1][0] === $id && end( $events )[1][1] === Ratesight_Logger::$next );

// (b) WP_Error path unchanged.
$creator_mode = 'wp_error';
$log = array();
$response = signed_create( payload( 'senior-guide-wperror' ) );
check_died( '(b) WP_Error: 500 with the error message, as before', $response->status === 500 && $response->data === array( 'ok' => false, 'message' => 'Could not insert post: duplicate slug.' ) );
check_died( '(b) WP_Error: exactly one failed update with the message, post 0', $log === array( array( Ratesight_Logger::$next, 0, 'failed', 'Could not insert post: duplicate slug.' ) ) );

// (c) A throw from create: failed row naming the class and message, generic 500.
$creator_mode = 'throw';
$log = array();
$errors_before = count( Ratesight_Logger::$errors );
$events_before = count( $events );
$response = signed_create( payload( 'senior-guide-throw' ) );
check_died( '(c) create threw: 500 with ok false and a generic message', $response->status === 500 && $response->data['ok'] === false && array_keys( $response->data ) === array( 'ok', 'message' ) && strpos( $response->data['message'], 'RuntimeException' ) === false && strpos( $response->data['message'], 'wpdb' ) === false );
check_died( '(c) create threw: the pending row is marked failed with class and message, path reduced to file name', $log === array( array( Ratesight_Logger::$next, 0, 'failed', 'Post creation threw RuntimeException: Database went away in class-wpdb.php on line 2140' ) ) );
check_died( '(c) create threw: no separate fatal row and no deferred publish', count( Ratesight_Logger::$errors ) === $errors_before && count( $events ) === $events_before );
$creator_mode = 'ok';

// (c2) A throw in step 7 after the post exists: post kept, row names the step and the post id.
$seo_mode = 'throw';
$log = array();
$events_before = count( $events );
$posts_before  = count( $posts );
$response = signed_create( payload( 'senior-guide-seo' ) );
$kept = array_key_last( $posts );
check_died( '(c2) step 7 threw: 500, post kept, nothing scheduled', $response->status === 500 && $response->data['ok'] === false && count( $posts ) === $posts_before + 1 && count( $events ) === $events_before );
check_died( '(c2) step 7 threw: failed note names the step and the post id', $log === array( array( Ratesight_Logger::$next, $kept, 'failed', "Post {$kept} was created, but saving SEO, layout and title settings threw LogicException: SEO plugin bailed" ) ) );
$seo_mode = 'ok';

// (c3) A throw in step 8 (scheduling).
$schedule_mode = 'throw';
$log = array();
$response = signed_create( payload( 'senior-guide-cron' ) );
$kept = array_key_last( $posts );
check_died( '(c3) step 8 threw: 500 and the note names scheduling and the post id', $response->status === 500 && $log === array( array( Ratesight_Logger::$next, $kept, 'failed', "Post {$kept} was created, but scheduling the image download and publish threw RuntimeException: cron option write failed" ) ) );
$schedule_mode = 'ok';

// (d) Died state: the guard's shutdown method with an injected error.
$guard_note = static function ( ?array $error, int $post_id = 0, string $step = '' ) {
	global $log;
	$log = array();
	Ratesight_Create_Guard::set_error_source( static fn() => $error );
	$g = new Ratesight_Create_Guard( 91, false );
	if ( $post_id ) $g->set_post_id( $post_id );
	if ( $step !== '' ) $g->set_step( $step );
	$g->on_shutdown();
	Ratesight_Create_Guard::set_error_source( null );
	return $log;
};
$long_path = '/home/customer/www/fatcatmovers.com/public_html/wp-content/plugins/ratesight/includes/class-ratesight-post-creator.php';
$rows = $guard_note( array( 'type' => E_ERROR, 'message' => 'Uncaught Error: Call to undefined function x() ' . RS_CANARY, 'file' => $long_path, 'line' => 88 ) );
check_died( '(d) fatal: one failed row with type, file name and line', count( $rows ) === 1 && $rows[0][0] === 91 && $rows[0][1] === 0 && $rows[0][2] === 'failed' && str_starts_with( $rows[0][3], 'Died while creating the post: Fatal error in class-ratesight-post-creator.php:88.' ) );
check_died( '(d) fatal: hints carry memory_limit, peak, max_execution_time and elapsed', preg_match( '/memory_limit [0-9A-Za-z-]+, peak [0-9.]+ MB; max_execution_time (none|[0-9]+ s), elapsed [0-9.]+ s\. Steps: /', $rows[0][3] ) === 1 );
check_died( '(d) fatal: no message text, no path, no canary', strpos( $rows[0][3], 'undefined function' ) === false && strpos( $rows[0][3], '/home/' ) === false && strpos( $rows[0][3], 'public_html' ) === false && strpos( $rows[0][3], RS_CANARY ) === false );

$rows = $guard_note( array( 'type' => E_ERROR, 'message' => 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes) ' . RS_CANARY, 'file' => 'C:\\sites\\wp\\wp-includes\\class-wpdb.php', 'line' => 2140 ), 512, 'saving SEO, layout and title settings' );
check_died( '(d) memory: classified as memory limit reached, Windows path reduced, post id named', count( $rows ) === 1 && $rows[0][1] === 512 && str_starts_with( $rows[0][3], 'Died while saving SEO, layout and title settings (post 512 was created): Fatal error in class-wpdb.php:2140. Memory limit reached.' ) && strpos( $rows[0][3], '134217728' ) === false && strpos( $rows[0][3], RS_CANARY ) === false );

$rows = $guard_note( array( 'type' => E_ERROR, 'message' => 'Maximum execution time of 30 seconds exceeded', 'file' => '/srv/wp/wp-includes/http.php', 'line' => 7 ) );
check_died( '(d) time limit: classified as time limit reached', count( $rows ) === 1 && str_starts_with( $rows[0][3], 'Died while creating the post: Fatal error in http.php:7. Time limit reached.' ) && strpos( $rows[0][3], '30 seconds' ) === false );

$rows = $guard_note( array( 'type' => E_COMPILE_ERROR, 'message' => 'x', 'file' => '/a/b.php', 'line' => 1 ) );
check_died( '(d) compile error type name', str_starts_with( $rows[0][3] ?? '', 'Died while creating the post: Compile error in b.php:1.' ) );

$rows = $guard_note( array( 'type' => E_WARNING, 'message' => 'Undefined index ' . RS_CANARY, 'file' => '/a/c.php', 'line' => 3 ) );
check_died( '(d) no fatal error (exit/die): request ended note, no warning details', count( $rows ) === 1 && str_starts_with( $rows[0][3], 'Request ended before the post was finished, while creating the post.' ) && strpos( $rows[0][3], 'c.php' ) === false && strpos( $rows[0][3], RS_CANARY ) === false );
$rows = $guard_note( null );
check_died( '(d) no error at all: request ended note', count( $rows ) === 1 && str_starts_with( $rows[0][3], 'Request ended before the post was finished' ) );

$rows = $guard_note( array( 'type' => E_ERROR, 'message' => 'x', 'file' => '/a/' . str_repeat( 'f', 900 ) . '.php', 'line' => 1 ) );
check_died( '(d) note is truncated to a sane length', strlen( $rows[0][3] ) <= Ratesight_Create_Guard::NOTE_MAX && str_ends_with( $rows[0][3], '...' ) );

// (e) A disarmed guard does nothing; a guard fires once; log id 0 writes nothing.
$log = array();
Ratesight_Create_Guard::set_error_source( static fn() => array( 'type' => E_ERROR, 'message' => 'x', 'file' => '/a.php', 'line' => 1 ) );
$g = new Ratesight_Create_Guard( 92, false );
$g->disarm();
$g->on_shutdown();
check_died( '(e) disarmed guard writes nothing', $log === array() && $g->is_armed() === false );
$g = new Ratesight_Create_Guard( 93, false );
$g->on_shutdown();
$g->on_shutdown();
check_died( '(e) an armed guard writes once, not twice', count( $log ) === 1 );
$log = array();
$g = new Ratesight_Create_Guard( 0, false );
$g->on_shutdown();
check_died( '(e) log id 0 (pending row not written) writes nothing', $log === array() );
Ratesight_Create_Guard::set_error_source( static function () { throw new RuntimeException( 'boom' ); } );
$g = new Ratesight_Create_Guard( 94, false );
$threw = false;
try { $g->on_shutdown(); } catch ( \Throwable $e ) { $threw = true; }
check_died( '(e) the shutdown method never throws', $threw === false );
Ratesight_Create_Guard::set_error_source( null );

// Canary: nothing logged anywhere in this process carries the payload secret.
check_died( 'no logged note carries the payload canary', strpos( $all_notes(), RS_CANARY ) === false );

// Real deaths in child processes: an armed guard records the reason at shutdown.
$guard_file = realpath( __DIR__ . '/../includes/class-ratesight-create-guard.php' );
$child = static function ( string $body, string $ini = '' ) use ( $guard_file ) {
	$base   = tempnam( sys_get_temp_dir(), 'rs-died-' );
	$script = $base . '.php';
	file_put_contents( $script, '<?php
define( "ABSPATH", "/" );
class Ratesight_Logger { const STATUS_FAILED = "failed";
	public static function log_update( int $l, int $p, string $s, string $n = "" ) { echo "\nROW:" . json_encode( array( $l, $p, $s, $n ) ) . "\n"; } }
require ' . var_export( $guard_file, true ) . ';
$guard = Ratesight_Create_Guard::arm( 55 );
' . $body );
	$out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -n -d display_errors=0 -d log_errors=0 ' . $ini . ' ' . escapeshellarg( $script ) . ' 2>&1' );
	@unlink( $script );
	@unlink( $base );
	return preg_match( '/^ROW:(.+)$/m', $out, $m ) ? json_decode( $m[1], true ) : array( 'no row', $out );
};
if ( ! function_exists( 'shell_exec' ) || ! is_executable( PHP_BINARY ) ) {
	check_died( 'child processes: php binary available', false );
} else {
	$row = $child( '$f = "rs_undefined_' . RS_CANARY . '"; $f();' ); // "Call to undefined function <canary>()".
	check_died( 'child: real fatal error -> failed row with file and line, no canary', ( $row[2] ?? '' ) === 'failed' && preg_match( '/^Died while creating the post: Fatal error in rs-died-[^ ]+\.php:7\./', $row[3] ?? '' ) === 1 && strpos( $row[3], RS_CANARY ) === false && strpos( $row[3], sys_get_temp_dir() . '/' ) === false );
	$row = $child( '$a = array(); while ( true ) { $a[] = str_repeat( "x", 1048576 ); }', '-d memory_limit=24M' );
	check_died( 'child: real memory exhaustion -> memory limit reached, memory_limit 24M', ( $row[2] ?? '' ) === 'failed' && strpos( $row[3] ?? '', 'Memory limit reached.' ) !== false && strpos( $row[3], 'memory_limit 24M' ) !== false );
	$row = $child( 'set_time_limit( 1 ); $i = 0; while ( true ) { $i++; }' );
	check_died( 'child: real time limit -> time limit reached', ( $row[2] ?? '' ) === 'failed' && strpos( $row[3] ?? '', 'Time limit reached.' ) !== false && strpos( $row[3], 'max_execution_time 1 s' ) !== false );
	$row = $child( '$guard->set_post_id( 77 ); exit;' );
	check_died( 'child: exit with the guard armed -> request ended note naming the post', ( $row[1] ?? 0 ) === 77 && str_starts_with( $row[3] ?? '', 'Request ended before the post was finished, while creating the post (post 77 was created).' ) );
	$row = $child( '$guard->disarm(); echo "done";' );
	check_died( 'child: disarmed guard at real shutdown writes nothing', ( $row[0] ?? '' ) === 'no row' && trim( $row[1] ) === 'done' );
}

// Real shutdown of this process: the handler's guards from (a)-(c3) were all disarmed,
// so nothing may be written once the script ends. This function runs after them.
$log = array();
register_shutdown_function( static function () {
	global $log, $failures, $checks;
	check_died( 'real shutdown: every guard the handler armed was disarmed (no rows written)', $log === array() );
	echo PHP_EOL . ( $failures === 0 ? "ALL {$checks} CHECKS PASSED" : "{$failures} of {$checks} CHECKS FAILED" ) . PHP_EOL;
	exit( $failures === 0 ? 0 : 1 );
} );
