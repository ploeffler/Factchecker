<?php
/**
 * Main area of the front page: rows that alternate between three cards, a list of
 * five titles across all columns, and a block of four cards. Each article appears once.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the alternating front page feed [factchecker_home_feed rows="3"].
 */
final class HomeFeed {

	/** @var int[] Article ids shown by the feed on this request. */
	private static array $shown = array();

	/** Rows of one cycle: cards in three columns, list of five titles, block of four cards. */
	private const CYCLE = array( 'cards3', 'list5', 'cards4' );

	/**
	 * Hooks the shortcode.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
	}

	/**
	 * Registers the shortcode.
	 */
	public static function init(): void {
		add_shortcode( 'factchecker_home_feed', array( self::class, 'render' ) );
	}

	/**
	 * Article ids the feed has shown on this request.
	 *
	 * @return int[]
	 */
	public static function shown_ids(): array {
		return self::$shown;
	}

	/**
	 * Renders the feed.
	 *
	 * @param array<string,mixed>|string $atts Attributes: rows is the number of rows to show.
	 * @return string
	 */
	public static function render( $atts = array() ): string {
		$atts = array_merge(
			array( 'rows' => 9 ),
			is_array( $atts ) ? $atts : array()
		);
		$rows = max( 1, (int) $atts['rows'] );

		// Needed articles: 3 + 5 + 4 per cycle of rows.
		$per_cycle = 3 + 5 + 4;
		$cycles    = (int) ceil( $rows / count( self::CYCLE ) );
		$posts     = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'posts_per_page'         => $cycles * $per_cycle,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'orderby'                => 'date',
				'order'                  => 'DESC',
			)
		);
		if ( array() === $posts ) {
			return '';
		}
		Frontend::enqueue();

		$queue = array_values( $posts );
		// Articles already shown by an earlier section of this page are left out.
		$queue = array_values( array_filter( $queue, static fn( $post ) => ! in_array( (int) $post->ID, self::$shown, true ) ) );
		$html  = '<div class="fc-feed">';
		for ( $row = 0; $row < $rows && array() !== $queue; $row++ ) {
			$kind = self::CYCLE[ $row % count( self::CYCLE ) ];
			$size = 'list5' === $kind ? 5 : ( 'cards4' === $kind ? 4 : 3 );
			$take = array_splice( $queue, 0, $size );
			if ( array() === $take ) {
				break;
			}
			self::$shown = array_merge( self::$shown, array_map( static fn( $post ) => (int) $post->ID, $take ) );
			$html       .= self::row( $kind, $take );
		}
		$html .= '</div>';
		return $html;
	}

	/**
	 * One row of the feed.
	 *
	 * @param string     $kind  Row type.
	 * @param \WP_Post[] $posts Articles of the row.
	 * @return string
	 */
	private static function row( string $kind, array $posts ): string {
		if ( 'list5' === $kind ) {
			$items = '';
			foreach ( $posts as $post ) {
				$sub    = wp_trim_words( wp_strip_all_tags( (string) get_the_excerpt( $post ) ), 35 );
				$date   = get_the_date( '', $post );
				$items .= '<li><a class="fc-feed-list__title" href="' . esc_url( (string) get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a><span class="fc-feed-list__date">' . esc_html( $date ) . '</span>' . ( '' !== $sub ? '<span class="fc-feed-list__sub">' . esc_html( $sub ) . '</span>' : '' ) . '</li>';
			}
			return '<ul class="fc-feed-list">' . $items . '</ul>';
		}
		$cards = '';
		foreach ( $posts as $post ) {
			$cards .= self::card( $post );
		}
		$class = 'cards4' === $kind ? 'fc-feed-row fc-feed-row--four' : 'fc-feed-row fc-feed-row--three';
		return '<div class="' . $class . '">' . $cards . '</div>';
	}

	/**
	 * One article card with image and title.
	 *
	 * @param \WP_Post $post Article.
	 * @return string
	 */
	private static function card( \WP_Post $post ): string {
		$image = has_post_thumbnail( $post ) ? get_the_post_thumbnail(
			$post,
			'medium_large',
			array(
				'alt'     => '',
				'loading' => 'lazy',
				'class'   => 'fc-feed-card__img',
			)
		) : '';
		return '<article class="fc-feed-card"><a class="fc-feed-card__media" href="' . esc_url( (string) get_permalink( $post ) ) . '">' . $image . '</a><h3 class="fc-feed-card__title"><a href="' . esc_url( (string) get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a></h3><time class="fc-feed-card__date" datetime="' . esc_attr( get_the_date( 'c', $post ) ) . '">' . esc_html( get_the_date( '', $post ) ) . '</time></article>';
	}
}
