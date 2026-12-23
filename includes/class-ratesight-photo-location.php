<?php
/**
 * Ratesight photo location: the business location the Ratesight dashboard supplies for photos.
 *
 * The dashboard reads the business's own public Google listing point and sends it here through
 * a signed request. It is stored in ONE option and is only a fallback: the four fields a site
 * owner types on the Images tab (Ratesight_Options img_geo_lat / lng / city / state) are never
 * written by this class, and neither is the image optimization switch.
 *
 * Endpoint (namespace ratesight/v1):
 *   GET    /photo-location  signed read: what is stored and which location is in effect.
 *   POST   /photo-location  signed mutation: { contract: "ratesight-photo-location-v1",
 *                           latitude: number, longitude: number, city?: string, state?: string,
 *                           source: "google_business_profile" }. Unknown extra keys are ignored.
 *   DELETE /photo-location  signed mutation: removes the stored location.
 *
 * Refusals (400), nothing written:
 *   rs_photo_location_contract_invalid     wrong or missing contract.
 *   rs_photo_location_source_invalid       wrong or missing source.
 *   rs_photo_location_coordinates_invalid  latitude / longitude not numbers, out of range, or 0,0
 *                                          (the rules of Ratesight_Image_Metadata::normalize_location).
 *   rs_photo_location_label_invalid        city / state sent but not a string.
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Photo_Location {

	const ROUTE_NAMESPACE = 'ratesight/v1';
	const ROUTE_PATH      = '/photo-location';
	const OPTION          = 'ratesight_img_geo_suggested';
	const CONTRACT        = 'ratesight-photo-location-v1';
	const SOURCE          = 'google_business_profile';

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
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( __CLASS__, 'handle_delete' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_mutation' ),
			),
		) );
	}

	// -------------------------------------------------------------------------
	// State
	// -------------------------------------------------------------------------

	/**
	 * The supplied location, or null when nothing (valid) is stored.
	 *
	 * @return array|null array( lat, lng, city, state, source, set_at )
	 */
	public static function stored(): ?array {
		$raw = get_option( self::OPTION, null );
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$location = Ratesight_Image_Metadata::normalize_location( $raw['lat'] ?? null, $raw['lng'] ?? null, $raw['city'] ?? '', $raw['state'] ?? '' );
		if ( $location === null ) {
			return null;
		}
		return $location + array(
			'source' => is_string( $raw['source'] ?? null ) ? $raw['source'] : '',
			'set_at' => is_string( $raw['set_at'] ?? null ) ? $raw['set_at'] : null,
		);
	}

	/** The location typed on the Images tab, or null unless BOTH coordinates are there and valid. */
	public static function site_location(): ?array {
		return Ratesight_Image_Metadata::normalize_location(
			Ratesight_Options::get( 'img_geo_lat' ),
			Ratesight_Options::get( 'img_geo_lng' ),
			Ratesight_Options::get( 'img_geo_city' ),
			Ratesight_Options::get( 'img_geo_state' )
		);
	}

	/** False once the site owner unticked "use the location from my Google listing". On by default. */
	public static function use_suggested(): bool {
		return (bool) Ratesight_Options::get( 'img_geo_use_suggested' );
	}

	/**
	 * THE rule for which location photos get. One owner: effective_location() and in_effect()
	 * both read it, and so does everything that writes a location into an image.
	 *
	 *   1. Both typed coordinates are there and valid: the typed pair with the TYPED city / state.
	 *   2. Otherwise, a supplied location is stored and the site owner has not opted out: the
	 *      supplied pair with the SUPPLIED city / state.
	 *   3. Otherwise nothing (images are only cleaned).
	 *
	 * A half-typed pair counts as no typed pair. Latitude and longitude never come from different
	 * sources, and neither do the labels.
	 *
	 * @return array { source: 'site'|'suggested'|'none', location: array|null }
	 */
	private static function resolve(): array {
		$site = self::site_location();
		if ( $site !== null ) {
			return array( 'source' => 'site', 'location' => $site );
		}
		$stored = self::stored();
		if ( $stored !== null && self::use_suggested() ) {
			return array(
				'source'   => 'suggested',
				'location' => array( 'lat' => $stored['lat'], 'lng' => $stored['lng'], 'city' => $stored['city'], 'state' => $stored['state'] ),
			);
		}
		return array( 'source' => 'none', 'location' => null );
	}

	/** Which location photos get: 'site' (typed on the Images tab), 'suggested' (supplied) or 'none'. */
	public static function in_effect(): string {
		return self::resolve()['source'];
	}

	/**
	 * The location written into photos, in the shape Ratesight_Image_Metadata::normalize_location()
	 * returns ( lat, lng, city, state ), or null when photos are only cleaned.
	 */
	public static function effective_location(): ?array {
		return self::resolve()['location'];
	}

	/** The body of every answer of this route. Coordinates are the business's own public listing point. */
	public static function status(): array {
		$stored = self::stored();
		return array(
			'contract'  => self::CONTRACT,
			'stored'    => $stored !== null,
			'latitude'  => $stored['lat'] ?? null,
			'longitude' => $stored['lng'] ?? null,
			'city'      => $stored['city'] ?? null,
			'state'     => $stored['state'] ?? null,
			'source'    => $stored['source'] ?? null,
			'setAt'     => $stored['set_at'] ?? null,
			'optOut'    => ! self::use_suggested(),
			'inEffect'  => self::in_effect(),
		);
	}

	// -------------------------------------------------------------------------
	// Per-photo offset
	// -------------------------------------------------------------------------

	/** Metres per degree of latitude used by vary(). */
	const METRES_PER_DEGREE = 111320;

	/**
	 * Move a location by a few metres, the same way every time for one attachment (the small
	 * scatter a phone's GPS gives). Pure: no stored state, no randomness. This is NOT a privacy
	 * measure: the offset is derived from the attachment id alone.
	 *
	 *   h        = sha256( 'rs-geo-v1|' . id ), raw bytes
	 *   bearing  = bytes 0-3 (unsigned, big-endian) / 2^32 * 2 pi
	 *   distance = 5 + bytes 4-7 (unsigned, big-endian) / 2^32 * 35 metres   (5 to 40 m)
	 *
	 * Latitude is clamped to -90..90, longitude wrapped into -180..180, both rounded to 6
	 * decimals. City and state are unchanged. An id of 0 or less returns the location unchanged.
	 *
	 * @param array $location      normalize_location() shape ( lat, lng, city, state ).
	 * @param int   $attachment_id Attachment (image) id.
	 */
	public static function vary( array $location, int $attachment_id ): array {
		if ( $attachment_id <= 0 || ! isset( $location['lat'], $location['lng'] ) ) {
			return $location;
		}
		$lat      = (float) $location['lat'];
		$lng      = (float) $location['lng'];
		// hexdec() gives a float where needed, so this is the same on 32-bit PHP (unpack 'N' is not).
		$hash     = hash( 'sha256', 'rs-geo-v1|' . $attachment_id );
		$bearing  = ( hexdec( substr( $hash, 0, 8 ) ) / 4294967296 ) * 2 * M_PI;
		$distance = 5 + ( hexdec( substr( $hash, 8, 8 ) ) / 4294967296 ) * 35;
		$d_lat    = ( $distance * cos( $bearing ) ) / self::METRES_PER_DEGREE;
		$d_lng    = ( $distance * sin( $bearing ) ) / ( self::METRES_PER_DEGREE * max( cos( deg2rad( $lat ) ), 0.01 ) );
		$lat      = max( -90.0, min( 90.0, $lat + $d_lat ) );
		$lng     += $d_lng;
		if ( $lng > 180.0 ) {
			$lng -= 360.0;
		} elseif ( $lng < -180.0 ) {
			$lng += 360.0;
		}
		$location['lat'] = round( $lat, 6 );
		$location['lng'] = round( $lng, 6 );
		return $location;
	}

	/**
	 * For the signed connection-status body: whether a location is supplied and whether the site
	 * owner opted out. Never a coordinate or a label.
	 */
	public static function status_summary(): array {
		$stored = self::stored();
		return array(
			'suggested' => $stored !== null,
			'optOut'    => ! self::use_suggested(),
			'setAt'     => $stored['set_at'] ?? null,
		);
	}

	// -------------------------------------------------------------------------
	// Route handlers
	// -------------------------------------------------------------------------

	private static function refusal( string $code, string $message ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'ok' => false, 'code' => $code, 'message' => $message ) + self::status(), 400 );
	}

	public static function handle_get( $request ) {
		return new \WP_REST_Response( array( 'ok' => true ) + self::status(), 200 );
	}

	public static function handle_post( $request ) {
		$data = $request->get_json_params() ?: $request->get_body_params();
		$data = is_array( $data ) ? $data : array();
		if ( ( $data['contract'] ?? null ) !== self::CONTRACT ) {
			return self::refusal( 'rs_photo_location_contract_invalid', '"contract" must be ' . self::CONTRACT . '.' );
		}
		if ( ( $data['source'] ?? null ) !== self::SOURCE ) {
			return self::refusal( 'rs_photo_location_source_invalid', '"source" must be ' . self::SOURCE . '.' );
		}
		foreach ( array( 'city', 'state' ) as $label ) {
			if ( array_key_exists( $label, $data ) && $data[ $label ] !== null && ! is_string( $data[ $label ] ) ) {
				return self::refusal( 'rs_photo_location_label_invalid', '"' . $label . '" must be a string.' );
			}
		}
		$lat      = $data['latitude'] ?? null;
		$lng      = $data['longitude'] ?? null;
		$location = ( is_bool( $lat ) || is_bool( $lng ) || is_array( $lat ) || is_array( $lng ) )
			? null
			: Ratesight_Image_Metadata::normalize_location( $lat, $lng, $data['city'] ?? '', $data['state'] ?? '' );
		if ( $location === null ) {
			return self::refusal( 'rs_photo_location_coordinates_invalid', '"latitude" must be a number from -90 to 90 and "longitude" a number from -180 to 180 (0,0 is not accepted).' );
		}
		update_option( self::OPTION, $location + array( 'source' => self::SOURCE, 'set_at' => gmdate( 'Y-m-d\TH:i:s\Z' ) ), false );
		$after = self::status();
		return new \WP_REST_Response( array( 'ok' => $after['stored'] ) + $after, 200 );
	}

	public static function handle_delete( $request ) {
		delete_option( self::OPTION );
		$after = self::status();
		return new \WP_REST_Response( array( 'ok' => ! $after['stored'] ) + $after, 200 );
	}
}
