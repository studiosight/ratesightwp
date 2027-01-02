<?php
/**
 * WebP copies of existing PNG photos (Ratesight_Image_Webp_Copies): making, showing, deleting, on
 * real pixels. The stubs and fixtures are those of test-image-existing-run.php: its code above
 * "Wiring" is loaded, with the few stubs changed that this feature needs more of. Every picture is
 * computed here. Needs an Imagick that writes WebP; without it everything is reported as skipped.
 *
 * Run: php tests/test-image-webp-copies.php [part 1|2|3] (no part: all)
 */
$shared = (string) file_get_contents( __DIR__ . '/test-image-existing-run.php' );
$shared = substr( $shared, 5, strpos( $shared, '// ── Wiring' ) - 5 );
$filters = array(); $free_wanted = 0; $sent_type = null; $sent_code = 200; $where = array(); $gd = false;
foreach ( array(
	'function add_filter( ...$a ) {}' => 'function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { global $filters; $filters[ $hook ][ is_array( $callback ) ? $callback[1] : "x" ] = $callback; }',
	'function apply_filters( $hook, $value, ...$args ) { global $event_budget;' => 'function apply_filters( $hook, $value, ...$args ) { global $event_budget, $filters, $free_wanted; if ( $hook === "ratesight_image_webp_min_free" ) return $free_wanted; foreach ( $filters[ $hook ] ?? array() as $f ) $value = $f( $value, ...$args );',
	"return array( 'basedir' => \$uploads_base );" => "return array( 'basedir' => \$uploads_base, 'baseurl' => rtrim( \$GLOBALS['base_url'] ?? URL_BASE, '/' ) );",
	"return array( 'code' => 200, 'type' => (string) getimagesizefromstring" => "global \$sent_type, \$sent_code; return array( 'code' => \$sent_code, 'type' => \$sent_type ?? (string) getimagesizefromstring",
	'function get_option( $name, $default = false ) { global $options;' => 'function get_option( $name, $default = false ) { global $options; if ( ! array_key_exists( $name, $options ) ) $GLOBALS["queries"][] = $name;',
	'$wpdb = new RS_WPDB();' => '$wpdb = new Webp_WPDB();',
) as $from => $to ) {
	if ( substr_count( $shared, $from ) !== 1 ) { echo "NOT OK shared fixture changed: {$from}\n"; exit( 1 ); }
	$shared = str_replace( $from, $to, $shared );
}
$cut = strpos( $shared, '$wpdb = new Webp_WPDB();' );
eval( substr( $shared, 0, $cut ) ); // phpcs:ignore -- Shared test fixtures.
/** The two queries of this feature, answered from the stubs. */
class Webp_WPDB extends RS_WPDB {
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function get_col( $q ) {
		global $mimes, $postmeta;
		list( $sql, $a ) = $q;
		if ( str_contains( $sql, "post_mime_type = 'image/png' AND ID > %d" ) ) {
			$ids = array_filter( array_keys( $mimes ), static fn( $id ) => $mimes[ $id ] === 'image/png' && $id > $a[0] );
			sort( $ids );
			return array_slice( $ids, 0, $a[1] );
		}
		if ( str_contains( $sql, 'meta_value LIKE' ) ) {
			$part = stripslashes( trim( $a[1], '%' ) );
			return array_keys( array_filter( $postmeta, static fn( $m, $id ) => $id !== $a[2] && str_contains( serialize( $m[ $a[0] ] ?? '' ), $part ), ARRAY_FILTER_USE_BOTH ) );
		}
		return parent::get_col( $q );
	}
}
eval( substr( $shared, $cut ) ); // phpcs:ignore -- Shared test fixtures.
require __DIR__ . '/../includes/class-ratesight-image-webp-copies.php';
class Sent extends Exception { public $data; public function __construct( $data ) { parent::__construct( 'sent' ); $this->data = $data; } }
function check_ajax_referer( ...$a ) { $GLOBALS['guarded'][] = 'nonce'; return true; }
function current_user_can( $c ) { $GLOBALS['guarded'][] = $c; return empty( $GLOBALS['stranger'] ); }
function wp_send_json_success( $data ) { throw new Sent( $data ); }
function wp_send_json_error( $data, $status = 0 ) { throw new Sent( $data + array( 'http' => $status ) ); }
function is_admin() { return in_array( 'admin', $GLOBALS['where'], true ); }
function wp_doing_ajax() { return in_array( 'ajax', $GLOBALS['where'], true ); }
function wp_doing_cron() { return in_array( 'cron', $GLOBALS['where'], true ); }
function is_feed() { return in_array( 'feed', $GLOBALS['where'], true ); }
function amp_is_request() { return in_array( 'amp', $GLOBALS['where'], true ); }
function doing_action( $a ) { return in_array( $a, $GLOBALS['where'], true ); }
function did_action( $a ) { return (int) in_array( $a, $GLOBALS['where'], true ); }
/** What WordPress has in memory anyway; get_option() of anything else is a query. */
function wp_load_alloptions() { return $GLOBALS['options']; }
class WP_Image_Editor_GD {}
function _wp_image_editor_choose( $args ) { return $GLOBALS['gd'] ? 'WP_Image_Editor_GD' : 'WP_Image_Editor_Imagick'; }
if ( ! class_exists( 'Imagick' ) || Imagick::queryFormats( 'WEBP' ) === array() ) { echo "SKIPPED: no Imagick that writes WebP\n"; exit( 0 ); }
ini_set( 'memory_limit', '-1' );
$part = (int) ( $argv[1] ?? 0 );
use Ratesight_Image_Optimizer as Opt;
use Ratesight_Image_Webp_Copies as Webp;
const KEY = '_rs_img_webp';

// ── Pictures ─────────────────────────────────────────────────────────────────
/** A computed photo; $alpha( x, y ) 0..1 or null; $shift moves it, so that another shift is another picture. */
function photo( int $w, int $h, ?callable $alpha = null, int $shift = 0 ): Imagick {
	$px = array();
	for ( $y = 0; $y < $h; $y++ ) for ( $x = 0; $x < $w; $x++ ) {
		$n = ( ( $x * 7919 + $y * 104729 ) % 17 ) - 8;
		$l = 125 + 70 * sin( ( $x + $shift ) / 37 ) * cos( $y / 45 ) + $n;
		foreach ( array( $l + 25 * sin( $y / 60 ), $l, $l - 25 * sin( $x / 80 ) ) as $v ) $px[] = max( 0, min( 255, (int) $v ) );
		$px[] = $alpha ? (int) round( 255 * max( 0, min( 1, $alpha( $x, $y ) ) ) ) : 255;
	}
	$i = new Imagick(); $i->newImage( $w, $h, 'transparent', 'png' );
	$i->importImagePixels( 0, 0, $w, $h, 'RGBA', Imagick::PIXEL_CHAR, $px );
	return $i;
}
function blob( Imagick $i, string $format = 'png24' ): string { $i->setImageFormat( $format ); $i->stripImage(); return clean( $i->getImageBlob() ); }
function chunk( string $type, string $data ): string { return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) ); }
function with_chunk( string $png, string $type, string $data ): string { return substr( $png, 0, 33 ) . chunk( $type, $data ) . substr( $png, 33 ); }

// ── Helpers ──────────────────────────────────────────────────────────────────
function set_static( string $class, string $name, $value ): void { $p = new ReflectionProperty( $class, $name ); if ( PHP_VERSION_ID < 80100 ) $p->setAccessible( true ); $p->setValue( null, $value ); }
function call( string $method, ...$args ) { $m = new ReflectionMethod( Webp::class, $method ); if ( PHP_VERSION_ID < 80100 ) $m->setAccessible( true ); return $m->invoke( null, ...$args ); }
/** A new page request (or any other request) begins: nothing is remembered but what is stored. */
function new_request( array $kind = array() ): void {
	global $filters, $where;
	$filters = array(); $where = $kind;
	foreach ( array( 'usable' => array(), 'sites' => array(), 'swapped' => array(), 'missed' => 0, 'going' => array() ) as $name => $empty ) set_static( Webp::class, $name, $empty );
	clearstatcache();
}
function site(): void {
	global $options, $editor_mimes, $free_wanted, $sent_type, $sent_code, $gd, $base_url;
	reset_site();
	$options      = array( 'ratesight_img_webp_copies' => 1 );
	$editor_mimes = array( 'image/webp' => true );
	$free_wanted  = 0; $sent_type = null; $sent_code = 200; $gd = false; $base_url = null;
	new_request();
}
/** A PNG attachment: the full size and one generated size. */
function add_png( int $id, string $name, string $full, ?string $size = null ): void {
	global $att_meta;
	add_image( $id, $name, $full, array(), 'image/png' );
	if ( $size === null ) return;
	$file = str_replace( '.png', '-small.png', $name );
	file_put_contents( at( $file ), $size );
	$dims = getimagesize( at( $file ) );
	$att_meta[ $id ]['sizes']['medium'] = array( 'file' => $file, 'width' => $dims[0], 'height' => $dims[1], 'mime-type' => 'image/png' );
}
function apply( int $after = 0 ): array { new_request( array( 'admin', 'ajax' ) ); $_POST = array( 'after' => (string) $after ); try { Webp::ajax_apply(); } catch ( Sent $s ) { return $s->data; } return array(); }
/** The whole pass, as the page does it: until done. */
function pass(): array { $after = 0; $items = array(); for ( $n = 0; $n < 30; $n++ ) { $r = apply( $after ); $items = array_merge( $items, $r['items'] ?? array() ); if ( $r['done'] ?? true ) break; $after = $r['after']; } return array( 'items' => $items, 'requests' => $n + 1 ) + $r; }
function count_photos(): array { new_request( array( 'admin', 'ajax' ) ); try { Webp::ajax_status(); } catch ( Sent $s ) { return $s->data; } return array(); }
function entry( int $id, string $name ): array { global $postmeta; return $postmeta[ $id ][ KEY ]['files'][ DIR . $name ] ?? array(); }
function url( string $name ): string { return URL_BASE . DIR . $name; }
/** Print a page: both ways WordPress prints an image, in a request of its own. */
function page( callable $print, array $kind = array() ): string { new_request( $kind ); Webp::begin( 'template.php' ); return $print(); }
function tag( string $html, int $id ): string { return (string) apply_filters( 'wp_content_img_tag', $html, 'the_content', $id ); }
function attributes( array $a, int $id ): array { return (array) apply_filters( 'wp_get_attachment_image_attributes', $a, (object) array( 'ID' => $id ), 'full' ); }
function shown( int $id, string $name ): bool { return page( static fn() => tag( '<img src="' . url( $name ) . '">', $id ) ) === '<img src="' . url( $name ) . '.webp">'; }
function leftovers(): array { return array_merge( glob( at( '*-rs-tmp-*' ) ) ?: array(), glob( at( '*.rs-meta-*' ) ) ?: array() ); }
/** Everything stored at this instant, with file times: what a request that ends here leaves behind. */
function snap_now(): array { global $uploads_base; clearstatcache(); $s = snap(); return array( $s, array_map( 'filemtime', array_combine( array_keys( $s[5] ), array_keys( $s[5] ) ) ) ); }
function ended_at( array $s ): void { put_back( $s[0] ); foreach ( $s[1] as $path => $time ) touch( $path, $time ); expire_lock(); new_request(); }

$soft  = static fn( int $w, int $h ): callable => static fn( $x, $y ) => 1.6 * ( 1 - hypot( ( $x - $w / 2 ) / ( $w / 2 ), ( $y - $h / 2 ) / ( $h / 2 ) ) );
$full  = blob( photo( 320, 240 ) );
$small = blob( photo( 160, 120 ) );
$other = blob( photo( 320, 240, null, 60 ) );
$edges = blob( photo( 320, 240, $soft( 320, 240 ) ), 'png32' );
$dots  = ( static function (): string { $px = array(); for ( $n = 0; $n < 160 * 120; $n++ ) { $v = 255 * ( ( intdiv( $n, 160 ) + $n % 160 ) & 1 ); array_push( $px, $v, $v, $v ); } $i = new Imagick(); $i->newImage( 160, 120, 'white', 'png' ); $i->importImagePixels( 0, 0, 160, 120, 'RGB', Imagick::PIXEL_CHAR, $px ); return blob( $i, 'png8' ); } )(); // Very small as a PNG.
$src   = (string) file_get_contents( __DIR__ . '/../includes/class-ratesight-image-webp-copies.php' );

if ( $part === 0 || $part === 1 ) {
	// ── Wiring ───────────────────────────────────────────────────────────────
	site();
	Webp::register();
	$read = static fn( string $path ): string => (string) file_get_contents( __DIR__ . '/../' . $path );
	$schema = Ratesight_Options::schema()['img_webp_copies'];
	check( 'the setting is off by default, in the group of the Images tab, and the tab carries it', $schema['default'] === 0 && $schema['group'] === 'images' && str_contains( $read( 'admin/partials/tab-images.php' ), 'name="ratesight_img_webp_copies"' ) );
	check( 'wired: include list, register(), uninstall lists (record and proof), ownership list', str_contains( $read( 'ratesight.php' ), "'includes/class-ratesight-image-webp-copies.php'," ) && str_contains( $read( 'includes/class-ratesight.php' ), 'Ratesight_Image_Webp_Copies::register();' ) && in_array( KEY, Ratesight_Installation::shared_state_inventory()['postMeta'], true ) && in_array( 'ratesight_img_webp_proof', Ratesight_Installation::shared_state_inventory()['options'], true ) && str_contains( $read( 'includes/class-ratesight-connection-ownership.php' ), "'ratesight_img_webp_apply', 'ratesight_img_webp_status'," ) );
	check( 'a destructive uninstall never deletes a copy, and says so', ! str_contains( $read( 'uninstall.php' ), 'unlink' ) && str_contains( $read( 'uninstall.php' ), 'stay on disk' ) );
	check( 'nothing of its own for encoding, scoring, locking, the file list or the location', ! preg_match( '/->(writeImage|setImageFormat|resizeImage|compareImages)\(|INSERT|wp_get_image_editor|build_exif|wp_remote_/', $src ) && str_contains( $src, 'Ratesight_Image_Optimizer::reencode(' ) && str_contains( $src, 'Ratesight_Image_Optimizer::png_score(' ) && str_contains( $src, 'Ratesight_Image_Optimizer::acquire_lock()' ) && str_contains( $src, 'Ratesight_Image_Optimizer::attachment_files(' ) && str_contains( $src, 'Ratesight_Image_Optimizer::location_of_files(' ) );
	check( 'both actions are for signed-in admins only', isset( $actions['wp_ajax_ratesight_img_webp_apply'], $actions['wp_ajax_ratesight_img_webp_status'] ) && ! str_contains( $src, 'nopriv' ) && substr_count( $src, "): void {\n\t\tself::guard();" ) === 2 );
	$stranger = true; $guarded = array(); $r = apply(); $stranger = false;
	check( '... nonce first, then manage_options, else 403', $guarded === array( 'nonce', 'manage_options' ) && $r['http'] === 403 );
	check( 'showing is hooked in template_include only, nowhere else', isset( $filters['template_include']['begin'] ) === false && str_contains( $src, "add_filter( 'template_include', array( __CLASS__, 'begin' ), 0 );" ) && substr_count( $src, "add_filter( 'wp_content_img_tag'" ) === 1 && strpos( $src, "add_filter( 'wp_content_img_tag'" ) > strpos( $src, 'function begin' ) );

	// ── Off ──────────────────────────────────────────────────────────────────
	site(); add_png( 1, 'a.png', $full, $small ); unset( $options['ratesight_img_webp_copies'] );
	$before = snap_now(); $r = apply();
	check( 'off (the default): no copy is made; 409 with a plain reason', $r['http'] === 409 && str_contains( $r['message'], 'Turn on' ) && snap_now() === $before );
	$html = '<img class="wp-image-1" src="' . url( 'a.png' ) . '" srcset="' . url( 'a.png' ) . ' 320w, ' . url( 'a-small.png' ) . ' 160w" alt="A">';
	check( 'off: no filter is added while a page is printed, the page is the same byte for byte, nothing is written', page( static fn() => tag( $html, 1 ) ) === $html && $filters === array() && snap_now() === $before );
	$queries = array(); page( static fn() => tag( $html, 1 ) );
	check( 'the setting was never saved: a public page asks the database for no option because of this', $queries === array() );
	new_request(); Webp::on_delete_attachment( 1 ); Webp::delete_orphans();
	check( 'off: deleting an image without a record does nothing here', snap_now() === $before );

	// ── Making ───────────────────────────────────────────────────────────────
	site(); add_png( 1, 'a.png', $full, $small ); add_image( 2, 'b.jpg', jpg( 24, 12, 60 ) );
	$before = files_of( $uploads_base ); $meta_before = $att_meta;
	$http_log = array(); $r = pass(); $after_files = files_of( $uploads_base );
	check( 'a copy beside the full size and beside the size, under the added ending', $r['items'][0]['status'] === 'copied' && array_diff( array_keys( $after_files ), array_keys( $before ) ) == array_filter( array_keys( $after_files ), static fn( $f ) => str_ends_with( $f, '.png.webp' ) ) && count( $after_files ) === count( $before ) + 2 );
	check( 'every PNG and every other file is the same byte for byte, and so is WordPress\'s own record of the image', array_intersect_key( $after_files, $before ) === $before && $att_meta === $meta_before );
	$i = getimagesize( at( 'a.png.webp' ) ); $e = entry( 1, 'a.png' );
	check( 'a real WebP of the same dimensions, at least 10% smaller (' . strlen( $full ) . ' to ' . $e['bytes'] . ' bytes, score ' . $e['score'] . ')', $i['mime'] === 'image/webp' && $i[0] === 320 && $i[1] === 240 && filesize( at( 'a.png.webp' ) ) <= 0.9 * strlen( $full ) && $e['score'] >= Webp::MIN_SCORE );
	check( 'the record: what the PNG was, size and hash of the copy, no open intent or attempt', $e['why'] === '' && $e['src_bytes'] === strlen( $full ) && $e['src_time'] === filemtime( at( 'a.png' ) ) && $e['bytes'] === filesize( at( 'a.png.webp' ) ) && $e['hash'] === hash_file( 'sha256', at( 'a.png.webp' ) ) && ! isset( $e['intent'] ) && ! isset( $postmeta[1][ KEY ]['try'] ) );
	check( 'nothing else is left behind, and the lock is released', leftovers() === array() && $wpdb->rows === array() );
	check( 'one copy was asked for once at its own address, the smallest', $http_log === array( url( 'a-small.png.webp' ) ) && $options['ratesight_img_webp_proof']['ok'] === true );
	$before = snap_now(); $http_log = array(); $r = pass();
	check( 'run again: nothing to do, nothing written, no request', $r['items'] === array() && $r['done'] === true && snap_now() === $before && $http_log === array() );
	$c = Webp::counts();
	check( 'the count: one image, two copies, PNG and WebP bytes', $c['images'] === 1 && $c['todo'] === 0 && $c['copies'] === 2 && $c['png_bytes'] === strlen( $full ) + strlen( $small ) && $c['copy_bytes'] === filesize( at( 'a.png.webp' ) ) + filesize( at( 'a-small.png.webp' ) ) && $c['complete'] );
	$q82 = photo( 320, 240 ); $q82->setImageCompressionQuality( 82 ); $q82->setImageFormat( 'webp' );
	$q86 = photo( 320, 240 ); $q86->setImageCompressionQuality( 86 ); $q86->setImageFormat( 'webp' );
	$options['ratesight_img_opt_quality'] = 60; $options['ratesight_img_opt_enabled'] = 1; $seen = Opt::reencode( at( 'a.png' ), 'image/webp', 0, 82 );
	check( 'quality 82 whatever the setting for new uploads and WordPress\'s own default say', abs( filesize( $seen['path'] ) - strlen( $q82->getImageBlob() ) ) < 200 && strlen( $q86->getImageBlob() ) - filesize( $seen['path'] ) > 200 );
	check( '... and outside that one save the setting counts as before', Opt::filter_quality( 90, 'image/webp' ) === 60 );
	unlink( $seen['path'] );

	site(); add_png( 1, 'soft.png', $edges ); pass();
	$a = new Imagick( at( 'soft.png' ) ); $b = new Imagick( at( 'soft.png.webp' ) );
	$pa = $a->exportImagePixels( 0, 0, 320, 240, 'A', Imagick::PIXEL_CHAR ); $pb = $b->exportImagePixels( 0, 0, 320, 240, 'A', Imagick::PIXEL_CHAR );
	check( 'soft see-through edges, which the palette step leaves alone, get a copy with the same transparency (largest difference ' . max( array_map( static fn( $x, $y ) => abs( $x - $y ), $pa, $pb ) ) . ' of 255)', entry( 1, 'soft.png' )['why'] === '' && max( array_map( static fn( $x, $y ) => abs( $x - $y ), $pa, $pb ) ) <= 2 );

	// ── An image the optimizer has done ──────────────────────────────────────
	site(); $options += array( 'ratesight_img_opt_enabled' => 1, 'ratesight_img_opt_keep_original' => 1, 'ratesight_img_geo_lat' => '40.0', 'ratesight_img_geo_lng' => '-111.0' );
	$gps = static function ( string $f ): string { return preg_match( '/exif:GPSLatitude="?>?([^"<]+)/', (string) file_get_contents( $f ), $m ) ? $m[1] : ''; };
	add_png( 1, 'a.png', $full, $small ); add_png( 2, 'plain.png', $full );
	Opt::optimize_existing( 1, Opt::settings() ); clearstatcache();
	check( '(the PNG is a palette now, with its original kept)', ord( file_get_contents( at( 'a.png' ) )[25] ) === 3 && isset( $postmeta[1]['_rs_img_opt']['backups'][ DIR . 'a.png' ] ) );
	pass();
	check( 'an optimized PNG gets its copy too, from the kept original', entry( 1, 'a.png' )['why'] === '' && entry( 1, 'a.png' )['from'] === 'original' );
	check( 'the gain counts against the PNG on disk', filesize( at( 'a.png.webp' ) ) <= 0.9 * filesize( at( 'a.png' ) ) );
	check( 'the copy carries the point of its PNG; the copy of a PNG that was never optimized carries none', $gps( at( 'a.png' ) ) !== '' && $gps( at( 'a.png.webp' ) ) === $gps( at( 'a.png' ) ) && $gps( at( 'plain.png.webp' ) ) === '' );
	$postmeta[1]['_rs_img_opt']['geo_varied'] = false; unlink( at( 'a.png.webp' ) ); pass();
	check( '... and the exact point when the record says the PNG was written with that', $gps( at( 'a.png.webp' ) ) !== '' && $gps( at( 'a.png.webp' ) ) !== $gps( at( 'a.png' ) ) );
	$backup = $uploads_base . '/' . $postmeta[1]['_rs_img_opt']['backups'][ DIR . 'a.png' ];
	file_put_contents( $backup, $other ); unlink( at( 'a.png.webp' ) ); pass();
	check( 'a backup of another picture is noticed: the copy is made from the PNG', entry( 1, 'a.png' )['why'] === '' && entry( 1, 'a.png' )['from'] === 'png' );
	$near = photo( 320, 240 ); $near->modulateImage( 101, 100, 100 ); $near = blob( $near );
	site(); $options += array( 'ratesight_img_opt_enabled' => 1, 'ratesight_img_opt_keep_original' => 1 );
	add_png( 1, 'a.png', $full ); Opt::optimize_existing( 1, Opt::settings() ); file_put_contents( at( 'a.png' ), $near ); clearstatcache(); pass();
	check( 'the PNG was replaced by a picture hardly different: the kept original is of the earlier one and is not used', entry( 1, 'a.png' )['why'] === '' && entry( 1, 'a.png' )['from'] === 'png' );
	$backup = $uploads_base . '/' . $postmeta[1]['_rs_img_opt']['backups'][ DIR . 'a.png' ];
	unlink( $backup ); unlink( at( 'a.png.webp' ) ); pass();
	check( 'a missing backup: from the PNG', entry( 1, 'a.png' )['why'] === '' && entry( 1, 'a.png' )['from'] === 'png' );
	site(); $options += array( 'ratesight_img_opt_enabled' => 1, 'ratesight_img_opt_keep_original' => 1, 'ratesight_img_opt_max_edge' => 320 ); $editor_mimes['image/png'] = true;
	add_png( 1, 'large.png', blob( photo( 480, 360 ) ) ); Opt::optimize_existing( 1, Opt::settings() ); clearstatcache(); pass();
	$i = getimagesize( at( 'large.png.webp' ) );
	check( 'a full size that was scaled down: from the larger original, at the dimensions of the PNG', getimagesize( at( 'large.png' ) )[0] === 320 && $i[0] === 320 && $i[1] === 240 && entry( 1, 'large.png' )['from'] === 'original' );
}

if ( $part === 0 || $part === 2 ) {
	// ── Left alone, with the reason ──────────────────────────────────────────
	$why = static function ( string $png ): string { site(); add_png( 1, 'x.png', $png ); $r = pass(); return ( is_file( at( 'x.png.webp' ) ) ? 'COPY ' : '' ) . ( entry( 1, 'x.png' )['why'] ?? 'none' ) . ( str_contains( $r['items'][0]['message'], 'without: ' ) ? '' : ' unsaid' ) . ( leftovers() === array() ? '' : ' leftovers' ); };
	check( 'animated', $why( with_chunk( $full, 'acTL', pack( 'NN', 2, 0 ) ) ) === 'animated' );
	check( 'a stored rotation', $why( with_chunk( $full, 'eXIf', "II*\0" . pack( 'V', 8 ) . pack( 'v', 1 ) . pack( 'vvVvv', 0x0112, 3, 1, 6, 0 ) . pack( 'V', 0 ) ) ) === 'turned' );
	check( 'an unusual gamma; another set of primaries', $why( with_chunk( $full, 'gAMA', pack( 'N', 100000 ) ) ) === 'color_profile' && $why( with_chunk( $full, 'cHRM', pack( 'N8', 31270, 32900, 64000, 33000, 21000, 71000, 15000, 6000 ) ) ) === 'color_profile' );
	$gray = photo( 160, 120 ); $gray->transformImageColorspace( Imagick::COLORSPACE_GRAY );
	$profile = "test\0\0" . gzcompress( str_repeat( 'p', 200 ) );
	$gray_png = blob( clone $gray, 'png' );
	check( '(a gray PNG)', in_array( ord( $gray_png[25] ), array( 0, 4 ), true ) );
	check( 'a gray picture with a profile', $why( with_chunk( $gray_png, 'iCCP', $profile ) ) === 'color_profile' );
	check( 'the usual gamma and primaries are no reason', $why( with_chunk( with_chunk( $full, 'cHRM', pack( 'N8', 31270, 32900, 64000, 33000, 30000, 60000, 15000, 6000 ) ), 'gAMA', pack( 'N', 45455 ) ) ) === 'COPY  unsaid' );
	check( 'more pixels than the limit', $why( substr( $full, 0, 16 ) . pack( 'NN', 3000, 2001 ) . substr( $full, 24 ) ) === 'too_large' );
	check( 'too little gain', $why( $dots ) === 'little_gain' );
	check( 'a broken PNG', $why( substr( $full, 0, 4000 ) ) === 'error' );
	$palette = blob( photo( 320, 240 ), 'png8' );
	check( 'a palette PNG where the server\'s editor is GD', ( static function () use ( $palette ) { site(); add_png( 1, 'x.png', $palette ); $GLOBALS['gd'] = true; pass(); return entry( 1, 'x.png' )['why'] === 'palette_gd' && ! is_file( at( 'x.png.webp' ) ); } )() );
	check( '... with Imagick it gets its copy', ord( $palette[25] ) === 3 && $why( $palette ) === 'COPY  unsaid' );
	site(); add_png( 1, 'x.png', $full ); set_static( Opt::class, 'supports', array( 'png_palette' => false, 'image/webp' => true ) );
	$before = snap_now(); $r = apply();
	check( 'no Imagick at all (GD only): nothing could be judged, so nothing is made; a plain refusal, nothing recorded', $r['http'] === 409 && str_contains( $r['message'], 'Imagick' ) && snap_now() === $before );
	site(); add_png( 1, 'x.png', $full ); $editor_shape = array( 319, 240 ); pass();
	check( 'a result of other dimensions is not used', entry( 1, 'x.png' )['why'] === 'error' && ! is_file( at( 'x.png.webp' ) ) );
	site(); add_png( 1, 'x.png', $full );
	$m = new ReflectionMethod( Webp::class, 'encode' ); if ( PHP_VERSION_ID < 80100 ) $m->setAccessible( true );
	file_put_contents( at( 'y.png' ), $other );
	$r = $m->invoke( null, 1, at( 'y.png' ), at( 'x.png' ), at( 'y-rs-tmp-1.webp' ), Opt::settings() );
	check( 'a result that does not look like the PNG on disk is not used (score ' . $r['score'] . ')', $r['why'] === 'looks' && ! is_file( at( 'y-rs-tmp-1.webp' ) ) );
	site(); add_png( 1, 'x.png', $full ); $options['active_plugins'] = array( 'imagify/imagify.php' ); $r = apply();
	check( 'another image optimizer is active: refused by name', $r['http'] === 409 && str_contains( $r['message'], 'Imagify' ) && ! is_file( at( 'x.png.webp' ) ) );
	site(); add_png( 1, 'x.png', $full ); $postmeta[1]['_rs_img_opt_journal'] = array( 'attempts' => 1 ); $r = pass();
	check( 'an image whose optimization is unfinished is left to that', ! is_file( at( 'x.png.webp' ) ) && ! isset( $postmeta[1][ KEY ] ) && $r['done'] );
	site(); add_png( 1, 'x.png', $full ); $lock = Opt::acquire_lock(); $r = apply();
	check( 'the batch lock is the optimizer\'s: refused as busy while it is held', $r['busy'] === true && ! is_file( at( 'x.png.webp' ) ) );
	Opt::release_lock( $lock );

	// ── The disk ─────────────────────────────────────────────────────────────
	site(); add_png( 1, 'x.png', $full ); add_png( 2, 'y.png', $full ); $free_wanted = 1.0e18; $before = snap_now(); $r = apply();
	check( 'little room on the disk: paused at the first image, nothing written, nothing recorded', $r['done'] === true && str_contains( $r['message'], 'disk is full' ) && count( $r['items'] ) === 1 && snap_now() === $before );
	site(); add_png( 1, 'x.png', $full );
	$hooks['temp'] = static function () { $GLOBALS['no_temp'] = true; }; $r = apply(); unset( $GLOBALS['no_temp'] ); $hooks = array();
	check( 'the disk takes nothing: paused, not recorded against the image', $r['done'] === true && str_contains( $r['message'], 'disk is full' ) && entry( 1, 'x.png' ) === array() && ! isset( $postmeta[1][ KEY ]['try'] ) );
	$r = pass(); check( '... and with room again the copy is made', is_file( at( 'x.png.webp' ) ) );
	$whole = file_get_contents( at( 'x.png.webp' ) ); file_put_contents( at( 'cut.webp' ), substr( $whole, 0, -100 ) );
	check( 'a WebP of which the end is missing is told from a whole one', call( 'is_whole', at( 'x.png.webp' ) ) && ! call( 'is_whole', at( 'cut.webp' ) ) && getimagesize( at( 'cut.webp' ) )[0] === 320 );

	// ── A file that is not ours ──────────────────────────────────────────────
	site(); add_png( 1, 'x.png', $full, $small ); file_put_contents( at( 'x.png.webp' ), 'someone else' ); pass();
	check( 'a foreign file with the name of the copy is not overwritten, and the reason is recorded; the other size gets its copy', file_get_contents( at( 'x.png.webp' ) ) === 'someone else' && entry( 1, 'x.png' )['why'] === 'foreign' && entry( 1, 'x-small.png' )['why'] === '' );
	check( '... it is never shown', ! shown( 1, 'x.png' ) && shown( 1, 'x-small.png' ) );
	Webp::on_delete_attachment( 1 ); unlink( at( 'x.png' ) ); unlink( at( 'x-small.png' ) ); Webp::delete_orphans();
	check( '... and not deleted with the image; ours is', is_file( at( 'x.png.webp' ) ) && ! is_file( at( 'x-small.png.webp' ) ) );
	site(); add_png( 1, 'x.png', $full ); $hooks['meta'] = static function ( $id, $key, $v ) { if ( $key === KEY && isset( $v['files'][ DIR . 'x.png' ]['intent'] ) ) file_put_contents( at( 'x.png.webp' ), 'late guest' ); }; pass(); $hooks = array();
	check( 'one that appears at the last moment is not overwritten either', file_get_contents( at( 'x.png.webp' ) ) === 'late guest' && entry( 1, 'x.png' )['why'] === 'foreign' && leftovers() === array() );
	site(); add_png( 1, 'x.png', $full ); pass(); file_put_contents( at( 'x.png.webp' ), str_repeat( 'z', entry( 1, 'x.png' )['bytes'] ) ); file_put_contents( at( 'x.png' ), $other ); touch( at( 'x.png' ), time() + 5 ); pass();
	check( 'a file put over our copy, even of the same size, counts as foreign', file_get_contents( at( 'x.png.webp' ) )[0] === 'z' && entry( 1, 'x.png' )['why'] === 'foreign' );

	// ── Is it served? ────────────────────────────────────────────────────────
	$tell = static function ( callable $set ) use ( $full ): string { site(); add_png( 1, 'x.png', $full ); add_png( 2, 'y.png', $full ); $set(); $r = pass(); return ( $r['done'] ? '' : 'NOT DONE ' ) . ( shown( 1, 'x.png' ) ? 'SHOWN ' : '' ) . ( is_file( at( 'y.png.webp' ) ) ? 'WENT ON ' : '' ) . $GLOBALS['options']['ratesight_img_webp_proof']['why'] . ( str_contains( $r['message'], 'not shown on this site' ) ? '' : ' UNSAID' ); };
	check( 'the wrong content type: no copy is shown, the pass stops, with a plain reason', $tell( static function () { $GLOBALS['sent_type'] = 'application/octet-stream'; } ) === 'type' && $tell( static function () { $GLOBALS['sent_type'] = 'image/png'; } ) === 'type' );
	check( 'blocked; not reachable', $tell( static function () { $GLOBALS['sent_code'] = 403; } ) === 'status' && $tell( static function () { $GLOBALS['http_mode'] = 'down'; } ) === 'unreachable' );
	$foreign = photo( 20, 20 ); $foreign->setImageFormat( 'webp' ); $foreign = $foreign->getImageBlob();
	check( 'other bytes than the file', $tell( static function () use ( $foreign ) { $GLOBALS['http_mode'] = 'stale'; $GLOBALS['http_old'][ url( 'x.png.webp' ) ] = $foreign; } ) === 'bytes' );
	$http_mode = 'ok'; $http_old = array(); $r = pass();
	check( 'run again once the server is right: asked again, then shown, and the rest is made', shown( 1, 'x.png' ) && shown( 2, 'y.png' ) );
	$base_url = 'https://moved.test/wp-content/uploads';
	check( 'the site moved to another address: not shown until it is asked there', page( static fn() => tag( '<img src="https://moved.test/wp-content/uploads/' . DIR . 'x.png">', 1 ) ) === '<img src="https://moved.test/wp-content/uploads/' . DIR . 'x.png">' );
	$r = count_photos();
	check( '... the count says so in plain words, and the button is there to ask again although no file is left to do', $r['todo'] === 0 && $r['copies'] === 2 && str_contains( $r['proof'], 'not checked at this address' ) && $r['can_run'] === true );
	$base_url = null; $r = count_photos();
	check( 'back at the checked address: no such line, nothing left to run', $r['proof'] === '' && $r['can_run'] === false );
	unset( $options['ratesight_img_webp_proof'] ); $r = count_photos(); // A run first forgets a "no", then asks again.
	check( 'a run that ended after it forgot the last answer: the same line and the button', $r['todo'] === 0 && str_contains( $r['proof'], 'not checked at this address' ) && $r['can_run'] === true && ! shown( 1, 'x.png' ) );
	pass(); check( '... the next run asks, and the copies are shown', shown( 1, 'x.png' ) && count_photos()['can_run'] === false );
	unset( $options['ratesight_img_webp_copies'] ); check( 'the button stays off while the setting is off', count_photos()['can_run'] === false ); $options['ratesight_img_webp_copies'] = 1;
	check( 'the tab takes the button from that answer', str_contains( (string) file_get_contents( __DIR__ . '/../admin/partials/tab-images.php' ), "$( '#rs-webp-apply' ).prop( 'disabled', webpOn || ! d.can_run );" ) );
}

if ( $part === 0 || $part === 3 ) {
	// ── Showing ──────────────────────────────────────────────────────────────
	site(); add_png( 1, 'a.png', $full, $small ); add_png( 2, 'b.png', $other ); add_image( 3, 'c.jpg', jpg( 24, 12, 60 ) ); pass();
	$html = '<img class="wp-image-1" src="' . url( 'a.png' ) . '" srcset="' . url( 'a.png' ) . ' 320w, ' . url( 'a-small.png' ) . ' 160w" sizes="(max-width: 320px) 100vw, 320px" alt="see src=\'' . url( 'a.png' ) . '\'" data-src="' . url( 'a.png' ) . '">';
	$want = '<img class="wp-image-1" src="' . url( 'a.png' ) . '.webp" srcset="' . url( 'a.png' ) . '.webp 320w, ' . url( 'a-small.png' ) . '.webp 160w" sizes="(max-width: 320px) 100vw, 320px" alt="see src=\'' . url( 'a.png' ) . '\'" data-src="' . url( 'a.png' ) . '">';
	$got = page( static fn() => tag( $html, 1 ) );
	check( 'src and srcset get the copies; every other attribute, and text that looks like one, stays', $got === $want );
	check( 'counted: two addresses swapped, none missed', Webp::tally() === array( 'swapped' => 2, 'missed' => 0 ) );
	$a = array( 'src' => url( 'a.png' ), 'srcset' => url( 'a.png' ) . ' 320w, ' . url( 'a-small.png' ) . ' 160w', 'alt' => url( 'a.png' ), 'class' => 'x' );
	$got = page( static fn() => json_encode( attributes( $a, 1 ) ) );
	check( 'an image printed by the theme: the same two attributes', $got === json_encode( array( 'src' => $a['src'] . '.webp', 'srcset' => url( 'a.png' ) . '.webp 320w, ' . url( 'a-small.png' ) . '.webp 160w' ) + $a ) );
	$got = page( static function () use ( $a ) { $b = attributes( $a, 1 ); return tag( '<img class="wp-image-1" src="' . $b['src'] . '" srcset="' . $b['srcset'] . '">', 1 ); } );
	check( 'a block image that passes both hooks is swapped once', $got === '<img class="wp-image-1" src="' . url( 'a.png' ) . '.webp" srcset="' . url( 'a.png' ) . '.webp 320w, ' . url( 'a-small.png' ) . '.webp 160w">' && Webp::tally()['missed'] === 0 );
	check( 'a tag that is already swapped is left as it is', page( static fn() => tag( $want, 1 ) ) === $want && Webp::tally() === array( 'swapped' => 0, 'missed' => 0 ) );
	$same = static fn( string $src, int $id, array $kind = array() ): bool => page( static fn() => tag( '<img src="' . $src . '">', $id ), $kind ) === '<img src="' . $src . '">';
	check( 'no attachment id: the PNG stays, counted as missed', $same( url( 'a.png' ), 0 ) && Webp::tally() === array( 'swapped' => 0, 'missed' => 1 ) );
	check( 'the id of another image: the PNG stays, counted as missed (the path decides, not the class)', $same( url( 'a.png' ), 2 ) && Webp::tally()['missed'] === 1 );
	check( 'the same file name in another folder, on another host, or with a query: the PNG stays', $same( URL_BASE . '2025/01/a.png', 1 ) && $same( 'https://other.test/wp-content/uploads/' . DIR . 'a.png', 1 ) && $same( url( 'a.png' ) . '?w=100', 1 ) );
	check( 'http, no scheme, and the path alone are the same address', page( static fn() => tag( '<img src="http:' . substr( url( 'a.png' ), 6 ) . '">', 1 ) . tag( "<img src='" . substr( url( 'a.png' ), 6 ) . "'>", 1 ) . tag( '<img src="/wp-content/uploads/' . DIR . 'a.png">', 1 ) ) === '<img src="http:' . substr( url( 'a.png' ), 6 ) . '.webp">' . "<img src='" . substr( url( 'a.png' ), 6 ) . ".webp'>" . '<img src="/wp-content/uploads/' . DIR . 'a.png.webp">' );
	foreach ( array( 'admin', 'ajax', 'cron', 'feed', 'amp' ) as $kind ) check( "{$kind}: no filter is added, the PNG stays", $same( url( 'a.png' ), 1, array( $kind ) ) && $filters === array() );
	new_request(); check( 'REST and any request that never reaches a template: nothing is hooked', tag( '<img src="' . url( 'a.png' ) . '">', 1 ) === '<img src="' . url( 'a.png' ) . '">' && attributes( $a, 1 ) === $a );
	$got = page( static function () { $GLOBALS['where'] = array( 'wp_head' ); $in_head = tag( '<img src="' . url( 'a.png' ) . '">', 1 ); $GLOBALS['where'] = array(); return $in_head . tag( '<img src="' . url( 'a.png' ) . '">', 1 ); } );
	check( 'content read while the head is printed (social preview) keeps the PNG; the page after it does not', $got === '<img src="' . url( 'a.png' ) . '"><img src="' . url( 'a.png' ) . '.webp">' );
	$got = page( static function () { $t = tag( '<img src="' . url( 'a.png' ) . '">', 1 ); return apply_filters( 'wp_mail', array( 'message' => $t ) )['message']; } );
	check( 'a mail written while the page is printed gets the PNG address back', $got === '<img src="' . url( 'a.png' ) . '">' );
	$options['active_plugins'] = array( 'imagify/imagify.php' );
	check( 'another image optimizer became active: the PNG', $same( url( 'a.png' ), 1 ) ); unset( $options['active_plugins'] );
	$before = snap_now(); page( static fn() => tag( $html, 1 ) );
	check( 'showing writes nothing', snap_now() === $before );
	$options['ratesight_img_webp_copies'] = 0;
	check( 'switched off: PNG addresses at once, and the copies are still there', $same( url( 'a.png' ), 1 ) && is_file( at( 'a.png.webp' ) ) && is_file( at( 'a-small.png.webp' ) ) );
	$options['ratesight_img_webp_copies'] = 1; check( '... and on again: shown', shown( 1, 'a.png' ) );
	new_request(); Webp::begin( 't' ); $t = microtime( true ); for ( $n = 0; $n < 1000; $n++ ) { set_static( Webp::class, 'usable', array() ); clearstatcache(); tag( $html, 1 ); } $t = ( microtime( true ) - $t ) * 1000;
	check( 'cost of one tag with two files, nothing cached: ' . round( $t, 0 ) . ' microseconds', $t < 5000 );

	// ── Another site of a network, printed on the same page ──────────────────
	$first = array( $options, $postmeta, $uploads_base );
	$switch = static function ( ?array $to ) use ( $first ): void { global $options, $postmeta, $uploads_base, $base_url; list( $options, $postmeta, $uploads_base ) = $to ?? $first; $base_url = $to === null ? null : 'https://site.test/wp-content/uploads/sites/2'; };
	$there = 'https://site.test/wp-content/uploads/sites/2/' . DIR . 'a.png'; $second = $uploads_base . '/sites/2'; mkdir( $second . '/' . DIR, 0777, true ); copy( at( 'a.png' ), $second . '/' . DIR . 'a.png' );
	$both = static function ( array $site ) use ( $switch, $there ): string { return page( static function () use ( $site, $switch, $there ) { $here = tag( '<img src="' . url( 'a.png' ) . '">', 1 ); $switch( $site ); $out = $here . tag( '<img src="' . $there . '">', 1 ); $switch( null ); return $out . tag( '<img src="' . url( 'a.png' ) . '">', 1 ); } ); };
	$one = '<img src="' . url( 'a.png' ) . '.webp">';
	$proof_there = array( 'ok' => true, 'base' => md5( 'https://site.test/wp-content/uploads/sites/2' ), 'why' => '' );
	check( 'the same id and path on another site without a copy: that site keeps its PNG, this one its copy, before and after', $both( array( array( 'ratesight_img_webp_copies' => 1, 'ratesight_img_webp_proof' => $proof_there ), array(), $second ) ) === $one . '<img src="' . $there . '">' . $one );
	copy( at( 'a.png.webp' ), $second . '/' . DIR . 'a.png.webp' ); touch( $second . '/' . DIR . 'a.png', filemtime( at( 'a.png' ) ) );
	check( '... with a copy but its own setting off: the PNG', $both( array( array( 'ratesight_img_webp_copies' => 0, 'ratesight_img_webp_proof' => $proof_there ), $postmeta, $second ) ) === $one . '<img src="' . $there . '">' . $one );
	check( '... with a copy and the setting on: its copy', $both( array( array( 'ratesight_img_webp_copies' => 1, 'ratesight_img_webp_proof' => $proof_there ), $postmeta, $second ) ) === $one . '<img src="' . $there . '.webp">' . $one );

	// ── The PNG changes ──────────────────────────────────────────────────────
	$old = file_get_contents( at( 'a.png.webp' ) ); file_put_contents( at( 'a.png' ), $other ); touch( at( 'a.png' ), time() + 5 );
	check( 'edited or replaced: the PNG is shown at once, the old copy stays on disk', ! shown( 1, 'a.png' ) && file_get_contents( at( 'a.png.webp' ) ) === $old && shown( 1, 'a-small.png' ) );
	pass(); check( '... the next pass makes the copy again', shown( 1, 'a.png' ) && file_get_contents( at( 'a.png.webp' ) ) !== $old && entry( 1, 'a.png' )['hash'] === hash_file( 'sha256', at( 'a.png.webp' ) ) );
	touch( at( 'a-small.png' ), time() + 9 ); check( 'regenerated at the same size in bytes: the time tells', ! shown( 1, 'a-small.png' ) );
	$old = file_get_contents( at( 'a.png.webp' ) ); file_put_contents( at( 'a.png' ), $dots ); touch( at( 'a.png' ), time() + 20 ); pass();
	check( 'the new PNG gains too little: the PNG is shown, and the earlier copy is not removed', entry( 1, 'a.png' )['why'] === 'little_gain' && ! shown( 1, 'a.png' ) && file_get_contents( at( 'a.png.webp' ) ) === $old );
	file_put_contents( at( 'a.png' ), $full ); touch( at( 'a.png' ), time() + 30 ); pass(); check( '... it is still known as ours, so a later pass may replace it', shown( 1, 'a.png' ) );
	unlink( at( 'a.png.webp' ) ); check( 'a copy that went missing is not shown, and is made again', ! shown( 1, 'a.png' ) && pass() && shown( 1, 'a.png' ) );
	file_put_contents( at( 'a.png.webp' ), 'short' ); check( 'a copy of another size than recorded is not shown', ! shown( 1, 'a.png' ) );
	site(); $options += array( 'ratesight_img_opt_enabled' => 1, 'ratesight_img_opt_keep_original' => 1 ); add_png( 1, 'r.png', $full ); touch( at( 'r.png' ), time() - 50 );
	pass(); $first = shown( 1, 'r.png' ); Opt::optimize_existing( 1, Opt::settings() );
	check( 'compressed after the copy was made: the PNG is shown', $first && ! shown( 1, 'r.png' ) );
	touch( at( 'r.png' ), time() - 40 ); clearstatcache(); $postmeta[1]['_rs_img_opt']['bytes_after'] = filesize( at( 'r.png' ) ); pass(); $second = shown( 1, 'r.png' ); $r = Opt::rollback( 1 );
	check( 'rolled back: the PNG is shown', $second && $r['status'] === 'restored' && ! shown( 1, 'r.png' ) );
	pass(); check( '... until the next pass', shown( 1, 'r.png' ) );

	// ── Deleting ─────────────────────────────────────────────────────────────
	site(); add_png( 1, 'd.png', $full, $small ); pass();
	rename( at( 'd-small.png' ), at( 'd-other.png' ) ); $att_meta[1]['sizes']['medium']['file'] = 'd-other.png'; pass();
	check( 'sizes with new names after an edit get their copies; the copy of the earlier name stays', is_file( at( 'd-other.png.webp' ) ) && is_file( at( 'd-small.png.webp' ) ) );
	new_request(); Webp::on_delete_attachment( 1 ); $kept = is_file( at( 'd.png.webp' ) ); unset( $postmeta[1] ); unlink( at( 'd-other.png' ) ); Webp::delete_orphans();
	check( 'deleting: nothing goes before WordPress deleted the PNG; a PNG that is still there keeps its copy; earlier names are cleaned up', $kept && is_file( at( 'd.png.webp' ) ) && ! is_file( at( 'd-other.png.webp' ) ) && ! is_file( at( 'd-small.png.webp' ) ) );

	// ── One file, two attachments ────────────────────────────────────────────
	site(); add_png( 1, 's.png', $full ); add_png( 2, 's.png', $full ); $made = 0; $hooks['editor'] = static function () use ( &$made ) { $made++; }; pass();
	check( 'the second attachment of the same file takes over the copy without making it again, and both show it', $made === 1 && shown( 1, 's.png' ) && shown( 2, 's.png' ) );
	file_put_contents( at( 's.png' ), $other ); touch( at( 's.png' ), time() + 5 ); $made = 0; pass();
	check( 'after a change of the file: made once, right for both', $made === 1 && shown( 1, 's.png' ) && shown( 2, 's.png' ) );
	new_request(); Webp::on_delete_attachment( 1 ); unset( $postmeta[1], $mimes[1] ); Webp::delete_orphans();
	check( 'one of the two is deleted and the PNG stays: the other still shows the copy', shown( 2, 's.png' ) );
	$hooks = array();

	// ── A request that ends anywhere ─────────────────────────────────────────
	$at = static function ( callable $is_it ) use ( $full, $other ): array {
		global $hooks;
		site(); add_png( 1, 'k.png', $full ); touch( at( 'k.png' ), time() - 60 ); pass();
		file_put_contents( at( 'k.png' ), $other ); touch( at( 'k.png' ), time() - 30 );
		$old = file_get_contents( at( 'k.png.webp' ) ); $s = null;
		$hooks['meta'] = static function ( $id, $key, $v ) use ( &$s, $is_it ) { if ( $s === null && $key === KEY && $is_it( $v ) ) $s = snap_now(); };
		pass(); $hooks = array(); ended_at( $s );
		return array( $s, $old );
	};
	$recovers = static function (): bool { pass(); return shown( 1, 'k.png' ) && ! isset( entry( 1, 'k.png' )['intent'] ) && ! isset( $GLOBALS['postmeta'][1][ KEY ]['try'] ) && leftovers() === array(); };
	list( , $old ) = $at( static fn( $v ) => isset( $v['try'] ) && ! isset( $v['files'][ DIR . 'k.png' ]['intent'] ) );
	$tmp = $uploads_base . '/' . $postmeta[1][ KEY ]['try']['tmp']; file_put_contents( $tmp, 'half a file' );
	check( 'before the intent: the PNG is shown, the earlier copy is whole', ! shown( 1, 'k.png' ) && file_get_contents( at( 'k.png.webp' ) ) === $old );
	check( '... the next pass removes the temp file by its noted name and finishes', $recovers() && ! is_file( $tmp ) );
	list( , $old ) = $at( static fn( $v ) => isset( $v['files'][ DIR . 'k.png' ]['intent'] ) );
	check( 'between the intent and the rename: the PNG is shown, the earlier copy is whole and still ours', ! shown( 1, 'k.png' ) && file_get_contents( at( 'k.png.webp' ) ) === $old && count( leftovers() ) === 1 );
	check( '... the next pass finishes', $recovers() );
	list( $s, $old ) = $at( static fn( $v ) => isset( $v['files'][ DIR . 'k.png' ]['intent'] ) );
	rename( leftovers()[0], at( 'k.png.webp' ) ); new_request();
	check( 'after the rename, before the record: the PNG is shown though a whole new copy is there', ! shown( 1, 'k.png' ) && file_get_contents( at( 'k.png.webp' ) ) !== $old );
	$gone = snap_now();
	check( '... the next pass knows it as ours and finishes', $recovers() );
	ended_at( $gone ); Webp::on_delete_attachment( 1 ); unlink( at( 'k.png' ) ); Webp::delete_orphans();
	check( '... and if the image is deleted instead, that copy goes too', ! is_file( at( 'k.png.webp' ) ) );
	$at( static fn( $v ) => isset( $v['try'] ) ); $postmeta[1][ KEY ]['try']['n'] = Opt::MAX_ATTEMPTS; $r = pass();
	check( 'cut short twice at the same file: not tried a third time, with the reason', entry( 1, 'k.png' )['why'] === 'cut_short' && str_contains( $r['items'][0]['message'], 'ended the request' ) );
	file_put_contents( at( 'k.png' ), $full ); pass(); check( '... until the PNG changes', shown( 1, 'k.png' ) );
	site(); add_png( 1, 'k.png', $full ); $hooks['editor'] = static function ( $path ) use ( $other ) { file_put_contents( $path, $other ); touch( $path, time() + 5 ); }; $r = pass(); $hooks = array();
	check( 'the PNG changes while its copy is made: no copy, nothing judged', ! is_file( at( 'k.png.webp' ) ) && entry( 1, 'k.png' ) === array() && leftovers() === array() );
	site(); add_png( 1, 'k.png', $full ); $hooks['editor'] = static function () { $GLOBALS['wpdb']->rows['ratesight_img_opt_lock'] = ( time() + 99 ) . ':another'; }; $r = pass(); $hooks = array();
	check( 'the lock is lost meanwhile: nothing is put in place, the other holder keeps its lock', ! is_file( at( 'k.png.webp' ) ) && $r['done'] && str_ends_with( $wpdb->rows['ratesight_img_opt_lock'], ':another' ) && leftovers() === array() );

	// ── Time ─────────────────────────────────────────────────────────────────
	site(); for ( $n = 1; $n <= 5; $n++ ) add_png( $n, "t{$n}.png", $small ); add_png( 6, 't6.png', $full, $small );
	$r = pass(); check( 'a few images per request (' . $r['requests'] . ' requests for 6), all of them in the end', $r['requests'] > 1 && count( $r['items'] ) === 6 && Webp::counts()['todo'] === 0 );
	site(); add_png( 1, 't.png', $full, $small ); ini_set( 'max_execution_time', '120' ); $_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 90;
	$r = apply(); $left = is_file( at( 't-small.png.webp' ) ); $again = apply( $r['after'] ); ini_set( 'max_execution_time', '0' ); unset( $_SERVER['REQUEST_TIME_FLOAT'] );
	check( 'little time left: one file, the rest of the same image in the next request', $r['items'][0]['status'] === 'later' && $r['done'] === false && $r['after'] === 0 && ! $left && is_file( at( 't-small.png.webp' ) ) );
}

wipe_files();
echo PHP_EOL . ( $failures === 0 ? "ALL {$checks} CHECKS PASSED" : "{$failures} of {$checks} CHECKS FAILED" ) . PHP_EOL;
exit( $failures === 0 ? 0 : 1 );
