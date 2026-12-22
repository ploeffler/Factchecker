<?php
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

final class ImageButtonRulesTest extends TestCase {

	public function test_soft_reasons_can_be_overruled(): void {
		$this->assertTrue( Images::overridable( 'EBA startet Konsultation', 'Railway tracks', 'none' ) );
	}

	public function test_victims_portraits_and_persons_photos_never_can_be_overruled(): void {
		$this->assertFalse( Images::overridable( 'Zwei Tote nach Angriff', 'Street in Kyiv', 'violence' ) );
		$this->assertFalse( Images::overridable( 'Ministerin spricht im Bundestag', 'Parliament facade', 'people' ) );
		$this->assertFalse( Images::overridable( 'Ohne Szene', '', 'none' ) );
	}
}
