<?php
/**
 * WPML: language of a post and the translation group (trid).
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * Written after the documented hooks of WPML (wpml_active_languages, wpml_element_trid,
 * wpml_set_element_language_details). Not tested against a live WPML.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the hooks are those of WPML.

final class WpmlAdapter implements LanguageAdapter {

	private const TYPE = 'post_post';

	/**
	 * Whether WPML is active.
	 */
	public static function available(): bool {
		return defined( 'ICL_SITEPRESS_VERSION' ) && has_filter( 'wpml_active_languages' );
	}

	/** {@inheritDoc} */
	public function languages(): array {
		$found = array();
		foreach ( (array) apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ) as $code => $language ) {
			$found[ (string) $code ] = (string) ( ( (array) $language )['default_locale'] ?? '' );
		}
		return $found;
	}

	/** {@inheritDoc} */
	public function assign( int $post_id, string $slug, array $siblings ): void {
		$trid   = false;
		$source = null;
		foreach ( $siblings as $sibling_slug => $sibling_id ) {
			$found = apply_filters( 'wpml_element_trid', null, (int) $sibling_id, self::TYPE );
			if ( $found ) {
				$trid   = (int) $found;
				$source = (string) $sibling_slug;
				break;
			}
		}
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => $post_id,
				'element_type'         => self::TYPE,
				'trid'                 => $trid,
				'language_code'        => $slug,
				'source_language_code' => $source,
			)
		);
	}
}
