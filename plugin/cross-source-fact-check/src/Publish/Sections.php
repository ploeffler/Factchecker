<?php
/**
 * Decides the section and sub-section of an event. Hints in this order:
 * a fixed section on the source, the categories of the feed items, the path
 * in the URLs, the AI. Names found in the configured section tree win over
 * new names; new names are checked against a block list.
 *
 * Pure functions; Categories creates the terms and enforces the daily limit.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Grouping\Text;

defined( 'ABSPATH' ) || exit;

/**
 * Section decision.
 */
final class Sections {

	public const BLOCKLIST_OPTION = 'factchecker_section_blocklist';
	public const PER_DAY_OPTION   = 'factchecker_new_sections_per_day';
	public const BACKFILL_OPTION  = 'factchecker_section_backfill';
	public const VERSION          = 1;

	/**
	 * Names that are never turned into a section: advertising and words that
	 * say nothing about the topic.
	 */
	public const DEFAULT_BLOCKLIST = "Anzeige\nSponsored\nAdvertorial\nWerbung\nPromotion\nAd\nNews\nNachrichten\nAktuell\nTop\nStartseite\nHome\nAllgemein\nUncategorized\nOhne Kategorie";

	/**
	 * Words in URLs that are no section.
	 */
	private const URL_NOISE = array( 'feed', 'feeds', 'rss', 'atom', 'xml', 'index', 'www', 'news', 'rubrik', 'rubriken', 'ressort', 'kategorie', 'category', 'categories', 'section', 'sections', 'artikel', 'article', 'articles', 'story', 'stories', 'amp', 'print', 'de', 'en', 'at', 'ch', 'fr', 'it', 'es' );

	/**
	 * Name in comparable form: folded case, single spaces.
	 *
	 * @param string $name Name.
	 */
	public static function key( string $name ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', Text::fold( $name ) ) );
	}

	/**
	 * Whether a name is on the block list (one entry per line; "*" matches any characters).
	 *
	 * @param string $name      Name.
	 * @param string $blocklist Block list text.
	 */
	public static function blocked( string $name, string $blocklist ): bool {
		$key = self::key( $name );
		foreach ( preg_split( '/\R/u', $blocklist ) ?: array() as $entry ) {
			$entry = self::key( $entry );
			if ( '' === $entry ) {
				continue;
			}
			if ( false !== strpos( $entry, '*' ) ) {
				$pattern = '/^' . str_replace( '\*', '.*', preg_quote( $entry, '/' ) ) . '$/u';
				if ( preg_match( $pattern, $key ) ) {
					return true;
				}
			} elseif ( $entry === $key ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a name could be a section: letters, short, not blocked.
	 *
	 * @param string $name      Name.
	 * @param string $blocklist Block list text.
	 */
	public static function plausible( string $name, string $blocklist ): bool {
		$name = trim( $name );
		return mb_strlen( $name ) >= 2 && mb_strlen( $name ) <= 40 && count( preg_split( '/\s+/u', $name ) ?: array() ) <= 4 && 1 === preg_match( '/\p{L}/u', $name ) && ! self::blocked( $name, $blocklist );
	}

	/**
	 * Path of a name in the tree (first match in depth-first order).
	 *
	 * @param array<string,array> $tree   Tree name => children.
	 * @param string              $name   Name.
	 * @param string[]            $prefix Path so far.
	 * @return string[] Path with the names as configured, empty when not found.
	 */
	public static function find( array $tree, string $name, array $prefix = array() ): array {
		$key = self::key( $name );
		foreach ( $tree as $node => $children ) {
			if ( self::key( (string) $node ) === $key ) {
				return array_merge( $prefix, array( (string) $node ) );
			}
		}
		foreach ( $tree as $node => $children ) {
			$found = self::find( $children, $name, array_merge( $prefix, array( (string) $node ) ) );
			if ( $found ) {
				return $found;
			}
		}
		return array();
	}

	/**
	 * Children of a path in the tree.
	 *
	 * @param array<string,array> $tree Tree.
	 * @param string[]            $path Path.
	 * @return array<string,array>
	 */
	public static function children( array $tree, array $path ): array {
		foreach ( $path as $name ) {
			$next = null;
			foreach ( $tree as $node => $children ) {
				if ( self::key( (string) $node ) === self::key( $name ) ) {
					$next = $children;
					break;
				}
			}
			if ( null === $next ) {
				return array();
			}
			$tree = $next;
		}
		return $tree;
	}

	/**
	 * Canonical path (names as configured) for a path written in any case; names
	 * not in the tree are kept as written.
	 *
	 * @param array<string,array> $tree Tree.
	 * @param string[]            $path Path.
	 * @return string[]
	 */
	public static function canonical( array $tree, array $path ): array {
		$out = array();
		foreach ( $path as $name ) {
			$hit = null;
			foreach ( $tree as $node => $children ) {
				if ( self::key( (string) $node ) === self::key( $name ) ) {
					$hit  = (string) $node;
					$tree = $children;
					break;
				}
			}
			if ( null === $hit ) {
				$tree = array();
			}
			$out[] = $hit ?? trim( $name );
		}
		return $out;
	}

	/**
	 * Words of a URL path that may name a section: no numbers, dates, file
	 * names or the article's own slug (last segment of a permalink).
	 *
	 * @param string $url     URL.
	 * @param bool   $article Permalink of an article (its last segment is the slug); false for a feed URL.
	 * @return string[] Names like "Wirtschaft" or "Lokales Graz" in order of appearance.
	 */
	public static function url_names( string $url, bool $article ): array {
		$path     = (string) wp_parse_url( $url, PHP_URL_PATH );
		$segments = array_values( array_filter( explode( '/', trim( $path, '/' ) ), static fn( string $s ): bool => '' !== $s ) );
		if ( $article ) {
			array_pop( $segments );
		}
		$names = array();
		foreach ( $segments as $segment ) {
			$segment = rawurldecode( (string) preg_replace( '/\.(html?|php|xml|rss|atom)$/i', '', $segment ) );
			if ( preg_match( '/\d/', $segment ) || in_array( strtolower( $segment ), self::URL_NOISE, true ) ) {
				continue;
			}
			$name = trim( str_replace( array( '-', '_', '+' ), ' ', $segment ) );
			if ( mb_strlen( $name ) >= 3 && 1 === preg_match( '/^\p{L}[\p{L} ]*$/u', $name ) ) {
				$names[] = mb_convert_case( $name, MB_CASE_TITLE, 'UTF-8' );
			}
		}
		return $names;
	}

	/**
	 * Most frequent entries first; ties keep the order of first appearance.
	 *
	 * @param string[] $names Names, possibly repeated.
	 * @return string[]
	 */
	public static function by_frequency( array $names ): array {
		$count = array();
		$first = array();
		foreach ( $names as $i => $name ) {
			$key = self::key( $name );
			if ( '' === $key ) {
				continue;
			}
			$count[ $key ] = ( $count[ $key ] ?? 0 ) + 1;
			$first[ $key ] = $first[ $key ] ?? array( $i, trim( $name ) );
		}
		uksort(
			$count,
			static fn( string $a, string $b ): int => array( $count[ $b ], $first[ $a ][0] ) <=> array( $count[ $a ], $first[ $b ][0] )
		);
		return array_values( array_map( static fn( string $key ): string => $first[ $key ][1], array_keys( $count ) ) );
	}

	/**
	 * Decides the section path.
	 *
	 * Hints: fixed (paths like "Politik > Inland" set on the sources), feed
	 * (categories of the feed items), url (names from URLs), ai (ressort and
	 * sub as the model named them) and fallback (name of the "Other" section).
	 *
	 * @param array<string,array>  $tree      Configured sections.
	 * @param int                  $levels    Most levels of a path (section plus sub-sections).
	 * @param array<string,mixed>  $hints     Hints.
	 * @param string               $blocklist Block list text.
	 * @return array{path:string[],candidate:string,origin:string} Path found in the tree, and a new name to add below it ('' if none), with the level it came from.
	 */
	public static function decide( array $tree, int $levels, array $hints, string $blocklist ): array {
		$levels  = max( 1, $levels );
		$fixed   = array_map( 'strval', (array) ( $hints['fixed'] ?? array() ) );
		$feed    = self::by_frequency( array_map( 'strval', (array) ( $hints['feed'] ?? array() ) ) );
		$url     = self::by_frequency( array_map( 'strval', (array) ( $hints['url'] ?? array() ) ) );
		$ai      = (array) ( $hints['ai'] ?? array() );
		$ai_main = trim( (string) ( $ai['ressort'] ?? '' ) );
		$ai_sub  = trim( (string) ( $ai['sub'] ?? '' ) );
		$base    = array();
		$origin  = '';
		// 1. Section (and maybe more levels) of the event.
		$best = self::by_frequency( $fixed );
		if ( $best ) {
			$base   = self::canonical( $tree, array_values( array_filter( array_map( 'trim', explode( '>', $best[0] ) ) ) ) );
			$origin = 'fixed';
		}
		foreach ( array(
			'feed' => $feed,
			'url'  => $url,
		) as $level => $names ) {
			if ( $base ) {
				break;
			}
			foreach ( $names as $name ) {
				$found = self::find( $tree, $name );
				if ( $found ) {
					$base   = $found;
					$origin = $level;
					break;
				}
			}
		}
		if ( ! $base && '' !== $ai_main ) {
			$base   = self::canonical( $tree, array( $ai_main ) );
			$origin = 'ai';
		}
		if ( ! $base ) {
			$base   = array( (string) ( $hints['fallback'] ?? '' ) );
			$origin = 'fallback';
		}
		$base = array_slice( array_values( array_filter( $base, static fn( string $n ): bool => '' !== $n ) ), 0, $levels );
		if ( count( $base ) >= $levels ) {
			return array(
				'path'      => $base,
				'candidate' => '',
				'origin'    => $origin,
			);
		}
		// 2. A sub-section: names known in the tree first, then new names.
		$children = self::children( $tree, $base );
		$pool     = array(
			'feed' => $feed,
			'url'  => $url,
			'ai'   => '' !== $ai_sub ? array( $ai_sub ) : array(),
		);
		foreach ( $pool as $level => $names ) {
			foreach ( $names as $name ) {
				foreach ( array_keys( $children ) as $child ) {
					if ( self::key( (string) $child ) === self::key( $name ) ) {
						return array(
							'path'      => array_merge( $base, array( (string) $child ) ),
							'candidate' => '',
							'origin'    => $level,
						);
					}
				}
			}
		}
		$taken = array_map( array( self::class, 'key' ), $base );
		foreach ( $pool as $level => $names ) {
			foreach ( $names as $name ) {
				if ( in_array( self::key( $name ), $taken, true ) || self::find( $tree, $name ) || ! self::plausible( $name, $blocklist ) ) {
					continue;
				}
				return array(
					'path'      => $base,
					'candidate' => $name,
					'origin'    => $level,
				);
			}
		}
		return array(
			'path'      => $base,
			'candidate' => '',
			'origin'    => $origin,
		);
	}

	/**
	 * Hints from the articles of an event: fixed sections of their sources,
	 * feed categories and names from the article and feed addresses.
	 *
	 * @param array<int,array<string,mixed>> $articles Article rows with source_id, url and categories (JSON).
	 * @return array{fixed:string[],feed:string[],url:string[]}
	 */
	public static function collect( array $articles ): array {
		$fixed = array();
		$feed  = array();
		$url   = array();
		foreach ( $articles as $article ) {
			$source = (int) ( $article['source_id'] ?? 0 );
			if ( $source ) {
				$path = trim( (string) get_post_meta( $source, 'fc_section', true ) );
				if ( '' !== $path ) {
					$fixed[] = $path;
				}
				$url = array_merge( $url, self::url_names( (string) get_post_meta( $source, 'fc_feed_url', true ), false ) );
			}
			foreach ( (array) json_decode( (string) ( $article['categories'] ?? '' ), true ) as $name ) {
				$feed[] = (string) $name;
			}
			$url = array_merge( $url, self::url_names( (string) ( $article['url'] ?? '' ), true ) );
		}
		return array(
			'fixed' => $fixed,
			'feed'  => $feed,
			'url'   => $url,
		);
	}

	/**
	 * The tree as text for the prompt: "Politics (sub-sections: Domestic, Abroad), Business".
	 *
	 * @param array<string,array> $tree Tree.
	 */
	public static function tree_hint( array $tree ): string {
		$parts = array();
		foreach ( $tree as $name => $children ) {
			$parts[] = $name . ( $children ? ' (sub-sections: ' . implode( ', ', array_keys( $children ) ) . ')' : '' );
		}
		return implode( ', ', $parts );
	}

	/**
	 * Translates a new section name into the target language (one short
	 * model call). Returns the name unchanged if the model fails or no
	 * language is given.
	 *
	 * @param \Factchecker\AI\Provider $provider Language model.
	 * @param string                     $name     Name.
	 * @param string                     $language English name of the target language.
	 */
	public static function translate( $provider, string $name, string $language ): string {
		if ( '' === $language ) {
			return $name;
		}
		$schema   = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'name' ),
			'properties'           => array( 'name' => array( 'type' => 'string' ) ),
		);
		$provider = $provider instanceof \Factchecker\AI\Provider ? \Factchecker\AI\Base::tiered( $provider, 'routine' ) : $provider;
		try {
			$answer = $provider->complete(
				'You translate the name of a news section into ' . $language . '. Use the short name a newsroom would use. If it already is ' . $language . ', return it unchanged. Answer only as JSON following the schema.',
				'Name: ' . $name,
				$schema
			);
		} catch ( \Factchecker\AI\AiException $e ) {
			return $name;
		}
		$new = mb_substr( trim( Text::prose( wp_strip_all_tags( (string) ( $answer['name'] ?? '' ) ) ) ), 0, 40 );
		return '' !== $new ? $new : $name;
	}
}
