<?php
/**
 * Second pass over the article texts: after the regular fetch, the page
 * downloads of a run go to the reports of events that several media cover
 * and that still lack a full text, free pages before the ones that
 * were blocked by a paywall or consent wall before. The regular pass hands out
 * its budget source by source, so a few sources could use it all.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch;

use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Priority downloads.
 */
final class TextPriority {

	public const OPTION = 'factchecker_fulltext_priority_per_run';

	/**
	 * Hooks the pass after the regular fetch.
	 */
	public static function register(): void {
		add_action( 'factchecker_stage_fetch', array( self::class, 'run' ), 20 );
	}

	/**
	 * Pages to download per run.
	 */
	public static function budget(): int {
		return min( 100, max( 0, (int) get_option( self::OPTION, 12 ) ) );
	}

	/**
	 * Orders candidate reports: events with more media first, reports whose
	 * page was not blocked before ahead of blocked ones.
	 *
	 * @param array<int,object> $rows Rows with fetch_status and publisher_count.
	 * @return array<int,object>
	 */
	public static function order( array $rows ): array {
		$blocked = array( 'consent_or_login', 'paywall', 'robots_blocked', 'tdm_reserved' );
		usort(
			$rows,
			static function ( object $a, object $b ) use ( $blocked ): int {
				$ka = array( in_array( $a->fetch_status, $blocked, true ) ? 1 : 0, - (int) $a->publisher_count );
				$kb = array( in_array( $b->fetch_status, $blocked, true ) ? 1 : 0, - (int) $b->publisher_count );
				return $ka <=> $kb;
			}
		);
		return $rows;
	}

	/**
	 * Downloads the pages.
	 *
	 * @return int Pages downloaded.
	 */
	public static function run(): int {
		$budget = self::budget();
		$now    = time();
		$done   = 0;
		$stats  = array();
		if ( $budget < 1 ) {
			return 0;
		}
		foreach ( self::order( Store::priority_texts( $now - DAY_IN_SECONDS, $budget * 4 ) ) as $row ) {
			if ( $done >= $budget ) {
				break;
			}
			$source = (int) $row->source_id;
			if ( ! get_post_meta( $source, 'fc_fulltext', true ) ) {
				continue;
			}
			$stats[ $source ] ??= (array) get_post_meta( $source, 'fc_fulltext_stats', true );
			if ( Fetcher::fetch_row_text( $row, $now, $stats[ $source ] ) ) {
				++$done;
			}
		}
		foreach ( $stats as $source => $value ) {
			update_post_meta( (int) $source, 'fc_fulltext_stats', $value );
		}
		if ( $done > 0 ) {
			$summary                   = (array) get_option( 'factchecker_last_fetch_summary', array() );
			$summary['texts']          = (int) ( $summary['texts'] ?? 0 ) + $done;
			$summary['texts_priority'] = $done;
			update_option( 'factchecker_last_fetch_summary', $summary, false );
		}
		return $done;
	}
}
