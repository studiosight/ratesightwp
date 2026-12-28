<?php
/**
 * The generated service page stylesheet (public/css/ratesight-page.css) is
 * enqueued only on a single ratesight_page view, holds rs-* selectors only, and
 * leaves the review-widget stylesheet's rule (shortcode present) as it was.
 *
 * Run: php tests/test-page-stylesheet.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'RATESIGHT_PLUGIN_URL', 'https://example.com/wp-content/plugins/ratesight/' );
define( 'RATESIGHT_VERSION', '9.9.9.1' );

$checks   = 0;
$failures = 0;
function check_page_stylesheet_case( string $name, bool $ok ): void {
	global $checks, $failures;
	$checks++;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}

// ── Minimal WordPress stubs ────────────────────────────────────────────────
class WP_Post { public string $post_content = ''; }
$GLOBALS['rs_test_view']   = array( 'singular' => false, 'type' => 'post' );
$GLOBALS['rs_test_styles'] = array();
function is_singular( $types = '' ): bool {
	$v = $GLOBALS['rs_test_view'];
	if ( ! $v['singular'] ) return false;
	return $types === '' || in_array( $v['type'], (array) $types, true );
}
function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), $ver = false ): void {
	$GLOBALS['rs_test_styles'][ $handle ] = array( $src, $deps, $ver );
}
function has_shortcode( string $content, string $tag ): bool { return str_contains( $content, '[' . $tag ); }

require_once dirname( __DIR__ ) . '/public/class-ratesight-public.php';

function rs_styles_for( bool $singular, string $type, string $content = '' ): array {
	$GLOBALS['rs_test_view']   = array( 'singular' => $singular, 'type' => $type );
	$GLOBALS['rs_test_styles'] = array();
	$GLOBALS['post']           = new WP_Post();
	$GLOBALS['post']->post_content = $content;
	$public = new Ratesight_Public();
	$public->enqueue_page_styles();
	$public->maybe_enqueue_shortcode_styles();
	return $GLOBALS['rs_test_styles'];
}

// ── Where it loads ─────────────────────────────────────────────────────────
$s = rs_styles_for( true, 'ratesight_page' );
check_page_stylesheet_case( 'single ratesight_page: page stylesheet enqueued', isset( $s['ratesight-page'] ) );
check_page_stylesheet_case( 'it is the plugin file with the plugin version', isset( $s['ratesight-page'] ) && $s['ratesight-page'] === array( RATESIGHT_PLUGIN_URL . 'public/css/ratesight-page.css', array(), RATESIGHT_VERSION ) );
check_page_stylesheet_case( 'single ratesight_page without a review shortcode: widget stylesheet not loaded', ! isset( $s['ratesight-public'] ) );

foreach ( array( 'post', 'page', 'product' ) as $type ) {
	$s = rs_styles_for( true, $type );
	check_page_stylesheet_case( "single $type: page stylesheet not enqueued", ! isset( $s['ratesight-page'] ) );
}
$s = rs_styles_for( false, 'ratesight_page' );
check_page_stylesheet_case( 'archive / home / search (not singular): page stylesheet not enqueued', ! isset( $s['ratesight-page'] ) );

// ── Review-widget stylesheet behaves as before ─────────────────────────────
$s = rs_styles_for( true, 'post', 'Hello [rs_all_reviews]' );
check_page_stylesheet_case( 'post with a review shortcode: widget stylesheet still loads, page stylesheet does not', isset( $s['ratesight-public'] ) && ! isset( $s['ratesight-page'] ) );
$s = rs_styles_for( true, 'ratesight_page', '<section class="rs-section">[rs_leave_reviews]</section>' );
check_page_stylesheet_case( 'ratesight_page with a review shortcode: both load, each under its own handle', isset( $s['ratesight-public'], $s['ratesight-page'] ) );
$s = rs_styles_for( true, 'post', 'No shortcode' );
check_page_stylesheet_case( 'post without a shortcode: nothing loads', $s === array() );

// ── The hook ───────────────────────────────────────────────────────────────
$wiring = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-ratesight.php' );
check_page_stylesheet_case( 'hooked on wp_enqueue_scripts', (bool) preg_match( "/add_action\(\s*'wp_enqueue_scripts',\s*\\\$public,\s*'enqueue_page_styles'/", $wiring ) );

// ── The stylesheet itself ──────────────────────────────────────────────────
$css  = (string) file_get_contents( dirname( __DIR__ ) . '/public/css/ratesight-page.css' );
$bare = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $bare, $rules, PREG_SET_ORDER );
$found = array();
foreach ( $rules as $r ) {
	$found[ trim( (string) preg_replace( '/\s+/', ' ', $r[1] ) ) ] = trim( (string) preg_replace( '/\s+/', ' ', $r[2] ) );
}
check_page_stylesheet_case( 'exactly the four rules', $found === array(
	'.rs-btn'                        => 'display: inline-block;',
	'.rs-hero-actions'               => 'margin-top: 16px;',
	'.rs-section-description:empty'  => 'display: none;',
	'.rs-faq-item:has(> h3:empty)'   => 'display: none;',
) );
$scoped = true;
foreach ( array_keys( $found ) as $selector ) {
	foreach ( explode( ',', $selector ) as $one ) {
		if ( ! str_starts_with( trim( $one ), '.rs-' ) ) $scoped = false;
	}
}
check_page_stylesheet_case( 'every selector starts with an rs-* class', $scoped && $found !== array() );
check_page_stylesheet_case( 'no !important, no @import, no url()', ! preg_match( '/!important|@import|url\(/i', $bare ) );

echo PHP_EOL . ( $failures === 0 ? "ALL OK ($checks checks)" : "FAILED: $failures of $checks" ) . PHP_EOL;
exit( $failures === 0 ? 0 : 1 );
