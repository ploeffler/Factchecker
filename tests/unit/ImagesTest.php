<?php
use Factchecker\Fetch\FullText;
use Factchecker\Publish\Image\Badge;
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

	public function test_builtin_images_ship_with_the_plugin(): void {
		$this->assertSame( array( 'mosaic', 'network', 'converge' ), array_keys( Images::builtins() ) );
		foreach ( array_keys( Images::builtins() ) as $slug ) {
			$file = dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/assets/default-images/' . $slug . '.jpg';
			$this->assertFileExists( $file );
			$this->assertSame( array( 1600, 900 ), array_slice( getimagesize( $file ), 0, 2 ) );
		}
	}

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
		$this->assertStringStartsWith( 'AI-generated image:', Images::alt( 'Sturm in Wien', '', 'ai' ) );
		$this->assertStringContainsString( 'not a real photo', Images::caption( 'ai', '' ) );
		$this->assertStringContainsString( 'orf.at', Images::caption( 'source', 'orf.at' ) );
		$this->assertSame( 'Sturm in Wien', Images::alt( 'Sturm in Wien', '', 'source' ) );
		$this->assertSame( '', Images::caption( 'default', '' ) );
	}

	public function test_ai_prompt_uses_only_the_scene_and_a_generic_place(): void {
		$prompt = Images::ai_prompt( 'Empty railway platform at dusk, rain on the tracks', 'Potsdam' );
		$this->assertStringContainsString( 'Photorealistic', $prompt );
		$this->assertStringContainsString( 'Empty railway platform at dusk', $prompt );
		$this->assertStringContainsString( 'typical surroundings of Potsdam', $prompt );
		$this->assertStringContainsString( 'without recognisable landmarks', $prompt );
		$this->assertStringContainsString( 'without any person', $prompt );
		$this->assertStringNotContainsString( 'Melania', Images::ai_prompt( 'Quiet street', '' ) );
		$this->assertStringNotContainsString( 'Setting:', Images::ai_prompt( 'Quiet street', '' ) );
		$this->assertStringNotContainsString( '<b>', Images::ai_prompt( 'A <b>bridge</b>', '' ) );
	}

	public function test_sensitive_topics_get_no_ai_image(): void {
		$this->assertTrue( Images::topic_suitable( 'Bahn rechnet mit Reparaturen an der Strecke', 'Railway tracks in an autumn landscape', true ) );
		$this->assertFalse( Images::topic_suitable( 'Bahn rechnet mit Reparaturen', 'Railway tracks', false ), 'the model says no' );
		$this->assertFalse( Images::topic_suitable( 'Bahn rechnet mit Reparaturen', '', true ), 'no scene' );
		$this->assertFalse( Images::topic_suitable( 'Zwei Tote nach ICE-Unfall', 'Railway tracks', true ), 'victims' );
		$this->assertFalse( Images::topic_suitable( 'Prozess gegen Ex-Minister beginnt', 'Courthouse facade', true ), 'trial' );
		$this->assertFalse( Images::topic_suitable( 'Neue Fahrpläne', 'A woman waiting at a platform', true ), 'persons in the scene' );
	}

	public function test_ai_mark_is_drawn_into_the_image(): void {
		if ( ! Badge::available() ) {
			$this->markTestSkipped( 'GD is not installed.' );
		}
		$file = tempnam( sys_get_temp_dir(), 'fcb' );
		$img  = imagecreatetruecolor( 1024, 640 );
		imagefill( $img, 0, 0, imagecolorallocate( $img, 240, 240, 240 ) );
		imagepng( $img, $file );
		imagedestroy( $img );
		$this->assertTrue( Badge::apply( $file, 'KI' ) );
		$out  = imagecreatefrompng( $file );
		$size = Badge::size( 1024 );
		$m    = Badge::margin( 1024 );
		$this->assertGreaterThanOrEqual( 150, $size );
		$this->assertLessThanOrEqual( 0.2 * 1024, $size );
		$dark = imagecolorsforindex( $out, imagecolorat( $out, $m + 10, $m + 10 ) );
		$this->assertLessThan( 120, $dark['red'], 'dark field in the top left corner' );
		$far = imagecolorsforindex( $out, imagecolorat( $out, 900, 600 ) );
		$this->assertSame( 240, $far['red'], 'the rest stays untouched' );
		$white = 0;
		for ( $x = $m + (int) ( $size * 0.55 ); $x < $m + $size; $x++ ) {
			for ( $y = $m + 10; $y < $m + (int) ( $size * 0.45 ); $y++ ) {
				$c      = imagecolorsforindex( $out, imagecolorat( $out, $x, $y ) );
				$white += $c['red'] > 230 && $c['green'] > 230 ? 1 : 0;
			}
		}
		$this->assertGreaterThan( 40, $white, 'the letters are readable (white strokes)' );
		imagedestroy( $out );
		unlink( $file );
	}

	public function test_mark_text_follows_the_language(): void {
		$this->assertSame( 'KI', Badge::label( 'de' ) );
		$this->assertSame( 'KI', Badge::label( 'de_AT' ) );
		$this->assertSame( 'AI', Badge::label( 'en' ) );
		$this->assertSame( 'AI', Badge::label( 'fr' ) );
	}

	public function test_check_asks_for_scene_and_place(): void {
		$schema = \Factchecker\Check\Checker::schema();
		foreach ( array( 'place', 'image_scene', 'image_ok' ) as $field ) {
			$this->assertArrayHasKey( $field, $schema['properties'] );
			$this->assertContains( $field, $schema['required'] );
		}
		$this->assertStringContainsString( 'no people, no names', \Factchecker\Check\Checker::system() );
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

	public function test_harmless_words_do_not_block_ai_images(): void {
		foreach ( array( 'Heart attack risk falls with new drug', 'Cyber attack on prices debated', 'Dead end for talks on rail fares', 'Clinical trial of new vaccine starts', 'Prozess der Digitalisierung kommt voran', 'Some kind of progress in talks' ) as $title ) {
			$this->assertTrue( Images::topic_suitable( $title, 'Railway tracks in an autumn landscape', true ), $title );
		}
	}

	public function test_violent_topics_still_block_ai_images(): void {
		foreach ( array( 'Knife attack at station', 'Terror attack in capital', 'Armed attacks on civilians continue', 'Murder trial begins', 'Strafprozess gegen Ex-Minister', 'Prozess gegen Ex-Minister beginnt', 'Opfer nach Anschlag' ) as $title ) {
			$this->assertFalse( Images::topic_suitable( $title, 'Railway tracks', true ), $title );
		}
	}

	public function test_default_image_is_set_before_the_slow_steps_and_the_try_is_noted_after_them(): void {
		$m    = new ReflectionMethod( Images::class, 'ensure' );
		$code = implode( '', array_slice( file( $m->getFileName() ), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1 ) );
		$default = strpos( $code, 'set_post_thumbnail( $post_id, $default )' );
		$this->assertNotFalse( $default );
		$this->assertLessThan( strpos( $code, 'self::generate(' ), $default, 'default image first, then the AI call' );
		$this->assertLessThan( strpos( $code, 'self::download(' ), $default, 'default image first, then the source download' );
		$this->assertGreaterThan( strpos( $code, 'self::generate(' ), strpos( $code, "'_fc_image_tried', time()" ), 'the try is noted after the AI call' );
		$this->assertGreaterThan( strpos( $code, 'self::download(' ), strpos( $code, "'_fc_image_tried', time()" ), 'the try is noted after the download' );
	}
}
