<?php
/**
 * Ratesight install lock: a signed switch that stops people installing or uploading plugins and
 * themes on this site, while updates, activation, deactivation and deletion keep working.
 *
 * Since 3.16.0 (unreleased). Ratesight dashboard staff turn it on or off per site; the request comes
 * through the existing signed channel (rs-hmac-v2, the assistant's WordPress operation contract).
 *
 * How it works: "on" writes ONE must-use plugin, wp-content/mu-plugins/ratesight-install-lock.php,
 * whose content is fixed in this class (lock_file_content()). Nothing from the request is ever written
 * into it. That file adds 'do_not_allow' through map_meta_cap for exactly install_plugins,
 * install_themes, upload_plugins and upload_themes, so even administrators (and multisite super admins)
 * lose those four capabilities. It does NOT use DISALLOW_FILE_MODS, so WordPress updates, automatic
 * updates and the Ratesight managed self-update (class-ratesight-release-update.php, which runs
 * WP_Automatic_Updater / Plugin_Upgrader and checks no user capability) keep working.
 * "off" deletes that file and nothing else.
 *
 * Because it is a must-use plugin, the lock keeps working when the Ratesight plugin is deactivated
 * (on purpose: deactivating Ratesight must not be a way around it). Deleting the Ratesight plugin
 * (uninstall.php) removes the file, because nothing would be left to turn it off.
 *
 * Safety rules:
 *   - the file is written atomically (temp file in the same folder, then link/rename into place);
 *   - a file at that path that we did not write (content not byte-identical to ours, or a symlink) is
 *     never overwritten or deleted: the request is refused with rs_install_lock_foreign_file;
 *   - a mu-plugins folder that cannot be created or written is refused with a plain reason.
 *
 * Endpoint (namespace ratesight/v1):
 *   GET  /install-lock  signed read: { state: on|off|foreign, enforced, file, writable, since, ... }
 *   POST /install-lock  signed mutation: { enabled: bool, dry_run?: bool }. Nothing else is read.
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Install_Lock {

	const ROUTE_NAMESPACE = 'ratesight/v1';
	const ROUTE_PATH      = '/install-lock';
	const FILE_NAME       = 'ratesight-install-lock.php';
	/** Defined by the lock file when WordPress loads it. */
	const LOADED_CONSTANT = 'RATESIGHT_INSTALL_LOCK';
	/** The four capabilities the lock denies. Nothing else. */
	const LOCKED_CAPS = array( 'install_plugins', 'install_themes', 'upload_plugins', 'upload_themes' );

	public static function register_routes() {
		register_rest_route( self::ROUTE_NAMESPACE, self::ROUTE_PATH, array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'handle_get' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_read' ),
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_post' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_mutation' ),
			),
		) );
	}

	/**
	 * The exact bytes of the lock file. Fixed: no variable, option or request value is ever placed in it.
	 * Changing this text is a new version of the file: keep the old text's sha256 readable as ours.
	 */
	public static function lock_file_content(): string {
		return <<<'PHP'
<?php
/**
 * Plugin Name: Ratesight install lock
 * Description: Blocks installing and uploading plugins and themes on this site. Updates, activation, deactivation and deletion keep working. Managed from the Ratesight dashboard; to remove it by hand, delete this file.
 * Version: 1
 * Author: Ratesight
 *
 * Written by the Ratesight plugin (class-ratesight-install-lock.php). Do not edit: an edited file is
 * no longer recognised as Ratesight's and the dashboard will not remove or replace it.
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'RATESIGHT_INSTALL_LOCK' ) ) {
	define( 'RATESIGHT_INSTALL_LOCK', 1 );
}

add_filter(
	'map_meta_cap',
	static function ( $caps, $cap ) {
		if ( in_array( $cap, array( 'install_plugins', 'install_themes', 'upload_plugins', 'upload_themes' ), true ) ) {
			$caps[] = 'do_not_allow';
		}
		return $caps;
	},
	10,
	2
);

PHP;
	}

	/** sha256 of every lock file text we ever wrote (only one so far). */
	public static function known_hashes(): array {
		return array( hash( 'sha256', self::lock_file_content() ) );
	}

	/** The must-use plugins folder, or '' when WordPress has not defined where it is (never outside WordPress). */
	public static function mu_dir(): string {
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			return rtrim( (string) WPMU_PLUGIN_DIR, '/\\' );
		}
		return defined( 'WP_CONTENT_DIR' ) ? rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/mu-plugins' : '';
	}

	public static function file_path(): string {
		return self::mu_dir() . '/' . self::FILE_NAME;
	}

	/** 'off' (no file), 'on' (our exact file), or 'foreign' (something else at that path, incl. a symlink). */
	public static function file_state(): string {
		if ( self::mu_dir() === '' ) {
			return 'off';
		}
		$path = self::file_path();
		if ( is_link( $path ) ) {
			return 'foreign';
		}
		if ( ! file_exists( $path ) ) {
			return 'off';
		}
		if ( ! is_file( $path ) ) {
			return 'foreign';
		}
		$bytes = @file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_string( $bytes ) ) {
			return 'foreign';
		}
		return in_array( hash( 'sha256', $bytes ), self::known_hashes(), true ) ? 'on' : 'foreign';
	}

	/** True when the lock is denying the four capabilities in THIS request (the file loaded at boot). */
	public static function enforced(): bool {
		if ( ! defined( self::LOADED_CONSTANT ) || ! function_exists( 'map_meta_cap' ) ) {
			return false;
		}
		foreach ( self::LOCKED_CAPS as $cap ) {
			if ( ! in_array( 'do_not_allow', (array) map_meta_cap( $cap, 0 ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/** Why the mu-plugins folder cannot take the file, or '' when it can. */
	public static function folder_problem(): string {
		$dir = self::mu_dir();
		if ( $dir === '' ) {
			return 'WordPress did not say where its must-use plugins folder is.';
		}
		if ( is_dir( $dir ) ) {
			return is_writable( $dir ) ? '' : 'The must-use plugins folder (wp-content/mu-plugins) is not writable by WordPress, so the lock file cannot be written. Fix the folder permissions, or ask the host.'; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
		}
		$parent = dirname( $dir );
		return is_dir( $parent ) && is_writable( $parent ) ? '' : 'The must-use plugins folder (wp-content/mu-plugins) does not exist and wp-content is not writable by WordPress, so the lock file cannot be written. Fix the folder permissions, or ask the host.'; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	}

	public static function status(): array {
		$state = self::file_state();
		$since = null;
		if ( $state === 'on' ) {
			$mtime = @filemtime( self::file_path() );
			$since = $mtime ? gmdate( 'c', $mtime ) : null;
		}
		$problem = self::folder_problem();
		return array(
			'state'       => $state,
			'enforced'    => self::enforced(),
			'file'        => 'wp-content/mu-plugins/' . self::FILE_NAME,
			'since'       => $since,
			'writable'    => $problem === '',
			'unwritable_reason' => $problem === '' ? null : $problem,
			'locked_caps' => self::LOCKED_CAPS,
			'uses_disallow_file_mods' => false,
			'file_mods_allowed' => function_exists( 'wp_is_file_mod_allowed' ) ? (bool) wp_is_file_mod_allowed( 'automatic_updater' ) : null,
		);
	}

	private static function refusal( string $code, string $message, int $status ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'ok' => false, 'code' => $code, 'message' => $message ) + self::status(), $status );
	}

	public static function handle_get( $request ) {
		return new \WP_REST_Response( array( 'ok' => true ) + self::status(), 200 );
	}

	public static function handle_post( $request ) {
		$data = $request->get_json_params() ?: $request->get_body_params();
		$data = is_array( $data ) ? $data : array();
		if ( ! array_key_exists( 'enabled', $data ) || ! is_bool( $data['enabled'] ) ) {
			return self::refusal( 'rs_install_lock_enabled_invalid', '"enabled" must be true or false.', 422 );
		}
		$dry_run = $data['dry_run'] ?? false;
		if ( ! is_bool( $dry_run ) ) {
			return self::refusal( 'rs_install_lock_dry_run_invalid', '"dry_run" must be true or false.', 422 );
		}
		foreach ( array_keys( $data ) as $key ) {
			if ( ! in_array( $key, array( 'enabled', 'dry_run' ), true ) ) {
				return self::refusal( 'rs_install_lock_field_unsupported', 'Only "enabled" and "dry_run" are accepted.', 422 );
			}
		}
		$enabled = $data['enabled'];
		$before  = self::status();
		if ( $before['state'] === 'foreign' ) {
			return self::refusal( 'rs_install_lock_foreign_file', 'A file named ' . self::FILE_NAME . ' that Ratesight did not write (or that was edited) is in the must-use plugins folder. It is left alone; remove or rename it by hand first.', 409 );
		}
		$wanted = $enabled ? 'on' : 'off';
		if ( $before['state'] === $wanted ) {
			return new \WP_REST_Response( array( 'ok' => true, 'changed' => false, 'dry_run' => $dry_run, 'before' => $before, 'after' => $before ), 200 );
		}
		if ( $enabled && ! $before['writable'] ) {
			return self::refusal( 'rs_install_lock_folder_unwritable', (string) $before['unwritable_reason'], 409 );
		}
		if ( $dry_run ) {
			return new \WP_REST_Response( array( 'ok' => true, 'changed' => false, 'dry_run' => true, 'would' => $enabled ? 'write' : 'remove', 'before' => $before ), 200 );
		}
		$error = $enabled ? self::write_file() : self::remove_file();
		if ( $error !== null ) {
			return self::refusal( $error[0], $error[1], $error[2] );
		}
		$after = self::status();
		return new \WP_REST_Response( array( 'ok' => $after['state'] === $wanted, 'changed' => true, 'dry_run' => false, 'before' => $before, 'after' => $after ), 200 );
	}

	/**
	 * Write our fixed file atomically. Never replaces a file we did not write.
	 *
	 * @return array|null null on success, else array( code, message, http status ).
	 */
	public static function write_file(): ?array {
		$dir = self::mu_dir();
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			return array( 'rs_install_lock_folder_unwritable', 'The must-use plugins folder (wp-content/mu-plugins) could not be created.', 409 );
		}
		$target  = self::file_path();
		$content = self::lock_file_content();
		$tmp     = $dir . '/.' . self::FILE_NAME . '.tmp-' . bin2hex( random_bytes( 6 ) );
		$written = @file_put_contents( $tmp, $content, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( $written !== strlen( $content ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			return array( 'rs_install_lock_write_failed', 'The lock file could not be written to the must-use plugins folder (disk full or not writable).', 500 );
		}
		@chmod( $tmp, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		// link() creates the name only if nothing is there yet (atomic "create if absent"): a file that
		// appeared since the check is never replaced. Filesystems without hard links fall back to rename()
		// after one more check.
		$placed = @link( $tmp, $target ); // phpcs:ignore
		if ( ! $placed ) {
			if ( is_link( $target ) || file_exists( $target ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				return self::file_state() === 'on' ? null : array( 'rs_install_lock_foreign_file', 'Another file appeared at ' . self::FILE_NAME . ' while writing. It is left alone.', 409 );
			}
			$placed = @rename( $tmp, $target ); // phpcs:ignore
		} else {
			@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		if ( ! $placed ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			return array( 'rs_install_lock_write_failed', 'The lock file could not be moved into the must-use plugins folder.', 500 );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $target, true ); // phpcs:ignore
		}
		return self::file_state() === 'on' ? null : array( 'rs_install_lock_write_failed', 'The lock file was written but does not read back as expected.', 500 );
	}

	/**
	 * Remove our file, and only our file.
	 *
	 * @return array|null null on success (or nothing to remove), else array( code, message, http status ).
	 */
	public static function remove_file(): ?array {
		$state = self::file_state();
		if ( $state === 'off' ) {
			return null;
		}
		if ( $state !== 'on' ) {
			return array( 'rs_install_lock_foreign_file', 'The file at ' . self::FILE_NAME . ' is not the one Ratesight wrote, so it is left alone.', 409 );
		}
		if ( ! @unlink( self::file_path() ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			return array( 'rs_install_lock_remove_failed', 'The lock file could not be deleted (the must-use plugins folder is not writable).', 500 );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( self::file_path(), true ); // phpcs:ignore
		}
		clearstatcache();
		return null;
	}

	/** Uninstall (plugin deleted): remove our lock file, never anything else. Errors are ignored. */
	public static function remove_on_uninstall(): void {
		self::remove_file();
	}
}
