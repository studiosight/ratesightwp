<?php
/**
 * Single source of truth for every Ratesight option.
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Options {

	public static function schema() {
		return array(

			// ── Widget / shortcode settings ───────────────────────────────────
			'code_id'              => array( 'name' => 'wp_ratesight_code_id',     'default' => '',        'type' => 'text',   'group' => 'site_identity' ),
			// Per-site signing key (Option C). Paired with the OID above; used to
			// authenticate Worker requests once per-site auth is enabled. Secret —
			// never rendered into public widget markup.
			'site_key'             => array( 'name' => 'wp_ratesight_site_key',    'default' => '',        'type' => 'text',   'group' => 'internal' ),
			'campaign_id'          => array( 'name' => 'wp_ratesight_campaign_id', 'default' => '',        'type' => 'text',   'group' => 'widget_identity' ),
			'domain_id'            => array( 'name' => 'wp_ratesight_domain_id',   'default' => '',        'type' => 'text',   'group' => 'widget_identity' ),
			'review_page'          => array( 'name' => 'wp_ratesight_rv_page',     'default' => 0,         'type' => 'int',    'group' => 'widgets'   ),
			'stars_clr'            => array( 'name' => 'wp_ratesight_stars_clr',   'default' => '#1877F2', 'type' => 'color',  'group' => 'widgets'   ),
			'dark_text'            => array( 'name' => 'wp_ratesight_dark_text',   'default' => 0,         'type' => 'bool',   'group' => 'widgets'   ),
			'dark_text_color'      => array( 'name' => 'wp_ratesight_dark_clr',    'default' => '#666666', 'type' => 'color',  'group' => 'widgets'   ),

			// ── AI SEO Pages settings ─────────────────────────────────────────
			'parent_category'      => array( 'name' => 'ratesight_parent_category',      'default' => 0, 'type' => 'int', 'group' => 'seo_pages' ),
			'rs_page_parent_category' => array( 'name' => 'ratesight_rs_page_parent_cat', 'default' => 0,  'type' => 'int',  'group' => 'seo_pages' ),
			'rs_page_base'            => array( 'name' => 'ratesight_rs_page_base',          'default' => '', 'type' => 'text', 'group' => 'seo_pages' ),
			// Since 3.15.1 these two have their own settings group. WordPress writes every
			// option registered in a group when one of its forms is saved, and an option
			// the form does not carry is written as empty. While the Link Domain Rules form
			// shared the seo_pages group, saving it reset the Final Post Status and the
			// Reference Page Status to Published, cleared the RS Page base slug and turned
			// the checkboxes off, and saving the AI SEO Pages tab emptied these two lists.
			'link_approved_domains'   => array( 'name' => 'ratesight_link_approved_domains', 'default' => '', 'type' => 'text', 'group' => 'links' ),
			'link_excluded_domains'   => array( 'name' => 'ratesight_link_excluded_domains', 'default' => '', 'type' => 'text', 'group' => 'links' ),
			'post_status'          => array( 'name' => 'ratesight_post_status',     'default' => 'publish', 'type' => 'status', 'group' => 'seo_pages' ),
			'post_author'          => array( 'name' => 'ratesight_post_author',     'default' => 1,         'type' => 'int',    'group' => 'seo_pages' ),
			'default_layout'       => array( 'name' => 'ratesight_default_layout',       'default' => 'right-sidebar', 'type' => 'text', 'group' => 'seo_pages' ),
			'default_page_layout'  => array( 'name' => 'ratesight_default_page_layout',  'default' => 'full-width', 'type' => 'text', 'group' => 'seo_pages' ),
			'default_show_title'   => array( 'name' => 'ratesight_default_show_title', 'default' => 1,      'type' => 'bool',   'group' => 'seo_pages' ),
			'log_retention_days'         => array( 'name' => 'ratesight_log_retention',              'default' => 30,  'type' => 'int', 'group' => 'seo_pages' ),
			'performance_retention_days' => array( 'name' => 'ratesight_performance_retention_days', 'default' => 548, 'type' => 'int', 'group' => 'seo_pages' ),

			// Off by default — at ~288 posts/day storing full article payloads
			// would grow the log table by hundreds of MB per month.
			'store_raw_payload'    => array( 'name' => 'ratesight_store_payload',         'default' => 0,            'type' => 'bool',   'group' => 'seo_pages'   ),

			// When enabled, every STATUS_FAILED entry is also written to the PHP
			// error log (WP_DEBUG_LOG destination) for server-level visibility.
			'log_errors_to_wp'     => array( 'name' => 'ratesight_log_errors_to_wp',      'default' => 0,            'type' => 'bool',   'group' => 'seo_pages'   ),

			// Runtime 404 fuzzy-router mode (v3.2.18). 'legacy' = unconstrained slug
			// similarity; 'same-city-or-hub' = cross-city fuzzy matches are blocked,
			// with a same-service base-hub fallback; 'off' = no fuzzy redirects.
			// Since 3.15.3 an UNSET option resolves to 'same-city-or-hub' (3.14.0 to 3.15.2: 'off'); a
			// value an admin stored explicitly is still honored.
			'fuzzy_mode'           => array( 'name' => 'ratesight_fuzzy_mode',            'default' => 'same-city-or-hub', 'type' => 'fuzzy_mode', 'group' => 'seo_pages' ),

			// ── GBP CTA / posting settings ────────────────────────────────────
			'gbp_cta_type'     => array( 'name' => 'ratesight_gbp_cta_type',     'default' => 'LEARN_MORE', 'type' => 'text', 'group' => 'connections' ),
			'gbp_post_enabled' => array( 'name' => 'ratesight_gbp_post_enabled', 'default' => 0,            'type' => 'bool', 'group' => 'connections' ),

			// ── Bing Webmaster Tools ──────────────────────────────────────────────
			'bing_api_key'     => array( 'name' => 'ratesight_bing_api_key',      'default' => '', 'type' => 'secret', 'group' => 'connections' ),
			'bing_site_url'    => array( 'name' => 'ratesight_bing_site_url',     'default' => '', 'type' => 'text', 'group' => 'connections' ),
			'deepseek_api_key' => array( 'name' => 'ratesight_deepseek_api_key',  'default' => '', 'type' => 'secret', 'group' => 'connections' ),

			// ── Reference page (ratesight_page CPT) status ──────────────────
			'page_status'      => array( 'name' => 'ratesight_page_status', 'default' => 'publish', 'type' => 'status', 'group' => 'seo_pages' ),

			// Since 3.15.4: posts from the Ratesight CRM's address get the Final Post Status
			// on every site by default. This is the opt-out (1 = hold them as drafts). The
			// option name is Ratesight_Request_Auth::TRUSTED_PUBLISHER_SETTING.
			'crm_posts_hold' => array( 'name' => 'ratesight_crm_posts_hold', 'default' => 0, 'type' => 'bool', 'group' => 'seo_pages' ),

			// ── Image optimization (Ratesight_Image_Optimizer) ───────────────────
			// Off by default: nothing about uploads changes until it is switched on here or from the Ratesight dashboard.
			// Own group, saved by exactly one form (admin/partials/tab-images.php).
			'img_opt_enabled'       => array( 'name' => 'ratesight_img_opt_enabled',       'default' => 0,      'type' => 'bool',        'group' => 'images' ),
			// Longest edge in px for new uploads (never upscaled); 0 = do not resize.
			'img_opt_max_edge'      => array( 'name' => 'ratesight_img_opt_max_edge',      'default' => 2000,   'type' => 'img_edge',    'group' => 'images' ),
			// webp | avif (falls back to WebP, then the original type, when the server cannot write it) | original.
			'img_opt_format'        => array( 'name' => 'ratesight_img_opt_format',        'default' => 'webp', 'type' => 'img_format',  'group' => 'images' ),
			'img_opt_quality'       => array( 'name' => 'ratesight_img_opt_quality',       'default' => 82,     'type' => 'img_quality', 'group' => 'images' ),
			// Keep a scrubbed copy of each original in uploads/ratesight-originals (enables rollback).
			'img_opt_keep_original' => array( 'name' => 'ratesight_img_opt_keep_original', 'default' => 0,      'type' => 'bool',        'group' => 'images' ),
			// Off by default: show WebP copies of existing PNG photos on public pages (Ratesight_Image_Webp_Copies).
			// Independent of the switch and format above, which are about new uploads.
			'img_webp_copies'       => array( 'name' => 'ratesight_img_webp_copies',       'default' => 0,      'type' => 'bool',        'group' => 'images' ),
			// The CLIENT's business location, written into image EXIF/XMP. Never derived from a
			// visitor or a photo; with no valid pair, images are only stripped.
			'img_geo_lat'           => array( 'name' => 'ratesight_img_geo_lat',           'default' => '',     'type' => 'latitude',    'group' => 'images' ),
			'img_geo_lng'           => array( 'name' => 'ratesight_img_geo_lng',           'default' => '',     'type' => 'longitude',   'group' => 'images' ),
			'img_geo_city'          => array( 'name' => 'ratesight_img_geo_city',          'default' => '',     'type' => 'label',       'group' => 'images' ),
			'img_geo_state'         => array( 'name' => 'ratesight_img_geo_state',         'default' => '',     'type' => 'label',       'group' => 'images' ),
			// On by default: while the latitude / longitude fields above are empty, the location the
			// Ratesight dashboard supplied from the Google listing (Ratesight_Photo_Location) is used.
			// 0 = the site owner unticked it. The Images tab always carries this field (a hidden one
			// while nothing is supplied), so saving the tab never switches it off by itself.
			'img_geo_use_suggested' => array( 'name' => 'ratesight_img_geo_use_suggested', 'default' => 1,      'type' => 'bool',        'group' => 'images' ),
			// On by default: each photo gets a point 5 to 40 metres from the business location, fixed
			// per image (Ratesight_Photo_Location::vary). Not a privacy measure: the offset can be
			// worked out from the image id.
			'img_geo_vary'          => array( 'name' => 'ratesight_img_geo_vary',          'default' => 1,      'type' => 'bool',        'group' => 'images' ),
		);
	}

	// -------------------------------------------------------------------------
	// Accessors
	// -------------------------------------------------------------------------

	public static function get_all() {
		$values = array();
		foreach ( self::schema() as $key => $def ) {
			$values[ $key ] = get_option( $def['name'], $def['default'] );
		}
		return $values;
	}

	public static function get( string $key ) {
		$def = self::schema()[ $key ] ?? null;
		return $def ? get_option( $def['name'], $def['default'] ) : null;
	}

	public static function option_name( string $key ) {
		return self::schema()[ $key ]['name'] ?? '';
	}

	/**
	 * Return the value-free public status for a stored secret setting.
	 */
	public static function secret_setting_status( string $key ): array {
		$definition = self::schema()[ $key ] ?? null;
		$supported  = $definition && $definition['type'] === 'secret';
		$configured = $supported
			? trim( (string) get_option( $definition['name'], '' ) ) !== ''
			: false;

		return array(
			'configured'    => $configured,
			'replaceAllowed' => (bool) $supported,
			'removeAllowed'  => $configured,
		);
	}

	/**
	 * Parse the only supported secret update intents without exposing storage.
	 */
	public static function secret_setting_intent( $value, bool $remove = false ): array {
		if ( $remove ) {
			return array( 'intent' => 'remove', 'value' => '' );
		}
		if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
			return array( 'intent' => 'unchanged', 'value' => '' );
		}

		$value = trim( sanitize_text_field( (string) $value ) );
		if ( $value === '' || preg_match( '/^[*x\x{2022}\x{25CF}\x{00B7}]{4,}$/iu', $value ) ) {
			return array( 'intent' => 'unchanged', 'value' => '' );
		}

		return array( 'intent' => 'replace', 'value' => $value );
	}

	/**
	 * Apply an allowlisted secret update and return only its intent and status.
	 */
	public static function update_secret_setting( string $key, $value, bool $remove = false ): array {
		$definition = self::schema()[ $key ] ?? null;
		if ( ! $definition || $definition['type'] !== 'secret' ) {
			return array( 'intent' => 'invalid_setting', 'status' => self::secret_setting_status( $key ) );
		}

		$parsed = self::secret_setting_intent( $value, $remove );
		$applied = true;
		if ( $parsed['intent'] === 'replace' ) {
			update_option( $definition['name'], $parsed['value'] );
			$stored = (string) get_option( $definition['name'], '' );
			$applied = hash_equals( $parsed['value'], $stored );
		} elseif ( $parsed['intent'] === 'remove' ) {
			delete_option( $definition['name'] );
			$missing = new stdClass();
			$applied = get_option( $definition['name'], $missing ) === $missing;
		}

		return array( 'intent' => $parsed['intent'], 'applied' => $applied, 'status' => self::secret_setting_status( $key ) );
	}

	// -------------------------------------------------------------------------
	// Sanitisation
	// -------------------------------------------------------------------------

	public static function sanitise( $value, string $type ) {
		switch ( $type ) {
			case 'int':    return absint( $value );
			case 'bool':   return $value ? 1 : 0;
			case 'color':  return sanitize_hex_color( $value ) ?? '';
			case 'status':
				return in_array( $value, array( 'publish', 'draft', 'pending', 'private' ), true ) ? $value : 'publish';
			case 'fuzzy_mode':
				if ( in_array( $value, array( 'legacy', 'same-city-or-hub', 'off' ), true ) ) return $value;
				// Absent/invalid input (e.g. ANOTHER form in the same settings group
				// saving: WP passes null for fields it did not post) must PRESERVE the
				// stored mode. When nothing valid is stored, return false: update_option
				// sees no change from the missing option and writes nothing, so the
				// option stays unset (resolving to the default mode) instead of being pinned to a
				// value nobody chose.
				$current = get_option( 'ratesight_fuzzy_mode', false );
				return in_array( $current, array( 'legacy', 'same-city-or-hub', 'off' ), true ) ? $current : false;
			case 'secret':
				return self::secret_setting_intent( $value )['value'];
			case 'img_edge':
				if ( $value === '' || $value === null || ! is_numeric( $value ) ) return 2000;
				$value = (int) $value;
				return $value <= 0 ? 0 : max( 320, min( 12000, $value ) );
			case 'img_quality':
				if ( $value === '' || $value === null || ! is_numeric( $value ) || (int) $value <= 0 ) return 82;
				return max( 40, min( 100, (int) $value ) );
			case 'img_format':
				return in_array( $value, array( 'webp', 'avif', 'original' ), true ) ? $value : 'webp';
			case 'latitude':
			case 'longitude':
				$value = is_scalar( $value ) ? trim( (string) $value ) : '';
				if ( $value === '' ) return '';
				$limit = $type === 'latitude' ? 90 : 180;
				if ( ! is_numeric( $value ) || abs( (float) $value ) > $limit ) {
					if ( function_exists( 'add_settings_error' ) ) {
						add_settings_error( 'ratesight_img_geo_' . ( $type === 'latitude' ? 'lat' : 'lng' ), 'ratesight_img_geo_invalid', ucfirst( $type ) . ' must be a decimal number between -' . $limit . ' and ' . $limit . '. It was not saved.' );
					}
					return '';
				}
				return rtrim( rtrim( sprintf( '%.7F', (float) $value ), '0' ), '.' );
			case 'label':
				$value = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
				return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 100 ) : substr( $value, 0, 100 );
			case 'text':
			default:
				return sanitize_text_field( $value );
		}
	}

	// -------------------------------------------------------------------------
	// Lifecycle
	// -------------------------------------------------------------------------

	public static function migrate_legacy() {
		$map = array(
			'maf_vtc_code_id'     => 'wp_ratesight_code_id',
			'maf_vtc_campaign_id' => 'wp_ratesight_campaign_id',
			'maf_vtc_domain_id'   => 'wp_ratesight_domain_id',
			'maf_vtc_rv_page'     => 'wp_ratesight_rv_page',
			'maf_vtc_stars_clr'   => 'wp_ratesight_stars_clr',
			'maf_vtc_dark_text'   => 'wp_ratesight_dark_text',
			'maf_vtc_dark_clr'    => 'wp_ratesight_dark_clr',
		);
		foreach ( $map as $old => $new ) {
			$value = get_option( $old );
			if ( false !== $value ) { update_option( $new, $value ); delete_option( $old ); }
		}
	}

	public static function delete_all() {
		foreach ( self::schema() as $def ) delete_option( $def['name'] );
		delete_option( 'ratesight_db_version' );
	}
}
