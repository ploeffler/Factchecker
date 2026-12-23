<?php
/**
 * The reset against a real WordPress database.
 *
 * @package Factchecker
 */

namespace Factchecker\Maintenance;

use Factchecker\AI\TokenLog;
use Factchecker\Connections\Usage;
use Factchecker\Connectors\Budget;
use Factchecker\Data\Schema;
use Factchecker\Focus\Focus;
use Factchecker\Publish\Approvals;
use Factchecker\Publish\Images;
use Factchecker\Run\RunLog;
use Factchecker\Stats\Evaluation;
use Factchecker\Stats\Nightly;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables and a one-off maintenance run.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from Schema::table() or $wpdb.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the SQL parts are built from fixed strings, $wpdb table names and intval()ed ids.

/**
 * Removes posts, images, table rows and counters. Kept: settings, credentials, tag aliases, source list,
 * source archive terms and focus topics (only their assignment to posts is removed).
 */
final class WpResetBackend implements ResetBackend {

	/**
	 * Plugin tables per group; articles and pair decisions are the collected articles.
	 *
	 * @var array<string,string[]>
	 */
	private const TABLES = array(
		'events'   => array( 'events', 'checks', 'claims', 'evidence' ),
		'articles' => array( 'articles', 'pairs' ),
		'stats'    => array( 'stats', 'stat_pairs', 'stat_claims', 'stat_clusters', 'stat_report' ),
	);

	/**
	 * Options of the consumption and cost counters.
	 *
	 * @return string[]
	 */
	public static function counter_options(): array {
		return array( Usage::OPTION, TokenLog::OPTION, \Factchecker\AI\Tools::USAGE_OPTION, Budget::USAGE_OPTION, 'factchecker_image_ai_count', Images::ERROR_OPTION );
	}

	/**
	 * Options of waiting lists and last-run summaries.
	 *
	 * @return string[]
	 */
	public static function queue_options(): array {
		return array(
			Approvals::QUEUE_OPTION,
			Nightly::STATE,
			Evaluation::STATE,
			'factchecker_last_fetch_summary',
			'factchecker_last_group_summary',
			'factchecker_last_check_summary',
			'factchecker_last_publish_summary',
			'factchecker_last_breaking_summary',
			RunLog::OPTION,
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $group     Group key.
	 * @param bool   $permanent Delete for good.
	 */
	public function count( string $group, bool $permanent ): int {
		global $wpdb;
		switch ( $group ) {
			case 'posts':
				return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->posts_from() . $this->posts_where( $permanent ) );
			case 'images':
				return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->images_from() . $this->images_where( $permanent ) );
			case 'events':
			case 'articles':
			case 'stats':
				$total = 0;
				foreach ( self::TABLES[ $group ] as $name ) {
					$table = Schema::table( $name );
					if ( $this->exists( $table ) ) {
						$total += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
					}
				}
				return $total;
			case 'counters':
				return $this->count_options( self::counter_options() );
			case 'queues':
				return $this->count_options( self::queue_options() );
		}
		return 0;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $group     Group key.
	 * @param bool   $permanent Delete for good.
	 * @param int    $limit     Batch size.
	 */
	public function run( string $group, bool $permanent, int $limit ): int {
		global $wpdb;
		switch ( $group ) {
			case 'posts':
				$ids  = $wpdb->get_col( $wpdb->prepare( 'SELECT p.ID FROM ' . $this->posts_from() . $this->posts_where( $permanent ) . ' ORDER BY p.ID LIMIT %d', $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$done = 0;
				foreach ( (array) $ids as $id ) {
					$id = (int) $id;
					wp_set_object_terms( $id, array(), Focus::TAXONOMY ); // Release the focus assignment, the topics stay.
					$result = $permanent ? wp_delete_post( $id, true ) : wp_trash_post( $id );
					if ( $result ) {
						++$done;
					}
				}
				return $done;
			case 'images':
				$ids  = $wpdb->get_col( $wpdb->prepare( 'SELECT a.ID FROM ' . $this->images_from() . $this->images_where( $permanent ) . ' ORDER BY a.ID LIMIT %d', $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$done = 0;
				foreach ( (array) $ids as $id ) {
					if ( wp_delete_attachment( (int) $id, $permanent ) ) {
						++$done;
					}
				}
				return $done;
			case 'events':
			case 'articles':
			case 'stats':
				$removed = 0;
				foreach ( self::TABLES[ $group ] as $name ) {
					$table = Schema::table( $name );
					if ( $this->exists( $table ) ) {
						$removed += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
						$wpdb->query( "TRUNCATE TABLE {$table}" );
					}
				}
				return $removed;
			case 'counters':
				return $this->delete_options( self::counter_options() );
			case 'queues':
				return $this->delete_options( self::queue_options() );
		}
		return 0;
	}

	/**
	 * FROM part for the posts the plugin made (they carry the event id).
	 */
	private function posts_from(): string {
		global $wpdb;
		return "{$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_fc_event_id'";
	}

	/**
	 * WHERE part for the posts: the trash is skipped unless they are deleted for good.
	 *
	 * @param bool $permanent Delete for good.
	 */
	private function posts_where( bool $permanent ): string {
		return " WHERE p.post_type = 'post' AND p.post_status NOT IN (" . ( $permanent ? "'auto-draft'" : "'trash','auto-draft'" ) . ')';
	}

	/**
	 * FROM part for the images the plugin made (marked with _fc_image).
	 */
	private function images_from(): string {
		global $wpdb;
		return "{$wpdb->posts} a INNER JOIN {$wpdb->postmeta} i ON i.post_id = a.ID AND i.meta_key = '" . Images::META . "'";
	}

	/**
	 * WHERE part for the images: the default images are shared and stay.
	 *
	 * @param bool $permanent Delete for good.
	 */
	private function images_where( bool $permanent ): string {
		global $wpdb;
		$default = (int) get_option( Images::DEFAULT_OPTION, 0 );
		$sql     = " WHERE a.post_type = 'attachment'";
		$sql    .= $permanent ? '' : " AND a.post_status <> 'trash'";
		$sql    .= $default > 0 ? ' AND a.ID <> ' . $default : '';
		$sql    .= " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} b WHERE b.post_id = a.ID AND b.meta_key = '" . Images::BUILTIN_META . "' )";
		return $sql;
	}

	/**
	 * Whether a table exists (an older install may lack the newer ones).
	 *
	 * @param string $table Table name.
	 */
	private function exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * How many of the options are set.
	 *
	 * @param string[] $names Option names.
	 */
	private function count_options( array $names ): int {
		$sentinel = new \stdClass();
		$count    = 0;
		foreach ( $names as $name ) {
			if ( get_option( $name, $sentinel ) !== $sentinel ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Deletes the options; returns how many were set.
	 *
	 * @param string[] $names Option names.
	 */
	private function delete_options( array $names ): int {
		$count = $this->count_options( $names );
		foreach ( $names as $name ) {
			delete_option( $name );
		}
		return $count;
	}
}
