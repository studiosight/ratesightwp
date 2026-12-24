<?php
/**
 * Managed update on a plugin folder that is not named `ratesight` (for example a copy installed
 * from a code-host "Download ZIP"). Runs standalone: php tests/test-release-update-folder.php
 */

$folder_root = sys_get_temp_dir() . '/ratesight-folder-test-' . getmypid();
define( 'ABSPATH', $folder_root . '/' );
define( 'WP_CONTENT_DIR', $folder_root . '/wp-content' );
define( 'WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins' );
define( 'RATESIGHT_PLUGIN_DIR', WP_PLUGIN_DIR . '/example-plugin-main/' );
mkdir( RATESIGHT_PLUGIN_DIR, 0777, true );

class WP_Error {
	public function __construct( private string $code, private string $message = '', private array $data = array() ) {}
	public function get_error_code(): string { return $this->code; }
}
class Folder_Test_Filesystem {
	public array $moves = array();
	public function exists( $path ) { return file_exists( $path ); }
	public function delete( $path, $recursive = false ) {
		if ( ! file_exists( $path ) ) return true;
		if ( is_dir( $path ) ) {
			foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $entry ) $this->delete( $path . '/' . $entry, true );
			return rmdir( $path );
		}
		return unlink( $path );
	}
	public function move( $from, $to, $overwrite = false ) { $this->moves[] = array( $from, $to ); return rename( $from, $to ); }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function trailingslashit( $value ) { return untrailingslashit( $value ) . '/'; }
function wp_normalize_path( $path ) { return preg_replace( '#/+#', '/', str_replace( '\\', '/', (string) $path ) ); }

require dirname( __DIR__ ) . '/includes/class-ratesight-release-update.php';

$failures = 0;
function check_folder_case( string $label, bool $ok ): void {
	global $failures;
	echo ( $ok ? 'PASS' : 'FAIL' ) . " - {$label}\n";
	if ( ! $ok ) $failures++;
}

$wp_filesystem = new Folder_Test_Filesystem();
$basename      = 'example-plugin-main/ratesight.php';
$source        = file_get_contents( dirname( __DIR__ ) . '/includes/class-ratesight-release-update.php' );

check_folder_case( 'a plain folder directly inside the plugins directory is accepted', Ratesight_Release_Update::installed_directory() === 'example-plugin-main' );
// The plugins directory reached through a symlink (managed hosts) still resolves to the same place.
$linked_plugins = $folder_root . '/linked-plugins';
$link_ok        = @symlink( WP_PLUGIN_DIR, $linked_plugins );
check_folder_case( 'realpath comparison is used for the plugins directory', str_contains( $source, 'realpath( untrailingslashit( WP_PLUGIN_DIR ) )' ) && ( ! $link_ok || realpath( $linked_plugins ) === realpath( WP_PLUGIN_DIR ) ) );
check_folder_case( 'the old folder-name refusal is gone from preflight', ! str_contains( $source, "'noncanonical_plugin_directory'" ) );
check_folder_case( 'an unsupported folder still blocks preflight', str_contains( $source, "\$reasons[] = 'plugin_directory_unsupported'" ) );
check_folder_case( 'the offer names the installed folder, not the standard one', str_contains( $source, "'slug'        => \$directory" ) && str_contains( $source, "'plugin'      => \$basename" ) && ! str_contains( $source, "'slug'        => 'ratesight'" ) );
check_folder_case( 'the in-place filter is added only off the standard folder and always removed', str_contains( $source, 'if ( self::CANONICAL_DIRECTORY !== $directory ) {' ) && str_contains( $source, "remove_filter( 'upgrader_source_selection', \$in_place, 10 )" ) );
check_folder_case( 'the package layout check still requires the standard folder', str_contains( $source, "\$roots !== array( 'ratesight' )" ) && Ratesight_Release_Update::PLUGIN_BASENAME === 'ratesight/ratesight.php' );

// Our own upgrade: the unpacked `ratesight` folder is renamed to the installed folder's name.
$unpacked = $folder_root . '/upgrade/package-1';
mkdir( $unpacked . '/ratesight', 0777, true );
file_put_contents( $unpacked . '/ratesight/ratesight.php', "<?php\n" );
$renamed = Ratesight_Release_Update::source_for_installed_directory( $unpacked . '/ratesight/', array( 'plugin' => $basename ), $basename, 'example-plugin-main' );
check_folder_case( 'our upgrade is redirected to the installed folder name', $renamed === $unpacked . '/example-plugin-main/' && is_file( $unpacked . '/example-plugin-main/ratesight.php' ) && ! file_exists( $unpacked . '/ratesight' ) );

// A leftover folder of that name in the unpack area is replaced, not merged.
$unpacked2 = $folder_root . '/upgrade/package-2';
mkdir( $unpacked2 . '/ratesight', 0777, true );
mkdir( $unpacked2 . '/example-plugin-main', 0777, true );
file_put_contents( $unpacked2 . '/ratesight/ratesight.php', "<?php // new\n" );
file_put_contents( $unpacked2 . '/example-plugin-main/stale.php', "<?php // stale\n" );
$renamed2 = Ratesight_Release_Update::source_for_installed_directory( $unpacked2 . '/ratesight', array( 'plugin' => $basename ), $basename, 'example-plugin-main' );
check_folder_case( 'a stale folder in the unpack area is replaced', $renamed2 === $unpacked2 . '/example-plugin-main/' && ! file_exists( $unpacked2 . '/example-plugin-main/stale.php' ) );

// Any other plugin's upgrade passes through untouched.
$other = $folder_root . '/upgrade/package-3';
mkdir( $other . '/ratesight', 0777, true );
$before = count( $wp_filesystem->moves );
$untouched = Ratesight_Release_Update::source_for_installed_directory( $other . '/ratesight/', array( 'plugin' => 'another/another.php' ), $basename, 'example-plugin-main' );
check_folder_case( 'another plugin upgrade is not touched', $untouched === $other . '/ratesight/' && count( $wp_filesystem->moves ) === $before && is_dir( $other . '/ratesight' ) );
$no_context = Ratesight_Release_Update::source_for_installed_directory( $other . '/ratesight/', null, $basename, 'example-plugin-main' );
check_folder_case( 'an upgrade with no context is not touched', $no_context === $other . '/ratesight/' );
$earlier_error = new WP_Error( 'earlier' );
check_folder_case( 'an earlier filter error is passed through', Ratesight_Release_Update::source_for_installed_directory( $earlier_error, array( 'plugin' => $basename ), $basename, 'example-plugin-main' ) === $earlier_error );

// A package that did not unpack to `ratesight` is refused rather than renamed.
$odd = $folder_root . '/upgrade/package-4';
mkdir( $odd . '/something-else', 0777, true );
$refused = Ratesight_Release_Update::source_for_installed_directory( $odd . '/something-else/', array( 'plugin' => $basename ), $basename, 'example-plugin-main' );
check_folder_case( 'an unexpected unpacked folder is refused', $refused instanceof WP_Error && $refused->get_error_code() === 'rs_release_source_rename_failed' && is_dir( $odd . '/something-else' ) );

// The new copy must answer for itself after an update.
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code'] ?? 0; }
function wp_remote_retrieve_body( $response ) { return $response['body'] ?? ''; }
$answer = static fn( int $code, string $body ): array => array( 'response' => array( 'code' => $code ), 'body' => $body );
check_folder_case( 'own answer with the new version passes', Ratesight_Release_Update::is_own_answer( $answer( 200, '{"plugin_version":"3.16.5"}' ), '3.16.5' ) );
check_folder_case( 'own answer with the old version fails', ! Ratesight_Release_Update::is_own_answer( $answer( 200, '{"plugin_version":"3.16.4"}' ), '3.16.5' ) );
check_folder_case( 'a cached or challenge page fails', ! Ratesight_Release_Update::is_own_answer( $answer( 200, '<html><body>Checking your browser</body></html>' ), '3.16.5' ) );
check_folder_case( 'a critical-error page fails', ! Ratesight_Release_Update::is_own_answer( $answer( 500, '{"plugin_version":"3.16.5"}' ), '3.16.5' ) );
check_folder_case( 'a request error fails', ! Ratesight_Release_Update::is_own_answer( new WP_Error( 'http_request_failed' ), '3.16.5' ) );
check_folder_case( 'other JSON fails', ! Ratesight_Release_Update::is_own_answer( $answer( 200, '{"code":"rest_no_route"}' ), '3.16.5' ) );
check_folder_case( 'a failed self-check restores the backup before any receipt is written', strpos( $source, 'self::new_copy_answers(' ) < strpos( $source, "update_option( 'ratesight_plugin_update_receipt'" ) && str_contains( $source, 'rs_release_self_check_failed_restored' ) );

check_folder_case( 'a restore that did not complete keeps the backup and never leaves the folder missing', str_contains( $source, '$retain_backup = ! $restored;' ) && str_contains( $source, 'copy_dir( $backup, $current )' ) );

echo $failures ? "{$failures} FOLDER CHECKS FAILED\n" : "ALL FOLDER CHECKS PASSED\n";
@unlink( $folder_root . '/linked-plugins' );
$wp_filesystem->delete( $folder_root, true );
exit( $failures ? 1 : 0 );
