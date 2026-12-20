<?php
/**
 * What the pulling side needs from WordPress, so the pull logic can be tested without it.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * Local posts of a display instance that pulls.
 */
interface Store {

	/**
	 * Local post for a post of the executor, 0 if none.
	 *
	 * @param string $conn   Connection id.
	 * @param int    $remote Post id on the executor.
	 */
	public function find( string $conn, int $remote ): int;

	/**
	 * Creates or updates a local post.
	 *
	 * @param string              $conn   Connection id.
	 * @param int                 $remote Post id on the executor.
	 * @param array<string,mixed> $post   Snapshot from the executor.
	 * @param int                 $author Local user id (0 = default).
	 * @return int Local id.
	 */
	public function save( string $conn, int $remote, array $post, int $author ): int;

	/**
	 * Moves a local post to the trash.
	 *
	 * @param int $id Local id.
	 */
	public function trash( int $id ): void;

	/**
	 * Pulled posts published before a time (candidates for the trash).
	 *
	 * @param string $conn   Connection id.
	 * @param int    $before Unix time.
	 * @return int[]
	 */
	public function published_before( string $conn, int $before ): array;

	/**
	 * Pulled posts in the trash since before a time (candidates for deletion).
	 *
	 * @param string $conn   Connection id.
	 * @param int    $before Unix time.
	 * @return int[]
	 */
	public function trashed_before( string $conn, int $before ): array;

	/**
	 * Deletes a post for good.
	 *
	 * @param int $id Local id.
	 */
	public function delete( int $id ): void;
}
