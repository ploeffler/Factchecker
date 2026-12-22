<?php

namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\AI\Provider;
use Factchecker\Check\Checker;
use Factchecker\Publish\Image\Briefing;
use PHPUnit\Framework\TestCase;

/**
 * Catch-up picture briefing for posts from before the briefing (#268): one
 * small call from headline and summary, the rules of the check, the cost
 * preview and the detection of checks without a briefing.
 */
final class FakeBriefing implements Provider {
	/** @var array<int,mixed> */
	public array $answers;
	public int $calls = 0;
	public string $system = '';
	public string $user   = '';

	public function __construct( array $answers ) {
		$this->answers = $answers;
	}

	public static function id(): string {
		return 'fake';
	}

	public static function label(): string {
		return 'Fake';
	}

	public static function fields(): array {
		return array();
	}

	public function complete( string $system, string $user, array $schema ): array {
		++$this->calls;
		$this->system = $system;
		$this->user   = $user;
		$answer       = array_shift( $this->answers );
		if ( $answer instanceof \Throwable ) {
			throw $answer;
		}
		return $answer;
	}

	public function test(): string {
		return 'ok';
	}
}

final class BriefingTest extends TestCase {

	/**
	 * A complete answer as the model returns it.
	 *
	 * @param array<string,mixed> $overrides Fields to change.
	 * @return array<string,mixed>
	 */
	private static function answer( array $overrides = array() ): array {
		return $overrides + array(
			'place'             => 'Washington',
			'image_kind'        => 'institution',
			'image_query'       => array( 'United States Capitol', 'Kapitol Washington' ),
			'image_sensitivity' => 'none',
			'image_scene'       => 'neoclassical government building with white columns and a dome, empty lawn, soft morning light',
			'image_ok'          => true,
		);
	}

	public function test_prompt_carries_headline_and_summary_only(): void {
		$prompt = Briefing::prompt( 'US-Haushaltsstreit', 'Beide Seiten blockieren sich.' );
		$this->assertStringContainsString( 'Headline: US-Haushaltsstreit', $prompt );
		$this->assertStringContainsString( 'Summary: Beide Seiten blockieren sich.', $prompt );

		$without = Briefing::prompt( 'US-Haushaltsstreit', '  ' );
		$this->assertStringNotContainsString( 'Summary:', $without );
	}

	public function test_schema_is_the_briefing_of_the_check(): void {
		$schema = Briefing::schema();
		$check  = Checker::schema();
		$this->assertSame( Briefing::FIELDS, $schema['required'] );
		foreach ( Briefing::FIELDS as $field ) {
			$this->assertSame( $check['properties'][ $field ], $schema['properties'][ $field ], $field );
		}
		$this->assertSame( Checker::IMAGE_KINDS, $schema['properties']['image_kind']['enum'] );
		$this->assertSame( Checker::IMAGE_SENSITIVITIES, $schema['properties']['image_sensitivity']['enum'] );
	}

	public function test_one_call_fills_the_briefing_with_the_rules_of_the_check(): void {
		$fake     = new FakeBriefing( array( self::answer() ) );
		$briefing = Briefing::ask( $fake, 'US-Haushaltsstreit', 'Beide Seiten blockieren sich.' );

		$this->assertSame( 1, $fake->calls, 'one small call per post' );
		$this->assertSame( self::answer(), $briefing );
		$this->assertStringContainsString( 'Violence covers every violent topic', $fake->system, 'the rules of the check are reused' );
		$this->assertStringContainsString( 'image_query', $fake->system );
		$this->assertStringContainsString( 'Headline: US-Haushaltsstreit', $fake->user );
	}

	public function test_violence_keeps_the_place_and_drops_the_scene(): void {
		$fake     = new FakeBriefing(
			array(
				self::answer(
					array(
						'place'             => 'Gaza',
						'image_kind'        => 'place',
						'image_query'       => array( 'Gaza City' ),
						'image_sensitivity' => 'violence',
						'image_scene'       => 'smoke over destroyed buildings, bomb crater, rescue workers and police',
						'image_ok'          => true,
					)
				),
			)
		);
		$briefing = Briefing::ask( $fake, 'Luftangriff auf Gaza: Dutzende Tote', '' );

		$this->assertSame( 'violence', $briefing['image_sensitivity'] );
		$this->assertSame( array( 'Gaza City' ), $briefing['image_query'], 'the place stays searchable' );
		$this->assertSame( '', $briefing['image_scene'], 'the event itself is never described' );
		$this->assertFalse( $briefing['image_ok'] );
	}

	public function test_kind_none_leaves_neither_search_terms_nor_scene(): void {
		$fake     = new FakeBriefing(
			array(
				self::answer(
					array(
						'image_kind'  => 'none',
						'image_query' => array( 'Ukraine front line' ),
						'image_scene' => 'trench line and smoke on the horizon',
					)
				),
			)
		);
		$briefing = Briefing::ask( $fake, 'Krieg in der Ukraine', '' );

		$this->assertSame( 'none', $briefing['image_kind'] );
		$this->assertSame( array(), $briefing['image_query'] );
		$this->assertSame( '', $briefing['image_scene'] );
		$this->assertFalse( $briefing['image_ok'] );
	}

	public function test_search_terms_are_cleaned_deduplicated_and_limited_to_three(): void {
		$fake     = new FakeBriefing(
			array(
				self::answer(
					array( 'image_query' => array( 'Rathaus Graz', 'Rathaus Graz', '<b>Graz</b> Hauptplatz', 'Steiermark', 'Österreich', 'extra term' ) )
				),
			)
		);
		$briefing = Briefing::ask( $fake, 'Rathaus Graz', '' );

		$this->assertSame( array( 'Rathaus Graz', 'Graz Hauptplatz', 'Steiermark' ), $briefing['image_query'] );
	}

	public function test_an_answer_without_a_kind_is_a_failure(): void {
		$fake = new FakeBriefing( array( array( 'image_scene' => 'empty square in daylight', 'image_ok' => true ) ) );
		try {
			Briefing::ask( $fake, 'Ruhige Stadtansicht', '' );
			$this->fail( 'a briefing without a kind must not be stored' );
		} catch ( AiException $e ) {
			$this->assertSame( 1, $fake->calls );
			$this->assertStringContainsString( 'kind', $e->getMessage() );
		}
	}

	public function test_an_unreachable_model_stops_the_call(): void {
		$fake = new FakeBriefing( array( new AiException( 'Verbindung abgelehnt' ) ) );
		$this->expectException( AiException::class );
		$this->expectExceptionMessage( 'Verbindung abgelehnt' );
		Briefing::ask( $fake, 'Ruhige Stadtansicht', '' );
	}

	public function test_checks_from_before_the_briefing_are_recognised(): void {
		$this->assertTrue( Briefing::missing( array( 'summary' => 'Die Züge fahren dichter.', 'image_scene' => 'Empty railway platform' ) ), 'no kind at all' );
		$this->assertTrue( Briefing::missing( array( 'image_kind' => '' ) ), 'empty kind' );
		$this->assertTrue( Briefing::missing( array() ) );
		$this->assertFalse( Briefing::missing( array( 'image_kind' => 'place' ) ) );
		$this->assertFalse( Briefing::missing( array( 'image_kind' => 'none' ) ), 'no picture is a briefing too' );
	}

	public function test_merged_briefing_keeps_the_details_and_the_place_of_the_check(): void {
		$details  = array(
			'summary'      => 'Beide Seiten blockieren sich.',
			'place'        => 'Washington',
			'image_scene'  => '',
			'image_ok'     => false,
		);
		$briefing = Briefing::parse( self::answer( array( 'place' => 'Gaza' ) ) );
		$merged   = Briefing::merged( $details, $briefing );

		$this->assertSame( 'Beide Seiten blockieren sich.', $merged['summary'], 'nothing else of the check changes' );
		$this->assertSame( 'Washington', $merged['place'], 'the place of the check stays' );
		$this->assertSame( 'institution', $merged['image_kind'] );
		$this->assertSame( array( 'United States Capitol', 'Kapitol Washington' ), $merged['image_query'] );
		$this->assertSame( 'none', $merged['image_sensitivity'] );
		$this->assertTrue( $merged['image_ok'] );

		$empty = Briefing::merged( array( 'summary' => 'Text', 'place' => '' ), $briefing );
		$this->assertSame( 'Gaza', $empty['place'], 'an empty place is filled' );
	}

	public function test_estimate_counts_one_call_per_post(): void {
		$est = Briefing::estimate( 'claude-sonnet-5', array( 200, 400 ) );
		$this->assertSame( 2, $est['posts'] );
		$this->assertGreaterThan( 0, $est['input'] );
		$this->assertSame( 2 * Briefing::OUTPUT_TOKENS, $est['output'] );
		$this->assertGreaterThan( 0.0, $est['usd'] );

		$this->assertNull( Briefing::estimate( '', array( 200 ) )['usd'], 'an unknown model has no price' );
		$this->assertNull( Briefing::estimate( 'unbekannt', array( 200 ) )['usd'] );
		$this->assertSame( 0, Briefing::estimate( 'claude-sonnet-5', array() )['posts'] );
	}
}
