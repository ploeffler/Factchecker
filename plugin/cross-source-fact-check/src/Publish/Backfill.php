<?php
/**
 * Re-assigns the sections of existing event posts in the background, a few
 * posts per run, so older posts get their sub-sections too. Posts whose
 * categories an editor changed are left alone.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Background re-assignment.
 */
final class Backfill {

	public const BATCH = 20;

	/**
	 * Hooks the step into the publish stage, after the posts were written.
	 */
	public static function register(): void {
		add_action( 'factchecker_stage_publish', array( self::class, 'step' ), 20 );
	}

	/**
	 * Whether the background re-assignment is switched on.
	 */
	public static function enabled(): bool {
		return (bool) get_option( Sections::BACKFILL_OPTION, true );
	}

	/**
	 * Query arguments for the event posts of an older version.
	 *
	 * @param bool $pending Only posts not yet assigned with the current version.
	 * @return array<string,mixed>
	 */
	public static function query_args( bool $pending ): array {
		$meta = array(
			array(
				'key'     => '_fc_event_id',
				'compare' => 'EXISTS',
			),
		);
		if ( $pending ) {
			$meta[] = array(
				'relation' => 'OR',
				array(
					'key'     => '_fc_section_v',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_fc_section_v',
					'value'   => Sections::VERSION,
					'type'    => 'NUMERIC',
					'compare' => '<',
				),
			);
		}
		return array(
			'post_type'              => 'post',
			'post_status'            => 'any',
			'fields'                 => 'ids',
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'update_post_term_cache' => false,
			'meta_query'             => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- batch job.
		);
	}

	/**
	 * Progress: posts done and all event posts.
	 *
	 * @return array{done:int,total:int}
	 */
	public static function progress(): array {
		$total   = new \WP_Query( array( 'posts_per_page' => 1 ) + self::query_args( false ) );
		$pending = new \WP_Query( array( 'posts_per_page' => 1 ) + self::query_args( true ) );
		return array(
			'done'  => max( 0, (int) $total->found_posts - (int) $pending->found_posts ),
			'total' => (int) $total->found_posts,
		);
	}

	/**
	 * Treats one batch of posts.
	 *
	 * @return int Posts treated.
	 */
	public static function step(): int {
		if ( ! self::enabled() ) {
			return 0;
		}
		$ids = get_posts( array( 'posts_per_page' => self::BATCH ) + self::query_args( true ) );
		foreach ( $ids as $id ) {
			self::assign( (int) $id );
			update_post_meta( (int) $id, '_fc_section_v', Sections::VERSION );
		}
		return count( $ids );
	}

	/**
	 * Sets section and sub-section of one post from what is known about its
	 * event: fixed section of the sources, URL names, the section the model chose.
	 *
	 * @param int $post_id Post id.
	 * @return bool Whether the categories were changed.
	 */
	public static function assign( int $post_id ): bool {
		$event = Store::event( (int) get_post_meta( $post_id, '_fc_event_id', true ) );
		if ( ! $event ) {
			return false;
		}
		$details  = Store::check_details( array( (int) $event->check_id ) )[ (int) $event->check_id ] ?? array();
		$current  = array_map( 'intval', wp_get_post_categories( $post_id ) );
		$old      = (string) ( $details['ressort'] ?? '' );
		$allowed  = array( Categories::category( '' !== $old ? $old : Categories::fallback() ) );
		$breaking = Categories::breaking( false );
		if ( $breaking ) {
			$allowed[] = $breaking;
		}
		if ( array_diff( $current, $allowed ) ) {
			return false; // An editor changed the categories.
		}
		$tree     = Categories::tree_with_fallback();
		$found    = Sections::collect( Store::event_articles( (int) $event->id ) );
		$decision = Sections::decide(
			$tree,
			Categories::max_depth() - 1,
			$found + array(
				'ai'       => array(
					'ressort' => $old,
					'sub'     => (string) ( $details['subsection'] ?? '' ),
				),
				'fallback' => Categories::fallback(),
			),
			(string) get_option( Sections::BLOCKLIST_OPTION, Sections::DEFAULT_BLOCKLIST )
		);
		$path     = $decision['path'];
		if ( '' !== $decision['candidate'] && 'ai' === $decision['origin'] ) {
			$path[] = $decision['candidate']; // Feed and URL names would need a translation call; they apply to new posts.
		}
		$ids = Categories::path_ids( $path );
		if ( $breaking && in_array( $breaking, $current, true ) ) {
			$ids[] = $breaking;
		}
		if ( array_diff( $ids, $current ) || array_diff( $current, $ids ) ) {
			wp_set_post_categories( $post_id, $ids );
			update_post_meta( $post_id, '_fc_section_path', implode( Categories::SEPARATOR, $path ) );
			return true;
		}
		return false;
	}
}
