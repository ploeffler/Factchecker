<?php
/**
 * Limits on the front page: at most N posts per source and M per section in
 * a recent window; posts over the limit stay in the archives and the search.
 * Breaking news and posts with several outlets are exempt.
 *
 * Works on the main query of the posts page with post__not_in, so page counts
 * and "load more" stay correct. The list of hidden posts is computed once and
 * kept until a post is published or changed.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

use Factchecker\Data\Store;
use Factchecker\Publish\Categories;
use Factchecker\Sources\SourcePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Display limits.
 */
final class Limits {

	public const OPTION     = 'factchecker_display_limits';
	public const TRANSIENT  = 'fc_limits_hidden';
	private const MAX_POSTS = 600;

	/**
	 * Settings with defaults.
	 *
	 * @return array{enabled:bool,per_source:int,per_official:int,per_section:int,mix:bool,window_days:int}
	 */
	public static function settings(): array {
		$s = array_merge(
			array(
				'enabled'      => true,
				'per_source'   => 3,
				'per_official' => 2,
				'per_section'  => 6,
				'mix'          => true,
				'window_days'  => 3,
			),
			(array) get_option( self::OPTION, array() )
		);
		return array(
			'enabled'      => (bool) $s['enabled'],
			'per_source'   => max( 0, (int) $s['per_source'] ),
			'per_official' => max( 0, (int) $s['per_official'] ),
			'per_section'  => max( 0, (int) $s['per_section'] ),
			'mix'          => (bool) $s['mix'],
			'window_days'  => max( 1, min( 30, (int) $s['window_days'] ) ),
		);
	}

	/**
	 * Cleans the settings.
	 *
	 * @param mixed $value Submitted value.
	 * @return array<string,int|bool>
	 */
	public static function sanitize( $value ): array {
		$value = is_array( $value ) ? $value : array();
		return array(
			'enabled'      => ! empty( $value['enabled'] ),
			'per_source'   => max( 0, min( 100, (int) ( $value['per_source'] ?? 3 ) ) ),
			'per_official' => max( 0, min( 100, (int) ( $value['per_official'] ?? 2 ) ) ),
			'per_section'  => max( 0, min( 100, (int) ( $value['per_section'] ?? 6 ) ) ),
			'mix'          => ! empty( $value['mix'] ),
			'window_days'  => max( 1, min( 30, (int) ( $value['window_days'] ?? 3 ) ) ),
		);
	}

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'pre_get_posts', array( self::class, 'limit_main_query' ) );
		add_filter( 'the_posts', array( self::class, 'mix_page' ), 10, 2 );
		add_action( 'save_post_post', array( self::class, 'flush' ) );
		add_action( 'deleted_post', array( self::class, 'flush' ) );
		add_action( 'update_option_' . self::OPTION, array( self::class, 'flush' ) );
		add_filter( 'factchecker_repair_tasks', array( self::class, 'add_task' ) );
		add_filter( 'factchecker_repair_run_leadsource', static fn( $count, $apply ) => self::backfill( (bool) $apply ), 10, 2 );
	}

	/**
	 * Forgets the list of hidden posts.
	 */
	public static function flush(): void {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * Lead source and "several outlets" from the articles of an event.
	 *
	 * @param array<int,array<string,mixed>> $articles Articles of the event, oldest first.
	 * @return array{source:int,multi:bool}
	 */
	public static function lead( array $articles ): array {
		$source     = 0;
		$publishers = array();
		foreach ( $articles as $article ) {
			if ( 0 === $source && (int) ( $article['source_id'] ?? 0 ) > 0 ) {
				$source = (int) $article['source_id'];
			}
			$name = \Factchecker\Grouping\Text::fold( (string) ( $article['publisher'] ?? '' ) );
			if ( '' !== $name ) {
				$publishers[ $name ] = true;
			} elseif ( (int) ( $article['source_id'] ?? 0 ) > 0 ) {
				$publishers[ 's' . (int) $article['source_id'] ] = true;
			}
		}
		return array(
			'source' => $source,
			'multi'  => count( $publishers ) >= 2,
		);
	}

	/**
	 * Stores lead source and the several-outlets mark on a post.
	 *
	 * @param int $post_id  Post.
	 * @param int $event_id Event.
	 */
	public static function tag_post( int $post_id, int $event_id ): void {
		$lead = self::lead( Store::event_articles( $event_id ) );
		update_post_meta( $post_id, '_fc_lead_source', $lead['source'] );
		update_post_meta( $post_id, '_fc_multi', $lead['multi'] ? 1 : 0 );
		SourceArchive::assign( $post_id, $lead['source'] );
	}

	/**
	 * Decides which posts to hide.
	 *
	 * @param array<int,array{id:int,source:int,section:string,exempt:bool,expired?:bool}> $rows        Posts, newest first.
	 * @param callable                                                       $source_limit Source id => limit (0 = none).
	 * @param int                                                            $per_section  Limit per section (0 = none).
	 * @return int[] Ids to hide.
	 */
	public static function hidden( array $rows, callable $source_limit, int $per_section ): array {
		$by_source = array();
		$by_sec    = array();
		$hidden    = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row['expired'] ) ) {
				$hidden[] = $row['id'];
				continue;
			}
			if ( $row['exempt'] ) {
				continue;
			}
			$limit   = $row['source'] > 0 ? (int) $source_limit( $row['source'] ) : 0;
			$section = $row['section'];
			$over_s  = $limit > 0 && ( $by_source[ $row['source'] ] ?? 0 ) >= $limit;
			$over_c  = $per_section > 0 && '' !== $section && ( $by_sec[ $section ] ?? 0 ) >= (int) apply_filters( 'factchecker_section_limit', $per_section, $section, $section );
			if ( $over_s || $over_c ) {
				$hidden[] = $row['id'];
				continue;
			}
			if ( $row['source'] > 0 ) {
				$by_source[ $row['source'] ] = ( $by_source[ $row['source'] ] ?? 0 ) + 1;
			}
			if ( '' !== $section ) {
				$by_sec[ $section ] = ( $by_sec[ $section ] ?? 0 ) + 1;
			}
		}
		return $hidden;
	}

	/**
	 * Reorders a page so that two posts of one source do not follow each other
	 * when a later post of another source can move up.
	 *
	 * @param array<int,array{id:int,source:int}> $items Posts of a page in display order.
	 * @return int[] Ids in the new order.
	 */
	public static function mix( array $items ): array {
		$out  = array();
		$rest = array_values( $items );
		$last = -1;
		while ( $rest ) {
			$pick = 0;
			if ( $rest[0]['source'] > 0 && $rest[0]['source'] === $last ) {
				foreach ( $rest as $i => $item ) {
					if ( $item['source'] !== $last ) {
						$pick = $i;
						break;
					}
				}
			}
			$item  = array_splice( $rest, $pick, 1 )[0];
			$out[] = $item['id'];
			$last  = $item['source'];
		}
		return $out;
	}

	/**
	 * Applies limits to a list of posts (for lists in blocks and shortcodes).
	 *
	 * @param int[] $ids         Post ids, newest first.
	 * @param int   $per_source  Maximum per source (0 = none).
	 * @param int   $per_section Maximum per section (0 = none).
	 * @param bool  $mix         Separate posts of one source.
	 * @return int[]
	 */
	public static function limit_list( array $ids, int $per_source, int $per_section, bool $mix ): array {
		$now    = time();
		$events = array();
		$rows   = array();
		foreach ( $ids as $id ) {
			$events[ $id ] = (int) get_post_meta( $id, '_fc_event_id', true );
		}
		$expired = array_flip( Store::expired_event_ids( array_values( $events ), $now ) );
		foreach ( $ids as $id ) {
			$path   = (string) get_post_meta( $id, '_fc_section_path', true );
			$rows[] = array(
				'id'      => (int) $id,
				'source'  => (int) get_post_meta( $id, '_fc_lead_source', true ),
				'section' => '' === $path ? '' : trim( explode( Categories::SEPARATOR, $path )[0] ),
				'exempt'  => (bool) get_post_meta( $id, '_fc_multi', true ) || (int) get_post_meta( $id, '_fc_breaking_until', true ) > $now,
				'expired' => isset( $expired[ $events[ $id ] ] ),
			);
		}
		$hidden = self::hidden( $rows, static fn( int $source_id ): int => $source_id > 0 ? $per_source : 0, $per_section );
		$rows   = array_values( array_filter( $rows, static fn( array $r ): bool => ! in_array( $r['id'], $hidden, true ) ) );
		return $mix ? self::mix( $rows ) : array_column( $rows, 'id' );
	}

	/**
	 * Limit of a source: its own setting, else the default for authorities, else the general one.
	 *
	 * @param int $source_id Source post.
	 */
	public static function source_limit( int $source_id ): int {
		$s    = self::settings();
		$own  = get_post_meta( $source_id, 'fc_display_limit', true );
		$base = 'official' === (string) get_post_meta( $source_id, 'fc_genre', true ) ? $s['per_official'] : $s['per_source'];
		$val  = '' !== (string) $own ? max( 0, (int) $own ) : $base;
		/**
		 * Filters the front page limit of a source (0 = no limit).
		 *
		 * @param int $val       Limit.
		 * @param int $source_id Source post id.
		 */
		return (int) apply_filters( 'factchecker_source_limit', $val, $source_id );
	}

	/**
	 * Weight of a source (1 = normal). Weights only shape hints, order and mix, never the rating.
	 *
	 * @param int $source_id Source post id.
	 */
	public static function source_weight( int $source_id ): float {
		/**
		 * Filters the weight of a source.
		 *
		 * @param float $weight    Weight, default 1.
		 * @param int   $source_id Source post id.
		 */
		return (float) apply_filters( 'factchecker_source_weight', 1.0, $source_id );
	}

	/**
	 * Ids of the posts to hide on the front page (cached).
	 *
	 * @return int[]
	 */
	public static function hidden_ids(): array {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) ) {
			return array_map( 'intval', $cached );
		}
		$s       = self::settings();
		$ids     = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'posts_per_page'         => self::MAX_POSTS,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_key'               => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only posts of events.
				'date_query'             => array(
			array(
			'after'  => gmdate( 'Y-m-d H:i:s', time() - $s['window_days'] * DAY_IN_SECONDS ),
			'column' => 'post_date_gmt',
				),
			),
			)
		);
		$rows    = array();
		$now     = time();
		$expired = array_flip( Store::expired_posts( $now, $ids ) );
		foreach ( $ids as $id ) {
			$path   = (string) get_post_meta( $id, '_fc_section_path', true );
			$top    = '' === $path ? '' : trim( explode( Categories::SEPARATOR, $path )[0] );
			$rows[] = array(
				'id'      => (int) $id,
				'source'  => (int) get_post_meta( $id, '_fc_lead_source', true ),
				'section' => $top,
				'exempt'  => (bool) get_post_meta( $id, '_fc_multi', true ) || (int) get_post_meta( $id, '_fc_breaking_until', true ) > $now,
				'expired' => isset( $expired[ (int) $id ] ),
			);
		}
		$hidden = self::hidden( $rows, array( self::class, 'source_limit' ), $s['per_section'] );
		set_transient( self::TRANSIENT, $hidden, 15 * MINUTE_IN_SECONDS );
		return $hidden;
	}

	/**
	 * Whether the limits apply to this query: the main query of the posts page.
	 *
	 * @param \WP_Query $query Query.
	 */
	private static function applies( \WP_Query $query ): bool {
		return ! is_admin() && $query->is_main_query() && $query->is_home() && ! $query->is_search() && self::settings()['enabled'];
	}

	/**
	 * Hides the posts over the limit on the posts page.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function limit_main_query( $query ): void {
		if ( ! $query instanceof \WP_Query || ! self::applies( $query ) ) {
			return;
		}
		$hidden = self::hidden_ids();
		/**
		 * Filters the posts hidden on the front page.
		 *
		 * @param int[] $hidden Post ids.
		 */
		$hidden = array_map( 'intval', (array) apply_filters( 'factchecker_limit_posts', $hidden ) );
		if ( $hidden ) {
			$query->set( 'post__not_in', array_merge( (array) $query->get( 'post__not_in' ), $hidden ) );
		}
	}

	/**
	 * Mixes the posts of one page.
	 *
	 * @param \WP_Post[] $posts Posts.
	 * @param \WP_Query  $query Query.
	 * @return \WP_Post[]
	 */
	public static function mix_page( $posts, $query ) {
		if ( ! is_array( $posts ) || count( $posts ) < 3 || ! $query instanceof \WP_Query || ! self::applies( $query ) || ! self::settings()['mix'] ) {
			return $posts;
		}
		$by_id = array();
		$items = array();
		foreach ( $posts as $post ) {
			$by_id[ $post->ID ] = $post;
			$items[]            = array(
				'id'     => (int) $post->ID,
				'source' => (int) get_post_meta( $post->ID, '_fc_lead_source', true ),
			);
		}
		return array_map( static fn( int $id ) => $by_id[ $id ], self::mix( $items ) );
	}

	/**
	 * Repair task: stores lead source and several-outlets mark on older posts, a batch per click.
	 *
	 * @param array<string,array{label:string,text:string}> $tasks Tasks.
	 * @return array<string,array{label:string,text:string}>
	 */
	public static function add_task( array $tasks ): array {
		$tasks['leadsource'] = array(
			'label' => __( 'Record the lead source of posts', 'cross-source-fact-check' ),
			'text'  => __( 'Older posts need it for the limits on the front page. Up to 300 posts per click; repeat until nothing is left.', 'cross-source-fact-check' ),
		);
		return $tasks;
	}

	/**
	 * Posts of events without a recorded lead source.
	 *
	 * @param int $limit Maximum number.
	 * @return int[]
	 */
	public static function missing( int $limit ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'              => 'post',
					'post_status'            => 'any',
					'posts_per_page'         => $limit,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- batch job.
						array(
							'key'     => '_fc_event_id',
							'compare' => 'EXISTS',
						),
						array(
							'key'     => '_fc_lead_source',
							'compare' => 'NOT EXISTS',
						),
					),
				)
			)
		);
	}

	/**
	 * Runs the backfill.
	 *
	 * @param bool $apply False only counts.
	 * @return int Posts changed (or that would change in this batch).
	 */
	public static function backfill( bool $apply ): int {
		$ids = self::missing( 300 );
		if ( $apply ) {
			foreach ( $ids as $id ) {
				self::tag_post( $id, (int) get_post_meta( $id, '_fc_event_id', true ) );
			}
			self::flush();
		}
		return count( $ids );
	}
}
