<?php
/**
 * Quality of the source evaluation: per source, the confirmed labels of the test set.
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Counts how often a source carried a claim and how that claim was confirmed.
 *
 * The reference is the hand-confirmed label of the test set (see #288), not the
 * rating of the page. A source is credited once per claim it names, even when it
 * is named twice. Claims confirmed as "nicht belegbar" name no source, so that
 * column only fills when a correction keeps the source.
 */
final class SourceQuality {

	public const OPTION = 'factchecker_source_quality';

	/**
	 * Confirmed claims per source before a rate is shown.
	 */
	public const MIN = 20;

	/**
	 * Confirmed labels of the test set.
	 */
	public const STATUSES = array( 'gedeckt', 'teilweise', 'nicht belegbar' );

	/**
	 * Reliability values set by hand.
	 */
	public const RELIABILITIES = array( 'normal', 'secured' );

	/**
	 * Normalised source name: lower case, without scheme, "www." and path.
	 *
	 * @param string $source Domain, URL or publisher string.
	 */
	public static function source_name( string $source ): string {
		$source = strtolower( trim( $source ) );
		if ( '' === $source ) {
			return '';
		}
		if ( str_contains( $source, '://' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure class, also runs without WordPress in tests/faktencheck.
			$host   = parse_url( $source, PHP_URL_HOST );
			$source = is_string( $host ) ? $host : $source;
		}
		$source = (string) preg_replace( '#^www\.#', '', $source );
		$source = (string) strtok( $source, '/' );
		return trim( $source );
	}

	/**
	 * One row per source with the counts of the confirmed labels and the hit rate.
	 *
	 * @param array<int,array<string,mixed>> $claims      Claims with status and quellen (domains).
	 * @param array<string,string>           $reliability Source => normal|secured.
	 * @param int                            $min         Confirmed claims before a rate is shown.
	 * @return array<int,array<string,mixed>> source, reliability, claims, gedeckt, teilweise, nicht belegbar, hit_rate (null below the minimum), enough.
	 * @throws \InvalidArgumentException On a label outside STATUSES.
	 */
	public static function measure( array $claims, array $reliability = array(), int $min = self::MIN ): array {
		$min = max( 0, $min );
		$acc = array();
		foreach ( $claims as $claim ) {
			$status = (string) ( $claim['status'] ?? '' );
			if ( ! in_array( $status, self::STATUSES, true ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain command-line message, not HTML.
				throw new \InvalidArgumentException( 'Unknown confirmed label: ' . $status );
			}
			$sources = array();
			foreach ( (array) ( $claim['quellen'] ?? array() ) as $source ) {
				$name = self::source_name( (string) $source );
				if ( '' !== $name ) {
					$sources[ $name ] = true;
				}
			}
			foreach ( array_keys( $sources ) as $name ) {
				if ( ! isset( $acc[ $name ] ) ) {
					$acc[ $name ] = array(
						'source'         => (string) $name,
						'reliability'    => 'secured' === ( $reliability[ $name ] ?? '' ) ? 'secured' : 'normal',
						'claims'         => 0,
						'gedeckt'        => 0,
						'teilweise'      => 0,
						'nicht belegbar' => 0,
					);
				}
				++$acc[ $name ]['claims'];
				++$acc[ $name ][ $status ];
			}
		}
		$rows = array();
		foreach ( $acc as $row ) {
			$row['hit_rate'] = $row['claims'] >= $min && $row['claims'] > 0 ? (float) ( $row['gedeckt'] / $row['claims'] ) : null;
			$row['enough']   = $row['claims'] >= $min;
			$rows[]          = $row;
		}
		usort(
			$rows,
			static fn( array $a, array $b ): int => ( (int) $b['claims'] <=> (int) $a['claims'] ) ?: strcasecmp( (string) $a['source'], (string) $b['source'] )
		);
		return $rows;
	}

	/**
	 * Measurement from test-set results ({ergebnisse: [...]} of #288).
	 *
	 * Only confirmed results count; unconfirmed entries are skipped.
	 *
	 * @param array<int,array<string,mixed>> $results     Results with bestaetigt and aussagen.
	 * @param array<string,string>           $reliability Source => normal|secured.
	 * @param int                            $min         Confirmed claims before a rate is shown.
	 * @return array{rows:array<int,array<string,mixed>>,confirmed:int,skipped:int,claims:int}
	 * @throws \InvalidArgumentException On a label outside STATUSES.
	 */
	public static function from_results( array $results, array $reliability = array(), int $min = self::MIN ): array {
		$claims    = array();
		$confirmed = 0;
		$skipped   = 0;
		foreach ( $results as $result ) {
			if ( ! is_array( $result ) || true !== ( $result['bestaetigt'] ?? false ) ) {
				++$skipped;
				continue;
			}
			++$confirmed;
			foreach ( (array) ( $result['aussagen'] ?? array() ) as $claim ) {
				if ( ! is_array( $claim ) ) {
					continue;
				}
				$claims[] = array(
					'status'  => (string) ( $claim['status'] ?? '' ),
					'quellen' => (array) ( $claim['quellen'] ?? array() ),
				);
			}
		}
		return array(
			'rows'      => self::measure( $claims, $reliability, $min ),
			'confirmed' => $confirmed,
			'skipped'   => $skipped,
			'claims'    => count( $claims ),
		);
	}

	/**
	 * Sums per hand-set reliability, to compare "normal" and "secured".
	 *
	 * @param array<int,array<string,mixed>> $rows Rows from measure().
	 * @param int                            $min  Confirmed claims before a rate is shown.
	 * @return array<int,array<string,mixed>> reliability, sources, claims, gedeckt, teilweise, nicht belegbar, hit_rate, enough.
	 */
	public static function by_reliability( array $rows, int $min = self::MIN ): array {
		$min = max( 0, $min );
		$sum = array();
		foreach ( $rows as $row ) {
			$key = 'secured' === ( $row['reliability'] ?? '' ) ? 'secured' : 'normal';
			if ( ! isset( $sum[ $key ] ) ) {
				$sum[ $key ] = array(
					'reliability'    => $key,
					'sources'        => 0,
					'claims'         => 0,
					'gedeckt'        => 0,
					'teilweise'      => 0,
					'nicht belegbar' => 0,
				);
			}
			++$sum[ $key ]['sources'];
			$sum[ $key ]['claims'] += (int) $row['claims'];
			foreach ( self::STATUSES as $status ) {
				$sum[ $key ][ $status ] += (int) $row[ $status ];
			}
		}
		foreach ( $sum as &$s ) {
			$s['hit_rate'] = $s['claims'] >= $min && $s['claims'] > 0 ? (float) ( $s['gedeckt'] / $s['claims'] ) : null;
			$s['enough']   = $s['claims'] >= $min;
		}
		unset( $s );
		ksort( $sum );
		return array_values( $sum );
	}

	/**
	 * Source => reliability from hand-set source attributes.
	 *
	 * @param array<int,array<string,mixed>> $sources Entries with url, feed_url or site_url and reliability.
	 * @return array<string,string>
	 */
	public static function reliability_map( array $sources ): array {
		$map = array();
		foreach ( $sources as $source ) {
			$reliability = in_array( (string) ( $source['reliability'] ?? '' ), self::RELIABILITIES, true ) ? (string) $source['reliability'] : 'normal';
			foreach ( array( 'url', 'feed_url', 'site_url' ) as $key ) {
				$host = self::source_name( (string) ( $source[ $key ] ?? '' ) );
				if ( '' === $host ) {
					continue;
				}
				if ( 'secured' === $reliability || ! isset( $map[ $host ] ) ) {
					$map[ $host ] = $reliability;
				}
			}
		}
		return $map;
	}

	/**
	 * Stores a measurement for the statistics page.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows from measure().
	 * @param array<string,mixed>            $meta File, sha256, min, confirmed, skipped, claims.
	 */
	public static function save( array $rows, array $meta = array() ): void {
		update_option(
			self::OPTION,
			array_merge(
				$meta,
				array(
					'rows' => $rows,
					'at'   => time(),
				)
			),
			false
		);
	}

	/**
	 * Last stored measurement, empty when none was run.
	 *
	 * @return array<string,mixed>
	 */
	public static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}
}
