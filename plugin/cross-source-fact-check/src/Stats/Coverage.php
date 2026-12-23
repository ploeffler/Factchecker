<?php
/**
 * W5: section coverage per source and sections that rest on a single source.
 * Pure counting from the daily counters (see Table::rows()); nothing is calculated while the page is built.
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Articles per source and section, plus the gaps.
 */
final class Coverage {

		/**
		 * Matrix of sources and sections from counter rows.
		 *
		 * @param array<int,array<string,mixed>> $rows Counters: source_id, publisher, ressort, articles.
		 * @return array{sections:string[],sources:array<int,array<string,mixed>>,gaps:array<string,string[]>}
		 *         sections: sorted section names; sources: source_id, name, counts (section => articles), total;
		 *         gaps: section => names of the only source, for sections with exactly one source.
		 */
	public static function table( array $rows ): array {
			$sections = array();
			$sources  = array();
		foreach ( $rows as $row ) {
				$articles = (int) ( $row['articles'] ?? 0 );
			if ( $articles <= 0 ) {
				continue;
			}
				$id      = (int) ( $row['source_id'] ?? 0 );
				$ressort = (string) ( $row['ressort'] ?? '' );
				$name    = (string) ( $row['publisher'] ?? '' );

				$sections[ $ressort ] = true;
			if ( ! isset( $sources[ $id ] ) ) {
					$sources[ $id ] = array(
						'source_id' => $id,
						'name'      => $name,
						'counts'    => array(),
						'total'     => 0,
					);
			}
			if ( '' === $sources[ $id ]['name'] && '' !== $name ) {
					$sources[ $id ]['name'] = $name;
			}
				$sources[ $id ]['counts'][ $ressort ] = (int) ( $sources[ $id ]['counts'][ $ressort ] ?? 0 ) + $articles;
				$sources[ $id ]['total']             += $articles;
		}

			$names = array_map( 'strval', array_keys( $sections ) );
			usort( $names, static fn( string $a, string $b ): int => strcasecmp( $a, $b ) );

		foreach ( $sources as &$source ) {
			if ( '' === (string) $source['name'] ) {
					$source['name'] = '#' . (int) $source['source_id'];
			}
		}
			unset( $source );

			$gaps = array();
		foreach ( $names as $section ) {
				$with = array();
			foreach ( $sources as $source ) {
				if ( (int) ( $source['counts'][ $section ] ?? 0 ) > 0 ) {
					$with[] = (string) $source['name'];
				}
			}
			if ( 1 === count( $with ) ) {
					$gaps[ $section ] = $with;
			}
		}

			$list = array_values( $sources );
			usort(
				$list,
				static fn( array $a, array $b ): int => ( $b['total'] <=> $a['total'] ) ?: strcasecmp( (string) $a['name'], (string) $b['name'] )
			);

			return array(
				'sections' => $names,
				'sources'  => $list,
				'gaps'     => $gaps,
			);
	}
}
