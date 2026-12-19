<?php
/**
 * Categories for event posts: one optional parent category (default
 * "Nachrichten") with the ressorts below it, plus the taxonomies for
 * rating and country.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

defined( 'ABSPATH' ) || exit;

/**
 * Category and taxonomy setup.
 */
final class Categories {

	public const PARENT_OPTION   = 'factchecker_parent_category';
	public const RESSORTS_OPTION = 'factchecker_ressorts';
	public const RATING_TAX      = 'fc_rating';
	public const REGION_TAX      = 'fc_region';
	public const FALLBACK        = 'Sonstiges';
	public const BREAKING        = 'Eilmeldung';

	/**
	 * Default ressorts.
	 *
	 * @return string[]
	 */
	public static function defaults(): array {
		return array( 'Politik', 'Wirtschaft', 'Chronik', 'International', 'Wissenschaft', 'Kultur', 'Sport', 'Regional', self::FALLBACK );
	}

	/**
	 * Configured ressorts, one per line; always contains the fallback.
	 *
	 * @return string[]
	 */
	public static function ressorts(): array {
		$raw  = get_option( self::RESSORTS_OPTION, '' );
		$list = '' === trim( (string) $raw ) ? self::defaults() : self::parse( (string) $raw );
		if ( ! in_array( self::FALLBACK, $list, true ) ) {
			$list[] = self::FALLBACK;
		}
		return $list;
	}

	/**
	 * Ressort names from text, one per line, without duplicates.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function parse( string $text ): array {
		$names = array();
		foreach ( preg_split( '/\R/u', $text ) as $line ) {
			$line = trim( preg_replace( '/\s+/u', ' ', $line ) );
			if ( '' !== $line && mb_strlen( $line ) <= 60 ) {
				$names[ mb_strtolower( $line ) ] = $names[ mb_strtolower( $line ) ] ?? $line;
			}
		}
		return array_values( $names );
	}

	/**
	 * Registers the rating and country taxonomies for posts.
	 */
	public static function register(): void {
		register_taxonomy(
			self::RATING_TAX,
			'post',
			array(
				'labels'            => array(
					'name'          => __( 'Bewertungen', 'factchecker' ),
					'singular_name' => __( 'Bewertung', 'factchecker' ),
				),
				'public'            => true,
				'hierarchical'      => false,
				'show_admin_column' => true,
				'show_in_rest'      => true,
				'rewrite'           => array( 'slug' => 'bewertung' ),
			)
		);
		register_taxonomy(
			self::REGION_TAX,
			'post',
			array(
				'labels'            => array(
					'name'          => __( 'Länder', 'factchecker' ),
					'singular_name' => __( 'Land', 'factchecker' ),
				),
				'public'            => true,
				'hierarchical'      => false,
				'show_admin_column' => true,
				'show_in_rest'      => true,
				'rewrite'           => array( 'slug' => 'land' ),
			)
		);
	}

	/**
	 * Parent category id; creates "Nachrichten" on first use. 0 means none.
	 */
	public static function parent(): int {
		$value = get_option( self::PARENT_OPTION, null );
		if ( null === $value || false === $value ) {
			$term  = term_exists( 'Nachrichten', 'category' );
			$term  = $term ? $term : wp_insert_term( 'Nachrichten', 'category' );
			$value = is_wp_error( $term ) ? 0 : (int) $term['term_id'];
			update_option( self::PARENT_OPTION, $value );
		}
		return (int) $value;
	}

	/**
	 * Category id of a ressort below the parent; created when missing.
	 *
	 * @param string $ressort Ressort name.
	 */
	public static function category( string $ressort ): int {
		if ( ! in_array( $ressort, self::ressorts(), true ) ) {
			$ressort = self::FALLBACK;
		}
		$parent = self::parent();
		$term   = term_exists( $ressort, 'category', $parent );
		if ( ! $term ) {
			$term = wp_insert_term( $ressort, 'category', array( 'parent' => $parent ) );
		}
		return is_wp_error( $term ) ? 0 : (int) $term['term_id'];
	}

	/**
	 * Category "Eilmeldung" under the parent category, created on first use.
	 */
	public static function breaking(): int {
		$parent = self::parent();
		$term   = term_exists( self::BREAKING, 'category', $parent );
		if ( ! $term ) {
			$term = wp_insert_term(
				self::BREAKING,
				'category',
				array(
					'parent' => $parent,
					'slug'   => 'eilmeldung',
				)
			);
		}
		return is_wp_error( $term ) ? 0 : (int) $term['term_id'];
	}
}
