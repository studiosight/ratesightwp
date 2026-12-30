<?php
/**
 * Signed hourly "I am alive" report from a paired site to the Ratesight dashboard.
 *
 * The dashboard otherwise learns a site is alive only by reaching into it, so a host
 * firewall that drops the dashboard's address makes a healthy site look down. This is
 * the sender only: no queue, no retry, no backoff. A missed report is the signal, and
 * the dashboard's outside check is the fallback when a report is overdue.
 *
 * Transport and signing mirror Ratesight_Publication_Events::send().
 *
 * @package Ratesight
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Heartbeat {
	public const CONTRACT       = 'ratesight-wordpress-heartbeat-v1';
	public const ENDPOINT_ROUTE = '/api/public/wordpress/heartbeats';
	public const ACCEPTED_CODE  = 'wordpress_heartbeat_accepted';
	public const ATTEMPT_OPTION = 'ratesight_heartbeat_last_attempt';
	public const RECEIPT_OPTION = 'ratesight_heartbeat_receipt';
	public const MIN_INTERVAL   = 3000; // 50 minutes: extra firings of the hourly hook do not multiply requests.
	public const MAX_BODY_BYTES = 32768;

	/**
	 * Hook callback for ratesight_retry_pending. Never throws and never blocks the hook.
	 */
	public static function run(): void {
		// Decided first and on its own: a site that is not paired never sends and never stores
		// anything, even when something fails while finding that out.
		try {
			$identity = self::identity();
		} catch ( \Throwable $error ) {
			return;
		}
		if ( null === $identity ) {
			return;
		}
		try {
			self::beat( $identity['oid'], $identity['secret'] );
		} catch ( \Throwable $error ) {
			try {
				self::record( time(), null, 'internal_error', false );
			} catch ( \Throwable $ignored ) {
				// Nothing more to do: the hook must keep running.
			}
		}
	}

	/**
	 * Last report as stored, for the admin screen. No secrets, no response body.
	 */
	public static function status(): array {
		$receipt = get_option( self::RECEIPT_OPTION, array() );
		$receipt = is_array( $receipt ) ? $receipt : array();
		return array(
			'attemptedAt' => ! empty( $receipt['attempted_at'] ) ? (int) $receipt['attempted_at'] : null,
			'httpStatus'  => isset( $receipt['http_status'] ) ? (int) $receipt['http_status'] : null,
			'code'        => isset( $receipt['code'] ) ? (string) $receipt['code'] : null,
			'accepted'    => true === ( $receipt['accepted'] ?? false ),
			'lastAcceptedAt' => ! empty( $receipt['last_accepted_at'] ) ? (int) $receipt['last_accepted_at'] : null,
		);
	}

	/**
	 * Time of the last report the dashboard accepted, for the connection card. Empty until a
	 * report has been accepted at least once, so the card shows nothing before then; later
	 * failures are never shown, only the last accepted time.
	 */
	public static function admin_line(): string {
		$accepted_at = self::status()['lastAcceptedAt'];
		if ( null === $accepted_at ) {
			return '';
		}
		return function_exists( 'wp_date' ) ? (string) wp_date( 'M j, Y g:i a', $accepted_at ) : gmdate( 'M j, Y g:i a', $accepted_at ) . ' UTC';
	}

	/**
	 * The id and secret of a paired site, or null when this site must not report.
	 */
	public static function identity(): ?array {
		$oid    = trim( (string) Ratesight_Options::get( 'code_id' ) );
		$secret = (string) get_option( 'ratesight_webhook_secret', '' );
		if ( ! preg_match( '/^[0-9]{1,20}$/', $oid ) || '' === $secret || ! Ratesight_Pairing::is_connected() ) {
			return null;
		}
		return array( 'oid' => $oid, 'secret' => $secret );
	}

	private static function beat( string $oid, string $secret ): void {

		$now  = time();
		$last = (int) get_option( self::ATTEMPT_OPTION, 0 );
		if ( $last > 0 && $last <= $now && ( $now - $last ) < self::MIN_INTERVAL ) {
			return;
		}
		// Stored before the request so a slow or failing send still counts as this window's attempt.
		update_option( self::ATTEMPT_OPTION, $now, false );

		if ( ! is_callable( array( 'Ratesight_Webhook_Handler', 'connection_status_body' ) ) ) {
			self::record( $now, null, 'status_unavailable', false );
			return;
		}
		$body = wp_json_encode( array(
			'contract'   => self::CONTRACT,
			'oid'        => $oid,
			'siteOrigin' => untrailingslashit( home_url( '/' ) ),
			'sentAt'     => gmdate( 'Y-m-d\TH:i:s.000\Z', $now ),
			'status'     => Ratesight_Webhook_Handler::connection_status_body(),
		), JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $body ) || '' === $body ) {
			self::record( $now, null, 'encode_failed', false );
			return;
		}
		if ( strlen( $body ) >= self::MAX_BODY_BYTES ) {
			self::record( $now, null, 'body_too_large', false );
			return;
		}

		$result = self::send( $secret, $body );
		self::record( $now, $result['http_status'], $result['code'], $result['accepted'] );
	}

	private static function send( string $secret, string $body ): array {
		$endpoint = (string) apply_filters( 'ratesight_heartbeat_endpoint', 'https://dash.ratesight.com' . self::ENDPOINT_ROUTE );
		$headers  = Ratesight_Request_Auth::signed_headers( $secret, 'POST', self::ENDPOINT_ROUTE, array(), $body );
		$response = wp_remote_post( $endpoint, array(
			'timeout'     => 10,
			'redirection' => 0,
			'headers'     => array_merge( array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ), $headers ),
			'body'        => $body,
		) );
		if ( is_wp_error( $response ) ) {
			return array( 'http_status' => null, 'code' => 'network_error', 'accepted' => false );
		}
		$status   = (int) wp_remote_retrieve_response_code( $response );
		$data     = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$code     = is_array( $data ) && is_string( $data['code'] ?? null ) ? $data['code'] : '';
		$accepted = 200 === $status && self::ACCEPTED_CODE === $code;
		if ( $accepted && class_exists( 'Ratesight_CRM_Page_Queue' ) ) {
			// The only thing read from the answer besides its code: how many pages wait to be
			// collected. An accepted answer without the field means none.
			Ratesight_CRM_Page_Queue::note_waiting( $data['crmPagesWaiting'] ?? 0 );
		}
		return array( 'http_status' => $status, 'code' => '' !== $code ? $code : 'http_' . $status, 'accepted' => $accepted );
	}

	private static function record( int $attempted_at, ?int $http_status, string $code, bool $accepted ): void {
		$prior         = get_option( self::RECEIPT_OPTION, array() );
		$last_accepted = is_array( $prior ) && ! empty( $prior['last_accepted_at'] ) ? (int) $prior['last_accepted_at'] : null;
		update_option( self::RECEIPT_OPTION, array(
			'attempted_at'     => $attempted_at,
			'http_status'      => $http_status,
			'code'             => substr( sanitize_key( $code ), 0, 64 ),
			'accepted'         => $accepted,
			'last_accepted_at' => $accepted ? $attempted_at : $last_accepted,
		), false );
	}
}
