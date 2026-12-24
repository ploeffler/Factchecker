<?php
/**
 * Tavily: article text and link finding.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch\Drivers;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Driver;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Tavily extract and map; GET /usage is free and gives the credit use.
 */
final class Tavily implements Driver {

	public const URL = 'https://api.tavily.com/';

	/** Pessimistic price of one call in USD (one credit). */
	public const PRICE = 0.008;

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
		return 'tavily';
	}

	/** {@inheritDoc} */
	public static function type(): string {
		return 'fetch';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return 'Tavily';
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'key' => array( __( 'API key', 'cross-source-fact-check' ), 'password', '' ),
		);
	}

	/** {@inheritDoc} */
	public static function paid(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => 'Tavily (https://api.tavily.com)',
			'purpose'     => 'Reads article text and finds article links when the own fetching fails or finds nothing.',
			'data'        => 'Address of an article page or front page. robots.txt is checked first.',
			'terms_url'   => 'https://www.tavily.com/terms',
			'privacy_url' => 'https://www.tavily.com/privacy',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		$key = (string) get_option( 'factchecker_tavily_key', '' );
		if ( '' === $key ) {
			return null;
		}
		return new Connection( 'tavily-1', 'tavily', 'Tavily', true, array( 'fetch' ), array( 'key' => $key ), max( 0, (int) get_option( 'factchecker_tavily_per_day', 50 ) ), null, 0 );
	}

	/** {@inheritDoc} */
	public function status( Connection $c ): Status {
		$key = $c->get( 'key' );
		if ( '' === $key ) {
			return new Status( Status::NOT_CONFIGURED, null, false, null, null, null, null, null, null, time() );
		}
		$start = microtime( true );
		try {
			$data = Http::json( 'GET', self::URL . 'usage', $key, array(), 8 );
		} catch ( \Throwable $e ) {
			return new Status( Status::ERROR, null, null, null, null, null, \Factchecker\Connections\Secrets::mask( $e->getMessage(), $c ), time(), null, time() );
		}
		return self::status_from( $data, (int) round( ( microtime( true ) - $start ) * 1000 ) );
	}

	/**
	 * Status from a /usage answer.
	 *
	 * @param array<string,mixed> $data Decoded answer.
	 * @param int                 $ms   Response time.
	 */
	public static function status_from( array $data, int $ms ): Status {
		$used  = $data['account']['plan_usage'] ?? $data['key']['usage'] ?? null;
		$limit = self::credit_limit( $data );
		$quota = is_numeric( $used ) && null !== $limit
			? new Quota( Quota::PERCENT, (float) $used, $limit, 'credits' )
			: new Quota( Quota::UNKNOWN, null, null, 'credits', 'own' );
		$plan  = $data['account']['current_plan'] ?? null;
		return new Status( Status::OK, true, true, is_string( $plan ) ? $plan : null, null, $quota, null, null, $ms, time() );
	}

	/**
	 * Credit budget of the account. Tavily's dashboard shows the plan limit plus the
	 * pay-as-you-go budget; the key limit alone (often 1.000) is only a part of it.
	 *
	 * @param array<string,mixed> $data Decoded answer of /usage.
	 */
	public static function credit_limit( array $data ): ?float {
		$limit = 0.0;
		$found = false;
		foreach ( array( $data['account']['plan_limit'] ?? null, $data['account']['paygo_limit'] ?? null ) as $part ) {
			if ( is_numeric( $part ) && (float) $part > 0 ) {
				$limit += (float) $part;
				$found  = true;
			}
		}
		if ( $found ) {
			return $limit;
		}
		$key = $data['key']['limit'] ?? null;
		return is_numeric( $key ) && (float) $key > 0 ? (float) $key : null;
	}

	/**
	 * Article text of a page.
	 *
	 * @param Connection $c   Connection.
	 * @param string     $url Address.
	 */
	public static function extract( Connection $c, string $url ): ?string {
		$data = Http::json( 'POST', self::URL . 'extract', $c->get( 'key' ), array( 'urls' => array( $url ) ) );
		return self::parse_extract( $data );
	}

	/**
	 * Article addresses of a site.
	 *
	 * @param Connection $c     Connection.
	 * @param string     $url   Front page.
	 * @param int        $limit Most addresses.
	 * @return string[]
	 */
	public static function map( Connection $c, string $url, int $limit ): array {
		return self::parse_map(
			Http::json(
				'POST',
				self::URL . 'map',
				$c->get( 'key' ),
				array(
					'url'   => $url,
					'limit' => $limit,
				)
			)
		);
	}

	/**
	 * Text of an extract answer.
	 *
	 * @param array<string,mixed> $data Decoded answer.
	 */
	public static function parse_extract( array $data ): ?string {
		$text = trim( (string) ( $data['results'][0]['raw_content'] ?? '' ) );
		return '' === $text ? null : mb_substr( $text, 0, 24000 );
	}

	/**
	 * Addresses of a map answer.
	 *
	 * @param array<string,mixed> $data Decoded answer.
	 * @return string[]
	 */
	public static function parse_map( array $data ): array {
		$out = array();
		foreach ( (array) ( $data['results'] ?? array() ) as $row ) {
			$url = is_array( $row ) ? (string) ( $row['url'] ?? '' ) : (string) $row;
			if ( preg_match( '#^https?://#i', $url ) ) {
				$out[ $url ] = $url;
			}
		}
		return array_values( $out );
	}
}
