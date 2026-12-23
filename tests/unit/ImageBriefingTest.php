<?php

namespace Factchecker\Tests;

use Factchecker\Check\Checker;
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

/**
 * Picture briefing of the check (#246, part A of #228): kind, search terms and
 * sensitivity, plus the rule that violence only ever gets a neutral place.
 */
final class ImageBriefingTest extends TestCase {

	/**
	 * A complete answer as the model returns it.
	 *
	 * @param array<string,mixed> $overrides Fields to change.
	 * @return array<string,mixed>
	 */
	private static function answer( array $overrides = array() ): array {
		return $overrides + array(
			'title'             => 'US-Haushaltsstreit zwischen Weißem Haus und Kongress',
			'headline_long'     => 'Weißes Haus und Kongress streiten über den Haushalt.',
			'summary'           => 'Beide Seiten blockieren sich seit Wochen.',
			'claims'            => array(),
			'place'             => 'Washington',
			'image_kind'        => 'institution',
			'image_query'       => array( 'United States Capitol', 'Kapitol Washington', 'Washington D.C. government buildings' ),
			'image_sensitivity' => 'none',
			'image_scene'       => 'neoclassical government building with white columns and a dome, empty lawn, soft morning light',
			'image_ok'          => true,
		);
	}

	public function test_fixed_style_block_is_used_unchanged(): void {
		$this->assertStringStartsWith( 'show the place, institution, symbolism or setting', Checker::IMAGE_STYLE );
		$this->assertStringEndsWith( 'never a police vehicle in focus. ', Checker::IMAGE_STYLE );
		$this->assertStringContainsString( Checker::IMAGE_STYLE, Checker::IMAGE_INSTRUCTION, 'the style block is part of the briefing' );
		$this->assertStringContainsString( Checker::IMAGE_STYLE, Checker::system( 'German', 60 ), 'and reaches the model' );
		$this->assertSame( '4fb757b553b480c6974e5fb0416ffad4', md5( Checker::IMAGE_INSTRUCTION ), 'the prompt text of 1.18 with the public person rule' );
	}

	public function test_briefing_names_kind_search_terms_and_sensitivity(): void {
		$briefing = Checker::verify( self::answer(), array() );
		$this->assertSame( 'institution', $briefing['image_kind'] );
		$this->assertSame( array( 'United States Capitol', 'Kapitol Washington', 'Washington D.C. government buildings' ), $briefing['image_query'] );
		$this->assertSame( 'none', $briefing['image_sensitivity'] );
		$this->assertSame( 'neoclassical government building with white columns and a dome, empty lawn, soft morning light', $briefing['image_scene'] );
		$this->assertTrue( $briefing['image_ok'] );
	}

	public function test_violence_keeps_the_place_but_never_the_event(): void {
		$cases = array(
			array( 'Luftangriff auf Gaza: Dutzende Tote', 'Gaza', 'Gaza City', 'smoke over destroyed buildings, bomb crater, rescue workers and police' ),
			array( 'Messerangriff in Wien: ein Toter', 'Wien', 'Wien', 'police cordon around a crime scene, blood on the pavement, shocked onlookers' ),
		);
		foreach ( $cases as [ $title, $place, $query, $scene ] ) {
			$briefing = Checker::verify(
				self::answer(
					array(
						'title'             => $title,
						'place'             => $place,
						'image_kind'        => 'place',
						'image_query'       => array( $query ),
						'image_sensitivity' => 'violence',
						'image_scene'       => $scene,
						'image_ok'          => true,
					)
				),
				array()
			);
			$this->assertSame( 'violence', $briefing['image_sensitivity'], $title );
			$this->assertSame( 'place', $briefing['image_kind'], $title );
			$this->assertSame( array( $query ), $briefing['image_query'], $title . ': the place stays searchable' );
			$this->assertSame( '', $briefing['image_scene'], $title . ': the event itself is never described' );
			$this->assertFalse( $briefing['image_ok'], $title );
			$this->assertFalse( Images::topic_suitable( $title, $briefing['image_scene'], $briefing['image_ok'], $briefing['image_sensitivity'] ), $title );
			$this->assertSame( 'default', Images::plan( 'ai_first', false, false, true ), $title . ': standard image' );
		}
	}

	public function test_violence_blocks_an_ai_image_even_when_the_answer_allows_one(): void {
		$this->assertFalse( Images::topic_suitable( 'Ruhige Stadtansicht', 'Empty square in daylight', true, 'violence' ) );
		$this->assertTrue( Images::topic_suitable( 'Ruhige Stadtansicht', 'Empty square in daylight', true, 'none' ) );
	}

	public function test_person_topics_get_the_standard_image(): void {
		$briefing = Checker::verify(
			self::answer(
				array(
					'title'             => 'Personalie im Kanzleramt sorgt für Debatten',
					'image_kind'        => 'institution',
					'image_query'       => array( 'Bundeskanzleramt Berlin' ),
					'image_sensitivity' => 'people',
					'image_scene'       => 'government building exterior',
					'image_ok'          => false,
				)
			),
			array()
		);
		$this->assertSame( 'people', $briefing['image_sensitivity'] );
		$this->assertSame( array( 'Bundeskanzleramt Berlin' ), $briefing['image_query'] );
		$this->assertFalse( $briefing['image_ok'], 'the model says no' );
		$this->assertFalse( Images::topic_suitable( 'Personalie im Kanzleramt sorgt für Debatten', $briefing['image_scene'], $briefing['image_ok'], $briefing['image_sensitivity'] ) );
		$this->assertSame( 'default', Images::plan( 'ai_first', false, false, true ) );
	}

	public function test_old_answers_without_a_briefing_stay_valid(): void {
		$briefing = Checker::verify(
			array(
				'title'         => 'Neue Fahrpläne im Regionalverkehr',
				'headline_long' => 'Der Regionalverkehr bekommt neue Fahrpläne.',
				'summary'       => 'Die Züge fahren künftig dichter.',
				'claims'        => array(),
				'place'         => 'Potsdam',
				'image_scene'   => 'Empty railway platform and tracks in daylight',
				'image_ok'      => true,
			),
			array()
		);
		$this->assertSame( '', $briefing['image_kind'] );
		$this->assertSame( array(), $briefing['image_query'] );
		$this->assertSame( 'none', $briefing['image_sensitivity'] );
		$this->assertSame( 'Empty railway platform and tracks in daylight', $briefing['image_scene'] );
		$this->assertTrue( $briefing['image_ok'], 'image_ok stays as it was' );
		$this->assertTrue( Images::topic_suitable( 'Neue Fahrpläne im Regionalverkehr', $briefing['image_scene'], $briefing['image_ok'], $briefing['image_sensitivity'] ) );

		$refused = Checker::verify(
			array(
				'title'       => 'Neue Fahrpläne im Regionalverkehr',
				'claims'      => array(),
				'image_scene' => 'Empty railway platform and tracks in daylight',
				'image_ok'    => false,
			),
			array()
		);
		$this->assertFalse( $refused['image_ok'], 'an old "no" stays a no' );
	}

	public function test_kind_none_leaves_neither_search_terms_nor_scene(): void {
		$briefing = Checker::verify(
			self::answer(
				array(
					'image_kind'        => 'none',
					'image_query'       => array( 'Ukraine front line' ),
					'image_sensitivity' => 'violence',
					'image_scene'       => 'trench line and smoke on the horizon',
					'image_ok'          => true,
				)
			),
			array()
		);
		$this->assertSame( 'none', $briefing['image_kind'] );
		$this->assertSame( array(), $briefing['image_query'] );
		$this->assertSame( '', $briefing['image_scene'] );
		$this->assertFalse( $briefing['image_ok'] );
	}

	public function test_search_terms_are_cleaned_deduplicated_and_limited_to_three(): void {
		$briefing = Checker::verify(
			self::answer(
				array(
					'image_query' => array( 'Rathaus Graz', 'Rathaus Graz', '<b>Graz</b> Hauptplatz', 'Steiermark', 'Österreich', 'extra term' ),
				)
			),
			array()
		);
		$this->assertSame( array( 'Rathaus Graz', 'Graz Hauptplatz', 'Steiermark' ), $briefing['image_query'] );
	}

	public function test_check_asks_for_the_briefing_and_its_rules(): void {
		$schema = Checker::schema();
		foreach ( array( 'image_kind', 'image_query', 'image_sensitivity' ) as $field ) {
			$this->assertArrayHasKey( $field, $schema['properties'] );
			$this->assertContains( $field, $schema['required'] );
		}
		$this->assertSame( array( 'institution', 'place', 'landscape', 'object', 'symbol', 'none' ), $schema['properties']['image_kind']['enum'] );
		$this->assertSame( array( 'none', 'public_office', 'public_spokesperson', 'public_mandate', 'people', 'violence' ), $schema['properties']['image_sensitivity']['enum'] );

		$system = Checker::system();
		foreach ( array( 'image_kind', 'image_query', 'image_sensitivity', 'Violence covers every violent topic', 'knife attack', 'never the scene of the crime', 'only the city' ) as $needle ) {
			$this->assertStringContainsString( $needle, $system );
		}
	}

	public function test_ai_prompt_shows_the_type_and_not_a_likeness(): void {
		$prompt = Images::ai_prompt( 'neoclassical government building with columns and a dome, empty forecourt', 'Washington' );
		$this->assertStringContainsString( 'showing the type of place and never a likeness of a concrete building', $prompt );
		$this->assertStringContainsString( 'neoclassical government building with columns and a dome', $prompt );
	}
}
