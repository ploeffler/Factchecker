<?php
/**
 * Top keywords: block and shortcode [factchecker_keywords count days min].
 * The markup is the one of the core block "Tag Cloud", so theme styles apply;
 * the style variation "Chips" is shipped in frontend.css.
 *
 * @package Factchecker
 */

namespace Factchecker\Keywords;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the list.
 */
final class TopKeywords {

	public const DEFAULT_DAYS  = 7;
	public const DEFAULT_COUNT = 20;
	public const DEFAULT_MIN   = 2;
	private const MAX_POSTS    = 1000;

	/**
	 * Hooks block and shortcode.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
	}

	/**
	 * Registers shortcode and block.
	 */
	public static function init(): void {
		add_shortcode( 'factchecker_keywords', array( self::class, 'render' ) );
		wp_register_script( 'factchecker-keywords-block', plugins_url( 'assets/keywords-block.js', FACTCHECKER_FILE ), array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-server-side-render', 'wp-components', 'wp-block-editor' ), FACTCHECKER_VERSION, true );
		wp_set_script_translations( 'factchecker-keywords-block', 'cross-source-fact-check', FACTCHECKER_DIR . 'languages' );
		register_block_type(
			'factchecker/keywords',
			array(
				'editor_script'   => 'factchecker-keywords-block',
				'attributes'      => array(
					'count'  => array(
						'type'    => 'number',
						'default' => self::DEFAULT_COUNT,
					),
					'days'   => array(
						'type'    => 'number',
						'default' => self::DEFAULT_DAYS,
					),
					'min'    => array(
						'type'    => 'number',
						'default' => self::DEFAULT_MIN,
					),
					'number' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'render_callback' => array( self::class, 'render' ),
			)
		);
	}

	/**
	 * The keywords to show: at least $min posts, most posts first, ties alphabetical.
	 *
	 * @param array<string,array{name:string,count:int,id:int}> $tally Keyword key => data.
	 * @param int                                               $min   Minimum number of posts.
	 * @param int                                               $count Maximum number of keywords.
	 * @return array<int,array{name:string,count:int,id:int}>
	 */
	public static function select( array $tally, int $min, int $count ): array {
		$rows = array_values( array_filter( $tally, static fn( array $t ): bool => $t['count'] >= max( 1, $min ) ) );
		usort(
			$rows,
			static fn( array $a, array $b ): int => array( $b['count'], mb_strtolower( $a['name'] ) ) <=> array( $a['count'], mb_strtolower( $b['name'] ) )
		);
		return array_slice( $rows, 0, max( 1, $count ) );
	}

	/**
	 * Posts per keyword within the period (0 days: all time).
	 *
	 * @param int $days Period in days.
	 * @return array<string,array{name:string,count:int,id:int}>
	 */
	public static function tally( int $days ): array {
		$args = array(
			'post_type'              => 'post',
			'post_status'            => 'publish',
			'posts_per_page'         => self::MAX_POSTS,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'meta_key'               => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only posts of events.
		);
		if ( $days > 0 ) {
			$args['date_query'] = array(
				array(
					'after'     => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
					'inclusive' => true,
					'column'    => 'post_date_gmt',
				),
			);
		}
		$ids = get_posts( $args );
		if ( ! $ids ) {
			return array();
		}
		$tally = array();
		foreach ( wp_get_object_terms( $ids, 'post_tag', array( 'fields' => 'all_with_object_id' ) ) as $term ) {
			if ( is_wp_error( $term ) ) {
				continue;
			}
			$tid = (int) $term->term_id;
			if ( ! isset( $tally[ $tid ] ) ) {
				$tally[ $tid ] = array(
					'name'  => (string) $term->name,
					'count' => 0,
					'id'    => $tid,
				);
			}
			++$tally[ $tid ]['count'];
		}
		return $tally;
	}

	/**
	 * Markup, empty without keywords.
	 *
	 * @param array|string $atts Shortcode or block attributes: count, days, min, number.
	 */
	public static function render( $atts = array() ): string {
		$atts  = array_merge(
			array(
				'count'  => self::DEFAULT_COUNT,
				'days'   => self::DEFAULT_DAYS,
				'min'    => self::DEFAULT_MIN,
				'number' => false,
			),
			is_array( $atts ) ? $atts : array()
		);
		$count = max( 1, min( 100, (int) $atts['count'] ) );
		$days  = max( 0, (int) $atts['days'] );
		$min   = max( 1, (int) $atts['min'] );
		$show  = filter_var( $atts['number'], FILTER_VALIDATE_BOOLEAN );
		$key   = 'fc_kw_' . md5( $count . '|' . $days . '|' . $min );
		$rows  = get_transient( $key );
		if ( ! is_array( $rows ) ) {
			$rows = self::select( self::tally( $days ), $min, $count );
			set_transient( $key, $rows, 10 * MINUTE_IN_SECONDS );
		}
		if ( ! $rows ) {
			return '';
		}
		$tags = array();
		foreach ( $rows as $row ) {
			$tags[] = (object) array(
				'term_id' => $row['id'],
				'id'      => $row['id'],
				'name'    => $row['name'],
				'slug'    => (string) get_term_field( 'slug', $row['id'], 'post_tag' ),
				'link'    => (string) get_term_link( (int) $row['id'], 'post_tag' ),
				'count'   => $row['count'],
			);
		}
		$cloud = wp_generate_tag_cloud(
			$tags,
			array(
				'smallest'   => 0.9,
				'largest'    => 1.6,
				'unit'       => 'rem',
				'number'     => $count,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'show_count' => $show ? 1 : 0,
			)
		);
		wp_enqueue_style( 'factchecker-frontend' );
		return '<p class="wp-block-tag-cloud fc-keywords is-style-chips">' . $cloud . '</p>';
	}
}
