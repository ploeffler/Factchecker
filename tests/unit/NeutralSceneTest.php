<?php
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

final class NeutralSceneTest extends TestCase {

	public function test_violence_with_place_gets_a_neutral_place_picture(): void {
		$n = Images::neutral_scene( array( 'image_sensitivity' => 'violence', 'image_scene' => '', 'place' => 'Kyiv' ) );
		$this->assertTrue( $n['place'] );
		$this->assertStringContainsString( 'Kyiv', $n['scene'] );
		$this->assertTrue( Images::topic_suitable( 'Raketen auf Kiew', $n['scene'], false, 'violence', 'place', $n['place'] ) );
	}

	public function test_violence_without_place_stays_blocked(): void {
		$n = Images::neutral_scene( array( 'image_sensitivity' => 'violence', 'image_scene' => '', 'place' => '' ) );
		$this->assertSame( '', $n['scene'] );
		$this->assertFalse( Images::topic_suitable( 'Raketen auf Kiew', $n['scene'], false, 'violence', '', $n['place'] ) );
	}

	public function test_victims_and_minors_stay_blocked_with_place_picture(): void {
		$n = Images::neutral_scene( array( 'image_sensitivity' => 'violence', 'place' => 'Kyiv' ) );
		$this->assertFalse( Images::topic_suitable( 'Zwei Tote nach Raketenangriff auf Kiew', $n['scene'], false, 'violence', '', true ) );
		$this->assertFalse( Images::topic_suitable( 'Kinder nach Angriff in Kiew in Sicherheit', $n['scene'], false, 'violence', '', true ) );
		$this->assertFalse( Images::topic_suitable( 'Polizei sucht Diebe in Kiew', $n['scene'], true, 'none', '', true ) );
	}

	public function test_people_topic_gets_no_derived_scene(): void {
		$n = Images::neutral_scene( array( 'image_sensitivity' => 'people', 'image_scene' => '', 'place' => 'Wien' ) );
		$this->assertSame( '', $n['scene'] );
	}

	public function test_harmless_admin_news_without_scene_gets_a_neutral_scene(): void {
		$n = Images::neutral_scene( array( 'image_sensitivity' => 'none', 'image_kind' => 'none', 'image_scene' => '', 'place' => '' ) );
		$this->assertFalse( $n['place'] );
		$this->assertTrue( Images::topic_suitable( 'EBA startet Konsultation zu Eigenmitteln', $n['scene'], false, 'none', 'none' ) );
	}
}
