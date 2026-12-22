<?php
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

final class ImageOrderTest extends TestCase {

	public function test_commons_first_is_the_default_order(): void {
		$all = array( 'source' => true, 'commons' => true, 'ai' => true );
		$this->assertSame( array( 'source', 'commons', 'ai' ), Images::order( 'source_ai', $all ) );
	}

	public function test_ai_first_puts_the_ai_image_before_commons(): void {
		$all = array( 'source' => true, 'commons' => true, 'ai' => true );
		$this->assertSame( array( 'source', 'ai', 'commons' ), Images::order( 'ai_first', $all ) );
	}

	public function test_ai_first_without_ai_falls_back_to_commons(): void {
		$this->assertSame( array( 'commons' ), Images::order( 'ai_first', array( 'source' => false, 'commons' => true, 'ai' => false ) ) );
	}

	public function test_minimum_relevance_is_set(): void {
		$this->assertSame( 20, \Factchecker\Publish\Image\Commons::MIN_SCORE );
	}
}
