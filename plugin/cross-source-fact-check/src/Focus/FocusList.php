<?php
/**
 * Overview of the focus topics: shortcode [factchecker_focus_list] and block factchecker/focus-list.
 * Shortcode attributes and block settings use the same fields (see self::FIELDS).
 *
 * @package Factchecker
 */

namespace Factchecker\Focus;

use Factchecker\Display\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Lists focus topics with options for content, order, looks and columns.
 */
final class FocusList {

	public const SHORTCODE = 'factchecker_focus_list';
	public const BLOCK     = 'factchecker/focus-list';

	/**
	 * Fields with their type and default. Shortcode attributes and block attributes share these.
	 *
	 * @var array<string,array{type:string,default:int|string|bool}>
	 */
	public const FIELDS = array(
		'count'       => array(
			'type'    => 'number',
			'default' => 12,
		),
		'order'       => array(
			'type'    => 'string',
			'default' => 'reports',
		),
		'status'      => array(
			'type'    => 'string',
			'default' => 'all',
		),
		'layout'      => array(
			'type'    => 'string',
			'default' => 'grid',
		),
		'columns'     => array(
			'type'    => 'number',
			'default' => 3,
		),
		'image'       => array(
			'type'    => 'boolean',
			'default' => false,
		),
		'image_shape' => array(
			'type'    => 'string',
			'default' => 'wide',
		),
		'title'       => array(
			'type'    => 'boolean',
			'default' => true,
		),
		'subtitle'    => array(
			'type'    => 'boolean',
			'default' => false,
		),
		'count_show'  => array(
			'type'    => 'boolean',
			'default' => true,
		),
		'date'        => array(
			'type'    => 'boolean',
			'default' => false,
		),
	);

	/**
	 * Hooks the shortcode and the block.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
	}

	/**
	 * Registers the shortcode and the block.
	 */
	public static function init(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'render' ) );
		$attributes = array();
		foreach ( self::FIELDS as $name => $field ) {
			$attributes[ $name ] = array(
				'type'    => $field['type'],
				'default' => $field['default'],
			);
		}
		register_block_type(
			self::BLOCK,
			array(
				'editor_script'   => 'factchecker-focus-block',
				'style'           => Frontend::STYLE,
				'render_callback' => array( self::class, 'block' ),
				'attributes'      => $attributes,
			)
		);
	}

	/**
	 * Clean options. Unknown values fall back to the defaults.
	 *
	 * @param array<string,mixed> $atts Raw attributes (shortcode strings or block values).
	 * @return array<string,mixed>
	 */
	public static function options( array $atts ): array {
		$pick = static function ( string $name, array $allowed ) use ( $atts ) {
			$value = (string) ( $atts[ $name ] ?? self::FIELDS[ $name ]['default'] );
			return in_array( $value, $allowed, true ) ? $value : self::FIELDS[ $name ]['default'];
		};
		return array(
			'count'       => min( 50, max( 1, (int) ( $atts['count'] ?? self::FIELDS['count']['default'] ) ) ),
			'order'       => $pick( 'order', array( 'reports', 'recent', 'name' ) ),
			'status'      => $pick( 'status', array( 'all', 'running' ) ),
			'layout'      => $pick( 'layout', array( 'grid', 'list', 'cards' ) ),
			'columns'     => min( 4, max( 1, (int) ( $atts['columns'] ?? self::FIELDS['columns']['default'] ) ) ),
			'image'       => self::flag( $atts['image'] ?? false, false ),
			'image_shape' => $pick( 'image_shape', array( 'wide', 'square', 'round' ) ),
			'title'       => self::flag( $atts['title'] ?? true, true ),
			'subtitle'    => self::flag( $atts['subtitle'] ?? false, false ),
			'count_show'  => self::flag( $atts['count_show'] ?? true, true ),
			'date'        => self::flag( $atts['date'] ?? false, false ),
		);
	}

	/**
	 * Reads a yes or no value: true, 1, "1", "yes", "true" are yes; false, 0, "0", "no", "false", "" are no.
	 *
	 * @param mixed $value    Value.
	 * @param bool  $fallback Value when unknown.
	 * @return bool
	 */
	private static function flag( $value, bool $fallback ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		$text = strtolower( trim( (string) $value ) );
		if ( in_array( $text, array( '1', 'yes', 'true' ), true ) ) {
			return true;
		}
		if ( in_array( $text, array( '0', 'no', 'false', '' ), true ) ) {
			return false;
		}
		return $fallback;
	}

	/**
	 * Shortcode [factchecker_focus_list] with the attributes of FIELDS, e.g. count="12" order="recent" layout="list" image="1" image_shape="round".
	 *
	 * @param array<string,mixed>|string $atts Attributes.
	 * @return string
	 */
	public static function render( $atts = array() ): string {
		return self::markup( self::options( is_array( $atts ) ? $atts : array() ) );
	}

	/**
	 * Block render callback.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @return string
	 */
	public static function block( array $attributes ): string {
		return self::markup( self::options( $attributes ) );
	}

	/**
	 * Markup of the list.
	 *
	 * @param array<string,mixed> $opt Options from self::options().
	 * @return string
	 */
	public static function markup( array $opt ): string {
		$terms = get_terms(
			array(
				'taxonomy'   => Focus::TAXONOMY,
				'hide_empty' => true,
			)
		);
		if ( ! is_array( $terms ) || array() === $terms ) {
			return '';
		}
		$now  = time();
		$rows = array();
		foreach ( $terms as $term ) {
			$status = (string) get_term_meta( $term->term_id, 'fc_status', true );
			$to     = Focus::time_of( (string) get_term_meta( $term->term_id, 'fc_to', true ), true );
			if ( 'running' === $opt['status'] && ! Rules::running( $status, $to, $now ) ) {
				continue;
			}
			$latest = get_posts(
				array(
					'post_type'              => 'post',
					'post_status'            => 'publish',
					'posts_per_page'         => 1,
					'orderby'                => 'date',
					'order'                  => 'DESC',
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
			$rows[] = array(
				'term'   => $term,
				'count'  => (int) $term->count,
				'recent' => $latest ? (int) get_post_time( 'U', true, $latest[0] ) : 0,
				'latest' => $latest ? $latest[0] : null,
			);
		}
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $opt ): int {
				if ( 'recent' === $opt['order'] ) {
					return $b['recent'] <=> $a['recent'];
				}
				if ( 'name' === $opt['order'] ) {
					return strcasecmp( $a['term']->name, $b['term']->name );
				}
				return $b['count'] <=> $a['count'];
			}
		);
		$rows = array_slice( $rows, 0, $opt['count'] );
		if ( array() === $rows ) {
			return '';
		}
		Frontend::enqueue();

		$items = '';
		foreach ( $rows as $row ) {
			$items .= self::item( $row, $opt );
		}
		return '<ul class="fc-focus-list fc-focus-list--' . esc_attr( (string) $opt['layout'] ) . ' fc-focus-list--shape-' . esc_attr( (string) $opt['image_shape'] ) . ' fc-focus-list--cols-' . (int) $opt['columns'] . '">' . $items . '</ul>';
	}

	/**
	 * One entry of the list.
	 *
	 * @param array<string,mixed> $row Topic, count, recent, latest post.
	 * @param array<string,mixed> $opt Options.
	 * @return string
	 */
	private static function item( array $row, array $opt ): string {
		$link = esc_url( (string) get_term_link( $row['term'] ) );
		$out  = '<li class="fc-focus-list__item">';
		if ( $opt['image'] && $row['latest'] && has_post_thumbnail( $row['latest'] ) ) {
			$out .= '<a class="fc-focus-list__media" href="' . $link . '">' . get_the_post_thumbnail(
				$row['latest'],
				'medium_large',
				array(
					'alt'     => '',
					'loading' => 'lazy',
				)
			) . '</a>';
		}
		$out .= '<div class="fc-focus-list__text">';
		if ( $opt['title'] ) {
			$out .= '<a class="fc-focus-list__name" href="' . $link . '">' . esc_html( $row['term']->name ) . '</a>';
		}
		if ( $opt['subtitle'] && '' !== trim( (string) $row['term']->description ) ) {
			$out .= '<span class="fc-focus-list__sub">' . esc_html( wp_trim_words( wp_strip_all_tags( (string) $row['term']->description ), 22 ) ) . '</span>';
		}
		if ( $opt['count_show'] ) {
			$out .= '<span class="fc-focus-list__count fc-muted">' . esc_html(
				sprintf(
					/* translators: %d: number of reports of a focus topic. */
					_n( '%d report', '%d reports', $row['count'], 'cross-source-fact-check' ),
					$row['count']
				)
			) . '</span>';
		}
		if ( $opt['date'] && $row['recent'] ) {
			$out .= '<time class="fc-focus-list__date fc-muted" datetime="' . esc_attr( gmdate( 'c', $row['recent'] ) ) . '">' . esc_html( wp_date( get_option( 'date_format' ), $row['recent'] ) ) . '</time>';
		}
		$out .= '</div></li>';
		return $out;
	}
}
