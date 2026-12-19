<?php
/**
 * Categories for event posts: one optional parent category (default
 * "News") with the sections below it, plus the taxonomies for rating and
 * country. Names are created in the site language.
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
	public const BREAKING_OPTION = 'factchecker_breaking_category';

	/**
	 * Section for everything else; always part of the list.
	 */
	public static function fallback(): string {
		return __( 'Other', 'cross-source-fact-check' );
	}

	/**
	 * Default ressorts.
	 *
	 * @return string[]
	 */
	public static function defaults(): array {
		return array(
			__( 'Politics', 'cross-source-fact-check' ),
			__( 'Business', 'cross-source-fact-check' ),
			__( 'Local & crime', 'cross-source-fact-check' ),
			__( 'World', 'cross-source-fact-check' ),
			__( 'Science', 'cross-source-fact-check' ),
			__( 'Culture', 'cross-source-fact-check' ),
			__( 'Sports', 'cross-source-fact-check' ),
			__( 'Regional', 'cross-source-fact-check' ),
			self::fallback(),
		);
	}

	/**
	 * Configured ressorts, one per line; always contains the fallback.
	 *
	 * @return string[]
	 */
	public static function ressorts(): array {
		$raw  = get_option( self::RESSORTS_OPTION, '' );
		$list = '' === trim( (string) $raw ) ? self::defaults() : self::parse( (string) $raw );
		if ( ! in_array( self::fallback(), $list, true ) ) {
			$list[] = self::fallback();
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
					'name'          => __( 'Ratings', 'cross-source-fact-check' ),
					'singular_name' => __( 'Rating', 'cross-source-fact-check' ),
				),
				'public'            => true,
				'hierarchical'      => false,
				'show_admin_column' => true,
				'show_in_rest'      => true,
				'rewrite'           => array( 'slug' => 'rating' ),
			)
		);
		register_taxonomy(
			self::REGION_TAX,
			'post',
			array(
				'labels'            => array(
					'name'          => __( 'Countries', 'cross-source-fact-check' ),
					'singular_name' => __( 'Country', 'cross-source-fact-check' ),
				),
				'public'            => true,
				'hierarchical'      => false,
				'show_admin_column' => true,
				'show_in_rest'      => true,
				'rewrite'           => array( 'slug' => 'country' ),
			)
		);
	}

	/**
	 * Parent category id; creates "News" on first use. 0 means none.
	 */
	public static function parent(): int {
		$value = get_option( self::PARENT_OPTION, null );
		if ( null === $value || false === $value ) {
			$name  = __( 'News', 'cross-source-fact-check' );
			$term  = term_exists( $name, 'category' );
			$term  = $term ? $term : wp_insert_term( $name, 'category' );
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
			$ressort = self::fallback();
		}
		$parent = self::parent();
		$term   = term_exists( $ressort, 'category', $parent );
		if ( ! $term ) {
			$term = wp_insert_term( $ressort, 'category', array( 'parent' => $parent ) );
		}
		return is_wp_error( $term ) ? 0 : (int) $term['term_id'];
	}

	/**
	 * Category "Breaking news" under the parent category, created on first
	 * use. Its id is stored, so renaming the category keeps it working.
	 *
	 * @param bool $create Create it when missing.
	 * @return int Term id, 0 if missing.
	 */
	public static function breaking( bool $create = true ): int {
		$id = (int) get_option( self::BREAKING_OPTION, 0 );
		if ( $id && term_exists( $id, 'category' ) ) {
			return $id;
		}
		if ( ! $create ) {
			return 0;
		}
		$name = __( 'Breaking news', 'cross-source-fact-check' );
		$term = term_exists( $name, 'category', self::parent() );
		$term = $term ? $term : wp_insert_term( $name, 'category', array( 'parent' => self::parent() ) );
		$id   = is_wp_error( $term ) ? 0 : (int) $term['term_id'];
		update_option( self::BREAKING_OPTION, $id );
		return $id;
	}

	/**
	 * Term id of a rating in the rating taxonomy (slug = rating key, name =
	 * label in the site language), created when missing.
	 *
	 * @param string $rating Rating key.
	 */
	public static function rating_term( string $rating ): int {
		$term = get_term_by( 'slug', $rating, self::RATING_TAX );
		if ( $term ) {
			return (int) $term->term_id;
		}
		$term = wp_insert_term( \Factchecker\Check\Rating::label( $rating ), self::RATING_TAX, array( 'slug' => $rating ) );
		return is_wp_error( $term ) ? 0 : (int) $term['term_id'];
	}
}
