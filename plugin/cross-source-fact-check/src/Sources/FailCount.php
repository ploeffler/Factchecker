<?php
/**
 * Counts failed fetches of a source in a row. A source counts as "with errors"
 * only from the third failure in a row; before that the list shows a notice.
 * Sources without a counter (data of older versions) are never an error.
 *
 * @package Factchecker
 */

namespace Factchecker\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * Failure counter per source.
 */
final class FailCount {

	public const META             = 'fc_fail_count';
	public const THRESHOLD_OPTION = 'factchecker_source_fail_threshold';
	public const DEFAULT          = 3;

	/**
	 * Failures in a row from which a source is an error (setting, 1 to 20).
	 */
	public static function threshold(): int {
		return min( 20, max( 1, (int) get_option( self::THRESHOLD_OPTION, self::DEFAULT ) ) );
	}

	/**
	 * Failures in a row of a source.
	 *
	 * @param int $source_id Source id.
	 */
	public static function of( int $source_id ): int {
		return max( 0, (int) get_post_meta( $source_id, self::META, true ) );
	}

	/**
	 * Records the result of a fetch.
	 *
	 * @param int  $source_id Source id.
	 * @param bool $ok        Whether the fetch worked.
	 * @return int New count.
	 */
	public static function record( int $source_id, bool $ok ): int {
		$count = $ok ? 0 : self::of( $source_id ) + 1;
		update_post_meta( $source_id, self::META, $count );
		return $count;
	}

	/**
	 * Whether a count and a last error make a source an error.
	 *
	 * @param int    $fails Failures in a row.
	 * @param string $error Last error message.
	 */
	public static function is_error( int $fails, string $error ): bool {
		return '' !== $error && $fails >= self::threshold();
	}
}
