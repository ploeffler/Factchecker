<?php
/**
 * OpenAI image API as an image connection.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish\Image;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Driver;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Secrets;
use Factchecker\Connections\Status;
use Factchecker\Fetch\Drivers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Own key for images (the AI connection of the same company stays separate).
 */
final class OpenAIImage implements Driver {

	public const URL   = 'https://api.openai.com/v1/images/generations';
	public const MODEL = 'gpt-image-1';

	/** Price of one 1536x1024 image at low quality in USD (rounded up). */
	public const PRICE = 0.02;

	/**
	 * Adds the driver to the connection registry.
	 */
	public static function register(): void {
		add_filter(
			'factchecker_connection_drivers',
			static function ( $drivers ) {
				$drivers[ self::id() ] = self::class;
				return $drivers;
			}
		);
	}

	/** {@inheritDoc} */
	public static function id(): string {
		return 'openai-image';
	}

	/** {@inheritDoc} */
	public static function type(): string {
		return 'image';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return 'OpenAI Images';
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'key'   => array( __( 'API key', 'cross-source-fact-check' ), 'password', '' ),
			'model' => array( __( 'Model', 'cross-source-fact-check' ), 'text', self::MODEL ),
		);
	}

	/** {@inheritDoc} */
	public static function paid(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => 'OpenAI image API (https://api.openai.com/v1/images)',
			'purpose'     => 'Makes the AI illustration for posts without a usable source image.',
			'data'        => 'A prompt built from the headline and section (no names of readers or site data).',
			'terms_url'   => 'https://openai.com/policies/terms-of-use',
			'privacy_url' => 'https://openai.com/policies/privacy-policy',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		$key = (string) get_option( 'factchecker_ai_openai_api_key', '' );
		if ( '' === $key ) {
			return null;
		}
		$limit = max( 0, (int) get_option( 'factchecker_image_ai_per_day', 5 ) );
		return new Connection( 'openai-image-1', self::id(), 'OpenAI Images', true, array( 'image' ), array( 'key' => $key ), $limit > 0 ? $limit : null, null, 0 );
	}

	/** {@inheritDoc} */
	public function status( Connection $c ): Status {
		$key = $c->get( 'key' );
		if ( '' === $key ) {
			return new Status( Status::NOT_CONFIGURED, null, false, null, null, null, null, null, null, time() );
		}
		$start = microtime( true );
		try {
			Http::json( 'GET', 'https://api.openai.com/v1/models/' . rawurlencode( $c->get( 'model', self::MODEL ) ), $key, array(), 8 );
		} catch ( \Throwable $e ) {
			return new Status( Status::ERROR, null, null, null, null, null, Secrets::mask( $e->getMessage(), $c ), time(), null, time() );
		}
		return new Status( Status::OK, true, true, null, $c->get( 'model', self::MODEL ), new Quota( Quota::UNKNOWN, null, null, 'usd', 'own' ), null, null, (int) round( ( microtime( true ) - $start ) * 1000 ), time() );
	}

	/**
	 * Makes one image.
	 *
	 * @param Connection $c      Connection.
	 * @param string     $prompt Prompt.
	 * @return array{b64:string,model:string}
	 */
	public static function generate( Connection $c, string $prompt ): array {
		$model = (string) apply_filters( 'factchecker_image_model', $c->get( 'model', self::MODEL ) );
		$data  = Http::json(
			'POST',
			self::URL,
			$c->get( 'key' ),
			array(
				'model'   => $model,
				'prompt'  => $prompt,
				'size'    => '1536x1024',
				'quality' => 'low',
				'n'       => 1,
			),
			180
		);
		return array(
			'b64'   => (string) ( $data['data'][0]['b64_json'] ?? '' ),
			'model' => $model,
		);
	}
}
