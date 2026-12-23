<?php
/**
 * Blocksy header element "Search with prefilter": settings.
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

$options = array( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Blocksy reads this exact variable name.
	blocksy_rand_md5() => array(
		'title'   => __( 'General', 'cross-source-fact-check' ),
		'type'    => 'tab',
		'options' => array(
			'fc_search_placeholder' => array(
				'label'  => __( 'Placeholder', 'cross-source-fact-check' ),
				'type'   => 'text',
				'design' => 'inline',
				'value'  => __( 'Search', 'cross-source-fact-check' ),
				'desc'   => __( 'Text in the empty search field.', 'cross-source-fact-check' ),
			),

			'fc_search_button'      => array(
				'label'  => __( 'Button', 'cross-source-fact-check' ),
				'type'   => 'text',
				'design' => 'inline',
				'value'  => __( 'Search', 'cross-source-fact-check' ),
				'desc'   => __( 'Label of the submit button.', 'cross-source-fact-check' ),
			),

			'fc_search_ressort'     => array(
				'label' => __( 'Section filter', 'cross-source-fact-check' ),
				'type'  => 'ct-switch',
				'value' => 'yes',
				'desc'  => __( 'Lets visitors narrow the search to one section.', 'cross-source-fact-check' ),
			),

			'fc_search_focus'       => array(
				'label' => __( 'Focus topic filter', 'cross-source-fact-check' ),
				'type'  => 'ct-switch',
				'value' => 'yes',
				'desc'  => __( 'Lets visitors narrow the search to one focus topic.', 'cross-source-fact-check' ),
			),
		),
	),
);

if ( 'header' === ( $panel_type ?? '' ) ) {
	$options[ blocksy_rand_md5() ] = array( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Blocksy reads this exact variable name.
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
