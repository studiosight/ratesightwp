<?php
/**
 * Create guard: leaves a reason on the Activity Log row when POST /create-page dies.
 *
 * POST /create-page writes a pending Activity Log row before it creates the post. If the
 * request then dies (PHP fatal error, memory limit, time limit, exit) that row used to stay
 * "pending" for ever with no note. The guard registers one shutdown function right after the
 * pending row is written; when the handler finishes normally it is disarmed and does nothing.
 * If the request ends while it is still armed, the row is marked failed with a short note:
 * the PHP error type, the file name (never the full path) and line, a plain "memory limit
 * reached" / "time limit reached" when the error says so, and the memory and time settings.
 *
 * The note never contains the error message text itself, the request body, headers,
 * signatures or secrets. The shutdown function can never throw.
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Create_Guard {

	const NOTE_MAX     = 480;
	const RESERVE_SIZE = 65536;
	const DEFAULT_STEP = 'creating the post';

	/** Error types that end the request. */
	const FATAL_TYPES = array(
		E_ERROR             => 'Fatal error',
		E_PARSE             => 'Parse error',
		E_CORE_ERROR        => 'Core error',
		E_COMPILE_ERROR     => 'Compile error',
		E_USER_ERROR        => 'User error',
		E_RECOVERABLE_ERROR => 'Recoverable error',
	);

	/** @var callable|null Test seam: returns what error_get_last() would. */
	private static $error_source = null;

	private int $log_id;
	private int $post_id = 0;
	private bool $armed  = true;
	private string $step = self::DEFAULT_STEP;
	private float $started;
	/** @var string|null Memory given back before the shutdown work, so it can run after an out-of-memory fatal. */
	private ?string $reserve;

	/**
	 * Arm a guard for a pending Activity Log row. Registers one shutdown function.
	 */
	public static function arm( int $log_id ): self {
		return new self( $log_id, true );
	}

	/**
	 * @param bool $register False only in tests that call on_shutdown() by hand.
	 */
	public function __construct( int $log_id, bool $register = true ) {
		$this->log_id  = $log_id;
		$this->started = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		$this->reserve = str_repeat( ' ', self::RESERVE_SIZE );
		if ( $register ) {
			register_shutdown_function( array( $this, 'on_shutdown' ) );
		}
	}

	/** Test seam: replace error_get_last() with a callable (null restores it). */
	public static function set_error_source( ?callable $source ): void {
		self::$error_source = $source;
	}

	public function set_post_id( int $post_id ): void {
		$this->post_id = $post_id;
	}

	/** Plain words for the step now running, e.g. "saving SEO, layout and title settings". */
	public function set_step( string $step ): void {
		$this->step = $step;
	}

	/** The synchronous handler has finished with this row; the shutdown function does nothing. */
	public function disarm(): void {
		$this->armed   = false;
		$this->reserve = null;
	}

	public function is_armed(): bool {
		return $this->armed;
	}

	/**
	 * Shutdown function. Marks the row failed with a reason when the guard is still armed.
	 */
	public function on_shutdown(): void {
		try {
			$this->reserve = null;
			if ( ! $this->armed ) {
				return;
			}
			$this->armed = false;
			if ( $this->log_id <= 0 ) {
				return;
			}
			$error = null !== self::$error_source ? call_user_func( self::$error_source ) : error_get_last();
			$note  = $this->build_note( is_array( $error ) ? $error : null );
			// A few seconds for the one database write after a time-limit fatal (read after the note,
			// because set_time_limit() changes the max_execution_time the note reports).
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 10 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			Ratesight_Logger::log_update( $this->log_id, $this->post_id, Ratesight_Logger::STATUS_FAILED, $note );
		} catch ( \Throwable $e ) {
			unset( $e ); // Never let the shutdown function throw.
		}
	}

	/**
	 * Build the note. Public for tests.
	 *
	 * @param array|null $error Shape of error_get_last(): type, message, file, line.
	 */
	public function build_note( ?array $error ): string {
		$type   = isset( $error['type'] ) ? (int) $error['type'] : 0;
		$fatal  = isset( self::FATAL_TYPES[ $type ] );
		$where  = $this->post_id > 0 ? ' (post ' . $this->post_id . ' was created)' : '';
		$step   = $this->step;

		if ( $fatal ) {
			$file = isset( $error['file'] ) ? basename( str_replace( '\\', '/', (string) $error['file'] ) ) : '';
			$line = isset( $error['line'] ) ? (int) $error['line'] : 0;
			$note = 'Died while ' . $step . $where . ': ' . self::FATAL_TYPES[ $type ];
			if ( $file !== '' ) {
				$note .= ' in ' . $file . ':' . $line;
			}
			$note .= '.';
			$cause = self::classify( (string) ( $error['message'] ?? '' ) );
		} else {
			$note  = 'Request ended before the post was finished, while ' . $step . $where . '.';
			$cause = '';
		}

		$elapsed  = max( 0.0, microtime( true ) - $this->started );
		$time_lim = (int) ini_get( 'max_execution_time' );
		if ( $cause === '' && $time_lim > 0 && $elapsed >= $time_lim ) {
			$cause = 'time limit probably reached';
		}
		if ( $cause !== '' ) {
			$note .= ' ' . ucfirst( $cause ) . '.';
		}
		$note .= ' memory_limit ' . self::clean_setting( (string) ini_get( 'memory_limit' ) )
			. ', peak ' . round( memory_get_peak_usage( true ) / 1048576, 1 ) . ' MB;'
			. ' max_execution_time ' . ( $time_lim > 0 ? $time_lim . ' s' : 'none' )
			. ', elapsed ' . round( $elapsed, 1 ) . ' s.';

		return self::truncate( $note, self::NOTE_MAX );
	}

	/** Plain classification from the error text; the text itself is never stored. */
	public static function classify( string $message ): string {
		if ( stripos( $message, 'Allowed memory size' ) !== false || stripos( $message, 'Out of memory' ) !== false ) {
			return 'memory limit reached';
		}
		if ( stripos( $message, 'Maximum execution time' ) !== false ) {
			return 'time limit reached';
		}
		return '';
	}

	/**
	 * Short, path-free text for a caught Throwable: class name and message, absolute
	 * paths reduced to their file names, truncated.
	 */
	public static function describe_throwable( \Throwable $e, int $max = 200 ): string {
		$message = preg_replace( '#(?:[A-Za-z]:)?[\\\\/][^\s:\'"]*[\\\\/]([^\\\\/\s:\'"]+)#', '$1', (string) $e->getMessage() );
		$message = trim( preg_replace( '/\s+/', ' ', (string) $message ) );
		return get_class( $e ) . ( $message !== '' ? ': ' . self::truncate( $message, $max ) : '' );
	}

	public static function truncate( string $text, int $max ): string {
		if ( strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = function_exists( 'mb_strcut' ) ? mb_strcut( $text, 0, $max - 3, 'UTF-8' ) : substr( $text, 0, $max - 3 );
		return $cut . '...';
	}

	private static function clean_setting( string $value ): string {
		$value = preg_replace( '/[^0-9A-Za-z\-]/', '', $value );
		return $value === '' ? 'unknown' : $value;
	}
}
