<?php
/**
 * Settings, daily counter and log of tool (MCP) use. Tools are off by default,
 * need an https address, a bearer token, an allow-list and a daily limit.
 *
 * Findings of tools are hints only. Evidence counts only from texts the plugin
 * stored itself: Checker::verify() checks every quote against them.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Currency;
use Factchecker\Connections\Secrets;
use Factchecker\Connectors\Budget;
use Factchecker\Connectors\Connector;
use Factchecker\Connectors\Repository as ConnectorRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Helpers for providers that implement ToolCapable.
 */
final class Tools {

	public const USAGE_OPTION = 'factchecker_mcp_usage';

	/**
	 * Fields every tool-capable provider adds.
	 *
	 * @return array<string,array<mixed>>
	 */
	public static function fields(): array {
		return array(
			'connectors'     => array( __( 'Connectors of this connection (ids, comma separated, at most three)', 'cross-source-fact-check' ), 'text', '' ),
			'mcp_enabled'    => array(
				__( 'Tools (MCP): let the provider use a connector', 'cross-source-fact-check' ),
				'select',
				'0',
				array(
					'0' => __( 'Off', 'cross-source-fact-check' ),
					'1' => __( 'On', 'cross-source-fact-check' ),
				),
			),
			'mcp_url'        => array( __( 'Tools (MCP): server address (https)', 'cross-source-fact-check' ), 'url', '' ),
			'mcp_name'       => array( __( 'Tools (MCP): name of the server', 'cross-source-fact-check' ), 'text', 'tools' ),
			'mcp_token'      => array( __( 'Tools (MCP): bearer token (no OAuth)', 'cross-source-fact-check' ), 'password', '' ),
			'mcp_tools'      => array( __( 'Tools (MCP): allowed tools, comma separated (only these can run)', 'cross-source-fact-check' ), 'text', '' ),
			'mcp_per_day'    => array( __( 'Tools (MCP): checks with tools per day (0 = off)', 'cross-source-fact-check' ), 'text', '0' ),
			'mcp_max_calls'  => array( __( 'Tools (MCP): most tool calls in one check (0 = off)', 'cross-source-fact-check' ), 'text', '5' ),
			'mcp_cost_limit' => array( __( 'Tools (MCP): cost limit per day in the currency of this site (checks with tools; 0 or empty = tools stay off)', 'cross-source-fact-check' ), 'text', '' ),
			'mcp_run_cap'    => array( __( 'Tools (MCP): highest price of one service run in US dollars (told to the model; Apify: maxTotalChargeUsd)', 'cross-source-fact-check' ), 'text', '0.5' ),
		);
	}

	/**
	 * Names of the allowed tools.
	 *
	 * @param string $names_text Comma, space or line separated.
	 * @return string[]
	 */
	public static function allowed( string $names_text ): array {
		$names = preg_split( '/[\s,;]+/', $names_text ) ?: array();
		return array_values( array_unique( array_filter( array_map( static fn( string $n ): string => (string) preg_replace( '/[^A-Za-z0-9_.\-]/', '', $n ), $names ) ) ) );
	}

	/**
	 * Complete settings of every connector assigned to a connection (the old mcp_* fields count as one
	 * connector until the migration moved them). Connectors that are off or incomplete are left out.
	 *
	 * @param Connection $c Connection.
	 * @return array<int,array{id:string,url:string,name:string,token:string,tools:string[],per_day:int,max_calls:int,cost_limit_usd:float,run_cap:float}>
	 */
	public static function configs( Connection $c ): array {
		$list = array();
		foreach ( ConnectorRepository::assigned( $c ) as $k ) {
			$config = $k->config();
			if ( null !== $config ) {
				$list[] = $config;
			}
		}
		if ( $list ) {
			return $list;
		}
		$legacy = self::legacy_config( $c );
		return null === $legacy ? array() : array( $legacy );
	}

	/**
	 * The configs that still have room today (own limits and the total limit of all connectors).
	 *
	 * @param Connection $c Connection.
	 * @return array<int,array{id:string,url:string,name:string,token:string,tools:string[],per_day:int,max_calls:int,cost_limit_usd:float,run_cap:float}>
	 */
	public static function usable( Connection $c ): array {
		$configs = self::configs( $c );
		if ( $configs && '' === $configs[0]['id'] ) { // The old mcp_* fields.
			return self::legacy_used( $c ) < $configs[0]['per_day'] && self::legacy_cost( $c ) < $configs[0]['cost_limit_usd'] ? $configs : array();
		}
		$list = array();
		foreach ( ConnectorRepository::assigned( $c ) as $k ) {
			$config = $k->config();
			if ( null !== $config && Budget::allows( $k ) ) {
				$list[] = $config;
			}
		}
		return self::unique_names( $list );
	}

	/**
	 * Starts a check with tools: the connectors with room today, each counted as one check. Empty when none may run.
	 *
	 * @param Connection $c Connection.
	 * @return array<int,array{id:string,url:string,name:string,token:string,tools:string[],per_day:int,max_calls:int,cost_limit_usd:float,run_cap:float}>
	 */
	public static function start( Connection $c ): array {
		$configs = self::usable( $c );
		if ( $configs && '' === $configs[0]['id'] ) {
			self::count( $c );
			return $configs;
		}
		foreach ( $configs as $config ) {
			$k = ConnectorRepository::get( $config['id'] );
			if ( $k ) {
				Budget::count( $k );
			}
		}
		return $configs;
	}

	/**
	 * Books the cost of a check with tools: the old fields as before, connectors by their share of the
	 * tool calls in the log (no calls: evenly), an approximation.
	 *
	 * @param Connection                       $c       Connection.
	 * @param array<int,array<string,mixed>>   $configs Result of start().
	 * @param float                            $usd     Cost in US dollars.
	 * @param array<int,array<string,mixed>>   $log     Tool log (field "server" = name of the server).
	 */
	public static function settle( Connection $c, array $configs, float $usd, array $log ): void {
		if ( ! $configs ) {
			return;
		}
		if ( '' === $configs[0]['id'] ) {
			self::add_cost( $c, $usd );
			return;
		}
		$calls = array();
		foreach ( $configs as $config ) {
			$calls[ $config['id'] ] = count( array_filter( $log, static fn( $e ): bool => is_array( $e ) && ( $e['server'] ?? '' ) === $config['name'] ) );
		}
		$sum = array_sum( $calls );
		foreach ( $configs as $config ) {
			$k = ConnectorRepository::get( $config['id'] );
			if ( $k ) {
				Budget::add_cost( $k, $usd * ( $sum > 0 ? $calls[ $config['id'] ] / $sum : 1 / count( $configs ) ) );
			}
		}
	}

	/**
	 * Gives every server a different name (two connectors may share one): later ones get the connector id.
	 *
	 * @param array<int,array<string,mixed>> $configs Configs.
	 * @return array<int,array<string,mixed>>
	 */
	private static function unique_names( array $configs ): array {
		$seen = array();
		foreach ( $configs as $i => $config ) {
			$name = (string) $config['name'];
			if ( isset( $seen[ $name ] ) ) {
				$name = substr( $name . '-' . (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $config['id'] ), 0, 64 );
			}
			$seen[ $name ]         = true;
			$configs[ $i ]['name'] = $name;
		}
		return $configs;
	}

	/**
	 * The first connector of a connection that is complete and has room today, else the first complete one.
	 * Until providers use several servers (see configs()) this is the one connector they use.
	 *
	 * @param Connection $c Connection.
	 */
	private static function primary( Connection $c ): ?Connector {
		$first = null;
		foreach ( ConnectorRepository::assigned( $c ) as $k ) {
			if ( null === $k->config() ) {
				continue;
			}
			if ( Budget::allows( $k ) ) {
				return $k;
			}
			$first ??= $k;
		}
		return $first;
	}

	/**
	 * Complete tool settings of a connection (its first usable connector), or null when tools must not run.
	 *
	 * @param Connection $c Connection.
	 * @return array{id:string,url:string,name:string,token:string,tools:string[],per_day:int,max_calls:int,cost_limit_usd:float,run_cap:float}|null
	 */
	public static function config( Connection $c ): ?array {
		$k = self::primary( $c );
		return $k ? $k->config() : self::legacy_config( $c );
	}

	/**
	 * Settings from the mcp_* fields of the connection itself (1.9), or null.
	 *
	 * @param Connection $c Connection.
	 * @return array{id:string,url:string,name:string,token:string,tools:string[],per_day:int,max_calls:int,cost_limit_usd:float,run_cap:float}|null
	 */
	private static function legacy_config( Connection $c ): ?array {
		if ( '1' !== $c->get( 'mcp_enabled' ) ) {
			return null;
		}
		$url   = $c->get( 'mcp_url' );
		$token = $c->get( 'mcp_token' );
		$tools = self::allowed( $c->get( 'mcp_tools' ) );
		$limit = max( 0, (int) $c->get( 'mcp_per_day' ) );
		$max   = max( 0, (int) $c->get( 'mcp_max_calls', '5' ) );
		$cost  = self::cost_limit_usd( $c );
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || '' === $token || ! $tools || $limit < 1 || $max < 1 || $cost <= 0 ) {
			return null; // Without all limits (checks, calls, cost) the service stays off.
		}
		$name = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $c->get( 'mcp_name', 'tools' ) );
		return array(
			'id'             => '',
			'url'            => $url,
			'name'           => '' !== $name ? $name : 'tools',
			'token'          => $token,
			'tools'          => $tools,
			'per_day'        => $limit,
			'max_calls'      => $max,
			'cost_limit_usd' => $cost,
			'run_cap'        => max( 0.0, (float) str_replace( ',', '.', $c->get( 'mcp_run_cap', '0.5' ) ) ),
		);
	}

	/**
	 * Daily cost limit of the tools in US dollars, from the amount entered in the site currency (an approximation).
	 *
	 * @param Connection $c Connection.
	 */
	public static function cost_limit_usd( Connection $c ): float {
		$amount = (float) str_replace( ',', '.', $c->get( 'mcp_cost_limit' ) );
		return $amount > 0 ? Currency::to_usd( $amount, Currency::code(), Currency::rate() ) : 0.0;
	}

	/**
	 * Cost of checks with tools today in US dollars.
	 *
	 * @param Connection $c Connection.
	 */
	public static function cost_today( Connection $c ): float {
		$k = self::primary( $c );
		return $k ? Budget::cost_today( $k ) : self::legacy_cost( $c );
	}

	/**
	 * Cost of checks with the old mcp_* fields today in US dollars.
	 *
	 * @param Connection $c Connection.
	 */
	private static function legacy_cost( Connection $c ): float {
		$data = (array) get_option( self::USAGE_OPTION, array() );
		return ( $data['day'] ?? '' ) === gmdate( 'Y-m-d' ) ? (float) ( $data['usd'][ $c->id ] ?? 0 ) : 0.0;
	}

	/**
	 * Adds the cost of one check with tools.
	 *
	 * @param Connection $c   Connection.
	 * @param float      $usd Cost in US dollars.
	 */
	public static function add_cost( Connection $c, float $usd ): void {
		$k = self::primary( $c );
		if ( $k ) {
			Budget::add_cost( $k, $usd );
			return;
		}
		$data = (array) get_option( self::USAGE_OPTION, array() );
		if ( ( $data['day'] ?? '' ) !== gmdate( 'Y-m-d' ) ) {
			$data = array( 'day' => gmdate( 'Y-m-d' ) );
		}
		$data['usd'][ $c->id ] = (float) ( $data['usd'][ $c->id ] ?? 0 ) + max( 0.0, $usd );
		update_option( self::USAGE_OPTION, $data, false );
	}

	/**
	 * Instruction added to the prompt of a check with tools: the limits the model should keep. One shared cap
	 * of calls for all servers (the lowest of their settings).
	 *
	 * @param array<string,mixed> $config One config, or a list of configs (see usable()).
	 */
	public static function rules( array $config ): string {
		$configs = isset( $config['url'] ) ? array( $config ) : $config;
		$max     = 0;
		foreach ( $configs as $one ) {
			$max = 0 === $max ? (int) $one['max_calls'] : min( $max, (int) $one['max_calls'] );
		}
		$text = sprintf( 'You may call tools at most %d times in total. ', $max );
		foreach ( $configs as $one ) {
			if ( $one['run_cap'] > 0 ) {
				$text .= sprintf( 'When a tool of the server "%1$s" starts a paid service run, limit its price to %2$s US dollars (for Apify actors set callOptions.maxTotalChargeUsd to that value, not in the actor input). ', (string) $one['name'], rtrim( rtrim( number_format( (float) $one['run_cap'], 4, '.', '' ), '0' ), '.' ) );
			}
		}
		return trim( $text );
	}

	/**
	 * Today's use as text lines for the backend: checks, calls and cost in the site currency (an approximation).
	 *
	 * @param Connection $c Connection.
	 * @return string
	 */
	public static function usage_line( Connection $c ): string {
		$config = self::config( $c );
		if ( null === $config ) {
			return __( 'Tools are off or not complete: they need https address, token, allowed tools, checks per day, calls per check and a cost limit.', 'cross-source-fact-check' );
		}
		/* translators: 1: checks today, 2: checks allowed, 3: cost so far (approx.), 4: cost limit (approx.) */
		return sprintf( __( 'Today: %1$d of %2$d checks with tools, %3$s of %4$s (approximate, converted from US dollars).', 'cross-source-fact-check' ), self::used_today( $c ), $config['per_day'], Currency::format_usd( self::cost_today( $c ) ), Currency::format_usd( $config['cost_limit_usd'] ) );
	}

	/**
	 * Checks with tools made today.
	 *
	 * @param Connection $c Connection.
	 */
	public static function used_today( Connection $c ): int {
		$k = self::primary( $c );
		return $k ? Budget::used_today( $k ) : self::legacy_used( $c );
	}

	/**
	 * Checks with the old mcp_* fields today.
	 *
	 * @param Connection $c Connection.
	 */
	private static function legacy_used( Connection $c ): int {
		$data = (array) get_option( self::USAGE_OPTION, array() );
		return ( $data['day'] ?? '' ) === gmdate( 'Y-m-d' ) ? (int) ( $data[ $c->id ] ?? 0 ) : 0;
	}

	/**
	 * Counts one check with tools.
	 *
	 * @param Connection $c Connection.
	 */
	public static function count( Connection $c ): void {
		$k = self::primary( $c );
		if ( $k ) {
			Budget::count( $k );
			return;
		}
		$data = (array) get_option( self::USAGE_OPTION, array() );
		if ( ( $data['day'] ?? '' ) !== gmdate( 'Y-m-d' ) ) {
			$data = array( 'day' => gmdate( 'Y-m-d' ) );
		}
		$data[ $c->id ] = (int) ( $data[ $c->id ] ?? 0 ) + 1;
		update_option( self::USAGE_OPTION, $data, false );
	}

	/**
	 * Tools may run now: complete settings and the daily limit not reached.
	 *
	 * @param Connection $c Connection.
	 */
	public static function ready( Connection $c ): bool {
		$config = self::config( $c );
		return null !== $config && self::used_today( $c ) < $config['per_day'] && self::cost_today( $c ) < $config['cost_limit_usd'] && ( '' === $config['id'] || Budget::total_allows() );
	}

	/**
	 * Log of tool calls from the content blocks of a Messages API answer.
	 *
	 * @param array<int,mixed> $content Content blocks.
	 * @param Connection       $c       Connection (to mask its secrets).
	 * @return array<int,array<string,mixed>>
	 */
	public static function log_from_blocks( array $content, Connection $c ): array {
		$log = array();
		foreach ( $content as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( 'mcp_tool_use' === ( $block['type'] ?? '' ) ) {
				$log[ (string) ( $block['id'] ?? count( $log ) ) ] = array(
					'tool'    => (string) ( $block['name'] ?? '' ),
					'server'  => (string) ( $block['server_name'] ?? '' ),
					'input'   => self::short( Secrets::mask( (string) wp_json_encode( $block['input'] ?? array() ), $c ), 300 ),
					'ok'      => true,
					'excerpt' => '',
					'urls'    => array(),
				);
			} elseif ( 'mcp_tool_result' === ( $block['type'] ?? '' ) ) {
				$id         = (string) ( $block['tool_use_id'] ?? '' );
				$text       = self::block_text( $block['content'] ?? '' );
				$row        = $log[ $id ] ?? array(
					'tool'   => '',
					'server' => '',
					'input'  => '',
				);
				$log[ $id ] = array_merge(
					$row,
					array(
						'ok'      => empty( $block['is_error'] ),
						'excerpt' => self::short( Secrets::mask( $text, $c ), 300 ),
						'urls'    => self::urls( $text ),
					)
				);
			}
		}
		return array_values( $log );
	}

	/**
	 * Log of tool calls from the output items of a Responses API answer (type mcp_call).
	 *
	 * @param array<int,mixed> $output Output items.
	 * @param Connection       $c      Connection (to mask its secrets).
	 * @return array<int,array<string,mixed>>
	 */
	public static function log_from_responses( array $output, Connection $c ): array {
		$log = array();
		foreach ( $output as $item ) {
			if ( ! is_array( $item ) || 'mcp_call' !== ( $item['type'] ?? '' ) ) {
				continue;
			}
			$text  = self::block_text( $item['output'] ?? '' );
			$log[] = array(
				'tool'    => (string) ( $item['name'] ?? '' ),
				'server'  => (string) ( $item['server_label'] ?? '' ),
				'input'   => self::short( Secrets::mask( is_string( $item['arguments'] ?? '' ) ? (string) ( $item['arguments'] ?? '' ) : (string) wp_json_encode( $item['arguments'] ), $c ), 300 ),
				'ok'      => empty( $item['error'] ),
				'excerpt' => self::short( Secrets::mask( '' !== $text ? $text : (string) ( is_scalar( $item['error'] ?? '' ) ? ( $item['error'] ?? '' ) : '' ), $c ), 300 ),
				'urls'    => self::urls( $text ),
			);
		}
		return $log;
	}

	/**
	 * Web addresses found by tools that are not among the stored sources: only hints, "source to check".
	 *
	 * @param array<int,array<string,mixed>>  $log     Tool log.
	 * @param array<int,array<string,mixed>> $sources Stored sources (with "url").
	 * @return string[]
	 */
	public static function hints( array $log, array $sources ): array {
		$known = array_map( static fn( array $s ): string => (string) ( $s['url'] ?? '' ), $sources );
		$out   = array();
		foreach ( $log as $entry ) {
			foreach ( (array) ( $entry['urls'] ?? array() ) as $url ) {
				if ( ! in_array( $url, $known, true ) && ! in_array( $url, $out, true ) ) {
					$out[] = $url;
				}
			}
		}
		return array_slice( $out, 0, 20 );
	}

	/**
	 * Text of a tool result content (string or list of blocks).
	 *
	 * @param mixed $content Content.
	 */
	private static function block_text( $content ): string {
		if ( is_string( $content ) ) {
			return $content;
		}
		$parts = array();
		foreach ( (array) $content as $block ) {
			if ( is_array( $block ) && isset( $block['text'] ) ) {
				$parts[] = (string) $block['text'];
			}
		}
		return implode( "\n", $parts );
	}

	/**
	 * Distinct http(s) addresses in a text.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function urls( string $text ): array {
		preg_match_all( '#https?://[^\s"\'<>)\]]+#i', $text, $m );
		return array_slice( array_values( array_unique( array_map( static fn( string $u ): string => rtrim( $u, '.,;' ), $m[0] ) ) ), 0, 10 );
	}

	/**
	 * Cuts a text.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 */
	private static function short( string $text, int $max ): string {
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max ) . '…' : $text;
	}
}
