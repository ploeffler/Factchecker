<?php
/**
 * Blocksy header element "Fact Check Traffic Light": view of the header
 * builder. The class decides whether there is a check to show.
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $atts ) ) {
	return;
}

echo \Factchecker\Frontend\HeaderAmpel::output( (array) $atts, isset( $attr ) && is_array( $attr ) ? $attr : array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- output() escapes the markup.
