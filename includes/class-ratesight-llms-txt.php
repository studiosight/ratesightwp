<?php
/**
 * Ratesight llms.txt: a signed route that stores the site's /llms.txt, and the front-end
 * handler that serves it.
 *
 * Since 3.16.0 (unreleased). The Ratesight dashboard builds the llms.txt text (a plain
 * Markdown summary of the business for AI answer engines) and, after an operator approves
 * it, sends it here through the assistant's signed request. The text is stored in one
 * option and served at /llms.txt. Nothing is written to disk.
 *
 * Endpoint (namespace ratesight/v1):
 *   GET    /llms-txt  signed read: what is stored (sha256, bytes, updated_at), whether a
 *                     physical llms.txt file shadows it, and whether this install sits at
 *                     the domain root. Never returns the text itself.
 *   POST   /llms-txt  signed mutation: { content: string, path?: "/llms.txt", dry_run?: bool,
 *                     expected_sha256?: string }. expected_sha256 is the sha256 of what the
 *                     caller last read (or "" for nothing stored): a mismatch is refused, so
 *                     two writers never overwrite each other blind. The previous text is kept.
 *   DELETE /llms-txt  signed mutation: { dry_run?: bool, restore_previous?: bool }. Stops
 *                     serving (or puts the previous text back when restore_previous is set).
 *
 * Refusals (409) instead of a write that would not be served:
 *   rs_llms_txt_physical_file  a real llms.txt file exists in the WordPress root; the web
 *                              server serves that file and never reaches WordPress.
 *   rs_llms_txt_not_site_root  WordPress lives in a sub-folder, so its /llms.txt is not the
 *                              domain's /llms.txt.
 *
 * Served responses carry X-Ratesight-Llms-Txt: <sha256> so a public read can tell our file
 * from someone else's.
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Llms_Txt {

	const ROUTE_NAMESPACE = 'ratesight/v1';
	const ROUTE_PATH      = '/llms-txt';
	const OPTION          = 'ratesight_llms_txt';
	const MAX_BYTES       = 102400;
	const SERVED_PATH     = '/llms.txt';
	const HEADER          = 'X-Ratesight-Llms-Txt';

	public static function register_routes() {
		register_rest_route( self::ROUTE_NAMESPACE, self::ROUTE_PATH, array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'handle_get' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_read' ),
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_post' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_mutation' ),
			),
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( __CLASS__, 'handle_delete' ),
				'permission_callback' => array( 'Ratesight_Request_Auth', 'authorize_mutation' ),
			),
		) );
	}

	/** The stored record, or null when nothing (valid) is stored. */
	public static function stored(): ?array {
		$raw = get_option( self::OPTION, null );
		if ( ! is_array( $raw ) || ! isset( $raw['content'] ) || ! is_string( $raw['content'] ) || $raw['content'] === '' ) {
			return null;
		}
		return $raw;
	}

	/** True when a real llms.txt file sits in the WordPress root (the web server serves it, not us). */
	public static function physical_file_exists(): bool {
		return file_exists( rtrim( ABSPATH, '/' ) . '/llms.txt' );
	}

	/** The path part of home_url(), '' at the domain root. */
	public static function home_path(): string {
		$path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return rtrim( $path, '/' );
	}

	public static function status(): array {
		$stored = self::stored();
		return array(
			'stored'          => $stored !== null,
			'sha256'          => $stored ? hash( 'sha256', $stored['content'] ) : null,
			'bytes'           => $stored ? strlen( $stored['content'] ) : null,
			'updated_at'      => $stored['updated_at'] ?? null,
			'has_previous'    => $stored !== null && is_array( $stored['previous'] ?? null ),
			'physical_file'   => self::physical_file_exists(),
			'site_root'       => self::home_path() === '',
			'served_path'     => self::SERVED_PATH,
			'max_bytes'       => self::MAX_BYTES,
		);
	}

	/** Why this text cannot be stored, or '' when it can. */
	public static function content_problem( $content ): string {
		if ( ! is_string( $content ) ) {
			return 'content must be a string';
		}
		if ( trim( $content ) === '' ) {
			return 'content is empty';
		}
		if ( strlen( $content ) > self::MAX_BYTES ) {
			return 'content is larger than ' . self::MAX_BYTES . ' bytes';
		}
		if ( preg_match( '//u', $content ) !== 1 ) {
			return 'content is not valid UTF-8';
		}
		if ( preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $content ) === 1 ) {
			return 'content contains control characters';
		}
		return '';
	}

	private static function refusal( string $code, string $message, int $status ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'ok' => false, 'code' => $code, 'message' => $message ) + self::status(), $status );
	}

	/** Refusal when a write here would not be what the domain serves at /llms.txt, else null. */
	private static function serving_refusal(): ?\WP_REST_Response {
		if ( self::physical_file_exists() ) {
			return self::refusal( 'rs_llms_txt_physical_file', 'A real llms.txt file exists in the WordPress folder; the web server serves that file, so a stored llms.txt would never be seen.', 409 );
		}
		if ( self::home_path() !== '' ) {
			return self::refusal( 'rs_llms_txt_not_site_root', 'WordPress is installed in a sub-folder, so its /llms.txt is not the domain /llms.txt.', 409 );
		}
		return null;
	}

	private static function bool_param( array $data, string $key ): ?bool {
		if ( ! array_key_exists( $key, $data ) ) {
			return false;
		}
		return filter_var( $data[ $key ], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
	}

	public static function handle_get( $request ) {
		return new \WP_REST_Response( array( 'ok' => true ) + self::status(), 200 );
	}

	public static function handle_post( $request ) {
		$data    = $request->get_json_params() ?: $request->get_body_params();
		$data    = is_array( $data ) ? $data : array();
		$dry_run = self::bool_param( $data, 'dry_run' );
		if ( $dry_run === null ) {
			return self::refusal( 'rs_llms_txt_dry_run_invalid', '"dry_run" must be true or false.', 422 );
		}
		if ( array_key_exists( 'path', $data ) && $data['path'] !== self::SERVED_PATH ) {
			return self::refusal( 'rs_llms_txt_path_invalid', 'Only /llms.txt can be written.', 422 );
		}
		$content = $data['content'] ?? null;
		$problem = self::content_problem( $content );
		if ( $problem !== '' ) {
			return self::refusal( 'rs_llms_txt_content_invalid', $problem . '.', 422 );
		}
		$before = self::status();
		if ( array_key_exists( 'expected_sha256', $data ) ) {
			$expected = is_string( $data['expected_sha256'] ) ? strtolower( $data['expected_sha256'] ) : null;
			if ( $expected === null || $expected !== (string) ( $before['sha256'] ?? '' ) ) {
				return self::refusal( 'rs_llms_txt_changed', 'The stored llms.txt is not the one the caller read. Read it again before writing.', 409 );
			}
		}
		$blocked = self::serving_refusal();
		if ( $blocked ) {
			return $blocked;
		}
		$sha = hash( 'sha256', $content );
		if ( $dry_run ) {
			return new \WP_REST_Response( array( 'ok' => true, 'dry_run' => true, 'sha256' => $sha, 'bytes' => strlen( $content ), 'unchanged' => $before['sha256'] === $sha, 'before' => $before ), 200 );
		}
		$stored = self::stored();
		$record = array(
			'content'    => $content,
			'updated_at' => gmdate( 'c' ),
			'previous'   => ( $stored && hash( 'sha256', $stored['content'] ) !== $sha ) ? array( 'content' => $stored['content'], 'updated_at' => $stored['updated_at'] ?? null ) : ( $stored['previous'] ?? null ),
		);
		update_option( self::OPTION, $record, false );
		$after = self::status();
		return new \WP_REST_Response( array( 'ok' => $after['sha256'] === $sha, 'sha256' => $sha, 'bytes' => strlen( $content ), 'dry_run' => false, 'before' => $before, 'after' => $after ), 200 );
	}

	public static function handle_delete( $request ) {
		$data    = $request->get_json_params() ?: $request->get_body_params();
		$data    = is_array( $data ) ? $data : array();
		$dry_run = self::bool_param( $data, 'dry_run' );
		$restore = self::bool_param( $data, 'restore_previous' );
		if ( $dry_run === null || $restore === null ) {
			return self::refusal( 'rs_llms_txt_flag_invalid', '"dry_run" and "restore_previous" must be true or false.', 422 );
		}
		$before = self::status();
		$stored = self::stored();
		$prev   = is_array( $stored['previous'] ?? null ) && is_string( $stored['previous']['content'] ?? null ) ? $stored['previous'] : null;
		if ( $restore && ! $prev ) {
			return self::refusal( 'rs_llms_txt_no_previous', 'There is no previous llms.txt to put back.', 409 );
		}
		if ( $dry_run ) {
			return new \WP_REST_Response( array( 'ok' => true, 'dry_run' => true, 'would' => $restore ? 'restore_previous' : 'remove', 'before' => $before ), 200 );
		}
		if ( $restore ) {
			update_option( self::OPTION, array( 'content' => $prev['content'], 'updated_at' => gmdate( 'c' ), 'previous' => null ), false );
		} else {
			delete_option( self::OPTION );
		}
		return new \WP_REST_Response( array( 'ok' => true, 'dry_run' => false, 'before' => $before, 'after' => self::status() ), 200 );
	}

	// ── Serving ───────────────────────────────────────────────────────────────

	/** True when this request asks for the domain's /llms.txt (query string ignored). */
	public static function is_llms_request(): bool {
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
		if ( $method !== 'GET' && $method !== 'HEAD' ) {
			return false;
		}
		$uri  = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		$path = (string) parse_url( $uri, PHP_URL_PATH );
		return $path === self::SERVED_PATH && self::home_path() === '';
	}

	/** template_redirect hook (priority 0): serve the stored text and stop, or do nothing (WordPress answers 404 as before). */
	public static function maybe_serve() {
		if ( ! self::is_llms_request() ) {
			return;
		}
		$stored = self::stored();
		if ( ! $stored ) {
			return;
		}
		self::send( $stored['content'] );
		exit;
	}

	public static function send( string $content ): void {
		// Page-cache plugins that honour it (WP Rocket, W3TC, WP Super Cache, LiteSpeed) skip storing this answer.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'Cache-Control: public, max-age=60' );
			header( 'X-Content-Type-Options: nosniff' );
			header( self::HEADER . ': ' . hash( 'sha256', $content ) );
		}
		if ( strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) !== 'HEAD' ) {
			echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text file, served as text/plain with nosniff.
		}
	}
}
