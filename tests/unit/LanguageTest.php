<?php

namespace Factchecker\Tests;

use Factchecker\Check\Conflicts;
use Factchecker\Check\Checker;
use Factchecker\Grouping\EventMatcher;
use Factchecker\Grouping\Stemmer;
use Factchecker\Grouping\Text;
use Factchecker\AI\Anthropic;
use Factchecker\Lang\Profile;
use Factchecker\Lang\Target;
use PHPUnit\Framework\TestCase;

final class LanguageTest extends TestCase {

	private static function article( int $id, string $title, string $text, string $lang, string $publisher = 'x' ): array {
		return array( 'id' => $id, 'title' => $title, 'text' => $text, 'language' => $lang, 'publisher' => $publisher, 'published_at' => 1000, 'first_seen_at' => 1000, 'source_id' => $id );
	}

	public function test_profile_codes_and_fallbacks(): void {
		$this->assertSame( 'en', Profile::code( 'en_GB' ) );
		$this->assertSame( 'de', Profile::code( 'DE-at' ) );
		$this->assertSame( array(), Profile::get( 'xx' )['stop'] );
		$this->assertTrue( Profile::same( 'en_US', 'en' ) );
		$this->assertTrue( Profile::same( '', 'fr' ) );
		$this->assertFalse( Profile::same( 'en', 'de' ) );
	}

	public function test_english_stop_words_and_stems(): void {
		$words = Stemmer::words( 'Two people killed in storm over Texas', 'en' );
		$this->assertSame( array( 'killed', 'storm', 'texas' ), array_values( array_diff( $words, array( 'people' ) ) ) );
		$this->assertSame( Stemmer::stem( 'flooding', 'en' ), Stemmer::stem( 'flooded', 'en' ) );
	}

	public function test_french_stop_words(): void {
		$this->assertSame( array( 'incendie', 'marseille', 'maîtrisé' ), Stemmer::words( 'Le incendie de Marseille est maîtrisé', 'fr' ) );
	}

	public function test_english_headlines_group_german_ones_do_not_mix(): void {
		$matcher = new EventMatcher();
		$a       = self::article( 1, 'Storm kills two in Texas as power lines fail', '', 'en', 'bbc' );
		$b       = self::article( 2, 'Two killed as storm hits Texas, power lines fail', '', 'en', 'cnn' );
		$c       = self::article( 3, 'Sturm in Texas: Zwei Tote, Stromleitungen fallen aus', '', 'de', 'orf' );
		$this->assertTrue( $matcher->title_match( $a, $b ) );
		$this->assertFalse( $matcher->title_match( $a, $c ) );
		$this->assertFalse( $matcher->same_event( $a, $c ) );
		$this->assertCount( 2, $matcher->grouping( array( $a, $b, $c ) ) );
	}

	public function test_english_places_keep_stories_apart(): void {
		$matcher = new EventMatcher();
		$a       = self::article( 1, 'Fire breaks out in Leeds warehouse, firefighters called', '', 'en' );
		$b       = self::article( 2, 'Fire breaks out in Bristol warehouse, firefighters called', '', 'en' );
		$this->assertFalse( $matcher->places_compatible( $a, $b ) );
		$this->assertSame( array( 'leeds' => true ), EventMatcher::places( 'Fire in Leeds warehouse', 'en' ) );
	}

	public function test_english_sentences_keep_abbreviations_and_dates(): void {
		$units = Text::sentence_units( 'Dr. Smith said 3.5 million people were affected on 3. March. The vote is next week.', 'en' );
		$this->assertCount( 2, $units );
		$this->assertStringStartsWith( 'Dr. Smith', $units[0] );
	}

	public function test_english_casualty_numbers_conflict(): void {
		$a = self::article( 1, 'Blast injures 12', 'Twelve people were injured in the blast.', 'en', 'a' );
		$b = self::article( 2, 'Blast injures 15', '15 people were injured in the blast.', 'en', 'b' );
		$c = Conflicts::numeric( array( $a, $b ) );
		$this->assertSame( 'injured', $c[0]['metric'] );
		$this->assertSame( array( '12', '15' ), array_column( $c[0]['values'], 'value' ) );
	}

	public function test_french_casualty_numbers_conflict(): void {
		$a = self::article( 1, 'Explosion à Lyon', 'Trois personnes blessées dans l’explosion.', 'fr', 'a' );
		$b = self::article( 2, 'Explosion à Lyon', 'Cinq personnes blessées dans l’explosion.', 'fr', 'b' );
		$this->assertCount( 1, Conflicts::numeric( array( $a, $b ) ) );
	}

	public function test_english_negation_and_hedging(): void {
		$a = self::article( 1, 'Minister resigns', 'The minister has confirmed that she will resign from the cabinet this week.', 'en', 'a' );
		$b = self::article( 2, 'Minister resigns', 'The minister has not confirmed that she will resign from the cabinet this week.', 'en', 'b' );
		$found = Conflicts::wording( array( $a, $b ) );
		$this->assertSame( 'negation', $found[0]['kind'] );
		$c = self::article( 3, 'Minister resigns', 'The minister has allegedly confirmed that she will resign from the cabinet this week.', 'en', 'c' );
		$this->assertSame( 'uncertainty', Conflicts::wording( array( $a, $c ) )[0]['kind'] );
	}

	public function test_unknown_language_still_works(): void {
		$units = Text::sentence_units( 'Dies ist der erste Satz. Dies ist der zweite.', 'xx' );
		$this->assertCount( 2, $units );
		$this->assertNotEmpty( Stemmer::words( 'Wiadomości z Warszawy dzisiaj', 'pl' ) );
	}

	public function test_prompt_is_english_with_target_language(): void {
		$this->assertStringContainsString( 'in French', Checker::system( 'French' ) );
		$this->assertStringContainsString( 'whatever language the sources use', Checker::system( 'French' ) );
		$this->assertStringContainsString( 'language of the reports', Checker::system() );
		$this->assertStringContainsString( 'never translated', Checker::SYSTEM );
	}

	public function test_quotes_in_other_scripts_are_found(): void {
		$source = array( 'title' => 'Пожар в Москве', 'text' => 'В центре Москвы горит склад. «Пожарные уже работают на месте», сообщили в МЧС.' );
		$this->assertTrue( Checker::quote_found( 'Пожарные уже работают на месте', $source ) );
		$source = array( 'title' => '東京で地震', 'text' => '東京で強い地震がありました。「けが人はいません」と当局は発表した。' );
		$this->assertTrue( Checker::quote_found( 'けが人はいません', $source ) );
	}

	public function test_target_language_names_and_sanitizing(): void {
		$this->assertSame( 'French', Target::name( 'fr_CA' ) );
		$this->assertSame( 'fr', Target::sanitize( 'FR' ) );
		$this->assertSame( '', Target::sanitize( 'klingon' ) );
		$this->assertSame( '', Target::sanitize( '' ) );
	}

	public function test_anthropic_sends_workspace_header_only_when_set(): void {
		$this->assertArrayNotHasKey( 'anthropic-workspace-id', Anthropic::build_headers( 'k' ) );
		$this->assertArrayNotHasKey( 'anthropic-workspace-id', Anthropic::build_headers( 'k', '  ' ) );
		$this->assertSame( 'wrkspc_01', Anthropic::build_headers( 'k', ' wrkspc_01 ' )['anthropic-workspace-id'] );
		$this->assertSame( 'k', Anthropic::build_headers( 'k' )['x-api-key'] );
	}
}
