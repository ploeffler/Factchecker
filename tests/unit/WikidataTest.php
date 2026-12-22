<?php

namespace Factchecker\Tests;

use Factchecker\Publish\Image\Wikidata;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/HttpStubs.php';

/**
 * Wikidata search (#269): a place or institution gets a Q-ID only when the
 * search has exactly one hit. All requests are mocked.
 */
final class WikidataTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_http_queue'] = array();
		$GLOBALS['fc_http_log']   = array();
	}

	private function reply( int $code, $body ): void {
		$GLOBALS['fc_http_queue'][] = array(
			'code'    => $code,
			'headers' => array(),
			'body'    => is_string( $body ) ? $body : json_encode( $body ),
		);
	}

	/**
	 * One wbsearchentities answer.
	 *
	 * @param string[] $ids Q-IDs of the hits.
	 * @return array<string,mixed>
	 */
	private static function answer( array $ids ): array {
		$search = array();
		foreach ( $ids as $id ) {
			$search[] = array(
				'id'          => $id,
				'title'       => $id,
				'pageid'      => 1,
				'concepturi'  => 'https://www.wikidata.org/entity/' . $id,
				'label'       => 'Graz',
				'description' => 'city in Austria',
			);
		}
		return array( 'search' => $search );
	}

	public function test_unique_hit_gives_its_qid(): void {
		$this->reply( 200, self::answer( array( 'Q13298' ) ) );
		$this->assertSame( 'Q13298', Wikidata::qid( 'Rathaus Graz' ) );
		$this->assertCount( 1, $GLOBALS['fc_http_log'] );
		$this->assertStringStartsWith( 'https://www.wikidata.org/w/api.php?', $GLOBALS['fc_http_log'][0][1] );
	}

	public function test_ambiguous_hits_give_no_qid(): void {
		$this->reply( 200, self::answer( array( 'Q13298', 'Q1741' ) ) );
		$this->assertNull( Wikidata::qid( 'Graz' ) );
	}

	public function test_no_hit_gives_no_qid(): void {
		$this->reply( 200, self::answer( array() ) );
		$this->assertNull( Wikidata::qid( 'Ortsname ohne Treffer' ) );
	}

	public function test_search_url_asks_wbsearchentities_in_the_target_language(): void {
		$url = Wikidata::search_url( 'Rathaus Graz' );
		$this->assertStringContainsString( 'action=wbsearchentities', $url );
		$this->assertStringContainsString( 'search=Rathaus%20Graz', $url );
		$this->assertStringContainsString( 'language=de', $url );
		$this->assertStringContainsString( 'uselang=de', $url );
		$this->assertStringContainsString( 'type=item', $url );
		$this->assertStringContainsString( 'formatversion=2', $url );
		$this->assertStringNotContainsString( 'Rathaus+Graz', $url );
	}

	public function test_the_language_code_is_normalized_and_falls_back_to_the_target(): void {
		$this->assertStringContainsString( 'language=en', Wikidata::search_url( 'City hall', 'en_GB' ) );
		$this->assertStringContainsString( 'language=de', Wikidata::search_url( 'Rathaus', '1' ) );
	}

	public function test_parse_needs_one_valid_distinct_qid(): void {
		$this->assertSame( 'Q42', Wikidata::parse( array( 'search' => array( array( 'id' => 'Q42' ), array( 'id' => 'Q42' ) ) ) ) );
		$this->assertNull( Wikidata::parse( array( 'search' => array( array( 'id' => 'not a qid' ) ) ) ) );
		$this->assertNull( Wikidata::parse( array( 'search' => array( array( 'id' => 'Q0' ) ) ) ) );
		$this->assertNull( Wikidata::parse( array( 'search' => 'unexpected' ) ) );
		$this->assertNull( Wikidata::parse( array() ) );
	}

	public function test_request_uses_the_wikimedia_user_agent_and_caches_the_answer(): void {
		$this->reply( 200, self::answer( array( 'Q13298' ) ) );
		$this->assertSame( 'Q13298', Wikidata::qid( 'Rathaus Graz' ) );
		$this->assertCount( 1, $GLOBALS['fc_http_log'] );
		$this->assertStringStartsWith( 'Cross-Source-Fact-Check/', $GLOBALS['fc_http_log'][0][2]['headers']['User-Agent'] );
		$this->assertSame( 'application/json', $GLOBALS['fc_http_log'][0][2]['headers']['Accept'] );
		$this->assertSame( 'Q13298', Wikidata::qid( 'Rathaus Graz' ) );
		$this->assertCount( 1, $GLOBALS['fc_http_log'], 'the second lookup comes from the cache' );
	}

	public function test_an_error_gives_no_qid_and_is_cached(): void {
		$this->reply( 500, array( 'error' => 'down' ) );
		$this->assertNull( Wikidata::qid( 'Rathaus Graz' ) );
		$this->assertNull( Wikidata::qid( 'Rathaus Graz' ) );
		$this->assertCount( 1, $GLOBALS['fc_http_log'], 'the error is cached for an hour' );
	}

	public function test_an_empty_term_never_reaches_wikidata(): void {
		$this->assertNull( Wikidata::qid( '   ' ) );
		$this->assertSame( array(), $GLOBALS['fc_http_log'] );
	}
}
