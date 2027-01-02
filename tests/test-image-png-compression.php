<?php
/**
 * Existing PNG photos reduced to a palette (Ratesight_Image_Optimizer::compress_png() and the parts
 * of optimize_existing() and Ratesight_Image_Existing_Run around it), on real pixels. The stubs and
 * fixtures are those of test-image-existing-run.php: its code above "Wiring" is loaded as it is.
 * Every picture is computed here. Needs Imagick; without it everything is reported as skipped.
 *
 * Run: php tests/test-image-png-compression.php [part 1|2|3] (no part: all)
 */
$shared = (string) file_get_contents( __DIR__ . '/test-image-existing-run.php' );
eval( substr( $shared, 5, strpos( $shared, '// ── Wiring' ) - 5 ) ); // phpcs:ignore -- Shared test fixtures.
class Sent extends Exception { public $data; public function __construct( $data ) { parent::__construct( 'sent' ); $this->data = $data; } }
function check_ajax_referer( ...$a ) { return true; }
function current_user_can( $c ) { return true; }
function sanitize_key( $v ) { return (string) $v; }
function wp_unslash( $v ) { return $v; }
function wp_send_json_success( $data ) { throw new Sent( $data ); }
function wp_send_json_error( $data, $status = 0 ) { throw new Sent( $data ); }
if ( ! class_exists( 'Imagick' ) ) { echo "SKIPPED: Imagick is not available\n"; exit( 0 ); }
$part = (int) ( $argv[1] ?? 0 );
use Ratesight_Image_Optimizer as Opt;

/** A computed photo: slow fades, some detail; $alpha( x, y ) 0..1 or null. */
function photo( int $w, int $h, ?callable $alpha = null, int $colors = 0 ): Imagick {
	$px = array();
	for ( $y = 0; $y < $h; $y++ ) for ( $x = 0; $x < $w; $x++ ) {
		$n = ( ( $x * 7919 + $y * 104729 ) % 17 ) - 8;
		$l = 125 + 70 * sin( $x / 37 ) * cos( $y / 45 ) + $n;
		$c = array( $l + 25 * sin( $y / 60 ), $l, $l - 25 * sin( $x / 80 ) );
		foreach ( $c as $v ) $px[] = $colors ? 255 * (int) ( $v > 128 ) : max( 0, min( 255, (int) $v ) );
		$px[] = $alpha ? (int) round( 255 * max( 0, min( 1, $alpha( $x, $y ) ) ) ) : 255;
	}
	$i = new Imagick(); $i->newImage( $w, $h, 'transparent', 'png' );
	$i->importImagePixels( 0, 0, $w, $h, 'RGBA', Imagick::PIXEL_CHAR, $px );
	return $i;
}
/** A computed picture with many more colors, for a palette that has to choose. */
function vivid( int $w, int $h ): Imagick {
	$px = array();
	for ( $y = 0; $y < $h; $y++ ) for ( $x = 0; $x < $w; $x++ ) {
		$n = ( ( $x * 7919 + $y * 104729 ) % 17 ) - 8;
		foreach ( array( 130 + 55 * sin( $x / 61 ) + $n, 125 + 55 * cos( $y / 53 + $x / 140 ) + $n, 120 + 55 * sin( ( $x + $y ) / 83 ) - $n ) as $v ) $px[] = max( 0, min( 255, (int) $v ) );
	}
	$i = new Imagick(); $i->newImage( $w, $h, 'black', 'png' ); $i->importImagePixels( 0, 0, $w, $h, 'RGB', Imagick::PIXEL_CHAR, $px );
	return $i;
}
/** Put small marks (14 pixels square) of the given colors on a picture, $step apart. */
function marks( Imagick $i, array $colors, int $step, int $per_row ): Imagick {
	foreach ( $colors as $k => $color ) { $m = new Imagick(); $m->newImage( 14, 14, $color ); $i->compositeImage( $m, Imagick::COMPOSITE_OVER, 21 + ( $k % $per_row ) * $step, 21 + intdiv( $k, $per_row ) * $step ); }
	return $i;
}
/** The largest change of the average color of a mark, 0 to 255 per channel. */
function marks_changed( Imagick $from, string $png, int $n, int $step, int $per_row ): float {
	$to = new Imagick(); $to->readImageBlob( $png ); $most = 0;
	for ( $k = 0; $k < $n; $k++ ) {
		$sum = array( array( 0, 0, 0 ), array( 0, 0, 0 ) );
		foreach ( array( $from, $to ) as $j => $i ) foreach ( $i->exportImagePixels( 21 + ( $k % $per_row ) * $step, 21 + intdiv( $k, $per_row ) * $step, 14, 14, 'RGB', Imagick::PIXEL_CHAR ) as $c => $v ) $sum[ $j ][ $c % 3 ] += $v / 196;
		for ( $c = 0; $c < 3; $c++ ) $most = max( $most, abs( $sum[0][ $c ] - $sum[1][ $c ] ) );
	}
	return $most;
}
/** Images this request worked on before (the counter lives as long as the request). */
function handled( int $n ): void { if ( ! property_exists( 'Ratesight_Image_Optimizer', 'handled' ) ) return; $p = new ReflectionProperty( 'Ratesight_Image_Optimizer', 'handled' ); if ( PHP_VERSION_ID < 80100 ) $p->setAccessible( true ); $p->setValue( null, $n ); }
/** The request has used this many of its 120 seconds. */
function clock( ?int $used ): void { if ( $used === null ) { ini_set( 'max_execution_time', '0' ); unset( $_SERVER['REQUEST_TIME_FLOAT'] ); return; } ini_set( 'max_execution_time', '120' ); $_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - $used; }
function blob( Imagick $i, string $format = 'png32' ): string { $i->setImageFormat( $format ); $i->stripImage(); return clean( $i->getImageBlob() ); }
function chunk( string $type, string $data ): string { return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) ); }
/** Put a chunk right behind the header. */
function with_chunk( string $png, string $type, string $data ): string { return substr( $png, 0, 33 ) . chunk( $type, $data ) . substr( $png, 33 ); }
function chunk_types( string $png ): array { $t = array(); for ( $p = 8; $p + 12 <= strlen( $png ); $p += 12 + $n ) { $n = unpack( 'N', substr( $png, $p, 4 ) )[1]; $t[] = substr( $png, $p + 4, 4 ); } return $t; }
function color_type( string $file ): int { return ord( file_get_contents( $file, false, null, 25, 1 ) ); }
function compress( string $png ): array {
	file_put_contents( at( 'one.png' ), $png );
	$m = new ReflectionMethod( 'Ratesight_Image_Optimizer', 'compress_png' ); if ( PHP_VERSION_ID < 80100 ) $m->setAccessible( true );
	$r = $m->invoke( null, at( 'one.png' ) );
	$r['bytes'] = $r['path'] !== '' ? file_get_contents( $r['path'] ) : '';
	$r['same']  = file_get_contents( at( 'one.png' ) ) === $png;
	if ( $r['path'] !== '' ) unlink( $r['path'] );
	unlink( at( 'one.png' ) );
	return $r;
}
/** A PNG attachment: the full size and one generated size of its own. */
function add_png( int $id, string $name, string $full, string $size ): void {
	global $att_meta;
	add_image( $id, $name, $full, array(), 'image/png' );
	$file = str_replace( '.png', '-small.png', $name );
	file_put_contents( at( $file ), $size );
	$dims = getimagesize( at( $file ) );
	$att_meta[ $id ]['sizes']['medium'] = array( 'file' => $file, 'width' => $dims[0], 'height' => $dims[1], 'mime-type' => 'image/png' );
}
function site( bool $keep ): void { global $options; reset_site(); $options['ratesight_img_opt_keep_original'] = $keep ? 1 : 0; unset( $options['ratesight_img_geo_lat'], $options['ratesight_img_geo_lng'] ); }
function run_one( int $id ): array { return Opt::optimize_existing( $id, Opt::settings() ); }
function rec( int $id ): array { global $postmeta; $r = $postmeta[ $id ]['_rs_img_opt'] ?? array(); return is_array( $r ) ? $r : array(); }
function tools( bool $on ): void { $p = new ReflectionProperty( 'Ratesight_Image_Optimizer', 'supports' ); if ( PHP_VERSION_ID < 80100 ) $p->setAccessible( true ); $p->setValue( null, array( 'png_palette' => $on ) ); }
/** Optimize as the version before this one did: no PNG step, no mark. */
function optimized_before( int $id, bool $keep ): void { global $options; $was = $options['ratesight_img_opt_keep_original']; $options['ratesight_img_opt_keep_original'] = $keep ? 1 : 0; tools( false ); run_one( $id ); tools( true ); $options['ratesight_img_opt_keep_original'] = $was; }
function leftovers(): array { return glob( at( '*-rs-*' ) ) ?: array(); }

$soft  = static fn( int $w, int $h ): callable => static fn( $x, $y ) => 1.6 * ( 1 - hypot( ( $x - $w / 2 ) / ( $w / 2 ), ( $y - $h / 2 ) / ( $h / 2 ) ) );
$full  = blob( photo( 320, 240 ), 'png24' );
$small = blob( photo( 240, 180 ), 'png24' );
$edges = blob( photo( 320, 240, $soft( 320, 240 ) ) );
$flat  = blob( photo( 160, 120, null, 2 ), 'png24' );
reset_site();

if ( $part === 0 || $part === 1 ) {
	$types = array( Imagick::RESOURCETYPE_MEMORY, Imagick::RESOURCETYPE_MAP, Imagick::RESOURCETYPE_DISK );
	$now   = static fn(): array => array_map( static fn( int $t ) => Imagick::getResourceLimit( $t ), $types );
	$whole = static fn( $limit ): int => $limit >= PHP_INT_MAX ? PHP_INT_MAX : (int) $limit; // "Unlimited" does not fit an int.
	$was   = $now();
	// ── One file ─────────────────────────────────────────────────────────────
	$r = compress( $full ); $i = getimagesizefromstring( $r['bytes'] );
	check( 'a photo becomes a palette PNG of the same size in pixels, clearly smaller, with a good score (' . round( (float) $r['score'], 1 ) . ')', $r['why'] === '' && ord( $r['bytes'][25] ) === 3 && $i[0] === 320 && $i[1] === 240 && strlen( $r['bytes'] ) < 0.9 * strlen( $full ) && $r['score'] >= Opt::PNG_MIN_SCORE );
	check( 'the PNG itself is not touched by the attempt', $r['same'] );
	$r = compress( $edges );
	check( 'a wide soft see-through edge is refused by the score (' . round( (float) $r['score'], 1 ) . '), and the attempt leaves nothing behind', $r['why'] === 'soft_edges' && $r['score'] < Opt::PNG_MIN_SCORE && $r['same'] && leftovers() === array() );
	$canvas = new Imagick(); $canvas->newImage( 1000, 800, 'transparent', 'png' ); $canvas->compositeImage( photo( 320, 240, $soft( 320, 240 ) ), Imagick::COMPOSITE_OVER, 300, 300 );
	$r = compress( blob( $canvas ) );
	check( 'the same cut-out on a large empty canvas is refused too: only the visible part counts (' . round( (float) $r['score'], 1 ) . ')', $r['why'] === 'soft_edges' );
	check( '256 colors or fewer: left alone (stored in full color, as a palette, as gray)', compress( $flat )['why'] === 'few_colors' && compress( blob( photo( 160, 120 ), 'png8' ) )['why'] === 'few_colors' && ( static function () { $g = photo( 160, 120 ); $g->transformImageColorspace( Imagick::COLORSPACE_GRAY ); $g->setImageAlphaChannel( Imagick::ALPHACHANNEL_OFF ); return compress( blob( $g, 'png' ) ); } )()['why'] === 'few_colors' );
	check( '16 bits per color: left alone', compress( blob( photo( 160, 120 ), 'png48' ) )['why'] === 'sixteen_bit' );
	check( 'an animated PNG: left alone', compress( with_chunk( $full, 'acTL', pack( 'NN', 2, 0 ) ) )['why'] === 'animated' );
	ini_set( 'memory_limit', '-1' );
	check( 'more pixels than the limit: left alone before Imagick opens it', compress( substr( $full, 0, 16 ) . pack( 'NN', 3000, 2001 ) . substr( $full, 24 ) )['why'] === 'too_large' );
	check( 'a broken file: left alone, no exception', compress( substr( $full, 0, 400 ) )['why'] !== '' );
	check( 'a file that would hardly get smaller is left alone', compress( blob( photo( 160, 120 ), 'png24' ) )['why'] === 'little_gain' );
	$profile = "test\0\0" . gzcompress( str_repeat( 'p', 200 ) );
	$r = compress( with_chunk( with_chunk( $full, 'pHYs', pack( 'NNC', 2835, 2835, 1 ) ), 'iCCP', $profile ) );
	$t = chunk_types( $r['bytes'] );
	check( 'the color profile is carried over unchanged, before the palette', $r['why'] === '' && str_contains( $r['bytes'], chunk( 'iCCP', $profile ) ) && array_search( 'iCCP', $t, true ) < array_search( 'PLTE', $t, true ) && in_array( 'pHYs', $t, true ) );
	$r = compress( with_chunk( $full, 'tEXt', "Author\0Someone" ) );
	check( 'personal text is not carried over', $r['why'] === '' && ! str_contains( $r['bytes'], 'Someone' ) );
	ini_set( 'memory_limit', (string) ( memory_get_usage() + 3 * 1048576 ) ); $r = compress( $full ); ini_set( 'memory_limit', '-1' );
	check( 'not enough memory for the pixels: left alone', $r['why'] === 'too_large' );

	// Small strong colors, which the average score does not see.
	$hues = array_map( static fn( int $k ): string => 'hsl(' . ( $k * 9 ) . ',100%,' . ( 35 + 15 * ( $k % 3 ) ) . '%)', range( 0, 39 ) );
	$from = marks( vivid( 480, 360 ), $hues, 30, 10 ); $r = compress( blob( $from, 'png24' ) );
	check( 'small marks in strong colors keep their colors (largest change ' . ( $r['bytes'] === '' ? '-' : round( marks_changed( $from, $r['bytes'], 40, 30, 10 ) ) ) . ' of 255)', $r['why'] === '' && marks_changed( $from, $r['bytes'], 40, 30, 10 ) <= 20 );
	mt_srand( 7 ); $many = array(); for ( $k = 0; $k < 60; $k++ ) $many[] = sprintf( 'rgb(%d,%d,%d)', mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) );
	$png = blob( marks( vivid( 800, 600 ), $many, 20, 38 ), 'png24' ); $r = compress( $png );
	check( 'more of them than the palette can hold: refused although the score is good (' . round( (float) $r['score'], 1 ) . ')', $r['why'] === 'small_color' && $r['score'] >= Opt::PNG_MIN_SCORE && $r['same'] );

	// What Imagick may take.
	$during = null; $hooks['temp'] = static function () use ( &$during, $now ) { $during = $now(); };
	$ok     = compress( $full )['why']; $hooks = array();
	check( 'the limits of Imagick, which belong to the whole PHP process, are never changed: not during the step, not after', $ok === '' && $during === $was && $now() === $was );
	Imagick::setResourceLimit( $types[0], 200000 );
	$r = compress( $full );
	Imagick::setResourceLimit( $types[0], $whole( $was[0] ) );
	check( 'more than Imagick may hold in memory: the file is unchanged', $r['why'] === 'too_large' && $r['same'] && leftovers() === array() );

	// The second try for small colors takes as long again as the first.
	clock( 110 ); $from = blob( $from, 'png24' ); $r = compress( $from ); $late = $r['why']; $same = $r['same'];
	clock( 10 ); $r = compress( $from ); clock( null );
	check( 'too little time left for a second try: left alone instead; with time left it is made', $late === 'small_color' && $same && $r['why'] === '' );
}

if ( $part === 0 || $part === 2 ) {
	// ── An existing image, "Keep originals" on ───────────────────────────────
	site( true ); add_png( 1, 'a.png', $full, $edges ); $before = files_of( $uploads_base ); $meta_before = $att_meta[1];
	$r = run_one( 1 );
	check( 'each size is judged on its own: the photo is compressed, the soft-edged size is left byte for byte', $r['status'] === 'optimized' && color_type( at( 'a.png' ) ) === 3 && file_get_contents( at( 'a-small.png' ) ) === $edges && rec( 1 )['png_files'] === array( 'full' => 'kept', 'size:medium' => 'soft_edges' ) && rec( 1 )['png_step'] === 1 );
	check( 'the result line says what was done and why one was left: ' . $r['message'], str_contains( $r['message'], 'PNG compressed: 1 of 2' ) && str_contains( $r['message'], 'soft or see-through edges' ) );
	check( 'sizes, record and stored file size agree with the disk', $r['bytes_after'] < $r['bytes_before'] && $att_meta[1]['filesize'] === filesize( at( 'a.png' ) ) && $att_meta[1]['width'] === 320 );
	check( 'it is not offered again', Opt::candidate_ids( 5 ) === array() && Opt::candidate_count() === 0 && run_one( 1 )['message'] === 'Already optimized.' );
	Opt::rollback( 1 );
	check( 'roll back puts the exact original bytes and dimensions back and leaves no copy', file_get_contents( at( 'a.png' ) ) === $before[ at( 'a.png' ) ] && file_get_contents( at( 'a-small.png' ) ) === $edges && backups() === array() && $att_meta[1]['width'] === $meta_before['width'] );

	// A resize first, then the palette.
	site( true ); $editor_mimes = array( 'image/png' => true ); $options['ratesight_img_opt_max_edge'] = 320;
	$big = blob( photo( 640, 480 ), 'png24' ); add_png( 1, 'a.png', $big, $small ); run_one( 1 );
	check( 'an oversized PNG is resized as before and then compressed', getimagesize( at( 'a.png' ) )[0] === 320 && color_type( at( 'a.png' ) ) === 3 && rec( 1 )['resized'] === true );
	Opt::rollback( 1 );
	check( '... and rolls back to the full original', file_get_contents( at( 'a.png' ) ) === $big && $att_meta[1]['width'] === 640 );
	// A PNG of few colors grows when it is resized, because that blends new colors in.
	$few = photo( 640, 480, null, 2 ); $few->setImageType( Imagick::IMGTYPE_PALETTE ); $few = blob( $few, 'png8' ); $shrunk = new Imagick(); $shrunk->readImageBlob( $few ); $shrunk->resizeImage( 320, 240, Imagick::FILTER_TRIANGLE, 1 );
	site( true ); $editor_mimes = array( 'image/png' => true ); $options['ratesight_img_opt_max_edge'] = 320; add_png( 1, 'a.png', $few, $small ); run_one( 1 );
	check( 'an oversized PNG that resizing makes larger (' . strlen( $few ) . ' to ' . strlen( $shrunk->getImageBlob() ) . ' bytes) keeps its dimensions, is judged for the palette step as it is, and is not called resized', strlen( $shrunk->getImageBlob() ) > strlen( $few ) && getimagesize( at( 'a.png' ) )[0] === 640 && $att_meta[1]['width'] === 640 && $att_meta[1]['height'] === 480 && rec( 1 )['resized'] === false && rec( 1 )['png_files']['full'] === 'few_colors' && rec( 1 )['png_step'] === 1 && filesize( at( 'a.png' ) ) <= strlen( $few ) );

	// The location is written as before.
	site( true ); $options['ratesight_img_geo_lat'] = '40.0'; $options['ratesight_img_geo_lng'] = '-111.0'; add_png( 1, 'a.png', $full, $small ); run_one( 1 );
	check( 'location: written into the compressed files as into any other', rec( 1 )['gps'] === true && str_contains( file_get_contents( at( 'a.png' ) ), 'exif:GPSLatitude=' ) && str_contains( file_get_contents( at( 'a-small.png' ) ), 'exif:GPSLatitude=' ) && color_type( at( 'a.png' ) ) === 3 );

	// ── Not without "Keep originals", Imagick, or a sound backup ─────────────
	site( false ); add_png( 1, 'a.png', $full, $small ); $r = run_one( 1 );
	check( '"Keep originals" off: every color stays, and the line says why: ' . $r['message'], $r['status'] === 'optimized' && file_get_contents( at( 'a.png' ) ) === $full && ! isset( rec( 1 )['png_step'] ) && str_contains( $r['message'], '"Keep originals" is off' ) );
	check( '... and it is not offered again while the setting is off', Opt::candidate_count() === 0 && run_one( 1 )['status'] === 'skipped' );
	$options['ratesight_img_opt_keep_original'] = 1;
	check( '... but once, after the setting is switched on', Opt::candidate_ids( 5 ) === array( 1 ) );
	site( true ); tools( false ); add_png( 1, 'a.png', $full, $small ); $r = run_one( 1 );
	check( 'without Imagick: exactly the earlier behaviour, nothing offered or said', $r['message'] === 'Optimized.' && file_get_contents( at( 'a.png' ) ) === $full && ! isset( rec( 1 )['png_files'] ) && Opt::candidate_count() === 0 );
	site( true ); add_png( 1, 'a.png', $full, $small );
	$hooks['meta'] = static function ( $id, $key, $value ) { if ( $key === '_rs_img_opt_journal' ) foreach ( $value['backups'] as $b ) file_put_contents( Opt::uploads_absolute( $b, true ), 'damaged' ); };
	$r = run_one( 1 ); $hooks = array();
	check( 'a backup that is not a sound picture: the colors are left alone', file_get_contents( at( 'a.png' ) ) === $full && rec( 1 )['png_files']['full'] === 'no_backup' );
	site( true ); add_image( 1, 'a.jpg', jpg( 24, 12, 60 ) ); $r = run_one( 1 );
	check( 'a JPEG: no PNG step, no mark, the same line as before', $r['message'] === 'Optimized.' && ! isset( rec( 1 )['png_step'] ) && ! isset( rec( 1 )['png_files'] ) );

	// ── Cut short ────────────────────────────────────────────────────────────
	site( true ); add_png( 1, 'a.png', $full, $small ); $original = files_of( $uploads_base ); $snaps = array();
	$hooks['meta'] = static function () use ( &$snaps ) { $h = $GLOBALS['hooks']; $GLOBALS['hooks'] = array(); $snaps[] = snap(); $GLOBALS['hooks'] = $h; };
	run_one( 1 ); $hooks = array(); $final = array( file_get_contents( at( 'a.png' ) ), file_get_contents( at( 'a-small.png' ) ) );
	$whole = true; $back = true;
	foreach ( $snaps as $s ) {
		put_back( $s );
		foreach ( array( 'a.png' => 0, 'a-small.png' => 1 ) as $n => $k ) $whole = $whole && in_array( file_get_contents( at( $n ) ), array( $original[ at( $n ) ], $final[ $k ] ), true );
		if ( isset( $postmeta[1]['_rs_img_opt_rollback'] ) ) { Opt::rollback( 1 ); $back = $back && file_get_contents( at( 'a.png' ) ) === $full && file_get_contents( at( 'a-small.png' ) ) === $small; }
		else $back = $back && file_get_contents( at( 'a.png' ) ) === $full;
	}
	check( 'ended at any stored moment (' . count( $snaps ) . '): each file is the old or the new one, and roll back returns the originals', count( $snaps ) > 5 && $whole && $back );
	$half = null; foreach ( $snaps as $s ) if ( count( $s[1][1]['_rs_img_opt_journal']['done'] ?? array() ) === 1 ) { $half = $s; break; }
	put_back( $half ); $r = run_one( 1 );
	check( 'taken up again half-way: starts over from the originals and ends the same', $r['status'] === 'optimized' && file_get_contents( at( 'a.png' ) ) === $final[0] && file_get_contents( at( 'a-small.png' ) ) === $final[1] );

	// Ended in the middle of the PNG step: that step is not tried again.
	foreach ( array( 'a new image' => false, 'one optimized before' => true ) as $label => $earlier ) {
		site( true ); add_png( 1, 'a.png', $full, $small ); if ( $earlier ) optimized_before( 1, false );
		$cut = null; $hooks['temp'] = static function () use ( &$cut ) { if ( $cut === null ) { $h = $GLOBALS['hooks']; $GLOBALS['hooks'] = array(); $cut = snap(); $GLOBALS['hooks'] = $h; } };
		run_one( 1 ); put_back( $cut ); $r = run_one( 1 );
		check( "ended once while a PNG was compressed ({$label}): finished without that step, not failed, not offered again: {$r['message']}", $r['status'] === 'optimized' && file_get_contents( at( 'a.png' ) ) === $full && file_get_contents( at( 'a-small.png' ) ) === $small && rec( 1 )['png_step'] === 1 && ! isset( $postmeta[1]['_rs_img_opt_journal'] ) && ! isset( $postmeta[1]['_rs_img_opt_error'] ) && Opt::candidate_count() === 0 && str_contains( $r['message'], 'ended the request' ) );
	}

	// ── Out of time: at least one file per call, the rest later ──────────────
	site( true ); clock( 10 ); handled( 0 ); $hooks['meta'] = static function ( $id, $key, $value ) { if ( $key === '_rs_img_opt_journal' && count( $value['done'] ) === 1 ) clock( 100 ); };
	add_png( 1, 'a.png', $edges, $small ); $r = run_one( 1 ); $hooks = array(); clock( 10 );
	check( 'time used up: one file is judged, the image is still offered', rec( 1 )['png_files'] === array( 'full' => 'soft_edges' ) && ! isset( rec( 1 )['png_step'] ) && Opt::candidate_ids( 5 ) === array( 1 ) && str_contains( $r['message'], 'next round' ) );
	$r = run_one( 1 );
	check( '... the next call does the rest without judging the first again, and it is done', rec( 1 )['png_files'] == array( 'full' => 'soft_edges', 'size:medium' => 'kept' ) && isset( rec( 1 )['png_step'] ) && Opt::candidate_count() === 0 && color_type( at( 'a-small.png' ) ) === 3 );
	Opt::rollback( 1 );
	check( '... and still rolls back to the originals', file_get_contents( at( 'a.png' ) ) === $edges && file_get_contents( at( 'a-small.png' ) ) === $small && backups() === array() );

	site( true ); add_png( 1, 'a.png', $edges, $edges ); optimized_before( 1, false ); clock( 10 ); handled( 0 ); $hooks['meta'] = static function ( $id, $key, $value ) { if ( $key === '_rs_img_opt_journal' && count( $value['done'] ) === 1 ) clock( 100 ); };
	$r = run_one( 1 ); $hooks = array();
	check( 'offered again, one file refused, no time for the other: reported as still to come, not as skipped', $r['status'] === 'later' && rec( 1 )['png_files'] === array( 'full' => 'soft_edges' ) && backups() === array() );

	// The first PNG file of an image looks at the time the request has used already.
	site( true ); add_png( 1, 'a.png', $full, $small ); clock( 50 ); handled( 1 ); $r = run_one( 1 );
	check( 'after another image, with 50 of 120 seconds gone: today\'s treatment only, the PNG step waits', $r['status'] === 'optimized' && file_get_contents( at( 'a.png' ) ) === $full && Opt::candidate_ids( 5 ) === array( 1 ) && str_contains( $r['message'], 'next round' ) );
	Opt::rollback( 1 ); optimized_before( 1, false ); $r = run_one( 1 );
	check( '... an image optimized before is not touched at all, and no copy is made', $r['status'] === 'later' && file_get_contents( at( 'a.png' ) ) === $full && backups() === array() && ! isset( $postmeta[1]['_rs_img_opt_journal'] ) );
	clock( 50 ); handled( 0 ); $r = run_one( 1 );
	check( 'as the first image of a request, with more than half the time left, it is done', $r['status'] === 'optimized' && color_type( at( 'a.png' ) ) === 3 );
	site( true ); add_png( 1, 'a.png', $full, $small ); optimized_before( 1, false ); $seen = array();
	for ( $k = 0; $k < 5 && Opt::candidate_count(); $k++ ) { clock( 90 ); handled( 0 ); $seen[] = run_one( 1 )['status']; }
	check( 'always too late in the request: it waits ' . Opt::PNG_WAITS . ' times and is then tried in any case', array_slice( $seen, 0, 4 ) === array( 'later', 'later', 'later', 'optimized' ) && color_type( at( 'a.png' ) ) === 3 );
	clock( null );
}

if ( $part === 0 || $part === 3 ) {
	// ── Optimized by an earlier version: offered once more ───────────────────
	site( true ); add_png( 1, 'a.png', $full, $small ); add_png( 2, 'b.png', $edges, $flat ); add_image( 3, 'c.jpg', jpg( 24, 12, 60 ) );
	foreach ( array( 1, 2, 3 ) as $id ) optimized_before( $id, false );
	$jpeg = file_get_contents( at( 'c.jpg' ) ); $c = Opt::status_counts();
	check( 'the two PNGs are offered once more, the JPEG is not; the counts say so', Opt::candidate_ids( 9 ) === array( 1, 2 ) && $c['candidates'] === 2 && $c['png_again'] === 2 && $c['optimized'] === 1 );
	$r1 = run_one( 1 ); $r2 = run_one( 2 ); $c = Opt::status_counts();
	check( 'the photo is compressed and can be rolled back to what it was', $r1['status'] === 'optimized' && color_type( at( 'a.png' ) ) === 3 && isset( $postmeta[1]['_rs_img_opt_rollback'] ) );
	check( 'a refused one is unchanged, keeps no useless copies, and says why: ' . $r2['message'], $r2['status'] === 'skipped' && file_get_contents( at( 'b.png' ) ) === $edges && ! isset( $postmeta[2]['_rs_img_opt_rollback'] ) && ! isset( $postmeta[2]['_rs_img_opt_journal'] ) && count( backups() ) === 2 );
	check( 'neither is offered again, whether compressed or refused', Opt::candidate_ids( 9 ) === array() && $c['candidates'] === 0 && $c['png_again'] === 0 && $c['optimized'] === 3 && file_get_contents( at( 'c.jpg' ) ) === $jpeg );
	Opt::rollback( 1 );
	check( '... and roll back returns the exact bytes', file_get_contents( at( 'a.png' ) ) === $full && file_get_contents( at( 'a-small.png' ) ) === $small );

	// The oldest original stays the one to go back to.
	site( true ); $editor_mimes = array( 'image/png' => true ); $options['ratesight_img_opt_max_edge'] = 320; $big = blob( photo( 640, 480 ), 'png24' );
	add_png( 1, 'a.png', $big, $small ); optimized_before( 1, true ); $edited = 0; $hooks['editor'] = static function () use ( &$edited ) { $edited++; };
	$copies = files_of( $uploads_base . '/ratesight-originals/' . DIR ); $kept = rec( 1 )['backups']; $first = rec( 1 );
	$half = null; $hooks['meta'] = static function ( $id, $key, $value ) use ( &$half ) { if ( $half === null && $key === '_rs_img_opt_journal' && count( $value['done'] ) === 1 ) { $h = $GLOBALS['hooks']; $GLOBALS['hooks'] = array(); $half = snap(); $GLOBALS['hooks'] = $h; } };
	$r = run_one( 1 ); $hooks = array();
	check( 'only the new step runs: nothing is resized or saved again', $edited === 0 );
	check( 'a backup from the earlier run is neither overwritten nor doubled', $r['status'] === 'optimized' && color_type( at( 'a.png' ) ) === 3 && files_of( $uploads_base . '/ratesight-originals/' . DIR ) === $copies && rec( 1 )['backups'] === $kept );
	check( '... what the record says about the earlier run stays', rec( 1 )['bytes_before'] === $first['bytes_before'] && rec( 1 )['resized'] === $first['resized'] && $first['resized'] === true && rec( 1 )['prev_meta'] === $first['prev_meta'] );
	Opt::rollback( 1 );
	check( '... and roll back leads to the oldest original', file_get_contents( at( 'a.png' ) ) === $big && $att_meta[1]['width'] === 640 );
	put_back( $half ); run_one( 1 );
	check( '... also when that was cut short: taken up again it is resized and compressed from the original', getimagesize( at( 'a.png' ) )[0] === 320 && color_type( at( 'a.png' ) ) === 3 && $att_meta[1]['width'] === 320 && rec( 1 )['backups'] === $kept );
	site( true ); add_png( 1, 'a.png', $full, $small ); optimized_before( 1, true ); file_put_contents( at( 'a.png' ), $edges ); $r = run_one( 1 );
	check( 'a picture replaced since is left alone, once', $r['status'] === 'skipped' && file_get_contents( at( 'a.png' ) ) === $edges && str_contains( $r['message'], 'changed since' ) && Opt::candidate_count() === 0 );

	// A PNG optimized while it was uploaded, with a copy of the larger upload.
	site( true ); add_png( 1, 'a.png', $full, $small ); @mkdir( $uploads_base . '/ratesight-originals/' . DIR, 0777, true ); file_put_contents( $uploads_base . '/ratesight-originals/' . DIR . 'a-up.png', $big );
	$postmeta[1]['_rs_img_opt'] = array( 'v' => 1, 'mode' => 'upload', 'bytes_before' => strlen( $big ), 'bytes_after' => strlen( $full ), 'backups' => array( DIR . 'a.png' => 'ratesight-originals/' . DIR . 'a-up.png' ) );
	$r = run_one( 1 ); $done = color_type( at( 'a.png' ) ); Opt::rollback( 1 );
	check( 'an image optimized at upload: compressed, and rolls back to the copy of the upload with its dimensions', $done === 3 && file_get_contents( at( 'a.png' ) ) === $big && $att_meta[1]['width'] === 640 && file_get_contents( at( 'a-small.png' ) ) === $small );

	// ── The background run ───────────────────────────────────────────────────
	site( true ); add_png( 1, 'a.png', $full, $small ); add_png( 2, 'b.png', $edges, $edges ); add_png( 3, 'c.png', $full, $small ); optimized_before( 3, false );
	post( 'start' ); $n = run_all(); $s = status();
	check( 'background run: new and earlier PNGs are done, a refused one too, and the run ends', $s['state'] === 'done' && $s['done'] === 3 && $s['remaining'] === 0 && color_type( at( 'a.png' ) ) === 3 && color_type( at( 'c.png' ) ) === 3 && $n < 8 );
	check( '... copies stay for the images that lost colors, and only for those', count( backups() ) === 4 && isset( $postmeta[1]['_rs_img_opt_rollback'], $postmeta[3]['_rs_img_opt_rollback'] ) && ! isset( $postmeta[2]['_rs_img_opt_rollback'] ) );
	Opt::rollback( 1 ); Opt::rollback( 3 );
	check( '... which roll back exactly', file_get_contents( at( 'a.png' ) ) === $full && file_get_contents( at( 'c.png' ) ) === $full && backups() === array() );
	site( false ); add_png( 1, 'a.png', $full, $small ); add_png( 2, 'b.png', $full, $small ); optimized_before( 2, false ); post( 'start' ); run_all(); $s = status();
	check( 'background run with "Keep originals" off on the site: colors stay, no copies stay, earlier PNGs are not taken', $s['state'] === 'done' && $s['done'] === 1 && file_get_contents( at( 'a.png' ) ) === $full && backups() === array() );
	site( true ); add_png( 1, 'a.png', $full, $small ); file_put_contents( $keep = $uploads_base . '/ratesight-originals/up.png', $full );
	$postmeta[1]['_rs_img_opt'] = array( 'v' => 1, 'mode' => 'upload', 'bytes_after' => strlen( $full ), 'backups' => array( DIR . 'a.png' => 'ratesight-originals/up.png' ) );
	post( 'start' ); run_all();
	check( 'background run: an image with a copy kept at upload is left to the Images tab', is_file( $keep ) && file_get_contents( at( 'a.png' ) ) === $full && status()['state'] === 'done' );

	// Ended mid-step while it took an image optimized before.
	site( true ); add_png( 1, 'a.png', $full, $small ); optimized_before( 1, false ); post( 'start' ); $snaps = array();
	$note = static function () use ( &$snaps ) { $h = $GLOBALS['hooks']; $GLOBALS['hooks'] = array(); $snaps[] = snap(); $GLOBALS['hooks'] = $h; };
	$hooks = array( 'meta' => $note, 'option' => $note ); step(); $hooks = array();
	$good = true; $seen = array();
	foreach ( $snaps as $k => $s ) {
		put_back( $s ); age_pending(); expire_lock(); $cron[ HOOK ] = time(); run_all(); $st = status();
		$a = file_get_contents( at( 'a.png' ) ); $b = file_get_contents( at( 'a-small.png' ) );
		$restored = $a === $full && $b === $small; $new = color_type( at( 'a.png' ) ) === 3 && color_type( at( 'a-small.png' ) ) === 3 && count( backups() ) === 2 && isset( $postmeta[1]['_rs_img_opt_rollback'] );
		$seen[]   = $new ? 'new' : ( $restored ? 'old' : 'MIXED' );
		$good     = $good && ( $new || ( $restored && backups() === array() ) ) && pending() === null && ! isset( $postmeta[1]['_rs_img_opt_journal'] ); // A temp file may stay, as with any encode that is cut short.
	}
	check( 'a step ended at any stored moment (' . count( $snaps ) . '): the image ends whole, old or new, with no stray copy: ' . implode( ' ', $seen ), $good && in_array( 'new', $seen, true ) && in_array( 'old', $seen, true ) );

	// ── A full disk while a PNG is offered again ─────────────────────────────
	site( true ); add_png( 1, 'a.png', $full, $small ); optimized_before( 1, false ); $disk_full = true;
	$r = run_one( 1 );
	check( 'no room for the backup: unchanged, no failure is stored, it stays on the list', $r['status'] === 'failed' && file_get_contents( at( 'a.png' ) ) === $full && ! isset( $postmeta[1]['_rs_img_opt_error'] ) && Opt::candidate_ids( 5 ) === array( 1 ) && ! empty( $r['stuck'] ) );
	$_POST = array( 'confirm' => 'apply' ); $sent = null; try { Opt::ajax_apply(); } catch ( Sent $e ) { $sent = $e->data; }
	check( '... the button ends instead of asking forever', $sent !== null && $sent['remaining'] === 1 && $sent['done'] === true );
	post( 'start' ); $n = run_all(); $s = status();
	check( '... the background run pauses and says why; the image is not marked', $s['state'] === 'paused' && $s['reason'] === 'backup_failed' && $n < 3 && ! isset( $postmeta[1]['_rs_img_existing_skip'] ) && ! isset( $postmeta[1]['_rs_img_opt_error'] ) );
	$disk_full = false; post( 'start' ); run_all();
	check( '... and with room again it is done', status()['state'] === 'done' && status()['done'] === 1 && color_type( at( 'a.png' ) ) === 3 );
	site( true ); add_png( 1, 'a.png', $full, $small ); optimized_before( 1, false );
	$GLOBALS['no_temp'] = true; $r = run_one( 1 ); $GLOBALS['no_temp'] = false; // Its name points into a folder that does not exist.
	check( 'no room for the compressed copy: the same, and no backup is left', ! empty( $r['stuck'] ) && file_get_contents( at( 'a.png' ) ) === $full && backups() === array() && Opt::candidate_ids( 5 ) === array( 1 ) && ! isset( rec( 1 )['png_files']['full'] ) );

	// ── One image is counted once ────────────────────────────────────────────
	site( true ); add_png( 1, 'a.png', $edges, $flat ); post( 'start' ); $late = 0;
	while ( isset( $cron[ HOOK ] ) && $late < 6 ) { clock( $late === 0 ? 70 : 5 ); handled( $late === 0 ? 1 : 0 ); $late++; step(); }
	clock( null ); $s = status();
	check( 'an image that comes back for its PNG step is counted once (' . $s['done'] . ' done, ' . $s['skipped'] . ' skipped, ' . $late . ' events)', $s['state'] === 'done' && $s['done'] + $s['skipped'] === 1 && $late > 1 );
	site( true ); add_png( 1, 'a.png', $edges, $edges ); optimized_before( 1, false ); post( 'start' ); $late = 0;
	$hooks['meta'] = static function ( $id, $key, $value ) { if ( $key === '_rs_img_opt_journal' && count( $value['done'] ) === 1 ) clock( 100 ); };
	while ( isset( $cron[ HOOK ] ) && $late < 6 ) { clock( 10 ); handled( 0 ); $late++; step(); }
	$hooks = array(); clock( null ); $s = status();
	check( 'an image refused one file per event is skipped once (' . $s['skipped'] . ' skipped, ' . $late . ' events)', $s['state'] === 'done' && $s['done'] === 0 && $s['skipped'] === 1 );
	site( true ); add_png( 1, 'a.png', $full, $small ); optimized_before( 1, false ); post( 'start' ); clock( 90 ); handled( 0 ); step(); $s = status();
	check( 'an image put off for lack of time ends the event and is not counted', $s['state'] === 'running' && $s['done'] === 0 && $s['skipped'] === 0 && $s['remaining'] === 1 && pending() === null && isset( $cron[ HOOK ] ) );
	clock( null );

	site( true ); add_png( 1, 'a.png', $edges, $edges ); post( 'start' ); clock( 50 ); handled( 1 ); step(); $first = status()['done'];
	$options['ratesight_img_opt_enabled'] = 0; $cron[ HOOK ] = time(); step(); $paused = status()['state'];
	$options['ratesight_img_opt_enabled'] = 1; clock( null ); post( 'start' ); run_all(); $s = status();
	check( 'paused and resumed before its PNG step: still counted once (' . $s['done'] . ' done, ' . $s['skipped'] . ' skipped)', $first === 1 && $paused === 'paused' && $s['state'] === 'done' && $s['done'] + $s['skipped'] === 1 );

	// ── The background run ended in the middle of the PNG step ───────────────
	foreach ( array( 'a new image' => false, 'one optimized before' => true ) as $label => $earlier ) {
		site( true ); add_png( 1, 'a.png', $full, $small ); add_png( 2, 'b.png', $full, $small ); if ( $earlier ) optimized_before( 1, false ); post( 'start' );
		$cut = null; $hooks['temp'] = static function () use ( &$cut ) { if ( $cut === null ) { $h = $GLOBALS['hooks']; $GLOBALS['hooks'] = array(); $cut = snap(); $GLOBALS['hooks'] = $h; } };
		step(); put_back( $cut ); age_pending(); expire_lock(); $cron[ HOOK ] = time(); run_all(); $s = status();
		check( "ended once while a PNG was compressed ({$label}): finished without that step, no pause, the next one is compressed", $s['state'] === 'done' && $s['done'] === 2 && $s['skipped'] === 0 && file_get_contents( at( 'a.png' ) ) === $full && isset( rec( 1 )['png_step'] ) && color_type( at( 'b.png' ) ) === 3 && count( backups() ) === 2 && pending() === null );
	}

	// ── The query itself, on a real database ─────────────────────────────────
	if ( class_exists( 'SQLite3' ) ) {
		site( true ); $db = new SQLite3( ':memory:' );
		$db->exec( 'CREATE TABLE wp_posts (ID INTEGER, post_type TEXT, post_mime_type TEXT); CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT);' );
		$rows = array( 1 => array( 'image/png', array() ), 2 => array( 'image/png', array( '_rs_img_opt' => array( 'v' => 1 ) ) ), 3 => array( 'image/png', array( '_rs_img_opt' => array( 'v' => 1, 'png_step' => 1 ) ) ), 4 => array( 'image/jpeg', array( '_rs_img_opt' => array( 'v' => 1 ) ) ), 5 => array( 'image/png', array( '_rs_img_opt' => array( 'v' => 1 ), '_rs_img_opt_error' => array() ) ), 6 => array( 'image/png', array( '_rs_img_opt' => array( 'v' => 1 ), '_rs_img_opt_rollback' => 1 ) ), 7 => array( 'image/gif', array() ), 8 => array( 'image/jpeg', array() ) );
		foreach ( $rows as $id => $row ) { $db->exec( "INSERT INTO wp_posts VALUES ($id,'attachment','{$row[0]}')" ); foreach ( $row[1] as $k => $v ) $db->exec( "INSERT INTO wp_postmeta VALUES ($id,'$k','" . SQLite3::escapeString( serialize( $v ) ) . "')" ); }
		$stub = $wpdb;
		$wpdb = new class( $db ) {
			public $posts = 'wp_posts'; public $postmeta = 'wp_postmeta'; private $db;
			public function __construct( $db ) { $this->db = $db; }
			public function prepare( $sql, $args ) { return vsprintf( str_replace( '%s', "'%s'", $sql ), array_map( static fn( $a ) => SQLite3::escapeString( (string) $a ), $args ) ); }
			public function get_col( $sql ) { $o = array(); $r = $this->db->query( $sql ); while ( $x = $r->fetchArray( SQLITE3_NUM ) ) $o[] = $x[0]; return $o; }
			public function get_var( $sql ) { return $this->get_col( $sql )[0] ?? null; }
		};
		$ids = Opt::candidate_ids( 9 ); $count = Opt::candidate_count(); $run_ids = Opt::candidate_ids( 9, array( '_rs_img_opt_rollback' ) ); $options['ratesight_img_opt_keep_original'] = 0; $off = Opt::candidate_ids( 9 );
		$wpdb = $stub;
		check( 'the query: new images, and PNGs with a record but no mark; not marked, failed, other types; without the setting only new ones', $ids === array( 1, 2, 6, 8 ) && $count === 4 && $run_ids === array( 1, 2, 8 ) && $off === array( 1, 8 ) );
	} else {
		echo "skipped: SQLite3 is not available, the query was not run\n";
	}

	// ── What the owner reads ─────────────────────────────────────────────────
	$tab = (string) file_get_contents( __DIR__ . '/../admin/partials/tab-images.php' );
	check( 'the Images tab says in one sentence what happens to PNGs with the setting off, and counts them', str_contains( $tab, 'PNG photos keep all their colors, and so stay large, while "Keep originals" is off.' ) && str_contains( $tab, 'd.png_again' ) );
	check( 'never GD, and no new upload path', ! preg_match( '/\bimage(truecolortopalette|createfrom\w+|png)\s*\(/', $opt ) && substr_count( $opt, 'self::compress_png(' ) === 1 );
}

wipe_files();
echo PHP_EOL . ( $failures === 0 ? "ALL {$checks} CHECKS PASSED" : "{$failures} of {$checks} CHECKS FAILED" ) . PHP_EOL;
exit( $failures === 0 ? 0 : 1 );
