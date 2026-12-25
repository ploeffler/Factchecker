<?php
/**
 * Main area of the front page: rows that alternate between cards and lists. Order,
 * kind, size, columns and visible parts of the rows come from shortcode attributes;
 * the block (see HomeFeedBlock) shares them. Each article appears once.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

use Factchecker\Focus\Focus;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the front page feed [factchecker_home_feed].
 */
final class HomeFeed {

	public const SHORTCODE = 'factchecker_home_feed';
	public const BLOCK     = 'factchecker/home-feed';

	/** Rows of one cycle when the author sets none: three cards, a list of five, four cards. */
	public const CYCLE = 'cards3,list5,cards4';

	/**
	 * Fields with their type and default. Shortcode attributes and block attributes share these.
	 *
	 * cycle lists the rows in their order, e.g. "cards3,list5,cards4": cards or list plus the
	 * number per row. image applies to card rows, columns to card rows alone (0 is automatic,
	 * the look of the default feed). subtitle "auto" keeps the look of the default feed:
	 * lists show the excerpt, cards do not. date, time, auto and source build the meta line:
	 * the date and the hour have a switch each, the marker of an automatically created post
	 * and the sections the post is filed in.
	 *
	 * @var array<string,array{type:string,default:int|string|bool}>
	 */
	public const FIELDS = array(
		'rows'     => array(
			'type'    => 'number',
			'default' => 9,
		),
		'cycle'    => array(
			'type'    => 'string',
			'default' => self::CYCLE,
		),
		'columns'  => array(
			'type'    => 'number',
			'default' => 0,
		),
		'image'    => array(
			'type'    => 'boolean',
			'default' => true,
		),
		'title'    => array(
			'type'    => 'boolean',
			'default' => true,
		),
		'subtitle' => array(
			'type'    => 'string',
			'default' => 'auto',
		),
		'date'     => array(
			'type'    => 'boolean',
			'default' => true,
		),
		'time'     => array(
			'type'    => 'boolean',
			'default' => true,
		),
		'auto'     => array(
			'type'    => 'boolean',
			'default' => true,
		),
		'source'   => array(
			'type'    => 'boolean',
			'default' => true,
		),
		'ressort'  => array(
			'type'    => 'string',
			'default' => '',
		),
		'focus'    => array(
			'type'    => 'string',
			'default' => '',
		),
	);

	private const MAX_ROWS = 30;

	private const MAX_COUNT = 12;

	/** @var int[] Article ids shown by the feed on this request. */
	private static array $shown = array();

	/**
	 * Hooks the shortcode and the block that shares its attributes.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
		HomeFeedBlock::register();
	}

	/**
	 * Registers the shortcode.
	 */
	public static function init(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'render' ) );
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
	 * Forgets the articles shown so far.
	 */
	public static function reset(): void {
		self::$shown = array();
	}

	/**
	 * Clean options. Unknown values fall back to the defaults.
	 *
	 * @param array<string,mixed> $atts Raw attributes (shortcode strings or block values).
	 * @return array<string,mixed>
	 */
	public static function options( array $atts ): array {
		$columns = (int) ( $atts['columns'] ?? self::FIELDS['columns']['default'] );

		return array(
			'rows'     => min( self::MAX_ROWS, max( 1, (int) ( $atts['rows'] ?? self::FIELDS['rows']['default'] ) ) ),
			'cycle'    => self::cycle_string( (string) ( $atts['cycle'] ?? self::FIELDS['cycle']['default'] ) ),
			'columns'  => $columns >= 2 ? min( 4, $columns ) : 0,
			'image'    => self::flag( $atts['image'] ?? self::FIELDS['image']['default'], true ),
			'title'    => self::flag( $atts['title'] ?? self::FIELDS['title']['default'], true ),
			'subtitle' => self::subtitle( $atts['subtitle'] ?? self::FIELDS['subtitle']['default'] ),
			'date'     => self::flag( $atts['date'] ?? self::FIELDS['date']['default'], true ),
			'time'     => self::flag( $atts['time'] ?? self::FIELDS['time']['default'], true ),
			'auto'     => self::flag( $atts['auto'] ?? self::FIELDS['auto']['default'], true ),
			'source'   => self::flag( $atts['source'] ?? self::FIELDS['source']['default'], true ),
			'ressort'  => sanitize_title( (string) ( $atts['ressort'] ?? '' ) ),
			'focus'    => sanitize_title( (string) ( $atts['focus'] ?? '' ) ),
		);
	}

	/**
	 * Rows the feed shows: the cycle repeated up to the number of rows.
	 *
	 * @param array<string,mixed> $opt Options from self::options().
	 * @return array<int,array{kind:string,count:int}>
	 */
	public static function plan( array $opt ): array {
		$cycle = self::parse_cycle( (string) $opt['cycle'] );
		$plan  = array();
		for ( $i = 0, $rows = (int) $opt['rows']; $i < $rows; $i++ ) {
			$plan[] = $cycle[ $i % count( $cycle ) ];
		}
		return $plan;
	}

	/**
	 * Shortcode [factchecker_home_feed] with the attributes of FIELDS, e.g. rows="6" cycle="cards3,list5" columns="4" image="0" time="1" auto="1" source="1".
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
	 * Markup of the feed.
	 *
	 * @param array<string,mixed> $opt Options from self::options().
	 * @return string
	 */
	public static function markup( array $opt ): string {
		return self::render_posts( get_posts( self::query_args( $opt ) ), $opt );
	}

	/**
	 * Query arguments for the articles of the feed.
	 *
	 * @param array<string,mixed> $opt Options from self::options().
	 * @return array<string,mixed>
	 */
	public static function query_args( array $opt ): array {
		$plan = self::plan( $opt );
		$args = array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => max( 1, array_sum( array_column( $plan, 'count' ) ) ),
			'no_found_rows'  => true,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		if ( '' !== $opt['ressort'] ) {
			$args['category_name'] = (string) $opt['ressort'];
		}
		if ( '' !== $opt['focus'] ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- filter chosen by the page author.
				array(
					'taxonomy' => Focus::TAXONOMY,
					'field'    => 'slug',
					'terms'    => (string) $opt['focus'],
				),
			);
		}
		return $args;
	}

	/**
	 * Markup of the feed for the articles of the query.
	 *
	 * @param \WP_Post[]          $posts Articles in the order they are shown.
	 * @param array<string,mixed> $opt   Options from self::options().
	 * @return string
	 */
	public static function render_posts( array $posts, array $opt ): string {
		if ( array() === $posts ) {
			return '';
		}
		Frontend::enqueue();

		// Articles already shown by an earlier section of this page are left out.
		$queue = array_values( array_filter( $posts, static fn( $post ) => ! in_array( (int) $post->ID, self::$shown, true ) ) );
		$html  = '<div class="fc-feed">';
		foreach ( self::plan( $opt ) as $row ) {
			$take = array_splice( $queue, 0, $row['count'] );
			if ( array() === $take ) {
				break;
			}
			self::$shown = array_merge( self::$shown, array_map( static fn( $post ) => (int) $post->ID, $take ) );
			$html       .= self::row( $row, $take, $opt );
		}
		return $html . '</div>';
	}

	/**
	 * One row of the feed.
	 *
	 * @param array{kind:string,count:int} $row   Kind and size of the row.
	 * @param \WP_Post[]                   $posts Articles of the row.
	 * @param array<string,mixed>          $opt   Options.
	 */
	private static function row( array $row, array $posts, array $opt ): string {
		if ( 'list' === $row['kind'] ) {
			$items = '';
			foreach ( $posts as $post ) {
				$items .= self::list_item( $post, $opt );
			}
			return '<ul class="fc-feed-list">' . $items . '</ul>';
		}
		$cards = '';
		foreach ( $posts as $post ) {
			$cards .= self::card( $post, $opt );
		}
		return '<div class="' . esc_attr( self::row_class( $row, $opt ) ) . '">' . $cards . '</div>';
	}

	/**
	 * Classes of a card row: the author's number of columns, else the look of the default feed.
	 *
	 * @param array{kind:string,count:int} $row Row.
	 * @param array<string,mixed>          $opt Options.
	 */
	private static function row_class( array $row, array $opt ): string {
		if ( (int) $opt['columns'] > 0 ) {
			return 'fc-feed-row fc-feed-row--cols-' . (int) $opt['columns'];
		}
		return 'fc-feed-row ' . ( $row['count'] >= 4 ? 'fc-feed-row--four' : 'fc-feed-row--three' );
	}

	/**
	 * One line of the list.
	 *
	 * @param \WP_Post            $post Article.
	 * @param array<string,mixed> $opt  Options.
	 */
	private static function list_item( \WP_Post $post, array $opt ): string {
		$item = '<li>';
		if ( self::shows( $opt, 'title', 'list' ) ) {
			$item .= '<a class="fc-feed-list__title" href="' . esc_url( (string) get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>';
		}
		$item .= self::meta( $post, $opt, 'list' );
		$sub   = self::excerpt( $post );
		if ( '' !== $sub && self::shows( $opt, 'subtitle', 'list' ) ) {
			$item .= '<span class="fc-feed-list__sub">' . esc_html( $sub ) . '</span>';
		}
		return $item . '</li>';
	}

	/**
	 * One article card.
	 *
	 * @param \WP_Post            $post Article.
	 * @param array<string,mixed> $opt  Options.
	 */
	private static function card( \WP_Post $post, array $opt ): string {
		$link = esc_url( (string) get_permalink( $post ) );
		$html = '';
		if ( self::shows( $opt, 'image', 'cards' ) && has_post_thumbnail( $post ) ) {
			$html .= '<a class="fc-feed-card__media" href="' . $link . '">' . get_the_post_thumbnail(
				$post,
				'medium_large',
				array(
					'alt'     => '',
					'loading' => 'lazy',
					'class'   => 'fc-feed-card__img',
				)
			) . '</a>';
		}
		if ( self::shows( $opt, 'title', 'cards' ) ) {
			$html .= '<h3 class="fc-feed-card__title"><a href="' . $link . '">' . esc_html( get_the_title( $post ) ) . '</a></h3>';
		}
		$sub = self::excerpt( $post );
		if ( '' !== $sub && self::shows( $opt, 'subtitle', 'cards' ) ) {
			$html .= '<p class="fc-feed-card__sub">' . esc_html( $sub ) . '</p>';
		}
		$html .= self::meta( $post, $opt, 'cards' );
		return '<article class="fc-feed-card">' . $html . '</article>';
	}

	/**
	 * Meta line of an entry: marker of an automatically created post, time and the
	 * sections the post is filed in. The parts follow the options; empty parts are
	 * left out, and a line without parts is left out as a whole.
	 *
	 * @param \WP_Post            $post Article.
	 * @param array<string,mixed> $opt  Options.
	 * @param string              $kind Kind of the row: cards or list.
	 */
	private static function meta( \WP_Post $post, array $opt, string $kind ): string {
		$class = esc_attr( 'list' === $kind ? 'fc-feed-list' : 'fc-feed-card' );
		$parts = array();

		if ( self::shows( $opt, 'auto', $kind ) && PostMeta::automatic( $post ) ) {
			$parts[] = '<span class="' . $class . '__auto">' . esc_html__( 'Created automatically', 'cross-source-fact-check' ) . '</span>';
		}

		$text = self::when_text( $post, $opt, $kind );
		if ( '' !== $text ) {
			$parts[] = '<time class="' . $class . '__date" datetime="' . esc_attr( PostMeta::iso( $post ) ) . '">' . esc_html( $text ) . '</time>';
		}

		if ( self::shows( $opt, 'source', $kind ) ) {
			$folders = PostMeta::folders( $post );
			if ( array() !== $folders ) {
				$parts[] = '<span class="' . $class . '__source">' . esc_html( implode( ', ', $folders ) ) . '</span>';
			}
		}

		if ( array() === $parts ) {
			return '';
		}

		$tag = 'list' === $kind ? 'span' : 'p';
		return '<' . $tag . ' class="' . $class . '__meta">' . implode( ' · ', $parts ) . '</' . $tag . '>';
	}

	/**
	 * Date part of the meta line. Date and hour have a switch of their own: with both
	 * on, today shows only the hour and older posts date and hour; with one on, only
	 * that part.
	 *
	 * @param \WP_Post            $post Article.
	 * @param array<string,mixed> $opt  Options.
	 * @param string              $kind Kind of the row: cards or list.
	 */
	private static function when_text( \WP_Post $post, array $opt, string $kind ): string {
		$date = self::shows( $opt, 'date', $kind ) ? (string) get_the_date( '', $post ) : '';
		if ( ! self::shows( $opt, 'time', $kind ) ) {
			return trim( $date );
		}
		return PostMeta::time_text( $date, PostMeta::clock( $post ), PostMeta::is_today( $post ) );
	}

	/**
	 * Whether one part of an entry is visible; subtitle "auto" follows the look of the default feed.
	 *
	 * @param array<string,mixed> $opt  Options.
	 * @param string              $part image, title, subtitle, date, time, auto or source.
	 * @param string              $kind Kind of the row: cards or list.
	 */
	private static function shows( array $opt, string $part, string $kind ): bool {
		if ( 'subtitle' === $part ) {
			return 'auto' === $opt['subtitle'] ? 'list' === $kind : '1' === $opt['subtitle'];
		}
		return (bool) $opt[ $part ];
	}

	/**
	 * Excerpt of an article, shortened for the feed.
	 *
	 * @param \WP_Post $post Article.
	 */
	private static function excerpt( \WP_Post $post ): string {
		return wp_trim_words( wp_strip_all_tags( (string) get_the_excerpt( $post ) ), 35 );
	}

	/**
	 * Reads a yes or no value: true, 1, "1", "yes", "true" are yes; false, 0, "0", "no", "false", "" are no.
	 *
	 * @param mixed $value    Value.
	 * @param bool  $fallback Value when unknown.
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
	 * Subtitle option: "auto", "1" or "0".
	 *
	 * @param mixed $value Value.
	 */
	private static function subtitle( $value ): string {
		if ( is_bool( $value ) || is_int( $value ) ) {
			return (bool) $value ? '1' : '0';
		}
		$text = strtolower( trim( (string) $value ) );
		if ( 'auto' === $text ) {
			return 'auto';
		}
		if ( in_array( $text, array( '1', 'yes', 'true' ), true ) ) {
			return '1';
		}
		if ( in_array( $text, array( '0', 'no', 'false', '' ), true ) ) {
			return '0';
		}
		return 'auto';
	}

	/**
	 * Cycle as text: one row per token, e.g. "cards3,list5,cards4".
	 *
	 * @param string $cycle Raw cycle.
	 */
	private static function cycle_string( string $cycle ): string {
		$parts = array();
		foreach ( self::parse_cycle( $cycle ) as $row ) {
			$parts[] = $row['kind'] . $row['count'];
		}
		return implode( ',', $parts );
	}

	/**
	 * Rows of a cycle: "cards3" is a card row of three, "list5" a list of five titles.
	 * Unknown tokens are skipped; a cycle without known rows is the default cycle.
	 *
	 * @param string $cycle Raw cycle.
	 * @return array<int,array{kind:string,count:int}>
	 */
	private static function parse_cycle( string $cycle ): array {
		$rows = self::cycle_rows( $cycle );
		if ( array() === $rows ) {
			$rows = self::cycle_rows( self::CYCLE );
		}
		if ( array() === $rows ) {
			$rows[] = array(
				'kind'  => 'cards',
				'count' => 3,
			);
		}
		return $rows;
	}

	/**
	 * Known rows of a cycle in the order they are written.
	 *
	 * @param string $cycle Raw cycle.
	 * @return array<int,array{kind:string,count:int}>
	 */
	private static function cycle_rows( string $cycle ): array {
		$rows = array();
		foreach ( (array) preg_split( '/[\s,;]+/', strtolower( trim( $cycle ) ) ) as $token ) {
			if ( ! preg_match( '/^(cards?|karten|list|liste)[:x*-]?(\d{1,2})?$/', (string) $token, $match ) ) {
				continue;
			}
			$kind   = in_array( $match[1], array( 'cards', 'card', 'karten' ), true ) ? 'cards' : 'list';
			$count  = isset( $match[2] ) && '' !== $match[2] ? (int) $match[2] : ( 'cards' === $kind ? 3 : 5 );
			$rows[] = array(
				'kind'  => $kind,
				'count' => min( self::MAX_COUNT, max( 1, $count ) ),
			);
		}
		return $rows;
	}
}
