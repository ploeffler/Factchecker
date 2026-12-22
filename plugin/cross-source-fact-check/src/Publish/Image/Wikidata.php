<?php
/**
 * Wikidata search: resolves a place or institution to a Q-ID.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish\Image;

use Factchecker\Lang\Profile;
use Factchecker\Lang\Target;

defined( 'ABSPATH' ) || exit;

/**
 * Looks a place or institution up in Wikidata and returns its Q-ID only when
 * the search has exactly one hit. The ID is meant for the Commons search with
 * haswbstatement:P180=Q..., where a wrong ID would be worse than none.
 */
final class Wikidata {

	public const API = 'https://www.wikidata.org/w/api.php';

	private const TIMEOUT     = 8;
	private const MAX_RESULTS = 7;
	private const CACHE_HIT   = 7 * DAY_IN_SECONDS;
	private const CACHE_MISS  = DAY_IN_SECONDS;
	private const CACHE_ERROR = HOUR_IN_SECONDS;

	/**
	 * Q-ID of a place or institution, or null when there is no unique hit.
	 *
	 * @param string $term     Search term.
	 * @param string $language Language code; empty for the target language.
	 */
	public static function qid( string $term, string $language = '' ): ?string {
		$term = trim( $term );
		if ( '' === $term ) {
			return null;
		}
		$language = self::language_code( $language );
		$key      = self::cache_key( $term, $language );
		$cached   = get_transient( $key );
		if ( is_array( $cached ) ) {
			return is_string( $cached['qid'] ?? null ) ? (string) $cached['qid'] : null;
		}
		try {
			$qid = self::parse( self::request( self::search_url( $term, $language ) ) );
		} catch ( \Throwable $e ) {
			set_transient( $key, array( 'error' => 1 ), self::CACHE_ERROR );
			return null;
		}
		set_transient( $key, array( 'qid' => $qid ), null !== $qid ? self::CACHE_HIT : self::CACHE_MISS );
		return $qid;
	}

	/**
	 * Address of the entity search for one term.
	 *
	 * @param string $term     Search term.
	 * @param string $language Language code; empty for the target language.
	 */
	public static function search_url( string $term, string $language = '' ): string {
		$language = self::language_code( $language );
		$params   = array(
			'action'        => 'wbsearchentities',
			'format'        => 'json',
			'formatversion' => '2',
			'type'          => 'item',
			'limit'         => (string) self::MAX_RESULTS,
			'search'        => trim( $term ),
			'language'      => $language,
			'uselang'       => $language,
		);
		return self::API . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * The single Q-ID of one API answer; no hit or several hits give null.
	 *
	 * @param array<string,mixed> $data Decoded answer.
	 */
	public static function parse( array $data ): ?string {
		$hits = $data['search'] ?? array();
		if ( ! is_array( $hits ) ) {
			return null;
		}
		$ids = array();
		foreach ( $hits as $hit ) {
			if ( ! is_array( $hit ) ) {
				continue;
			}
			$id = (string) ( $hit['id'] ?? '' );
			if ( preg_match( '/^Q[1-9][0-9]*$/', $id ) ) {
				$ids[ $id ] = true;
			}
		}
		return 1 === count( $ids ) ? (string) array_key_first( $ids ) : null;
	}

	/**
	 * Cache key of a search term in one language.
	 *
	 * @param string $term     Search term.
	 * @param string $language Language code; empty for the target language.
	 */
	public static function cache_key( string $term, string $language = '' ): string {
		return 'fc_wikidata_' . md5( mb_strtolower( trim( $term ) ) . '|' . self::language_code( $language ) );
	}

	/**
	 * User agent for Wikimedia: plugin and site address.
	 */
	public static function user_agent(): string {
		$site = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
		return 'Cross-Source-Fact-Check/' . ( defined( 'FACTCHECKER_VERSION' ) ? FACTCHECKER_VERSION : '1.0' )
		. ( '' !== $site ? ' (+' . $site . ')' : '' );
	}

	/**
	 * Two-letter language code, the target language when none is given.
	 *
	 * @param string $language Language code or tag.
	 */
	private static function language_code( string $language ): string {
		return Profile::code( $language ) ?: Target::code();
	}

	/**
	 * One GET request with the Wikimedia user agent.
	 *
	 * @param string $url Address.
	 * @return array<string,mixed>
	 * @throws \RuntimeException On network errors, non-2xx answers and invalid JSON.
	 */
	private static function request( string $url ): array {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'User-Agent' => self::user_agent(),
					'Accept'     => 'application/json',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new \RuntimeException( $response->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, not shown to readers.
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			throw new \RuntimeException( 'HTTP ' . $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text.
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			throw new \RuntimeException( 'Invalid answer' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text.
		}
		return $data;
	}
}
