<?php
/**
 * The mark "KI"/"AI" with the plugin's logo in the top left corner of an AI
 * image, drawn into the file (like a broadcaster's logo) so it stays when the
 * picture is shared. Needs the PHP extension GD; without it no AI image is made.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish\Image;

defined( 'ABSPATH' ) || exit;

/**
 * Draws the mark.
 */
final class Badge {

	/**
	 * Share of the image width the mark takes, at least MIN_PX wide.
	 */
	public const SHARE  = 0.17;
	public const MIN_PX = 150;

	/**
	 * Whether the mark can be drawn.
	 */
	public static function available(): bool {
		return function_exists( 'imagecreatefromstring' ) && function_exists( 'imagepng' ) && function_exists( 'imagefilledpolygon' );
	}

	/**
	 * Text of the mark for a language: "KI" for German, else "AI".
	 *
	 * @param string $lang Language code.
	 */
	public static function label( string $lang ): string {
		return 'de' === strtolower( substr( $lang, 0, 2 ) ) ? 'KI' : 'AI';
	}

	/**
	 * Draws the mark into an image file; the result is a PNG.
	 *
	 * @param string $file  Image file (JPEG, PNG, WebP, GIF), replaced.
	 * @param string $label KI or AI.
	 * @return bool Whether the mark is in the file.
	 */
	public static function apply( string $file, string $label ): bool {
		if ( ! self::available() ) {
			return false;
		}
		$raw = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- temporary local file.
		$img = false !== $raw ? @imagecreatefromstring( $raw ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- broken files are rejected.
		if ( ! $img ) {
			return false;
		}
		imagealphablending( $img, true );
		imagesavealpha( $img, true );
		self::draw( $img, $label );
		$ok = imagepng( $img, $file, 6 );
		imagedestroy( $img );
		return $ok;
	}

	/**
	 * Draws a dark bar with the name of the source along the bottom edge (source images from secured sources).
	 *
	 * The text is set in DejaVu Sans (assets/fonts, free licence) with TrueType; without
	 * TrueType support in GD the built-in font is used, limited to Latin-1.
	 *
	 * @param string $file Image file (JPEG, PNG, WebP, GIF), replaced by a PNG.
	 * @param string $text Source name.
	 * @return bool Whether the bar is in the file.
	 */
	public static function source_bar( string $file, string $text ): bool {
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		if ( ! self::available() || '' === $text ) {
			return false;
		}
		$raw = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- temporary local file.
		$img = false !== $raw ? @imagecreatefromstring( $raw ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- broken files are rejected.
		if ( ! $img ) {
			return false;
		}
		$w    = imagesx( $img );
		$h    = imagesy( $img );
		$bar  = max( 20, (int) round( $w * 0.045 ) );
		$text = mb_substr( $text, 0, 120 );
		imagealphablending( $img, true );
		imagefilledrectangle( $img, 0, $h - $bar, $w - 1, $h - 1, imagecolorallocatealpha( $img, 20, 20, 28, 12 ) );
		$white = imagecolorallocate( $img, 255, 255, 255 );
		$font  = dirname( __DIR__, 3 ) . '/assets/fonts/DejaVuSans.ttf';
		$max_w = $w - 2 * self::margin( $w );
		if ( function_exists( 'imagettftext' ) && is_readable( $font ) ) {
			$size = max( 8, $bar * 0.42 );
			$box  = imagettfbbox( $size, 0, $font, $text );
			$tw   = abs( $box[4] - $box[0] );
			while ( $tw > $max_w && $size > 8 ) {
				$size *= 0.9;
				$box   = imagettfbbox( $size, 0, $font, $text );
				$tw    = abs( $box[4] - $box[0] );
			}
			$x = (int) round( ( $w - $tw ) / 2 - min( $box[0], $box[6] ) );

			$ascent  = -$box[7]; // Glyphs above the baseline.
			$descent = $box[1]; // Glyphs below the baseline.
			$y       = (int) round( $h - $bar / 2 - ( $descent - $ascent ) / 2 );
			imagettftext( $img, $size, 0, $x, $y, $white, $font, $text );
		} else {
			// Fallback: built-in font, Latin-1 only.
			$latin = mb_convert_encoding( $text, 'ISO-8859-1', 'UTF-8' );
			$fid   = 5;
			$tw    = max( 1, strlen( $latin ) * imagefontwidth( $fid ) );
			$th    = imagefontheight( $fid );
			$small = imagecreatetruecolor( $tw, $th );
			imagefill( $small, 0, 0, imagecolorallocate( $small, 0, 0, 0 ) );
			imagestring( $small, $fid, 0, 0, $latin, imagecolorallocate( $small, 255, 255, 255 ) );
			$th_out = (int) round( $bar * 0.5 );
			$tw_out = (int) round( $tw * $th_out / $th );
			if ( $tw_out > $max_w ) {
				$tw_out = $max_w;
				$th_out = (int) round( $th * $tw_out / $tw );
			}
			imagecopyresampled( $img, $small, (int) round( ( $w - $tw_out ) / 2 ), (int) round( $h - $bar + ( $bar - $th_out ) / 2 ), 0, 0, $tw_out, $th_out, $tw, $th );
			imagedestroy( $small );
		}
		$ok = imagepng( $img, $file, 6 );
		imagedestroy( $img );
		return $ok;
	}

	/**
	 * Distance of the mark from the top and left edge: a safe zone, because
	 * themes crop the picture (object-fit: cover) in cards and lists, a 16:9
	 * picture in a 4:3 card loses 12.5 % on each side.
	 *
	 * @param int $width Image width in pixels.
	 */
	public static function margin( int $width ): int {
		return max( 8, (int) round( $width * 0.03 ) );
	}

	/**
	 * Size of the mark for an image width.
	 *
	 * @param int $width Image width in pixels.
	 * @return int Width of the mark.
	 */
	public static function size( int $width ): int {
		return min( $width, max( self::MIN_PX, (int) round( $width * self::SHARE ) ) );
	}

	/**
	 * Draws the mark: dark rounded field, logo, letters.
	 *
	 * @param \GdImage $img   Image.
	 * @param string   $label KI or AI.
	 */
	private static function draw( $img, string $label ): void {
		$w    = imagesx( $img );
		$box  = self::size( $w );
		$h    = (int) round( $box * 0.46 );
		$pad  = (int) round( $box * 0.05 );
		$x0   = self::margin( $w );
		$y0   = self::margin( $w );
		$dark = imagecolorallocatealpha( $img, 30, 20, 45, 12 );
		$gold = imagecolorallocate( $img, 233, 185, 73 );
		$lila = imagecolorallocate( $img, 168, 149, 196 );
		$ink  = imagecolorallocate( $img, 45, 30, 62 );
		$whit = imagecolorallocate( $img, 255, 255, 255 );
		imageantialias( $img, true );
		// Field with rounded corners.
		$r = (int) round( $h * 0.22 );
		imagefilledrectangle( $img, $x0 + $r, $y0, $x0 + $box - $r, $y0 + $h, $dark );
		imagefilledrectangle( $img, $x0, $y0 + $r, $x0 + $box, $y0 + $h - $r, $dark );
		foreach ( array( array( $x0 + $r, $y0 + $r ), array( $x0 + $box - $r, $y0 + $r ), array( $x0 + $r, $y0 + $h - $r ), array( $x0 + $box - $r, $y0 + $h - $r ) ) as $c ) {
			imagefilledellipse( $img, $c[0], $c[1], 2 * $r, 2 * $r, $dark );
		}
		// Logo: hexagon, six nodes, centre with check mark.
		$cx    = $x0 + (int) round( $h * 0.55 );
		$cy    = $y0 + (int) round( $h / 2 );
		$rad   = (int) round( $h * 0.40 );
		$nodes = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$a       = deg2rad( -90 + 60 * $i );
			$nodes[] = array( $cx + (int) round( $rad * cos( $a ) ), $cy + (int) round( $rad * sin( $a ) ) );
		}
		imagesetthickness( $img, max( 2, (int) round( $h * 0.045 ) ) );
		for ( $i = 0; $i < 6; $i++ ) {
			$n = $nodes[ ( $i + 1 ) % 6 ];
			imageline( $img, $nodes[ $i ][0], $nodes[ $i ][1], $n[0], $n[1], $lila );
		}
		$dot = max( 4, (int) round( $h * 0.12 ) );
		foreach ( $nodes as $n ) {
			imagefilledellipse( $img, $n[0], $n[1], $dot, $dot, $gold );
		}
		$core = (int) round( $h * 0.34 );
		imagefilledellipse( $img, $cx, $cy, $core, $core, $ink );
		imageellipse( $img, $cx, $cy, $core, $core, $gold );
		imagesetthickness( $img, max( 2, (int) round( $h * 0.05 ) ) );
		$k = $core / 2;
		imageline( $img, (int) round( $cx - $k * 0.5 ), (int) round( $cy + $k * 0.05 ), (int) round( $cx - $k * 0.1 ), (int) round( $cy + $k * 0.45 ), $gold );
		imageline( $img, (int) round( $cx - $k * 0.1 ), (int) round( $cy + $k * 0.45 ), (int) round( $cx + $k * 0.55 ), (int) round( $cy - $k * 0.4 ), $gold );
		// Letters.
		$lx = $x0 + (int) round( $h * 1.12 );
		self::letters( $img, $label, $lx, $y0 + (int) round( $h * 0.2 ), $x0 + $box - $pad - $lx, (int) round( $h * 0.6 ), $whit );
		imagesetthickness( $img, 1 );
	}

	/**
	 * Draws the letters A, I and K as strokes.
	 *
	 * @param \GdImage $img    Image.
	 * @param string   $text   KI or AI.
	 * @param int      $x      Left.
	 * @param int      $y      Top.
	 * @param int      $width  Width available.
	 * @param int      $height Letter height.
	 * @param int      $color  Colour.
	 */
	private static function letters( $img, string $text, int $x, int $y, int $width, int $height, int $color ): void {
		$letters = str_split( $text );
		$cell    = (int) min( $height * 0.78, $width / max( 1, count( $letters ) ) );
		imagesetthickness( $img, max( 3, (int) round( $height * 0.17 ) ) );
		foreach ( $letters as $i => $letter ) {
			$l = $x + $i * (int) round( $cell * 1.12 );
			$r = $l + $cell;
			$m = (int) round( ( $l + $r ) / 2 );
			$b = $y + $height;
			if ( 'A' === $letter ) {
				imageline( $img, $l, $b, $m, $y, $color );
				imageline( $img, $m, $y, $r, $b, $color );
				imageline( $img, (int) round( $l + $cell * 0.22 ), (int) round( $y + $height * 0.66 ), (int) round( $r - $cell * 0.22 ), (int) round( $y + $height * 0.66 ), $color );
			} elseif ( 'I' === $letter ) {
				imageline( $img, $m, $y, $m, $b, $color );
			} elseif ( 'K' === $letter ) {
				imageline( $img, $l, $y, $l, $b, $color );
				imageline( $img, $r, $y, $l, (int) round( $y + $height * 0.58 ), $color );
				imageline( $img, (int) round( $l + $cell * 0.25 ), (int) round( $y + $height * 0.45 ), $r, $b, $color );
			}
		}
	}
}
