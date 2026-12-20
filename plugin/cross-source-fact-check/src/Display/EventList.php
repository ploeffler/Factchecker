<?php
/**
 * Event list for visitors: the latest checked events with rating, claims
 * and coverage, as block, shortcode and widget. Visitors can filter by
 * section, rating and country.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

use Factchecker\Data\Store;
use Factchecker\Publish\Categories;
use Factchecker\Publish\Renderer;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the event list.
 */
final class EventList {

	public const SHORTCODE = 'factchecker_events';
	public const BLOCK     = 'factchecker/events';

	/**
	 * Ratings that count as "backed by sources".
	 */
	private const BACKED = array( 'multiple', 'official', 'single' );

	/**
	 * Hooks block, shortcode and widget.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
		add_action( 'widgets_init', array( self::class, 'widget' ) );
	}

	/**
	 * Registers shortcode and block.
	 */
	public static function init(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) );
		wp_register_script( 'factchecker-events-block', plugins_url( 'assets/events-block.js', FACTCHECKER_FILE ), array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-components', 'wp-block-editor', 'wp-server-side-render' ), FACTCHECKER_VERSION, true );
		wp_set_script_translations( 'factchecker-events-block', 'cross-source-fact-check', FACTCHECKER_DIR . 'languages' );
		register_block_type(
			self::BLOCK,
			array(
				'editor_script'   => 'factchecker-events-block',
				'style'           => Frontend::STYLE,
				'render_callback' => array( self::class, 'block' ),
				'attributes'      => array(
					'count'       => array(
						'type'    => 'number',
						'default' => 10,
					),
					'filters'     => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'style'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'ressort'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'rating'      => array(
						'type'    => 'string',
						'default' => '',
					),
					'country'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'tag'         => array(
						'type'    => 'string',
						'default' => '',
					),
					'days'        => array(
						'type'    => 'number',
						'default' => 0,
					),
					'focus'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'per_source'  => array(
						'type'    => 'number',
						'default' => 0,
					),
					'per_ressort' => array(
						'type'    => 'number',
						'default' => 0,
					),
					'mix'         => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Registers the classic widget.
	 */
	public static function widget(): void {
		register_widget( EventsWidget::class );
	}

	/**
	 * Shortcode [factchecker_events count="10" filters="1" ressort="" rating="" country="" style="" tag="" days="0" focus=""]; style is mixed, a, b or c, empty for the setting; tag takes keyword slugs separated by commas, days limits the period, focus is the slug of a focus topic.
	 *
	 * @param array<string,string>|string $atts Attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'count'       => 10,
				'filters'     => '1',
				'ressort'     => '',
				'rating'      => '',
				'country'     => '',
				'style'       => '',
				'tag'         => '',
				'days'        => 0,
				'focus'       => '',
				'per_source'  => 0,
				'per_ressort' => 0,
				'mix'         => '0',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);
		return self::render(
			array(
				'count'       => (int) $atts['count'],
				'filters'     => ! in_array( strtolower( (string) $atts['filters'] ), array( '0', 'false', 'no', '' ), true ),
				'ressort'     => (string) $atts['ressort'],
				'rating'      => (string) $atts['rating'],
				'country'     => (string) $atts['country'],
				'style'       => (string) $atts['style'],
				'tag'         => (string) $atts['tag'],
				'days'        => (int) $atts['days'],
				'focus'       => (string) $atts['focus'],
				'per_source'  => (int) $atts['per_source'],
				'per_ressort' => (int) $atts['per_ressort'],
				'mix'         => ! in_array( strtolower( (string) $atts['mix'] ), array( '0', 'false', 'no', '' ), true ),
			)
		);
	}

	/**
	 * Block render callback.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 */
	public static function block( array $attributes ): string {
		return self::render(
			array(
				'count'       => (int) ( $attributes['count'] ?? 10 ),
				'filters'     => ! empty( $attributes['filters'] ),
				'style'       => (string) ( $attributes['style'] ?? '' ),
				'ressort'     => (string) ( $attributes['ressort'] ?? '' ),
				'rating'      => (string) ( $attributes['rating'] ?? '' ),
				'country'     => (string) ( $attributes['country'] ?? '' ),
				'tag'         => (string) ( $attributes['tag'] ?? '' ),
				'days'        => (int) ( $attributes['days'] ?? 0 ),
				'focus'       => (string) ( $attributes['focus'] ?? '' ),
				'per_source'  => (int) ( $attributes['per_source'] ?? 0 ),
				'per_ressort' => (int) ( $attributes['per_ressort'] ?? 0 ),
				'mix'         => ! empty( $attributes['mix'] ),
			)
		);
	}

	/**
	 * Filter values: fixed ones from the settings win over the visitor's choice.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return array{ressort:string,rating:string,country:string,tag:string,days:int,focus:string}
	 */
	public static function filters( array $args ): array {
		$values = array();
		foreach ( array(
			'ressort' => 'fc_ressort',
			'rating'  => 'fc_rating',
			'country' => 'fc_country',
		) as $key => $param ) {
			$fixed = sanitize_title( (string) ( $args[ $key ] ?? '' ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only filter.
			$asked          = ! empty( $args['filters'] ) && isset( $_GET[ $param ] ) ? sanitize_title( wp_unslash( (string) $_GET[ $param ] ) ) : '';
			$values[ $key ] = '' !== $fixed ? $fixed : $asked;
		}
		// Fixed by the page author only, the visitor cannot change them.
		$values['tag']   = implode( ',', array_filter( array_map( 'sanitize_title', explode( ',', (string) ( $args['tag'] ?? '' ) ) ) ) );
		$values['days']  = max( 0, min( 3650, (int) ( $args['days'] ?? 0 ) ) );
		$values['focus'] = sanitize_title( (string) ( $args['focus'] ?? '' ) );
		return $values;
	}

	/**
	 * Query arguments for the posts of the list.
	 *
	 * @param int                                              $count   Number of events.
	 * @param array<string,mixed> $filters Filter slugs: ressort, rating, country; fixed: tag (comma list), days, focus.
	 * @return array<string,mixed>
	 */
	public static function query_args( int $count, array $filters ): array {
		$args = array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'posts_per_page'      => max( 1, min( 50, $count ) ),
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
			'meta_key'            => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only event posts.
		);
		$tax  = array();
		if ( '' !== $filters['rating'] ) {
			$tax[] = array(
				'taxonomy' => Categories::RATING_TAX,
				'field'    => 'slug',
				'terms'    => $filters['rating'],
			);
		}
		if ( '' !== $filters['country'] ) {
			$tax[] = array(
				'taxonomy' => Categories::REGION_TAX,
				'field'    => 'slug',
				'terms'    => $filters['country'],
			);
		}
		if ( '' !== (string) ( $filters['focus'] ?? '' ) ) {
			$tax[] = array(
				'taxonomy' => \Factchecker\Focus\Focus::TAXONOMY,
				'field'    => 'slug',
				'terms'    => (string) $filters['focus'],
			);
		}
		if ( '' !== (string) ( $filters['tag'] ?? '' ) ) {
			$args['tag_slug__in'] = explode( ',', (string) $filters['tag'] );
		}
		if ( (int) ( $filters['days'] ?? 0 ) > 0 ) {
			$args['date_query'] = array(
				array(
					'after'  => gmdate( 'Y-m-d H:i:s', time() - (int) $filters['days'] * DAY_IN_SECONDS ),
					'column' => 'post_date_gmt',
				),
			);
		}
		if ( $tax ) {
			$args['tax_query'] = $tax; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- filter chosen by the visitor.
		}
		if ( '' !== $filters['ressort'] ) {
			$args['category_name'] = $filters['ressort'];
		}
		return $args;
	}

	/**
	 * Claims backed by sources, as "2/3".
	 *
	 * @param array<int,object> $claims Claims of one event.
	 */
	public static function backed( array $claims ): string {
		if ( ! $claims ) {
			return '';
		}
		$backed = count( array_filter( $claims, static fn( $c ): bool => in_array( (string) $c->rating, self::BACKED, true ) ) );
		return $backed . '/' . count( $claims );
	}

	/**
	 * The list.
	 *
	 * @param array<string,mixed> $args count, filters, ressort, rating, country, style.
	 */
	public static function render( array $args ): string {
		Frontend::enqueue();
		$filters = self::filters( $args );
		$count   = (int) ( $args['count'] ?? 10 );
		$limited = (int) ( $args['per_source'] ?? 0 ) > 0 || (int) ( $args['per_ressort'] ?? 0 ) > 0 || ! empty( $args['mix'] );
		$posts   = get_posts( self::query_args( $limited ? min( 50, $count * 3 ) : $count, $filters ) );
		if ( $limited && $posts ) {
			$by_id = array();
			foreach ( $posts as $post ) {
				$by_id[ $post->ID ] = $post;
			}
			$ids   = Limits::limit_list( array_keys( $by_id ), max( 0, (int) ( $args['per_source'] ?? 0 ) ), max( 0, (int) ( $args['per_ressort'] ?? 0 ) ), ! empty( $args['mix'] ) );
			$posts = array_map( static fn( int $id ) => $by_id[ $id ], array_slice( $ids, 0, max( 1, min( 50, $count ) ) ) );
		}
		$html = '<div class="fc-events ' . esc_attr( Style::css_class( (string) ( $args['style'] ?? '' ) ) ) . '">';
		if ( ! empty( $args['filters'] ) ) {
			$html .= self::form( $filters, $args );
		}
		if ( ! $posts ) {
			$html .= '<p class="fc-empty">' . esc_html__( 'No checked events match.', 'cross-source-fact-check' ) . '</p></div>';
			return $html;
		}
		$events = array();
		foreach ( $posts as $post ) {
			$events[ $post->ID ] = (int) get_post_meta( $post->ID, '_fc_event_id', true );
		}
		$claims = Store::claims_of( array_values( array_filter( $events ) ) );
		$html  .= '<table><thead><tr><th scope="col">' . esc_html__( 'Event', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Rating', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Claims backed', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Outlets', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Time', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $posts as $post ) {
			$event     = $events[ $post->ID ] ? Store::event( $events[ $post->ID ] ) : null;
			$checked   = $event && 'checked' === $event->status && '' !== (string) $event->rating;
			$rating    = $checked ? Renderer::badge( (string) $event->rating ) : Renderer::badge( '' );
			$countries = wp_get_post_terms( $post->ID, Categories::REGION_TAX, array( 'fields' => 'names' ) );
			$outlets   = $event ? (string) (int) $event->publisher_count : '';
			if ( is_array( $countries ) && $countries ) {
				$outlets .= ( '' !== $outlets ? ' · ' : '' ) . implode( ' ', $countries );
			}
			$html .= '<tr><td class="fc-events-title"><a href="' . esc_url( get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>' . self::basis_badge( $post->ID ) . '</td>';
			$html .= '<td>' . $rating . '</td>';
			$html .= '<td class="fc-nowrap">' . esc_html( self::backed( $claims[ $events[ $post->ID ] ] ?? array() ) ) . '</td>';
			$html .= '<td class="fc-nowrap">' . esc_html( $outlets ) . '</td>';
			$html .= '<td class="fc-nowrap"><time datetime="' . esc_attr( get_the_time( 'c', $post ) ) . '">' . esc_html( self::when( $post ) ) . '</time></td></tr>';
		}
		$html .= '</tbody></table>';
		$html .= '<p class="fc-disclaimer">' . esc_html__( 'Automatic consistency and evidence check across the sources listed, not an independent determination of truth.', 'cross-source-fact-check' ) . '</p>';
		return $html . '</div>';
	}

	/**
	 * Badge for posts written from teasers or metadata only.
	 *
	 * @param int $post_id Post id.
	 */
	private static function basis_badge( int $post_id ): string {
		$notice = \Factchecker\Fetch\Tier::basis_notice( (string) get_post_meta( $post_id, '_fc_basis', true ) );
		return '' === $notice ? '' : ' <span class="fc-basis-badge" style="font-size:.8em;border:1px solid currentColor;border-radius:3px;padding:0 .35em;white-space:nowrap">' . esc_html( $notice ) . '</span>';
	}

	/**
	 * Time of a post: only the time today, else date and time.
	 *
	 * @param \WP_Post $post Post.
	 */
	private static function when( \WP_Post $post ): string {
		$today = wp_date( 'Y-m-d' ) === get_the_time( 'Y-m-d', $post );
		return (string) get_the_time( $today ? 'H:i' : 'j.n. H:i', $post );
	}

	/**
	 * Filter form; filters fixed by the site owner are left out.
	 *
	 * @param array{ressort:string,rating:string,country:string} $filters Current values.
	 * @param array<string,mixed>                                $args    Arguments.
	 */
	private static function form( array $filters, array $args ): string {
		$fields = array();
		if ( empty( $args['ressort'] ) ) {
			$parent   = (int) get_option( Categories::PARENT_OPTION, 0 );
			$terms    = get_terms(
				array(
					'taxonomy'   => 'category',
					'hide_empty' => true,
					'parent'     => $parent,
					'exclude'    => array_filter( array( Categories::breaking( false ) ) ),
				)
			);
			$fields[] = array( 'fc_ressort', __( 'Section', 'cross-source-fact-check' ), $terms, $filters['ressort'] );
		}
		if ( empty( $args['rating'] ) ) {
			$fields[] = array( 'fc_rating', __( 'Rating', 'cross-source-fact-check' ), get_terms( array( 'taxonomy' => Categories::RATING_TAX ) ), $filters['rating'] );
		}
		if ( empty( $args['country'] ) ) {
			$fields[] = array( 'fc_country', __( 'Country', 'cross-source-fact-check' ), get_terms( array( 'taxonomy' => Categories::REGION_TAX ) ), $filters['country'] );
		}
		$html = '<form class="fc-events-filter" method="get" role="search" aria-label="' . esc_attr__( 'Filter events', 'cross-source-fact-check' ) . '">';
		foreach ( $fields as $field ) {
			list( $name, $label, $terms, $current ) = $field;
			$html                                  .= '<label>' . esc_html( $label ) . '<select name="' . esc_attr( $name ) . '"><option value="">' . esc_html__( 'All', 'cross-source-fact-check' ) . '</option>';
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$html .= '<option value="' . esc_attr( $term->slug ) . '"' . selected( $current, $term->slug, false ) . '>' . esc_html( $term->name ) . '</option>';
			}
			$html .= '</select></label>';
		}
		return $html . '<button type="submit">' . esc_html__( 'Filter', 'cross-source-fact-check' ) . '</button></form>';
	}
}
