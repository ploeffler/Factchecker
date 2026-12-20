<?php
use Factchecker\Check\Rating;
use Factchecker\Fetch\TextPriority;
use Factchecker\Fetch\Tier;
use Factchecker\Publish\Publisher;
use Factchecker\Publish\Renderer;
use PHPUnit\Framework\TestCase;

final class TeaserBasisTest extends TestCase {

	private static function claim(): array {
		return array(
			'kind'     => 'tatsache',
			'evidence' => array(
				array( 'source_id' => 1, 'stance' => 'stuetzt' ),
				array( 'source_id' => 2, 'stance' => 'stuetzt' ),
			),
		);
	}

	public function test_two_teasers_are_no_confirmation(): void {
		$r = Rating::claim( self::claim(), array( 1 => 1, 2 => 2 ), array(), array( 1 => true, 2 => true ) );
		$this->assertSame( 'single', $r['rating'] );
		$this->assertContains( 'teaser_basis', $r['flags'] );
		$this->assertSame( 2, $r['independent'] );
	}

	public function test_one_full_text_and_one_teaser_is_still_single(): void {
		$r = Rating::claim( self::claim(), array( 1 => 1, 2 => 2 ), array(), array( 2 => true ) );
		$this->assertSame( 'single', $r['rating'] );
		$this->assertNotContains( 'teaser_basis', $r['flags'], 'one full text is a basis' );
	}

	public function test_two_full_texts_confirm_each_other(): void {
		$this->assertSame( 'multiple', Rating::claim( self::claim(), array( 1 => 1, 2 => 2 ), array(), array() )['rating'] );
		$this->assertSame( 'single', Rating::claim( self::claim(), array( 1 => 1, 2 => 1 ), array(), array() )['rating'], 'same origin counts once' );
	}

	public function test_secured_source_still_makes_it_official(): void {
		$this->assertSame( 'official', Rating::claim( self::claim(), array(), array( 1 => true ), array( 1 => true, 2 => true ) )['rating'] );
	}

	public function test_basis_of_an_event_and_its_notice(): void {
		$this->assertSame( 'full', Tier::basis( array( 'teaser', 'full' ) ) );
		$this->assertSame( 'teaser', Tier::basis( array( 'teaser', 'meta' ) ) );
		$this->assertSame( 'meta', Tier::basis( array( 'meta' ) ) );
		$this->assertSame( '', Tier::basis_notice( 'full' ) );
		$this->assertSame( 'Only teasers evaluated', Tier::basis_notice( 'teaser' ) );
	}

	public function test_notice_stands_above_the_post_text(): void {
		$html = Renderer::render( array( 'summary' => 'Zusammenfassung', 'basis' => 'teaser', 'status' => 'new', 'rating' => '' ) );
		$this->assertLessThan( strpos( $html, 'Zusammenfassung' ), strpos( $html, 'Only teasers evaluated' ) );
		$this->assertStringNotContainsString( 'Only teasers evaluated', Renderer::render( array( 'summary' => 'Z', 'basis' => 'full', 'status' => 'new', 'rating' => '' ) ) );
	}

	public function test_minimum_basis_holds_posts_back(): void {
		$this->assertTrue( Publisher::basis_enough( 'any', 0, 2 ) );
		$this->assertFalse( Publisher::basis_enough( 'one_full', 0, 3 ) );
		$this->assertTrue( Publisher::basis_enough( 'one_full', 1, 1 ) );
		$this->assertFalse( Publisher::basis_enough( 'two_full', 1, 1 ) );
		$this->assertTrue( Publisher::basis_enough( 'two_full', 1, 2 ) );
		$event = array( 'publisher_count' => 2, 'rating' => 'single', 'status' => 'checked', 'article_count' => 2, 'full_media' => 0, 'basis_setting' => 'one_full' );
		$this->assertSame( 'skip', Publisher::decide( $event, array(), 'after_check', 2, 'h', 1 ) );
		$this->assertSame( 'create', Publisher::decide( array( 'full_media' => 1 ) + $event, array(), 'after_check', 2, 'h', 1 ) );
		$this->assertSame( 'create', Publisher::decide( array( 'basis_setting' => 'any' ) + $event, array(), 'after_check', 2, 'h', 1 ), 'default does not change the flow' );
		$this->assertSame( 'create', Publisher::decide( array( 'rating' => 'official' ) + $event, array(), 'after_check', 2, 'h', 1 ), 'official events are not held back' );
		$this->assertSame( 'create', Publisher::decide( array( 'breaking' => true ) + $event, array(), 'after_check', 2, 'h', 1 ), 'breaking news are not held back' );
	}

	public function test_text_queue_prefers_more_media_and_open_pages(): void {
		$rows = array(
			(object) array( 'id' => 1, 'fetch_status' => 'paywall', 'publisher_count' => 5 ),
			(object) array( 'id' => 2, 'fetch_status' => '', 'publisher_count' => 2 ),
			(object) array( 'id' => 3, 'fetch_status' => '', 'publisher_count' => 4 ),
		);
		$this->assertSame( array( 3, 2, 1 ), array_map( static fn( $r ) => $r->id, TextPriority::order( $rows ) ) );
	}
}
