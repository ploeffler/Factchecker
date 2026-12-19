<?php

namespace Factchecker\Tests;

use Factchecker\Publish\ClaimReview;
use PHPUnit\Framework\TestCase;

final class ClaimReviewTest extends TestCase {

	private const CONTEXT = array(
		'url'            => 'https://example.org/unfall/',
		'date_published' => '2026-12-19T10:00:00+01:00',
		'date_modified'  => '2026-12-19T12:00:00+01:00',
		'language'       => 'de-DE',
		'site_name'      => 'Beispiel',
		'site_url'       => 'https://example.org/',
	);

	private static function data( array $over = array() ): array {
		return $over + array(
			'status' => 'checked',
			'claims' => array(
				array(
					'text'     => 'Zehn Menschen wurden verletzt.',
					'rating'   => 'multiple',
					'evidence' => array(
						array( 'url' => 'https://a.at/1', 'publisher' => 'a.at', 'stance' => 'stuetzt' ),
						array( 'url' => 'https://a.at/1', 'publisher' => 'a.at', 'stance' => 'stuetzt' ),
						array( 'url' => 'https://b.at/2', 'publisher' => 'b.at', 'stance' => 'widerspricht' ),
						array( 'url' => 'https://c.at/3', 'publisher' => 'c.at', 'stance' => 'neutral' ),
						array( 'url' => '', 'publisher' => 'd.at', 'stance' => 'stuetzt' ),
					),
				),
				array( 'text' => 'Das wird teuer.', 'rating' => 'unverifiable', 'evidence' => array() ),
				array( 'text' => '', 'rating' => 'single', 'evidence' => array() ),
			),
		);
	}

	public function test_only_rated_claims_with_distinct_sources_are_kept(): void {
		$claims = ClaimReview::claims( self::data() )['claims'];
		$this->assertCount( 1, $claims );
		$this->assertSame( array( 'https://a.at/1', 'https://b.at/2' ), array_column( $claims[0]['appearance'], 'url' ) );
	}

	public function test_unchecked_events_have_no_claims(): void {
		$this->assertSame( array(), ClaimReview::claims( self::data( array( 'status' => 'held' ) ) )['claims'] );
		$this->assertSame( array(), ClaimReview::graph( array(), self::CONTEXT ) );
	}

	public function test_graph_follows_schema_org_claim_review(): void {
		$graph = ClaimReview::graph( ClaimReview::claims( self::data() )['claims'], self::CONTEXT );
		$this->assertSame( 'https://schema.org', $graph['@context'] );
		$review = $graph['@graph'][0];
		$this->assertSame( 'ClaimReview', $review['@type'] );
		$this->assertSame( 'Zehn Menschen wurden verletzt.', $review['claimReviewed'] );
		$this->assertSame( 'https://example.org/unfall/', $review['url'] );
		$this->assertSame( 'Organization', $review['author']['@type'] );
		$this->assertSame( 3, $review['reviewRating']['ratingValue'] );
		$this->assertSame( 4, $review['reviewRating']['bestRating'] );
		$this->assertSame( 1, $review['reviewRating']['worstRating'] );
		$this->assertSame( 'Confirmed by several outlets', $review['reviewRating']['alternateName'] );
		$this->assertSame( 'https://a.at/1', $review['itemReviewed']['firstAppearance']['url'] );
		$this->assertCount( 2, $review['itemReviewed']['appearance'] );
		$this->assertSame( 'de-DE', $review['inLanguage'] );
	}

	public function test_scale_orders_ratings_from_contradictory_to_official(): void {
		$s = ClaimReview::SCALE;
		$this->assertLessThan( $s['single'], $s['contradictory'] );
		$this->assertLessThan( $s['multiple'], $s['single'] );
		$this->assertLessThan( $s['official'], $s['multiple'] );
	}

	public function test_script_cannot_be_closed_by_content(): void {
		$claims = array( array( 'text' => 'x </script><b>&', 'rating' => 'single', 'appearance' => array() ) );
		$html   = ClaimReview::script( ClaimReview::graph( $claims, self::CONTEXT ) );
		$this->assertSame( 1, substr_count( $html, '</script>' ) );
		$this->assertStringContainsString( 'application/ld+json', $html );
		$this->assertSame( '', ClaimReview::script( array() ) );
	}
}
