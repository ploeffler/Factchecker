<?php

namespace Factchecker\Tests;

use Factchecker\Display\Sidebar;
use PHPUnit\Framework\TestCase;

final class SidebarTest extends TestCase {

	/** @return array<string,mixed> */
	private function ctx( array $over = array() ): array {
		return $over + array(
			'status'        => 'checked',
			'rating'        => 'multiple',
			'breaking'      => false,
			'claims'        => '2/3',
			'claim_ratings' => array(),
			'basis'         => 'full',
			'sources'       => array(
				array( 'publisher' => 'Alpha', 'url' => 'https://a.example/x' ),
				array( 'publisher' => 'Beta <b>', 'url' => 'https://b.example/y' ),
				array( 'publisher' => 'Gamma', 'url' => '' ),
			),
			'outlets'       => 3,
			'articles'      => 4,
			'checked_at'    => 1700000000,
			'checked_text'  => '14.11.2023 22:13',
			'checked_iso'   => '2023-11-14T22:13:20+00:00',
			'check_count'   => 2,
			'categories'    => array( array( 'Politik', 'https://s.example/politik' ) ),
			'tags'          => array( array( 'Wahl', 'https://s.example/wahl' ), array( 'Budget', 'https://s.example/budget' ) ),
		);
	}

	public function test_every_slug_has_a_definition(): void {
		foreach ( Sidebar::SLUGS as $slug ) {
			$part = Sidebar::part( $slug );
			$this->assertNotSame( '', $part['title'], $slug );
			$this->assertNotSame( '', $part['description'], $slug );
		}
		$this->assertSame( array( 'rating', 'sources', 'basis', 'status', 'topics', 'related' ), Sidebar::SLUGS );
	}

	public function test_rating_shows_badge_and_claims_backed(): void {
		$html = Sidebar::inner( 'rating', $this->ctx() );
		$this->assertStringContainsString( 'fc-badge fc-r-multiple', $html );
		$this->assertStringContainsString( '2/3', $html );
	}

	public function test_rating_while_the_check_runs(): void {
		$html = Sidebar::inner( 'rating', $this->ctx( array( 'status' => 'new', 'rating' => '', 'claims' => '' ) ) );
		$this->assertStringContainsString( 'fc-r-pending', $html );
		$this->assertStringNotContainsString( 'backed by sources', $html );
	}

	public function test_sources_are_escaped_limited_and_counted(): void {
		$html = Sidebar::inner( 'sources', $this->ctx(), array( 'count' => 2 ) );
		$this->assertStringContainsString( '<a href="https://a.example/x"', $html );
		$this->assertStringContainsString( 'Beta &lt;b&gt;', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringNotContainsString( 'Gamma', $html );
		$this->assertStringContainsString( '+ 1 more source', $html );
		$this->assertStringContainsString( 'Gamma', Sidebar::inner( 'sources', $this->ctx(), array( 'count' => 5 ) ) );
		$this->assertSame( '', Sidebar::inner( 'sources', $this->ctx( array( 'sources' => array() ) ) ) );
	}

	public function test_sources_show_the_position_of_the_feed_as_text(): void {
		$ctx  = $this->ctx(
			array(
				'sources' => array(
					array( 'publisher' => 'INGV', 'url' => 'https://i.example/q', 'geo' => '46.5° N, 13.25° E' ),
					array( 'publisher' => 'GFZ <b>', 'url' => 'https://g.example/q' ),
				),
			)
		);
		$html = Sidebar::inner( 'sources', $ctx );
		$this->assertStringContainsString( '· 46.5° N, 13.25° E', $html );
		$this->assertStringContainsString( 'GFZ &lt;b&gt;', $html );
		$this->assertSame( 1, substr_count( $html, 'fc-muted' ) );
	}

	public function test_basis(): void {
		$this->assertStringContainsString( 'Full texts', Sidebar::inner( 'basis', $this->ctx() ) );
		$this->assertStringContainsString( 'Only teasers evaluated', Sidebar::inner( 'basis', $this->ctx( array( 'basis' => 'teaser' ) ) ) );
		$this->assertStringContainsString( 'Only metadata evaluated', Sidebar::inner( 'basis', $this->ctx( array( 'basis' => 'meta' ) ) ) );
		$this->assertSame( '', Sidebar::inner( 'basis', $this->ctx( array( 'basis' => '' ) ) ), 'old posts without the field show nothing' );
	}

	public function test_status_finished_and_open(): void {
		$done = Sidebar::inner( 'status', $this->ctx() );
		$this->assertStringContainsString( 'Check finished.', $done );
		$this->assertStringContainsString( '<time datetime="2023-11-14T22:13:20+00:00">', $done );
		$this->assertStringContainsString( '3 outlets', $done );
		$this->assertStringContainsString( '2 checks so far', $done );
		$open = Sidebar::inner( 'status', $this->ctx( array( 'status' => 'new', 'rating' => '', 'checked_text' => '', 'check_count' => 0 ) ) );
		$this->assertStringContainsString( 'Check in progress.', $open );
		$this->assertStringNotContainsString( '<time', $open );
		$this->assertStringContainsString( 'Check held', Sidebar::inner( 'status', $this->ctx( array( 'status' => 'held', 'rating' => '' ) ) ) );
	}

	public function test_topics_link_section_and_limited_keywords(): void {
		$html = Sidebar::inner( 'topics', $this->ctx(), array( 'count' => 1 ) );
		$this->assertStringContainsString( '<a href="https://s.example/politik">Politik</a>', $html );
		$this->assertStringContainsString( 'Wahl', $html );
		$this->assertStringNotContainsString( 'Budget', $html );
		$this->assertSame( '', Sidebar::inner( 'topics', $this->ctx( array( 'categories' => array(), 'tags' => array() ) ) ) );
	}
}
