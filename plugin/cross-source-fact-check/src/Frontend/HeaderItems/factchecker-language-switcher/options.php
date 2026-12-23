<?php
/**
 * Blocksy header element "Language switch": options in the header builder.
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

$factchecker_language_choices = array(
	'name' => __( 'Language name', 'cross-source-fact-check' ),
	'code' => __( 'Language code', 'cross-source-fact-check' ),
);

if ( function_exists( 'blocksy_ordered_keys' ) ) {
	$factchecker_language_choices = blocksy_ordered_keys( $factchecker_language_choices );
}

$options = array( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Blocksy reads this variable from the included file.
	'factchecker_language_general' => array(
		'title'   => __( 'General', 'cross-source-fact-check' ),
		'type'    => 'tab',
		'options' => array(
			'factchecker_language_label' => array(
				'label'   => __( 'Entry', 'cross-source-fact-check' ),
				'type'    => 'ct-select',
				'value'   => 'name',
				'view'    => 'text',
				'design'  => 'inline',
				'choices' => $factchecker_language_choices,
				'desc'    => __( 'The languages come from Polylang or WPML. Without a multilingual plugin the element stays empty.', 'cross-source-fact-check' ),
			),
		),
	),
);
