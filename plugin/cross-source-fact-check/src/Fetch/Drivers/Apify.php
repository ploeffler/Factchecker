<?php
/**
 * Apify: article text through the Website Content Crawler actor.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch\Drivers;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Driver;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Secrets;
use Factchecker\Connections\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Bearer token only (no OAuth). Off by default; without a limit nothing runs.
 */
final class Apify implements Driver {

	public const API           = 'https://api.apify.com/v2/';
	public const DEFAULT_ACTOR = 'apify/website-content-crawler';
	public const DEFAULT_CAP   = '0.05';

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
		return 'apify';
	}

	/** {@inheritDoc} */
	public static function type(): string {
		return 'fetch';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return 'Apify';
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'key'   => array( __( 'API token', 'cross-source-fact-check' ), 'password', '' ),
			'actor' => array( __( 'Actor (username/name)', 'cross-source-fact-check' ), 'text', self::DEFAULT_ACTOR ),
			'cap'   => array( __( 'Cost cap per run in USD', 'cross-source-fact-check' ), 'text', self::DEFAULT_CAP ),
		);
	}

	/** {@inheritDoc} */
	public static function paid(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => 'Apify (https://api.apify.com)',
			'purpose'     => 'Reads article text with the Website Content Crawler when the own fetching fails (off by default, needs your token and a limit).',
			'data'        => 'Address of one article page per call. robots.txt is checked first.',
			'terms_url'   => 'https://docs.apify.com/legal/terms-and-conditions',
			'privacy_url' => 'https://docs.apify.com/legal/privacy-policy',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		return null;
	}

	/** {@inheritDoc} */
	public function status( Connection $c ): Status {
		$key = $c->get( 'key' );
		if ( '' === $key ) {
			return new Status( Status::NOT_CONFIGURED, null, false, null, null, null, null, null, null, time() );
		}
		$start = microtime( true );
		try {
			$limits = Http::json( 'GET', self::API . 'users/me/limits', $key, array(), 8 );
			$me     = Http::json( 'GET', self::API . 'users/me', $key, array(), 8 );
		} catch ( \Throwable $e ) {
			return new Status( Status::ERROR, null, null, null, null, null, Secrets::mask( $e->getMessage(), $c ), time(), null, time() );
		}
		return self::status_from( $limits, $me, (int) round( ( microtime( true ) - $start ) * 1000 ) );
	}

	/**
	 * Status from the limits and account answers.
	 *
	 * @param array<string,mixed> $limits Answer of /users/me/limits.
	 * @param array<string,mixed> $me     Answer of /users/me.
	 * @param int                 $ms     Response time.
	 */
	public static function status_from( array $limits, array $me, int $ms ): Status {
		$used  = $limits['data']['current']['monthlyUsageUsd'] ?? null;
		$max   = $limits['data']['limits']['maxMonthlyUsageUsd'] ?? null;
		$quota = is_numeric( $used ) && is_numeric( $max ) && (float) $max > 0
			? new Quota( Quota::PERCENT, (float) $used, (float) $max, 'usd' )
			: new Quota( Quota::UNKNOWN, null, null, 'usd', 'own' );
		$name  = $me['data']['username'] ?? null;
		return new Status( Status::OK, true, true, is_string( $name ) ? $name : null, null, $quota, null, null, $ms, time() );
	}

	/**
	 * Cost cap per run in USD (never more than 5).
	 *
	 * @param Connection $c Connection.
	 */
	public static function cap( Connection $c ): float {
		$cap = (float) str_replace( ',', '.', $c->get( 'cap', self::DEFAULT_CAP ) );
		return $cap > 0 ? min( 5.0, $cap ) : (float) self::DEFAULT_CAP;
	}

	/**
	 * Runs the actor for one page and returns its text.
	 *
	 * @param Connection $c   Connection.
	 * @param string     $url Address.
	 */
	public static function extract( Connection $c, string $url ): ?string {
		$actor = preg_replace( '#[^A-Za-z0-9_.~/-]#', '', str_replace( '/', '~', $c->get( 'actor', self::DEFAULT_ACTOR ) ) );
		$run   = self::API . 'acts/' . rawurlencode( (string) $actor ) . '/run-sync-get-dataset-items?' . http_build_query(
			array(
				'format'            => 'json',
				'timeout'           => 60,
				'maxTotalChargeUsd' => self::cap( $c ),
			)
		);
		$items = Http::json(
			'POST',
			$run,
			$c->get( 'key' ),
			array(
				'startUrls'            => array( array( 'url' => $url ) ),
				'crawlerType'          => 'cheerio',
				'maxCrawlDepth'        => 0,
				'maxCrawlPages'        => 1,
				'maxResults'           => 1,
				'respectRobotsTxtFile' => true,
				'saveMarkdown'         => true,
				'removeCookieWarnings' => true,
			),
			75
		);
		return self::parse_items( $items );
	}

	/**
	 * Text of the first dataset item.
	 *
	 * @param array<int|string,mixed> $items Decoded dataset items.
	 */
	public static function parse_items( array $items ): ?string {
		$first = $items[0] ?? null;
		if ( ! is_array( $first ) ) {
			return null;
		}
		$text = trim( (string) ( $first['text'] ?? $first['markdown'] ?? '' ) );
		return '' === $text ? null : mb_substr( $text, 0, 24000 );
	}
}
