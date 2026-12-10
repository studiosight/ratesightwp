<?php
/**
 * 3.16.0 install lock against REAL WordPress core code (optional).
 *
 * Run with RATESIGHT_WP_CORE=/path/to/wordpress (an unpacked wordpress.org release). Without it the test
 * prints SKIP and passes. No database is needed: it loads WordPress's own hook system (plugin.php,
 * class-wp-hook.php), load.php (is_multisite, wp_is_file_mod_allowed), capabilities.php (map_meta_cap)
 * and class-wp-user.php (WP_User::has_cap), writes the lock with the plugin's own route handler, loads
 * the written mu-plugin through WordPress's add_filter, and asks a real WP_User administrator object
 * what it may do. It also checks that the core files the managed self-update runs through make no user
 * capability check, so the lock cannot stop our update.
 */
$core = rtrim( (string) getenv( 'RATESIGHT_WP_CORE' ), '/' );
if ( $core === '' || ! is_file( $core . '/wp-includes/capabilities.php' ) ) {
	echo "SKIP   RATESIGHT_WP_CORE not set to a WordPress core folder\nALL OK\n";
	exit( 0 );
}

$root = sys_get_temp_dir() . '/rs-install-lock-core-' . getmypid();
define( 'ABSPATH', $core . '/' );
define( 'WPINC', 'wp-includes' );
define( 'WP_CONTENT_DIR', $root . '/wp-content' );
define( 'WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins' );
@mkdir( WP_CONTENT_DIR, 0777, true );

// Translation and deprecation helpers the loaded core functions may reference.
function __( $text, $domain = 'default' ) { return $text; }
function _deprecated_argument( ...$args ) {}
function _doing_it_wrong( ...$args ) {}

// PHP polyfills core relies on (WordPress 6.8+ calls array_all() etc. in WP_User::has_cap on PHP < 8.4).
if ( is_file( $core . '/wp-includes/compat.php' ) ) {
	require_once $core . '/wp-includes/compat.php';
}
require $core . '/wp-includes/plugin.php';
require $core . '/wp-includes/load.php';
require $core . '/wp-includes/capabilities.php';
require $core . '/wp-includes/class-wp-user.php';
include $core . '/wp-includes/version.php';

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
echo 'WordPress core ' . ( $wp_version ?? 'unknown' ) . PHP_EOL;

/** A real WP_User administrator built without the database (allcaps as the administrator role grants). */
function admin_user(): WP_User {
	$user          = ( new ReflectionClass( 'WP_User' ) )->newInstanceWithoutConstructor();
	$user->ID      = 1;
	$user->allcaps = array_fill_keys( array( 'install_plugins', 'install_themes', 'upload_plugins', 'upload_themes', 'update_plugins', 'update_themes', 'update_core', 'activate_plugins', 'delete_plugins', 'delete_themes', 'switch_themes', 'edit_plugins', 'install_languages', 'update_languages', 'manage_options', 'administrator' ), true );
	return $user;
}
$locked = array( 'install_plugins', 'install_themes', 'upload_plugins', 'upload_themes' );
$kept   = array( 'update_plugins', 'update_themes', 'update_core', 'activate_plugins', 'delete_plugins', 'delete_themes', 'switch_themes', 'install_languages', 'update_languages', 'manage_options' );

$admin = admin_user();
check( 'before the lock a real administrator may install and upload plugins and themes', array_reduce( $locked, static fn( $ok, $cap ) => $ok && $admin->has_cap( $cap ), true ) );

$on = Ratesight_Install_Lock::handle_post( new Route_Request( array( 'enabled' => true ) ) );
check( 'the route writes the lock file', $on->status === 200 && $on->data['after']['state'] === 'on' );
check( 'enforced is false in the request that wrote it (mu-plugins load at boot)', $on->data['after']['enforced'] === false );

// WordPress loads mu-plugins with include_once at boot; do the same.
include_once WPMU_PLUGIN_DIR . '/ratesight-install-lock.php';
check( 'the lock added a real map_meta_cap filter', has_filter( 'map_meta_cap' ) !== false );
foreach ( $locked as $cap ) {
	check( "real WP_User administrator: {$cap} denied with the lock on", $admin->has_cap( $cap ) === false );
}
foreach ( $kept as $cap ) {
	check( "real WP_User administrator: {$cap} still allowed with the lock on", $admin->has_cap( $cap ) === true );
}
check( 'enforced() reads true once the file is loaded', Ratesight_Install_Lock::enforced() === true );
check( 'the lock does not change wp_is_file_mod_allowed (automatic_updater and capability_update_core)', wp_is_file_mod_allowed( 'automatic_updater' ) === true && wp_is_file_mod_allowed( 'capability_update_core' ) === true );

// The managed self-update path: WP_Automatic_Updater::update -> Plugin_Upgrader::upgrade -> WP_Upgrader::run,
// with Automatic_Upgrader_Skin. None of these core files checks a user capability, and our class checks none.
foreach ( array( 'class-wp-automatic-updater.php', 'class-wp-upgrader.php', 'class-plugin-upgrader.php', 'class-automatic-upgrader-skin.php', 'class-wp-upgrader-skin.php' ) as $core_file ) {
	$src = (string) file_get_contents( $core . '/wp-admin/includes/' . $core_file );
	check( "core {$core_file} (self-update path) makes no user capability check", $src !== '' && ! preg_match( '/\b(current_user_can|user_can|map_meta_cap)\s*\(/', $src ) );
}
$release = (string) file_get_contents( __DIR__ . '/../includes/class-ratesight-release-update.php' );
check( 'Ratesight_Release_Update uses WP_Automatic_Updater and checks no user capability', str_contains( $release, 'extends \\WP_Automatic_Updater' ) && ! preg_match( '/\b(current_user_can|user_can)\s*\(/', $release ) );

// Hostile plugins on a site with the lock file loaded: a real map_meta_cap filter that throws on user 0,
// one that returns garbage, and a file_mod_allowed filter that throws. 3.16.0 called map_meta_cap( $cap, 0 )
// in enforced(), so every GET and POST /install-lock answered 500 here.
$hostile_calls = 0;
$throwing = static function ( $caps, $cap, $user_id = 0 ) { global $hostile_calls; $hostile_calls++; if ( (int) $user_id === 0 ) { throw new RuntimeException( 'hostile filter: no user' ); } return $caps; };
$garbage  = static function () { global $hostile_calls; $hostile_calls++; return 'garbage'; };
$file_mod = static function () { throw new RuntimeException( 'hostile file_mod_allowed filter' ); };
add_filter( 'map_meta_cap', $throwing, 10, 4 );
add_filter( 'map_meta_cap', $garbage, 99, 1 );
add_filter( 'file_mod_allowed', $file_mod, 10, 2 );
$threw = false;
try { map_meta_cap( 'install_plugins', 0 ); } catch ( Throwable $e ) { $threw = true; }
check( 'the hostile filter really throws through real map_meta_cap( cap, 0 ) (the 3.16.0 crash)', $threw );
$hostile_calls = 0;
function no_throw( callable $fn ) { try { return $fn(); } catch ( Throwable $e ) { return $e; } }
check( 'hostile: enforced() is true and never throws', no_throw( static fn() => Ratesight_Install_Lock::enforced() ) === true );
$hget = no_throw( static fn() => Ratesight_Install_Lock::handle_get( new Route_Request() ) );
check( 'hostile: GET answers 200 (on, enforced, file_mods_allowed null)', $hget instanceof WP_REST_Response && $hget->status === 200 && $hget->data['state'] === 'on' && $hget->data['enforced'] === true && $hget->data['file_mods_allowed'] === null );
$hon = no_throw( static fn() => Ratesight_Install_Lock::handle_post( new Route_Request( array( 'enabled' => true ) ) ) );
check( 'hostile: POST enabled:true (already on) answers 200', $hon instanceof WP_REST_Response && $hon->status === 200 && $hon->data['changed'] === false );
$hoff = no_throw( static fn() => Ratesight_Install_Lock::handle_post( new Route_Request( array( 'enabled' => false ) ) ) );
check( 'hostile: POST enabled:false removes the file (200)', $hoff instanceof WP_REST_Response && $hoff->status === 200 && $hoff->data['after']['state'] === 'off' && ! file_exists( WPMU_PLUGIN_DIR . '/ratesight-install-lock.php' ) );
$hon2 = no_throw( static fn() => Ratesight_Install_Lock::handle_post( new Route_Request( array( 'enabled' => true ) ) ) );
check( 'hostile: POST enabled:true writes it again (200)', $hon2 instanceof WP_REST_Response && $hon2->status === 200 && $hon2->data['after']['state'] === 'on' );
check( 'hostile: no other plugin filter ran during GET/POST', $hostile_calls === 0 );
remove_filter( 'map_meta_cap', $throwing, 10 );
remove_filter( 'map_meta_cap', $garbage, 99 );
remove_filter( 'file_mod_allowed', $file_mod, 10 );

// Off removes it; a fresh process would no longer load it.
$off = Ratesight_Install_Lock::handle_post( new Route_Request( array( 'enabled' => false ) ) );
check( 'the route removes the lock file', $off->status === 200 && $off->data['after']['state'] === 'off' && ! file_exists( WPMU_PLUGIN_DIR . '/ratesight-install-lock.php' ) );

@rmdir( WPMU_PLUGIN_DIR );
@rmdir( WP_CONTENT_DIR );
@rmdir( $root );
echo $failures === 0 ? "ALL OK\n" : "{$failures} FAILED\n";
exit( $failures === 0 ? 0 : 1 );
