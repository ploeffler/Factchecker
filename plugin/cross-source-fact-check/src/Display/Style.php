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
	 * CSS of the focus topic list and its event accordions: rows with a picture
	 * are about twice as high, the subtitle sits small under the title, the
	 * accordion arrow stays on the right. In the event table the opening symbol
	 * of the reports and the claims sits next to the title and next to "n/m".
	 */
	public static function focus_list_css(): string {
		return <<<'CSS'
.fc-focus-list--list .fc-focus-list__item {
	min-height: 2.6em;
}
.fc-focus-list--list .fc-focus-list__item:has(.fc-focus-list__media) {
	min-height: 5.2em;
	align-items: center;
}
.fc-focus-list__sub {
	display: -webkit-box;
	font-size: .8em;
	line-height: 1.35;
	margin-top: .15em;
	-webkit-box-orient: vertical;
	-webkit-line-clamp: 2;
	overflow: hidden;
}
.fc-accordion {
	margin-top: .6em;
	border-top: 1px solid var(--fc-line);
}
.fc-accordion > summary {
	display: flex;
	align-items: center;
	gap: .5em;
	padding: .45em 0;
	font-weight: 600;
	line-height: 1.3;
	list-style: none;
	cursor: pointer;
}
.fc-accordion > summary::-webkit-details-marker {
	display: none;
}
.fc-accordion > summary::after {
	content: "";
	flex: 0 0 auto;
	width: .5em;
	height: .5em;
	margin-inline-start: auto;
	border-right: 2px solid currentColor;
	border-bottom: 2px solid currentColor;
	transform: rotate(45deg);
	transition: transform .15s ease-in-out;
}
.fc-accordion[open] > summary::after {
	transform: rotate(-135deg);
}
/* Opening symbols in the event table: next to the title and next to "n/m". */
.fc-events td .fc-accordion {
    display: inline;
    margin: 0;
    border: 0;
}
.fc-events td .fc-accordion > summary {
    display: inline-flex;
    vertical-align: middle;
    margin-inline-start: .25em;
    padding: .3em;
    font-weight: 400;
}
.fc-events td .fc-accordion > summary::after {
    display: none;
}
.fc-events td .fc-accordion > summary::before {
    content: "";
    width: 0;
    height: 0;
    border-top: .34em solid transparent;
    border-bottom: .34em solid transparent;
    border-inline-start: .5em solid currentColor;
    transition: transform .15s ease-in-out;
}
.fc-events td .fc-accordion[open] > summary::before {
    transform: rotate(90deg);
}
.fc-events td .fc-accordion > summary:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: 2px;
}
.fc-events td .fc-accordion > ul {
    display: block;
    margin: .3em 0 .4em;
    padding-inline-start: 1.1em;
    font-size: .95em;
    line-height: 1.35;
    white-space: normal;
}
/* Reports and claims of an event side by side, over the full width of the row. */
.fc-accordions {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 0 1.5em;
	margin: .1em 0 .3em;
}
.fc-accordions > .fc-accordion {
	margin-top: 0;
}
.fc-events tr.fc-events-has-details > td {
	border-bottom: 0;
}
.fc-events-details-row > td.fc-events-details {
	padding-top: .1em;
}
.fc-accordion > ul {
	margin: .2em 0 .6em;
	padding-inline-start: 1.1em;
	font-size: .95em;
	line-height: 1.35;
}
.fc-accordion__claim {
	font-weight: 600;
}
.fc-accordion__meta,
.fc-accordion__rating {
	font-size: .9em;
	opacity: .75;
}
.fc-accordion__evidence {
	margin: .25em 0 .5em;
	padding-inline-start: 1.1em;
}
@media (prefers-reduced-motion: reduce) {
	.fc-accordion > summary::after,
	.fc-events td .fc-accordion > summary::before {
		transition: none;
	}
}
@media (max-width: 600px) {
	.fc-focus-list--grid,
	.fc-focus-list--cards {
		gap: .9em;
	}
	.fc-focus-list--list .fc-focus-list__media {
		flex-basis: 6.5em;
	}
	.fc-focus-list--list .fc-focus-list__item:has(.fc-focus-list__media) {
		min-height: 4.4em;
	}
	.fc-accordion > summary {
		font-size: .95em;
	}
	.fc-accordion > ul {
		padding-inline-start: .9em;
	}
}
/* Narrow places (sidebars, phones): one accordion per line and a block of its own. */
@container (max-width: 34rem) {
	.fc-accordions {
		grid-template-columns: minmax(0, 1fr);
	}
	.fc-events tr.fc-events-has-details {
		padding-bottom: 0;
		border-bottom: 0;
	}
	.fc-events tr.fc-events-details-row {
		padding-top: 0;
		border-bottom: 1px solid var(--fc-line);
	}
	.fc-events td.fc-events-details {
		display: block;
		margin-bottom: .3em;
		font-size: inherit;
		color: inherit;
	}
}
CSS;
	}

	/**
	 * Adds the focus list CSS to the frontend stylesheet, which prints it only where it is loaded.
	 */
	public static function focus_list_style(): void {
		if ( ! wp_style_is( Frontend::STYLE, 'registered' ) ) {
			return;
		}
		wp_add_inline_style( Frontend::STYLE, self::focus_list_css() );
	}

	/**
	 * Hooks the focus list style.
	 */
	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'focus_list_style' ), 20 );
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

// Issue #347 allows this file only, so the class hooks its focus list style itself.
Style::register();
