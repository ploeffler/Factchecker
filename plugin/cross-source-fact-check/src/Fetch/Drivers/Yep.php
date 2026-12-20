<?php
/**
 * Yep: news search.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch\Drivers;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Driver;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Status;
use Factchecker\Connections\StatusStore;

defined( 'ABSPATH' ) || exit;

/**
 * Yep has no free account endpoint; the balance of the last real answer is shown as "last known".
 */
final class Yep implements Driver {

	public const URL = 'https://platform.yep.com/api/search';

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
		return 'yep';
	}

	/** {@inheritDoc} */
	public static function type(): string {
		return 'search';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return 'Yep';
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
			'name'        => 'Yep (https://platform.yep.com)',
			'purpose'     => 'News search for sources of type "News search".',
			'data'        => 'Search terms of the source, its language, country and allowed domains.',
			'terms_url'   => 'https://yep.com/',
			'privacy_url' => 'https://yep.com/',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		$key = (string) get_option( 'factchecker_yep_key', '' );
		if ( '' === $key ) {
			return null;
		}
		return new Connection( 'yep-1', 'yep', 'Yep', true, array( 'search' ), array( 'key' => $key ), max( 0, (int) get_option( 'factchecker_yep_per_day', 50 ) ), null, 0 );
	}

	/** {@inheritDoc} */
	public function status( Connection $c ): Status {
		if ( '' === $c->get( 'key' ) ) {
			return new Status( Status::NOT_CONFIGURED, null, false, null, null, null, null, null, null, time() );
		}
		$balance = StatusStore::meta( $c->id )['balance'] ?? null;
		return new Status(
			Status::UNCHECKED,
			null,
			null,
			is_numeric( $balance ) ? sprintf( 'Balance %.3f USD (last known)', (float) $balance ) : null,
			null,
			new Quota( Quota::UNKNOWN, null, null, 'usd', 'own' ),
			null,
			null,
			null,
			time()
		);
	}

	/**
	 * News search.
	 *
	 * @param Connection          $c       Connection.
	 * @param string              $query   Search terms.
	 * @param array<string,mixed> $options language, country, include_domains, since (timestamp).
	 * @return array<string,mixed> Decoded answer.
	 */
	public static function search( Connection $c, string $query, array $options ): array {
		$body = array(
			'query'                => $query,
			'start_published_date' => gmdate( 'Y-m-d', (int) ( $options['since'] ?? time() - 3 * DAY_IN_SECONDS ) ),
		);
		foreach ( array( 'language', 'country' ) as $key ) {
			if ( ! empty( $options[ $key ] ) ) {
				$body[ $key ] = (string) $options[ $key ];
			}
		}
		if ( ! empty( $options['include_domains'] ) ) {
			$body['include_domains'] = array_values( (array) $options['include_domains'] );
		}
		$data = Http::json( 'POST', self::URL, $c->get( 'key' ), $body );
		$left = $data['balance']['after'] ?? null;
		if ( is_numeric( $left ) ) {
			StatusStore::record_meta( $c->id, array( 'balance' => (float) $left ) );
		}
		return $data;
	}

	/**
	 * Cost of an answer in USD (from "api_cost"), 0.001 when absent.
	 *
	 * @param array<string,mixed> $data Decoded answer.
	 */
	public static function cost( array $data ): float {
		return is_numeric( $data['api_cost']['cost'] ?? null ) ? (float) $data['api_cost']['cost'] : 0.001;
	}
}
