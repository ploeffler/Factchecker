<?php
use Factchecker\Focus\Page;
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

if ( ! class_exists( 'WP_Term' ) ) {
	class WP_Term {
		public $term_id;
		public $name;
		public $slug;

		public function __construct( int $term_id, string $name, string $slug ) {
			$this->term_id = $term_id;
			$this->name    = $name;
			$this->slug    = $slug;
		}
	}
}

if ( ! function_exists( 'get_term_meta' ) ) {
	function get_term_meta( $id, $key = '', $single = false ) {
		return $GLOBALS['fc_test_term_meta'][ $id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'wp_get_object_terms' ) ) {
	function wp_get_object_terms( $id, $taxonomy = '', $args = array() ) {
		$GLOBALS['fc_test_term_args'] = $args;
		return $GLOBALS['fc_test_post_terms'][ $id ] ?? array();
	}
}

if ( ! function_exists( 'get_term_link' ) ) {
	function get_term_link( $term, $taxonomy = '' ) {
		return 'https://site.example/focus/' . $term->slug;
	}
}

final class FocusImageTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_test_term_meta']  = array();
		$GLOBALS['fc_test_post_terms'] = array();
		$GLOBALS['fc_test_term_args']  = array();
	}

	public function test_focus_image_uses_the_first_assigned_topic_with_an_image(): void {
		$GLOBALS['fc_test_post_terms'][42] = array(
			new WP_Term( 7, 'Wahlen', 'wahlen' ),
			new WP_Term( 9, 'Ukraine', 'ukraine' ),
		);
		$GLOBALS['fc_test_term_meta'] = array( 9 => array( 'fc_image_url' => 'https://cdn.example/ukraine.jpg' ) );
		$image                        = Images::focus_image( 42 );
		$this->assertSame( 'https://cdn.example/ukraine.jpg', $image['url'] );
		$this->assertSame( 'Ukraine', $image['term'], 'the name of the topic is the credit' );
		$this->assertSame( 'https://site.example/focus/ukraine', $image['page'] );
		$this->assertSame(
			array(
				'orderby' => 'term_order',
				'order'   => 'ASC',
			),
			$GLOBALS['fc_test_term_args'],
			'the assignment order decides, not the alphabet'
		);
	}

	public function test_focus_image_skips_topics_without_a_usable_address(): void {
		$GLOBALS['fc_test_post_terms'][5] = array(
			new WP_Term( 1, 'ohne Bild', 'ohne-bild' ),
			new WP_Term( 2, 'lokal', 'lokal' ),
			new WP_Term( 3, 'gut', 'gut' ),
		);
		$GLOBALS['fc_test_term_meta'] = array(
			2 => array( 'fc_image_url' => 'http://localhost/bild.jpg' ),
			3 => array( 'fc_image_url' => 'https://cdn.example/gut.jpg' ),
		);
		$this->assertSame( 'gut', Images::focus_image( 5 )['term'] );
		$this->assertNull( Images::focus_image( 6 ), 'a post without a focus topic has no focus image' );
	}

	public function test_focus_page_reads_the_image_in_one_place(): void {
		$term = new WP_Term( 11, 'Ukraine', 'ukraine' );
		$this->assertSame( '', Page::image_url( $term ) );
		$GLOBALS['fc_test_term_meta'] = array( 11 => array( 'fc_image_url' => 'javascript:alert(1)' ) );
		$this->assertSame( '', Page::image_url( $term ), 'no unsafe address' );
		$GLOBALS['fc_test_term_meta'] = array( 11 => array( 'fc_image_url' => 'https://cdn.example/a.jpg' ) );
		$this->assertSame( 'https://cdn.example/a.jpg', Page::image_url( $term ) );
	}

	public function test_settings_saved_before_the_focus_stage_keep_it_on(): void {
		$this->assertTrue( Images::stages()['focus'], 'the preset runs the focus stage' );
		update_option( Images::STAGES_OPTION, array( 'source' => true, 'commons' => true, 'ai' => true ) );
		$this->assertTrue( Images::stages()['focus'], 'old checkboxes without the stage leave the preset in place' );
		update_option( Images::STAGES_OPTION, array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => false ) );
		$this->assertFalse( Images::stages()['focus'], 'the stage can be switched off' );
		$this->assertSame(
			array( 'source', 'commons', 'ai' ),
			Images::order( 'source_ai', array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true ) )
		);
		$this->assertFalse( Images::stages( 'source' )['focus'], 'the preset "source only" has no focus stage' );
	}

	public function test_ensure_sideloads_the_focus_image_and_remembers_its_source(): void {
		$method = new ReflectionMethod( Images::class, 'ensure' );
		$code   = implode( '', array_slice( file( $method->getFileName() ), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 ) );
		$focus  = strpos( $code, "if ( 'focus' === \$stage && \$focus )" );
		$this->assertNotFalse( $focus );
		$this->assertLessThan( $focus, strpos( $code, "if ( 'ai' === \$stage )" ), 'the focus stage comes after the AI image' );
		$this->assertStringContainsString( "self::mark( \$id, 'focus'", $code );
		$this->assertStringContainsString( "'_fc_image_source_url' => esc_url_raw( \$focus['url'] )", $code, 'the address the image came from is remembered' );
		$this->assertStringContainsString( "'focus'   => null !== \$focus", $code, 'the stage runs only when the topic has an image' );
	}

	public function test_focus_images_are_shown_with_their_topic(): void {
		$this->assertStringContainsString( 'Ukraine', Images::caption( 'focus', 'Ukraine' ) );
		$this->assertStringContainsString( 'focus topic', Images::caption( 'focus', 'Ukraine' ) );
		$this->assertSame( 'Image: Ukraine', Images::caption_short( 'focus', 'Ukraine' ) );
		$this->assertSame( 'Ein Titel', Images::alt( 'Ein Titel', '', 'focus' ), 'a focus image is a real picture, not an AI image' );
	}
}
