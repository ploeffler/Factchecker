<?php
/**
 * Reset of a test system "to zero": which groups exist, who may start it, the job in batches, the log.
 * Only available in test mode (constant FACTCHECKER_ALLOW_RESET or the setting "Test mode") and to administrators.
 * Settings, credentials, tag aliases, source list, source archive and focus topics are never touched.
 *
 * @package Factchecker
 */

namespace Factchecker\Maintenance;

defined( 'ABSPATH' ) || exit;

/**
 * Job logic; the database work is done by a ResetBackend.
 */
final class Reset {

	public const MODE_OPTION = 'factchecker_test_mode';
	public const JOB_OPTION  = 'factchecker_reset_job';
	public const LOG_OPTION  = 'factchecker_reset_log';
	public const WORD        = 'NULL';
	private const LOG_MAX    = 30;
	private const BATCH      = 25;

	/**
	 * Backend used by the job; tests replace it.
	 *
	 * @var ResetBackend|null
	 */
	public static ?ResetBackend $backend = null;

	/**
	 * Groups in the order they are removed: key => label, default, help.
	 *
	 * @return array<string,array{0:string,1:bool,2:string}>
	 */
	public static function groups(): array {
		return array(
			'images'   => array( __( 'Images of the posts', 'cross-source-fact-check' ), true, __( 'Images the plugin made or loaded for its posts. The default images stay. Without a media trash they are deleted for good.', 'cross-source-fact-check' ) ),
			'posts'    => array( __( 'Posts', 'cross-source-fact-check' ), true, __( 'Posts of the plugin. Their assignment to focus topics is released; categories, tags and focus topics themselves stay.', 'cross-source-fact-check' ) ),
			'events'   => array( __( 'Events, checks, claims and evidence', 'cross-source-fact-check' ), true, __( 'The plugin tables of the events and their checks.', 'cross-source-fact-check' ) ),
			'articles' => array( __( 'Collected articles', 'cross-source-fact-check' ), true, __( 'Reports from the feeds and the stored grouping decisions. Without them nothing is posted again from the old reports.', 'cross-source-fact-check' ) ),
			'queues'   => array( __( 'Waiting lists and last-run reports', 'cross-source-fact-check' ), true, __( 'Approval queue, the summaries of the last runs and the run history.', 'cross-source-fact-check' ) ),
			'counters' => array( __( 'Cost and usage counters', 'cross-source-fact-check' ), true, __( 'Calls, tokens and daily counters of the AI connections and connectors.', 'cross-source-fact-check' ) ),
			'stats'    => array( __( 'Source evaluation statistics', 'cross-source-fact-check' ), false, __( 'Daily figures per source. Off by default.', 'cross-source-fact-check' ) ),
		);
	}

	/**
	 * Whether the test mode is on: constant in wp-config.php or the setting.
	 */
	public static function enabled(): bool {
		return ( defined( 'FACTCHECKER_ALLOW_RESET' ) && true === FACTCHECKER_ALLOW_RESET ) || '1' === (string) get_option( self::MODE_OPTION, '0' );
	}

	/**
	 * Whether the current user may use the reset: test mode and administrator.
	 */
	public static function allowed(): bool {
		return self::enabled() && current_user_can( 'manage_options' );
	}

	/**
	 * Keeps only known group keys, in the fixed order.
	 *
	 * @param mixed $keys Submitted keys.
	 * @return string[]
	 */
	public static function sanitize_groups( $keys ): array {
		$keys = is_array( $keys ) ? array_map( 'strval', $keys ) : array();
		return array_values( array_intersect( array_keys( self::groups() ), $keys ) );
	}

	/**
	 * Whether the typed confirmation word is right.
	 *
	 * @param mixed $typed Typed text.
	 */
	public static function confirmed( $typed ): bool {
		return is_string( $typed ) && self::WORD === trim( $typed );
	}

	/**
	 * Numbers per group for the preview.
	 *
	 * @param bool $permanent Delete for good.
	 * @return array<string,int>
	 */
	public static function preview( bool $permanent ): array {
		$backend = self::backend();
		$counts  = array();
		foreach ( array_keys( self::groups() ) as $key ) {
			$counts[ $key ] = $backend->count( $key, $permanent );
		}
		return $counts;
	}

	/**
	 * Current job or empty.
	 *
	 * @return array<string,mixed>
	 */
	public static function job(): array {
		return (array) get_option( self::JOB_OPTION, array() );
	}

	/**
	 * Whether a job is running.
	 */
	public static function running(): bool {
		return 'running' === ( self::job()['status'] ?? '' );
	}

	/**
	 * Starts a job. Returns the job, or an empty array when not allowed, not confirmed or already running.
	 *
	 * @param string[] $groups    Group keys.
	 * @param bool     $permanent Delete for good (explicit choice only).
	 * @param mixed    $typed     Typed confirmation word.
	 * @param int      $user_id   Starting user.
	 * @param int      $now       Time.
	 * @return array<string,mixed>
	 */
	public static function start( array $groups, bool $permanent, $typed, int $user_id, int $now ): array {
		$groups = self::sanitize_groups( $groups );
		if ( ! self::allowed() || ! self::confirmed( $typed ) || ! $groups || self::running() ) {
			return array();
		}
		$job = array(
			'status'    => 'running',
			'user'      => $user_id,
			'started'   => $now,
			'finished'  => 0,
			'permanent' => $permanent,
			'queue'     => $groups,
			'groups'    => $groups,
			'total'     => array_intersect_key( self::preview( $permanent ), array_flip( $groups ) ),
			'done'      => array_fill_keys( $groups, 0 ),
		);
		update_option( self::JOB_OPTION, $job, false );
		return $job;
	}

	/**
	 * Runs one batch of the current job.
	 *
	 * @param int $now Time.
	 * @return array<string,mixed> The job after the batch.
	 */
	public static function step( int $now ): array {
		$job = self::job();
		if ( 'running' !== ( $job['status'] ?? '' ) || ! self::allowed() ) {
			return $job;
		}
		$group = (string) ( $job['queue'][0] ?? '' );
		if ( '' === $group ) {
			return self::finish( $job, 'done', $now );
		}
		$limit = in_array( $group, array( 'posts', 'images' ), true ) ? self::BATCH : 1;
		$count = self::backend()->run( $group, (bool) $job['permanent'], $limit );
		if ( $count > 0 ) {
			$job['done'][ $group ] = (int) ( $job['done'][ $group ] ?? 0 ) + $count;
		} else {
			array_shift( $job['queue'] );
		}
		if ( ! $job['queue'] ) {
			return self::finish( $job, 'done', $now );
		}
		update_option( self::JOB_OPTION, $job, false );
		return $job;
	}

	/**
	 * Stops a running job; what is removed stays removed.
	 *
	 * @param int $now Time.
	 * @return array<string,mixed>
	 */
	public static function cancel( int $now ): array {
		$job = self::job();
		if ( 'running' !== ( $job['status'] ?? '' ) || ! self::allowed() ) {
			return $job;
		}
		return self::finish( $job, 'cancelled', $now );
	}

	/**
	 * Closes the job and writes the log entry.
	 *
	 * @param array<string,mixed> $job    Job.
	 * @param string              $status done or cancelled.
	 * @param int                 $now    Time.
	 * @return array<string,mixed>
	 */
	private static function finish( array $job, string $status, int $now ): array {
		$job['status']   = $status;
		$job['finished'] = $now;
		$job['queue']    = array();
		update_option( self::JOB_OPTION, $job, false );
		$log   = (array) get_option( self::LOG_OPTION, array() );
		$log[] = array(
			'user'      => (int) $job['user'],
			'started'   => (int) $job['started'],
			'finished'  => $now,
			'status'    => $status,
			'permanent' => (bool) $job['permanent'],
			'groups'    => $job['groups'],
			'done'      => $job['done'],
		);
		update_option( self::LOG_OPTION, array_slice( $log, -self::LOG_MAX ), false );
		return $job;
	}

	/**
	 * Log entries, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function log(): array {
		return array_reverse( (array) get_option( self::LOG_OPTION, array() ) );
	}

	/**
	 * Backend in use.
	 */
	private static function backend(): ResetBackend {
		if ( null === self::$backend ) {
			self::$backend = new WpResetBackend();
		}
		return self::$backend;
	}
}
