<?php
/**
 * Public-facing functionality.
 *
 * Site-wide script: outputs the exact Ratesight sidebar widget tag when an OID
 * is configured. No toggles, no conditionals — it either loads or it doesn't.
 *
 * Shortcodes: [rs_leave_reviews] and [rs_all_reviews] unchanged.
 *
 * @package    Ratesight
 * @subpackage Ratesight/public
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Public {

	private const WIDGET_BASE = 'https://go.ratesight.com/Widgets/WidgetJS.ashx';

	private ?array $opts = null;

	// ── Fallback SEO title/description rendering ──────────────────────────────
	// Only fires when no recognised SEO plugin is active.
	// Renders _ratesight_meta_title via the document title filter and
	// _ratesight_meta_description as a <meta> tag.
	public static function register_fallback_seo_hooks(): void {
		// Only activate if no known SEO plugin is handling this.
		if ( Ratesight_SEO_Writer::active_plugin() !== 'none' ) return;

		add_filter( 'pre_get_document_title', static function ( string $title ): string {
			if ( ! is_singular() ) return $title;
			$rs_title = get_post_meta( get_the_ID(), '_ratesight_meta_title', true );
			return $rs_title ? (string) $rs_title : $title;
		}, 5 );

		add_action( 'wp_head', static function (): void {
			if ( ! is_singular() ) return;
			$desc = get_post_meta( get_the_ID(), '_ratesight_meta_description', true );
			if ( $desc ) {
				echo '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";
			}
		}, 5 );
	}

	// -------------------------------------------------------------------------
	// Hook callbacks
	// -------------------------------------------------------------------------

	public function register_shortcodes(): void {
		add_shortcode( 'rs_leave_reviews', array( $this, 'shortcode_leave_reviews' ) );
		add_shortcode( 'rs_all_reviews',   array( $this, 'shortcode_all_reviews'   ) );
		add_shortcode( 'rs_jobs',          array( $this, 'shortcode_jobs'          ) );
	}

	/**
	 * Output the Ratesight sidebar widget script in the footer.
	 *
	 * Prints the exact tag Ratesight requires:
	 *   <script id="ratesight-sidebar-widget"
	 *           src="https://go.ratesight.com/Widgets/WidgetJS.ashx?typ=10&oid=OID"
	 *           async></script>
	 *
	 * Using wp_footer directly rather than wp_enqueue_script so WordPress does
	 * not append -js to the id attribute, which Ratesight's CDN relies on.
	 */
	/**
	 * Suppress the post title on ratesight_page posts when the per-post or
	 * global "show title" setting is off.
	 *
	 * Uses two layers:
	 *  1. CSS injected into <head> — works for any theme (Divi, Kadence, etc.)
	 *     that renders the title via HTML we can target.
	 *  2. `the_title` filter — returns '' so themes that echo the_title()
	 *     directly also get a blank.
	 *
	 * Only fires on singular ratesight_page views on the front end.
	 */
	public function maybe_suppress_title(): void {
		if ( is_admin() || ! is_singular( 'ratesight_page' ) ) {
			return;
		}

		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return;
		}

		// Per-post meta set by Ratesight_Title_Writer (always written).
		$meta = get_post_meta( $post_id, '_ratesight_show_title', true );

		// If meta is missing (e.g. a page created before this field existed),
		// fall back to the global default.
		if ( $meta === '' || $meta === false ) {
			$meta = Ratesight_Options::get( 'default_show_title' ) ? '1' : '0';
		}

		if ( $meta !== '0' ) {
			// title should be visible, but still hide the date
			add_action( 'wp_head', static function (): void {
				echo '<style id="rs-hide-date">'
					. '.post-meta,.entry-meta,.et_pb_post_meta_wrapper,.posted-on,'
					. 'time.entry-date,.meta-date,.post-date{display:none!important;}'
					. '</style>' . "\n";
			} );
			return;
		}

		// Layer 1: CSS. Targets Divi (.entry-title), Kadence, Astra, and most
		// other themes that use standard heading classes for the post title.
		add_action( 'wp_head', static function (): void {
			echo '<style id="rs-hide-title">'
				. '.entry-title,.page-title,.post-title,.et_pb_title_container h1,'
				. 'h1.entry-title,h2.entry-title{display:none!important;}'
				. '</style>' . "\n";
		} );

		// Always hide the post date on ratesight_page posts — these are
		// SEO landing pages, not blog posts, so the date is irrelevant.
		add_action( 'wp_head', static function (): void {
			echo '<style id="rs-hide-date">'
				. '.post-meta,.entry-meta,.et_pb_post_meta_wrapper,.posted-on,'
				. 'time.entry-date,.meta-date,.post-date{display:none!important;}'
				. '</style>' . "\n";
		} );

		// Layer 2: the_title filter. Catches themes that echo get_the_title()
		// directly rather than via a wrapper element we can CSS-target.
		add_filter( 'the_title', static function ( string $title, int $id ) use ( $post_id ): string {
			return ( $id === $post_id && is_singular( 'ratesight_page' ) ) ? '' : $title;
		}, 10, 2 );
	}

	/**
	 * Since 3.16.8: generated service pages render without auto-paragraphs.
	 *
	 * The CRM template is complete block-level HTML (sections, divs, headings).
	 * wpautop wrapped its section comments and bare inline elements in <p>,
	 * which left about 18 empty paragraphs on every page. On a front-end single
	 * ratesight_page view whose stored content carries the template marker
	 * (a class="rs-section" element), wpautop and shortcode_unautop are taken
	 * off for the render of that content and put straight back, the same way
	 * WordPress does it for block content. Shortcodes (priority 11) still run.
	 *
	 * Left exactly as before: ratesight_page posts without the marker (older
	 * plain-text pages need their paragraphs), block-editor content (WordPress
	 * already handles it), every other post type, feeds, REST, admin, excerpts,
	 * and any other content rendered during the same request. Stored content
	 * is never changed.
	 */
	public function maybe_skip_autop(): void {
		if ( is_admin() || is_feed() || ! is_singular( 'ratesight_page' ) ) {
			return;
		}
		$post    = get_queried_object();
		$content = ( is_object( $post ) && isset( $post->post_content ) ) ? (string) $post->post_content : '';
		if ( ! self::is_generated_template( $content ) || has_blocks( $content ) ) {
			return;
		}
		// 9: before wpautop (10). 10: added after the WordPress defaults, so it runs
		// after them within priority 10 and before do_shortcode (11).
		add_filter( 'the_content', array( __CLASS__, 'autop_off' ), 9 );
		add_filter( 'the_content', array( __CLASS__, 'autop_restore' ), 10 );
	}

	/** The generated template marker: an element whose class list has rs-section. */
	public static function is_generated_template( string $content ): bool {
		return (bool) preg_match( '/\bclass\s*=\s*(["\'])(?:(?!\1).)*(?<![\w-])rs-section(?![\w-])/s', $content );
	}

	/** Filters taken off for the content being rendered now: callback => priority. */
	private static array $autop_removed = array();

	/** the_content, priority 9: take the two filters off for marker content only. */
	public static function autop_off( $content ) {
		if ( ! is_string( $content ) || doing_filter( 'get_the_excerpt' ) || ! self::is_generated_template( $content ) ) {
			return $content;
		}
		foreach ( array( 'wpautop', 'shortcode_unautop' ) as $callback ) {
			$priority = has_filter( 'the_content', $callback );
			// Already off (a theme, another plugin, or WordPress for block content): not ours to restore.
			if ( false !== $priority && ! isset( self::$autop_removed[ $callback ] ) ) {
				remove_filter( 'the_content', $callback, $priority );
				self::$autop_removed[ $callback ] = $priority;
			}
		}
		return $content;
	}

	/** the_content, priority 10: put back what autop_off() took off, in the same order. */
	public static function autop_restore( $content ) {
		foreach ( self::$autop_removed as $callback => $priority ) {
			add_filter( 'the_content', $callback, $priority );
		}
		self::$autop_removed = array();
		return $content;
	}

	public function enqueue_widgets(): void {
		// Don't load on admin or for logged-in users — gets in the way when editing.
		if ( is_admin() || is_user_logged_in() ) {
			return;
		}

		$code_id = trim( (string) Ratesight_Options::get( 'code_id' ) );
		if ( $code_id === '' ) {
			return;
		}

		$url = add_query_arg( array(
			'typ' => 10,
			'oid' => $code_id,
		), self::WIDGET_BASE );

		add_action( 'wp_footer', static function () use ( $url ): void {
			if ( ! wp_script_is( 'ratesight-sidebar-widget', 'done' ) ) {
				wp_register_script( 'ratesight-sidebar-widget', esc_url_raw( $url ), array(), null, true );
				wp_enqueue_script( 'ratesight-sidebar-widget' );
			}
		} );
	}

	/**
	 * Inject canonical, Open Graph, and Twitter Card meta tags for ratesight_page
	 * posts. Only fires when no SEO plugin is already handling these tags.
	 *
	 * Hooked to wp_head at priority 5 (before most SEO plugins, which use 1–2).
	 * Bails early if Yoast, RankMath, AIOSEO, or Squirrly are active.
	 */
	public function inject_rs_meta_tags(): void {
		if ( ! is_singular( 'ratesight_page' ) ) return;

		// Bail if a SEO plugin is handling this — they do a better job.
		$active = get_option( 'active_plugins', array() );
		$seo_plugins = array( 'wordpress-seo/wp-seo.php', 'rank-math/rank-math.php', 'all-in-one-seo-pack/all_in_one_seo_pack.php', 'squirrly-seo/squirrly.php' );
		foreach ( $seo_plugins as $plugin ) {
			if ( in_array( $plugin, $active, true ) ) return;
		}

		$post_id     = get_the_ID();
		$post        = get_post( $post_id );
		if ( ! $post ) return;

		$canonical   = get_permalink( $post_id );
		$title       = get_post_meta( $post_id, '_yoast_wpseo_title', true )
			?: get_post_meta( $post_id, 'rank_math_title', true )
			?: $post->post_title . ' | ' . get_bloginfo( 'name' );
		$description = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true )
			?: get_post_meta( $post_id, 'rank_math_description', true )
			?: wp_trim_words( wp_strip_all_tags( $post->post_excerpt ?: $post->post_content ), 30 );
		$image       = get_the_post_thumbnail_url( $post_id, 'large' ) ?: '';
		$site_name   = get_bloginfo( 'name' );

		add_action( 'wp_head', static function () use ( $canonical, $title, $description, $image, $site_name ): void {
			// Canonical.
			echo '<link rel="canonical" href="' . esc_url( $canonical ) . '" />' . "\n";

			// Open Graph.
			echo '<meta property="og:type"        content="website" />' . "\n";
			echo '<meta property="og:url"         content="' . esc_url( $canonical ) . '" />' . "\n";
			echo '<meta property="og:title"       content="' . esc_attr( $title ) . '" />' . "\n";
			echo '<meta property="og:description" content="' . esc_attr( $description ) . '" />' . "\n";
			echo '<meta property="og:site_name"   content="' . esc_attr( $site_name ) . '" />' . "\n";
			if ( $image ) {
				echo '<meta property="og:image" content="' . esc_url( $image ) . '" />' . "\n";
			}

			// Twitter Card.
			echo '<meta name="twitter:card"        content="' . ( $image ? 'summary_large_image' : 'summary' ) . '" />' . "\n";
			echo '<meta name="twitter:title"       content="' . esc_attr( $title ) . '" />' . "\n";
			echo '<meta name="twitter:description" content="' . esc_attr( $description ) . '" />' . "\n";
			if ( $image ) {
				echo '<meta name="twitter:image" content="' . esc_url( $image ) . '" />' . "\n";
			}
		}, 5 );
	}

	/**
	 * Enqueue a per-post stylesheet when one was supplied via the webhook
	 * `custom_css_url` field. Called on wp_enqueue_scripts.
	 */
	public function enqueue_custom_css(): void {
		if ( ! is_singular() ) {
			return;
		}
		$url = (string) get_post_meta( get_the_ID(), '_rs_custom_css_url', true );
		if ( $url === '' ) {
			return;
		}
		wp_enqueue_style( 'rs-custom-css-' . get_the_ID(), $url, array(), null );
	}

	/**
	 * Since 3.16.8: small layout fixes for the generated service page template
	 * (rs-hero / rs-btn / rs-faq markup sent by the CRM). Loaded only on a single
	 * ratesight_page view, never site-wide. Every selector is an rs-* class, so
	 * no theme element is touched. Separate from ratesight-public.css, which
	 * stays tied to the review shortcodes.
	 */
	public function enqueue_page_styles(): void {
		if ( ! is_singular( 'ratesight_page' ) ) {
			return;
		}
		wp_enqueue_style(
			'ratesight-page',
			RATESIGHT_PLUGIN_URL . 'public/css/ratesight-page.css',
			array(), RATESIGHT_VERSION
		);
	}

	/**
	 * Enqueue shortcode styles early (during wp_enqueue_scripts) so they land
	 * in <head>. Calling wp_enqueue_style inside a shortcode callback fires
	 * after wp_head has already printed, and WordPress silently drops it.
	 */
	public function maybe_enqueue_shortcode_styles(): void {
		global $post;
		if ( ! is_a( $post, 'WP_Post' ) ) {
			return;
		}
		if ( has_shortcode( $post->post_content, 'rs_leave_reviews' ) ||
		     has_shortcode( $post->post_content, 'rs_all_reviews' ) ) {
			wp_enqueue_style(
				'ratesight-public',
				RATESIGHT_PLUGIN_URL . 'public/css/ratesight-public.css',
				array(), RATESIGHT_VERSION
			);
		}
	}

	// -------------------------------------------------------------------------
	// Shortcodes
	// -------------------------------------------------------------------------

	/**
	 * Ratesight review widgets print Ratesight's exact embed tag INLINE, where
	 * the shortcode sits, instead of enqueueing a footer script:
	 *
	 *  - The typ=5 (carousel) and typ=6 (all reviews) widget scripts find their
	 *    own tag with document.getElementById( "ratesight-carousel-widget" ) /
	 *    ( "ratesight-reviews-widget" ). wp_enqueue_script prints
	 *    id="<handle>-js", the lookup returned null and the widget threw on
	 *    appendChild, so the shortcodes rendered nothing.
	 *  - Both scripts then replace that tag with their iframe in place
	 *    (parentElement.replaceChild), so the tag has to be in the post content;
	 *    a footer tag would put the reviews at the bottom of the page.
	 *
	 * The data-* attributes ask common optimizers (LiteSpeed, WP Rocket,
	 * Autoptimize, Cloudflare Rocket Loader) to leave the tag alone. An
	 * optimizer that still delays or moves it can break the widget: exclude
	 * go.ratesight.com/Widgets/WidgetJS.ashx there.
	 */
	private const REVIEWS_WIDGET_ID  = 'ratesight-reviews-widget';
	private const CAROUSEL_WIDGET_ID = 'ratesight-carousel-widget';

	/** Widget ids already printed on this page (one per page: the id must be unique). */
	private static array $printed_widgets = array();

	/** Tags built while the content was rendered before the page body: id => tag (wp_footer fallback). */
	private static array $deferred_widgets = array();

	public function shortcode_leave_reviews(): string {
		// The carousel page (go.ratesight.com carousel-reviews-widget.aspx)
		// already shows "Click the 5-Stars below to leave a review" with a
		// star link to Reviews.aspx, so no separate stars block is printed.
		return $this->inline_widget( self::CAROUSEL_WIDGET_ID, 'rs_leave_reviews', array( 'typ' => 5, 'min' => 4 ) );
	}

	public function shortcode_all_reviews(): string {
		return $this->inline_widget( self::REVIEWS_WIDGET_ID, 'rs_all_reviews', array( 'typ' => 6, 'min' => 4, 'map' => 'true' ) );
	}

	/**
	 * Build Ratesight's embed tag for one widget, once per page.
	 *
	 * @param string $id        Exact id the widget script looks up.
	 * @param string $shortcode Shortcode name, for the duplicate comment.
	 * @param array  $args      Query args before oid (typ first, as Ratesight documents it).
	 */
	private function inline_widget( string $id, string $shortcode, array $args ): string {
		$code_id = trim( (string) ( $this->opts()['code_id'] ?? '' ) );
		if ( $code_id === '' ) {
			return '';
		}

		// SEO plugins and excerpts can render the content outside the page
		// body (wp_head, get_the_excerpt). Print nothing there and do not use
		// up the once-per-page slot.
		if ( doing_action( 'wp_head' ) || doing_filter( 'get_the_excerpt' ) ) {
			return '';
		}

		if ( isset( self::$printed_widgets[ $id ] ) ) {
			return '<!-- Ratesight: [' . $shortcode . '] is already on this page; only the first one is shown. -->';
		}

		$query = array( 'typ' => $args['typ'], 'oid' => rawurlencode( $code_id ) ) + $args;
		$src   = add_query_arg( $query, self::WIDGET_BASE );
		$tag   = '<script id="' . esc_attr( $id ) . '" src="' . esc_url( $src ) . '"'
			. ' data-no-optimize="1" data-cfasync="false" data-no-defer="1"></script>';

		// Themes, SEO and social plugins also render the content before the page body (on
		// template_redirect or wp, to build a description or a cache) and throw the result away.
		// Using the slot there left the real content with only the "already on this page"
		// comment and a blank widget. Before the body nothing is printed and the slot is kept;
		// if the body never prints the tag, wp_footer prints it once.
		if ( self::is_theme_page_render() && ! self::rendering_page_body() ) {
			self::$deferred_widgets[ $id ] = $tag;
			if ( function_exists( 'has_action' ) && function_exists( 'add_action' )
				&& false === has_action( 'wp_footer', array( __CLASS__, 'print_deferred_widgets' ) ) ) {
				add_action( 'wp_footer', array( __CLASS__, 'print_deferred_widgets' ), 5 );
			}
			return '';
		}

		self::$printed_widgets[ $id ] = true;
		unset( self::$deferred_widgets[ $id ] );
		return $tag;
	}

	/**
	 * A front-end page view rendered through the theme (where wp_head, wp_body_open and wp_footer
	 * run). REST, AJAX, cron, feeds and admin renders keep printing the tag as before, and so does
	 * anything before the main query ran (WP-CLI, XML-RPC, GraphQL endpoints): a tag deferred there
	 * would never be printed, because no theme footer follows.
	 */
	private static function is_theme_page_render(): bool {
		if ( ! function_exists( 'did_action' ) || ! did_action( 'wp' ) ) {
			return false;
		}
		if ( ( function_exists( 'is_admin' ) && is_admin() )
			|| ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() )
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( isset( $GLOBALS['wp_query'] ) && function_exists( 'is_feed' ) && is_feed() ) {
			return false;
		}
		return true;
	}

	/**
	 * Is this content going into the page? Yes once the template has started loading (after
	 * template_redirect: block themes on WordPress 5.9-6.3 render the whole page before wp_head),
	 * after wp_body_open, after wp_head, or in the main loop. Renders while wp_head runs were
	 * already turned away in inline_widget(). Renders on wp or template_redirect (thrown away
	 * by the plugin or theme that made them) are not.
	 */
	private static function rendering_page_body(): bool {
		if ( ! function_exists( 'did_action' ) ) {
			return true;
		}
		if ( did_action( 'template_redirect' ) && ! doing_action( 'template_redirect' ) ) {
			return true;
		}
		if ( did_action( 'wp_body_open' ) ) {
			return true;
		}
		if ( did_action( 'wp_head' ) && ! doing_action( 'wp_head' ) ) {
			return true;
		}
		return function_exists( 'in_the_loop' ) && function_exists( 'is_main_query' ) && in_the_loop() && is_main_query();
	}

	/**
	 * wp_footer fallback: a review shortcode ran only before the page body (so its tag was never
	 * printed inline). Print each such tag once, unchanged, so the widget still loads.
	 */
	public static function print_deferred_widgets(): void {
		foreach ( self::$deferred_widgets as $id => $tag ) {
			if ( isset( self::$printed_widgets[ $id ] ) ) {
				continue;
			}
			self::$printed_widgets[ $id ] = true;
			echo $tag . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_attr() / esc_url() in inline_widget().
		}
		self::$deferred_widgets = array();
	}

	public function shortcode_jobs(): string {
		$opts    = $this->opts();
		$code_id = trim( $opts['code_id'] );
		if ( $code_id === '' ) {
			return '';
		}

		// Only emit once per page.
		if ( wp_script_is( 'worksight-jobs-widget', 'done' ) ) {
			return '';
		}
		$src = esc_url( 'https://worksight.co/scripts/jobs-page.js?ID=' . rawurlencode( $code_id ) );
		wp_register_script( 'worksight-jobs-widget', $src, array(), null, true );
		wp_enqueue_script( 'worksight-jobs-widget' );
		return '';
	}

	// -------------------------------------------------------------------------

	private function opts(): array {
		if ( null === $this->opts ) {
			$this->opts = Ratesight_Options::get_all();
		}
		return $this->opts;
	}
}
