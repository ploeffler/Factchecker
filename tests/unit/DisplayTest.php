<?php
namespace Factchecker\Tests;

use Factchecker\Display\EventList;
use Factchecker\Display\Style;
use Factchecker\Publish\Categories;
use PHPUnit\Framework\TestCase;

final class DisplayTest extends TestCase {

	public function test_backed_counts_claims_with_support(): void {
		$claims = array( (object) array( 'rating' => 'official' ), (object) array( 'rating' => 'contradictory' ), (object) array( 'rating' => 'multiple' ) );
		$this->assertSame( '2/3', EventList::backed( $claims ) );
		$this->assertSame( '', EventList::backed( array() ) );
	}

	public function test_geo_positions_appear_once_per_distinct_value(): void {
		$articles = array(
			(object) array( 'geo' => '46.5,13.25' ),
			array( 'geo' => '46.5,13.25' ),
			array( 'geo' => '' ),
			array( 'geo' => '-33.9,18.4' ),
		);
		$this->assertSame( '46.5° N, 13.25° E · 33.9° S, 18.4° E', EventList::position_text( $articles ) );
		$this->assertSame( '', EventList::position_text( array() ) );
		$this->assertSame( '', EventList::position_text( array( array( 'geo' => '' ), array( 'url' => 'https://x.example' ) ) ) );
	}

	public function test_position_line_under_the_title_carries_label_and_escaped_text(): void {
		$line = EventList::position_line( array( array( 'geo' => '46.5,13.25' ) ) );
		$this->assertStringContainsString( 'fc-events-geo', $line );
		$this->assertStringContainsString( 'Position: 46.5° N, 13.25° E', $line );
		$this->assertSame( '', EventList::position_line( array( array( 'url' => 'https://x.example' ) ) ) );
	}

	public function test_query_args_use_the_filters(): void {
		$args = EventList::query_args( 500, array( 'ressort' => 'politik', 'rating' => 'official', 'country' => 'at' ) );
		$this->assertSame( 50, $args['posts_per_page'] );
		$this->assertSame( 'politik', $args['category_name'] );
		$this->assertSame( Categories::RATING_TAX, $args['tax_query'][0]['taxonomy'] );
		$this->assertSame( 'at', $args['tax_query'][1]['terms'] );
		$plain = EventList::query_args( 5, array( 'ressort' => '', 'rating' => '', 'country' => '' ) );
		$this->assertArrayNotHasKey( 'tax_query', $plain );
		$this->assertArrayNotHasKey( 'category_name', $plain );
	}

	public function test_style_choices_are_a_b_c_and_the_current_mix(): void {
		$this->assertSame( array( 'mixed', 'a', 'b', 'c' ), array_keys( Style::choices() ) );
		$this->assertSame( 'b', Style::sanitize( ' B ' ) );
		$this->assertSame( 'mixed', Style::sanitize( 'x' ) );
		$this->assertSame( 'a', Style::sanitize( 'x', 'a' ) );
		$this->assertSame( 'fc-style-mixed', Style::css_class() );
		$this->assertSame( 'fc-style-c', Style::css_class( 'c' ) );
		$this->assertSame( 'fc-style-mixed', Style::css_class( 'unknown' ), 'an unknown value falls back to the setting' );
	}

	public function test_style_class_is_added_when_shown_and_html_stays_the_same(): void {
		$stored = '<p>x</p><div class="fc-report"><dl class="fc-overview"></dl></div>';
		$shown  = Style::apply( $stored );
		$this->assertStringContainsString( '<div class="fc-report fc-style-mixed">', $shown );
		$this->assertSame( $stored, str_replace( ' fc-style-mixed', '', $shown ), 'only the class differs' );
		$this->assertSame( '<p>none</p>', Style::apply( '<p>none</p>' ) );
	}

	public function test_event_accordions_sit_side_by_side_over_the_full_row(): void {
		$css = Style::focus_list_css();
		$this->assertMatchesRegularExpression( '~\.fc-accordions\s*\{[^}]*display:\s*grid~', $css );
		$this->assertMatchesRegularExpression( '~\.fc-accordions\s*\{[^}]*grid-template-columns:\s*repeat\(2, minmax\(0, 1fr\)\)~', $css );
		$this->assertMatchesRegularExpression( '~@container \(max-width: 34rem\) \{[^}]*\.fc-accordions\s*\{[^}]*grid-template-columns:\s*minmax\(0, 1fr\)~s', $css );
		$this->assertStringContainsString( '.fc-events tr.fc-events-has-details > td', $css );
		$this->assertStringContainsString( '.fc-events td.fc-events-details', $css );
	}

	public function test_preview_renders_every_style_in_light_and_dark(): void {
		foreach ( array_keys( Style::choices() ) as $key ) {
			$html = Style::preview( (string) $key );
			$this->assertSame( 2, substr_count( $html, 'class="fc-report fc-style-' . $key . '"' ) );
			$this->assertStringContainsString( 'fc-style-frame-dark is-dark-theme', $html );
			$this->assertStringContainsString( 'fc-bars', $html );
		}
	}
}
