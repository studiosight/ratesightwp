<?php
/**
 * CRM pages the site collects itself.
 *
 * A CRM page normally arrives as a request to POST /create-page. Where that request cannot
 * reach the site, the dashboard keeps the page and this class fetches it: one signed outbound
 * call asks for the next page and reports what became of earlier ones, the signed answer is
 * verified in full, and the page is then created by the same create-page handler under the same
 * rules as a CRM post that arrives directly (Ratesight_Request_Auth::admit_collected_crm_post).
 *
 * Runs on the existing hourly hook only, after the heartbeat, and only when the last accepted
 * heartbeat answer said pages wait or an earlier page has no reported final status yet. With
 * neither, it makes no request and writes nothing. No schedule of its own and no REST route.
 *
 * One post per item, whatever is interrupted:
 *   - the item id is claimed with add_option() before anything is created; a second claim fails;
 *   - the item id is written on the post by the insert itself, so the post is found again, and
 *     it is looked for before anything is created, also straight after a new claim;
 *   - a claim is removed only 30 days after its final status was acknowledged;
 *   - a claimed item with no post is reported as needing a person and is never created again.
 *
 * Contract ratesight-wordpress-crm-pages-v1. Transport and signing mirror Ratesight_Heartbeat.
 *
 * @package Ratesight
 */

defined( 'ABSPATH' ) || die;

class Ratesight_CRM_Page_Queue {
	public const CONTRACT       = 'ratesight-wordpress-crm-pages-v1';
	public const ENDPOINT_ROUTE = '/api/public/wordpress/crm-pages/collect';
	public const ANSWER_CODE    = 'wordpress_crm_pages_answer';
	/** Post meta: the item a post was created for. Written by the insert itself. */
	public const ITEM_META      = '_rs_crm_page_item';
	public const WAITING_OPTION = 'ratesight_crm_pages_waiting';
	public const OPEN_OPTION    = 'ratesight_crm_pages_open';
	public const STATE_OPTION   = 'ratesight_crm_pages_state';
	public const LOCK_OPTION    = 'ratesight_crm_pages_lock';
	/**
	 * One option per item ever taken. Its existence is the claim. The value is the same for every
	 * item and never changes, so a second add_option() for the same item changes no row and is
	 * refused by the database itself, whatever a cache says about the option.
	 */
	public const CLAIM_PREFIX   = 'ratesight_crm_page_claim_';
	public const CLAIM_VALUE    = '1';
	/** Items whose final status was acknowledged, for the clean-up only: claim name suffix => day claimed. */
	public const CLOSED_OPTION  = 'ratesight_crm_pages_closed';

	public const MAX_ITEMS        = 5;        // Pages created per run.
	public const MAX_RESULTS      = 20;       // Results reported per call.
	public const MAX_BODY_BYTES   = 32768;
	public const MAX_ANSWER_BYTES = 4194304;
	public const MAX_WAITING      = 100000;
	public const LOCK_TTL         = 900;      // A run that died releases its lock after 15 minutes.
	public const CLAIM_GRACE      = 900;      // A claim this young may still be creating its post.
	public const CLAIM_RETENTION  = 2592000;  // 30 days.
	public const MAX_REPORTS      = 24;       // Hours in which a final status is repeated without being acknowledged.
	public const REPORT_INTERVAL  = 3600;     // At most one unacknowledged report is counted per hour.

	private const FINAL_STATUSES = array( 'published', 'draft', 'failed', 'needs_person' );

	/** Value of the lock this PHP process holds, or ''. */
	private static $lock = '';

	/**
	 * Called by the heartbeat with the count from an accepted answer (0 when the answer has no
	 * such field). Writes only when the stored count changes; never stores a zero.
	 *
	 * @param mixed $value
	 */
	public static function note_waiting( $value ): void {
		$count  = is_int( $value ) && $value > 0 ? min( $value, self::MAX_WAITING ) : 0;
		$stored = (int) get_option( self::WAITING_OPTION, 0 );
		if ( $count === $stored ) {
			return;
		}
		if ( 0 === $count ) {
			delete_option( self::WAITING_OPTION );
			return;
		}
		update_option( self::WAITING_OPTION, $count, false );
	}

	/**
	 * Hook callback for ratesight_retry_pending. Never throws and never blocks the hook.
	 */
	public static function run(): void {
		try {
			// Never while a REST request is being served: pages are created from the schedule only.
			if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				return;
			}
			$waiting = (int) get_option( self::WAITING_OPTION, 0 );
			$open    = self::open();
			if ( $waiting <= 0 && array() === $open ) {
				return;
			}
			$identity = Ratesight_Heartbeat::identity();
			if ( null === $identity || ! self::lock() ) {
				return;
			}
		} catch ( \Throwable $error ) {
			return;
		}
		try {
			self::collect( $identity['oid'], $identity['secret'], $waiting, $open );
		} catch ( \Throwable $error ) {
			try {
				self::record_state( 'internal_error' );
			} catch ( \Throwable $ignored ) {
				// Nothing more to do: the hook must keep running.
			}
		} finally {
			try {
				self::unlock();
			} catch ( \Throwable $ignored ) {
				// The lock expires on its own.
			}
		}
	}

	/**
	 * Counts, the time and the code of the last collection, for the signed status report.
	 * No item ids, no titles, no addresses.
	 */
	public static function status(): array {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'waiting'   => max( 0, (int) get_option( self::WAITING_OPTION, 0 ) ),
			'open'      => count( self::open() ),
			'lastRunAt' => ! empty( $state['at'] ) ? gmdate( 'Y-m-d\TH:i:s\Z', (int) $state['at'] ) : null,
			'lastCode'  => isset( $state['code'] ) && is_string( $state['code'] ) && '' !== $state['code'] ? $state['code'] : null,
		);
	}

	/**
	 * Clean-up (on the existing prune hook): the claim of an item whose final status the dashboard
	 * acknowledged is removed 30 days after it was claimed. A claim without an acknowledged final
	 * status is never removed here, however old. Writes only when something is that old.
	 */
	public static function prune(): void {
		$cut    = time() - self::CLAIM_RETENTION;
		$closed = self::closed();
		$kept   = $closed;
		foreach ( $closed as $suffix => $day ) {
			if ( $day * 86400 < $cut ) {
				delete_option( self::CLAIM_PREFIX . $suffix );
				unset( $kept[ $suffix ] );
			}
		}
		if ( count( $kept ) !== count( $closed ) ) {
			self::save_closed( $kept );
		}
	}

	/**
	 * Deactivation: only the run lock goes. Claims and unreported results stay, so a page that
	 * was already created is not created again when the plugin is switched back on.
	 */
	public static function on_deactivate(): void {
		delete_option( self::LOCK_OPTION );
	}

	// -------------------------------------------------------------------------
	// One run
	// -------------------------------------------------------------------------

	private static function collect( string $oid, string $secret, int $waiting, array $open ): void {
		$now = time();

		// Earlier items first: read what became of each post.
		$before = $open;
		foreach ( $open as $id => $record ) {
			$open[ $id ] = self::resolve( (string) $id, $record, $now );
		}
		if ( $open !== $before ) {
			self::save_open( $open );
		}

		$created = 0;
		$code    = '';
		for ( $call = 0; $call <= self::MAX_ITEMS; $call++ ) {
			$results = self::results( $open );
			$want    = ( $waiting > 0 && $created < self::MAX_ITEMS ) ? 1 : 0;
			if ( 0 === $want && array() === $results ) {
				break;
			}
			$exchange = self::exchange( $oid, $secret, $want, $results );
			$code     = $exchange['code'];
			if ( null === $exchange['answer'] ) {
				// Refused or unreachable: nothing is created and nothing is marked as reported.
				break;
			}
			$answer = $exchange['answer'];

			$open = self::apply_acknowledged( $open, $exchange['sent'], $answer['acknowledged'] );
			self::save_open( $open );
			$waiting = min( (int) $answer['remaining'], self::MAX_WAITING );
			self::note_waiting( $waiting );

			if ( null === $answer['item'] ) {
				break;
			}
			$created++;
			$open = self::take( $open, $answer['item'], $exchange['body'], $exchange['signed'] );
			self::save_open( $open );
		}
		if ( '' !== $code ) {
			self::record_state( $code );
		}
	}

	/**
	 * Results not yet acknowledged: "received" once, a final status until it is acknowledged.
	 */
	private static function results( array $open ): array {
		$results = array();
		foreach ( $open as $id => $record ) {
			$status = (string) $record['status'];
			if ( 'claimed' === $status || ( 'received' === $status && ! empty( $record['received_reported'] ) ) ) {
				continue;
			}
			$result = array( 'itemId' => (string) $id, 'status' => $status );
			if ( (int) $record['post_id'] > 0 ) {
				$result['postId'] = (int) $record['post_id'];
			}
			if ( '' !== (string) $record['url'] ) {
				$result['url'] = (string) $record['url'];
			}
			if ( '' !== (string) $record['code'] ) {
				$result['code'] = (string) $record['code'];
			}
			$results[] = $result;
			if ( count( $results ) >= self::MAX_RESULTS ) {
				break;
			}
		}
		return $results;
	}

	private static function apply_acknowledged( array $open, array $sent, array $acknowledged ): array {
		$done = array();
		foreach ( $sent as $result ) {
			$id = $result['itemId'];
			if ( ! isset( $open[ $id ] ) ) {
				continue;
			}
			$final = in_array( $result['status'], self::FINAL_STATUSES, true );
			if ( in_array( $id, $acknowledged, true ) ) {
				if ( $final ) {
					// Reported and accepted: done. The claim option stays, so it is never created again.
					$done[ $id ] = $open[ $id ];
					unset( $open[ $id ] );
				} else {
					$open[ $id ]['received_reported'] = true;
				}
				continue;
			}
			$now = time();
			if ( $final && ( $now < (int) $open[ $id ]['counted_at'] || $now - (int) $open[ $id ]['counted_at'] >= self::REPORT_INTERVAL ) ) {
				// Counted once an hour at most, so several runs close together do not use it up.
				$open[ $id ]['reports']    = (int) $open[ $id ]['reports'] + 1;
				$open[ $id ]['counted_at'] = $now;
				if ( $open[ $id ]['reports'] >= self::MAX_REPORTS ) {
					// No longer repeated. Not acknowledged, so its claim is kept for good.
					unset( $open[ $id ] );
				}
			}
		}
		if ( array() !== $done ) {
			self::close( $done );
		}
		return $open;
	}

	/**
	 * Claim one handed-out item and create its page. Called only with an item taken from an
	 * answer that passed every check in exchange().
	 */
	private static function take( array $open, array $item, string $answer_body, array $signed ): array {
		$id  = (string) $item['itemId'];
		$now = time();

		// The claim: of two runs given the same item, only one gets past this line.
		if ( ! add_option( self::claim_name( $id ), self::CLAIM_VALUE, '', false ) ) {
			if ( ! isset( $open[ $id ] ) ) {
				// Closed earlier: its age is known. Otherwise unknown, so it is treated as new and
				// judged once CLAIM_GRACE has passed.
				$day         = self::closed()[ self::claim_suffix( $id ) ] ?? null;
				$open[ $id ] = self::record( null !== $day ? min( $day * 86400, $now - self::CLAIM_GRACE ) : $now );
			}
			// Handed out before: report what exists. Nothing is created here, ever.
			$open[ $id ] = self::resolve( $id, $open[ $id ], $now );
			return $open;
		}
		$open[ $id ] = self::record( $now );
		self::save_open( $open );

		// A post already made for this item (its claim was lost or removed): report it, create nothing.
		if ( self::find_post( $id ) > 0 ) {
			$open[ $id ] = self::resolve( $id, $open[ $id ], $now );
			return $open;
		}

		$payload = (string) $item['payload'];
		$data    = json_decode( $payload, true );
		if ( ! is_array( $data ) ) {
			return self::finish( $open, $id, 'failed', 'payload_invalid' );
		}

		$request = new \WP_REST_Request( 'POST', Ratesight_Request_Auth::UNSIGNED_DRAFT_ROUTE );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $payload );
		$request->set_body_params( $data );

		$admitted = Ratesight_Request_Auth::admit_collected_crm_post( $request, $answer_body, $signed );
		if ( true !== $admitted ) {
			return self::finish( $open, $id, 'failed', is_wp_error( $admitted ) ? (string) $admitted->get_error_code() : 'not_admitted' );
		}

		$response = ( new Ratesight_Webhook_Handler() )->handle_request( $request );
		$status   = $response instanceof \WP_REST_Response ? (int) $response->get_status() : 0;
		$body     = $response instanceof \WP_REST_Response ? $response->get_data() : null;
		$body     = is_array( $body ) ? $body : array();
		$ok       = 200 === $status && true === ( $body['ok'] ?? false );
		$post_id  = $ok && ! empty( $body['created'] ) ? (int) ( $body['id'] ?? 0 ) : 0;
		if ( $post_id <= 0 ) {
			$post_id = self::find_post( $id );
		}
		if ( $post_id > 0 ) {
			$open[ $id ]['post_id'] = $post_id;
			$open[ $id ]['status']  = 'received';
			$open[ $id ]['held']    = ! empty( $body['unsigned_draft'] );
			$open[ $id ]['code']    = $ok ? '' : 'create_incomplete';
			return $open;
		}
		if ( $ok ) {
			// Answered without creating anything (a trial run asked for in the page itself).
			return self::finish( $open, $id, 'failed', 'no_post_created' );
		}
		if ( in_array( $status, array( 403, 422 ), true ) ) {
			// Refused before any insert was tried.
			$reason = is_string( $body['code'] ?? null ) ? $body['code'] : 'create_refused_' . $status;
			return self::finish( $open, $id, 'failed', $reason );
		}
		// The insert may have been tried and no post is known: a person decides. Not created again.
		return self::finish( $open, $id, 'needs_person', 'create_failed' );
	}

	private static function finish( array $open, string $id, string $status, string $code ): array {
		$open[ $id ]['status'] = $status;
		$open[ $id ]['code']   = substr( sanitize_key( $code ), 0, 64 );
		return $open;
	}

	/**
	 * What an earlier item has become, read from its post. Returns the record unchanged while
	 * there is nothing new to say.
	 */
	private static function resolve( string $id, array $record, int $now ): array {
		if ( in_array( $record['status'], self::FINAL_STATUSES, true ) ) {
			return $record;
		}
		$age = $now - (int) $record['claimed_at'];
		if ( (int) $record['post_id'] <= 0 ) {
			$found = self::find_post( $id );
			if ( $found <= 0 ) {
				if ( $age >= 0 && $age < self::CLAIM_GRACE ) {
					return $record; // Another run may be creating it right now.
				}
				$record['status'] = 'needs_person';
				$record['code']   = 'claim_without_post';
				return $record;
			}
			$record['post_id'] = $found;
			$record['status']  = 'received';
		}
		$post_id = (int) $record['post_id'];
		$post    = get_post( $post_id );
		$state   = is_object( $post ) ? (string) $post->post_status : '';
		if ( '' === $state || 'trash' === $state ) {
			$record['status'] = 'failed';
			$record['code']   = 'post_removed';
			return $record;
		}
		if ( 'publish' === $state ) {
			$url              = get_permalink( $post_id );
			$record['status'] = 'published';
			$record['url']    = is_string( $url ) ? $url : '';
			$record['code']   = '';
			return $record;
		}
		if ( in_array( $state, array( 'draft', 'auto-draft' ), true ) ) {
			// A draft is final only when a draft is what this post ends in (hold switch, daily
			// limit, a requested draft, the site's setting). Otherwise the site still means to
			// publish it: nothing is reported until it is public, or until the publish step and its
			// hourly retry are over without success, which is reported as failed.
			$requested = (string) get_post_meta( $post_id, '_rs_request_status', true );
			$requested = in_array( $requested, array( 'publish', 'draft', 'pending', 'private' ), true ) ? $requested : '';
			$setting   = (string) Ratesight_Options::get( 'ratesight_page' === (string) $post->post_type ? 'page_status' : 'post_status' );
			$expected  = Ratesight_Publisher::resolve_final_status( $requested, $setting );
			if ( 'draft' === $expected ) {
				$record['status'] = 'draft';
				$record['code']   = ! empty( $record['held'] ) ? 'held_as_draft' : 'draft_by_setting';
				return $record;
			}
			$step = Ratesight_Logger::latest_status_for_post( $post_id );
			if ( Ratesight_Logger::STATUS_PENDING === $step || self::publish_scheduled( $post_id ) ) {
				return $record; // The hourly retry still has it, or its publish step is still to run.
			}
			if ( null === $step ) {
				// Nothing recorded for this post and nothing scheduled: nothing will publish it.
				if ( $age >= 0 && $age < self::CLAIM_GRACE ) {
					return $record;
				}
				$record['status'] = 'failed';
				$record['code']   = 'publish_not_scheduled';
				return $record;
			}
			$record['status'] = 'failed';
			$record['code']   = Ratesight_Logger::STATUS_FAILED === $step ? 'publish_failed' : 'publish_left_draft';
			return $record;
		}
		// pending, private, future: created and not public.
		$record['status'] = 'draft';
		$record['code']   = substr( sanitize_key( 'status_' . $state ), 0, 64 );
		return $record;
	}

	/** Whether the deferred publish of this post is still waiting to run. */
	private static function publish_scheduled( int $post_id ): bool {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		foreach ( is_array( $crons ) ? $crons : array() as $hooks ) {
			foreach ( (array) ( is_array( $hooks ) ? ( $hooks['ratesight_deferred_publish'] ?? array() ) : array() ) as $event ) {
				if ( (int) ( $event['args'][0] ?? 0 ) === $post_id ) {
					return true;
				}
			}
		}
		return false;
	}

	/** The oldest post created for this item (any status, trash included), or 0. */
	private static function find_post( string $id ): int {
		$ids = get_posts( array(
			'post_type'        => array( 'post', 'ratesight_page' ),
			'post_status'      => array( 'publish', 'draft', 'auto-draft', 'pending', 'private', 'future', 'trash' ),
			'meta_key'         => self::ITEM_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'       => $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'fields'           => 'ids',
			'numberposts'      => 1,
			'orderby'          => 'ID',
			'order'            => 'ASC',
			'suppress_filters' => true,
		) );
		return is_array( $ids ) && isset( $ids[0] ) ? (int) $ids[0] : 0;
	}

	// -------------------------------------------------------------------------
	// The signed call and its signed answer
	// -------------------------------------------------------------------------

	/**
	 * One call. 'answer' is the verified answer, or null when the call failed or the answer was
	 * refused; 'code' says which. Nothing from a refused answer is used.
	 *
	 * @return array{code:string,answer:?array,sent:array,body:string,signed:array}
	 */
	private static function exchange( string $oid, string $secret, int $want, array $results ): array {
		$failed = static function ( string $code ) use ( $results ): array {
			return array( 'code' => substr( sanitize_key( $code ), 0, 64 ), 'answer' => null, 'sent' => $results, 'body' => '', 'signed' => array() );
		};
		$encode = static function ( array $results ) use ( $oid, $want ) {
			return wp_json_encode( array(
				'contract'   => self::CONTRACT,
				'oid'        => $oid,
				'siteOrigin' => untrailingslashit( home_url( '/' ) ),
				'sentAt'     => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
				'want'       => $want,
				'results'    => $results,
			), JSON_UNESCAPED_SLASHES );
		};
		$body = $encode( $results );
		while ( is_string( $body ) && strlen( $body ) >= self::MAX_BODY_BYTES && array() !== $results ) {
			array_pop( $results ); // The rest goes with the next call.
			$body = $encode( $results );
		}
		if ( ! is_string( $body ) || '' === $body || strlen( $body ) >= self::MAX_BODY_BYTES ) {
			return $failed( 'encode_failed' );
		}

		$headers  = Ratesight_Request_Auth::signed_headers( $secret, 'POST', self::ENDPOINT_ROUTE, array(), $body );
		$nonce    = (string) $headers['X-Ratesight-Nonce'];
		$response = wp_remote_post( self::endpoint(), array(
			'timeout'             => 20,
			'redirection'         => 0,
			'limit_response_size' => self::MAX_ANSWER_BYTES,
			'headers'             => array_merge( array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ), $headers ),
			'body'                => $body,
		) );
		if ( is_wp_error( $response ) ) {
			return $failed( 'network_error' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $status ) {
			return $failed( is_array( $data ) && is_string( $data['code'] ?? null ) && '' !== $data['code'] ? $data['code'] : 'http_' . $status );
		}
		if ( ! is_array( $data ) || true !== ( $data['ok'] ?? null ) || self::ANSWER_CODE !== ( $data['code'] ?? null ) || ! is_string( $data['body'] ?? null ) || ! is_array( $data['signed'] ?? null ) ) {
			return $failed( 'answer_malformed' );
		}

		// Signature, key, age and digest of the answer text, before a byte of it is read.
		$problem = Ratesight_Request_Auth::signed_answer_problem( Ratesight_Request_Auth::COLLECTED_ANSWER_ROUTE, $data['body'], $data['signed'] );
		if ( '' !== $problem ) {
			return $failed( $problem );
		}
		$answer = json_decode( $data['body'], true );
		if ( ! is_array( $answer ) || self::CONTRACT !== ( $answer['contract'] ?? null ) ) {
			return $failed( 'answer_contract' );
		}
		$answer_oid = $answer['oid'] ?? null;
		if ( ( ! is_string( $answer_oid ) && ! is_int( $answer_oid ) ) || (string) $answer_oid !== $oid ) {
			return $failed( 'answer_other_site' );
		}
		// Bound to the request just sent: an answer to any other request is refused.
		if ( ! is_string( $answer['requestNonce'] ?? null ) || ! hash_equals( $nonce, $answer['requestNonce'] ) ) {
			return $failed( 'answer_nonce_mismatch' );
		}
		$acknowledged = $answer['acknowledged'] ?? null;
		$remaining    = $answer['remaining'] ?? null;
		if ( ! is_array( $acknowledged ) || $acknowledged !== array_values( array_filter( $acknowledged, 'is_string' ) ) || ! is_int( $remaining ) || $remaining < 0 || ! array_key_exists( 'item', $answer ) ) {
			return $failed( 'answer_malformed' );
		}
		$item = $answer['item'];
		if ( null !== $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['itemId'] ?? null ) || ! preg_match( '/^[A-Za-z0-9_.:-]{1,80}$/', $item['itemId'] )
				|| ! is_string( $item['payload'] ?? null ) || '' === $item['payload'] || ! is_string( $item['payloadSha256'] ?? null ) ) {
				return $failed( 'answer_malformed' );
			}
			if ( ! hash_equals( hash( 'sha256', $item['payload'] ), strtolower( $item['payloadSha256'] ) ) ) {
				return $failed( 'answer_payload_mismatch' );
			}
			if ( 1 !== $want ) {
				return $failed( 'answer_unexpected_item' );
			}
		}
		return array(
			'code'   => 'ok',
			'answer' => array( 'acknowledged' => $acknowledged, 'remaining' => $remaining, 'item' => $item ),
			'sent'   => $results,
			'body'   => $data['body'],
			'signed' => $data['signed'],
		);
	}

	/**
	 * Fixed to the dashboard host. The heartbeat's test filter moves both calls together: when it
	 * points the heartbeat at another origin, the collection goes to the same origin.
	 */
	private static function endpoint(): string {
		$default   = 'https://dash.ratesight.com';
		$heartbeat = (string) apply_filters( 'ratesight_heartbeat_endpoint', $default . Ratesight_Heartbeat::ENDPOINT_ROUTE );
		$length    = strlen( Ratesight_Heartbeat::ENDPOINT_ROUTE );
		$origin    = substr( $heartbeat, -$length ) === Ratesight_Heartbeat::ENDPOINT_ROUTE ? substr( $heartbeat, 0, -$length ) : $default;
		return ( '' !== $origin ? $origin : $default ) . self::ENDPOINT_ROUTE;
	}

	// -------------------------------------------------------------------------
	// Stored state
	// -------------------------------------------------------------------------

	private static function claim_suffix( string $id ): string {
		return substr( hash( 'sha256', $id ), 0, 40 );
	}

	private static function claim_name( string $id ): string {
		return self::CLAIM_PREFIX . self::claim_suffix( $id );
	}

	/** Claim name suffix => day claimed, for items that are no longer open. */
	private static function closed(): array {
		$stored = get_option( self::CLOSED_OPTION, array() );
		$closed = array();
		foreach ( is_array( $stored ) ? $stored : array() as $suffix => $day ) {
			if ( is_int( $day ) && preg_match( '/^[a-f0-9]{40}$/', (string) $suffix ) ) {
				$closed[ (string) $suffix ] = $day;
			}
		}
		return $closed;
	}

	private static function save_closed( array $closed ): void {
		if ( array() === $closed ) {
			delete_option( self::CLOSED_OPTION );
			return;
		}
		update_option( self::CLOSED_OPTION, $closed, false );
	}

	/** Acknowledged items: note when they were claimed, so their claims can be removed 30 days later. */
	private static function close( array $records ): void {
		$closed = self::closed();
		foreach ( $records as $id => $record ) {
			$at = (int) $record['claimed_at'] > 0 ? (int) $record['claimed_at'] : time();
			$closed[ self::claim_suffix( (string) $id ) ] = intdiv( $at, 86400 );
		}
		self::save_closed( $closed );
	}

	private static function record( int $claimed_at ): array {
		return array( 'claimed_at' => $claimed_at, 'post_id' => 0, 'status' => 'claimed', 'code' => '', 'url' => '', 'held' => false, 'received_reported' => false, 'reports' => 0, 'counted_at' => 0 );
	}

	/** Items taken whose final status has not been acknowledged yet: item id => record. */
	private static function open(): array {
		$stored = get_option( self::OPEN_OPTION, array() );
		$open   = array();
		foreach ( is_array( $stored ) ? $stored : array() as $id => $record ) {
			if ( is_array( $record ) && preg_match( '/^[A-Za-z0-9_.:-]{1,80}$/', (string) $id ) ) {
				$open[ (string) $id ] = array_merge( self::record( 0 ), $record );
			}
		}
		return $open;
	}

	private static function save_open( array $open ): void {
		if ( array() === $open ) {
			if ( false !== get_option( self::OPEN_OPTION, false ) ) {
				delete_option( self::OPEN_OPTION );
			}
			return;
		}
		update_option( self::OPEN_OPTION, $open, false );
	}

	private static function record_state( string $code ): void {
		update_option( self::STATE_OPTION, array( 'at' => time(), 'code' => substr( sanitize_key( $code ), 0, 64 ) ), false );
	}

	private static function lock(): bool {
		$now  = time();
		$mine = $now . ':' . bin2hex( random_bytes( 8 ) );
		if ( add_option( self::LOCK_OPTION, $mine, '', false ) ) {
			self::$lock = $mine;
			return true;
		}
		$held = (int) get_option( self::LOCK_OPTION, 0 );
		if ( $held > 0 && $held <= $now && ( $now - $held ) < self::LOCK_TTL ) {
			return false;
		}
		// Left behind by a run that died. Even if two runs get here together, the claim per item
		// is what prevents a second post.
		delete_option( self::LOCK_OPTION );
		if ( add_option( self::LOCK_OPTION, $mine, '', false ) ) {
			self::$lock = $mine;
			return true;
		}
		return false;
	}

	private static function unlock(): void {
		if ( '' !== self::$lock && self::$lock === (string) get_option( self::LOCK_OPTION, '' ) ) {
			delete_option( self::LOCK_OPTION );
		}
		self::$lock = '';
	}
}
