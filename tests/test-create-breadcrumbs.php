<?php
/**
 * POST /create-page: step breadcrumbs, exit/wp_die/kill diagnostics and hooked callbacks on
 * the died note; duplicate-copy safeguard in ratesight.php.
 *
 * Drives the real create-page handler and the real Ratesight_Create_Guard against in-memory
 * WordPress stubs (same pattern as test-create-died-note.php). The Activity Log stub keeps the
 * row itself (status, post id, notes) so success rows can be compared byte for byte. Child
 * modes (this file run with an argument) really exit() inside a hooked callback, really call
 * wp_die() from a hook, really run out of memory, and really get SIGKILLed mid-step; each
 * child prints the row after every write so the parent sees its last state.
 *
 * Run: php tests/test-create-breadcrumbs.php (exit 0 = pass).
 */
define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'OBJECT', 'OBJECT' );

const RS_CANARY = 'CANARY-do-not-log-b7c19e';

$mode    = $argv[1] ?? '';
$fixture = $argv[2] ?? '';
$options = array( 'ratesight_auth_mode' => 'observe_v2', 'ratesight_webhook_secret' => 'fixture-secret' );
$posts   = array();
$next_id = 700;
$events  = array();
$rows    = array(); // log id => array( status, post_id, notes )
$writes  = array(); // progress-note writes: array( log_id, notes|null, ok )
$wp_filter = array();
$layout_action = '';
$seo_mode      = 'ok';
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
function get_page_by_path( $slug, $output, $types ) { return null; }
function get_post( $id ) { global $posts; return isset( $posts[ $id ] ) ? (object) $posts[ $id ] : null; }
function update_post_meta( $id, $key, $value ) {}
function wp_set_object_terms() {}
function get_sample_permalink( $id ) { global $posts; return array( 'https://example.test/%postname%/', $posts[ $id ]['post_name'] ); }
function wp_schedule_single_event( $time, $hook, $args ) { global $events; $events[] = array( $hook, $args ); }
function spawn_cron() {}
function get_term() { return null; }
// Minimal hook API (WordPress shape: $wp_filter[ hook ][ priority ][ id ] = array( 'function' => ... )).
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) { global $wp_filter; static $n = 0; $wp_filter[ $hook ][ $priority ][ 'cb' . ( ++$n ) ] = array( 'function' => $cb, 'accepted_args' => $args ); return true; }
function add_action( $hook, $cb, $priority = 10, $args = 1 ) { return add_filter( $hook, $cb, $priority, $args ); }
function remove_filter( $hook, $cb, $priority = 10 ) { global $wp_filter; foreach ( $wp_filter[ $hook ][ $priority ] ?? array() as $id => $entry ) { if ( $entry['function'] === $cb ) unset( $wp_filter[ $hook ][ $priority ][ $id ] ); } return true; }
function apply_filters( $hook, $value, ...$args ) { global $wp_filter; $by = $wp_filter[ $hook ] ?? array(); ksort( $by ); foreach ( $by as $cbs ) { foreach ( $cbs as $e ) { $value = call_user_func( $e['function'], $value, ...$args ); } } return $value; }
function do_action( $hook, ...$args ) { global $wp_filter; $by = $wp_filter[ $hook ] ?? array(); ksort( $by ); foreach ( $by as $cbs ) { foreach ( $cbs as $e ) { call_user_func_array( $e['function'], $args ); } } }
function wp_die( $message = '' ) { $handler = apply_filters( 'wp_die_json_handler', '_default_wp_die_handler' ); call_user_func( $handler, $message ); die(); }
function _default_wp_die_handler( $message ) { echo "\nDEFAULT-HANDLER-RAN\n"; die(); }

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
	public static int $next = 60;
	public static array $errors = array();
	public static function log_pending() { global $rows; $id = ++self::$next; $rows[ $id ] = array( 'pending', null, null ); self::emit( $id ); return $id; }
	public static function log_update( int $log_id, int $post_id, string $status, string $notes = '' ) {
		global $rows;
		$rows[ $log_id ] = array( $status, $post_id, $notes !== '' ? $notes : ( $rows[ $log_id ][2] ?? null ) );
		self::emit( $log_id );
	}
	// Same contract as the real method: pending rows only, only while notes still equal $expected.
	public static function write_progress_note( int $log_id, ?string $notes, ?string $expected ): bool {
		global $rows, $writes;
		$ok = isset( $rows[ $log_id ] ) && $rows[ $log_id ][0] === 'pending' && $rows[ $log_id ][2] === $expected;
		if ( $ok ) $rows[ $log_id ][2] = $notes;
		$writes[] = array( $log_id, $notes, $ok );
		self::emit( $log_id );
		return $ok;
	}
	public static function log_error( $message ) { self::$errors[] = $message; }
	private static function emit( int $id ) { global $rows, $mode; if ( $mode !== '' ) { echo "\nROW:" . json_encode( $rows[ $id ] ) . "\n"; flush(); } }
}
class Ratesight_Category_Handler { public function resolve() { return 0; } }
class Ratesight_Post_Creator {
	public function create( array $args ) {
		global $posts, $next_id;
		$id = $next_id++;
		$posts[ $id ] = array( 'ID' => $id, 'post_name' => $args['slug'], 'post_type' => $args['post_type'], 'post_status' => 'draft', 'post_title' => $args['title'], 'post_content' => $args['article'], 'post_excerpt' => $args['summary'] );
		do_action( 'save_post', $id );
		return $id;
	}
}
class Ratesight_SEO_Writer { public function write( $id, $title = null, $desc = null ) { global $seo_mode; if ( $seo_mode === 'throw' ) throw new LogicException( 'SEO plugin bailed' ); } }
class Ratesight_Layout_Writer {
	public function write( $id ) {
		global $layout_action;
		if ( $layout_action === 'hooks' ) do_action( 'updated_post_meta', $id );
		if ( $layout_action === 'memory' ) { $a = array(); while ( true ) { $a[] = str_repeat( 'x', 1048576 ); } }
		if ( $layout_action === 'kill' ) { echo "\nREADY\n"; flush(); sleep( 30 ); }
	}
}
class Ratesight_Title_Writer { public function write( $id ) {} }
class Ratesight_Link_Manager { public static function reapply_manual_links() {} }
class Ratesight_Recovery_Log { public static function log() { return 'x'; } }

require __DIR__ . '/../includes/class-ratesight-request-auth.php';
require __DIR__ . '/../includes/class-ratesight-crm-publish.php';
require __DIR__ . '/../includes/class-ratesight-create-guard.php';
require __DIR__ . '/../includes/class-ratesight-webhook-handler.php';

function signed_create( array $payload ) {
	$body    = json_encode( $payload );
	$request = new WP_REST_Request( 'POST', '/ratesight/v1/create-page', $body, array( 'x-ratesight-signature' => 'sha256=' . hash_hmac( 'sha256', $body, 'fixture-secret' ) ) );
	$auth    = Ratesight_Request_Auth::authorize_mutation( $request );
	return $auth === true ? ( new Ratesight_Webhook_Handler() )->handle_request( $request ) : $auth;
}
function payload( string $slug ): array {
	return array( 'title' => 'Houston Movers ' . RS_CANARY, 'slug' => $slug, 'article' => '<p>' . RS_CANARY . '</p>', 'summary' => 'secret ' . RS_CANARY, 'meta_title' => RS_CANARY );
}
/** A "plugin" file under wp-content/plugins/<folder>/ that defines hook callbacks. */
function plugin_fixture( string $root, string $folder, string $code ): string {
	$dir = $root . '/wp-content/plugins/' . $folder;
	@mkdir( $dir, 0777, true );
	file_put_contents( $dir . '/main.php', "<?php\n" . $code );
	return $dir . '/main.php';
}

// ---------------------------------------------------------------------------
// Child modes: one create request whose layout step ends the process.
// ---------------------------------------------------------------------------
if ( $mode !== '' ) {
	if ( $mode === 'exit' || $mode === 'wpdie' ) {
		require $fixture;
		$layout_action = 'hooks';
	} else {
		$layout_action = $mode; // memory | kill
	}
	signed_create( payload( 'child-' . $mode ) );
	echo "\nHANDLER-RETURNED\n";
	exit( 0 );
}

// ---------------------------------------------------------------------------
// Parent: checks.
// ---------------------------------------------------------------------------
$failures = 0;
$checks   = 0;
function check_bc( string $name, bool $ok ): void {
	global $failures, $checks;
	$checks++;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}
$all_notes = array();

// (a) Success: the row ends exactly as a row the guard never touched (pending, no post id, notes NULL).
$writes   = array();
$response = signed_create( payload( 'bc-ok' ) );
$id       = Ratesight_Logger::$next;
check_bc( '(a) success: response unchanged', $response->status === 200 && array_keys( $response->data ) === array( 'ok', 'created', 'updated', 'id', 'url', 'content_hash' ) );
check_bc( '(a) success: row byte-identical to before (pending, post id NULL, notes NULL)', $rows[ $id ] === array( 'pending', null, null ) );
$progress = array_filter( $writes, static fn( $w ) => $w[1] !== null );
check_bc( '(a) success: one cheap breadcrumb write per step boundary (<= 10 in all) then cleared', count( $writes ) >= 7 && count( $writes ) <= 10 && end( $writes )[1] === null && end( $writes )[2] === true && count( array_filter( $writes, static fn( $w ) => ! $w[2] ) ) === 0 );
$first = reset( $progress );
check_bc( '(a) breadcrumb text shape', str_starts_with( $first[1], 'In progress (not finished): last step finished: request checked and Activity Log row written at ' ) && preg_match( '/in progress: inserting the post since \d+ ms \([0-9.]+ MB\)\.$/', $first[1] ) === 1 );
$labels = array();
foreach ( $progress as $w ) { if ( preg_match( '/in progress: ([a-zA-Z ,]+) since/', $w[1], $m ) ) $labels[] = $m[1]; }
check_bc( '(a) every step boundary is recorded in order', $labels === array( 'inserting the post', 'saving SEO fields', 'saving the layout', 'saving the title setting', 'saving post meta and terms', 'scheduling the image download and publish', 'building the response' ) );
foreach ( $writes as $w ) $all_notes[] = (string) $w[1];

// (b) A step throws: the handler's own failed note replaces the breadcrumb; the clear is a no-op.
$seo_mode = 'throw';
$writes   = array();
signed_create( payload( 'bc-seo' ) );
$id   = Ratesight_Logger::$next;
$kept = array_key_last( $posts );
check_bc( '(b) step threw: the row holds exactly the handler note, no breadcrumb left', $rows[ $id ] === array( 'failed', $kept, "Post {$kept} was created, but saving SEO, layout and title settings threw LogicException: SEO plugin bailed" ) );
check_bc( '(b) step threw: the clear did not overwrite the handler note', end( $writes )[1] === null && end( $writes )[2] === false );
$seo_mode = 'ok';

// (c) Notes written by someone else stop the breadcrumbs for good and are never overwritten.
$rows[ 900 ] = array( 'pending', null, null );
$g = new Ratesight_Create_Guard( 900, false );
$g->begin( 'step one' );
$rows[ 900 ][2] = 'Parent slug "x" not found.';
$g->begin( 'step two' );
$g->disarm();
check_bc( '(c) foreign notes are kept through later steps and disarm', $rows[ 900 ] === array( 'pending', null, 'Parent slug "x" not found.' ) );

// (d) Hooks note: names and plugin folder only, core left out, capped.
$root = sys_get_temp_dir() . '/rs-bc-' . getmypid();
$acme = plugin_fixture( $root, 'acme-seo', 'function rs_bc_acme_save( $id ) {} class Rs_Bc_Acme { public function on_meta( $id ) {} public static function on_insert( $d ) { return $d; } } function rs_bc_f1() {} function rs_bc_f2() {} function rs_bc_f3() {} function rs_bc_f4() {} function rs_bc_f5() {} function rs_bc_f6() {}' );
require $acme;
@mkdir( $root . '/wp-includes', 0777, true );
file_put_contents( $root . '/wp-includes/core-fixture.php', "<?php\nfunction rs_bc_core_cb( \$id ) {}\n" );
require $root . '/wp-includes/core-fixture.php';
$wp_filter = array();
add_action( 'save_post', 'rs_bc_core_cb' );
add_action( 'save_post', 'rs_bc_acme_save', 20 );
add_action( 'save_post_post', array( new Rs_Bc_Acme(), 'on_meta' ) );
add_filter( 'wp_insert_post_data', 'Rs_Bc_Acme::on_insert' );
add_action( 'wp_insert_post', static function ( $id ) {} );
add_action( 'transition_post_status', new class() { public function __invoke() {} } );
for ( $i = 1; $i <= 6; $i++ ) add_action( 'updated_post_meta', 'rs_bc_f' . $i );
add_action( 'init', 'rs_bc_acme_save' ); // not a watched hook
Ratesight_Create_Guard::set_error_source( static fn() => null );
$g = new Ratesight_Create_Guard( 901, false );
$g->set_post_type( 'post' );
$rows[ 901 ] = array( 'pending', null, null );
$g->begin( 'saving SEO fields' );
$g->on_shutdown();
Ratesight_Create_Guard::set_error_source( null );
$note = $rows[ 901 ][2];
$all_notes[] = $note;
preg_match( '/Hooks \(not WordPress core\): (.+)$/', $note, $hm );
$hooks = $hm[1] ?? '';
check_bc( '(d) hooks: named per hook with plugin folder', str_contains( $hooks, 'wp_insert_post_data: Rs_Bc_Acme::on_insert [acme-seo]' ) && str_contains( $hooks, 'save_post_post: Rs_Bc_Acme::on_meta [acme-seo]' ) && str_contains( $hooks, 'save_post: rs_bc_acme_save [acme-seo]' ) && str_contains( $hooks, 'transition_post_status: class@anonymous::__invoke' ) );
check_bc( '(d) hooks: WordPress core callbacks and unwatched hooks left out', ! str_contains( $hooks, 'rs_bc_core_cb' ) && ! str_contains( $hooks, 'init:' ) );
check_bc( '(d) hooks: capped at 8 entries with a "+N more" count and <= 480 chars', substr_count( $hooks, ' [' ) === 8 && str_contains( $hooks, 'updated_post_meta: rs_bc_f1 [acme-seo], rs_bc_f2 [acme-seo], rs_bc_f3 [acme-seo]; +3 more.' ) && strlen( $hm[0] ) <= Ratesight_Create_Guard::HOOKS_MAX );
check_bc( '(d) hooks: no paths, no arguments', ! str_contains( $hooks, '/' ) && ! str_contains( $hooks, '\\' ) && ! str_contains( $hooks, '$' ) && ! str_contains( $hooks, sys_get_temp_dir() ) );
check_bc( '(d) exit note: steps, no-fatal end, response code / headers / buffers / connection', str_starts_with( $note, 'Request ended before the post was finished, while saving SEO fields.' ) && str_contains( $note, 'Steps: last step finished: request checked and Activity Log row written at ' ) && str_contains( $note, 'in progress: saving SEO fields since ' ) && str_contains( $note, 'No PHP fatal error and the handler never reached its end' ) && preg_match( '/Response code (none|\d+), headers sent (yes|no), open output buffers \d+, connection normal\./', $note ) === 1 );
check_bc( '(d) note capped at NOTE_MAX', strlen( $note ) <= Ratesight_Create_Guard::NOTE_MAX );
$wp_filter = array();

// (e) The guard watches wp_die only while armed, and removes its filters on disarm.
$g = Ratesight_Create_Guard::arm( 0 );
$watched = count( array_filter( array_keys( $wp_filter ), static fn( $h ) => str_starts_with( $h, 'wp_die_' ) ) );
$wrapped = apply_filters( 'wp_die_json_handler', '_default_wp_die_handler' );
$g->disarm();
$after = apply_filters( 'wp_die_json_handler', '_default_wp_die_handler' );
check_bc( '(e) six wp_die handler filters while armed, handler wrapped; original handler back after disarm', $watched === 6 && $wrapped instanceof Closure && $after === '_default_wp_die_handler' );
$wp_filter = array();

// ---------------------------------------------------------------------------
// Real child processes.
// ---------------------------------------------------------------------------
$run_child = static function ( string $mode, string $fixture = '', string $ini = '' ) {
	$out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -n -d display_errors=0 -d log_errors=0 ' . $ini . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $mode ) . ' ' . escapeshellarg( $fixture ) . ' 2>&1' );
	preg_match_all( '/^ROW:(.+)$/m', $out, $m );
	$last = $m[1] ? json_decode( end( $m[1] ), true ) : array( 'no row', null, $out );
	return array( $last, $out );
};
if ( ! function_exists( 'shell_exec' ) || ! is_executable( PHP_BINARY ) ) {
	check_bc( 'child processes: php binary available', false );
} else {
	// exit() inside a hooked callback of another plugin, mid "saving the layout".
	$fx = plugin_fixture( $root, 'evil-exit', 'class Evil_Exit { public static function on_meta( $id ) { exit; } } add_action( "updated_post_meta", array( "Evil_Exit", "on_meta" ) );' );
	[ $row, $out ] = $run_child( 'exit', $fx );
	$all_notes[] = (string) ( $row[2] ?? '' );
	check_bc( 'child exit(): row failed, names the step in progress and the post', ( $row[0] ?? '' ) === 'failed' && $row[1] === 700 && str_starts_with( (string) $row[2], 'Request ended before the post was finished, while saving the layout (post 700 was created).' ) );
	check_bc( 'child exit(): last finished step, exit detector and the hooked plugin named', str_contains( $row[2], 'last step finished: saving SEO fields at ' ) && str_contains( $row[2], 'No PHP fatal error and the handler never reached its end' ) && str_contains( $row[2], 'updated_post_meta: Evil_Exit::on_meta [evil-exit]' ) && ! str_contains( $out, 'HANDLER-RETURNED' ) );

	// wp_die() from a hook: callers recorded, then the previous handler still runs.
	$fx = plugin_fixture( $root, 'evil-die', 'class Evil_Die { public static function on_meta( $id ) { self::deep( "' . RS_CANARY . '" ); } private static function deep( $secret ) { wp_die( "stop " . $secret ); } } add_action( "updated_post_meta", array( "Evil_Die", "on_meta" ) );' );
	[ $row, $out ] = $run_child( 'wpdie', $fx );
	$all_notes[] = (string) ( $row[2] ?? '' );
	check_bc( 'child wp_die(): row failed while saving the layout', ( $row[0] ?? '' ) === 'failed' && str_starts_with( (string) $row[2], 'Request ended before the post was finished, while saving the layout (post 700 was created).' ) );
	check_bc( 'child wp_die(): top 3 callers, names and file name:line only', preg_match( '/wp_die\(\) ended the request, called from: Evil_Die::deep \(evil-die main\.php:2\) < Evil_Die::on_meta \(evil-die main\.php:2\) < [^ ]+ \([^)]*\)\./', (string) $row[2] ) === 1 );
	check_bc( 'child wp_die(): the previous handler still ran', str_contains( $out, 'DEFAULT-HANDLER-RAN' ) && ! str_contains( $out, 'HANDLER-RETURNED' ) );
	check_bc( 'child wp_die(): no argument, message or path in the note', ! str_contains( (string) $row[2], RS_CANARY ) && ! str_contains( (string) $row[2], 'stop ' ) && ! str_contains( (string) $row[2], sys_get_temp_dir() . '/' ) );

	// A real fatal (memory limit) still reports type, file and line, plus the steps.
	[ $row ] = $run_child( 'memory', '', '-d memory_limit=48M' );
	$all_notes[] = (string) ( $row[2] ?? '' );
	check_bc( 'child fatal: type, file:line and memory limit, steps after', ( $row[0] ?? '' ) === 'failed' && preg_match( '/^Died while saving the layout \(post 700 was created\): Fatal error in test-create-breadcrumbs\.php:\d+\. Memory limit reached\./', (string) $row[2] ) === 1 && str_contains( $row[2], 'Steps: last step finished: saving SEO fields at ' ) && ! str_contains( $row[2], 'No PHP fatal error' ) );

	// SIGKILL mid-step: no shutdown runs; the row already says where it was.
	if ( function_exists( 'proc_open' ) ) {
		$proc = proc_open( array( PHP_BINARY, '-n', '-d', 'display_errors=0', __FILE__, 'kill' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$buf  = '';
		$deadline = microtime( true ) + 20;
		while ( ! str_contains( $buf, 'READY' ) && microtime( true ) < $deadline && ! feof( $pipes[1] ) ) {
			$buf .= (string) fgets( $pipes[1] );
		}
		proc_terminate( $proc, 9 );
		$buf .= (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$status = proc_close( $proc );
		preg_match_all( '/^ROW:(.+)$/m', $buf, $m );
		$row = $m[1] ? json_decode( end( $m[1] ), true ) : array();
		$all_notes[] = (string) ( $row[2] ?? '' );
		check_bc( 'child SIGKILL: killed while saving the layout', str_contains( $buf, 'READY' ) && ! str_contains( $buf, 'HANDLER-RETURNED' ) );
		check_bc( 'child SIGKILL: row still pending and its notes say the last finished step and the step in progress', ( $row[0] ?? '' ) === 'pending' && str_starts_with( (string) ( $row[2] ?? '' ), 'In progress (not finished): last step finished: saving SEO fields at ' ) && str_contains( $row[2], 'in progress: saving the layout since ' ) && str_ends_with( $row[2], '; post 700 created.' ) );
		check_bc( 'child SIGKILL: no failed row was written (no shutdown ran)', ! str_contains( $buf, '"failed"' ) );
	} else {
		check_bc( 'proc_open available for the SIGKILL child', false );
	}

	// Duplicate copy of the plugin: second load returns early with an escaped admin notice.
	$dup = $root . '/wp-content/plugins/ratesight-2<b>';
	@mkdir( $dup, 0777, true );
	copy( __DIR__ . '/../ratesight.php', $dup . '/ratesight.php' );
	$script = $root . '/dup-child.php';
	file_put_contents( $script, '<?php
define( "WPINC", "wp-includes" ); define( "ABSPATH", ' . var_export( $root . '/', true ) . ' );
$actions = array();
function add_action( $h, $cb ) { global $actions; $actions[] = array( $h, $cb ); }
function esc_html( $t ) { return htmlspecialchars( $t, ENT_QUOTES, "UTF-8" ); }
define( "RATESIGHT_RELEASE_VERSION", "first-copy" );
$r = include ' . var_export( $dup . '/ratesight.php', true ) . ';
echo "RETURNED:" . var_export( $r, true ) . "\n";
echo "PLUGIN_DIR:" . ( defined( "RATESIGHT_PLUGIN_DIR" ) ? "yes" : "no" ) . "\n";
foreach ( $actions as $a ) { echo "HOOK:" . $a[0] . "\n"; if ( $a[0] === "admin_notices" ) { call_user_func( $a[1] ); echo "\n"; } }
$r = include ' . var_export( realpath( __DIR__ . '/../ratesight.php' ), true ) . ';
echo "SECOND:" . var_export( $r, true ) . " NOTICES:" . count( $actions ) . "\n";
' );
	$out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -n -d display_errors=1 ' . escapeshellarg( $script ) . ' 2>&1' );
	check_bc( 'duplicate copy: include returns early, nothing defined, no error', str_contains( $out, 'RETURNED:NULL' ) && str_contains( $out, 'PLUGIN_DIR:no' ) && str_contains( $out, 'SECOND:NULL' ) && ! preg_match( '/(Fatal error|Warning:|Notice:|Deprecated:)/', $out ) );
	check_bc( 'duplicate copy: one escaped admin notice naming this copy\'s folder only', substr_count( $out, 'HOOK:' ) === 1 && str_contains( $out, 'HOOK:admin_notices' ) && str_contains( $out, 'NOTICES:2' ) && str_contains( $out, 'A second copy of Ratesight is installed (plugin folder &quot;ratesight-2&lt;b&gt;&quot;)' ) && ! str_contains( $out, $root . '/wp-content' ) );

	// Normal single-copy load is not stopped by the safeguard.
	file_put_contents( $script, '<?php
define( "WPINC", "wp-includes" ); define( "ABSPATH", ' . var_export( $root . '/', true ) . ' );
function plugin_dir_path( $f ) { return dirname( $f ) . "/"; } function plugin_dir_url( $f ) { return "https://example.test/"; }
function register_activation_hook() {} function register_deactivation_hook() {} function add_action() {} function add_filter() {}
try { include ' . var_export( realpath( __DIR__ . '/../ratesight.php' ), true ) . '; } catch ( \Throwable $e ) { echo "LATER:" . get_class( $e ) . "\n"; }
echo "VERSION:" . ( defined( "RATESIGHT_RELEASE_VERSION" ) ? "yes" : "no" ) . " DIR:" . ( defined( "RATESIGHT_PLUGIN_DIR" ) ? "yes" : "no" ) . " CLASS:" . ( class_exists( "Ratesight_Installation", false ) ? "yes" : "no" ) . "\n";
' );
	$out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -n -d display_errors=0 ' . escapeshellarg( $script ) . ' 2>&1' );
	check_bc( 'single copy: load goes past the safeguard (constants defined, classes required)', str_contains( $out, 'VERSION:yes DIR:yes CLASS:yes' ) );
}

check_bc( 'canary secret never appears in any note or breadcrumb', ! str_contains( implode( "\n", $all_notes ), RS_CANARY ) && ! str_contains( implode( "\n", array_map( static fn( $r ) => (string) $r[2], $rows ) ), RS_CANARY ) );

// Clean up fixtures.
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $f ) { $f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); }
@rmdir( $root );

echo PHP_EOL . ( $failures === 0 ? "ALL {$checks} CHECKS PASSED" : "{$failures} of {$checks} CHECKS FAILED" ) . PHP_EOL;
exit( $failures === 0 ? 0 : 1 );
