<?php
/**
 * WebP copies of existing PNG photos: made beside the PNG, shown on public pages instead of it.
 *
 * Off by default (setting img_webp_copies). A PNG keeps its file, its address and every mention of
 * it in stored content. photo.png gets photo.png.webp next to it (an added ending, so it never
 * meets a real photo.webp), and while a page is being printed the address in the image tag gets
 * that ending too. Switching the setting off shows the PNG addresses again at once; the copies stay
 * on disk, because a cached page may still point at them.
 *
 * MAKING (Images tab, by hand, a few images per request, under the batch lock of
 * Ratesight_Image_Optimizer). A pass of its own over all PNG attachments, also those optimized
 * before; encoder, score, file list and location rule are the optimizer's. For the full size and
 * each registered size: encoded at quality 82 from the kept original where that is still the same
 * picture, else from the PNG; kept only when it is at least 10% smaller than the PNG on disk, of
 * the same dimensions, and alike in png_score(). Without an Imagick that reads WebP nothing can be
 * judged, so no copy is made.
 *
 * RECORD (META_KEY): files: uploads-relative PNG path => what the PNG was (src_bytes, src_time), the
 * copy (bytes, hash) and why ('' = the copy may be shown, else a key of reasons()). The size and
 * hash of a copy are stored BEFORE it is moved into place ("intent"), so a request that ends at any
 * point leaves either the earlier state or a file that is known to be ours. A file at that address
 * that is not in a record is never overwritten and never deleted.
 *
 * SHOWING. Hooked in template_include, so never in the admin, admin-ajax, REST, cron or feeds. A
 * copy is used only while its PNG still has the recorded size and time and the copy the recorded
 * size: an edited, regenerated, compressed or rolled-back PNG is shown itself from that moment, and
 * its copy is made again by the next pass. Images printed without WordPress's image functions, CSS
 * backgrounds and addresses on another host keep showing the PNG.
 *
 * DELETING. A copy is never removed while its PNG exists. When an attachment is deleted, the copies
 * of all PNG files it ever had a record of are deleted at the end of the request, if that PNG is
 * gone by then. A destructive uninstall removes the records and leaves the copies on disk.
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

final class Ratesight_Image_Webp_Copies {

	/** Attachment meta: the record described above. */
	const META_KEY = '_rs_img_webp';
	/**
	 * Option: whether this site serves a copy as it is: array( ok: bool, base: hash of the uploads
	 * address it was asked at, why: '' or a key of PROOF_REASONS, at: UTC time ).
	 */
	const PROOF_OPTION = 'ratesight_img_webp_proof';
	const SUFFIX       = '.webp';
	const QUALITY      = 82;
	/**
	 * Lowest png_score() of a copy against the PNG on disk. Lower than the optimizer's own limit for
	 * palettes, which is there for visible bands; WebP has none. Measured at quality 82: real photos
	 * and logos 45.9 to 54, against a PNG reduced to a palette 44.7 and up.
	 */
	const MIN_SCORE = 42.0;
	/** Nothing is written with less room than this on the disk (bytes). */
	const MIN_FREE = 104857600;
	/** Attachments looked at per query. */
	const PAGE = 200;

	const PROOF_REASONS = array(
		'unreachable' => 'this site could not load the address of a copy itself',
		'status'      => 'the server did not answer the address of a copy with the file',
		'type'        => 'the server does not send WebP files as image/webp',
		'bytes'       => 'the server or a service in front of it sent something else than the copy',
	);

	/** Per request: site (base_mark()), attachment and uploads-relative PNG path => may its copy be shown? */
	private static $usable = array();
	/** Per request: site (base_mark()) => are copies shown on it at all? A page can print images of another site (switch_to_blog). */
	private static $sites = array();
	/** Per request: addresses changed: the copy's => the PNG's. */
	private static $swapped = array();
	/** Per request: PNG addresses of this site left as they are. */
	private static $missed = 0;
	/** Copies to delete at the end of the request if their PNG is gone: copy path => array( png, entry ). */
	private static $going = array();

	public static function register(): void {
		// Early: a template_include callback may print the page itself.
		add_filter( 'template_include', array( __CLASS__, 'begin' ), 0 );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete_attachment' ) );
		add_action( 'shutdown', array( __CLASS__, 'delete_orphans' ) );
		add_action( 'wp_ajax_ratesight_img_webp_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_ratesight_img_webp_apply', array( __CLASS__, 'ajax_apply' ) );
	}

	public static function is_on(): bool {
		return (bool) Ratesight_Options::get( 'img_webp_copies' );
	}

	// -------------------------------------------------------------------------
	// Showing
	// -------------------------------------------------------------------------

	/** template_include: a public page is about to be printed. The template is passed on as it is. */
	public static function begin( $template ) {
		if ( ! self::not_a_page() && self::site_shows() ) {
			add_filter( 'wp_content_img_tag', array( __CLASS__, 'filter_tag' ), 20, 3 );
			add_filter( 'wp_get_attachment_image_attributes', array( __CLASS__, 'filter_attributes' ), 20, 2 );
			add_filter( 'wp_mail', array( __CLASS__, 'filter_mail' ) );
		}
		return $template;
	}

	/**
	 * Are copies shown on the current site? The setting is looked up among the options WordPress has
	 * loaded already: where it was never saved, a public page costs no query of its own.
	 */
	private static function site_shows(): bool {
		$site = self::base_mark();
		if ( ! isset( self::$sites[ $site ] ) ) {
			self::$sites[ $site ] = isset( wp_load_alloptions()[ Ratesight_Options::option_name( 'img_webp_copies' ) ] )
				&& self::is_on() && self::proof()['ok'] && Ratesight_Image_Optimizer::other_optimizers() === array();
		}
		return self::$sites[ $site ];
	}

	/** Anything but a public web page, should template_include ever be reached for it. */
	private static function not_a_page(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return true;
		}
		foreach ( array( 'amp_is_request', 'is_amp_endpoint' ) as $amp ) {
			if ( function_exists( $amp ) && $amp() ) {
				return true;
			}
		}
		return false;
	}

	/** While the head is printed, a plugin may read images out of content for a social preview: those stay PNG. */
	private static function paused(): bool {
		return doing_action( 'wp_head' ) || did_action( 'shutdown' ) > 0;
	}

	/** wp_content_img_tag: one whole img tag. Only src and srcset are touched. */
	public static function filter_tag( $tag, $context = '', $attachment_id = 0 ) {
		if ( ! is_string( $tag ) || self::paused() ) {
			return $tag;
		}
		// Every quoted attribute is taken in turn, so text inside one that looks like another is not.
		$out = preg_replace_callback( '/(\s)([^\s=\/>"\']+)(\s*=\s*)("[^"]*"|\'[^\']*\')/', static function ( array $m ) use ( $attachment_id ): string {
			$name = strtolower( $m[2] );
			if ( $name !== 'src' && $name !== 'srcset' ) {
				return $m[0];
			}
			$quote = $m[4][0];
			return $m[1] . $m[2] . $m[3] . $quote . self::swap( substr( $m[4], 1, -1 ), $name, (int) $attachment_id ) . $quote;
		}, $tag );
		return is_string( $out ) ? $out : $tag;
	}

	/** wp_get_attachment_image_attributes: the attributes of one image, before they are printed. */
	public static function filter_attributes( $attributes, $attachment = null ) {
		if ( ! is_array( $attributes ) || self::paused() ) {
			return $attributes;
		}
		foreach ( array( 'src', 'srcset' ) as $name ) {
			if ( isset( $attributes[ $name ] ) && is_string( $attributes[ $name ] ) ) {
				$attributes[ $name ] = self::swap( $attributes[ $name ], $name, (int) ( $attachment->ID ?? 0 ) );
			}
		}
		return $attributes;
	}

	/** wp_mail: a mail written while the page is printed gets the PNG addresses back. */
	public static function filter_mail( $mail ) {
		if ( is_array( $mail ) && is_string( $mail['message'] ?? null ) && self::$swapped !== array() ) {
			$mail['message'] = strtr( $mail['message'], self::$swapped );
		}
		return $mail;
	}

	/** Swap the address in a src, or each address in a srcset. An address without a query that ends in .png only. */
	private static function swap( string $value, string $name, int $attachment_id ): string {
		if ( stripos( $value, '.png' ) === false ) {
			return $value;
		}
		if ( $name === 'src' ) {
			$url = trim( $value );
			return self::copy_shown( $url, $attachment_id ) ? str_replace( $url, $url . self::SUFFIX, $value ) : $value;
		}
		return (string) preg_replace_callback( '/(?<!\S)\S+\.png(?=[\s,]|$)/i', static function ( array $m ) use ( $attachment_id ): string {
			return self::copy_shown( $m[0], $attachment_id ) ? $m[0] . self::SUFFIX : $m[0];
		}, $value );
	}

	/** Is there a copy to show for this address, of this attachment? Notes the outcome. */
	private static function copy_shown( string $url, int $attachment_id ): bool {
		if ( strtolower( substr( $url, -4 ) ) !== '.png' ) {
			return false; // Swapped already, another type, or with a query a resizer may read.
		}
		$relative = self::relative_of( $url );
		if ( $relative === '' ) {
			return false;
		}
		if ( $attachment_id <= 0 || ! self::site_shows() || ! self::usable( $attachment_id, $relative ) ) {
			self::$missed++;
			return false;
		}
		self::$swapped[ $url . self::SUFFIX ] = $url;
		return true;
	}

	/** The uploads-relative path of an address in this site's uploads folder, else ''. */
	private static function relative_of( string $url ): string {
		static $bases = array();
		$base = (string) ( wp_get_upload_dir()['baseurl'] ?? '' );
		if ( $base === '' ) {
			return '';
		}
		if ( ! isset( $bases[ $base ] ) ) {
			$bare           = (string) preg_replace( '#^https?:#i', '', rtrim( $base, '/' ) ) . '/';
			$bases[ $base ] = array( $bare, (string) preg_replace( '#^//[^/]+#', '', $bare ) );
		}
		list( $with_host, $path_only ) = $bases[ $base ];
		$url = html_entity_decode( $url, ENT_QUOTES, 'UTF-8' );
		$url = (string) preg_replace( '#^https?:#i', '', $url );
		foreach ( array( $with_host, $path_only ) as $start ) {
			if ( $start !== '/' && strncmp( $url, $start, strlen( $start ) ) === 0 ) {
				return rawurldecode( substr( $url, strlen( $start ) ) );
			}
		}
		return '';
	}

	/** May the copy of this PNG of this attachment be shown now? Two files are looked at, once per request. */
	private static function usable( int $attachment_id, string $relative ): bool {
		$key = self::base_mark() . ':' . $attachment_id . ':' . $relative;
		if ( ! isset( self::$usable[ $key ] ) ) {
			$entry                 = self::record( $attachment_id )['files'][ $relative ] ?? null;
			$path                  = is_array( $entry ) ? Ratesight_Image_Optimizer::uploads_absolute( $relative ) : '';
			self::$usable[ $key ] = $path !== '' && self::fits( $entry, $path );
		}
		return self::$usable[ $key ];
	}

	/** Does this entry describe the PNG as it is now, with its good copy in place? */
	private static function fits( $entry, string $path ): bool {
		return is_array( $entry ) && ( $entry['why'] ?? null ) === '' && (int) ( $entry['bytes'] ?? 0 ) > 0
			&& self::same_source( $entry, $path )
			&& is_file( $path . self::SUFFIX ) && (int) filesize( $path . self::SUFFIX ) === (int) $entry['bytes'];
	}

	private static function same_source( array $entry, string $path ): bool {
		return is_file( $path ) && (int) filesize( $path ) === (int) ( $entry['src_bytes'] ?? -1 ) && (int) filemtime( $path ) === (int) ( $entry['src_time'] ?? -1 );
	}

	/** This request: PNG addresses changed to their copy, and PNG addresses of this site that were not. */
	public static function tally(): array {
		return array( 'swapped' => count( self::$swapped ), 'missed' => self::$missed );
	}

	// -------------------------------------------------------------------------
	// Records and files
	// -------------------------------------------------------------------------

	private static function record( int $attachment_id ): array {
		$record = get_post_meta( $attachment_id, self::META_KEY, true );
		$record = is_array( $record ) ? $record : array();
		if ( ! is_array( $record['files'] ?? null ) ) {
			$record['files'] = array();
		}
		return $record;
	}

	private static function save( int $attachment_id, array $record ): void {
		self::$usable = array();
		update_post_meta( $attachment_id, self::META_KEY, array( 'v' => 1 ) + $record );
	}

	/** The PNG files of an attachment that pages show: uploads-relative path => absolute path. */
	private static function png_files( int $attachment_id ): array {
		$out  = array();
		$file = (string) get_attached_file( $attachment_id );
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( $file === '' ) {
			return $out;
		}
		foreach ( Ratesight_Image_Optimizer::attachment_files( $file, is_array( $meta ) ? $meta : array() ) as $path => $role ) {
			$relative = Ratesight_Image_Optimizer::uploads_relative( $path );
			if ( $role !== 'original_image' && $relative !== '' && strtolower( substr( $path, -4 ) ) === '.png' && Ratesight_Image_Optimizer::is_inside_uploads( $path ) ) {
				$out[ $relative ] = $path;
			}
		}
		return $out;
	}

	/** Nothing to do for this PNG: judged as it is now, and its copy (if it got one) is in place. */
	private static function settled( $entry, string $path ): bool {
		if ( ! is_array( $entry ) || ! self::same_source( $entry, $path ) ) {
			return false;
		}
		if ( ( $entry['why'] ?? null ) === 'foreign' ) {
			return file_exists( $path . self::SUFFIX );
		}
		return ( $entry['why'] ?? '' ) !== '' || self::fits( $entry, $path );
	}

	/** Is this file one this plugin made, by its recorded (or announced) size and hash? */
	private static function is_ours( string $copy, $entry ): bool {
		if ( ! is_array( $entry ) || is_link( $copy ) || ! is_file( $copy ) ) {
			return false;
		}
		clearstatcache( true, $copy );
		$bytes = (int) filesize( $copy );
		foreach ( array( $entry, $entry['intent'] ?? null ) as $claim ) {
			if ( is_array( $claim ) && $bytes > 0 && (int) ( $claim['bytes'] ?? 0 ) === $bytes && hash_equals( (string) ( $claim['hash'] ?? '' ), (string) hash_file( 'sha256', $copy ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Two attachments can share one file (translated media). The entry of another attachment that
	 * made the copy found here, or null when no record knows it.
	 */
	private static function made_by_another( int $attachment_id, string $relative, string $copy ): ?array {
		global $wpdb;
		$ids = (array) $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s AND post_id <> %d LIMIT 20",
			self::META_KEY,
			'%' . $wpdb->esc_like( '"' . $relative . '"' ) . '%',
			$attachment_id
		) );
		foreach ( $ids as $id ) {
			$entry = self::record( (int) $id )['files'][ $relative ] ?? null;
			if ( self::is_ours( $copy, $entry ) ) {
				return $entry;
			}
		}
		return null;
	}

	// -------------------------------------------------------------------------
	// Deleting
	// -------------------------------------------------------------------------

	/** delete_attachment: runs before WordPress deletes the files, so the copies are only noted here. */
	public static function on_delete_attachment( $post_id ): void {
		$record = self::record( (int) $post_id );
		foreach ( $record['files'] as $relative => $entry ) {
			$path = Ratesight_Image_Optimizer::uploads_absolute( (string) $relative );
			if ( $path !== '' && is_array( $entry ) ) {
				self::$going[ $path . self::SUFFIX ] = array( $path, $entry );
			}
		}
		self::drop_temp( $record );
	}

	/** End of the request: delete the noted copies whose PNG is gone. */
	public static function delete_orphans(): void {
		foreach ( self::$going as $copy => list( $path, $entry ) ) {
			clearstatcache( true, $path );
			if ( ! file_exists( $path ) && Ratesight_Image_Optimizer::is_inside_uploads( $copy ) && self::is_ours( $copy, $entry ) ) {
				@unlink( $copy ); // phpcs:ignore
			}
		}
		self::$going = array();
	}

	/** The temp file of an attempt that never ended, by the name noted before it was written. */
	private static function drop_temp( array $record ): void {
		$tmp = Ratesight_Image_Optimizer::uploads_absolute( (string) ( $record['try']['tmp'] ?? '' ) );
		if ( $tmp !== '' && strpos( $tmp, '-rs-tmp-' ) !== false && is_file( $tmp ) ) {
			@unlink( $tmp ); // phpcs:ignore
		}
	}

	// -------------------------------------------------------------------------
	// Making
	// -------------------------------------------------------------------------

	/** Why a PNG has no copy, in the words the Images tab shows. */
	private static function reasons(): array {
		return array(
			'little_gain' => 'a WebP copy would save too little',
			'looks'       => 'a WebP copy would not look the same',
			'foreign'     => 'another file already has the name of the copy',
			'palette_gd'  => 'a palette PNG, which the image library of this server cannot convert',
			'cut_short'   => 'the server ended the request while making it, more than once',
			'error'       => 'the copy could not be made',
		) + Ratesight_Image_Optimizer::PNG_REASONS;
	}

	/** Can this server write a WebP file and look at the result? */
	private static function can_judge(): bool {
		static $can = null;
		if ( $can === null ) {
			try {
				$can = Ratesight_Image_Optimizer::png_tools() && \Imagick::queryFormats( 'WEBP' ) !== array();
			} catch ( \Throwable $e ) {
				$can = false;
			}
		}
		return $can && Ratesight_Image_Optimizer::png_tools() && Ratesight_Image_Optimizer::editor_supports( 'image/webp' );
	}

	/** Why no copies can be made on this site, as a sentence, or ''. */
	private static function refusal(): string {
		if ( ! self::is_on() ) {
			return 'Turn on WebP copies and save the settings first.';
		}
		$others = Ratesight_Image_Optimizer::other_optimizers();
		if ( $others !== array() ) {
			return 'Another image optimizer is active on this site: ' . implode( ', ', $others ) . '. No WebP copies are made or shown.';
		}
		return self::can_judge() ? '' : 'This server cannot make WebP copies and check them (it needs Imagick with WebP).';
	}

	/**
	 * Make the missing copies of one attachment, file by file, as far as the time of this request
	 * goes. Never throws.
	 *
	 * @param string $lock The batch lock held by the caller; '' afterwards when it was lost.
	 * @return array { id, status: 'copied'|'skipped'|'later'|'failed'|'stopped', message, bytes_before,
	 *                 bytes_after: of the PNG files that got a copy now, and of those copies; stuck?: the disk is full }
	 */
	public static function make( int $attachment_id, string &$lock ): array {
		$out = array( 'id' => $attachment_id, 'status' => 'skipped', 'message' => '', 'bytes_before' => 0, 'bytes_after' => 0 );
		try {
			if ( function_exists( 'wp_raise_memory_limit' ) ) {
				wp_raise_memory_limit( 'image' );
			}
			if ( get_post_meta( $attachment_id, Ratesight_Image_Optimizer::JOURNAL_KEY, true ) ) {
				$out['message'] = 'Its optimization is unfinished; no WebP copies until that is done.';
				return $out;
			}
			$began    = microtime( true );
			$settings = Ratesight_Image_Optimizer::settings();
			$files    = self::png_files( $attachment_id );
			$outcomes = array();
			foreach ( $files as $relative => $path ) {
				clearstatcache();
				if ( self::settled( self::record( $attachment_id )['files'][ $relative ] ?? null, $path ) ) {
					continue;
				}
				if ( $outcomes !== array() && Ratesight_Image_Optimizer::png_time_used( $began ) ) {
					$out['status'] = 'later';
					break;
				}
				$lock = Ratesight_Image_Optimizer::refresh_lock( $lock );
				if ( $lock === '' ) {
					$out['status'] = 'stopped';
					break;
				}
				$why = self::make_file( $attachment_id, (string) $relative, $path, $files, $settings, $lock );
				if ( in_array( $why, array( 'no_space', 'moved', 'lock' ), true ) ) {
					// Nothing was judged: the same file is tried again another time.
					$out['status']  = $why === 'lock' ? 'stopped' : 'failed';
					$out['stuck']   = $why === 'no_space';
					$out['message'] = array( 'no_space' => 'Paused: the disk is full or nearly full.', 'moved' => 'The PNG changed while its copy was made; run this again.', 'lock' => 'Another batch took over.' )[ $why ];
					return $out;
				}
				$outcomes[] = $why;
				if ( $why === '' ) {
					$out['bytes_before'] += (int) filesize( $path );
					$out['bytes_after']  += (int) filesize( $path . self::SUFFIX );
				}
			}
			$count = array_count_values( $outcomes );
			$made  = $count[''] ?? 0;
			unset( $count[''] );
			$parts = array();
			if ( $made > 0 ) {
				$parts[] = $made . ' WebP cop' . ( $made === 1 ? 'y' : 'ies' ) . '.';
			}
			foreach ( $count as $reason => $n ) {
				$parts[] = $n . ' without: ' . ( self::reasons()[ $reason ] ?? self::reasons()['error'] ) . '.';
			}
			if ( $out['status'] === 'later' ) {
				$parts[] = 'The other sizes follow in the next round.';
			} elseif ( $made > 0 && $out['status'] === 'skipped' ) {
				$out['status'] = 'copied';
			}
			$out['message'] = implode( ' ', $parts );
			return $out;
		} catch ( \Throwable $e ) {
			Ratesight_Image_Optimizer::log( 'webp copy #' . $attachment_id, $e );
			$out['status']  = 'failed';
			$out['message'] = 'Unexpected error; the PNG files are as they were.';
			return $out;
		}
	}

	/**
	 * One PNG file.
	 *
	 * @return string '' when its copy is in place; a key of reasons(), recorded; or, with nothing
	 *                recorded: 'no_space', 'moved' (the PNG changed meanwhile), 'lock' (the lock was lost).
	 */
	private static function make_file( int $attachment_id, string $relative, string $path, array $files, array $settings, string &$lock ): string {
		$copy   = $path . self::SUFFIX;
		$record = self::record( $attachment_id );
		$entry  = is_array( $record['files'][ $relative ] ?? null ) ? $record['files'][ $relative ] : array();
		$now    = array( 'src_bytes' => (int) filesize( $path ), 'src_time' => (int) filemtime( $path ) );
		self::drop_temp( $record );
		$tries = ( $record['try']['file'] ?? '' ) === $relative ? (int) ( $record['try']['n'] ?? 0 ) : 0;
		unset( $record['try'] );

		// What is known of a copy on disk (bytes, hash, intent) stays in every new entry.
		$note = static function ( string $why, array $more = array() ) use ( &$record, &$entry, $attachment_id, $relative, $now ): string {
			unset( $record['try'] );
			$record['files'][ $relative ] = array( 'why' => $why, 'at' => time() ) + $now + $more + array_diff_key( $entry, array( 'score' => 1, 'from' => 1 ) );
			self::save( $attachment_id, $record );
			return $why;
		};

		if ( ( is_link( $copy ) || file_exists( $copy ) ) && ! self::is_ours( $copy, $entry ) ) {
			$other = self::made_by_another( $attachment_id, $relative, $copy );
			if ( $other === null ) {
				return $note( 'foreign' );
			}
			if ( self::fits( $other, $path ) ) {
				$entry = $other;
				return $note( '' );
			}
			$entry = $other; // Of an earlier version of this PNG: ours to replace.
		}
		if ( $tries >= Ratesight_Image_Optimizer::MAX_ATTEMPTS ) {
			return $note( 'cut_short' );
		}
		$why = self::unfit( $path );
		if ( $why !== '' ) {
			return $note( $why );
		}
		if ( ! self::has_room( $path ) ) {
			return 'no_space';
		}

		$tmp           = Ratesight_Image_Optimizer::temp_name( $path, 'image/webp' );
		$record['try'] = array( 'file' => $relative, 'n' => $tries + 1, 'tmp' => Ratesight_Image_Optimizer::uploads_relative( $tmp ) );
		self::save( $attachment_id, $record );
		$placed = false;
		try {
			$original = self::kept_original( $attachment_id, $relative, $path, $files );
			$made     = array( 'why' => 'error' );
			foreach ( array_filter( array( 'original' => $original, 'png' => $path ) ) as $from => $source ) {
				$made = self::encode( $attachment_id, $source, $path, $tmp, $settings );
				if ( $made['why'] === '' || $made['why'] === 'no_space' ) {
					break;
				}
			}
			if ( $made['why'] !== '' && $made['why'] !== 'no_space' ) {
				return $note( $made['why'] );
			}
			if ( $made['why'] === '' ) {
				$lock = Ratesight_Image_Optimizer::refresh_lock( $lock );
			}
			clearstatcache();
			$same = self::same_source( $now, $path );
			if ( $made['why'] !== '' || $lock === '' || ! $same ) {
				if ( $lock !== '' ) {
					unset( $record['try'] ); // Ended in order: not one of the attempts that were cut short.
					self::save( $attachment_id, $record );
				}
				return $lock === '' ? 'lock' : ( $made['why'] !== '' ? 'no_space' : 'moved' );
			}

			$claim                        = array( 'bytes' => (int) filesize( $tmp ), 'hash' => (string) hash_file( 'sha256', $tmp ) );
			$earlier                      = $entry;
			$entry['intent']              = $claim;
			$record['files'][ $relative ] = $entry;
			self::save( $attachment_id, $record );
			// The last look before the only step that can replace a file.
			clearstatcache( true, $copy );
			if ( ( is_link( $copy ) || file_exists( $copy ) ) && ! self::is_ours( $copy, $earlier ) ) {
				$entry = $earlier;
				return $note( 'foreign' );
			}
			if ( ! @rename( $tmp, $copy ) ) { // phpcs:ignore
				$entry = $earlier;
				return $note( 'error' );
			}
			$placed = true;
			clearstatcache( true, $copy );
			unset( $entry['intent'], $entry['bytes'], $entry['hash'] );
			return $note( '', $claim + array( 'score' => $made['score'], 'from' => $from ) );
		} finally {
			if ( ! $placed && is_file( $tmp ) ) {
				@unlink( $tmp ); // phpcs:ignore
			}
		}
	}

	/** Why this PNG gets no copy whatever the result would be, or ''. */
	private static function unfit( string $path ): string {
		$head = (string) @file_get_contents( $path, false, null, 0, 33 ); // phpcs:ignore
		if ( strlen( $head ) < 33 || Ratesight_Image_Metadata::sniff( $head ) !== 'image/png' ) {
			return 'error';
		}
		$header = unpack( 'Nw/Nh/Cdepth/Ctype', substr( $head, 16, 10 ) );
		$pixels = $header['w'] * $header['h'];
		if ( $pixels > Ratesight_Image_Optimizer::PNG_MAX_PIXELS || Ratesight_Image_Optimizer::size_guard( $path ) !== ''
			|| ! Ratesight_Image_Metadata::memory_allows( $pixels * Ratesight_Image_Optimizer::PNG_PIXEL_BYTES ) || ! Ratesight_Image_Optimizer::imagick_has_room( $pixels ) ) {
			return 'too_large';
		}
		if ( Ratesight_Image_Optimizer::is_animated( $path, 'image/png' ) ) {
			return 'animated';
		}
		if ( Ratesight_Image_Metadata::file_orientation( $path ) !== 1 ) {
			return 'turned';
		}
		$gd = self::editor_is_gd( $path );
		if ( $gd && $header['type'] === 3 ) {
			return 'palette_gd'; // Some versions of GD end the request over this.
		}
		$colors = Ratesight_Image_Metadata::png_color_kind( $path );
		if ( $colors === 'broken' ) {
			return 'error';
		}
		if ( $colors === 'other' || ( $colors === 'profile' && ( $gd || in_array( $header['type'], array( 0, 4 ), true ) ) ) ) {
			return 'color_profile'; // GD drops a profile, and a gray one does not fit WebP.
		}
		return '';
	}

	private static function editor_is_gd( string $path ): bool {
		if ( ! function_exists( '_wp_image_editor_choose' ) ) {
			return false;
		}
		$editor = _wp_image_editor_choose( array( 'path' => $path, 'mime_type' => 'image/png' ) );
		return is_string( $editor ) && is_a( $editor, 'WP_Image_Editor_GD', true );
	}

	/** Room on the disk for a file as large as this PNG? Where PHP may not ask, a short write tells. */
	private static function has_room( string $path ): bool {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return true;
		}
		$free = @disk_free_space( dirname( $path ) ); // phpcs:ignore
		/** Filters how many bytes must stay free on the disk for WebP copies to be made. */
		$keep = (float) apply_filters( 'ratesight_image_webp_min_free', self::MIN_FREE );
		return $free === false || $free - (float) filesize( $path ) >= $keep;
	}

	/** After a file came out broken: does the disk still take as many bytes as this PNG has (1 MB at most)? */
	private static function disk_takes( string $tmp, string $path ): bool {
		$bytes = str_repeat( "\0", min( 1048576, max( 1, (int) filesize( $path ) ) ) );
		$done  = @file_put_contents( $tmp, $bytes ) === strlen( $bytes ); // phpcs:ignore
		@unlink( $tmp ); // phpcs:ignore
		return $done;
	}

	/**
	 * The kept original of this PNG, when it is a sound backup, the attachment's files are still the
	 * ones the optimizer left, and it can stand in for the PNG: the same dimensions, or larger ones
	 * of the same shape. encode() compares the result with the PNG on disk in any case.
	 */
	private static function kept_original( int $attachment_id, string $relative, string $path, array $files ): string {
		$done = get_post_meta( $attachment_id, Ratesight_Image_Optimizer::META_KEY, true );
		if ( ! is_array( $done ) || ! is_array( $done['backups'] ?? null ) || ! isset( $done['backups'][ $relative ] ) ) {
			return '';
		}
		$bytes = 0;
		$meta  = wp_get_attachment_metadata( $attachment_id );
		foreach ( array_keys( Ratesight_Image_Optimizer::attachment_files( (string) get_attached_file( $attachment_id ), is_array( $meta ) ? $meta : array() ) ) as $file ) {
			$bytes += (int) filesize( $file );
		}
		$original = Ratesight_Image_Optimizer::uploads_absolute( (string) $done['backups'][ $relative ], true );
		if ( ! Ratesight_Image_Optimizer::as_recorded( $done, $bytes ) || ! Ratesight_Image_Optimizer::is_valid_image_file( $original, 'image/png' ) || self::unfit( $original ) !== '' ) {
			return '';
		}
		$was = getimagesize( $original );
		$is  = getimagesize( $path );
		if ( $was[0] === $is[0] && $was[1] === $is[1] ) {
			return $original;
		}
		return max( $was[0], $was[1] ) > max( $is[0], $is[1] ) ? $original : ''; // Resized below; the dimensions must come out the same.
	}

	/**
	 * Encode one source into the temp file and judge it against the PNG on disk. The temp file is
	 * left there only when why is ''.
	 *
	 * @return array { why: '', 'no_space' or a key of reasons(); score?: float }
	 */
	private static function encode( int $attachment_id, string $source, string $path, string $tmp, array $settings ): array {
		$png   = null;
		$webp  = null;
		$why   = 'error';
		$score = 0.0;
		try {
			$is     = getimagesize( $path );
			$was    = getimagesize( $source );
			$edge   = $was[0] === $is[0] && $was[1] === $is[1] ? 0 : max( $is[0], $is[1] );
			$result = Ratesight_Image_Optimizer::reencode( $source, 'image/webp', $edge, self::QUALITY, $tmp );
			if ( is_wp_error( $result ) || $result['path'] !== $tmp || $result['mime'] !== 'image/webp' ) {
				if ( ! is_wp_error( $result ) && $result['path'] !== $tmp && is_file( $result['path'] ) ) {
					@unlink( $result['path'] ); // phpcs:ignore
				}
				$why = self::disk_takes( $tmp, $path ) ? 'error' : 'no_space';
				return array( 'why' => $why );
			}
			if ( ! self::is_whole( $tmp ) ) {
				$why = 'no_space';
				return array( 'why' => $why );
			}
			// The point the PNG files of this image carry; a PNG never optimized has none, nor does its copy then.
			$done     = get_post_meta( $attachment_id, Ratesight_Image_Optimizer::META_KEY, true );
			$location = is_array( $done ) ? Ratesight_Image_Optimizer::location_of_files( $done, $settings, $attachment_id ) : null;
			$cleaned  = Ratesight_Image_Metadata::rewrite_file( $tmp, $location, false );
			if ( ! $cleaned['ok'] ) {
				$why = $cleaned['reason'] === 'write' ? 'no_space' : 'error';
				return array( 'why' => $why );
			}
			clearstatcache( true, $tmp );
			$dims = Ratesight_Image_Optimizer::is_valid_image_file( $tmp, 'image/webp' ) ? getimagesize( $tmp ) : array( 0, 0 );
			if ( $dims[0] !== $is[0] || $dims[1] !== $is[1] ) {
				return array( 'why' => $why );
			}
			if ( (int) filesize( $tmp ) > (int) filesize( $path ) * ( 1 - Ratesight_Image_Optimizer::PNG_MIN_GAIN ) ) {
				$why = 'little_gain';
				return array( 'why' => $why );
			}
			if ( Ratesight_Image_Metadata::png_has_profile( $path ) && strpos( (string) file_get_contents( $tmp, false, null, 0, 64 ), 'ICCP' ) === false ) { // phpcs:ignore
				$why = 'color_profile';
				return array( 'why' => $why );
			}
			$png    = new \Imagick( $path );
			$webp   = new \Imagick( $tmp );
			$judged = Ratesight_Image_Optimizer::png_score( $png, $webp );
			$score  = round( $judged['score'], 1 );
			$why    = $judged['score'] >= self::MIN_SCORE && $judged['local'] <= Ratesight_Image_Optimizer::PNG_MAX_LOCAL ? '' : 'looks';
			return array( 'why' => $why, 'score' => $score );
		} catch ( \Throwable $e ) {
			Ratesight_Image_Optimizer::log( 'webp copy', $e );
			$why = self::disk_takes( $tmp, $path ) ? 'error' : 'no_space';
			return array( 'why' => $why );
		} finally {
			foreach ( array( $png, $webp ) as $image ) {
				if ( $image !== null ) {
					$image->clear();
				}
			}
			if ( $why !== '' && is_file( $tmp ) ) {
				@unlink( $tmp ); // phpcs:ignore
			}
		}
	}

	/** Did all of this WebP file reach the disk? Its header says how long it is. */
	private static function is_whole( string $path ): bool {
		clearstatcache( true, $path );
		$head = (string) @file_get_contents( $path, false, null, 0, 12 ); // phpcs:ignore
		return strlen( $head ) === 12 && Ratesight_Image_Metadata::sniff( $head ) === 'image/webp' && unpack( 'V', substr( $head, 4, 4 ) )[1] + 8 <= (int) filesize( $path );
	}

	// -------------------------------------------------------------------------
	// Is a copy served as it is?
	// -------------------------------------------------------------------------

	private static function base_mark(): string {
		return md5( (string) ( wp_get_upload_dir()['baseurl'] ?? '' ) );
	}

	/** What is known for the uploads address of today: array( ok: bool, why: string ). Nothing known: not ok. */
	private static function proof(): array {
		$proof = get_option( self::PROOF_OPTION, null );
		if ( ! is_array( $proof ) || ( $proof['base'] ?? '' ) !== self::base_mark() ) {
			return array( 'ok' => false, 'why' => '' );
		}
		return array( 'ok' => ( $proof['ok'] ?? false ) === true, 'why' => (string) ( $proof['why'] ?? '' ) );
	}

	/** Ask for one copy at its own address: 200, exactly image/webp, the same bytes. The answer is kept. */
	private static function prove( string $relative, string $path ): bool {
		$url  = rtrim( (string) ( wp_get_upload_dir()['baseurl'] ?? '' ), '/' ) . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $relative . self::SUFFIX ) ) );
		$got  = Ratesight_Image_Existing_Run::fetch( $url );
		$why  = '';
		if ( $got['code'] !== 200 ) {
			$why = $got['code'] === 0 ? 'unreachable' : 'status';
		} elseif ( strtolower( trim( $got['type'] ) ) !== 'image/webp' ) {
			$why = 'type';
		} elseif ( $got['body'] !== (string) file_get_contents( $path . self::SUFFIX ) ) { // phpcs:ignore
			$why = 'bytes';
		}
		// Autoloaded: read on every public page while the setting is on.
		update_option( self::PROOF_OPTION, array( 'ok' => $why === '', 'base' => self::base_mark(), 'why' => $why, 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ) ), true );
		return $why === '';
	}

	/** Once this attachment has a good copy: prove the site serves it, unless that is known. */
	private static function prove_with( int $attachment_id ): bool {
		if ( self::proof()['ok'] ) {
			return true;
		}
		$best = null;
		foreach ( self::png_files( $attachment_id ) as $relative => $path ) {
			$entry = self::record( $attachment_id )['files'][ $relative ] ?? null;
			if ( self::fits( $entry, $path ) && ( $best === null || $entry['bytes'] < $best[2] ) ) {
				$best = array( (string) $relative, $path, (int) $entry['bytes'] );
			}
		}
		return $best === null || self::prove( $best[0], $best[1] );
	}

	private static function proof_message(): string {
		$why = self::proof()['why'];
		return $why === '' ? '' : 'WebP copies are not shown on this site: ' . ( self::PROOF_REASONS[ $why ] ?? $why ) . '. The pages keep the PNG files.';
	}

	/** For the count: what is wrong, or, with copies on disk and no answer known, that nobody asked yet. */
	private static function status_message( int $copies ): string {
		if ( $copies > 0 && ! self::proof()['ok'] && self::proof()['why'] === '' ) {
			// After a move, or when the request that was to ask ended early.
			return 'The WebP copies were not checked at this address, so pages show the PNG files. "Make WebP copies" checks them.';
		}
		return self::proof_message();
	}

	// -------------------------------------------------------------------------
	// The pass (Images tab)
	// -------------------------------------------------------------------------

	/** PNG attachments after this id, oldest first, optimized before or not. */
	private static function png_ids( int $after ): array {
		global $wpdb;
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type = 'image/png' AND ID > %d ORDER BY ID ASC LIMIT %d",
			$after,
			self::PAGE
		) ) );
		if ( $ids !== array() && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $ids );
		}
		return $ids;
	}

	private static function needs_work( int $attachment_id ): bool {
		$record = self::record( $attachment_id );
		foreach ( self::png_files( $attachment_id ) as $relative => $path ) {
			if ( ! self::settled( $record['files'][ $relative ] ?? null, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One request's share of the pass, over the attachments after $after. Holds no lock itself.
	 *
	 * @return array { items, after: where the next request goes on, done: bool, message }
	 */
	private static function run( int $after, string &$lock ): array {
		$out     = array( 'items' => array(), 'after' => $after, 'done' => false, 'message' => '' );
		$started = microtime( true );
		do {
			$ids = self::png_ids( $out['after'] );
			foreach ( $ids as $id ) {
				if ( microtime( true ) - $started > Ratesight_Image_Optimizer::BATCH_SECONDS || count( $out['items'] ) >= Ratesight_Image_Optimizer::batch_size()
					|| ( $out['items'] !== array() && Ratesight_Image_Optimizer::png_time_used( $started ) ) ) {
					return $out;
				}
				$later = false;
				if ( self::prove_with( $id ) && self::needs_work( $id ) ) {
					$item           = self::make( $id, $lock );
					$out['items'][] = $item;
					$later          = $item['status'] === 'later';
					if ( $lock === '' || ! empty( $item['stuck'] ) ) {
						$out['done']    = true;
						$out['message'] = $item['message'] !== '' ? $item['message'] : 'Another batch took over.';
						return $out;
					}
					self::prove_with( $id );
				}
				if ( self::proof_message() !== '' ) {
					$out['done']    = true;
					$out['message'] = self::proof_message();
					return $out;
				}
				if ( $later ) {
					return $out; // The same image goes on in the next request.
				}
				$out['after'] = $id;
			}
		} while ( $ids !== array() );
		$out['done'] = true;
		return $out;
	}

	/** Counts for the Images tab; nothing is written. Stops after BATCH_SECONDS ("complete" is false then). */
	public static function counts(): array {
		$out     = array( 'images' => 0, 'todo' => 0, 'copies' => 0, 'png_bytes' => 0, 'copy_bytes' => 0, 'without' => 0, 'complete' => true );
		$started = microtime( true );
		$after   = 0;
		while ( $out['complete'] && ( $ids = self::png_ids( $after ) ) !== array() ) { // phpcs:ignore
			foreach ( $ids as $after ) {
				if ( microtime( true ) - $started > Ratesight_Image_Optimizer::BATCH_SECONDS ) {
					$out['complete'] = false;
					break;
				}
				$out['images']++;
				$record = self::record( $after );
				$todo   = false;
				foreach ( self::png_files( $after ) as $relative => $path ) {
					$entry = $record['files'][ $relative ] ?? null;
					if ( self::fits( $entry, $path ) ) {
						$out['copies']++;
						$out['png_bytes']  += (int) $entry['src_bytes'];
						$out['copy_bytes'] += (int) $entry['bytes'];
					} elseif ( self::settled( $entry, $path ) ) {
						$out['without']++;
					} else {
						$todo = true;
					}
				}
				$out['todo'] += $todo ? 1 : 0;
			}
		}
		return $out;
	}

	private static function guard(): void {
		check_ajax_referer( Ratesight_Image_Optimizer::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
		}
	}

	public static function ajax_status(): void {
		self::guard();
		$counts = self::counts();
		$proof  = self::status_message( $counts['copies'] );
		// can_run: there is a file to do, or an address to ask again.
		wp_send_json_success( $counts + array(
			'refusal' => self::refusal(),
			'proof'   => $proof,
			'can_run' => self::refusal() === '' && ( ! $counts['complete'] || $counts['todo'] > 0 || $proof !== '' ),
		) );
	}

	public static function ajax_apply(): void {
		self::guard();
		$refusal = self::refusal();
		if ( $refusal !== '' ) {
			wp_send_json_error( array( 'message' => $refusal ), 409 );
		}
		$after = isset( $_POST['after'] ) ? max( 0, (int) $_POST['after'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$lock  = Ratesight_Image_Optimizer::acquire_lock();
		if ( $lock === '' ) {
			wp_send_json_error( array( 'message' => 'Another batch is still running. Try again shortly.', 'busy' => true ), 409 );
		}
		if ( $after === 0 && ! self::proof()['ok'] ) {
			delete_option( self::PROOF_OPTION ); // A new run asks again.
		}
		try {
			$result = self::run( $after, $lock );
		} finally {
			Ratesight_Image_Optimizer::release_lock( $lock );
		}
		wp_send_json_success( $result );
	}
}
