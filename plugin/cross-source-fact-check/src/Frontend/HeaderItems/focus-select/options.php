<?php
/**
 * Header element settings for the Blocksy builder (P19-21).
 *
 * @package Factchecker
 */

$options = array( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Blocksy reads this variable from the included file.
	blocksy_rand_md5() => array(
		'title'   => __( 'General', 'cross-source-fact-check' ),
		'type'    => 'tab',
		'options' => array(
			'header_focus_label'      => array(
				'label' => __( 'Label', 'cross-source-fact-check' ),
				'type'  => 'text',
				'value' => __( 'Focus topics', 'cross-source-fact-check' ),
				'desc'  => __( 'Heading of the focus topic choice in the header.', 'cross-source-fact-check' ),
			),
			'header_focus_count'      => array(
				'label'   => __( 'Number of topics', 'cross-source-fact-check' ),
				'type'    => 'ct-number',
				'value'   => 5,
				'min'     => 0,
				'max'     => 20,
				'desc'    => __( '0 shows all running focus topics.', 'cross-source-fact-check' ),
				'divider' => 'top',
			),
			'header_focus_show_count' => array(
				'label'   => __( 'Show number of reports', 'cross-source-fact-check' ),
				'type'    => 'ct-switch',
				'value'   => 'yes',
				'divider' => 'top',
			),
		),
	),
);

if ( 'header' === ( $panel_type ?? '' ) ) {
	$options[ blocksy_rand_md5() ] = array( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Blocksy reads this variable from the included file.
		'type'      => 'ct-condition',
		'condition' => array(
			'wp_customizer_current_view' => 'tablet|mobile',
		),
		'options'   => array(
			blocksy_rand_md5() => array(
				'type' => 'ct-divider',
			),
			'visibility'       => array(
				'label'       => __( 'Element Visibility', 'cross-source-fact-check' ),
				'type'        => 'ct-visibility',
				'design'      => 'block',
				'setting'     => array( 'transport' => 'postMessage' ),
				'allow_empty' => true,
				'value'       => blocksy_default_responsive_value(
					array(
						'tablet' => true,
						'mobile' => true,
					)
				),
				'choices'     => blocksy_ordered_keys(
					array(
						'tablet' => __( 'Tablet', 'cross-source-fact-check' ),
						'mobile' => __( 'Mobile', 'cross-source-fact-check' ),
					)
				),
			),
		),
	);
}
