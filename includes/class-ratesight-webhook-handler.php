<?php
/**
 * REST API endpoint: POST /wp-json/ratesight/v1/create-page
 *
 * Creates the post as a draft and returns immediately.
 * Image download and publish are handled by Ratesight_Publisher via WP-Cron
 * ~15 seconds later, so the webhook response is always fast.
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Webhook_Handler {

	public function register_route() {
		register_rest_route( 'ratesight/v1', '/auth-self-test', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( 'Ratesight_Request_Auth', 'handle_self_test' ),
			'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_read' ),
		) );

		register_rest_route( 'ratesight/v1', '/connection-status', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'handle_connection_status' ),
			'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_read' ),
		) );

		// Original: create or update by slug match.
		register_rest_route( 'ratesight/v1', '/create-page', array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_request' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_mutation' ),
			),
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'handle_delete_page' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_mutation' ),
			),
		) );

		// Read or update an existing page identified by URL.
		register_rest_route( 'ratesight/v1', '/update-page', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_read_by_url' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_read' ),
				'args'                => array(
					'url' => array( 'required' => true, 'type' => 'string', 'sanitize_callback' => 'esc_url_raw' ),
				),
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_update_by_url' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_mutation' ),
			),
		) );

		// 404-recovery: set or remove a redirect. The shared request-auth policy
		// protects these mutations; Worker identity and source IP are not trusted
		// as authentication boundaries.
		register_rest_route( 'ratesight/v1', '/redirect', array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_redirect' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_mutation' ),
			),
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'handle_redirect_delete' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_mutation' ),
			),
		) );

		// Site capabilities — what this plugin+site combo supports.
		register_rest_route( 'ratesight/v1', '/capabilities', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'handle_capabilities' ),
			'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_public' ),
		) );

		// Live redirect set — the current explicit redirect map, so an external
		// audit can read real state (not a local log) and stay idempotent.
		register_rest_route( 'ratesight/v1', '/redirects', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'handle_redirects_list' ),
			'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_read' ),
		) );

		// Inbound request debug — the last ~25 requests that reached WP on these
		// routes, so an integrator can confirm their request actually arrives.
		register_rest_route( 'ratesight/v1', '/inbound-log', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'handle_inbound_log' ),
			'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_read' ),
		) );

		// Redirect serve log — all served redirects (explicit + fuzzy) since a timestamp.
		register_rest_route( 'ratesight/v1', '/redirects-log', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'handle_redirects_log' ),
			'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_read' ),
			'args'                => array(
				'since' => array(
					'required' => false,
					'type'     => 'string',
					'default'  => '',
				),
				'limit' => array(
					'required' => false,
					'type'     => 'integer',
					'default'  => 100,
				),
			),
		) );
	}

	/**
	 * Repair non-UTF-8 request bodies on ratesight routes before WordPress
	 * rejects them with rest_invalid_json ("Malformed UTF-8 characters").
	 *
	 * Integrations that emit Windows-1252 "smart" quotes/dashes (’ – —) would
	 * otherwise 400 at the core JSON layer — before this plugin runs — so the
	 * request never reaches create-page and never lands in the activity log.
	 * Valid UTF-8 bodies are left untouched; only invalid ones are converted
	 * from Windows-1252 (the common culprit) so the JSON parses cleanly.
	 *
	 * Hooked to rest_pre_dispatch (runs before body validation). set_body()
	 * resets the request's cached JSON parse, so the repaired body is used.
	 */
	public static function repair_body_encoding( $result, $server, $request ) {
		if ( ! ( $request instanceof \WP_REST_Request ) ) {
			return $result;
		}
		$route = (string) $request->get_route();
		if ( strpos( $route, '/ratesight/v1/' ) !== 0 ) {
			return $result;
		}

		$method = $request->get_method();
		$body   = $request->get_body();

		// Diagnostic: record every inbound write at the WordPress boundary, so a
		// request that reaches WP is ALWAYS visible — even if it fails before the
		// normal activity log, or if a security layer would otherwise hide it.
		// If this line never appears when the integration sends, the request is
		// being blocked before WordPress (nginx / WAF / wrong URL), not here.
		if ( in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
			$utf8_ok = function_exists( 'mb_check_encoding' ) && mb_check_encoding( (string) $body, 'UTF-8' );
				error_log( sprintf(  // phpcs:ignore
					'[Ratesight] inbound %s %s ct=%s bytes=%d body_sha256=%s utf8=%s',
					$method,
					$route,
					(string) ( $request->get_header( 'content_type' ) ?: '?' ),
					strlen( (string) $body ),
					hash( 'sha256', (string) $body ),
					$utf8_ok ? 'ok' : 'bad'
			) );
		}

		// Capture a rolling record of inbound requests (readable via /inbound-log)
		// so what actually reaches WordPress can be inspected without server log
		// access. Skip the debug endpoint itself to avoid self-noise.
		if ( strpos( $route, '/ratesight/v1/inbound-log' ) !== 0 ) {
			$log = get_option( 'ratesight_inbound_log', array() );
			if ( ! is_array( $log ) ) {
				$log = array();
			}
				$log[] = array(
					'time'         => current_time( 'mysql' ),
					'method'       => $method,
					'route'        => $route,
					'content_type' => (string) ( $request->get_header( 'content_type' ) ?: '' ),
					'bytes'        => strlen( (string) $body ),
					'body_sha256'  => hash( 'sha256', (string) $body ),
					'utf8'         => ( function_exists( 'mb_check_encoding' ) && mb_check_encoding( (string) $body, 'UTF-8' ) ) ? 'ok' : 'bad',
				);
			update_option( 'ratesight_inbound_log', array_slice( $log, -25 ), false );
		}

		// Repair non-UTF-8 bodies so WP doesn't reject them with rest_invalid_json.
		if ( $body !== '' && function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $body, 'UTF-8' ) ) {
			$request->set_body( mb_convert_encoding( $body, 'UTF-8', 'Windows-1252' ) );
		}
		return $result;
	}

	/**
	 * GET /wp-json/ratesight/v1/inbound-log
	 * Returns the last ~25 inbound requests that reached WordPress on the
	 * ratesight/v1 routes (method, route, size, encoding, and body digest) plus
	 * sanitized request-auth outcomes. Lets an integrator confirm whether a request arrives
	 * — if a send doesn't show up here but does in nginx's access log, it's being
	 * blocked between nginx and PHP.
	 */
	public function handle_inbound_log( \WP_REST_Request $request ): \WP_REST_Response {
		$log      = get_option( 'ratesight_inbound_log', array() );
		$auth_log = get_option( 'ratesight_auth_audit', array() );
		return new \WP_REST_Response( array(
			'count'        => is_array( $log ) ? count( $log ) : 0,
			'entries'      => is_array( $log ) ? array_values( $log ) : array(),
			'auth_entries' => is_array( $auth_log ) ? array_values( $auth_log ) : array(),
		), 200 );
	}

	// -------------------------------------------------------------------------
	// Main handler
	// -------------------------------------------------------------------------

	/**
	 * DELETE /wp-json/ratesight/v1/create-page
	 * Body: { url } OR { slug }, optional dry_run
	 * PERMANENTLY deletes a single RS page (or any post type) by URL or slug —
	 * this bypasses the trash and cannot be undone. Prefer POST /trash-page,
	 * which is recoverable.
	 *
	 * dry_run:true resolves the post and reports what WOULD be deleted without
	 * writing. Before 3.2.19 this endpoint accepted dry_run and deleted anyway.
	 */
	public function handle_delete_page( \WP_REST_Request $request ): \WP_REST_Response {
		$data    = $request->get_json_params() ?: $request->get_body_params();
		$dry_run = filter_var( $data['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ?? false;

		$post_id = 0;

		// Resolve by URL first, then slug.
		if ( ! empty( $data['url'] ) ) {
			$post_id = $this->resolve_post_id( esc_url_raw( $data['url'] ) );
		} elseif ( ! empty( $data['slug'] ) ) {
			$slug    = sanitize_title( $data['slug'] );
			$post    = get_page_by_path( $slug, OBJECT, array( 'ratesight_page', 'page', 'post' ) );
			$post_id = $post ? (int) $post->ID : 0;
		}

		if ( ! $post_id ) {
			return new \WP_REST_Response( array(
				'ok'      => false,
				'dry_run' => $dry_run,
				'message' => 'No post found for the given url or slug.',
			), 404 );
		}

		$title = get_the_title( $post_id );

		if ( $dry_run ) {
			return new \WP_REST_Response( array(
				'ok'            => true,
				'dry_run'       => true,
				'deleted'       => false,
				'id'            => $post_id,
				'title'         => $title,
				'status_before' => (string) get_post_status( $post_id ),
				'status_after'  => (string) get_post_status( $post_id ),
				'message'       => "Dry run: post #{$post_id} ({$title}) would be PERMANENTLY deleted. Use POST /trash-page for a recoverable removal.",
			), 200 );
		}

		$deleted = wp_delete_post( $post_id, true ); // true = skip trash

		if ( ! $deleted ) {
			return new \WP_REST_Response( array(
				'ok'      => false,
				'message' => "Failed to delete post #{$post_id}.",
			), 500 );
		}

		Ratesight_Logger::log_update(
			Ratesight_Logger::log_pending( "Deleted: {$title}", '', wp_json_encode( $data ) ),
			$post_id,
			Ratesight_Logger::STATUS_MODIFIED,
			"Post #{$post_id} ({$title}) permanently deleted via API."
		);

		return new \WP_REST_Response( array(
			'ok'      => true,
			'dry_run' => false,
			'deleted' => true,
			'id'      => $post_id,
			'title'   => $title,
		), 200 );
	}

	public function handle_request( \WP_REST_Request $request ) {
		try {
			return $this->do_handle_request( $request );
		} catch ( \Throwable $e ) {
			$message = 'create-page fatal: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine();
			Ratesight_Logger::log_error( $message, null, '', $request->get_body() );
			return new \WP_REST_Response( array( 'ok' => false, 'message' => $message ), 500 );
		}
	}

	private function do_handle_request( \WP_REST_Request $request ) {
		// get_sample_permalink() and other admin helpers aren't loaded during REST requests.
		if ( ! function_exists( 'get_sample_permalink' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$raw_payload = $request->get_body();
		$data        = $request->get_json_params() ?: $request->get_body_params();

		// 1. Validate.
		$validation = $this->validate_payload( $data );
		if ( is_wp_error( $validation ) ) {
			Ratesight_Logger::log_error( $validation->get_error_message(), null, '', $raw_payload );
			return new \WP_REST_Response( array( 'ok' => false, 'message' => $validation->get_error_message() ), 422 );
		}

		// 1b. Unsigned draft creation (3.14.0). The auth layer admitted this request
		//     without a signature only for a NEW DRAFT: refuse anything that names an
		//     existing post, and below force draft status, force creation under a
		//     unique slug, and skip writes that reach beyond the new draft.
		$unsigned_request_id = class_exists( 'Ratesight_Request_Auth' ) ? Ratesight_Request_Auth::unsigned_draft_request_id( $request ) : null;
		$unsigned_draft      = $unsigned_request_id !== null;
		// Since 3.15.1: an unsigned creation from the Ratesight CRM publisher's address,
		// on a site that turned on "Ratesight CRM posts". Still a NEW post only; the
		// status is not forced to draft.
		$trusted_publisher   = $unsigned_draft && Ratesight_Request_Auth::is_trusted_publisher_request( $request );
		// Since Unreleased: the same CRM post, collected by the site itself (Ratesight_CRM_Page_Queue).
		// Every rule above and below is unchanged for it; its queue item id is written on the post
		// in the insert itself, so the post can be found again whatever happens after the insert.
		$collected_item      = $unsigned_draft ? Ratesight_Request_Auth::collected_item_id( $request ) : null;
		if ( $unsigned_draft ) {
			foreach ( array( 'id', 'ID', 'post_id', 'target_id', 'target_post_id' ) as $target_key ) {
				if ( isset( $data[ $target_key ] ) && $data[ $target_key ] !== '' && $data[ $target_key ] !== 0 && $data[ $target_key ] !== '0' ) {
					Ratesight_Logger::log_error( 'Unsigned create-page refused: payload targets an existing post id.', null, '', $raw_payload );
					return new \WP_REST_Response( array( 'ok' => false, 'code' => 'rs_unsigned_target_refused', 'message' => 'An unsigned request can only create a new draft; it cannot target an existing post.', 'request_id' => $unsigned_request_id ), 403 );
				}
			}
		}

		// 2. Sanitise all incoming fields.
		// Accept content_html (tool contract) OR article (legacy field name).
		$title               = sanitize_text_field( $data['title'] );
		$slug                = ! empty( $data['slug'] )               ? sanitize_title( $data['slug'] )                     : sanitize_title( $title );
		$summary             = ! empty( $data['summary'] )            ? sanitize_textarea_field( $data['summary'] )          : '';
		$meta_title          = ! empty( $data['meta_title'] )         ? sanitize_text_field( $data['meta_title'] )           : $title;
		$meta_description    = ! empty( $data['meta_description'] )   ? sanitize_textarea_field( $data['meta_description'] ) : $summary;
		// Since 3.14.1: what the caller actually sent. The title/summary defaults above are for a NEW
		// post only; on the existing-slug update branch an absent (or empty) field is null and left
		// untouched in every SEO plugin's store, so a content re-upsert no longer overwrites the SEO
		// title with the post title or blanks the description.
		$meta_title_sent       = ! empty( $data['meta_title'] )       ? $meta_title       : null;
		$meta_description_sent = ! empty( $data['meta_description'] ) ? $meta_description : null;
		$featured_image_url  = ! empty( $data['featured_image_url'] ) ? esc_url_raw( $data['featured_image_url'] )           : '';
		$featured_image_name = ! empty( $data['featured_image_name'] )? sanitize_file_name( $data['featured_image_name'] )  : '';
		$custom_css_url      = ! empty( $data['custom_css_url'] )     ? esc_url_raw( $data['custom_css_url'] )               : '';
		$child_category      = ! empty( $data['child_category'] )     ? sanitize_text_field( $data['child_category'] )      : '';
		$parent_category     = ! empty( $data['parent_category'] )    ? sanitize_text_field( $data['parent_category'] )     : '';
		$content_html        = ! empty( $data['content_html'] )       ? $data['content_html']                               : ( $data['article'] ?? '' );
		$article             = wp_kses_post( $content_html );

		// post_type mapping:
		//   "rs_page" | "page" → ratesight_page (RS custom post type)
		//   "post"             → standard blog post
		//   omitted            → standard blog post (restores the long-standing
		//                        default; the blog-post integration omits post_type
		//                        and must keep creating posts). RS landing pages
		//                        MUST send post_type: "rs_page" explicitly.
		$raw_post_type = strtolower( trim( $data['post_type'] ?? 'post' ) );
		$post_type     = in_array( $raw_post_type, array( 'rs_page', 'page' ), true ) ? 'ratesight_page' : 'post';

		// Guard: ensure ratesight_page CPT is registered before trying to use it.
		// The CPT registers on init priority 1 but in some REST contexts it may not
		// have fired yet — force-register if needed.
		if ( $post_type === 'ratesight_page' && ! post_type_exists( 'ratesight_page' ) ) {
			if ( class_exists( 'Ratesight_CPT' ) ) {
				( new Ratesight_CPT() )->register();
			} else {
				return new \WP_REST_Response( array(
					'ok'      => false,
					'message' => 'ratesight_page post type is not registered. Ensure the plugin is fully active.',
				), 500 );
			}
		}

		$layout_default = $post_type === 'ratesight_page'
			? (string) Ratesight_Options::get( 'default_page_layout' )
			: (string) Ratesight_Options::get( 'default_layout' );
		$layout              = ! empty( $data['layout'] )    ? sanitize_key( $data['layout'] )    : $layout_default;
		$raw_show_title      = isset( $data['show_title'] ) ? $data['show_title'] : (bool) Ratesight_Options::get( 'default_show_title' );
		$show_title          = filter_var( $raw_show_title, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ?? true;
		$parent_slug         = ! empty( $data['parent_slug'] ) ? sanitize_title( $data['parent_slug'] ) : '';
		$valid_statuses      = array( 'publish', 'draft', 'pending', 'private' );
		// Empty (not 'draft') when the caller omits status, so the deferred
		// publisher falls back to the configured Final Post Status / Reference
		// Page Status setting. Defaulting to 'draft' here overrode that setting
		// and left every no-status post stuck as a draft.
		$request_status      = ! empty( $data['status'] ) && in_array( $data['status'], $valid_statuses, true ) ? $data['status'] : '';
		$dry_run             = filter_var( $data['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ?? false;

		// Unsigned draft: any requested status (publish, future, private, pending) is
		// downgraded to draft rather than refused, the post is always NEW (never an
		// upsert) under a slug no existing post uses, and no external stylesheet is
		// attached.
		if ( $unsigned_draft ) {
			if ( ! $trusted_publisher ) {
				$request_status = 'draft';
			}
			$custom_css_url = '';
			$slug           = self::unique_unsigned_slug( $slug !== '' ? $slug : 'ratesight-draft' );
		}

		// 3. Duplicate slug — update the existing post instead of rejecting.
		// Pass "update": false in the payload to force-create a new post instead.
		$force_create = $unsigned_draft || ( isset( $data['update'] ) && $data['update'] === false );
		$existing     = $unsigned_draft ? null : get_page_by_path( $slug, OBJECT, $post_type );

		if ( $existing && ! $force_create ) {
			$post_id = $existing->ID;

			// dry_run: report what would happen without writing.
			if ( $dry_run ) {
				$content_hash = md5( $existing->post_content . $existing->post_title . $existing->post_excerpt );
				[ $pt, $pn ]  = get_sample_permalink( $post_id );
				return new \WP_REST_Response( array(
					'ok'           => true,
					'dry_run'      => true,
					'created'      => false,
					'updated'      => true,
					'id'           => $post_id,
					'url'          => str_replace( array( '%pagename%', '%postname%' ), $pn, $pt ),
					'content_hash' => $content_hash,
					'page_builder' => $this->detect_builder( $post_id, $existing->post_content )['name'],
				), 200 );
			}

			// Since Unreleased: wp_update_post() runs wp_insert_post_data too, so the signed
			// update runs as the same publish identity as a create (only this one call). With no
			// identity available it runs as before.
			self::as_publish_identity( static function () use ( $post_id, $title, $article, $summary ) {
				return wp_update_post( array(
					'ID'           => $post_id,
					'post_title'   => $title,
					'post_content' => $article,
					'post_excerpt' => $summary,
				) );
			} );

			if ( $meta_title_sent !== null || $meta_description_sent !== null ) {
				( new Ratesight_SEO_Writer() )->write( $post_id, $meta_title_sent, $meta_description_sent );
			}
			( new Ratesight_Layout_Writer() )->write( $post_id, $layout );
			( new Ratesight_Title_Writer() )->write( $post_id, $show_title );
			if ( $custom_css_url !== '' ) {
				update_post_meta( $post_id, '_rs_custom_css_url', $custom_css_url );
			}
			if ( $post_type === 'ratesight_page' && $child_category !== '' ) {
				$rs_parent_id = (int) Ratesight_Options::get( 'rs_page_parent_category' );
				$rs_term_id   = ( new Ratesight_RS_Category_Handler() )->resolve( $child_category, $rs_parent_id, $parent_category );
				if ( ! is_wp_error( $rs_term_id ) && $rs_term_id > 0 ) {
					wp_set_object_terms( $post_id, $rs_term_id, 'rs_category' );
				}
			}

			Ratesight_Link_Manager::reapply_manual_links( $post_id );

			$log_id = Ratesight_Logger::log_pending( $title, $child_category, $raw_payload );
			Ratesight_Logger::log_update( $log_id, $post_id, Ratesight_Logger::STATUS_MODIFIED, 'Updated existing post.' );

			wp_schedule_single_event( time() + 15, 'ratesight_deferred_publish', array(
				$post_id, $log_id, $featured_image_url, $featured_image_name, $title, $request_status,
			) );
			spawn_cron();

			$updated_post = get_post( $post_id );
			$content_hash = md5( $updated_post->post_content . $updated_post->post_title . $updated_post->post_excerpt );
			[ $permalink_template, $postname ] = get_sample_permalink( $post_id );
			$expected_url = str_replace( array( '%pagename%', '%postname%' ), $postname, $permalink_template );

			return new \WP_REST_Response( array(
				'ok'           => true,
				'created'      => false,
				'updated'      => true,
				'id'           => $post_id,
				'url'          => $expected_url,
				'content_hash' => $content_hash,
			), 200 );
		}

		// 4. Resolve parent page (ratesight_page only).
		$post_parent  = 0;
		$parent_notes = array();
		if ( $post_type === 'ratesight_page' && $parent_slug !== '' ) {
			$parent_page = get_page_by_path( $parent_slug, OBJECT, 'ratesight_page' );
			// Fall back to native pages if no ratesight_page parent found.
			if ( ! $parent_page ) {
				$parent_page = get_page_by_path( $parent_slug, OBJECT, 'page' );
			}
			if ( $parent_page ) {
				$post_parent = $parent_page->ID;
			} else {
				$parent_notes[] = "Parent slug \"{$parent_slug}\" not found — page created at root level.";
			}
		}

		// 5. Resolve category (posts only — skip for ratesight_page).
		$category_id = 0;
		if ( $post_type === 'post' && class_exists( 'Ratesight_Category_Handler' ) ) {
			$effective_parent = $parent_category;
			$parent_id        = (int) Ratesight_Options::get( 'parent_category' );
			if ( empty( $parent_category ) && $parent_id > 0 ) {
				// get_term() can return a WP_Error (e.g. invalid_taxonomy), null or false; with the
				// 'category' taxonomy it also returns null for a term in another taxonomy.
				$parent_term      = get_term( $parent_id, 'category' );
				$effective_parent = ( is_object( $parent_term ) && ! is_wp_error( $parent_term ) && isset( $parent_term->name ) && is_string( $parent_term->name ) ) ? $parent_term->name : '';
				if ( $effective_parent === '' ) {
					// Since Unreleased: the Settings parent is gone, so the post is filed without a
					// parent. Say so on the Activity Log row (written with the post id below).
					$parent_notes[] = 'Parent category set in Settings (ID ' . $parent_id . ') was not found as a post category — the post was filed without a parent. Fix: on the Publishing tab ('
						. admin_url( 'admin.php?page=ratesight&tab=seo-pages' ) . '), choose a parent category.';
				}
			}
			$category_id = ( new Ratesight_Category_Handler() )->resolve( $child_category, $parent_id, $effective_parent );
			if ( is_wp_error( $category_id ) ) {
				Ratesight_Logger::log_error( $category_id->get_error_message(), null, $title, $raw_payload );
				return new \WP_REST_Response( array( 'ok' => false, 'message' => $category_id->get_error_message() ), 500 );
			}
		}

		// 5b. Resolve RS Category for ratesight_page (separate taxonomy: rs_category).
		$rs_term_id = 0;
		if ( $post_type === 'ratesight_page' && $child_category !== '' && class_exists( 'Ratesight_RS_Category_Handler' ) ) {
			$rs_parent_id = (int) Ratesight_Options::get( 'rs_page_parent_category' );
			$rs_term_id   = ( new Ratesight_RS_Category_Handler() )->resolve( $child_category, $rs_parent_id, $parent_category );
			if ( is_wp_error( $rs_term_id ) ) {
				$rs_term_id = 0; // Non-fatal — continue without category.
			}
		}

		// 6. Create the post as a draft — publisher promotes it after image attaches.
		// dry_run: predict without writing.
		if ( $dry_run ) {
			return new \WP_REST_Response( array(
				'ok'           => true,
				'dry_run'      => true,
				'created'      => true,
				'updated'      => false,
				'id'           => null,
				'url'          => home_url( '/' . $slug . '/' ),
				'content_hash' => null,
				'page_builder' => 'classic',
			), 200 );
		}

		// Log pending first so we have a log_id to pass to the cron job.
		$log_id = Ratesight_Logger::log_pending( $title, $child_category, $raw_payload );

		// Since Unreleased: if this request dies (fatal error, memory or time limit, exit)
		// before the handler finishes, the guard's shutdown function marks the row failed
		// with the reason. The finally below disarms it on every normal return.
		// Since Unreleased: the guard also keeps step breadcrumbs (last step finished, step in
		// progress, elapsed ms, memory). They are written to this pending row at each step
		// boundary so even a killed worker (no shutdown) leaves "where" on the row; disarm()
		// clears them again, so a successful row is unchanged.
		$guard = class_exists( 'Ratesight_Create_Guard' ) ? Ratesight_Create_Guard::arm( (int) $log_id ) : null;
		try {
			if ( $guard ) {
				$guard->set_post_type( $post_type );
			}
			// Since Unreleased: a signed create inserts the post as a real author-level user
			// (Ratesight_Publish_Identity), because some sites refuse any post insert without a
			// logged-in administrator/editor/author (e.g. a must-use plugin that wp_die()s from
			// wp_insert_post_data). Since Unreleased also for a trusted-publisher request (the
			// Ratesight CRM publisher, admitted by Ratesight_Request_Auth from its fixed address,
			// and with this site's CRM key when one is sent or required): those posts publish by
			// default (3.15.4) and hit the same rule. Never for a plain unsigned draft. Only
			// around the insert itself: the SEO, layout and title writers, meta writes and
			// scheduling below only write post meta/terms, which do not run wp_insert_post_data,
			// so they keep running with the request's own (usually no) user. Every field was
			// sanitised above (wp_kses_post on the content) before the insert, so a user with
			// unfiltered_html changes nothing about what is stored. The previous user is put back
			// in a finally (also after a WP_Error or a throw) and, if the request dies inside the
			// insert, by the guard's shutdown function. No roles or capabilities are changed; no
			// user is created. The identity (or "no user" and why) is stated on the row on every
			// path: success, failure and died notes.
			$identity      = null;
			$identity_note = '';
			if ( class_exists( 'Ratesight_Publish_Identity' ) ) {
				if ( ! $unsigned_draft || $trusted_publisher ) {
					$identity = Ratesight_Publish_Identity::resolve();
					if ( null === $identity ) {
						// No suitable user: create exactly as before (no user) and say so on the row.
						$parent_notes[] = Ratesight_Publish_Identity::NO_USER_NOTE;
						$identity_note  = ' ' . Ratesight_Publish_Identity::NO_USER_LABEL;
					} else {
						$identity_note = ' ' . Ratesight_Publish_Identity::label( $identity );
					}
				} else {
					$identity_note = ' ' . Ratesight_Publish_Identity::UNSIGNED_LABEL;
				}
				if ( $guard ) {
					// Always, so a died note (wp_die from a hook, exit, fatal) names the identity or
					// says there was none. run_as() sets the same words again.
					$guard->note_identity( ltrim( $identity_note ) );
				}
			}
			if ( $guard ) {
				$guard->begin( 'inserting the post' );
			}
			try {
				$creator = new Ratesight_Post_Creator();
				$create  = static function () use ( $creator, $title, $slug, $summary, $article, $post_type, $post_parent, $category_id, $collected_item ) {
					return $creator->create( array(
						'title'       => $title,
						'slug'        => $slug,
						'summary'     => $summary,
						'article'     => $article,
						'post_type'   => $post_type,
						'post_parent' => $post_parent,
						'category_id' => $category_id,
					) + ( null !== $collected_item ? array( 'meta_input' => array( Ratesight_CRM_Page_Queue::ITEM_META => $collected_item ) ) : array() ) );
				};
				$post_id = null !== $identity ? Ratesight_Publish_Identity::run_as( $identity, $create, $guard ) : $create();
			} catch ( \Throwable $e ) {
				return $this->create_step_failed( $log_id, 0, 'Post creation threw ' . self::describe_throwable( $e ) . $identity_note );
			}

			if ( is_wp_error( $post_id ) ) {
				Ratesight_Logger::log_update( $log_id, 0, Ratesight_Logger::STATUS_FAILED, $post_id->get_error_message() . $identity_note );
				return new \WP_REST_Response( array( 'ok' => false, 'message' => $post_id->get_error_message() ), 500 );
			}
			if ( null !== $identity ) {
				// Traceability: which user the post was created as (ID only).
				update_post_meta( (int) $post_id, Ratesight_Publish_Identity::META_CREATED_AS, (int) $identity['id'] );
			}
			// Steps 7-8 run after the post exists: on a throw the post is kept and the row says which step failed.
			$step = 'saving SEO, layout and title settings';
			if ( $guard ) {
				$guard->set_post_id( (int) $post_id );
				$guard->begin( 'saving SEO fields' );
			}

			try {
				// 7. Write SEO, layout, and title meta synchronously — these are fast DB writes.
				( new Ratesight_SEO_Writer() )->write( $post_id, $meta_title, $meta_description );
				if ( $guard ) {
					$guard->begin( 'saving the layout' );
				}
				( new Ratesight_Layout_Writer() )->write( $post_id, $layout );
				if ( $guard ) {
					$guard->begin( 'saving the title setting' );
				}
				( new Ratesight_Title_Writer() )->write( $post_id, $show_title );
				if ( $guard ) {
					$guard->begin( 'saving post meta and terms' );
				}
				if ( $custom_css_url !== '' ) {
					update_post_meta( $post_id, '_rs_custom_css_url', $custom_css_url );
				}
				// Since 3.15.1: remember the status this request must end in (always 'draft' for
				// an unsigned draft). The hourly retry of a deferred publish that never ran
				// reads it, so a stuck unsigned draft is not published by the retry.
				if ( $request_status !== '' ) {
					update_post_meta( $post_id, '_rs_request_status', $request_status );
				}
				if ( $rs_term_id > 0 ) {
					wp_set_object_terms( $post_id, $rs_term_id, 'rs_category' );
				}

				// 8. Schedule deferred image download + publish (~15 seconds from now).
				$step = 'scheduling the image download and publish';
				if ( $guard ) {
					$guard->begin( $step );
				}
				// The featured image is NOT fetched here: the deferred publish (cron) downloads it.
				wp_schedule_single_event( time() + 15, 'ratesight_deferred_publish', array(
					$post_id, $log_id, $featured_image_url, $featured_image_name, $title, $request_status,
				) );
				spawn_cron();
			} catch ( \Throwable $e ) {
				return $this->create_step_failed( $log_id, (int) $post_id, 'Post ' . (int) $post_id . ' was created, but ' . $step . ' threw ' . self::describe_throwable( $e ) . $identity_note );
			}

			if ( $guard ) {
				$guard->begin( 'building the response' );
			}

			// 9. Build the expected permalink.
			[ $permalink_template, $postname ] = get_sample_permalink( $post_id );
			$expected_url = str_replace( array( '%pagename%', '%postname%' ), $postname, $permalink_template );

			// The CRM and unsigned-draft paths below rewrite this row's notes, so they append
			// the identity sentence and these parent notes to their own message instead of
			// wiping them.
			$parent_note_suffix = ! empty( $parent_notes ) ? ' | ' . implode( ' | ', $parent_notes ) : '';
			if ( ! empty( $parent_notes ) ) {
				Ratesight_Logger::log_update( $log_id, $post_id, Ratesight_Logger::STATUS_PENDING, ltrim( $identity_note . $parent_note_suffix, ' |' ) );
			} elseif ( $identity_note !== '' && $guard ) {
				// Since Unreleased: a success row with no other notes says who it was created as.
				// Written by the guard's disarm() in place of NULL (the row's post id stays NULL,
				// exactly as before, so the hourly retry query is unchanged).
				$guard->set_final_note( ltrim( $identity_note ) );
			}

			$new_post     = get_post( $post_id );
			$content_hash = md5( $new_post->post_content . $new_post->post_title . $new_post->post_excerpt );

			if ( $trusted_publisher ) {
				Ratesight_Logger::log_update( $log_id, $post_id, Ratesight_Logger::STATUS_PENDING, 'Ratesight CRM post: created as a new post (request ' . $unsigned_request_id . ').' . $identity_note . $parent_note_suffix );
				// Since 3.15.2: every auto-published CRM post is recorded with its source and post id
				// (GET /crm-publish lists them).
				if ( class_exists( 'Ratesight_CRM_Publish' ) ) {
					Ratesight_CRM_Publish::record( 'auto_publish', (string) $unsigned_request_id, (int) $post_id, (string) $slug, (string) $post_type, $request_status !== '' ? $request_status : 'final_post_status', null !== $collected_item );
				}
				return new \WP_REST_Response( array(
					'ok'                => true,
					'created'           => true,
					'updated'           => false,
					'id'                => $post_id,
					'url'               => $expected_url,
					'content_hash'      => $content_hash,
					'trusted_publisher' => true,
					'request_id'        => $unsigned_request_id,
				), 200 );
			}

			if ( $unsigned_draft ) {
				Ratesight_Logger::log_update( $log_id, $post_id, Ratesight_Logger::STATUS_PENDING, 'Unsigned request: created as a new draft only (request ' . $unsigned_request_id . ').' . $identity_note . $parent_note_suffix );
				return new \WP_REST_Response( array(
					'ok'             => true,
					'created'        => true,
					'updated'        => false,
					'id'             => $post_id,
					'url'            => $expected_url,
					'content_hash'   => $content_hash,
					'status'         => 'draft',
					'unsigned_draft' => true,
					'request_id'     => $unsigned_request_id,
				), 200 );
			}

			Ratesight_Recovery_Log::log( 'recreate', home_url( '/' . $slug . '/' ), $expected_url, [ 'post_id' => $post_id, 'title' => $title ] );

			return new \WP_REST_Response( array(
				'ok'           => true,
				'created'      => true,
				'updated'      => false,
				'id'           => $post_id,
				'url'          => $expected_url,
				'content_hash' => $content_hash,
			), 200 );
		} finally {
			if ( $guard ) {
				$guard->disarm();
			}
		}
	} // end do_handle_request

	/**
	 * A create-page step threw: mark the pending row failed with a short reason and
	 * answer 500 with a generic message (no internals to the caller). A post that was
	 * already created is kept.
	 */
	private function create_step_failed( int $log_id, int $post_id, string $note ): \WP_REST_Response {
		Ratesight_Logger::log_update( $log_id, $post_id, Ratesight_Logger::STATUS_FAILED, $note );
		return new \WP_REST_Response( array( 'ok' => false, 'message' => 'Post creation failed. The reason is in the Activity Log on this site.' ), 500 );
	}

	/**
	 * Run one signed post update (wp_update_post) as the publish identity, so sites that
	 * refuse post writes without a logged-in author do not wp_die() it. Only called on
	 * signed routes (an unsigned or trusted-publisher request can never reach an update:
	 * both are forced to create a new post). With no identity
	 * available, or without the class, $fn runs exactly as before.
	 */
	private static function as_publish_identity( callable $fn ) {
		$identity = class_exists( 'Ratesight_Publish_Identity' ) ? Ratesight_Publish_Identity::resolve() : null;
		return null !== $identity ? Ratesight_Publish_Identity::run_as( $identity, $fn ) : $fn();
	}

	private static function describe_throwable( \Throwable $e ): string {
		if ( class_exists( 'Ratesight_Create_Guard' ) ) {
			return Ratesight_Create_Guard::describe_throwable( $e );
		}
		return get_class( $e );
	}

	/**
	 * A slug no existing post, page or Ratesight page uses (any status), so an
	 * unsigned draft can never shadow or collide with existing content.
	 */
	private static function unique_unsigned_slug( string $slug ): string {
		$types     = array( 'post', 'page', 'ratesight_page' );
		$candidate = $slug;
		for ( $n = 2; $n <= 50 && get_page_by_path( $candidate, OBJECT, $types ); $n++ ) {
			$candidate = $slug . '-' . $n;
		}
		if ( get_page_by_path( $candidate, OBJECT, $types ) ) {
			$candidate = $slug . '-' . strtolower( wp_generate_password( 8, false, false ) );
		}
		return $candidate;
	}

	// -------------------------------------------------------------------------
	// Shared: resolve URL → post ID
	// -------------------------------------------------------------------------

	private function resolve_post_id( string $url ): int {
		$post_id = url_to_postid( $url );
		if ( ! $post_id ) {
			$slug    = basename( rtrim( wp_parse_url( $url, PHP_URL_PATH ) ?? '', '/' ) );
			$post_id = $slug ? (int) get_page_by_path( $slug, OBJECT, array( 'ratesight_page', 'page', 'post' ) )?->ID : 0;
		}
		return $post_id;
	}

	// -------------------------------------------------------------------------
	// Shared: detect page builder
	// -------------------------------------------------------------------------

	private function detect_builder( int $post_id, string $content ): array {
		if ( str_contains( $content, '[et_pb_section' ) || str_contains( $content, '[et_pb_row' ) ) {
			return array(
				'name'             => 'divi',
				'update_content'   => true,
				'update_seo'       => true,
				'update_layout'    => true,
				'content_format'   => 'Divi shortcode string (e.g. [et_pb_section]…[/et_pb_section])',
				'note'             => null,
			);
		}
		if ( get_post_meta( $post_id, '_elementor_data', true ) ) {
			return array(
				'name'             => 'elementor',
				'update_content'   => false,
				'update_seo'       => true,
				'update_layout'    => false,
				'content_format'   => null,
				'note'             => 'Elementor stores page content in its own meta, not post_content. Content updates are not supported — only SEO fields (meta_title, meta_description) can be safely written.',
			);
		}
		if ( get_post_meta( $post_id, '_fl_builder_data', true ) ) {
			return array(
				'name'             => 'beaver_builder',
				'update_content'   => false,
				'update_seo'       => true,
				'update_layout'    => false,
				'content_format'   => null,
				'note'             => 'Beaver Builder stores page content in its own meta, not post_content. Content updates are not supported — only SEO fields can be safely written.',
			);
		}
		if ( str_contains( $content, '[vc_row' ) || str_contains( $content, '[vc_section' ) ) {
			return array(
				'name'             => 'wpbakery',
				'update_content'   => true,
				'update_seo'       => true,
				'update_layout'    => true,
				'content_format'   => 'WPBakery shortcode string (e.g. [vc_row][vc_column]…[/vc_column][/vc_row])',
				'note'             => null,
			);
		}
		if ( str_contains( $content, '<!-- wp:' ) ) {
			return array(
				'name'             => 'gutenberg',
				'update_content'   => true,
				'update_seo'       => true,
				'update_layout'    => true,
				'content_format'   => 'Gutenberg block markup (HTML with <!-- wp: --> block comments)',
				'note'             => null,
			);
		}
		return array(
			'name'             => 'classic',
			'update_content'   => true,
			'update_seo'       => true,
			'update_layout'    => true,
			'content_format'   => 'Plain HTML',
			'note'             => null,
		);
	}

	// -------------------------------------------------------------------------
	// Shared: purge page caches
	// -------------------------------------------------------------------------

	private function purge_cache( int $post_id ): void {
		clean_post_cache( $post_id );
		// WP Rocket
		if ( function_exists( 'rocket_clean_post' ) ) rocket_clean_post( $post_id );
		// LiteSpeed Cache
		do_action( 'litespeed_purge_post', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		// W3 Total Cache
		if ( function_exists( 'w3tc_flush_post' ) ) w3tc_flush_post( $post_id );
		// WP Super Cache
		if ( function_exists( 'wp_cache_post_change' ) ) wp_cache_post_change( $post_id );
		// Elementor (clear its generated CSS/files)
		if ( class_exists( '\Elementor\Plugin' ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
		// Generic WordPress hooks other caching plugins listen on
		do_action( 'flush_post_cache', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	// -------------------------------------------------------------------------
	// Read-by-URL handler (GET /update-page?url=…)
	// -------------------------------------------------------------------------

	public function handle_read_by_url( \WP_REST_Request $request ) {
		$lookup_url = $request->get_param( 'url' );
		$post_id    = $this->resolve_post_id( $lookup_url );

		if ( ! $post_id ) {
			return new \WP_REST_Response( array( 'success' => false, 'message' => "No published post found at: {$lookup_url}" ), 404 );
		}

		$post    = get_post( $post_id );
		$content = $post->post_content;
		$builder = $this->detect_builder( $post_id, $content );

		// content_hash: caller sends this back in POST as expected_hash to detect
		// conflicts (someone edited the page between GET and POST).
		$content_hash = md5( $content . $post->post_title . $post->post_excerpt );

		// SEO fields.
		$seo = Ratesight_SEO_Writer::read( $post_id );

		$thumb_id  = get_post_thumbnail_id( $post_id );

		// Elementor data only returned when that's the active builder.
		$elementor_data = $builder['name'] === 'elementor'
			? json_decode( get_post_meta( $post_id, '_elementor_data', true ), true )
			: null;

		return new \WP_REST_Response( array(
			'success'      => true,
			'post_id'      => $post_id,
			'url'          => get_permalink( $post_id ),
			'post_title'   => $post->post_title,
			'slug'         => $post->post_name,
			'post_type'    => $post->post_type,
			'status'       => $post->post_status,
			'content_hash' => $content_hash,

			// What the platform can actually do on this page.
			// Check these before attempting a POST.
			'capabilities' => array(
				'update_content' => $builder['update_content'],
				'update_seo'     => $builder['update_seo'],
				'update_layout'  => $builder['update_layout'],
				'content_format' => $builder['content_format'],
				'note'           => $builder['note'],
			),

			// Current page state.
			'page_builder'      => $builder['name'],
			'post_content'      => $content,
			'elementor_data'    => $elementor_data,
			'summary'           => $post->post_excerpt,
			'seo_plugin'        => $seo['source'],
			'meta_title'        => $seo['meta_title'],
			'meta_description'  => $seo['meta_description'],
			// Since 3.14.1: every active SEO plugin, and Squirrly's per-field store
			// and output switches (null when Squirrly is not active).
			'seo_plugins'       => Ratesight_SEO_Writer::detected_plugin_ids(),
			'squirrly'          => Ratesight_Squirrly::is_active() ? Ratesight_Squirrly::describe( $post_id ) : null,
			'seo_write_mode'    => 'field_preserving',
			// Since 3.15.0: the page's JSON-LD block this plugin prints (_rs_schema), exactly as stored
			// ('' when none), and its sha256. POST /update-page `schema` writes it.
			'schema'            => Ratesight_Schema::stored_json( $post_id ),
			'schema_hash'       => Ratesight_Schema::stored_hash( $post_id ),
			'schema_write'      => true,
			'layout'            => get_post_meta( $post_id, '_rs_layout', true ) ?: '',
			'show_title'        => (bool) get_post_meta( $post_id, '_rs_show_title', true ),
			'custom_css_url'    => get_post_meta( $post_id, '_rs_custom_css_url', true ) ?: '',
			'featured_image_url'=> $thumb_id ? wp_get_attachment_url( $thumb_id ) : '',
		), 200 );
	}

	// -------------------------------------------------------------------------
	// Update-by-URL handler (POST /update-page)
	// -------------------------------------------------------------------------

	/**
	 * POST /wp-json/ratesight/v1/update-page
	 *
	 * Requires "url" to identify the page. Only updates fields explicitly present
	 * in the payload. Rejects if the page builder doesn't support content updates.
	 * Optionally validates a content_hash to detect conflicts.
	 */
	public function handle_update_by_url( \WP_REST_Request $request ) {
		if ( ! function_exists( 'get_sample_permalink' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$raw_payload = $request->get_body();
		$data        = $request->get_json_params() ?: $request->get_body_params();

		if ( empty( $data['url'] ) ) {
			return new \WP_REST_Response( array( 'success' => false, 'message' => 'Required field "url" is missing.' ), 422 );
		}

		$lookup_url = esc_url_raw( $data['url'] );
		$post_id    = $this->resolve_post_id( $lookup_url );

		if ( ! $post_id ) {
			return new \WP_REST_Response( array( 'success' => false, 'message' => "No published post found at: {$lookup_url}" ), 404 );
		}

		$post    = get_post( $post_id );
		$content = $post->post_content;
		$builder = $this->detect_builder( $post_id, $content );

		// ── Conflict detection ────────────────────────────────────────────────
		// If the caller sends expected_hash (from a prior GET), verify it still
		// matches. A mismatch means the page was edited since the GET.
		if ( ! empty( $data['expected_hash'] ) ) {
			$current_hash = md5( $content . $post->post_title . $post->post_excerpt );
			if ( ! hash_equals( $current_hash, (string) $data['expected_hash'] ) ) {
				return new \WP_REST_Response( array(
					'success' => false,
					'message' => 'Conflict: page content has changed since the GET. Re-fetch before updating.',
					'current_hash' => $current_hash,
				), 409 );
			}
		}

		// Accept content_html (tool contract) as an alias for article — matches
		// create-page so the same payload works for updates.
		if ( ! array_key_exists( 'article', $data ) && array_key_exists( 'content_html', $data ) ) {
			$data['article'] = $data['content_html'];
		}

		// ── Capability checks ─────────────────────────────────────────────────
		$wants_content = array_key_exists( 'article', $data ) || array_key_exists( 'post_content', $data );
		$wants_layout  = array_key_exists( 'layout', $data ) || array_key_exists( 'show_title', $data );

		if ( $wants_content && ! $builder['update_content'] ) {
			return new \WP_REST_Response( array(
				'success'      => false,
				'page_builder' => $builder['name'],
				'message'      => "Content updates are not supported for {$builder['name']} pages. " . $builder['note'],
				'capabilities' => array(
					'update_content' => false,
					'update_seo'     => $builder['update_seo'],
					'update_layout'  => $builder['update_layout'],
				),
			), 422 );
		}

		if ( $wants_layout && ! $builder['update_layout'] ) {
			return new \WP_REST_Response( array(
				'success'      => false,
				'page_builder' => $builder['name'],
				'message'      => "Layout updates are not supported for {$builder['name']} pages. " . $builder['note'],
			), 422 );
		}

		// Since 3.15.0: `schema` writes the page's JSON-LD block (_rs_schema), printed in wp_head by
		// Ratesight_Schema::inject. null or '' removes it. Validated here, above the dry run, so a dry run
		// reports the same 422 a real write would.
		$schema_write = null;
		if ( array_key_exists( 'schema', $data ) ) {
			if ( ! $builder['update_seo'] ) {
				return new \WP_REST_Response( array(
					'success'      => false,
					'page_builder' => $builder['name'],
					'message'      => "Schema updates are not supported for {$builder['name']} pages. " . $builder['note'],
				), 422 );
			}
			$schema_write = Ratesight_Schema::validate_for_write( $data['schema'] );
			if ( isset( $schema_write['error'] ) ) {
				return new \WP_REST_Response( array( 'success' => false, 'message' => $schema_write['error'] ), 422 );
			}
		}

		// ── dry_run: predict, write nothing ───────────────────────────────────
		// Since 3.4.0. Before this, update-page ACCEPTED a dry_run field and updated the post anyway
		// -- the same class of defect DELETE /create-page carried until 3.2.19. A caller could not
		// preview an update, and one that believed it was previewing was in fact writing. Probed
		// live 2026-07-29 and recorded in the dashboard's lib/wordpress-connector.ts.
		//
		// This branch sits ABOVE the pre-update snapshot deliberately: the snapshot is itself a
		// write (update_post_meta of _rs_pre_update_snapshot), so returning any later would still
		// have mutated the post. The capability and conflict checks above it are pure reads and run
		// first on purpose, so a dry run reports the SAME 409/422 refusals a real write would hit.
		$dry_run = filter_var( $data['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ?? false;
		if ( $dry_run ) {
			$would_write = array();
			foreach ( array( 'title' => 'post_title', 'article' => 'post_content', 'summary' => 'post_excerpt' ) as $field => $column ) {
				if ( array_key_exists( $field, $data ) ) {
					$would_write[] = $column;
				}
			}
			foreach ( array( 'meta_title', 'meta_description', 'schema', 'layout', 'show_title', 'custom_css_url', 'child_category' ) as $field ) {
				if ( array_key_exists( $field, $data ) ) {
					$would_write[] = $field;
				}
			}
			return new \WP_REST_Response( array(
				'success'          => true,
				'dry_run'          => true,
				'updated'          => false,
				'post_id'          => $post_id,
				'post_url'         => get_permalink( $post_id ),
				'page_builder'     => $builder['name'],
				'seo_plugin'       => Ratesight_SEO_Writer::active_plugin(),
				'capabilities'     => array(
					'update_content' => $builder['update_content'],
					'update_seo'     => $builder['update_seo'],
					'update_layout'  => $builder['update_layout'],
				),
				'would_write'      => $would_write,
				// Unchanged by definition on a dry run, and stated so a caller can assert it.
				'content_hash'     => md5( $content . $post->post_title . $post->post_excerpt ),
				'status_before'    => (string) $post->post_status,
				'status_after'     => (string) $post->post_status,
				'status_preserved' => true,
				'message'          => 'Dry run. Nothing was written.',
			), 200 );
		}

		// ── Snapshot before write (rollback reference) ────────────────────────
		$seo_title_before = get_post_meta( $post_id, '_yoast_wpseo_title', true )
			?: get_post_meta( $post_id, 'rank_math_title', true ) ?: '';
		$seo_desc_before  = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true )
			?: get_post_meta( $post_id, 'rank_math_description', true ) ?: '';

		update_post_meta( $post_id, '_rs_pre_update_snapshot', array(
			'post_content'    => $content,
			'post_title'      => $post->post_title,
			'post_excerpt'    => $post->post_excerpt,
			'meta_title'      => $seo_title_before,
			'meta_description'=> $seo_desc_before,
			'schema'          => Ratesight_Schema::stored_json( $post_id ),
			'snapshot_at'     => current_time( 'mysql' ),
		) );

		// ── Partial updates — only write fields explicitly in the payload ──────
		$post_data = array( 'ID' => $post_id );
		if ( array_key_exists( 'title', $data ) )       $post_data['post_title']   = sanitize_text_field( $data['title'] );
		if ( array_key_exists( 'article', $data ) )     $post_data['post_content'] = wp_kses_post( $data['article'] );
		if ( array_key_exists( 'summary', $data ) )     $post_data['post_excerpt'] = sanitize_textarea_field( $data['summary'] );
		if ( count( $post_data ) > 1 ) {
			// Since Unreleased: as the publish identity (see as_publish_identity()), this call only.
			self::as_publish_identity( static function () use ( $post_data ) {
				return wp_update_post( $post_data );
			} );
		}

		// SEO fields, only if sent. write() returns what was actually stored.
		// Since 3.14.1 an omitted field is passed as null and left untouched in every
		// SEO plugin's store. Before, it was rewritten from $seo_title_before /
		// $seo_desc_before (Yoast, then Rank Math, else empty), which blanked the title
		// on Squirrly-only and SEOPress sites whenever only the description was sent.
		$seo_written = null;
		$meta_title       = array_key_exists( 'meta_title', $data )       ? sanitize_text_field( (string) $data['meta_title'] ) : null;
		$meta_description = array_key_exists( 'meta_description', $data ) ? sanitize_textarea_field( (string) $data['meta_description'] ) : null;
		if ( $meta_title !== null || $meta_description !== null ) {
			$writer = new Ratesight_SEO_Writer();
			$seo_written = $writer->write( $post_id, $meta_title, $meta_description );
		}

		// Schema (JSON-LD block) — only if sent. Read back rather than echo what was sent.
		$schema_stored = null;
		if ( $schema_write !== null ) {
			if ( ! empty( $schema_write['remove'] ) ) {
				Ratesight_Schema::remove_schema( $post_id );
			} else {
				Ratesight_Schema::save_schema( $post_id, $schema_write['data'] );
			}
			$schema_stored = Ratesight_Schema::stored_json( $post_id );
		}

		// Layout / display — only if sent.
		if ( array_key_exists( 'layout', $data ) ) {
			( new Ratesight_Layout_Writer() )->write( $post_id, sanitize_key( $data['layout'] ) );
		}
		if ( array_key_exists( 'show_title', $data ) ) {
			$show_title = filter_var( $data['show_title'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ?? true;
			( new Ratesight_Title_Writer() )->write( $post_id, $show_title );
		}
		if ( ! empty( $data['custom_css_url'] ) ) {
			update_post_meta( $post_id, '_rs_custom_css_url', esc_url_raw( $data['custom_css_url'] ) );
		}

		// Category (RS pages only) — only if sent.
		if ( ! empty( $data['child_category'] ) && get_post_type( $post_id ) === 'ratesight_page' ) {
			$rs_parent_id = (int) Ratesight_Options::get( 'rs_page_parent_category' );
			$rs_term_id   = ( new Ratesight_RS_Category_Handler() )->resolve(
				sanitize_text_field( $data['child_category'] ),
				$rs_parent_id,
				sanitize_text_field( $data['parent_category'] ?? '' )
			);
			if ( ! is_wp_error( $rs_term_id ) && $rs_term_id > 0 ) {
				wp_set_object_terms( $post_id, $rs_term_id, 'rs_category' );
			}
		}

		Ratesight_Link_Manager::reapply_manual_links( $post_id );

		// ── Cache purge ───────────────────────────────────────────────────────
		$this->purge_cache( $post_id );

		// ── Deferred image attach — NEVER a publish ───────────────────────────
		// update-page is an EDIT verb, not a publish verb. It used to schedule
		// ratesight_deferred_publish with an empty request status, so the cron
		// job fell back to the site's configured Final Post Status and flipped
		// any DRAFT it touched to publish ~a minute or two later. Writing SEO
		// meta to a draft therefore published it (reproduced twice on a live
		// install, 2026-08-26: create-page{status:draft} + update-page{meta_*}
		// -> status=publish at t+7min; the same draft with no update-page call
		// stayed a draft). The sentinel makes the deferred job image-only.
		//
		// A `status` field in an update-page body is IGNORED — use create-page
		// (upsert by slug) or the WP admin to change a post's status.
		$featured_image_url  = ! empty( $data['featured_image_url'] )  ? esc_url_raw( $data['featured_image_url'] )          : '';
		$featured_image_name = ! empty( $data['featured_image_name'] ) ? sanitize_file_name( $data['featured_image_name'] )  : '';
		$status_ignored      = ! empty( $data['status'] ) && (string) $data['status'] !== (string) $post->post_status;
		$request_status      = Ratesight_Publisher::STATUS_PRESERVE;

		$log_title = $post_data['post_title'] ?? $post->post_title;
		$log_id    = Ratesight_Logger::log_pending( $log_title, $data['child_category'] ?? '', $raw_payload );
		Ratesight_Logger::log_update( $log_id, $post_id, Ratesight_Logger::STATUS_MODIFIED, "Updated via URL: {$lookup_url}" );

		wp_schedule_single_event( time() + 15, 'ratesight_deferred_publish', array(
			$post_id,
			$log_id,
			$featured_image_url,
			$featured_image_name,
			$log_title,
			$request_status,
		) );
		spawn_cron();

		[ $permalink_template, $postname ] = get_sample_permalink( $post_id );
		$expected_url = str_replace( array( '%pagename%', '%postname%' ), $postname, $permalink_template );

		$response = array(
			'success'         => true,
			'updated'         => true,
			'post_id'         => $post_id,
			'post_url'        => $expected_url,
			'page_builder'    => $builder['name'],
			'seo_plugin'      => Ratesight_SEO_Writer::active_plugin(),
			'seo_stored'      => $seo_written, // [ meta_title, meta_description, source ] — verify without a second GET
			// Since 3.15.0: the stored JSON-LD after a `schema` write (null when schema was not sent).
			'schema_stored'   => $schema_stored,
			'schema_hash'     => $schema_stored === null ? null : ( $schema_stored === '' ? '' : hash( 'sha256', $schema_stored ) ),
			// Status is reported before AND after so a caller can prove this
			// write did not publish anything. They are always equal.
			'status_before'   => (string) $post->post_status,
			'status_after'    => (string) get_post_status( $post_id ),
			'status_preserved'=> true,
			'message'         => "Post #{$post_id} updated via URL.",
		);

		if ( $status_ignored ) {
			$response['status_ignored'] = true;
			$response['message']       .= ' The "status" field was ignored: update-page never changes post_status — use create-page to publish.';
		}

		return new \WP_REST_Response( $response, 200 );
	}

	// -------------------------------------------------------------------------
	// POST /redirect
	// -------------------------------------------------------------------------

	/**
	 * DELETE /wp-json/ratesight/v1/redirect
	 * Body: { from }
	 * Removes a redirect from all systems (native + Redirection plugin if active).
	 * Used to clean up stale or incorrect redirects.
	 */
	public function handle_redirect_delete( \WP_REST_Request $request ): \WP_REST_Response {
		$data = $request->get_json_params() ?: $request->get_body_params();
		$from = sanitize_text_field( $data['from'] ?? '' );

		if ( $from === '' ) {
			return new \WP_REST_Response( array( 'ok' => false, 'message' => 'Required field "from" is missing.' ), 422 );
		}

		// Normalise to /slug/ format.
		$key = '/' . trim( wp_parse_url( $from, PHP_URL_PATH ) ?? trim( $from, '/' ), '/' ) . '/';

		// Native map and every exact-match Redirection plugin item (3.15.5: the Redirection lookup
		// returns a list; before, the delete threw on it and never removed the item).
		list( $removed, $redirection_removed ) = Ratesight_Redirect_Writer::delete( $key );

		return new \WP_REST_Response( array( 'ok' => true, 'removed' => $removed, 'redirection_removed' => $redirection_removed, 'from' => $key ), 200 );
	}

	/**
	 * POST /wp-json/ratesight/v1/redirect
	 * Body: { from, to, code: 301|302, dry_run?, method? }
	 * Idempotent by `from`. Same-site `to` only. Tries redirect systems in order:
	 * Redirection plugin → Rank Math → Yoast Premium → native (ratesight_rs_redirects).
	 * Since 3.15.5 `method: "native"` stores it in the native map whatever else is active, and the
	 * answer's `method` is where it was really stored (see Ratesight_Redirect_Writer).
	 */
	public function handle_redirect( \WP_REST_Request $request ): \WP_REST_Response {
		$data    = $request->get_json_params() ?: $request->get_body_params();

		// Delete shape: { from, delete:true } — delegate to the DELETE handler so
		// callers that can't send an HTTP DELETE can still remove a redirect.
		if ( ! empty( $data['delete'] ) ) {
			return $this->handle_redirect_delete( $request );
		}

		$from    = sanitize_text_field( $data['from'] ?? '' );
		$to      = sanitize_text_field( $data['to']   ?? '' );
		$code    = in_array( (int) ( $data['code'] ?? 301 ), array( 301, 302 ), true ) ? (int) $data['code'] : 301;
		$dry_run = filter_var( $data['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ?? false;

		if ( $from === '' ) {
			return new \WP_REST_Response( array( 'ok' => false, 'message' => 'Required field "from" is missing.' ), 422 );
		}
		if ( $to === '' ) {
			return new \WP_REST_Response( array( 'ok' => false, 'message' => 'Required field "to" is missing.' ), 422 );
		}

		// Normalise `from` to a path.
		$from = '/' . ltrim( wp_parse_url( $from, PHP_URL_PATH ) ?? ltrim( $from, '/' ), '/' );

		// Validate `to` — refuse open redirects (different domain).
		if ( str_starts_with( $to, 'http' ) ) {
			$to_host   = strtolower( wp_parse_url( $to, PHP_URL_HOST ) ?? '' );
			$site_host = strtolower( wp_parse_url( home_url(), PHP_URL_HOST ) ?? '' );
			if ( $to_host !== $site_host ) {
				return new \WP_REST_Response( array(
					'ok'      => false,
					'message' => "Open redirect refused: {$to_host} is not this site ({$site_host}). Only same-site redirects are allowed.",
				), 422 );
			}
		}

		$requested_method = isset( $data['method'] ) && is_string( $data['method'] ) ? strtolower( trim( $data['method'] ) ) : null;
		$method           = Ratesight_Redirect_Writer::method_for_request( $requested_method );

		if ( $dry_run ) {
			return new \WP_REST_Response( array(
				'ok'      => true,
				'dry_run' => true,
				'applied' => false,
				'method'  => $method,
				'from'    => $from,
				'to'      => $to,
				'code'    => $code,
			), 200 );
		}

		$note = null;
		if ( $method === 'native' || $method === 'redirection' ) {
			list( $applied, $method, $note ) = Ratesight_Redirect_Writer::write( $from, $to, $code, $method );
		} else {
			$applied = $this->write_redirect( $from, $to, $code, $method );
		}

		Ratesight_Logger::log_update(
			Ratesight_Logger::log_pending( "Redirect: {$from} → {$to}", '', wp_json_encode( $data ) ),
			0,
			Ratesight_Logger::STATUS_MODIFIED,
			"Redirect set via API ({$method}): {$code} {$from} → {$to}"
		);

		Ratesight_Recovery_Log::log( 'redirect', $from, $to, [ 'code' => $code, 'method' => $method ] );

		return new \WP_REST_Response( array_filter( array(
			'ok'               => $applied,
			'applied'          => $applied,
			'method'           => $method,
			'requested_method' => $requested_method,
			'note'             => $note,
		), static function ( $v ) { return $v !== null; } ), $applied ? 200 : 500 );
	}

	/**
	 * Detect which redirect system is available (first match wins).
	 */
	private function detect_redirect_method(): string {
		return Ratesight_Redirect_Writer::detect_method();
	}

	/**
	 * Write the redirect using the detected method. Idempotent (upsert by `from`).
	 */
	private function write_redirect( string $from, string $to, int $code, string $method ): bool {
		switch ( $method ) {
			case 'redirection':
				// 3.15.5: exact-match items, errors checked, native fallback (Ratesight_Redirect_Writer).
				return Ratesight_Redirect_Writer::write( $from, $to, $code, 'redirection' )[0];

			case 'rankmath':
				try {
					global $wpdb;
					$table    = $wpdb->prefix . 'rank_math_redirections';  // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
					$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE sources LIKE %s LIMIT 1", '%' . $wpdb->esc_like( $from ) . '%' ) );  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$sources  = wp_json_encode( array( array( 'pattern' => $from, 'comparison' => 'exact' ) ) );
					if ( $existing ) {
						$wpdb->update( $table, array( 'url_to' => $to, 'header_code' => $code, 'sources' => $sources ), array( 'id' => (int) $existing ) );  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
					} else {
						$wpdb->insert( $table, array(  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
							'sources'     => $sources,
							'url_to'      => $to,
							'header_code' => $code,
							'status'      => 'active',
							'created'     => current_time( 'mysql' ),
							'updated'     => current_time( 'mysql' ),
						) );
					}
					return true;
				} catch ( \Throwable $e ) {
					return $this->write_redirect( $from, $to, $code, 'native' );
				}

			case 'yoast_premium':
				try {
					$manager = new \WPSEO_Redirect_Manager();
					$manager->delete_url( $from );
					$redirect = new \WPSEO_Redirect( $from, $to, $code );
					$manager->save_url_redirect( $redirect );
					return true;
				} catch ( \Throwable $e ) {
					return $this->write_redirect( $from, $to, $code, 'native' );
				}

			case 'native':
			default:
				$redirects          = get_option( 'ratesight_rs_redirects', array() );
				// Normalise key to /slug/ format so handle_redirects always finds it.
				$key                = '/' . trim( $from, '/' ) . '/';
				$redirects[ $key ]  = array(
					'redirect_to' => $to,
					'code'        => $code,
					'set_by_api'  => true,
					'created_at'  => current_time( 'mysql' ),
				);
				update_option( 'ratesight_rs_redirects', $redirects, false );
				return true;
		}
	}

	// -------------------------------------------------------------------------
	// GET /capabilities
	// -------------------------------------------------------------------------

	/**
	 * Return value-free local connection state for the dashboard fleet inventory.
	 */
	public function handle_connection_status( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( self::connection_status_body(), 200 );
	}

	/**
	 * The connection-status body (contract ratesight-connection-status-v1). One builder for the
	 * signed GET /connection-status answer and for the hourly heartbeat the site sends itself.
	 */
	/** The plugin's folder name when it is a plain short name, else null. */
	public static function plugin_directory_name(): ?string {
		if ( ! defined( 'RATESIGHT_PLUGIN_DIR' ) ) return null;
		$name = basename( rtrim( (string) RATESIGHT_PLUGIN_DIR, '/\\' ) );
		return preg_match( '/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,63}$/', $name ) ? $name : null;
	}

	public static function connection_status_body(): array {
		$auth = Ratesight_Request_Auth::capability_auth();

		return array(
			'contract' => 'ratesight-connection-status-v1',
			'plugin'   => array(
				'version'          => defined( 'RATESIGHT_RELEASE_VERSION' ) ? RATESIGHT_RELEASE_VERSION : null,
				'wordpressVersion' => function_exists( 'get_bloginfo' ) ? get_bloginfo( 'version' ) : null,
				'phpVersion'       => PHP_VERSION,
				// Folder name only, never a path. Lets the dashboard count copies that are not in the
				// standard `ratesight` folder. Signed body only: the unsigned capabilities do not carry it.
				'directory'        => self::plugin_directory_name(),
			),
			'site'     => array(
				'ratesightIdConfigured' => trim( (string) Ratesight_Options::get( 'code_id' ) ) !== '',
			),
			'requestAuth' => array(
				'mode'             => $auth['mode'],
				'configured'       => (bool) $auth['configured'],
				'readinessCurrent' => (bool) $auth['readiness_current'],
				'readinessExpires' => $auth['readiness_expires'],
			),
			'pairing' => Ratesight_Pairing::status(),
			'enrollment' => class_exists( 'Ratesight_Enrollment' ) ? Ratesight_Enrollment::status() : array( 'supported' => false, 'accepted' => false, 'code' => null, 'httpStatus' => null, 'attemptedAt' => null ),
			'publicationEvents' => class_exists( 'Ratesight_Publication_Events' ) ? Ratesight_Publication_Events::status() : array( 'pending' => 0, 'oldestQueuedAt' => null ),
			'legacyProviderResidue' => array(
				'gsc' => array(
					'credentialConfigured' => Ratesight_OAuth_Client::is_connected( 'gsc' ),
					'selectionConfigured'  => Ratesight_GSC_Client::is_locked(),
				),
				'gbp' => array(
					'credentialConfigured' => Ratesight_OAuth_Client::is_connected( 'gbp' ),
					'selectionConfigured'  => Ratesight_GBP_Client::is_locked(),
				),
				'bing' => array(
					'credentialConfigured' => Ratesight_Bing_Client::is_connected(),
					'selectionConfigured'  => Ratesight_Bing_Client::is_locked(),
				),
				'deepseek' => array(
					'credentialConfigured' => (bool) Ratesight_Options::secret_setting_status( 'deepseek_api_key' )['configured'],
				),
			),
			'retainedLocal' => array(
				'indexNowConfigured' => trim( (string) get_option( 'ratesight_indexnow_key', '' ) ) !== '',
			),
			// Whether image optimization is on and whether the site owner typed a complete location.
			// Booleans only: no coordinate, city or state is ever in this body.
			'images' => array(
				'optimizationOn'  => (bool) Ratesight_Options::get( 'img_opt_enabled' ),
				'siteLocationSet' => class_exists( 'Ratesight_Photo_Location' ) && Ratesight_Photo_Location::site_location() !== null,
			),
			// The location the dashboard supplied for photos (GET /photo-location returns the values).
			'photoLocation' => class_exists( 'Ratesight_Photo_Location' ) ? Ratesight_Photo_Location::status_summary() : array( 'suggested' => false, 'optOut' => false, 'setAt' => null ),
			// Pages the site collects itself: counts, the time and the code of the last collection. No ids, no titles.
			'crmPages' => class_exists( 'Ratesight_CRM_Page_Queue' ) ? Ratesight_CRM_Page_Queue::status() : array( 'waiting' => 0, 'open' => 0, 'lastRunAt' => null, 'lastCode' => null ),
		);
	}

	/**
	 * GET /wp-json/ratesight/v1/redirects-log?since=&limit=
	 * Returns every redirect served (explicit + fuzzy) since the given ISO timestamp.
	 * Omit since= to get the last {limit} entries (default 100).
	 */
	/**
	 * GET /wp-json/ratesight/v1/redirects
	 * Returns the current explicit redirect map so an external audit can read
	 * live state and stay idempotent (rather than replaying a local set-only log).
	 */
	public function handle_redirects_list( \WP_REST_Request $request ): \WP_REST_Response {
		$map       = get_option( 'ratesight_rs_redirects', array() );
		$redirects = array();
		foreach ( (array) $map as $from => $entry ) {
			$redirects[] = array(
				'from' => (string) $from,
				'to'   => (string) ( $entry['redirect_to'] ?? '' ),
				'code' => (int) ( $entry['code'] ?? 301 ),
			);
		}
		return new \WP_REST_Response( array(
			'count'     => count( $redirects ),
			'redirects' => $redirects,
		), 200 );
	}

	public function handle_redirects_log( \WP_REST_Request $request ): \WP_REST_Response {
		$since   = sanitize_text_field( $request->get_param( 'since' ) ?? '' );
		$limit   = min( absint( $request->get_param( 'limit' ) ?: 100 ), 1000 );
		$entries = Ratesight_Redirect_Serve_Log::since( $since, $limit );

		return new \WP_REST_Response( array(
			'count'   => count( $entries ),
			'since'   => $since ?: null,
			'entries' => $entries,
		), 200 );
	}

	/**
	 * GET /wp-json/ratesight/v1/capabilities
	 * Returns what this site supports so the tool knows before trying anything.
	 * Returns only negotiation metadata and feature/provider ownership booleans.
	 */
	public function handle_capabilities( \WP_REST_Request $request ): \WP_REST_Response {
		// Detect dominant page builder from plugin activation, not page content.
		// (Content-level detection requires a specific page — this is site-level.)
		$page_builder = 'classic';
		$can_recreate = true;
		$active       = (array) get_option( 'active_plugins', array() );

		// Network-active plugins.
		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );
			$active  = array_merge( $active, array_keys( $network ) );
		}

		foreach ( $active as $plugin_file ) {
			$slug = dirname( $plugin_file );
			if ( in_array( $slug, array( 'elementor', 'elementor-pro' ), true ) || class_exists( '\Elementor\Plugin' ) ) {
				$page_builder = 'elementor';
				$can_recreate = false;
				break;
			}
			if ( in_array( $slug, array( 'beaver-builder-lite-version', 'bb-plugin' ), true ) || class_exists( 'FLBuilder' ) ) {
				$page_builder = 'beaver_builder';
				$can_recreate = false;
				break;
			}
			if ( in_array( $slug, array( 'divi-builder', 'Divi' ), true ) || function_exists( 'et_setup_theme' ) ) {
				$page_builder = 'divi';
				break;
			}
			if ( class_exists( 'WPBMap' ) || function_exists( 'vc_map' ) ) {
				$page_builder = 'wpbakery';
				break;
			}
		}
		// Gutenberg is always available but only dominant if no other builder detected.
		if ( $page_builder === 'classic' && function_exists( 'register_block_type' ) ) {
			$page_builder = 'gutenberg';
		}

		return new \WP_REST_Response( array(
			'plugin_version'       => defined( 'RATESIGHT_RELEASE_VERSION' ) ? RATESIGHT_RELEASE_VERSION : null,
			'auth'                 => Ratesight_Request_Auth::capability_auth(),
			'pairing'              => Ratesight_Pairing::status(),
			'plugin_update'        => array( 'contract' => Ratesight_Release_Update::CONTRACT, 'preflight' => true, 'apply' => true ),
			'create_page'          => true,
			'set_redirect'         => true,
			'delete_redirect'      => true,
			// Since 3.15.5: POST /redirect honours method:"native" (the plugin's own map whatever other
			// redirect system is active) and reports where the rule was really stored.
			'redirect_force_native' => true,
			'list_redirects'       => true,
			'can_recreate'         => $can_recreate,
			'update_page'          => true,
			// Since 3.2.19: update-page is an edit verb only — it never changes
			// post_status, so writing SEO meta to a draft leaves it a draft.
			'update_page_preserves_status' => true,
			// Since 3.2.19: recoverable removal verbs (wp_trash_post /
			// wp_untrash_post). Absent = the site only has the permanent
			// DELETE /create-page and cannot be asked to trash anything.
			'trash_page'           => true,
			'restore_page'         => true,
			// Since 3.2.19: DELETE /create-page honours dry_run instead of
			// deleting regardless.
			'delete_page_dry_run'  => true,
			'related_links'        => true,
			'runtime_404_routing'  => true,
			// Since 3.14.0: the effective fuzzy 404 mode and whether an admin chose it.
			// An unset option now resolves to 'off' (explicit: false).
			'fuzzy_404'            => Ratesight_Runtime_404_Router::mode_state(),
			// Since 3.4.0: POST /update-page honours dry_run instead of writing regardless.
			'update_page_dry_run'  => true,
			// Since 3.4.0: POST /media-alt can correct alt text on an existing attachment. Before
			// this, alt text was only ever set implicitly at upload time and could not be repaired.
			'media_alt'            => true,
			// Since 3.15.0: POST /update-page accepts `schema` (the page's JSON-LD block, _rs_schema) and
			// GET /update-page reports it as stored, with its sha256.
			'schema_write'         => true,
			// Since 3.4.0: TOP-LEVEL, mirroring provider_ownership.indexnow below. The submitter has
			// existed for a long time but had no REST route; callers gate on a top-level flag, so the
			// nested one alone kept the capability permanently switched off for them.
			'indexnow'             => true,
			// Since 3.16.0: GET/POST /install-lock turns the plugin/theme install lock (a fixed mu-plugin) on or off.
			'install_lock'         => true,
			// Since 3.16.0: GET/POST/DELETE /llms-txt stores the site's /llms.txt and serves it.
			'llms_txt'             => true,
			// GET/POST/DELETE /photo-location stores the business location the dashboard supplies for photos.
			'photo_location'       => true,
			// GET/POST /image-optimization reads the image optimization switch and turns it on or off.
			'image_optimization_switch' => true,
			// GET/POST /image-optimization/existing reads, starts and stops the one-at-a-time run over existing images.
			'image_existing_run'   => true,
			// The site sends a signed hourly "I am alive" report to the dashboard (Ratesight_Heartbeat).
			'heartbeat'            => array( 'supported' => true, 'contract' => Ratesight_Heartbeat::CONTRACT ),
			'provider_ownership'   => array(
				'gbp_auto_post'   => false, // Retired in 3.13.0: the dashboard owns blog to GBP posts.
				'bing_submission' => (string) Ratesight_Options::get( 'bing_api_key' ) !== '',
				'indexnow'        => true,
			),
			'post_types'           => array(
				'rs_page' => 'Ratesight page (city/service landing pages) — send post_type: "rs_page" explicitly',
				'post'    => 'Standard WordPress blog post — default when post_type is omitted',
			),
		), 200 );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function validate_payload( mixed $data ): bool|WP_Error {
		if ( empty( $data ) || ! is_array( $data ) ) {
			return new \WP_Error( 'rs_empty_payload', 'Request body is empty or not valid JSON.' );
		}
		if ( empty( $data['title'] ) ) {
			return new \WP_Error( 'rs_missing_field', 'Required field "title" is missing or empty.' );
		}
		// Body content: accept content_html (tool contract) or article (legacy
		// field name) — do_handle_request() aliases one to the other.
		if ( empty( $data['content_html'] ) && empty( $data['article'] ) ) {
			return new \WP_Error( 'rs_missing_field', 'Required field "content_html" (or "article") is missing or empty.' );
		}
		return true;
	}

	/**
	 * Re-process a stored raw payload without going through the HTTP/auth layer.
	 * Used by the admin retry action. Returns a WP_REST_Response or WP_Error.
	 *
	 * @param string $raw_payload  JSON string from the log row's raw_payload column.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function replay_payload( string $raw_payload ) {
		$request = new \WP_REST_Request( 'POST', '/ratesight/v1/create-page' );
		$request->set_body( $raw_payload );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body_params( (array) json_decode( $raw_payload, true ) );

		$handler = new self();
		return $handler->handle_request( $request );
	}

	private function get_caller_ip() {
		if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$ip = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) return $ip;
		}
		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$ip = trim( explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) )[0] );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) return $ip;
		}
		return sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	}
}
