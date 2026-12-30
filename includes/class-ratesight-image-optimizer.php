<?php
/**
 * Image optimization: resize oversized uploads, compress / convert to WebP (AVIF when the server
 * can write it), strip personal and location metadata, and write the client's configured business
 * location. Off until it is switched on by the site owner (Ratesight > Image optimization) or from
 * the Ratesight dashboard through the signed /image-optimization route. It is never switched on as
 * a side effect of anything else, such as the dashboard sending a photo location.
 *
 * REMOTE SWITCH (namespace ratesight/v1):
 *   GET  /image-optimization  signed read: the switch, who last changed it, other image optimizers.
 *   POST /image-optimization  signed mutation: { contract: "ratesight-image-optimization-v1",
 *                             enabled: true|false }. Unknown extra keys are ignored.
 * Refusals, nothing written:
 *   400 rs_image_optimization_contract_invalid          wrong or missing contract.
 *   400 rs_image_optimization_enabled_invalid           "enabled" is not true or false.
 *   409 rs_image_optimization_other_optimizer           (on only) another image optimizer is active.
 *   409 rs_image_optimization_owner_switched_off        (on only) it was last switched off on the site.
 * Switching off is never refused. Existing images are not touched either way.
 *
 * NEW UPLOADS (Media Library, block editor, REST, media_handle_sideload, this plugin's own
 * Ratesight_Image_Uploader) are processed in the wp_handle_upload filter, BEFORE WordPress creates
 * the attachment and its sizes. The attachment is therefore created with the optimized file, URL
 * and MIME type from the start: nothing has linked to the original yet. Every size WordPress then
 * generates is scrubbed in wp_generate_attachment_metadata.
 *
 * UPLOADS THIS FEATURE DOES NOT CONVERT (HEIC, which WordPress 6.7+ turns into a JPEG that keeps
 * the phone's EXIF and GPS; files over the size or memory guard) still have their JPEG / PNG /
 * WebP full size and sizes cleaned in place in wp_generate_attachment_metadata, in the same
 * request as the upload. Attachments that already existed are left to the bulk tool. Files of
 * other types (the HEIC original WordPress keeps, TIFF, GIF) cannot be cleaned and are left as
 * they are.
 *
 * MEMORY. Metadata work buffers a whole file (about 3x its size), and an out-of-memory error
 * cannot be caught, so files over Ratesight_Image_Metadata::MAX_BYTES, or that would not fit in
 * the remaining memory_limit, are left untouched and the reason is recorded.
 *
 * EXISTING IMAGES (bulk tool) are optimized IN PLACE: same file names, same format, same URLs.
 * Existing posts, page-builder data, CDN and cache entries keep pointing at files that still exist.
 * Format conversion is deliberately limited to new uploads for that reason. The run started from
 * the Ratesight dashboard (Ratesight_Image_Existing_Run) calls the same optimize_existing() and
 * rollback(), one image per step, under the same batch lock.
 *
 * Idempotent: an optimized attachment carries the META_KEY record and is never processed again by
 * the bulk tool. A size regeneration (e.g. Regenerate Thumbnails) re-scrubs the new size files only.
 *
 * No remote calls, no shell commands. Pixel work goes through WordPress's own image editors
 * (Imagick or GD); metadata work is pure PHP (Ratesight_Image_Metadata).
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

final class Ratesight_Image_Optimizer {

	/** Attachment meta: the optimization record (presence = done). */
	const META_KEY = '_rs_img_opt';
	/** Attachment meta: last failure, so the bulk tool does not retry the same file forever. */
	const ERROR_KEY = '_rs_img_opt_error';
	/** Attachment meta: 1 when an in-place optimization kept backups and can be rolled back. */
	const ROLLBACK_KEY = '_rs_img_opt_rollback';
	/** Attachment meta: in-place run in progress (written before the first file is replaced). */
	const JOURNAL_KEY = '_rs_img_opt_journal';
	/** Attachment meta: 1 while some sizes of an AVIF upload still wait for their AVIF encode. */
	const AVIF_PENDING_KEY = '_rs_img_opt_avif_pending';
	/** Interrupted runs of one attachment before the bulk tool gives up on it. */
	const MAX_ATTEMPTS = 2;

	const RECORD_VERSION = 1;
	const BACKUP_DIR     = 'ratesight-originals';
	/** Length of the random part in the name of a backup file. */
	const BACKUP_NAME_RANDOM = 16;
	/** Option row used as the batch lock (autoload no; value "expiry:random"). */
	const LOCK           = 'ratesight_img_opt_lock';
	const LOCK_TTL       = 120;
	const NONCE          = 'ratesight_img_opt';

	const ROUTE_NAMESPACE = 'ratesight/v1';
	const ROUTE_PATH      = '/image-optimization';
	const CONTRACT        = 'ratesight-image-optimization-v1';
	/** Option: who last changed the switch and when, array( by: 'dashboard'|'site', at: UTC time ). */
	const SWITCH_OPTION   = 'ratesight_img_opt_switch';

	/**
	 * Other image optimizer plugins: main plugin file => display name. Matched on the file name, so
	 * a paid edition or a renamed folder counts too; a key with a folder matches exactly.
	 */
	const OTHER_OPTIMIZERS = array(
		'wp-smush.php'                    => 'Smush',
		'wp-shortpixel.php'               => 'ShortPixel Image Optimizer',
		'short-pixel-ai.php'              => 'ShortPixel Adaptive Images',
		'ewww-image-optimizer.php'        => 'EWWW Image Optimizer',
		'ewww-image-optimizer-cloud.php'  => 'EWWW Image Optimizer Cloud',
		'easy-image-optimizer.php'        => 'Easy Image Optimizer',
		'imagify.php'                     => 'Imagify',
		'optimole-wp.php'                 => 'Optimole',
		'tiny-compress-images.php'        => 'TinyPNG',
		'resmushit.php'                   => 'reSmush.it',
		'webp-converter-for-media.php'    => 'Converter for Media',
		'webp-express.php'                => 'WebP Express',
		'robin-image-optimizer.php'       => 'Robin Image Optimizer',
		'imsanity.php'                    => 'Imsanity',
		'kraken.php'                      => 'Kraken',
		'optimus.php'                     => 'Optimus',
		'image-optimization.php'          => 'Image Optimization by Elementor',
		'webp-uploads/load.php'           => 'Modern Image Formats',
		'wp-compress.php'                 => 'WP Compress',
	);

	/**
	 * Plugins that do more than images: main plugin file => display name and the options that show
	 * their image feature is in use. An option counts when it is on, or, where a value is named,
	 * when its list contains that value.
	 */
	const OTHER_OPTIMIZER_FEATURES = array(
		'jetpack.php'         => array( 'Jetpack', array( 'jetpack_active_modules' => 'photon' ) ),
		'litespeed-cache.php' => array( 'LiteSpeed Cache', array( 'litespeed.conf.img_optm-auto' => null, 'litespeed.conf.img_optm-webp' => null ) ),
		'sg-cachepress.php'   => array( 'SiteGround Speed Optimizer', array( 'siteground_optimizer_compression_level' => null, 'siteground_optimizer_webp_support' => null ) ),
		'wp-optimize.php'     => array( 'WP-Optimize', array( 'wp-optimize-autosmush' => null ) ),
	);

	/** AVIF sizes stop once this share of max_execution_time is used, and never after AVIF_BUDGET_CAP seconds. */
	const AVIF_BUDGET_SHARE = 0.5;
	const AVIF_BUDGET_CAP   = 20;

	/** Upload types this feature touches. GIF (animation) and SVG are never touched. */
	const UPLOAD_MIMES = array( 'image/jpeg', 'image/png', 'image/webp', 'image/bmp', 'image/tiff' );
	/** Existing-image types the bulk tool optimizes in place. */
	const BULK_MIMES = array( 'image/jpeg', 'image/png', 'image/webp' );

	const DEFAULT_MAX_EDGE = 2000;
	const DEFAULT_QUALITY  = 82;
	const BATCH_DEFAULT    = 3;
	const BATCH_MAX        = 10;
	const BATCH_SECONDS    = 15;

	/** Files processed by wp_handle_upload in this request: normalized path => record. */
	private static $pending = array();

	/** Editor capability cache: mime => bool. */
	private static $supports = array();

	/** Files created by the upload currently being processed (temp encodes, backups, converted copies). */
	private static $created = null;

	/** Uploads left untouched because of the size or memory guard: normalized path => reason. */
	private static $skipped = array();

	/** Uploads another plugin opted out of (ratesight_image_optimize_upload): normalized path => true. */
	private static $opted_out = array();

	/** Files that came through wp_handle_upload in this request while the feature was on: normalized path => true. */
	private static $uploaded = array();

	/** Type WordPress writes sizes of an AVIF upload in once the time budget is used ('' = no AVIF upload pending). */
	private static $avif_fallback = '';

	/** True while reencode() saves: the output-format filter must not change this plugin's own encodes. */
	private static $encoding = false;

	/** Request start when the server does not report REQUEST_TIME_FLOAT. */
	private static $started = null;

	/** True while the signed route writes the switch: the change is recorded as the dashboard's. */
	private static $from_dashboard = false;

	// -------------------------------------------------------------------------
	// Wiring
	// -------------------------------------------------------------------------

	public static function register(): void {
		add_filter( 'wp_handle_upload', array( __CLASS__, 'filter_handle_upload' ), 20, 2 );
		add_filter( 'big_image_size_threshold', array( __CLASS__, 'filter_big_image_threshold' ), 20, 3 );
		add_filter( 'wp_editor_set_quality', array( __CLASS__, 'filter_quality' ), 20, 2 );
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'filter_generate_metadata' ), 20, 2 );
		add_filter( 'image_editor_output_format', array( __CLASS__, 'filter_output_format' ), 20, 3 );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete_attachment' ) );

		$switch = Ratesight_Options::option_name( 'img_opt_enabled' );
		add_action( 'add_option_' . $switch, array( __CLASS__, 'on_switch_added' ), 10, 2 );
		add_action( 'update_option_' . $switch, array( __CLASS__, 'on_switch_updated' ), 10, 2 );

		add_action( 'wp_ajax_ratesight_img_opt_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_ratesight_img_opt_apply', array( __CLASS__, 'ajax_apply' ) );
		add_action( 'wp_ajax_ratesight_img_opt_rollback', array( __CLASS__, 'ajax_rollback' ) );
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public static function settings(): array {
		$edge    = self::clamp_edge( Ratesight_Options::get( 'img_opt_max_edge' ) );
		$quality = self::clamp_quality( Ratesight_Options::get( 'img_opt_quality' ) );
		$format  = (string) Ratesight_Options::get( 'img_opt_format' );
		return array(
			'enabled'       => (bool) Ratesight_Options::get( 'img_opt_enabled' ),
			'max_edge'      => $edge,
			'format'        => in_array( $format, array( 'webp', 'avif', 'original' ), true ) ? $format : 'webp',
			'quality'       => $quality,
			'keep_original' => (bool) Ratesight_Options::get( 'img_opt_keep_original' ),
			// The typed fields, else the location supplied from the Google listing, else null: the
			// rule lives in Ratesight_Photo_Location and nowhere else.
			'location'      => Ratesight_Photo_Location::effective_location(),
			// Each photo gets its own point a few metres from that location (see location_for()).
			'geo_vary'      => (bool) Ratesight_Options::get( 'img_geo_vary' ),
		);
	}

	/**
	 * The location to write into the files of ONE known attachment: the configured location,
	 * moved a few metres (the same way every time for that attachment) while "vary" is on. Every
	 * file of an attachment must be written with this value, so the full size and its sizes
	 * carry the same point. Null when no location is configured (files are only cleaned).
	 */
	private static function location_for( array $settings, int $attachment_id ): ?array {
		$location = $settings['location'] ?? null;
		if ( $location === null || empty( $settings['geo_vary'] ) ) {
			return $location;
		}
		return Ratesight_Photo_Location::vary( $location, $attachment_id );
	}

	/** 0 = never resize; otherwise 320..12000 px. */
	public static function clamp_edge( $value ): int {
		if ( $value === '' || $value === null || ! is_numeric( $value ) ) {
			return self::DEFAULT_MAX_EDGE;
		}
		$value = (int) $value;
		if ( $value <= 0 ) {
			return 0;
		}
		return max( 320, min( 12000, $value ) );
	}

	public static function clamp_quality( $value ): int {
		if ( $value === '' || $value === null || ! is_numeric( $value ) || (int) $value <= 0 ) {
			return self::DEFAULT_QUALITY;
		}
		return max( 40, min( 100, (int) $value ) );
	}

	// -------------------------------------------------------------------------
	// The switch: who changed it last, other optimizers, the signed route
	// -------------------------------------------------------------------------

	/** Images tab: the hidden field that carries the value a checkbox was shown with. */
	public static function shown_field( string $key ): string {
		return Ratesight_Options::option_name( $key ) . '_shown';
	}

	/**
	 * The value to save for a checkbox the dashboard can change too (the switch, keep-original).
	 * The tab may have been open while the dashboard changed it: a box the owner did not touch
	 * keeps the stored value.
	 *
	 * @param int   $submitted 1 ticked, 0 not ticked.
	 * @param mixed $shown     '1' or '0' from the hidden field; anything else: not saved by the tab.
	 */
	public static function submitted_checkbox( string $key, int $submitted, $shown ): int {
		if ( in_array( $shown, array( '0', '1' ), true ) && (int) $shown === $submitted ) {
			return (int) (bool) Ratesight_Options::get( $key );
		}
		return $submitted;
	}

	/** First save of the switch: it was off (the default) until now. */
	public static function on_switch_added( $option, $value ): void {
		self::on_switch_updated( false, $value );
	}

	/** Records who changed the switch, only when its value really changed (not on every tab save). */
	public static function on_switch_updated( $old_value, $value ): void {
		if ( (bool) $old_value === (bool) $value ) {
			return;
		}
		update_option( self::SWITCH_OPTION, array( 'by' => self::$from_dashboard ? 'dashboard' : 'site', 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ) ), false );
	}

	/** Who last changed the switch: array( by: 'dashboard'|'site'|null, at: UTC time|null ). */
	public static function switch_record(): array {
		$raw = get_option( self::SWITCH_OPTION, null );
		if ( ! is_array( $raw ) || ! in_array( $raw['by'] ?? null, array( 'dashboard', 'site' ), true ) ) {
			return array( 'by' => null, 'at' => null );
		}
		return array( 'by' => $raw['by'], 'at' => is_string( $raw['at'] ?? null ) ? $raw['at'] : null );
	}

	/**
	 * THE rule for "another image optimizer is active". Pure: the active plugins and a way to read
	 * an option come in, display names come out. Used by the signed route and the Images tab only;
	 * it never switches anything off.
	 *
	 * @param string[] $active_plugins Basenames of the site-active and network-active plugins.
	 * @param callable $read_option    fn( string $option ): mixed.
	 * @return string[]
	 */
	public static function detect_other_optimizers( array $active_plugins, callable $read_option ): array {
		$names = array();
		foreach ( $active_plugins as $basename ) {
			$basename = strtolower( str_replace( '\\', '/', (string) $basename ) );
			$file     = basename( $basename );
			$name     = self::OTHER_OPTIMIZERS[ $basename ] ?? self::OTHER_OPTIMIZERS[ $file ] ?? null;
			if ( $name !== null ) {
				$names[] = $name;
				continue;
			}
			list( $name, $options ) = self::OTHER_OPTIMIZER_FEATURES[ $file ] ?? array( '', array() );
			foreach ( $options as $option => $listed ) {
				$value = $read_option( $option );
				$on    = $listed !== null
					? is_array( $value ) && in_array( $listed, $value, true )
					: is_scalar( $value ) && ! in_array( strtolower( (string) $value ), array( '', '0', 'false', 'off', 'no' ), true );
				if ( $on ) {
					$names[] = $name;
					break;
				}
			}
		}
		return array_values( array_unique( $names ) );
	}

	/** Display names of the other image optimizers active on this site. */
	public static function other_optimizers(): array {
		return self::detect_other_optimizers( Ratesight_Installation::active_plugins(), 'get_option' );
	}

	public static function register_routes(): void {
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

	/** The body of every answer of the route. */
	public static function switch_status(): array {
		$settings = self::settings();
		$record   = self::switch_record();
		$location = Ratesight_Photo_Location::in_effect();
		$output   = self::target_mime( 'image/jpeg', $settings['format'] );
		$warnings = array();
		if ( $settings['format'] !== 'original' && $output === 'image/jpeg' ) {
			$warnings[] = 'no_webp_support';
		}
		if ( $output === 'image/avif' ) {
			$warnings[] = 'avif_no_location';
		}
		if ( $location === 'none' ) {
			$warnings[] = 'no_location_in_effect';
		}
		return array(
			'contract'         => self::CONTRACT,
			'enabled'          => $settings['enabled'],
			'format'           => $settings['format'],
			'keepOriginal'     => $settings['keep_original'],
			'otherOptimizers'  => self::other_optimizers(),
			'warnings'         => $warnings,
			'locationInEffect' => $location,
			'switchedBy'       => $record['by'],
			'switchedAt'       => $record['at'],
		);
	}

	private static function refusal( int $status, string $code, string $message ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'ok' => false, 'code' => $code, 'message' => $message ) + self::switch_status(), $status );
	}

	public static function handle_get( $request ) {
		return new \WP_REST_Response( array( 'ok' => true ) + self::switch_status(), 200 );
	}

	public static function handle_post( $request ) {
		$data = $request->get_json_params() ?: $request->get_body_params();
		$data = is_array( $data ) ? $data : array();
		if ( ( $data['contract'] ?? null ) !== self::CONTRACT ) {
			return self::refusal( 400, 'rs_image_optimization_contract_invalid', '"contract" must be ' . self::CONTRACT . '.' );
		}
		$enable = $data['enabled'] ?? null;
		if ( ! is_bool( $enable ) ) {
			return self::refusal( 400, 'rs_image_optimization_enabled_invalid', '"enabled" must be true or false.' );
		}
		$was_on = self::settings()['enabled'];
		if ( $enable ) {
			$others = self::other_optimizers();
			if ( $others !== array() ) {
				return self::refusal( 409, 'rs_image_optimization_other_optimizer', 'Another image optimizer is active on this site: ' . implode( ', ', $others ) . '.' );
			}
			if ( self::switch_record()['by'] === 'site' && ! $was_on ) {
				return self::refusal( 409, 'rs_image_optimization_owner_switched_off', 'Image optimization was switched off on the site itself. It can only be switched on again there.' );
			}
			if ( ! $was_on ) {
				// First, so that no upload is ever optimized by a remote switch-on without its backup.
				// Already on: the owner's own choice about originals stays.
				update_option( Ratesight_Options::option_name( 'img_opt_keep_original' ), 1 );
			}
		}
		if ( ! $enable || $was_on || self::settings()['keep_original'] ) {
			self::$from_dashboard = true;
			try {
				update_option( Ratesight_Options::option_name( 'img_opt_enabled' ), $enable ? 1 : 0 );
			} finally {
				self::$from_dashboard = false;
			}
		}
		$after = self::switch_status();
		return new \WP_REST_Response( array( 'ok' => $after['enabled'] === $enable ) + $after, 200 );
	}

	// -------------------------------------------------------------------------
	// Server capabilities
	// -------------------------------------------------------------------------

	/** Can a WordPress image editor on this server load AND write this type? */
	public static function editor_supports( string $mime ): bool {
		if ( isset( self::$supports[ $mime ] ) ) {
			return self::$supports[ $mime ];
		}
		$ok = function_exists( 'wp_image_editor_supports' ) && (bool) wp_image_editor_supports( array( 'mime_type' => $mime ) );
		if ( $ok && $mime === 'image/avif' ) {
			// WordPress learned the AVIF type (extension map, upload checks, srcset) in 6.5, and
			// getimagesize() reads AVIF only from PHP 8.2 (8.0/8.1 report nothing or 0x0), so an
			// AVIF encode could not be verified there. AVIF is skipped cleanly: WebP is used instead.
			$ok = PHP_VERSION_ID >= 80200
				&& function_exists( 'get_bloginfo' ) && version_compare( (string) get_bloginfo( 'version' ), '6.5', '>=' );
		}
		self::$supports[ $mime ] = $ok;
		return $ok;
	}

	/** For the settings screen: which libraries and output formats this server has. */
	public static function environment(): array {
		return array(
			'gd'      => extension_loaded( 'gd' ),
			'imagick' => extension_loaded( 'imagick' ),
			'jpeg'    => self::editor_supports( 'image/jpeg' ),
			'webp'    => self::editor_supports( 'image/webp' ),
			'avif'    => self::editor_supports( 'image/avif' ),
		);
	}

	/**
	 * Output type for a new upload. AVIF only when the server can write it, else WebP, else the
	 * original type: a server without WebP support keeps working exactly as before (plus metadata
	 * stripping, which needs no extension).
	 */
	public static function target_mime( string $source_mime, string $format ): string {
		if ( $format === 'avif' && self::editor_supports( 'image/avif' ) ) {
			return 'image/avif';
		}
		if ( ( $format === 'avif' || $format === 'webp' ) && self::editor_supports( 'image/webp' ) ) {
			return 'image/webp';
		}
		return $source_mime;
	}

	private static function extension_for( string $mime ): string {
		$map = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
			'image/avif' => 'avif',
			'image/bmp'  => 'bmp',
			'image/tiff' => 'tif',
		);
		return $map[ $mime ] ?? 'jpg';
	}

	/** Animated GIF / WebP / APNG are never re-encoded (the editors would keep one frame). */
	public static function is_animated( string $path, string $mime ): bool {
		if ( $mime === 'image/gif' ) {
			return true;
		}
		if ( $mime !== 'image/webp' && $mime !== 'image/png' ) {
			return false;
		}
		$head = @file_get_contents( $path, false, null, 0, 65536 ); // phpcs:ignore
		if ( ! is_string( $head ) ) {
			return true; // Unreadable: treat as not safe to re-encode.
		}
		if ( $mime === 'image/webp' ) {
			return strlen( $head ) > 20 && substr( $head, 12, 4 ) === 'VP8X' && ( ord( $head[20] ) & 0x02 );
		}
		$idat = strpos( $head, 'IDAT' );
		$actl = strpos( $head, 'acTL' );
		return $actl !== false && ( $idat === false || $actl < $idat );
	}

	// -------------------------------------------------------------------------
	// Safety helpers (pure: no WordPress state besides the uploads directory)
	// -------------------------------------------------------------------------

	/** Log without secrets: where it happened and the error class / message only. */
	private static function log( string $where, ?\Throwable $error = null, string $message = '' ): void {
		$detail = $error !== null ? get_class( $error ) . ': ' . $error->getMessage() : $message;
		error_log( 'Ratesight image optimization (' . $where . '): ' . substr( $detail, 0, 300 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}

	/**
	 * Is this an existing file inside the uploads directory (symlinks resolved), and not inside
	 * the plugin's own backup directory? Every file the plugin writes must pass this.
	 */
	public static function is_inside_uploads( string $path ): bool {
		$base = self::uploads_base();
		if ( $base === '' || $path === '' ) {
			return false;
		}
		$real_base = realpath( $base );
		$real      = realpath( $path );
		if ( $real_base === false || $real === false || ! is_file( $real ) ) {
			return false;
		}
		$real_base = trailingslashit( wp_normalize_path( $real_base ) );
		$real      = wp_normalize_path( $real );
		return strpos( $real, $real_base ) === 0 && strpos( $real, $real_base . self::BACKUP_DIR . '/' ) !== 0;
	}

	/**
	 * An encoder result may replace or delete an original only when it is a real, non-empty image
	 * of the expected type with valid dimensions (getimagesize is core PHP, no extension needed).
	 */
	public static function is_valid_image_file( string $path, string $expected_mime ): bool {
		clearstatcache( true, $path );
		if ( ! is_file( $path ) || (int) filesize( $path ) <= 0 ) {
			return false;
		}
		$info = @getimagesize( $path ); // phpcs:ignore
		if ( ! is_array( $info ) || (int) ( $info[0] ?? 0 ) < 1 || (int) ( $info[1] ?? 0 ) < 1 ) {
			return false;
		}
		return ( $info['mime'] ?? '' ) === $expected_mime;
	}

	/**
	 * May this file be read whole (metadata rewrite, orientation read, encode)? '' when yes,
	 * otherwise the reason: 'too_large' above Ratesight_Image_Metadata::MAX_BYTES, 'low_memory'
	 * when 4x the file plus what the request already uses would pass memory_limit. An
	 * out-of-memory error cannot be caught, so the caller leaves the file untouched instead.
	 */
	public static function size_guard( string $path, ?int $memory_limit = null, ?int $memory_used = null ): string {
		clearstatcache( true, $path );
		$bytes = (int) @filesize( $path ); // phpcs:ignore
		if ( $bytes > Ratesight_Image_Metadata::MAX_BYTES ) {
			return 'too_large';
		}
		if ( ! Ratesight_Image_Metadata::memory_allows( $bytes, $memory_limit, $memory_used ) ) {
			return 'low_memory';
		}
		return '';
	}

	private static function skip_message( string $reason ): string {
		if ( $reason === 'too_large' ) {
			return 'Larger than ' . (int) round( Ratesight_Image_Metadata::MAX_BYTES / 1048576 ) . ' MB; left as uploaded.';
		}
		if ( $reason === 'low_memory' ) {
			return 'Not enough PHP memory to process this file safely; left as uploaded.';
		}
		return 'Left as uploaded.';
	}

	/** Seconds since this request started. */
	public static function request_elapsed(): float {
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0.0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( $start <= 0.0 ) {
			if ( self::$started === null ) {
				self::$started = microtime( true );
			}
			$start = (float) self::$started;
		}
		return max( 0.0, microtime( true ) - $start );
	}

	/**
	 * Seconds of the request AVIF encoding of sizes may use: AVIF_BUDGET_SHARE of
	 * max_execution_time, never more than AVIF_BUDGET_CAP (also when the limit is 0 = unlimited).
	 */
	public static function avif_budget( ?int $max_execution_time = null ): float {
		$max = $max_execution_time === null ? (int) ini_get( 'max_execution_time' ) : $max_execution_time;
		$cap = (float) self::AVIF_BUDGET_CAP;
		return $max > 0 ? min( $cap, $max * self::AVIF_BUDGET_SHARE ) : $cap;
	}

	public static function avif_budget_used(): bool {
		return self::request_elapsed() >= self::avif_budget();
	}

	/** Type for sizes of an AVIF upload once the budget is used: the uploaded type when WordPress can write it, else WebP, else JPEG. */
	private static function avif_fallback_mime( string $source_mime ): string {
		$candidates = array();
		if ( in_array( $source_mime, Ratesight_Image_Metadata::CLEANABLE, true ) ) {
			$candidates[] = $source_mime;
		}
		$candidates[] = 'image/webp';
		$candidates[] = 'image/jpeg';
		foreach ( $candidates as $mime ) {
			if ( self::editor_supports( $mime ) ) {
				return $mime;
			}
		}
		return '';
	}

	/**
	 * Decide whether an upload can be processed so that the stored file is guaranteed clean.
	 *
	 * JPEG / PNG / WebP: cleaned before encoding (no encoder can carry phone EXIF into any output,
	 * AVIF included) and cleaned again after. BMP has no metadata container. TIFF cannot be cleaned
	 * in place, so it is only processed when it is converted to a type that can be cleaned (WebP,
	 * or the chosen JPEG/PNG/WebP); otherwise it is refused and left exactly as uploaded.
	 *
	 * @return array { target: string, refuse: bool, must_convert: bool, reason: string }
	 */
	public static function plan( string $source, string $target, bool $webp_writable ): array {
		$plan = array( 'target' => $target, 'refuse' => false, 'must_convert' => false, 'reason' => '' );
		if ( $source === 'image/tiff' ) {
			$plan['must_convert'] = true;
			if ( ! in_array( $target, Ratesight_Image_Metadata::CLEANABLE, true ) ) {
				if ( ! $webp_writable ) {
					$plan['refuse'] = true;
					$plan['reason'] = 'tiff_metadata_not_cleanable';
					return $plan;
				}
				$plan['target'] = 'image/webp';
				$plan['reason'] = 'tiff_converted_to_webp';
			}
			return $plan;
		}
		if ( in_array( $source, Ratesight_Image_Metadata::CLEANABLE, true ) || $source === 'image/bmp' ) {
			return $plan;
		}
		$plan['refuse'] = true;
		$plan['reason'] = 'unsupported_type';
		return $plan;
	}

	// -------------------------------------------------------------------------
	// New uploads
	// -------------------------------------------------------------------------

	/**
	 * wp_handle_upload: runs for admin uploads, REST uploads and sideloads, after the file is in
	 * the uploads directory and before the attachment exists. Fails open: on any error the upload
	 * is returned exactly as WordPress handed it over.
	 *
	 * @param array  $upload  { file, url, type } (or { error }).
	 * @param string $context 'upload' or 'sideload'.
	 */
	public static function filter_handle_upload( $upload, $context = 'upload' ) {
		self::$created = array();
		try {
			$result        = self::handle_upload( $upload, (string) $context );
			self::$created = null;
			return $result;
		} catch ( \Throwable $e ) {
			self::log( 'upload', $e );
			self::remove_orphans( is_array( $upload ) ? (string) ( $upload['file'] ?? '' ) : '' );
			return $upload;
		}
	}

	private static function track( string $path ): void {
		if ( is_array( self::$created ) && $path !== '' ) {
			self::$created[] = $path;
		}
	}

	/**
	 * After an exception mid-upload: delete what this run created (temp encodes, backups, a
	 * converted copy), but only while the original upload is still in place, so the returned,
	 * unchanged upload always points at a real file.
	 */
	private static function remove_orphans( string $original ): void {
		$created       = is_array( self::$created ) ? self::$created : array();
		self::$created = null;
		if ( $original === '' || ! is_file( $original ) ) {
			return;
		}
		$keep = wp_normalize_path( $original );
		foreach ( array_unique( $created ) as $path ) {
			if ( wp_normalize_path( $path ) !== $keep && is_file( $path ) ) {
				@unlink( $path ); // phpcs:ignore
			}
		}
	}

	private static function handle_upload( $upload, string $context ) {
		// A new upload: an earlier upload's AVIF time budget never carries over to this one.
		self::$avif_fallback = '';
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) || empty( $upload['type'] ) ) {
			return $upload;
		}
		$settings = self::settings();
		if ( ! $settings['enabled'] ) {
			return $upload;
		}
		/**
		 * Filters whether one upload is optimized. Return false for uploads that are not Media
		 * Library images (e.g. a plugin that stores a file and expects its exact name and type).
		 * Asked for every upload (also types this feature does not convert, such as HEIC) so that
		 * an opt-out also stops the metadata cleaning of the sizes WordPress generates.
		 */
		if ( ! apply_filters( 'ratesight_image_optimize_upload', true, $upload, $context ) ) {
			self::$opted_out[ wp_normalize_path( (string) $upload['file'] ) ] = true;
			return $upload;
		}
		// Only files uploaded in this request are cleaned when their metadata is generated
		// (scrub_unrecorded); existing attachments are left to the bulk tool.
		self::$uploaded[ wp_normalize_path( (string) $upload['file'] ) ] = true;
		if ( ! in_array( $upload['type'], self::UPLOAD_MIMES, true ) ) {
			return $upload;
		}

		$result = self::optimize_upload_file( (string) $upload['file'], (string) $upload['type'], $settings );
		$out    = $upload;
		if ( $result['file'] !== $upload['file'] ) {
			$old_name   = wp_basename( $upload['file'] );
			$new_name   = wp_basename( $result['file'] );
			$url        = (string) $upload['url'];
			$out['url'] = substr( $url, -strlen( $old_name ) ) === $old_name
				? substr( $url, 0, -strlen( $old_name ) ) . $new_name
				: trailingslashit( dirname( $url ) ) . $new_name;
			$out['file'] = $result['file'];
			$out['type'] = $result['mime'];
		}
		if ( $result['record'] !== null ) {
			self::$pending[ wp_normalize_path( $result['file'] ) ] = $result['record'];
			// WordPress encodes every size of an AVIF upload as AVIF, which is slow: once the time
			// budget is used, filter_output_format() writes the remaining sizes in this type.
			self::$avif_fallback = $result['mime'] === 'image/avif' ? self::avif_fallback_mime( (string) $upload['type'] ) : '';
		}
		return $out;
	}

	/**
	 * image_editor_output_format: while WordPress generates the sizes of an AVIF upload made in
	 * this request, sizes saved after the AVIF time budget is used are written in the fallback type
	 * instead. Only size saves (no file name passed) are changed: never this plugin's own encodes,
	 * never WordPress's decision about the full-size file. The sizes left are recorded in
	 * generate_metadata() so the bulk tool can finish them.
	 */
	public static function filter_output_format( $formats, $filename = null, $mime_type = null ) {
		if ( self::$avif_fallback === '' || self::$encoding || $mime_type !== 'image/avif' || ! self::avif_upload_pending() ) {
			return $formats;
		}
		if ( ( is_string( $filename ) && $filename !== '' ) || ! self::avif_budget_used() ) {
			return $formats;
		}
		$formats               = is_array( $formats ) ? $formats : array();
		$formats['image/avif'] = self::$avif_fallback;
		return $formats;
	}

	/** Is an AVIF upload of this request still waiting for its sizes (metadata not generated yet)? */
	private static function avif_upload_pending(): bool {
		foreach ( self::$pending as $record ) {
			if ( is_array( $record ) && ( $record['mime'] ?? '' ) === 'image/avif' ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Only when our resize already applied the owner's long-edge limit: WordPress must not add a
	 * second "-scaled" copy of that file. Files we did not resize keep WordPress's threshold.
	 */
	public static function filter_big_image_threshold( $threshold, $imagesize = null, $file = '' ) {
		if ( is_string( $file ) && $file !== '' ) {
			$record = self::$pending[ wp_normalize_path( $file ) ] ?? null;
			if ( is_array( $record ) && ! empty( $record['resized'] ) ) {
				return false;
			}
		}
		return $threshold;
	}

	/** Quality for every size WordPress encodes while the feature is on. */
	public static function filter_quality( $quality, $mime = '' ) {
		if ( ! in_array( $mime, array( 'image/webp', 'image/avif', 'image/jpeg' ), true ) ) {
			return $quality;
		}
		$settings = self::settings();
		return $settings['enabled'] ? $settings['quality'] : $quality;
	}

	/**
	 * Scrub every generated size and store the record. Also runs on size regeneration for an
	 * attachment that is already optimized (only the size files are touched then). Fails open.
	 */
	public static function filter_generate_metadata( $metadata, $attachment_id = 0 ) {
		try {
			return self::generate_metadata( $metadata, (int) $attachment_id );
		} catch ( \Throwable $e ) {
			self::log( 'metadata #' . (int) $attachment_id, $e );
			return $metadata;
		}
	}

	private static function generate_metadata( $metadata, int $attachment_id ) {
		if ( ! is_array( $metadata ) || $attachment_id <= 0 ) {
			return $metadata;
		}
		$file = (string) get_attached_file( $attachment_id );
		if ( $file === '' ) {
			return $metadata;
		}
		$keys = array( wp_normalize_path( $file ) );
		if ( ! empty( $metadata['original_image'] ) ) {
			// WordPress rotated, scaled or converted (HEIC to JPEG) the upload into a new full
			// size: match on the original too.
			$keys[] = wp_normalize_path( trailingslashit( dirname( $file ) ) . wp_basename( $metadata['original_image'] ) );
		}
		$key       = '';
		$record    = null;
		$opted_out = false;
		$uploaded  = false;
		$skipped   = '';
		foreach ( $keys as $candidate ) {
			if ( isset( self::$uploaded[ $candidate ] ) ) {
				$uploaded = true;
				unset( self::$uploaded[ $candidate ] );
			}
			if ( $record === null && isset( self::$pending[ $candidate ] ) ) {
				$record = self::$pending[ $candidate ];
				$key    = $candidate;
			}
			if ( isset( self::$opted_out[ $candidate ] ) ) {
				$opted_out = true;
				unset( self::$opted_out[ $candidate ] );
			}
			if ( isset( self::$skipped[ $candidate ] ) ) {
				$skipped = (string) self::$skipped[ $candidate ];
				unset( self::$skipped[ $candidate ] );
			}
		}
		$settings = self::settings();

		if ( $record === null ) {
			if ( ! $settings['enabled'] || $opted_out ) {
				return $metadata;
			}
		}
		// Whole size files are read below (WordPress raises it too, but only while it edits pixels).
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}

		if ( $record === null ) {
			$existing = get_post_meta( $attachment_id, self::META_KEY, true );
			if ( is_array( $existing ) ) {
				// Size regeneration of an optimized attachment: only the size files are touched.
				// They get the point the full size carries: offset only when the record says the full
				// size was written with it (an image optimized before the offset existed was not).
				return self::scrub_sizes( $file, $metadata, empty( $existing['geo_varied'] ) ? $settings['location'] : self::location_for( $settings, $attachment_id ) );
			}
			if ( ! $uploaded ) {
				// Not uploaded in this request (e.g. thumbnails regenerated for an old attachment):
				// left as it is. The bulk tool, with its journal and backups, handles those files.
				return $metadata;
			}
			return self::scrub_unrecorded( $attachment_id, $file, $metadata, $settings, $skipped );
		}

		unset( self::$pending[ $key ] );
		self::$avif_fallback = ''; // The sizes are generated: the AVIF time budget no longer applies.
		$location = self::location_for( $settings, $attachment_id );
		if ( $location !== $settings['location'] && ! empty( $record['gps'] ) && self::is_inside_uploads( $key ) ) {
			// The upload filter ran before this attachment had an id, so it wrote the location
			// without the per-photo offset. Now that the id is known, write the same point the
			// sizes get into that file too (metadata only; the pixels are not touched).
			$again = Ratesight_Image_Metadata::rewrite_file( $key, $location, true );
			if ( $again['ok'] ) {
				clearstatcache( true, $key );
				$record['bytes_after'] = (int) @filesize( $key ); // phpcs:ignore
				$record['geo_varied']  = true;
			} else {
				// The full size keeps the exact point, so its sizes get the exact point too.
				self::log( 'metadata #' . $attachment_id, null, 'per-photo point not written to the full size (' . $again['reason'] . ')' );
				$location = $settings['location'];
			}
		}
		if ( $key !== wp_normalize_path( $file ) && self::is_inside_uploads( $file ) ) {
			// The new full size (-scaled / -rotated) was written by WordPress from our file.
			Ratesight_Image_Metadata::rewrite_file( $file, $location, true );
		}
		$metadata = self::scrub_sizes( $file, $metadata, $location );
		$metadata = self::scrub_image_meta( $metadata );
		if ( isset( $record['backups'] ) && $record['backups'] === array() ) {
			unset( $record['backups'] );
		}
		if ( ( $record['mime'] ?? '' ) === 'image/avif' ) {
			$left = self::non_avif_sizes( $metadata );
			if ( $left !== array() ) {
				// The time budget ran out: these sizes stay in the fallback type until the bulk
				// tool (Optimize existing images) encodes them as AVIF.
				$record['avif_pending'] = $left;
				$record['notes'][]      = 'avif_time_budget';
				update_post_meta( $attachment_id, self::AVIF_PENDING_KEY, 1 );
			}
		}
		update_post_meta( $attachment_id, self::META_KEY, $record );
		delete_post_meta( $attachment_id, self::ERROR_KEY );
		return $metadata;
	}

	/**
	 * A file uploaded in this request (through wp_handle_upload) that this feature did not
	 * process: a type it does not convert (HEIC, which WordPress 6.7+ turns into a JPEG that keeps
	 * the phone's EXIF and GPS), or a file over the size or memory guard. Clean the full-size
	 * file and every generated JPEG / PNG / WebP size in place (same names, same type, same URLs).
	 * No optimization record is written, so the bulk tool still treats the attachment as not
	 * optimized. Fails open: a file that cannot be read safely is left as it is.
	 */
	private static function scrub_unrecorded( int $attachment_id, string $file, array $metadata, array $settings, string $skipped ): array {
		$location = self::location_for( $settings, $attachment_id );
		if ( self::is_inside_uploads( $file )
			&& in_array( Ratesight_Image_Metadata::sniff_file( $file ), Ratesight_Image_Metadata::CLEANABLE, true )
			&& self::size_guard( $file ) === '' ) {
			$done = Ratesight_Image_Metadata::rewrite_file( $file, $location, true );
			if ( ! $done['ok'] ) {
				self::log( 'metadata #' . $attachment_id, null, 'full size not cleaned (' . $done['reason'] . ')' );
			}
		}
		$metadata = self::scrub_sizes( $file, $metadata, $location );
		$metadata = self::scrub_image_meta( $metadata );
		if ( $skipped !== '' ) {
			// Recorded, so the bulk tool does not retry a file it cannot process either.
			update_post_meta( $attachment_id, self::ERROR_KEY, array( 'code' => $skipped, 'message' => self::skip_message( $skipped ), 'at' => time() ) );
		}
		return $metadata;
	}

	/** Names of the sizes WordPress wrote in a type other than AVIF. */
	private static function non_avif_sizes( array $metadata ): array {
		$names = array();
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $name => $size ) {
			if ( is_array( $size ) && ! empty( $size['file'] ) && isset( $size['mime-type'] ) && $size['mime-type'] !== 'image/avif' ) {
				$names[] = (string) $name;
			}
		}
		return $names;
	}

	/**
	 * Resize / convert / clean one freshly uploaded file. Any path that cannot end in a verified
	 * clean file returns the upload unchanged with record null (unmarked, nothing claimed).
	 *
	 * @return array { file: string, mime: string, record: array|null }
	 */
	private static function optimize_upload_file( string $path, string $mime, array $settings ): array {
		// First: the pre-clean below already buffers the whole file (about 3x its size).
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		$unchanged = array( 'file' => $path, 'mime' => $mime, 'record' => null );
		if ( ! self::is_inside_uploads( $path ) ) {
			return $unchanged;
		}
		$guard = self::size_guard( $path );
		if ( $guard !== '' ) {
			// Fail open: stored exactly as uploaded; generate_metadata() records the reason.
			self::$skipped[ wp_normalize_path( $path ) ] = $guard;
			self::log( 'upload', null, 'left unprocessed (' . $guard . '): ' . wp_basename( $path ) );
			return $unchanged;
		}
		$plan = self::plan( $mime, self::target_mime( $mime, $settings['format'] ), self::editor_supports( 'image/webp' ) );
		if ( $plan['refuse'] ) {
			self::log( 'upload', null, 'left unprocessed (' . $plan['reason'] . '): ' . wp_basename( $path ) );
			return $unchanged;
		}

		$bytes_before = (int) @filesize( $path ); // phpcs:ignore
		$record       = array(
			'v'            => self::RECORD_VERSION,
			'mode'         => 'upload',
			'at'           => time(),
			'source_mime'  => $mime,
			'mime'         => $mime,
			'quality'      => $settings['quality'],
			'max_edge'     => $settings['max_edge'],
			'resized'      => false,
			'converted'    => false,
			'stripped'     => false,
			'gps'          => false,
			'bytes_before' => $bytes_before,
			'bytes_after'  => $bytes_before,
			'backups'      => array(),
			'notes'        => $plan['reason'] !== '' ? array( $plan['reason'] ) : array(),
		);

		if ( $settings['keep_original'] ) {
			$backup = self::make_backup( $path );
			if ( is_wp_error( $backup ) ) {
				// The owner asked for a (clean) backup; without one, leave the upload exactly as
				// WordPress has it and unmarked, so the bulk tool can pick it up later.
				self::log( 'upload', null, 'backup failed: ' . $backup->get_error_message() );
				return $unchanged;
			}
			$record['backups'][ self::uploads_relative( $path ) ] = $backup;
		}

		// Clean the source BEFORE any encoder sees it (Imagick copies EXIF into its output,
		// including AVIF, which this plugin cannot rewrite afterwards). Orientation is kept so
		// the encoder can still rotate the pixels.
		if ( in_array( $mime, Ratesight_Image_Metadata::CLEANABLE, true ) ) {
			$pre = Ratesight_Image_Metadata::rewrite_file( $path, null, true );
			if ( ! $pre['ok'] ) {
				self::log( 'upload', null, 'metadata could not be cleaned (' . $pre['reason'] . '): ' . wp_basename( $path ) );
				self::delete_backups( $record['backups'] );
				return $unchanged;
			}
		}

		$out_path      = $path;
		$out_mime      = $mime;
		$from_editor   = false;
		$delete_source = false;

		if ( ! self::is_animated( $path, $mime ) && self::editor_supports( $mime ) ) {
			// Try the chosen type, then WebP (AVIF asked but not encodable here), then the source type.
			$targets = array( $plan['target'] );
			if ( $plan['target'] === 'image/avif' && self::editor_supports( 'image/webp' ) ) {
				$targets[] = 'image/webp';
			}
			if ( ! $plan['must_convert'] ) {
				$targets[] = $mime;
			}
			$encoded = null;
			foreach ( array_unique( $targets ) as $try ) {
				$encoded = self::reencode( $path, $try, $settings['max_edge'], $settings['quality'] );
				if ( ! is_wp_error( $encoded ) ) {
					break;
				}
				$record['notes'][] = 'encode_failed:' . $try;
			}
			if ( is_wp_error( $encoded ) || $encoded === null ) {
				$encoded = null;
			} elseif ( $plan['must_convert'] || $encoded['resized'] || $encoded['rotated'] || (int) filesize( $encoded['path'] ) < $bytes_before ) {
				if ( $encoded['mime'] === $mime ) {
					if ( self::replace_file( $encoded['path'], $path ) ) {
						$from_editor = true;
					} else {
						$record['notes'][] = 'replace_failed';
					}
				} else {
					$dir  = dirname( $path );
					$name = wp_unique_filename( $dir, pathinfo( $path, PATHINFO_FILENAME ) . '.' . self::extension_for( $encoded['mime'] ) );
					$dest = trailingslashit( $dir ) . $name;
					self::track( $dest );
					if ( @rename( $encoded['path'], $dest ) ) { // phpcs:ignore
						$out_path      = $dest;
						$out_mime      = $encoded['mime'];
						$from_editor   = true;
						$delete_source = true; // Only once the new file is verified clean, below.
					} else {
						@unlink( $encoded['path'] ); // phpcs:ignore
						$record['notes'][] = 'rename_failed';
					}
				}
				$record['resized'] = $from_editor && $encoded['resized'];
			} else {
				@unlink( $encoded['path'] ); // phpcs:ignore
				$record['notes'][] = 'kept_original_encoding_smaller';
			}
		} else {
			$record['notes'][] = self::is_animated( $path, $mime ) ? 'animated_skipped' : 'no_image_editor';
		}

		if ( $plan['must_convert'] && $out_mime === $mime ) {
			// TIFF that could not be converted: its metadata cannot be cleaned, so nothing is claimed.
			self::log( 'upload', null, 'TIFF left unprocessed (could not convert): ' . wp_basename( $path ) );
			self::delete_backups( $record['backups'] );
			return $unchanged;
		}

		if ( in_array( $out_mime, Ratesight_Image_Metadata::CLEANABLE, true ) ) {
			// Editor output is upright already: drop the orientation tag then. The attachment has no
			// id yet, so this is the location without the per-photo offset: generate_metadata()
			// writes the offset point into this file once the id is known.
			$meta = Ratesight_Image_Metadata::rewrite_file( $out_path, $settings['location'], ! $from_editor );
			if ( ! $meta['ok'] ) {
				if ( $delete_source ) {
					@unlink( $out_path ); // phpcs:ignore -- The cleaned source is still in place.
					$out_path = $path;
					$out_mime = $mime;
				}
				self::log( 'upload', null, 'output could not be verified clean (' . $meta['reason'] . '): ' . wp_basename( $out_path ) );
				self::delete_backups( $record['backups'] );
				return array( 'file' => $out_path, 'mime' => $out_mime, 'record' => null );
			}
			$record['gps'] = $meta['gps'];
		} else {
			// AVIF encoded from a cleaned source, or BMP (no metadata container): clean, but this
			// plugin cannot write the business location into it.
			$record['notes'][] = 'location_not_written:' . $out_mime;
		}
		$record['stripped'] = true;
		if ( $delete_source ) {
			// The original stays out of the public uploads path (a cleaned copy is in the backup
			// directory only when the owner asked for backups).
			@unlink( $path ); // phpcs:ignore
			$record['converted'] = true;
		}
		clearstatcache( true, $out_path );
		$record['mime']        = $out_mime;
		$record['bytes_after'] = (int) @filesize( $out_path ); // phpcs:ignore
		return array( 'file' => $out_path, 'mime' => $out_mime, 'record' => $record );
	}

	// -------------------------------------------------------------------------
	// Pixel work (WordPress image editors)
	// -------------------------------------------------------------------------

	/**
	 * Load, apply the EXIF orientation, shrink to the long-edge limit (never enlarge), encode at the
	 * quality into a sibling temp file of the target type. The result is verified (non-empty,
	 * getimagesize, expected type) before it is returned; otherwise it is deleted and an error comes
	 * back, so a broken encode can never replace or delete an original.
	 *
	 * @return array|\WP_Error { path, mime, width, height, resized, rotated }
	 */
	private static function reencode( string $path, string $target, int $max_edge, int $quality ) {
		if ( ! function_exists( 'wp_get_image_editor' ) ) {
			return new \WP_Error( 'rs_img_no_editor', 'No image editor.' );
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		$orientation = Ratesight_Image_Metadata::file_orientation( $path );
		$editor      = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return $editor;
		}
		$rotated = false;
		if ( $orientation > 1 ) {
			$turned = self::apply_orientation( $editor, $orientation );
			if ( is_wp_error( $turned ) ) {
				return $turned;
			}
			$rotated = true;
		}

		$size    = $editor->get_size();
		$width   = (int) ( $size['width'] ?? 0 );
		$height  = (int) ( $size['height'] ?? 0 );
		$resized = false;
		if ( $max_edge > 0 && max( $width, $height ) > $max_edge ) {
			// resize() fits inside the box and keeps the aspect ratio; it never upscales.
			$done = $editor->resize( $max_edge, $max_edge, false );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			$resized = true;
		}
		$editor->set_quality( $quality );

		$tmp   = trailingslashit( dirname( $path ) ) . pathinfo( $path, PATHINFO_FILENAME ) . '-rs-tmp-' . strtolower( wp_generate_password( 8, false, false ) ) . '.' . self::extension_for( $target );
		self::track( $tmp );
		self::$encoding = true;
		try {
			$saved = $editor->save( $tmp, $target );
		} finally {
			self::$encoding = false;
		}
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$saved_path = (string) ( $saved['path'] ?? '' );
		self::track( $saved_path );
		$saved_mime = (string) ( $saved['mime-type'] ?? $target );
		if ( $saved_path === '' || ! self::is_valid_image_file( $saved_path, $saved_mime ) ) {
			if ( $saved_path !== '' && is_file( $saved_path ) ) {
				@unlink( $saved_path ); // phpcs:ignore
			}
			return new \WP_Error( 'rs_img_invalid', 'The encoded file failed verification.' );
		}
		return array(
			'path'    => $saved_path,
			'mime'    => $saved_mime,
			'width'   => (int) ( $saved['width'] ?? 0 ),
			'height'  => (int) ( $saved['height'] ?? 0 ),
			'resized' => $resized,
			'rotated' => $rotated,
		);
	}

	/** Same transforms as WP_Image_Editor::maybe_exif_rotate(), from our own (extension-free) EXIF read. */
	private static function apply_orientation( $editor, int $orientation ) {
		switch ( $orientation ) {
			case 2:
				return $editor->flip( false, true );
			case 3:
				return $editor->flip( true, true );
			case 4:
				return $editor->flip( true, false );
			case 5:
				$r = $editor->rotate( 90 );
				return is_wp_error( $r ) ? $r : $editor->flip( true, false );
			case 6:
				return $editor->rotate( 270 );
			case 7:
				$r = $editor->rotate( 90 );
				return is_wp_error( $r ) ? $r : $editor->flip( false, true );
			case 8:
				return $editor->rotate( 90 );
		}
		return true;
	}

	private static function replace_file( string $from, string $to ): bool {
		$perms = @fileperms( $to ); // phpcs:ignore
		if ( ! @rename( $from, $to ) ) { // phpcs:ignore
			@unlink( $from ); // phpcs:ignore
			return false;
		}
		if ( $perms && function_exists( 'chmod' ) && ! in_array( 'chmod', array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ), true ) ) { // chmod may be in disable_functions
			@chmod( $to, $perms & 0777 ); // phpcs:ignore
		}
		clearstatcache( true, $to );
		return true;
	}

	// -------------------------------------------------------------------------
	// Sizes and attachment metadata
	// -------------------------------------------------------------------------

	/** Strip + write the business location into every size file; refresh recorded file sizes. */
	private static function scrub_sizes( string $file, array $metadata, ?array $location ): array {
		$dir = trailingslashit( dirname( $file ) );
		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $name => $size ) {
				if ( empty( $size['file'] ) ) {
					continue;
				}
				$path = $dir . wp_basename( $size['file'] );
				if ( ! self::is_inside_uploads( $path ) ) {
					continue;
				}
				$done = Ratesight_Image_Metadata::rewrite_file( $path, $location, true );
				if ( $done['changed'] ) {
					$metadata['sizes'][ $name ]['filesize'] = (int) filesize( $path );
				}
			}
		}
		if ( is_file( $file ) ) {
			clearstatcache( true, $file );
			$metadata['filesize'] = (int) filesize( $file );
		}
		return $metadata;
	}

	/**
	 * WordPress copies camera, credit (owner), copyright, title and keyword fields from the file
	 * into attachment metadata, which the REST API shows publicly: clear them, matching what the
	 * Images tab says is removed. The caption is kept (WordPress may already use it as the excerpt).
	 */
	public static function scrub_image_meta( array $metadata ): array {
		if ( isset( $metadata['image_meta'] ) && is_array( $metadata['image_meta'] ) ) {
			foreach ( array( 'camera', 'credit', 'copyright', 'title' ) as $field ) {
				if ( isset( $metadata['image_meta'][ $field ] ) ) {
					$metadata['image_meta'][ $field ] = '';
				}
			}
			if ( isset( $metadata['image_meta']['keywords'] ) ) {
				$metadata['image_meta']['keywords'] = array();
			}
		}
		return $metadata;
	}

	// -------------------------------------------------------------------------
	// Backups
	// -------------------------------------------------------------------------

	private static function uploads_base(): string {
		$uploads = wp_get_upload_dir();
		return empty( $uploads['basedir'] ) ? '' : trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
	}

	public static function uploads_relative( string $path ): string {
		$base = self::uploads_base();
		$path = wp_normalize_path( $path );
		return ( $base !== '' && strpos( $path, $base ) === 0 ) ? substr( $path, strlen( $base ) ) : '';
	}

	/** Absolute path for an uploads-relative path, or '' when it escapes the uploads directory. */
	public static function uploads_absolute( string $relative, bool $backup_only = false ): string {
		$base = self::uploads_base();
		if ( $base === '' || $relative === '' || strpos( $relative, '..' ) !== false || strpos( $relative, "\0" ) !== false ) {
			return '';
		}
		$relative = ltrim( wp_normalize_path( $relative ), '/' );
		if ( $backup_only && strpos( $relative, self::BACKUP_DIR . '/' ) !== 0 ) {
			return '';
		}
		return $base . $relative;
	}

	private static function backup_root() {
		$base = self::uploads_base();
		if ( $base === '' ) {
			return new \WP_Error( 'rs_img_backup', 'Uploads directory unavailable.' );
		}
		$root = $base . self::BACKUP_DIR;
		if ( ! wp_mkdir_p( $root ) ) {
			return new \WP_Error( 'rs_img_backup', 'Backup directory could not be created.' );
		}
		// Best effort: deny direct web access on Apache / LiteSpeed and stop directory listings.
		if ( ! file_exists( $root . '/index.php' ) ) {
			@file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore
		}
		if ( ! file_exists( $root . '/.htaccess' ) ) {
			@file_put_contents( $root . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n" ); // phpcs:ignore
		}
		return $root;
	}

	/**
	 * Where the copy of one file is written: the file's own name with a random part before the
	 * extension (photo.jpg becomes photo-<16 letters and digits>.jpg). The name is never rebuilt
	 * later: restoring and deleting follow the path recorded for the copy, so a copy recorded
	 * under its plain name before this keeps working.
	 */
	private static function backup_destination( string $plain ): string {
		$extension = (string) pathinfo( $plain, PATHINFO_EXTENSION );
		return trailingslashit( dirname( $plain ) ) . pathinfo( $plain, PATHINFO_FILENAME ) . '-' . strtolower( wp_generate_password( self::BACKUP_NAME_RANDOM, false, false ) ) . ( $extension !== '' ? '.' . $extension : '' );
	}

	/**
	 * Copy one uploads file into the backup directory and clean the COPY's personal and location
	 * metadata (pixels untouched, nothing written). A copy that cannot be cleaned (TIFF) is deleted
	 * and refused. Returns the uploads-relative backup path, which the caller records.
	 *
	 * @return string|\WP_Error
	 */
	private static function make_backup( string $path ) {
		if ( ! self::is_inside_uploads( $path ) ) {
			return new \WP_Error( 'rs_img_backup', 'File is outside the uploads directory.' );
		}
		$root = self::backup_root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$relative = self::uploads_relative( $path );
		if ( $relative === '' ) {
			return new \WP_Error( 'rs_img_backup', 'File is outside the uploads directory.' );
		}
		$dest = self::backup_destination( $root . '/' . $relative );
		if ( ! wp_mkdir_p( dirname( $dest ) ) ) {
			return new \WP_Error( 'rs_img_backup', 'Backup directory could not be created.' );
		}
		if ( file_exists( $dest ) ) {
			$dest = trailingslashit( dirname( $dest ) ) . wp_unique_filename( dirname( $dest ), wp_basename( $dest ) );
		}
		self::track( $dest );
		if ( ! @copy( $path, $dest ) ) { // phpcs:ignore
			return new \WP_Error( 'rs_img_backup', 'Backup copy failed.' );
		}
		$clean = Ratesight_Image_Metadata::rewrite_file( $dest, null, true );
		$head  = (string) @file_get_contents( $dest, false, null, 0, 2 ); // phpcs:ignore
		if ( ! $clean['ok'] && $head !== 'BM' ) { // BMP has no metadata to clean.
			@unlink( $dest ); // phpcs:ignore
			return new \WP_Error( 'rs_img_backup', 'Backup could not be cleaned of metadata.' );
		}
		return self::uploads_relative( $dest );
	}

	private static function delete_backups( array $backups ): void {
		foreach ( $backups as $backup ) {
			$abs = self::uploads_absolute( (string) $backup, true );
			if ( $abs !== '' && is_file( $abs ) ) {
				@unlink( $abs ); // phpcs:ignore
			}
		}
	}

	/**
	 * Delete the kept originals of one in-place optimized attachment; it can no longer be rolled
	 * back afterwards. Only for a caller that has checked the optimized files first
	 * (Ratesight_Image_Existing_Run), and only while the image's record still carries that
	 * caller's token: a record written by anyone else is left alone, with its backups. Paths
	 * outside the backup directory are ignored.
	 *
	 * @return bool False when the record is not the caller's; nothing was deleted then.
	 */
	public static function discard_backups( int $attachment_id, array $backups, string $token ): bool {
		$record = get_post_meta( $attachment_id, self::META_KEY, true );
		if ( $token === '' || ! is_array( $record ) || (string) ( $record['token'] ?? '' ) !== $token ) {
			return false;
		}
		self::delete_backups( $backups );
		if ( isset( $record['backups'] ) || isset( $record['prev_meta'] ) ) {
			unset( $record['backups'], $record['prev_meta'] );
			update_post_meta( $attachment_id, self::META_KEY, $record );
		}
		delete_post_meta( $attachment_id, self::JOURNAL_KEY );
		delete_post_meta( $attachment_id, self::ROLLBACK_KEY );
		return true;
	}

	/**
	 * Delete backups a run made of an image it then never started to change: allowed only while
	 * the image has neither a journal nor a record, so every original is still in place.
	 */
	public static function remove_unused_backups( int $attachment_id, array $backups ): bool {
		if ( get_post_meta( $attachment_id, self::JOURNAL_KEY, true ) || get_post_meta( $attachment_id, self::META_KEY, true ) ) {
			return false;
		}
		self::delete_backups( $backups );
		return true;
	}

	/** Is every one of these recorded backups still on disk? */
	public static function backups_present( array $backups ): bool {
		foreach ( $backups as $backup ) {
			$abs = self::uploads_absolute( (string) $backup, true );
			if ( $abs === '' || ! is_file( $abs ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Copy every backup over its file. All sources are checked before the first copy.
	 *
	 * @return string '' on success, else the reason.
	 */
	private static function restore_backups( array $backups ): string {
		$pairs = array();
		foreach ( $backups as $relative => $backup ) {
			$dst = self::uploads_absolute( (string) $relative );
			$src = self::uploads_absolute( (string) $backup, true );
			if ( $dst === '' || $src === '' || ! is_file( $src ) ) {
				return 'A backup file is missing; nothing was restored.';
			}
			$pairs[ $src ] = $dst;
		}
		foreach ( $pairs as $src => $dst ) {
			if ( ! @copy( $src, $dst ) ) { // phpcs:ignore
				return 'Restoring a file failed; the attachment keeps its backups.';
			}
		}
		return '';
	}

	/** Deleting an attachment also deletes its backups and the size files its AVIF sizes replaced. */
	public static function on_delete_attachment( $post_id ): void {
		try {
			foreach ( array( self::META_KEY, self::JOURNAL_KEY ) as $key ) {
				$entry = get_post_meta( (int) $post_id, $key, true );
				if ( is_array( $entry ) && ! empty( $entry['backups'] ) && is_array( $entry['backups'] ) ) {
					self::delete_backups( $entry['backups'] );
				}
			}
			$record = get_post_meta( (int) $post_id, self::META_KEY, true );
			if ( is_array( $record ) && ! empty( $record['superseded'] ) && is_array( $record['superseded'] ) ) {
				foreach ( $record['superseded'] as $relative ) {
					$abs = self::uploads_absolute( (string) $relative );
					if ( $abs !== '' && self::is_inside_uploads( $abs ) ) {
						@unlink( $abs ); // phpcs:ignore
					}
				}
			}
		} catch ( \Throwable $e ) {
			self::log( 'delete #' . (int) $post_id, $e );
		}
	}

	// -------------------------------------------------------------------------
	// Existing images (bulk, in place)
	// -------------------------------------------------------------------------

	/**
	 * Optimize one existing attachment in place: same names, same format, same URLs.
	 *
	 * Journal: before the first file is replaced, JOURNAL_KEY holds the earlier metadata, the
	 * backups (when kept) and the rollback flag. Each file is noted before and after it is
	 * replaced. A run that dies mid-way leaves the journal; the next run restores the backups
	 * first and starts over from the originals (or, without backups, re-processes the files,
	 * which is safe because each step only keeps a verified smaller or resized image). After
	 * MAX_ATTEMPTS interrupted runs the attachment is skipped with an error. Never throws.
	 *
	 * A caller that works one image per request (Ratesight_Image_Existing_Run) passes $step:
	 *   token  a string stored in the journal and in the record, so the caller can tell its own
	 *          work from a run of the manual tool on the same image;
	 *   alive  callable( string $event, string $backup ): bool, asked after each backup is made
	 *          ('backup'), before each file is started ('file'), and again right before every
	 *          write to a file, the journal or the record ('write'). False ends the run at once,
	 *          with status 'stopped': nothing more is written, not even a failure marker.
	 * With a token, an image that already has a journal is left to whoever wrote it ('skipped').
	 *
	 * @return array { id, status: 'optimized'|'failed'|'skipped'|'stopped', message, bytes_before, bytes_after }
	 */
	public static function optimize_existing( int $attachment_id, array $settings, array $step = array() ): array {
		try {
			return self::optimize_existing_run( $attachment_id, $settings, $step );
		} catch ( \Throwable $e ) {
			self::log( 'existing #' . $attachment_id, $e );
			$out = array( 'id' => $attachment_id, 'status' => 'failed', 'message' => 'Unexpected error; skipped.', 'bytes_before' => 0, 'bytes_after' => 0 );
			try {
				update_post_meta( $attachment_id, self::ERROR_KEY, array( 'code' => 'exception', 'message' => 'Unexpected error.', 'at' => time() ) );
			} catch ( \Throwable $ignored ) {
				// Nothing more can be done safely.
			}
			return $out;
		}
	}

	private static function optimize_existing_run( int $attachment_id, array $settings, array $step ): array {
		// First: every file of the attachment is read whole below.
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		$token = (string) ( $step['token'] ?? '' );
		$alive = isset( $step['alive'] ) && is_callable( $step['alive'] ) ? $step['alive'] : null;
		$out = array( 'id' => $attachment_id, 'status' => 'failed', 'message' => '', 'bytes_before' => 0, 'bytes_after' => 0 );
		if ( get_post_meta( $attachment_id, self::META_KEY, true ) ) {
			$out['status']  = 'skipped';
			$out['message'] = 'Already optimized.';
			return $out;
		}
		$mime = (string) get_post_mime_type( $attachment_id );
		$file = (string) get_attached_file( $attachment_id );
		if ( ! in_array( $mime, self::BULK_MIMES, true ) ) {
			return self::fail( $attachment_id, $out, 'unsupported_type', 'Type not optimized in place.' );
		}
		if ( $file === '' || ! is_file( $file ) || ! is_writable( $file ) ) {
			return self::fail( $attachment_id, $out, 'missing_file', 'File missing or not writable.' );
		}
		if ( ! self::is_inside_uploads( $file ) ) {
			return self::fail( $attachment_id, $out, 'outside_uploads', 'File is outside the uploads directory; skipped.' );
		}
		$guard = self::size_guard( $file );
		if ( $guard !== '' ) {
			// Fail open and recorded: nothing is written to the files.
			return self::fail( $attachment_id, $out, $guard, self::skip_message( $guard ) );
		}

		// Resume after an interrupted run.
		$journal  = get_post_meta( $attachment_id, self::JOURNAL_KEY, true );
		$journal  = is_array( $journal ) ? $journal : null;
		if ( $token !== '' && $journal !== null ) {
			$out['status']  = 'skipped';
			$out['message'] = 'An earlier run of this image is unfinished; left to it.';
			return $out;
		}
		$attempts = $journal !== null ? (int) ( $journal['attempts'] ?? 0 ) : 0;
		$backups  = $journal !== null && is_array( $journal['backups'] ?? null ) ? $journal['backups'] : array();
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			return self::fail( $attachment_id, $out, 'interrupted', 'Processing was interrupted ' . $attempts . ' times; skipped. Roll back or check the file.' );
		}
		if ( $backups !== array() ) {
			$problem = self::restore_backups( $backups );
			if ( $problem !== '' ) {
				return self::fail( $attachment_id, $out, 'resume_failed', $problem );
			}
			if ( is_array( $journal['prev_meta'] ?? null ) ) {
				wp_update_attachment_metadata( $attachment_id, $journal['prev_meta'] );
			}
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		$metadata = is_array( $metadata ) ? $metadata : array();
		$previous = $journal !== null && is_array( $journal['prev_meta'] ?? null ) ? $journal['prev_meta'] : $metadata;
		$notes    = array();

		// Every file of the attachment (attachment_files()). Anything that resolves outside the
		// uploads directory is skipped.
		$files = array();
		foreach ( self::attachment_files( $file, $metadata ) as $path => $role ) {
			if ( $role === 'full' ) {
				$files[ $path ] = $role;
				continue;
			}
			if ( ! self::is_inside_uploads( $path ) ) {
				$notes[] = $role . ':outside_uploads_skipped';
				continue;
			}
			$why = self::size_guard( $path );
			if ( $why !== '' ) {
				// Left untouched; the ":metadata_" note keeps the record from claiming it was cleaned.
				$notes[] = $role . ':metadata_' . $why;
				continue;
			}
			$files[ $path ] = $role;
		}

		$before = 0;
		foreach ( array_keys( $files ) as $path ) {
			$before += (int) filesize( $path );
		}
		$out['bytes_before'] = $before;

		// Backups of the ORIGINALS: made once; a resumed run reuses the journal's backups.
		if ( $settings['keep_original'] && $backups === array() ) {
			foreach ( array_keys( $files ) as $path ) {
				$backup = self::make_backup( $path );
				if ( is_wp_error( $backup ) ) {
					self::delete_backups( $backups );
					return self::fail( $attachment_id, $out, 'backup_failed', $backup->get_error_message() );
				}
				$backups[ self::uploads_relative( $path ) ] = $backup;
				if ( $alive !== null && ! $alive( 'backup', $backup ) ) {
					return self::stopped( $out );
				}
			}
		}

		// Journal BEFORE the first file is replaced.
		$journal = array(
			'v'         => self::RECORD_VERSION,
			'state'     => 'started',
			'at'        => time(),
			'attempts'  => $attempts + 1,
			'prev_meta' => $previous,
			'backups'   => $backups,
			'done'      => array(),
			'current'   => '',
		);
		if ( $token !== '' ) {
			$journal['token'] = $token;
		}
		update_post_meta( $attachment_id, self::JOURNAL_KEY, $journal );
		if ( $backups !== array() ) {
			update_post_meta( $attachment_id, self::ROLLBACK_KEY, 1 );
		}

		$editable = ! self::is_animated( $file, $mime ) && self::editor_supports( $mime );
		$resized  = false;
		// Asked right before every write below. Always true without a caller's check.
		$held = static function () use ( $alive ): bool {
			return $alive === null || (bool) $alive( 'write', '' );
		};
		foreach ( $files as $path => $role ) {
			if ( $alive !== null && ! $alive( 'file', '' ) ) {
				return self::stopped( $out ); // The journal stays: whoever holds the image now decides.
			}
			$journal['current'] = self::uploads_relative( $path );
			update_post_meta( $attachment_id, self::JOURNAL_KEY, $journal );

			$size_mime = $mime;
			if ( strpos( $role, 'size:' ) === 0 ) {
				$size_mime = (string) ( $metadata['sizes'][ substr( $role, 5 ) ]['mime-type'] ?? $mime );
			}
			$from_editor = false;
			// WordPress's pre-scaling original is never displayed: clean its metadata only.
			if ( $editable && $role !== 'original_image' && in_array( $size_mime, self::BULK_MIMES, true ) ) {
				$edge    = $role === 'full' ? $settings['max_edge'] : 0;
				$encoded = self::reencode( $path, $size_mime, $edge, $settings['quality'] );
				if ( is_wp_error( $encoded ) ) {
					$notes[] = $role . ':reencode_skipped';
				} elseif ( $encoded['mime'] !== $size_mime ) {
					@unlink( $encoded['path'] ); // phpcs:ignore
				} elseif ( $encoded['resized'] || $encoded['rotated'] || (int) filesize( $encoded['path'] ) < (int) filesize( $path ) ) {
					if ( ! $held() ) {
						@unlink( $encoded['path'] ); // phpcs:ignore
						return self::stopped( $out );
					}
					if ( self::replace_file( $encoded['path'], $path ) ) {
						$from_editor = true;
						if ( $role === 'full' ) {
							$resized = $encoded['resized'];
							if ( $encoded['width'] > 0 && $encoded['height'] > 0 ) {
								$metadata['width']  = $encoded['width'];
								$metadata['height'] = $encoded['height'];
							}
						} elseif ( strpos( $role, 'size:' ) === 0 && $encoded['width'] > 0 ) {
							$metadata['sizes'][ substr( $role, 5 ) ]['width']  = $encoded['width'];
							$metadata['sizes'][ substr( $role, 5 ) ]['height'] = $encoded['height'];
						}
					}
				} else {
					@unlink( $encoded['path'] ); // phpcs:ignore
				}
			}
			if ( ! $held() ) {
				return self::stopped( $out );
			}
			$meta = Ratesight_Image_Metadata::rewrite_file( $path, self::location_for( $settings, $attachment_id ), ! $from_editor );
			if ( ! $meta['ok'] ) {
				$notes[] = $role . ':metadata_' . $meta['reason'];
			}
			clearstatcache( true, $path );
			if ( strpos( $role, 'size:' ) === 0 && is_file( $path ) ) {
				$metadata['sizes'][ substr( $role, 5 ) ]['filesize'] = (int) filesize( $path );
			}
			if ( ! $held() ) {
				return self::stopped( $out );
			}

			$journal['done'][]  = self::uploads_relative( $path );
			$journal['current'] = '';
			update_post_meta( $attachment_id, self::JOURNAL_KEY, $journal );
		}

		$after = 0;
		foreach ( array_keys( $files ) as $path ) {
			$after += is_file( $path ) ? (int) filesize( $path ) : 0;
		}
		if ( is_file( $file ) ) {
			clearstatcache( true, $file );
			$metadata['filesize'] = (int) filesize( $file );
			// Dimensions from the file itself: correct even when a resumed run (no backups) found
			// the full size already resized by the interrupted run.
			$dims = @getimagesize( $file ); // phpcs:ignore
			if ( is_array( $dims ) && (int) $dims[0] > 0 && (int) $dims[1] > 0 ) {
				$metadata['width']  = (int) $dims[0];
				$metadata['height'] = (int) $dims[1];
			}
		}
		$metadata = self::scrub_image_meta( $metadata );
		if ( ! $held() ) {
			return self::stopped( $out );
		}
		wp_update_attachment_metadata( $attachment_id, $metadata );

		$record = array(
			'v'            => self::RECORD_VERSION,
			'mode'         => 'in_place',
			'at'           => time(),
			'source_mime'  => $mime,
			'mime'         => $mime,
			'quality'      => $settings['quality'],
			'max_edge'     => $settings['max_edge'],
			'resized'      => $resized,
			'converted'    => false,
			'stripped'     => ! preg_grep( '/:metadata_/', $notes ),
			'gps'          => $settings['location'] !== null,
			'geo_varied'   => $settings['location'] !== null && self::location_for( $settings, $attachment_id ) !== $settings['location'],
			'bytes_before' => $before,
			'bytes_after'  => $after,
			'notes'        => $notes,
		);
		if ( $backups !== array() ) {
			$record['backups']   = $backups;
			$record['prev_meta'] = $previous;
		}
		if ( $token !== '' ) {
			$record['token'] = $token;
		}
		update_post_meta( $attachment_id, self::META_KEY, $record );
		delete_post_meta( $attachment_id, self::JOURNAL_KEY );
		delete_post_meta( $attachment_id, self::ERROR_KEY );

		$out['status']      = 'optimized';
		$out['bytes_after'] = $after;
		$out['message']     = $notes === array() ? 'Optimized.' : 'Optimized with notes: ' . implode( ', ', $notes );
		return $out;
	}

	/**
	 * The files of one attachment that exist: the full size, each generated size, WordPress's own
	 * pre-scaling original. Normalized absolute path => 'full' | 'size:<name>' | 'original_image'.
	 */
	public static function attachment_files( string $file, array $metadata ): array {
		$dir   = trailingslashit( dirname( $file ) );
		$files = array( wp_normalize_path( $file ) => 'full' );
		$extra = array();
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $name => $size ) {
			if ( ! empty( $size['file'] ) ) {
				$extra[ wp_normalize_path( $dir . wp_basename( $size['file'] ) ) ] = 'size:' . $name;
			}
		}
		if ( ! empty( $metadata['original_image'] ) ) {
			$extra[ wp_normalize_path( $dir . wp_basename( $metadata['original_image'] ) ) ] = 'original_image';
		}
		foreach ( $extra as $path => $role ) {
			if ( ! isset( $files[ $path ] ) && is_file( $path ) ) {
				$files[ $path ] = $role;
			}
		}
		return $files;
	}

	/** The caller's "alive" check said no: end here, write nothing more. */
	private static function stopped( array $out ): array {
		$out['status']  = 'stopped';
		$out['message'] = 'Stopped by the caller.';
		return $out;
	}

	private static function fail( int $attachment_id, array $out, string $code, string $message ): array {
		update_post_meta( $attachment_id, self::ERROR_KEY, array( 'code' => $code, 'message' => $message, 'at' => time() ) );
		$out['status']  = 'failed';
		$out['message'] = $message;
		return $out;
	}

	/**
	 * Encode as AVIF the sizes of an AVIF upload that were left in the fallback type when the
	 * upload request ran out of its time budget. Each new .avif file is written next to the old
	 * size file, which is KEPT (a post may already link to it) and deleted with the attachment.
	 * Every call converts or drops at least one size, so the bulk tool always makes progress;
	 * further sizes stop once the request's AVIF time budget is used. Never throws.
	 *
	 * @return array { id, status: 'optimized'|'failed'|'skipped', message, bytes_before, bytes_after }
	 */
	public static function finish_avif_sizes( int $attachment_id, array $settings ): array {
		$out = array( 'id' => $attachment_id, 'status' => 'skipped', 'message' => '', 'bytes_before' => 0, 'bytes_after' => 0 );
		try {
			if ( function_exists( 'wp_raise_memory_limit' ) ) {
				wp_raise_memory_limit( 'image' );
			}
			$record   = get_post_meta( $attachment_id, self::META_KEY, true );
			$pending  = is_array( $record ) && is_array( $record['avif_pending'] ?? null ) ? array_values( $record['avif_pending'] ) : array();
			$file     = (string) get_attached_file( $attachment_id );
			$metadata = wp_get_attachment_metadata( $attachment_id );
			if ( $pending === array() || $file === '' || ! is_array( $metadata ) || $settings['format'] !== 'avif' || ! self::editor_supports( 'image/avif' ) ) {
				// Nothing to do, or AVIF is no longer chosen / writable: the sizes keep their type.
				if ( is_array( $record ) && $pending !== array() ) {
					unset( $record['avif_pending'] );
					$record['notes'][] = 'avif_sizes_left_as_is';
					update_post_meta( $attachment_id, self::META_KEY, $record );
				}
				delete_post_meta( $attachment_id, self::AVIF_PENDING_KEY );
				$out['message'] = 'Sizes keep their current format.';
				return $out;
			}

			$dir        = trailingslashit( dirname( $file ) );
			$notes      = is_array( $record['notes'] ?? null ) ? $record['notes'] : array();
			$superseded = is_array( $record['superseded'] ?? null ) ? $record['superseded'] : array();
			$converted  = array(); // old basename => new basename (WordPress may share one file between sizes).
			$left       = array();
			$worked     = false;
			foreach ( $pending as $name ) {
				$name = (string) $name;
				$size = $metadata['sizes'][ $name ] ?? null;
				if ( ! is_array( $size ) || empty( $size['file'] ) || ( $size['mime-type'] ?? '' ) === 'image/avif' ) {
					continue;
				}
				$old = wp_basename( (string) $size['file'] );
				if ( isset( $converted[ $old ] ) ) {
					$metadata['sizes'][ $name ]['file']      = $converted[ $old ]['file'];
					$metadata['sizes'][ $name ]['mime-type'] = 'image/avif';
					$metadata['sizes'][ $name ]['filesize']  = $converted[ $old ]['filesize'];
					continue;
				}
				if ( $worked && self::avif_budget_used() ) {
					$left[] = $name;
					continue;
				}
				$src = $dir . $old;
				if ( ! self::is_inside_uploads( $src ) || self::size_guard( $src ) !== '' ) {
					$notes[] = 'size:' . $name . ':avif_skipped';
					continue;
				}
				$worked              = true;
				$src_bytes           = (int) filesize( $src );
				$out['bytes_before'] += $src_bytes;
				$encoded             = self::reencode( $src, 'image/avif', 0, $settings['quality'] );
				if ( is_wp_error( $encoded ) || $encoded['mime'] !== 'image/avif' ) {
					if ( ! is_wp_error( $encoded ) && is_file( $encoded['path'] ) ) {
						@unlink( $encoded['path'] ); // phpcs:ignore
					}
					$notes[]             = 'size:' . $name . ':avif_failed';
					$out['bytes_after'] += $src_bytes;
					continue;
				}
				$new_name = wp_unique_filename( $dir, pathinfo( $old, PATHINFO_FILENAME ) . '.avif' );
				$dest     = $dir . $new_name;
				if ( is_file( $dest ) || ! @rename( $encoded['path'], $dest ) ) { // phpcs:ignore
					@unlink( $encoded['path'] ); // phpcs:ignore
					$notes[]             = 'size:' . $name . ':avif_failed';
					$out['bytes_after'] += $src_bytes;
					continue;
				}
				clearstatcache( true, $dest );
				$new_bytes                               = (int) filesize( $dest );
				$converted[ $old ]                       = array( 'file' => $new_name, 'filesize' => $new_bytes );
				$metadata['sizes'][ $name ]['file']      = $new_name;
				$metadata['sizes'][ $name ]['mime-type'] = 'image/avif';
				$metadata['sizes'][ $name ]['filesize']  = $new_bytes;
				$superseded[]                            = self::uploads_relative( $src );
				$out['bytes_after']                     += $new_bytes;
			}

			wp_update_attachment_metadata( $attachment_id, $metadata );
			$record['notes'] = $notes;
			if ( $superseded !== array() ) {
				$record['superseded'] = array_values( array_unique( array_filter( $superseded ) ) );
			}
			if ( $left === array() ) {
				unset( $record['avif_pending'] );
				delete_post_meta( $attachment_id, self::AVIF_PENDING_KEY );
			} else {
				$record['avif_pending'] = $left;
			}
			update_post_meta( $attachment_id, self::META_KEY, $record );

			$out['status']  = 'optimized';
			$out['message'] = $left === array() ? 'AVIF sizes finished.' : count( $left ) . ' size(s) still to encode as AVIF.';
			return $out;
		} catch ( \Throwable $e ) {
			self::log( 'avif sizes #' . $attachment_id, $e );
			try {
				// Do not retry forever: the sizes keep the type they have.
				delete_post_meta( $attachment_id, self::AVIF_PENDING_KEY );
			} catch ( \Throwable $ignored ) {
				// Nothing more can be done safely.
			}
			$out['status']  = 'failed';
			$out['message'] = 'Unexpected error; sizes left as they are.';
			return $out;
		}
	}

	/**
	 * Restore one in-place optimized (or interrupted) attachment from its backups. Uploads that
	 * were converted to a new format are never rolled back: posts may already link to the new file.
	 */
	public static function rollback( int $attachment_id ): array {
		$out = array( 'id' => $attachment_id, 'status' => 'failed', 'message' => '' );
		try {
			$record  = get_post_meta( $attachment_id, self::META_KEY, true );
			$journal = get_post_meta( $attachment_id, self::JOURNAL_KEY, true );
			$source  = null;
			if ( is_array( $record ) && ( $record['mode'] ?? '' ) === 'in_place' && ! empty( $record['backups'] ) && is_array( $record['backups'] ) ) {
				$source = $record;
			} elseif ( ! is_array( $record ) && is_array( $journal ) && ! empty( $journal['backups'] ) && is_array( $journal['backups'] ) ) {
				$source = $journal; // Interrupted run: the journal holds the originals.
			}
			if ( $source === null ) {
				delete_post_meta( $attachment_id, self::ROLLBACK_KEY );
				$out['status']  = 'skipped';
				$out['message'] = 'No backups to restore.';
				return $out;
			}
			$problem = self::restore_backups( $source['backups'] );
			if ( $problem !== '' ) {
				$out['message'] = $problem;
				return $out;
			}
			if ( isset( $source['prev_meta'] ) && is_array( $source['prev_meta'] ) ) {
				wp_update_attachment_metadata( $attachment_id, self::scrub_image_meta( $source['prev_meta'] ) );
			}
			self::delete_backups( $source['backups'] );
			delete_post_meta( $attachment_id, self::META_KEY );
			delete_post_meta( $attachment_id, self::JOURNAL_KEY );
			delete_post_meta( $attachment_id, self::ROLLBACK_KEY );
			delete_post_meta( $attachment_id, self::ERROR_KEY );
			$out['status']  = 'restored';
			$out['message'] = 'Restored from backup.';
			return $out;
		} catch ( \Throwable $e ) {
			self::log( 'rollback #' . $attachment_id, $e );
			$out['message'] = 'Unexpected error; nothing more was changed.';
			return $out;
		}
	}

	// -------------------------------------------------------------------------
	// Queries
	// -------------------------------------------------------------------------

	private static function mime_placeholders(): string {
		return implode( ',', array_fill( 0, count( self::BULK_MIMES ), '%s' ) );
	}

	/**
	 * Attachment ids still to optimize (no record, no recorded failure), oldest first.
	 *
	 * @param string[] $also_without More attachment meta keys that take an image off the list.
	 */
	public static function candidate_ids( int $limit, array $also_without = array() ): array {
		global $wpdb;
		$keys = array_merge( array( self::META_KEY, self::ERROR_KEY ), array_values( $also_without ) );
		$sql  = "SELECT p.ID FROM {$wpdb->posts} p
			WHERE p.post_type = 'attachment' AND p.post_mime_type IN (" . self::mime_placeholders() . ")
			AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ") )
			ORDER BY p.ID ASC LIMIT %d";
		$args = array_merge( self::BULK_MIMES, $keys, array( max( 1, $limit ) ) );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/** How many attachments candidate_ids() would return without a limit. */
	public static function candidate_count( array $also_without = array() ): int {
		global $wpdb;
		$keys = array_merge( array( self::META_KEY, self::ERROR_KEY ), array_values( $also_without ) );
		$sql  = "SELECT COUNT(*) FROM {$wpdb->posts} p
			WHERE p.post_type = 'attachment' AND p.post_mime_type IN (" . self::mime_placeholders() . ")
			AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ") )";
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, array_merge( self::BULK_MIMES, $keys ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	public static function status_counts(): array {
		global $wpdb;
		$candidates = self::candidate_count();

		$count_key = static function ( string $key ) use ( $wpdb ): int {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		};

		return array(
			'candidates'   => $candidates,
			'optimized'    => $count_key( self::META_KEY ),
			'failed'       => $count_key( self::ERROR_KEY ),
			'rollbackable' => $count_key( self::ROLLBACK_KEY ),
			'avif_pending' => $count_key( self::AVIF_PENDING_KEY ),
		);
	}

	/** Attachments with sizes still waiting for their AVIF encode, oldest first. */
	private static function avif_pending_ids( int $limit ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id ASC LIMIT %d",
			self::AVIF_PENDING_KEY,
			max( 1, $limit )
		) ) );
	}

	private static function rollback_ids( int $limit ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id ASC LIMIT %d",
			self::ROLLBACK_KEY,
			max( 1, $limit )
		) ) );
	}

	private static function batch_size(): int {
		$size = (int) apply_filters( 'ratesight_image_optimize_batch_size', self::BATCH_DEFAULT );
		return max( 1, min( self::BATCH_MAX, $size ) );
	}

	// -------------------------------------------------------------------------
	// Batch lock
	// -------------------------------------------------------------------------

	/**
	 * Take the batch lock atomically. INSERT IGNORE on the unique option_name either creates the
	 * row (lock taken) or changes nothing (the pattern of WordPress's own upgrader lock;
	 * add_option() is not atomic because it upserts). The value is "expiry:random". A lock past
	 * its expiry (a request that died) is taken over with a compare-and-swap UPDATE, so of two
	 * requests that both see it stale only one wins. The option API and its cache are bypassed on
	 * purpose: a persistent object cache could otherwise serve a stale value.
	 *
	 * @return string The lock token, or '' when another batch holds the lock.
	 */
	public static function acquire_lock(): string {
		global $wpdb;
		$now   = time();
		$token = ( $now + self::LOCK_TTL ) . ':' . strtolower( wp_generate_password( 12, false, false ) );
		$added = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			self::LOCK,
			$token
		) );
		if ( (int) $added === 1 ) {
			return $token;
		}
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_string( $current ) || (int) $current > $now ) {
			return '';
		}
		$taken = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
			$token,
			self::LOCK,
			$current
		) );
		return (int) $taken === 1 ? $token : '';
	}

	/**
	 * Push the expiry of a held lock forward (between items of a long batch), compare-and-swap on
	 * the holder's own token. Returns the new token, or '' when this request no longer holds it.
	 */
	public static function refresh_lock( string $token ): string {
		global $wpdb;
		if ( $token === '' ) {
			return '';
		}
		$fresh = ( time() + self::LOCK_TTL ) . ':' . strtolower( wp_generate_password( 12, false, false ) );
		$done  = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
			$fresh,
			self::LOCK,
			$token
		) );
		return (int) $done === 1 ? $fresh : '';
	}

	/** Release the lock, only if this request still holds it. */
	public static function release_lock( string $token ): void {
		global $wpdb;
		if ( $token === '' ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
			self::LOCK,
			$token
		) );
	}

	// -------------------------------------------------------------------------
	// AJAX (admin only)
	// -------------------------------------------------------------------------

	private static function guard(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
		}
	}

	/** Dry run: counts only, nothing is written. */
	public static function ajax_status(): void {
		self::guard();
		$settings = self::settings();
		wp_send_json_success( array_merge( self::status_counts(), array(
			'dry_run'          => true,
			'enabled'          => $settings['enabled'],
			'keep_original'    => $settings['keep_original'],
			'location_set'     => $settings['location'] !== null,
			'max_edge'         => $settings['max_edge'],
			'quality'          => $settings['quality'],
			'environment'      => self::environment(),
			'message'          => 'Dry run. Nothing was written.',
		) ) );
	}

	public static function ajax_apply(): void {
		self::guard();
		$confirm = isset( $_POST['confirm'] ) ? sanitize_key( wp_unslash( $_POST['confirm'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( $confirm !== 'apply' ) {
			wp_send_json_error( array( 'message' => 'Run the dry-run count first, then confirm.' ), 400 );
		}
		$settings = self::settings();
		if ( ! $settings['enabled'] ) {
			wp_send_json_error( array( 'message' => 'Turn on Image optimization and save the settings first.' ), 409 );
		}
		$lock = self::acquire_lock();
		if ( $lock === '' ) {
			wp_send_json_error( array( 'message' => 'Another batch is still running. Try again shortly.', 'busy' => true ), 409 );
		}

		$started = microtime( true );
		$items   = array();
		try {
			foreach ( self::candidate_ids( self::batch_size() ) as $id ) {
				if ( microtime( true ) - $started > self::BATCH_SECONDS ) {
					break;
				}
				if ( $items !== array() ) {
					$lock = self::refresh_lock( $lock );
					if ( $lock === '' ) {
						break; // The lock was lost (taken over as stale): stop here.
					}
				}
				$items[] = self::optimize_existing( $id, $settings );
			}
			// Then AVIF uploads whose last sizes did not fit in the upload request's time budget.
			foreach ( self::avif_pending_ids( self::batch_size() ) as $id ) {
				if ( $lock === '' || microtime( true ) - $started > self::BATCH_SECONDS ) {
					break;
				}
				if ( $items !== array() ) {
					$lock = self::refresh_lock( $lock );
					if ( $lock === '' ) {
						break;
					}
				}
				$items[] = self::finish_avif_sizes( $id, $settings );
			}
		} finally {
			self::release_lock( $lock );
		}

		$counts    = self::status_counts();
		$remaining = $counts['candidates'] + $counts['avif_pending'];
		wp_send_json_success( array(
			'items'     => $items,
			'remaining' => $remaining,
			'done'      => $remaining === 0 || $items === array(),
			'counts'    => $counts,
		) );
	}

	public static function ajax_rollback(): void {
		self::guard();
		$confirm = isset( $_POST['confirm'] ) ? sanitize_key( wp_unslash( $_POST['confirm'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( $confirm !== 'rollback' ) {
			wp_send_json_error( array( 'message' => 'Confirmation missing.' ), 400 );
		}
		$lock = self::acquire_lock();
		if ( $lock === '' ) {
			wp_send_json_error( array( 'message' => 'Another batch is still running. Try again shortly.', 'busy' => true ), 409 );
		}

		$started = microtime( true );
		$items   = array();
		try {
			foreach ( self::rollback_ids( self::batch_size() ) as $id ) {
				if ( microtime( true ) - $started > self::BATCH_SECONDS ) {
					break;
				}
				if ( $items !== array() ) {
					$lock = self::refresh_lock( $lock );
					if ( $lock === '' ) {
						break; // The lock was lost (taken over as stale): stop here.
					}
				}
				$items[] = self::rollback( $id );
			}
		} finally {
			self::release_lock( $lock );
		}

		$counts   = self::status_counts();
		$progress = array_filter( $items, static fn( array $item ): bool => $item['status'] !== 'failed' );
		wp_send_json_success( array(
			'items'     => $items,
			'remaining' => $counts['rollbackable'],
			// Stop when nothing is left, or when a whole batch failed (missing backups would loop).
			'done'      => $counts['rollbackable'] === 0 || $progress === array(),
			'counts'    => $counts,
		) );
	}
}
