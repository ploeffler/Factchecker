<?php
/**
 * Logo and menu icon of the plugin.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Brand elements for the admin screens.
 */
final class Branding {

	/**
	 * Single-colour mark for the admin menu. WordPress recolours it to the admin colour scheme.
	 */
	private const MENU_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 256 256"><g fill="black"><path fill-rule="evenodd" d="M128 18 223 73v110L128 238 33 183V73zm0 22L52 84v88l76 44 76-44V84z"/><circle cx="128" cy="128" r="46"/></g><path d="M108 130l16 16 30-36" fill="none" stroke="white" stroke-width="14" stroke-linecap="round" stroke-linejoin="round"/></svg>';

	/**
	 * Menu icon as data URI.
	 */
	public static function menu_icon(): string {
		return 'data:image/svg+xml;base64,' . base64_encode( self::MENU_SVG ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Static SVG, the format WordPress expects for menu icons.
	}

	/**
	 * Page heading with the logo mark.
	 *
	 * @param string $title Already translated title.
	 */
	public static function title( string $title ): string {
		$logo = plugins_url( 'assets/logo-mark.svg', FACTCHECKER_FILE );
		return '<h1 class="factchecker-title"><img src="' . esc_url( $logo ) . '" alt="" width="32" height="32" style="vertical-align:middle;margin-right:8px"> ' . esc_html( $title ) . '</h1>';
	}
}
