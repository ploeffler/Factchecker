<?php
/**
 * Include and exclude rules for feed items: by keyword, section, language and
 * age. Rules are written one per line, for example "-keyword: horoscope" or
 * "age: 7d". Pure functions, no WordPress needed.
 *
 * @package Factchecker
 */

namespace Factchecker\Sources;

/**
 * Parses rule text and decides whether an item passes.
 */
final class Filter {

	/**
	 * Accepted field names (English and German) mapped to the canonical field.
	 */
	private const FIELDS = array(
		'keyword'   => 'keyword',
		'stichwort' => 'keyword',
		'section'   => 'section',
		'ressort'   => 'section',
		'language'  => 'language',
		'sprache'   => 'language',
		'age'       => 'age',
		'alter'     => 'age',
	);

	/**
	 * Parses rule text. Empty lines, comments (#) and unknown fields are skipped.
	 *
	 * @param string $text Rules, one per line: [-]field: value.
	 * @return array<int,array{field:string,exclude:bool,value:string}>
	 */
	public static function parse( string $text ): array {
		$rules = array();
		foreach ( preg_split( '/\R/u', $text ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] || ! preg_match( '/^([+-]?)\s*([\p{L}]+)\s*:\s*(.+)$/u', $line, $m ) ) {
				continue;
			}
			$field = self::FIELDS[ mb_strtolower( $m[2] ) ] ?? null;
			$value = trim( $m[3] );
			if ( null === $field || '' === $value ) {
				continue;
			}
			$exclude = '-' === $m[1];
			if ( 'age' === $field && ( $exclude || null === self::max_age( $value ) ) ) {
				continue;
			}
			$rules[] = array(
				'field'   => $field,
				'exclude' => $exclude,
				'value'   => $value,
			);
		}
		return $rules;
	}

	/**
	 * Maximum age in seconds from "36h", "7d" or "2w", or null if unreadable.
	 *
	 * @param string $value Age text.
	 */
	public static function max_age( string $value ): ?int {
		if ( ! preg_match( '/^(\d{1,4})\s*([hdw]?)$/i', trim( $value ), $m ) || 0 === (int) $m[1] ) {
			return null;
		}
		$unit = array(
			'h' => 3600,
			''  => 86400,
			'd' => 86400,
			'w' => 604800,
		);
		return (int) $m[1] * $unit[ strtolower( $m[2] ) ];
	}

	/**
	 * Whether an item passes the rules. Any matching exclude rule drops it.
	 * Include rules of one field are alternatives, different fields must all
	 * be satisfied. Unknown language or date never drops an item.
	 *
	 * @param array<int,array{field:string,exclude:bool,value:string}> $rules Parsed rules.
	 * @param array{title:string,text:string,sections:string[],language:string,published:int} $item Item.
	 * @param int                                                      $now   Current time.
	 */
	public static function passes( array $rules, array $item, int $now ): bool {
		$groups = array();
		foreach ( $rules as $rule ) {
			$hit = self::matches( $rule, $item, $now );
			if ( $rule['exclude'] ) {
				if ( true === $hit ) {
					return false;
				}
				continue;
			}
			$groups[ $rule['field'] ][] = $hit;
		}
		foreach ( $groups as $hits ) {
			if ( ! in_array( true, $hits, true ) && ! in_array( null, $hits, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether one rule matches; null when the item lacks the information.
	 *
	 * @param array{field:string,exclude:bool,value:string} $rule Rule.
	 * @param array<string,mixed>                           $item Item.
	 * @param int                                           $now  Current time.
	 */
	private static function matches( array $rule, array $item, int $now ): ?bool {
		$value = mb_strtolower( $rule['value'] );
		switch ( $rule['field'] ) {
			case 'keyword':
				return str_contains( mb_strtolower( $item['title'] . ' ' . $item['text'] ), $value );
			case 'section':
				if ( ! $item['sections'] ) {
					return null;
				}
				return in_array( $value, array_map( 'mb_strtolower', $item['sections'] ), true );
			case 'language':
				$lang = strtolower( (string) $item['language'] );
				if ( '' === $lang ) {
					return null;
				}
				$want = explode( '-', $value )[0];
				return explode( '-', $lang )[0] === $want;
			default:
				$limit = self::max_age( $rule['value'] );
				if ( null === $limit || $item['published'] <= 0 ) {
					return null;
				}
				return $limit >= $now - $item['published'];
		}
	}
}
