<?php
/**
 * Optional paid services next to the plugin's own fetching: Yep for the news
 * search, Tavily for text extraction and link finding. Both are off without
 * the user's own API key and have a daily limit; the plugin works without them.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch;

defined( 'ABSPATH' ) || exit;

/**
 * Requests, daily limits and response parsing of the optional services.
 */
final class Providers {

	public const USAGE_OPTION = 'factchecker_provider_usage';
	public const YEP_URL      = 'https://platform.yep.com/api/search';
	public const TAVILY_URL   = 'https://api.tavily.com/';

	/**
	 * Option names and defaults: key option => [limit option, default limit].
	 *
	 * @return array<string,array{key:string,limit:string,default:int}>
	 */
	public static function services(): array {
		return array(
			'yep'    => array(
				'key'     => 'factchecker_yep_key',
				'limit'   => 'factchecker_yep_per_day',
				'default' => 50,
			),
			'tavily' => array(
				'key'     => 'factchecker_tavily_key',
				'limit'   => 'factchecker_tavily_per_day',
				'default' => 50,
			),
		);
	}

	/**
	 * Whether a service has a key and has requests left today.
	 *
	 * @param string $service yep or tavily.
	 */
	public static function available( string $service ): bool {
		$spec = self::services()[ $service ] ?? null;
		if ( ! $spec || '' === (string) get_option( $spec['key'], '' ) ) {
			return false;
		}
		$limit = (int) get_option( $spec['limit'], $spec['default'] );
		return self::used( $service ) < $limit;
	}

	/**
	 * Requests made today.
	 *
	 * @param string $service yep or tavily.
	 */
	public static function used( string $service ): int {
		$usage = (array) get_option( self::USAGE_OPTION, array() );
		return ( $usage['day'] ?? '' ) === gmdate( 'Y-m-d' ) ? (int) ( $usage[ $service ] ?? 0 ) : 0;
	}

	/**
	 * Counts one request.
	 *
	 * @param string $service yep or tavily.
	 */
	private static function count( string $service ): void {
		$usage = (array) get_option( self::USAGE_OPTION, array() );
		$today = gmdate( 'Y-m-d' );
		if ( ( $usage['day'] ?? '' ) !== $today ) {
			$usage = array( 'day' => $today );
		}
		$usage[ $service ] = (int) ( $usage[ $service ] ?? 0 ) + 1;
		update_option( self::USAGE_OPTION, $usage, false );
	}

	/**
	 * Posts JSON to a service with the user's key.
	 *
	 * @param string              $service yep or tavily.
	 * @param string              $url     Endpoint.
	 * @param array<string,mixed> $body    Request.
	 * @return array<string,mixed>|null Decoded answer, null on any failure.
	 */
	private static function post( string $service, string $url, array $body ): ?array {
		if ( ! self::available( $service ) ) {
			return null;
		}
		self::count( $service );
		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout' => 25,
				'headers' => array(
					'Authorization' => 'Bearer ' . (string) get_option( self::services()[ $service ]['key'], '' ),
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * News search at Yep.
	 *
	 * @param string              $query   Search terms.
	 * @param array<string,mixed> $options language, country, include_domains, since (timestamp).
	 * @return array<int,array{url:string,title:string,text:string,published:int}>|null Null when unavailable or failed.
	 */
	public static function yep_search( string $query, array $options = array() ): ?array {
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
		$data = self::post( 'yep', self::YEP_URL, $body );
		return null === $data ? null : self::parse_search( $data );
	}

	/**
	 * Article text for an address from Tavily.
	 *
	 * @param string $url Address.
	 * @return string|null Text, null when unavailable or empty.
	 */
	public static function tavily_extract( string $url ): ?string {
		$data = self::post( 'tavily', self::TAVILY_URL . 'extract', array( 'urls' => array( $url ) ) );
		return null === $data ? null : self::parse_extract( $data );
	}

	/**
	 * Article addresses of a site from Tavily.
	 *
	 * @param string $url   Front page.
	 * @param int    $limit Most addresses.
	 * @return string[]|null
	 */
	public static function tavily_map( string $url, int $limit = 40 ): ?array {
		$data = self::post(
			'tavily',
			self::TAVILY_URL . 'map',
			array(
				'url'   => $url,
				'limit' => $limit,
			)
		);
		return null === $data ? null : self::parse_map( $data );
	}

	/**
	 * Search results in a tolerant reading: a list under results, data, items or web,
	 * each with an address, a title and a short text or a date.
	 *
	 * @param array<string,mixed> $data Decoded answer.
	 * @return array<int,array{url:string,title:string,text:string,published:int}>
	 */
	public static function parse_search( array $data ): array {
		$list = array();
		foreach ( array( 'results', 'data', 'items', 'web' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
				$list = isset( $data[ $key ]['results'] ) && is_array( $data[ $key ]['results'] ) ? $data[ $key ]['results'] : $data[ $key ];
				break;
			}
		}
		$out = array();
		foreach ( $list as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$url   = (string) ( $row['url'] ?? $row['link'] ?? '' );
			$title = trim( wp_strip_all_tags( (string) ( $row['title'] ?? '' ) ) );
			if ( ! preg_match( '#^https?://#i', $url ) || '' === $title ) {
				continue;
			}
			$date        = $row['published_date'] ?? $row['published'] ?? $row['date'] ?? $row['published_at'] ?? '';
			$out[ $url ] = array(
				'url'       => $url,
				'title'     => mb_substr( $title, 0, 300 ),
				'text'      => mb_substr( trim( wp_strip_all_tags( (string) ( $row['description'] ?? $row['snippet'] ?? $row['summary'] ?? $row['content'] ?? '' ) ) ), 0, 1000 ),
				'published' => is_numeric( $date ) ? (int) $date : (int) strtotime( (string) $date ),
			);
		}
		return array_values( $out );
	}

	/**
	 * Text of a Tavily extract answer.
	 *
	 * @param array<string,mixed> $data Decoded answer.
	 */
	public static function parse_extract( array $data ): ?string {
		$text = trim( (string) ( $data['results'][0]['raw_content'] ?? '' ) );
		return '' === $text ? null : mb_substr( $text, 0, 24000 );
	}

	/**
	 * Addresses of a Tavily map answer.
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
