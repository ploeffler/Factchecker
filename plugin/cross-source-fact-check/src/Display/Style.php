<?php
/**
 * Display style of check reports and event lists: one HTML, several looks.
 * The choice only adds a CSS class when the page is shown, so it applies to
 * existing posts as well and never changes what is stored.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

use Factchecker\Publish\Renderer;

defined( 'ABSPATH' ) || exit;

/**
 * Names, setting, class and sample report of the display styles.
 */
final class Style {

	public const OPTION  = 'factchecker_display_style';
	public const DEFAULT = 'mixed';

	/**
	 * Styles: key => label.
	 *
	 * @return array<string,string>
	 */
	public static function choices(): array {
		return array(
			'mixed' => __( 'Check protocol with cards (default): evidence matrix with coverage bars and collapsible evidence', 'cross-source-fact-check' ),
			'a'     => __( 'A: quiet and typographic, text first, hardly any frames', 'cross-source-fact-check' ),
			'b'     => __( 'B: cards with strong coverage bars', 'cross-source-fact-check' ),
			'c'     => __( 'C: check protocol with a ruled evidence matrix', 'cross-source-fact-check' ),
		);
	}

	/**
	 * A valid style key; anything unknown becomes the given fallback.
	 *
	 * @param mixed  $value    Value.
	 * @param string $fallback Key to use for an unknown value.
	 */
	public static function sanitize( $value, string $fallback = self::DEFAULT ): string {
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		return isset( self::choices()[ $value ] ) ? $value : $fallback;
	}

	/**
	 * Style of the site (setting).
	 */
	public static function current(): string {
		$style = self::sanitize( get_option( self::OPTION, self::DEFAULT ) );
		/**
		 * Filters the display style of the site.
		 *
		 * @param string $style One of mixed, a, b, c.
		 */
		return self::sanitize( apply_filters( 'factchecker_display_style', $style ) );
	}

	/**
	 * CSS class of a style; an empty or unknown style takes the site setting.
	 *
	 * @param string $style Style key or empty.
	 */
	public static function css_class( string $style = '' ): string {
		return 'fc-style-' . ( '' !== $style ? self::sanitize( $style, self::current() ) : self::current() );
	}

	/**
	 * Adds the style class to the report of a post when it is shown.
	 *
	 * @param string $content Post content.
	 */
	public static function apply( string $content ): string {
		if ( ! str_contains( $content, 'class="fc-report"' ) ) {
			return $content;
		}
		return str_replace( 'class="fc-report"', 'class="fc-report ' . esc_attr( self::css_class() ) . '"', $content );
	}

	/**
	 * Sample data for the preview in the settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function sample(): array {
		$source = static fn( string $key, string $name, bool $secured, string $genre ): array => array(
			'key'       => $key,
			'publisher' => $name,
			'owner'     => '',
			'financing' => '',
			'genre'     => $genre,
			'country'   => 'AT',
			'secured'   => $secured,
			'time'      => '',
			'title'     => __( 'Sample report', 'cross-source-fact-check' ),
			'url'       => '',
			'count'     => 1,
		);
		return array(
			'headline_long' => __( 'Ten people were injured in a traffic accident on Saturday evening, the police say.', 'cross-source-fact-check' ),
			'rating'        => 'multiple',
			'status'        => 'checked',
			'claims'        => array(
				array(
					'text'     => __( 'Ten people were injured.', 'cross-source-fact-check' ),
					'rating'   => 'official',
					'flags'    => array(),
					'evidence' => array(
						array(
							'source'    => 's1',
							'publisher' => 'Police',
							'url'       => '',
							'stance'    => 'stuetzt',
							'quote'     => __( 'Ten people were injured.', 'cross-source-fact-check' ),
						),
					),
				),
				array(
					'text'     => __( 'The road was closed for three hours.', 'cross-source-fact-check' ),
					'rating'   => 'multiple',
					'flags'    => array(),
					'evidence' => array(
						array(
							'source'    => 's2',
							'publisher' => 'Daily',
							'url'       => '',
							'stance'    => 'stuetzt',
							'quote'     => __( 'The road was closed for three hours.', 'cross-source-fact-check' ),
						),
					),
				),
			),
			'coverage'      => array(
				'media'       => 2,
				'independent' => 2,
				'secured'     => 1,
				'owners'      => array(),
				'countries'   => array( 'AT' ),
			),
			'sources'       => array(
				$source( 's1', 'Police', true, 'authority' ),
				$source( 's2', 'Daily', false, 'press' ),
			),
		);
	}

	/**
	 * Preview of a style with the sample report, in a light and a dark frame.
	 *
	 * @param string $style Style key.
	 */
	public static function preview( string $style ): string {
		$report = Renderer::render( self::sample() );
		$report = (string) preg_replace( '~<!--.*?-->~s', '', $report );
		$report = str_replace( 'class="fc-report"', 'class="fc-report ' . esc_attr( self::css_class( $style ) ) . '"', $report );
		$out    = '<div class="fc-style-preview">';
		foreach ( array(
			'light' => __( 'Light', 'cross-source-fact-check' ),
			'dark'  => __( 'Dark', 'cross-source-fact-check' ),
		) as $mode => $label ) {
			$out .= '<div class="fc-style-frame fc-style-frame-' . $mode . ( 'dark' === $mode ? ' is-dark-theme' : '' ) . '"><p class="fc-style-frame-label">' . esc_html( $label ) . '</p>' . $report . '</div>';
		}
		return $out . '</div>';
	}
}
