<?php
/**
 * Building blocks for the sidebar of the single view: rating, sources, basis of the
 * check, state of the check, topics and related reports of the shown post, plus the
 * summary that comes with its widget (see SidebarWidget::SUMMARY). Each is a classic
 * widget, a block and a shortcode that share this base. They only show what is
 * already stored.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

use Factchecker\Data\Store;
use Factchecker\Fetch\Tier;
use Factchecker\Publish\Publisher;
use Factchecker\Publish\Renderer;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the sidebar building blocks.
 */
final class Sidebar {

	public const SLUGS = array( 'rating', 'sources', 'basis', 'status', 'topics', 'related' );

	/** Slug of the summary; it comes with the widget (see SidebarWidget::SUMMARY). */
	public const SUMMARY = 'summary';

	/** @var array<int,array<string,mixed>|null> Context by post id, per request. */
	private static array $cache = array();

	/**
	 * Hooks widgets, blocks and shortcodes.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
		add_action( 'widgets_init', array( self::class, 'widgets' ) );
	}

	/**
	 * Definition of a building block.
	 *
	 * The summary (SUMMARY) is no part of SLUGS: it belongs to the widget and is
	 * registered next to the blocks in init().
	 *
	 * @param string $slug Slug.
	 * @return array{title:string,description:string,icon:string,count:int}
	 */
	public static function part( string $slug ): array {
		if ( self::SUMMARY === $slug ) {
			return array(
				'title'       => __( 'Summary', 'cross-source-fact-check' ),
				'description' => __( 'Traffic light of the check with the number of covered, partially covered, contradicted and not verifiable claims.', 'cross-source-fact-check' ),
				'icon'        => 'chart-pie',
				'count'       => 0,
			);
		}
		$parts = array(
			'rating'  => array(
				'title'       => __( 'Rating', 'cross-source-fact-check' ),
				'description' => __( 'Rating of the shown event with the share of claims backed by sources.', 'cross-source-fact-check' ),
				'icon'        => 'yes-alt',
				'count'       => 0,
			),
			'sources' => array(
				'title'       => __( 'Sources', 'cross-source-fact-check' ),
				'description' => __( 'The outlets this check is based on, with links.', 'cross-source-fact-check' ),
				'icon'        => 'admin-links',
				'count'       => 8,
			),
			'basis'   => array(
				'title'       => __( 'Basis of the check', 'cross-source-fact-check' ),
				'description' => __( 'Whether full texts, teasers or only metadata were evaluated.', 'cross-source-fact-check' ),
				'icon'        => 'media-text',
				'count'       => 0,
			),
			'status'  => array(
				'title'       => __( 'State of the check', 'cross-source-fact-check' ),
				'description' => __( 'Whether the check is open or finished, and when it ran.', 'cross-source-fact-check' ),
				'icon'        => 'clock',
				'count'       => 0,
			),
			'topics'  => array(
				'title'       => __( 'Topics', 'cross-source-fact-check' ),
				'description' => __( 'Section and top keywords of the shown event as links.', 'cross-source-fact-check' ),
				'icon'        => 'tag',
				'count'       => 8,
			),
			'related' => array(
				'title'       => __( 'Related reports', 'cross-source-fact-check' ),
				'description' => __( 'Focus topic, course of the story and similar reports of the shown event.', 'cross-source-fact-check' ),
				'icon'        => 'randomize',
				'count'       => 3,
			),
		);
		return $parts[ $slug ];
	}

	/**
	 * Registers shortcodes and blocks.
	 */
	public static function init(): void {
		wp_register_script( 'factchecker-sidebar-block', plugins_url( 'assets/sidebar-blocks.js', FACTCHECKER_FILE ), array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-components', 'wp-block-editor', 'wp-server-side-render' ), FACTCHECKER_VERSION, true );
		$defs = array();
		foreach ( self::SLUGS as $slug ) {
			$defs[] = self::register_part( $slug );
		}
		$defs[] = self::register_part( self::SUMMARY );
		wp_add_inline_script( 'factchecker-sidebar-block', 'window.factcheckerSidebar = ' . wp_json_encode( $defs ) . ';', 'before' );
		wp_set_script_translations( 'factchecker-sidebar-block', 'cross-source-fact-check', FACTCHECKER_DIR . 'languages' );
	}

	/**
	 * Shortcode and block of one building block, plus its definition for the editor.
	 *
	 * @param string $slug Building block.
	 * @return array<string,mixed> Definition for the editor script.
	 */
	private static function register_part( string $slug ): array {
		$part = self::part( $slug );
		add_shortcode(
			'factchecker_' . $slug,
			static fn( $atts ): string => self::shortcode( $slug, $atts )
		);
		register_block_type(
			'factchecker/' . $slug,
			array(
				'editor_script'   => 'factchecker-sidebar-block',
				'style'           => Frontend::STYLE,
				'uses_context'    => array( 'postId' ),
				'render_callback' => static fn( $attributes, $content = '', $block = null ): string => self::block( $slug, (array) $attributes, $block ),
				'attributes'      => array(
					'title'   => array(
						'type'    => 'string',
						'default' => $part['title'],
					),
					'compact' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'count'   => array(
						'type'    => 'number',
						'default' => $part['count'],
					),
				),
			)
		);
		return array(
			'slug'        => $slug,
			'title'       => $part['title'],
			'description' => $part['description'],
			'icon'        => $part['icon'],
			'count'       => $part['count'],
		);
	}

	/**
	 * Registers the classic widgets.
	 */
	public static function widgets(): void {
		foreach ( self::SLUGS as $slug ) {
			register_widget( new SidebarWidget( $slug ) );
		}
	}

	/**
	 * Shortcode [factchecker_rating title="" compact="1" count="8"].
	 *
	 * @param string                      $slug Building block.
	 * @param array<string,string>|string $atts Attributes.
	 */
	public static function shortcode( string $slug, $atts ): string {
		$part = self::part( $slug );
		$atts = shortcode_atts(
			array(
				'title'   => $part['title'],
				'compact' => '0',
				'count'   => (string) $part['count'],
			),
			is_array( $atts ) ? $atts : array(),
			'factchecker_' . $slug
		);
		return self::render(
			$slug,
			array(
				'title'   => (string) $atts['title'],
				'compact' => ! in_array( strtolower( (string) $atts['compact'] ), array( '0', 'false', 'no', '' ), true ),
				'count'   => (int) $atts['count'],
			),
			self::current_post()
		);
	}

	/**
	 * Block render callback.
	 *
	 * @param string              $slug       Building block.
	 * @param array<string,mixed> $attributes Attributes.
	 * @param mixed               $block      WP_Block or null.
	 */
	public static function block( string $slug, array $attributes, $block = null ): string {
		$from_context = is_object( $block ) && isset( $block->context['postId'] ) ? (int) $block->context['postId'] : 0;
		$html         = self::render(
			$slug,
			array(
				'title'   => (string) ( $attributes['title'] ?? '' ),
				'compact' => ! empty( $attributes['compact'] ),
				'count'   => (int) ( $attributes['count'] ?? 0 ),
			),
			$from_context && self::context( $from_context ) ? $from_context : self::current_post()
		);
		if ( '' === $html && defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return '<p class="fc-side-hint">' . esc_html__( 'Shown in the single view of a checked event; empty elsewhere.', 'cross-source-fact-check' ) . '</p>';
		}
		return $html;
	}

	/**
	 * Id of the event post that is shown, or 0 elsewhere.
	 */
	public static function current_post(): int {
		$id = is_singular( 'post' ) ? (int) get_queried_object_id() : (int) get_the_ID();
		return $id && self::context( $id ) ? $id : 0;
	}

	/**
	 * What the building blocks show for a post; null for posts that are no checked events.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>|null
	 */
	public static function context( int $post_id ): ?array {
		if ( array_key_exists( $post_id, self::$cache ) ) {
			return self::$cache[ $post_id ];
		}
		self::$cache[ $post_id ] = null;
		$event_id                = (int) get_post_meta( $post_id, '_fc_event_id', true );
		$event                   = $event_id ? Store::event( $event_id ) : null;
		if ( ! $event ) {
			return null;
		}
		$data                    = Publisher::data( $event );
		$claims                  = Store::claims_of( array( $event_id ) )[ $event_id ] ?? array();
		$terms                   = static function ( $items ): array {
			$out = array();
			foreach ( is_array( $items ) ? $items : array() as $term ) {
				$link = get_term_link( $term );
				if ( is_string( $link ) ) {
					$out[] = array( (string) $term->name, $link );
				}
			}
			return $out;
		};
		self::$cache[ $post_id ] = array(
			'status'        => (string) $event->status,
			'rating'        => (string) $event->rating,
			'breaking'      => (int) $event->breaking_at > 0,
			'claims'        => EventList::backed( $claims ),
			'claim_ratings' => array_map( static fn( $c ): string => (string) $c->rating, $claims ),
			'basis'         => (string) get_post_meta( $post_id, '_fc_basis', true ),
			'sources'       => Renderer::sources( $data ),
			'outlets'       => (int) $event->publisher_count,
			'articles'      => (int) $event->article_count,
			'checked_at'    => (int) $event->checked_at,
			'checked_text'  => (int) $event->checked_at ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $event->checked_at ) : '',
			'checked_iso'   => (int) $event->checked_at ? wp_date( 'c', (int) $event->checked_at ) : '',
			'check_count'   => (int) $event->checked_count,
			'post_id'       => $post_id,
			'categories'    => $terms( get_the_category( $post_id ) ),
			'tags'          => $terms( get_the_tags( $post_id ) ),
			'focus'         => $terms( get_the_terms( $post_id, \Factchecker\Focus\Focus::TAXONOMY ) ),
		);
		return self::$cache[ $post_id ];
	}

	/**
	 * Block, shortcode and widget output: nothing when the post is no checked event or has nothing to show.
	 *
	 * @param string              $slug     Building block.
	 * @param array<string,mixed> $settings title, compact, count.
	 * @param int                 $post_id  Post id.
	 */
	public static function render( string $slug, array $settings, int $post_id ): string {
		$ctx = $post_id ? self::context( $post_id ) : null;
		if ( null === $ctx || ( ! in_array( $slug, self::SLUGS, true ) && self::SUMMARY !== $slug ) ) {
			return '';
		}
		$inner = self::inner( $slug, $ctx, $settings );
		if ( '' === $inner ) {
			return '';
		}
		Frontend::enqueue();
		$title = (string) ( $settings['title'] ?? '' );
		$html  = '<div class="fc-side fc-side-' . esc_attr( $slug ) . ( ! empty( $settings['compact'] ) ? ' fc-side-compact' : '' ) . '">';
		if ( '' !== $title ) {
			$html .= '<h2 class="fc-side-title">' . esc_html( $title ) . '</h2>';
		}
		return $html . $inner . '</div>';
	}

	/**
	 * Content of one building block, without the frame; empty when there is nothing to show.
	 *
	 * @param string              $slug     Building block.
	 * @param array<string,mixed> $ctx      See context().
	 * @param array<string,mixed> $settings Settings (count).
	 */
	public static function inner( string $slug, array $ctx, array $settings = array() ): string {
		$count = (int) ( $settings['count'] ?? self::part( $slug )['count'] );
		switch ( $slug ) {
			case self::SUMMARY:
				return SidebarWidget::inner( (int) $ctx['post_id'] );
			case 'rating':
				return self::rating( $ctx );
			case 'sources':
				return self::sources( $ctx, $count );
			case 'basis':
				return self::basis( $ctx );
			case 'status':
				return self::status( $ctx );
			case 'related':
				return \Factchecker\Related\Related::html( (int) $ctx['post_id'], $count );
			default:
				return self::topics( $ctx, $count );
		}
	}

	/**
	 * Rating and claims backed.
	 *
	 * @param array<string,mixed> $ctx Context.
	 */
	private static function rating( array $ctx ): string {
		$checked = 'checked' === $ctx['status'] && '' !== $ctx['rating'];
		$line    = $checked ? Renderer::badge( (string) $ctx['rating'] ) : Renderer::badge(
			'held' === $ctx['status'] ? 'held' : '',
			Renderer::status_line(
				array(
					'status'   => $ctx['status'],
					'rating'   => $ctx['rating'],
					'breaking' => $ctx['breaking'],
				)
			)
		);
		$html    = '<p class="fc-side-rating">' . $line . '</p>';
		if ( $checked && '' !== (string) $ctx['claims'] ) {
			/* translators: %s: claims backed by sources, e.g. 2/3 */
			$html .= '<p class="fc-muted">' . esc_html( sprintf( __( 'Claims backed by sources: %s', 'cross-source-fact-check' ), (string) $ctx['claims'] ) ) . '</p>';
		}
		return $html;
	}

	/**
	 * Source list.
	 *
	 * @param array<string,mixed> $ctx   Context.
	 * @param int                 $count Maximum number of sources.
	 */
	private static function sources( array $ctx, int $count ): string {
		$sources = (array) $ctx['sources'];
		if ( ! $sources ) {
			return '';
		}
		$shown = array_slice( $sources, 0, max( 1, $count ) );
		$html  = '<ul class="fc-side-list">';
		foreach ( $shown as $source ) {
			$name  = esc_html( (string) ( $source['publisher'] ?? '' ) );
			$url   = (string) ( $source['url'] ?? '' );
			$geo   = (string) ( $source['geo'] ?? '' );
			$html .= '<li>' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '" rel="noopener" target="_blank">' . $name . '</a>' : $name );
			$html .= '' !== $geo ? ' <span class="fc-muted">· ' . esc_html( $geo ) . '</span>' : '';
			$html .= '</li>';
		}
		$html .= '</ul>';
		if ( count( $sources ) > count( $shown ) ) {
			/* translators: %d: number of further sources */
			$html .= '<p class="fc-muted">' . esc_html( sprintf( _n( '+ %d more source', '+ %d more sources', count( $sources ) - count( $shown ), 'cross-source-fact-check' ), count( $sources ) - count( $shown ) ) ) . '</p>';
		}
		return $html;
	}

	/**
	 * Basis of the check: full texts, teasers or metadata.
	 *
	 * @param array<string,mixed> $ctx Context.
	 */
	private static function basis( array $ctx ): string {
		$basis = (string) $ctx['basis'];
		if ( '' === $basis ) {
			return '';
		}
		$notice = Tier::basis_notice( $basis );
		if ( '' === $notice ) {
			return '<p>' . esc_html__( 'Full texts of the sources were evaluated.', 'cross-source-fact-check' ) . '</p>';
		}
		return '<p><strong>' . esc_html( $notice ) . '.</strong> ' . esc_html__( 'The sources of this event were only available as teasers or metadata, so the check is limited and these outlets do not count as independent confirmation.', 'cross-source-fact-check' ) . '</p>';
	}

	/**
	 * State of the check: open or finished, time, number of outlets.
	 *
	 * @param array<string,mixed> $ctx Context.
	 */
	private static function status( array $ctx ): string {
		$done  = 'checked' === $ctx['status'] && '' !== $ctx['rating'];
		$html  = '<p>' . esc_html(
			$done ? __( 'Check finished.', 'cross-source-fact-check' ) : Renderer::status_line(
				array(
					'status'   => $ctx['status'],
					'rating'   => $ctx['rating'],
					'breaking' => $ctx['breaking'],
				)
			)
		) . '</p>';
		$parts = array();
		if ( '' !== $ctx['checked_text'] ) {
			/* translators: %s: date and time */
			$parts[] = '<time datetime="' . esc_attr( (string) $ctx['checked_iso'] ) . '">' . esc_html( sprintf( __( 'Checked %s', 'cross-source-fact-check' ), (string) $ctx['checked_text'] ) ) . '</time>';
		}
		if ( $ctx['outlets'] > 0 ) {
			/* translators: %d: number of outlets */
			$parts[] = esc_html( sprintf( _n( '%d outlet', '%d outlets', (int) $ctx['outlets'], 'cross-source-fact-check' ), (int) $ctx['outlets'] ) );
		}
		if ( $ctx['check_count'] > 1 ) {
			/* translators: %d: number of checks */
			$parts[] = esc_html( sprintf( __( '%d checks so far', 'cross-source-fact-check' ), (int) $ctx['check_count'] ) );
		}
		return $html . ( $parts ? '<p class="fc-muted">' . implode( ' · ', $parts ) . '</p>' : '' );
	}

	/**
	 * Section and top keywords as links.
	 *
	 * @param array<string,mixed> $ctx   Context.
	 * @param int                 $count Maximum number of keywords.
	 */
	private static function topics( array $ctx, int $count ): string {
		$html = '';
		$link = static fn( array $t ): string => '<li><a href="' . esc_url( $t[1] ) . '">' . esc_html( $t[0] ) . '</a></li>';
		if ( $ctx['categories'] ) {
			$html .= '<p class="fc-side-label">' . esc_html__( 'Section', 'cross-source-fact-check' ) . '</p><ul class="fc-side-list fc-side-tags">' . implode( '', array_map( $link, (array) $ctx['categories'] ) ) . '</ul>';
		}
		if ( ! empty( $ctx['focus'] ) ) {
			$html .= '<p class="fc-side-label">' . esc_html__( 'Focus topic', 'cross-source-fact-check' ) . '</p><ul class="fc-side-list fc-side-tags">';
			foreach ( (array) $ctx['focus'] as $focus ) {
				/* translators: %s: name of the focus topic */
				$html .= '<li><a href="' . esc_url( $focus[1] ) . '">' . esc_html( sprintf( __( 'More on this focus topic: %s', 'cross-source-fact-check' ), $focus[0] ) ) . '</a></li>';
			}
			$html .= '</ul>';
		}
		if ( $ctx['tags'] ) {
			$html .= '<p class="fc-side-label">' . esc_html__( 'Keywords', 'cross-source-fact-check' ) . '</p><ul class="fc-side-list fc-side-tags">' . implode( '', array_map( $link, array_slice( (array) $ctx['tags'], 0, max( 1, $count ) ) ) ) . '</ul>';
		}
		return $html;
	}
}
