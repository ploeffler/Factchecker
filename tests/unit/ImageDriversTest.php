<?php

namespace Factchecker\Tests;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository;
use Factchecker\Connections\StatusStore;
use Factchecker\Connections\Usage;
use Factchecker\Publish\Image\Fal;
use Factchecker\Publish\Image\OpenAIImage;
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/HttpStubs.php';
require_once __DIR__ . '/Support/ImageStubs.php';

final class ImageDriversTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_http_queue'] = array();
		$GLOBALS['fc_http_log']   = array();
		Images::register();
	}

	private function reply( int $code, $body ): void {
		$GLOBALS['fc_http_queue'][] = array(
			'code'    => $code,
			'headers' => array(),
			'body'    => is_string( $body ) ? $body : json_encode( $body ),
		);
	}

	private function add( string $driver, array $settings, ?int $limit = 5, int $order = 0, ?array $amount = null ): Connection {
		return Repository::save( new Connection( '', $driver, $driver, true, array( 'image' ), $settings, $limit, $amount, $order ) );
	}

	private function generate(): ?array {
		$m = new \ReflectionMethod( Images::class, 'generate' );
		$m->setAccessible( true );
		return $m->invoke( null, 'Empty street in the rain', 'Wien' );
	}

	private static function png(): string {
		$img = imagecreatetruecolor( 1024, 640 );
		imagefill( $img, 0, 0, imagecolorallocate( $img, 240, 240, 240 ) );
		ob_start();
		imagepng( $img );
		return (string) ob_get_clean();
	}

	public function test_no_ai_image_without_its_mark(): void {
		$this->add( 'openai-image', array( 'key' => 'sk-openai' ), 5, 1 );
		$this->reply( 200, array( 'data' => array( array( 'b64_json' => base64_encode( 'not an image' ) ) ) ) );
		$this->assertNull( $this->generate(), 'a file that cannot get the mark is discarded' );
		$this->assertStringContainsString( 'mark', (string) ( get_option( Images::ERROR_OPTION )['message'] ?? '' ) );
	}

	private const PRICING = array( 'prices' => array( array( 'endpoint_id' => 'fal-ai/flux/schnell', 'unit_price' => 0.003, 'unit' => 'megapixels', 'currency' => 'USD' ) ) );

	public function test_legacy_openai_key_and_daily_limit_are_taken_over(): void {
		update_option( 'factchecker_ai_openai_api_key', 'sk-image-1' );
		update_option( 'factchecker_image_ai_per_day', 3 );
		Repository::migrate_legacy();
		$c = Repository::get( 'openai-image-1' );
		$this->assertSame( 3, $c->limit_calls );
		$this->assertSame( array( 'image' ), $c->purposes );
		$this->assertSame( 'sk-image-1', $c->get( 'key' ) );
		$this->assertNull( Repository::get( 'fal-1' ), 'fal.ai is new, nothing to take over' );
	}

	public function test_legacy_without_key_or_with_zero_limit(): void {
		$this->assertNull( OpenAIImage::legacy() );
		update_option( 'factchecker_ai_openai_api_key', 'sk-x' );
		update_option( 'factchecker_image_ai_per_day', 0 );
		$this->assertNull( OpenAIImage::legacy()->limit_calls, '0 meant "no AI images": without a limit nothing runs' );
	}

	public function test_no_limit_means_no_ai_images(): void {
		$this->add( 'fal', array( 'key' => 'k' ), null );
		$this->assertFalse( Images::ai_ready() );
		$this->assertNull( $this->generate() );
		$this->assertSame( array(), $GLOBALS['fc_http_log'] );
	}

	public function test_fal_price_size_and_estimate(): void {
		$c = $this->add( 'fal', array( 'key' => 'fal-secret' ) );
		$this->reply( 200, self::PRICING );
		$this->assertEqualsWithDelta( 0.003 * 1024 * 576 / 1e6, Fal::estimate( $c ), 1e-9 );
		$this->assertStringContainsString( 'endpoint_id=fal-ai%2Fflux%2Fschnell', $GLOBALS['fc_http_log'][0][1] );
		$this->assertSame( 'Key fal-secret', $GLOBALS['fc_http_log'][0][2]['headers']['Authorization'] );
		$this->assertEqualsWithDelta( 0.003 * 0.589824, Fal::estimate( $c ), 1e-9, 'second estimate comes from the remembered price' );
		$this->assertCount( 1, $GLOBALS['fc_http_log'] );
		$this->assertEqualsWithDelta( 0.003, StatusStore::meta( $c->id )['price'], 1e-12 );
	}

	public function test_fal_unknown_price_for_other_model(): void {
		$c = $this->add( 'fal', array( 'key' => 'k', 'model' => 'fal-ai/other' ) );
		$this->reply( 404, array( 'error' => 'unknown' ) );
		$this->assertNull( Fal::estimate( $c ) );
	}

	public function test_fal_size_field_offers_every_preset(): void {
		$fields = Fal::fields();
		$this->assertSame( 'select', $fields['size'][1] );
		$this->assertSame( 'landscape_16_9', $fields['size'][2], 'the default stays landscape_16_9' );
		$this->assertSame( array( 'landscape_16_9', 'landscape_4_3', 'square_hd' ), array_keys( $fields['size'][3] ) );
		$this->assertSame( Fal::sizes(), $fields['size'][3] );
	}

	public function test_fal_queue_flow_returns_the_image_address(): void {
		$c = $this->add( 'fal', array( 'key' => 'fal-secret', 'size' => 'square_hd' ) );
		$this->reply( 200, array( 'status' => 'COMPLETED', 'status_url' => 'https://queue.fal.run/fal-ai/flux/requests/1/status', 'response_url' => 'https://queue.fal.run/fal-ai/flux/requests/1' ) );
		$this->reply( 200, array( 'images' => array( array( 'url' => 'https://v3b.fal.media/files/x.jpg' ) ) ) );
		$out = Fal::generate( $c, 'a street' );
		$this->assertSame( 'https://v3b.fal.media/files/x.jpg', $out['url'] );
		$this->assertSame( 'https://queue.fal.run/fal-ai/flux/schnell', $GLOBALS['fc_http_log'][0][1] );
		$this->assertStringContainsString( '"image_size":"square_hd"', $GLOBALS['fc_http_log'][0][2]['body'] );
		$this->assertSame( 'https://queue.fal.run/fal-ai/flux/requests/1', $GLOBALS['fc_http_log'][1][1] );
	}

	public function test_fal_waits_for_the_queue(): void {
		$c = $this->add( 'fal', array( 'key' => 'k' ) );
		$job = array( 'status_url' => 'https://queue.fal.run/a/status', 'response_url' => 'https://queue.fal.run/a' );
		$this->reply( 200, $job + array( 'status' => 'IN_QUEUE' ) );
		$this->reply( 200, $job + array( 'status' => 'COMPLETED' ) );
		$this->reply( 200, array( 'images' => array( array( 'url' => 'https://v3b.fal.media/f.jpg' ) ) ) );
		$this->assertSame( 'https://v3b.fal.media/f.jpg', Fal::generate( $c, 'p' )['url'] );
		$this->assertSame( 'GET', $GLOBALS['fc_http_log'][1][0] );
	}

	public function test_fal_refuses_foreign_addresses_and_empty_results(): void {
		$c = $this->add( 'fal', array( 'key' => 'secret-key' ) );
		$this->reply( 200, array( 'status' => 'COMPLETED', 'status_url' => 'https://evil.example/status', 'response_url' => 'https://queue.fal.run/a' ) );
		$this->expectException( \RuntimeException::class );
		try {
			Fal::generate( $c, 'p' );
		} finally {
			$this->assertCount( 1, $GLOBALS['fc_http_log'], 'the key is not sent to the foreign address' );
		}
	}

	public function test_fal_result_without_image(): void {
		$this->assertSame( '', Fal::parse_image_url( array( 'images' => array() ) ) );
		$this->assertSame( '', Fal::parse_image_url( array( 'images' => array( array( 'url' => 'http://x/y.jpg' ) ) ) ) );
		$this->assertNull( Fal::parse_price( array( 'prices' => array( array( 'unit' => 'images', 'unit_price' => 1 ) ) ) ) );
	}

	public function test_fallback_from_fal_to_openai(): void {
		$fal = $this->add( 'fal', array( 'key' => 'fal-secret' ), 5, 1 );
		$oai = $this->add( 'openai-image', array( 'key' => 'sk-openai' ), 5, 2 );
		$this->reply( 200, self::PRICING );
		$this->reply( 500, array( 'error' => 'boom fal-secret' ) );
		$this->reply( 200, array( 'data' => array( array( 'b64_json' => base64_encode( self::png() ) ) ) ) );
		$out = $this->generate();
		$this->assertSame( 'openai-image', $out['provider'] );
		$this->assertSame( 'gpt-image-1', $out['model'] );
		$img  = imagecreatefrompng( $out['file'] );
		$m    = \Factchecker\Publish\Image\Badge::margin( imagesx( $img ) ) + 10;
		$dark = imagecolorsforindex( $img, imagecolorat( $img, $m, $m ) );
		$this->assertLessThan( 120, $dark['red'], 'the AI mark is in the file' );
		unlink( $out['file'] );
		$this->assertSame( 1, Usage::today( $oai )['calls'] );
		$this->assertSame( 1, Usage::today( $fal )['calls'], 'a failed call is counted too' );
		$this->assertSame( '', (string) get_option( Images::ERROR_OPTION, '' ), 'no error is shown when the fallback worked' );
	}

	public function test_all_providers_failing_logs_masked_errors(): void {
		$this->add( 'fal', array( 'key' => 'fal-secret' ), 5, 1 );
		$this->add( 'openai-image', array( 'key' => 'sk-openai' ), 5, 2 );
		$this->reply( 200, self::PRICING );
		$this->reply( 401, array( 'error' => 'bad key fal-secret' ) );
		$this->reply( 200, array( 'data' => array() ) );
		$this->assertNull( $this->generate() );
		$error = get_option( Images::ERROR_OPTION )['message'];
		$this->assertStringContainsString( '401', $error );
		$this->assertStringNotContainsString( 'fal-secret', $error );
	}

	public function test_amount_limit_blocks_when_the_price_is_unknown(): void {
		$this->add( 'fal', array( 'key' => 'k', 'model' => 'fal-ai/other' ), null, 0, array( 'amount' => 1.0, 'currency' => 'USD', 'rate' => 1.0 ) );
		$this->reply( 404, array() );
		$this->assertNull( $this->generate() );
		$this->assertCount( 1, $GLOBALS['fc_http_log'], 'only the price lookup, no image request' );
	}

	public function test_statuses_without_key(): void {
		$c = new Connection( 'fal-1', 'fal', 'F', true, array( 'image' ), array() );
		$this->assertSame( 'not_configured', ( new Fal() )->status( $c )->state );
		$this->assertSame( 'not_configured', ( new OpenAIImage() )->status( $c )->state );
		$this->assertSame( array(), $GLOBALS['fc_http_log'] );
	}

	public function test_fal_status_reads_the_price(): void {
		$c = $this->add( 'fal', array( 'key' => 'k' ) );
		$this->reply( 200, self::PRICING );
		$s = ( new Fal() )->status( $c );
		$this->assertSame( 'ok', $s->state );
		$this->assertSame( 'fal-ai/flux/schnell', $s->model );
		$this->assertEqualsWithDelta( 0.003, StatusStore::meta( $c->id )['price'], 1e-12 );
	}
}
