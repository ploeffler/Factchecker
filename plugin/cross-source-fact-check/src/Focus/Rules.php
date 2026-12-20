<?php
/**
 * Keyword rules of a focus topic: which posts belong to it.
 *
 * @package Factchecker
 */

namespace Factchecker\Focus;

use Factchecker\Keywords\Tags;

defined( 'ABSPATH' ) || exit;

/**
 * Rule matching.
 */
final class Rules {

	/**
	 * Comparison keys of the rule lines, including every alias spelling of a listed keyword.
	 *
	 * @param string               $rules   One keyword per line.
	 * @param array<string,string> $aliases From Tags::parse_aliases() (alias key => canonical name).
	 * @return array<string,true>
	 */
	public static function keys( string $rules, array $aliases ): array {
		$keys = array();
		foreach ( preg_split( '/\R/u', $rules ) ?: array() as $line ) {
			$line = trim( $line );
			$key  = Tags::key( $line );
			if ( '' === $key ) {
				continue;
			}
			$canonical          = isset( $aliases[ $key ] ) ? Tags::key( $aliases[ $key ] ) : $key;
			$keys[ $canonical ] = true;
			foreach ( $aliases as $alias_key => $name ) {
				if ( Tags::key( $name ) === $canonical ) {
					$keys[ $alias_key ] = true;
				}
			}
		}
		return $keys;
	}

	/**
	 * Whether a post belongs to a focus topic by its keywords and date.
	 *
	 * @param string[]             $tag_names Keywords of the post.
	 * @param string               $rules     Rule lines of the focus topic.
	 * @param array<string,string> $aliases   Alias map.
	 * @param int                  $from      Start of the period (Unix time, 0 = open).
	 * @param int                  $to        End of the period (Unix time, 0 = open).
	 * @param int                  $time      Time of the post.
	 */
	public static function matches( array $tag_names, string $rules, array $aliases, int $from, int $to, int $time ): bool {
		if ( ( $from > 0 && $time < $from ) || ( $to > 0 && $time > $to ) ) {
			return false;
		}
		$wanted = self::keys( $rules, $aliases );
		if ( ! $wanted ) {
			return false;
		}
		foreach ( $tag_names as $name ) {
			$key = Tags::key( (string) $name );
			if ( isset( $wanted[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a focus topic is still running on a day.
	 *
	 * @param string $status running or closed.
	 * @param int    $to     End of the period (Unix time, 0 = open).
	 * @param int    $now    Now.
	 */
	public static function running( string $status, int $to, int $now ): bool {
		return 'closed' !== $status && ( 0 === $to || $to >= $now );
	}
}
