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
use Factchecker\Connections\Secrets;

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
			'mcp_enabled' => array(
				__( 'Tools (MCP): let the provider use a connector', 'cross-source-fact-check' ),
				'select',
				'0',
				array(
					'0' => __( 'Off', 'cross-source-fact-check' ),
					'1' => __( 'On', 'cross-source-fact-check' ),
				),
			),
			'mcp_url'     => array( __( 'Tools (MCP): server address (https)', 'cross-source-fact-check' ), 'url', '' ),
			'mcp_name'    => array( __( 'Tools (MCP): name of the server', 'cross-source-fact-check' ), 'text', 'tools' ),
			'mcp_token'   => array( __( 'Tools (MCP): bearer token (no OAuth)', 'cross-source-fact-check' ), 'password', '' ),
			'mcp_tools'   => array( __( 'Tools (MCP): allowed tools, comma separated (only these can run)', 'cross-source-fact-check' ), 'text', '' ),
			'mcp_per_day' => array( __( 'Tools (MCP): checks with tools per day (0 = off)', 'cross-source-fact-check' ), 'text', '0' ),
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
	 * Complete tool settings of a connection, or null when tools must not run.
	 *
	 * @param Connection $c Connection.
	 * @return array{url:string,name:string,token:string,tools:string[],per_day:int}|null
	 */
	public static function config( Connection $c ): ?array {
		if ( '1' !== $c->get( 'mcp_enabled' ) ) {
			return null;
		}
		$url   = $c->get( 'mcp_url' );
		$token = $c->get( 'mcp_token' );
		$tools = self::allowed( $c->get( 'mcp_tools' ) );
		$limit = max( 0, (int) $c->get( 'mcp_per_day' ) );
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || '' === $token || ! $tools || $limit < 1 ) {
			return null;
		}
		$name = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $c->get( 'mcp_name', 'tools' ) );
		return array(
			'url'     => $url,
			'name'    => '' !== $name ? $name : 'tools',
			'token'   => $token,
			'tools'   => $tools,
			'per_day' => $limit,
		);
	}

	/**
	 * Checks with tools made today.
	 *
	 * @param Connection $c Connection.
	 */
	public static function used_today( Connection $c ): int {
		$data = (array) get_option( self::USAGE_OPTION, array() );
		return ( $data['day'] ?? '' ) === gmdate( 'Y-m-d' ) ? (int) ( $data[ $c->id ] ?? 0 ) : 0;
	}

	/**
	 * Counts one check with tools.
	 *
	 * @param Connection $c Connection.
	 */
	public static function count( Connection $c ): void {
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
		return null !== $config && self::used_today( $c ) < $config['per_day'];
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
