<?php

if ( ! defined( 'RATESIGHT_PLUGIN_DIR' ) ) define( 'RATESIGHT_PLUGIN_DIR', '/srv/www/wp-content/plugins/example-plugin-main/' );
define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'RATESIGHT_RELEASE_VERSION', '3.4.0-test' );

$options = array(
	'ratesight_auth_mode' => 'observe_v2',
	'ratesight_webhook_secret' => 'fixture-secret-that-must-never-appear',
	'ratesight_auth_v2_readiness' => array(
		'key_id' => substr( hash( 'sha256', 'fixture-secret-that-must-never-appear' ), 0, 16 ),
		'completed_at' => time(),
	),
	'ratesight_indexnow_key' => 'fixture-indexnow-key-that-must-never-appear',
);
$network_calls = 0;

function get_option( $key, $default = false ) {
	global $options;
	return $options[ $key ] ?? $default;
}
function update_option() { return true; }
function wp_remote_get() { global $network_calls; $network_calls++; return array(); }
function wp_remote_post() { global $network_calls; $network_calls++; return array(); }

class WP_REST_Server { const READABLE = 'GET'; }
class WP_REST_Request {}
class WP_REST_Response {
	public function __construct( public $data, public $status ) {}
}
class WP_Error {}
$option_values = array( 'code_id' => 'fixture-oid', 'img_geo_use_suggested' => 1 );
class Ratesight_Options {
	public static function get( string $key ) { global $option_values; return $option_values[ $key ] ?? ''; }
	public static function secret_setting_status( string $key ): array { return array( 'configured' => $key === 'deepseek_api_key' ); }
}
class Ratesight_OAuth_Client {
	public static function is_connected( string $service ) { return $service === 'gsc'; }
}
class Ratesight_GSC_Client { public static function is_locked() { return true; } }
class Ratesight_GBP_Client { public static function is_locked() { return false; } }
class Ratesight_Bing_Client {
	public static function is_connected(): bool { return true; }
	public static function is_locked(): bool { return false; }
}
class Ratesight_Pairing {
	public static function status(): array { return array( 'supported' => true, 'contract' => 'ratesight-wordpress-pairing-v1', 'source' => null, 'pairedAt' => null ); }
}

require __DIR__ . '/../includes/class-ratesight-request-auth.php';
require __DIR__ . '/../includes/class-ratesight-webhook-handler.php';
require __DIR__ . '/../includes/class-ratesight-image-metadata.php';
require __DIR__ . '/../includes/class-ratesight-photo-location.php';

$response = ( new Ratesight_Webhook_Handler() )->handle_connection_status( new WP_REST_Request() );
$encoded = json_encode( $response->data );
$failures = 0;

function check_connection_case( string $label, bool $ok ): void {
	global $failures;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $label . PHP_EOL;
	if ( ! $ok ) $failures++;
}

check_connection_case( 'uses the versioned connection status contract', $response->status === 200 && $response->data['contract'] === 'ratesight-connection-status-v1' );
check_connection_case( 'reports request-auth readiness without key identifiers', $response->data['requestAuth']['mode'] === 'observe_v2' && $response->data['requestAuth']['configured'] === true && $response->data['requestAuth']['readinessCurrent'] === true );
check_connection_case( 'reports only boolean local provider residue', $response->data['legacyProviderResidue']['gsc'] === array( 'credentialConfigured' => true, 'selectionConfigured' => true ) && $response->data['legacyProviderResidue']['gbp']['credentialConfigured'] === false );
check_connection_case( 'reports retained IndexNow without returning its key', $response->data['retainedLocal']['indexNowConfigured'] === true && strpos( $encoded, 'fixture-indexnow-key' ) === false );
check_connection_case( 'does not expose stored auth or provider material', strpos( $encoded, 'fixture-secret' ) === false && ! preg_match( '/(?:current|previous)_key_id|access_token|refresh_token|email|property|location|siteUrl/i', str_replace( array( '"photoLocation"', '"siteLocationSet"' ), '', $encoded ) ) );
check_connection_case( 'reports the plugin folder as a name only, never a path', $response->data['plugin']['directory'] === 'example-plugin-main' && strpos( $encoded, 'wp-content' ) === false && strpos( $encoded, '\\/srv' ) === false );
check_connection_case( 'images: optimization off and no typed location by default', $response->data['images'] === array( 'optimizationOn' => false, 'siteLocationSet' => false ) );
check_connection_case( 'photoLocation: nothing supplied, not opted out', $response->data['photoLocation'] === array( 'suggested' => false, 'optOut' => false, 'setAt' => null ) );

$status_body = static function (): array { return ( new Ratesight_Webhook_Handler() )->handle_connection_status( new WP_REST_Request() )->data; };
$options[ Ratesight_Photo_Location::OPTION ] = array( 'lat' => 40.125, 'lng' => -111.375, 'city' => 'Example City', 'state' => 'EX', 'source' => 'google_business_profile', 'set_at' => '2026-01-01T00:00:00Z' );
$option_values['img_opt_enabled'] = 1;
$option_values['img_geo_lat']     = '41.625';
$body = $status_body();
check_connection_case( 'photoLocation reports a supplied location with its time', $body['photoLocation'] === array( 'suggested' => true, 'optOut' => false, 'setAt' => '2026-01-01T00:00:00Z' ) );
check_connection_case( 'images: optimization on is reported; a half-typed pair is not a typed location', $body['images'] === array( 'optimizationOn' => true, 'siteLocationSet' => false ) );
$option_values['img_geo_lng']           = '-112.875';
$option_values['img_geo_city']          = 'Site Town';
$option_values['img_geo_use_suggested'] = 0;
$body = $status_body();
check_connection_case( 'images: a complete typed pair is reported; photoLocation reports the opt-out', $body['images']['siteLocationSet'] === true && $body['photoLocation']['optOut'] === true && $body['photoLocation']['suggested'] === true );
check_connection_case( 'no coordinate, city or state is in the status body', ! preg_match( '/40\.125|111\.375|41\.625|112\.875|Example City|Site Town|"EX"|latitude|longitude|"lat"|"lng"/', json_encode( $body ) ) );
check_connection_case( 'does not call WordPress or provider networks', $network_calls === 0 );

echo $failures ? "{$failures} CONNECTION STATUS CHECKS FAILED\n" : "ALL CONNECTION STATUS CHECKS PASSED\n";
exit( $failures ? 1 : 0 );
