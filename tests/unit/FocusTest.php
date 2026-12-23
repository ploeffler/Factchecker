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

	public function test_summary_parts_split_after_the_first_sentence(): void {
		$this->assertSame(
			array(
				'Der Schwerpunkt läuft seit 2022.',
				'Seitdem sind 124 Ereignisse zusammengefasst. Der Rest folgt.',
			),
			Page::summary_parts( ' Der Schwerpunkt läuft seit 2022. Seitdem sind 124 Ereignisse zusammengefasst. Der Rest folgt. ' )
		);
	}

	public function test_summary_parts_keep_dates_and_abbreviations(): void {
		$this->assertSame(
			array( 'Am 24. Februar 2022 begann der Krieg.', 'Viele Menschen flohen.' ),
			Page::summary_parts( 'Am 24. Februar 2022 begann der Krieg. Viele Menschen flohen.' )
		);
		$this->assertSame(
			array( 'Viele Staaten, z. B. Österreich, halfen.', 'Danach folgte mehr.' ),
			Page::summary_parts( 'Viele Staaten, z. B. Österreich, halfen. Danach folgte mehr.' )
		);
		$this->assertSame(
			array( 'Die Lage bleibt ernst!', 'Weitere Angaben folgen.' ),
			Page::summary_parts( 'Die Lage bleibt ernst! Weitere Angaben folgen.' )
		);
	}

	public function test_summary_parts_keep_html_and_single_sentences_whole(): void {
		$html = '<p>Ein Satz mit <a href="https://example.org">Link</a>. Noch einer.</p>';
		$this->assertSame( array( '', $html ), Page::summary_parts( $html ) );
		$this->assertSame( array( 'Nur ein Satz.', '' ), Page::summary_parts( 'Nur ein Satz.' ) );
		$this->assertSame( array( '', '' ), Page::summary_parts( "  \n " ) );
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
