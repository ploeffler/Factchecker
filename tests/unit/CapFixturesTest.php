<?php

namespace Factchecker\Tests;

use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/**
 * Checks the CAP 1.2 fixtures against their manifest.
 *
 * Only local files are read. The test makes no HTTP, AI or live calls and
 * needs no credentials.
 */
final class CapFixturesTest extends TestCase {

	private const DIR = __DIR__ . '/../fixtures/cap/';

	private const MSG_TYPES  = array( 'Alert', 'Update', 'Cancel', 'Ack', 'Error' );
	private const STATUSES   = array( 'Actual', 'Exercise', 'System', 'Test', 'Draft' );
	private const SCOPES     = array( 'Public', 'Restricted', 'Private' );
	private const SEVERITIES = array( 'Extreme', 'Severe', 'Moderate', 'Minor', 'Unknown' );
	private const URGENCIES  = array( 'Immediate', 'Expected', 'Future', 'Past', 'Unknown' );
	private const CERTAINTIES = array( 'Observed', 'Likely', 'Possible', 'Unlikely', 'Unknown' );

	/**
	 * Reads the fixture manifest.
	 *
	 * @return array<string,mixed>
	 */
	private function manifest(): array {
		$json = file_get_contents( self::DIR . 'manifest.json' );
		$this->assertNotFalse( $json, 'manifest.json is readable' );

		$data = json_decode( (string) $json, true );
		$this->assertIsArray( $data, 'manifest.json is valid JSON' );
		$this->assertArrayHasKey( 'alerts', $data );
		$this->assertArrayHasKey( 'feeds', $data );

		return $data;
	}

	/**
	 * Loads one fixture without network access.
	 */
	private function load( string $file ): DOMDocument {
		$xml = file_get_contents( self::DIR . $file );
		$this->assertNotFalse( $xml, $file . ' is readable' );

		$previous = libxml_use_internal_errors( true );
		$document = new DOMDocument();
		$document->resolveExternals = false;
		$loaded                     = $document->loadXML( (string) $xml, LIBXML_NONET );
		$errors                     = libxml_get_errors();
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$this->assertTrue( $loaded, $file . ' is well-formed XML' );
		$this->assertSame(
			array(),
			array_map( static fn( $error ) => trim( $error->message ), $errors ),
			$file . ' has no XML errors'
		);

		return $document;
	}

	private function first( DOMXPath $xpath, string $query, ?DOMElement $context = null ): ?DOMElement {
		$nodes = $xpath->query( $query, $context );
		if ( false === $nodes || 0 === $nodes->length ) {
			return null;
		}

		$node = $nodes->item( 0 );
		return $node instanceof DOMElement ? $node : null;
	}

	private function content( DOMXPath $xpath, string $query, ?DOMElement $context = null ): string {
		$node = $this->first( $xpath, $query, $context );
		return null === $node ? '' : trim( $node->textContent );
	}

	private function timestamp( string $file, string $value ): int {
		try {
			return ( new DateTimeImmutable( $value ) )->getTimestamp();
		} catch ( \Exception $exception ) {
			$this->fail( $file . ': invalid date "' . $value . '"' );
		}
	}

	public function test_manifest_covers_every_fixture(): void {
		$manifest = $this->manifest();
		$listed   = array_merge( array_column( $manifest['alerts'], 'file' ), array_column( $manifest['feeds'], 'file' ) );
		$found    = glob( self::DIR . '*.xml' );

		$this->assertNotFalse( $found, 'fixture directory is readable' );
		$found = array_map( 'basename', $found );

		sort( $listed );
		sort( $found );

		$this->assertSame( $found, $listed, 'manifest lists every XML fixture exactly once' );
	}

	public function test_alert_fixtures_are_valid_cap(): void {
		foreach ( $this->manifest()['alerts'] as $alert ) {
			$file     = $alert['file'];
			$document = $this->load( $file );
			$xpath    = new DOMXPath( $document );

			$this->assertSame( 'alert', $document->documentElement->localName, $file . ' root is alert' );

			foreach ( array( 'identifier', 'sender', 'sent', 'status', 'msgType', 'scope' ) as $field ) {
				$this->assertNotSame(
					'',
					$this->content( $xpath, '/*[local-name()="alert"]/*[local-name()="' . $field . '"]' ),
					$file . ' has ' . $field
				);
			}

			$this->assertContains(
				$this->content( $xpath, '/*[local-name()="alert"]/*[local-name()="msgType"]' ),
				self::MSG_TYPES,
				$file . ' uses a known msgType'
			);
			$this->assertContains(
				$this->content( $xpath, '/*[local-name()="alert"]/*[local-name()="status"]' ),
				self::STATUSES,
				$file . ' uses a known status'
			);
			$this->assertContains(
				$this->content( $xpath, '/*[local-name()="alert"]/*[local-name()="scope"]' ),
				self::SCOPES,
				$file . ' uses a known scope'
			);

			$infos = $xpath->query( '/*[local-name()="alert"]/*[local-name()="info"]' );
			$this->assertNotFalse( $infos, $file . ' has info blocks' );
			if ( false === $infos ) {
				continue;
			}
			$this->assertGreaterThanOrEqual( 1, $infos->length, $file . ' has at least one info block' );

			foreach ( $infos as $info ) {
				$this->assertInstanceOf( DOMElement::class, $info, $file . ' info is an element' );
				if ( ! $info instanceof DOMElement ) {
					continue;
				}

				foreach ( array( 'language', 'category', 'event', 'urgency', 'severity', 'certainty', 'effective', 'expires' ) as $field ) {
					$this->assertNotSame(
						'',
						$this->content( $xpath, './*[local-name()="' . $field . '"]', $info ),
						$file . ' info has ' . $field
					);
				}

				$this->assertContains(
					$this->content( $xpath, './*[local-name()="urgency"]', $info ),
					self::URGENCIES,
					$file . ' uses a known urgency'
				);
				$this->assertContains(
					$this->content( $xpath, './*[local-name()="severity"]', $info ),
					self::SEVERITIES,
					$file . ' uses a known severity'
				);
				$this->assertContains(
					$this->content( $xpath, './*[local-name()="certainty"]', $info ),
					self::CERTAINTIES,
					$file . ' uses a known certainty'
				);

				$effective = $this->timestamp( $file, $this->content( $xpath, './*[local-name()="effective"]', $info ) );
				$expires   = $this->timestamp( $file, $this->content( $xpath, './*[local-name()="expires"]', $info ) );
				$this->assertGreaterThanOrEqual( $effective, $expires, $file . ' expires is not before effective' );

				$area = $this->first( $xpath, './*[local-name()="area"]', $info );
				$this->assertInstanceOf( DOMElement::class, $area, $file . ' info has an area' );
				if ( ! $area instanceof DOMElement ) {
					continue;
				}
				$this->assertNotSame( '', $this->content( $xpath, './*[local-name()="areaDesc"]', $area ), $file . ' area has areaDesc' );
			}
		}
	}

	public function test_manifest_matches_alert_fixtures(): void {
		foreach ( $this->manifest()['alerts'] as $alert ) {
			$file     = $alert['file'];
			$document = $this->load( $file );
			$xpath    = new DOMXPath( $document );

			$this->assertSame( $alert['identifier'], $this->content( $xpath, '/*[local-name()="alert"]/*[local-name()="identifier"]' ), $file . ' identifier' );
			$this->assertSame( $alert['sender'], $this->content( $xpath, '/*[local-name()="alert"]/*[local-name()="sender"]' ), $file . ' sender' );
			$this->assertSame( $alert['sent'], $this->content( $xpath, '/*[local-name()="alert"]/*[local-name()="sent"]' ), $file . ' sent' );
			$this->assertSame( $alert['msg_type'], $this->content( $xpath, '/*[local-name()="alert"]/*[local-name()="msgType"]' ), $file . ' msgType' );
			$this->assertSame( $alert['status'], $this->content( $xpath, '/*[local-name()="alert"]/*[local-name()="status"]' ), $file . ' status' );
			$this->assertSame( $alert['scope'], $this->content( $xpath, '/*[local-name()="alert"]/*[local-name()="scope"]' ), $file . ' scope' );

			$infos = $xpath->query( '/*[local-name()="alert"]/*[local-name()="info"]' );
			$this->assertNotFalse( $infos, $file . ' has info blocks' );
			if ( false === $infos || 0 === $infos->length ) {
				continue;
			}

			$first_info = $infos->item( 0 );
			$this->assertInstanceOf( DOMElement::class, $first_info, $file . ' has a first info block' );
			if ( ! $first_info instanceof DOMElement ) {
				continue;
			}

			$this->assertSame( $alert['severity'], $this->content( $xpath, './*[local-name()="severity"]', $first_info ), $file . ' severity' );
			$this->assertSame( $alert['urgency'], $this->content( $xpath, './*[local-name()="urgency"]', $first_info ), $file . ' urgency' );
			$this->assertSame( $alert['certainty'], $this->content( $xpath, './*[local-name()="certainty"]', $first_info ), $file . ' certainty' );
			$this->assertSame( $alert['effective'], $this->content( $xpath, './*[local-name()="effective"]', $first_info ), $file . ' effective' );
			$this->assertSame( $alert['expires'], $this->content( $xpath, './*[local-name()="expires"]', $first_info ), $file . ' expires' );

			$languages = array();
			$events    = array();
			foreach ( $infos as $info ) {
				if ( ! $info instanceof DOMElement ) {
					continue;
				}
				$language = $this->content( $xpath, './*[local-name()="language"]', $info );
				if ( '' !== $language ) {
					$languages[] = $language;
				}
				$events[] = $this->content( $xpath, './*[local-name()="event"]', $info );
			}
			$languages = array_values( array_unique( $languages ) );
			$events    = array_values( array_unique( $events ) );
			sort( $languages );
			sort( $events );

			$this->assertSame( $alert['languages'], $languages, $file . ' languages' );
			$this->assertSame( $alert['events'], $events, $file . ' events' );

			$references = $this->first( $xpath, '/*[local-name()="alert"]/*[local-name()="references"]' );
			$this->assertSame(
				$alert['references'],
				$references instanceof DOMElement ? trim( $references->textContent ) : '',
				$file . ' references'
			);

			$breaking = in_array( $alert['severity'], array( 'Severe', 'Extreme' ), true );
			$this->assertSame( $alert['breaking'], $breaking, $file . ' breaking follows the Severe/Extreme rule' );
		}
	}

	public function test_reference_chain_is_consistent(): void {
		$alerts  = $this->manifest()['alerts'];
		$origins = array();
		$uids    = array();

		foreach ( $alerts as $alert ) {
			$uid = $alert['identifier'] . '|' . $alert['sent'];
			$this->assertArrayNotHasKey( $uid, $uids, $alert['file'] . ' has a unique identifier and sent' );
			$uids[ $uid ] = true;

			if ( 'Alert' !== $alert['msg_type'] ) {
				continue;
			}

			$this->assertArrayNotHasKey( $alert['identifier'], $origins, $alert['file'] . ' identifier is used by one Alert' );
			$origins[ $alert['identifier'] ] = $alert;
		}

		foreach ( $alerts as $alert ) {
			if ( 'Alert' === $alert['msg_type'] ) {
				$this->assertSame( '', $alert['references'], $alert['file'] . ' Alert has no references' );
				continue;
			}

			$this->assertContains( $alert['msg_type'], array( 'Update', 'Cancel' ), $alert['file'] . ' is an Update or Cancel' );

			$parts = explode( ',', $alert['references'] );
			$this->assertCount( 3, $parts, $alert['file'] . ' references sender, identifier and sent' );
			if ( 3 !== count( $parts ) ) {
				continue;
			}

			list( $sender, $identifier, $sent ) = $parts;

			$this->assertSame( $alert['identifier'], $identifier, $alert['file'] . ' keeps the identifier of the original alert' );
			$this->assertArrayHasKey( $identifier, $origins, $alert['file'] . ' references a known alert' );
			if ( ! isset( $origins[ $identifier ] ) ) {
				continue;
			}

			$origin = $origins[ $identifier ];
			$this->assertSame( $origin['sender'], $sender, $alert['file'] . ' references the sender of the original alert' );
			$this->assertSame( $origin['sent'], $sent, $alert['file'] . ' references the sent time of the original alert' );
			$this->assertGreaterThan(
				$this->timestamp( $origin['file'], $origin['sent'] ),
				$this->timestamp( $alert['file'], $alert['sent'] ),
				$alert['file'] . ' is sent after the original alert'
			);
		}
	}

	public function test_atom_feed_links_cap_documents(): void {
		foreach ( $this->manifest()['feeds'] as $feed ) {
			$file     = $feed['file'];
			$document = $this->load( $file );
			$xpath    = new DOMXPath( $document );

			$this->assertSame( 'feed', $document->documentElement->localName, $file . ' root is feed' );

			$entries = $xpath->query( '/*[local-name()="feed"]/*[local-name()="entry"]' );
			$this->assertNotFalse( $entries, $file . ' has entries' );
			if ( false === $entries ) {
				continue;
			}
			$this->assertSame( $feed['entries'], $entries->length, $file . ' entry count' );

			$hrefs = array();
			foreach ( $entries as $entry ) {
				if ( ! $entry instanceof DOMElement ) {
					continue;
				}

				$links = $xpath->query( './*[local-name()="link"]', $entry );
				if ( false === $links ) {
					continue;
				}

				foreach ( $links as $link ) {
					if ( ! $link instanceof DOMElement ) {
						continue;
					}
					if ( 'application/cap+xml' !== strtolower( $link->getAttribute( 'type' ) ) ) {
						continue;
					}
					$hrefs[] = $link->getAttribute( 'href' );
				}
			}

			$this->assertCount( $feed['cap_links'], $hrefs, $file . ' captype link count' );
			$this->assertSame( $feed['cap_hrefs'], $hrefs, $file . ' cap links' );

			foreach ( $hrefs as $href ) {
				$this->assertStringStartsWith( 'https://', $href, $file . ' cap link uses https' );
				$host = parse_url( $href, PHP_URL_HOST );
				$this->assertIsString( $host, $file . ' cap link has a host' );
				$this->assertNotSame( '', (string) $host, $file . ' cap link has a host' );
			}
		}
	}

	public function test_fixtures_contain_no_credentials(): void {
		$patterns = array(
			'/\b(?:api[_-]?key|access[_-]?token|secret|password)\s*[=:]/i',
			'/\bBearer\s+[A-Za-z0-9._~+\/-]{8,}/',
			'/https?:\/\/[^\/\s@]+@/i',
		);

		$files = glob( self::DIR . '*.xml' );
		$this->assertNotFalse( $files, 'fixture directory is readable' );

		foreach ( $files as $file ) {
			$content = file_get_contents( $file );
			$this->assertNotFalse( $content, basename( $file ) . ' is readable' );

			foreach ( $patterns as $pattern ) {
				$this->assertDoesNotMatchRegularExpression( $pattern, (string) $content, basename( $file ) . ' has no credentials' );
			}
		}
	}
}
