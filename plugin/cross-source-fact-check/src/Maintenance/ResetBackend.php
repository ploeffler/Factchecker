<?php
/**
 * What the reset needs from the database and WordPress, so the logic can be tested without either.
 *
 * @package Factchecker
 */

namespace Factchecker\Maintenance;

defined( 'ABSPATH' ) || exit;

/**
 * Counting and removing, group by group.
 */
interface ResetBackend {

	/**
	 * Number of items a group would remove right now.
	 *
	 * @param string $group     Group key, see Reset::groups().
	 * @param bool   $permanent True when posts and images are deleted for good.
	 */
	public function count( string $group, bool $permanent ): int;

	/**
	 * Removes up to $limit items of a group.
	 *
	 * @param string $group     Group key.
	 * @param bool   $permanent True when posts and images are deleted for good.
	 * @param int    $limit     Batch size.
	 * @return int Items removed; 0 when nothing is left of the group.
	 */
	public function run( string $group, bool $permanent, int $limit ): int;
}
