<?php
/**
 * Blocksy header element "Fact Check Traffic Light": settings in the header
 * builder. Only Free option types are used.
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Blocksy reads this fixed variable name.
$options = array(
	'factchecker_ampel_general' => array(
		'title'   => __( 'General', 'cross-source-fact-check' ),
		'type'    => 'tab',
		'options' => array(
			'ampel_title'   => array(
				'label'   => __( 'Label', 'cross-source-fact-check' ),
				'type'    => 'text',
				'value'   => '',
				'desc'    => __( 'Optional text in front of the traffic light, for example "Fact check".', 'cross-source-fact-check' ),
				'divider' => 'bottom',
			),
			'ampel_labels'  => array(
				'label' => __( 'Show written labels', 'cross-source-fact-check' ),
				'type'  => 'ct-switch',
				'value' => 'yes',
				'desc'  => __( 'Turn off for a narrow header. The status stays available to screen readers and never relies on the colour alone.', 'cross-source-fact-check' ),
			),
			'ampel_counts'  => array(
				'label' => __( 'Show number of claims', 'cross-source-fact-check' ),
				'type'  => 'ct-switch',
				'value' => 'yes',
			),
			'ampel_compact' => array(
				'label' => __( 'Compact', 'cross-source-fact-check' ),
				'type'  => 'ct-switch',
				'value' => 'no',
			),
		),
	),
);
