<?php
/**
 * Ratesight_Image_Existing_Run against in-memory WordPress stubs and real files in a temp
 * directory: the signed route (shape, refusals), one image per step, the checks, and what a step
 * does when the one before it ended at any point. The rule under test throughout: an earlier copy
 * of an image is never deleted before that image was stored as confirmed.
 *
 * A request that ends mid-step is simulated by taking a snapshot of everything stored (options,
 * attachment meta, the lock row, the schedule, every file) at that instant and putting it back
 * after the step has run on.
 *
 * Run: php tests/test-image-existing-run.php
 */
define( 'ABSPATH', sys_get_temp_dir() . '/' );
ini_set( 'error_log', '/dev/null' );

$options = array(); $postmeta = array(); $attached = array(); $mimes = array(); $att_meta = array();
$editor_mimes = array(); $cron = array(); $hooks = array(); $registered = array(); $actions = array();
$http_mode = 'ok'; $http_log = array(); $http_old = array(); $disk_full = false; $refuse_option = false;
$deletions = array(); $backup_count = 0; $editor_shape = null; $editor_pad = 0; $http_fail = array(); $active_plugins = array();
$uploads_base = sys_get_temp_dir() . '/rs-img-existing-' . getmypid();
const URL_BASE = 'https://site.test/wp-content/uploads/';
const RUN      = 'ratesight_img_existing_run';
const STOP     = 'ratesight_img_existing_stop';
const HOOK     = 'ratesight_img_existing_step';
const DIR      = '2026/12/';

class WP_Error {
	private $m;
	public function __construct( $c = '', $m = '' ) { $this->m = $m; }
	public function get_error_message() { return $this->m; }
}
class WP_REST_Server { const READABLE = 'GET'; const CREATABLE = 'POST'; }
class WP_REST_Response { public $data; public $status; public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; } }
class Route_Request {
	private $body;
	public function __construct( array $body = array() ) { $this->body = $body; }
	public function get_json_params() { return $this->body; }
	public function get_body_params() { return array(); }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function fire( string $event, ...$args ): void { global $hooks; if ( isset( $hooks[ $event ] ) ) ( $hooks[ $event ] )( ...$args ); }

/** Every stub that touches stored state calls this: it notes each time a kept copy disappears, and the phase stored then. */
function watch(): void {
	global $uploads_base, $backup_count, $deletions, $options;
	$now = count( glob( $uploads_base . '/ratesight-originals/' . DIR . '*' ) ?: array() );
	if ( $now < $backup_count ) $deletions[] = array( 'phase' => $options[ RUN ]['pending']['phase'] ?? null, 'id' => $options[ RUN ]['pending']['id'] ?? null );
	$backup_count = $now;
}
function get_option( $name, $default = false ) { global $options; watch(); return array_key_exists( $name, $options ) ? $options[ $name ] : $default; }
function update_option( $name, $value, $autoload = null ) {
	global $options, $refuse_option;
	watch();
	if ( $refuse_option && $name === RUN && $refuse_option( $value ) ) return false;
	if ( array_key_exists( $name, $options ) && $options[ $name ] === $value ) return false;
	$options[ $name ] = $value;
	fire( 'option', $name, $value );
	return true;
}
function delete_option( $name ) { global $options; unset( $options[ $name ] ); return true; }
function maybe_unserialize( $v ) { return is_string( $v ) ? unserialize( $v ) : $v; }
function get_site_option( $name, $default = false ) { return $default; }
function is_multisite() { return false; }
function get_bloginfo( $what ) { return '6.7'; }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
// Events handle one image each unless a test asks for the plugin's own budget ($event_budget = null).
$event_budget = array( 'images' => 1 );
function apply_filters( $hook, $value, ...$args ) { global $event_budget; return $hook === 'ratesight_img_existing_event_budget' && $event_budget !== null ? $event_budget + $value : $value; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { global $actions; $actions[ $hook ] = $callback; }
function add_filter( ...$a ) {}
function register_rest_route( $namespace, $path, $definitions ) { global $registered; foreach ( $definitions as $d ) $registered[ $d['methods'] . ' /' . $namespace . $path ] = $d['permission_callback'][1]; }
function wp_generate_password( $length = 12, $special = true, $extra = false ) { if ( $length === 8 ) fire( 'temp' ); if ( ! empty( $GLOBALS['no_temp'] ) && $length === 8 ) return 'none/none'; return substr( bin2hex( random_bytes( $length ) ), 0, $length ); }
function wp_normalize_path( $p ) { return str_replace( '\\', '/', (string) $p ); }
function wp_basename( $p ) { return basename( (string) $p ); }
function trailingslashit( $p ) { return rtrim( (string) $p, '/' ) . '/'; }
function wp_get_upload_dir() { global $uploads_base; return array( 'basedir' => $uploads_base ); }
function wp_mkdir_p( $d ) { global $disk_full; if ( $disk_full ) return false; return is_dir( $d ) || mkdir( $d, 0777, true ); }
function wp_unique_filename( $dir, $name ) { $i = 0; $out = $name; while ( file_exists( $dir . '/' . $out ) ) { $out = ++$i . '-' . $name; } return $out; }
function get_attached_file( $id ) { global $attached; return $attached[ $id ] ?? ''; }
function wp_get_attachment_url( $id ) { global $attached, $uploads_base; return isset( $attached[ $id ] ) ? URL_BASE . substr( $attached[ $id ], strlen( $uploads_base ) + 1 ) : false; }
function get_post_mime_type( $id ) { global $mimes; return $mimes[ $id ] ?? false; }
function get_post_meta( $id, $key, $single = false ) { global $postmeta; watch(); return $postmeta[ $id ][ $key ] ?? ''; }
function update_post_meta( $id, $key, $value ) { global $postmeta; watch(); $postmeta[ $id ][ $key ] = $value; fire( 'meta', $id, $key, $value ); return true; }
function delete_post_meta( $id, $key ) { global $postmeta; watch(); unset( $postmeta[ $id ][ $key ] ); return true; }
function delete_post_meta_by_key( $key ) { global $postmeta; foreach ( $postmeta as $id => $_ ) unset( $postmeta[ $id ][ $key ] ); return true; }
function wp_get_attachment_metadata( $id ) { global $att_meta; return $att_meta[ $id ] ?? array(); }
function wp_update_attachment_metadata( $id, $m ) { global $att_meta; $att_meta[ $id ] = $m; return true; }
function wp_next_scheduled( $hook ) { global $cron; return $cron[ $hook ] ?? false; }
function wp_schedule_single_event( $time, $hook ) { global $cron; $cron[ $hook ] = $time; return true; }
function wp_clear_scheduled_hook( $hook ) { global $cron; unset( $cron[ $hook ] ); return 1; }
function add_query_arg( $key, $value, $url ) { return $url . ( strpos( $url, '?' ) === false ? '?' : '&' ) . $key . '=' . $value; }
function wp_image_editor_supports( $args ) { global $editor_mimes; return ! empty( $editor_mimes[ $args['mime_type'] ] ); }

/** The site answering for its own image addresses: the file on disk, unless the test says otherwise. */
function wp_remote_get( $url, $args = array() ) {
	global $http_mode, $http_log, $http_old, $http_fail, $uploads_base;
	watch();
	$http_log[] = $url;
	fire( 'http', $url );
	$after = strpos( $url, 'rs-check=' ) !== false;
	$plain = strtok( $url, '?' );
	$path  = $uploads_base . '/' . substr( $plain, strlen( URL_BASE ) );
	if ( $http_mode === 'down' || ( $http_mode === 'down_after' && $after ) ) return new WP_Error( 'http', 'refused' );
	// The next answers of the check after the step, one per request; 'ok' and an empty list: the file.
	$fail = $after ? (string) array_shift( $http_fail ) : '';
	if ( $fail === 'timeout' ) return new WP_Error( 'http', 'timed out' );
	if ( $fail === '503' ) return array( 'code' => 503, 'type' => 'text/html', 'body' => 'busy' );
	if ( $fail === 'html' ) return array( 'code' => 200, 'type' => 'text/html', 'body' => '<html></html>' );
	if ( $fail === 'broken' ) return array( 'code' => 200, 'type' => 'image/jpeg', 'body' => 'cut off' );
	if ( $http_mode === 'html' ) return array( 'code' => 200, 'type' => 'text/html; charset=utf-8', 'body' => '<html></html>' );
	if ( ! is_file( $path ) ) return array( 'code' => 404, 'type' => 'text/html', 'body' => '' );
	$body = $http_mode === 'stale' && isset( $http_old[ $plain ] ) ? $http_old[ $plain ] : file_get_contents( $path );
	if ( $http_mode === 'other_size' && $after ) $body = jpg( 7, 7 );
	return array( 'code' => 200, 'type' => (string) getimagesizefromstring( $body )['mime'], 'body' => $body );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_header( $r, $h ) { return $r['type']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

/** A stand-in image editor: it really writes a JPEG (or, from a real PNG, a PNG or WebP) of the size it was asked for. */
class Fake_Editor {
	private $w; private $h; private $from;
	public function __construct( string $path ) { $this->from = $path; $i = getimagesize( $path ); $this->w = $i[0]; $this->h = $i[1]; }
	public function get_size() { return array( 'width' => $this->w, 'height' => $this->h ); }
	public function resize( $mw, $mh, $crop = false ) { $s = min( $mw / $this->w, $mh / $this->h ); $this->w = max( 1, (int) round( $this->w * $s ) ); $this->h = max( 1, (int) round( $this->h * $s ) ); return true; }
	public function rotate( $angle ) { if ( $angle % 180 !== 0 ) { $t = $this->w; $this->w = $this->h; $this->h = $t; } return true; }
	public function flip( $a, $b ) { return true; }
	public function set_quality( $q ) { return true; }
	public function save( $file, $mime ) {
		global $editor_shape, $editor_pad;
		if ( $editor_shape !== null ) { list( $this->w, $this->h ) = $editor_shape; }
		if ( $mime === 'image/png' || $mime === 'image/webp' ) {
			$png = new Imagick( $this->from );
			if ( $png->getImageWidth() !== $this->w ) $png->resizeImage( $this->w, $this->h, Imagick::FILTER_TRIANGLE, 1 );
			if ( $mime === 'image/webp' ) $png->setImageCompressionQuality( (int) Ratesight_Image_Optimizer::filter_quality( 86, $mime ) ); // As WordPress, which asks again when the type changes.
			$png->writeImage( $file );
		} else {
			file_put_contents( $file, jpg( $this->w, $this->h, $editor_pad ) );
		}
		return array( 'path' => $file, 'mime-type' => $mime, 'width' => $this->w, 'height' => $this->h );
	}
}
function wp_get_image_editor( $path ) { fire( 'editor', $path ); return new Fake_Editor( $path ); }

/** Just enough of $wpdb: option rows read directly, the lock row, and the optimizer's candidate queries answered from the stubs. */
class RS_WPDB {
	public $options = 'wp_options'; public $postmeta = 'wp_postmeta'; public $posts = 'wp_posts'; public $rows = array();
	public function prepare( $sql, ...$args ) { return array( $sql, count( $args ) === 1 && is_array( $args[0] ) ? $args[0] : $args ); }
	public function query( $q ) {
		list( $sql, $a ) = $q;
		if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) { if ( isset( $this->rows[ $a[0] ] ) ) return 0; $this->rows[ $a[0] ] = $a[1]; return 1; }
		if ( str_starts_with( $sql, 'UPDATE' ) ) { if ( ( $this->rows[ $a[1] ] ?? null ) === $a[2] ) { $this->rows[ $a[1] ] = $a[0]; return 1; } return 0; }
		if ( str_starts_with( $sql, 'DELETE' ) ) { if ( ( $this->rows[ $a[0] ] ?? null ) === $a[1] ) { unset( $this->rows[ $a[0] ] ); return 1; } return 0; }
		return false;
	}
	private function candidates( array $a, bool $has_limit ): array {
		global $mimes, $postmeta;
		$types = array_slice( $a, 0, 3 );
		$keys  = array_slice( $a, 3, $has_limit ? -1 : null );
		$ids   = array();
		// While PNG photos are compressed further: ..., 'image/png', the keys without the record's, the record's key, a pattern.
		$png   = array_search( 'image/png', $keys, true );
		$other = $png === false ? array() : array_slice( $keys, $png + 1, -2 );
		$keys  = $png === false ? $keys : array_slice( $keys, 0, $png );
		foreach ( $mimes as $id => $mime ) {
			$has   = array_keys( $postmeta[ $id ] ?? array() );
			$again = $png !== false && $mime === 'image/png' && ! array_intersect( $other, $has ) && isset( $postmeta[ $id ]['_rs_img_opt'] ) && ! str_contains( serialize( $postmeta[ $id ]['_rs_img_opt'] ), '"png_step"' );
			if ( in_array( $mime, $types, true ) && ( $again || ! array_intersect( $keys, $has ) ) ) $ids[] = (int) $id;
		}
		sort( $ids );
		return $has_limit ? array_slice( $ids, 0, (int) end( $a ) ) : $ids;
	}
	public function get_col( $q ) { return $this->candidates( $q[1], true ); }
	public function get_var( $q ) {
		if ( str_contains( $q[0], 'COUNT(*)' ) ) return count( $this->candidates( $q[1], false ) );
		if ( str_contains( $q[0], 'COUNT(DISTINCT' ) ) { global $postmeta; return count( array_filter( $postmeta, static fn( $m ) => isset( $m[ $q[1][0] ] ) ) ); }
		if ( isset( $this->rows[ $q[1][0] ] ) ) return $this->rows[ $q[1][0] ];
		// Any other option row, as the database holds it (the runner reads its own two past the cache).
		global $options; watch();
		return array_key_exists( $q[1][0], $options ) ? serialize( $options[ $q[1][0] ] ) : null;
	}
}
$wpdb = new RS_WPDB();

foreach ( array( 'request-auth', 'options', 'installation', 'image-metadata', 'photo-location', 'image-optimizer', 'image-existing-run' ) as $class ) require __DIR__ . "/../includes/class-ratesight-{$class}.php";

$failures = 0; $checks = 0;
function check( string $name, bool $ok ): void { global $failures, $checks; $checks++; if ( ! $ok ) $failures++; echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL; }

// ── Fixtures ─────────────────────────────────────────────────────────────────
/** A minimal JPEG that getimagesize() opens; $pad bytes of comment, optionally a stored rotation. */
function jpg( int $w, int $h, int $pad = 0, int $orientation = 0 ): string {
	$app = '';
	if ( $orientation > 0 ) {
		$tiff = "II*\0" . pack( 'V', 8 ) . pack( 'v', 1 ) . pack( 'vvVvv', 0x0112, 3, 1, $orientation, 0 ) . pack( 'V', 0 );
		$app  = "\xFF\xE1" . pack( 'n', strlen( $tiff ) + 8 ) . "Exif\0\0" . $tiff;
	}
	$com = $pad > 0 ? "\xFF\xFE" . pack( 'n', $pad + 2 ) . str_repeat( 'x', $pad ) : '';
	$sof = "\xFF\xC0" . pack( 'n', 17 ) . "\x08" . pack( 'nn', $h, $w ) . "\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01";
	return "\xFF\xD8" . $app . $com . "\xFF\xDB" . pack( 'n', 3 ) . "\x00" . $sof . "\xFF\xDA" . pack( 'n', 3 ) . "\x00" . "\x11\x22" . "\xFF\xD9";
}
/** An animated PNG header (acTL before IDAT), enough for getimagesize() and the animation check. */
function apng( int $w, int $h ): string {
	$chunk = static fn( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	return "\x89PNG\r\n\x1A\n" . $chunk( 'IHDR', pack( 'NN', $w, $h ) . "\x08\x02\x00\x00\x00" ) . $chunk( 'acTL', pack( 'NN', 2, 0 ) ) . $chunk( 'IDAT', 'x' ) . $chunk( 'IEND', '' );
}
function at( string $name ): string { global $uploads_base; return $uploads_base . '/' . DIR . $name; }
/** One attachment: the full size and (by default) one generated size, each a real file. */
function add_image( int $id, string $name, string $bytes, array $sizes = array( 'thumbnail' => array( 15, 8 ) ), string $mime = 'image/jpeg' ): void {
	global $attached, $mimes, $att_meta;
	file_put_contents( at( $name ), $bytes );
	$info            = getimagesize( at( $name ) );
	$attached[ $id ] = at( $name );
	$mimes[ $id ]    = $mime;
	$meta            = array( 'file' => DIR . $name, 'width' => $info[0], 'height' => $info[1], 'sizes' => array() );
	foreach ( $sizes as $size => $dims ) {
		$file = pathinfo( $name, PATHINFO_FILENAME ) . "-{$dims[0]}x{$dims[1]}." . pathinfo( $name, PATHINFO_EXTENSION );
		file_put_contents( at( $file ), $mime === 'image/png' ? apng( $dims[0], $dims[1] ) : jpg( $dims[0], $dims[1], 40 ) );
		$meta['sizes'][ $size ] = array( 'file' => $file, 'width' => $dims[0], 'height' => $dims[1], 'mime-type' => $mime );
	}
	$att_meta[ $id ] = $meta;
}
function files_of( string $dir ): array {
	$out = array();
	if ( ! is_dir( $dir ) ) return $out;
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) $out[ $f->getPathname() ] = file_get_contents( $f->getPathname() );
	ksort( $out );
	return $out;
}
function wipe_files(): void { global $uploads_base; foreach ( array_keys( files_of( $uploads_base ) ) as $f ) unlink( $f ); @mkdir( $uploads_base . '/' . DIR, 0777, true ); clearstatcache(); }
function reset_site( bool $editor = false ): void {
	global $options, $postmeta, $attached, $mimes, $att_meta, $editor_mimes, $cron, $hooks, $http_mode, $http_log, $http_old, $disk_full, $refuse_option, $deletions, $backup_count, $editor_shape, $editor_pad, $http_fail, $wpdb;
	$options = array( 'ratesight_img_opt_enabled' => 1, 'ratesight_img_geo_lat' => '40.0', 'ratesight_img_geo_lng' => '-111.0' );
	$postmeta = $attached = $mimes = $att_meta = $cron = $hooks = $http_log = $http_old = $deletions = array();
	$http_mode = 'ok'; $disk_full = false; $refuse_option = false; $backup_count = 0; $editor_shape = null; $editor_pad = 0; $http_fail = array(); $wpdb->rows = array();
	$editor_mimes = $editor ? array( 'image/jpeg' => true ) : array();
	$p = new ReflectionProperty( 'Ratesight_Image_Optimizer', 'supports' ); if ( PHP_VERSION_ID < 80100 ) $p->setAccessible( true ); $p->setValue( null, array() );
	wipe_files();
}
function snap(): array { global $options, $postmeta, $att_meta, $wpdb, $cron, $uploads_base; return array( $options, $postmeta, $att_meta, $wpdb->rows, $cron, files_of( $uploads_base ) ); }
/** Put a snapshot back: the state a request that ended at that instant leaves behind. */
function put_back( array $s ): void {
	global $options, $postmeta, $att_meta, $wpdb, $cron, $hooks, $backup_count;
	wipe_files();
	list( $options, $postmeta, $att_meta, $wpdb->rows, $cron, $files ) = $s;
	foreach ( $files as $path => $bytes ) { @mkdir( dirname( $path ), 0777, true ); file_put_contents( $path, $bytes ); }
	$hooks = array(); $backup_count = count( backups() );
	clearstatcache();
}
function backups(): array { global $uploads_base; return glob( $uploads_base . '/ratesight-originals/' . DIR . '*' ) ?: array(); }
function post( string $action, array $extra = array() ) { return Ratesight_Image_Existing_Run::handle_post( new Route_Request( array( 'contract' => 'ratesight-image-existing-v1', 'action' => $action ) + $extra ) ); }
function status(): array { return Ratesight_Image_Existing_Run::handle_get( new Route_Request() )->data; }
/** What WP-Cron does: take the event off the schedule, then run it. */
function step(): void { global $cron; unset( $cron[ HOOK ] ); Ratesight_Image_Existing_Run::run_step(); }
function run_all( int $max = 40 ): int { global $cron; $n = 0; while ( isset( $cron[ HOOK ] ) && $n < $max ) { step(); $n++; } return $n; }
function expire_lock(): void { global $wpdb; if ( isset( $wpdb->rows['ratesight_img_opt_lock'] ) ) $wpdb->rows['ratesight_img_opt_lock'] = ( time() - 5 ) . ':gone'; }
function clean( string $bytes ): string { return Ratesight_Image_Metadata::rewrite_bytes( $bytes, null ); }
function pending() { global $options; return $options[ RUN ]['pending'] ?? null; }
/** Time passes: the step that noted the image in progress has shown no activity for longer than the hold. */
function age_pending(): void { global $options; if ( isset( $options[ RUN ]['pending'] ) ) $options[ RUN ]['pending']['active_at'] = time() - Ratesight_Image_Existing_Run::STEP_HOLD - 1; }
const SHAPE = array( 'ok', 'contract', 'state', 'reason', 'stalled', 'startedAt', 'lastStepAt', 'remaining', 'done', 'skipped', 'failedId' );
$src = file_get_contents( __DIR__ . '/../includes/class-ratesight-image-existing-run.php' );
$opt = file_get_contents( __DIR__ . '/../includes/class-ratesight-image-optimizer.php' );

// ── Wiring ───────────────────────────────────────────────────────────────────
reset_site();
Ratesight_Image_Existing_Run::register();
Ratesight_Image_Existing_Run::register_routes();
$policies  = Ratesight_Request_Auth::ROUTE_POLICIES;
$read_file = static fn( string $path ): string => (string) file_get_contents( __DIR__ . '/../' . $path );
check( 'route policy: GET is a signed read, POST a signed mutation', ( $policies['GET /ratesight/v1/image-optimization/existing'] ?? '' ) === 'signed_read' && ( $policies['POST /ratesight/v1/image-optimization/existing'] ?? '' ) === 'signed_mutation' );
check( 'registered callbacks match the policy', $registered === array( 'GET /ratesight/v1/image-optimization/existing' => 'authorize_read', 'POST /ratesight/v1/image-optimization/existing' => 'authorize_mutation' ) );
check( 'wired: include list, hooks, rest_api_init, capability, route ownership', str_contains( $read_file( 'ratesight.php' ), "'includes/class-ratesight-image-existing-run.php'," ) && str_contains( $read_file( 'includes/class-ratesight.php' ), 'Ratesight_Image_Existing_Run::register();' ) && str_contains( $read_file( 'includes/class-ratesight.php' ), "array( 'Ratesight_Image_Existing_Run', 'register_routes' )" ) && (bool) preg_match( "/'image_existing_run'\s+=> true,/", $read_file( 'includes/class-ratesight-webhook-handler.php' ) ) && str_contains( $read_file( 'includes/class-ratesight-connection-ownership.php' ), "'/image-optimization/existing' => array( 'GET', 'POST' )," ) );
check( 'the step runs on its own WP-Cron hook', ( $actions[ HOOK ] ?? null ) === array( 'Ratesight_Image_Existing_Run', 'run_step' ) );
$inventory = Ratesight_Installation::shared_state_inventory();
check( 'uninstall list: both options, the skip marker and the hook; deactivation clears the hook', in_array( RUN, $inventory['options'], true ) && in_array( STOP, $inventory['options'], true ) && in_array( '_rs_img_existing_skip', $inventory['postMeta'], true ) && in_array( HOOK, $inventory['cronHooks'], true ) && str_contains( $read_file( 'includes/class-ratesight-deactivator.php' ), "wp_clear_scheduled_hook( 'ratesight_img_existing_step' );" ) );
check( 'no second image pipeline: the runner calls optimize_existing() and rollback(), and never deletes a file itself', substr_count( $src, 'Ratesight_Image_Optimizer::optimize_existing(' ) === 1 && substr_count( $src, 'Ratesight_Image_Optimizer::rollback(' ) === 1 && ! preg_match( '/\b(unlink|rename|copy|file_put_contents|wp_get_image_editor)\s*\(/', $src ) );
preg_match( '/private static function delete_confirmed\(.*?\n\t\}/s', $src, $dc );
check( 'earlier copies are deleted in one place only, which refuses any phase but "confirmed"', substr_count( $src, 'discard_backups(' ) === 1 && substr_count( $src, 'remove_unused_backups(' ) === 2 && str_contains( $dc[0] ?? '', 'discard_backups(' ) && str_contains( $dc[0] ?? '', "!== 'confirmed' ) {\n\t\t\treturn;" ) && strpos( $dc[0], "!== 'confirmed'" ) < strpos( $dc[0], 'discard_backups(' ) && substr_count( $opt, 'self::discard_backups(' ) === 0 );
check( 'both Images tab actions check the nonce and manage_options first', substr_count( $src, "): void {\n\t\tself::guard();" ) === 2 && str_contains( $src, "check_ajax_referer( Ratesight_Image_Optimizer::NONCE, 'nonce' );" ) && str_contains( $src, "current_user_can( 'manage_options' )" ) && ! str_contains( $src, 'wp_ajax_nopriv' ) );
$mapped = array_merge( Ratesight_Image_Existing_Run::RESULT_SKIP, Ratesight_Image_Existing_Run::RESULT_RESTORE, array( Ratesight_Image_Existing_Run::RESULT_BACKUP ) );
preg_match_all( "/self::fail\( \\\$attachment_id, \\\$out, '([a-z_]+)'/", $opt, $fail_codes );
$all_codes = array_unique( array_merge( $fail_codes[1], array( 'exception', 'too_large', 'low_memory' ) ) );
sort( $all_codes ); sort( $mapped );
check( 'every failure code the optimizer records is mapped, each once: ' . implode( ', ', $all_codes ), $all_codes === $mapped && count( $mapped ) === count( array_unique( $mapped ) ) && str_contains( $opt, "'code' => 'exception'" ) && str_contains( $opt, "return 'too_large';" ) && str_contains( $opt, "return 'low_memory';" ) );
check( 'a server-run WP-Cron is not a reason to refuse: the setting is never read', ! str_contains( $src, 'DISABLE_WP_CRON' ) );

// ── The route: shape and refusals ────────────────────────────────────────────
$get = Ratesight_Image_Existing_Run::handle_get( new Route_Request() );
check( 'GET on a fresh site: the final shape, idle, nothing counted', $get->status === 200 && array_keys( $get->data ) === SHAPE && $get->data === array( 'ok' => true, 'contract' => 'ratesight-image-existing-v1', 'state' => 'idle', 'reason' => null, 'stalled' => false, 'startedAt' => null, 'lastStepAt' => null, 'remaining' => 0, 'done' => 0, 'skipped' => 0, 'failedId' => null ) );
add_image( 1, 'a.jpg', jpg( 24, 12, 60 ) );
$before_options = $options;
foreach ( array( 'no contract' => array( array( 'action' => 'start' ), 'contract' ), 'a wrong contract' => array( array( 'contract' => 'ratesight-image-existing-v2', 'action' => 'start' ), 'contract' ), 'no action' => array( array( 'contract' => 'ratesight-image-existing-v1' ), 'action' ), 'an unknown action' => array( array( 'contract' => 'ratesight-image-existing-v1', 'action' => 'restart' ), 'action' ) ) as $label => $case ) {
	$res = Ratesight_Image_Existing_Run::handle_post( new Route_Request( $case[0] ) );
	check( "400 {$case[1]}_invalid for {$label}: full shape with code and message, nothing written", $res->status === 400 && $res->data['ok'] === false && $res->data['code'] === "rs_image_existing_{$case[1]}_invalid" && is_string( $res->data['message'] ) && array_diff( SHAPE, array_keys( $res->data ) ) === array() && $options === $before_options && $cron === array() );
}
$options['ratesight_img_opt_enabled'] = 0; $before_options = $options;
$res = post( 'start' );
check( '409 switch_off while image optimization is off, nothing written', $res->status === 409 && $res->data['code'] === 'rs_image_existing_switch_off' && $res->data['state'] === 'idle' && $options === $before_options && $cron === array() );
$options['ratesight_img_opt_enabled'] = 1; $options['active_plugins'] = array( 'imagify/imagify.php' ); $before_options = $options;
$res = post( 'start' );
check( '409 other_optimizer while another image optimizer is active, nothing written', $res->status === 409 && $res->data['code'] === 'rs_image_existing_other_optimizer' && str_contains( $res->data['message'], 'Imagify' ) && $options === $before_options && $cron === array() );
unset( $options['active_plugins'] ); $http_mode = 'down'; $before_options = $options;
$res = post( 'start' );
check( '409 address_check_unavailable when the site cannot load one of its own images, nothing written', $res->status === 409 && $res->data['code'] === 'rs_image_existing_address_check_unavailable' && $options === $before_options && $cron === array() && count( $http_log ) === 1 );
$http_mode = 'html'; $res = post( 'start' );
check( '... also when the address answers 200 with something that is not an image', $res->status === 409 && $res->data['code'] === 'rs_image_existing_address_check_unavailable' );
$http_mode = 'ok';
unlink( at( 'a.jpg' ) ); $http_log = array();
$res = post( 'start', array( 'unknown_extra' => 'ignored' ) );
check( 'start: an image whose file is missing is not used for the start check; unknown keys are ignored', $res->status === 200 && $res->data['ok'] === true && $res->data['state'] === 'running' && $http_log === array() && isset( $cron[ HOOK ] ) );

// ── One image per step, the happy path ───────────────────────────────────────
reset_site();
add_image( 1, 'a.jpg', jpg( 24, 12, 60 ) );
add_image( 2, 'b.jpg', jpg( 30, 30, 60 ) );
$originals = files_of( $uploads_base );
$res = post( 'start' );
check( 'start: running, a step is scheduled, nothing optimized yet', $res->data['ok'] === true && $res->data['state'] === 'running' && is_string( $res->data['startedAt'] ) && $res->data['remaining'] === 2 && isset( $cron[ HOOK ] ) && file_get_contents( at( 'a.jpg' ) ) === $originals[ at( 'a.jpg' ) ] );
$again = post( 'start' );
check( 'start while running: ok, no change', $again->data['ok'] === true && $again->data['startedAt'] === $res->data['startedAt'] && $again->data['done'] === 0 );
$http_log = array();
step();
$s = status();
check( 'one step, one image: done 1, the next step about 30 seconds later', $s['state'] === 'running' && $s['done'] === 1 && $s['remaining'] === 1 && is_string( $s['lastStepAt'] ) && abs( $cron[ HOOK ] - time() - 30 ) <= 2 && ! isset( $postmeta[2]['_rs_img_opt'] ) );
check( 'the address is asked for before (full size and one size) and again after, past caches', count( $http_log ) === 4 && $http_log[0] === URL_BASE . DIR . 'a.jpg' && $http_log[1] === URL_BASE . DIR . 'a-15x8.jpg' && str_starts_with( $http_log[2], URL_BASE . DIR . 'a.jpg?rs-check=' ) && str_starts_with( $http_log[3], URL_BASE . DIR . 'a-15x8.jpg?rs-check=' ) );
check( 'the image is optimized in place by the optimizer (cleaned, location written, same names)', $postmeta[1]['_rs_img_opt']['mode'] === 'in_place' && str_contains( file_get_contents( at( 'a.jpg' ) ), 'exif:GPSLatitude=' ) && str_contains( file_get_contents( at( 'a-15x8.jpg' ) ), 'exif:GPSLatitude=' ) );
check( 'its earlier copies are gone, it can no longer be rolled back, and the lock is released', backups() === array() && ! isset( $postmeta[1]['_rs_img_opt']['backups'] ) && ! isset( $postmeta[1]['_rs_img_opt']['prev_meta'] ) && ! isset( $postmeta[1]['_rs_img_opt_rollback'] ) && ! isset( $postmeta[1]['_rs_img_opt_journal'] ) && $wpdb->rows === array() && pending() === null );
check( 'copies were kept for that step although "keep originals" is off in the settings, and the setting is untouched', count( $deletions ) >= 1 && ! isset( $options['ratesight_img_opt_keep_original'] ) );
check( 'every copy that disappeared did so while its image was stored as confirmed', $deletions !== array() && array_unique( array_column( $deletions, 'phase' ) ) === array( 'confirmed' ) && array_unique( array_column( $deletions, 'id' ) ) === array( 1 ) );
run_all();
$s = status();
check( 'the run ends as done once nothing is left, with no further step scheduled', $s['state'] === 'done' && $s['done'] === 2 && $s['remaining'] === 0 && $s['skipped'] === 0 && ! isset( $cron[ HOOK ] ) && backups() === array() );
check( 'no failure marker of the manual tool and no skip marker is left on an optimized image', ! isset( $postmeta[1]['_rs_img_opt_error'] ) && ! isset( $postmeta[2]['_rs_img_opt_error'] ) && ! isset( $postmeta[1]['_rs_img_existing_skip'] ) );

// ── A request that ends mid-step: the next step resumes safely ───────────────
function scene(): array {
	global $uploads_base;
	reset_site();
	add_image( 1, 'a.jpg', jpg( 24, 12, 60 ) );
	add_image( 2, 'b.jpg', jpg( 30, 30, 60 ) );
	$originals = files_of( $uploads_base );
	post( 'start' );
	return $originals;
}
/** Run one step, and return everything as it was stored at the first moment $when says so. */
function step_until( string $event, callable $when ): ?array {
	global $hooks;
	$taken           = null;
	$hooks[ $event ] = static function ( ...$args ) use ( &$taken, $when ) { if ( $taken === null && $when( ...$args ) ) $taken = snap(); };
	step();
	$hooks = array();
	return $taken;
}

// 0. Ended after the image was noted as in progress, before the optimizer started.
$originals = scene();
$crash = step_until( 'option', static fn( $name, $value ) => $name === RUN && ( $value['pending']['phase'] ?? '' ) === 'optimizing' );
put_back( $crash );
check( 'ended before optimizing: noted as "optimizing", no file changed, no copy made', pending()['phase'] === 'optimizing' && pending()['id'] === 1 && file_get_contents( at( 'a.jpg' ) ) === $originals[ at( 'a.jpg' ) ] && backups() === array() );
step();
check( '... the lock of the ended request is respected: the next step changes nothing and tries again later', pending()['phase'] === 'optimizing' && status()['done'] === 0 && isset( $cron[ HOOK ] ) );
expire_lock(); step();
check( '... and so is the hold: a step that may still be at work is left alone, with a next step scheduled', pending()['phase'] === 'optimizing' && status()['done'] === 0 && isset( $cron[ HOOK ] ) && $wpdb->rows === array() );
age_pending(); $deletions = array(); step();
check( '... once the hold has passed the image is simply started again and finished', status()['done'] === 1 && status()['state'] === 'running' && isset( $postmeta[1]['_rs_img_opt'] ) && backups() === array() && array_unique( array_column( $deletions, 'phase' ) ) === array( 'confirmed' ) );

// 1. Ended during optimize: one file replaced, the other not.
$originals = scene();
$crash = step_until( 'meta', static fn( $id, $key, $value ) => $key === '_rs_img_opt_journal' && count( $value['done'] ) === 1 );
put_back( $crash ); expire_lock(); age_pending();
check( 'ended during optimize: a journal, no record, one file already replaced, copies present', isset( $postmeta[1]['_rs_img_opt_journal'] ) && ! isset( $postmeta[1]['_rs_img_opt'] ) && file_get_contents( at( 'a.jpg' ) ) !== $originals[ at( 'a.jpg' ) ] && count( backups() ) === 2 );
step();
$s = status();
check( '... the next step puts the image back and pauses with check_failed and its id', $s['state'] === 'paused' && $s['reason'] === 'check_failed' && $s['failedId'] === 1 && $s['done'] === 0 && ! isset( $cron[ HOOK ] ) && pending() === null );
check( '... every file is byte for byte the copy that was kept, and nothing claims it is optimized', file_get_contents( at( 'a.jpg' ) ) === clean( $originals[ at( 'a.jpg' ) ] ) && file_get_contents( at( 'a-15x8.jpg' ) ) === clean( $originals[ at( 'a-15x8.jpg' ) ] ) && ! isset( $postmeta[1]['_rs_img_opt'] ) && ! isset( $postmeta[1]['_rs_img_opt_journal'] ) );
check( '... the image is marked so this run does not take it again, without the manual tool\'s failure marker', $postmeta[1]['_rs_img_existing_skip'] === 'check_failed' && ! isset( $postmeta[1]['_rs_img_opt_error'] ) );
$res = post( 'start' ); run_all();
check( '... resuming goes on with the next image and never returns to that one', $res->data['state'] === 'running' && status()['state'] === 'done' && status()['done'] === 1 && isset( $postmeta[2]['_rs_img_opt'] ) && ! isset( $postmeta[1]['_rs_img_opt'] ) );

// 2. Ended after optimize returned, before that was noted.
$originals = scene();
$crash = step_until( 'meta', static fn( $id, $key, $value ) => $key === '_rs_img_opt' && $id === 1 );
put_back( $crash ); expire_lock();
check( 'ended after optimize: the record exists, the note still says "optimizing", copies present', pending()['phase'] === 'optimizing' && isset( $postmeta[1]['_rs_img_opt'] ) && count( backups() ) === 2 );
$deletions = array(); $http_log = array(); step();
check( '... the next step confirms it (files and address) and only then deletes the copies', status()['done'] === 1 && status()['state'] === 'running' && backups() === array() && count( $http_log ) === 2 && array_unique( array_column( $deletions, 'phase' ) ) === array( 'confirmed' ) && ! isset( $postmeta[1]['_rs_img_opt_rollback'] ) );
// 2b. The same moment, but the site changed the image before the next step.
put_back( $crash ); expire_lock();
file_put_contents( at( 'a.jpg' ), jpg( 24, 12, 500 ) ); $owner_bytes = file_get_contents( at( 'a.jpg' ) );
step();
$s = status();
check( 'changed on the site since: not restored over, copies kept, paused with check_failed and its id', $s['state'] === 'paused' && $s['reason'] === 'check_failed' && $s['failedId'] === 1 && file_get_contents( at( 'a.jpg' ) ) === $owner_bytes && count( backups() ) === 2 && isset( $postmeta[1]['_rs_img_opt']['backups'] ) && $postmeta[1]['_rs_img_existing_skip'] === 'changed_on_site' && pending() === null );
// 2c. The same moment, but the image now lives at another path.
put_back( $crash ); expire_lock();
copy( at( 'a.jpg' ), at( 'a-edited.jpg' ) ); $attached[1] = at( 'a-edited.jpg' ); $kept = file_get_contents( at( 'a.jpg' ) );
step();
check( 'moved to another file on the site since: the same, nothing restored, copies kept', status()['reason'] === 'check_failed' && file_get_contents( at( 'a.jpg' ) ) === $kept && count( backups() ) === 2 );

// 3. Ended after "optimized" was noted, while the address was being asked for.
$originals = scene();
$crash = step_until( 'http', static fn( $url ) => str_contains( $url, 'rs-check=' ) );
put_back( $crash ); expire_lock();
check( 'ended during the check: noted as "optimized" with the sizes written, copies present', pending()['phase'] === 'optimized' && pending()['written'][ DIR . 'a.jpg' ] === filesize( at( 'a.jpg' ) ) && count( backups() ) === 2 );
$deletions = array(); step();
check( '... the next step runs the check again, then deletes', status()['done'] === 1 && backups() === array() && array_unique( array_column( $deletions, 'phase' ) ) === array( 'confirmed' ) );

// 4. Ended after "confirmed" was stored, before anything was deleted.
$originals = scene();
$crash = step_until( 'option', static fn( $name, $value ) => $name === RUN && ( $value['pending']['phase'] ?? '' ) === 'confirmed' );
put_back( $crash ); expire_lock();
check( 'ended after confirming: stored as "confirmed" BEFORE any copy was deleted', pending()['phase'] === 'confirmed' && count( backups() ) === 2 && count( pending()['backups'] ) === 2 && isset( $postmeta[1]['_rs_img_opt_rollback'] ) );
$http_mode = 'down'; $http_log = array(); $optimized = file_get_contents( at( 'a.jpg' ) ); step();
check( '... the next step only finishes deleting: no second check, no restore', status()['done'] === 1 && status()['state'] === 'running' && backups() === array() && $http_log === array() && file_get_contents( at( 'a.jpg' ) ) === $optimized && ! isset( $postmeta[1]['_rs_img_opt_rollback'] ) && ! isset( $postmeta[1]['_rs_img_opt']['backups'] ) );

// 5. Ended midway through the delete: one copy gone, one left.
put_back( $crash ); expire_lock();
unlink( backups()[0] ); $backup_count = 1; $http_mode = 'down'; $http_log = array();
step();
check( 'ended midway through the delete: the rest is deleted, nothing is checked again or restored', status()['done'] === 1 && backups() === array() && $http_log === array() && file_get_contents( at( 'a.jpg' ) ) === $optimized && pending() === null && isset( $postmeta[1]['_rs_img_opt'] ) );

// "confirmed" could not be stored: nothing is deleted.
$originals = scene();
$refuse_option = static fn( $value ) => ( $value['pending']['phase'] ?? '' ) === 'confirmed';
step();
$refuse_option = false;
check( 'when "confirmed" cannot be stored, no copy is deleted and the run pauses', status()['state'] === 'paused' && status()['reason'] === 'unexpected' && count( backups() ) === 2 && pending()['phase'] === 'optimized' && isset( $postmeta[1]['_rs_img_opt_rollback'] ) );
post( 'start' ); $deletions = array(); step();
check( '... resuming confirms again and then deletes', status()['done'] === 1 && backups() === array() && array_unique( array_column( $deletions, 'phase' ) ) === array( 'confirmed' ) );

// The lock is lost while the address is asked for (a slow request): stop without deleting.
$originals = scene();
$hooks['http'] = static function ( $url ) { if ( str_contains( $url, 'rs-check=' ) ) expire_lock(); };
step(); $hooks = array();
check( 'lock lost during the check: nothing deleted, still "optimized", tried again later', count( backups() ) === 2 && pending()['phase'] === 'optimized' && status()['state'] === 'running' && status()['done'] === 0 && isset( $cron[ HOOK ] ) );
expire_lock(); step();
check( '... and finished by the next step', status()['done'] === 1 && backups() === array() );

// The manual tool holds the lock: the step waits.
$originals = scene();
$held = Ratesight_Image_Optimizer::acquire_lock();
step();
check( 'while the manual tool holds the lock the step does nothing and comes back later', status()['done'] === 0 && pending() === null && isset( $cron[ HOOK ] ) && file_get_contents( at( 'a.jpg' ) ) === $originals[ at( 'a.jpg' ) ] );
Ratesight_Image_Optimizer::release_lock( $held );

// ── A failing check restores and stops ───────────────────────────────────────
$originals = scene(); $http_mode = 'down_after';
step();
$s = status();
check( 'the address fails after optimizing: restored byte for byte as backed up, paused check_failed with the id', $s['state'] === 'paused' && $s['reason'] === 'check_failed' && $s['failedId'] === 1 && file_get_contents( at( 'a.jpg' ) ) === clean( $originals[ at( 'a.jpg' ) ] ) && file_get_contents( at( 'a-15x8.jpg' ) ) === clean( $originals[ at( 'a-15x8.jpg' ) ] ) && ! isset( $postmeta[1]['_rs_img_opt'] ) && ! isset( $cron[ HOOK ] ) && $att_meta[1]['width'] === 24 );
$originals = scene(); $http_mode = 'other_size';
step();
check( 'the address returns an image of some other size: restored, paused check_failed', status()['reason'] === 'check_failed' && file_get_contents( at( 'a.jpg' ) ) === clean( $originals[ at( 'a.jpg' ) ] ) );
reset_site( true ); add_image( 1, 'a.jpg', jpg( 24, 12, 60 ) ); $originals = files_of( $uploads_base ); post( 'start' );
$editor_shape = array( 10, 10 );
step();
check( 'the optimized file has other proportions than before: restored, paused check_failed', status()['reason'] === 'check_failed' && status()['failedId'] === 1 && file_get_contents( at( 'a.jpg' ) ) === clean( $originals[ at( 'a.jpg' ) ] ) && $postmeta[1]['_rs_img_existing_skip'] === 'check_failed' );

// ── An address that does not answer is asked again before the image counts as failed ──
/** One step with these answers; returns what the site log says about it. */
function step_logged(): string {
	global $uploads_base;
	$file = $uploads_base . '-log.txt'; $was = ini_set( 'error_log', $file );
	step();
	ini_set( 'error_log', (string) $was );
	$text = is_file( $file ) ? (string) file_get_contents( $file ) : ''; @unlink( $file );
	return $text;
}
$checks_sent = static function (): int { global $http_log; return count( array_filter( $http_log, static fn( $u ) => str_contains( $u, 'rs-check=' ) ) ); };
foreach ( array( 'timeout' => 'no answer', '503' => 'status 503', 'html' => 'not an image', 'broken' => 'an image that does not open' ) as $kind => $said ) {
	// Once without a usable answer, on either address: the image passes.
	$originals = scene(); $http_log = array(); $http_fail = array( $kind, 'ok', $kind, 'ok' ); $deletions = array();
	$kept_when_asked = array(); $tokens = array();
	$hooks['http'] = static function ( $url ) use ( &$kept_when_asked, &$tokens ) { global $wpdb; if ( str_contains( $url, 'rs-check=' ) ) { $kept_when_asked[] = count( backups() ); $tokens[] = $wpdb->rows['ratesight_img_opt_lock'] ?? ''; } };
	$began = microtime( true ); step(); $hooks = array(); $took = microtime( true ) - $began;
	check( "asked again after: {$said}; both addresses answer the second time, after a pause, and the image is done", $took >= 2 * Ratesight_Image_Existing_Run::ADDRESS_PAUSE - 0.1 && status()['state'] === 'running' && status()['done'] === 1 && $checks_sent() === 4 && backups() === array() && isset( $postmeta[1]['_rs_img_opt'] ) );
	check( '... every copy was there at every request, and went only once the image was stored as confirmed', $kept_when_asked === array( 2, 2, 2, 2 ) && $deletions !== array() && array_unique( array_column( $deletions, 'phase' ) ) === array( 'confirmed' ) );
	check( '... the lock was held throughout, and renewed before each repeated request', ! in_array( '', $tokens, true ) && $tokens[0] !== $tokens[1] && $tokens[1] === $tokens[2] && $tokens[2] !== $tokens[3] );
	// Every time, for the full size or (two of the four) only for the generated size: restored and paused, as before, with the kind in the log.
	$first_ok  = in_array( $kind, array( '503', 'broken' ), true ); $deletions = array();
	$originals = scene(); $http_log = array(); $http_fail = array_merge( $first_ok ? array( 'ok' ) : array(), array_fill( 0, 9, $kind ) ); $said_log = step_logged();
	check( "never a usable answer ({$said}): asked three times, restored byte for byte, paused check_failed, and the log says which", $checks_sent() === ( $first_ok ? 4 : 3 ) && ! in_array( 'confirmed', array_column( $deletions, 'phase' ), true ) && status()['state'] === 'paused' && status()['reason'] === 'check_failed' && status()['failedId'] === 1 && status()['done'] === 0 && file_get_contents( at( 'a.jpg' ) ) === clean( $originals[ at( 'a.jpg' ) ] ) && file_get_contents( at( 'a-15x8.jpg' ) ) === clean( $originals[ at( 'a-15x8.jpg' ) ] ) && ! isset( $postmeta[1]['_rs_img_opt'] ) && str_contains( $said_log, "#1 did not pass: its address ({$said}, try 3 of 3)" ) );
}
$originals = scene(); $http_mode = 'other_size'; $http_log = array(); $said_log = step_logged();
check( 'other dimensions are an answer: failed at once, not asked again, and the log says so', $checks_sent() === 1 && status()['reason'] === 'check_failed' && str_contains( $said_log, 'its address (other dimensions)' ) );
// The lock is lost between two requests.
$originals = scene(); $http_log = array(); $http_fail = array( 'timeout' ); $deletions = array();
$hooks['http'] = static function ( $url ) { if ( str_contains( $url, 'rs-check=' ) ) expire_lock(); };
step(); $hooks = array();
check( 'lock lost before an address is asked again: not asked, nothing deleted or restored, still "optimized", tried again later', $checks_sent() === 1 && $deletions === array() && count( backups() ) === 2 && pending()['phase'] === 'optimized' && status()['state'] === 'running' && status()['done'] === 0 && isset( $postmeta[1]['_rs_img_opt'] ) && isset( $cron[ HOOK ] ) );
expire_lock(); step();
check( '... and finished by the next step', status()['done'] === 1 && backups() === array() );
// The request ends between two tries.
$originals = scene(); $http_fail = array( 'timeout' ); $asked = 0;
$crash = step_until( 'http', static function ( $url ) use ( &$asked ) { return str_contains( $url, 'rs-check=' ) && ++$asked === 2; } );
put_back( $crash ); expire_lock();
check( 'ended while an address is asked again: still "optimized", every copy there', pending()['phase'] === 'optimized' && count( backups() ) === 2 );
$deletions = array(); step();
check( '... the next step checks again, then deletes', status()['done'] === 1 && backups() === array() && array_unique( array_column( $deletions, 'phase' ) ) === array( 'confirmed' ) );
// The time limit of the check.
$after_check = new ReflectionMethod( 'Ratesight_Image_Existing_Run', 'addresses_after' ); if ( PHP_VERSION_ID < 80100 ) $after_check->setAccessible( true );
$originals = scene(); $http_log = array(); $http_fail = array( 'timeout' ); $held = Ratesight_Image_Optimizer::acquire_lock();
$said_log = $after_check->invokeArgs( null, array( array( array( 'url' => URL_BASE . DIR . 'a.jpg', 'relative' => DIR . 'a.jpg' ) ), array(), &$held, microtime( true ) + 1 ) );
check( 'no time left for another try: not asked again', $said_log === 'no answer, try 1 of 3' && $checks_sent() === 1 );
$run_class = 'Ratesight_Image_Existing_Run'; $one_request = 3 * $run_class::ADDRESS_TIMEOUT; // Two redirections.
check( 'the longest check of two addresses, and the longest time between two renewals, stay under the lock time', str_contains( $src, "'redirection'         => 2," ) && str_contains( $src, 'microtime( true ) + self::ADDRESS_SECONDS );' ) && $run_class::ADDRESS_SECONDS + 2 * $one_request === 78 && 2 * $one_request + $run_class::ADDRESS_PAUSE === 50 && 78 < Ratesight_Image_Optimizer::LOCK_TTL );

// The restore itself fails: the copies are kept.
$originals = scene(); $http_mode = 'down_after';
$hooks['http'] = static function ( $url ) { if ( str_contains( $url, 'rs-check=' ) ) { foreach ( backups() as $i => $b ) if ( $i === 0 ) rename( $b, $b . '.moved' ); } };
step(); $hooks = array();
$s = status();
check( 'a copy is gone, so the restore cannot work: paused restore_failed with the id, the remaining copy and the record kept', $s['state'] === 'paused' && $s['reason'] === 'restore_failed' && $s['failedId'] === 1 && count( glob( $uploads_base . '/ratesight-originals/' . DIR . '*' ) ) === 2 && isset( $postmeta[1]['_rs_img_opt']['backups'] ) );
check( '... the run does not stay stuck on it: the image is left and marked, nothing in progress', pending() === null && $postmeta[1]['_rs_img_existing_skip'] === 'restore_failed' );
$http_mode = 'ok'; $res = post( 'start' ); run_all();
check( '... resuming goes on with the next image and ends as done', $res->data['state'] === 'running' && status()['state'] === 'done' && status()['done'] === 1 && isset( $postmeta[2]['_rs_img_opt'] ) && count( glob( $uploads_base . '/ratesight-originals/' . DIR . '*' ) ) === 2 );

// ── A cache still serving the earlier file ───────────────────────────────────
reset_site( true ); $options['ratesight_img_opt_max_edge'] = 320;
add_image( 1, 'wide.jpg', jpg( 640, 320, 60 ) );
$http_old = array( URL_BASE . DIR . 'wide.jpg' => file_get_contents( at( 'wide.jpg' ) ) );
post( 'start' ); $http_mode = 'stale';
step();
$s = status();
check( 'resized on disk, the address still returns the earlier dimensions: paused cache_stale, nothing deleted, not restored', $s['state'] === 'paused' && $s['reason'] === 'cache_stale' && getimagesize( at( 'wide.jpg' ) )[0] === 320 && count( backups() ) === 2 && pending()['phase'] === 'optimized' && isset( $postmeta[1]['_rs_img_opt'] ) );
post( 'start' ); step();
check( '... resuming while the cache is still stale pauses again, still nothing deleted', status()['reason'] === 'cache_stale' && count( backups() ) === 2 );
$http_mode = 'ok'; post( 'start' ); $deletions = array(); step();
check( '... once the address returns the new file the check passes and the copies are deleted', status()['done'] === 1 && backups() === array() && $postmeta[1]['_rs_img_opt']['resized'] === true && array_unique( array_column( $deletions, 'phase' ) ) === array( 'confirmed' ) );
check( 'a resized full size is within the limit and keeps its proportions', getimagesize( at( 'wide.jpg' ) )[0] === 320 && getimagesize( at( 'wide.jpg' ) )[1] === 160 );

// ── A resized file is kept only when it is smaller ──────────────────────────
reset_site( true ); $options['ratesight_img_opt_max_edge'] = 320; $editor_pad = 900;
add_image( 1, 'grows.jpg', jpg( 640, 320, 60 ) ); $originals = files_of( $uploads_base );
post( 'start' ); step();
check( 'resized but larger than before: the file stays at its own dimensions (only its metadata is written), and the image passes', status()['done'] === 1 && status()['state'] === 'running' && backups() === array() && getimagesize( at( 'grows.jpg' ) )[0] === 640 && getimagesize( at( 'grows.jpg' ) )[1] === 320 && clean( file_get_contents( at( 'grows.jpg' ) ) ) === clean( $originals[ at( 'grows.jpg' ) ] ) && str_contains( file_get_contents( at( 'grows.jpg' ) ), 'exif:GPSLatitude=' ) );
check( '... the record does not say it was resized, and WordPress has the dimensions and size of the file on disk', $postmeta[1]['_rs_img_opt']['resized'] === false && $att_meta[1]['width'] === 640 && $att_meta[1]['height'] === 320 && $att_meta[1]['filesize'] === filesize( at( 'grows.jpg' ) ) );
check( '... and no encoded file is left behind', count( glob( $uploads_base . '/' . DIR . '*' ) ) === 2 );
$same = strlen( jpg( 320, 160, 60 ) );
reset_site( true ); $options['ratesight_img_opt_max_edge'] = 320; $editor_pad = 60;
add_image( 1, 'same.jpg', jpg( 640, 320, 60 ) ); $same_before = filesize( at( 'same.jpg' ) ); post( 'start' ); step();
check( 'resized and exactly as large: the file stays as well', $same === $same_before && getimagesize( at( 'same.jpg' ) )[0] === 640 && $postmeta[1]['_rs_img_opt']['resized'] === false && status()['done'] === 1 );
reset_site( true ); $options['ratesight_img_opt_max_edge'] = 320; $editor_pad = 900;
add_image( 1, 'turned.jpg', jpg( 640, 320, 60, 6 ) ); post( 'start' ); step();
check( 'a stored rotation is still applied when the result is larger, resized along with it, and the record says so', status()['done'] === 1 && getimagesize( at( 'turned.jpg' ) )[0] === 160 && getimagesize( at( 'turned.jpg' ) )[1] === 320 && $postmeta[1]['_rs_img_opt']['resized'] === true && $att_meta[1]['width'] === 160 && $att_meta[1]['height'] === 320 );

// ── Images that must pass or be skipped, never pause the run ─────────────────
reset_site( true ); $options['ratesight_img_opt_max_edge'] = 320;
add_image( 1, 'turned.jpg', jpg( 40, 20, 60, 6 ) );                                 // A stored rotation: the sides swap.
add_image( 2, 'anim.png', apng( 900, 30 ), array( 'thumbnail' => array( 90, 3 ) ), 'image/png' ); // Animated, over the limit: never re-encoded.
add_image( 3, 'scaled.jpg', jpg( 300, 200, 60 ) );                                  // WordPress kept a pre-scaling original, over the limit.
file_put_contents( at( 'scaled-original.jpg' ), jpg( 900, 600, 60 ) ); $att_meta[3]['original_image'] = 'scaled-original.jpg';
add_image( 4, 'oldmeta.jpg', jpg( 24, 12, 60 ) );                                   // Stored metadata that no longer matches the files.
$att_meta[4]['width'] = 4000; $att_meta[4]['height'] = 3000; $att_meta[4]['sizes']['medium'] = array( 'file' => 'oldmeta-300x150.jpg', 'width' => 300, 'height' => 150, 'mime-type' => 'image/jpeg' );
add_image( 5, 'gone.jpg', jpg( 24, 12 ) ); unlink( at( 'gone.jpg' ) );              // File missing.
add_image( 6, 'wrong.jpg', apng( 20, 20 ), array() );                               // Stored as JPEG, holds a PNG.
add_image( 7, 'phone.jpg', jpg( 300, 200, 60 ) );                                   // Its kept original is a type that cannot be cleaned, so no copy of it can be kept.
file_put_contents( at( 'phone-original.heic' ), 'a type that cannot be cleaned' ); $att_meta[7]['original_image'] = 'phone-original.heic';
add_image( 8, 'last.jpg', jpg( 24, 12, 60 ) );
$phone = files_of( $uploads_base );
post( 'start' ); $http_log = array(); $steps = run_all();
$s = status();
check( 'rotated, animated, kept-original and old-metadata images do not pause the run', $s['state'] === 'done' && $s['reason'] === null && $s['failedId'] === null && $s['done'] === 5 && $s['skipped'] === 3 && $s['remaining'] === 0 );
check( 'rotated: sides swapped by the optimizer, accepted because the file had a stored rotation', getimagesize( at( 'turned.jpg' ) )[0] === 20 && getimagesize( at( 'turned.jpg' ) )[1] === 40 && isset( $postmeta[1]['_rs_img_opt'] ) );
check( 'animated: not re-encoded, so not held to the long-edge limit', getimagesize( at( 'anim.png' ) )[0] === 900 && isset( $postmeta[2]['_rs_img_opt'] ) && in_array( 'animated', array( Ratesight_Image_Optimizer::is_animated( at( 'anim.png' ), 'image/png' ) ? 'animated' : '' ), true ) );
check( 'kept original: only cleaned, never resized, and the image passes', getimagesize( at( 'scaled-original.jpg' ) )[0] === 900 && str_contains( file_get_contents( at( 'scaled-original.jpg' ) ), 'exif:GPSLatitude=' ) && isset( $postmeta[3]['_rs_img_opt'] ) );
check( 'an image with a file no copy can be kept of is skipped untouched; it does not pause the run as a full disk would', $postmeta[7]['_rs_img_existing_skip'] === 'copy_not_possible' && file_get_contents( at( 'phone.jpg' ) ) === $phone[ at( 'phone.jpg' ) ] && file_get_contents( at( 'phone-original.heic' ) ) === $phone[ at( 'phone-original.heic' ) ] && ! isset( $postmeta[7]['_rs_img_opt_error'] ) );
check( 'old metadata: compared with the files as they were, not with the stored numbers', isset( $postmeta[4]['_rs_img_opt'] ) && $att_meta[4]['width'] === 24 );
check( 'a missing file is skipped from the files alone: its own marker, no address asked for, no failure marker', $postmeta[5]['_rs_img_existing_skip'] === 'missing_file' && ! isset( $postmeta[5]['_rs_img_opt_error'] ) && ! array_filter( $http_log, static fn( $u ) => str_contains( $u, 'gone' ) ) );
check( 'a file that is not the stored type is skipped and not touched', $postmeta[6]['_rs_img_existing_skip'] === 'type_mismatch' && file_get_contents( at( 'wrong.jpg' ) ) === apng( 20, 20 ) && ! array_filter( $http_log, static fn( $u ) => str_contains( $u, 'wrong' ) ) );
check( 'skips from the files alone do not each cost a 30-second step', $steps <= 6 && backups() === array() );
$res = post( 'start' );
check( 'a new start after a finished run clears this run\'s markers, so skipped images are looked at again', $res->data['state'] === 'running' && $res->data['done'] === 0 && $res->data['skipped'] === 0 && ! isset( $postmeta[5]['_rs_img_existing_skip'] ) && $res->data['remaining'] === 3 );

// ── Copies that belong to the manual tool and to new uploads ─────────────────
reset_site();
add_image( 1, 'manual.jpg', jpg( 24, 12, 60 ) );
Ratesight_Image_Optimizer::optimize_existing( 1, array( 'keep_original' => true ) + Ratesight_Image_Optimizer::settings() );
add_image( 2, 'halfway.jpg', jpg( 24, 12, 60 ) );
@mkdir( $uploads_base . '/ratesight-originals/' . DIR, 0777, true );
file_put_contents( $uploads_base . '/ratesight-originals/' . DIR . 'halfway.jpg', clean( jpg( 24, 12, 60 ) ) );
$postmeta[2] = array( '_rs_img_opt_journal' => array( 'attempts' => 1, 'backups' => array( DIR . 'halfway.jpg' => 'ratesight-originals/' . DIR . 'halfway.jpg' ), 'prev_meta' => $att_meta[2], 'done' => array(), 'current' => DIR . 'halfway.jpg' ), '_rs_img_opt_rollback' => 1 );
add_image( 3, 'upload.jpg', jpg( 24, 12, 60 ), array() );
file_put_contents( $uploads_base . '/ratesight-originals/' . DIR . 'upload.jpg', clean( jpg( 24, 12, 60 ) ) );
$postmeta[3] = array( '_rs_img_opt' => array( 'mode' => 'upload', 'backups' => array( DIR . 'upload.jpg' => 'ratesight-originals/' . DIR . 'upload.jpg' ) ) );
add_image( 4, 'failed.jpg', jpg( 24, 12, 60 ) ); $postmeta[4] = array( '_rs_img_opt_error' => array( 'code' => 'too_large', 'message' => 'x', 'at' => 1 ) );
add_image( 5, 'ours.jpg', jpg( 24, 12, 60 ) );
$theirs = array(); foreach ( backups() as $b ) $theirs[ $b ] = file_get_contents( $b );
$meta_before = array( $postmeta[1], $postmeta[2], $postmeta[3], $postmeta[4] ); $half_before = file_get_contents( at( 'halfway.jpg' ) );
post( 'start' ); run_all();
$left = array(); foreach ( backups() as $b ) $left[ $b ] = file_get_contents( $b );
check( 'after a full run the copies of the manual tool, of an unfinished manual run and of a new upload are all untouched', status()['state'] === 'done' && status()['done'] === 1 && count( $theirs ) === 4 && $left === $theirs );
check( '... and so are those images, their records and their failure marker; only the one image was taken', array( $postmeta[1], $postmeta[2], $postmeta[3], $postmeta[4] ) === $meta_before && file_get_contents( at( 'halfway.jpg' ) ) === $half_before && $postmeta[1]['_rs_img_opt_rollback'] === 1 && isset( $postmeta[5]['_rs_img_opt'] ) && ! isset( $postmeta[5]['_rs_img_opt']['backups'] ) );
check( 'the manual tool can still roll its own image back afterwards', Ratesight_Image_Optimizer::rollback( 1 )['status'] === 'restored' );

// ── A full disk pauses once and marks no image ───────────────────────────────
$originals = scene(); $disk_full = true;
step();
$s = status();
check( 'no copy can be made: paused backup_failed, once', $s['state'] === 'paused' && $s['reason'] === 'backup_failed' && $s['done'] === 0 && $s['skipped'] === 0 && ! isset( $cron[ HOOK ] ) );
check( '... no image is marked failed or skipped, nothing is changed, both are still to do', ! isset( $postmeta[1]['_rs_img_opt_error'] ) && ! isset( $postmeta[1]['_rs_img_existing_skip'] ) && ! isset( $postmeta[1]['_rs_img_opt_journal'] ) && pending() === null && $s['remaining'] === 2 && file_get_contents( at( 'a.jpg' ) ) === $originals[ at( 'a.jpg' ) ] && Ratesight_Image_Optimizer::status_counts()['failed'] === 0 );
$disk_full = false; post( 'start' ); run_all();
check( '... with room again, resuming optimizes every image', status()['state'] === 'done' && status()['done'] === 2 );

// ── Stop conditions and the address check before an image ────────────────────
$originals = scene(); $options['ratesight_img_opt_enabled'] = 0;
step();
check( 'image optimization switched off mid-run: paused switch_off before anything is written', status()['reason'] === 'switch_off' && file_get_contents( at( 'a.jpg' ) ) === $originals[ at( 'a.jpg' ) ] && backups() === array() && ! isset( $cron[ HOOK ] ) );
$originals = scene(); $options['active_plugins'] = array( 'wp-smush/wp-smush.php' );
step();
check( 'another optimizer activated mid-run: paused other_optimizer before anything is written', status()['reason'] === 'other_optimizer' && file_get_contents( at( 'a.jpg' ) ) === $originals[ at( 'a.jpg' ) ] && backups() === array() );
reset_site();
foreach ( array( 1 => 'a', 2 => 'b', 3 => 'c', 4 => 'd' ) as $id => $n ) add_image( $id, "{$n}.jpg", jpg( 24, 12, 60 ) );
$originals = files_of( $uploads_base ); post( 'start' );
unlink( at( 'a-15x8.jpg' ) ); // Its size no longer exists: nothing to ask for but the full size.
$hooks['http'] = static function ( $url ) { global $http_mode; $http_mode = str_contains( $url, 'b.jpg' ) ? 'down' : 'ok'; };
step(); step();
check( 'an address that does not answer before the step: the image is not touched and counted skipped; the run goes on', status()['state'] === 'running' && status()['done'] === 1 && status()['skipped'] === 1 && $postmeta[2]['_rs_img_existing_skip'] === 'address_check' && file_get_contents( at( 'b.jpg' ) ) === $originals[ at( 'b.jpg' ) ] && ! isset( $postmeta[2]['_rs_img_opt'] ) );
step();
check( '... a later image that answers resets the count', status()['done'] === 2 && $options[ RUN ]['address_fails'] === array() );
reset_site();
foreach ( array( 1 => 'a', 2 => 'b', 3 => 'c', 4 => 'd' ) as $id => $n ) add_image( $id, "{$n}.jpg", jpg( 24, 12, 60 ) );
$originals = files_of( $uploads_base ); post( 'start' ); $http_mode = 'down';
step(); step();
check( 'two in a row: still running', status()['state'] === 'running' && status()['skipped'] === 2 );
step();
$s = status();
check( 'three in a row: paused address_check_unavailable; no image was touched and none stays marked', $s['state'] === 'paused' && $s['reason'] === 'address_check_unavailable' && $s['skipped'] === 0 && $s['remaining'] === 4 && files_of( $uploads_base ) === $originals && ! isset( $postmeta[1]['_rs_img_existing_skip'] ) && ! isset( $postmeta[3]['_rs_img_existing_skip'] ) );
$res = post( 'start' );
check( '... resuming is refused while the site still cannot load its own images', $res->status === 409 && $res->data['code'] === 'rs_image_existing_address_check_unavailable' && $res->data['state'] === 'paused' );
$http_mode = 'ok'; $res = post( 'start' ); run_all();
check( '... and works once it can: start when paused resumes, counters kept', $res->data['state'] === 'running' && status()['state'] === 'done' && status()['done'] === 4 );

// ── Stop: from the dashboard, and on the site ────────────────────────────────
$originals = scene();
$res = post( 'stop' );
check( 'stop from the dashboard: never refused, idle at once when no image is in progress, no step left', $res->status === 200 && $res->data['ok'] === true && $res->data['state'] === 'idle' && ! isset( $cron[ HOOK ] ) && file_get_contents( at( 'a.jpg' ) ) === $originals[ at( 'a.jpg' ) ] );
check( 'stop again, and stop on a site that never ran: still ok', post( 'stop' )->data['ok'] === true && post( 'stop' )->data['state'] === 'idle' );
$res = post( 'start' );
check( 'a dashboard stop can be started again from the dashboard', $res->data['ok'] === true && $res->data['state'] === 'running' && ! isset( $options[ STOP ] ) );
// A stop that arrives while an image is in progress takes effect after that image.
$hooks['http'] = static function ( $url ) { if ( str_contains( $url, 'rs-check=' ) ) Ratesight_Image_Existing_Run::stop( 'dashboard' ); };
step(); $hooks = array();
check( 'stop during an image: that image is finished (confirmed, copies deleted), then idle', status()['state'] === 'idle' && status()['done'] === 1 && backups() === array() && pending() === null && ! isset( $cron[ HOOK ] ) && ! isset( $postmeta[2]['_rs_img_opt'] ) );
// A stop while an image is left in progress by an ended request: one last step finishes it.
$originals = scene();
$crash = step_until( 'http', static fn( $url ) => str_contains( $url, 'rs-check=' ) );
put_back( $crash ); expire_lock(); unset( $cron[ HOOK ] );
$res = post( 'stop' );
check( 'stop with an image left in progress: still running, one last step is scheduled', $res->data['ok'] === true && $res->data['state'] === 'running' && isset( $cron[ HOOK ] ) && count( backups() ) === 2 );
step();
check( '... that step finishes the image, then the run is idle and the event is cleared', status()['state'] === 'idle' && status()['done'] === 1 && backups() === array() && ! isset( $cron[ HOOK ] ) && ! isset( $postmeta[2]['_rs_img_opt'] ) );
// On the site: an owner stop.
$originals = scene();
Ratesight_Image_Existing_Run::stop( 'site' );
check( 'stop on the site: idle, recorded as the site\'s', status()['state'] === 'idle' && $options[ STOP ]['by'] === 'site' && ! isset( $cron[ HOOK ] ) );
$before_options = $options; $res = post( 'start' );
check( 'an owner stop cannot be started again from the dashboard: 409 owner_stopped, nothing written', $res->status === 409 && $res->data['code'] === 'rs_image_existing_owner_stopped' && $res->data['state'] === 'idle' && $options === $before_options && ! isset( $cron[ HOOK ] ) );
post( 'stop' );
check( 'a dashboard stop does not replace the owner\'s stop', $options[ STOP ]['by'] === 'site' && post( 'start' )->status === 409 );
Ratesight_Image_Existing_Run::allow();
$res = post( 'start' );
check( 'once the site allows it again, the dashboard can start it', ! isset( $before_options[ STOP ]['x'] ) && $res->status === 200 && $res->data['state'] === 'running' );
$options[ STOP ] = array( 'by' => 'dashboard', 'at' => '2026-01-01T00:00:00Z' ); Ratesight_Image_Existing_Run::allow();
check( 'allowing on the site only lifts the site\'s own stop', isset( $options[ STOP ] ) );
// An owner stop of a paused run.
$originals = scene(); $options['ratesight_img_opt_enabled'] = 0; step(); $options['ratesight_img_opt_enabled'] = 1;
Ratesight_Image_Existing_Run::stop( 'site' );
check( 'an owner stop of a paused run with no image in progress: idle, and it cannot be started from the dashboard', status()['state'] === 'idle' && status()['reason'] === null && post( 'start' )->data['code'] === 'rs_image_existing_owner_stopped' );
$originals = scene(); $options['ratesight_img_opt_enabled'] = 0; step(); $options['ratesight_img_opt_enabled'] = 1;
$res = post( 'stop' );
check( 'stop from the dashboard on a paused run with no image in progress reads back idle', $res->data['ok'] === true && $res->data['state'] === 'idle' && $res->data['reason'] === null && status()['state'] === 'idle' && ! isset( $cron[ HOOK ] ) );
check( '... and it can be started again from the dashboard', post( 'start' )->data['state'] === 'running' );
reset_site( true ); $options['ratesight_img_opt_max_edge'] = 320; add_image( 1, 'wide.jpg', jpg( 640, 320, 60 ) );
$http_old = array( URL_BASE . DIR . 'wide.jpg' => file_get_contents( at( 'wide.jpg' ) ) ); post( 'start' ); $http_mode = 'stale'; step();
$res = post( 'stop' );
check( 'stop on a paused run that still has an image in progress: it stays paused, the image and its copies stay', $res->data['ok'] === true && $res->data['state'] === 'paused' && pending()['phase'] === 'optimized' && count( backups() ) === 2 );

// ── Two steps at once: the lock runs out while a step is still optimizing ────
$originals = scene(); $second = null;
$hooks['meta'] = static function ( $id, $key, $value ) use ( &$second ) {
	if ( $key !== '_rs_img_opt_journal' || count( $value['done'] ) !== 1 || $second !== null ) return;
	expire_lock();                                   // The first step has been slow: its lock ran out.
	Ratesight_Image_Existing_Run::run_step();        // A second step starts while the first is still at work.
	$second = array( 'backups' => count( backups() ), 'journal' => isset( $GLOBALS['postmeta'][1]['_rs_img_opt_journal'] ), 'phase' => pending()['phase'] ?? null, 'state' => status()['state'] );
};
step(); $hooks = array();
check( 'the second step leaves an image alone that was active moments ago: no restore, no copy deleted', $second === array( 'backups' => 2, 'journal' => true, 'phase' => 'optimizing', 'state' => 'running' ) );
check( 'the first step, its lock gone, replaces no further file and stores nothing more', file_get_contents( at( 'a-15x8.jpg' ) ) === $originals[ at( 'a-15x8.jpg' ) ] && count( backups() ) === 2 && pending()['phase'] === 'optimizing' && ! isset( $postmeta[1]['_rs_img_opt'] ) && isset( $postmeta[1]['_rs_img_opt_journal'] ) && status()['state'] === 'running' && status()['done'] === 0 && isset( $cron[ HOOK ] ) );
check( '... every changed file still has its copy', count( $postmeta[1]['_rs_img_opt_journal']['backups'] ) === 2 && Ratesight_Image_Optimizer::backups_present( $postmeta[1]['_rs_img_opt_journal']['backups'] ) );
step();
check( '... the next step still waits while the hold lasts', pending()['phase'] === 'optimizing' && count( backups() ) === 2 && status()['state'] === 'running' );
age_pending(); step();
$s = status();
check( '... after the hold the image is put back byte for byte, once, and the run pauses with check_failed', $s['state'] === 'paused' && $s['reason'] === 'check_failed' && $s['failedId'] === 1 && file_get_contents( at( 'a.jpg' ) ) === clean( $originals[ at( 'a.jpg' ) ] ) && file_get_contents( at( 'a-15x8.jpg' ) ) === clean( $originals[ at( 'a-15x8.jpg' ) ] ) && pending() === null );
post( 'start' ); run_all();
check( '... and resuming never ends in restore_failed: the run finishes with the other image', status()['state'] === 'done' && status()['reason'] === null && status()['done'] === 1 && status()['skipped'] === 1 && backups() === array() );
// The lock runs out before the optimizer is even called, or right after it returns.
$originals = scene();
$hooks['option'] = static function ( $name, $value ) { if ( $name === RUN && ( $value['pending']['phase'] ?? '' ) === 'optimizing' && ( $value['pending']['made'] ?? array() ) === array() ) expire_lock(); };
step(); $hooks = array();
check( 'lock gone before optimizing starts: the optimizer is not called, no copy is made, no file changed', backups() === array() && file_get_contents( at( 'a.jpg' ) ) === $originals[ at( 'a.jpg' ) ] && ! isset( $postmeta[1]['_rs_img_opt_journal'] ) && pending()['phase'] === 'optimizing' );
$originals = scene();
$hooks['meta'] = static function ( $id, $key, $value ) { if ( $key === '_rs_img_opt' ) expire_lock(); };
step(); $hooks = array();
check( 'lock gone as the optimizer returns: nothing is checked or deleted by this step', count( backups() ) === 2 && pending()['phase'] === 'optimizing' && isset( $postmeta[1]['_rs_img_opt'] ) && status()['done'] === 0 );
$deletions = array(); step();
check( '... the next step adopts the record, which carries that step\'s token, checks it and then deletes', status()['done'] === 1 && backups() === array() && array_unique( array_column( $deletions, 'phase' ) ) === array( 'confirmed' ) );

// ── The manual tool takes the image a step left in progress ─────────────────
$originals = scene();
$crash = step_until( 'option', static fn( $name, $value ) => $name === RUN && ( $value['pending']['phase'] ?? '' ) === 'optimizing' );
put_back( $crash ); expire_lock();
// What the manual tool does: the first image on its list, with the saved settings and "keep originals" ticked.
$manual = Ratesight_Image_Optimizer::candidate_ids( 1 );
Ratesight_Image_Optimizer::optimize_existing( $manual[0], array( 'keep_original' => true ) + Ratesight_Image_Optimizer::settings() );
$theirs = files_of( $uploads_base . '/ratesight-originals' ); $their_meta = $postmeta[1];
age_pending(); step();
check( 'a record the manual tool wrote is not adopted: its backups, its record and its rollback flag are untouched', $manual === array( 1 ) && count( backups() ) === 2 && files_of( $uploads_base . '/ratesight-originals' ) === $theirs && array_diff_key( $postmeta[1], array( '_rs_img_existing_skip' => 1 ) ) === $their_meta && $postmeta[1]['_rs_img_opt_rollback'] === 1 && ! isset( $postmeta[1]['_rs_img_opt']['token'] ) );
check( '... the image is dropped as the manual tool\'s and the run goes on', pending() === null && $postmeta[1]['_rs_img_existing_skip'] === 'manual_tool' && status()['state'] === 'running' && status()['done'] === 1 && isset( $postmeta[2]['_rs_img_opt']['token'] ) );
run_all();
check( '... after the run the manual tool can still roll its image back', status()['state'] === 'done' && files_of( $uploads_base . '/ratesight-originals' ) === $theirs && Ratesight_Image_Optimizer::rollback( 1 )['status'] === 'restored' );
// The same, but the manual tool itself was interrupted: its journal is not this step's either.
put_back( $crash ); expire_lock();
$hooks['meta'] = static function ( $id, $key, $value ) { if ( $key === '_rs_img_opt_journal' && count( $value['done'] ) === 1 ) throw new RuntimeException( 'ends here' ); };
Ratesight_Image_Optimizer::optimize_existing( 1, array( 'keep_original' => true ) + Ratesight_Image_Optimizer::settings() ); $hooks = array();
unset( $postmeta[1]['_rs_img_opt_error'] ); $theirs = files_of( $uploads_base ); $their_journal = $postmeta[1]['_rs_img_opt_journal'];
age_pending(); step();
check( 'an unfinished run of the manual tool on that image is not rolled back: files, backups and journal untouched', count( backups() ) === 2 && array_intersect_key( files_of( $uploads_base ), array_flip( array_merge( backups(), array( at( 'a.jpg' ), at( 'a-15x8.jpg' ) ) ) ) ) === array_intersect_key( $theirs, array_flip( array_merge( backups(), array( at( 'a.jpg' ), at( 'a-15x8.jpg' ) ) ) ) ) && $postmeta[1]['_rs_img_opt_journal'] === $their_journal && pending() === null && status()['state'] === 'running' );
// After "optimized" was noted, the manual tool rolled the image back and optimized it again.
$originals = scene();
$crash = step_until( 'http', static fn( $url ) => str_contains( $url, 'rs-check=' ) );
put_back( $crash ); expire_lock();
Ratesight_Image_Optimizer::rollback( 1 );
Ratesight_Image_Optimizer::optimize_existing( 1, array( 'keep_original' => true ) + Ratesight_Image_Optimizer::settings() );
$theirs = files_of( $uploads_base . '/ratesight-originals' );
step();
check( 'rolled back and optimized again by the manual tool since: its new backups are not deleted', count( backups() ) === 2 && files_of( $uploads_base . '/ratesight-originals' ) === $theirs && $postmeta[1]['_rs_img_opt_rollback'] === 1 && pending() === null );
// Stored as confirmed, then the same: the deletion that was left to finish must not touch the manual tool's copies.
$originals = scene();
$crash = step_until( 'option', static fn( $name, $value ) => $name === RUN && ( $value['pending']['phase'] ?? '' ) === 'confirmed' );
put_back( $crash ); expire_lock();
Ratesight_Image_Optimizer::rollback( 1 );
Ratesight_Image_Optimizer::optimize_existing( 1, array( 'keep_original' => true ) + Ratesight_Image_Optimizer::settings() );
$theirs = files_of( $uploads_base . '/ratesight-originals' );
step();
check( 'confirmed, then rolled back and optimized again by the manual tool: nothing of theirs is deleted, and it is not counted as done', count( backups() ) === 2 && files_of( $uploads_base . '/ratesight-originals' ) === $theirs && isset( $postmeta[1]['_rs_img_opt']['backups'] ) && $postmeta[1]['_rs_img_opt_rollback'] === 1 && pending() === null && status()['done'] === 0 );

// ── The owner replaced a file: checked before anything is restored ───────────
$originals = scene();
$crash = step_until( 'meta', static fn( $id, $key, $value ) => $key === '_rs_img_opt_journal' && count( $value['done'] ) === 1 );
put_back( $crash ); expire_lock(); age_pending();
file_put_contents( at( 'a-15x8.jpg' ), jpg( 15, 8, 700 ) ); $owner_bytes = file_get_contents( at( 'a-15x8.jpg' ) ); $half = file_get_contents( at( 'a.jpg' ) );
step();
$s = status();
check( 'ended during optimize, then a file was replaced on the site: nothing is restored, the copies are kept, paused check_failed', $s['state'] === 'paused' && $s['reason'] === 'check_failed' && $s['failedId'] === 1 && file_get_contents( at( 'a-15x8.jpg' ) ) === $owner_bytes && file_get_contents( at( 'a.jpg' ) ) === $half && count( backups() ) === 2 && isset( $postmeta[1]['_rs_img_opt_journal'] ) && $postmeta[1]['_rs_img_existing_skip'] === 'changed_on_site' && pending() === null );
put_back( $crash ); expire_lock(); age_pending();
copy( at( 'a.jpg' ), at( 'a-new.jpg' ) ); $attached[1] = at( 'a-new.jpg' );
step();
check( '... the same when the image now lives in another file', status()['reason'] === 'check_failed' && file_get_contents( at( 'a.jpg' ) ) === $half && count( backups() ) === 2 );
$originals = scene(); $http_mode = 'down_after'; $owner_bytes = jpg( 24, 12, 900 );
$hooks['http'] = static function ( $url ) use ( $owner_bytes ) { if ( str_contains( $url, 'rs-check=' ) ) file_put_contents( at( 'a.jpg' ), $owner_bytes ); };
step(); $hooks = array();
check( 'a file replaced on the site while it was being checked: the failed check does not restore over it, copies kept', status()['reason'] === 'check_failed' && file_get_contents( at( 'a.jpg' ) ) === $owner_bytes && count( backups() ) === 2 && isset( $postmeta[1]['_rs_img_opt']['backups'] ) && $postmeta[1]['_rs_img_existing_skip'] === 'changed_on_site' );

// ── A step that dies: the next event is already there, and its loose backups are removed ──
$originals = scene();
$crash = step_until( 'option', static fn( $name, $value ) => $name === RUN && count( $value['pending']['made'] ?? array() ) === 1 );
put_back( $crash ); expire_lock();
check( 'a step that dies leaves the next event behind (it was scheduled before any work)', isset( $cron[ HOOK ] ) && abs( $cron[ HOOK ] - time() - 30 ) <= 2 && status()['state'] === 'running' );
check( 'died after its first backup, before the journal: one loose backup, noted with the image in progress, no file changed', count( backups() ) === 1 && count( pending()['made'] ) === 1 && ! isset( $postmeta[1]['_rs_img_opt_journal'] ) && file_get_contents( at( 'a.jpg' ) ) === $originals[ at( 'a.jpg' ) ] );
file_put_contents( $uploads_base . '/ratesight-originals/' . DIR . 'someone-elses.jpg', 'not noted by that step' ); $backup_count = 2;
step();
check( '... picked up again, but left alone while the hold lasts', count( backups() ) === 2 && pending()['phase'] === 'optimizing' && isset( $cron[ HOOK ] ) );
age_pending(); step();
check( '... then the noted backup is removed, a file that step did not note is not, and the image is done afresh', status()['done'] === 1 && array_map( 'basename', backups() ) === array( 'someone-elses.jpg' ) && isset( $postmeta[1]['_rs_img_opt']['token'] ) && pending() === null );
check( 'loose backups are only ever removed from an image with no journal and no record', Ratesight_Image_Optimizer::remove_unused_backups( 1, array( 'ratesight-originals/' . DIR . 'someone-elses.jpg' ) ) === false && count( backups() ) === 1 );

// ── The lock is asked for again right before every write ─────────────────────
// One file takes longer than the hold: a second step restores the image and removes the copies
// while the first is between "start this file" and replacing it.
$originals = scene(); $second = null;
$hooks['meta'] = static function ( $id, $key, $value ) use ( &$second ) {
	if ( $key !== '_rs_img_opt_journal' || $value['current'] === '' || $value['done'] !== array() || $second !== null ) return;
	expire_lock(); age_pending();
	Ratesight_Image_Existing_Run::run_step();
	$second = array( 'backups' => count( backups() ), 'journal' => isset( $GLOBALS['postmeta'][1]['_rs_img_opt_journal'] ), 'state' => status()['state'], 'reason' => status()['reason'] );
};
step(); $hooks = array();
check( 'one file silent for longer than the hold: the second step restores the image and its copies are gone', $second === array( 'backups' => 0, 'journal' => false, 'state' => 'paused', 'reason' => 'check_failed' ) );
check( '... the first step then replaces no file and writes no journal or record', file_get_contents( at( 'a.jpg' ) ) === clean( $originals[ at( 'a.jpg' ) ] ) && file_get_contents( at( 'a-15x8.jpg' ) ) === clean( $originals[ at( 'a-15x8.jpg' ) ] ) && ! isset( $postmeta[1]['_rs_img_opt_journal'] ) && ! isset( $postmeta[1]['_rs_img_opt'] ) && status()['state'] === 'paused' && status()['reason'] === 'check_failed' && pending() === null );
reset_site( true ); add_image( 1, 'a.jpg', jpg( 24, 12, 60 ) ); $originals = files_of( $uploads_base ); $asked = array();
$res = Ratesight_Image_Optimizer::optimize_existing( 1, array( 'keep_original' => true ) + Ratesight_Image_Optimizer::settings(), array( 'token' => 'x', 'alive' => static function ( $event ) use ( &$asked ) { $asked[] = $event; return $event !== 'write'; } ) );
check( 'the optimizer asks before a write, and a "no" there leaves every file as it was, with no record', $res['status'] === 'stopped' && end( $asked ) === 'write' && array_intersect_key( files_of( $uploads_base ), $originals ) === $originals && ! isset( $postmeta[1]['_rs_img_opt'] ) && ! isset( $postmeta[1]['_rs_img_opt_error'] ) );
reset_site( true ); add_image( 1, 'a.jpg', jpg( 24, 12, 60 ) );
check( 'without a step (manual tool, new uploads) nothing is asked and the result is as before', Ratesight_Image_Optimizer::optimize_existing( 1, array( 'keep_original' => true ) + Ratesight_Image_Optimizer::settings() )['status'] === 'optimized' && ! isset( $postmeta[1]['_rs_img_opt']['token'] ) && count( backups() ) === 2 );

// ── Work that keeps ending without a result is not started for ever ──────────
// The step ends each time right after it noted the image, before the optimizer did anything.
$originals = scene();
for ( $k = 1; $k <= 3; $k++ ) {
	$crash = step_until( 'option', static fn( $name, $value ) => $name === RUN && ( $value['pending']['phase'] ?? '' ) === 'optimizing' && ( $value['tries']['n'] ?? 0 ) === $k );
	if ( $crash === null ) break;
	put_back( $crash ); expire_lock(); age_pending();
}
check( 'an image is picked three times, each counted before the work', $crash !== null && $options[ RUN ]['tries'] === array( 'id' => 1, 'n' => 3 ) && ! isset( $postmeta[1]['_rs_img_existing_skip'] ) );
step();
check( '... the fourth time it is marked and left untouched, and the run goes on', $postmeta[1]['_rs_img_existing_skip'] === 'gave_up' && file_get_contents( at( 'a.jpg' ) ) === $originals[ at( 'a.jpg' ) ] && backups() === array() && pending() === null && status()['state'] === 'running' && status()['skipped'] === 1 );
run_all();
check( '... to the end, with the other image done', status()['state'] === 'done' && status()['done'] === 1 && isset( $postmeta[2]['_rs_img_opt'] ) && ! isset( $postmeta[1]['_rs_img_opt'] ) );
// The step ends half-way through the image, and then each step that takes it up ends too.
$originals = scene();
$crash = step_until( 'meta', static fn( $id, $key, $value ) => $key === '_rs_img_opt_journal' && count( $value['done'] ) === 1 );
put_back( $crash ); expire_lock(); age_pending(); $left = files_of( $uploads_base ); $left_journal = $postmeta[1]['_rs_img_opt_journal'];
for ( $k = 1; $k <= 3; $k++ ) {
	$crash = step_until( 'option', static fn( $name, $value ) => $name === RUN && ( $value['pending']['resumes'] ?? 0 ) === $k );
	if ( $crash === null ) break;
	put_back( $crash ); expire_lock();
}
check( 'an image left in progress is taken up three times, each counted before the work', $crash !== null && pending()['resumes'] === 3 && files_of( $uploads_base ) === $left );
step();
check( '... the fourth step marks it and leaves its files, journal and copies exactly as they are', $postmeta[1]['_rs_img_existing_skip'] === 'gave_up' && array_intersect_key( files_of( $uploads_base ), array_flip( array_merge( backups(), array( at( 'a.jpg' ), at( 'a-15x8.jpg' ) ) ) ) ) === array_intersect_key( $left, array_flip( array_merge( backups(), array( at( 'a.jpg' ), at( 'a-15x8.jpg' ) ) ) ) ) && count( backups() ) === 2 && $postmeta[1]['_rs_img_opt_journal'] === $left_journal && $postmeta[1]['_rs_img_opt_rollback'] === 1 );
run_all();
check( '... and the run goes on to the end without it', status()['state'] === 'done' && status()['done'] === 1 && status()['skipped'] === 1 && count( backups() ) === 2 && Ratesight_Image_Optimizer::rollback( 1 )['status'] === 'restored' && file_get_contents( at( 'a.jpg' ) ) === clean( $originals[ at( 'a.jpg' ) ] ) );
// A pause that ends a step in order is not counted: a cache that stays stale can be checked again any number of times.
reset_site( true ); $options['ratesight_img_opt_max_edge'] = 320; add_image( 1, 'wide.jpg', jpg( 640, 320, 60 ) );
$http_old = array( URL_BASE . DIR . 'wide.jpg' => file_get_contents( at( 'wide.jpg' ) ) ); post( 'start' ); $http_mode = 'stale'; step();
for ( $k = 0; $k < 5; $k++ ) { post( 'start' ); step(); }
check( 'steps that end in order are not counted: the sixth check of a stale cache still pauses cache_stale, copies kept', status()['reason'] === 'cache_stale' && pending()['phase'] === 'optimized' && ( pending()['resumes'] ?? 0 ) === 0 && ! isset( $postmeta[1]['_rs_img_existing_skip'] ) && count( backups() ) > 0 );
// The step ends before it has picked any image.
$originals = scene();
for ( $k = 1; $k <= 3; $k++ ) {
	$crash = step_until( 'option', static fn( $name, $value ) => $name === RUN && $value['pending'] === null && ( $value['opens'] ?? 0 ) === $k );
	if ( $crash === null ) break;
	put_back( $crash ); expire_lock();
}
check( 'a step that ends before picking an image is counted, and the next event is there each time', $crash !== null && $options[ RUN ]['opens'] === 3 && isset( $cron[ HOOK ] ) && status()['state'] === 'running' );
step();
check( '... after three the run pauses with "unexpected", nothing touched, no further event', status()['state'] === 'paused' && status()['reason'] === 'unexpected' && ! isset( $cron[ HOOK ] ) && array_intersect_key( files_of( $uploads_base ), $originals ) === $originals && backups() === array() && ! isset( $postmeta[1]['_rs_img_opt'] ) && ! isset( $postmeta[2]['_rs_img_opt'] ) );
post( 'start' ); run_all();
check( '... and a resumed run works as usual: steps that end in order store zero again', status()['state'] === 'done' && status()['done'] === 2 && $options[ RUN ]['opens'] === 0 );

// ── Stalled ──────────────────────────────────────────────────────────────────
$originals = scene();
check( 'running and just started: not stalled', status()['stalled'] === false );
$options[ RUN ]['started_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 16 * 60 );
check( 'running, no step for more than 15 minutes: stalled', status()['stalled'] === true && status()['state'] === 'running' );
$options[ RUN ]['last_step_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 14 * 60 );
check( 'a step 14 minutes ago: not stalled', status()['stalled'] === false );
$options[ RUN ]['last_step_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 16 * 60 ); unset( $cron[ HOOK ] );
$res = post( 'start' );
check( 'start on a stalled run: ok, no change, and its step is scheduled again', $res->data['ok'] === true && $res->data['stalled'] === true && isset( $cron[ HOOK ] ) && $options[ RUN ]['done'] === 0 );
$options[ RUN ]['state'] = 'paused'; $options[ RUN ]['reason'] = 'check_failed';
check( 'a paused run is never called stalled', status()['stalled'] === false );

// ── An error inside a step never escapes, and never deletes ──────────────────
$originals = scene();
$hooks['http'] = static function ( $url ) { if ( str_contains( $url, 'rs-check=' ) ) throw new RuntimeException( 'boom' ); };
step(); $hooks = array();
check( 'an exception during the check: paused unexpected with the id, lock released, copies kept, still recorded', status()['state'] === 'paused' && status()['reason'] === 'unexpected' && status()['failedId'] === 1 && $wpdb->rows === array() && count( backups() ) === 2 && pending()['phase'] === 'optimized' );
post( 'start' ); step();
check( '... resuming finishes that image first', status()['done'] === 1 && backups() === array() );
check( 'a step for a run that is not running does nothing', ( static function () { global $options, $cron; $options[ RUN ]['state'] = 'idle'; $before = $options; step(); return $options === $before && ! isset( $cron[ HOOK ] ); } )() );

// ── Images tab ───────────────────────────────────────────────────────────────
function wp_date( $format, $time ) { return gmdate( $format, $time ); }
reset_site();
check( 'tab: no line before a run was ever started or stopped here', Ratesight_Image_Existing_Run::admin_line() === null );
add_image( 1, 'a.jpg', jpg( 24, 12, 60 ) ); add_image( 2, 'b.jpg', jpg( 30, 30, 60 ) ); post( 'start' ); step();
$line = Ratesight_Image_Existing_Run::admin_line();
check( 'tab, running: one sentence that says earlier copies are deleted after the check, with Stop', $line['action'] === 'stop' && str_contains( $line['text'], '1 done' ) && str_contains( $line['text'], 'deleted once the new one has been checked' ) );
Ratesight_Image_Existing_Run::stop( 'site' );
$line = Ratesight_Image_Existing_Run::admin_line();
check( 'tab, stopped here: says so with the date, and offers to allow it again', $line['action'] === 'allow' && str_contains( $line['text'], 'stopped here on ' . gmdate( 'F j, Y' ) ) && str_contains( $line['text'], 'until you allow it again' ) );
Ratesight_Image_Existing_Run::allow();
check( 'tab, stopped and allowed again: a plain state, no button', Ratesight_Image_Existing_Run::admin_line() === array( 'text' => 'Optimizing existing photos is stopped: 1 done.', 'action' => '' ) );
$words = array();
foreach ( Ratesight_Image_Existing_Run::REASONS as $reason ) { $options[ RUN ]['state'] = 'paused'; $options[ RUN ]['reason'] = $reason; $words[ $reason ] = Ratesight_Image_Existing_Run::admin_line()['text']; }
check( 'tab, paused: a different plain sentence for every reason, no code shown', count( array_unique( $words ) ) === count( Ratesight_Image_Existing_Run::REASONS ) && ! preg_grep( '/_|dashboard/', $words ) && Ratesight_Image_Existing_Run::admin_line()['action'] === 'stop' );
$tab = $read_file( 'admin/partials/tab-images.php' );
check( 'tab: the line and its button are rendered only when there is a line; the button posts the two guarded actions', str_contains( $tab, '$rs_run     = Ratesight_Image_Existing_Run::admin_line();' ) && str_contains( $tab, '<?php if ( $rs_run !== null ) : ?>' ) && str_contains( $tab, "post( 'ratesight_img_existing_' + action )" ) && isset( $actions['wp_ajax_ratesight_img_existing_stop'], $actions['wp_ajax_ratesight_img_existing_allow'] ) );

wipe_files();
foreach ( array( '/ratesight-originals/' . DIR, '/ratesight-originals/2026', '/ratesight-originals', '/' . DIR, '/2026', '' ) as $d ) @rmdir( $uploads_base . $d );

// ── One event, several images ────────────────────────────────────────────────
function scene3( int $n = 3 ): array {
	global $uploads_base;
	reset_site();
	for ( $i = 1; $i <= $n; $i++ ) add_image( $i, "p{$i}.jpg", jpg( 24, 12, 60 + $i ) );
	$originals = files_of( $uploads_base );
	post( 'start' );
	return $originals;
}
$untouched = static fn( int $i, array $originals ): bool => file_get_contents( at( "p{$i}.jpg" ) ) === $originals[ at( "p{$i}.jpg" ) ] && file_get_contents( at( "p{$i}-15x8.jpg" ) ) === $originals[ at( "p{$i}-15x8.jpg" ) ] && ! isset( $GLOBALS['postmeta'][ $i ]['_rs_img_opt'] ) && ! isset( $GLOBALS['postmeta'][ $i ]['_rs_img_opt_journal'] );
$event_budget = null; // The plugin's own budget from here on.

$originals = scene3(); $seen = array(); $deletions = array();
$hooks['option'] = static function ( $name, $value ) use ( &$seen ) { if ( $name === RUN ) $seen[] = isset( $value['pending'] ) ? $value['pending']['id'] . ':' . $value['pending']['phase'] . ':' . $value['pending']['token'] : 'none:' . $value['done']; };
step(); $hooks = array();
$order = array_values( array_unique( array_map( static fn( $x ) => implode( ':', array_slice( explode( ':', $x ), 0, 2 ) ), $seen ) ) );
$marks = array_unique( array_map( static fn( $x ) => explode( ':', $x )[2], array_filter( $seen, static fn( $x ) => ! str_starts_with( $x, 'none' ) ) ) );
check( 'one event handles the three images and ends the run', status()['state'] === 'done' && status()['done'] === 3 && backups() === array() && ! isset( $cron[ HOOK ] ) && isset( $postmeta[3]['_rs_img_opt'] ) );
check( '... strictly one after another: each is optimized, confirmed, deleted and stored before the next is picked', $order === array( 'none:0', '1:optimizing', '1:optimized', '1:confirmed', 'none:1', '2:optimizing', '2:optimized', '2:confirmed', 'none:2', '3:optimizing', '3:optimized', '3:confirmed', 'none:3' ) );
check( '... each with its own mark, and copies deleted only under "confirmed"', count( $marks ) === 3 && array_column( $deletions, 'id' ) === array( 1, 2, 3 ) && array_unique( array_column( $deletions, 'phase' ) ) === array( 'confirmed' ) );

$originals = scene3(); $asked = false;
$hooks['option'] = static function ( $name, $value ) use ( &$asked ) { if ( $name === RUN && ! $asked && ( $value['pending']['id'] ?? 0 ) === 2 ) { $asked = true; post( 'stop' ); } };
step(); $hooks = array();
check( 'Stop while the second image is in progress: that image is finished, the third is not started', $asked && status()['state'] === 'idle' && status()['done'] === 2 && isset( $postmeta[2]['_rs_img_opt'] ) && backups() === array() && $untouched( 3, $originals ) && ! isset( $cron[ HOOK ] ) && pending() === null );
$originals = scene3(); $asked = false;
$hooks['option'] = static function ( $name, $value ) use ( &$asked ) { if ( $name === RUN && ! $asked && ( $value['pending']['id'] ?? 0 ) === 2 ) { $asked = true; $GLOBALS['options']['ratesight_img_existing_stop'] = array( 'by' => 'site', 'at' => time() ); } };
step(); $hooks = array();
check( '... the same for a stop by the owner', $asked && status()['state'] === 'idle' && status()['done'] === 2 && $untouched( 3, $originals ) && post( 'start' )->data['code'] === 'rs_image_existing_owner_stopped' );
$originals = scene3(); $asked = false;
$hooks['option'] = static function ( $name, $value ) use ( &$asked ) { if ( $name === RUN && ! $asked && ( $value['pending']['id'] ?? 0 ) === 2 ) { $asked = true; $GLOBALS['options']['ratesight_img_opt_enabled'] = 0; } };
step(); $hooks = array();
check( 'the switch is turned off during the second image: paused switch_off before the third', $asked && status()['state'] === 'paused' && status()['reason'] === 'switch_off' && status()['done'] === 2 && $untouched( 3, $originals ) && ! isset( $cron[ HOOK ] ) );

$originals = scene3();
$hooks['option'] = static function ( $name, $value ) { if ( $name === RUN && ( $value['pending']['id'] ?? 0 ) === 2 ) $GLOBALS['http_mode'] = 'down_after'; };
step(); $hooks = array();
$s = status();
check( 'the check of the second image fails: it is restored, the run pauses with its id, and the event ends', $s['state'] === 'paused' && $s['reason'] === 'check_failed' && $s['failedId'] === 2 && $s['done'] === 1 && file_get_contents( at( 'p2.jpg' ) ) === clean( $originals[ at( 'p2.jpg' ) ] ) && ! isset( $postmeta[2]['_rs_img_opt'] ) && backups() === array() && ! isset( $cron[ HOOK ] ) );
check( '... the third image is untouched and the first stays done', $untouched( 3, $originals ) && isset( $postmeta[1]['_rs_img_opt'] ) && ! isset( $postmeta[1]['_rs_img_opt']['backups'] ) );

$originals = scene3(); $event_budget = array( 'seconds' => 0 ); step();
check( 'time budget used: the event ends after the image in progress, with the next event scheduled', status()['state'] === 'running' && status()['done'] === 1 && pending() === null && $untouched( 2, $originals ) && isset( $cron[ HOOK ] ) );
$originals = scene3(); $event_budget = array( 'images' => 2 ); step();
check( 'image budget used: two images, the third left for the next event', status()['state'] === 'running' && status()['done'] === 2 && $untouched( 3, $originals ) && isset( $cron[ HOOK ] ) );
step();
check( '... which finishes the run', status()['state'] === 'done' && status()['done'] === 3 );
$event_budget = array( 'seconds' => 9999, 'images' => 9999 ); $originals = scene3( 27 ); step();
check( 'the budget can only be lowered: 25 images at most in one event', status()['state'] === 'running' && status()['done'] === 25 && $untouched( 26, $originals ) && isset( $cron[ HOOK ] ) );
$event_budget = null; $originals = scene3(); $request_time = $_SERVER['REQUEST_TIME_FLOAT'] ?? null; $limit_before = ini_get( 'max_execution_time' );
$limit_set = ini_set( 'max_execution_time', '30' ) !== false && (int) ini_get( 'max_execution_time' ) === 30; $_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 21;
step();
check( 'less than a third of the time limit left: no further image is started', ! $limit_set || ( status()['state'] === 'running' && status()['done'] === 1 && $untouched( 2, $originals ) && isset( $cron[ HOOK ] ) ) );
$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 5; step();
check( '... with time left the event goes on', ! $limit_set || ( status()['state'] === 'done' && status()['done'] === 3 ) );
ini_set( 'max_execution_time', (string) $limit_before ); if ( $request_time !== null ) $_SERVER['REQUEST_TIME_FLOAT'] = $request_time;
if ( ! $limit_set ) echo "note: max_execution_time cannot be set in this runner; the time-limit checks did not run\n";

// The event ends by itself half-way through the second image.
$originals = scene3();
$crash = step_until( 'meta', static fn( $id, $key, $value ) => $id === 2 && $key === '_rs_img_opt_journal' && count( $value['done'] ) === 1 );
put_back( $crash ); expire_lock();
check( 'ended during the second image of an event: the first is done, the second noted in progress with its own count and time', $crash !== null && status()['done'] === 1 && pending()['id'] === 2 && pending()['phase'] === 'optimizing' && $options[ RUN ]['tries'] === array( 'id' => 2, 'n' => 1 ) && count( backups() ) === 2 && isset( $cron[ HOOK ] ) );
step();
check( '... the next event waits while that image\'s hold lasts, and starts nothing else', pending()['id'] === 2 && count( backups() ) === 2 && $untouched( 3, $originals ) && status()['state'] === 'running' && isset( $cron[ HOOK ] ) );
age_pending(); step();
$s = status();
check( '... after the hold the second image is put back byte for byte and the run pauses; the third is untouched', $s['state'] === 'paused' && $s['reason'] === 'check_failed' && $s['failedId'] === 2 && file_get_contents( at( 'p2.jpg' ) ) === clean( $originals[ at( 'p2.jpg' ) ] ) && file_get_contents( at( 'p2-15x8.jpg' ) ) === clean( $originals[ at( 'p2-15x8.jpg' ) ] ) && backups() === array() && $untouched( 3, $originals ) );
post( 'start' ); run_all();
check( '... resumed, the run finishes with the third image', status()['state'] === 'done' && status()['done'] === 2 && status()['skipped'] === 1 && isset( $postmeta[3]['_rs_img_opt'] ) );
// The same, ended before the second image's journal: it is started again and the event goes on.
$originals = scene3();
$crash = step_until( 'option', static fn( $name, $value ) => $name === RUN && ( $value['pending']['id'] ?? 0 ) === 2 && count( $value['pending']['made'] ?? array() ) === 1 );
put_back( $crash ); expire_lock(); age_pending(); $deletions = array();
step();
check( 'ended before the second image\'s journal: its loose backup is removed, it is done afresh, and the event goes on to the third', $crash !== null && status()['state'] === 'done' && status()['done'] === 3 && backups() === array() && isset( $postmeta[2]['_rs_img_opt']['token'] ) && $deletions === array( array( 'phase' => 'optimizing', 'id' => 2 ), array( 'phase' => 'confirmed', 'id' => 2 ), array( 'phase' => 'confirmed', 'id' => 3 ) ) && file_get_contents( at( 'p2.jpg' ) ) !== '' );
$event_budget = array( 'images' => 1 );

echo PHP_EOL . ( $failures ? "{$failures} of {$checks} CHECKS FAILED" : "ALL {$checks} CHECKS PASSED" ) . PHP_EOL;
exit( $failures ? 1 : 0 );
