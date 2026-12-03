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
 * Since Unreleased the note also says where the request ended:
 *  - step breadcrumbs: the last step that finished and the step in progress, each with the
 *    elapsed milliseconds and memory;
 *  - for an end with no PHP fatal error: the response code, whether headers were sent, the
 *    number of open output buffers, the connection state, and, when wp_die() ran while the
 *    guard was armed, the top three callers (function names and file name:line only);
 *  - the callbacks (names and plugin folder only, WordPress core left out) hooked on the
 *    actions and filters the create runs through.
 *
 * A killed worker (SIGKILL, OOM killer, host watchdog) never runs shutdown functions, so the
 * breadcrumbs are also written to the pending row itself at each step boundary (one small
 * UPDATE of the notes column only, conditional on the row still holding our last breadcrumb
 * and still being pending). After a kill the row therefore stays "pending" with
 * "In progress (not finished): last step finished: X ...; in progress: Y ...". When the
 * handler finishes normally, disarm() puts the notes column back to NULL with the same
 * conditional UPDATE (a no-op when the handler already wrote its own notes), so a successful
 * row ends byte-identical to before. The shutdown note replaces the breadcrumb text.
 *
 * Since Unreleased the guard also knows the user the insert runs as (Ratesight_Publish_Identity):
 * the died note says "Created as user <login or ID> (role <slug>)." (or "Created as no user
 * (<reason>).", set by the handler on every create path, signed, trusted-publisher and plain
 * unsigned) and, if the request ends inside the insert (exit/die skip finally blocks), the
 * shutdown function puts the previous current user back, only while the current user is
 * still the acting user. A successful signed create whose handler wrote no notes of its own
 * ends with the identity sentence as its note (set_final_note()), written by disarm() with
 * the same conditional UPDATE instead of NULL.
 *
 * Notes never contain error message text, the request body, headers, signatures, secrets,
 * call arguments or paths beyond a file name / plugin folder name. Every diagnostic is
 * wrapped so it can never break the request or the shutdown function.
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Create_Guard {

	const NOTE_MAX        = 900;
	const HOOKS_MAX       = 480;
	const HOOKS_ENTRIES   = 8;
	const RESERVE_SIZE    = 65536;
	const DEFAULT_STEP    = 'creating the post';
	const FIRST_DONE      = 'request checked and Activity Log row written';
	const PROGRESS_PREFIX = 'In progress (not finished): ';

	/** Error types that end the request. */
	const FATAL_TYPES = array(
		E_ERROR             => 'Fatal error',
		E_PARSE             => 'Parse error',
		E_CORE_ERROR        => 'Core error',
		E_COMPILE_ERROR     => 'Compile error',
		E_USER_ERROR        => 'User error',
		E_RECOVERABLE_ERROR => 'Recoverable error',
	);

	/** wp_die() picks one of these handlers depending on the request type. */
	const WP_DIE_FILTERS = array( 'wp_die_handler', 'wp_die_ajax_handler', 'wp_die_json_handler', 'wp_die_jsonp_handler', 'wp_die_xml_handler', 'wp_die_xmlrpc_handler' );

	/** Hooks the create runs through; "%s" is the post type. */
	const WATCHED_HOOKS = array( 'wp_insert_post_data', 'transition_post_status', 'save_post_%s', 'save_post', 'wp_insert_post', 'wp_after_insert_post', 'added_post_meta', 'updated_post_meta', 'set_object_terms', 'schedule_event' );

	/** @var callable|null Test seam: returns what error_get_last() would. */
	private static $error_source = null;

	private int $log_id;
	private int $post_id = 0;
	private bool $armed  = true;
	private string $step = self::DEFAULT_STEP;
	private float $started;
	/** @var string|null Memory given back before the shutdown work, so it can run after an out-of-memory fatal. */
	private ?string $reserve;

	/** @var array{0:string,1:int,2:float}|null Last finished step: name, elapsed ms, MB. */
	private ?array $done = null;
	/** @var array{0:string,1:int,2:float}|null Step in progress: name, elapsed ms at start, MB. */
	private ?array $current = null;
	/** Notes text this guard last wrote to the row (null = the row's notes were not touched). */
	private ?string $persisted = null;
	private bool $persist_ok   = true;
	private bool $handler_end  = false;
	private string $post_type  = '';
	/** @var string[]|null Callers recorded when wp_die() ran while armed. */
	private ?array $wp_die = null;
	/** @var array<string, callable> wp_die handler filters this guard added. */
	private array $die_filters = array();
	/** User the insert runs as (Ratesight_Publish_Identity), 0 = none. */
	private int $acting_id = 0;
	/** "Created as user <login or ID>." for the died note; '' = no identity was used. */
	private string $acting_label = '';
	/** Current user to put back at shutdown if the request ended inside the identity window; null = nothing to restore. */
	private ?int $restore_user = null;
	/** Notes disarm() writes instead of NULL when the row still holds only our breadcrumb (or nothing); null = clear. */
	private ?string $final_note = null;

	/**
	 * Arm a guard for a pending Activity Log row. Registers one shutdown function and,
	 * while armed, watches wp_die().
	 */
	public static function arm( int $log_id ): self {
		$guard = new self( $log_id, true );
		$guard->watch_wp_die();
		return $guard;
	}

	/**
	 * @param bool $register False only in tests that call on_shutdown() by hand.
	 */
	public function __construct( int $log_id, bool $register = true ) {
		$this->log_id  = $log_id;
		$this->started = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		$this->reserve = str_repeat( ' ', self::RESERVE_SIZE );
		$this->done    = $this->mark( self::FIRST_DONE );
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

	public function set_post_type( string $post_type ): void {
		$this->post_type = preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $post_type ) );
	}

	/** Plain words for the step now running, e.g. "saving SEO, layout and title settings". */
	public function set_step( string $step ): void {
		$this->step = $step;
	}

	/**
	 * A new step starts: the one in progress becomes the last finished step, the new one is
	 * in progress (also used as the "while ..." words of a died note), and the breadcrumb is
	 * written to the pending row so it survives a killed worker.
	 */
	public function begin( string $step ): void {
		try {
			if ( ! $this->armed ) {
				return;
			}
			if ( null !== $this->current ) {
				$this->done = $this->mark( $this->current[0] );
			}
			$this->current = $this->mark( $step );
			$this->step    = $step;
			$this->persist();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/** Breadcrumb text: "last step finished: X at N ms (M MB); in progress: Y since N ms (M MB)". */
	public function breadcrumbs(): string {
		$parts = array();
		if ( null !== $this->done ) {
			$parts[] = 'last step finished: ' . $this->done[0] . ' at ' . $this->done[1] . ' ms (' . $this->done[2] . ' MB)';
		}
		if ( null !== $this->current ) {
			$parts[] = 'in progress: ' . $this->current[0] . ' since ' . $this->current[1] . ' ms (' . $this->current[2] . ' MB)';
		}
		return implode( '; ', $parts );
	}

	/**
	 * The synchronous handler has finished with this row; the shutdown function does nothing.
	 * Puts the row's notes back to NULL when they still hold our breadcrumb, so a successful
	 * row is byte-identical to one written without breadcrumbs.
	 */
	public function disarm(): void {
		$this->handler_end = true;
		$this->armed       = false;
		$this->reserve     = null;
		try {
			$this->unwatch_wp_die();
			if ( ( null !== $this->persisted || null !== $this->final_note ) && $this->log_id > 0 ) {
				Ratesight_Logger::write_progress_note( $this->log_id, $this->final_note, $this->persisted );
			}
			$this->persisted = null;
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	public function is_armed(): bool {
		return $this->armed;
	}

	/**
	 * Since Unreleased: the insert is about to run as user $user_id (Ratesight_Publish_Identity).
	 * Until identity_restored() the shutdown function puts $previous back, because exit/die
	 * inside the insert skips the caller's finally block.
	 */
	public function acting_as( int $user_id, string $label, int $previous ): void {
		$this->acting_id    = $user_id;
		$this->acting_label = $label;
		$this->restore_user = $previous;
	}

	/**
	 * Since Unreleased: the notes a successful create leaves on a still-pending row whose notes
	 * hold only our breadcrumb (or nothing), e.g. "Created as user ed7 (role editor)." A no-op
	 * when the handler or the deferred publish already wrote notes of their own.
	 */
	public function set_final_note( ?string $note ): void {
		$this->final_note = ( null === $note || $note === '' ) ? null : self::truncate( $note, self::NOTE_MAX );
	}

	/** Words for the notes when no identity is used ("Created as no user (<reason>)."); also set on every create path before the insert. */
	public function note_identity( string $label ): void {
		$this->acting_label = $label;
	}

	/** The caller's finally block put the previous user back; nothing left to restore. */
	public function identity_restored(): void {
		$this->restore_user = null;
	}

	/**
	 * Put the previous current user back if the request ended inside the identity window.
	 * Only when the current user is still the acting user, so it can never undo anything
	 * else; a no-op once restored. Public for tests.
	 */
	public function restore_identity(): void {
		try {
			if ( null === $this->restore_user ) {
				return;
			}
			$previous           = $this->restore_user;
			$this->restore_user = null;
			if ( function_exists( 'wp_set_current_user' ) && function_exists( 'get_current_user_id' ) && (int) get_current_user_id() === $this->acting_id ) {
				wp_set_current_user( $previous );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Shutdown function. Marks the row failed with a reason when the guard is still armed.
	 */
	public function on_shutdown(): void {
		try {
			$this->reserve = null;
			$this->restore_identity();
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
		if ( $this->acting_label !== '' ) {
			$note .= ' ' . $this->acting_label;
		}
		$note .= ' memory_limit ' . self::clean_setting( (string) ini_get( 'memory_limit' ) )
			. ', peak ' . round( memory_get_peak_usage( true ) / 1048576, 1 ) . ' MB;'
			. ' max_execution_time ' . ( $time_lim > 0 ? $time_lim . ' s' : 'none' )
			. ', elapsed ' . round( $elapsed, 1 ) . ' s.';

		// Where it ended. Each part is computed on its own so one failure cannot lose the rest.
		foreach ( array( 'steps_part', 'end_part', 'hooks_part' ) as $part ) {
			try {
				$text = $this->$part( $fatal );
				if ( $text !== '' ) {
					$note .= ' ' . $text;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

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

	// -------------------------------------------------------------------------
	// wp_die() watch (only while armed)
	// -------------------------------------------------------------------------

	/** Wrap every wp_die handler while armed. Public for tests. */
	public function watch_wp_die(): void {
		try {
			if ( ! function_exists( 'add_filter' ) ) {
				return;
			}
			foreach ( self::WP_DIE_FILTERS as $filter ) {
				$callback = array( $this, 'wrap_die_handler' );
				add_filter( $filter, $callback, PHP_INT_MAX );
				$this->die_filters[ $filter ] = $callback;
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Filter callback: returns a handler that records the wp_die() callers, then calls the
	 * previous handler with the same arguments.
	 *
	 * @param mixed $handler The handler wp_die() would call.
	 * @return mixed
	 */
	public function wrap_die_handler( $handler ) {
		if ( ! $this->armed || ! is_callable( $handler ) ) {
			return $handler;
		}
		return function ( ...$args ) use ( $handler ) {
			$this->record_wp_die();
			return call_user_func_array( $handler, $args );
		};
	}

	private function unwatch_wp_die(): void {
		if ( function_exists( 'remove_filter' ) ) {
			foreach ( $this->die_filters as $filter => $callback ) {
				remove_filter( $filter, $callback, PHP_INT_MAX );
			}
		}
		$this->die_filters = array();
	}

	/** Remember the three frames that led to wp_die(): names and file name:line only. */
	private function record_wp_die(): void {
		try {
			if ( ! $this->armed ) {
				return;
			}
			$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 16 );
			$start = null;
			foreach ( $trace as $i => $frame ) {
				if ( ( $frame['function'] ?? '' ) === 'wp_die' && empty( $frame['class'] ) ) {
					$start = $i;
					break;
				}
			}
			if ( null === $start ) {
				$start = 2; // [0] this method, [1] the wrapper closure: [2] is whoever called the handler.
			}
			$callers = array();
			for ( $i = $start; $i < $start + 3 && isset( $trace[ $i ] ); $i++ ) {
				$next = $trace[ $i + 1 ] ?? array();
				$name = isset( $next['function'] ) ? ( ! empty( $next['class'] ) ? $next['class'] . '::' : '' ) . $next['function'] : 'main';
				$at   = isset( $trace[ $i ]['file'] ) ? self::file_label( (string) $trace[ $i ]['file'] ) . ':' . (int) ( $trace[ $i ]['line'] ?? 0 ) : '?';
				$callers[] = self::clean_name( $name ) . ' (' . $at . ')';
			}
			$this->wp_die = $callers;
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	// -------------------------------------------------------------------------
	// Note parts
	// -------------------------------------------------------------------------

	private function steps_part( bool $fatal ): string {
		unset( $fatal );
		$crumbs = $this->breadcrumbs();
		return $crumbs !== '' ? 'Steps: ' . $crumbs . '.' : '';
	}

	private function end_part( bool $fatal ): string {
		$text = '';
		if ( ! $fatal && ! $this->handler_end ) {
			$text = null !== $this->wp_die
				? 'No PHP fatal error; wp_die() ended the request, called from: ' . implode( ' < ', $this->wp_die ) . '.'
				: 'No PHP fatal error and the handler never reached its end: exit/die was called (e.g. by a hook) or the connection was cut.';
		} elseif ( null !== $this->wp_die ) {
			$text = 'wp_die() ran, called from: ' . implode( ' < ', $this->wp_die ) . '.';
		}
		$code   = function_exists( 'http_response_code' ) ? http_response_code() : false;
		$status = function_exists( 'connection_status' ) ? (int) connection_status() : 0;
		$conn   = array();
		if ( $status & 1 ) {
			$conn[] = 'aborted by the client';
		}
		if ( $status & 2 ) {
			$conn[] = 'timed out';
		}
		$text .= ( $text !== '' ? ' ' : '' ) . 'Response code ' . ( false === $code ? 'none' : (int) $code )
			. ', headers sent ' . ( headers_sent() ? 'yes' : 'no' )
			. ', open output buffers ' . (int) ob_get_level()
			. ', connection ' . ( $conn ? implode( ' and ', $conn ) : 'normal' ) . '.';
		return $text;
	}

	/** Non-core callbacks on the hooks the create runs through, read from $wp_filter. */
	private function hooks_part( bool $fatal ): string {
		unset( $fatal );
		global $wp_filter;
		if ( empty( $wp_filter ) || ! is_array( $wp_filter ) ) {
			return '';
		}
		$entries = array();
		$seen    = array();
		$more    = 0;
		foreach ( self::WATCHED_HOOKS as $hook ) {
			if ( strpos( $hook, '%s' ) !== false ) {
				if ( $this->post_type === '' ) {
					continue;
				}
				$hook = sprintf( $hook, $this->post_type );
			}
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}
			$by_priority = is_object( $wp_filter[ $hook ] ) && isset( $wp_filter[ $hook ]->callbacks ) ? $wp_filter[ $hook ]->callbacks : $wp_filter[ $hook ];
			if ( ! is_array( $by_priority ) ) {
				continue;
			}
			ksort( $by_priority );
			$names = array();
			foreach ( $by_priority as $callbacks ) {
				foreach ( (array) $callbacks as $cb ) {
					$label = self::describe_callback( $cb['function'] ?? null );
					if ( $label === '' || isset( $seen[ $label ] ) ) {
						continue;
					}
					$seen[ $label ] = true;
					if ( count( $entries ) + count( $names ) >= self::HOOKS_ENTRIES ) {
						$more++;
						continue;
					}
					$names[] = $label;
				}
			}
			if ( $names ) {
				$entries[] = $hook . ': ' . implode( ', ', $names );
			}
		}
		if ( ! $entries ) {
			return '';
		}
		$text = 'Hooks (not WordPress core): ' . implode( '; ', $entries ) . ( $more > 0 ? '; +' . $more . ' more' : '' ) . '.';
		return self::truncate( $text, self::HOOKS_MAX );
	}

	/**
	 * "Class::method [folder]" for a hooked callback; '' for WordPress core or unknown shapes.
	 * Names only: never arguments, never a path beyond the plugin/theme folder name.
	 *
	 * @param mixed $cb
	 */
	public static function describe_callback( $cb ): string {
		try {
			$name = '';
			$ref  = null;
			if ( is_string( $cb ) ) {
				$name = $cb;
				if ( strpos( $cb, '::' ) !== false ) {
					[ $c, $m ] = explode( '::', $cb, 2 );
					$ref       = method_exists( $c, $m ) ? new \ReflectionMethod( $c, $m ) : null;
				} elseif ( function_exists( $cb ) ) {
					$ref = new \ReflectionFunction( $cb );
				}
			} elseif ( is_array( $cb ) && count( $cb ) === 2 && is_string( $cb[1] ?? null ) && ( is_object( $cb[0] ) || is_string( $cb[0] ) ) ) {
				$class = is_object( $cb[0] ) ? get_class( $cb[0] ) : $cb[0];
				$name  = $class . '::' . $cb[1];
				$ref   = method_exists( $cb[0], $cb[1] ) ? new \ReflectionMethod( $cb[0], $cb[1] ) : null;
			} elseif ( $cb instanceof \Closure ) {
				$name = 'closure';
				$ref  = new \ReflectionFunction( $cb );
			} elseif ( is_object( $cb ) && method_exists( $cb, '__invoke' ) ) {
				$name = get_class( $cb ) . '::__invoke';
				$ref  = new \ReflectionMethod( $cb, '__invoke' );
			} else {
				return '';
			}
			$file   = $ref ? (string) $ref->getFileName() : '';
			$folder = $file !== '' ? self::folder_of( $file ) : '';
			if ( $folder === 'core' ) {
				return '';
			}
			return self::clean_name( $name ) . ( $folder !== '' ? ' [' . $folder . ']' : '' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Plugin, mu-plugin or theme folder name for a file; "core" for WordPress core; otherwise
	 * the name of the file's own folder.
	 */
	public static function folder_of( string $file ): string {
		$path = str_replace( '\\', '/', $file );
		if ( preg_match( '#/(?:plugins|mu-plugins|themes)/([^/]+)#', $path, $m ) ) {
			return self::clean_name( $m[1] );
		}
		if ( preg_match( '#/wp-(?:includes|admin)/#', $path ) ) {
			return 'core';
		}
		return self::clean_name( basename( dirname( $path ) ) );
	}

	/** "file.php" or "file.php in folder" for a frame's file. */
	private static function file_label( string $file ): string {
		$base   = self::clean_name( basename( str_replace( '\\', '/', $file ) ) );
		$folder = self::folder_of( $file );
		return $folder !== '' && $folder !== $base ? $folder . ' ' . $base : $base;
	}

	/** Strip anything that is not part of a PHP name (anonymous class names carry a path). */
	private static function clean_name( string $name ): string {
		// "class@anonymous<NUL>/path/file.php:12$0::__invoke" -> "class@anonymous::__invoke".
		$name = (string) preg_replace( '/@anonymous\x00.*?\$[0-9a-f]+/s', '@anonymous', $name );
		$nul  = strpos( $name, "\0" );
		if ( false !== $nul ) {
			$name = substr( $name, 0, $nul );
		}
		$name = preg_replace( '/[^A-Za-z0-9_\\\\:.@{}\-]/', '', $name );
		return self::truncate( (string) $name, 80 );
	}

	// -------------------------------------------------------------------------
	// Breadcrumb store
	// -------------------------------------------------------------------------

	/** @return array{0:string,1:int,2:float} */
	private function mark( string $step ): array {
		return array(
			self::truncate( preg_replace( '/[^A-Za-z0-9 ,\-]/', '', $step ), 60 ),
			(int) round( max( 0.0, microtime( true ) - $this->started ) * 1000 ),
			round( memory_get_usage( true ) / 1048576, 1 ),
		);
	}

	/**
	 * One conditional UPDATE of the notes column so the breadcrumb survives a killed worker.
	 * Stops for good once the row no longer holds our last breadcrumb (the handler or the
	 * deferred publish wrote its own notes).
	 */
	private function persist(): void {
		if ( ! $this->persist_ok || $this->log_id <= 0 || ! class_exists( 'Ratesight_Logger' ) || ! method_exists( 'Ratesight_Logger', 'write_progress_note' ) ) {
			return;
		}
		$text = self::truncate( self::PROGRESS_PREFIX . $this->breadcrumbs() . ( $this->post_id > 0 ? '; post ' . $this->post_id . ' created' : '' ) . '.', self::NOTE_MAX );
		if ( Ratesight_Logger::write_progress_note( $this->log_id, $text, $this->persisted ) ) {
			$this->persisted = $text;
		} else {
			$this->persist_ok = false;
		}
	}

	private static function clean_setting( string $value ): string {
		$value = preg_replace( '/[^0-9A-Za-z\-]/', '', $value );
		return $value === '' ? 'unknown' : $value;
	}
}
