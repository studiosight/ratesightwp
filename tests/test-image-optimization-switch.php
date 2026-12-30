<?php
/**
 * The signed /image-optimization switch (Ratesight_Image_Optimizer): contract shape, refusals, who
 * switched it, other-optimizer detection, the Images tab lines, and the plugin's own featured-image
 * path (publisher -> image uploader) while the switch is on. In-memory WordPress stubs; no network.
 *
 * Run: php tests/test-image-optimization-switch.php
 */
$base = sys_get_temp_dir() . '/rs-img-switch-' . getmypid();
define( 'ABSPATH', $base . '/' );
@mkdir( $base . '/wp-admin/includes', 0777, true );
@mkdir( $base . '/uploads/2026/11', 0777, true );
foreach ( array( 'file', 'media', 'image' ) as $f ) file_put_contents( $base . "/wp-admin/includes/{$f}.php", '<?php' );
ini_set( 'error_log', '/dev/null' );

$options = array(); $site_options = array(); $actions = array(); $filters = array(); $registered = array();
$postmeta = array(); $attached = array(); $editor_mimes = array(); $multisite = false; $throw_in = ''; $refuse_write = '';

/** As WordPress: values come back as strings, and the hooks run only when something was written. */
function update_option( $name, $value, $autoload = null ) {
	global $options, $refuse_write;
	if ( $name === $refuse_write ) return false;
	$old   = get_option( $name );
	$new   = is_int( $value ) ? (string) $value : $value;
	$added = ! array_key_exists( $name, $options );
	if ( ! $added && $old === $new ) return false;
	$options[ $name ] = $new;
	$added ? do_action( "add_option_{$name}", $name, $value ) : do_action( "update_option_{$name}", $old, $value, $name );
	return true;
}
function get_option( $name, $default = false ) { global $options; return array_key_exists( $name, $options ) ? $options[ $name ] : $default; }
/** The Images tab reads the run over existing images straight from the options table: there is none here. */
class RS_No_Run_WPDB { public $options = 'wp_options'; public function prepare( $sql, ...$args ) { return $args; } public function get_var( $q ) { return null; } }
$wpdb = new RS_No_Run_WPDB();
function get_site_option( $name, $default = false ) { global $site_options; return $site_options[ $name ] ?? $default; }
function is_multisite() { global $multisite; return $multisite; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { global $actions; $actions[ $hook ][] = array( $callback, $args ); }
function do_action( $hook, ...$args ) { global $actions; foreach ( $actions[ $hook ] ?? array() as $a ) call_user_func_array( $a[0], array_slice( $args, 0, $a[1] ) ); }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { global $filters; $filters[ $hook ][] = array( $callback, $args ); }
function apply_filters( $hook, $value, ...$args ) {
	global $filters, $throw_in;
	if ( $throw_in === $hook ) throw new RuntimeException( 'boom' );
	foreach ( $filters[ $hook ] ?? array() as $f ) $value = call_user_func_array( $f[0], array_slice( array_merge( array( $value ), $args ), 0, $f[1] ) );
	return $value;
}
class WP_Error { public function __construct( private $c = '', private $m = '' ) {} public function get_error_message() { return $this->m; } }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
class WP_REST_Server { const READABLE = 'GET'; const CREATABLE = 'POST'; const DELETABLE = 'DELETE'; }
class WP_REST_Response { public function __construct( public $data, public $status ) {} }
function register_rest_route( $namespace, $path, $definitions ) { global $registered; foreach ( $definitions as $d ) $registered[ $d['methods'] . ' /' . $namespace . $path ] = $d['permission_callback'][1]; }
class Route_Request {
	public function __construct( private $json = array(), private array $form = array() ) {}
	public function get_json_params() { return $this->json; }
	public function get_body_params() { return $this->form; }
}
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_file_name( $v ) { return $v; }
function wp_generate_password( $length = 12, $special = true, $extra = false ) { return substr( bin2hex( random_bytes( $length ) ), 0, $length ); }
function wp_normalize_path( $p ) { return str_replace( '\\', '/', (string) $p ); }
function wp_basename( $p ) { return basename( (string) $p ); }
function trailingslashit( $p ) { return rtrim( (string) $p, '/' ) . '/'; }
function wp_get_upload_dir() { global $base; return array( 'basedir' => $base . '/uploads' ); }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function wp_unique_filename( $dir, $name ) { return $name; }
function wp_image_editor_supports( $args ) { global $editor_mimes; return ! empty( $editor_mimes[ $args['mime_type'] ] ); }
function get_bloginfo( $what ) { return '6.7'; }
function get_attached_file( $id ) { global $attached; return $attached[ $id ] ?? ''; }
function get_post_meta( $id, $key, $single = false ) { global $postmeta; return $postmeta[ $id ][ $key ] ?? ''; }
function update_post_meta( $id, $key, $value ) { global $postmeta; $postmeta[ $id ][ $key ] = $value; return true; }
function delete_post_meta( $id, $key ) { global $postmeta; unset( $postmeta[ $id ][ $key ] ); return true; }

foreach ( array( 'request-auth', 'options', 'installation', 'image-metadata', 'photo-location', 'image-optimizer', 'image-existing-run', 'image-uploader', 'publisher' ) as $class ) require __DIR__ . "/../includes/class-ratesight-{$class}.php";

$checks = 0; $failures = 0;
function check( string $name, bool $ok ): void {
	global $checks, $failures;
	$checks++;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}
const ON     = 'ratesight_img_opt_enabled';
const KEEP   = 'ratesight_img_opt_keep_original';
const RECORD = 'ratesight_img_opt_switch';
const SHAPE  = array( 'ok', 'contract', 'enabled', 'format', 'keepOriginal', 'otherOptimizers', 'warnings', 'locationInEffect', 'switchedBy', 'switchedAt' );
function reset_site( array $with = array() ): void { global $options; $options = $with; }
function send( $enabled, array $extra = array() ) { return Ratesight_Image_Optimizer::handle_post( new Route_Request( array( 'contract' => 'ratesight-image-optimization-v1', 'enabled' => $enabled ) + $extra ) ); }
function read_switch() { return Ratesight_Image_Optimizer::handle_get( new Route_Request() ); }
function set_editors( array $mimes ): void {
	global $editor_mimes;
	$editor_mimes = array_fill_keys( $mimes, true );
	$p = new ReflectionProperty( 'Ratesight_Image_Optimizer', 'supports' );
	$p->setAccessible( true );
	$p->setValue( null, array() );
}
Ratesight_Image_Optimizer::register();
Ratesight_Image_Optimizer::register_routes();
set_editors( array( 'image/jpeg', 'image/webp' ) );

// ── Wiring ───────────────────────────────────────────────────────────────────
$policies = Ratesight_Request_Auth::ROUTE_POLICIES;
check( 'route policy: GET is a signed read, POST a signed mutation, nothing else', $policies['GET /ratesight/v1/image-optimization'] === 'signed_read' && $policies['POST /ratesight/v1/image-optimization'] === 'signed_mutation' && ! isset( $policies['DELETE /ratesight/v1/image-optimization'] ) );
check( 'registered callbacks match the policy', $registered === array( 'GET /ratesight/v1/image-optimization' => 'authorize_read', 'POST /ratesight/v1/image-optimization' => 'authorize_mutation' ) );
$source = static fn( string $file ): string => (string) file_get_contents( __DIR__ . '/../includes/class-ratesight' . $file . '.php' );
check( 'wired: rest_api_init, capability, route ownership', str_contains( $source( '' ), "array( 'Ratesight_Image_Optimizer', 'register_routes' )" ) && (bool) preg_match( "/'image_optimization_switch' => true,/", $source( '-webhook-handler' ) ) && str_contains( $source( '-connection-ownership' ), "'/image-optimization' => array( 'GET', 'POST' )," ) );
check( 'the switch record is removed on uninstall', in_array( RECORD, Ratesight_Installation::shared_state_inventory()['options'], true ) );

// ── GET ──────────────────────────────────────────────────────────────────────
$get = read_switch();
check( 'GET on a fresh site: full shape, off, never switched', $get->status === 200 && array_keys( $get->data ) === SHAPE && $get->data === array( 'ok' => true, 'contract' => 'ratesight-image-optimization-v1', 'enabled' => false, 'format' => 'webp', 'keepOriginal' => false, 'otherOptimizers' => array(), 'warnings' => array( 'no_location_in_effect' ), 'locationInEffect' => 'none', 'switchedBy' => null, 'switchedAt' => null ) );
check( 'GET writes nothing', $options === array() );

// ── 400 ──────────────────────────────────────────────────────────────────────
$contract = 'ratesight-image-optimization-v1';
foreach ( array(
	'an empty body'       => array( array(), 'contract' ),
	'a body that is text' => array( 'enabled', 'contract' ),
	'a wrong contract'    => array( array( 'contract' => 'ratesight-image-optimization-v2', 'enabled' => true ), 'contract' ),
	'enabled missing'     => array( array( 'contract' => $contract ), 'enabled' ),
	'enabled "true"'      => array( array( 'contract' => $contract, 'enabled' => 'true' ), 'enabled' ),
	'enabled 1'           => array( array( 'contract' => $contract, 'enabled' => 1 ), 'enabled' ),
	'enabled 0'           => array( array( 'contract' => $contract, 'enabled' => 0 ), 'enabled' ),
	'enabled null'        => array( array( 'contract' => $contract, 'enabled' => null ), 'enabled' ),
) as $label => $case ) {
	$res = Ratesight_Image_Optimizer::handle_post( new Route_Request( $case[0] ) );
	check( "400 {$case[1]}_invalid for {$label}, full shape, nothing written", $res->status === 400 && $res->data['ok'] === false && $res->data['code'] === "rs_image_optimization_{$case[1]}_invalid" && array_diff( SHAPE, array_keys( $res->data ) ) === array() && $options === array() );
}

// ── On ───────────────────────────────────────────────────────────────────────
$t0  = time();
$res = send( true, array( 'format' => 'avif', 'quality' => 50, 'keepOriginal' => false, 'max_edge' => 0 ) );
check( 'on: ok, enabled, originals kept, recorded as the dashboard with a UTC time', $res->status === 200 && array_keys( $res->data ) === SHAPE && $res->data['ok'] === true && $res->data['enabled'] === true && $res->data['keepOriginal'] === true && $res->data['switchedBy'] === 'dashboard' && preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $res->data['switchedAt'] ) && strtotime( $res->data['switchedAt'] ) >= $t0 );
$written = array_keys( $options ); sort( $written );
check( 'on writes only the switch, keep-original and the record; extra keys are ignored', $written === array( ON, KEEP, RECORD ) && $res->data['format'] === 'webp' );
$before = $options;
check( 'on again: still ok, nothing changes', send( true )->data['ok'] === true && $options === $before );
reset_site( array( ON => '1', KEEP => '0' ) );
$res = send( true );
check( 'on while already on: ok, and the owner\'s keep-original "off" stays', $res->status === 200 && $res->data['ok'] === true && $res->data['enabled'] === true && $res->data['keepOriginal'] === false && $options[ KEEP ] === '0' );
reset_site(); $refuse_write = KEEP;
$res = send( true );
check( 'keep-original could not be saved: not switched on, ok false', $res->status === 200 && $res->data['ok'] === false && $res->data['enabled'] === false && ! isset( $options[ ON ] ) );
$refuse_write = ON;
check( 'the switch could not be saved: ok false', send( true )->data['ok'] === false );
$refuse_write = '';

// ── Off ──────────────────────────────────────────────────────────────────────
reset_site(); send( true );
$res = send( false );
check( 'off: ok, recorded as the dashboard, keep-original left on', $res->status === 200 && $res->data['ok'] === true && $res->data['enabled'] === false && $res->data['keepOriginal'] === true && $res->data['switchedBy'] === 'dashboard' );
check( 'the dashboard may switch on again after its own off', send( true )->data['enabled'] === true );
$options['active_plugins'] = array( 'wp-smushit/wp-smush.php' );
check( 'off is not refused while another optimizer is active', send( false )->data['ok'] === true );
reset_site();
check( 'off on a site that was never on: ok, and nobody is recorded', send( false )->data['ok'] === true && ! isset( $options[ RECORD ] ) );

// ── Another optimizer ────────────────────────────────────────────────────────
reset_site( array( 'active_plugins' => array( 'ratesight/ratesight.php', 'imagify/imagify.php' ) ) );
$before = $options; $res = send( true );
check( '409 other_optimizer (site-active): named, nothing written', $res->status === 409 && $res->data['ok'] === false && $res->data['code'] === 'rs_image_optimization_other_optimizer' && $res->data['otherOptimizers'] === array( 'Imagify' ) && str_contains( $res->data['message'], 'Imagify' ) && $options === $before );
reset_site(); $multisite = true; $site_options['active_sitewide_plugins'] = array( 'ewww-image-optimizer/ewww-image-optimizer.php' => 1700000000 );
$res = send( true );
check( '409 other_optimizer (network-active): named, nothing written', $res->status === 409 && $res->data['otherOptimizers'] === array( 'EWWW Image Optimizer' ) && $options === array() );
$multisite = false; $site_options = array();
reset_site( array( ON => '1', 'active_plugins' => array( 'imagify/imagify.php' ) ) );
check( 'an optimization the owner already switched on is reported, not switched off', read_switch()->data['enabled'] === true && read_switch()->data['otherOptimizers'] === array( 'Imagify' ) && $options[ ON ] === '1' );

// ── The owner's choice on the site ───────────────────────────────────────────
reset_site();
update_option( ON, 0 );
check( 'the first tab save with the box unticked records nobody', ! isset( $options[ RECORD ] ) );
update_option( ON, 1 );
check( 'ticking the box on the site records "site"', read_switch()->data['switchedBy'] === 'site' );
$options[ RECORD ]['at'] = '2026-01-01T00:00:00Z';
update_option( ON, 1 ); update_option( KEEP, 1 ); update_option( 'ratesight_img_opt_quality', 70 );
check( 'saving the tab without changing the switch leaves the record alone', $options[ RECORD ] === array( 'by' => 'site', 'at' => '2026-01-01T00:00:00Z' ) );
update_option( ON, 0 );
$before = $options; $res = send( true );
check( '409 owner_switched_off: nothing written', $res->status === 409 && $res->data['ok'] === false && $res->data['code'] === 'rs_image_optimization_owner_switched_off' && $res->data['switchedBy'] === 'site' && $options === $before );
check( 'a dashboard "off" on top of the owner\'s off is ok and does not take the choice over', send( false )->data['ok'] === true && $options === $before && send( true )->status === 409 );
$options['active_plugins'] = array( 'imagify/imagify.php' );
check( 'both reasons apply: the other optimizer is named first', send( true )->data['code'] === 'rs_image_optimization_other_optimizer' );
unset( $options['active_plugins'] );
update_option( ON, 1 );
check( 'the owner ticks it again: on, and still the site\'s', read_switch()->data['enabled'] === true && read_switch()->data['switchedBy'] === 'site' );
reset_site(); send( true ); update_option( ON, 0 );
check( 'the owner unticks a dashboard switch-on: the dashboard cannot switch it on again', send( true )->data['code'] === 'rs_image_optimization_owner_switched_off' );
reset_site(); update_option( ON, 1 );
check( 'the first save with the box ticked records "site"', $options[ RECORD ]['by'] === 'site' );
$options[ RECORD ] = 'damaged';
check( 'a damaged record reads as never switched', read_switch()->data['switchedBy'] === null && read_switch()->data['switchedAt'] === null );

// ── Warnings and location ────────────────────────────────────────────────────
reset_site(); set_editors( array( 'image/jpeg' ) );
check( 'no_webp_support when the server cannot write WebP', read_switch()->data['warnings'] === array( 'no_webp_support', 'no_location_in_effect' ) );
$options['ratesight_img_opt_format'] = 'original';
check( '... but not when the uploaded format is kept', read_switch()->data['warnings'] === array( 'no_location_in_effect' ) && read_switch()->data['format'] === 'original' );
set_editors( array( 'image/jpeg', 'image/webp', 'image/avif' ) );
$options = array( 'ratesight_img_opt_format' => 'avif', Ratesight_Photo_Location::OPTION => array( 'lat' => 40.0, 'lng' => -111.0, 'city' => '', 'state' => '' ) );
check( 'avif_no_location when AVIF is really written (PHP 8.2+)', read_switch()->data['warnings'] === ( PHP_VERSION_ID >= 80200 ? array( 'avif_no_location' ) : array() ) && read_switch()->data['locationInEffect'] === 'suggested' );
set_editors( array( 'image/jpeg', 'image/webp' ) );
check( 'AVIF chosen but WebP written: no warning', read_switch()->data['warnings'] === array() );
$options += array( 'ratesight_img_geo_lat' => '41.5', 'ratesight_img_geo_lng' => '-112.5' );
check( 'a typed location is reported as "site"', read_switch()->data['locationInEffect'] === 'site' );

// ── Detection table ──────────────────────────────────────────────────────────
$stored = array();
$detect = static function ( array $plugins ) use ( &$stored ): array { return Ratesight_Image_Optimizer::detect_other_optimizers( $plugins, static function ( $name ) use ( &$stored ) { return $stored[ $name ] ?? false; } ); };
foreach ( array(
	'wp-smushit/wp-smush.php' => 'Smush', 'wp-smush-pro/wp-smush.php' => 'Smush',
	'shortpixel-image-optimiser/wp-shortpixel.php' => 'ShortPixel Image Optimizer', 'shortpixel-adaptive-images/short-pixel-ai.php' => 'ShortPixel Adaptive Images',
	'ewww-image-optimizer/ewww-image-optimizer.php' => 'EWWW Image Optimizer', 'ewww-image-optimizer-cloud/ewww-image-optimizer-cloud.php' => 'EWWW Image Optimizer Cloud',
	'easy-image-optimizer/easy-image-optimizer.php' => 'Easy Image Optimizer', 'imagify/imagify.php' => 'Imagify', 'optimole-wp/optimole-wp.php' => 'Optimole',
	'tiny-compress-images/tiny-compress-images.php' => 'TinyPNG', 'resmushit-image-optimizer/resmushit.php' => 'reSmush.it',
	'webp-converter-for-media/webp-converter-for-media.php' => 'Converter for Media', 'webp-express/webp-express.php' => 'WebP Express',
	'robin-image-optimizer/robin-image-optimizer.php' => 'Robin Image Optimizer', 'imsanity/imsanity.php' => 'Imsanity',
	'kraken-image-optimizer/kraken.php' => 'Kraken', 'optimus/optimus.php' => 'Optimus',
	'image-optimization/image-optimization.php' => 'Image Optimization by Elementor', 'webp-uploads/load.php' => 'Modern Image Formats',
	'wp-compress-image-optimizer/wp-compress.php' => 'WP Compress', 'Imagify-main/imagify.php' => 'Imagify',
) as $basename => $name ) check( "detected: {$basename} as {$name}", $detect( array( $basename ) ) === array( $name ) );
check( 'not detected: Ratesight, other plugins, another plugin\'s load.php, damaged entries', $detect( array( 'ratesight/ratesight.php', 'akismet/akismet.php', 'example/load.php', '', false, 'smush-notes/readme.php' ) ) === array() );
check( 'two optimizers are both named, a duplicate once', $detect( array( 'imagify/imagify.php', 'wp-smushit/wp-smush.php', 'wp-smush-pro/wp-smush.php' ) ) === array( 'Imagify', 'Smush' ) );
foreach ( array(
	'Jetpack'                    => array( 'jetpack/jetpack.php', array( 'jetpack_active_modules' => array( 'stats' ) ), array( 'jetpack_active_modules' => array( 'stats', 'photon' ) ) ),
	'LiteSpeed Cache'            => array( 'litespeed-cache/litespeed-cache.php', array( 'litespeed.conf.img_optm-auto' => '0', 'litespeed.conf.img_optm-webp' => '' ), array( 'litespeed.conf.img_optm-auto' => '1' ) ),
	'SiteGround Speed Optimizer' => array( 'sg-cachepress/sg-cachepress.php', array( 'siteground_optimizer_compression_level' => '0' ), array( 'siteground_optimizer_compression_level' => '2' ) ),
	'WP-Optimize'                => array( 'wp-optimize/wp-optimize.php', array( 'wp-optimize-autosmush' => 'false' ), array( 'wp-optimize-autosmush' => true ) ),
) as $name => $case ) {
	$stored = array();
	check( "{$name}: active with no image settings stored is not an optimizer", $detect( array( $case[0] ) ) === array() );
	$stored = $case[1];
	check( "{$name}: image feature off is not an optimizer", $detect( array( $case[0] ) ) === array() );
	$stored = $case[2];
	check( "{$name}: image feature on is an optimizer; not when the plugin is inactive", $detect( array( $case[0] ) ) === array( $name ) && $detect( array() ) === array() );
}
$stored = array( 'litespeed.conf.img_optm-webp' => '2' );
check( 'LiteSpeed Cache: WebP or AVIF replacement on counts too', $detect( array( 'litespeed-cache/litespeed-cache.php' ) ) === array( 'LiteSpeed Cache' ) );

// ── Images tab ───────────────────────────────────────────────────────────────
function settings_errors() {}
function settings_fields( $group ) {}
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function checked( $a, $b = true ) { if ( (string) $a === (string) $b ) echo 'checked="checked"'; }
function selected( $a, $b = true ) {}
function submit_button( ...$a ) {}
function wp_kses_post( $v ) { return $v; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_create_nonce( $a ) { return 'nonce'; }
function wp_date( $format, $time ) { return gmdate( $format, $time ); }
function tab(): string { ob_start(); include __DIR__ . '/../admin/partials/tab-images.php'; return (string) ob_get_clean(); }
reset_site();
check( 'tab, off and no other optimizer: neither line', ! str_contains( tab(), 'Switched on from' ) && ! str_contains( tab(), 'Another image optimizer' ) );
send( true ); $options[ RECORD ]['at'] = '2026-01-02T12:00:00Z';
check( 'tab, switched on from the dashboard: the line with the date', str_contains( tab(), 'Switched on from your Ratesight dashboard on January 2, 2026. Untick to switch it off.' ) );
$options['active_plugins'] = array( 'imagify/imagify.php' );
check( 'tab, on with another optimizer: the warning names it', str_contains( tab(), 'Another image optimizer is active on this site: Imagify.' ) );
send( false );
check( 'tab, off with another optimizer: the warning stays, the dashboard line goes', str_contains( tab(), 'Another image optimizer is active on this site: Imagify.' ) && ! str_contains( tab(), 'Switched on from' ) );
reset_site(); update_option( ON, 1 );
check( 'tab, switched on by the owner: no dashboard line', ! str_contains( tab(), 'Switched on from' ) );

// ── Saving a tab that was open while the dashboard changed the switch ────────
function register_setting( $group, $name, $args ) { global $settings; if ( $group === 'ratesight_options_images' ) $settings[ $name ] = $args['sanitize_callback']; }
$settings = array();
require __DIR__ . '/../admin/class-ratesight-admin.php';
( new ReflectionClass( 'Ratesight_Admin' ) )->newInstanceWithoutConstructor()->register_settings();
/** What a browser submits for the rendered form, with some boxes changed (true = ticked) or fields typed. */
function submit_tab( string $html, array $changes = array() ): void {
	global $settings;
	$post = array( 'ratesight_img_opt_format' => 'webp' ); // The select is not parsed.
	preg_match_all( '/<input type="(\w+)"[^>]*>/', $html, $inputs, PREG_SET_ORDER );
	foreach ( $inputs as $input ) {
		preg_match( '/ name="([^"]+)"/', $input[0], $name );
		preg_match( '/ value="([^"]*)"/', $input[0], $value );
		if ( isset( $name[1] ) && ( $input[1] !== 'checkbox' || str_contains( $input[0], 'checked="checked"' ) ) ) $post[ $name[1] ] = $value[1];
	}
	foreach ( $changes as $field => $to ) {
		if ( $to === false ) unset( $post[ $field ] );
		else $post[ $field ] = $to === true ? '1' : $to;
	}
	$_POST = $post;
	foreach ( $settings as $name => $sanitize ) update_option( $name, $sanitize( $post[ $name ] ?? null ) );
	$_POST = array();
}
const QUALITY = 'ratesight_img_opt_quality';
reset_site(); $open = tab(); send( true ); $record = $options[ RECORD ];
submit_tab( $open, array( QUALITY => '70' ) );
check( 'stale tab shown off, dashboard on, only Quality saved: stays on, originals kept, still the dashboard\'s', $options[ QUALITY ] === '70' && $options[ ON ] === '1' && $options[ KEEP ] === '1' && $options[ RECORD ] === $record );
$open = tab(); send( false ); $record = $options[ RECORD ];
submit_tab( $open, array( QUALITY => '75' ) );
check( 'stale tab shown on, dashboard off, only Quality saved: stays off, the dashboard can switch on again', $options[ QUALITY ] === '75' && $options[ ON ] === '0' && $options[ RECORD ] === $record && send( true )->data['ok'] === true );
submit_tab( tab(), array( ON => false ) );
check( 'the owner really unticks: off, recorded as the site, dashboard "on" is refused', $options[ ON ] === '0' && $options[ RECORD ]['by'] === 'site' && send( true )->status === 409 );
submit_tab( tab(), array( ON => true ) );
check( 'the owner really ticks: on, recorded as the site', $options[ ON ] === '1' && $options[ RECORD ]['by'] === 'site' );
submit_tab( tab(), array( KEEP => false ) );
check( 'the owner really unticks keep-original: off, the switch and its record unchanged', $options[ KEEP ] === '0' && $options[ ON ] === '1' && $options[ RECORD ]['by'] === 'site' );
reset_site(); $open = tab(); submit_tab( $open );
check( 'the first save of an untouched tab: off, nobody recorded', $options[ ON ] === '0' && ! isset( $options[ RECORD ] ) );

// ── The plugin's own featured-image path (publisher -> image uploader) ───────
class Ratesight_Logger {
	const STATUS_SUCCESS = 'success'; const STATUS_SUCCESS_WARNINGS = 'success_warnings'; const STATUS_FAILED = 'failed';
	public static array $last = array();
	public static function log_update( ...$args ) { self::$last = $args; }
}
$thumbnail = array(); $next_id = 100;
$tiff  = "II*\0" . pack( 'V', 8 ) . pack( 'v', 1 ) . pack( 'vvV', 0x013B, 2, 11 ) . pack( 'V', 26 ) . pack( 'V', 0 ) . "Test Owner\0";
$jpeg  = "\xFF\xD8" . "\xFF\xE1" . pack( 'n', strlen( $tiff ) + 8 ) . "Exif\0\0" . $tiff;
$jpeg .= "\xFF\xDB" . pack( 'n', 3 ) . "\x00" . "\xFF\xDA" . pack( 'n', 3 ) . "\x00" . "\x11\x22" . "\xFF\xD9";
function get_post( $id ) { return (object) array( 'ID' => $id, 'post_status' => 'draft' ); }
function wp_tempnam() { return tempnam( sys_get_temp_dir(), 'rs' ); }
function wp_safe_remote_get( $url, $args ) { global $jpeg; file_put_contents( $args['filename'], $jpeg ); return array( 'filename' => $args['filename'] ); }
function wp_remote_retrieve_response_code( $r ) { return 200; }
function set_post_thumbnail( $post, $attachment ) { global $thumbnail; $thumbnail[ $post ] = $attachment; }
function wp_update_post( $post ) { return $post['ID']; }
/** As WordPress: move the file, run wp_handle_upload, create the attachment, then its metadata. */
function media_handle_sideload( $file, $post_id, $title ) {
	global $base, $attached, $next_id;
	$path = $base . '/uploads/2026/11/' . $file['name'];
	rename( $file['tmp_name'], $path );
	$upload = apply_filters( 'wp_handle_upload', array( 'file' => $path, 'url' => 'https://example.test/wp-content/uploads/2026/11/' . $file['name'], 'type' => 'image/jpeg' ), 'sideload' );
	if ( ! is_file( $upload['file'] ) ) return new WP_Error( 'missing', 'The uploaded file is gone.' );
	$attached[ ++$next_id ] = $upload['file'];
	apply_filters( 'wp_generate_attachment_metadata', array( 'file' => '2026/11/' . basename( $upload['file'] ), 'sizes' => array() ), $next_id );
	return $next_id;
}
function publish_image( int $post, string $name ): string {
	global $thumbnail, $attached;
	( new Ratesight_Publisher() )->run( $post, 1, 'https://example.test/source/' . $name, $name, 'Example title', Ratesight_Publisher::STATUS_PRESERVE );
	return isset( $thumbnail[ $post ] ) && Ratesight_Logger::$last[2] === 'success' ? (string) file_get_contents( $attached[ $thumbnail[ $post ] ] ) : '';
}
set_editors( array() ); // No image library here: metadata is cleaned, pixels are not re-encoded.
reset_site( array( Ratesight_Photo_Location::OPTION => array( 'lat' => 40.0, 'lng' => -111.0, 'city' => '', 'state' => '' ) ) );
check( 'switch off: the featured image is stored exactly as downloaded', publish_image( 1, 'off.jpg' ) === $jpeg );
send( true );
$bytes = publish_image( 2, 'on.jpg' );
check( 'switch on: the featured image is attached, cleaned, and carries the location', $bytes !== '' && ! str_contains( $bytes, 'Test Owner' ) && str_contains( $bytes, 'WGS-84' ) );
$backups = new RegexIterator( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base . '/uploads/' . Ratesight_Image_Optimizer::BACKUP_DIR, FilesystemIterator::SKIP_DOTS ) ), '/\.jpg$/' );
check( 'switch on: a backup of the original is kept', iterator_count( $backups ) === 1 );
$throw_in = 'ratesight_image_optimize_upload';
check( 'switch on, optimization throws: the featured image is still attached, unchanged (fails open)', publish_image( 3, 'boom.jpg' ) === $jpeg );
$throw_in = ''; send( false );
check( 'switched off again: the next featured image is stored exactly as downloaded', publish_image( 4, 'after.jpg' ) === $jpeg );

$tree = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $tree as $entry ) $entry->isDir() ? @rmdir( $entry->getPathname() ) : @unlink( $entry->getPathname() );
@rmdir( $base );

echo PHP_EOL . ( $failures === 0 ? "ALL {$checks} CHECKS PASSED" : "{$failures} of {$checks} CHECKS FAILED" ) . PHP_EOL;
exit( $failures === 0 ? 0 : 1 );
