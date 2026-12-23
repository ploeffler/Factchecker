<?php
/**
 * Registers the plugin's own elements in the Blocksy header builder. Blocksy
 * loads each element from a folder that contains config.php, options.php and
 * view.php.
 *
 * @package Factchecker
 */

namespace Factchecker\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the element folder to the header builder through the Blocksy filter
 * "blocksy:header:items-paths". Blocksy keeps the paths of other plugins and
 * themes, and a save keeps every element ID in the header layout.
 */
final class BlocksyHeader {

	/** Blocksy applies this filter in inc/components/customizer-builder.php (checked in 2.1.66). */
	public const FILTER = 'blocksy:header:items-paths';

	/**
	 * Hooks the element folder into the header builder.
	 */
	public static function register(): void {
		add_filter( self::FILTER, array( self::class, 'paths' ) );
	}

	/**
	 * Appends the plugin's element folder and leaves foreign paths untouched.
	 *
	 * @param mixed $paths Paths from Blocksy and earlier filters.
	 * @return mixed
	 */
	public static function paths( $paths ) {
		if ( ! is_array( $paths ) ) {
			return $paths;
		}

		$root = self::items_root();

		if ( ! in_array( $root, $paths, true ) ) {
			$paths[] = $root;
		}

		return $paths;
	}

	/**
	 * Folder with one sub folder per header element.
	 */
	public static function items_root(): string {
		return __DIR__ . '/HeaderItems';
	}
}
