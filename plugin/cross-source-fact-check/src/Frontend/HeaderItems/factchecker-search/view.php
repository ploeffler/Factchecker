<?php
/**
 * Blocksy header element "Search with prefilter": output.
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

$factchecker_atts = is_array( $atts ?? null ) ? $atts : array();

if ( function_exists( 'blocksy_translate_dynamic' ) ) {
	foreach ( array( 'fc_search_placeholder', 'fc_search_button' ) as $factchecker_key ) {
		if ( isset( $factchecker_atts[ $factchecker_key ] ) ) {
			$factchecker_atts[ $factchecker_key ] = blocksy_translate_dynamic(
				(string) $factchecker_atts[ $factchecker_key ],
				( $panel_type ?? '' ) . ':' . ( $section_id ?? '' ) . ':' . ( $item_id ?? '' ) . ':' . $factchecker_key
			);
		}
	}
}

$factchecker_class = 'ct-header-fc-search';

if ( function_exists( 'blocksy_default_akg' ) && function_exists( 'blocksy_visibility_classes' ) ) {
	$factchecker_class .= ' ' . blocksy_visibility_classes(
		blocksy_default_akg(
			'visibility',
			$factchecker_atts,
			array(
				'tablet' => true,
				'mobile' => true,
			)
		)
	);
}

$factchecker_attributes = isset( $attr ) && is_array( $attr ) && function_exists( 'blocksy_attr_to_html' ) ? blocksy_attr_to_html( $attr ) : '';

echo \Factchecker\Frontend\HeaderItems\HeaderSearch::render( $factchecker_atts, $factchecker_class, (string) $factchecker_attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in HeaderSearch::render().
