<?php
/**
 * One processing run: fetch feeds, group, check. Started by an external cron,
 * WP-CLI, a page view in frontend or backend, or a button.
 *
 * @package Factchecker
 */

namespace Factchecker\Run;

use Factchecker\AI\Warmup;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the pipeline stages under a lock so runs never overlap.
 */
final class Runner {

	private const LOCK     = 'factchecker_run_lock';
	private const LOCK_TTL = 15 * MINUTE_IN_SECONDS;
	public const LAST_RUN  = 'factchecker_last_run';

	/** The stage that is running right now; stays behind when PHP dies in it. */
	public const CURRENT = 'factchecker_run_stage';

	/**
	 * Seconds after which a run over the web starts no further check. Web servers
	 * commonly end a request after 300 seconds without telling PHP.
	 */
	public const WEB_SECONDS = 200;

	/** Seconds of these that grouping may spend on model questions. */
	public const WEB_MODEL_SECONDS = 90;

	/**
	 * Start of the run in this process; 0 when none runs.
	 *
	 * @var float
	 */
	private static float $started = 0.0;

	/** Memory a run may use, if the server allows raising it. */
	private const MEMORY = '512M';

	/**
	 * Pipeline stages in order. Each stage is a WordPress action that the
	 * components hook into (fetch, group, detect breaking news, check,
	 * publish posts).
	 */
	public const STAGES = array( 'fetch', 'group', 'breaking', 'check', 'publish' );

	/**
	 * Runs all stages, or the given ones.
	 *
	 * @param string   $trigger What started the run: cron, cli, visit, manual.
	 * @param string[] $stages  Stages to run.
	 * @return bool False when another run holds the lock.
	 */
	public static function run( string $trigger, array $stages = self::STAGES ): bool {
		if ( get_transient( self::LOCK ) ) {
			return false;
		}
		set_transient( self::LOCK, $trigger, self::LOCK_TTL );
		self::$started = microtime( true );
		self::report_unfinished( '' );
		self::raise_limits();
		register_shutdown_function( array( self::class, 'on_shutdown' ) );
		// WordPress ends the request from its own shutdown handler, before ours runs.
		add_filter( 'wp_php_error_message', array( self::class, 'on_wp_error_message' ), 10, 2 );
		try {
			// Wake the sandbox first: its start then runs beside fetching the feeds.
			Warmup::before_stages( $stages );
			foreach ( array_intersect( self::STAGES, $stages ) as $stage ) {
				/**
				 * Fires for one pipeline stage.
				 *
				 * @param string $trigger What started the run.
				 */
				try {
					update_option( self::CURRENT, $stage, false );
					Trace::start( $stage );
					do_action( 'factchecker_stage_' . $stage, $trigger );
					Trace::mark( 'done' );
					delete_option( self::CURRENT );
				} catch ( \Throwable $error ) {
					// A stage that dies before writing its summary still leaves a row in the run history.
					delete_option( self::CURRENT );
					RunLog::record( $stage, array( 'error' => $error->getMessage() ) );
					throw $error;
				}
			}
			update_option( self::LAST_RUN, time(), false );
		} finally {
			self::$started = 0.0;
			delete_transient( self::LOCK );
		}
		return true;
	}

	/**
	 * Seconds left until the run should start nothing long anymore, or null
	 * without a limit: on the command line and outside a run.
	 *
	 * @param float|null  $now  Current time, for tests.
	 * @param string|null $sapi How PHP runs, for tests.
	 */
	public static function seconds_left( ?float $now = null, ?string $sapi = null ): ?float {
		if ( ! self::$started || 'cli' === ( $sapi ?? PHP_SAPI ) ) {
			return null;
		}
		return self::WEB_SECONDS - ( ( $now ?? microtime( true ) ) - self::$started );
	}

	/**
	 * Gives a run the time and memory it needs. Page requests have low limits,
	 * and PHP ends a run that reaches one without any catchable error.
	 */
	private static function raise_limits(): void {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( self::LOCK_TTL ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- a run takes minutes.
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			add_filter( 'factchecker_memory_limit', array( self::class, 'memory_limit' ) );
			wp_raise_memory_limit( 'factchecker' );
		}
	}

	/**
	 * Memory limit of a run.
	 */
	public static function memory_limit(): string {
		return self::MEMORY;
	}

	/**
	 * Writes a row to the run history when a stage never finished.
	 *
	 * @param string $reason PHP's message, empty when it is not known.
	 */
	public static function report_unfinished( string $reason ): void {
		$stage = (string) get_option( self::CURRENT, '' );
		if ( '' === $stage ) {
			return;
		}
		delete_option( self::CURRENT );
		RunLog::record(
			$stage,
			array( 'error' => ( '' !== $reason ? mb_substr( $reason, 0, 200 ) : __( 'The run stopped during this step without a message, probably because of a time or memory limit of the server.', 'cross-source-fact-check' ) ) . Trace::failed( $stage ) )
		);
	}

	/**
	 * A run that dies ends the request: note why and release the lock.
	 */
	public static function on_shutdown(): void {
		$error = error_get_last();
		if ( $error && in_array( $error['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) && get_option( self::CURRENT, '' ) ) {
			self::report_unfinished( (string) $error['message'] );
			delete_transient( self::LOCK );
		}
	}

	/**
	 * The same from WordPress's fatal error page; the message stays as it is.
	 *
	 * @param string $message Message of the error page.
	 * @param mixed  $error   Error from error_get_last().
	 */
	public static function on_wp_error_message( $message, $error = null ) {
		if ( is_array( $error ) && get_option( self::CURRENT, '' ) ) {
			self::report_unfinished( (string) ( $error['message'] ?? '' ) );
			delete_transient( self::LOCK );
		}
		return $message;
	}

	/**
	 * Whether the configured interval has passed since the last run.
	 */
	public static function is_due(): bool {
		$interval = max( 1, (int) get_option( 'factchecker_interval_minutes', 15 ) ) * MINUTE_IN_SECONDS;
		return time() - (int) get_option( self::LAST_RUN, 0 ) >= $interval;
	}
}
