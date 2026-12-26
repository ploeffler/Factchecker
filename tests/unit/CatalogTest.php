<?php
namespace Factchecker\Tests;

use Factchecker\Sources\Catalog;
use Factchecker\Sources\Exporter;
use PHPUnit\Framework\TestCase;

final class CatalogTest extends TestCase {
	public function test_every_list_loads_and_has_no_double_feed_addresses(): void {
		$seen = array();
		foreach ( array_keys( Catalog::files() ) as $id ) {
			$entries = Catalog::entries( $id );
			$this->assertNotEmpty( $entries, $id );
			foreach ( $entries as $entry ) {
				$this->assertArrayNotHasKey( $entry['feed_url'], $seen, 'double: ' . $entry['feed_url'] );
				$seen[ $entry['feed_url'] ] = true;
				$this->assertNotSame( '', Catalog::region( $entry ) );
			}
		}
		$this->assertCount( 192, Catalog::entries( 'official-core' ) );
		$this->assertCount( 291, Catalog::entries( 'official-more' ) );
		$this->assertCount( 117, Catalog::entries( 'agencies' ) );
		$this->assertCount( 78, Catalog::entries( 'broadcasters' ) );
	}

	public function test_official_sources_are_secured_with_a_reason(): void {
		foreach ( array( 'official-core', 'official-more' ) as $id ) {
			foreach ( Catalog::entries( $id ) as $entry ) {
				$this->assertSame( 'secured', $entry['settings']['reliability'], $entry['feed_url'] );
				$this->assertNotSame( '', $entry['settings']['reliability_note'] );
				$this->assertSame( 'official', $entry['settings']['genre'] );
			}
		}
		foreach ( array( 'agencies', 'broadcasters' ) as $id ) {
			foreach ( Catalog::entries( $id ) as $entry ) {
				$this->assertSame( 'normal', $entry['settings']['reliability'], 'agencies are not official sources' );
			}
		}
	}

	public function test_every_list_fills_genre_country_and_language_and_keeps_them_on_import(): void {
		$financing_missing = array();
		foreach ( array_keys( Catalog::files() ) as $id ) {
			foreach ( Catalog::entries( $id ) as $entry ) {
				$settings = $entry['settings'];
				foreach ( array( 'owner', 'genre', 'country', 'language' ) as $field ) {
					$this->assertNotSame( '', (string) ( $settings[ $field ] ?? '' ), $id . ': ' . $field . ' missing for ' . $entry['feed_url'] );
				}
				if ( '' === (string) $settings['financing'] ) {
					$financing_missing[ $id ] = ( $financing_missing[ $id ] ?? 0 ) + 1;
				}
				// A second pass through normalize() must not drop values (unknown option keys fall back to empty).
				$again = Exporter::normalize( $entry );
				$this->assertSame( $settings['financing'], $again['settings']['financing'], $entry['feed_url'] );
				$this->assertSame( $settings['genre'], $again['settings']['genre'], $entry['feed_url'] );
			}
		}
		// Financing is only left empty where the owner is not clearly documented (agencies and broadcasters).
		$this->assertArrayNotHasKey( 'official-core', $financing_missing );
		$this->assertArrayNotHasKey( 'official-more', $financing_missing );
		foreach ( Catalog::entries( 'agencies' ) as $entry ) {
			$this->assertSame( 'agency', $entry['settings']['genre'] );
		}
		foreach ( Catalog::entries( 'official-core' ) as $entry ) {
			$this->assertSame( 'state', $entry['settings']['financing'] );
		}
	}

	public function test_alert_feeds_are_marked_and_never_breaking_feeds(): void {
		$alerts = array_filter( Catalog::entries( 'official-core' ), static fn( array $e ): bool => 'alert' === $e['settings']['role'] );
		$this->assertCount( 95, $alerts );
		foreach ( array_merge( Catalog::entries( 'official-core' ), Catalog::entries( 'official-more' ), Catalog::entries( 'agencies' ), Catalog::entries( 'broadcasters' ) ) as $entry ) {
			$this->assertFalse( $entry['settings']['breaking_feed'], $entry['feed_url'] );
		}
	}

	public function test_non_commercial_agencies_carry_a_notice(): void {
		$restricted = 0;
		foreach ( Catalog::select( array( 'agencies' ), array() ) as $entry ) {
			if ( Catalog::non_commercial( $entry ) ) {
				++$restricted;
				$this->assertNotSame( '', $entry['settings']['license_note'] );
			}
		}
		$this->assertGreaterThan( 0, $restricted );
		$this->assertTrue( Catalog::owner_non_commercial( 'ČTK (Feeds über ceskenoviny.cz)' ) );
		$this->assertTrue( Catalog::owner_non_commercial( 'ANSA' ) );
		$this->assertFalse( Catalog::owner_non_commercial( 'APA – Austria Presse Agentur' ) );
		$this->assertStringContainsString( 'ANSA', Catalog::license_notice() );
	}

	public function test_region_filter(): void {
		$all = Catalog::select( array( 'official-core' ), array() );
		$de  = Catalog::select( array( 'official-core' ), array( 'Deutschland' ) );
		$this->assertLessThan( count( $all ), count( $de ) );
		$this->assertNotEmpty( $de );
		$this->assertArrayHasKey( 'Deutschland', Catalog::regions( array( 'official-core' ) ) );
	}

	public function test_role_survives_export_and_import_and_unknown_values_fall_back(): void {
		$entry = Exporter::normalize(
			array(
				'feed_url' => 'https://example.org/warn.xml',
				'settings' => array(
					'role'          => 'alert',
					'breaking_feed' => true,
					'license_note'  => 'frei',
				),
			)
		);
		$this->assertSame( 'alert', $entry['settings']['role'] );
		$this->assertFalse( $entry['settings']['breaking_feed'], 'alert feeds never count as breaking feeds' );
		$this->assertSame( $entry, Exporter::from_json( Exporter::to_json( array( $entry ), '1.11.0', 0 ) )[0] );
		$this->assertSame( $entry, Exporter::from_opml( Exporter::to_opml( array( $entry ), '1.11.0', 0 ) )[0] );
		$other = Exporter::normalize(
			array(
				'feed_url' => 'https://example.org/x.xml',
				'settings' => array( 'role' => 'bogus' ),
			)
		);
		$this->assertSame( 'news', $other['settings']['role'] );
	}

	public function test_bpb_feeds_use_the_current_rss_feed_addresses(): void {
		$expected = array(
			'Hintergrund aktuell' => 'https://www.bpb.de/rss-feed/230153.rss',
			'Online-Angebote'     => 'https://www.bpb.de/rss-feed/133223.rss',
			'Pressemitteilungen'  => 'https://www.bpb.de/rss-feed/203612.rss',
			'Publikationen'       => 'https://www.bpb.de/rss-feed/62409.rss',
			'Veranstaltungen'     => 'https://www.bpb.de/rss-feed/133222.rss',
		);
		$checked = 0;
		foreach ( Catalog::entries( 'official-more' ) as $entry ) {
			if ( ! str_starts_with( (string) ( $entry['settings']['owner'] ?? '' ), 'Bundeszentrale für politische Bildung' ) ) {
				continue;
			}
			$url = (string) $entry['feed_url'];
			$this->assertMatchesRegularExpression( '#^https://www\.bpb\.de/rss-feed/\d+\.rss$#', $url );
			foreach ( $expected as $label => $want ) {
				if ( str_contains( (string) $entry['title'], $label ) ) {
					$this->assertSame( $want, $url, $label );
					++$checked;
					break;
				}
			}
		}
		$this->assertSame( count( $expected ), $checked, 'all five bpb feeds are present' );
	}
}
