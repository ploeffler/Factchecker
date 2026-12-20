<?php
/**
 * Keywords (post tags): normalising, aliases, reuse of existing tags and the
 * merge of duplicates.
 *
 * @package Factchecker
 */

namespace Factchecker\Keywords;

use Factchecker\Grouping\Text;

defined( 'ABSPATH' ) || exit;

/**
 * Keyword helpers.
 */
final class Tags {

	public const ALIAS_OPTION = 'factchecker_keyword_aliases';
	public const HINT_COUNT   = 50;

	/**
	 * Comparison key: folded, letters and digits only ("Val d'Isère" and "val d isère" are one).
	 *
	 * @param string $name Keyword.
	 */
	public static function key( string $name ): string {
		return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', Text::fold( $name ) );
	}

	/**
	 * Parses the alias list: one line per keyword, "Canonical = alias = alias".
	 *
	 * @param string $text Option value.
	 * @return array<string,string> Key of an alias => canonical keyword.
	 */
	public static function parse_aliases( string $text ): array {
		$map = array();
		foreach ( preg_split( '/\R/u', $text ) ?: array() as $line ) {
			$names = array_values( array_filter( array_map( 'trim', explode( '=', $line ) ), static fn( string $n ): bool => '' !== $n ) );
			if ( count( $names ) < 2 ) {
				continue;
			}
			$map[ self::key( $names[0] ) ] = $names[0];
			foreach ( array_slice( $names, 1 ) as $alias ) {
				$key = self::key( $alias );
				if ( '' !== $key ) {
					$map[ $key ] = $names[0];
				}
			}
		}
		return $map;
	}

	/**
	 * Canonical form of a keyword: through the alias list, then onto an existing keyword with the same key.
	 *
	 * @param string               $name     Keyword as the AI wrote it.
	 * @param array<string,string> $aliases  From parse_aliases().
	 * @param array<string,string> $existing Key => name of existing keywords.
	 */
	public static function canonical( string $name, array $aliases, array $existing ): string {
		$name = trim( $name );
		$key  = self::key( $name );
		if ( '' === $key ) {
			return $name;
		}
		if ( isset( $aliases[ $key ] ) ) {
			$name = $aliases[ $key ];
			$key  = self::key( $name );
		}
		return $existing[ $key ] ?? $name;
	}

	/**
	 * Normalises the keywords of a new post (unique, aliases resolved, existing keywords reused).
	 *
	 * @param string[] $names Keywords.
	 * @return string[]
	 */
	public static function normalize( array $names ): array {
		$aliases  = self::parse_aliases( (string) get_option( self::ALIAS_OPTION, '' ) );
		$existing = self::existing();
		$out      = array();
		foreach ( $names as $name ) {
			$canonical                                    = self::canonical( (string) $name, $aliases, $existing );
			$out[ self::key( $canonical ) ?: $canonical ] = $canonical;
		}
		return array_values( $out );
	}

	/**
	 * Existing keywords: key => name (the most used spelling wins).
	 *
	 * @return array<string,string>
	 */
	public static function existing(): array {
		$out = array();
		foreach ( self::terms() as $term ) {
			$key = self::key( $term['name'] );
			if ( '' !== $key && ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $term['name'];
			}
		}
		return $out;
	}

	/**
	 * All keywords, most used first.
	 *
	 * @return array<int,array{id:int,name:string,count:int}>
	 */
	public static function terms(): array {
		$list = get_terms(
			array(
				'taxonomy'   => 'post_tag',
				'hide_empty' => false,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		$rows = array();
		foreach ( is_array( $list ) ? $list : array() as $term ) {
			$rows[] = array(
				'id'    => (int) $term->term_id,
				'name'  => (string) $term->name,
				'count' => (int) $term->count,
			);
		}
		return $rows;
	}

	/**
	 * Instruction for the check: reuse the most common existing keywords.
	 * Empty outside WordPress and without keywords.
	 */
	public static function instruction(): string {
		if ( ! function_exists( 'get_terms' ) ) {
			return '';
		}
		$names = array();
		foreach ( array_slice( self::terms(), 0, self::HINT_COUNT ) as $term ) {
			if ( $term['count'] > 0 ) {
				$names[] = $term['name'];
			}
		}
		if ( ! $names ) {
			return '';
		}
		return ' Existing keywords: ' . implode( '; ', $names ) . '. Where one of them names the same person, place or organisation, use it exactly as written instead of a new spelling; name a new keyword only when none fits.';
	}

	/**
	 * Plans the merge of duplicates.
	 *
	 * @param array<int,array{id:int,name:string,count:int}> $terms   Keywords (any order).
	 * @param array<string,string>                           $aliases From parse_aliases().
	 * @return array<int,array{from:int,into:int}> Keyword to remove and the one that stays.
	 */
	public static function plan( array $terms, array $aliases ): array {
		usort( $terms, static fn( array $a, array $b ): int => array( $b['count'], $a['id'] ) <=> array( $a['count'], $b['id'] ) );
		$by_key = array();
		foreach ( $terms as $term ) {
			$by_key[ self::key( $term['name'] ) ][] = $term;
		}
		$moves = array();
		foreach ( $terms as $term ) {
			$key    = self::key( $term['name'] );
			$target = $key;
			if ( isset( $aliases[ $key ] ) ) {
				$target = self::key( $aliases[ $key ] );
			}
			if ( '' === $key || empty( $by_key[ $target ] ) ) {
				continue;
			}
			// The most used keyword of the target group stays (first after sorting).
			$keep = $by_key[ $target ][0];
			if ( (int) $keep['id'] !== (int) $term['id'] ) {
				$moves[] = array(
					'from' => (int) $term['id'],
					'into' => (int) $keep['id'],
				);
			}
		}
		return $moves;
	}

	/**
	 * Repair task: merges duplicate keywords.
	 *
	 * @param bool $apply False only counts.
	 * @return int Keywords merged (or that would be).
	 */
	public static function run( bool $apply ): int {
		$moves = self::plan( self::terms(), self::parse_aliases( (string) get_option( self::ALIAS_OPTION, '' ) ) );
		if ( $apply ) {
			foreach ( $moves as $move ) {
				$posts = get_posts(
					array(
						'post_type'      => 'any',
						'post_status'    => 'any',
						'posts_per_page' => -1,
						'fields'         => 'ids',
						'tag_id'         => $move['from'],
					)
				);
				foreach ( $posts as $post_id ) {
					wp_set_post_tags( (int) $post_id, array( $move['into'] ), true );
				}
				wp_delete_term( $move['from'], 'post_tag' );
			}
		}
		return count( $moves );
	}

	/**
	 * Adds the merge to the repair tasks.
	 *
	 * @param array<string,array{label:string,text:string}> $tasks Tasks.
	 * @return array<string,array{label:string,text:string}>
	 */
	public static function add_task( array $tasks ): array {
		$tasks['tags'] = array(
			'label' => __( 'Merge duplicate keywords', 'cross-source-fact-check' ),
			'text'  => __( 'Merges keywords that differ only in spelling or are listed as aliases (for example "GTA VI" and "GTA 6") and moves their posts to the keyword used most.', 'cross-source-fact-check' ),
		);
		return $tasks;
	}
}
