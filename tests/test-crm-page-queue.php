<?php
/**
 * CRM pages the site collects itself (Ratesight_CRM_Page_Queue), against the real create-page
 * handler, request-auth class, post creator and deferred publisher. WordPress itself is an
 * in-memory stand-in: options, posts, post meta, terms and scheduled events.
 *
 * Part 1 pins the direct, unsigned CRM post (same requests, same results as before this class
 * existed). It uses nothing new, so it also runs on a tree without the queue class.
 * Part 2 covers the queue.
 *
 * A "kill" is simulated by copying the stored state at a chosen point, letting the run finish,
 * and putting the copy back: what a process that died at that point would have left behind.
 *
 * Run: php tests/test-crm-page-queue.php
 * All data is invented.
 */
declare(strict_types=1);

define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'OBJECT', 'OBJECT' );

const FIXTURE_SECRET = 'fixture-secret-that-must-never-appear';
const FIXTURE_OID    = '424242';
const CRM_ADDRESS    = '67.199.171.42';

// ---------------------------------------------------------------------------
// The stand-in site
// ---------------------------------------------------------------------------

$world    = array();
$settings = array();
$counters = array();
$points   = array(); // name => callable, run at named points inside the stand-ins.
$dash     = null;

function world_reset(): void {
	global $world, $settings, $counters, $points, $dash;
	$world = array(
		'options' => array(
			'ratesight_auth_mode'      => 'observe_v2',
			'ratesight_webhook_secret' => FIXTURE_SECRET,
		),
		'posts'   => array(),
		'meta'    => array(),
		'terms'   => array(),
		'cron'    => array(),
		'log'     => array(),
		'next_id' => 101,
		'next_log' => 1,
	);
	$settings = array( 'code_id' => FIXTURE_OID, 'post_status' => 'publish', 'page_status' => 'publish', 'post_author' => 1, 'default_layout' => 'standard', 'default_page_layout' => 'landing', 'default_show_title' => true, 'parent_category' => 0, 'rs_page_parent_category' => 0 );
	$counters = array( 'option_writes' => 0, 'http' => 0, 'publish_fails' => false, 'paired' => true );
	$points   = array();
	$dash     = new Fake_Dashboard();
	$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	unset( $_SERVER['QUERY_STRING'] );
}
function point( string $name ): void { global $points; if ( isset( $points[ $name ] ) ) { $points[ $name ](); } }
function snapshot(): string { global $world, $dash; return serialize( array( $world, $dash ) ); }
function restore( string $copy ): void { global $world, $dash; list( $world, $dash ) = unserialize( $copy ); }

function get_option( $key, $default = false ) { global $world; return array_key_exists( $key, $world['options'] ) ? $world['options'][ $key ] : $default; }
function update_option( $key, $value, $autoload = null ) { global $world, $counters; $counters['option_writes']++; $world['options'][ $key ] = $value; return true; }
function add_option( $key, $value = '', $deprecated = '', $autoload = 'yes' ) {
	global $world, $counters;
	if ( array_key_exists( $key, $world['options'] ) ) {
		// WordPress asks its cache first. When the cache wrongly says "no such option", the database
		// statement decides: it reports a change, and so success, only when the value differs.
		if ( empty( $counters['stale_cache'] ) || $world['options'][ $key ] === $value ) return false;
		$world['options'][ $key ] = $value;
		return true;
	}
	$counters['option_writes']++;
	$world['options'][ $key ] = $value;
	if ( strpos( $key, 'ratesight_crm_page_claim_' ) === 0 ) point( 'after_claim' );
	return true;
}
function delete_option( $key ) { global $world, $counters; if ( ! array_key_exists( $key, $world['options'] ) ) return false; $counters['option_writes']++; unset( $world['options'][ $key ] ); return true; }
function home_url( $path = '/' ) { return 'https://site.example' . $path; }
function admin_url( $path = '' ) { return 'https://site.example/wp-admin/' . $path; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function untrailingslashit( $value ) { return rtrim( $value, '/' ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function apply_filters( $hook, $value ) { return $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_file_name( $value ) { return preg_replace( '/[^A-Za-z0-9._-]/', '', (string) $value ); }
function sanitize_title( $value ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $value ) ), '-' ); }
function esc_url_raw( $value ) { return (string) $value; }
function wp_kses_post( $value ) { return (string) $value; }
function wp_slash( $value ) { return $value; }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, (array) $args ); }
function wp_generate_password( $n ) { return str_repeat( 'x', $n ); }
function post_type_exists( $type ) { return true; }
function get_user_by( $field, $value ) { return 1 === (int) $value ? (object) array( 'ID' => 1 ) : false; }
function get_term() { return null; }
function spawn_cron() {}
function _get_cron_array() { global $world; $crons = array(); foreach ( $world['cron'] as $n => $event ) $crons[ 1700000000 + $n ][ $event['hook'] ][ 'k' . $n ] = array( 'schedule' => false, 'args' => $event['args'] ); return $crons; }
function wp_schedule_single_event( $time, $hook, $args ) { global $world; $world['cron'][] = array( 'hook' => $hook, 'args' => $args ); return true; }
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code']; }
function wp_remote_retrieve_body( $response ) { return $response['body']; }
function wp_remote_post( $url, $args ) {
	global $counters, $dash;
	if ( strpos( $url, 'https://dash.ratesight.com/' ) !== 0 ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => '{"ok":true}' ); // Search-engine pings of the publisher.
	}
	$counters['http']++;
	point( 'before_call_' . $counters['http'] );
	return $dash->handle( $url, $args );
}

function get_post( $id ) { global $world; return isset( $world['posts'][ $id ] ) ? (object) $world['posts'][ $id ] : null; }
function get_post_type( $id ) { global $world; return $world['posts'][ $id ]['post_type'] ?? false; }
function get_permalink( $id ) { global $world; return isset( $world['posts'][ $id ] ) ? 'https://site.example/' . $world['posts'][ $id ]['post_name'] . '/' : false; }
function get_sample_permalink( $id ) { global $world; return array( 'https://site.example/%postname%/', $world['posts'][ $id ]['post_name'] ); }
function get_page_by_path( $slug, $output = OBJECT, $types = 'page' ) {
	global $world;
	foreach ( $world['posts'] as $post ) {
		if ( $post['post_name'] === $slug && in_array( $post['post_type'], (array) $types, true ) ) return (object) $post;
	}
	return null;
}
function wp_unique_post_slug( $slug, $id, $status, $type, $parent ) {
	global $world;
	$taken = array_column( $world['posts'], 'post_name' );
	$candidate = $slug;
	for ( $n = 2; in_array( $candidate, $taken, true ); $n++ ) $candidate = $slug . '-' . $n;
	return $candidate;
}
function wp_insert_post( $data, $wp_error = false ) {
	global $world;
	point( 'before_insert' );
	$id = $world['next_id']++;
	$world['posts'][ $id ] = array(
		'ID' => $id, 'post_title' => $data['post_title'], 'post_name' => $data['post_name'], 'post_excerpt' => $data['post_excerpt'] ?? '',
		'post_content' => $data['post_content'], 'post_status' => $data['post_status'], 'post_author' => $data['post_author'] ?? 0,
		'post_type' => $data['post_type'], 'post_parent' => $data['post_parent'] ?? 0,
	);
	point( 'after_row' );
	if ( ! empty( $data['post_category'] ) ) $world['terms'][ $id ]['category'] = $data['post_category'];
	foreach ( (array) ( $data['meta_input'] ?? array() ) as $key => $value ) $world['meta'][ $id ][ $key ] = $value;
	point( 'after_insert' );
	return $id;
}
function wp_update_post( $args, $wp_error = false ) {
	global $world, $counters;
	if ( isset( $args['post_status'] ) && $counters['publish_fails'] ) return new WP_Error( 'stand_in_refused', 'Status change refused.' );
	$world['posts'][ $args['ID'] ] = array_merge( $world['posts'][ $args['ID'] ], $args );
	return $args['ID'];
}
function update_post_meta( $id, $key, $value ) { global $world; $world['meta'][ $id ][ $key ] = $value; return true; }
function get_post_meta( $id, $key = '', $single = false ) { global $world; return $world['meta'][ $id ][ $key ] ?? ''; }
function set_post_thumbnail( $id, $attachment ) { return update_post_meta( $id, '_thumbnail_id', $attachment ); }
function wp_set_object_terms( $id, $terms, $taxonomy ) { global $world; $world['terms'][ $id ][ $taxonomy ] = (array) $terms; }
function get_posts( $args ) {
	global $world;
	$ids = array();
	foreach ( $world['posts'] as $id => $post ) {
		if ( ! in_array( $post['post_type'], (array) $args['post_type'], true ) || ! in_array( $post['post_status'], (array) $args['post_status'], true ) ) continue;
		if ( ( $world['meta'][ $id ][ $args['meta_key'] ] ?? null ) !== $args['meta_value'] ) continue;
		$ids[] = $id;
	}
	sort( $ids );
	return array_slice( $ids, 0, (int) $args['numberposts'] );
}

class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
class WP_REST_Server { const READABLE = 'GET'; const CREATABLE = 'POST'; const DELETABLE = 'DELETE'; }
class WP_REST_Response {
	public function __construct( public $data = null, public $status = 200 ) {}
	public function get_data() { return $this->data; }
	public function get_status() { return $this->status; }
}
class WP_REST_Request {
	private array $headers = array();
	private string $body = '';
	private array $body_params = array();
	public array $query = array();
	public function __construct( private string $method = '', private string $route = '' ) {}
	public function set_header( $name, $value ) { $this->headers[ strtolower( str_replace( '_', '-', $name ) ) ] = $value; }
	public function get_header( $name ) { return $this->headers[ strtolower( str_replace( '_', '-', $name ) ) ] ?? ''; }
	public function set_body( $body ) { $this->body = $body; }
	public function get_body() { return $this->body; }
	public function set_body_params( $params ) { $this->body_params = $params; }
	public function get_body_params() { return $this->body_params; }
	public function get_json_params() { return json_decode( $this->body, true ); }
	public function get_query_params() { return $this->query; }
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
}

class Ratesight_Options { public static function get( string $key ) { global $settings; return $settings[ $key ] ?? ''; } }
class Ratesight_Pairing { public static function is_connected(): bool { global $counters; return $counters['paired']; } }
class Ratesight_Logger {
	const STATUS_PENDING = 'pending'; const STATUS_MODIFIED = 'modified'; const STATUS_FAILED = 'failed'; const STATUS_SUCCESS = 'success'; const STATUS_SUCCESS_WARNINGS = 'success_warnings';
	public static function log_pending( $title = '', $category = '', $raw = '' ) { global $world; $id = $world['next_log']++; $world['log'][ $id ] = array( 'status' => 'pending', 'post_id' => 0 ); return $id; }
	public static function log_update( $id, $post_id, $status, $notes = '' ) { global $world; $world['log'][ $id ] = array( 'status' => $status, 'post_id' => (int) $post_id ); }
	public static function log_error() {}
	public static function latest_status_for_post( int $post_id ): ?string { global $world; $found = null; foreach ( $world['log'] as $row ) { if ( $row['post_id'] === $post_id ) $found = $row['status']; } return $found; }
}
class Ratesight_Category_Handler { public function resolve( $child, $parent_id, $parent_name ) { return '' === (string) $child ? 0 : 7000 + strlen( (string) $child ); } }
class Ratesight_RS_Category_Handler { public function resolve( $child, $parent_id, $parent_name ) { return '' === (string) $child ? 0 : 8000 + strlen( (string) $child ); } }
class Ratesight_SEO_Writer { public function write( $id, $title = null, $description = null ) { update_post_meta( $id, '_rs_meta_title', $title ); update_post_meta( $id, '_rs_meta_description', $description ); } }
class Ratesight_Layout_Writer { public function write( $id, $layout = '' ) { update_post_meta( $id, '_rs_layout', $layout ); } }
class Ratesight_Title_Writer { public function write( $id, $show = true ) { update_post_meta( $id, '_rs_show_title', $show ? 1 : 0 ); } }
class Ratesight_Link_Manager { public static function reapply_manual_links() {} }
class Ratesight_Recovery_Log { public static function log() { return 'x'; } }
class Ratesight_Image_Uploader {
	public function upload( $url, $name, $title ) {
		global $world;
		$id = $world['next_id']++;
		$world['posts'][ $id ] = array( 'ID' => $id, 'post_title' => $title, 'post_name' => 'image-' . $id, 'post_excerpt' => '', 'post_content' => $url . '|' . $name, 'post_status' => 'inherit', 'post_author' => 0, 'post_type' => 'attachment', 'post_parent' => 0 );
		return $id;
	}
}
class Ratesight_IndexNow { public static function submit( $url ) { return true; } }
class Ratesight_Schema { public static function has_schema( $id ) { return true; } public static function generate( $id ) { return array(); } public static function save_schema( $id, $schema ) {} }
class Ratesight_Update_Detector { public static function store_original_hash( $id ) { update_post_meta( $id, '_rs_content_hash', md5( get_post( $id )->post_content ) ); } }
class Ratesight_OAuth_Client { public static function sign_request( $text ) { return array(); } }

/** The dashboard side of the contract, kept to what the plugin can observe. Signs like the real one. */
class Fake_Dashboard {
	public array $items = array();   // item id => array( payload, state, reports[] )
	public array $calls = array();   // decoded request bodies
	public array $problems = array();
	public string $tamper = '';
	public ?string $force_item = null; // hand this item out whatever its state
	public $down = null;             // an answer to give instead (array or WP_Error)
	public ?array $previous = null;  // the last valid answer, for replay
	public string $previous_nonce = '';

	public function add( string $id, array $page ): void { $this->items[ $id ] = array( 'payload' => json_encode( $page ), 'state' => 'waiting', 'reports' => array() ); }
	public function waiting(): int { return count( array_filter( $this->items, static function ( $item ) { return 'waiting' === $item['state']; } ) ); }
	public static function sign( string $secret, string $route, string $text, ?int $timestamp = null ): array {
		$timestamp = (string) ( $timestamp ?? time() );
		$nonce     = rtrim( strtr( base64_encode( random_bytes( 16 ) ), '+/', '-_' ), '=' );
		$digest    = hash( 'sha256', $text );
		$canonical = implode( "\n", array( 'rs-hmac-v2', 'POST', $route, '', $timestamp, $nonce, $digest ) );
		return array( 'keyId' => substr( hash( 'sha256', $secret ), 0, 16 ), 'timestamp' => $timestamp, 'nonce' => $nonce, 'contentSha256' => $digest, 'signature' => 'sha256=' . hash_hmac( 'sha256', $canonical, $secret ) );
	}
	public function handle( string $url, array $args ) {
		if ( null !== $this->down ) return $this->down;
		$headers = $args['headers'];
		$body    = $args['body'];
		$nonce   = (string) $headers['X-Ratesight-Nonce'];
		$expect  = 'sha256=' . hash_hmac( 'sha256', implode( "\n", array( 'rs-hmac-v2', 'POST', '/api/public/wordpress/crm-pages/collect', '', $headers['X-Ratesight-Timestamp'], $nonce, hash( 'sha256', $body ) ) ), FIXTURE_SECRET );
		if ( $url !== 'https://dash.ratesight.com/api/public/wordpress/crm-pages/collect' ) $this->problems[] = 'url ' . $url;
		if ( ! hash_equals( $expect, (string) $headers['X-Ratesight-Signature'] ) || $headers['X-Ratesight-Content-SHA256'] !== hash( 'sha256', $body ) || ( $args['redirection'] ?? 1 ) !== 0 ) $this->problems[] = 'request not signed as agreed';
		if ( strlen( $body ) >= 32768 ) $this->problems[] = 'request too large';
		$sent = json_decode( $body, true );
		$this->calls[] = $sent;
		if ( 'replay' === $this->tamper && null !== $this->previous ) return $this->previous;

		$acknowledged = array();
		foreach ( $sent['results'] as $result ) {
			$id = $result['itemId'];
			if ( ! isset( $this->items[ $id ] ) || 'waiting' === $this->items[ $id ]['state'] ) continue;
			$this->items[ $id ]['reports'][] = $result;
			if ( ! in_array( $this->items[ $id ]['state'], array( 'published', 'draft', 'failed', 'needs_person' ), true ) ) $this->items[ $id ]['state'] = $result['status'];
			$acknowledged[] = $id;
		}
		$item = null;
		if ( 1 === $sent['want'] ) {
			$next = $this->force_item;
			if ( null === $next ) {
				foreach ( $this->items as $id => $candidate ) {
					if ( 'waiting' === $candidate['state'] ) { $next = (string) $id; break; }
				}
			}
			if ( null !== $next ) {
				if ( 'waiting' === $this->items[ $next ]['state'] ) $this->items[ $next ]['state'] = 'handed_out';
				$item = array( 'itemId' => $next, 'payload' => $this->items[ $next ]['payload'], 'payloadSha256' => hash( 'sha256', $this->items[ $next ]['payload'] ) );
			}
		}
		$answer = array( 'contract' => 'ratesight-wordpress-crm-pages-v1', 'oid' => FIXTURE_OID, 'requestNonce' => $nonce, 'acknowledged' => $acknowledged, 'remaining' => $this->waiting(), 'item' => $item );
		$secret = FIXTURE_SECRET;
		$when   = null;
		switch ( $this->tamper ) {
			case 'forged':          $secret = 'another-secret-entirely'; break;
			case 'forged_key_id':   $secret = 'another-secret-entirely'; break;
			case 'stale':           $when = time() - 301; break;
			case 'future':          $when = time() + 301; break;
			case 'other_oid':       $answer['oid'] = '515151'; break;
			case 'other_nonce':     $answer['requestNonce'] = '' !== $this->previous_nonce ? $this->previous_nonce : 'AAAAAAAAAAAAAAAAAAAAAA'; break;
			case 'other_contract':  $answer['contract'] = 'ratesight-wordpress-heartbeat-v1'; break;
			case 'payload_digest':  $answer['item']['payload'] = str_replace( 'Garden', 'Altered', $answer['item']['payload'] ); break; // signed as it is: the page no longer matches its own digest
		}
		$text   = json_encode( $answer );
		$signed = self::sign( $secret, '/ratesight/v1/crm-pages-answer', $text, $when );
		switch ( $this->tamper ) {
			case 'payload_changed':  $text = str_replace( 'Garden', 'Altered', $text ); break;            // changed after signing
			case 'payload_resealed': $text = str_replace( 'Garden', 'Altered', $text ); $signed['contentSha256'] = hash( 'sha256', $text ); break; // changed, digest recomputed, no key
			case 'other_route':      $signed = self::sign( $secret, '/ratesight/v1/create-page', $text ); break;
			case 'other_key':        $signed['keyId'] = '0123456789abcdef'; break;
			case 'forged_key_id':    $signed['keyId'] = substr( hash( 'sha256', FIXTURE_SECRET ), 0, 16 ); break; // the right key id, without the key
			case 'unsigned':         $signed = null; break;
		}
		$response = array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'ok' => true, 'code' => 'wordpress_crm_pages_answer', 'body' => $text, 'signed' => $signed ) ) );
		if ( '' === $this->tamper && null !== $item ) { $this->previous = $response; }
		$this->previous_nonce = $nonce;
		return $response;
	}
}

$root = dirname( __DIR__ );
require $root . '/includes/class-ratesight-request-auth.php';
require $root . '/includes/class-ratesight-crm-publish.php';
require $root . '/includes/class-ratesight-post-creator.php';
require $root . '/includes/class-ratesight-publisher.php';
require $root . '/includes/class-ratesight-webhook-handler.php';
$has_queue = is_file( $root . '/includes/class-ratesight-crm-page-queue.php' );
if ( $has_queue ) {
	require $root . '/includes/class-ratesight-heartbeat.php';
	require $root . '/includes/class-ratesight-crm-page-queue.php';
}

$failures = 0;
$checks   = 0;
function check( bool $ok, string $name ): void { global $failures, $checks; $checks++; if ( ! $ok ) $failures++; echo ( $ok ? 'ok     ' : 'NOT OK ' ) . $name . PHP_EOL; }

function blog_page( array $extra = array() ): array {
	return $extra + array( 'title' => 'Garden Lighting Ideas', 'slug' => 'garden-lighting-ideas', 'content_html' => '<h2>Garden paths</h2><p>Warm light along a path.</p>', 'summary' => 'Ideas for lighting a garden.', 'meta_title' => 'Garden Lighting Ideas | Example Co', 'meta_description' => 'Twelve ways to light a garden.', 'child_category' => 'Lighting', 'featured_image_url' => 'https://images.example/garden.jpg', 'featured_image_name' => 'garden-light.jpg' );
}
function landing_page( array $extra = array() ): array {
	return $extra + array( 'title' => 'Garden Design Service', 'slug' => 'garden-design-service', 'post_type' => 'rs_page', 'article' => '<p>We design a Garden for any yard.</p>', 'child_category' => 'Services', 'layout' => 'wide', 'show_title' => false );
}
/** The direct route: an unsigned POST from the CRM publisher's address. */
function direct_crm_post( array $page ): array {
	$_SERVER['REMOTE_ADDR'] = CRM_ADDRESS;
	$request = new WP_REST_Request( 'POST', '/ratesight/v1/create-page' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( json_encode( $page ) );
	$auth = Ratesight_Request_Auth::authorize_mutation( $request );
	$out  = true === $auth ? ( new Ratesight_Webhook_Handler() )->handle_request( $request ) : null;
	$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	return array( $auth, $out );
}
function run_scheduled(): void {
	global $world;
	$events        = $world['cron'];
	$world['cron'] = array();
	foreach ( $events as $event ) {
		if ( 'ratesight_deferred_publish' === $event['hook'] ) ( new Ratesight_Publisher() )->run( ...$event['args'] );
	}
}
function pages(): array { global $world; return array_values( array_filter( $world['posts'], static function ( $post ) { return 'attachment' !== $post['post_type']; } ) ); }
/** Everything a page consists of, without the queue's own marker and without request ids. */
function site_picture(): array {
	global $world;
	$meta = $world['meta'];
	foreach ( $meta as $id => $keys ) { unset( $meta[ $id ]['_rs_crm_page_item'] ); }
	return array( 'posts' => $world['posts'], 'meta' => $meta, 'terms' => $world['terms'], 'cron' => $world['cron'], 'log' => $world['log'] );
}
function without( array $row, array $keys ): array { foreach ( $keys as $key ) unset( $row[ $key ] ); return $row; }
function fill_daily_limit(): void { global $world; $world['options']['ratesight_trusted_publisher_window'] = array_fill( 0, Ratesight_Request_Auth::TRUSTED_PUBLISHER_LIMIT, time() - 60 ); }

// ---------------------------------------------------------------------------
// Part 1: the direct CRM post, pinned
// ---------------------------------------------------------------------------

$pin = array();

world_reset();
list( $auth, $out ) = direct_crm_post( blog_page( array( 'custom_css_url' => 'https://styles.example/a.css' ) ) );
$pin['publish'] = array( $auth, without( $out->data, array( 'request_id' ) ), $out->status, site_picture() );
check( true === $auth && 200 === $out->status && true === $out->data['trusted_publisher'] && 101 === $out->data['id'] && 'https://site.example/garden-lighting-ideas/' === $out->data['url'], 'direct CRM post: created as a new post and answered with its id and address' );
check( 'draft' === $world['posts'][101]['post_status'] && ! isset( $world['meta'][101]['_rs_custom_css_url'] ) && ! isset( $world['meta'][101]['_rs_request_status'] ), 'direct CRM post: inserted as a draft, no stylesheet link, no forced status' );
run_scheduled();
$pin['published'] = site_picture();
check( 'publish' === $world['posts'][101]['post_status'] && 102 === $world['meta'][101]['_thumbnail_id'] && array( 7008 ) === $world['terms'][101]['category'], 'direct CRM post: published by the deferred step with its image and category' );
$audit = end( $world['options']['ratesight_auth_audit'] );
$row   = end( $world['options']['ratesight_crm_publish_log'] );
$pin['records'] = array( without( $audit, array( 'time', 'request_id' ) ), without( $row, array( 'time', 'request_id' ) ) );
check( 'trusted_publisher_accepted' === $audit['result'] && CRM_ADDRESS === $audit['ip'] && 'ratesight_crm' === $row['source'] && CRM_ADDRESS === $row['ip'], 'direct CRM post: audit row and CRM log row carry the connecting address as before' );

list( $auth, $out ) = direct_crm_post( blog_page( array( 'content_html' => '<p>A second text.</p>' ) ) );
$pin['same_slug'] = array( without( $out->data, array( 'request_id' ) ), site_picture() );
check( 103 === $out->data['id'] && 'garden-lighting-ideas-2' === $world['posts'][103]['post_name'] && '<h2>Garden paths</h2><p>Warm light along a path.</p>' === $world['posts'][101]['post_content'], 'direct CRM post: an existing slug gets a new post, the existing one is untouched' );
list( $auth, $out ) = direct_crm_post( blog_page( array( 'post_id' => 101 ) ) );
$pin['target'] = array( $out->status, without( $out->data, array( 'request_id' ) ), count( pages() ) );
check( 403 === $out->status && 'rs_unsigned_target_refused' === $out->data['code'] && 2 === count( pages() ), 'direct CRM post: naming an existing post is refused' );

world_reset();
$world['options'][ Ratesight_Request_Auth::TRUSTED_PUBLISHER_SETTING ] = 1;
list( $auth, $out ) = direct_crm_post( blog_page() );
run_scheduled();
$pin['held'] = array( without( $out->data, array( 'request_id' ) ), site_picture(), without( end( $world['options']['ratesight_auth_audit'] ), array( 'time', 'request_id' ) ) );
check( true === ( $out->data['unsigned_draft'] ?? false ) && 'draft' === $world['posts'][101]['post_status'], 'direct CRM post: with the hold switch on it stays a draft' );

world_reset();
fill_daily_limit();
list( $auth, $out ) = direct_crm_post( blog_page() );
run_scheduled();
$pin['limit'] = array( without( $out->data, array( 'request_id' ) ), site_picture(), without( end( $world['options']['ratesight_auth_audit'] ), array( 'time', 'request_id' ) ) );
check( true === ( $out->data['unsigned_draft'] ?? false ) && 'draft' === $world['posts'][101]['post_status'], 'direct CRM post: past the daily limit it stays a draft' );

world_reset();
list( $auth, $out ) = direct_crm_post( landing_page() );
run_scheduled();
$pin['landing'] = array( without( $out->data, array( 'request_id' ) ), site_picture() );
check( 'ratesight_page' === $world['posts'][101]['post_type'] && 'publish' === $world['posts'][101]['post_status'] && array( 8008 ) === $world['terms'][101]['rs_category'], 'direct CRM post: a landing page is created and published as before' );

world_reset();
$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
$request = new WP_REST_Request( 'POST', '/ratesight/v1/create-page' );
$request->set_body( json_encode( blog_page() ) );
$auth = Ratesight_Request_Auth::authorize_mutation( $request );
$out  = ( new Ratesight_Webhook_Handler() )->handle_request( $request );
run_scheduled();
$pin['elsewhere'] = array( $auth, without( $out->data, array( 'request_id' ) ), site_picture() );
check( true === ( $out->data['unsigned_draft'] ?? false ) && 'draft' === $world['posts'][101]['post_status'], 'an unsigned post from any other address is still a draft only' );

$pin_hash = hash( 'sha256', json_encode( $pin ) );
if ( getenv( 'RS_PRINT_PIN' ) ) echo 'pin    ' . $pin_hash . PHP_EOL;
check( 'cb20271fac66f7358b4a0b031b17ae4bb2e6333c23004136af3f5364f47349ba' === $pin_hash, 'direct CRM post: every answer, post, meta value, term, scheduled step and record is identical to the pinned result' );

if ( ! $has_queue ) {
	echo $failures ? "FAIL: {$failures} of {$checks} checks\n" : "ALL {$checks} CHECKS PASSED (direct route only: no queue class in this tree)\n";
	exit( $failures ? 1 : 0 );
}

// ---------------------------------------------------------------------------
// Part 2: the queue
// ---------------------------------------------------------------------------

function queue_run(): bool { try { Ratesight_CRM_Page_Queue::run(); return true; } catch ( \Throwable $e ) { echo '       threw ' . get_class( $e ) . ': ' . $e->getMessage() . PHP_EOL; return false; } }
function heartbeat_says(): void { global $dash; Ratesight_CRM_Page_Queue::note_waiting( $dash->waiting() ); }
function open_items(): array { global $world; return $world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ] ?? array(); }
function claims(): array { global $world; return array_filter( array_keys( $world['options'] ), static function ( $name ) { return strpos( $name, Ratesight_CRM_Page_Queue::CLAIM_PREFIX ) === 0; } ); }
function last_code(): ?string { return Ratesight_CRM_Page_Queue::status()['lastCode']; }
function statuses( string $id ): array { global $dash; return array_column( $dash->items[ $id ]['reports'], 'status' ); }
/** Make every stored time of the queue look $seconds older (claims, open items, lock). */
function age_queue( int $seconds ): void {
	global $world;
	if ( isset( $world['options'][ Ratesight_CRM_Page_Queue::CLOSED_OPTION ] ) ) {
		foreach ( $world['options'][ Ratesight_CRM_Page_Queue::CLOSED_OPTION ] as $suffix => $day ) $world['options'][ Ratesight_CRM_Page_Queue::CLOSED_OPTION ][ $suffix ] = $day - intdiv( $seconds, 86400 );
	}
	if ( isset( $world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ] ) ) {
		foreach ( $world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ] as $id => $record ) $world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ][ $id ]['claimed_at'] -= $seconds;
	}
	if ( isset( $world['options'][ Ratesight_CRM_Page_Queue::LOCK_OPTION ] ) ) {
		$world['options'][ Ratesight_CRM_Page_Queue::LOCK_OPTION ] = ( (int) $world['options'][ Ratesight_CRM_Page_Queue::LOCK_OPTION ] - $seconds ) . ':stand-in';
	}
}

// Nothing waits, nothing to report.
world_reset();
$before = $world;
check( queue_run() && 0 === $counters['http'] && 0 === $counters['option_writes'] && $world === $before, 'idle: no request and no write when nothing waits and nothing is open' );
Ratesight_CRM_Page_Queue::note_waiting( 0 );
check( 0 === $counters['option_writes'], 'idle: a heartbeat answer that says nothing waits writes nothing' );
foreach ( array( '3', -1, 2.5, array( 2 ), null, true ) as $odd ) Ratesight_CRM_Page_Queue::note_waiting( $odd );
check( 0 === $counters['option_writes'] && 0 === Ratesight_CRM_Page_Queue::status()['waiting'], 'heartbeat count: anything but a positive whole number means nothing waits' );
Ratesight_CRM_Page_Queue::note_waiting( 2 );
Ratesight_CRM_Page_Queue::note_waiting( 2 );
check( 1 === $counters['option_writes'] && 2 === $world['options'][ Ratesight_CRM_Page_Queue::WAITING_OPTION ], 'heartbeat count: stored once, not rewritten when unchanged' );
Ratesight_CRM_Page_Queue::note_waiting( 0 );
check( ! isset( $world['options'][ Ratesight_CRM_Page_Queue::WAITING_OPTION ] ), 'heartbeat count: removed when an accepted answer no longer carries it' );

world_reset();
$dash->add( 'item-a1', blog_page() );
heartbeat_says();
$counters['paired'] = false;
check( queue_run() && 0 === $counters['http'] && array() === pages(), 'a site that is not paired collects nothing' );
$counters['paired'] = true;
$settings['code_id'] = 'not-a-number';
check( queue_run() && 0 === $counters['http'], 'a site without a numeric id collects nothing' );

// One blog post, start to finish. Criterion A: equal to the direct route.
world_reset();
list( , $direct_out ) = direct_crm_post( blog_page() );
$direct_created = site_picture();
run_scheduled();
$direct_final = site_picture();
$direct_row   = end( $world['options']['ratesight_crm_publish_log'] );

world_reset();
$dash->add( 'item-a1', blog_page() );
heartbeat_says();
check( queue_run() && array() === $dash->problems && 2 === $counters['http'], 'collect: one signed call takes the page, a second reports it as received' );
check( array( 'contract', 'oid', 'siteOrigin', 'sentAt', 'want', 'results' ) === array_keys( $dash->calls[0] ) && 'ratesight-wordpress-crm-pages-v1' === $dash->calls[0]['contract'] && FIXTURE_OID === $dash->calls[0]['oid'] && 'https://site.example' === $dash->calls[0]['siteOrigin'] && 1 === $dash->calls[0]['want'] && array() === $dash->calls[0]['results'], 'collect: the request body is exactly the agreed fields' );
check( 0 === $dash->calls[1]['want'] && array( array( 'itemId' => 'item-a1', 'status' => 'received', 'postId' => 101 ) ) === $dash->calls[1]['results'], 'collect: "received" is reported at once with the post id and no page address' );
check( $direct_created === site_picture() && 'item-a1' === $world['meta'][101]['_rs_crm_page_item'], 'criterion A: the created blog post equals the one the direct route creates (fields, SEO values, category, layout, scheduled image step)' );
$collected_audit = end( $world['options']['ratesight_auth_audit'] );
$collected_row   = end( $world['options']['ratesight_crm_publish_log'] );
check( 'trusted_publisher_accepted' === $collected_audit['result'] && 'collected_crm_post' === $collected_audit['policy'] && null === $collected_audit['ip'] && 'ratesight_crm_collected' === $collected_row['source'] && null === $collected_row['ip'] && without( $collected_row, array( 'time', 'request_id', 'source', 'ip', 'key_id' ) ) === without( $direct_row, array( 'time', 'request_id', 'source', 'ip', 'key_id' ) ), 'collect: audited as a collected CRM post, with no connecting address on either record' );
check( 1 === count( $world['options']['ratesight_trusted_publisher_window'] ), 'collect: counts against the same daily limit as a direct CRM post' );
check( ! isset( $world['options'][ Ratesight_CRM_Page_Queue::LOCK_OPTION ] ) && ! isset( $world['options'][ Ratesight_CRM_Page_Queue::WAITING_OPTION ] ) && 'ok' === last_code(), 'collect: lock released, waiting count cleared from the answer, last code ok' );
$http = $counters['http'];
check( queue_run() && $http === $counters['http'] && array( 'received' ) === statuses( 'item-a1' ), 'while the post is still waiting for its publish step, the next run sends nothing' );
run_scheduled();
check( $direct_final === site_picture(), 'criterion A: after the deferred step the published post, image and stored values equal the direct route' );
check( queue_run() && array( 'received', 'published' ) === statuses( 'item-a1' ) && 'https://site.example/garden-lighting-ideas/' === $dash->items['item-a1']['reports'][1]['url'] && 101 === $dash->items['item-a1']['reports'][1]['postId'], 'the final status is read from the post on a later run and reported with the real address' );
check( array() === open_items() && 1 === count( claims() ) && 1 === count( pages() ), 'once acknowledged the item is closed; its claim stays' );
$http   = $counters['http'];
$writes = $counters['option_writes'];
check( queue_run() && $http === $counters['http'] && $writes === $counters['option_writes'], 'afterwards: no request and no write again' );
$encoded = json_encode( array( $dash->calls, Ratesight_CRM_Page_Queue::status(), $world['options'][ Ratesight_CRM_Page_Queue::STATE_OPTION ] ) );
check( strpos( $encoded, FIXTURE_SECRET ) === false && strpos( $encoded, 'Warm light' ) === false && strpos( json_encode( Ratesight_CRM_Page_Queue::status() ), 'item-a1' ) === false, 'no secret and no page text in any request or in the stored status; no item id in the status' );
check( array( 'waiting', 'open', 'lastRunAt', 'lastCode' ) === array_keys( Ratesight_CRM_Page_Queue::status() ), 'status has counts, a time and a code only' );

// A landing page, same comparison.
world_reset();
direct_crm_post( landing_page() );
$direct_created = site_picture();
run_scheduled();
$direct_final = site_picture();
world_reset();
$dash->add( 'item-b1', landing_page() );
heartbeat_says();
queue_run();
check( $direct_created === site_picture(), 'criterion A: a landing page equals the one the direct route creates' );
run_scheduled();
queue_run();
check( $direct_final === site_picture() && array( 'received', 'published' ) === statuses( 'item-b1' ) && 'https://site.example/garden-design-service/' === $dash->items['item-b1']['reports'][1]['url'], 'a landing page gets its final status reported too' );

// An existing slug is never updated; no stylesheet link; no targeting.
world_reset();
direct_crm_post( blog_page() );
run_scheduled();
$existing = $world['posts'][101];
$dash->add( 'item-c1', blog_page( array( 'content_html' => '<p>Garden text from the queue.</p>', 'update' => true, 'custom_css_url' => 'https://styles.example/b.css' ) ) );
$dash->add( 'item-c2', blog_page( array( 'ID' => 101, 'content_html' => '<p>Garden text aimed at a post.</p>' ) ) );
$dash->add( 'item-c3', blog_page( array( 'dry_run' => true ) ) );
heartbeat_says();
queue_run();
$new = pages();
check( 2 === count( $new ) && $existing === $world['posts'][101] && 'garden-lighting-ideas-2' === $new[1]['post_name'] && '<p>Garden text from the queue.</p>' === $new[1]['post_content'], 'an existing page with the same slug is not changed: the collected page is a new post' );
check( ! isset( $world['meta'][ $new[1]['ID'] ]['_rs_custom_css_url'] ), 'a collected page gets no stylesheet link' );
check( array( 'failed' ) === statuses( 'item-c2' ) && 'rs_unsigned_target_refused' === $dash->items['item-c2']['reports'][0]['code'], 'a collected page that names an existing post is refused and reported as failed' );
check( array( 'failed' ) === statuses( 'item-c3' ) && 'no_post_created' === $dash->items['item-c3']['reports'][0]['code'] && 2 === count( pages() ), 'a collected page that creates nothing is reported as failed' );

// Hold switch and daily limit: drafts, reported as drafts.
world_reset();
$world['options'][ Ratesight_Request_Auth::TRUSTED_PUBLISHER_SETTING ] = 1;
$dash->add( 'item-d1', blog_page() );
heartbeat_says();
queue_run();
run_scheduled();
check( 'draft' === $world['posts'][101]['post_status'] && array( 'received' ) === statuses( 'item-d1' ), 'hold switch: the collected page is created as a draft and first reported as received' );
queue_run();
check( 'draft' === $world['posts'][101]['post_status'] && array( 'received', 'draft' ) === statuses( 'item-d1' ) && 'held_as_draft' === $dash->items['item-d1']['reports'][1]['code'] && ! isset( $dash->items['item-d1']['reports'][1]['url'] ), 'hold switch: reported as a draft, never as published' );
$audit = end( $world['options']['ratesight_auth_audit'] );
check( 'unsigned_draft_accepted' === $audit['result'] && 'crm_publish_off' === $audit['note'], 'hold switch: audited with the same note as a direct CRM post' );

world_reset();
fill_daily_limit();
$dash->add( 'item-d2', blog_page() );
heartbeat_says();
queue_run();
run_scheduled();
queue_run();
$audit = end( $world['options']['ratesight_auth_audit'] );
check( 'draft' === $world['posts'][101]['post_status'] && array( 'received', 'draft' ) === statuses( 'item-d2' ) && 'crm_publish_limit' === $audit['note'], 'daily limit: past it the collected page is a draft and is reported as a draft' );

world_reset();
$settings['post_status'] = 'draft';
$dash->add( 'item-d3', blog_page() );
heartbeat_says();
queue_run();
run_scheduled();
queue_run();
check( array( 'received', 'draft' ) === statuses( 'item-d3' ) && 'draft_by_setting' === $dash->items['item-d3']['reports'][1]['code'], 'a site whose final status is draft: reported as a draft' );

world_reset();
$world['options']['ratesight_unsigned_draft_window'] = array_fill( 0, Ratesight_Request_Auth::UNSIGNED_DRAFT_LIMIT, time() - 60 );
$world['options'][ Ratesight_Request_Auth::TRUSTED_PUBLISHER_SETTING ] = 1;
$dash->add( 'item-d4', blog_page() );
heartbeat_says();
queue_run();
check( array() === pages() && array( 'failed' ) === statuses( 'item-d4' ) && 'rs_unsigned_draft_rate_limited' === $dash->items['item-d4']['reports'][0]['code'], 'the draft limit of the direct route applies to held collected pages too' );

// The publish step never completes.
world_reset();
$dash->add( 'item-e1', blog_page() );
heartbeat_says();
queue_run();
$counters['publish_fails'] = true;
run_scheduled();
queue_run();
check( 'draft' === $world['posts'][101]['post_status'] && array( 'received', 'failed' ) === statuses( 'item-e1' ) && 'publish_failed' === $dash->items['item-e1']['reports'][1]['code'] && 101 === $dash->items['item-e1']['reports'][1]['postId'], 'publish step failed for good: reported as failed with a code, not as a draft' );

// A slow publish: nothing final is said while the site still means to publish.
world_reset();
$dash->add( 'item-e3', blog_page() );
heartbeat_says();
queue_run();
age_queue( 5 * 3600 );
$http = $counters['http'];
queue_run();
age_queue( 48 * 3600 );
queue_run();
check( array( 'received' ) === statuses( 'item-e3' ) && $http === $counters['http'] && 1 === count( open_items() ), 'a post still waiting for its publish step after hours or days is kept open: no final draft is reported' );
run_scheduled();
queue_run();
check( array( 'received', 'published' ) === statuses( 'item-e3' ) && 'https://site.example/garden-lighting-ideas/' === $dash->items['item-e3']['reports'][1]['url'], 'a late publish is reported as published' );
world_reset();
$dash->add( 'item-e4', blog_page() );
heartbeat_says();
queue_run();
$world['cron'] = array(); // the scheduled step was lost; the row is still pending, so the hourly retry has it
age_queue( 5 * 3600 );
queue_run();
check( array( 'received' ) === statuses( 'item-e4' ), 'a lost publish step that the hourly retry will still handle is kept open' );
$world['log'] = array(); // nothing recorded and nothing scheduled any more
queue_run();
check( array( 'received', 'failed' ) === statuses( 'item-e4' ) && 'publish_not_scheduled' === $dash->items['item-e4']['reports'][1]['code'], 'a draft that nothing on the site will publish any more is reported as failed with a code' );
world_reset();
$dash->add( 'item-e6', blog_page() );
heartbeat_says();
queue_run();
foreach ( $world['log'] as $n => $row ) $world['log'][ $n ]['status'] = 'failed'; // create-page ended badly after scheduling the publish step
age_queue( 5 * 3600 );
queue_run();
check( array( 'received' ) === statuses( 'item-e6' ) && 1 === count( open_items() ), 'a failed row with the publish step still scheduled: kept open, not reported as failed' );
run_scheduled();
queue_run();
check( array( 'received', 'published' ) === statuses( 'item-e6' ), 'that post goes live and is reported as published' );
world_reset();
$dash->add( 'item-e5', blog_page() );
heartbeat_says();
queue_run();
run_scheduled();
$world['posts'][101]['post_status'] = 'draft'; // published, then set back by hand before the next run
queue_run();
check( array( 'received', 'failed' ) === statuses( 'item-e5' ) && 'publish_left_draft' === $dash->items['item-e5']['reports'][1]['code'], 'a draft whose publish step is over is reported as failed with a code, not as published' );

world_reset();
$dash->add( 'item-e2', blog_page() );
heartbeat_says();
queue_run();
$world['posts'][101]['post_status'] = 'trash';
queue_run();
check( array( 'received', 'failed' ) === statuses( 'item-e2' ) && 'post_removed' === $dash->items['item-e2']['reports'][1]['code'], 'a post removed before publishing is reported as failed' );

// Five per run.
world_reset();
for ( $n = 1; $n <= 7; $n++ ) $dash->add( 'item-f' . $n, blog_page( array( 'title' => 'Garden Note ' . $n, 'slug' => 'garden-note-' . $n ) ) );
heartbeat_says();
queue_run();
check( 5 === count( pages() ) && 6 === $counters['http'] && 2 === $world['options'][ Ratesight_CRM_Page_Queue::WAITING_OPTION ] && 0 === $dash->calls[5]['want'], 'at most five pages per run, one after another; the sixth call only reports' );
queue_run();
check( 7 === count( pages() ) && 7 === count( claims() ) && ! isset( $world['options'][ Ratesight_CRM_Page_Queue::WAITING_OPTION ] ), 'the rest are collected on the next run' );
check( 7 === count( array_unique( array_column( pages(), 'post_name' ) ) ), 'seven items, seven different posts' );

// Dashboard unreachable or refusing: nothing lost, tried again next time.
world_reset();
$dash->add( 'item-g1', blog_page() );
heartbeat_says();
$dash->down = new WP_Error( 'http_request_failed', 'timeout' );
check( queue_run() && array() === pages() && array() === claims() && 1 === $world['options'][ Ratesight_CRM_Page_Queue::WAITING_OPTION ] && 'network_error' === last_code() && 1 === $counters['http'], 'dashboard unreachable: one attempt, nothing created, the page still counts as waiting' );
$dash->down = array( 'response' => array( 'code' => 403 ), 'body' => '{"ok":false,"code":"wordpress_crm_pages_refused"}' );
check( queue_run() && array() === pages() && 'wordpress_crm_pages_refused' === last_code(), 'dashboard refuses: recorded as its code, nothing created' );
$dash->down = array( 'response' => array( 'code' => 200 ), 'body' => '<html>maintenance</html>' );
check( queue_run() && array() === pages() && 'answer_malformed' === last_code(), 'an answer that is not the agreed JSON: nothing created' );
$dash->down = null;
check( queue_run() && 1 === count( pages() ) && 'ok' === last_code(), 'dashboard back: the page is collected at the next turn' );

// Answers that must be refused.
$refusals = array(
	'forged'           => 'rs_answer_key_unknown',
	'forged_key_id'    => 'rs_answer_bad_signature',
	'stale'            => 'rs_answer_expired',
	'future'           => 'rs_answer_expired',
	'other_oid'        => 'answer_other_site',
	'other_nonce'      => 'answer_nonce_mismatch',
	'other_contract'   => 'answer_contract',
	'payload_changed'  => 'rs_answer_digest_mismatch',
	'payload_resealed' => 'rs_answer_bad_signature',
	'payload_digest'   => 'answer_payload_mismatch',
	'other_route'      => 'rs_answer_bad_signature',
	'other_key'        => 'rs_answer_key_unknown',
	'unsigned'         => 'answer_malformed',
);
foreach ( $refusals as $tamper => $expected ) {
	world_reset();
	$dash->add( 'item-h1', blog_page() );
	heartbeat_says();
	$dash->tamper = $tamper;
	$ran = queue_run();
	check( $ran && array() === pages() && array() === claims() && array() === open_items() && $expected === last_code() && 1 === $counters['http'] && 1 === $world['options'][ Ratesight_CRM_Page_Queue::WAITING_OPTION ] && ! isset( $world['options'][ Ratesight_CRM_Page_Queue::LOCK_OPTION ] ), "refused answer ({$tamper}): nothing created, nothing claimed, code {$expected}" );
}
world_reset();
$dash->add( 'item-h2', blog_page() );
heartbeat_says();
queue_run();
$before_replay = count( pages() );
// Forget the item on the site, so only the binding to the request can stop a second post.
foreach ( claims() as $name ) unset( $world['options'][ $name ] );
unset( $world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ] );
unset( $world['meta'][101]['_rs_crm_page_item'] );
Ratesight_CRM_Page_Queue::note_waiting( 1 );
$dash->tamper = 'replay';
queue_run();
check( 1 === $before_replay && 1 === count( pages() ) && array() === claims() && 'answer_nonce_mismatch' === last_code(), 'a complete, correctly signed answer to an EARLIER request, carrying a page, is refused when replayed' );
world_reset();
$world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ] = array( 'item-old' => array( 'claimed_at' => time() - 100, 'post_id' => 0, 'status' => 'failed', 'code' => 'payload_invalid', 'url' => '', 'held' => false, 'received_reported' => false, 'reports' => 0 ) );
// Only a result to report, so the site asks for no page; this dashboard sends one anyway.
$dash_unasked = new class() extends Fake_Dashboard { public function handle( string $url, array $args ) { $sent = json_decode( $args['body'], true ); $this->calls[] = $sent; $text = json_encode( array( 'contract' => 'ratesight-wordpress-crm-pages-v1', 'oid' => FIXTURE_OID, 'requestNonce' => $args['headers']['X-Ratesight-Nonce'], 'acknowledged' => array(), 'remaining' => 0, 'item' => array( 'itemId' => 'item-h4', 'payload' => '{"title":"Garden","article":"x"}', 'payloadSha256' => hash( 'sha256', '{"title":"Garden","article":"x"}' ) ) ) ); return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'ok' => true, 'code' => 'wordpress_crm_pages_answer', 'body' => $text, 'signed' => self::sign( FIXTURE_SECRET, '/ratesight/v1/crm-pages-answer', $text ) ) ) ); } };
$dash = $dash_unasked;
queue_run();
check( 0 === $dash->calls[0]['want'] && array() === pages() && array() === claims() && 'answer_unexpected_item' === last_code(), 'a page that was not asked for is not created, even correctly signed' );

// Kill between claim and insert.
world_reset();
$dash->add( 'item-k1', blog_page() );
heartbeat_says();
$copy = null;
$points['before_insert'] = static function () use ( &$copy ) { if ( null === $copy ) $copy = snapshot(); };
queue_run();
restore( $copy );
$points = array();
$counters['http'] = 0;
check( array() === pages() && 1 === count( claims() ) && isset( $world['options'][ Ratesight_CRM_Page_Queue::LOCK_OPTION ] ), 'killed before the insert: a claim and a lock are left, no post' );
check( queue_run() && 0 === $counters['http'] && array() === pages(), 'killed before the insert: the next run inside the lock time does nothing' );
age_queue( Ratesight_CRM_Page_Queue::LOCK_TTL + 1 );
$world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ]['item-k1']['claimed_at'] = time() - 60;
check( queue_run() && 0 === $counters['http'] && array() === pages() && ! isset( $world['options'][ Ratesight_CRM_Page_Queue::LOCK_OPTION ] ), 'killed before the insert: a dead lock is taken over; a young claim is not judged yet' );
age_queue( Ratesight_CRM_Page_Queue::CLAIM_GRACE + 1 );
queue_run();
check( array() === pages() && array( 'needs_person' ) === statuses( 'item-k1' ) && 'claim_without_post' === $dash->items['item-k1']['reports'][0]['code'], 'killed before the insert: reported as needing a person, nothing created' );
$dash->force_item = 'item-k1';
Ratesight_CRM_Page_Queue::note_waiting( 1 );
queue_run();
Ratesight_CRM_Page_Queue::note_waiting( 1 );
queue_run();
check( array() === pages() && 1 === count( claims() ) && array( 'needs_person' ) === array_values( array_unique( statuses( 'item-k1' ) ) ), 'killed before the insert: handed out again and again, it is never created' );

// Kill straight after the claim, before the item is even noted as open.
world_reset();
$dash->add( 'item-k2', blog_page() );
heartbeat_says();
$copy = null;
$points['after_claim'] = static function () use ( &$copy ) { if ( null === $copy ) $copy = snapshot(); };
queue_run();
restore( $copy );
$points = array();
age_queue( Ratesight_CRM_Page_Queue::CLAIM_GRACE + 1 );
$counters['http'] = 0;
check( array() === pages() && array() === open_items() && queue_run() && 0 === $counters['http'], 'killed straight after the claim: nothing open, so no request' );
$dash->force_item = 'item-k2';
Ratesight_CRM_Page_Queue::note_waiting( 1 );
queue_run();
check( array() === pages() && array() === statuses( 'item-k2' ) && 1 === count( open_items() ), 'killed straight after the claim: handed out again, it is not created and not judged in the same breath' );
age_queue( Ratesight_CRM_Page_Queue::CLAIM_GRACE + 1 );
queue_run();
check( array() === pages() && array( 'needs_person' ) === statuses( 'item-k2' ), 'killed straight after the claim: then reported as needing a person, never created' );

// Kill between the post row and its marker.
world_reset();
$dash->add( 'item-k3', blog_page() );
heartbeat_says();
$copy = null;
$points['after_row'] = static function () use ( &$copy ) { if ( null === $copy ) $copy = snapshot(); };
queue_run();
restore( $copy );
$points = array();
age_queue( Ratesight_CRM_Page_Queue::CLAIM_GRACE + 1 );
$dash->force_item = 'item-k3';
Ratesight_CRM_Page_Queue::note_waiting( 1 );
queue_run();
check( 1 === count( pages() ) && array( 'needs_person' ) === array_values( array_unique( statuses( 'item-k3' ) ) ), 'killed between the post row and its marker: one post, a person is asked, no second post' );

// Kill after the marker, before create-page finished.
world_reset();
$dash->add( 'item-k4', blog_page() );
heartbeat_says();
$copy = null;
$points['after_insert'] = static function () use ( &$copy ) { if ( null === $copy ) $copy = snapshot(); };
queue_run();
restore( $copy );
$points = array();
age_queue( Ratesight_CRM_Page_Queue::LOCK_TTL + 1 );
queue_run();
check( 1 === count( pages() ) && array( 'failed' ) === statuses( 'item-k4' ) && 101 === $dash->items['item-k4']['reports'][0]['postId'] && 'publish_not_scheduled' === $dash->items['item-k4']['reports'][0]['code'], 'killed inside create-page after the insert: the post is found by its marker, not created again, and reported as failed because nothing will publish it' );

// Created, killed before the report, then 31 days pass and the clean-up runs.
world_reset();
$dash->add( 'item-k6', blog_page() );
heartbeat_says();
$copy = null;
$points['before_call_2'] = static function () use ( &$copy ) { if ( null === $copy ) $copy = snapshot(); };
queue_run();
restore( $copy );
$points = array();
age_queue( 31 * 86400 );
Ratesight_CRM_Page_Queue::prune();
check( 1 === count( claims() ) && array( 'item-k6' ) === array_keys( open_items() ), '31 days after a page was created and never reported: the clean-up keeps its claim and its record' );
run_scheduled();
$dash->force_item = 'item-k6';
Ratesight_CRM_Page_Queue::note_waiting( 1 );
queue_run();
check( 1 === count( pages() ) && 'published' === $dash->items['item-k6']['state'] && 101 === $dash->items['item-k6']['reports'][0]['postId'], '31 days later the item is handed out again: still one post, reported as published' );
// Even with the claim and every record of the item gone, the post itself stops a second one.
world_reset();
$dash->add( 'item-k7', blog_page() );
heartbeat_says();
queue_run();
run_scheduled();
foreach ( claims() as $name ) unset( $world['options'][ $name ] );
unset( $world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ], $world['options'][ Ratesight_CRM_Page_Queue::CLOSED_OPTION ] );
$dash->force_item = 'item-k7';
Ratesight_CRM_Page_Queue::note_waiting( 1 );
queue_run();
$last = end( $dash->items['item-k7']['reports'] );
check( 1 === count( pages() ) && 1 === count( claims() ) && 'published' === $last['status'] && 101 === $last['postId'], 'a new claim for an item that already has a post: the post is found and reported, nothing is created' );

// Kill between insert and report (criterion B).
world_reset();
$dash->add( 'item-k5', blog_page() );
heartbeat_says();
$copy = null;
$points['before_call_2'] = static function () use ( &$copy ) { if ( null === $copy ) $copy = snapshot(); };
queue_run();
restore( $copy );
$points = array();
age_queue( Ratesight_CRM_Page_Queue::LOCK_TTL + 1 );
run_scheduled();
queue_run();
check( 1 === count( pages() ) && array( 'published' ) === statuses( 'item-k5' ) && 'https://site.example/garden-lighting-ideas/' === $dash->items['item-k5']['reports'][0]['url'], 'killed after creating, before reporting: still one page, reported as published' );
$dash->force_item = 'item-k5';
Ratesight_CRM_Page_Queue::note_waiting( 1 );
queue_run();
check( 1 === count( pages() ) && 1 === count( claims() ), 'killed after creating: the same item handed out again creates nothing' );

// Two overlapping runs.
world_reset();
$dash->add( 'item-m1', blog_page() );
$dash->add( 'item-m1b', blog_page( array( 'title' => 'Garden Other', 'slug' => 'garden-other' ) ) ); // still waiting while the first is inserted
heartbeat_says();
$inner = null;
$points['before_insert'] = static function () use ( &$inner ) { global $counters, $points; if ( null !== $inner ) return; $before = $counters['http']; Ratesight_CRM_Page_Queue::run(); $inner = $counters['http'] - $before; };
queue_run();
check( 0 === $inner && 2 === count( pages() ) && array( 'received' ) === statuses( 'item-m1' ) && array( 'received' ) === statuses( 'item-m1b' ), 'overlap: a second run during the first is stopped by the lock and sends nothing, although a page still waits' );

world_reset();
$dash->add( 'item-m2', blog_page() );
heartbeat_says();
$dash->force_item = 'item-m2';
$inner = null;
$points['before_insert'] = static function () use ( &$inner ) {
	global $world, $counters;
	if ( null !== $inner ) return;
	$inner = 0;
	unset( $world['options'][ Ratesight_CRM_Page_Queue::LOCK_OPTION ] ); // as if the lock had failed
	$world['options'][ Ratesight_CRM_Page_Queue::WAITING_OPTION ] = 1;
	$before = $counters['http'];
	Ratesight_CRM_Page_Queue::run();
	$inner = $counters['http'] - $before;
};
queue_run();
check( $inner >= 1 && 1 === count( pages() ) && 1 === count( claims() ) && ! in_array( 'needs_person', statuses( 'item-m2' ), true ), 'overlap without the lock: both runs are handed the same item, the claim lets one create it, and the other reports nothing false' );
run_scheduled();
$dash->force_item = null;
queue_run();
check( 1 === count( pages() ) && 'published' === $dash->items['item-m2']['state'], 'overlap without the lock: one post, published and reported once' );

// The same item handed out twice, one run after the other.
world_reset();
$dash->add( 'item-n1', blog_page() );
heartbeat_says();
queue_run();
$dash->force_item = 'item-n1';
Ratesight_CRM_Page_Queue::note_waiting( 1 );
queue_run();
run_scheduled();
Ratesight_CRM_Page_Queue::note_waiting( 1 );
queue_run();
Ratesight_CRM_Page_Queue::note_waiting( 1 );
queue_run();
check( 1 === count( pages() ) && 1 === count( claims() ) && 'published' === $dash->items['item-n1']['state'], 'the same item handed out four times: one post; its real status is reported each time' );

// A cache that wrongly says the claim does not exist: the database still refuses the second claim.
world_reset();
$dash->add( 'item-o1', blog_page() );
heartbeat_says();
queue_run();
run_scheduled();
queue_run();
unset( $world['meta'][101]['_rs_crm_page_item'] ); // and the post cannot be found either
$counters['stale_cache'] = true;
$dash->force_item        = 'item-o1';
Ratesight_CRM_Page_Queue::note_waiting( 1 );
queue_run();
check( 1 === count( pages() ) && 1 === count( claims() ), 'a second claim for the same item is refused even when the option cache is wrong' );

// Clean-up after 30 days.
world_reset();
$dash->add( 'item-p1', blog_page() );
$dash->add( 'item-p2', blog_page( array( 'title' => 'Garden Two', 'slug' => 'garden-two' ) ) );
heartbeat_says();
queue_run();
run_scheduled();
queue_run();
$names  = array_values( claims() );
$closed = array_keys( $world['options'][ Ratesight_CRM_Page_Queue::CLOSED_OPTION ] );
check( 2 === count( $names ) && array( Ratesight_CRM_Page_Queue::CLAIM_PREFIX . $closed[0], Ratesight_CRM_Page_Queue::CLAIM_PREFIX . $closed[1] ) === $names && array( Ratesight_CRM_Page_Queue::CLAIM_VALUE ) === array_values( array_unique( array_map( 'get_option', $names ) ) ), 'every claim has the same fixed value, and a closed item is noted with the day it was claimed' );
$world['options'][ Ratesight_CRM_Page_Queue::CLOSED_OPTION ][ $closed[0] ] = intdiv( time(), 86400 ) - 31;
$world['options'][ Ratesight_CRM_Page_Queue::CLOSED_OPTION ][ $closed[1] ] = intdiv( time(), 86400 ) - 29;
$world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ] = array(
	'item-old' => array( 'claimed_at' => time() - Ratesight_CRM_Page_Queue::CLAIM_RETENTION - 10, 'post_id' => 0, 'status' => 'needs_person', 'code' => 'claim_without_post', 'url' => '', 'held' => false, 'received_reported' => false, 'reports' => 3 ),
	'item-new' => array( 'claimed_at' => time() - 3600, 'post_id' => 0, 'status' => 'needs_person', 'code' => 'claim_without_post', 'url' => '', 'held' => false, 'received_reported' => false, 'reports' => 0 ),
);
Ratesight_CRM_Page_Queue::prune();
check( array( $names[1] ) === array_values( claims() ) && array( 'item-old', 'item-new' ) === array_keys( open_items() ) && array( $closed[1] ) === array_keys( $world['options'][ Ratesight_CRM_Page_Queue::CLOSED_OPTION ] ), 'clean-up: an acknowledged item loses its claim after 30 days; younger claims and every unacknowledged result stay' );
$writes = $counters['option_writes'];
Ratesight_CRM_Page_Queue::prune();
check( $writes === $counters['option_writes'], 'clean-up: writes nothing when nothing is old' );
world_reset();
Ratesight_CRM_Page_Queue::prune();
check( 0 === $counters['option_writes'], 'clean-up: writes nothing on a site that never collected' );

// A final status nobody acknowledges is not repeated for ever.
world_reset();
$world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ] = array( 'item-gone' => array( 'claimed_at' => time() - 7200, 'post_id' => 0, 'status' => 'failed', 'code' => 'payload_invalid', 'url' => '', 'held' => false, 'received_reported' => false, 'reports' => 0 ) );
$world['options'][ Ratesight_CRM_Page_Queue::CLAIM_PREFIX . substr( hash( 'sha256', 'item-gone' ), 0, 40 ) ] = Ratesight_CRM_Page_Queue::CLAIM_VALUE;
for ( $n = 0; $n < Ratesight_CRM_Page_Queue::MAX_REPORTS + 6; $n++ ) queue_run();
check( Ratesight_CRM_Page_Queue::MAX_REPORTS + 6 === $counters['http'] && 1 === ( open_items()['item-gone']['reports'] ?? 0 ), 'many runs close together count as one unacknowledged report: the result stays open' );
for ( $n = 0; $n < Ratesight_CRM_Page_Queue::MAX_REPORTS - 2; $n++ ) {
	$world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ]['item-gone']['counted_at'] -= Ratesight_CRM_Page_Queue::REPORT_INTERVAL;
	queue_run();
}
check( Ratesight_CRM_Page_Queue::MAX_REPORTS - 1 === ( open_items()['item-gone']['reports'] ?? 0 ), 'one report is counted per hour' );
$world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ]['item-gone']['counted_at'] -= Ratesight_CRM_Page_Queue::REPORT_INTERVAL;
queue_run();
$http = $counters['http'];
queue_run();
age_queue( 40 * 86400 );
Ratesight_CRM_Page_Queue::prune();
check( array() === open_items() && $http === $counters['http'] && 1 === count( claims() ) && ! isset( $world['options'][ Ratesight_CRM_Page_Queue::CLOSED_OPTION ] ), 'after a full day of hourly reports nobody acknowledged it is no longer repeated; its claim is never cleaned up' );

// Mode and payload edge cases.
world_reset();
$world['options']['ratesight_auth_mode']          = 'enforce_v2';
$world['options']['ratesight_auth_ever_enforced'] = true;
list( $auth ) = direct_crm_post( blog_page() );
$dash->add( 'item-q1', blog_page() );
heartbeat_says();
queue_run();
run_scheduled();
check( is_wp_error( $auth ) && 1 === count( pages() ) && 'publish' === $world['posts'][101]['post_status'], 'a site that accepts signed requests only: the direct unsigned post is refused as before, the signed collection still creates the page' );
world_reset();
$dash->items['item-q2'] = array( 'payload' => '"Garden text that is not an object"', 'state' => 'waiting', 'reports' => array() );
$dash->add( 'item-q3', array( 'title' => 'Garden without a body' ) );
heartbeat_says();
queue_run();
check( array() === pages() && array( 'failed' ) === statuses( 'item-q2' ) && 'payload_invalid' === $dash->items['item-q2']['reports'][0]['code'] && array( 'failed' ) === statuses( 'item-q3' ) && 2 === count( claims() ), 'a page that is not a usable page is claimed, reported as failed and not tried again' );

// The audited entry on its own.
world_reset();
$payload  = json_encode( blog_page() );
$text     = json_encode( array( 'contract' => 'ratesight-wordpress-crm-pages-v1', 'oid' => FIXTURE_OID, 'requestNonce' => 'n', 'acknowledged' => array(), 'remaining' => 0, 'item' => array( 'itemId' => 'item-r1', 'payload' => $payload, 'payloadSha256' => hash( 'sha256', $payload ) ) ) );
$signed   = Fake_Dashboard::sign( FIXTURE_SECRET, '/ratesight/v1/crm-pages-answer', $text );
$internal = static function ( string $body, array $headers = array(), array $query = array(), string $method = 'POST', string $route = '/ratesight/v1/create-page' ) {
	$request = new WP_REST_Request( $method, $route );
	$request->set_body( $body );
	foreach ( $headers as $name => $value ) $request->set_header( $name, $value );
	$request->query = $query;
	return $request;
};
$cases = array(
	'another body'          => array( $internal( json_encode( blog_page( array( 'title' => 'Garden Other' ) ) ) ), $text, $signed, 'rs_collected_body_mismatch' ),
	'a signature header'    => array( $internal( $payload, array( 'X-Ratesight-Signature' => 'sha256=' . str_repeat( 'a', 64 ) ) ), $text, $signed, 'rs_collected_request_invalid' ),
	'a CRM key header'      => array( $internal( $payload, array( 'X-Ratesight-CRM-Key' => str_repeat( 'k', 40 ) ) ), $text, $signed, 'rs_collected_request_invalid' ),
	'a query'               => array( $internal( $payload, array(), array( 'rs_crm_key' => str_repeat( 'k', 40 ) ) ), $text, $signed, 'rs_collected_request_invalid' ),
	'another route'         => array( $internal( $payload, array(), array(), 'POST', '/ratesight/v1/update-page' ), $text, $signed, 'rs_collected_request_invalid' ),
	'another method'        => array( $internal( $payload, array(), array(), 'DELETE' ), $text, $signed, 'rs_collected_request_invalid' ),
	'a forged signature'    => array( $internal( $payload ), $text, array( 'keyId' => $signed['keyId'] ) + Fake_Dashboard::sign( 'another-secret-entirely', '/ratesight/v1/crm-pages-answer', $text ), 'rs_answer_bad_signature' ),
	'another site\'s key'    => array( $internal( $payload ), $text, Fake_Dashboard::sign( 'another-secret-entirely', '/ratesight/v1/crm-pages-answer', $text ), 'rs_answer_key_unknown' ),
	'an old signature'      => array( $internal( $payload ), $text, Fake_Dashboard::sign( FIXTURE_SECRET, '/ratesight/v1/crm-pages-answer', $text, time() - 301 ), 'rs_answer_expired' ),
	'no signature'          => array( $internal( $payload ), $text, null, 'rs_answer_unsigned' ),
	'a request signature'   => array( $internal( $payload ), $text, Fake_Dashboard::sign( FIXTURE_SECRET, '/ratesight/v1/create-page', $text ), 'rs_answer_bad_signature' ),
	'an answer with no page' => array( $internal( $payload ), $none = json_encode( array( 'item' => null ) ), Fake_Dashboard::sign( FIXTURE_SECRET, '/ratesight/v1/crm-pages-answer', $none ), 'rs_collected_body_mismatch' ),
);
foreach ( $cases as $name => $case ) {
	$result = Ratesight_Request_Auth::admit_collected_crm_post( $case[0], $case[1], $case[2] );
	check( is_wp_error( $result ) && $case[3] === $result->get_error_code() && null === Ratesight_Request_Auth::unsigned_draft_request_id( $case[0] ) && ! Ratesight_Request_Auth::is_trusted_publisher_request( $case[0] ) && null === Ratesight_Request_Auth::collected_item_id( $case[0] ), "the entry refuses {$name} ({$case[3]})" );
}
check( ! isset( $world['options']['ratesight_trusted_publisher_window'] ) && array() === array_filter( array_column( $world['options']['ratesight_auth_audit'], 'ip' ) ), 'refusals use no slot of the daily limit and record no address' );
$good = $internal( $payload );
check( true === Ratesight_Request_Auth::admit_collected_crm_post( $good, $text, $signed ) && 'item-r1' === Ratesight_Request_Auth::collected_item_id( $good ) && Ratesight_Request_Auth::is_trusted_publisher_request( $good ) && null !== Ratesight_Request_Auth::unsigned_draft_request_id( $good ), 'the entry admits exactly the signed page, as a CRM post' );
$_SERVER['REMOTE_ADDR'] = CRM_ADDRESS;
$http_request = $internal( $payload );
Ratesight_Request_Auth::authorize_mutation( $http_request );
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
check( null === Ratesight_Request_Auth::collected_item_id( $http_request ), 'a request that comes in over HTTP is never marked as collected' );
$world['options']['ratesight_webhook_secret'] = '';
check( 'rs_secret_required' === Ratesight_Request_Auth::signed_answer_problem( '/ratesight/v1/crm-pages-answer', $text, $signed ), 'without a site secret no answer is acceptable' );

// Structure, read from source.
$queue_source = file_get_contents( $root . '/includes/class-ratesight-crm-page-queue.php' );
$auth_source  = file_get_contents( $root . '/includes/class-ratesight-request-auth.php' );
$wiring       = file_get_contents( $root . '/includes/class-ratesight.php' );
check( ! str_contains( $queue_source, 'replay_payload' ) && ! str_contains( $queue_source, 'register_rest_route' ) && ! preg_match( '/wp_schedule_(?:single_)?event/', $queue_source ) && ! str_contains( $queue_source, 'REMOTE_ADDR' ) && ! str_contains( $queue_source, 'error_log' ), 'the queue class: no replay of stored payloads, no route, no schedule of its own, no address, no logging' );
$callers = array();
$routes  = array();
$files   = array( $root . '/ratesight.php', $root . '/uninstall.php' );
foreach ( array( 'includes', 'admin', 'public' ) as $directory ) {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $directory, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( $file->isFile() && 'php' === $file->getExtension() ) $files[] = $file->getPathname();
	}
}
foreach ( $files as $file ) {
	$source = file_get_contents( $file );
	if ( str_contains( $source, 'admit_collected_crm_post' ) ) $callers[] = basename( $file );
	if ( str_contains( $source, 'register_rest_route' ) && ( str_contains( $source, 'crm-pages' ) || str_contains( $source, 'admit_collected_crm_post' ) || str_contains( $source, 'Ratesight_CRM_Page_Queue::run' ) ) ) $routes[] = basename( $file );
	if ( preg_match( '/permission_callback[^\n]*(?:admit_collected|CRM_Page_Queue)/', $source ) ) $routes[] = basename( $file );
}
sort( $callers );
check( array( 'class-ratesight-crm-page-queue.php', 'class-ratesight-request-auth.php' ) === $callers && array() === $routes, 'the entry is called by the queue class only, and no file that registers a route names it or the collection path' );
$policy_hits = array_filter( array_keys( Ratesight_Request_Auth::ROUTE_POLICIES ), static function ( $route ) { return str_contains( $route, 'crm-pages' ); } );
check( array() === $policy_hits && '/ratesight/v1/crm-pages-answer' === Ratesight_Request_Auth::COLLECTED_ANSWER_ROUTE && ! str_contains( $auth_source, 'register_rest_route' ), 'no route exists under the name the answer is signed with' );
preg_match( "/add_action\(\s*'ratesight_retry_pending',\s*array\(\s*'Ratesight_Heartbeat',\s*'run'\s*\),\s*(\d+)\s*\)/", $wiring, $beat );
preg_match( "/add_action\(\s*'ratesight_retry_pending',\s*array\(\s*'Ratesight_CRM_Page_Queue',\s*'run'\s*\),\s*(\d+)\s*\)/", $wiring, $collect );
check( isset( $beat[1], $collect[1] ) && (int) $collect[1] > (int) $beat[1] && 1 === substr_count( $wiring, "'Ratesight_CRM_Page_Queue', 'run'" ), 'runs on the existing hourly hook only, after the heartbeat' );
check( str_contains( file_get_contents( $root . '/ratesight.php' ), "'includes/class-ratesight-crm-page-queue.php'," ) && str_contains( $wiring, "array( 'Ratesight_CRM_Page_Queue', 'prune' )" ), 'the class file is loaded and the clean-up is on the existing prune hook' );
check( 'https://dash.ratesight.com/api/public/wordpress/crm-pages/collect' === 'https://dash.ratesight.com' . Ratesight_CRM_Page_Queue::ENDPOINT_ROUTE && str_contains( $queue_source, "apply_filters( 'ratesight_heartbeat_endpoint'" ), 'the endpoint is the fixed dashboard host, moved only by the heartbeat test filter' );

// Deactivation and uninstall.
world_reset();
$world['options'][ Ratesight_CRM_Page_Queue::LOCK_OPTION ]          = time() . ':x';
$world['options'][ Ratesight_CRM_Page_Queue::CLAIM_PREFIX . 'abc' ] = time();
$world['options'][ Ratesight_CRM_Page_Queue::OPEN_OPTION ]          = array( 'item-s1' => array( 'claimed_at' => time() ) );
Ratesight_CRM_Page_Queue::on_deactivate();
check( ! isset( $world['options'][ Ratesight_CRM_Page_Queue::LOCK_OPTION ] ) && 1 === count( claims() ) && 1 === count( open_items() ), 'deactivation: the lock goes, claims and unreported results stay' );
check( str_contains( file_get_contents( $root . '/includes/class-ratesight-deactivator.php' ), 'Ratesight_CRM_Page_Queue::on_deactivate()' ), 'deactivation calls it' );
require $root . '/includes/class-ratesight-installation.php';
$inventory = Ratesight_Installation::shared_state_inventory();
$stored    = array( Ratesight_CRM_Page_Queue::WAITING_OPTION, Ratesight_CRM_Page_Queue::OPEN_OPTION, Ratesight_CRM_Page_Queue::CLOSED_OPTION, Ratesight_CRM_Page_Queue::STATE_OPTION, Ratesight_CRM_Page_Queue::LOCK_OPTION );
check( array() === array_diff( $stored, $inventory['options'] ) && in_array( Ratesight_CRM_Page_Queue::CLAIM_PREFIX, $inventory['optionPrefixes'], true ) && in_array( Ratesight_CRM_Page_Queue::ITEM_META, $inventory['postMeta'], true ), 'uninstall inventory lists every option, the claim prefix and the post marker' );
check( str_contains( file_get_contents( $root . '/uninstall.php' ), "option_name LIKE 'ratesight_crm_page_claim\\_%'" ), 'uninstall deletes the claims' );

// Last, because the constant cannot be taken back: never while a REST request is served.
world_reset();
$dash->add( 'item-t1', blog_page() );
heartbeat_says();
define( 'REST_REQUEST', true );
check( queue_run() && 0 === $counters['http'] && array() === pages(), 'while a REST request is being served the queue does nothing' );
$result = Ratesight_Request_Auth::admit_collected_crm_post( $internal( $payload ), $text, $signed );
check( is_wp_error( $result ) && 'rs_collected_not_internal' === $result->get_error_code(), 'while a REST request is being served the entry admits nothing' );

echo $failures ? "FAIL: {$failures} of {$checks} checks\n" : "ALL {$checks} CHECKS PASSED\n";
exit( $failures ? 1 : 0 );
