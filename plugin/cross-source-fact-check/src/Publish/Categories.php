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
		return (string) \Factchecker\Lang\Target::run( static fn(): string => __( 'Other', 'cross-source-fact-check' ) );
	}

	/**
	 * Default ressorts.
	 *
	 * @return string[]
	 */
	public static function defaults(): array {
		// In the language of the posts, not the language of the admin who happens to open the page.
		return (array) \Factchecker\Lang\Target::run(
			static fn(): array => array(
				__( 'Politics', 'cross-source-fact-check' ),
				__( 'Business', 'cross-source-fact-check' ),
				__( 'Local & crime', 'cross-source-fact-check' ),
				__( 'World', 'cross-source-fact-check' ),
				__( 'Science', 'cross-source-fact-check' ),
				__( 'Culture', 'cross-source-fact-check' ),
				__( 'Sports', 'cross-source-fact-check' ),
				__( 'Regional', 'cross-source-fact-check' ),
				__( 'Other', 'cross-source-fact-check' ),
			)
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
	 * Inherited setting of a ressort: its own value when it has one, else the value of
	 * the nearest parent level, else the fallback. Read only, nothing is stored or
	 * created; the values come from the caller, usually from an option.
	 *
	 * @param string               $path     Section path, e.g. "Politics > Domestic".
	 * @param array<string,mixed>  $settings Values by section path.
	 * @param mixed                $fallback Value when neither the section nor a parent has one.
	 * @return mixed
	 */
	public static function inherited_setting( string $path, array $settings, mixed $fallback = null ): mixed {
		foreach ( self::levels( $path ) as $level ) {
			if ( array_key_exists( $level, $settings ) ) {
				return $settings[ $level ];
			}
		}
		return $fallback;
	}

	/**
	 * A section path from the deepest level up to the top level, e.g. "Politics > Domestic",
	 * "Politics".
	 *
	 * @param string $path Section path.
	 * @return string[]
	 */
	private static function levels( string $path ): array {
		$parts = array();
		foreach ( explode( '>', $path ) as $part ) {
			$part = trim( preg_replace( '/\s+/u', ' ', $part ) );
			if ( '' !== $part ) {
				$parts[] = $part;
			}
		}
		$levels = array();
		while ( $parts ) {
			$levels[] = implode( self::SEPARATOR, $parts );
			array_pop( $parts );
		}
		return $levels;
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
			$name  = (string) \Factchecker\Lang\Target::run( static fn(): string => __( 'News', 'cross-source-fact-check' ) );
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
		$match = null;
		foreach ( self::ressorts() as $name ) {
			if ( Sections::key( $name ) === Sections::key( $ressort ) ) {
				$match = $name;
				break;
			}
		}
		if ( null === $match ) {
			// "Politik" for a site whose section is called "Politics" (and the other way round).
			foreach ( self::ressorts() as $name ) {
				if ( SectionNames::same( $name, $ressort ) ) {
					$match = $name;
					break;
				}
			}
		}
		$ressort = $match ?? self::fallback();
		$parent  = self::parent();
		$term    = term_exists( $ressort, 'category', $parent );
		if ( ! $term ) {
			$term = wp_insert_term( $ressort, 'category', array( 'parent' => $parent ) );
		}
		return is_wp_error( $term ) ? 0 : (int) $term['term_id'];
	}

	/**
	 * Section tree including the fallback section "Other".
	 *
	 * @return array<string,array>
	 */
	public static function tree_with_fallback(): array {
		$tree = self::tree();
		foreach ( array_keys( $tree ) as $name ) {
			if ( Sections::key( (string) $name ) === Sections::key( self::fallback() ) ) {
				return $tree;
			}
		}
		return $tree + array( self::fallback() => array() );
	}

	/**
	 * How many new sub-sections may still be created today (limit set in the
	 * settings, 0 = none).
	 */
	public static function new_budget_left(): int {
		$limit = max( 0, (int) get_option( Sections::PER_DAY_OPTION, 5 ) );
		$state = (array) get_option( 'factchecker_new_sections_day', array() );
		$today = (string) wp_date( 'Y-m-d' );
		return max( 0, $limit - ( ( $state['day'] ?? '' ) === $today ? (int) ( $state['count'] ?? 0 ) : 0 ) );
	}

	/**
	 * Counts one newly created sub-section for today's limit.
	 */
	private static function note_new_section(): void {
		$state = (array) get_option( 'factchecker_new_sections_day', array() );
		$today = (string) wp_date( 'Y-m-d' );
		update_option(
			'factchecker_new_sections_day',
			array(
				'day'   => $today,
				'count' => ( ( $state['day'] ?? '' ) === $today ? (int) ( $state['count'] ?? 0 ) : 0 ) + 1,
			),
			false
		);
	}

	/**
	 * Category ids for a section path, one per level, deepest last. Existing
	 * categories are used first (name compared without regard to case); levels
	 * that are configured sections are created; other new names are created
	 * only while the daily limit allows and they are not on the block list.
	 * Where nothing more may be created, the path ends at the last level.
	 *
	 * @param string[] $path Names, section first.
	 * @return int[]
	 */
	public static function path_ids( array $path ): array {
		$path = array_values( array_filter( array_map( 'trim', $path ), static fn( string $n ): bool => '' !== $n ) );
		if ( ! $path ) {
			$path = array( self::fallback() );
		}
		$ids     = array();
		$first   = self::category( $path[0] );
		$ids[]   = $first;
		$known   = array_map( array( Sections::class, 'key' ), self::paths( self::tree_with_fallback() ) );
		$trail   = array( $path[0] );
		$parent  = $first;
		$blocked = (string) get_option( Sections::BLOCKLIST_OPTION, Sections::DEFAULT_BLOCKLIST );
		$count   = count( $path );
		for ( $i = 1; $i < $count && $parent; $i++ ) {
			if ( SectionNames::same( $path[ $i ], $path[ $i - 1 ] ) ) {
				continue; // "Sport" below "Sports" says nothing new.
			}
			$trail[] = $path[ $i ];
			$term    = term_exists( $path[ $i ], 'category', $parent ) ?: self::equivalent_child( $parent, $path[ $i ] );
			if ( ! $term ) {
				$configured = in_array( Sections::key( implode( self::SEPARATOR, $trail ) ), $known, true );
				if ( ! $configured && ( ! Sections::plausible( $path[ $i ], $blocked ) || self::new_budget_left() < 1 ) ) {
					break;
				}
				$term = wp_insert_term( $path[ $i ], 'category', array( 'parent' => $parent ) );
				if ( is_wp_error( $term ) ) {
					break;
				}
				if ( ! $configured ) {
					self::note_new_section();
				}
			}
			$parent = (int) ( is_array( $term ) ? $term['term_id'] : $term );
			$ids[]  = $parent;
		}
		return array_values( array_filter( $ids ) );
	}

	/**
	 * Child category of a parent that means the same as a name ("Sport" for "Sports").
	 *
	 * @param int    $parent_id Parent term id.
	 * @param string $name   Name.
	 * @return int Term id, 0 if none.
	 */
	public static function equivalent_child( int $parent_id, string $name ): int {
		$children = get_terms(
			array(
				'taxonomy'   => 'category',
				'parent'     => $parent_id,
				'hide_empty' => false,
			)
		);
		foreach ( is_array( $children ) ? $children : array() as $child ) {
			if ( SectionNames::same( (string) $child->name, $name ) ) {
				return (int) $child->term_id;
			}
		}
		return 0;
	}

	/**
	 * Whether a category with this name exists below the category of a path.
	 *
	 * @param string[] $path Section path (without the new name).
	 * @param string   $name Name.
	 */
	public static function child_exists( array $path, string $name ): bool {
		$parent = self::category( (string) ( $path[0] ?? self::fallback() ) );
		$count  = count( $path );
		for ( $i = 1; $i < $count && $parent; $i++ ) {
			$term   = term_exists( $path[ $i ], 'category', $parent );
			$parent = $term ? (int) ( is_array( $term ) ? $term['term_id'] : $term ) : 0;
		}
		return $parent && term_exists( $name, 'category', $parent );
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
		$name = (string) \Factchecker\Lang\Target::run( static fn(): string => __( 'Breaking news', 'cross-source-fact-check' ) );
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
