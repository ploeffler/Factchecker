<?php
/**
 * Language versions on the display instance. The post carries its language (_fc_lang) and, when there are
 * several language versions of one report, a shared key (_fc_translation_group). If Polylang or WPML runs on
 * the display instance, the post is put into its language and joined to the versions with the same key.
 * Without such a plugin nothing happens. Concept (#163): no live test is possible yet.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * Language assignment and linking.
 */
final class Translations {

	public const META_LANG  = '_fc_lang';
	public const META_GROUP = '_fc_translation_group';

	/**
	 * Hooks (display instance: a post arrives through the REST API; the pull path calls apply() itself).
	 */
	public static function register(): void {
		add_action( 'rest_after_insert_post', array( self::class, 'on_rest' ), 20 );
	}

	/**
	 * After a post was written through the REST API.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function on_rest( $post ): void {
		if ( $post instanceof \WP_Post ) {
			self::apply( (int) $post->ID );
		}
	}

	/**
	 * Language of a new post as stored on it: the locale of the target language, or a filtered value.
	 *
	 * @param int    $post_id  Post.
	 * @param int    $event_id Event.
	 * @param string $locale   Locale of the target language.
	 */
	public static function stamp( int $post_id, int $event_id, string $locale ): void {
		update_post_meta( $post_id, self::META_LANG, $locale );
		/**
		 * Key shared by the language versions of one report. Empty (the default) means: no linking. The plugin
		 * publishes one post per event in one language, so it sets none itself.
		 *
		 * @param string $group    Key, default empty.
		 * @param int    $event_id Event.
		 * @param int    $post_id  Post.
		 * @param string $locale   Locale of the post.
		 */
		$group = sanitize_key( (string) apply_filters( 'factchecker_translation_group', '', $event_id, $post_id, $locale ) );
		if ( '' !== $group ) {
			update_post_meta( $post_id, self::META_GROUP, $group );
		}
	}

	/**
	 * The adapter of the multilingual plugin that is active, or null.
	 */
	public static function adapter(): ?LanguageAdapter {
		if ( PolylangAdapter::available() ) {
			$adapter = new PolylangAdapter();
		} elseif ( WpmlAdapter::available() ) {
			$adapter = new WpmlAdapter();
		} else {
			$adapter = null;
		}
		$filtered = apply_filters( 'factchecker_translation_adapter', $adapter );
		return $filtered instanceof LanguageAdapter ? $filtered : null;
	}

	/**
	 * Puts a post into its language and joins it to its language versions.
	 *
	 * @param int $post_id Post.
	 * @return bool Whether a language was set.
	 */
	public static function apply( int $post_id ): bool {
		$locale  = (string) get_post_meta( $post_id, self::META_LANG, true );
		$adapter = '' !== $locale ? self::adapter() : null;
		if ( ! $adapter ) {
			return false;
		}
		$group    = (string) get_post_meta( $post_id, self::META_GROUP, true );
		$siblings = array();
		if ( '' !== $group ) {
			foreach ( self::versions( $group, $post_id ) as $id ) {
				$siblings[ $id ] = (string) get_post_meta( $id, self::META_LANG, true );
			}
		}
		return self::assign_with( $adapter, $post_id, $locale, $siblings );
	}

	/**
	 * The logic without WordPress: which slug, which siblings.
	 *
	 * @param LanguageAdapter    $adapter  Multilingual plugin.
	 * @param int                $post_id  Post.
	 * @param string             $locale   Locale or language code of the post.
	 * @param array<int,string>  $siblings Other versions: post id => locale or language code.
	 * @return bool Whether a language was set (false: the plugin has no such language).
	 */
	public static function assign_with( LanguageAdapter $adapter, int $post_id, string $locale, array $siblings ): bool {
		$languages = $adapter->languages();
		$slug      = self::slug_for( $locale, $languages );
		if ( '' === $slug ) {
			return false;
		}
		$by_slug = array();
		foreach ( $siblings as $id => $sibling_locale ) {
			$sibling_slug = self::slug_for( (string) $sibling_locale, $languages );
			// One version per language; a second one of the same language is not linked.
			if ( '' !== $sibling_slug && $sibling_slug !== $slug && ! isset( $by_slug[ $sibling_slug ] ) ) {
				$by_slug[ $sibling_slug ] = (int) $id;
			}
		}
		$adapter->assign( $post_id, $slug, $by_slug );
		return true;
	}

	/**
	 * Language slug of the plugin for a locale or language code: the exact slug, then the locale, then the
	 * language part (pt_BR finds pt or pt_PT).
	 *
	 * @param string            $tag       Locale or code, e.g. de_DE, de, pt-br.
	 * @param array<string,string> $languages Slug => locale.
	 */
	public static function slug_for( string $tag, array $languages ): string {
		$tag = strtolower( str_replace( '_', '-', trim( $tag ) ) );
		if ( '' === $tag ) {
			return '';
		}
		foreach ( $languages as $slug => $locale ) {
			if ( strtolower( (string) $slug ) === $tag ) {
				return (string) $slug;
			}
		}
		foreach ( $languages as $slug => $locale ) {
			if ( '' !== $locale && strtolower( str_replace( '_', '-', (string) $locale ) ) === $tag ) {
				return (string) $slug;
			}
		}
		$base = explode( '-', $tag )[0];
		foreach ( $languages as $slug => $locale ) {
			if ( strtolower( (string) $slug ) === $base || explode( '-', strtolower( str_replace( '_', '-', (string) $locale ) ) )[0] === $base ) {
				return (string) $slug;
			}
		}
		return '';
	}

	/**
	 * Other posts with the same key.
	 *
	 * @param string $group   Key.
	 * @param int    $post_id Post to leave out.
	 * @return int[]
	 */
	private static function versions( string $group, int $post_id ): array {
		return array_map(
			'intval',
			(array) get_posts(
				array(
					'post_type'      => 'post',
					'post_status'    => 'any',
					'posts_per_page' => 20,
					'fields'         => 'ids',
					'post__not_in'   => array( $post_id ),
					'meta_key'       => self::META_GROUP, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- few posts per key.
					'meta_value'     => $group, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			)
		);
	}
}
