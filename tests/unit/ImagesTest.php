<?php
use Factchecker\Fetch\FullText;
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $id, $key = '', $single = false ) {
		return $GLOBALS['fc_test_meta'][ $id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		return ! empty( $GLOBALS['fc_test_admin'] );
	}
}

final class ImagesTest extends TestCase {

	public function test_plan_prefers_source_then_ai_then_default(): void {
		$this->assertSame( 'ai', Images::plan( 'ai_first', true, true, true ) );
		$this->assertSame( 'source', Images::plan( 'ai_first', true, false, true ) );
		$this->assertSame( 'source', Images::plan( 'source_ai', true, true, true ) );
		$this->assertSame( 'ai', Images::plan( 'source_ai', false, true, true ) );
		$this->assertSame( 'default', Images::plan( 'source_ai', false, false, true ) );
		$this->assertSame( 'none', Images::plan( 'source_ai', false, false, false ) );
		$this->assertSame( 'default', Images::plan( 'source', false, true, true ), 'no AI in mode source' );
		$this->assertSame( 'none', Images::plan( 'off', true, true, true ) );
	}

	public function test_pick_uses_secured_https_images_of_allowed_sources(): void {
		$articles = array(
			array( 'image_url' => 'http://a.example/x.jpg', 'publisher' => 'a', 'source_id' => 1, 'url' => 'https://a.example/1' ),
			array( 'image_url' => 'https://b.example/x.jpg', 'publisher' => 'b', 'source_id' => 2, 'url' => 'https://b.example/1' ),
			array( 'image_url' => 'https://c.example/x.jpg', 'publisher' => 'c', 'source_id' => 3, 'url' => 'https://c.example/1', 'secured' => true ),
			array( 'image_url' => 'https://d.example/x.jpg', 'publisher' => 'd', 'source_id' => 4, 'url' => 'https://d.example/1', 'secured' => true ),
		);
		$all = static fn( int $id ): bool => true;
		$this->assertSame( 'c', Images::pick( $articles, $all )['publisher'] );
		$not_c = static fn( int $id ): bool => 3 !== $id;
		$this->assertSame( 'd', Images::pick( $articles, $not_c )['publisher'] );
		$this->assertNull( Images::pick( array( $articles[0] ), $all ), 'plain http is rejected' );
		$this->assertNull( Images::pick( array(), $all ) );
	}

	public function test_ai_images_are_marked_everywhere(): void {
		$this->assertStringStartsWith( 'AI-generated illustration:', Images::alt( 'Sturm in Wien', '', 'ai' ) );
		$this->assertStringContainsString( 'not a photo', Images::caption( 'ai', '' ) );
		$this->assertStringContainsString( 'orf.at', Images::caption( 'source', 'orf.at' ) );
		$this->assertSame( 'Sturm in Wien', Images::alt( 'Sturm in Wien', '', 'source' ) );
		$this->assertSame( '', Images::caption( 'default', '' ) );
	}

	public function test_ai_prompt_forbids_real_people_and_events(): void {
		$prompt = Images::ai_prompt( 'Sturm trifft <b>Wien</b>', 'Wetter' );
		$this->assertStringContainsString( 'Photorealistic', $prompt );
		$this->assertStringContainsString( 'no identifiable real people', $prompt );
		$this->assertStringNotContainsString( '<b>', $prompt );
	}

	public function test_open_graph_image_is_read_and_made_absolute(): void {
		$html = '<head><meta property="og:image" content="/img/a.jpg?x=1&amp;y=2"></head>';
		$this->assertSame( 'https://example.com/img/a.jpg?x=1&y=2', FullText::image( $html, 'https://example.com/news/1' ) );
		$this->assertSame( 'https://cdn.example.com/b.jpg', FullText::image( '<meta content="https://cdn.example.com/b.jpg" property="og:image">', 'https://example.com/' ) );
		$this->assertSame( '', FullText::image( '<head></head>', 'https://example.com/' ) );
	}

	public function test_stored_caption_of_our_images_is_hidden_on_the_site_only(): void {
		$GLOBALS['fc_test_meta'] = array( 7 => array( '_fc_image' => 'ai' ) );
		$GLOBALS['fc_test_admin'] = false;
		$this->assertSame( '', Images::hide_stored_caption( 'AI-generated illustration, not a photo of the event.', 7 ), 'the credit is printed once, by credit()' );
		$this->assertSame( 'Foto: Max', Images::hide_stored_caption( 'Foto: Max', 8 ), 'foreign images keep their caption' );
		$GLOBALS['fc_test_admin'] = true;
		$this->assertSame( 'x', Images::hide_stored_caption( 'x', 7 ), 'media library keeps it' );
		unset( $GLOBALS['fc_test_meta'], $GLOBALS['fc_test_admin'] );
	}
}
