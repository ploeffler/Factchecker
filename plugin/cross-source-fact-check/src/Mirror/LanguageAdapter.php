<?php
/**
 * What the display instance needs from a multilingual plugin (Polylang, WPML).
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * Languages of the multilingual plugin and the assignment of a post to one of them.
 */
interface LanguageAdapter {

	/**
	 * Languages the plugin knows: slug => locale (for example de => de_DE).
	 *
	 * @return array<string,string>
	 */
	public function languages(): array;

	/**
	 * Sets the language of a post and joins it to the translations of the siblings.
	 *
	 * @param int                $post_id  Post.
	 * @param string             $slug     Language slug of the post.
	 * @param array<string,int>  $siblings Other versions of the same report: language slug => post id.
	 */
	public function assign( int $post_id, string $slug, array $siblings ): void;
}
