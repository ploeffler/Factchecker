<?php
namespace Factchecker\Tests;

use Factchecker\Display\EventList;
use Factchecker\Focus\Page;
use Factchecker\Focus\Rules;
use Factchecker\Keywords\Tags;
use PHPUnit\Framework\TestCase;

final class FocusTest extends TestCase {
	protected function setUp(): void {
		factchecker_test_reset();
	}

	public function test_rules_match_keywords_and_aliases(): void {
		$aliases = Tags::parse_aliases( 'Ukraine = Ukraine-Krieg = Kiew' );
		$rules   = "Ukraine\nSaporischschja";
		$this->assertTrue( Rules::matches( array( 'Kiew', 'Wien' ), $rules, $aliases, 0, 0, 100 ), 'alias of a listed keyword' );
		$this->assertTrue( Rules::matches( array( 'saporischschja' ), $rules, $aliases, 0, 0, 100 ), 'case does not matter' );
		$this->assertFalse( Rules::matches( array( 'Wien', 'Graz' ), $rules, $aliases, 0, 0, 100 ) );
		$this->assertFalse( Rules::matches( array( 'Ukraine' ), '', $aliases, 0, 0, 100 ), 'no rules, no match' );
	}

	public function test_rules_respect_the_period(): void {
		$this->assertFalse( Rules::matches( array( 'Ukraine' ), 'Ukraine', array(), 1000, 0, 500 ), 'before the start' );
		$this->assertFalse( Rules::matches( array( 'Ukraine' ), 'Ukraine', array(), 0, 1000, 1500 ), 'after the end' );
		$this->assertTrue( Rules::matches( array( 'Ukraine' ), 'Ukraine', array(), 1000, 2000, 1500 ) );
	}

	public function test_running_status(): void {
		$this->assertTrue( Rules::running( 'running', 0, 100 ) );
		$this->assertTrue( Rules::running( '', 200, 100 ) );
		$this->assertFalse( Rules::running( 'closed', 0, 100 ) );
		$this->assertFalse( Rules::running( 'running', 50, 100 ), 'the end date has passed' );
	}

	public function test_summary_parts_show_two_to_three_sentences(): void {
		$this->assertSame(
			array( 'Erster Satz. Zweiter Satz.', '' ),
			Page::summary_parts( 'Erster Satz. Zweiter Satz.' ),
			'two sentences stay together in the lead'
		);
		$this->assertSame(
			array( 'Eins. Zwei. Drei.', '' ),
			Page::summary_parts( 'Eins. Zwei. Drei.' ),
			'three sentences stay together in the lead'
		);
		$this->assertSame(
			array( 'Eins. Zwei. Drei.', 'Vier.' ),
			Page::summary_parts( 'Eins. Zwei. Drei. Vier.' ),
			'from the fourth sentence on the rest stays below the block'
		);
	}

	public function test_summary_parts_keep_dates_and_abbreviations(): void {
		$this->assertSame(
			array( 'Am 24. Februar 2022 begann der Krieg. Viele Menschen flohen.', '' ),
			Page::summary_parts( 'Am 24. Februar 2022 begann der Krieg. Viele Menschen flohen.' )
		);
		$this->assertSame(
			array( 'Viele Staaten, z. B. Österreich, halfen. Danach folgte mehr.', '' ),
			Page::summary_parts( 'Viele Staaten, z. B. Österreich, halfen. Danach folgte mehr.' )
		);
		$this->assertSame(
			array( 'Die Lage bleibt ernst! Weitere Angaben folgen.', '' ),
			Page::summary_parts( 'Die Lage bleibt ernst! Weitere Angaben folgen.' )
		);
	}

	public function test_summary_parts_keep_html_and_single_sentences_whole(): void {
		$html = '<p>Ein Satz mit <a href="https://example.org">Link</a>. Noch einer.</p>';
		$this->assertSame( array( '', $html ), Page::summary_parts( $html ) );
		$this->assertSame( array( 'Nur ein Satz.', '' ), Page::summary_parts( 'Nur ein Satz.' ) );
		$this->assertSame( array( '', '' ), Page::summary_parts( "  \n " ) );
	}

	public function test_focus_designs_are_a_b_and_c(): void {
		foreach ( array( 'a', 'b', 'c' ) as $design ) {
			$this->assertSame( $design, Page::design( array( 'design' => $design ) ) );
		}
		$this->assertSame( 'b', Page::design( array() ), 'the default is layout B' );
		$this->assertSame( 'b', Page::design( array( 'design' => 'unknown' ) ), 'an unknown value falls back to B' );
		$this->assertSame( 'c', Page::design( array( 'design' => ' C ' ) ), 'case and spaces do not matter' );
	}

	public function test_stylesheet_gives_layouts_b_and_c_the_same_picture_size(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/assets/frontend.css' );
		$this->assertMatchesRegularExpression(
			'/\.fc-focus--b \.fc-focus-head,\s*\.fc-focus--c \.fc-focus-head\s*\{[^}]*grid-template-columns:\s*28\.5% minmax\(0, 1fr\)/s',
			$css,
			'layouts B and C share the picture column'
		);
		$this->assertMatchesRegularExpression(
			'/\.fc-focus--c \.fc-focus-head\s*\{[^}]*grid-template-columns:\s*minmax\(0, 1fr\) 28\.5%/s',
			$css,
			'layout C puts the picture on the right'
		);
		$this->assertMatchesRegularExpression(
			'/\.fc-focus--c \.fc-focus-image\s*\{[^}]*grid-column:\s*2/s',
			$css,
			'the picture of layout C sits in the right column'
		);
		$this->assertMatchesRegularExpression(
			'/@media \(max-width: 600px\)\s*\{[^}]*\.fc-focus--c \.fc-focus-head/s',
			$css,
			'layout C stacks on narrow screens'
		);
		$this->assertStringNotContainsString( '.fc-focus--a .fc-focus-head', $css, 'layout A keeps the classic picture on top' );
	}

	public function test_event_list_query_takes_tag_days_and_focus(): void {
		$args = EventList::query_args(
			5,
			array(
				'ressort' => '',
				'rating'  => '',
				'country' => '',
				'tag'     => 'ukraine,russland',
				'days'    => 7,
				'focus'   => 'ukraine-krieg',
			)
		);
		$this->assertSame( array( 'ukraine', 'russland' ), $args['tag_slug__in'] );
		$this->assertSame( 'post_date_gmt', $args['date_query'][0]['column'] );
		$this->assertSame( 'fc_focus', $args['tax_query'][0]['taxonomy'] );
		$plain = EventList::query_args(
			5,
			array(
				'ressort' => '',
				'rating'  => '',
				'country' => '',
			)
		);
		$this->assertArrayNotHasKey( 'tag_slug__in', $plain );
		$this->assertArrayNotHasKey( 'date_query', $plain );
		$this->assertArrayNotHasKey( 'tax_query', $plain );
	}
}
