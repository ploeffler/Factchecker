<?php
/**
 * Blocksy header element "Breaking News Ticker": output.
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

$factchecker_atts  = is_array( $atts ?? null ) ? $atts : array();
$factchecker_class = 'ct-header-fc-ticker';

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

$factchecker_attributes = isset( $attr ) && function_exists( 'blocksy_attr_to_html' ) ? blocksy_attr_to_html( $attr ) : '';
$factchecker_markup     = \Factchecker\Frontend\HeaderTicker::render( $factchecker_atts, $factchecker_class, $factchecker_attributes );

if ( '' === $factchecker_markup ) {
	return;
}

echo $factchecker_markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in HeaderTicker and Ticker.
