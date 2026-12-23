<?php
/**
 * Focus topic choice for the Blocksy header builder (P19-21).
 *
 * @package Factchecker
 */

namespace Factchecker\Frontend\HeaderItems;

use Factchecker\Display\Frontend;
use Factchecker\Focus\Page;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the running focus topics as a collapsible choice in the header.
 * Without a running focus topic the element stays hidden.
 */
final class FocusSelect {

	/** Upper limit for the number of topics in the header. */
	public const MAX_TOPICS = 20;

	/**
	 * Clean element settings.
	 *
	 * @param array<string,mixed> $atts Element values from the header builder.
	 * @return array{label:string,count:int,show_count:bool}
	 */
	public static function options( array $atts ): array {
		$label = trim( (string) ( $atts['header_focus_label'] ?? '' ) );
		if ( '' === $label ) {
			$label = __( 'Focus topics', 'cross-source-fact-check' );
		}

		return array(
			'label'      => $label,
			'count'      => min( self::MAX_TOPICS, max( 0, (int) ( $atts['header_focus_count'] ?? 5 ) ) ),
			'show_count' => self::flag( $atts['header_focus_show_count'] ?? 'yes' ),
		);
	}

	/**
	 * Reads a yes or no value from the settings.
	 *
	 * @param mixed $value Setting value.
	 */
	private static function flag( $value ): bool {
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'true' ), true );
	}

	/**
	 * Markup of the element; empty when no running focus topic exists.
	 *
	 * @param array<string,mixed>   $atts  Element values from the header builder.
	 * @param array<int,mixed>|null $terms Fixed topics instead of the running ones.
	 */
	public static function markup( array $atts, ?array $terms = null ): string {
		$opt = self::options( $atts );

		if ( null === $terms ) {
			$terms = Page::running_terms();
		}

		if ( ! $terms ) {
			return '';
		}

		if ( $opt['count'] > 0 ) {
			$terms = array_slice( $terms, 0, $opt['count'] );
		}

		$items = '';
		foreach ( $terms as $term ) {
			$link = get_term_link( $term );
			if ( ! is_string( $link ) || '' === $link ) {
				continue;
			}

			$items .= '<li class="fc-header-focus__item"><a href="' . esc_url( $link ) . '">' . esc_html( (string) $term->name ) . '</a>';

			if ( $opt['show_count'] ) {
				$items .= ' <span class="fc-header-focus__count fc-muted">' . esc_html(
					sprintf(
					/* translators: %d: number of reports of a focus topic. */
						_n( '%d report', '%d reports', (int) $term->count, 'cross-source-fact-check' ),
						(int) $term->count
					)
				) . '</span>';
			}

			$items .= '</li>';
		}

		if ( '' === $items ) {
			return '';
		}

		Frontend::enqueue();

		return '<details class="fc-header-focus">'
		. '<summary class="fc-header-focus__toggle">' . esc_html( $opt['label'] ) . '</summary>'
		. '<nav class="fc-header-focus__nav" aria-label="' . esc_attr( $opt['label'] ) . '">'
		. '<ul class="fc-header-focus__list">' . $items . '</ul>'
		. '</nav></details>';
	}
}
