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

	public function test_the_focus_image_comes_after_the_ai_image_and_before_the_default(): void {
		$all = array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true );
		$this->assertSame( array( 'source', 'commons', 'ai', 'focus' ), Images::order( 'source_ai', $all ) );
		$this->assertSame( array( 'source', 'ai', 'commons', 'focus' ), Images::order( 'ai_first', $all ) );
		$this->assertSame( array( 'focus' ), Images::order( 'source_ai', array( 'focus' => true ) ), 'the topic image is a stage of its own' );
		$this->assertSame( 'focus', Images::plan( 'source_ai', false, false, true, false, false, true ), 'instead of the default image' );
		$this->assertSame( 'default', Images::plan( 'source_ai', false, false, true, false, false, false ) );
		$this->assertSame( 'focus', Images::plan( 'source_ai', false, false, false, false, false, true ), 'the topic image needs no default image' );
		$this->assertSame( 'none', Images::plan( 'source_ai', false, false, false, false, false, false ) );
		$this->assertSame( array( 'source' ), Images::order( 'source', $all ), 'the preset "source only" leaves the focus stage out' );
	}

	public function test_a_sensitive_topic_never_runs_the_focus_stage(): void {
		$this->assertSame( array(), Images::order( 'source_ai', array( 'commons' => true, 'ai' => true, 'focus' => true ), true ) );
		$this->assertSame( array( 'source' ), Images::order( 'source_ai', array( 'source' => true, 'focus' => true ), true ) );
		$this->assertSame( 'default', Images::plan( 'source_ai', false, false, true, false, true, true ) );
		$this->assertSame( 'source', Images::plan( 'source_ai', true, false, true, false, true, true ) );
	}
}
