<?php
/**
 * 3.16.0: signed install lock switch (GET/POST /install-lock) and the fixed mu-plugin it writes.
 */
$root = sys_get_temp_dir() . '/rs-install-lock-' . getmypid();
define( 'ABSPATH', $root . '/' );
define( 'WP_CONTENT_DIR', $root . '/wp-content' );
define( 'WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins' );
@mkdir( WP_CONTENT_DIR, 0777, true );

class WP_REST_Response { public function __construct( public $data, public $status ) {} }
class Route_Request {
	public function __construct( private array $body = array() ) {}
	public function get_json_params() { return $this->body; }
	public function get_body_params() { return array(); }
}
require __DIR__ . '/../includes/class-ratesight-install-lock.php';

$failures = 0;
function check( string $name, bool $ok ): void {
	global $failures;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}
function post( array $body ) { return Ratesight_Install_Lock::handle_post( new Route_Request( $body ) ); }
function mu_entries(): array { return is_dir( WPMU_PLUGIN_DIR ) ? array_values( array_diff( scandir( WPMU_PLUGIN_DIR ), array( '.', '..' ) ) ) : array(); }
$file = WPMU_PLUGIN_DIR . '/ratesight-install-lock.php';

// Off, and the folder does not exist yet (wp-content is writable).
$get = Ratesight_Install_Lock::handle_get( new Route_Request() );
check( 'GET with no file: off, not enforced, writable, never uses DISALLOW_FILE_MODS', $get->status === 200 && $get->data['state'] === 'off' && $get->data['enforced'] === false && $get->data['writable'] === true && $get->data['uses_disallow_file_mods'] === false );

// Invalid requests write nothing.
$bad_bodies = array(
	array(),
	array( 'enabled' => 'true' ),
	array( 'enabled' => 1 ),
	array( 'enabled' => true, 'dry_run' => 'yes' ),
	array( 'enabled' => true, 'path' => '/tmp/x.php' ),
	array( 'enabled' => true, 'content' => '<?php echo 1;' ),
);
foreach ( $bad_bodies as $i => $bad ) {
	$res = post( $bad );
	check( "POST refuses invalid body #{$i} with 422 and writes nothing", $res->status === 422 && $res->data['ok'] === false && ! file_exists( $file ) );
}

$dry = post( array( 'enabled' => true, 'dry_run' => true ) );
check( 'POST dry_run says it would write and writes nothing', $dry->status === 200 && $dry->data['would'] === 'write' && ! file_exists( $file ) );

// On.
$on = post( array( 'enabled' => true ) );
check( 'POST enabled:true creates the folder and writes the lock file', $on->status === 200 && $on->data['ok'] === true && $on->data['changed'] === true && $on->data['after']['state'] === 'on' && is_file( $file ) );
check( 'the file is byte-identical to the fixed content', file_get_contents( $file ) === Ratesight_Install_Lock::lock_file_content() );
check( 'no temp file is left in mu-plugins', mu_entries() === array( 'ratesight-install-lock.php' ) );
check( 'GET reports on with a since time', Ratesight_Install_Lock::status()['state'] === 'on' && is_string( Ratesight_Install_Lock::status()['since'] ) );
$again = post( array( 'enabled' => true ) );
check( 'POST enabled:true again changes nothing', $again->status === 200 && $again->data['changed'] === false && $again->data['ok'] === true );

// The fixed file: valid PHP, mentions only the four caps, never DISALLOW_FILE_MODS or file_mod_allowed.
$lint = shell_exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $file ) . ' 2>&1' );
check( 'the lock file passes php -l', is_string( $lint ) && str_contains( $lint, 'No syntax errors' ) );
$content = Ratesight_Install_Lock::lock_file_content();
check( 'the lock file never uses DISALLOW_FILE_MODS or the file_mod_allowed filter', ! str_contains( $content, 'DISALLOW_FILE_MODS' ) && ! str_contains( $content, 'file_mod_allowed' ) );
check( 'the class has no way to put request data into the file (content is a nowdoc, no variables)', ! preg_match( '/\$data|\$request|\$_(GET|POST|REQUEST|SERVER)/', $content ) && str_contains( file_get_contents( __DIR__ . '/../includes/class-ratesight-install-lock.php' ), "<<<'PHP'" ) );

// Load the written file the way WordPress would and run its map_meta_cap filter.
$filters = array();
// Like WordPress: keep the callback in $wp_filter[hook][priority][id] = array( 'function', 'accepted_args' ).
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	global $filters, $wp_filter;
	$filters[ $hook ][] = $callback;
	$wp_filter[ $hook ][ $priority ][ 'cb' . count( $filters[ $hook ] ) ] = array( 'function' => $callback, 'accepted_args' => $args );
	return true;
}
include $file;
check( 'loading the file defines RATESIGHT_INSTALL_LOCK and adds one map_meta_cap filter', defined( 'RATESIGHT_INSTALL_LOCK' ) && count( $filters['map_meta_cap'] ?? array() ) === 1 );
$filter = $filters['map_meta_cap'][0];
foreach ( array( 'install_plugins', 'install_themes', 'upload_plugins', 'upload_themes' ) as $cap ) {
	check( "lock denies {$cap}", in_array( 'do_not_allow', $filter( array( $cap ), $cap ), true ) );
}
foreach ( array( 'update_plugins', 'update_themes', 'update_core', 'activate_plugins', 'deactivate_plugins', 'activate_plugin', 'delete_plugins', 'delete_themes', 'switch_themes', 'edit_plugins', 'install_languages', 'update_languages', 'manage_options' ) as $cap ) {
	check( "lock leaves {$cap} alone", $filter( array( $cap ), $cap ) === array( $cap ) );
}
check( 'enforced() is true from our own closure once the file is loaded (no map_meta_cap() call needed)', Ratesight_Install_Lock::enforced() === true );

// The lock file is loaded and other plugins have hostile code: a map_meta_cap filter that throws on
// user 0, one that returns garbage, a map_meta_cap() that throws (as WordPress would when it runs those
// filters) and a file_mod_allowed path that throws. GET and POST on/off must not throw (3.16.0 500'd).
$hostile_calls = 0;
add_filter( 'map_meta_cap', static function ( $caps, $cap, $user_id = 0 ) { global $hostile_calls; $hostile_calls++; if ( (int) $user_id === 0 ) { throw new RuntimeException( 'hostile filter: no user' ); } return $caps; }, 10, 4 );
add_filter( 'map_meta_cap', static function () { global $hostile_calls; $hostile_calls++; return 'garbage'; }, 99, 1 );
function map_meta_cap( $cap, $user_id, ...$args ) { global $hostile_calls; $hostile_calls++; throw new RuntimeException( 'map_meta_cap ran other plugins and one threw' ); }
$throw_file_mod = true;
function wp_is_file_mod_allowed( $context ) { global $throw_file_mod; if ( $throw_file_mod ) { throw new RuntimeException( 'hostile file_mod_allowed filter' ); } return true; }
function no_throw( callable $fn ) { try { return $fn(); } catch ( Throwable $e ) { return $e; } }

check( 'hostile: enforced() is true and never throws', no_throw( static fn() => Ratesight_Install_Lock::enforced() ) === true );
$hget = no_throw( static fn() => Ratesight_Install_Lock::handle_get( new Route_Request() ) );
check( 'hostile: GET answers 200 (state on, enforced true, file_mods_allowed null)', $hget instanceof WP_REST_Response && $hget->status === 200 && $hget->data['state'] === 'on' && $hget->data['enforced'] === true && $hget->data['file_mods_allowed'] === null );
$hon = no_throw( static fn() => post( array( 'enabled' => true ) ) );
check( 'hostile: POST enabled:true (already on) answers 200, no change', $hon instanceof WP_REST_Response && $hon->status === 200 && $hon->data['changed'] === false );
$hoff = no_throw( static fn() => post( array( 'enabled' => false ) ) );
check( 'hostile: POST enabled:false removes our file (200)', $hoff instanceof WP_REST_Response && $hoff->status === 200 && $hoff->data['ok'] === true && $hoff->data['after']['state'] === 'off' && $hoff->data['after']['enforced'] === false && ! file_exists( $file ) );
$hon2 = no_throw( static fn() => post( array( 'enabled' => true ) ) );
check( 'hostile: POST enabled:true writes it again (200)', $hon2 instanceof WP_REST_Response && $hon2->status === 200 && $hon2->data['after']['state'] === 'on' && is_file( $file ) );
check( 'hostile: no other plugin code ran (no hostile filter, no map_meta_cap())', $hostile_calls === 0 );

// Our closure missing from the hook table (removed by someone): not enforced, still no throw.
$saved_hooks = $wp_filter['map_meta_cap'];
$wp_filter['map_meta_cap'] = array( 10 => array( 'other' => array( 'function' => static fn( $caps ) => $caps, 'accepted_args' => 1 ) ) );
check( 'our closure not registered: enforced() is false', Ratesight_Install_Lock::enforced() === false );
$wp_filter['map_meta_cap'] = 'garbage';
check( 'a garbage hook table: enforced() is false, GET still 200', Ratesight_Install_Lock::enforced() === false && Ratesight_Install_Lock::handle_get( new Route_Request() )->status === 200 );
$wp_filter['map_meta_cap'] = $saved_hooks;

// Turning the lock off works even when the normal path throws (last-resort removal of our own file).
class Flaky_Request {
	private int $calls = 0;
	public function __construct( private array $body ) {}
	public function get_json_params() { if ( $this->calls++ === 0 ) { throw new RuntimeException( 'flaky' ); } return $this->body; }
	public function get_body_params() { return array(); }
}
$flaky = no_throw( static fn() => Ratesight_Install_Lock::handle_post( new Flaky_Request( array( 'enabled' => false ) ) ) );
check( 'an error inside POST enabled:false still removes our own file', $flaky instanceof WP_REST_Response && $flaky->status === 200 && $flaky->data['after']['state'] === 'off' && ! file_exists( $file ) );
$flaky_on = no_throw( static fn() => Ratesight_Install_Lock::handle_post( new Flaky_Request( array( 'enabled' => true ) ) ) );
check( 'an error inside POST enabled:true answers 500 JSON and writes nothing', $flaky_on instanceof WP_REST_Response && $flaky_on->status === 500 && ! file_exists( $file ) );
post( array( 'enabled' => true ) );
$throw_file_mod = false;

// Diagnostic for an unexpected error: class, sanitized message, where, 3 frames. No paths, no secrets.
$secret_like = str_repeat( 'Zq9', 12 );
$hostile_msg = "boom in /home/site/public_html/wp-content/plugins/x/secret-file.php: Bearer {$secret_like} token={$secret_like} C:\\Users\\a\\b.php " . str_repeat( 'long ', 80 );
function thrower_c( $arg ) { throw new InvalidArgumentException( $GLOBALS['hostile_msg'] ); }
function thrower_b( $arg ) { thrower_c( $arg ); }
function thrower_a( $arg ) { thrower_b( $arg ); }
try { thrower_a( 'ARG-VALUE-MUST-NOT-APPEAR' ); } catch ( Throwable $thrown ) { $diag = Ratesight_Install_Lock::diagnostic( $thrown ); }
$diag_json = json_encode( $diag );
check( 'diagnostic: short class name, file:line of throw, 3 frames as file:line function', $diag['exception'] === 'InvalidArgumentException' && preg_match( '/^test-install-lock\.php:\d+$/', $diag['at'] ) && count( $diag['trace'] ) === 3 && preg_match( '/^test-install-lock\.php:\d+ thrower_c$/', $diag['trace'][0] ) );
check( 'diagnostic: message at most 160 chars', strlen( $diag['message'] ) <= 160 && strlen( $diag['message'] ) > 100 );
check( 'diagnostic: no absolute path, no secret-like text, no call argument, no drive path', ! str_contains( $diag_json, '/home/' ) && ! str_contains( $diag_json, $root ) && ! str_contains( $diag_json, '/tests' ) && ! str_contains( $diag_json, $secret_like ) && ! str_contains( $diag_json, 'ARG-VALUE' ) && ! str_contains( $diag_json, 'C:' ) );
check( 'diagnostic: paths in a message keep their base name', str_contains( Ratesight_Install_Lock::sanitize_message( 'Cannot open /var/www/a/b/file.php now' ), 'file.php' ) && ! str_contains( Ratesight_Install_Lock::sanitize_message( 'Cannot open /var/www/a/b/file.php now' ), '/var' ) );

// An unexpected throw on ON answers 500 with the diagnostic (and logs one sanitized line); OFF still works.
class Diag_Request {
	private int $calls = 0;
	public function __construct( private array $body ) {}
	public function get_json_params() { if ( $this->calls++ === 0 ) { throw new RuntimeException( 'flaky at ' . WP_CONTENT_DIR . '/x.php' ); } return $this->body; }
	public function get_body_params() { return array(); }
}
post( array( 'enabled' => false ) );
$log = sys_get_temp_dir() . '/rs-install-lock-log-' . getmypid();
$old_log = ini_set( 'error_log', $log );
$diag_on = Ratesight_Install_Lock::handle_post( new Diag_Request( array( 'enabled' => true ) ) );
ini_set( 'error_log', (string) $old_log );
$logged = is_file( $log ) ? file_get_contents( $log ) : '';
@unlink( $log );
check( 'ON error: 500 rs_install_lock_failed with a sanitized diagnostic, nothing written', $diag_on->status === 500 && $diag_on->data['code'] === 'rs_install_lock_failed' && ( $diag_on->data['diagnostic']['exception'] ?? '' ) === 'RuntimeException' && str_contains( $diag_on->data['diagnostic']['message'], 'x.php' ) && ! str_contains( json_encode( $diag_on->data ), $root ) && ! file_exists( $file ) );
check( 'ON error: one error_log line prefixed ratesight-install-lock, no path', str_contains( $logged, 'ratesight-install-lock RuntimeException' ) && ! str_contains( $logged, $root ) );

// A site error handler that throws on every warning (even @-silenced ones), and a mu-plugins folder that
// exists but cannot be written: the file_put_contents warning must not escape write_file() as an
// ErrorException (3.16.2 hardening). Called directly: the HTTP path refuses an unwritable folder earlier.
if ( function_exists( 'posix_geteuid' ) && posix_geteuid() === 0 ) {
	echo "skip   write under a throwing error handler (running as root)\n";
} else {
	post( array( 'enabled' => false ) );
	chmod( WPMU_PLUGIN_DIR, 0555 );
	clearstatcache();
	$mine = static function ( $no, $str, $f, $l ) { throw new ErrorException( $str, 0, $no, $f, $l ); };
	set_error_handler( $mine );
	$res = no_throw( static fn() => Ratesight_Install_Lock::write_file() );
	$prev = set_error_handler( static fn() => false );
	restore_error_handler();
	restore_error_handler();
	chmod( WPMU_PLUGIN_DIR, 0755 );
	check( 'unwritable folder under a throwing error handler: write_file() returns rs_install_lock_write_failed, no exception, nothing written', is_array( $res ) && $res[0] === 'rs_install_lock_write_failed' && $res[2] === 500 && ! file_exists( $file ) );
	check( 'the previous error handler is restored (same closure)', $prev === $mine );
	// Same thing through POST handle_post_inner is not reachable (it refuses first), so prove the HTTP shape:
	check( 'the write error maps to a 500 refusal, not rs_install_lock_failed', $res[0] !== 'rs_install_lock_failed' );
}
post( array( 'enabled' => true ) );

// link() unavailable (disable_functions, as on GridPane): enabling must still work and keep every guarantee.
check( 'usable(): an existing function is usable, a missing one is not, a simulated-disabled one is not', Ratesight_Install_Lock::usable( 'chmod' ) && ! Ratesight_Install_Lock::usable( 'no_such_fn_xyz' ) && ( Ratesight_Install_Lock::$simulate_unavailable = array( 'link' ) ) && ! Ratesight_Install_Lock::usable( 'link' ) );
post( array( 'enabled' => false ) );
$nl_on = post( array( 'enabled' => true ) );
check( 'no link(): POST enabled:true writes our exact file, state on, no temp file', $nl_on->status === 200 && $nl_on->data['after']['state'] === 'on' && file_get_contents( $file ) === Ratesight_Install_Lock::lock_file_content() && mu_entries() === array( 'ratesight-install-lock.php' ) );
check( 'no link(): the file is world-readable (0644)', ( fileperms( $file ) & 0777 ) === 0644 );
check( 'no link(): enabling again changes nothing', post( array( 'enabled' => true ) )->data['changed'] === false );
check( 'no link(): OFF still removes our file', post( array( 'enabled' => false ) )->data['after']['state'] === 'off' && ! file_exists( $file ) );
// A foreign file (or symlink) appearing at the name: never replaced, no temp left.
file_put_contents( $file, "<?php // appeared mid-write\n" );
$nl_race = Ratesight_Install_Lock::write_file();
check( 'no link(): a foreign file at the name is refused (409) and left byte-identical', is_array( $nl_race ) && $nl_race[0] === 'rs_install_lock_foreign_file' && $nl_race[2] === 409 && file_get_contents( $file ) === "<?php // appeared mid-write\n" && mu_entries() === array( 'ratesight-install-lock.php' ) );
unlink( $file );
file_put_contents( $file, Ratesight_Install_Lock::lock_file_content() );
check( 'no link(): our own file already there is success (null), untouched', Ratesight_Install_Lock::write_file() === null && file_get_contents( $file ) === Ratesight_Install_Lock::lock_file_content() );
unlink( $file );
// Read-back: after the exclusive write the result is only OK if file_state() says on.
check( 'no link(): write_file() succeeds and file_state() reads it back as on', Ratesight_Install_Lock::write_file() === null && Ratesight_Install_Lock::file_state() === 'on' );
unlink( $file );
Ratesight_Install_Lock::$simulate_unavailable = array( 'link', 'chmod', 'opcache_invalidate' );
check( 'no link(), no chmod(), no opcache_invalidate(): still writes and reads back', Ratesight_Install_Lock::write_file() === null && Ratesight_Install_Lock::file_state() === 'on' );
unlink( $file );
Ratesight_Install_Lock::$simulate_unavailable = array();

// The real thing: a PHP process whose disable_functions really lists link() (3.16.2 died here: "Call to undefined function link()").
$child = $root . '/child.php';
file_put_contents( $child, '<?php define( "ABSPATH", ' . var_export( $root . '/', true ) . ' ); define( "WP_CONTENT_DIR", ' . var_export( WP_CONTENT_DIR, true ) . ' ); define( "WPMU_PLUGIN_DIR", ' . var_export( WPMU_PLUGIN_DIR, true ) . ' ); require ' . var_export( __DIR__ . '/../includes/class-ratesight-install-lock.php', true ) . '; try { $r = Ratesight_Install_Lock::write_file(); echo json_encode( array( "r" => $r, "state" => Ratesight_Install_Lock::file_state() ) ); } catch ( Throwable $e ) { echo json_encode( array( "threw" => get_class( $e ) . ": " . $e->getMessage() ) ); }' );
$out = shell_exec( escapeshellarg( PHP_BINARY ) . ' -d disable_functions=link,symlink,chmod,opcache_invalidate ' . escapeshellarg( $child ) . ' 2>&1' );
$child_res = json_decode( (string) $out, true );
check( 'real disable_functions=link: write_file() succeeds (no "undefined function link()")', is_array( $child_res ) && array_key_exists( 'r', $child_res ) && $child_res['r'] === null && ( $child_res['state'] ?? '' ) === 'on' && is_file( $file ) );
@unlink( $file );
@unlink( $child );

// Our own managed self-update does not depend on any of the four capabilities or on any user capability.
$release = file_get_contents( __DIR__ . '/../includes/class-ratesight-release-update.php' );
check( 'managed self-update checks no user capability (no current_user_can / user_can)', ! preg_match( '/\b(current_user_can|user_can)\s*\(/', $release ) );
check( 'managed self-update never names install_plugins / upload_plugins / install_themes / upload_themes', ! preg_match( '/\b(install|upload)_(plugins|themes)\b/', $release ) );
check( 'managed self-update gates only on wp_is_file_mod_allowed, which the lock does not touch', str_contains( $release, "wp_is_file_mod_allowed( 'automatic_updater' )" ) );

// A file we did not write is never overwritten or deleted.
@unlink( $file );
file_put_contents( $file, "<?php // someone else's lock\n" );
$foreign_on = post( array( 'enabled' => true ) );
check( 'a foreign file at that name refuses ON (409) and is left byte-identical', $foreign_on->status === 409 && $foreign_on->data['code'] === 'rs_install_lock_foreign_file' && file_get_contents( $file ) === "<?php // someone else's lock\n" && $foreign_on->data['state'] === 'foreign' );
$foreign_off = post( array( 'enabled' => false ) );
check( 'a foreign file refuses OFF (409) and is not deleted', $foreign_off->status === 409 && is_file( $file ) );
file_put_contents( $file, Ratesight_Install_Lock::lock_file_content() . "\n// edited\n" );
check( 'our file with one edit is no longer ours (foreign)', Ratesight_Install_Lock::file_state() === 'foreign' );
check( 'an edited file is not removed on uninstall', ( Ratesight_Install_Lock::remove_on_uninstall() || true ) && is_file( $file ) );
unlink( $file );
$target = $root . '/elsewhere.php';
file_put_contents( $target, Ratesight_Install_Lock::lock_file_content() );
if ( @symlink( $target, $file ) ) {
	check( 'a symlink at that name is foreign even when it points at our content', Ratesight_Install_Lock::file_state() === 'foreign' && post( array( 'enabled' => false ) )->status === 409 && is_link( $file ) );
	unlink( $file );
}

// Off removes only our file; other mu-plugins stay.
file_put_contents( WPMU_PLUGIN_DIR . '/someone-else.php', "<?php\n" );
post( array( 'enabled' => true ) );
$off = post( array( 'enabled' => false ) );
check( 'POST enabled:false removes our file and nothing else', $off->status === 200 && $off->data['ok'] === true && $off->data['after']['state'] === 'off' && ! file_exists( $file ) && is_file( WPMU_PLUGIN_DIR . '/someone-else.php' ) );
$off_again = post( array( 'enabled' => false ) );
check( 'POST enabled:false with nothing there changes nothing', $off_again->status === 200 && $off_again->data['changed'] === false );

// Uninstall removes our file.
post( array( 'enabled' => true ) );
Ratesight_Install_Lock::remove_on_uninstall();
check( 'uninstall removes our lock file', ! file_exists( $file ) && is_file( WPMU_PLUGIN_DIR . '/someone-else.php' ) );

// Unwritable folder: a clear reason, nothing written.
if ( function_exists( 'posix_geteuid' ) && posix_geteuid() === 0 ) {
	echo "skip   unwritable folder checks (running as root)\n";
} else {
	chmod( WPMU_PLUGIN_DIR, 0555 );
	clearstatcache();
	$ro = post( array( 'enabled' => true ) );
	check( 'an unwritable mu-plugins folder refuses ON (409) with a plain reason', $ro->status === 409 && $ro->data['code'] === 'rs_install_lock_folder_unwritable' && str_contains( $ro->data['message'], 'not writable' ) && ! file_exists( $file ) );
	check( 'GET says not writable and why', Ratesight_Install_Lock::status()['writable'] === false && is_string( Ratesight_Install_Lock::status()['unwritable_reason'] ) );
	chmod( WPMU_PLUGIN_DIR, 0755 );
}

// Cleanup.
foreach ( mu_entries() as $entry ) unlink( WPMU_PLUGIN_DIR . '/' . $entry );
@rmdir( WPMU_PLUGIN_DIR );
@unlink( $target );
@rmdir( WP_CONTENT_DIR );
@rmdir( $root );
echo $failures === 0 ? "ALL OK\n" : "{$failures} FAILED\n";
exit( $failures === 0 ? 0 : 1 );
