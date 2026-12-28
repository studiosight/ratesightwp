<?php
/**
 * Generated service pages (ratesight_page content with a class="rs-section"
 * element) render without wpautop / shortcode_unautop; shortcodes still run;
 * everything else renders exactly as before.
 *
 * Run: php tests/test-generated-page-autop.php
 *
 * With RATESIGHT_WP_CORE=/path/to/wordpress (an unpacked wordpress.org release)
 * the real WP_Hook, wpautop, shortcode_unautop and do_shortcode are used.
 * Without it, small stand-ins with the same hook order rules are used, so the
 * wiring is still checked.
 */

$core      = rtrim( (string) getenv( 'RATESIGHT_WP_CORE' ), '/' );
$real_core = $core !== '' && is_file( $core . '/wp-includes/formatting.php' );

$checks   = 0;
$failures = 0;
function check_autop_case( string $name, bool $ok ): void {
	global $checks, $failures;
	$checks++;
	if ( ! $ok ) $failures++;
	echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL;
}

if ( $real_core ) {
	define( 'ABSPATH', $core . '/' );
	define( 'WPINC', 'wp-includes' );
	if ( is_file( $core . '/wp-includes/compat.php' ) ) {
		require_once $core . '/wp-includes/compat.php';
	}
	require $core . '/wp-includes/plugin.php';
	require $core . '/wp-includes/formatting.php';
	require $core . '/wp-includes/kses.php';
	require $core . '/wp-includes/shortcodes.php';
	echo "mode   WordPress core functions\n";
} else {
	define( 'ABSPATH', __DIR__ . '/' );
	echo "mode   stand-ins (RATESIGHT_WP_CORE not set)\n";

	// Hooks: priority order; the callbacks of one priority are a snapshot taken when
	// that priority starts (as in WP_Hook), later priorities are read live.
	$GLOBALS['rs_hooks']   = array();
	$GLOBALS['rs_current'] = array();
	function add_filter( string $hook, $cb, int $priority = 10 ): bool {
		$GLOBALS['rs_hooks'][ $hook ][ $priority ][] = $cb;
		return true;
	}
	function has_filter( string $hook, $cb = false ) {
		foreach ( $GLOBALS['rs_hooks'][ $hook ] ?? array() as $priority => $cbs ) {
			if ( in_array( $cb, $cbs, true ) ) return $priority;
		}
		return false;
	}
	function remove_filter( string $hook, $cb, int $priority = 10 ): bool {
		$cbs = $GLOBALS['rs_hooks'][ $hook ][ $priority ] ?? array();
		$at  = array_search( $cb, $cbs, true );
		if ( false === $at ) return false;
		unset( $cbs[ $at ] );
		$GLOBALS['rs_hooks'][ $hook ][ $priority ] = array_values( $cbs );
		return true;
	}
	function remove_all_filters( string $hook ): bool { unset( $GLOBALS['rs_hooks'][ $hook ] ); return true; }
	function doing_filter( string $hook ): bool { return in_array( $hook, $GLOBALS['rs_current'], true ); }
	function apply_filters( string $hook, $value ) {
		$GLOBALS['rs_current'][] = $hook;
		$done = array();
		while ( true ) {
			$left = array_diff( array_keys( $GLOBALS['rs_hooks'][ $hook ] ?? array() ), $done );
			if ( ! $left ) break;
			$priority = min( $left );
			$done[]   = $priority;
			foreach ( $GLOBALS['rs_hooks'][ $hook ][ $priority ] as $cb ) {
				$value = $cb( $value );
			}
		}
		array_pop( $GLOBALS['rs_current'] );
		return $value;
	}
	$GLOBALS['rs_shortcodes'] = array();
	function add_shortcode( string $tag, callable $cb ): void { $GLOBALS['rs_shortcodes'][ $tag ] = $cb; }
	function do_shortcode( string $content ): string {
		foreach ( $GLOBALS['rs_shortcodes'] as $tag => $cb ) {
			$content = str_replace( '[' . $tag . ']', $cb(), $content );
		}
		return $content;
	}
	// Enough of wpautop to show it ran: wraps comment lines and blank-line blocks in <p>.
	function wpautop( string $text ): string {
		$out = array();
		foreach ( preg_split( '/\n\s*\n/', trim( $text ) ) as $chunk ) {
			$chunk = (string) preg_replace( '/^(<!--.*?-->)$/m', '<p>$1</p>', $chunk );
			$out[] = preg_match( '/^<(section|div|p|h[1-6]|hr)\b/', $chunk ) ? $chunk : '<p>' . $chunk . '</p>';
		}
		return implode( "\n", $out ) . "\n";
	}
	function shortcode_unautop( string $text ): string { return $text; }
}

// ── The request (what the plugin asks WordPress) ───────────────────────────
$GLOBALS['rs_req'] = array();
function is_admin(): bool { return (bool) $GLOBALS['rs_req']['admin']; }
function is_feed(): bool { return (bool) $GLOBALS['rs_req']['feed']; }
function is_singular( $types = '' ): bool {
	$r = $GLOBALS['rs_req'];
	if ( ! $r['singular'] ) return false;
	return $types === '' || in_array( $r['type'], (array) $types, true );
}
function get_queried_object() { return $GLOBALS['rs_req']['post']; }
function has_blocks( $content = null ): bool { return str_contains( (string) $content, '<!-- wp:' ); }

require_once dirname( __DIR__ ) . '/public/class-ratesight-public.php';

$widget_tag = '<script id="ratesight-carousel-widget" src="https://go.ratesight.com/Widgets/WidgetJS.ashx?typ=5"></script>';
add_shortcode( 'rs_leave_reviews', static function () use ( $widget_tag ): string { return $widget_tag; } );

function rs_marker_after_p10( $content ) { return $content . '<!--p10-->'; }

/** A fresh request: WordPress default content filters, then the plugin's wp hook. */
function rs_request( array $req, string $stored ): void {
	$post               = new stdClass();
	$post->post_content = $stored;
	$GLOBALS['rs_req']  = $req + array( 'admin' => false, 'feed' => false, 'singular' => true, 'type' => 'ratesight_page', 'post' => $post );
	remove_all_filters( 'the_content' );
	add_filter( 'the_content', 'wpautop' );
	add_filter( 'the_content', 'shortcode_unautop' );
	add_filter( 'the_content', 'rs_marker_after_p10' ); // stands for the other core priority-10 filters
	add_filter( 'the_content', 'do_shortcode', 11 );
	$state = new ReflectionProperty( 'Ratesight_Public', 'autop_removed' );
	if ( PHP_VERSION_ID < 80100 ) $state->setAccessible( true );
	$state->setValue( null, array() );
	( new Ratesight_Public() )->maybe_skip_autop();
}
function rs_hooked(): bool {
	return false !== has_filter( 'the_content', array( 'Ratesight_Public', 'autop_off' ) );
}
function rs_without_p10( string $html ): string {
	return trim( (string) preg_replace( '#<p><!--p10--></p>|<!--p10-->#', '', $html ) );
}
function rs_empty_paragraphs( string $html ): int {
	// Literal empty or comment-only paragraphs, plus each stray </p> (a browser makes an empty <p> of it).
	$literal = preg_match_all( '#<p\b[^>]*>(?:\s|<!--.*?-->)*</p>#s', $html );
	$stray   = max( 0, substr_count( $html, '</p>' ) - preg_match_all( '#<p\b#', $html ) );
	return $literal + $stray;
}

// The generated template, shaped like what the CRM sends (comments between sections,
// bare inline elements inside divs, an empty FAQ block).
$template = <<<'HTML'
<!-- HERO -->
<section class="rs-section rs-hero">
<span class="rs-audience-message">For local businesses</span>
<h1>Service in Town</h1>
<p class="rs-hero-subtitle">Fast and friendly.</p>
<div class="rs-hero-actions">
<a class="button btn wp-block-button__link rs-btn" href="tel:+15550100">Call us</a>
<div class="rs-cta-subtitle">Open today</div>
</div>
</section>

<hr class="rs-divider">

<!-- REVIEWS -->
<section class="rs-section rs-reviews">
<h2>Reviews</h2>
<div class="rs-reviews-widget">
[rs_leave_reviews]
</div>
</section>

<!-- FAQ -->
<section class="rs-section rs-section-compact rs-faq">
<h2>Questions</h2>
<p class="rs-section-description"></p>
<div class="rs-faq-item">
<h3></h3>
<p></p>
</div>
<div class="rs-faq-item rs-faq-item-last">
<h3>How soon?</h3>
<p>Same day.</p>
</div>
</section>
HTML;
$plain = "First paragraph of an older page.\n\nSecond paragraph.";

// Baseline: what WordPress makes of each content with the plugin not involved.
rs_request( array( 'singular' => false ), $template );
$baseline_template = apply_filters( 'the_content', $template );
$baseline_plain    = apply_filters( 'the_content', $plain );
check_autop_case( 'baseline: auto-paragraphs leave empty paragraphs in the template', rs_empty_paragraphs( $baseline_template ) > 3 );
check_autop_case( 'baseline: plain text gets two paragraphs', substr_count( $baseline_plain, '<p>' ) === 2 );

// ── Marker detection ───────────────────────────────────────────────────────
check_autop_case( 'marker: class="rs-section"', Ratesight_Public::is_generated_template( '<section class="rs-section">' ) );
check_autop_case( 'marker: among other classes', Ratesight_Public::is_generated_template( '<section class="a rs-section rs-hero">' ) );
check_autop_case( 'marker: single quotes', Ratesight_Public::is_generated_template( "<section class='rs-section'>" ) );
check_autop_case( 'no marker: rs-section-description only', ! Ratesight_Public::is_generated_template( '<p class="rs-section-description">x</p>' ) );
check_autop_case( 'no marker: longer class name', ! Ratesight_Public::is_generated_template( '<div class="xrs-section">' ) );
check_autop_case( 'no marker: the words in text or another attribute', ! Ratesight_Public::is_generated_template( '<div class="a" title="rs-section">rs-section</div>' ) );
check_autop_case( 'no marker: plain text', ! Ratesight_Public::is_generated_template( $plain ) );

// ── Single ratesight_page with the template ────────────────────────────────
rs_request( array(), $template );
check_autop_case( 'template page: filters registered for this request', rs_hooked() );
$out = apply_filters( 'the_content', $template );
check_autop_case( 'template page: no paragraph added (only the two empty fields the template itself holds)', rs_empty_paragraphs( $out ) === 2 && rs_empty_paragraphs( $template ) === 2 );
$filled = str_replace( array( '<p class="rs-section-description"></p>' . "\n", "<h3></h3>\n<p></p>" ), array( '', "<h3>Where?</h3>\n<p>Here.</p>" ), $template );
check_autop_case( 'template page with every field filled: zero empty paragraphs', rs_empty_paragraphs( $filled ) === 0 && rs_empty_paragraphs( apply_filters( 'the_content', $filled ) ) === 0 );
check_autop_case( 'template page: HTML is the stored HTML, shortcode expanded', $out === str_replace( '[rs_leave_reviews]', $widget_tag, $template ) . '<!--p10-->' );
check_autop_case( 'template page: review shortcode output intact', substr_count( $out, $widget_tag ) === 1 && ! str_contains( $out, '[rs_leave_reviews]' ) );
check_autop_case( 'template page: no paragraph added around comments or inline elements', ! preg_match( '#<p>\s*(<!--|<span|<a )#', $out ) );
check_autop_case( 'template page: structure and rs-* classes kept', substr_count( $out, 'class="rs-faq-item' ) === 2 && str_contains( $out, '<p class="rs-section-description"></p>' ) && str_contains( $out, '<!-- HERO -->' ) );
check_autop_case( 'after the render: wpautop and shortcode_unautop are back at priority 10', has_filter( 'the_content', 'wpautop' ) === 10 && has_filter( 'the_content', 'shortcode_unautop' ) === 10 );
check_autop_case( 'stored content untouched', $GLOBALS['rs_req']['post']->post_content === $template );

// Other content rendered in the same request (a theme-builder header/footer layout, a widget).
// Put back, the two filters sit at the end of priority 10 (the same thing WordPress does after
// it renders block content), so compare without the stand-in for the other priority-10 filters.
check_autop_case( 'same request: other content still gets its paragraphs', rs_without_p10( apply_filters( 'the_content', $plain ) ) === rs_without_p10( $baseline_plain ) );
check_autop_case( 'same request: second render of the template is the same', apply_filters( 'the_content', $template ) === $out );

// Excerpts built from the content during this request are as before.
add_filter( 'get_the_excerpt', static function ( $text ) use ( $template ) { return apply_filters( 'the_content', $template ); } );
check_autop_case( 'excerpt on a template page: content filtered as before', rs_without_p10( apply_filters( 'get_the_excerpt', '' ) ) === rs_without_p10( $baseline_template ) );
check_autop_case( 'after the excerpt: filters still in place', has_filter( 'the_content', 'wpautop' ) === 10 && has_filter( 'the_content', 'shortcode_unautop' ) === 10 );
remove_all_filters( 'get_the_excerpt' );

// ── Left exactly as before ─────────────────────────────────────────────────
rs_request( array(), $plain );
check_autop_case( 'older ratesight_page without the marker: nothing registered', ! rs_hooked() );
check_autop_case( 'older ratesight_page without the marker: paragraphs as before', apply_filters( 'the_content', $plain ) === $baseline_plain );

foreach ( array( 'post', 'page' ) as $type ) {
	rs_request( array( 'type' => $type ), $template );
	check_autop_case( "single $type with the same HTML: nothing registered, output as before", ! rs_hooked() && apply_filters( 'the_content', $template ) === $baseline_template );
}
rs_request( array( 'singular' => false ), $template );
check_autop_case( 'archive / REST (no single view): nothing registered, output as before', ! rs_hooked() && apply_filters( 'the_content', $template ) === $baseline_template );
rs_request( array( 'feed' => true ), $template );
check_autop_case( 'feed: nothing registered, output as before', ! rs_hooked() && apply_filters( 'the_content', $template ) === $baseline_template );
rs_request( array( 'admin' => true ), $template );
check_autop_case( 'admin: nothing registered', ! rs_hooked() );
rs_request( array(), "<!-- wp:html -->\n" . $template . "\n<!-- /wp:html -->" );
check_autop_case( 'block-editor content: nothing registered (WordPress handles blocks)', ! rs_hooked() );
rs_request( array( 'post' => null ), $template );
check_autop_case( 'no queried post: nothing registered', ! rs_hooked() );

// A theme or plugin already took wpautop off: it is not put back by us.
rs_request( array(), $template );
remove_filter( 'the_content', 'wpautop' );
apply_filters( 'the_content', $template );
check_autop_case( 'wpautop removed by someone else stays removed', false === has_filter( 'the_content', 'wpautop' ) && has_filter( 'the_content', 'shortcode_unautop' ) === 10 );

// ── The hook ───────────────────────────────────────────────────────────────
$wiring = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-ratesight.php' );
check_autop_case( 'hooked on wp', (bool) preg_match( "/add_action\(\s*'wp',\s*\\\$public,\s*'maybe_skip_autop'/", $wiring ) );

echo PHP_EOL . ( $failures === 0 ? "ALL OK ($checks checks)" : "FAILED: $failures of $checks" ) . PHP_EOL;
exit( $failures === 0 ? 0 : 1 );
