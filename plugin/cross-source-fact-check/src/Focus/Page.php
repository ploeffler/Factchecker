<?php
/**
 * Output of focus topics: header of the archive page (image, period, numbers,
 * filter), block and shortcode [factchecker_focus slug] with the timeline of
 * events, and the list of running focus topics.
 *
 * @package Factchecker
 */

namespace Factchecker\Focus;

use Factchecker\Data\Store;
use Factchecker\Display\EventList;
use Factchecker\Display\Frontend;
use Factchecker\Publish\Categories;

defined( 'ABSPATH' ) || exit;

/**
 * Renders focus topic pages.
 */
final class Page {

	private const MAX_POSTS = 300;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
		add_action( 'loop_start', array( self::class, 'archive_header' ) );
		add_action( 'pre_get_posts', array( self::class, 'archive_filters' ) );
	}

	/**
	 * Shortcodes and blocks.
	 */
	public static function init(): void {
		add_shortcode( 'factchecker_focus', array( self::class, 'render' ) );
		add_shortcode( 'factchecker_focus_running', array( self::class, 'running' ) );
		add_shortcode( 'factchecker_focus_cards', array( self::class, 'cards' ) );
		wp_register_script( 'factchecker-focus-block', plugins_url( 'assets/focus-block.js', FACTCHECKER_FILE ), array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-components', 'wp-block-editor', 'wp-server-side-render' ), FACTCHECKER_VERSION, true );
		wp_set_script_translations( 'factchecker-focus-block', 'cross-source-fact-check', FACTCHECKER_DIR . 'languages' );
		register_block_type(
			'factchecker/focus',
			array(
				'editor_script'   => 'factchecker-focus-block',
				'style'           => Frontend::STYLE,
				'render_callback' => array( self::class, 'render' ),
				'attributes'      => array(
					'slug'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'count' => array(
						'type'    => 'number',
						'default' => 20,
					),
				),
			)
		);
		register_block_type(
			'factchecker/focus-running',
			array(
				'editor_script'   => 'factchecker-focus-block',
				'style'           => Frontend::STYLE,
				'render_callback' => array( self::class, 'running' ),
			)
		);
	}

	/**
	 * Numbers of a focus topic: events, reports and the share of claims backed by sources.
	 *
	 * @param int $term_id Term.
	 * @return array{events:int,reports:int,backed:string}
	 */
	public static function stats( int $term_id ): array {
		$cached = get_transient( 'fc_focus_stats_' . $term_id );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$ids     = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'posts_per_page'         => self::MAX_POSTS,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one focus topic.
					array(
						'taxonomy' => Focus::TAXONOMY,
						'field'    => 'term_id',
						'terms'    => $term_id,
					),
				),
			)
		);
		$reports = 0;
		$events  = array();
		foreach ( $ids as $id ) {
			$reports += (int) get_post_meta( $id, '_fc_article_count', true );
			$event    = (int) get_post_meta( $id, '_fc_event_id', true );
			if ( $event ) {
				$events[] = $event;
			}
		}
		$claims = $events ? Store::claims_of( $events ) : array();
		$all    = 0;
		$backed = 0;
		foreach ( $claims as $list ) {
			foreach ( $list as $claim ) {
				++$all;
				$backed += in_array( (string) $claim->rating, array( 'multiple', 'official', 'single' ), true ) ? 1 : 0;
			}
		}
		$stats = array(
			'events'  => count( $ids ),
			'reports' => $reports,
			'backed'  => $all ? $backed . '/' . $all : '',
		);
		set_transient( 'fc_focus_stats_' . $term_id, $stats, 10 * MINUTE_IN_SECONDS );
		return $stats;
	}

	/**
	 * Header of a focus topic: image, period, status and numbers.
	 *
	 * @param \WP_Term $term Focus topic.
	 */
	public static function header( \WP_Term $term ): string {
		$image  = (string) get_term_meta( $term->term_id, 'fc_image_url', true );
		$from   = (string) get_term_meta( $term->term_id, 'fc_from', true );
		$to     = (string) get_term_meta( $term->term_id, 'fc_to', true );
		$status = (string) get_term_meta( $term->term_id, 'fc_status', true );
		$run    = Rules::running( $status, Focus::time_of( $to, true ), time() );
		$stats  = self::stats( (int) $term->term_id );
		$html   = '<header class="fc-focus-head">';
		if ( '' !== $image ) {
			$html .= '<img class="fc-focus-image" src="' . esc_url( $image ) . '" alt="" loading="lazy">';
		}
		$parts = array( $run ? esc_html__( 'running', 'cross-source-fact-check' ) : esc_html__( 'closed', 'cross-source-fact-check' ) );
		if ( '' !== $from || '' !== $to ) {
			$parts[] = esc_html( ( '' !== $from ? mysql2date( get_option( 'date_format' ), $from ) : '' ) . ' – ' . ( '' !== $to ? mysql2date( get_option( 'date_format' ), $to ) : '' ) );
		}
		/* translators: %d: number of events */
		$parts[] = esc_html( sprintf( _n( '%d event', '%d events', $stats['events'], 'cross-source-fact-check' ), $stats['events'] ) );
		/* translators: %d: number of reports */
		$parts[] = esc_html( sprintf( _n( '%d report', '%d reports', $stats['reports'], 'cross-source-fact-check' ), $stats['reports'] ) );
		if ( '' !== $stats['backed'] ) {
			/* translators: %s: claims backed, e.g. 12/15 */
			$parts[] = esc_html( sprintf( __( 'claims backed: %s', 'cross-source-fact-check' ), $stats['backed'] ) );
		}
		$html .= '<p class="fc-focus-meta">' . implode( ' · ', $parts ) . '</p>';
		return $html . '</header>';
	}

	/**
	 * Header and filter above the posts of a focus topic archive.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function archive_header( $query ): void {
		static $done = false;
		if ( $done || ! $query instanceof \WP_Query || ! $query->is_main_query() || ! $query->is_tax( Focus::TAXONOMY ) ) {
			return;
		}
		$term = get_queried_object();
		if ( ! $term instanceof \WP_Term ) {
			return;
		}
		$done = true;
		Frontend::enqueue();
		echo self::header( $term ) . self::filter_form(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
	}

	/**
	 * Rating, country and period filter of the archive (plain GET form).
	 */
	private static function filter_form(): string {
		$rating  = isset( $_GET['fc_rating'] ) ? sanitize_title( wp_unslash( (string) $_GET['fc_rating'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public filter.
		$country = isset( $_GET['fc_country'] ) ? sanitize_title( wp_unslash( (string) $_GET['fc_country'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$days    = isset( $_GET['fc_days'] ) ? (int) $_GET['fc_days'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$html    = '<form class="fc-events-filter fc-focus-filter" method="get" role="search" aria-label="' . esc_attr__( 'Filter events', 'cross-source-fact-check' ) . '">';
		foreach ( array(
			'fc_rating'  => array( __( 'Rating', 'cross-source-fact-check' ), Categories::RATING_TAX, $rating ),
			'fc_country' => array( __( 'Country', 'cross-source-fact-check' ), Categories::REGION_TAX, $country ),
		) as $name => list( $label, $taxonomy, $current ) ) {
			$html .= '<label>' . esc_html( $label ) . '<select name="' . esc_attr( $name ) . '"><option value="">' . esc_html__( 'All', 'cross-source-fact-check' ) . '</option>';
			foreach ( (array) get_terms( array( 'taxonomy' => $taxonomy ) ) as $term ) {
				if ( $term instanceof \WP_Term ) {
					$html .= '<option value="' . esc_attr( $term->slug ) . '"' . selected( $current, $term->slug, false ) . '>' . esc_html( $term->name ) . '</option>';
				}
			}
			$html .= '</select></label>';
		}
		$html .= '<label>' . esc_html__( 'Period', 'cross-source-fact-check' ) . '<select name="fc_days"><option value="0">' . esc_html__( 'All', 'cross-source-fact-check' ) . '</option>';
		foreach ( array( 7, 30, 90 ) as $d ) {
			/* translators: %d: number of days */
			$html .= '<option value="' . $d . '"' . selected( $days, $d, false ) . '>' . esc_html( sprintf( __( 'Last %d days', 'cross-source-fact-check' ), $d ) ) . '</option>';
		}
		return $html . '</select></label><button type="submit">' . esc_html__( 'Filter', 'cross-source-fact-check' ) . '</button></form>';
	}

	/**
	 * Applies the filter to the archive query.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function archive_filters( $query ): void {
		if ( ! $query instanceof \WP_Query || is_admin() || ! $query->is_main_query() || ! $query->is_tax( Focus::TAXONOMY ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public read-only filter.
		$tax = (array) $query->get( 'tax_query' );
		foreach ( array(
			'fc_rating'  => Categories::RATING_TAX,
			'fc_country' => Categories::REGION_TAX,
		) as $param => $taxonomy ) {
			$slug = isset( $_GET[ $param ] ) ? sanitize_title( wp_unslash( (string) $_GET[ $param ] ) ) : '';
			if ( '' !== $slug ) {
				$tax[] = array(
					'taxonomy' => $taxonomy,
					'field'    => 'slug',
					'terms'    => $slug,
				);
			}
		}
		if ( $tax ) {
			$query->set( 'tax_query', $tax );
		}
		$days = isset( $_GET['fc_days'] ) ? max( 0, min( 3650, (int) $_GET['fc_days'] ) ) : 0;
		// phpcs:enable
		if ( $days > 0 ) {
			$query->set(
				'date_query',
				array(
					array(
						'after'  => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
						'column' => 'post_date_gmt',
					),
				)
			);
		}
	}

	/**
	 * Block and shortcode: header and timeline of one focus topic.
	 *
	 * @param array|string $atts Attributes slug, count.
	 */
	public static function render( $atts = array() ): string {
		$atts = array_merge(
			array(
				'slug'  => '',
				'count' => 20,
			),
			is_array( $atts ) ? $atts : array()
		);
		$term = get_term_by( 'slug', sanitize_title( (string) $atts['slug'] ), Focus::TAXONOMY );
		if ( ! $term instanceof \WP_Term ) {
			return '';
		}
		Frontend::enqueue();
		$html = '<section class="fc-focus"><h2 class="fc-focus-title">' . esc_html( $term->name ) . '</h2>' . self::header( $term );
		if ( '' !== $term->description ) {
			$html .= '<div class="fc-focus-description">' . wp_kses_post( wpautop( $term->description ) ) . '</div>';
		}
		$html .= EventList::render(
			array(
				'count'   => (int) $atts['count'],
				'filters' => true,
				'focus'   => $term->slug,
			)
		);
		$html .= '<p><a href="' . esc_url( (string) get_term_link( $term ) ) . '">' . esc_html__( 'Open the focus topic page', 'cross-source-fact-check' ) . '</a></p>';
		return $html . '</section>';
	}

	/**
	 * Running focus topics with posts, the one with the most posts first (not the closed, ended or empty ones).
	 *
	 * @return \WP_Term[]
	 */
	public static function running_terms(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => Focus::TAXONOMY,
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		$found = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$to = Focus::time_of( (string) get_term_meta( $term->term_id, 'fc_to', true ), true );
			if ( Rules::running( (string) get_term_meta( $term->term_id, 'fc_status', true ), $to, time() ) ) {
				$found[] = $term;
			}
		}
		return $found;
	}

	/**
	 * Block and shortcode: list of the running focus topics.
	 */
	public static function running(): string {
		$items = '';
		foreach ( self::running_terms() as $term ) {
			$items .= '<li><a href="' . esc_url( (string) get_term_link( $term ) ) . '">' . esc_html( $term->name ) . '</a> <span class="fc-muted">(' . (int) $term->count . ')</span></li>';
		}
		return '' === $items ? '' : '<ul class="fc-focus-running">' . $items . '</ul>';
	}

	/**
	 * Text-only cards of the focus topics, e.g. below the front page grid.
	 * Shortcode [factchecker_focus_cards count="6"]: topics with most reports first.
	 *
	 * @param array<string,mixed>|string $atts Attributes.
	 * @return string
	 */
	public static function cards( $atts = array() ): string {
		$atts  = array_merge(
			array( 'count' => 6 ),
			is_array( $atts ) ? $atts : array()
		);
		$terms = get_terms(
			array(
				'taxonomy'   => Focus::TAXONOMY,
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => max( 1, (int) $atts['count'] ),
			)
		);
		if ( ! is_array( $terms ) || array() === $terms ) {
			return '';
		}
		Frontend::enqueue();
		$items = '';
		foreach ( $terms as $term ) {
			$stats  = self::stats( (int) $term->term_id );
			$detail = sprintf(
				/* translators: %d: number of reports. */
				_n( '%d report', '%d reports', (int) $stats['reports'], 'cross-source-fact-check' ),
				(int) $stats['reports']
			);
			if ( '' !== (string) $stats['backed'] ) {
				/* translators: %s: claims backed by sources, e.g. 3/5. */
				$detail .= ' · ' . sprintf( __( '%s backed', 'cross-source-fact-check' ), (string) $stats['backed'] );
			}
			$items .= '<li class="fc-focus-card"><a href="' . esc_url( (string) get_term_link( $term ) ) . '"><span class="fc-focus-card__name">' . esc_html( $term->name ) . '</span><span class="fc-focus-card__meta fc-muted">' . esc_html( $detail ) . '</span></a></li>';
		}
		return '<ul class="fc-focus-cards">' . $items . '</ul>';
	}
}
