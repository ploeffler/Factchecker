<?php
/**
 * Curated list of connector services (MCP servers) with default settings and the text for "External services".
 *
 * @package Factchecker
 */

namespace Factchecker\Connectors;

defined( 'ABSPATH' ) || exit;

/**
 * Known services. Extend with the filter factchecker_connector_catalog (factchecker_connector_services stays the host map of AI\Connectors).
 */
final class Catalog {

	/**
	 * Services by key. Each entry: name, url (https, may be empty = operator enters it), auth (bearer, or oauth = needs the sign-in of the OAuth connections, until then it stays off), require_run_cap (a price cap is mandatory),
	 * tools (default allow-list), run_cap (US dollars, 0 = none), run_cap_rule (how the price cap is told
	 * to the model), external (purpose, data, terms_url, privacy_url).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function services(): array {
		$list = array(
			'apify'  => array(
				'name'         => 'Apify',
				'url'          => 'https://mcp.apify.com',
				'auth'         => 'bearer',
				'tools'        => array( 'apify--rag-web-browser' ),
				'run_cap'      => 0.5,
				'run_cap_rule' => 'apify_max_total_charge',
				'external'     => array(
					'purpose'     => 'Lets an AI provider search the web and read pages through an Apify connector (off by default, needs your token and limits).',
					'data'        => 'Search terms and page addresses the AI provider sends to the connector.',
					'terms_url'   => 'https://docs.apify.com/legal/terms-and-conditions',
					'privacy_url' => 'https://docs.apify.com/legal/privacy-policy',
				),
			),
			'tavily' => array(
				'name'         => 'Tavily',
				'url'          => 'https://mcp.tavily.com/mcp/',
				'auth'         => 'bearer',
				'tools'        => array( 'tavily-search', 'tavily-extract' ),
				'run_cap'      => 0.0,
				'run_cap_rule' => '',
				'external'     => array(
					'purpose'     => 'Lets an AI provider search the web and read pages through a Tavily connector (off by default, needs your token and limits).',
					'data'        => 'Search terms and page addresses the AI provider sends to the connector.',
					'terms_url'   => 'https://www.tavily.com/terms',
					'privacy_url' => 'https://www.tavily.com/privacy',
				),
			),
			'fal'    => array(
				'name'            => 'fal.ai',
				'url'             => 'https://mcp.fal.ai/mcp-relay',
				'auth'            => 'oauth',
				'tools'           => array( 'search_models', 'get_model_schema', 'get_pricing', 'search_docs', 'recommend_model' ),
				'run_cap'         => 0.5,
				'run_cap_rule'    => 'price_before_run',
				'require_run_cap' => true,
				'external'        => array(
					'purpose'     => 'Lets an AI provider look up fal.ai models and prices through the fal.ai connector (needs a sign-in, off by default; tools that start paid model runs are not allowed by default).',
					'data'        => 'Search terms and model names the AI provider sends to the connector.',
					'terms_url'   => 'https://fal.ai/terms',
					'privacy_url' => 'https://fal.ai/privacy',
				),
			),
			'yep'    => array(
				'name'         => 'Yep',
				'url'          => '',
				'auth'         => 'bearer',
				'tools'        => array(),
				'run_cap'      => 0.0,
				'run_cap_rule' => '',
				'external'     => array(
					'purpose'     => 'Lets an AI provider search the web through a Yep connector (off by default, needs your address, token and limits).',
					'data'        => 'Search terms the AI provider sends to the connector.',
					'terms_url'   => 'https://yep.com/',
					'privacy_url' => 'https://yep.com/',
				),
			),
		);
		/**
		 * Filters the curated connector services.
		 *
		 * @param array<string,array<string,mixed>> $list Service key => definition (see Catalog::services()).
		 */
		$filtered = apply_filters( 'factchecker_connector_catalog', $list );
		return is_array( $filtered ) ? $filtered : $list;
	}

	/**
	 * One service by key, or null (also for the free "custom" connector).
	 *
	 * @param string $key Service key.
	 * @return array<string,mixed>|null
	 */
	public static function get( string $key ): ?array {
		$all = self::services();
		return isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Key of the service behind an address (host match), or empty when unknown.
	 *
	 * @param string $url Server address.
	 */
	public static function key_for_url( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return '';
		}
		foreach ( self::services() as $key => $def ) {
			$own = strtolower( (string) wp_parse_url( (string) ( $def['url'] ?? '' ), PHP_URL_HOST ) );
			if ( '' === $own ) {
				continue;
			}
			$root = (string) preg_replace( '/^(mcp|api|www)\./', '', $own );
			if ( $host === $own || $host === $root || str_ends_with( $host, '.' . $root ) ) {
				return (string) $key;
			}
		}
		return '';
	}
}
