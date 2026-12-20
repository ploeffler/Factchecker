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
	public const SEPARATOR       = ' > ';
	public const DEPTH_OPTION    = 'factchecker_category_depth';

	/**
	 * Levels of the category hierarchy including the parent category, 2 to 5.
	 * With 3 (default): News, section, sub-section.
	 */
	public static function max_depth(): int {
		return min( 5, max( 2, (int) get_option( self::DEPTH_OPTION, 3 ) ) );
	}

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
	 * Top-level ressorts, one per line; always contains the fallback. Sub-sections
	 * ("Politics > Domestic") are not part of this list, see paths().
	 *
	 * @return string[]
	 */
	public static function ressorts(): array {
		$list = array_keys( self::tree() );
		if ( ! in_array( self::fallback(), $list, true ) ) {
			$list[] = self::fallback();
		}
		return $list;
	}

	/**
	 * Configured sections as tree: name => children (same shape, recursive).
	 *
	 * @return array<string,array>
	 */
	public static function tree(): array {
		$raw = get_option( self::RESSORTS_OPTION, '' );
		return '' === trim( (string) $raw ) ? array_fill_keys( self::defaults(), array() ) : self::parse_tree( (string) $raw );
	}

	/**
	 * All section paths in order, e.g. "Politics", "Politics > Domestic".
	 *
	 * @param array<string,array>|null $tree   Tree, default the configured one.
	 * @param string                   $prefix Path so far.
	 * @return string[]
	 */
	public static function paths( ?array $tree = null, string $prefix = '' ): array {
		$out = array();
		foreach ( $tree ?? self::tree() as $name => $children ) {
			$path  = $prefix . $name;
			$out[] = $path;
			$out   = array_merge( $out, self::paths( $children, $path . self::SEPARATOR ) );
		}
		return $out;
	}

	/**
	 * Section tree from text. A line is "Name", a path "Parent > Child" or a
	 * child indented below its parent (tab or at least two spaces per level).
	 * Duplicates (ignoring case) are merged, missing parents are added.
	 *
	 * @param string $text Text.
	 * @return array<string,array>
	 */
	public static function parse_tree( string $text ): array {
		$tree  = array();
		$stack = array(); // indent width => path array.
		foreach ( preg_split( '/\R/u', $text ) as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			preg_match( '/^[ \t]*/', $line, $m );
			$indent = strlen( str_replace( "\t", '  ', $m[0] ) );
			$parts  = array();
			foreach ( explode( '>', $line ) as $part ) {
				$part = trim( preg_replace( '/\s+/u', ' ', $part ) );
				if ( '' !== $part && mb_strlen( $part ) <= 60 ) {
					$parts[] = $part;
				}
			}
			if ( ! $parts ) {
				continue;
			}
			while ( $stack && array_key_last( $stack ) >= $indent ) {
				array_pop( $stack );
			}
			$base             = $stack ? end( $stack ) : array();
			$path             = array_merge( $base, $parts );
			$stack[ $indent ] = $path;
			$node             = &$tree;
			foreach ( $path as $name ) {
				$existing = null;
				foreach ( array_keys( $node ) as $key ) {
					if ( 0 === strcasecmp( (string) $key, $name ) ) {
						$existing = $key;
						break;
					}
				}
				$key = $existing ?? $name;
				if ( null === $existing ) {
					$node[ $key ] = array();
				}
				$node = &$node[ $key ];
			}
			unset( $node );
		}
		return $tree;
	}

	/**
	 * Tree as normalized text: one path per line, parents before children.
	 *
	 * @param array<string,array> $tree Tree.
	 */
	public static function tree_text( array $tree ): string {
		return implode( "\n", self::paths( $tree ) );
	}

	/**
	 * Ressort names from text, one per line, without duplicates; sub-sections
	 * are ignored.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function parse( string $text ): array {
		return array_keys( self::parse_tree( $text ) );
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
