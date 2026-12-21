<?php
/**
 * Ready-made source lists shipped with the plugin: official sources and
 * alert feeds of authorities, and news agencies. The files are in the
 * Factchecker JSON format (see Exporter), so users do not have to research
 * feeds themselves. Existing sources are never changed.
 *
 * @package Factchecker
 */

namespace Factchecker\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * The shipped lists and their import.
 */
final class Catalog {

	/**
	 * Owners whose terms allow non-commercial use only (checked 2026-12-21).
	 * The feeds are imported as listed; the notice is only information, the
	 * operator is responsible for the terms of use.
	 */
	private const NON_COMMERCIAL = array( 'ANSA', 'ČTK' );

	/**
	 * Lists: id => file name in data/feeds.
	 *
	 * @return array<string,string>
	 */
	public static function files(): array {
		return array(
			'official-core' => 'official-core.json',
			'official-more' => 'official-more.json',
			'agencies'      => 'agencies.json',
			'broadcasters'  => 'broadcasters.json',
		);
	}

	/**
	 * Labels and descriptions of the lists.
	 *
	 * @return array<string,array{label:string,description:string}>
	 */
	public static function labels(): array {
		return array(
			'official-core' => array(
				'label'       => __( 'Authorities, core: alerts, police, weather, CERT', 'cross-source-fact-check' ),
				'description' => __( 'Civil protection and weather warnings, police, national CERTs and product warnings. Start here.', 'cross-source-fact-check' ),
			),
			'official-more' => array(
				'label'       => __( 'Authorities, further: ministries, parliaments, regulators, statistics', 'cross-source-fact-check' ),
				'description' => __( 'Other official sources. Many posts: official sources are checked on their own.', 'cross-source-fact-check' ),
			),
			'agencies'      => array(
				'label'       => __( 'News agencies', 'cross-source-fact-check' ),
				'description' => __( 'Agency feeds from Europe and neighbouring countries.', 'cross-source-fact-check' ),
			),
			'broadcasters'  => array(
				'label'       => __( 'Broadcasters and EU media (where an agency has no feed)', 'cross-source-fact-check' ),
				'description' => __( 'Public broadcasters and EU media as a replacement for missing agency feeds.', 'cross-source-fact-check' ),
			),
		);
	}

	/**
	 * Entries of one list.
	 *
	 * @param string $id List id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function entries( string $id ): array {
		static $cache = array();
		$files        = self::files();
		if ( ! isset( $files[ $id ] ) ) {
			return array();
		}
		if ( ! isset( $cache[ $id ] ) ) {
			$path         = dirname( __DIR__, 2 ) . '/data/feeds/' . $files[ $id ];
			$json         = is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- plugin file.
			$cache[ $id ] = Exporter::from_json( $json );
		}
		return $cache[ $id ];
	}

	/**
	 * Region of an entry: the country or institution level folder
	 * ("Authorities > Germany > Police" gives "Germany").
	 *
	 * @param array<string,mixed> $entry Entry.
	 */
	public static function region( array $entry ): string {
		$parts = array_map( 'trim', explode( '>', (string) ( $entry['folders'][0] ?? '' ) ) );
		return (string) ( $parts[1] ?? $parts[0] );
	}

	/**
	 * Regions of the given lists with the number of feeds.
	 *
	 * @param string[] $ids List ids.
	 * @return array<string,int>
	 */
	public static function regions( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			foreach ( self::entries( $id ) as $entry ) {
				$region         = self::region( $entry );
				$out[ $region ] = ( $out[ $region ] ?? 0 ) + 1;
			}
		}
		ksort( $out, SORT_LOCALE_STRING );
		return $out;
	}

	/**
	 * Whether the terms of the entry's owner allow non-commercial use only.
	 *
	 * @param array<string,mixed> $entry Entry.
	 */
	public static function non_commercial( array $entry ): bool {
		$owner = (string) ( $entry['settings']['owner'] ?? '' );
		foreach ( self::NON_COMMERCIAL as $name ) {
			if ( str_starts_with( $owner, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an owner name belongs to a non-commercial-only source.
	 *
	 * @param string $owner Owner of a source.
	 */
	public static function owner_non_commercial( string $owner ): bool {
		return self::non_commercial( array( 'settings' => array( 'owner' => $owner ) ) );
	}

	/**
	 * Visible notice about the terms of use.
	 */
	public static function license_notice(): string {
		return __( 'ANSA and ČTK allow their feeds for non-commercial use only; ANSA does not allow headlines on websites or blogs, and ČTK needs written consent for republishing. Factchecker publishes posts with headlines and quotes. Whether your site may use these feeds is your responsibility as operator; deactivate them if not. For the other feeds the terms of use were not checked; the terms of each publisher apply.', 'cross-source-fact-check' );
	}

	/**
	 * Entries that would be imported.
	 *
	 * @param string[] $ids     List ids.
	 * @param string[] $regions Regions; empty for all.
	 * @return array<int,array<string,mixed>>
	 */
	public static function select( array $ids, array $regions ): array {
		$out = array();
		foreach ( $ids as $id ) {
			foreach ( self::entries( $id ) as $entry ) {
				if ( $regions && ! in_array( self::region( $entry ), $regions, true ) ) {
					continue;
				}
				$out[ $entry['feed_url'] ] = $entry;
			}
		}
		return array_values( $out );
	}

	/**
	 * Creates the sources of the chosen lists. Sources that exist already
	 * (same feed address) are left as they are.
	 *
	 * @param string[] $ids     List ids.
	 * @param string[] $regions Regions; empty for all.
	 * @return array{created:int,skipped:int,inactive:int,alerts:int}
	 */
	public static function import( array $ids, array $regions ): array {
		$existing = Exporter::existing();
		$result   = array(
			'created'  => 0,
			'skipped'  => 0,
			'inactive' => 0,
			'alerts'   => 0,
		);
		foreach ( self::select( $ids, $regions ) as $entry ) {
			if ( 'created' !== Exporter::apply( $entry, (int) ( $existing[ $entry['feed_url'] ] ?? 0 ), false ) ) {
				++$result['skipped'];
				continue;
			}
			++$result['created'];
			$result['inactive'] += empty( $entry['settings']['active'] ) ? 1 : 0;
			$result['alerts']   += 'alert' === ( $entry['settings']['role'] ?? '' ) ? 1 : 0;
		}
		return $result;
	}
}
