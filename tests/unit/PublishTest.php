<?php

namespace Factchecker\Tests;

use Factchecker\Check\Checker;
use Factchecker\Publish\Categories;
use Factchecker\Publish\Publisher;
use Factchecker\Publish\Renderer;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

final class PublishTest extends TestCase {

	private const NOW = 1800000000;

	private static function event( array $over = array() ): array {
		return $over + array( 'publisher_count' => 2, 'article_count' => 2, 'rating' => 'multiple', 'status' => 'checked' );
	}

	private static function post( array $over = array() ): array {
		return $over + array( 'deleted' => false, 'locked' => false, 'published_at' => self::NOW - 3600, 'article_count' => 2, 'hash' => 'old' );
	}

	public function test_threshold_and_mode_decide_about_new_posts(): void {
		$this->assertSame( 'create', Publisher::decide( self::event(), array(), 'after_check', 2, 'h', self::NOW ) );
		$this->assertSame( 'skip', Publisher::decide( self::event( array( 'publisher_count' => 1 ) ), array(), 'after_check', 2, 'h', self::NOW ) );
		$this->assertSame( 'create', Publisher::decide( self::event( array( 'publisher_count' => 1, 'rating' => 'official' ) ), array(), 'after_check', 2, 'h', self::NOW ) );
		$unchecked = self::event( array( 'status' => 'new', 'rating' => '' ) );
		$this->assertSame( 'skip', Publisher::decide( $unchecked, array(), 'after_check', 2, 'h', self::NOW ) );
		$this->assertSame( 'create', Publisher::decide( $unchecked, array(), 'immediate', 2, 'h', self::NOW ) );
		$this->assertSame( 'create', Publisher::decide( $unchecked, array(), 'draft', 2, 'h', self::NOW ) );
	}

	public function test_existing_posts_are_updated_continued_or_left_alone(): void {
		$this->assertSame( 'update', Publisher::decide( self::event(), self::post(), 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'skip', Publisher::decide( self::event(), self::post( array( 'hash' => 'new' ) ), 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'skip', Publisher::decide( self::event(), self::post( array( 'locked' => true ) ), 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'skip', Publisher::decide( self::event(), array( 'deleted' => true ), 'after_check', 2, 'new', self::NOW ) );
		$old = self::post( array( 'published_at' => self::NOW - 25 * 3600 ) );
		$this->assertSame( 'follow_up', Publisher::decide( self::event( array( 'article_count' => 3 ) ), $old, 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'follow_up', Publisher::decide( self::event( array( 'article_count' => 3 ) ), $old + array(), 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'update', Publisher::decide( self::event( array( 'article_count' => 3 ) ), self::post(), 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'update', Publisher::decide( self::event(), $old, 'after_check', 2, 'new', self::NOW ), 'no new articles: same post' );
		$draft = self::post( array( 'published_at' => 0 ) );
		$this->assertSame( 'update', Publisher::decide( self::event( array( 'article_count' => 3 ) ), $draft, 'draft', 2, 'new', self::NOW ) );
	}

	public function test_render_contains_status_claims_coverage_sources_and_escapes(): void {
		$html = Renderer::render(
			array(
				'summary'   => 'Bei einem Unfall <b>wurden</b> zehn Menschen verletzt.',
				'rating'    => 'contradictory',
				'status'    => 'checked',
				'conflicts' => array( 'Die Medien nennen unterschiedliche Zahlen (Verletzte): a.at 10, b.at 12.' ),
				'claims'    => array(
					array(
						'text'     => 'Zehn Menschen wurden verletzt.',
						'rating'   => 'official',
						'flags'    => array( 'contradicts_secured' ),
						'evidence' => array(
							array( 'source' => 's1', 'publisher' => 'polizei.gv.at', 'url' => 'https://polizei.gv.at/1', 'stance' => 'stuetzt', 'quote' => 'Zehn Personen wurden verletzt.' ),
							array( 'source' => 's2', 'publisher' => 'a.at', 'url' => 'https://a.at/1', 'stance' => 'widerspricht', 'quote' => 'Zwölf Verletzte.' ),
						),
					),
				),
				'coverage'  => array( 'media' => 3, 'independent' => 2, 'secured' => 1, 'owners' => array( 'ORF' ), 'countries' => array( 'AT' ) ),
				'articles'  => array( array( 'publisher' => 'a.at', 'title' => 'Unfall', 'url' => 'https://a.at/1', 'time' => '19.12.2026 10:00' ) ),
				'sources'   => array(
					array( 'key' => 's2', 'publisher' => 'a.at', 'owner' => 'ORF', 'financing' => 'commercial', 'genre' => 'tabloid', 'country' => 'AT', 'secured' => false, 'time' => '19.12.2026 10:00', 'title' => 'Unfall', 'url' => 'https://a.at/1', 'count' => 2 ),
					array( 'key' => 's1', 'publisher' => 'polizei.gv.at', 'owner' => '', 'financing' => '', 'genre' => 'authority', 'country' => 'AT', 'secured' => true, 'time' => '19.12.2026 09:30', 'title' => 'Meldung', 'url' => 'https://polizei.gv.at/1', 'count' => 1 ),
					array( 'key' => 's3', 'publisher' => 'b.at', 'owner' => 'ORF', 'financing' => '', 'genre' => 'tabloid', 'country' => 'AT', 'secured' => false, 'time' => '', 'title' => 'Unfall B', 'url' => 'https://b.at/1', 'count' => 1 ),
				),
				'previous'  => array( 'url' => 'https://seite/alt', 'title' => 'Unfall (Vortag)' ),
			)
		);
		$this->assertStringContainsString( 'Continued from:', $html );
		$this->assertStringContainsString( '&lt;b&gt;wurden&lt;/b&gt;', $html );
		$this->assertStringContainsString( '<span class="fc-badge fc-r-contradictory"><span aria-hidden="true">✕</span> Contradictory</span>', $html );
		$this->assertStringContainsString( 'unterschiedliche Zahlen', $html );
		$this->assertStringContainsString( '1 × Officially confirmed', $html );
		$this->assertStringContainsString( '<dd>3 / 2</dd>', $html );
		$this->assertStringContainsString( 'Zehn Menschen wurden verletzt.<br><small class="fc-flag">other media contradict the secured source</small>', $html );
		// The secured source gets the first column, then the matrix marks each source.
		$this->assertMatchesRegularExpression( '/<thead><tr><th scope="col">Claim<\/th><th scope="col" class="fc-col-source">polizei\.gv\.at <span class="fc-secured">secured<\/span><\/th><th scope="col" class="fc-col-source">a\.at<\/th>/', $html );
		$this->assertStringContainsString( '<td class="fc-cell fc-m-supports"><span aria-hidden="true">✓</span><span class="fc-sr">supports</span></td><td class="fc-cell fc-m-contradicts">', $html );
		$this->assertStringContainsString( '<span class="fc-sr">does not mention it</span>', $html );
		$this->assertStringContainsString( '<summary>Evidence for claim 1 (2)</summary>', $html );
		$this->assertStringContainsString( '<q>Zwölf Verletzte.</q>', $html );
		$this->assertStringContainsString( 'style="flex-grow:2"></span>', $html );
		$this->assertStringContainsString( '<a href="https://a.at/1" rel="nofollow noopener">Unfall</a> <small>+1 article</small>', $html );
		$this->assertStringContainsString( 'a.at, b.at belong to the same owner (ORF).', $html );
		$this->assertStringContainsString( 'not an independent determination of truth', $html );
		$this->assertStringContainsString( '<!-- wp:html -->', $html );
		$this->assertStringContainsString( '<!-- wp:paragraph', $html );
	}

	public function test_matrix_sums_up_sources_beyond_the_columns(): void {
		$sources = array();
		$evidence = array();
		for ( $i = 1; $i <= Renderer::MATRIX_COLUMNS + 2; $i++ ) {
			$sources[]  = array( 'key' => "s$i", 'publisher' => "m$i.at" );
			$evidence[] = array( 'source' => "s$i", 'publisher' => "m$i.at", 'stance' => $i > Renderer::MATRIX_COLUMNS ? 'widerspricht' : 'stuetzt', 'quote' => 'x' );
		}
		$claims = array( array( 'text' => 'A', 'rating' => 'contradictory', 'evidence' => $evidence ) );
		list( $shown, $rest ) = Renderer::columns( $claims, $sources );
		$this->assertCount( Renderer::MATRIX_COLUMNS, $shown );
		$this->assertCount( 2, $rest );
		$html = Renderer::render( array( 'status' => 'checked', 'rating' => 'contradictory', 'claims' => $claims, 'sources' => $sources ) );
		$this->assertStringContainsString( '+2 more', $html );
		$this->assertStringContainsString( '<td class="fc-cell fc-rest">2 <span class="fc-m-contradicts"', $html );
		$this->assertStringContainsString( '<details class="fc-evidence" open>', $html );
	}

	public function test_sources_fall_back_to_articles_and_stance(): void {
		$sources = Renderer::sources(
			array(
				'articles' => array(
					array( 'publisher' => 'a.at', 'title' => 'T1', 'url' => 'https://a.at/1' ),
					array( 'publisher' => 'a.at', 'title' => 'T2', 'url' => 'https://a.at/2' ),
					array( 'publisher' => 'b.at', 'title' => 'T3', 'url' => 'https://b.at/1' ),
				),
			)
		);
		$this->assertCount( 2, $sources );
		$this->assertSame( 2, $sources[0]['count'] );
		$claim = array( 'evidence' => array( array( 'publisher' => 'a.at', 'stance' => 'stuetzt' ) ) );
		$this->assertSame( 'supports', Renderer::stance( $claim, $sources[0] ) );
		$this->assertSame( 'none', Renderer::stance( $claim, $sources[1] ) );
	}

	public function test_status_line(): void {
		$this->assertSame( 'Check in progress.', Renderer::status_line( array( 'status' => 'new', 'rating' => '' ) ) );
		$this->assertStringStartsWith( 'Check held', Renderer::status_line( array( 'status' => 'held' ) ) );
	}

	public function test_inherited_setting_uses_the_nearest_level(): void {
		$settings = array(
			'Politics'            => 'top',
			'Politics > Domestic' => 'parent',
			'Culture'             => 'culture',
		);
		$this->assertSame( 'parent', Categories::inherited_setting( 'Politics > Domestic', $settings ), 'own value' );
		$this->assertSame( 'parent', Categories::inherited_setting( 'Politics > Domestic > Courts', $settings ), 'nearest parent' );
		$this->assertSame( 'top', Categories::inherited_setting( 'Politics > Foreign', $settings ), 'top level' );
		$this->assertSame( 'culture', Categories::inherited_setting( 'Culture', $settings ) );
		$this->assertSame( 'parent', Categories::inherited_setting( 'Politics>Domestic', $settings ), 'separator does not matter' );
		$this->assertSame( 'fallback', Categories::inherited_setting( 'Science', $settings, 'fallback' ) );
		$this->assertNull( Categories::inherited_setting( 'Science', $settings ) );
		$this->assertSame( 3, Categories::inherited_setting( 'Politics > Domestic', array( 'Politics' => 3 ) ), 'values pass through unchanged' );
	}

	public function test_inherited_setting_changes_no_stored_values(): void {
		$GLOBALS['factchecker_test_options'] = array(
			Categories::RESSORTS_OPTION => "Politik\n  Lokales",
			Categories::DEPTH_OPTION    => 4,
		);
		$before = $GLOBALS['factchecker_test_options'];
		$this->assertSame( 'x', Categories::inherited_setting( 'Politik > Lokales > Graz', array( 'Politik' => 'x' ) ) );
		$this->assertSame( $before, $GLOBALS['factchecker_test_options'], 'read only, nothing is written' );
		$GLOBALS['factchecker_test_options'] = array();
	}

	public function test_ressort_list_parsing(): void {
		$this->assertSame( array( 'Politik', 'Lokales Graz' ), Categories::parse( "Politik\n\nLokales   Graz \npolitik\n" ) );
	}

	public function test_ressort_tree_from_indentation_and_paths(): void {
		$text = "Politik\n  Inland\n    Wahl\n  Ausland\nPolitik > Wahlen\nsport > Fußball\nSport\nWirtschaft";
		$tree = Categories::parse_tree( $text );
		$this->assertSame( array( 'Politik', 'sport', 'Wirtschaft' ), array_keys( $tree ) );
		$this->assertSame(
			array( 'Politik', 'Politik > Inland', 'Politik > Inland > Wahl', 'Politik > Ausland', 'Politik > Wahlen', 'sport', 'sport > Fußball', 'Wirtschaft' ),
			Categories::paths( $tree )
		);
		$this->assertSame( $tree, Categories::parse_tree( Categories::tree_text( $tree ) ), 'text form round-trips' );
		$this->assertSame( array( 'Politik', 'sport', 'Wirtschaft' ), Categories::parse( $text ), 'sub-sections are not top-level ressorts' );
	}

	public function test_checker_returns_only_allowed_ressort_and_clean_tags(): void {
		$source = array( 'id' => 'a', 'title' => 'Brand in Graz', 'text' => 'In Graz brannte eine Halle.', 'publisher' => 'a.at' );
		$answer = array( 'summary' => 'x', 'claims' => array(), 'section' => 'Chronik', 'keywords' => array( 'Graz', 'graz', '<b>Feuerwehr</b>', '' ) );
		$r      = Checker::verify( $answer, array( $source ), array( 'Chronik', 'Sonstiges' ) );
		$this->assertSame( array( 'Chronik', array( 'Graz', 'Feuerwehr' ) ), array( $r['ressort'], $r['tags'] ) );
		$answer['section'] = 'Erfunden';
		$this->assertSame( '', Checker::verify( $answer, array( $source ), array( 'Chronik' ) )['ressort'] );
		$schema = Checker::schema( array( 'Chronik', 'Sonstiges' ) );
		$this->assertSame( array( 'Chronik', 'Sonstiges' ), $schema['properties']['section']['enum'] );
		$this->assertArrayNotHasKey( 'section', Checker::schema()['properties'] );
	}

	public function test_every_source_reference_links_to_its_row(): void {
		$sources = array(
			array( 'key' => 'a', 'publisher' => 'a.at', 'title' => 'A', 'url' => 'https://a.at/1' ),
			array( 'key' => 'b', 'publisher' => 'b.at', 'title' => 'B', 'url' => 'https://b.at/1' ),
			array( 'key' => 'c', 'publisher' => 'c.at', 'title' => 'C', 'url' => 'https://c.at/1' ),
		);
		$body   = "## Lage [Q3]\nEins [Q1] und zwei [Q2].\n\nDrei [Q3], vier [Q4] und null [Q0].";
		$blocks = Renderer::body( $body, $sources );
		$all    = implode( '', $blocks );

		$this->assertStringContainsString( '<a class="fc-ref" href="#fc-q-3" aria-label="[Q3] c.at">[Q3]</a>', $blocks[0] );
		$this->assertStringContainsString( 'href="#fc-q-1" aria-label="[Q1] a.at">[Q1]</a>', $blocks[1] );
		$this->assertStringContainsString( 'href="#fc-q-2" aria-label="[Q2] b.at">[Q2]</a>', $blocks[1] );
		$this->assertSame( 4, substr_count( $all, 'class="fc-ref"' ), 'Q3 in heading, Q1, Q2, Q3 in text' );
		$this->assertStringContainsString( 'vier [Q4]', $all, 'unknown numbers stay plain text' );
		$this->assertStringContainsString( 'null [Q0]', $all, 'zero stays plain text' );
		$this->assertStringNotContainsString( 'fc-ref', implode( '', Renderer::body( 'Text [Q1].' ) ), 'no sources, no links' );
	}

	public function test_sources_table_rows_carry_the_reference_ids(): void {
		$html = Renderer::render(
			array(
				'summary' => 'Kurz.',
				'status'  => 'checked',
				'rating'  => 'single',
				'body'    => 'Satz mit Beleg [Q2].',
				'sources' => array(
					array( 'key' => 'a', 'publisher' => 'a.at', 'title' => 'A', 'url' => 'https://a.at/1', 'tier' => 'full' ),
					array( 'key' => 'b', 'publisher' => 'b.at', 'title' => 'B', 'url' => 'https://b.at/1', 'tier' => 'full' ),
				),
			)
		);
		$this->assertStringContainsString( 'href="#fc-q-2"', $html );
		$this->assertStringContainsString( '<tr id="fc-q-1"><th scope="row">a.at', $html );
		$this->assertStringContainsString( '<tr id="fc-q-2"><th scope="row">b.at', $html );
	}

	public function test_heading_directly_above_its_text_is_a_heading(): void {
		$body   = "## Das Ereignis\nIn Waterford brannte ein Haus [Q1].\n\n## Was die Quellen sagen\nZwei Medien berichten.";
		$blocks = Renderer::body( $body );
		$this->assertCount( 4, $blocks );
		$this->assertStringContainsString( '<h3 class="wp-block-heading">Das Ereignis</h3>', $blocks[0] );
		$this->assertStringContainsString( '<p>In Waterford brannte ein Haus [Q1].</p>', $blocks[1] );
		$this->assertStringContainsString( 'Was die Quellen sagen</h3>', $blocks[2] );
		$this->assertStringNotContainsString( '##', implode( '', $blocks ) );
	}

	public function test_clean_body_separates_headings(): void {
		$this->assertSame( "## A\n\nText\n\n## B\n\nText", \Factchecker\Check\Length::clean_body( "## A\nText\n\n## B\nText", 0 ) );
		$this->assertSame( "Intro\n\n## A\n\nText", \Factchecker\Check\Length::clean_body( "Intro\n## A\nText", 0 ) );
	}

	public function test_old_posts_with_raw_headings_are_repaired_once(): void {
		$old   = "<!-- wp:paragraph -->\n<p>## Das Ereignis<br>\nIn Waterford brannte ein Haus.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Normaler Absatz.<br>\nZweite Zeile.</p>\n<!-- /wp:paragraph -->";
		$fixed = Renderer::repair_headings( $old );
		$this->assertStringContainsString( '<h3 class="wp-block-heading">Das Ereignis</h3>', $fixed );
		$this->assertStringContainsString( '<p>In Waterford brannte ein Haus.</p>', $fixed );
		$this->assertStringContainsString( '<p>Normaler Absatz.<br>', $fixed, 'other paragraphs stay' );
		$this->assertStringNotContainsString( '## ', $fixed );
		$this->assertSame( $fixed, Renderer::repair_headings( $fixed ), 'idempotent' );
	}

	public function test_titles_are_never_cut_and_have_no_ellipsis(): void {
		$long = 'Waterford: Weitere Festnahme nach tödlichem Brandanschlag auf eine Familie mit drei Kindern in der Nacht zum Sonntag';
		$this->assertSame( $long, Publisher::title( $long ), 'a long headline stays whole' );
		$source = str_repeat( 'Eine sehr lange Quellenüberschrift ohne Satzzeichen ', 8 );
		$this->assertSame( trim( $source ), Publisher::title( $source ), 'the source headline of a breaking post is not shortened' );
		$this->assertStringNotContainsString( '…', Publisher::title( $long ) );
	}

	public function test_title_length_setting_defaults_to_ninety_and_is_limited(): void {
		$this->assertSame( 90, Publisher::title_max() );
		$this->assertArrayHasKey( Publisher::TITLE_MAX_OPTION, \Factchecker\Admin\SettingsPage::numbers() );
	}

	public function test_long_headline_is_the_lead_once_without_a_repeated_summary(): void {
		$data = array(
			'headline_long' => 'In Waterford ist nach einem Brandanschlag eine weitere Person festgenommen worden.',
			'summary'       => 'In Waterford wurde nach dem Brandanschlag eine weitere Person festgenommen. Die Polizei ermittelt.',
			'claims'        => array(),
		);
		$html = Renderer::render( $data );
		$this->assertSame( 1, substr_count( $html, 'In Waterford ist nach einem Brandanschlag' ) );
		$this->assertStringContainsString( 'class="fc-lead"', $html );
		$this->assertStringNotContainsString( 'Die Polizei ermittelt', $html, 'the summary is not a second paragraph' );
	}

	public function test_without_long_headline_the_summary_is_still_the_first_paragraph(): void {
		$html = Renderer::render( array( 'summary' => 'Eine Zusammenfassung.', 'claims' => array() ) );
		$this->assertStringContainsString( '<p>Eine Zusammenfassung.</p>', $html );
		$this->assertStringNotContainsString( 'fc-lead', $html );
	}

	public function test_checker_returns_the_long_headline_and_asks_for_it(): void {
		$source = array( 'id' => 'a', 'title' => 'Brand', 'text' => 'Text.', 'publisher' => 'a.at' );
		$answer = array( 'title' => 'Brand in Graz', 'headline_long' => '<b>In Graz</b> brannte eine Halle.', 'summary' => 'x', 'claims' => array() );
		$this->assertSame( 'In Graz brannte eine Halle.', Checker::verify( $answer, array( $source ) )['headline_long'] );
		$this->assertContains( 'headline_long', Checker::schema()['required'] );
		$this->assertArrayHasKey( 'headline_long', Checker::schema()['properties'] );
	}

	public function test_excerpt_comes_from_the_long_headline_the_summary_or_the_first_report(): void {
		$this->assertSame( 'Zusammenfassung.', Publisher::excerpt( 'Zusammenfassung.', 'Lead.', 'full' ) );
		$this->assertSame( 'Lead der ersten Meldung.', Publisher::excerpt( '', 'Lead der ersten Meldung.', 'full' ) );
		$this->assertSame( 'Only teasers evaluated. Lead.', Publisher::excerpt( '', 'Lead.', 'teaser' ) );
		$this->assertStringNotContainsString( 'Overall rating', Publisher::excerpt( '', '', 'full' ), 'never the report block' );
		$lead = Publisher::lead( array( array( 'text' => '', 'language' => 'de' ), array( 'text' => 'Ein Haus ist eingestürzt. Zwei Menschen wurden verletzt. Die Feuerwehr ist im Einsatz. Weitere Details folgen später.', 'language' => 'de' ) ) );
		$this->assertStringStartsWith( 'Ein Haus ist eingestürzt.', $lead );
		$this->assertLessThanOrEqual( 300, mb_strlen( $lead ) );
	}

	public function test_prompt_asks_for_short_titles_and_cards_are_short(): void {
		$this->assertStringContainsString( 'never cut off', \Factchecker\Check\Checker::SYSTEM );
		$this->assertStringContainsString( 'headline_long', \Factchecker\Check\Checker::SYSTEM );
		$this->assertStringContainsString( 'within 70 characters', \Factchecker\Check\Checker::system( '', 70 ) );
		$this->assertSame( 'AI image', \Factchecker\Publish\Images::caption_short( 'ai', '' ) );
		$this->assertSame( '', \Factchecker\Publish\Images::caption_short( 'default', '' ) );
	}
}
