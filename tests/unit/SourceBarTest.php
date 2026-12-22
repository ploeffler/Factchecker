<?php
use Factchecker\Publish\Image\Badge;
use PHPUnit\Framework\TestCase;

final class SourceBarTest extends TestCase {

	public function test_source_bar_adds_a_dark_strip_at_the_bottom(): void {
		if ( ! Badge::available() ) {
			$this->markTestSkipped( 'GD not available.' );
		}
		$file = tempnam( sys_get_temp_dir(), 'fcbar' ) . '.png';
		$img  = imagecreatetruecolor( 1600, 900 );
		imagefilledrectangle( $img, 0, 0, 1599, 899, imagecolorallocate( $img, 200, 220, 240 ) );
		imagepng( $img, $file );
		imagedestroy( $img );
		$this->assertTrue( Badge::source_bar( $file, 'Bundesregierung' ) );
		$out = imagecreatefrompng( $file );
		$this->assertSame( array( 1600, 900 ), array( imagesx( $out ), imagesy( $out ) ) );
		$top = imagecolorsforindex( $out, imagecolorat( $out, 800, 100 ) );
		$bottom = imagecolorsforindex( $out, imagecolorat( $out, 5, 895 ) );
		$this->assertSame( 200, $top['red'], 'picture above the bar stays' );
		$this->assertLessThan( 60, $bottom['red'], 'bar is dark' );
		imagedestroy( $out );
		unlink( $file );
	}
}
