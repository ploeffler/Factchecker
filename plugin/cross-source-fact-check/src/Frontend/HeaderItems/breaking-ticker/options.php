<?php
/**
 * Blocksy header element "Breaking News Ticker": settings.
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

$options = array( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Blocksy reads this exact variable name.
	blocksy_rand_md5() => array(
		'title'   => __( 'General', 'cross-source-fact-check' ),
		'type'    => 'tab',
		'options' => array(
			'fc_ticker_label' => array(
				'label'  => __( 'Label', 'cross-source-fact-check' ),
				'type'   => 'text',
				'design' => 'inline',
				'value'  => __( 'Breaking news', 'cross-source-fact-check' ),
				'desc'   => __( 'Shown in front of the running headlines.', 'cross-source-fact-check' ),
			),

			'fc_ticker_speed' => array(
				'label'  => __( 'Speed', 'cross-source-fact-check' ),
				'type'   => 'ct-number',
				'design' => 'inline',
				'value'  => 50,
				'min'    => 10,
				'max'    => 200,
				'desc'   => __( 'Pixels per second. Visitors who prefer reduced motion see a static list.', 'cross-source-fact-check' ),
			),

			'fc_ticker_meta'  => array(
				'label' => __( 'Show check status', 'cross-source-fact-check' ),
				'type'  => 'ct-switch',
				'value' => 'yes',
				'desc'  => __( 'Adds the rating or "Preliminary" after each headline.', 'cross-source-fact-check' ),
			),
		),
	),
);
