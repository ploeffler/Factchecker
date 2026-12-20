<?php
/**
 * Assignment of sections to a display instance: "Local > Path = Remote > Path; Other = ".
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers: parse the rule text and apply it to category paths.
 */
final class Mapping {

	/**
	 * Rules from the setting text. Pairs are separated by ";" or line breaks; "A > B = C > D" renames,
	 * "A = " (empty target) keeps the section away from this display instance.
	 *
	 * @param string $text Setting.
	 * @return array<string,array<int,string>> Lower-case path key => target path (empty = leave out).
	 */
	public static function parse( string $text ): array {
		$rules = array();
		foreach ( preg_split( '/[;\n\r]+/', $text ) ?: array() as $pair ) {
			if ( ! str_contains( $pair, '=' ) ) {
				continue;
			}
			list( $from, $to ) = array_map( 'trim', explode( '=', $pair, 2 ) );
			$from              = self::path( $from );
			if ( ! $from ) {
				continue;
			}
			$rules[ self::key( $from ) ] = self::path( $to );
		}
		return $rules;
	}

	/**
	 * Applies the rules: the longest matching start of a path is replaced, the rest stays.
	 *
	 * @param string                       $text  Setting.
	 * @param array<int,array<int,string>> $paths Paths from the top.
	 * @return array<int,array<int,string>>
	 */
	public static function apply( string $text, array $paths ): array {
		$rules = self::parse( $text );
		if ( ! $rules ) {
			return $paths;
		}
		$out = array();
		foreach ( $paths as $path ) {
			$path = array_values( array_map( 'strval', (array) $path ) );
			for ( $len = count( $path ); $len >= 1; --$len ) {
				$key = self::key( array_slice( $path, 0, $len ) );
				if ( array_key_exists( $key, $rules ) ) {
					$path = $rules[ $key ] ? array_merge( $rules[ $key ], array_slice( $path, $len ) ) : array();
					break;
				}
			}
			if ( $path ) {
				$out[] = $path;
			}
		}
		return $out;
	}

	/**
	 * Path from text.
	 *
	 * @param string $text "A > B".
	 * @return string[]
	 */
	private static function path( string $text ): array {
		return array_values( array_filter( array_map( 'trim', explode( '>', $text ) ), static fn( string $s ): bool => '' !== $s ) );
	}

	/**
	 * Comparison key of a path.
	 *
	 * @param string[] $path Path.
	 */
	private static function key( array $path ): string {
		return mb_strtolower( implode( '>', $path ) );
	}
}
