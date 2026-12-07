<?php
/**
 * 3.16.0: signed llms.txt store (GET/POST/DELETE /llms-txt) and the /llms.txt front-end handler.
 */
define( 'ABSPATH', sys_get_temp_dir() . '/rs-llms-' . getmypid() . '/' );
@mkdir( ABSPATH, 0777, true );
$options = array();
$home    = 'https://example.test/';
function get_option( $name, $default = false ) { global $options; return array_key_exists( $name, $options ) ? $options[ $name ] : $default; }
function update_option( $name, $value, $autoload = null ) { global $options; $options[ $name ] = $value; return true; }
function delete_option( $name ) { global $options; unset( $options[ $name ] ); return true; }
function home_url( $path = '' ) { global $home; return $home; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function status_header( $code ) {}
class WP_REST_Response { public function __construct( public $data, public $status ) {} }
class Route_Request {
	public function __construct( private array $body = array() ) {}
	public function get_json_params() { return $this->body; }
	public function get_body_params() { return array(); }
}
require __DIR__ . '/../includes/class-ratesight-llms-txt.php';

$failures = 0;
function check( string $name, bool $ok ): void {
	global $failures;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}

$text = "# Example Co\n\n> Plumbing in Austin.\n\n## Services\n- [Drain cleaning](https://example.test/drains/)\n";
$sha  = hash( 'sha256', $text );

$get = Ratesight_Llms_Txt::handle_get( new Route_Request() );
check( 'GET with nothing stored: not stored, no sha, site root, no physical file', $get->status === 200 && $get->data['stored'] === false && $get->data['sha256'] === null && $get->data['site_root'] === true && $get->data['physical_file'] === false );

$dry = Ratesight_Llms_Txt::handle_post( new Route_Request( array( 'path' => '/llms.txt', 'content' => $text, 'dry_run' => true ) ) );
check( 'POST dry_run reports the sha and writes nothing', $dry->status === 200 && $dry->data['dry_run'] === true && $dry->data['sha256'] === $sha && ! isset( $options[ Ratesight_Llms_Txt::OPTION ] ) );

foreach ( array( array( 'content' => '' ), array( 'content' => "   \n" ), array( 'content' => 5 ), array( 'content' => "bad\x00nul" ), array( 'content' => "\xC3\x28" ), array( 'content' => str_repeat( 'a', Ratesight_Llms_Txt::MAX_BYTES + 1 ) ), array( 'content' => $text, 'path' => '/robots.txt' ), array( 'content' => $text, 'dry_run' => 'maybe' ) ) as $i => $bad ) {
	$res = Ratesight_Llms_Txt::handle_post( new Route_Request( $bad ) );
	check( "POST refuses invalid input #{$i} with 422 and writes nothing", $res->status === 422 && $res->data['ok'] === false && ! isset( $options[ Ratesight_Llms_Txt::OPTION ] ) );
}

$post = Ratesight_Llms_Txt::handle_post( new Route_Request( array( 'path' => '/llms.txt', 'content' => $text, 'dry_run' => false ) ) );
check( 'POST (assistant payload shape) stores the text and answers ok with its sha', $post->status === 200 && $post->data['ok'] === true && $post->data['sha256'] === $sha && $post->data['after']['stored'] === true && $options[ Ratesight_Llms_Txt::OPTION ]['content'] === $text );
check( 'POST response never echoes the text itself', strpos( json_encode( $post->data ), 'Drain cleaning' ) === false );

$stale = Ratesight_Llms_Txt::handle_post( new Route_Request( array( 'content' => $text . "x\n", 'expected_sha256' => '' ) ) );
check( 'POST with a stale expected_sha256 is refused (409) and keeps the stored text', $stale->status === 409 && $stale->data['code'] === 'rs_llms_txt_changed' && $options[ Ratesight_Llms_Txt::OPTION ]['content'] === $text );

$v2 = $text . "\n## About\n- [About us](https://example.test/about/)\n";
$upd = Ratesight_Llms_Txt::handle_post( new Route_Request( array( 'content' => $v2, 'expected_sha256' => $sha ) ) );
check( 'POST with the right expected_sha256 replaces it and keeps the previous text', $upd->status === 200 && $upd->data['ok'] === true && $options[ Ratesight_Llms_Txt::OPTION ]['content'] === $v2 && $options[ Ratesight_Llms_Txt::OPTION ]['previous']['content'] === $text && $upd->data['after']['has_previous'] === true );

// Serving.
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI']    = '/llms.txt?rs_verify=123';
check( 'GET /llms.txt (query ignored) is an llms request', Ratesight_Llms_Txt::is_llms_request() === true );
ob_start(); Ratesight_Llms_Txt::send( Ratesight_Llms_Txt::stored()['content'] ); $out = ob_get_clean();
check( 'the served body is exactly the stored text', $out === $v2 );
$_SERVER['REQUEST_METHOD'] = 'HEAD';
ob_start(); Ratesight_Llms_Txt::send( $v2 ); $head = ob_get_clean();
check( 'HEAD sends no body', $head === '' && Ratesight_Llms_Txt::is_llms_request() === true );
$_SERVER['REQUEST_METHOD'] = 'POST';
check( 'POST /llms.txt is not served', Ratesight_Llms_Txt::is_llms_request() === false );
$_SERVER['REQUEST_METHOD'] = 'GET';
foreach ( array( '/llms.txt/', '/blog/llms.txt', '/llms-full.txt', '/' ) as $other ) {
	$_SERVER['REQUEST_URI'] = $other;
	check( "{$other} is not an llms request", Ratesight_Llms_Txt::is_llms_request() === false );
}

// Refusals when a stored file would not be what the domain serves.
file_put_contents( ABSPATH . 'llms.txt', "someone else's file\n" );
$phys = Ratesight_Llms_Txt::handle_post( new Route_Request( array( 'content' => $text ) ) );
check( 'a physical llms.txt in the WordPress root refuses the write (409) and says so in GET', $phys->status === 409 && $phys->data['code'] === 'rs_llms_txt_physical_file' && $options[ Ratesight_Llms_Txt::OPTION ]['content'] === $v2 && Ratesight_Llms_Txt::status()['physical_file'] === true );
unlink( ABSPATH . 'llms.txt' );
$home = 'https://example.test/wp/';
$sub  = Ratesight_Llms_Txt::handle_post( new Route_Request( array( 'content' => $text ) ) );
$_SERVER['REQUEST_URI'] = '/llms.txt';
check( 'a sub-folder install refuses the write and never serves', $sub->status === 409 && $sub->data['code'] === 'rs_llms_txt_not_site_root' && Ratesight_Llms_Txt::is_llms_request() === false );
$home = 'https://example.test/';

// DELETE.
$dd = Ratesight_Llms_Txt::handle_delete( new Route_Request( array( 'dry_run' => true ) ) );
check( 'DELETE dry_run removes nothing', $dd->status === 200 && $dd->data['would'] === 'remove' && $options[ Ratesight_Llms_Txt::OPTION ]['content'] === $v2 );
$rp = Ratesight_Llms_Txt::handle_delete( new Route_Request( array( 'restore_previous' => true ) ) );
check( 'DELETE restore_previous puts the previous text back', $rp->status === 200 && $options[ Ratesight_Llms_Txt::OPTION ]['content'] === $text && $rp->data['after']['sha256'] === $sha );
$np = Ratesight_Llms_Txt::handle_delete( new Route_Request( array( 'restore_previous' => true ) ) );
check( 'DELETE restore_previous with no previous is refused', $np->status === 409 && $np->data['code'] === 'rs_llms_txt_no_previous' );
$rm = Ratesight_Llms_Txt::handle_delete( new Route_Request() );
check( 'DELETE removes it and GET says nothing is stored', $rm->status === 200 && ! isset( $options[ Ratesight_Llms_Txt::OPTION ] ) && Ratesight_Llms_Txt::handle_get( new Route_Request() )->data['stored'] === false );

@rmdir( ABSPATH );
echo $failures === 0 ? "ALL OK\n" : "{$failures} FAILED\n";
exit( $failures === 0 ? 0 : 1 );
