<?php
/**
 * Header element "Fact Check Traffic Light" for the Blocksy header builder.
 *
 * The element shows the traffic light of the check that 1.18 renders in the
 * sidebar summary: four levels with symbol, written label and the number of
 * claims per level. It reads the stored check of the shown post and prints
 * nothing elsewhere, so it never invents a state.
 *
 * @package Factchecker
 */

namespace Factchecker\Frontend;

use Factchecker\Display\Frontend;
use Factchecker\Display\SidebarWidget;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the markup of the header element and loads its stylesheet.
 */
final class HeaderAmpel {

	/** Blocksy ID of the element; matches the folder name in HeaderItems. */
	public const ITEM = 'factchecker-ampel';

	public const STYLE = 'factchecker-header-ampel';

	/** Post meta that marks a published event. */
	private const EVENT_META = '_fc_event_id';

	/**
	 * Hooks the stylesheet.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'style' ), 5 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'maybe_enqueue' ) );
	}

	/**
	 * Loads the stylesheet in the head on pages where the element can show up,
	 * so the header does not flash unstyled.
	 */
	public static function maybe_enqueue(): void {
		if ( ! function_exists( 'blocksy_attr_to_html' ) ) {
			return;
		}
		if ( 0 !== self::current_post() ) {
			self::enqueue();
		}
	}

	/**
	 * Registers the stylesheet; the badge colours come from the shared
	 * frontend stylesheet.
	 */
	public static function style(): void {
		wp_register_style(
			self::STYLE,
			plugins_url( 'assets/header-ampel.css', self::plugin_file() ),
			array( Frontend::STYLE ),
			defined( 'FACTCHECKER_VERSION' ) ? FACTCHECKER_VERSION : false
		);
	}

	/**
	 * Loads both stylesheets where the element shows up.
	 */
	public static function enqueue(): void {
		Frontend::enqueue();
		wp_enqueue_style( self::STYLE );
	}

	/**
	 * Markup of the element for the header builder; empty outside the single
	 * view of an event and while the post has no stored check.
	 *
	 * @param array<string,mixed> $atts Settings from the header builder.
	 * @param array<string,string> $attr Extra attributes of the builder.
	 */
	public static function output( array $atts, array $attr = array() ): string {
		$post_id = self::current_post();
		if ( 0 === $post_id ) {
			return '';
		}
		$settings = self::settings( $atts );
		$inner    = self::render( SidebarWidget::counts_for( $post_id ), $settings );
		if ( '' === $inner ) {
			return '';
		}
		self::enqueue();
		$class      = 'fc-side fc-header-ampel' . ( $settings['compact'] ? ' fc-header-ampel-compact' : '' );
		$attributes = self::attributes( $attr );
		return '<div class="' . esc_attr( $class ) . '"' . ( '' !== $attributes ? ' ' . $attributes : '' ) . '>' . $inner . '</div>';
	}

	/**
	 * Id of the shown event post, or 0 elsewhere.
	 */
	public static function current_post(): int {
		if ( ! is_singular( 'post' ) ) {
			return 0;
		}
		$post_id = (int) get_queried_object_id();
		return $post_id > 0 && (int) get_post_meta( $post_id, self::EVENT_META, true ) > 0 ? $post_id : 0;
	}

	/**
	 * Settings from the header builder with defaults for a missing value.
	 *
	 * @param array<string,mixed> $atts Settings from the header builder.
	 * @return array{title:string,labels:bool,counts:bool,compact:bool}
	 */
	public static function settings( array $atts ): array {
		return array(
			'title'   => trim( (string) ( $atts['ampel_title'] ?? '' ) ),
			'labels'  => self::yes( $atts['ampel_labels'] ?? 'yes' ),
			'counts'  => self::yes( $atts['ampel_counts'] ?? 'yes' ),
			'compact' => self::yes( $atts['ampel_compact'] ?? 'no' ),
		);
	}

	/**
	 * Traffic light with the four levels of 1.18; empty without counts.
	 *
	 * @param array<string,int>                            $counts   Claims per level.
	 * @param array{title?:string,labels?:bool,counts?:bool,compact?:bool} $settings Settings.
	 */
	public static function render( array $counts, array $settings = array() ): string {
		$counts = self::normalise( $counts );
		if ( ! $counts ) {
			return '';
		}
		$show_labels = ! isset( $settings['labels'] ) || (bool) $settings['labels'];
		$show_counts = ! isset( $settings['counts'] ) || (bool) $settings['counts'];
		$title       = trim( (string) ( $settings['title'] ?? '' ) );
		$html        = '';
		if ( '' !== $title ) {
			$html .= '<span class="fc-header-ampel-title">' . esc_html( $title ) . '</span>';
		}
		$html .= '<ul class="fc-header-ampel-list" aria-label="' . esc_attr__( 'Fact check status', 'cross-source-fact-check' ) . '">';
		foreach ( SidebarWidget::levels() as $level => $definition ) {
			$badge = 'fc-badge' . ( '' !== $definition['rating'] ? ' fc-r-' . $definition['rating'] : '' );
			$label = $show_labels
				? '<span class="fc-header-ampel-label">' . esc_html( $definition['label'] ) . '</span>'
				: '<span class="fc-sr">' . esc_html( $definition['label'] ) . '</span>';
			$html .= '<li class="fc-header-ampel-' . esc_attr( $level ) . '">'
				. '<span class="' . esc_attr( $badge ) . '"><span aria-hidden="true">' . esc_html( $definition['symbol'] ) . '</span> ' . $label . '</span>'
				. ( $show_counts ? ' <span class="fc-header-ampel-count">' . esc_html( (string) $counts[ $level ] ) . '</span>' : '' )
				. '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Every level of 1.18 with a non-negative count; empty when no claim
	 * carries a status, so the element stays away before a check.
	 *
	 * @param array<string,int> $counts Claims per level.
	 * @return array<string,int>
	 */
	private static function normalise( array $counts ): array {
		$normalised = array();
		$total      = 0;
		foreach ( array_keys( SidebarWidget::levels() ) as $level ) {
			$normalised[ $level ] = max( 0, (int) ( $counts[ $level ] ?? 0 ) );
			$total               += $normalised[ $level ];
		}
		return $total > 0 ? $normalised : array();
	}

	/**
	 * Attributes of the builder, escaped by Blocksy's helper.
	 *
	 * @param array<string,string> $attr Attributes.
	 */
	private static function attributes( array $attr ): string {
		return function_exists( 'blocksy_attr_to_html' ) ? blocksy_attr_to_html( $attr ) : '';
	}

	/**
	 * Reads a Blocksy switch value.
	 *
	 * @param mixed $value "yes" or "no", also accepts booleans.
	 */
	private static function yes( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( 'yes', '1', 'true', 'on' ), true );
	}

	/**
	 * Main plugin file; the constant ships with the plugin, the fallback keeps
	 * the class usable in tests.
	 */
	private static function plugin_file(): string {
		return defined( 'FACTCHECKER_FILE' ) ? FACTCHECKER_FILE : dirname( __DIR__, 2 ) . '/cross-source-fact-check.php';
	}
}
