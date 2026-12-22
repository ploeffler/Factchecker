<?php

namespace Factchecker\Tests;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository;
use Factchecker\Publish\Image\Commons;
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/HttpStubs.php';

/**
 * Wikimedia Commons as an image source (#247): search, licence filter, quality,
 * author, cache, user agent and credit. All requests are mocked.
 */
final class CommonsTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_http_queue'] = array();
		$GLOBALS['fc_http_log']   = array();
		update_option( 'admin_email', 'admin@example.org' );
		Commons::register();
	}

	private function connect( ?int $limit = null ): Connection {
		return Repository::save( new Connection( '', 'commons', 'Wikimedia Commons', true, array( 'image-search' ), array(), $limit ) );
	}

	private function reply( int $code, $body ): void {
		$GLOBALS['fc_http_queue'][] = array(
			'code'    => $code,
			'headers' => array(),
			'body'    => is_string( $body ) ? $body : json_encode( $body ),
		);
	}

	/**
	 * One extmetadata block.
	 *
	 * @param string $license Short licence name.
	 * @param string $url     Licence address.
	 * @param string $artist  Author (HTML allowed).
	 * @param string $extra   Further fields (Restrictions, Categories, ImageDescription).
	 * @return array<string,mixed>
	 */
	private static function meta( string $license, string $url, string $artist, array $extra = array() ): array {
		$meta = array(
			'LicenseShortName' => array( 'value' => $license ),
			'LicenseUrl'       => array( 'value' => $url ),
			'Artist'           => array( 'value' => $artist ),
		);
		foreach ( $extra as $key => $value ) {
			$meta[ $key ] = array( 'value' => $value );
		}
		return $meta;
	}

	/**
	 * One API page.
	 *
	 * @param array<string,mixed> $over Overrides.
	 * @return array<string,mixed>
	 */
	private static function page( array $over = array() ): array {
		$info = array(
			'thumburl'       => 'https://upload.wikimedia.org/wikipedia/commons/thumb/x/xx/Berlin.jpg/1600px-Berlin.jpg',
			'url'            => 'https://upload.wikimedia.org/wikipedia/commons/x/xx/Berlin.jpg',
			'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Berlin.jpg',
			'mime'           => 'image/jpeg',
			'width'          => 2400,
			'height'         => 1350,
			'extmetadata'    => self::meta( 'CC BY 4.0', 'https://creativecommons.org/licenses/by/4.0/', '<a href="https://example.org">Jane Doe</a>' ),
		);
		$info = array_merge( $info, (array) ( $over['imageinfo'] ?? array() ) );
		unset( $over['imageinfo'] );
		return $over + array(
			'title'     => 'File:Berlin Hauptbahnhof.jpg',
			'imageinfo' => array( $info ),
		);
	}

	private static function answer( array $pages ): array {
		return array( 'query' => array( 'pages' => array_values( $pages ) ) );
	}

	public function test_search_url_asks_for_bitmaps_with_metadata_and_never_contains_the_contact(): void {
		$url = Commons::search_url( 'Rathaus Graz' );
		$this->assertStringContainsString( 'generator=search', $url );
		$this->assertStringContainsString( 'gsrnamespace=6', $url );
		$this->assertStringContainsString( 'Rathaus%20Graz%20filetype%3Abitmap', $url );
		$this->assertStringContainsString( 'prop=imageinfo', $url );
		$this->assertStringContainsString( 'iiurlwidth=1600', $url );
		$this->assertStringNotContainsString( 'admin%40example.org', $url );
		$this->assertStringNotContainsString( 'admin@example.org', $url );
	}

	public function test_user_agent_carries_the_admin_email_or_the_setting(): void {
		$this->assertStringContainsString( 'admin@example.org', Commons::user_agent() );
		update_option( Commons::EMAIL_OPTION, 'contact@example.net' );
		$agent = Commons::user_agent();
		$this->assertStringContainsString( 'contact@example.net', $agent );
		$this->assertStringNotContainsString( 'admin@example.org', $agent, 'the setting replaces the admin email' );
		$this->assertStringNotContainsString( 'contact@example.net', Commons::search_url( 'Berlin' ), 'the contact goes only into the user agent' );
		$this->assertSame( '', Commons::sanitize_email( 'not an address' ) );
	}

	public function test_licence_filter_accepts_free_licences_and_rejects_non_free_ones(): void {
		$this->assertTrue( Commons::license_allowed( self::meta( 'CC0 1.0', 'https://creativecommons.org/publicdomain/zero/1.0/', 'A' ) ) );
		$this->assertTrue( Commons::license_allowed( self::meta( 'Public domain', '', 'A' ) ) );
		$this->assertTrue( Commons::license_allowed( self::meta( 'CC BY 2.0', 'https://creativecommons.org/licenses/by/2.0/', 'A' ) ) );
		$this->assertTrue( Commons::license_allowed( self::meta( 'CC BY-SA 4.0', 'https://creativecommons.org/licenses/by-sa/4.0/', 'A' ) ) );
		update_option( Commons::CC_BY_SA_OPTION, false );
		$this->assertFalse( Commons::license_allowed( self::meta( 'CC BY-SA 4.0', 'https://creativecommons.org/licenses/by-sa/4.0/', 'A' ) ), 'CC BY-SA can be switched off' );
		update_option( Commons::CC_BY_SA_OPTION, true );
		$this->assertFalse( Commons::license_allowed( self::meta( 'CC BY-NC 4.0', 'https://creativecommons.org/licenses/by-nc/4.0/', 'A' ) ) );
		$this->assertFalse( Commons::license_allowed( self::meta( 'CC BY-ND 4.0', 'https://creativecommons.org/licenses/by-nd/4.0/', 'A' ) ) );
		$this->assertFalse( Commons::license_allowed( self::meta( 'GFDL', '', 'A' ) ) );
		$this->assertFalse( Commons::license_allowed( array() ), 'no licence means no picture' );
	}

	public function test_parse_keeps_only_files_with_licence_author_quality_and_without_people(): void {
		$pages = array(
			self::page( array( 'title' => 'File:Berlin Hauptbahnhof.jpg' ) ),
			self::page(
				array(
					'title'     => 'File:Berlin NC.jpg',
					'imageinfo' => array( 'extmetadata' => self::meta( 'CC BY-NC 4.0', 'https://creativecommons.org/licenses/by-nc/4.0/', 'A' ) ),
				)
			),
			self::page(
				array(
					'title'     => 'File:Berlin without author.jpg',
					'imageinfo' => array( 'extmetadata' => self::meta( 'CC BY 4.0', 'https://creativecommons.org/licenses/by/4.0/', '' ) ),
				)
			),
			self::page(
				array(
					'title'     => 'File:Berlin restricted.jpg',
					'imageinfo' => array(
						'extmetadata' => self::meta( 'CC BY 4.0', 'https://creativecommons.org/licenses/by/4.0/', 'A', array( 'Restrictions' => 'Personality rights' ) ),
					),
				)
			),
			self::page(
				array(
					'title'     => 'File:Berlin small.jpg',
					'imageinfo' => array( 'width' => 800, 'height' => 450 ),
				)
			),
			self::page(
				array(
					'title'     => 'File:Berlin portrait.jpg',
					'imageinfo' => array( 'width' => 1200, 'height' => 1600 ),
				)
			),
			self::page( array( 'title' => 'File:Angela Merkel portrait.jpg' ) ),
			self::page(
				array(
					'title'     => 'File:Logo of Berlin.svg',
					'imageinfo' => array( 'mime' => 'image/svg+xml' ),
				)
			),
		);
		$hits = Commons::parse( self::answer( $pages ), 'Berlin' );
		$this->assertCount( 1, $hits );
		$this->assertSame( 'File:Berlin Hauptbahnhof.jpg', $hits[0]['title'] );
		$this->assertSame( 'Jane Doe', $hits[0]['author'], 'the author is plain text' );
		$this->assertSame( 'CC BY 4.0', $hits[0]['license'] );
		$this->assertSame( 'https://commons.wikimedia.org/wiki/File:Berlin.jpg', $hits[0]['page'] );
		$this->assertStringStartsWith( 'https://upload.wikimedia.org/', $hits[0]['url'] );
	}

	public function test_parse_prefers_featured_pictures(): void {
		$normal   = self::page( array( 'title' => 'File:Berlin normal.jpg' ) );
		$featured = self::page(
			array(
				'title'     => 'File:Berlin featured.jpg',
				'imageinfo' => array(
					'extmetadata' => self::meta(
						'CC BY 4.0',
						'https://creativecommons.org/licenses/by/4.0/',
						'A',
						array( 'Categories' => 'Featured pictures of Berlin' )
					),
				),
			)
		);
		$hits = Commons::parse( self::answer( array( $normal, $featured ) ), 'Berlin' );
		$this->assertSame( 'File:Berlin featured.jpg', $hits[0]['title'] );
	}

	public function test_search_is_cached_and_uses_the_user_agent(): void {
		$this->connect();
		// A title that names the search term clears the minimum relevance (see Commons::MIN_SCORE).
		$this->reply( 200, self::answer( array( self::page( array( 'title' => 'File:Rathaus Graz.jpg' ) ) ) ) );
		$this->assertCount( 1, Commons::search( 'Rathaus Graz' ) );
		$this->assertCount( 1, $GLOBALS['fc_http_log'] );
		$this->assertStringContainsString( 'admin@example.org', $GLOBALS['fc_http_log'][0][2]['headers']['User-Agent'] );
		Commons::search( 'Rathaus Graz' );
		$this->assertCount( 1, $GLOBALS['fc_http_log'], 'the second search comes from the cache' );
	}

	public function test_no_connection_means_no_request(): void {
		$this->assertSame( array(), Commons::search( 'Rathaus Graz' ) );
		$this->assertSame( array(), $GLOBALS['fc_http_log'] );
	}

	public function test_an_error_is_not_hammered(): void {
		$this->connect();
		$this->reply( 429, array( 'error' => 'rate limited' ) );
		$this->assertSame( array(), Commons::search( 'Rathaus Graz' ) );
		$this->assertCount( 1, $GLOBALS['fc_http_log'] );
		$this->assertSame( array(), Commons::search( 'Rathaus Graz' ) );
		$this->assertCount( 1, $GLOBALS['fc_http_log'], 'the error is cached for an hour' );
	}

	public function test_find_tries_the_terms_in_order_and_stops_at_the_first_hit(): void {
		$this->connect();
		$this->reply( 200, self::answer( array() ) );
		$this->reply( 200, self::answer( array( self::page( array( 'title' => 'File:Graz Hauptplatz.jpg' ) ) ) ) );
		$hit = Commons::find( array( 'Rathaus Graz', 'Graz Hauptplatz', 'Steiermark' ) );
		$this->assertSame( 'File:Graz Hauptplatz.jpg', $hit['title'] );
		$this->assertCount( 2, $GLOBALS['fc_http_log'] );
		$this->assertStringContainsString( 'Rathaus%20Graz', $GLOBALS['fc_http_log'][0][1] );
		$this->assertStringContainsString( 'Graz%20Hauptplatz', $GLOBALS['fc_http_log'][1][1] );
	}

	public function test_people_and_violence_topics_never_reach_commons(): void {
		$queries = array( 'Bundeskanzleramt Berlin' );
		$this->assertSame( $queries, Images::commons_queries( array( 'image_sensitivity' => 'none', 'image_query' => $queries ) ) );
		$this->assertSame( array(), Images::commons_queries( array( 'image_sensitivity' => 'people', 'image_query' => $queries ) ) );
		$this->assertSame( array(), Images::commons_queries( array( 'image_sensitivity' => 'violence', 'image_query' => $queries ) ) );
		$this->assertSame( array( 'A', 'B', 'C' ), Images::commons_queries( array( 'image_sensitivity' => 'none', 'image_query' => array( 'A', 'A', 'B', 'C', 'D' ) ) ) );
	}

	public function test_credit_names_author_licence_and_commons_with_links(): void {
		$html = Images::commons_credit_html(
			array(
				'author'      => 'Jane Doe',
				'license'     => 'CC BY 4.0',
				'license_url' => 'https://creativecommons.org/licenses/by/4.0/',
				'page'        => 'https://commons.wikimedia.org/wiki/File:Berlin.jpg',
			)
		);
		$this->assertStringContainsString( 'Symbolbild. Foto: Jane Doe', $html );
		$this->assertStringContainsString( '<a href="https://creativecommons.org/licenses/by/4.0/"', $html );
		$this->assertStringContainsString( '<a href="https://commons.wikimedia.org/wiki/File:Berlin.jpg"', $html );
		$this->assertStringContainsString( 'Wikimedia Commons', $html );
		$this->assertSame( 'Symbolbild. Foto: Jane Doe, CC BY 4.0, via Wikimedia Commons', Images::commons_caption( 'Jane Doe', 'CC BY 4.0' ) );
		$this->assertSame( 'Symbolbild: Jane Doe', Images::commons_short( 'Jane Doe' ) );
	}

	public function test_the_licence_switch_is_offered_in_the_settings(): void {
		$switches = \Factchecker\Admin\SettingsPage::switches();
		$this->assertArrayHasKey( Commons::CC_BY_SA_OPTION, $switches );
		$this->assertTrue( $switches[ Commons::CC_BY_SA_OPTION ][0], 'CC BY-SA is on by default' );
	}

	public function test_status_checks_the_api_without_a_key(): void {
		$c = $this->connect();
		$this->reply( 200, array( 'query' => array( 'general' => array() ) ) );
		$status = ( new Commons() )->status( $c );
		$this->assertSame( 'ok', $status->state );
		$this->assertSame( 'free', $status->quota->kind );
		$this->assertStringContainsString( 'action=query', $GLOBALS['fc_http_log'][0][1] );
		$this->reply( 500, array( 'error' => 'down' ) );
		$this->assertSame( 'error', ( new Commons() )->status( $c )->state );
	}
}
