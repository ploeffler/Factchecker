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
use Factchecker\Fetch\Url;
use Factchecker\Grouping\Text;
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
		add_shortcode( 'factchecker_focus_home', array( self::class, 'home' ) );
		wp_register_script( 'factchecker-focus-block', plugins_url( 'assets/focus-block.js', FACTCHECKER_FILE ), array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-components', 'wp-block-editor', 'wp-server-side-render' ), FACTCHECKER_VERSION, true );
		wp_set_script_translations( 'factchecker-focus-block', 'cross-source-fact-check', FACTCHECKER_DIR . 'languages' );
		register_block_type(
			'factchecker/focus',
			array(
				'editor_script'   => 'factchecker-focus-block',
				'style'           => Frontend::STYLE,
				'render_callback' => array( self::class, 'render' ),
				'attributes'      => array(
					'slug'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'count'   => array(
						'type'    => 'number',
						'default' => 50,
					),
					'design'  => array(
						'type'    => 'string',
						'default' => 'b',
					),
					'visible' => array(
						'type'    => 'number',
						'default' => 0,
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
				'attributes'      => self::running_attributes(),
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
	 * Image address of a focus topic ("" when none is set or it is no public address).
	 * The only place the term field is read: the header, the block and the
	 * featured image of a post of this topic all take it from here.
	 *
	 * @param \WP_Term $term Focus topic.
	 */
	public static function image_url( \WP_Term $term ): string {
		$url = (string) get_term_meta( $term->term_id, 'fc_image_url', true );
		return '' !== $url && Url::allowed( $url ) ? $url : '';
	}

	/**
	 * Header of a focus topic: image, period, status and numbers.
	 *
	 * @param \WP_Term $term Focus topic.
	 */
	public static function header( \WP_Term $term ): string {
		$image  = self::image_url( $term );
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
	 * Attributes of the block and shortcode: slug, count (total limit of events),
	 * design and visible (rows above the accordion, 0 for all events without one).
	 *
	 * @param array<string,mixed>|string $atts Attributes.
	 * @return array{slug:string,count:int,design:string,visible:int}
	 */
	public static function atts( $atts ): array {
		$atts = array_merge(
			array(
				'slug'    => '',
				'count'   => 20,
				'design'  => 'b',
				'visible' => 0,
			),
			is_array( $atts ) ? $atts : array()
		);
		return array(
			'slug'    => (string) $atts['slug'],
			'count'   => (int) $atts['count'],
			'design'  => self::design( $atts ),
			'visible' => max( 0, (int) $atts['visible'] ),
		);
	}

	/**
	 * Block and shortcode: header and timeline of one focus topic. Layout B is
	 * rendered; the design choice is emitted as a class on the section.
	 *
	 * Shortcode [factchecker_focus slug="ukraine-krieg" count="20" design="a|b|c" visible="0"]:
	 * count is the total limit of events, visible the number of rows above the
	 * accordion, 0 (the default) shows every event without an accordion.
	 *
	 * @param array|string $atts Attributes slug, count, design, visible.
	 */
	public static function render( $atts = array() ): string {
		$atts = self::atts( $atts );
		$term = get_term_by( 'slug', sanitize_title( $atts['slug'] ), Focus::TAXONOMY );
		if ( ! $term instanceof \WP_Term ) {
			return '';
		}
		Frontend::enqueue();
		list( $lead, $rest ) = self::summary_parts( (string) $term->description );
		$html                = '<section class="fc-focus fc-focus--' . esc_attr( $atts['design'] ) . '">' . self::block_header( $term, $lead );
		if ( '' !== $rest ) {
			$html .= '<div class="fc-focus-description">' . wp_kses_post( wpautop( $rest ) ) . '</div>';
		}
		$html .= EventList::render(
			array(
				'count'   => $atts['count'],
				'filters' => true,
				'focus'   => $term->slug,
				'visible' => $atts['visible'],
			)
		);
		$html .= '<p><a href="' . esc_url( (string) get_term_link( $term ) ) . '">' . esc_html__( 'Open the focus topic page', 'cross-source-fact-check' ) . '</a></p>';
		return $html . '</section>';
	}

	/**
	 * Design of the focus block: layout A, B or C. B (picture on the left, events
	 * across the full width) is the recommended one and the default; an unknown
	 * value falls back to it.
	 *
	 * @param array<string,mixed> $atts Attributes.
	 * @return string One of "a", "b", "c".
	 */
	public static function design( array $atts ): string {
		$design = strtolower( trim( (string) ( $atts['design'] ?? '' ) ) );
		return in_array( $design, array( 'a', 'b', 'c' ), true ) ? $design : 'b';
	}

	/**
	 * Header of the block: picture, title and the opening two to three sentences of
	 * the summary. The status line is left out. Layouts B and C place the picture
	 * beside the text, layout A above it (see the stylesheet).
	 *
	 * @param \WP_Term $term Focus topic.
	 * @param string   $lead Opening sentences of the summary, empty if there is none.
	 */
	private static function block_header( \WP_Term $term, string $lead ): string {
		$image = self::image_url( $term );
		$html  = '<header class="fc-focus-head">';
		if ( '' !== $image ) {
			$html .= '<img class="fc-focus-image" src="' . esc_url( $image ) . '" alt="" loading="lazy">';
		}
		$html .= '<div class="fc-focus-head__text"><h2 class="fc-focus-title">' . esc_html( $term->name ) . '</h2>';
		if ( '' !== $lead ) {
			$html .= '<p class="fc-focus-lead">' . esc_html( $lead ) . '</p>';
		}
		return $html . '</div></header>';
	}

	/**
	 * Opening two to three sentences of a summary and the rest. Short texts keep
	 * every sentence they have, so nothing is cut off. A text with HTML stays
	 * whole, so a lead never carries a broken tag; then no lead is shown and the
	 * whole summary stays below unchanged.
	 *
	 * @param string $text Summary, usually the description of the focus topic.
	 * @return array{0:string,1:string} Opening sentences and the rest.
	 */
	public static function summary_parts( string $text ): array {
		$text = trim( $text );
		if ( '' === $text ) {
			return array( '', '' );
		}
		if ( wp_strip_all_tags( $text ) !== $text ) {
			return array( '', $text );
		}
		$units = Text::sentence_units( $text );
		if ( 2 > count( $units ) ) {
			return array( $text, '' );
		}
		$take   = min( 3, count( $units ) );
		$offset = 0;
		$end    = 0;
		for ( $i = 0; $i < $take; $i++ ) {
			$sentence = rtrim( (string) $units[ $i ], '.!?' );
			$found    = '' === $sentence ? false : mb_strpos( $text, $sentence, $offset );
			if ( false === $found ) {
				return array( $text, '' );
			}
			$offset = $found + mb_strlen( $sentence );
			$end    = $offset;
		}
		$total = mb_strlen( $text );
		while ( $end < $total && in_array( mb_substr( $text, $end, 1 ), array( '.', '!', '?' ), true ) ) {
			++$end;
		}
		$lead = trim( mb_substr( $text, 0, $end ) );
		$rest = trim( mb_substr( $text, $end ) );
		return '' === $lead || '' === $rest ? array( $text, '' ) : array( $lead, $rest );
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
	 * Block attributes of the running topics: the fields of the focus list without the status,
	 * with the plain list as the default layout.
	 *
	 * @return array<string,array{type:string,default:mixed}>
	 */
	public static function running_attributes(): array {
		$attributes = array();
		foreach ( FocusList::FIELDS as $name => $field ) {
			if ( 'status' === $name ) {
				continue;
			}
			$attributes[ $name ] = array(
				'type'    => $field['type'],
				'default' => $field['default'],
			);
		}
		$attributes['layout']['default'] = 'simple';
		$attributes['count']['default']  = 50;
		return $attributes;
	}

	/**
	 * Which layout the running topics use: "simple" (plain list, the classic output) or
	 * grid, list, cards. A shortcode with appearance attributes but no layout gets the grid.
	 *
	 * @param array<string,mixed> $atts Attributes.
	 * @return string
	 */
	public static function running_layout( array $atts ): string {
		$layout = (string) ( $atts['layout'] ?? '' );
		if ( in_array( $layout, array( 'grid', 'list', 'cards' ), true ) ) {
			return $layout;
		}
		if ( '' === $layout && array_intersect( array_keys( $atts ), array( 'image', 'image_shape', 'columns', 'subtitle', 'title', 'date' ) ) ) {
			return 'grid';
		}
		return 'simple';
	}

	/**
	 * Running focus topics: shortcode [factchecker_focus_running] and block. Without appearance
	 * attributes a plain list; with layout="grid|list|cards" the options of
	 * [factchecker_focus_list] apply (see FocusList::FIELDS).
	 *
	 * @param array<string,mixed>|string $atts Attributes.
	 * @return string
	 */
	public static function running( $atts = array() ): string {
		$atts   = is_array( $atts ) ? $atts : array();
		$layout = self::running_layout( $atts );
		if ( 'simple' !== $layout ) {
			return FocusList::render(
				array_merge(
					$atts,
					array(
						'layout' => $layout,
						'status' => 'running',
					)
				)
			);
		}
		$terms = self::running_terms();
		if ( isset( $atts['count'] ) ) {
			$terms = array_slice( $terms, 0, max( 1, (int) $atts['count'] ) );
		}
		$show  = ! isset( $atts['count_show'] ) || ! in_array( $atts['count_show'], array( false, '0', 'no', 'false' ), true );
		$items = '';
		foreach ( $terms as $term ) {
			$items .= '<li><a href="' . esc_url( (string) get_term_link( $term ) ) . '">' . esc_html( $term->name ) . '</a>' . ( $show ? ' <span class="fc-muted">(' . (int) $term->count . ')</span>' : '' ) . '</li>';
		}
		return '' === $items ? '' : '<ul class="fc-focus-running">' . $items . '</ul>';
	}

	/**
	 * Section for the front page, placed below the grid: two rows of two topic cards
	 * (titles only, at most five each), then two wide cards (image left, title right,
	 * a box with at most five titles beside it). An article appears only once in it,
	 * and the newest articles of the grid above are left out.
	 *
	 * Shortcode [factchecker_focus_home grid="10"]; grid is the number of cards above.
	 *
	 * @param array<string,mixed>|string $atts Attributes.
	 * @return string
	 */
	public static function home( $atts = array() ): string {
		$atts  = array_merge(
			array( 'grid' => 10 ),
			is_array( $atts ) ? $atts : array()
		);
		$used  = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'posts_per_page'         => max( 0, (int) $atts['grid'] ),
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);
		$used  = array_map( 'intval', is_array( $used ) ? $used : array() );
		$used  = array_values( array_unique( array_merge( $used, \Factchecker\Display\HomeFeed::shown_ids() ) ) );
		$terms = get_terms(
			array(
				'taxonomy'   => Focus::TAXONOMY,
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		if ( ! is_array( $terms ) || array() === $terms ) {
			return '';
		}
		Frontend::enqueue();

		// Each topic gets its own list of up to five titles; an article already used is skipped.
		$lists = array();
		foreach ( $terms as $term ) {
			if ( count( $lists ) >= 6 ) {
				break;
			}
			$query = new \WP_Query(
				array(
					'post_type'              => 'post',
					'post_status'            => 'publish',
					'posts_per_page'         => 5,
					'post__not_in'           => $used,
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one focus topic.
						array(
							'taxonomy' => Focus::TAXONOMY,
							'field'    => 'term_id',
							'terms'    => (int) $term->term_id,
						),
					),
				)
			);
			if ( ! $query->have_posts() ) {
				continue;
			}
			$posts   = $query->posts;
			$ids     = array_map( 'intval', wp_list_pluck( $posts, 'ID' ) );
			$used    = array_merge( $used, $ids );
			$lists[] = array(
				'term'  => $term,
				'posts' => $posts,
			);
		}
		if ( count( $lists ) < 2 ) {
			return '';
		}

		$pairs = array_slice( $lists, 0, 4 );
		$wide  = array_slice( $lists, 4, 2 );

		$html  = '<div class="fc-focus-home">';
		$html .= '<div class="fc-focus-pairs">';
		foreach ( $pairs as $block ) {
			$html .= self::topic_card( $block['term'], $block['posts'] );
		}
		$html .= '</div>';
		foreach ( $wide as $block ) {
			$html .= self::wide_card( $block['term'], $block['posts'] );
		}
		$html .= '</div>';
		return $html;
	}

	/**
	 * Topic card with the titles of up to five articles.
	 *
	 * @param \WP_Term  $term  Topic.
	 * @param \WP_Post[] $posts Articles.
	 * @return string
	 */
	private static function topic_card( \WP_Term $term, array $posts ): string {
		$items = '';
		foreach ( $posts as $post ) {
			$items .= '<li><a href="' . esc_url( (string) get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a></li>';
		}
		return '<section class="fc-focus-topic"><h3><a href="' . esc_url( (string) get_term_link( $term ) ) . '">' . esc_html( $term->name ) . '</a></h3><ul>' . $items . '</ul></section>';
	}

	/**
	 * Wide card: image and topic title on the left, a box with up to five titles on the right.
	 *
	 * @param \WP_Term  $term  Topic.
	 * @param \WP_Post[] $posts Articles.
	 * @return string
	 */
	private static function wide_card( \WP_Term $term, array $posts ): string {
		$image = '';
		foreach ( $posts as $post ) {
			if ( has_post_thumbnail( $post ) ) {
				$image = get_the_post_thumbnail(
					$post,
					'medium_large',
					array(
						'alt'     => '',
						'loading' => 'lazy',
					)
				);
				break;
			}
		}
		$items = '';
		foreach ( $posts as $post ) {
			$items .= '<li><a href="' . esc_url( (string) get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a></li>';
		}
		return '<section class="fc-focus-wide"><a class="fc-focus-wide__media" href="' . esc_url( (string) get_term_link( $term ) ) . '">' . $image . '</a><h3 class="fc-focus-wide__title"><a href="' . esc_url( (string) get_term_link( $term ) ) . '">' . esc_html( $term->name ) . '</a></h3><ul class="fc-focus-wide__list">' . $items . '</ul></section>';
	}
}
