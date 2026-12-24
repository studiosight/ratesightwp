<?php
/**
 * Signed, dashboard-managed plugin updates.
 *
 * @package Ratesight
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Release_Update {
	public const CONTRACT            = 'ratesight-plugin-release-v1';
	public const MAX_MANIFEST_BYTES  = 4096;
	public const MAX_PACKAGE_BYTES   = 26214400;
	public const MAX_EXTRACTED_BYTES = 67108864;
	public const MAX_PACKAGE_ENTRIES = 500;
	/** The main file's path INSIDE a release package, and the standard install path. */
	public const PLUGIN_BASENAME     = 'ratesight/ratesight.php';
	public const CANONICAL_DIRECTORY = 'ratesight';

	/**
	 * The folder this plugin is installed in (name only, never a path), or '' when that folder
	 * cannot be the target of a managed update.
	 *
	 * A copy installed from a code-host "Download ZIP" lives in a folder with another name. Until
	 * 3.16.5 a managed update refused there (`noncanonical_plugin_directory`), because WordPress
	 * installs a package under the package's own folder name: the new copy would land NEXT TO the
	 * old one and the active plugin entry would point at a deleted folder. The update now installs
	 * in place (see source_for_installed_directory), so any plain folder directly inside the
	 * plugins directory is accepted. The standard folder is returned as-is with no further checks,
	 * so nothing changes for a standard install.
	 */
	public static function installed_directory(): string {
		if ( ! defined( 'RATESIGHT_PLUGIN_DIR' ) ) return '';
		$path = untrailingslashit( RATESIGHT_PLUGIN_DIR );
		$name = basename( $path );
		if ( self::CANONICAL_DIRECTORY === $name ) return $name;
		if ( ! preg_match( '/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,63}$/', $name ) ) return '';
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) return '';
		// RATESIGHT_PLUGIN_DIR comes from a resolved __FILE__ while WP_PLUGIN_DIR may contain a
		// symlink (common on managed hosts), so both sides are resolved before comparing.
		$parent  = realpath( dirname( $path ) );
		$plugins = realpath( untrailingslashit( WP_PLUGIN_DIR ) );
		if ( false === $parent || false === $plugins || wp_normalize_path( $parent ) !== wp_normalize_path( $plugins ) ) return '';
		// The folder itself must be a real folder under the name WordPress knows it by.
		if ( is_link( untrailingslashit( WP_PLUGIN_DIR ) . '/' . $name ) || ! is_dir( untrailingslashit( WP_PLUGIN_DIR ) . '/' . $name ) ) return '';
		return $name;
	}

	/** `folder/ratesight.php` as WordPress knows the installed plugin. */
	private static function installed_basename(): string {
		return self::installed_directory() . '/ratesight.php';
	}

	/**
	 * `upgrader_source_selection` step for our own update on a non-standard folder: rename the
	 * unpacked `ratesight` folder to the installed folder's name, so WordPress installs over the
	 * existing copy and the plugin stays active. Acts only on an upgrade of `$basename`; any other
	 * upgrade passes through untouched.
	 *
	 * @param mixed  $source     Unpacked package folder (or a WP_Error from an earlier filter).
	 * @param mixed  $hook_extra Upgrade context; `plugin` is the basename being upgraded.
	 * @param string $basename   Our installed basename.
	 * @param string $directory  Our installed folder name.
	 * @return mixed
	 */
	public static function source_for_installed_directory( $source, $hook_extra, string $basename, string $directory ) {
		global $wp_filesystem;
		if ( is_wp_error( $source ) || ! is_string( $source ) || ! is_array( $hook_extra ) || ( $hook_extra['plugin'] ?? '' ) !== $basename ) return $source;
		$from = untrailingslashit( $source );
		if ( basename( $from ) !== self::CANONICAL_DIRECTORY || '' === $directory || ! is_object( $wp_filesystem ) ) {
			return self::error( 'rs_release_source_rename_failed', 500 );
		}
		$to = trailingslashit( dirname( $from ) ) . $directory;
		if ( $wp_filesystem->exists( $to ) ) $wp_filesystem->delete( $to, true );
		if ( ! $wp_filesystem->move( $from, $to, true ) ) return self::error( 'rs_release_source_rename_failed', 500 );
		return trailingslashit( $to );
	}

	public static function register_route(): void {
		register_rest_route( 'ratesight/v1', '/plugin-update', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( self::class, 'handle' ),
			'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_mutation' ),
		) );
	}

	public static function handle( \WP_REST_Request $request ) {
		$params = $request->get_json_params();
		$action = is_array( $params ) ? (string) ( $params['action'] ?? '' ) : '';
		if ( ! in_array( $action, array( 'preflight', 'apply', 'rollback' ), true ) ) {
			return self::error( 'rs_release_action_invalid', 400 );
		}

		$manifest = self::validated_manifest( $params );
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}

		$operation_id = is_array( $params ) ? (string) ( $params['operationId'] ?? '' ) : '';
		if ( in_array( $action, array( 'apply', 'rollback' ), true ) && ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $operation_id ) ) {
			return self::error( 'rs_release_operation_invalid', 400 );
		}
		if ( 'rollback' === $action ) {
			if ( ( $params['confirm'] ?? null ) !== true ) return self::error( 'rs_release_confirmation_required', 409 );
			return self::rollback_release( $manifest, $operation_id );
		}

		$preflight = self::preflight_result( $manifest );
		if ( $action === 'preflight' ) {
			return new \WP_REST_Response( $preflight, 200 );
		}
		if ( ( $params['confirm'] ?? null ) !== true ) {
			return self::error( 'rs_release_confirmation_required', 409 );
		}
		if ( ! $preflight['eligible'] ) {
			return new \WP_REST_Response( $preflight, 409 );
		}

		return self::apply_release( $manifest, $preflight, $operation_id );
	}

	private static function validated_manifest( $params ) {
		$manifest_json = is_array( $params ) ? (string) ( $params['manifestJson'] ?? '' ) : '';
		$signature     = is_array( $params ) ? (string) ( $params['signature'] ?? '' ) : '';
		if ( $manifest_json === '' || strlen( $manifest_json ) > self::MAX_MANIFEST_BYTES || ! preg_match( '#^[A-Za-z0-9+/]{64,128}={0,2}$#', $signature ) ) {
			return self::error( 'rs_release_manifest_invalid', 400 );
		}
		if ( ! Ratesight_Pairing::verify_control_plane_signature( $manifest_json, $signature ) ) {
			return self::error( 'rs_release_signature_invalid', 403 );
		}

		$manifest = json_decode( $manifest_json, true );
		if ( ! is_array( $manifest ) || ( $manifest['contract'] ?? '' ) !== self::CONTRACT ) {
			return self::error( 'rs_release_manifest_invalid', 400 );
		}

		$version             = (string) ( $manifest['version'] ?? '' );
		$sha256             = (string) ( $manifest['sha256'] ?? '' );
		$asset_url          = (string) ( $manifest['assetUrl'] ?? '' );
		$min_php            = (string) ( $manifest['minPhp'] ?? '' );
		$min_wordpress      = (string) ( $manifest['minWordPress'] ?? '' );
		$min_managed_version = (string) ( $manifest['minManagedVersion'] ?? '' );
		$version_pattern    = '/^[0-9]+\.[0-9]+\.[0-9]+$/';
		$asset_pattern      = '#^https://github\.com/studiosight/ratesightwp/releases/download/v' . preg_quote( $version, '#' ) . '/ratesight-' . preg_quote( $version, '#' ) . '-[a-f0-9]{7,40}\.zip$#';
		if ( ! preg_match( $version_pattern, $version ) || ! preg_match( '/^[a-f0-9]{64}$/', $sha256 ) || ! preg_match( '/^[0-9]+\.[0-9]+(?:\.[0-9]+)?$/', $min_php ) || ! preg_match( '/^[0-9]+\.[0-9]+(?:\.[0-9]+)?$/', $min_wordpress ) || ! preg_match( $version_pattern, $min_managed_version ) || ! preg_match( $asset_pattern, $asset_url ) ) {
			return self::error( 'rs_release_manifest_invalid', 400 );
		}

		return array(
			'version'           => $version,
			'sha256'           => $sha256,
			'assetUrl'          => $asset_url,
			'minPhp'            => $min_php,
			'minWordPress'      => $min_wordpress,
			'minManagedVersion' => $min_managed_version,
			'manifestDigest'    => hash( 'sha256', $manifest_json ),
		);
	}

	private static function preflight_result( array $manifest ): array {
		$current    = defined( 'RATESIGHT_RELEASE_VERSION' ) ? RATESIGHT_RELEASE_VERSION : '0.0.0';
		$wp_version = (string) get_bloginfo( 'version' );
		$reasons    = array();
		if ( ! Ratesight_Pairing::is_connected() ) $reasons[] = 'dashboard_pairing_required';
		if ( version_compare( $manifest['version'], $current, '<=' ) ) $reasons[] = 'target_not_newer';
		if ( version_compare( $current, $manifest['minManagedVersion'], '<' ) ) $reasons[] = 'managed_bridge_too_old';
		if ( version_compare( PHP_VERSION, $manifest['minPhp'], '<' ) ) $reasons[] = 'php_too_old';
		if ( version_compare( $wp_version, $manifest['minWordPress'], '<' ) || version_compare( $wp_version, '6.3', '<' ) ) $reasons[] = 'wordpress_rollback_unavailable';
		if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'automatic_updater' ) ) $reasons[] = 'file_modifications_disabled';
		if ( '' === self::installed_directory() ) $reasons[] = 'plugin_directory_unsupported';
		return array(
			'ok'               => true,
			'contract'         => self::CONTRACT,
			'eligible'         => $reasons === array(),
			'currentVersion'   => $current,
			'targetVersion'    => $manifest['version'],
			'blockedBy'        => $reasons,
			'applySupported'   => true,
			'rollbackSupported' => version_compare( $wp_version, '6.3', '>=' ),
		);
	}

	private static function apply_release( array $manifest, array $preflight, string $operation_id ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';

		if ( ! \WP_Upgrader::create_lock( 'ratesight_plugin_update', 300 ) ) {
			return self::error( 'rs_release_update_locked', 409 );
		}

		$package       = null;
		$retain_backup = false;
		try {
			$backup = self::backup_plugin( $operation_id );
			if ( is_wp_error( $backup ) ) return $backup;
			$package = download_url( $manifest['assetUrl'], 60 );
			if ( is_wp_error( $package ) || ! is_string( $package ) ) {
				return self::error( 'rs_release_download_failed', 502 );
			}
			$size = filesize( $package );
			if ( false === $size || $size < 1 || $size > self::MAX_PACKAGE_BYTES || ! hash_equals( $manifest['sha256'], (string) hash_file( 'sha256', $package ) ) ) {
				return self::error( 'rs_release_package_integrity_failed', 422 );
			}

			$inspection = self::inspect_package( $package, $manifest['version'] );
			if ( is_wp_error( $inspection ) ) {
				return $inspection;
			}

			$directory = self::installed_directory();
			$basename  = self::installed_basename();
			if ( '' === $directory ) return self::error( 'rs_release_plugin_directory_unsupported', 409 );
			// `slug` is the folder WordPress keeps its own temporary backup under and restores from if
			// the new version fails to load, so it must be the real folder, not the standard name.
			$offer = (object) array(
				'id'          => 'ratesight-managed-' . $manifest['version'],
				'slug'        => $directory,
				'plugin'      => $basename,
				'new_version' => $manifest['version'],
				'package'     => $package,
				'url'         => 'https://github.com/studiosight/ratesightwp',
			);
			$updates_before = get_site_transient( 'update_plugins' );
			$updates        = is_object( $updates_before ) ? clone $updates_before : new \stdClass();
			$updates->response = isset( $updates->response ) && is_array( $updates->response ) ? $updates->response : array();
			$updates->response[ $basename ] = $offer;
			set_site_transient( 'update_plugins', $updates );
			// Standard folder: no filter at all, the update runs exactly as before.
			$in_place = null;
			if ( self::CANONICAL_DIRECTORY !== $directory ) {
				$in_place = static function ( $source, $remote_source = null, $upgrader = null, $hook_extra = null ) use ( $basename, $directory ) {
					return self::source_for_installed_directory( $source, $hook_extra, $basename, $directory );
				};
				add_filter( 'upgrader_source_selection', $in_place, 10, 4 );
			}
			try {
				$result = self::explicit_updater()->update( 'plugin', $offer );
			} finally {
				if ( null !== $in_place ) remove_filter( 'upgrader_source_selection', $in_place, 10 );
				if ( false === $updates_before ) delete_site_transient( 'update_plugins' );
				else set_site_transient( 'update_plugins', $updates_before );
			}
			if ( is_wp_error( $result ) || true !== $result ) {
				return self::error( 'rs_release_update_failed', 500 );
			}

			$installed = get_plugin_data( WP_PLUGIN_DIR . '/' . $basename, false, false );
			if ( (string) ( $installed['Version'] ?? '' ) !== $manifest['version'] ) {
				return self::error( 'rs_release_post_update_version_mismatch', 500 );
			}
			// WordPress checks a new plugin version by loading one of the site's own pages. When a page
			// cache or a firewall answers that request, a version that cannot load passes the check and
			// stays installed; this plugin, and with it the signed rollback, would then be unreachable.
			// So the new copy must answer for itself, or the previous copy is put back right here.
			if ( ! self::new_copy_answers( $manifest['version'] ) ) {
				$restored = self::restore_backup( $operation_id );
				// A restore that did not complete must never cost the only good copy: keep the backup.
				$retain_backup = ! $restored;
				return self::error( $restored ? 'rs_release_self_check_failed_restored' : 'rs_release_self_check_failed_not_restored', 500 );
			}
			update_option( 'ratesight_plugin_update_receipt', array(
				'operation_id'  => $operation_id,
				'from_version'   => $preflight['currentVersion'],
				'to_version'     => $manifest['version'],
				'manifest_digest' => $manifest['manifestDigest'],
				'applied_at'     => time(),
			), false );
			$retain_backup = true;
			return new \WP_REST_Response( array(
				'ok'               => true,
				'contract'         => self::CONTRACT,
				'applied'          => true,
				'fromVersion'      => $preflight['currentVersion'],
				'targetVersion'    => $manifest['version'],
				'verifiedOnDisk'   => true,
				'readbackRequired' => true,
			), 200 );
		} finally {
			if ( is_string( $package ) && file_exists( $package ) ) wp_delete_file( $package );
			if ( ! $retain_backup ) self::delete_backup( $operation_id );
			\WP_Upgrader::release_lock( 'ratesight_plugin_update' );
		}
	}

	/**
	 * True only when a response is this plugin's own capabilities answer reporting `$version`.
	 * Anything else (an error, a cached or challenge page, a critical-error page, another version)
	 * is not proof that the new copy loads.
	 *
	 * @param mixed $response wp_remote_get() result.
	 */
	public static function is_own_answer( $response, string $version ): bool {
		if ( is_wp_error( $response ) || ! is_array( $response ) ) return false;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) return false;
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $body ) && isset( $body['plugin_version'] ) && is_string( $body['plugin_version'] ) && $body['plugin_version'] === $version;
	}

	/** One fresh request to this site's own unsigned capabilities route, read from the new copy. */
	private static function new_copy_answers( string $version ): bool {
		// Redirects are followed (a site that forces https or www answers its stored address with
		// one, and WordPress's own check follows them too); the body still has to be our own answer.
		// One second try covers a server that serves the old compiled code for a moment.
		for ( $try = 0; $try < 2; $try++ ) {
			if ( $try > 0 ) sleep( 2 );
			$url      = add_query_arg( 'rs_self_check', bin2hex( random_bytes( 8 ) ), rest_url( 'ratesight/v1/capabilities' ) );
			$response = wp_remote_get( $url, array(
				'timeout'     => 20,
				'redirection' => 3,
				'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ),
				'headers'     => array( 'Cache-Control' => 'no-cache', 'Accept' => 'application/json' ),
			) );
			if ( self::is_own_answer( $response, $version ) ) return true;
		}
		return false;
	}

	/** Put the backup taken for `$operation_id` back in place of the installed copy. */
	private static function restore_backup( string $operation_id ): bool {
		global $wp_filesystem;
		if ( ! WP_Filesystem() ) return false;
		$backup  = self::backup_directory( $operation_id );
		$current = untrailingslashit( RATESIGHT_PLUGIN_DIR );
		$failed  = trailingslashit( WP_CONTENT_DIR ) . 'ratesight-rollback/failed-' . $operation_id;
		if ( ! $wp_filesystem->is_dir( $backup ) ) return false;
		if ( $wp_filesystem->exists( $failed ) ) $wp_filesystem->delete( $failed, true );
		if ( ! $wp_filesystem->move( $current, $failed, true ) ) return false;
		if ( ! $wp_filesystem->move( $backup, $current, true ) ) {
			// Never leave the site without a plugin folder: put the set-aside copy back, and if even
			// that fails, copy the backup in (the backup itself stays where it is).
			if ( ! $wp_filesystem->move( $failed, $current, true ) && ! $wp_filesystem->is_dir( $current ) ) {
				if ( wp_mkdir_p( $current ) ) copy_dir( $backup, $current );
			}
			return false;
		}
		$wp_filesystem->delete( $failed, true );
		if ( function_exists( 'wp_opcache_invalidate_directory' ) ) wp_opcache_invalidate_directory( $current );
		return true;
	}

	/**
	 * Where the copy of the previous version is kept for a signed rollback.
	 *
	 * NOT inside wp-content/upgrade: WordPress empties that whole folder at the start of every
	 * package unpack (WP_Upgrader::unpack_package), which deleted the backup during the very
	 * update it was taken for, so a later signed rollback answered "backup missing".
	 */
	private static function backup_directory( string $operation_id ): string {
		return trailingslashit( WP_CONTENT_DIR ) . 'ratesight-rollback/' . $operation_id;
	}

	private static function backup_plugin( string $operation_id ) {
		global $wp_filesystem;
		if ( ! WP_Filesystem() ) return self::error( 'rs_release_filesystem_unavailable', 503 );
		$prior = get_option( 'ratesight_plugin_update_receipt', array() );
		$prior_operation = is_array( $prior ) ? (string) ( $prior['operation_id'] ?? '' ) : '';
		if ( $prior_operation !== $operation_id && preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $prior_operation ) ) self::delete_backup( $prior_operation );
		$backup = self::backup_directory( $operation_id );
		// A new update starts from a clean folder: copies left by an earlier update that did not
		// finish (no receipt points at them) would otherwise stay for good.
		$leftovers = $wp_filesystem->dirlist( dirname( $backup ) );
		if ( is_array( $leftovers ) ) {
			foreach ( array_keys( $leftovers ) as $leftover ) {
				if ( 'index.php' !== $leftover ) $wp_filesystem->delete( trailingslashit( dirname( $backup ) ) . $leftover, true );
			}
		}
		if ( $wp_filesystem->exists( $backup ) ) $wp_filesystem->delete( $backup, true );
		if ( ! wp_mkdir_p( dirname( $backup ) ) ) return self::error( 'rs_release_backup_failed', 500 );
		if ( ! $wp_filesystem->exists( dirname( $backup ) . '/index.php' ) ) $wp_filesystem->put_contents( dirname( $backup ) . '/index.php', "<?php\n// Silence is golden.\n" );
		if ( ! wp_mkdir_p( $backup ) ) return self::error( 'rs_release_backup_failed', 500 );
		$result = copy_dir( untrailingslashit( RATESIGHT_PLUGIN_DIR ), $backup );
		return is_wp_error( $result ) ? self::error( 'rs_release_backup_failed', 500 ) : $backup;
	}

	private static function delete_backup( string $operation_id ): void {
		global $wp_filesystem;
		if ( WP_Filesystem() ) $wp_filesystem->delete( self::backup_directory( $operation_id ), true );
	}

	private static function rollback_release( array $manifest, string $operation_id ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		global $wp_filesystem;
		$receipt = get_option( 'ratesight_plugin_update_receipt', array() );
		if ( ! is_array( $receipt ) || ! hash_equals( (string) ( $receipt['operation_id'] ?? '' ), $operation_id )
			|| ! hash_equals( (string) ( $receipt['to_version'] ?? '' ), $manifest['version'] ) ) return self::error( 'rs_release_rollback_receipt_invalid', 409 );
		if ( ! WP_Filesystem() ) return self::error( 'rs_release_filesystem_unavailable', 503 );
		if ( ! $wp_filesystem->is_dir( self::backup_directory( $operation_id ) ) ) return self::error( 'rs_release_rollback_backup_missing', 409 );
		if ( ! self::restore_backup( $operation_id ) ) return self::error( 'rs_release_rollback_failed', 500 );
		$installed = get_plugin_data( WP_PLUGIN_DIR . '/' . self::installed_basename(), false, false );
		if ( (string) ( $installed['Version'] ?? '' ) !== (string) ( $receipt['from_version'] ?? '' ) ) return self::error( 'rs_release_rollback_version_mismatch', 500 );
		delete_option( 'ratesight_plugin_update_receipt' );
		return new \WP_REST_Response( array(
			'ok'              => true,
			'contract'        => self::CONTRACT,
			'rolledBack'      => true,
			'failedVersion'   => $manifest['version'],
			'restoredVersion' => (string) $receipt['from_version'],
		), 200 );
	}

	private static function explicit_updater(): \WP_Automatic_Updater {
		return new class() extends \WP_Automatic_Updater {
			public function should_update( $type, $item, $context ) {
				return $type === 'plugin';
			}

			public function update( $type, $item ) {
				$run_as_background = static function () {
					return true;
				};
				add_filter( 'wp_doing_cron', $run_as_background, PHP_INT_MAX );
				try {
					return parent::update( $type, $item );
				} finally {
					remove_filter( 'wp_doing_cron', $run_as_background, PHP_INT_MAX );
				}
			}
		};
	}

	private static function inspect_package( string $package, string $version ) {
		global $wp_filesystem;
		if ( ! WP_Filesystem() ) {
			return self::error( 'rs_release_filesystem_unavailable', 503 );
		}
		$directory = trailingslashit( get_temp_dir() ) . 'ratesight-inspect-' . wp_generate_uuid4();
		if ( ! wp_mkdir_p( $directory ) ) {
			return self::error( 'rs_release_inspection_failed', 500 );
		}
		try {
			$result = unzip_file( $package, $directory );
			if ( is_wp_error( $result ) ) return self::error( 'rs_release_archive_invalid', 422 );
			return self::validate_extracted_package( $directory, $version );
		} finally {
			$wp_filesystem->delete( $directory, true );
		}
	}

	public static function validate_extracted_package( string $directory, string $version ) {
		$roots = array_values( array_diff( scandir( $directory ) ?: array(), array( '.', '..' ) ) );
		if ( $roots !== array( 'ratesight' ) || ! is_dir( $directory . '/ratesight' ) || is_link( $directory . '/ratesight' ) ) {
			return self::error( 'rs_release_archive_layout_invalid', 422 );
		}

		$count = 0;
		$bytes = 0;
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $directory . '/ratesight', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $entry ) {
			$count++;
			if ( $count > self::MAX_PACKAGE_ENTRIES || $entry->isLink() ) return self::error( 'rs_release_archive_layout_invalid', 422 );
			if ( $entry->isFile() ) {
				$bytes += $entry->getSize();
				if ( $bytes > self::MAX_EXTRACTED_BYTES ) return self::error( 'rs_release_archive_too_large', 422 );
			}
		}

		$main = $directory . '/' . self::PLUGIN_BASENAME;
		if ( ! is_file( $main ) || is_link( $main ) ) return self::error( 'rs_release_archive_layout_invalid', 422 );
		$data = get_plugin_data( $main, false, false );
		if ( (string) ( $data['Name'] ?? '' ) !== 'Ratesight' || (string) ( $data['Version'] ?? '' ) !== $version ) {
			return self::error( 'rs_release_embedded_version_mismatch', 422 );
		}
		return true;
	}

	private static function error( string $code, int $status ): \WP_Error {
		return new \WP_Error( $code, 'Ratesight managed plugin update failed.', array( 'status' => $status ) );
	}
}
