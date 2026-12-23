<?php
/**
 * Search with prefilter for the Blocksy header builder (P19-23).
 *
 * @package Factchecker
 */

namespace Factchecker\Frontend\HeaderItems;

use Factchecker\Focus\Focus;
use Factchecker\Publish\Categories;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a search form whose two selects narrow the result before the visitor
 * searches. The form submits to the normal WordPress search; the selects only
 * add the query vars "cat" (section, a category id) and "fc_focus" (focus
 * topic, a term slug).
 */
final class HeaderSearch {

	/** Element id and folder name; "search" alone belongs to the theme. */
	public const ID = 'factchecker-search';

	/** Query var of the section select, the same one the WordPress search reads. */
	public const PARAM_RESSORT = 'cat';

	/** Query var of the focus topic select; the taxonomy name is its own query var. */
	public const PARAM_FOCUS = 'fc_focus';

	/** Upper limit for each select. */
	public const MAX_CHOICES = 100;

	/**
	 * Clean element settings.
	 *
	 * @param array<string,mixed> $atts Element values from the header builder.
	 * @return array{placeholder:string,button:string,ressort:bool,focus:bool}
	 */
	public static function settings( array $atts ): array {
		return array(
			'placeholder' => self::text( $atts['fc_search_placeholder'] ?? '', __( 'Search', 'cross-source-fact-check' ) ),
			'button'      => self::text( $atts['fc_search_button'] ?? '', __( 'Search', 'cross-source-fact-check' ) ),
			'ressort'     => self::flag( $atts['fc_search_ressort'] ?? 'yes' ),
			'focus'       => self::flag( $atts['fc_search_focus'] ?? 'yes' ),
		);
	}

	/**
	 * Element markup with the wrapper the theme expects.
	 *
	 * @param array<string,mixed> $atts       Element values from the header builder.
	 * @param string              $classes    CSS classes for the wrapper.
	 * @param string              $attributes Already escaped HTML attributes for the wrapper.
	 */
	public static function render( array $atts = array(), string $classes = 'ct-header-fc-search', string $attributes = '' ): string {
		$attributes = trim( $attributes );

		return '<div class="' . esc_attr( trim( $classes ) ) . '"' . ( '' !== $attributes ? ' ' . $attributes : '' ) . '>'
			. self::markup( $atts, self::choices() )
			. '</div>';
	}

	/**
	 * Markup of the search form.
	 *
	 * @param array<string,mixed>                                    $atts    Element values from the header builder.
	 * @param array{ressorts?:array,focus?:array}                    $choices Choices of both filters.
	 * @param array{query?:string,ressort?:string,focus?:string}|null $current Values to keep; default from the request.
	 */
	public static function markup( array $atts, array $choices, ?array $current = null ): string {
		$opt = self::settings( $atts );
		$now = $current ?? self::current();

		$html  = '<form class="fc-header-search" role="search" method="get" action="' . esc_url( home_url( '/' ) ) . '">';
		$html .= '<label class="fc-header-search__query">';
		$html .= '<span class="screen-reader-text">' . esc_html__( 'Search for:', 'cross-source-fact-check' ) . '</span>';
		$html .= '<input type="search" name="s" value="' . esc_attr( (string) ( $now['query'] ?? '' ) ) . '" placeholder="' . esc_attr( $opt['placeholder'] ) . '">';
		$html .= '</label>';

		if ( $opt['ressort'] ) {
			$html .= self::select(
				self::PARAM_RESSORT,
				__( 'Section', 'cross-source-fact-check' ),
				__( 'All sections', 'cross-source-fact-check' ),
				(array) ( $choices['ressorts'] ?? array() ),
				(string) ( $now['ressort'] ?? '' )
			);
		}

		if ( $opt['focus'] ) {
			$html .= self::select(
				self::PARAM_FOCUS,
				__( 'Focus topic', 'cross-source-fact-check' ),
				__( 'All focus topics', 'cross-source-fact-check' ),
				(array) ( $choices['focus'] ?? array() ),
				(string) ( $now['focus'] ?? '' )
			);
		}

		$html .= '<button type="submit" class="fc-header-search__submit">' . esc_html( $opt['button'] ) . '</button>';
		$html .= '</form>';

		return $html;
	}

	/**
	 * Values of the running search, so the form keeps them after submitting.
	 *
	 * @param array<string,mixed>|null $request Query values; default the current request.
	 * @return array{query:string,ressort:string,focus:string}
	 */
	public static function current( ?array $request = null ): array {
		if ( null === $request ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- public search form, cleaned below.
			$request = wp_unslash( $_GET );
		}

		$ressort = (int) ( $request[ self::PARAM_RESSORT ] ?? 0 );

		return array(
			'query'   => sanitize_text_field( (string) ( $request['s'] ?? '' ) ),
			'ressort' => $ressort > 0 ? (string) $ressort : '',
			'focus'   => sanitize_title( (string) ( $request[ self::PARAM_FOCUS ] ?? '' ) ),
		);
	}

	/**
	 * Choices of both filters. A filter may pass its own list, e.g. a site with
	 * its own section order.
	 *
	 * @return array{ressorts:array<int,array{label:string,value:string}>,focus:array<int,array{label:string,value:string}>}
	 */
	public static function choices(): array {
		$choices = apply_filters( 'factchecker_header_search_choices', null );

		if ( is_array( $choices ) ) {
			return array(
				'ressorts' => self::normalize( $choices['ressorts'] ?? array() ),
				'focus'    => self::normalize( $choices['focus'] ?? array() ),
			);
		}

		return array(
			'ressorts' => self::terms( 'category', (int) get_option( Categories::PARENT_OPTION, 0 ), 'term_id' ),
			'focus'    => self::terms( Focus::TAXONOMY, null, 'slug' ),
		);
	}

	/**
	 * Terms of a taxonomy as select choices.
	 *
	 * @param string   $taxonomy  Taxonomy.
	 * @param int|null $parent_id Parent term id for the sections, null for any term.
	 * @param string   $field     "term_id" or "slug" as option value.
	 * @return array<int,array{label:string,value:string}>
	 */
	private static function terms( string $taxonomy, ?int $parent_id, string $field ): array {
		$args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'number'     => self::MAX_CHOICES,
		);

		if ( null !== $parent_id ) {
			$args['parent'] = $parent_id;
		}

		$out = array();
		foreach ( (array) get_terms( $args ) as $term ) {
			if ( ! is_object( $term ) || ! isset( $term->name ) ) {
				continue;
			}

			$value = 'term_id' === $field ? (string) ( $term->term_id ?? '' ) : (string) ( $term->slug ?? '' );
			if ( '' === $value ) {
				continue;
			}

			$out[] = array(
				'label' => (string) $term->name,
				'value' => $value,
			);
		}

		return $out;
	}

	/**
	 * Cleans a list of label/value pairs, e.g. one passed in by the filter.
	 *
	 * @param mixed $choices Choices.
	 * @return array<int,array{label:string,value:string}>
	 */
	private static function normalize( $choices ): array {
		$out = array();
		foreach ( is_array( $choices ) ? $choices : array() as $choice ) {
			if ( ! is_array( $choice ) ) {
				continue;
			}

			$value = (string) ( $choice['value'] ?? '' );
			if ( '' === $value ) {
				continue;
			}

			$out[] = array(
				'label' => (string) ( $choice['label'] ?? $value ),
				'value' => $value,
			);
		}

		return $out;
	}

	/**
	 * One select of the prefilter; empty when it has no choices.
	 *
	 * @param string                                      $name    Query var.
	 * @param string                                      $label   Accessible label.
	 * @param string                                      $all     Label of the empty choice.
	 * @param array<int,array{label:string,value:string}> $options Choices.
	 * @param string                                      $current Selected value.
	 */
	private static function select( string $name, string $label, string $all, array $options, string $current ): string {
		if ( ! $options ) {
			return '';
		}

		$html  = '<label class="fc-header-search__filter fc-header-search__filter--' . sanitize_html_class( $name ) . '">';
		$html .= '<span class="screen-reader-text">' . esc_html( $label ) . '</span>';
		$html .= '<select name="' . esc_attr( $name ) . '">';
		$html .= '<option value="">' . esc_html( $all ) . '</option>';

		foreach ( $options as $option ) {
			$value = (string) ( $option['value'] ?? '' );
			if ( '' === $value ) {
				continue;
			}

			$html .= '<option value="' . esc_attr( $value ) . '"' . ( $value === $current ? ' selected="selected"' : '' ) . '>'
				. esc_html( (string) ( $option['label'] ?? $value ) ) . '</option>';
		}

		return $html . '</select></label>';
	}

	/**
	 * Trimmed setting text, the fallback when it is empty.
	 *
	 * @param mixed  $value    Setting value.
	 * @param string $fallback Text to use for an empty value.
	 */
	private static function text( $value, string $fallback ): string {
		$text = trim( (string) $value );

		return '' !== $text ? $text : $fallback;
	}

	/**
	 * Reads a yes or no value from the settings. Blocksy switches store yes/no.
	 *
	 * @param mixed $value Setting value.
	 */
	private static function flag( $value ): bool {
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'true' ), true );
	}
}
