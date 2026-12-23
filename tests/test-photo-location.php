<?php
/**
 * Ratesight_Photo_Location: the signed /photo-location store (GET/POST/DELETE), which location is
 * in effect, and the per-photo offset. In-memory WordPress stubs; synthetic coordinates only.
 *
 * Run: php tests/test-photo-location.php
 */
define( 'ABSPATH', sys_get_temp_dir() . '/' );
$options    = array();
$autoloads  = array();
$registered = array();
function get_option( $name, $default = false ) { global $options; return array_key_exists( $name, $options ) ? $options[ $name ] : $default; }
function update_option( $name, $value, $autoload = null ) { global $options, $autoloads; $options[ $name ] = $value; $autoloads[ $name ] = $autoload; return true; }
function delete_option( $name ) { global $options; unset( $options[ $name ] ); return true; }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_hex_color( $v ) { return $v; }
function add_settings_error( ...$a ) {}
class WP_REST_Server { const READABLE = 'GET'; const CREATABLE = 'POST'; const DELETABLE = 'DELETE'; }
class WP_REST_Response { public function __construct( public $data, public $status ) {} }
function register_rest_route( $namespace, $path, $definitions ) {
	global $registered;
	foreach ( $definitions as $definition ) {
		$registered[ $definition['methods'] . ' /' . $namespace . $path ] = $definition['permission_callback'];
	}
}
class Route_Request {
	public function __construct( private array $body = array() ) {}
	public function get_json_params() { return $this->body; }
	public function get_body_params() { return array(); }
}
require __DIR__ . '/../includes/class-ratesight-request-auth.php';
require __DIR__ . '/../includes/class-ratesight-options.php';
require __DIR__ . '/../includes/class-ratesight-image-metadata.php';
require __DIR__ . '/../includes/class-ratesight-photo-location.php';

$failures = 0;
function check( string $name, bool $ok ): void {
	global $failures;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}
function set_opt( string $key, $value ): void { global $options; $options[ Ratesight_Options::option_name( $key ) ] = $value; }
function site_fields( $lat, $lng, $city = '', $state = '' ): void {
	set_opt( 'img_geo_lat', $lat ); set_opt( 'img_geo_lng', $lng ); set_opt( 'img_geo_city', $city ); set_opt( 'img_geo_state', $state );
}
const OPT   = Ratesight_Photo_Location::OPTION;
const SHAPE = array( 'ok', 'contract', 'stored', 'latitude', 'longitude', 'city', 'state', 'source', 'setAt', 'optOut', 'inEffect' );
$good = array( 'contract' => 'ratesight-photo-location-v1', 'latitude' => 40.0, 'longitude' => -111.0, 'city' => 'Example City', 'state' => 'EX', 'source' => 'google_business_profile' );

// ── Route policy ─────────────────────────────────────────────────────────────
Ratesight_Photo_Location::register_routes();
$policies = Ratesight_Request_Auth::ROUTE_POLICIES;
check( 'route policy: GET is a signed read, POST and DELETE are signed mutations', ( $policies['GET /ratesight/v1/photo-location'] ?? '' ) === 'signed_read' && ( $policies['POST /ratesight/v1/photo-location'] ?? '' ) === 'signed_mutation' && ( $policies['DELETE /ratesight/v1/photo-location'] ?? '' ) === 'signed_mutation' );
check( 'registered callbacks match the policy', $registered['GET /ratesight/v1/photo-location'] === array( 'Ratesight_Request_Auth', 'authorize_read' ) && $registered['POST /ratesight/v1/photo-location'] === array( 'Ratesight_Request_Auth', 'authorize_mutation' ) && $registered['DELETE /ratesight/v1/photo-location'] === array( 'Ratesight_Request_Auth', 'authorize_mutation' ) );
check( 'the route is wired: include list, rest_api_init, capability, uninstall inventory', str_contains( file_get_contents( __DIR__ . '/../ratesight.php' ), "'includes/class-ratesight-photo-location.php'" ) && str_contains( file_get_contents( __DIR__ . '/../includes/class-ratesight.php' ), "array( 'Ratesight_Photo_Location', 'register_routes' )" ) && str_contains( file_get_contents( __DIR__ . '/../includes/class-ratesight-webhook-handler.php' ), "'photo_location'       => true" ) && str_contains( file_get_contents( __DIR__ . '/../includes/class-ratesight-installation.php' ), "'" . OPT . "'" ) );

// ── GET with nothing stored ──────────────────────────────────────────────────
$get = Ratesight_Photo_Location::handle_get( new Route_Request() );
check( 'GET with nothing stored: the full shape, not stored, nothing in effect', $get->status === 200 && array_keys( $get->data ) === SHAPE && $get->data['ok'] === true && $get->data['stored'] === false && $get->data['latitude'] === null && $get->data['setAt'] === null && $get->data['optOut'] === false && $get->data['inEffect'] === 'none' );

// ── POST refusals ────────────────────────────────────────────────────────────
$bad = array(
	'wrong contract'         => array( array( 'contract' => 'ratesight-photo-location-v2' ) + $good, 'rs_photo_location_contract_invalid' ),
	'missing contract'       => array( array_diff_key( $good, array( 'contract' => 1 ) ), 'rs_photo_location_contract_invalid' ),
	'wrong source'           => array( array( 'source' => 'typed' ) + $good, 'rs_photo_location_source_invalid' ),
	'missing source'         => array( array_diff_key( $good, array( 'source' => 1 ) ), 'rs_photo_location_source_invalid' ),
	'latitude not a number'  => array( array( 'latitude' => 'north' ) + $good, 'rs_photo_location_coordinates_invalid' ),
	'latitude true'          => array( array( 'latitude' => true ) + $good, 'rs_photo_location_coordinates_invalid' ),
	'longitude an array'     => array( array( 'longitude' => array( -111.0 ) ) + $good, 'rs_photo_location_coordinates_invalid' ),
	'missing longitude'      => array( array_diff_key( $good, array( 'longitude' => 1 ) ), 'rs_photo_location_coordinates_invalid' ),
	'latitude over 90'       => array( array( 'latitude' => 90.0001 ) + $good, 'rs_photo_location_coordinates_invalid' ),
	'longitude under -180'   => array( array( 'longitude' => -180.0001 ) + $good, 'rs_photo_location_coordinates_invalid' ),
	'0,0 (the unset value)'  => array( array( 'latitude' => 0, 'longitude' => 0 ) + $good, 'rs_photo_location_coordinates_invalid' ),
	'city not a string'      => array( array( 'city' => array( 'Example City' ) ) + $good, 'rs_photo_location_label_invalid' ),
);
foreach ( $bad as $label => $case ) {
	$res = Ratesight_Photo_Location::handle_post( new Route_Request( $case[0] ) );
	check( "POST refuses {$label} with 400 {$case[1]} and writes nothing", $res->status === 400 && $res->data['ok'] === false && $res->data['code'] === $case[1] && ! isset( $options[ OPT ] ) );
}

// ── POST stores one option ───────────────────────────────────────────────────
set_opt( 'img_opt_enabled', 0 );
site_fields( '', '' );
$before = $options;
$t0     = time();
$post   = Ratesight_Photo_Location::handle_post( new Route_Request( $good + array( 'unknown_extra' => 'ignored', 'img_opt_enabled' => 1 ) ) );
$row    = $options[ OPT ] ?? null;
check( 'POST answers ok with the full shape and the supplied values', $post->status === 200 && array_keys( $post->data ) === SHAPE && $post->data['ok'] === true && $post->data['stored'] === true && $post->data['latitude'] === 40.0 && $post->data['longitude'] === -111.0 && $post->data['city'] === 'Example City' && $post->data['state'] === 'EX' && $post->data['source'] === 'google_business_profile' && $post->data['contract'] === 'ratesight-photo-location-v1' );
check( 'stored shape is exactly lat, lng, city, state, source, set_at', is_array( $row ) && array_keys( $row ) === array( 'lat', 'lng', 'city', 'state', 'source', 'set_at' ) && $row['lat'] === 40.0 && $row['lng'] === -111.0 && $row['city'] === 'Example City' && $row['state'] === 'EX' && $row['source'] === 'google_business_profile' );
$set_at = strtotime( (string) $row['set_at'] );
check( 'set_at is a UTC ISO 8601 time of now, returned as setAt', (bool) preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $row['set_at'] ) && $set_at >= $t0 && $set_at <= time() && $post->data['setAt'] === $row['set_at'] );
check( 'the option is stored with autoload off', $autoloads[ OPT ] === false );
check( 'POST writes that one option and nothing else: the four site fields and img_opt_enabled are untouched', array_diff_key( $options, array( OPT => 1 ) ) === $before && $options['ratesight_img_opt_enabled'] === 0 );
$edge = Ratesight_Photo_Location::handle_post( new Route_Request( array( 'latitude' => -90, 'longitude' => '180', 'city' => " Example\x07 City ", 'state' => str_repeat( 'x', 300 ) ) + $good ) );
check( 'the range ends (-90, 180) are accepted; numeric strings too; labels are cleaned and cut as normalize_location does', $edge->status === 200 && $edge->data['latitude'] === -90.0 && $edge->data['longitude'] === 180.0 && $edge->data['city'] === 'Example  City' && strlen( $edge->data['state'] ) === Ratesight_Image_Metadata::MAX_LABEL );
$half = Ratesight_Photo_Location::handle_post( new Route_Request( array( 'latitude' => 0, 'longitude' => -111.0 ) + $good ) );
check( 'a zero latitude with a real longitude is a valid point (only 0,0 is refused)', $half->status === 200 && $half->data['latitude'] === 0.0 );
Ratesight_Photo_Location::handle_post( new Route_Request( array_diff_key( $good, array( 'city' => 1, 'state' => 1 ) ) ) );
check( 'city and state are optional', $options[ OPT ]['city'] === '' && $options[ OPT ]['state'] === '' );

// ── GET / inEffect ───────────────────────────────────────────────────────────
Ratesight_Photo_Location::handle_post( new Route_Request( $good ) );
$get = Ratesight_Photo_Location::handle_get( new Route_Request() );
check( 'GET returns what is stored; with empty site fields the supplied location is in effect', $get->status === 200 && array_keys( $get->data ) === SHAPE && $get->data['stored'] === true && $get->data['latitude'] === 40.0 && $get->data['longitude'] === -111.0 && $get->data['inEffect'] === 'suggested' && $get->data['optOut'] === false );
site_fields( '41.5', '-112.5', 'Site Town', 'ST' );
check( 'GET reports the site fields in effect once both are typed', Ratesight_Photo_Location::handle_get( new Route_Request() )->data['inEffect'] === 'site' );
site_fields( '', '' );
$options[ OPT ] = array( 'lat' => 'junk', 'lng' => -111.0 );
check( 'a damaged stored value reads as nothing stored', Ratesight_Photo_Location::stored() === null && Ratesight_Photo_Location::handle_get( new Route_Request() )->data['stored'] === false );

// ── DELETE ───────────────────────────────────────────────────────────────────
Ratesight_Photo_Location::handle_post( new Route_Request( $good ) );
$before = array_diff_key( $options, array( OPT => 1 ) );
$del    = Ratesight_Photo_Location::handle_delete( new Route_Request() );
check( 'DELETE removes the option and answers the full shape, not stored', $del->status === 200 && array_keys( $del->data ) === SHAPE && $del->data['ok'] === true && $del->data['stored'] === false && $del->data['latitude'] === null && $del->data['inEffect'] === 'none' && ! array_key_exists( OPT, $options ) );
check( 'DELETE touches nothing else', $options === $before );
check( 'DELETE with nothing stored is still ok', Ratesight_Photo_Location::handle_delete( new Route_Request() )->data['ok'] === true );

// ── Which location is in effect ──────────────────────────────────────────────
$schema = Ratesight_Options::schema();
check( 'img_geo_use_suggested is a bool option of the images group, ON by default', $schema['img_geo_use_suggested'] === array( 'name' => 'ratesight_img_geo_use_suggested', 'default' => 1, 'type' => 'bool', 'group' => 'images' ) );
check( 'an unticked checkbox (WordPress passes null) is saved as 0, a ticked one as 1', Ratesight_Options::sanitise( null, 'bool' ) === 0 && Ratesight_Options::sanitise( '1', 'bool' ) === 1 );
$site_only     = array( 'lat' => 41.5, 'lng' => -112.5, 'city' => 'Site Town', 'state' => 'ST' );
$supplied_only = array( 'lat' => 40.0, 'lng' => -111.0, 'city' => 'Example City', 'state' => 'EX' );
$supplied_post = new Route_Request( $good );
// label => array( site lat, site lng, site city, site state, supplied?, use_suggested option ('unset' = never saved), expected )
$table = array(
	'nothing typed, nothing supplied: null'                              => array( '', '', '', '', false, 'unset', null ),
	'complete typed pair, nothing supplied: the typed pair'              => array( '41.5', '-112.5', 'Site Town', 'ST', false, 'unset', $site_only ),
	'complete typed pair wins over a supplied one, with the typed city'  => array( '41.5', '-112.5', 'Site Town', 'ST', true, 'unset', $site_only ),
	'typed pair without city/state never borrows the supplied labels'    => array( '41.5', '-112.5', '', '', true, 'unset', array( 'lat' => 41.5, 'lng' => -112.5, 'city' => '', 'state' => '' ) ),
	'typed pair wins even when the owner opted out of the supplied one'  => array( '41.5', '-112.5', 'Site Town', 'ST', true, 0, $site_only ),
	'only latitude typed: the supplied pair (never a mix)'               => array( '41.5', '', 'Site Town', 'ST', true, 'unset', $supplied_only ),
	'only longitude typed: the supplied pair (never a mix)'              => array( '', '-112.5', 'Site Town', 'ST', true, 1, $supplied_only ),
	'typed 0,0 (the unset value) is no typed pair: the supplied pair'    => array( '0', '0', '', '', true, 'unset', $supplied_only ),
	'only typed city/state: the supplied pair with the supplied labels'  => array( '', '', 'Site Town', 'ST', true, 'unset', $supplied_only ),
	'half-typed pair, nothing supplied: null'                            => array( '41.5', '', 'Site Town', 'ST', false, 'unset', null ),
	'supplied, owner opted out: null'                                    => array( '', '', '', '', true, 0, null ),
	'supplied, half-typed pair, owner opted out: null'                   => array( '41.5', '', '', '', true, '', null ),
);
foreach ( $table as $label => $row ) {
	site_fields( $row[0], $row[1], $row[2], $row[3] );
	unset( $options[ OPT ], $options['ratesight_img_geo_use_suggested'] );
	if ( $row[4] ) Ratesight_Photo_Location::handle_post( $supplied_post );
	if ( $row[5] !== 'unset' ) set_opt( 'img_geo_use_suggested', $row[5] );
	$got      = Ratesight_Photo_Location::effective_location();
	$expected = $row[6];
	$source   = $expected === null ? 'none' : ( $expected['lat'] === 41.5 ? 'site' : 'suggested' );
	check( "effective_location: {$label}", $got === $expected && Ratesight_Photo_Location::in_effect() === $source );
	check( '  ... and the answer is the normalize_location shape, nothing more', $got === null || array_keys( $got ) === array( 'lat', 'lng', 'city', 'state' ) );
}
set_opt( 'img_geo_use_suggested', 0 );
$get = Ratesight_Photo_Location::handle_get( new Route_Request() );
check( 'GET reports the opt-out and that nothing is in effect, and still returns what is stored', $get->data['optOut'] === true && $get->data['inEffect'] === 'none' && $get->data['stored'] === true && $get->data['latitude'] === 40.0 );
$opt_src = file_get_contents( __DIR__ . '/../includes/class-ratesight-image-optimizer.php' );
check( 'the optimizer asks Ratesight_Photo_Location for the location and no longer reads the four fields itself', str_contains( $opt_src, "'location'      => Ratesight_Photo_Location::effective_location()," ) && ! preg_match( "/Ratesight_Options::get\\( 'img_geo_(lat|lng|city|state)'/", $opt_src ) );
unset( $options[ OPT ], $options['ratesight_img_geo_use_suggested'] );
site_fields( '', '' );

// ── Per-photo offset: vary() ─────────────────────────────────────────────────
/** Great-circle distance in metres, on a sphere with the same metres per degree as vary(). */
function metres_between( array $a, array $b ): float {
	$r    = Ratesight_Photo_Location::METRES_PER_DEGREE * 180 / M_PI;
	$dlat = deg2rad( $b['lat'] - $a['lat'] );
	$dlng = deg2rad( $b['lng'] - $a['lng'] );
	$h    = sin( $dlat / 2 ) ** 2 + cos( deg2rad( $a['lat'] ) ) * cos( deg2rad( $b['lat'] ) ) * sin( $dlng / 2 ) ** 2;
	return 2 * $r * asin( min( 1.0, sqrt( $h ) ) );
}
$base = array( 'lat' => 40.0, 'lng' => -111.0, 'city' => 'Example City', 'state' => 'EX' );
check( 'the vary option is a bool of the images group, ON by default', $schema['img_geo_vary'] === array( 'name' => 'ratesight_img_geo_vary', 'default' => 1, 'type' => 'bool', 'group' => 'images' ) );
$one = Ratesight_Photo_Location::vary( $base, 123 );
check( 'vary: deterministic (same id, same point)', $one === Ratesight_Photo_Location::vary( $base, 123 ) && $one !== $base );
check( 'vary: same shape; city and state unchanged', array_keys( $one ) === array( 'lat', 'lng', 'city', 'state' ) && $one['city'] === 'Example City' && $one['state'] === 'EX' && is_float( $one['lat'] ) && is_float( $one['lng'] ) );
check( 'vary: id 0 and negative ids return the location unchanged', Ratesight_Photo_Location::vary( $base, 0 ) === $base && Ratesight_Photo_Location::vary( $base, -5 ) === $base );
// The definition, worked by hand for one id, so a change of the formula is caught.
$h        = hash( 'sha256', 'rs-geo-v1|123', true );
$bearing  = hexdec( bin2hex( substr( $h, 0, 4 ) ) ) / 2 ** 32 * 2 * M_PI;
$distance = 5 + hexdec( bin2hex( substr( $h, 4, 4 ) ) ) / 2 ** 32 * 35;
$by_hand  = array( round( 40.0 + $distance * cos( $bearing ) / 111320, 6 ), round( -111.0 + $distance * sin( $bearing ) / ( 111320 * cos( deg2rad( 40.0 ) ) ), 6 ) );
check( 'vary: matches the written definition (sha256 of rs-geo-v1|id, bearing and 5 to 40 m)', array( $one['lat'], $one['lng'] ) === $by_hand );
$min = INF; $max = 0.0; $seen = array(); $six = true; $quadrants = array();
foreach ( array( array( 40.0, -111.0 ), array( -35.0, 150.0 ), array( 65.0, -20.0 ), array( 1.0, 100.0 ) ) as $point ) {
	$from = array( 'lat' => $point[0], 'lng' => $point[1], 'city' => '', 'state' => '' );
	for ( $id = 1; $id <= 500; $id++ ) {
		$to  = Ratesight_Photo_Location::vary( $from, $id );
		$d   = metres_between( $from, $to );
		$min = min( $min, $d ); $max = max( $max, $d );
		$six = $six && round( $to['lat'], 6 ) === $to['lat'] && round( $to['lng'], 6 ) === $to['lng'] && abs( $to['lat'] * 1e6 - round( $to['lat'] * 1e6 ) ) < 1e-4 && abs( $to['lng'] * 1e6 - round( $to['lng'] * 1e6 ) ) < 1e-4;
		if ( $point[0] === 40.0 ) {
			$seen[ $to['lat'] . ',' . $to['lng'] ] = true;
			$quadrants[ ( $to['lat'] >= 40.0 ? 'N' : 'S' ) . ( $to['lng'] >= -111.0 ? 'E' : 'W' ) ] = true;
		}
	}
}
// 6-decimal rounding moves a point by at most about 0.08 m: allow 0.15 m on each end.
check( sprintf( 'vary: 2000 points are all between 5 and 40 metres away (measured %.2f to %.2f m)', $min, $max ), $min >= 4.85 && $max <= 40.15 );
check( 'vary: the range is used (some under 10 m, some over 35 m) in every direction', $min < 10 && $max > 35 && count( $quadrants ) === 4 );
check( 'vary: different ids give different points (500 ids, 500 points)', count( $seen ) === 500 );
check( 'vary: both coordinates are rounded to 6 decimals', $six );
$in_range = true;
for ( $id = 1; $id <= 500; $id++ ) {
	foreach ( array( array( 89.9999, 179.9999 ), array( -89.9999, -179.9999 ), array( 90.0, 180.0 ), array( -90.0, -180.0 ), array( 0.0, 179.99999 ) ) as $point ) {
		$to       = Ratesight_Photo_Location::vary( array( 'lat' => $point[0], 'lng' => $point[1], 'city' => '', 'state' => '' ), $id );
		$in_range = $in_range && $to['lat'] >= -90.0 && $to['lat'] <= 90.0 && $to['lng'] >= -180.0 && $to['lng'] <= 180.0 && Ratesight_Image_Metadata::normalize_location( $to['lat'], $to['lng'] ) !== null;
	}
}
check( 'vary: near the poles and the date line the point stays in range (latitude clamped, longitude wrapped)', $in_range );
$wrapped = false;
for ( $id = 1; $id <= 50 && ! $wrapped; $id++ ) {
	$wrapped = Ratesight_Photo_Location::vary( array( 'lat' => 0.0, 'lng' => 179.99999, 'city' => '', 'state' => '' ), $id )['lng'] < 0;
}
check( 'vary: a longitude pushed past 180 comes back on the other side, not clamped', $wrapped );
$pl_src = file_get_contents( __DIR__ . '/../includes/class-ratesight-photo-location.php' );
check( 'vary: no randomness and nothing stored', ! preg_match( '/\b(mt_rand|rand|random_int|random_bytes|wp_rand|update_option|update_post_meta)\s*\(/', substr( $pl_src, strpos( $pl_src, 'public static function vary' ), 1400 ) ) );

echo $failures ? "{$failures} PHOTO LOCATION CHECKS FAILED\n" : "ALL PHOTO LOCATION CHECKS PASSED\n";
exit( $failures ? 1 : 0 );
