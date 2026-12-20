<?php
/**
 * Related reports: the course of a story (previous and next post), the focus
 * topic and similar posts by a score of stored data. The result is cached per
 * post and recalculated when the post is published or after a few hours.
 * No AI calls.
 *
 * @package Factchecker
 */

namespace Factchecker\Related;

use Factchecker\Data\Store;
use Factchecker\Focus\Focus;
use Factchecker\Keywords\Tags;
use Factchecker\Publish\Categories;
use Factchecker\Publish\Renderer;

defined( 'ABSPATH' ) || exit;

/**
 * Calculation and output.
 */
final class Related {

	public const OPTION   = 'factchecker_related';
	public const META     = '_fc_related';
	public const VERSION  = 1;
	private const MAX_SET = 200;
	private const TTL     = 6 * HOUR_IN_SECONDS;

	/**
	 * Settings with defaults.
	 *
	 * @return array{auto:bool,count:int,days:int,min:float}
	 */
	public static function settings(): array {
		$s = array_merge(
			array(
				'auto'  => true,
				'count' => 4,
				'days'  => 90,
				'min'   => Scorer::MIN_POINTS,
			),
			(array) get_option( self::OPTION, array() )
		);
		return array(
			'auto'  => (bool) $s['auto'],
			'count' => max( 1, min( 10, (int) $s['count'] ) ),
			'days'  => max( 0, min( 3650, (int) $s['days'] ) ),
			'min'   => max( 1.0, (float) $s['min'] ),
		);
	}

	/**
	 * Cleans the settings.
	 *
	 * @param mixed $value Submitted value.
	 * @return array<string,int|float|bool>
	 */
	public static function sanitize( $value ): array {
		$value = is_array( $value ) ? $value : array();
		return array(
			'auto'  => ! empty( $value['auto'] ),
			'count' => max( 1, min( 10, (int) ( $value['count'] ?? 4 ) ) ),
			'days'  => max( 0, min( 3650, (int) ( $value['days'] ?? 90 ) ) ),
			'min'   => max( 1.0, (float) ( $value['min'] ?? Scorer::MIN_POINTS ) ),
		);
	}

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_filter( 'the_content', array( self::class, 'on_content' ), 20 );
		add_filter( 'factchecker_repair_tasks', array( self::class, 'add_task' ) );
		add_filter( 'factchecker_repair_run_related', static fn( $count, $apply ) => self::backfill( (bool) $apply ), 10, 2 );
	}

	/**
	 * Features of a post for the score.
	 *
	 * @param int $post_id Post.
	 * @return array{tags:string[],section:string,sub:string,countries:string[],focus:int[],time:int}
	 */
	private static function features( int $post_id ): array {
		$names = wp_get_post_tags( $post_id, array( 'fields' => 'names' ) );
		$path  = (string) get_post_meta( $post_id, '_fc_section_path', true );
		$parts = '' === $path ? array() : array_map( 'trim', explode( trim( Categories::SEPARATOR ), $path ) );
		$ctry  = wp_get_object_terms( $post_id, Categories::REGION_TAX, array( 'fields' => 'slugs' ) );
		$focus = wp_get_object_terms( $post_id, Focus::TAXONOMY, array( 'fields' => 'ids' ) );
		return array(
			'tags'      => array_values( array_filter( array_map( array( Tags::class, 'key' ), is_array( $names ) ? $names : array() ) ) ),
			'section'   => (string) ( $parts[0] ?? '' ),
			'sub'       => count( $parts ) > 1 ? implode( '>', $parts ) : '',
			'countries' => is_array( $ctry ) ? array_map( 'strval', $ctry ) : array(),
			'focus'     => is_array( $focus ) ? array_map( 'intval', $focus ) : array(),
			'time'      => (int) get_post_time( 'U', true, $post_id ),
		);
	}

	/**
	 * Calculates the similar posts of a post (ids, best first).
	 *
	 * @param int $post_id Post.
	 * @return int[]
	 */
	public static function calculate( int $post_id ): array {
		$s    = self::settings();
		$args = array(
			'post_type'              => 'post',
			'post_status'            => 'publish',
			'posts_per_page'         => self::MAX_SET,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'post__not_in'           => array( $post_id ),
			'meta_key'               => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only event posts.
		);
		if ( $s['days'] > 0 ) {
			$args['date_query'] = array(
				array(
					'after'  => gmdate( 'Y-m-d H:i:s', time() - $s['days'] * DAY_IN_SECONDS ),
					'column' => 'post_date_gmt',
				),
			);
		}
		/**
		 * Filters the candidate posts of the related reports.
		 *
		 * @param int[] $ids     Post ids.
		 * @param int   $post_id Shown post.
		 */
		$ids  = array_map( 'intval', (array) apply_filters( 'factchecker_related_candidates', get_posts( $args ), $post_id ) );
		$post = self::features( $post_id );
		$set  = array();
		$uses = array();
		foreach ( $post['tags'] as $key ) {
			$uses[ $key ] = 1;
		}
		foreach ( $ids as $id ) {
			$set[ $id ] = self::features( $id );
			foreach ( array_unique( $set[ $id ]['tags'] ) as $key ) {
				$uses[ $key ] = ( $uses[ $key ] ?? 0 ) + 1;
			}
		}
		$total   = count( $ids ) + 1;
		$scores  = array();
		$times   = array();
		$sources = array();
		foreach ( $set as $id => $features ) {
			/**
			 * Filters the score of a candidate.
			 *
			 * @param float $score   Score.
			 * @param int   $post_id Shown post.
			 * @param int   $id      Candidate.
			 */
			$scores[ $id ]  = (float) apply_filters( 'factchecker_related_score', Scorer::score( $post, $features, $uses, $total ), $post_id, $id );
			$times[ $id ]   = $features['time'];
			$sources[ $id ] = (int) get_post_meta( $id, '_fc_lead_source', true );
		}
		return Scorer::rank( $scores, $times, $sources, $s['min'], 10 );
	}

	/**
	 * Stores the similar posts of a post.
	 *
	 * @param int $post_id Post.
	 * @return int[]
	 */
	public static function refresh( int $post_id ): array {
		$ids = self::calculate( $post_id );
		update_post_meta(
			$post_id,
			self::META,
			array(
				'v'   => self::VERSION,
				't'   => time(),
				'ids' => $ids,
			)
		);
		return $ids;
	}

	/**
	 * Similar posts from the cache; recalculated when missing or old, only published ones.
	 *
	 * @param int $post_id Post.
	 * @param int $limit   Number.
	 * @return int[]
	 */
	public static function similar( int $post_id, int $limit ): array {
		$cache = get_post_meta( $post_id, self::META, true );
		if ( ! is_array( $cache ) || (int) ( $cache['v'] ?? 0 ) !== self::VERSION || time() - (int) ( $cache['t'] ?? 0 ) > self::TTL ) {
			$ids = self::refresh( $post_id );
		} else {
			$ids = array_map( 'intval', (array) $cache['ids'] );
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( 'publish' === get_post_status( $id ) ) {
				$out[] = $id;
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		/**
		 * Filters the related reports shown.
		 *
		 * @param int[] $out     Post ids.
		 * @param int   $post_id Shown post.
		 */
		return array_map( 'intval', (array) apply_filters( 'factchecker_related_items', $out, $post_id ) );
	}

	/**
	 * Previous and next post of the story (published only).
	 *
	 * @param int $post_id Post.
	 * @return array{previous:int,next:int}
	 */
	public static function course( int $post_id ): array {
		$out = array(
			'previous' => (int) get_post_meta( $post_id, '_fc_previous_post', true ),
			'next'     => (int) get_post_meta( $post_id, '_fc_next_post', true ),
		);
		foreach ( $out as $key => $id ) {
			if ( $id && 'publish' !== get_post_status( $id ) ) {
				$out[ $key ] = 0;
			}
		}
		return $out;
	}

	/**
	 * "Continued with" line of the report.
	 *
	 * @param int $post_id Post.
	 */
	public static function forward_line( int $post_id ): string {
		$next = self::course( $post_id )['next'];
		if ( ! $next ) {
			return '';
		}
		return '<p class="fc-next"><em>' . esc_html__( 'Continued with:', 'cross-source-fact-check' ) . ' <a href="' . esc_url( (string) get_permalink( $next ) ) . '">' . esc_html( get_the_title( $next ) ) . '</a></em></p>';
	}

	/**
	 * Markup of the related reports of a post, empty without anything to show.
	 *
	 * @param int $post_id Post.
	 * @param int $count   Number of similar posts.
	 */
	public static function html( int $post_id, int $count ): string {
		$html  = '';
		$focus = wp_get_object_terms( $post_id, Focus::TAXONOMY );
		foreach ( is_array( $focus ) ? $focus : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				/* translators: 1: name of the focus topic, 2: number of events */
				$line  = sprintf( __( 'More on this focus topic: %1$s (%2$d)', 'cross-source-fact-check' ), $term->name, (int) $term->count );
				$html .= '<li class="fc-related-focus"><a href="' . esc_url( (string) get_term_link( $term ) ) . '">' . esc_html( $line ) . '</a></li>';
			}
		}
		$course = self::course( $post_id );
		foreach ( array(
			'previous' => __( 'Continued from:', 'cross-source-fact-check' ),
			'next'     => __( 'Continued with:', 'cross-source-fact-check' ),
		) as $key => $label ) {
			if ( $course[ $key ] ) {
				$html .= '<li class="fc-related-course">' . esc_html( $label ) . ' <a href="' . esc_url( (string) get_permalink( $course[ $key ] ) ) . '">' . esc_html( get_the_title( $course[ $key ] ) ) . '</a></li>';
			}
		}
		foreach ( self::similar( $post_id, max( 1, $count ) ) as $id ) {
			if ( in_array( $id, $course, true ) ) {
				continue;
			}
			$event  = Store::event( (int) get_post_meta( $id, '_fc_event_id', true ) );
			$rating = $event && 'checked' === $event->status && '' !== (string) $event->rating ? ' ' . Renderer::badge( (string) $event->rating ) : '';
			$html  .= '<li class="fc-related-similar"><a href="' . esc_url( (string) get_permalink( $id ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a> <span class="fc-muted"><time datetime="' . esc_attr( (string) get_the_time( 'c', $id ) ) . '">' . esc_html( (string) get_the_date( '', $id ) ) . '</time></span>' . $rating . '</li>';
		}
		return '' === $html ? '' : '<ul class="fc-side-list fc-related-list">' . $html . '</ul>';
	}

	/**
	 * Adds the forward link and, when enabled, the related reports to the report.
	 *
	 * @param mixed $content Content.
	 * @return mixed
	 */
	public static function on_content( $content ) {
		if ( ! is_string( $content ) || ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post_id = (int) get_the_ID();
		if ( ! $post_id || ! get_post_meta( $post_id, '_fc_event_id', true ) ) {
			return $content;
		}
		$content .= self::forward_line( $post_id );
		$s        = self::settings();
		if ( $s['auto'] && ! has_block( 'factchecker/related', $post_id ) && ! str_contains( $content, 'fc-side-related' ) ) {
			$list = self::html( $post_id, $s['count'] );
			if ( '' !== $list ) {
				\Factchecker\Display\Frontend::enqueue();
				$content .= '<aside class="fc-side fc-side-related"><h2 class="fc-side-title">' . esc_html__( 'Related reports', 'cross-source-fact-check' ) . '</h2>' . $list . '</aside>';
			}
		}
		return $content;
	}

	/**
	 * Repair task entry.
	 *
	 * @param array<string,array{label:string,text:string}> $tasks Tasks.
	 * @return array<string,array{label:string,text:string}>
	 */
	public static function add_task( array $tasks ): array {
		$tasks['related'] = array(
			'label' => __( 'Calculate related reports', 'cross-source-fact-check' ),
			'text'  => __( 'Calculates the related reports of posts that have none stored yet, 40 posts per click; repeat until nothing is left.', 'cross-source-fact-check' ),
		);
		return $tasks;
	}

	/**
	 * Posts without stored related reports.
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
					'post_status'            => 'publish',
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
							'key'     => self::META,
							'compare' => 'NOT EXISTS',
						),
					),
				)
			)
		);
	}

	/**
	 * Runs the backfill in a batch.
	 *
	 * @param bool $apply False only counts.
	 * @return int Posts in this batch.
	 */
	public static function backfill( bool $apply ): int {
		$ids = self::missing( 40 );
		if ( $apply ) {
			foreach ( $ids as $id ) {
				self::refresh( $id );
			}
		}
		return count( $ids );
	}
}
