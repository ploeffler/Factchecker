<?php
/**
 * Breaking news ticker as an element of the Blocksy header builder.
 *
 * @package Factchecker
 */

namespace Factchecker\Frontend;

use Factchecker\Breaking\Ticker;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the element settings into the ticker markup. The settings stay readable
 * here, so the Blocksy view file only has to pass them through.
 */
final class HeaderTicker {

	public const ID = 'breaking-ticker';

	public const SPEED     = 50;
	public const MIN_SPEED = 10;
	public const MAX_SPEED = 200;

	/**
	 * Element markup, empty without current breaking news.
	 *
	 * @param array  $atts       Element settings from the header builder.
	 * @param string $classes    CSS classes for the wrapper.
	 * @param string $attributes Already escaped HTML attributes for the wrapper.
	 */
	public static function render( array $atts = array(), string $classes = 'ct-header-fc-ticker', string $attributes = '' ): string {
		$html = Ticker::render(
			array(
				'label'     => self::label( $atts ),
				'speed'     => self::speed( $atts ),
				'show_meta' => self::show_meta( $atts ),
			)
		);

		if ( '' === $html ) {
			return '';
		}

		$attributes = trim( $attributes );

		return '<div class="' . esc_attr( trim( $classes ) ) . '"' . ( '' !== $attributes ? ' ' . $attributes : '' ) . '>' . $html . '</div>';
	}

	/**
	 * Label in front of the running headlines.
	 *
	 * @param array $atts Element settings.
	 */
	public static function label( array $atts ): string {
		$label = trim( (string) ( $atts['fc_ticker_label'] ?? '' ) );

		return '' !== $label ? $label : __( 'Breaking news', 'cross-source-fact-check' );
	}

	/**
	 * Running speed in pixels per second, limited to the range of the setting.
	 *
	 * @param array $atts Element settings.
	 */
	public static function speed( array $atts ): int {
		$speed = (int) ( $atts['fc_ticker_speed'] ?? self::SPEED );

		return max( self::MIN_SPEED, min( self::MAX_SPEED, $speed ) );
	}

	/**
	 * Whether the check status follows each headline. Blocksy switches store yes/no.
	 *
	 * @param array $atts Element settings.
	 */
	public static function show_meta( array $atts ): bool {
		return 'no' !== (string) ( $atts['fc_ticker_meta'] ?? 'yes' );
	}
}
