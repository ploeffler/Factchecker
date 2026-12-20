<?php
/**
 * Merges duplicate sections of existing sites ("Sports" and "Sport", "Politics"
 * and "Politik", a sub-section that repeats its parent). Only through the
 * repair tool: preview first, then apply. Nothing is deleted without moving
 * its posts and sub-sections to the category that stays.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

defined( 'ABSPATH' ) || exit;

/**
 * Plans and applies the merge.
 */
final class CategoryMerge {

	/**
	 * Plans the merges.
	 *
	 * @param array<int,array{id:int,parent:int,name:string,count:int}> $terms     All categories.
	 * @param string[]                                                   $preferred Names in the language of the posts; a category with one of these stays.
	 * @return array<int,array{from:int,into:int}> Category to remove and the category that stays (moves its posts and children).
	 */
	public static function plan( array $terms, array $preferred = array() ): array {
		$by_id  = array();
		$groups = array();
		foreach ( $terms as $t ) {
			$by_id[ (int) $t['id'] ]        = $t;
			$groups[ (int) $t['parent'] ][] = $t;
		}
		$wanted = array_map( array( Sections::class, 'key' ), $preferred );
		$moves  = array();
		$gone   = array();
		// A sub-section that repeats its parent: its posts go to the parent.
		foreach ( $terms as $t ) {
			$parent = $by_id[ (int) $t['parent'] ] ?? null;
			if ( $parent && SectionNames::same( (string) $t['name'], (string) $parent['name'] ) ) {
				$moves[]                = array(
					'from' => (int) $t['id'],
					'into' => (int) $parent['id'],
				);
				$gone[ (int) $t['id'] ] = true;
			}
		}
		// Siblings with the same meaning.
		foreach ( $groups as $siblings ) {
			$siblings = array_values( array_filter( $siblings, static fn( array $s ): bool => empty( $gone[ (int) $s['id'] ] ) ) );
			$count    = count( $siblings );
			$taken    = array();
			for ( $i = 0; $i < $count; $i++ ) {
				if ( isset( $taken[ $i ] ) ) {
					continue;
				}
				$cluster = array( $siblings[ $i ] );
				for ( $j = $i + 1; $j < $count; $j++ ) {
					if ( ! isset( $taken[ $j ] ) && SectionNames::same( (string) $siblings[ $i ]['name'], (string) $siblings[ $j ]['name'] ) ) {
						$cluster[]   = $siblings[ $j ];
						$taken[ $j ] = true;
					}
				}
				if ( count( $cluster ) < 2 ) {
					continue;
				}
				usort(
					$cluster,
					static function ( array $a, array $b ) use ( $wanted ): int {
						$pa = in_array( Sections::key( (string) $a['name'] ), $wanted, true ) ? 1 : 0;
						$pb = in_array( Sections::key( (string) $b['name'] ), $wanted, true ) ? 1 : 0;
						return array( $pb, (int) $b['count'], - (int) $b['id'] ) <=> array( $pa, (int) $a['count'], - (int) $a['id'] );
					}
				);
				$keep = (int) $cluster[0]['id'];
				foreach ( array_slice( $cluster, 1 ) as $dup ) {
					$moves[] = array(
						'from' => (int) $dup['id'],
						'into' => $keep,
					);
				}
			}
		}
		return $moves;
	}

	/**
	 * All categories as rows for plan().
	 *
	 * @return array<int,array{id:int,parent:int,name:string,count:int}>
	 */
	public static function terms(): array {
		$rows = array();
		$list = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
			)
		);
		foreach ( is_array( $list ) ? $list : array() as $term ) {
			$rows[] = array(
				'id'     => (int) $term->term_id,
				'parent' => (int) $term->parent,
				'name'   => (string) $term->name,
				'count'  => (int) $term->count,
			);
		}
		return $rows;
	}

	/**
	 * Runs the merge, a few rounds because merging can reveal new pairs
	 * (the children of two merged parents).
	 *
	 * @param bool $apply False only counts.
	 * @return int Categories merged (or that would be merged).
	 */
	public static function run( bool $apply ): int {
		$total     = 0;
		$preferred = \Factchecker\Publish\Categories::defaults();
		for ( $round = 0; $round < 4; $round++ ) {
			$moves = self::plan( self::terms(), $preferred );
			if ( ! $moves ) {
				break;
			}
			$total += count( $moves );
			if ( ! $apply ) {
				break;
			}
			foreach ( $moves as $move ) {
				self::merge( $move['from'], $move['into'] );
			}
		}
		return $total;
	}

	/**
	 * Moves posts and sub-sections of one category to another and deletes it.
	 *
	 * @param int $from Category to remove.
	 * @param int $into Category that stays.
	 */
	private static function merge( int $from, int $into ): void {
		$posts = get_posts(
			array(
				'post_type'      => 'any',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'cat'            => $from,
			)
		);
		foreach ( $posts as $post_id ) {
			wp_set_post_categories( (int) $post_id, array( $into ), true );
		}
		$children = get_terms(
			array(
				'taxonomy'   => 'category',
				'parent'     => $from,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		foreach ( is_array( $children ) ? $children : array() as $child ) {
			wp_update_term( (int) $child, 'category', array( 'parent' => $into ) );
		}
		foreach ( array( \Factchecker\Publish\Categories::PARENT_OPTION, \Factchecker\Publish\Categories::BREAKING_OPTION ) as $option ) {
			if ( (int) get_option( $option, 0 ) === $from ) {
				update_option( $option, $into );
			}
		}
		wp_delete_term( $from, 'category', array( 'default' => $into ) );
	}
}
