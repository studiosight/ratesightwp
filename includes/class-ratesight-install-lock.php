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

	/** Test seam only: function names to treat as unavailable, as a host's disable_functions would. */
	public static array $simulate_unavailable = array();

	/**
	 * True when a PHP function can be called here: it exists AND is not listed in disable_functions (or the
	 * Suhosin blacklist). A disabled function is "undefined" to PHP 8: calling it is a fatal Error that @
	 * does not silence, so every optional filesystem call in this class goes through this check.
	 */
	public static function usable( string $name ): bool {
		$name = strtolower( $name );
		if ( in_array( $name, array_map( 'strtolower', self::$simulate_unavailable ), true ) ) {
			return false;
		}
		if ( ! function_exists( $name ) ) {
			return false;
		}
		foreach ( array( 'disable_functions', 'suhosin.executor.func.blacklist' ) as $setting ) {
			$list = array_map( static function ( $f ) { return strtolower( trim( $f ) ); }, explode( ',', (string) ini_get( $setting ) ) );
			if ( in_array( $name, $list, true ) ) {
				return false;
			}
		}
		return true;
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

	/**
	 * True when the lock is denying the four capabilities in THIS request (the file loaded at boot).
	 *
	 * Decided from the lock's own state only: the constant the file defines, our exact file on disk, and
	 * our own map_meta_cap closure (the one declared in the lock file) answering 'do_not_allow' for each of
	 * the four capabilities. It never calls map_meta_cap() or apply_filters(), so no other plugin's filter
	 * runs here (3.16.0 called map_meta_cap( $cap, 0 ), and a site filter that threw on user 0 turned every
	 * GET and POST /install-lock into a 500 once the file existed). It never throws: any error reads false.
	 */
	public static function enforced(): bool {
		try {
			if ( ! defined( self::LOADED_CONSTANT ) || self::file_state() !== 'on' ) {
				return false;
			}
			$ours = self::own_filter();
			if ( $ours === null ) {
				return false;
			}
			foreach ( self::LOCKED_CAPS as $cap ) {
				$caps = $ours( array( $cap ), $cap );
				if ( ! is_array( $caps ) || ! in_array( 'do_not_allow', $caps, true ) ) {
					return false;
				}
			}
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Our own map_meta_cap callback as registered in WordPress's hook table: the closure whose source file
	 * is our lock file. null when it is not registered (file not loaded, or removed by someone). Reads the
	 * hook table only; runs nothing.
	 */
	private static function own_filter(): ?\Closure {
		global $wp_filter;
		if ( ! isset( $wp_filter['map_meta_cap'] ) ) {
			return null;
		}
		$hook    = $wp_filter['map_meta_cap'];
		$by_prio = is_object( $hook ) ? ( $hook->callbacks ?? null ) : $hook;
		if ( ! is_array( $by_prio ) ) {
			return null;
		}
		$own_path = self::file_path();
		$own_real = @realpath( $own_path );
		foreach ( $by_prio as $callbacks ) {
			if ( ! is_array( $callbacks ) ) {
				continue;
			}
			foreach ( $callbacks as $entry ) {
				$fn = is_array( $entry ) ? ( $entry['function'] ?? null ) : null;
				if ( ! $fn instanceof \Closure ) {
					continue;
				}
				$file = ( new \ReflectionFunction( $fn ) )->getFileName();
				if ( ! is_string( $file ) ) {
					continue;
				}
				if ( $file === $own_path || ( $own_real !== false && @realpath( $file ) === $own_real ) ) {
					return $fn;
				}
			}
		}
		return null;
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

	/**
	 * The lock's status. Never throws: a part that fails (another plugin's file_mod_allowed filter, a
	 * filesystem error) degrades to false / null instead of turning the request into a 500.
	 */
	public static function status(): array {
		try {
			$state = self::file_state();
		} catch ( \Throwable $e ) {
			$state = 'foreign'; // Unknown: treat as not ours, so nothing is written or deleted on a guess.
		}
		$since = null;
		if ( $state === 'on' ) {
			try {
				$mtime = @filemtime( self::file_path() );
				$since = $mtime ? gmdate( 'c', $mtime ) : null;
			} catch ( \Throwable $e ) {
				$since = null;
			}
		}
		try {
			$problem = self::folder_problem();
		} catch ( \Throwable $e ) {
			$problem = 'The must-use plugins folder could not be checked.';
		}
		return array(
			'state'       => $state,
			'enforced'    => self::enforced(),
			'file'        => 'wp-content/mu-plugins/' . self::FILE_NAME,
			'since'       => $since,
			'writable'    => $problem === '',
			'unwritable_reason' => $problem === '' ? null : $problem,
			'locked_caps' => self::LOCKED_CAPS,
			'uses_disallow_file_mods' => false,
			'file_mods_allowed' => self::file_mods_allowed(),
		);
	}

	/** wp_is_file_mod_allowed( 'automatic_updater' ), or null when unknown (no WordPress, or a filter on it threw). */
	private static function file_mods_allowed(): ?bool {
		try {
			return function_exists( 'wp_is_file_mod_allowed' ) ? (bool) wp_is_file_mod_allowed( 'automatic_updater' ) : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	private static function refusal( string $code, string $message, int $status ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'ok' => false, 'code' => $code, 'message' => $message ) + self::status(), $status );
	}

	public static function handle_get( $request ) {
		try {
			return new \WP_REST_Response( array( 'ok' => true ) + self::status(), 200 );
		} catch ( \Throwable $e ) {
			return new \WP_REST_Response( array( 'ok' => false, 'code' => 'rs_install_lock_status_failed', 'message' => 'The install lock status could not be read.', 'state' => self::safe_file_state() ), 200 );
		}
	}

	/** file_state() that never throws ('foreign' when unknown, so nothing is written or deleted on a guess). */
	private static function safe_file_state(): string {
		try {
			return self::file_state();
		} catch ( \Throwable $e ) {
			return 'foreign';
		}
	}

	public static function handle_post( $request ) {
		try {
			return self::handle_post_inner( $request );
		} catch ( \Throwable $e ) {
			$diagnostic = self::diagnostic( $e );
			self::log_diagnostic( $diagnostic );
			// Last resort. Turning the lock OFF must always work for our own known file, so an unexpected
			// error never leaves a file that can only be removed by hand.
			$data = null;
			try {
				$data = $request->get_json_params() ?: $request->get_body_params();
			} catch ( \Throwable $ignored ) {
				$data = null;
			}
			if ( is_array( $data ) && ( $data['enabled'] ?? null ) === false && ( $data['dry_run'] ?? false ) === false ) {
				$error = self::remove_file();
				$state = self::safe_file_state();
				if ( $error === null ) {
					return new \WP_REST_Response( array( 'ok' => $state === 'off', 'changed' => true, 'dry_run' => false, 'after' => array( 'state' => $state ) ), 200 );
				}
				return new \WP_REST_Response( array( 'ok' => false, 'code' => $error[0], 'message' => $error[1], 'state' => $state ), $error[2] );
			}
			return new \WP_REST_Response( array( 'ok' => false, 'code' => 'rs_install_lock_failed', 'message' => 'The install lock could not be changed.', 'state' => self::safe_file_state(), 'diagnostic' => $diagnostic ), 500 );
		}
	}

	/**
	 * A safe description of an unexpected error, for the 500 body and the PHP error log: the exception
	 * class (short name), the message cut to 160 characters with absolute paths reduced to file names
	 * and long token-like strings masked, the file:line of the throw, and the first 3 trace frames as
	 * file:line function. Never request data, headers, option values, file contents or call arguments
	 * (the trace is read frame by frame; getTraceAsString() is not used). Never throws.
	 */
	public static function diagnostic( \Throwable $e ): array {
		try {
			$class = get_class( $e );
			$pos   = strrpos( $class, '\\' );
			$frames = array();
			foreach ( array_slice( $e->getTrace(), 0, 3 ) as $frame ) {
				$where = isset( $frame['file'] ) ? basename( (string) $frame['file'] ) . ':' . (int) ( $frame['line'] ?? 0 ) : '[internal]';
				$fn    = ( isset( $frame['class'] ) ? self::clean_symbol( (string) $frame['class'] ) . '::' : '' ) . self::clean_symbol( (string) ( $frame['function'] ?? '' ) );
				$frames[] = $where . ' ' . $fn;
			}
			return array(
				'exception' => self::clean_symbol( $pos === false ? $class : substr( $class, $pos + 1 ) ),
				'message'   => self::sanitize_message( $e->getMessage() ),
				'at'        => basename( $e->getFile() ) . ':' . (int) $e->getLine(),
				'trace'     => $frames,
			);
		} catch ( \Throwable $ignored ) {
			return array( 'exception' => 'unknown', 'message' => '', 'at' => '', 'trace' => array() );
		}
	}

	/** Message for diagnostics: paths to base names, token-like runs masked, 160 characters at most. */
	public static function sanitize_message( string $message ): string {
		$message = (string) preg_replace_callback( '~(?:[A-Za-z]:)?[\\\\/][^\s\'"`<>()\[\]{}:;,|]*~', static function ( $m ) {
			$base = basename( str_replace( '\\', '/', $m[0] ) );
			return $base === '' ? '[path]' : $base;
		}, $message );
		$message = (string) preg_replace( '~\b(Bearer|Basic)\s+\S+~i', '$1 [redacted]', $message );
		$message = (string) preg_replace( '~[A-Za-z0-9_\-+=]{24,}~', '[redacted]', $message );
		$message = (string) preg_replace( '~\s+~', ' ', $message );
		$message = trim( $message );
		return strlen( $message ) > 160 ? substr( $message, 0, 160 ) : $message;
	}

	private static function clean_symbol( string $name ): string {
		return substr( (string) preg_replace( '~[^A-Za-z0-9_\\{}:]~', '', $name ), 0, 80 );
	}

	/** One sanitized line in the PHP error log. Never throws. */
	private static function log_diagnostic( array $d ): void {
		try {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ratesight-install-lock ' . $d['exception'] . ': ' . $d['message'] . ' at ' . $d['at'] . ' via ' . implode( ' <- ', $d['trace'] ) );
		} catch ( \Throwable $ignored ) {
			return;
		}
	}

	private static function handle_post_inner( $request ) {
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
		// Filesystem warnings (link() on a filesystem without hard links, or the call refused by the host, a mkdir race) are expected here and
		// handled by the return values. A site error handler that turns every warning into an exception, even
		// when the call is silenced with @, must not turn them into a 500: swallow them for this call only.
		set_error_handler( static function () { return true; } );
		try {
			return self::write_file_inner();
		} finally {
			restore_error_handler();
		}
	}

	private static function invalidate_opcache( string $path ): void {
		if ( self::usable( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true ); // phpcs:ignore
		}
	}

	/**
	 * Temp file, then link(): link() creates the name only if nothing is there yet (atomic create-if-absent),
	 * so a file that appeared since the check is never replaced. Where the filesystem cannot hard-link, falls
	 * back to rename() after one more check.
	 *
	 * @return array|null|false false = placed, keep going; null = done (already ours); array = failure.
	 */
	private static function place_with_link( string $dir, string $target, string $content ) {
		try {
			$suffix = bin2hex( random_bytes( 6 ) );
		} catch ( \Throwable $e ) {
			$suffix = dechex( getmypid() ) . dechex( mt_rand() );
		}
		$tmp     = $dir . '/.' . self::FILE_NAME . '.tmp-' . $suffix;
		$written = @file_put_contents( $tmp, $content, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( $written !== strlen( $content ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			return array( 'rs_install_lock_write_failed', 'The lock file could not be written to the must-use plugins folder (disk full or not writable).', 500 );
		}
		if ( self::usable( 'chmod' ) ) {
			@chmod( $tmp, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}
		$placed = @link( $tmp, $target ); // phpcs:ignore
		if ( ! $placed ) {
			if ( is_link( $target ) || file_exists( $target ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				return self::file_state() === 'on' ? null : self::appeared_error();
			}
			$placed = @rename( $tmp, $target ); // phpcs:ignore
		} else {
			@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		if ( ! $placed ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			return array( 'rs_install_lock_write_failed', 'The lock file could not be moved into the must-use plugins folder.', 500 );
		}
		return false;
	}

	/**
	 * No link(): fopen( 'xb' ) creates the file only if nothing exists at the name (a file or a symlink
	 * there makes it fail), then the fixed content is written. If the write is short, the file we just
	 * created (and only that one) is removed.
	 *
	 * @return array|null|false as place_with_link().
	 */
	private static function place_exclusive( string $target, string $content ) {
		$fh = @fopen( $target, 'xb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( $fh === false ) {
			if ( is_link( $target ) || file_exists( $target ) ) {
				return self::file_state() === 'on' ? null : self::appeared_error();
			}
			return array( 'rs_install_lock_write_failed', 'The lock file could not be created in the must-use plugins folder.', 500 );
		}
		$written = @fwrite( $fh, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$closed  = @fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( $written !== strlen( $content ) || ! $closed ) {
			@unlink( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			return array( 'rs_install_lock_write_failed', 'The lock file could not be written to the must-use plugins folder (disk full or not writable).', 500 );
		}
		if ( self::usable( 'chmod' ) ) {
			@chmod( $target, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		}
		return false;
	}

	private static function appeared_error(): array {
		return array( 'rs_install_lock_foreign_file', 'Another file appeared at ' . self::FILE_NAME . ' while writing. It is left alone.', 409 );
	}

	private static function write_file_inner(): ?array {
		$dir = self::mu_dir();
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			return array( 'rs_install_lock_folder_unwritable', 'The must-use plugins folder (wp-content/mu-plugins) could not be created.', 409 );
		}
		$target  = self::file_path();
		$content = self::lock_file_content();
		if ( self::usable( 'link' ) ) {
			$error = self::place_with_link( $dir, $target, $content );
		} else {
			// Hosts that disable link() (GridPane and others): create the name exclusively instead.
			$error = self::place_exclusive( $target, $content );
		}
		if ( $error !== false ) {
			return $error;
		}
		self::invalidate_opcache( $target );
		return self::file_state() === 'on' ? null : array( 'rs_install_lock_write_failed', 'The lock file was written but does not read back as expected.', 500 );
	}

	/**
	 * Remove our file, and only our file.
	 *
	 * @return array|null null on success (or nothing to remove), else array( code, message, http status ).
	 */
	public static function remove_file(): ?array {
		try {
			return self::remove_own_file();
		} catch ( \Throwable $e ) {
			return array( 'rs_install_lock_remove_failed', 'The lock file could not be deleted.', 500 );
		}
	}

	private static function remove_own_file(): ?array {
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
		self::invalidate_opcache( self::file_path() );
		clearstatcache();
		return null;
	}

	/** Uninstall (plugin deleted): remove our lock file, never anything else. Errors are ignored. */
	public static function remove_on_uninstall(): void {
		self::remove_file();
	}
}
