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
use Factchecker\Fetch\GeoRss;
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
	 * Upper limit of events per list. One query without paging reads the rows, so
	 * a larger list needs paging first.
	 */
	public const MAX_EVENTS = 50;

	/**
	 * Option: small images (about 150 × 150) before the event title, off by default.
	 */
	public const IMAGES_OPTION = 'factchecker_events_images';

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
					'image'       => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'subtitle'    => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'link'        => array(
						'type'    => 'boolean',
						'default' => true,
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
	 * Shortcode [factchecker_events count="10" filters="1" ressort="" rating="" country="" style="" tag="" days="0" focus=""]; style is mixed, a, b or c, empty for the setting; tag takes keyword slugs separated by commas, days limits the period, focus is the slug of a focus topic; image="1" shows the featured image, subtitle="1" the excerpt, link="0" turns the link to the page off.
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
				'image'       => '0',
				'subtitle'    => '0',
				'link'        => '1',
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
				'image'       => ! in_array( strtolower( (string) $atts['image'] ), array( '0', 'false', 'no', '' ), true ),
				'subtitle'    => ! in_array( strtolower( (string) $atts['subtitle'] ), array( '0', 'false', 'no', '' ), true ),
				'link'        => ! in_array( strtolower( (string) $atts['link'] ), array( '0', 'false', 'no', '' ), true ),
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
				'image'       => ! empty( $attributes['image'] ),
				'subtitle'    => ! empty( $attributes['subtitle'] ),
				'link'        => ! empty( $attributes['link'] ?? true ),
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
			'posts_per_page'      => max( 1, min( self::MAX_EVENTS, $count ) ),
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
	 * Whether the event table shows small images before the title (setting).
	 */
	public static function images(): bool {
		return (bool) get_option( self::IMAGES_OPTION, false );
	}

	/**
	 * The list.
	 *
	 * @param array<string,mixed> $args count, filters, ressort, rating, country, style, tag, days, focus, per_source, per_ressort, mix, image, subtitle, link; visible is the number of rows before the accordion, 0 for all. The setting IMAGES_OPTION shows the featured image small before the title.
	 */
	public static function render( array $args ): string {
		Frontend::enqueue();
		$filters  = self::filters( $args );
		$count    = (int) ( $args['count'] ?? 10 );
		$thumb    = self::images();
		$image    = self::flag( $args['image'] ?? false, false ) || $thumb;
		$subtitle = self::flag( $args['subtitle'] ?? false, false );
		$link     = self::flag( $args['link'] ?? true, true );
		$visible  = max( 0, (int) ( $args['visible'] ?? 0 ) );
		$limited  = (int) ( $args['per_source'] ?? 0 ) > 0 || (int) ( $args['per_ressort'] ?? 0 ) > 0 || ! empty( $args['mix'] );
		$posts    = get_posts( self::query_args( $limited ? min( self::MAX_EVENTS, $count * 3 ) : $count, $filters ) );
		if ( $limited && $posts ) {
			$by_id = array();
			foreach ( $posts as $post ) {
				$by_id[ $post->ID ] = $post;
			}
			$ids   = Limits::limit_list( array_keys( $by_id ), max( 0, (int) ( $args['per_source'] ?? 0 ) ), max( 0, (int) ( $args['per_ressort'] ?? 0 ) ), ! empty( $args['mix'] ) );
			$posts = array_map( static fn( int $id ) => $by_id[ $id ], array_slice( $ids, 0, max( 1, min( self::MAX_EVENTS, $count ) ) ) );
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
		$event_ids = array_values( array_filter( $events ) );
		$claims    = Store::claims_of( $event_ids );
		$articles  = Store::articles_of( $event_ids );
		$confirm   = Store::confirmations_of( $event_ids );
		$rows      = self::rows( $posts, $visible );
		$html     .= self::table( $rows[0], $events, $claims, $articles, $image, $subtitle, $link, $confirm, $thumb );
		$html     .= self::more_accordion( $rows[1], $events, $claims, $articles, $image, $subtitle, $link, $confirm, $thumb );
		$html     .= '<p class="fc-disclaimer">' . esc_html__( 'Automatic consistency and evidence check across the sources listed, not an independent determination of truth.', 'cross-source-fact-check' ) . '</p>';
		return $html . '</div>';
	}

	/**
	 * Rows above the accordion and the events inside it. Without a limit every
	 * event has its own row and the accordion stays empty.
	 *
	 * @param \WP_Post[] $posts   Events of the list.
	 * @param int        $visible Rows above the accordion, 0 for all.
	 * @return array{0:\WP_Post[],1:\WP_Post[]}
	 */
	public static function rows( array $posts, int $visible ): array {
		if ( $visible < 1 ) {
			return array( array_values( $posts ), array() );
		}
		return array( array_slice( $posts, 0, $visible ), array_slice( $posts, $visible ) );
	}

	/**
	 * Accordion with the events beyond the visible rows, as the full table with
	 * header. Empty when every event already has a visible row.
	 *
	 * @param \WP_Post[]                   $posts    Posts of the further rows.
	 * @param array<int,int>               $events   Event id per post id.
	 * @param array<int,array<int,object>> $claims   Claims per event id.
	 * @param array<int,array<int,object>> $articles Articles per event id.
	 * @param bool                         $image    Show the featured image.
	 * @param bool                         $subtitle Show the excerpt as subtitle.
	 * @param bool                         $link     Link the title to the post.
	 * @param array<int,array<int,object>> $confirm  Alert articles per event id (official confirmation).
	 * @param bool                         $thumb    Show the featured image small (setting).
	 */
	private static function more_accordion( array $posts, array $events, array $claims, array $articles, bool $image, bool $subtitle, bool $link, array $confirm = array(), bool $thumb = false ): string {
		if ( ! $posts ) {
			return '';
		}
		$summary = sprintf(
			/* translators: %d: number of further events in the accordion. */
			_n( '%d more', '%d more', count( $posts ), 'cross-source-fact-check' ),
			count( $posts )
		);
		return '<details class="fc-accordion fc-events-more"><summary>' . esc_html( $summary ) . '</summary>' . self::table( $posts, $events, $claims, $articles, $image, $subtitle, $link, $confirm, $thumb ) . '</details>';
	}

	/**
	 * One table of events, used for the visible rows and for the ones in the accordion.
	 * The symbols of the reports and the claims accordions sit next to the title and
	 * next to the backed count; only the official confirmation keeps a row of its own.
	 *
	 * @param \WP_Post[]                   $posts    Posts of the rows.
	 * @param array<int,int>               $events   Event id per post id.
	 * @param array<int,array<int,object>> $claims   Claims per event id.
	 * @param array<int,array<int,object>> $articles Articles per event id.
	 * @param bool                         $image    Show the featured image.
	 * @param bool                         $subtitle Show the excerpt as subtitle.
	 * @param bool                         $link     Link the title to the post.
	 * @param array<int,array<int,object>> $confirm  Alert articles per event id (official confirmation).
	 * @param bool                         $thumb    Show the featured image small (setting).
	 */
	private static function table( array $posts, array $events, array $claims, array $articles, bool $image, bool $subtitle, bool $link, array $confirm = array(), bool $thumb = false ): string {
		$html = '<table><thead><tr><th scope="col">' . esc_html__( 'Event', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Rating', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Claims backed', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Outlets', 'cross-source-fact-check' ) . '</th><th scope="col">' . esc_html__( 'Time', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $posts as $post ) {
			$event     = $events[ $post->ID ] ? Store::event( $events[ $post->ID ] ) : null;
			$checked   = $event && 'checked' === $event->status && '' !== (string) $event->rating;
			$rating    = $checked ? Renderer::badge( (string) $event->rating ) : Renderer::badge( '' );
			$countries = wp_get_post_terms( $post->ID, Categories::REGION_TAX, array( 'fields' => 'names' ) );
			$outlets   = $event ? (string) (int) $event->publisher_count : '';
			if ( is_array( $countries ) && $countries ) {
				$outlets .= ( '' !== $outlets ? ' · ' : '' ) . implode( ' ', $countries );
			}
			$event_id       = (int) ( $events[ $post->ID ] ?? 0 );
			$event_articles = $articles[ $event_id ] ?? array();
			$event_claims   = $claims[ $event_id ] ?? array();
			$messages       = EventAccordion::messages_from( $event_articles );
			$claims_html    = EventAccordion::claims_from( $event_claims, $event_articles );
			$confirmation   = Confirmations::html( $confirm[ $event_id ] ?? array() );
			$html          .= '<tr' . ( '' !== $confirmation ? ' class="fc-events-has-details"' : '' ) . '><td class="fc-events-title">' . self::title_cell( $post, $image, $subtitle, $link, $messages, $thumb ) . self::position_line( $event_articles ) . '</td>';
			$html          .= '<td>' . $rating . '</td>';
			$html          .= '<td class="fc-nowrap">' . esc_html( self::backed( $event_claims ) ) . $claims_html . '</td>';
			$html          .= '<td class="fc-nowrap">' . esc_html( $outlets ) . '</td>';
			$html          .= '<td class="fc-nowrap"><time datetime="' . esc_attr( get_the_time( 'c', $post ) ) . '">' . esc_html( self::when( $post ) ) . '</time></td></tr>';
			if ( '' !== $confirmation ) {
				$html .= '<tr class="fc-events-details-row"><td class="fc-events-details" colspan="5">' . $confirmation . '</td></tr>';
			}
		}
		return $html . '</tbody></table>';
	}

	/**
	 * Positions of the articles of an event as text, each distinct one once.
	 *
	 * @param array<int,object|array<string,mixed>> $articles Articles of the event.
	 */
	public static function position_text( array $articles ): string {
		$seen = array();
		foreach ( $articles as $article ) {
			$raw  = is_object( $article ) ? (string) ( $article->geo ?? '' ) : (string) ( $article['geo'] ?? '' );
			$text = GeoRss::text( $raw );
			if ( '' !== $text ) {
				$seen[ $text ] = true;
			}
		}
		return implode( ' · ', array_keys( $seen ) );
	}

	/**
	 * Line under the title of an event row with its position, empty without one.
	 *
	 * @param array<int,object|array<string,mixed>> $articles Articles of the event.
	 */
	public static function position_line( array $articles ): string {
		$text = self::position_text( $articles );
		return '' === $text ? '' : '<span class="fc-events-sub fc-events-geo" style="display:block;margin-top:.2em;font-size:.85em;line-height:1.35;opacity:.8">' . esc_html__( 'Position', 'cross-source-fact-check' ) . ': ' . esc_html( $text ) . '</span>';
	}

	/**
	 * Title cell of one row: title with the optional link and the symbol of the
	 * reports accordion next to it, small featured image and subtitle from the
	 * excerpt. Without image and subtitle it returns the former markup.
	 *
	 * @param \WP_Post $post     Post of the event.
	 * @param bool     $image    Show the featured image.
	 * @param bool     $subtitle Show the excerpt as subtitle.
	 * @param bool     $link     Link the title to the post.
	 * @param string   $messages Accordion with the reports of the event, empty for none.
	 * @param bool     $thumb    Show the image at about 150 × 150 (setting) instead of 4em.
	 */
	private static function title_cell( \WP_Post $post, bool $image, bool $subtitle, bool $link, string $messages = '', bool $thumb = false ): string {
		$title = esc_html( get_the_title( $post ) );
		$name  = $link
			? '<a href="' . esc_url( get_permalink( $post ) ) . '">' . $title . '</a>'
			: '<span class="fc-events-name">' . $title . '</span>';
		$name .= self::basis_badge( $post->ID ) . $messages;

		$text = $name;
		if ( $subtitle ) {
			$excerpt = trim( wp_trim_words( wp_strip_all_tags( (string) get_the_excerpt( $post ) ), 22 ) );
			if ( '' !== $excerpt ) {
				$text .= '<span class="fc-events-sub" style="display:block;margin-top:.2em;font-size:.85em;line-height:1.35;opacity:.8">' . esc_html( $excerpt ) . '</span>';
			}
		}

		$media = $image && has_post_thumbnail( $post ) ? get_the_post_thumbnail(
			$post,
			'thumbnail',
			array(
				'alt'     => '',
				'loading' => 'lazy',
				'style'   => $thumb ? 'display:block;width:150px;height:150px;object-fit:cover' : 'display:block;width:4em;height:auto',
			)
		) : '';
		if ( '' === $media ) {
			return $text;
		}
		return '<div class="fc-events-row" style="display:flex;flex-wrap:wrap;align-items:flex-start;gap:.6em 1em"><span class="fc-events-media" style="flex:0 0 auto">' . $media . '</span><div class="fc-events-text" style="flex:1 1 12em;min-width:0">' . $text . '</div></div>';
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
