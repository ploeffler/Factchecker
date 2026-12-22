<?php
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

final class NeutralSceneTest extends TestCase {

	public function test_violence_with_place_gets_a_neutral_place_picture(): void {
		$n = Images::neutral_scene( array( 'image_sensitivity' => 'violence', 'image_scene' => '', 'place' => 'Kyiv' ), 'Raketen auf Kiew' );
		$this->assertTrue( $n['place'] );
		$this->assertStringContainsString( 'Kyiv', $n['scene'] );
		$this->assertTrue( Images::topic_suitable( 'Raketen auf Kiew', $n['scene'], false, 'violence', 'place', $n['place'] ) );
	}

	public function test_violence_without_place_stays_blocked(): void {
		$n = Images::neutral_scene( array( 'image_sensitivity' => 'violence', 'image_scene' => '', 'place' => '' ), 'Raketen auf Kiew' );
		$this->assertSame( '', $n['scene'] );
		$this->assertFalse( Images::topic_suitable( 'Raketen auf Kiew', $n['scene'], false, 'violence', '', $n['place'] ) );
	}

	public function test_victims_and_dead_stay_blocked_even_with_place_picture(): void {
		$n = Images::neutral_scene( array( 'image_sensitivity' => 'violence', 'place' => 'Kyiv' ), 'Zwei Tote nach Raketenangriff auf Kiew' );
		$this->assertFalse( Images::topic_suitable( 'Zwei Tote nach Raketenangriff auf Kiew', $n['scene'], false, 'violence', '', true ) );
	}

	public function test_minors_without_place_stay_blocked(): void {
		$title = 'Kinder nach Brand in Sicherheit';
		$n     = Images::neutral_scene( array( 'image_sensitivity' => 'violence', 'place' => '' ), $title );
		$this->assertSame( '', $n['scene'] );
		$this->assertFalse( Images::topic_suitable( $title, 'Railway tracks', true, 'none', '', false ) );
	}

	public function test_missing_minor_gets_a_neutral_place_picture(): void {
		$title = '15-Jährige aus Neustrelitz vermisst, Polizei bittet um Hinweise';
		$n     = Images::neutral_scene( array( 'image_sensitivity' => 'people', 'image_scene' => '', 'place' => 'Neustrelitz' ), $title );
		$this->assertTrue( $n['place'] );
		$this->assertStringContainsString( 'Neustrelitz', $n['scene'] );
		$this->assertTrue( Images::person_topic( $title ) );
		$this->assertTrue( Images::topic_suitable( $title, $n['scene'], false, 'people', 'place', $n['place'] ) );
	}

	public function test_missing_minor_without_place_stays_blocked(): void {
		$title = '15-Jährige aus Neustrelitz vermisst';
		$n     = Images::neutral_scene( array( 'image_sensitivity' => 'people', 'place' => '' ), $title );
		$this->assertSame( '', $n['scene'] );
		$this->assertFalse( Images::topic_suitable( $title, $n['scene'], false, 'people', '', false ) );
	}

	public function test_portrait_of_a_person_stays_blocked_with_place(): void {
		$n = Images::neutral_scene( array( 'image_sensitivity' => 'people', 'place' => 'Berlin' ), 'Ministerin spricht im Bundestag' );
		$this->assertSame( '', $n['scene'] );
	}

	public function test_police_alone_is_no_longer_a_block(): void {
		$this->assertFalse( Images::person_topic( 'Polizei bittet um Hinweise' ) );
		$this->assertTrue( Images::topic_suitable( 'Polizei bittet um Hinweise zu einem Unfall', 'Empty street in daylight', true, 'none', 'place', false ) );
	}

	public function test_harmless_admin_news_without_scene_gets_a_neutral_scene(): void {
		$n = Images::neutral_scene( array( 'image_sensitivity' => 'none', 'image_kind' => 'none', 'image_scene' => '', 'place' => '' ), 'EBA startet Konsultation zu Eigenmitteln' );
		$this->assertFalse( $n['place'] );
		$this->assertTrue( Images::topic_suitable( 'EBA startet Konsultation zu Eigenmitteln', $n['scene'], false, 'none', 'none' ) );
	}
}
