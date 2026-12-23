<?php
/**
 * Blocksy header element "Search with prefilter": configuration.
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

$config = array( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Blocksy reads this exact variable name.
	'name'             => __( 'Search with prefilter', 'cross-source-fact-check' ),
	'description'      => __( 'Search field with filters for section and focus topic. The filters only narrow the search result; the form submits to the normal WordPress search.', 'cross-source-fact-check' ),
	'excluded_from'    => array( 'offcanvas' ),
	'translation_keys' => array(
		array( 'key' => 'fc_search_placeholder' ),
		array( 'key' => 'fc_search_button' ),
	),
);
