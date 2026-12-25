<?php
/**
 * One Customizer panel "Factchecker" for the Blocksy start page and single post.
 *
 * @package Factchecker
 */

namespace Factchecker\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Groups the start page and single post sections under a single panel.
 *
 * The section and setting ids stay unchanged, so saved choices keep working;
 * only the place of both sections in the Customizer moves.
 */
final class BlocksyPanel {

	public const PANEL = 'factchecker';

	/**
	 * Adds the shared panel once, before either section uses it.
	 *
	 * @param \WP_Customize_Manager $wp_customize Customizer.
	 */
	public static function register( $wp_customize ): void {
		if ( isset( $wp_customize->panels[ self::PANEL ] ) ) {
			return;
		}
		$wp_customize->add_panel(
			self::PANEL,
			array(
				'title'       => __( 'Factchecker', 'cross-source-fact-check' ),
				'description' => __( 'Start page and single post layouts for the Blocksy theme.', 'cross-source-fact-check' ),
				'priority'    => 2,
			)
		);
	}
}
