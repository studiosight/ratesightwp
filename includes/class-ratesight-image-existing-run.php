<?php
/**
 * Optimize a site's existing images, one at a time, started from the Ratesight dashboard.
 *
 * This is a runner around Ratesight_Image_Optimizer: optimize_existing() does the image work,
 * rollback() restores, the batch lock is shared with the manual tool on the Images tab. No second
 * image pipeline lives here.
 *
 * ROUTE (namespace ratesight/v1):
 *   GET  /image-optimization/existing  signed read: the state of the run.
 *   POST /image-optimization/existing  signed mutation: { contract: "ratesight-image-existing-v1",
 *                                      action: "start" | "stop" }. Unknown extra keys are ignored.
 * Every answer carries: ok, contract, state (idle | running | paused | done), reason, stalled,
 * startedAt, lastStepAt, remaining, done, skipped, failedId; refusals add code and message.
 * Start refusals, nothing written:
 *   400 rs_image_existing_contract_invalid / rs_image_existing_action_invalid
 *   409 rs_image_existing_switch_off                 image optimization is off.
 *   409 rs_image_existing_other_optimizer            another image optimizer is active.
 *   409 rs_image_existing_owner_stopped              last stopped on the site; allowed again there.
 *   409 rs_image_existing_address_check_unavailable  the site cannot load its own images.
 * Stop is never refused; it takes effect after the image in progress.
 *
 * ONE STEP (a WP-Cron single event, one image, the next step about 30 seconds later):
 *   1. The image's files are looked at on disk and its address is requested. An image that cannot
 *      be checked is left untouched and marked skipped (SKIP_KEY).
 *   2. optimize_existing() runs with "keep originals" on for this call, whatever the setting says.
 *   3. Every file is compared with what was seen before the step, and the address is requested
 *      again (a few times, when it gives no usable answer).
 *   4. Only then are the earlier copies this step made deleted. A failed check restores the image
 *      with rollback() and pauses the run. One exception: PNG photos reduced to fewer colors, which
 *      only happens while the site's own "Keep originals" is on, keep their copies, so that the
 *      Images tab can roll them back.
 *
 * THE ORDER THAT MATTERS. The run option holds the image in progress and its phase:
 *   optimizing  written before optimize_existing() is called;
 *   optimized   written right after it returns;
 *   confirmed   written, and read back, before the first earlier copy is deleted.
 * A step that finds an image in progress finishes it first: "confirmed" only finishes the
 * deletion; anything else is checked again or restored. Earlier copies are deleted in exactly one
 * place (delete_confirmed()), which refuses any other phase.
 *
 * WHOSE WORK IT IS. Every step has its own token, which the optimizer stores in the journal and
 * in the record it writes. A step only adopts, restores or deletes what carries the token noted
 * for the image in progress; anything else on that image belongs to the manual tool and is left
 * as it is. Images that already have an unfinished or undoable run of the manual tool are never
 * taken, so the copies kept by the manual tool and by new uploads are never deleted here.
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

final class Ratesight_Image_Existing_Run {

	const ROUTE_NAMESPACE = 'ratesight/v1';
	const ROUTE_PATH      = '/image-optimization/existing';
	const CONTRACT        = 'ratesight-image-existing-v1';

	/** Option (autoload no): the run. Written by the step, and by start / stop while no step runs. */
	const OPTION = 'ratesight_img_existing_run';
	/** Option (autoload no): the last stop, array( by: 'site'|'dashboard', at: UTC time ). Never written by a step. */
	const STOP_OPTION = 'ratesight_img_existing_stop';
	const CRON_HOOK   = 'ratesight_img_existing_step';
	/** Attachment meta: why this run left an image untouched (a code). The manual tool ignores it. */
	const SKIP_KEY = '_rs_img_existing_skip';

	const STEP_DELAY    = 30;
	/**
	 * How long an image noted as "optimizing" is left alone after its step last showed activity.
	 * A step notes activity, and renews the lock, after every backup and before every file it
	 * replaces, so the longest silence of a step that is still at work is the time one file takes.
	 * A file is at most Ratesight_Image_Metadata::MAX_BYTES; ten minutes for one such file is far
	 * beyond a slow shared host, and also covers WP-Cron run by the server with no time limit.
	 * Whatever the clock says, a step that lost the lock replaces no further file and stores
	 * nothing more.
	 */
	const STEP_HOLD     = 600;
	/**
	 * How often work that ended without a result is started again: an image is picked at most
	 * this often, an image left in progress is taken up at most this often, and a step may end
	 * this often before it has picked an image. Each count is stored before the work it counts.
	 */
	const ATTEMPTS      = 3;
	/**
	 * One cron event works on images one after another, each exactly as if it had its own event,
	 * and starts no further image once this many seconds have passed since the event began, this
	 * many images were handled, or less than a third of max_execution_time is left. An image that
	 * was started is always finished. Sites whose cron runs only every few minutes still get
	 * through a library this way. The filter ratesight_img_existing_event_budget can lower both.
	 */
	const EVENT_SECONDS = 20;
	const EVENT_IMAGES  = 25;
	const STALLED_AFTER = 900;
	/** Images in a row whose address did not answer before the run pauses. */
	const ADDRESS_FAILS   = 3;
	const ADDRESS_TIMEOUT = 8;
	const ADDRESS_BYTES   = 8388608;
	/**
	 * After the step: one missed answer is not yet a failed check. An address without a usable
	 * answer is asked this often, this many seconds apart, and is not asked again once
	 * ADDRESS_SECONDS have passed since the check of this image began. A request takes at most
	 * three times ADDRESS_TIMEOUT (two redirections), so the check of both addresses ends within
	 * 30 + 24 + 24 = 78 seconds (46 without redirections). The lock is renewed before every
	 * repeated request, so it is never held longer than 50 seconds without being renewed. These
	 * seconds come on top of EVENT_SECONDS, which only decides whether another image is started;
	 * an event the server ends meanwhile has deleted nothing, and the next one checks again.
	 */
	const ADDRESS_TRIES   = 3;
	const ADDRESS_PAUSE   = 2;
	const ADDRESS_SECONDS = 30;
	/** Images one step may mark skipped from their files alone before it ends. */
	const LOCAL_SKIPS = 10;

	const STATES  = array( 'idle', 'running', 'paused', 'done' );
	const PHASES  = array( 'optimizing', 'optimized', 'confirmed' );
	const REASONS = array( 'switch_off', 'other_optimizer', 'address_check_unavailable', 'check_failed', 'restore_failed', 'backup_failed', 'cache_stale', 'unexpected' );

	/**
	 * Every failure code optimize_existing() records, and what the run does with it. A code that
	 * is not listed pauses the run.
	 */
	const RESULT_SKIP    = array( 'unsupported_type', 'missing_file', 'outside_uploads', 'too_large', 'low_memory' );
	const RESULT_RESTORE = array( 'interrupted', 'resume_failed', 'exception' );
	const RESULT_BACKUP  = 'backup_failed';

	// -------------------------------------------------------------------------
	// Wiring
	// -------------------------------------------------------------------------

	public static function register(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_step' ) );
		add_action( 'wp_ajax_ratesight_img_existing_stop', array( __CLASS__, 'ajax_stop' ) );
		add_action( 'wp_ajax_ratesight_img_existing_allow', array( __CLASS__, 'ajax_allow' ) );
	}

	public static function register_routes(): void {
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
		) );
	}

	/** Attachment meta keys that keep an image off this run's list (besides the optimizer's own two). */
	private static function off_list(): array {
		return array( self::SKIP_KEY, Ratesight_Image_Optimizer::JOURNAL_KEY, Ratesight_Image_Optimizer::ROLLBACK_KEY );
	}

	private static function now(): string {
		return gmdate( 'Y-m-d\TH:i:s\Z' );
	}

	private static function log( string $message ): void {
		error_log( 'Ratesight existing images: ' . substr( $message, 0, 300 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}

	// -------------------------------------------------------------------------
	// The stored run
	// -------------------------------------------------------------------------

	/**
	 * The stored value, or null. Read from the database, past the option cache (as the batch lock
	 * is): another request may have written it while this one runs, and a cached "no such option"
	 * would hide a stop.
	 */
	private static function read( string $option ) {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $raw === null ? null : maybe_unserialize( $raw );
	}

	private static function load(): array {
		$raw     = self::read( self::OPTION );
		$raw     = is_array( $raw ) ? $raw : array();
		$pending = $raw['pending'] ?? null;
		if ( ! is_array( $pending ) || (int) ( $pending['id'] ?? 0 ) < 1 || ! in_array( $pending['phase'] ?? '', self::PHASES, true ) ) {
			$pending = null;
		}
		return array(
			'state'         => in_array( $raw['state'] ?? '', self::STATES, true ) ? $raw['state'] : 'idle',
			'reason'        => in_array( $raw['reason'] ?? '', self::REASONS, true ) ? $raw['reason'] : null,
			'started_at'    => is_string( $raw['started_at'] ?? null ) ? $raw['started_at'] : null,
			'last_step_at'  => is_string( $raw['last_step_at'] ?? null ) ? $raw['last_step_at'] : null,
			'done'          => max( 0, (int) ( $raw['done'] ?? 0 ) ),
			'skipped'       => max( 0, (int) ( $raw['skipped'] ?? 0 ) ),
			'failed_id'     => (int) ( $raw['failed_id'] ?? 0 ) > 0 ? (int) $raw['failed_id'] : null,
			'address_fails' => array_values( array_filter( array_map( 'intval', (array) ( $raw['address_fails'] ?? array() ) ) ) ),
			'pending'       => $pending,
			'counted'       => max( 0, (int) ( $raw['counted'] ?? 0 ) ),
			'no_png'        => max( 0, (int) ( $raw['no_png'] ?? 0 ) ),
			'opens'         => max( 0, (int) ( $raw['opens'] ?? 0 ) ),
			'tries'         => is_array( $raw['tries'] ?? null ) ? array( 'id' => (int) ( $raw['tries']['id'] ?? 0 ), 'n' => (int) ( $raw['tries']['n'] ?? 0 ) ) : null,
		);
	}

	/** True when the run is stored as given. */
	private static function save( array $run ): bool {
		if ( self::read( self::OPTION ) === $run ) {
			return true;
		}
		return (bool) update_option( self::OPTION, $run, false );
	}

	/** The last stop, or null: array( by: 'site'|'dashboard', at: UTC time ). */
	private static function stop_record(): ?array {
		$raw = self::read( self::STOP_OPTION );
		if ( ! is_array( $raw ) || ! in_array( $raw['by'] ?? null, array( 'site', 'dashboard' ), true ) ) {
			return null;
		}
		return array( 'by' => $raw['by'], 'at' => is_string( $raw['at'] ?? null ) ? $raw['at'] : null );
	}

	private static function schedule( int $delay ): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + max( 0, $delay ), self::CRON_HOOK );
		}
	}

	/** Deactivation and uninstall call this too (by hook name). */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	private static function pause( array &$run, string $reason, ?int $failed_id = null ): void {
		$run['state']     = 'paused';
		$run['reason']    = $reason;
		$run['failed_id'] = $failed_id;
		self::save( $run );
		self::unschedule();
	}

	// -------------------------------------------------------------------------
	// Status and the signed route
	// -------------------------------------------------------------------------

	/** The body of every answer of the route (without "ok"). */
	public static function status(): array {
		$run  = self::load();
		$last = strtotime( (string) ( $run['last_step_at'] ?? $run['started_at'] ) );
		return array(
			'contract'   => self::CONTRACT,
			'state'      => $run['state'],
			'reason'     => $run['state'] === 'paused' ? $run['reason'] : null,
			'stalled'    => $run['state'] === 'running' && $last !== false && time() - $last > self::STALLED_AFTER,
			'startedAt'  => $run['started_at'],
			'lastStepAt' => $run['last_step_at'],
			'remaining'  => Ratesight_Image_Optimizer::candidate_count( self::off_list() ) + ( $run['pending'] !== null ? 1 : 0 ),
			'done'       => $run['done'],
			'skipped'    => $run['skipped'],
			'failedId'   => $run['state'] === 'paused' ? $run['failed_id'] : null,
		);
	}

	private static function answer( bool $ok ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'ok' => $ok ) + self::status(), 200 );
	}

	private static function refusal( int $status, string $code, string $message ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'ok' => false, 'code' => $code, 'message' => $message ) + self::status(), $status );
	}

	public static function handle_get( $request ) {
		return self::answer( true );
	}

	public static function handle_post( $request ) {
		$data = $request->get_json_params() ?: $request->get_body_params();
		$data = is_array( $data ) ? $data : array();
		if ( ( $data['contract'] ?? null ) !== self::CONTRACT ) {
			return self::refusal( 400, 'rs_image_existing_contract_invalid', '"contract" must be ' . self::CONTRACT . '.' );
		}
		$action = $data['action'] ?? null;
		if ( $action === 'stop' ) {
			self::stop( 'dashboard' );
			return self::answer( true );
		}
		if ( $action !== 'start' ) {
			return self::refusal( 400, 'rs_image_existing_action_invalid', '"action" must be "start" or "stop".' );
		}
		return self::start();
	}

	private static function start(): \WP_REST_Response {
		$run  = self::load();
		$stop = self::stop_record();
		if ( $run['state'] === 'running' && $stop === null ) {
			self::schedule( self::STEP_DELAY );
			return self::answer( true );
		}
		if ( ! Ratesight_Image_Optimizer::settings()['enabled'] ) {
			return self::refusal( 409, 'rs_image_existing_switch_off', 'Image optimization is off on this site. Switch it on first.' );
		}
		$others = Ratesight_Image_Optimizer::other_optimizers();
		if ( $others !== array() ) {
			return self::refusal( 409, 'rs_image_existing_other_optimizer', 'Another image optimizer is active on this site: ' . implode( ', ', $others ) . '.' );
		}
		if ( $stop !== null && $stop['by'] === 'site' ) {
			return self::refusal( 409, 'rs_image_existing_owner_stopped', 'This was stopped on the site itself. It can only be allowed again there.' );
		}
		if ( ! self::probe() ) {
			return self::refusal( 409, 'rs_image_existing_address_check_unavailable', 'This site could not load one of its own images, so optimized images could not be checked.' );
		}
		delete_option( self::STOP_OPTION );
		if ( $run['state'] === 'running' ) {
			// A stop that had not taken effect yet is withdrawn; the step in progress owns the run option.
			self::schedule( self::STEP_DELAY );
			return self::answer( true );
		}
		if ( $run['state'] === 'paused' ) {
			$run['reason']    = null;
			$run['failed_id'] = null;
		} else {
			if ( $run['state'] === 'done' ) {
				// A new run after a finished one looks at the images the last one left untouched again.
				delete_post_meta_by_key( self::SKIP_KEY );
			}
			$run = array_merge( $run, array( 'started_at' => self::now(), 'last_step_at' => null, 'done' => 0, 'skipped' => 0, 'counted' => 0, 'no_png' => 0, 'reason' => null, 'failed_id' => null ) );
		}
		$run['state']         = 'running';
		$run['address_fails'] = array();
		$run['opens']         = 0;
		$run['tries']         = null;
		if ( ! self::save( $run ) ) {
			return self::answer( false );
		}
		self::schedule( 0 );
		return self::answer( true );
	}

	/**
	 * Stop the run. Recorded first; a step in progress finishes its image and then goes idle. A
	 * stop made on the site is kept until the site allows the run again; the dashboard cannot
	 * replace it.
	 *
	 * @param string $by 'site' or 'dashboard'.
	 */
	public static function stop( string $by ): void {
		$by       = $by === 'site' ? 'site' : 'dashboard';
		$existing = self::stop_record();
		if ( $existing === null || $existing['by'] !== 'site' || $by === 'site' ) {
			update_option( self::STOP_OPTION, array( 'by' => $by, 'at' => self::now() ), false );
		}
		$run = self::load();
		if ( $run['state'] === 'paused' && $run['pending'] === null ) {
			// No step is at work on a paused run, and no image is left in progress: stopped for good.
			$run['state']     = 'idle';
			$run['reason']    = null;
			$run['failed_id'] = null;
			self::save( $run );
			self::unschedule();
			return;
		}
		if ( $run['state'] !== 'running' ) {
			return; // Done and idle runs are not running; a paused run keeps its image in progress.
		}
		$lock = Ratesight_Image_Optimizer::acquire_lock();
		if ( $lock === '' ) {
			self::schedule( 0 ); // A step (or the manual tool) is at work: the next step ends the run.
			return;
		}
		try {
			$run = self::load();
			if ( $run['state'] !== 'running' ) {
				return;
			}
			if ( $run['pending'] !== null ) {
				self::schedule( 0 ); // One last step finishes the image left in progress.
				return;
			}
			$run['state']  = 'idle';
			$run['reason'] = null;
			self::save( $run );
			self::unschedule();
		} finally {
			Ratesight_Image_Optimizer::release_lock( $lock );
		}
	}

	/** The site allows a run it stopped to be started again (it does not start it). */
	public static function allow(): void {
		$stop = self::stop_record();
		if ( $stop !== null && $stop['by'] === 'site' ) {
			delete_option( self::STOP_OPTION );
		}
	}

	// -------------------------------------------------------------------------
	// One step
	// -------------------------------------------------------------------------

	/** WP-Cron callback. Never throws. */
	public static function run_step(): void {
		try {
			if ( self::load()['state'] === 'running' ) {
				// The next event exists before any work starts: a step that dies leaves it behind,
				// and the image it left in progress is picked up again.
				self::schedule( self::STEP_DELAY );
			}
			$again = self::step();
		} catch ( \Throwable $e ) {
			self::log( get_class( $e ) . ': ' . $e->getMessage() );
			$again = false;
			try {
				$run = self::load();
				if ( $run['state'] === 'running' ) {
					// The image in progress stays recorded; the next start finishes it first.
					self::pause( $run, 'unexpected', $run['pending']['id'] ?? null );
				}
			} catch ( \Throwable $ignored ) {
				// Nothing more can be done safely.
			}
		}
		if ( $again ) {
			self::schedule( self::STEP_DELAY );
		}
	}

	/**
	 * One event: images one after another while the budget lasts (see EVENT_SECONDS).
	 *
	 * @return bool Whether another event is wanted.
	 */
	private static function step(): bool {
		if ( self::load()['state'] !== 'running' ) {
			return false;
		}
		$began = microtime( true );
		$lock  = Ratesight_Image_Optimizer::acquire_lock();
		if ( $lock === '' ) {
			return true; // The manual tool or another step holds the lock: try again later.
		}
		try {
			for ( $images = 1; ; $images++ ) {
				// Read again before every image, past the option cache: a stop, the switch and the
				// lock are all looked at afresh, as at the start of an event of its own.
				$run = self::load();
				if ( $run['state'] !== 'running' ) {
					return false;
				}
				$result = self::step_locked( $run, $lock );
				if ( $result !== 'next' ) {
					return $result === 'wait';
				}
				if ( ! self::budget_left( $began, $images ) ) {
					return true;
				}
				$lock = Ratesight_Image_Optimizer::refresh_lock( $lock );
				if ( $lock === '' ) {
					return true;
				}
				clearstatcache();
				gc_collect_cycles(); // The image just finished is not kept in memory for the next one.
			}
		} finally {
			Ratesight_Image_Optimizer::release_lock( $lock );
		}
	}

	/** May this event start another image? */
	private static function budget_left( float $began, int $images ): bool {
		$budget  = apply_filters( 'ratesight_img_existing_event_budget', array( 'seconds' => self::EVENT_SECONDS, 'images' => self::EVENT_IMAGES ) );
		$budget  = is_array( $budget ) ? $budget : array();
		$seconds = min( self::EVENT_SECONDS, max( 0, (int) ( $budget['seconds'] ?? self::EVENT_SECONDS ) ) );
		$most    = min( self::EVENT_IMAGES, max( 1, (int) ( $budget['images'] ?? self::EVENT_IMAGES ) ) );
		$now     = microtime( true );
		if ( $images >= $most || $now - $began >= $seconds ) {
			return false;
		}
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit > 0 ) {
			$request = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : $began; // phpcs:ignore
			if ( $now - min( $request, $began ) > $limit * 2 / 3 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One image, or one thing left over from an earlier step.
	 *
	 * @return string 'next' (stored; the event may go on) | 'wait' (another event later, nothing
	 *                more in this one) | 'end' (no further event)
	 */
	private static function step_locked( array $run, string &$lock ): string {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' ); // Whole files are read below.
		}
		$run['last_step_at'] = self::now();
		$stopping            = self::stop_record() !== null;

		// First: an image a step left in progress.
		if ( $run['pending'] !== null ) {
			if ( self::may_be_at_work( $run['pending'] ) ) {
				return 'wait'; // See STEP_HOLD: everything is left as it is, nothing is stored.
			}
			$outcome = self::resolve_pending( $run, $lock );
			if ( $outcome === 'paused' ) {
				return 'end';
			}
			if ( $outcome === 'retry' ) {
				return 'wait'; // Not this step's image (any more): nothing is stored.
			}
			if ( $outcome === 'done' ) {
				return self::end_step( $run, $stopping || self::stop_record() !== null ) ? 'next' : 'end';
			}
			// 'again': nothing was changed on that image, it is simply on the list again.
		}
		if ( $stopping ) {
			return self::end_step( $run, true ) ? 'next' : 'end';
		}
		if ( $run['pending'] === null ) {
			// Steps that ended before they picked an image are counted; a step that ends in order
			// stores zero again.
			if ( $run['opens'] >= self::ATTEMPTS ) {
				$run['opens'] = 0;
				self::pause( $run, 'unexpected' );
				return 'end';
			}
			$run['opens']++;
			self::save( $run );
			$run['opens'] = 0;
		}

		// Stop conditions, before anything is written to an image.
		$settings = Ratesight_Image_Optimizer::settings();
		if ( ! $settings['enabled'] ) {
			self::pause( $run, 'switch_off' );
			return 'end';
		}
		if ( Ratesight_Image_Optimizer::other_optimizers() !== array() ) {
			self::pause( $run, 'other_optimizer' );
			return 'end';
		}

		for ( $i = 0; $i < self::LOCAL_SKIPS; $i++ ) {
			$ids = Ratesight_Image_Optimizer::candidate_ids( 1, self::off_list() );
			if ( $ids === array() ) {
				$run['state']  = 'done';
				$run['reason'] = null;
				self::save( $run );
				self::unschedule();
				return 'end';
			}
			$before = self::capture( $ids[0] );
			if ( is_string( $before ) ) {
				// Local file checks come first: a missing file is not an address problem.
				self::mark_skipped( $run, $ids[0], $before );
				continue;
			}
			$outcome = self::process( $run, $lock, $ids[0], $before, $settings );
			if ( $outcome === 'paused' ) {
				return 'end';
			}
			if ( $outcome === 'retry' ) {
				return 'wait'; // The lock was lost: another step may own the run now, so nothing is stored.
			}
			if ( $outcome === 'later' ) {
				return self::end_step( $run, self::stop_record() !== null ) ? 'wait' : 'end'; // First in the next event.
			}
			break;
		}
		// A stop asked for while the image was in progress takes effect now.
		return self::end_step( $run, self::stop_record() !== null ) ? 'next' : 'end';
	}

	/** Store the step's result; a requested stop takes effect here, after the image in progress. */
	private static function end_step( array &$run, bool $stopping ): bool {
		if ( $stopping ) {
			$run['state']  = 'idle';
			$run['reason'] = null;
		}
		self::save( $run );
		if ( $stopping ) {
			self::unschedule();
			return false;
		}
		return true;
	}

	/**
	 * Count an image as done or skipped, once: a PNG whose compression is still to come returns,
	 * and was counted then.
	 */
	private static function count_image( array &$run, string $as, int $id ): void {
		if ( $run['counted'] !== $id ) {
			$run[ $as ]++;
		}
		$run['counted'] = Ratesight_Image_Optimizer::png_unfinished( get_post_meta( $id, Ratesight_Image_Optimizer::META_KEY, true ) ) ? $id : 0;
	}

	/** This run leaves the image untouched from now on (until a new run after a finished one). */
	private static function mark_skipped( array &$run, int $id, string $code ): void {
		// The run never leaves the manual tool's failure marker behind: its own marker says why.
		delete_post_meta( $id, Ratesight_Image_Optimizer::ERROR_KEY );
		update_post_meta( $id, self::SKIP_KEY, $code );
		$run['skipped']++;
	}

	/**
	 * What every file of the image looks like right now, read from the files themselves:
	 * uploads-relative path => { role, mime, w, h, bytes, turned }. A string instead is
	 * the reason the image cannot be taken by this run.
	 *
	 * @return array|string
	 */
	private static function capture( int $id ) {
		if ( get_post_meta( $id, Ratesight_Image_Optimizer::JOURNAL_KEY, true ) || get_post_meta( $id, Ratesight_Image_Optimizer::ROLLBACK_KEY, true ) ) {
			return 'manual_tool'; // Its earlier copies belong to the manual tool.
		}
		$record = get_post_meta( $id, Ratesight_Image_Optimizer::META_KEY, true );
		if ( is_array( $record ) && ! empty( $record['backups'] ) ) {
			return 'manual_tool'; // A copy kept when it was uploaded: never this run's to delete.
		}
		$file = (string) get_attached_file( $id );
		if ( $file === '' || ! is_file( $file ) || ! is_writable( $file ) ) {
			return 'missing_file';
		}
		if ( ! Ratesight_Image_Optimizer::is_inside_uploads( $file ) ) {
			return 'outside_uploads';
		}
		$guard = Ratesight_Image_Optimizer::size_guard( $file );
		if ( $guard !== '' ) {
			return $guard;
		}
		$mime     = (string) get_post_mime_type( $id );
		$metadata = wp_get_attachment_metadata( $id );
		$metadata = is_array( $metadata ) ? $metadata : array();
		$before   = array();
		foreach ( Ratesight_Image_Optimizer::attachment_files( $file, $metadata ) as $path => $role ) {
			$relative = Ratesight_Image_Optimizer::uploads_relative( $path );
			if ( $relative === '' || ! Ratesight_Image_Optimizer::is_inside_uploads( $path ) ) {
				continue; // The optimizer leaves such a file alone too.
			}
			if ( Ratesight_Image_Optimizer::size_guard( $path ) === '' && ! self::copy_can_be_kept( $path ) ) {
				// The optimizer refuses to keep a copy it cannot clean, for every image the same way:
				// that is not a full disk, and must not pause the run again and again.
				return 'copy_not_possible';
			}
			clearstatcache( true, $path );
			$info  = @getimagesize( $path ); // phpcs:ignore
			$opens = is_array( $info ) && (int) ( $info[0] ?? 0 ) > 0 && (int) ( $info[1] ?? 0 ) > 0;
			$entry = array( 'role' => $role, 'mime' => $opens ? (string) $info['mime'] : '', 'w' => $opens ? (int) $info[0] : 0, 'h' => $opens ? (int) $info[1] : 0, 'bytes' => (int) filesize( $path ), 'turned' => false );
			if ( $role === 'original_image' ) {
				// WordPress's own pre-scaling original is only cleaned, and may be a type PHP cannot open.
				$before[ $relative ] = $entry;
				continue;
			}
			if ( ! $opens ) {
				return 'unreadable_file';
			}
			$expected = strpos( $role, 'size:' ) === 0 ? (string) ( $metadata['sizes'][ substr( $role, 5 ) ]['mime-type'] ?? $mime ) : $mime;
			if ( $entry['mime'] !== $expected ) {
				return 'type_mismatch'; // The stored type is not what the file holds.
			}
			// A stored rotation: the optimizer turns the pixels, so the sides may swap.
			$entry['turned']     = Ratesight_Image_Optimizer::size_guard( $path ) === '' && Ratesight_Image_Metadata::file_orientation( $path ) > 1;
			$before[ $relative ] = $entry;
		}
		return $before;
	}

	/** Would the optimizer keep a copy of this file? It does for a file whose metadata it can clean, and for BMP. */
	private static function copy_can_be_kept( string $path ): bool {
		$bytes = @file_get_contents( $path ); // phpcs:ignore
		if ( ! is_string( $bytes ) || $bytes === '' ) {
			return false;
		}
		return substr( $bytes, 0, 2 ) === 'BM' || Ratesight_Image_Metadata::rewrite_bytes( $bytes, null, true ) !== null;
	}

	/**
	 * One image: address check, optimize, confirm, delete its earlier copies.
	 *
	 * @return string 'done' | 'paused' | 'retry' | 'again' | 'later' (nothing was changed; it needs a fresh event)
	 */
	private static function process( array &$run, string &$lock, int $id, array $before, array $settings ): string {
		if ( ! self::addresses_answer( self::addresses( $id, $before ) ) ) {
			// Not touched. Several in a row mean the site cannot load its own images at all.
			self::mark_skipped( $run, $id, 'address_check' );
			$run['address_fails'][] = $id;
			if ( count( $run['address_fails'] ) >= self::ADDRESS_FAILS ) {
				foreach ( $run['address_fails'] as $failed ) {
					delete_post_meta( $failed, self::SKIP_KEY ); // Looked at again once the run is resumed.
				}
				$run['skipped']       = max( 0, $run['skipped'] - count( $run['address_fails'] ) );
				$run['address_fails'] = array();
				self::pause( $run, 'address_check_unavailable' );
				return 'paused';
			}
			return 'done';
		}
		$run['address_fails'] = array();

		$tried = ( $run['tries']['id'] ?? 0 ) === $id ? (int) $run['tries']['n'] : 0;
		if ( $tried >= self::ATTEMPTS ) {
			// Picked this often without a result: not again in this run. Its files were never changed.
			$run['tries'] = null;
			self::mark_skipped( $run, $id, 'gave_up' );
			return 'done';
		}
		$run['tries']   = array( 'id' => $id, 'n' => $tried + 1 ); // Stored with the note below, before the work.
		$token          = strtolower( wp_generate_password( 20, false, false ) );
		$run['pending'] = array( 'id' => $id, 'phase' => 'optimizing', 'token' => $token, 'active_at' => time(), 'made' => array(), 'had' => Ratesight_Image_Optimizer::record_mark( get_post_meta( $id, Ratesight_Image_Optimizer::META_KEY, true ) ), 'file' => Ratesight_Image_Optimizer::uploads_relative( (string) get_attached_file( $id ) ), 'before' => $before );
		if ( ! self::save( $run ) ) {
			$run['pending'] = null;
			self::pause( $run, 'unexpected' );
			return 'paused';
		}

		// Asked by the optimizer after every backup and before every file it replaces: the lock is
		// renewed and the activity noted. Once the lock is lost the optimizer stops at once.
		$alive = static function ( string $event, string $backup ) use ( &$run, &$lock ): bool {
			$lock = Ratesight_Image_Optimizer::refresh_lock( $lock );
			if ( $lock === '' ) {
				return false;
			}
			if ( $event === 'backup' ) {
				$run['pending']['made'][] = $backup;
			}
			$run['pending']['active_at'] = time();
			self::save( $run );
			return true;
		};
		$lock = Ratesight_Image_Optimizer::refresh_lock( $lock );
		if ( $lock === '' ) {
			return 'retry';
		}
		$result = Ratesight_Image_Optimizer::optimize_existing( $id, array( 'keep_original' => true, 'originals_stay' => $settings['keep_original'], 'png_cut' => $run['no_png'] === $id ) + $settings, array( 'token' => $token, 'alive' => $alive ) );
		$lock   = $lock === '' ? '' : Ratesight_Image_Optimizer::refresh_lock( $lock );
		if ( $lock === '' || ( $result['status'] ?? '' ) === 'stopped' ) {
			return 'retry'; // No longer this step's image: touch nothing, store nothing.
		}
		$run['tries'] = null; // The optimizer came back: every way on from here stores this.
		if ( ( $result['status'] ?? '' ) === 'later' ) {
			$run['pending'] = null;
			return 'later';
		}
		if ( ( $result['status'] ?? '' ) === 'optimized' ) {
			$run['pending']['phase']   = 'optimized';
			$run['pending']['written'] = self::written( $id, $before );
			if ( ! self::save( $run ) ) {
				self::pause( $run, 'unexpected', $id );
				return 'paused';
			}
			return self::confirm( $run, $lock, false );
		}

		$error = get_post_meta( $id, Ratesight_Image_Optimizer::ERROR_KEY, true );
		$code  = ( $result['status'] ?? '' ) === 'skipped' ? 'not_taken' : (string) ( $result['code'] ?? ( is_array( $error ) ? $error['code'] ?? '' : '' ) );
		if ( $code === 'not_taken' ) {
			// Already optimized, or left to an unfinished run of the manual tool: not this run's.
			$run['pending'] = null;
			self::count_image( $run, 'skipped', $id );
			return 'done';
		}
		if ( in_array( $code, self::RESULT_SKIP, true ) ) {
			$run['pending'] = null;
			self::mark_skipped( $run, $id, $code );
			return 'done';
		}
		if ( in_array( $code, self::RESULT_RESTORE, true ) ) {
			return self::restore_and_pause( $run, $id );
		}
		if ( $code === self::RESULT_BACKUP ) {
			// No copy could be made (a full disk, for one): the image was not touched and is not
			// marked, so one pause does not use up the whole library.
			delete_post_meta( $id, Ratesight_Image_Optimizer::ERROR_KEY );
			$run['pending'] = null;
			self::pause( $run, 'backup_failed' );
			return 'paused';
		}
		// A result this runner does not know: the image stays recorded as in progress.
		self::log( 'unknown optimizer result for #' . $id . ': ' . $code );
		self::pause( $run, 'unexpected', $id );
		return 'paused';
	}

	/** Sizes of the files the step just wrote: uploads-relative path => bytes. */
	private static function written( int $id, array $before ): array {
		$written = array();
		foreach ( array_keys( $before ) as $relative ) {
			$path = Ratesight_Image_Optimizer::uploads_absolute( (string) $relative );
			if ( $path !== '' && is_file( $path ) ) {
				clearstatcache( true, $path );
				$written[ $relative ] = (int) filesize( $path );
			}
		}
		return $written;
	}

	/** Does this journal or record carry the token of the image in progress? */
	private static function is_ours( $entry, array $pending ): bool {
		$token = (string) ( $pending['token'] ?? '' );
		return $token !== '' && is_array( $entry ) && (string) ( $entry['token'] ?? '' ) === $token;
	}

	/**
	 * Is this the record the image already had when the step took it (a PNG optimized before, taken
	 * once more)? It says nothing about the step's own work, or anyone else's since.
	 */
	private static function is_earlier( $record, array $pending ): bool {
		return is_array( $record ) && Ratesight_Image_Optimizer::record_mark( $record ) === (string) ( $pending['had'] ?? '' );
	}

	/** Could the step that noted this image as in progress still be at work on it? See STEP_HOLD. */
	private static function may_be_at_work( array $pending ): bool {
		if ( $pending['phase'] !== 'optimizing' || time() - (int) ( $pending['active_at'] ?? 0 ) >= self::STEP_HOLD ) {
			return false;
		}
		// With its record written the optimizer is finished, whatever the clock says.
		return ! self::is_ours( get_post_meta( (int) $pending['id'], Ratesight_Image_Optimizer::META_KEY, true ), $pending );
	}

	/** The image in progress turned out to be someone else's work: drop it, delete and restore nothing. */
	private static function leave_to_manual_tool( array &$run, int $id ): string {
		$run['pending'] = null;
		update_post_meta( $id, self::SKIP_KEY, 'manual_tool' );
		$run['skipped']++;
		return 'again';
	}

	/**
	 * Finish the image a step left in progress.
	 *
	 * @return string 'done' | 'paused' | 'retry' | 'again' (dropped; go on with the list)
	 */
	private static function resolve_pending( array &$run, string &$lock ): string {
		$id      = (int) $run['pending']['id'];
		$resumes = (int) ( $run['pending']['resumes'] ?? 0 );
		if ( $resumes >= self::ATTEMPTS ) {
			// Taken up this often without a result: its files, journal and copies stay as they
			// are, and the run goes on without it.
			$run['pending'] = null;
			update_post_meta( $id, self::SKIP_KEY, 'gave_up' );
			$run['skipped']++;
			return 'again';
		}
		$run['pending']['resumes'] = $resumes + 1;
		self::save( $run );
		$run['pending']['resumes'] = 0; // What a step that ends in order stores.
		$pending                   = $run['pending'];
		if ( $pending['phase'] === 'confirmed' ) {
			// Confirmed before: only finish deleting. Never confirm again, never restore.
			self::delete_confirmed( $run );
			return 'done';
		}
		if ( (string) get_post_mime_type( $id ) === '' ) {
			$run['pending'] = null; // The image was deleted on the site in the meantime.
			return 'again';
		}
		$record  = get_post_meta( $id, Ratesight_Image_Optimizer::META_KEY, true );
		$journal = get_post_meta( $id, Ratesight_Image_Optimizer::JOURNAL_KEY, true );
		if ( $pending['phase'] === 'optimizing' ) {
			if ( self::is_ours( $record, $pending ) ) {
				// This step's optimizer finished; only the note that it had was not written. A step
				// that is somehow still at work finds the lock gone and stops without deleting.
				$run['pending']['phase'] = 'optimized';
				return self::confirm( $run, $lock, true );
			}
			if ( self::is_ours( $journal, $pending ) ) {
				return self::restore_and_pause( $run, $id ); // Stopped half-way: put the image back.
			}
			if ( ( is_array( $record ) && ! self::is_earlier( $record, $pending ) ) || is_array( $journal ) ) {
				return self::leave_to_manual_tool( $run, $id ); // Taken by the manual tool since.
			}
			// Stopped before any file was changed: remove the backups that step made and noted.
			Ratesight_Image_Optimizer::remove_unused_backups( $id, is_array( $pending['made'] ?? null ) ? $pending['made'] : array(), (string) ( $pending['had'] ?? '' ) );
			$run['pending'] = null;
			return 'again';
		}
		if ( ! self::is_ours( $record, $pending ) ) {
			// Rolled back, or optimized again, with the manual tool since.
			return is_array( $record ) || is_array( $journal ) ? self::leave_to_manual_tool( $run, $id ) : self::drop_pending( $run );
		}
		return self::confirm( $run, $lock, true );
	}

	private static function drop_pending( array &$run ): string {
		$run['pending'] = null;
		return 'again';
	}

	/**
	 * Check the optimized image; delete its earlier copies only when everything passes.
	 *
	 * @param bool $resumed The image was optimized by an earlier request.
	 * @return string 'done' | 'paused' | 'retry'
	 */
	private static function confirm( array &$run, string &$lock, bool $resumed ): string {
		$pending = $run['pending'];
		$id      = (int) $pending['id'];
		$before  = is_array( $pending['before'] ?? null ) ? $pending['before'] : array();
		$record  = get_post_meta( $id, Ratesight_Image_Optimizer::META_KEY, true );
		$backups = self::is_ours( $record, $pending ) && ( $record['mode'] ?? '' ) === 'in_place' && is_array( $record['backups'] ?? null ) ? $record['backups'] : array();
		if ( $backups === array() ) {
			// Nothing of this step's to delete or to restore from.
			$run['pending'] = null;
			self::pause( $run, 'unexpected', $id );
			return 'paused';
		}
		if ( self::changed_on_site( $id, $pending ) ) {
			return self::keep_owner_file( $run, $id );
		}

		$problem = self::check_files( $before, $record, $backups );
		if ( $problem !== '' ) {
			self::log( '#' . $id . ' did not pass: ' . $problem );
			return self::restore_and_pause( $run, $id );
		}

		// The address requests can take a while: hold the lock across them, and stop without
		// deleting anything when it was lost.
		$lock = Ratesight_Image_Optimizer::refresh_lock( $lock );
		if ( $lock === '' ) {
			return 'retry';
		}
		$served = self::addresses_after( self::addresses( $id, $before ), $before, $lock, microtime( true ) + self::ADDRESS_SECONDS );
		$lock   = Ratesight_Image_Optimizer::refresh_lock( $lock );
		if ( $lock === '' ) {
			return 'retry';
		}
		if ( $served === 'stale' ) {
			// A cache still serves the earlier file while the file on disk is right. Nothing is
			// deleted; resuming checks again.
			self::pause( $run, 'cache_stale', $id );
			return 'paused';
		}
		if ( $served !== 'ok' ) {
			self::log( '#' . $id . ' did not pass: its address (' . $served . ')' );
			return self::restore_and_pause( $run, $id );
		}

		if ( Ratesight_Image_Optimizer::needs_backups( $record ) ) {
			// Colors were taken out of a PNG: the copies are the owner's way back, and stay.
			delete_post_meta( $id, Ratesight_Image_Optimizer::JOURNAL_KEY ); // Left only when the step ended right after the record.
			$run['pending'] = null;
			self::count_image( $run, 'done', $id );
			return 'done';
		}

		// Confirmed. This is stored, and read back, before the first earlier copy is deleted.
		$run['pending'] = array( 'id' => $id, 'phase' => 'confirmed', 'token' => (string) $pending['token'], 'backups' => $backups );
		$saved          = self::save( $run );
		$stored         = self::load()['pending'];
		if ( ! $saved || ! is_array( $stored ) || $stored['phase'] !== 'confirmed' || (int) $stored['id'] !== $id ) {
			$run['pending'] = $pending;
			self::pause( $run, 'unexpected', $id );
			return 'paused';
		}
		self::delete_confirmed( $run );
		return 'done';
	}

	/**
	 * THE one place earlier copies of a checked image are deleted: only for the image stored as
	 * confirmed, only the copies its own step made, and only while the image's record is still
	 * that step's.
	 */
	private static function delete_confirmed( array &$run ): void {
		$pending = $run['pending'];
		if ( ! is_array( $pending ) || ( $pending['phase'] ?? '' ) !== 'confirmed' ) {
			return;
		}
		$deleted        = Ratesight_Image_Optimizer::discard_backups( (int) $pending['id'], is_array( $pending['backups'] ?? null ) ? $pending['backups'] : array(), (string) ( $pending['token'] ?? '' ) );
		$run['pending'] = null;
		if ( $deleted ) {
			self::count_image( $run, 'done', (int) $pending['id'] );
		}
	}

	/** Someone changed the image since the step wrote it: never restore over their file. The copies are kept. */
	private static function keep_owner_file( array &$run, int $id ): string {
		$run['pending'] = null;
		self::mark_skipped( $run, $id, 'changed_on_site' );
		self::pause( $run, 'check_failed', $id );
		return 'paused';
	}

	/**
	 * Put the image back from the copies this step made, and pause. Never over a file that was
	 * changed on the site since, and never from copies that are not this step's. An image whose
	 * step ended while a PNG was being compressed does not pause the run: put back, it is taken
	 * again without that part.
	 *
	 * @return string 'paused' | 'again'
	 */
	private static function restore_and_pause( array &$run, int $id ): string {
		$pending = $run['pending'];
		$record  = get_post_meta( $id, Ratesight_Image_Optimizer::META_KEY, true );
		$journal = get_post_meta( $id, Ratesight_Image_Optimizer::JOURNAL_KEY, true );
		$source  = is_array( $record ) && ! self::is_earlier( $record, $pending ) ? $record : $journal;
		if ( is_array( $source ) && ! self::is_ours( $source, $pending ) ) {
			return self::leave_to_manual_tool( $run, $id );
		}
		if ( is_array( $source ) && self::changed_on_site( $id, $pending ) ) {
			return self::keep_owner_file( $run, $id );
		}
		if ( ! is_array( $source ) ) {
			// No file was changed; only the backups this step made and noted are left over.
			Ratesight_Image_Optimizer::remove_unused_backups( $id, is_array( $pending['made'] ?? null ) ? $pending['made'] : array(), (string) ( $pending['had'] ?? '' ) );
		}
		$backups  = is_array( $source ) && is_array( $source['backups'] ?? null ) ? $source['backups'] : array();
		$restored = Ratesight_Image_Optimizer::rollback( $id );
		if ( ( $restored['status'] ?? '' ) === 'failed' ) {
			if ( Ratesight_Image_Optimizer::backups_present( $backups ) ) {
				self::pause( $run, 'restore_failed', $id ); // Still recorded as in progress: resuming tries again.
				return 'paused';
			}
			// A copy is gone, so trying again can never work: say so once, then leave this image.
			$run['pending'] = null;
			self::mark_skipped( $run, $id, 'restore_failed' );
			self::pause( $run, 'restore_failed', $id );
			return 'paused';
		}
		$run['pending'] = null;
		if ( is_array( $source ) && ! empty( $source['png'] ) ) {
			$run['no_png'] = $id; // Ended in the middle of the PNG step: taken again, without that step.
			return 'again';
		}
		self::mark_skipped( $run, $id, 'check_failed' ); // Not tried again by this run.
		self::pause( $run, 'check_failed', $id );
		return 'paused';
	}

	/**
	 * Is the image's file path different now, or the size of a file other than what this step
	 * left there? Compared with the sizes the step noted after writing; when it ended before that,
	 * with the optimizer's own metadata (record) or, half-way, with the files it had not reached.
	 */
	private static function changed_on_site( int $id, array $pending ): bool {
		$file = (string) get_attached_file( $id );
		if ( Ratesight_Image_Optimizer::uploads_relative( $file ) !== (string) ( $pending['file'] ?? '' ) ) {
			return true;
		}
		$expected = $pending['written'] ?? null;
		if ( ! is_array( $expected ) ) {
			$expected = array();
			$journal  = get_post_meta( $id, Ratesight_Image_Optimizer::JOURNAL_KEY, true );
			$record   = get_post_meta( $id, Ratesight_Image_Optimizer::META_KEY, true );
			if ( is_array( $record ) && ! self::is_earlier( $record, $pending ) ) {
				$metadata = wp_get_attachment_metadata( $id );
				$metadata = is_array( $metadata ) ? $metadata : array();
				if ( isset( $metadata['filesize'] ) ) {
					$expected[ (string) $pending['file'] ] = (int) $metadata['filesize'];
				}
				foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
					if ( ! empty( $size['file'] ) && isset( $size['filesize'] ) ) {
						$expected[ Ratesight_Image_Optimizer::uploads_relative( trailingslashit( dirname( $file ) ) . wp_basename( $size['file'] ) ) ] = (int) $size['filesize'];
					}
				}
			} elseif ( is_array( $journal ) ) {
				// Half-way: the files the optimizer had not reached must be as they were before the step.
				$reached = array_merge( (array) ( $journal['done'] ?? array() ), array( (string) ( $journal['current'] ?? '' ) ) );
				foreach ( array_keys( (array) ( $journal['backups'] ?? array() ) ) as $relative ) {
					if ( ! in_array( $relative, $reached, true ) && isset( $pending['before'][ $relative ]['bytes'] ) ) {
						$expected[ $relative ] = (int) $pending['before'][ $relative ]['bytes'];
					}
				}
			}
		}
		foreach ( $expected as $relative => $bytes ) {
			$path = Ratesight_Image_Optimizer::uploads_absolute( (string) $relative );
			if ( $path === '' ) {
				continue;
			}
			clearstatcache( true, $path );
			if ( ! is_file( $path ) || (int) filesize( $path ) !== (int) $bytes ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every file the step replaced, compared with what was captured just before the step.
	 *
	 * @return string '' when all pass, else what failed (for the log).
	 */
	private static function check_files( array $before, array $record, array $backups ): string {
		$notes = is_array( $record['notes'] ?? null ) ? $record['notes'] : array();
		$edge  = (int) ( $record['max_edge'] ?? 0 );
		foreach ( array_keys( $backups ) as $relative ) {
			$was  = $before[ $relative ] ?? null;
			$path = Ratesight_Image_Optimizer::uploads_absolute( (string) $relative );
			if ( ! is_array( $was ) || $path === '' ) {
				return 'a file that was not seen before the step';
			}
			clearstatcache( true, $path );
			if ( ! is_file( $path ) || (int) filesize( $path ) < 1 ) {
				return 'a missing or empty file';
			}
			$role = (string) $was['role'];
			if ( $was['mime'] === '' ) {
				continue; // Could not be opened before either (only WordPress's kept original).
			}
			$info = @getimagesize( $path ); // phpcs:ignore
			if ( ! is_array( $info ) || (int) ( $info[0] ?? 0 ) < 1 || (int) ( $info[1] ?? 0 ) < 1 ) {
				return 'a file that does not open as an image';
			}
			if ( (string) $info['mime'] !== $was['mime'] ) {
				return 'a changed type';
			}
			$w = (int) $info[0];
			$h = (int) $info[1];
			if ( ! self::same_shape( (int) $was['w'], (int) $was['h'], $w, $h ) && ! ( $was['turned'] && self::same_shape( (int) $was['h'], (int) $was['w'], $w, $h ) ) ) {
				return 'changed proportions';
			}
			// Only a full size the optimizer says it resized has to be within the limit.
			if ( $role === 'full' && ! empty( $record['resized'] ) && $edge > 0 && max( $w, $h ) > $edge ) {
				return 'a long edge over the limit';
			}
			// The location is required only where the optimizer says it wrote the metadata.
			if ( ! empty( $record['gps'] ) && in_array( $was['mime'], Ratesight_Image_Metadata::CLEANABLE, true )
				&& ! preg_grep( '/^' . preg_quote( $role, '/' ) . ':metadata_/', $notes ) && ! self::has_location( $path ) ) {
				return 'a missing location';
			}
		}
		return '';
	}

	/** Same proportions, within one pixel per side. */
	private static function same_shape( int $bw, int $bh, int $w, int $h ): bool {
		if ( $bw < 1 || $bh < 1 ) {
			return false;
		}
		return abs( $h - $bh * $w / $bw ) <= 1 || abs( $w - $bw * $h / $bh ) <= 1;
	}

	private static function has_location( string $path ): bool {
		if ( Ratesight_Image_Optimizer::size_guard( $path ) !== '' ) {
			return true; // Cannot be read whole safely here; the optimizer wrote it while it could.
		}
		$bytes = @file_get_contents( $path ); // phpcs:ignore
		return is_string( $bytes ) && strpos( $bytes, 'exif:GPSLatitude=' ) !== false;
	}

	// -------------------------------------------------------------------------
	// The address check (the site requests its own image addresses)
	// -------------------------------------------------------------------------

	/** The full-size address and one generated size: list of { url, relative }. */
	private static function addresses( int $id, array $before ): array {
		$url = (string) wp_get_attachment_url( $id );
		if ( $url === '' ) {
			return array();
		}
		$full = null;
		$size = null;
		foreach ( $before as $relative => $was ) {
			if ( $was['role'] === 'full' ) {
				$full = (string) $relative;
			} elseif ( $size === null && strpos( (string) $was['role'], 'size:' ) === 0 ) {
				$size = (string) $relative;
			}
		}
		if ( $full === null ) {
			return array();
		}
		$list = array( array( 'url' => $url, 'relative' => $full ) );
		if ( $size !== null ) {
			$list[] = array( 'url' => substr( $url, 0, (int) strrpos( $url, '/' ) + 1 ) . wp_basename( $size ), 'relative' => $size );
		}
		return $list;
	}

	/**
	 * Request one address: answered with 200 and an image type? Width and height are those of the
	 * bytes that came back (0 when they do not open as an image).
	 *
	 * @return array { ok: bool, w: int, h: int, code: int (0 = no answer), type: string, body: string }
	 */
	public static function fetch( string $url ): array {
		$none     = array( 'ok' => false, 'w' => 0, 'h' => 0, 'code' => 0, 'type' => '', 'body' => '' );
		$response = wp_remote_get( $url, array(
			'timeout'             => self::ADDRESS_TIMEOUT,
			'redirection'         => 2,
			'limit_response_size' => self::ADDRESS_BYTES,
			'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ),
			'headers'             => array( 'Cache-Control' => 'no-cache' ),
		) );
		if ( is_wp_error( $response ) ) {
			return $none;
		}
		$none['code'] = (int) wp_remote_retrieve_response_code( $response );
		if ( $none['code'] !== 200 ) {
			return $none;
		}
		$type = wp_remote_retrieve_header( $response, 'content-type' );
		$type = is_array( $type ) ? (string) reset( $type ) : (string) $type;
		if ( stripos( $type, 'image/' ) !== 0 ) {
			return array( 'type' => $type ) + $none;
		}
		$body = (string) wp_remote_retrieve_body( $response );
		$info = @getimagesizefromstring( $body ); // phpcs:ignore
		$open = is_array( $info ) && (int) ( $info[0] ?? 0 ) > 0 && (int) ( $info[1] ?? 0 ) > 0;
		return array( 'ok' => true, 'w' => $open ? (int) $info[0] : 0, 'h' => $open ? (int) $info[1] : 0, 'code' => 200, 'type' => $type, 'body' => $body );
	}

	/** Before the step: every address answers with an image. */
	private static function addresses_answer( array $addresses ): bool {
		if ( $addresses === array() ) {
			return false;
		}
		foreach ( $addresses as $address ) {
			if ( ! self::fetch( $address['url'] )['ok'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * After the step, past caches: each address must return an image with the dimensions of the
	 * file on disk. The earlier dimensions instead mean a cache still holds the earlier file. An
	 * address without a usable answer is asked again (see ADDRESS_TRIES); other dimensions are an
	 * answer, and final. The lock is renewed before every repeated request; once it is lost
	 * nothing more is asked, and $lock is '' for the caller.
	 *
	 * @param float $until No request is repeated after this time (microtime).
	 * @return string 'ok' | 'stale' | anything else: what failed (for the log)
	 */
	private static function addresses_after( array $addresses, array $before, string &$lock, float $until ): string {
		if ( $addresses === array() ) {
			return 'no address';
		}
		$stale = false;
		foreach ( $addresses as $address ) {
			$path = Ratesight_Image_Optimizer::uploads_absolute( $address['relative'] );
			$disk = $path !== '' ? @getimagesize( $path ) : false; // phpcs:ignore
			if ( ! is_array( $disk ) ) {
				return 'the file on disk does not open';
			}
			for ( $try = 1; ; $try++ ) {
				$got     = self::fetch( add_query_arg( 'rs-check', strtolower( wp_generate_password( 10, false, false ) ), $address['url'] ) );
				$problem = self::no_image( $got );
				if ( $problem === '' ) {
					break;
				}
				if ( $try >= self::ADDRESS_TRIES || microtime( true ) + self::ADDRESS_PAUSE >= $until ) {
					return $problem . ', try ' . $try . ' of ' . self::ADDRESS_TRIES;
				}
				sleep( self::ADDRESS_PAUSE );
				$lock = Ratesight_Image_Optimizer::refresh_lock( $lock );
				if ( $lock === '' ) {
					return 'lock lost';
				}
			}
			if ( $got['w'] === (int) $disk[0] && $got['h'] === (int) $disk[1] ) {
				continue;
			}
			$was = $before[ $address['relative'] ] ?? array();
			if ( $got['w'] === (int) ( $was['w'] ?? 0 ) && $got['h'] === (int) ( $was['h'] ?? 0 ) ) {
				$stale = true;
				continue;
			}
			return 'other dimensions';
		}
		return $stale ? 'stale' : 'ok';
	}

	/** Why an answer of fetch() is not an image that opens; '' when it is one. */
	private static function no_image( array $got ): string {
		if ( $got['code'] === 0 ) {
			return 'no answer';
		}
		if ( $got['code'] !== 200 ) {
			return 'status ' . $got['code'];
		}
		if ( ! $got['ok'] ) {
			return 'not an image';
		}
		return $got['w'] < 1 ? 'an image that does not open' : '';
	}

	/** At start: one request for an image whose file exists. True when there is nothing to ask for. */
	private static function probe(): bool {
		foreach ( Ratesight_Image_Optimizer::candidate_ids( 5, self::off_list() ) as $id ) {
			$file = (string) get_attached_file( $id );
			$url  = (string) wp_get_attachment_url( $id );
			if ( $file !== '' && is_file( $file ) && $url !== '' ) {
				return self::fetch( $url )['ok'];
			}
		}
		return true;
	}

	// -------------------------------------------------------------------------
	// Images tab (site owner)
	// -------------------------------------------------------------------------

	/**
	 * The one line the Images tab shows, or null when no run was ever started or stopped here:
	 * array( text: string, action: 'stop' | 'allow' | '' ).
	 */
	public static function admin_line(): ?array {
		$run   = self::load();
		$stop  = self::stop_record();
		$owner = $stop !== null && $stop['by'] === 'site';
		if ( $run['started_at'] === null && ! $owner ) {
			return null;
		}
		$kept  = ' It stays stopped until you allow it again.';
		$since = $owner && strtotime( (string) $stop['at'] ) ? ' on ' . ( function_exists( 'wp_date' ) ? (string) wp_date( 'F j, Y', strtotime( (string) $stop['at'] ) ) : gmdate( 'F j, Y', strtotime( (string) $stop['at'] ) ) ) : '';
		if ( $run['state'] === 'running' ) {
			if ( $stop !== null ) {
				return array( 'text' => 'Optimizing existing photos stops after the photo in progress.', 'action' => '' );
			}
			return array( 'text' => 'Existing photos are being optimized one at a time: ' . $run['done'] . ' done. The earlier copy of each photo is deleted once the new one has been checked.' . ( Ratesight_Image_Optimizer::png_on( Ratesight_Image_Optimizer::settings() ) ? ' Copies of PNG photos with fewer colors are kept.' : '' ), 'action' => 'stop' );
		}
		if ( $run['state'] === 'paused' ) {
			$words = array(
				'switch_off'                => 'image optimization is switched off',
				'other_optimizer'           => 'another image optimizer is active',
				'address_check_unavailable' => 'this site could not load its own photos to check them',
				'check_failed'              => 'a photo did not pass its check',
				'restore_failed'            => 'a photo could not be put back, so its earlier copy is kept',
				'backup_failed'             => 'a copy of a photo could not be saved (the disk may be full)',
				'cache_stale'               => 'the site still shows the earlier version of a photo',
				'unexpected'                => 'something unexpected happened',
			);
			return array( 'text' => 'Optimizing existing photos is paused: ' . ( $words[ (string) $run['reason'] ] ?? $words['unexpected'] ) . '. ' . $run['done'] . ' done.' . ( $owner ? ' Stopped here' . $since . '.' . $kept : '' ), 'action' => $owner ? 'allow' : 'stop' );
		}
		if ( $owner ) {
			return array( 'text' => 'Optimizing existing photos was stopped here' . $since . '.' . $kept, 'action' => 'allow' );
		}
		if ( $run['state'] === 'done' ) {
			return array( 'text' => 'Existing photos are optimized: ' . $run['done'] . ' done, ' . $run['skipped'] . ' left as they were.', 'action' => '' );
		}
		return array( 'text' => 'Optimizing existing photos is stopped: ' . $run['done'] . ' done.', 'action' => '' );
	}

	private static function guard(): void {
		check_ajax_referer( Ratesight_Image_Optimizer::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
		}
	}

	/** Stop on the site: an owner stop. */
	public static function ajax_stop(): void {
		self::guard();
		self::stop( 'site' );
		wp_send_json_success( self::admin_line() ?? array( 'text' => 'Stopped.', 'action' => '' ) );
	}

	public static function ajax_allow(): void {
		self::guard();
		self::allow();
		wp_send_json_success( self::admin_line() ?? array( 'text' => 'Allowed again.', 'action' => '' ) );
	}
}
