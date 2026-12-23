<?php
/**
 * Breaking-news ticker: current breaking posts as a scrolling line between the
 * header and the content. Pure CSS animation, paused on hover, focus and with
 * a button; no movement for visitors who prefer reduced motion.
 *
 * @package Factchecker
 */

namespace Factchecker\Breaking;

use Factchecker\Check\Rating;
use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the ticker.
 */
final class Ticker {

	/**
	 * Hook that shows the ticker automatically: below the header of Blocksy,
	 * at the top of the body in other themes.
	 */
	public static function hook(): string {
		$default = in_array( (string) get_template(), array( 'blocksy' ), true ) ? 'blocksy:header:after' : 'wp_body_open';
		/**
		 * Filters the action that shows the ticker automatically.
		 *
		 * @param string $hook Action name.
		 */
		return (string) apply_filters( 'factchecker_ticker_hook', $default );
	}

	/**
	 * Hooks the automatic output.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
		// Late enough for themes to filter the hook.
		add_action(
			'wp',
			static function (): void {
				add_action( self::hook(), array( self::class, 'auto' ) );
			}
		);
	}

	/**
	 * Registers style and script.
	 */
	public static function init(): void {
		wp_register_style( 'factchecker-ticker', false, array(), FACTCHECKER_VERSION );
		wp_add_inline_style( 'factchecker-ticker', self::css() );
		wp_register_script( 'factchecker-ticker', plugins_url( 'assets/ticker.js', FACTCHECKER_FILE ), array(), FACTCHECKER_VERSION, true );
	}

	/**
	 * Shows the ticker once per page when the automatic banner is on.
	 */
	public static function auto(): void {
		static $done = false;
		if ( $done || is_admin() || '1' !== (string) get_option( Banner::AUTO_OPTION, '1' ) ) {
			return;
		}
		$html = self::render();
		if ( '' !== $html ) {
			$done = true;
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in markup().
		}
	}

	/**
	 * Breaking posts that may run in the ticker: no commemorations.
	 *
	 * @param \WP_Post[] $posts Current breaking posts.
	 * @return \WP_Post[]
	 */
	public static function eligible( array $posts ): array {
		return array_values(
			array_filter(
				$posts,
				static fn( $post ): bool => ! Detector::retrospect( (string) get_the_title( $post ) . ' ' . (string) get_post_meta( $post->ID, '_fc_headline_long', true ) )
			)
		);
	}

	/**
	 * Running text of an item: the longer headline when the post has one, else the title.
	 *
	 * @param string $title         Post title.
	 * @param string $headline_long Longer headline (may be empty).
	 */
	public static function text( string $title, string $headline_long ): string {
		$long = trim( $headline_long );
		return '' !== $long ? $long : $title;
	}

	/**
	 * Ticker markup, empty without current breaking news.
	 *
	 * @param array{label?:string,speed?:int,show_meta?:bool} $args Display options.
	 */
	public static function render( array $args = array() ): string {
		$show_meta = ! array_key_exists( 'show_meta', $args ) || (bool) $args['show_meta'];
		/**
		 * Filters the posts that may run in the ticker.
		 *
		 * @param \WP_Post[] $posts Current breaking posts.
		 */
		$posts = (array) apply_filters( 'factchecker_ticker_posts', Banner::posts() );
		$items = array();
		foreach ( self::eligible( $posts ) as $post ) {
			$status = '';
			if ( $show_meta ) {
				$event  = Store::event( (int) get_post_meta( $post->ID, '_fc_event_id', true ) );
				$status = __( 'Preliminary headline, check in progress', 'cross-source-fact-check' );
				if ( $event && 'checked' === $event->status && '' !== (string) $event->rating ) {
					$status = Rating::label( (string) $event->rating );
				}
			}
			/**
			 * Filters the text of a ticker item (default: the longer headline, else the post title).
			 *
			 * @param string   $text Text.
			 * @param \WP_Post $post Post.
			 */
			$text    = (string) apply_filters( 'factchecker_ticker_text', self::text( (string) get_the_title( $post ), (string) get_post_meta( $post->ID, '_fc_headline_long', true ) ), $post );
			$items[] = array(
				'url'  => get_permalink( $post ),
				'text' => $text,
				'meta' => $status,
			);
		}
		if ( ! $items ) {
			return '';
		}
		wp_enqueue_style( 'factchecker-ticker' );
		wp_enqueue_script( 'factchecker-ticker' );
		$speed = (int) apply_filters( 'factchecker_ticker_speed', (int) ( $args['speed'] ?? 50 ) );

		return self::markup( $items, $speed, $args );
	}

	/**
	 * Markup of the ticker.
	 *
	 * @param array<int,array{url:string,text:string,meta:string}>     $items Items.
	 * @param int                                                      $speed Pixels per second (about).
	 * @param array{label?:string,show_meta?:bool,aria_label?:string} $args Display options.
	 */
	public static function markup( array $items, int $speed = 50, array $args = array() ): string {
		if ( ! $items ) {
			return '';
		}
		$show_meta = ! array_key_exists( 'show_meta', $args ) || (bool) $args['show_meta'];
		$label     = (string) ( $args['label'] ?? __( 'Breaking news', 'cross-source-fact-check' ) );
		$aria      = (string) ( $args['aria_label'] ?? __( 'Breaking news alerts', 'cross-source-fact-check' ) );
		$list      = '';
		foreach ( $items as $item ) {
			$meta  = $show_meta && '' !== (string) $item['meta'] ? ' <span class="fc-ticker-meta">' . esc_html( $item['meta'] ) . '</span>' : '';
			$list .= '<li><a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['text'] ) . '</a>' . $meta . '</li>';
		}
		$moving = count( $items ) > 1;
		// Seconds for one pass: assumes about 90 characters per item and 8 px per character.
		$seconds = max( 15, (int) round( count( $items ) * 90 * 8 / max( 10, $speed ) ) );
		$out     = '<div class="fc-ticker' . ( $moving ? ' fc-ticker-moving' : '' ) . '" role="region" aria-label="' . esc_attr( $aria ) . '" style="--fc-ticker-seconds:' . $seconds . 's">';
		$out    .= '<strong class="fc-ticker-label">' . esc_html( $label ) . '</strong>';
		$out    .= '<div class="fc-ticker-viewport"><div class="fc-ticker-track"><ul class="fc-ticker-list">' . $list . '</ul>';
		if ( $moving ) {
			$out .= '<ul class="fc-ticker-list fc-ticker-copy" aria-hidden="true" inert>' . str_replace( '<a ', '<a tabindex="-1" ', $list ) . '</ul>';
		}
		$out .= '</div></div>';
		if ( $moving ) {
			$out .= '<button type="button" class="fc-ticker-pause" hidden data-pause="' . esc_attr__( 'Pause', 'cross-source-fact-check' ) . '" data-play="' . esc_attr__( 'Play', 'cross-source-fact-check' ) . '" aria-pressed="false">' . esc_html__( 'Pause', 'cross-source-fact-check' ) . '</button>';
		}
		return $out . '</div>';
	}

	/**
	 * Ticker style (fixed red with white text: enough contrast in light and dark themes).
	 */
	private static function css(): string {
		return '.fc-ticker{display:flex;align-items:center;gap:.75em;background:#b00020;color:#fff;padding:.5em 1em;font-size:1rem;line-height:1.4;overflow:hidden}'
			. '.ct-header-fc-ticker{display:flex;min-width:0;max-width:100%}.ct-header-fc-ticker .fc-ticker{flex:1;min-width:0}'
			. '.fc-ticker-label{text-transform:uppercase;letter-spacing:.05em;white-space:nowrap}'
			. '.fc-ticker-viewport{flex:1;min-width:0;overflow:hidden}'
			. '.fc-ticker-track{display:flex;width:max-content}'
			. '.fc-ticker-list{display:flex;list-style:none;margin:0;padding:0;gap:3em;padding-right:3em;white-space:nowrap}'
			. '.fc-ticker a{color:#fff;font-weight:600}'
			. '.fc-ticker a:focus-visible{outline:2px solid #fff;outline-offset:2px}'
			. '.fc-ticker-meta{opacity:.9;font-size:.9em}'
			. '.fc-ticker-pause{background:transparent;color:#fff;border:1px solid #fff;border-radius:3px;padding:.1em .6em;font-size:.85em;cursor:pointer}'
			. '.fc-ticker:not(.fc-ticker-moving) .fc-ticker-viewport{overflow:visible}.fc-ticker:not(.fc-ticker-moving) .fc-ticker-list{white-space:normal;flex-wrap:wrap}'
			. '.fc-ticker-moving .fc-ticker-track{animation:fc-ticker var(--fc-ticker-seconds,40s) linear infinite}'
			. '.fc-ticker-moving:hover .fc-ticker-track,.fc-ticker-moving:focus-within .fc-ticker-track,.fc-ticker-paused .fc-ticker-track{animation-play-state:paused}'
			. '@keyframes fc-ticker{from{transform:translateX(0)}to{transform:translateX(-50%)}}'
			. '@media (prefers-reduced-motion:reduce){.fc-ticker-moving .fc-ticker-track{animation:none;width:auto;flex-wrap:wrap}.fc-ticker-copy,.fc-ticker-pause{display:none!important}.fc-ticker-list{white-space:normal;flex-wrap:wrap}.fc-ticker-viewport{overflow:visible}}';
	}
}
