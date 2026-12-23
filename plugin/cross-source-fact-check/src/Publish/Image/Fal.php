<?php
/**
 * fal.ai text-to-image (FLUX schnell by default) as an image connection.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish\Image;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Driver;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Secrets;
use Factchecker\Connections\Status;
use Factchecker\Connections\StatusStore;
use Factchecker\Fetch\Drivers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Queue API: submit, poll the status address, read the result, return the image address.
 */
final class Fal implements Driver {

	public const QUEUE         = 'https://queue.fal.run/';
	public const API           = 'https://api.fal.ai/v1/';
	public const DEFAULT_MODEL = 'fal-ai/flux/schnell';
	public const DEFAULT_SIZE  = 'landscape_16_9';
	private const MAX_WAIT     = 60; // Seconds to wait for the image; a slower service must not hold the publishing run.

	/** Megapixels of the size presets. */
	private const SIZES = array(
		'landscape_16_9' => array( 1024, 576 ),
		'landscape_4_3'  => array( 1024, 768 ),
		'square_hd'      => array( 1024, 1024 ),
	);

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
		return 'fal';
	}

	/** {@inheritDoc} */
	public static function type(): string {
		return 'image';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return 'fal.ai';
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'key'   => array( __( 'API key', 'cross-source-fact-check' ), 'password', '' ),
			'model' => array( __( 'Model', 'cross-source-fact-check' ), 'text', self::DEFAULT_MODEL ),
			'size'  => array( __( 'Image size', 'cross-source-fact-check' ), 'select', self::DEFAULT_SIZE, self::sizes() ),
		);
	}

	/**
	 * Sizes for the select field: key => label.
	 *
	 * @return array<string,string>
	 */
	public static function sizes(): array {
		$out = array();
		foreach ( self::SIZES as $key => $wh ) {
			$out[ $key ] = $wh[0] . ' × ' . $wh[1];
		}
		return $out;
	}

	/** {@inheritDoc} */
	public static function paid(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => 'fal.ai (https://queue.fal.run, https://api.fal.ai)',
			'purpose'     => 'Makes the AI image for posts without a usable source image.',
			'data'        => 'A prompt built from the headline and section (no names of readers or site data).',
			'terms_url'   => 'https://fal.ai/terms',
			'privacy_url' => 'https://fal.ai/privacy',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		return null;
	}

	/**
	 * Model of a connection, limited to safe characters.
	 *
	 * @param Connection $c Connection.
	 */
	public static function model( Connection $c ): string {
		$model = trim( preg_replace( '#[^A-Za-z0-9_./-]#', '', $c->get( 'model', self::DEFAULT_MODEL ) ), '/' );
		return '' === $model ? self::DEFAULT_MODEL : $model;
	}

	/**
	 * Megapixels of the configured size.
	 *
	 * @param Connection $c Connection.
	 */
	public static function megapixels( Connection $c ): float {
		$wh = self::SIZES[ $c->get( 'size', self::DEFAULT_SIZE ) ] ?? self::SIZES[ self::DEFAULT_SIZE ];
		return $wh[0] * $wh[1] / 1000000;
	}

	/**
	 * Price per megapixel in USD from a pricing answer.
	 *
	 * @param array<string,mixed> $data Answer of /models/pricing.
	 */
	public static function parse_price( array $data ): ?float {
		$row = $data['prices'][0] ?? null;
		return is_array( $row ) && 'megapixels' === ( $row['unit'] ?? '' ) && is_numeric( $row['unit_price'] ?? null ) ? (float) $row['unit_price'] : null;
	}

	/**
	 * Expected cost of one image in USD; null when the price per megapixel is unknown.
	 * The price is read once from the free pricing endpoint and remembered.
	 *
	 * @param Connection $c Connection.
	 */
	public static function estimate( Connection $c ): ?float {
		$model = self::model( $c );
		$meta  = StatusStore::meta( $c->id );
		$price = isset( $meta['price_model'], $meta['price'] ) && $meta['price_model'] === $model ? (float) $meta['price'] : null;
		if ( null === $price ) {
			try {
				$data  = self::pricing( $c, $model );
				$price = self::parse_price( $data );
			} catch ( \Throwable $e ) {
				$price = self::DEFAULT_MODEL === $model ? 0.003 : null;
			}
			if ( null !== $price ) {
				StatusStore::record_meta(
					$c->id,
					array(
						'price'       => $price,
						'price_model' => $model,
					)
				);
			}
		}
		return null === $price ? null : $price * self::megapixels( $c );
	}

	/** {@inheritDoc} */
	public function status( Connection $c ): Status {
		$key = $c->get( 'key' );
		if ( '' === $key ) {
			return new Status( Status::NOT_CONFIGURED, null, false, null, null, null, null, null, null, time() );
		}
		$start = microtime( true );
		try {
			$price = self::parse_price( self::pricing( $c, self::model( $c ) ) );
		} catch ( \Throwable $e ) {
			return new Status( Status::ERROR, null, null, null, null, null, Secrets::mask( $e->getMessage(), $c ), time(), null, time() );
		}
		if ( null !== $price ) {
			StatusStore::record_meta(
				$c->id,
				array(
					'price'       => $price,
					'price_model' => self::model( $c ),
				)
			);
		}
		return new Status( Status::OK, true, true, null, self::model( $c ), new Quota( Quota::UNKNOWN, null, null, 'usd', 'own' ), null, null, (int) round( ( microtime( true ) - $start ) * 1000 ), time() );
	}

	/**
	 * Makes one image and returns its address on fal.ai.
	 *
	 * @param Connection $c      Connection.
	 * @param string     $prompt Prompt.
	 * @return array{url:string,model:string}
	 * @throws \RuntimeException On errors, timeouts and answers without an image.
	 */
	public static function generate( Connection $c, string $prompt ): array {
		$model      = self::model( $c );
		$size       = isset( self::SIZES[ $c->get( 'size', self::DEFAULT_SIZE ) ] ) ? $c->get( 'size', self::DEFAULT_SIZE ) : self::DEFAULT_SIZE;
		$job        = self::call(
			'POST',
			self::QUEUE . $model,
			$c,
			array(
				'prompt'     => $prompt,
				'image_size' => $size,
				'num_images' => 1,
			)
		);
		$status_url = self::own_url( (string) ( $job['status_url'] ?? '' ) );
		$result_url = self::own_url( (string) ( $job['response_url'] ?? '' ) );
		$deadline   = time() + self::MAX_WAIT;
		$state      = (string) ( $job['status'] ?? '' );
		while ( 'COMPLETED' !== $state ) {
			if ( time() > $deadline ) {
				throw new \RuntimeException( 'fal.ai: timeout' );
			}
			sleep( 2 );
			$state = (string) ( self::call( 'GET', $status_url, $c )['status'] ?? '' );
		}
		$url = self::parse_image_url( self::call( 'GET', $result_url, $c ) );
		if ( '' === $url ) {
			throw new \RuntimeException( 'fal.ai: no image in the answer' );
		}
		return array(
			'url'   => $url,
			'model' => $model,
		);
	}

	/**
	 * One request with the fal.ai key scheme.
	 *
	 * @param string              $method GET or POST.
	 * @param string              $url    Address.
	 * @param Connection          $c      Connection.
	 * @param array<string,mixed> $body   JSON body.
	 * @return array<string,mixed>
	 */
	private static function call( string $method, string $url, Connection $c, array $body = array() ): array {
		return Http::json( $method, $url, $c->get( 'key' ), $body, 25, 'Key' );
	}

	/**
	 * Free pricing endpoint for one model.
	 *
	 * @param Connection $c     Connection.
	 * @param string     $model Endpoint id.
	 * @return array<string,mixed>
	 */
	private static function pricing( Connection $c, string $model ): array {
		return Http::json( 'GET', self::API . 'models/pricing?endpoint_id=' . rawurlencode( $model ), $c->get( 'key' ), array(), 8, 'Key' );
	}

	/**
	 * Accepts only https addresses on fal.run subdomains (status and result addresses come from the answer).
	 *
	 * @param string $url Address.
	 * @throws \RuntimeException When the address is not on fal.
	 */
	public static function own_url( string $url ): string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! str_starts_with( $url, 'https://' ) || ! ( 'fal.run' === $host || str_ends_with( $host, '.fal.run' ) ) ) {
			throw new \RuntimeException( 'fal.ai: unexpected address' );
		}
		return $url;
	}

	/**
	 * Address of the first image in a result.
	 *
	 * @param array<string,mixed> $data Result.
	 */
	public static function parse_image_url( array $data ): string {
		$url = (string) ( $data['images'][0]['url'] ?? '' );
		return str_starts_with( $url, 'https://' ) ? $url : '';
	}
}
