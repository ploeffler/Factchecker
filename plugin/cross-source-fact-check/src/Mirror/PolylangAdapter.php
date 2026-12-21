<?php
/**
 * Polylang: language of a post and the translation group.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * Written after the documented API of Polylang (pll_languages_list, pll_set_post_language,
 * pll_save_post_translations). Not tested against a live Polylang.
 */
final class PolylangAdapter implements LanguageAdapter {

	/**
	 * Whether Polylang is active.
	 */
	public static function available(): bool {
		return function_exists( 'pll_languages_list' ) && function_exists( 'pll_set_post_language' ) && function_exists( 'pll_save_post_translations' );
	}

	/** {@inheritDoc} */
	public function languages(): array {
		$slugs   = array_values( (array) pll_languages_list( array( 'fields' => 'slug' ) ) );
		$locales = array_values( (array) pll_languages_list( array( 'fields' => 'locale' ) ) );
		$found   = array();
		foreach ( $slugs as $i => $slug ) {
			$found[ (string) $slug ] = (string) ( $locales[ $i ] ?? '' );
		}
		return $found;
	}

	/** {@inheritDoc} */
	public function assign( int $post_id, string $slug, array $siblings ): void {
		pll_set_post_language( $post_id, $slug );
		if ( $siblings ) {
			pll_save_post_translations( array( $slug => $post_id ) + $siblings );
		}
	}
}
