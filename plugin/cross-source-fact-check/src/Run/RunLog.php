<?php
/**
 * History of the last runs: one row per stage run with time, kind of run,
 * result numbers and error, kept in an option and limited to the last x runs.
 *
 * @package Factchecker
 */

namespace Factchecker\Run;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the run history and supplies its labels.
 */
final class RunLog {

	public const OPTION        = 'factchecker_run_log';
	public const LIMIT_OPTION  = 'factchecker_run_log_limit';
	public const DEFAULT_LIMIT = 50;
	public const MAX_LIMIT     = 500;

	/**
	 * Kinds of run: key (same as the stage name) => label.
	 *
	 * @return array<string,string>
	 */
	public static function types(): array {
		return array(
			'fetch'    => __( 'Fetch', 'cross-source-fact-check' ),
			'group'    => __( 'Grouping', 'cross-source-fact-check' ),
			'breaking' => __( 'Breaking news', 'cross-source-fact-check' ),
			'check'    => __( 'Check', 'cross-source-fact-check' ),
			'publish'  => __( 'Publishing', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Result numbers per kind of run: key => label. Only these keys are stored.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function fields(): array {
		return array(
			'fetch'    => array(
				'sources' => __( 'sources', 'cross-source-fact-check' ),
				'new'     => __( 'new reports', 'cross-source-fact-check' ),
				'updated' => __( 'updated reports', 'cross-source-fact-check' ),
				'texts'   => __( 'article texts', 'cross-source-fact-check' ),
				'removed' => __( 'removed reports', 'cross-source-fact-check' ),
			),
			'group'    => array(
				'articles' => __( 'reports', 'cross-source-fact-check' ),
				'events'   => __( 'events', 'cross-source-fact-check' ),
				'judged'   => __( 'borderline cases decided by the AI', 'cross-source-fact-check' ),
				'alerts'   => __( 'alerts assigned', 'cross-source-fact-check' ),
			),
			'breaking' => array(
				'expired' => __( 'marks ended', 'cross-source-fact-check' ),
				'retried' => __( 'provisional posts retried', 'cross-source-fact-check' ),
			),
			'check'    => array(
				'checked' => __( 'checked', 'cross-source-fact-check' ),
				'held'    => __( 'held', 'cross-source-fact-check' ),
				'errors'  => __( 'errors', 'cross-source-fact-check' ),
			),
			'publish'  => array(
				'created'   => __( 'created', 'cross-source-fact-check' ),
				'updated'   => __( 'updated', 'cross-source-fact-check' ),
				'follow_up' => __( 'follow-ups', 'cross-source-fact-check' ),
			),
		);
	}

	/**
	 * Appends one row to the history and drops the oldest rows beyond the limit.
	 *
	 * @param string              $type    Kind of run, see types().
	 * @param array<string,mixed> $summary Summary of the run.
	 * @param int|null            $at      Time of the run (default: the summary's "at", else now).
	 */
	public static function record( string $type, array $summary, ?int $at = null ): void {
		$fields = self::fields()[ $type ] ?? null;
		if ( null === $fields ) {
			return;
		}
		$counts = array();
		foreach ( array_keys( $fields ) as $key ) {
			if ( isset( $summary[ $key ] ) && is_numeric( $summary[ $key ] ) ) {
				$counts[ $key ] = (int) $summary[ $key ];
			}
		}
		$log   = (array) get_option( self::OPTION, array() );
		$log[] = array(
			'at'     => $at ?? (int) ( $summary['at'] ?? time() ),
			'type'   => $type,
			'counts' => $counts,
			'error'  => mb_substr( trim( (string) ( $summary['error'] ?? '' ) ), 0, 300 ),
		);
		update_option( self::OPTION, array_slice( $log, -self::limit() ), false );
	}

	/**
	 * Rows of the history, newest first.
	 *
	 * @return array<int,array{at:int,type:string,counts:array<string,int>,error:string}>
	 */
	public static function all(): array {
		$rows = array();
		foreach ( array_reverse( (array) get_option( self::OPTION, array() ) ) as $row ) {
			$row    = (array) $row;
			$type   = (string) ( $row['type'] ?? '' );
			$rows[] = array(
				'at'     => (int) ( $row['at'] ?? 0 ),
				'type'   => $type,
				'counts' => array_map( 'intval', (array) ( $row['counts'] ?? array() ) ),
				'error'  => (string) ( $row['error'] ?? '' ),
			);
		}
		return $rows;
	}

	/**
	 * How many rows are kept, within its bounds.
	 */
	public static function limit(): int {
		return min( self::MAX_LIMIT, max( 1, (int) get_option( self::LIMIT_OPTION, self::DEFAULT_LIMIT ) ) );
	}
}
