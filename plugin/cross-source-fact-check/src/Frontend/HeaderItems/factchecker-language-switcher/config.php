<?php
/**
 * Blocksy header element "Language switch": name in the header builder.
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

$config = array( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Blocksy reads this variable from the included file.
	'name'              => __( 'Language switch', 'cross-source-fact-check' ),
	'clone'             => true,
	'selective_refresh' => array(
		'factchecker_language_label',
	),
);
