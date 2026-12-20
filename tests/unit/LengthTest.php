<?php
use Factchecker\Check\Checker;
use Factchecker\Check\Length;
use Factchecker\Publish\Renderer;
use PHPUnit\Framework\TestCase;

final class LengthTest extends TestCase {

	public function test_levels_have_word_targets(): void {
		$this->assertSame( 0, Length::target( 'short' ) );
		$this->assertGreaterThan( Length::target( 'medium' ), Length::target( 'long' ) );
		$this->assertSame( 'short', Length::sanitize( 'bogus' ) );
	}

	public function test_instruction_only_for_longer_levels(): void {
		$this->assertSame( '', Length::instruction( 'short' ) );
		$this->assertStringContainsString( '180 words', Length::instruction( 'medium' ) );
	}

	public function test_language_overrides_are_parsed(): void {
		$this->assertSame( array( 'en' => 'long' ), Length::sanitize_languages( "en=long\nde=huge\nnonsense" ) );
	}

	public function test_schema_asks_for_body_only_when_wanted(): void {
		$this->assertArrayNotHasKey( 'body', Checker::schema()['properties'] );
		$this->assertContains( 'body', Checker::schema( array(), true )['required'] );
	}

	public function test_body_drops_references_to_unknown_sources(): void {
		$body = Length::clean_body( "Text [Q1] und [Q9].\n\n\n\n## Titel\n\n<b>Mehr</b> [Q2]", 2 );
		$this->assertSame( "Text [Q1] und.\n\n## Titel\n\nMehr [Q2]", $body );
	}

	public function test_verify_keeps_body(): void {
		$result = Checker::verify( array( 'summary' => 'Z', 'body' => 'Text [Q1]', 'claims' => array() ), array( array( 'id' => 1, 'title' => 'T', 'text' => 'x' ) ) );
		$this->assertSame( 'Text [Q1]', $result['body'] );
	}

	public function test_renderer_makes_headings_and_paragraphs(): void {
		$blocks = Renderer::body( "## Lage\n\nEins <script>.\n\nZwei" );
		$this->assertCount( 3, $blocks );
		$this->assertStringContainsString( '<h3', $blocks[0] );
		$this->assertStringNotContainsString( '<script>', $blocks[1] );
	}

	public function test_plain_removes_markdown(): void {
		$this->assertSame( 'Ein fetter Satz mit Link und Code.', Length::plain( 'Ein **fetter** Satz mit [Link](https://x.at) und `Code`.' ) );
		$this->assertSame( 'Titel', Length::plain( '# Titel' ) );
		$this->assertSame( 'a_b und 2*3', Length::plain( 'a_b und 2*3' ) );
	}

	public function test_body_cleans_markdown_but_keeps_subheadings(): void {
		$body = Length::clean_body( "### Lage\n\nEin **wichtiger** Punkt [Q1].\n\n- Eins\n- Zwei [Link](http://x)", 1 );
		$this->assertSame( "## Lage\n\nEin wichtiger Punkt [Q1].\n\nEins\nZwei Link", $body );
	}

	public function test_verify_cleans_summary_title_and_claims(): void {
		$result = Checker::verify( array( 'title' => '**T**', 'summary' => '**Z** [a](u)', 'claims' => array( array( 'claim' => '- *C*', 'kind' => 'fact', 'evidence' => array() ) ) ), array() );
		$this->assertSame( 'T', $result['title'] );
		$this->assertSame( 'Z a', $result['summary'] );
		$this->assertSame( 'C', $result['claims'][0]['text'] );
	}
}
