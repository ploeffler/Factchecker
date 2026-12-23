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

	public function test_plan_follows_the_fixed_order(): void {
		// Source image (approved rights), then Commons, then AI, the default image last.
		$this->assertSame( 'source', Images::plan( 'source_ai', true, true, true, true ) );
		$this->assertSame( 'commons', Images::plan( 'source_ai', false, true, true, true ) );
		$this->assertSame( 'ai', Images::plan( 'source_ai', false, true, true ) );
		$this->assertSame( 'default', Images::plan( 'source_ai', false, false, true ) );
		$this->assertSame( 'none', Images::plan( 'source_ai', false, false, false ) );
		$this->assertSame( 'source', Images::plan( 'ai_first', true, true, true, true ), 'the old AI-first preset keeps the source image first' );
		$this->assertSame( 'default', Images::plan( 'source', false, true, true, true ), 'mode source has no Commons and no AI' );
		$this->assertSame( 'none', Images::plan( 'off', true, true, true, true ) );
	}

	public function test_sensitive_topics_get_only_an_approved_source_image_or_the_default(): void {
		$this->assertSame( 'source', Images::plan( 'source_ai', true, true, true, true, true ) );
		$this->assertSame( 'default', Images::plan( 'source_ai', false, true, true, true, true ), 'no Commons and no AI image for a sensitive topic' );
		$this->assertSame( 'none', Images::plan( 'source_ai', false, true, false, true, true ) );
		$this->assertTrue( Images::restricted( array( 'image_sensitivity' => 'violence', 'image_ok' => true ) ) );
		$this->assertTrue( Images::restricted( array( 'image_sensitivity' => 'people', 'image_ok' => true ) ) );
		$this->assertTrue( Images::restricted( array( 'image_ok' => false ) ), 'the check ruled an image out' );
		$this->assertFalse( Images::restricted( array( 'image_sensitivity' => 'none', 'image_ok' => true ) ) );
		$this->assertFalse( Images::restricted( array() ), 'old answers without a briefing keep their behaviour' );
	}

	public function test_order_lists_the_stages_that_may_run(): void {
		$all = array(
			'source'  => true,
			'commons' => true,
			'ai'      => true,
		);
		$this->assertSame( array( 'source', 'commons', 'ai' ), Images::order( 'source_ai', $all ) );
		$this->assertSame( array( 'source', 'commons' ), Images::order( 'source_ai', array( 'source' => true, 'commons' => true ) ) );
		$this->assertSame( array( 'source' ), Images::order( 'source_ai', $all, true ) );
		$this->assertSame( array(), Images::order( 'source_ai', array( 'commons' => true, 'ai' => true ), true ) );
		$this->assertSame( array( 'source' ), Images::order( 'source', $all ), 'the preset source leaves Commons and AI out' );
		$this->assertSame( array(), Images::order( 'off', $all ) );
	}

	public function test_stage_checkboxes_replace_the_preset(): void {
		factchecker_test_reset();
		$this->assertSame( Images::presets()['source_ai'], Images::stages(), 'without checkboxes the mode decides' );
		$this->assertSame( Images::presets()['source'], Images::stages( 'source' ) );
		$this->assertSame( Images::presets()['source_ai'], Images::stages( 'unknown mode' ), 'an unknown mode falls back to the stored one' );
		update_option( Images::STAGES_OPTION, array( 'source' => true, 'commons' => false, 'ai' => false ) );
		$this->assertSame( array( 'source' => true, 'commons' => false, 'ai' => false, 'focus' => true ), Images::stages(), 'saved checkboxes without the focus stage keep the preset for it' );
		$this->assertSame( array( 'source' ), Images::order( 'source_ai', array( 'source' => true, 'commons' => true, 'ai' => true ) ) );
		update_option( Images::STAGES_OPTION, array( 'source' => false, 'commons' => false, 'ai' => false, 'focus' => false ) );
		$this->assertSame( array( 'source' => false, 'commons' => false, 'ai' => false, 'focus' => false ), Images::stages(), 'every stage can be switched off' );
		$this->assertSame( 'default', Images::plan( 'source_ai', true, true, true, true ), 'with all stages off the default image is all there is' );
		factchecker_test_reset();
	}

	public function test_source_images_need_approved_image_rights(): void {
		$GLOBALS['fc_test_meta'] = array(
			1 => array( 'fc_image_rights' => 'approved' ),
			2 => array( 'fc_image_rights' => 'blocked' ),
			3 => array(
				'fc_image_rights' => 'approved',
				'fc_no_image'     => '1',
			),
			4 => array(),
		);
		$this->assertSame( 'approved', Images::rights( 1 ) );
		$this->assertSame( 'blocked', Images::rights( 2 ) );
		$this->assertSame( 'blocked', Images::rights( 3 ), 'the old switch still blocks a source' );
		$this->assertSame( 'unknown', Images::rights( 4 ), 'unknown is the default' );
		$this->assertSame( 'unknown', Images::rights( 0 ) );
		$this->assertTrue( Images::source_allowed( 1 ) );
		$this->assertFalse( Images::source_allowed( 2 ) );
		$this->assertFalse( Images::source_allowed( 4 ) );
		$articles = array(
			array( 'image_url' => 'https://a.example/x.jpg', 'publisher' => 'unknown', 'source_id' => 4, 'url' => 'https://a.example/1' ),
			array( 'image_url' => 'https://b.example/x.jpg', 'publisher' => 'approved', 'source_id' => 1, 'url' => 'https://b.example/1' ),
			array( 'image_url' => 'https://c.example/x.jpg', 'publisher' => 'without source', 'source_id' => 0, 'url' => 'https://c.example/1' ),
		);
		$this->assertSame( 'approved', Images::pick( $articles )['publisher'], 'only an approved source delivers an image' );
		$this->assertNull( Images::pick( array( $articles[0], $articles[2] ) ), 'unknown rights and articles without a source are not enough' );
		$GLOBALS['fc_test_meta'] = array();
	}

	public function test_ensure_tries_the_stages_in_their_order(): void {
		$m    = new ReflectionMethod( Images::class, 'ensure' );
		$code = implode( '', array_slice( file( $m->getFileName() ), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1 ) );
		$loop   = strpos( $code, 'foreach ( $order as $stage )' );
		$source = strpos( $code, 'self::download( $source' );
		$commons = strpos( $code, 'Commons::find(' );
		$ai      = strpos( $code, 'self::generate(' );
		$this->assertNotFalse( $loop );
		$this->assertNotFalse( $source );
		$this->assertNotFalse( $commons );
		$this->assertNotFalse( $ai );
		$this->assertLessThan( $source, $loop, 'the order decides, not one fixed plan' );
		$this->assertLessThan( $commons, $source, 'source image before Commons' );
		$this->assertLessThan( $ai, $commons, 'Commons before the AI image' );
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

	public function test_source_images_come_only_from_released_sources(): void {
		$GLOBALS['fc_test_meta'] = array(
			1 => array( 'fc_image_rights' => 'approved' ),
			2 => array( 'fc_image_rights' => 'blocked' ),
			3 => array(),
		);
		$row = static fn( int $id, string $image ): array => array(
			'image_url' => $image,
			'publisher' => 's' . $id,
			'source_id' => $id,
			'url'       => 'https://s' . $id . '.example/1',
		);
		$this->assertSame( 's1', Images::pick( array( $row( 1, 'https://s1.example/2024/05/tracks.jpg' ) ) )['publisher'], 'a released source delivers its image' );
		$this->assertNull( Images::pick( array( $row( 2, 'https://s2.example/2024/05/tracks.jpg' ) ) ), 'a blocked source delivers no source image' );
		$this->assertNull( Images::pick( array( $row( 3, 'https://s3.example/2024/05/tracks.jpg' ) ) ), 'an unknown source delivers no source image' );
		$GLOBALS['fc_test_meta'] = array();
	}

	public function test_logos_and_placeholders_are_no_source_image(): void {
		$all = static fn( int $id ): bool => true;
		$row = static fn( string $image ): array => array(
			'image_url' => $image,
			'publisher' => 'a',
			'source_id' => 1,
			'url'       => 'https://a.example/1',
		);
		foreach ( array( 'https://a.example/logo.png', 'https://a.example/2024/05/Logo-1200x675.png', 'https://a.example/placeholder.jpg', 'https://a.example/img/platzhalter.png', 'https://a.example/assets/site-icon.svg.png', 'https://a.example/no-image.jpg', 'https://a.example/favicon.png' ) as $url ) {
			$this->assertTrue( Images::placeholder( $url ), $url );
			$this->assertNull( Images::pick( array( $row( $url ) ), $all ), $url );
		}
		foreach ( array( 'https://a.example/2024/05/railway-tracks.jpg', 'https://a.example/fotos/logistik-halle.jpg', 'https://a.example/bilder/kathedrale.png?w=1200' ) as $url ) {
			$this->assertFalse( Images::placeholder( $url ), $url );
			$this->assertNotNull( Images::pick( array( $row( $url ) ), $all ), $url );
		}
	}

	public function test_an_image_a_source_uses_twice_is_its_placeholder(): void {
		$all = static fn( int $id ): bool => true;
		$row = static fn( int $id, string $image, string $url ): array => array(
			'image_url' => $image,
			'publisher' => 's' . $id,
			'source_id' => $id,
			'url'       => $url,
		);
		$shared = $row( 1, 'https://a.example/2024/05/social.jpg', 'https://a.example/1' );
		$again  = $row( 1, 'https://a.example/2024/05/social.jpg?w=600', 'https://a.example/2' );
		$photo  = $row( 2, 'https://b.example/2024/05/tracks.jpg', 'https://b.example/1' );
		$this->assertNull( Images::pick( array( $shared, $again ), $all ), 'the same image for two articles of one source is a placeholder' );
		$this->assertSame( 's2', Images::pick( array( $shared, $again, $photo ), $all )['publisher'] );
		$this->assertSame( 's1', Images::pick( array( $shared, $row( 3, 'https://a.example/2024/05/social.jpg', 'https://c.example/1' ) ), $all )['publisher'], 'the same image from two sources is no placeholder' );
	}

	public function test_source_images_need_at_least_1000_pixels(): void {
		$this->assertSame( 1000, Images::MIN_WIDTH );
		$m    = new ReflectionMethod( Images::class, 'download' );
		$code = implode( '', array_slice( file( $m->getFileName() ), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1 ) );
		$this->assertStringContainsString( '$info[0] < self::MIN_WIDTH', $code, 'the download rejects images narrower than the minimum' );
	}
}
