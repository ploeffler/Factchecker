<?php
/**
 * Which services hang on an AI provider as connectors (MCP), read-only.
 *
 * The check lists tools only; it makes no model call and costs nothing. What a
 * connector reports is a hint about the setup, never evidence.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

use Factchecker\Connections\Connection;
use Factchecker\Connectors\Connector;
use Factchecker\Connectors\Repository as ConnectorRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the connector set-up of a provider connection and matches it to services.
 */
final class Connectors {

	public const KIND = 'connectors';

	/**
	 * Known services by host fragment. Extend with the filter factchecker_connector_services.
	 *
	 * @return array<string,string> Host fragment => service name.
	 */
	public static function services(): array {
		$map = array(
			'apify.com'  => 'Apify',
			'tavily.com' => 'Tavily',
			'fal.ai'     => 'fal.ai',
			'fal.run'    => 'fal.ai',
			'yep.com'    => 'Yep',
			'openai.com' => 'OpenAI',
		);
		$ext = apply_filters( 'factchecker_connector_services', $map );
		return is_array( $ext ) ? $ext : $map;
	}

	/**
	 * Name of the service behind an address, or empty when unknown.
	 *
	 * @param string $url Server address.
	 */
	public static function service_for_url( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return '';
		}
		foreach ( self::services() as $fragment => $name ) {
			$fragment = strtolower( (string) $fragment );
			if ( $host === $fragment || str_ends_with( $host, '.' . $fragment ) ) {
				return (string) $name;
			}
		}
		return '';
	}

	/**
	 * Reads the connectors of an AI connection (assigned connectors; the old mcp_* fields while not migrated) and counts their tools.
	 *
	 * @param Connection $c Connection.
	 * @return array<string,mixed>
	 */
	public static function inspect_tools( Connection $c ): array {
		$result = array(
			'checked' => time(),
			'mode'    => 'settings',
			'servers' => array(),
		);
		foreach ( ConnectorRepository::assigned( $c ) as $k ) {
			$result['servers'][] = self::inspect_connector( $k );
		}
		if ( ! $result['servers'] && '1' === $c->get( 'mcp_enabled' ) && '' !== trim( $c->get( 'mcp_url' ) ) ) {
			$result['servers'][] = self::inspect_server( $c->get( 'mcp_name', 'tools' ), trim( $c->get( 'mcp_url' ) ), $c->get( 'mcp_token' ), Tools::allowed( $c->get( 'mcp_tools' ) ), max( 0, (int) $c->get( 'mcp_per_day' ) ), true );
		}
		if ( ! $result['servers'] ) {
			$result['mode'] = 'none';
		}
		return $result;
	}

	/**
	 * Checks one connector: lists its tools (free of charge) and collects warnings.
	 *
	 * @param Connector $k Connector.
	 * @return array<string,mixed> Server entry (see lines()).
	 */
	public static function inspect_connector( Connector $k ): array {
		$entry = self::inspect_server( '' !== $k->name ? $k->name : 'tools', trim( $k->url ), $k->token, $k->allowed(), $k->per_day, $k->enabled );
		if ( ! $k->enabled ) {
			$entry['warnings'][] = 'off';
		}
		if ( $k->max_calls < 1 || $k->cost_limit_usd() <= 0 ) {
			$entry['warnings'][] = 'no_limit';
		}
		$entry['warnings'] = array_values( array_unique( $entry['warnings'] ) );
		return $entry;
	}

	/**
	 * Like inspect_connector() without any network call: only what the settings say.
	 *
	 * @param Connector $k Connector.
	 * @return array<string,mixed>
	 */
	public static function inspect_connector_offline( Connector $k ): array {
		$allowed = $k->allowed();
		$entry   = array(
			'name'     => $k->name,
			'host'     => (string) wp_parse_url( $k->url, PHP_URL_HOST ),
			'service'  => self::service_for_url( $k->url ),
			'allowed'  => count( $allowed ),
			'per_day'  => $k->per_day,
			'tools'    => null,
			'missing'  => array(),
			'write'    => self::write_tools( $allowed ),
			'status'   => 'unknown',
			'warnings' => array(),
		);
		if ( '' === $entry['service'] ) {
			$entry['warnings'][] = 'unknown_service';
		}
		if ( ! $allowed ) {
			$entry['warnings'][] = 'empty_allow';
		}
		if ( $k->per_day < 1 || $k->max_calls < 1 || $k->cost_limit_usd() <= 0 ) {
			$entry['warnings'][] = 'no_limit';
		}
		if ( $entry['write'] ) {
			$entry['warnings'][] = 'write_tools';
		}
		return $entry;
	}

	/**
	 * Names of tools that look as if they change something (delete, create, update, send ...).
	 *
	 * @param string[] $names Tool names.
	 * @return string[]
	 */
	public static function write_tools( array $names ): array {
		$out = array();
		foreach ( $names as $name ) {
			$words = preg_split( '/[-_.\s]+|(?<=[a-z0-9])(?=[A-Z])/', $name ) ?: array();
			foreach ( $words as $word ) {
				if ( in_array( strtolower( $word ), array( 'delete', 'remove', 'create', 'update', 'send', 'write', 'post', 'put', 'edit', 'publish', 'drop' ), true ) ) {
					$out[] = $name;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Checks one server by address and token.
	 *
	 * @param string   $name    Server name.
	 * @param string   $url     Address.
	 * @param string   $token   Bearer token.
	 * @param string[] $allowed Allowed tools.
	 * @param int      $per_day Checks per day.
	 * @param bool     $enabled Switched on (a server that is off is not listed, only described).
	 * @return array<string,mixed>
	 */
	private static function inspect_server( string $name, string $url, string $token, array $allowed, int $per_day, bool $enabled ): array {
		$service  = self::service_for_url( $url );
		$warnings = array();
		if ( '' === $service ) {
			$warnings[] = 'unknown_service';
		}
		if ( ! $allowed ) {
			$warnings[] = 'empty_allow';
		}
		if ( $per_day < 1 ) {
			$warnings[] = 'no_limit';
		}
		$write = self::write_tools( $allowed );
		if ( $write ) {
			$warnings[] = 'write_tools';
		}
		$server = array(
			'name'     => $name,
			'host'     => (string) wp_parse_url( $url, PHP_URL_HOST ),
			'service'  => $service,
			'allowed'  => count( $allowed ),
			'per_day'  => $per_day,
			'tools'    => null,
			'missing'  => array(),
			'write'    => $write,
			'status'   => 'unknown',
			'warnings' => $warnings,
		);
		if ( ! $enabled && '' === $url ) {
			return $server;
		}
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			$server['status'] = 'not_https';
		} elseif ( '' === $token ) {
			$server['status'] = 'no_token';
		} else {
			$listed           = self::list_tools( $url, $token );
			$server['status'] = $listed['status'];
			if ( null !== $listed['tools'] ) {
				$server['tools']   = count( $listed['tools'] );
				$server['missing'] = array_values( array_diff( $allowed, $listed['tools'] ) );
				if ( $server['missing'] ) {
					$server['warnings'][] = 'missing_tools';
				}
			}
		}
		return $server;
	}

	/**
	 * Asks an MCP server for its tool names (initialize, then tools/list; free of charge).
	 *
	 * @param string     $url   Server address.
	 * @param string     $token Bearer token.
	 * @return array{status:string,tools:?array<int,string>}
	 */
	public static function list_tools( string $url, string $token ): array {
		$headers = array(
			'Authorization' => 'Bearer ' . $token,
			'Accept'        => 'application/json, text/event-stream',
		);
		try {
			$init = self::rpc(
				$url,
				$headers,
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => 'initialize',
					'params'  => array(
						'protocolVersion' => '2025-03-26',
						'capabilities'    => new \stdClass(),
						'clientInfo'      => array(
							'name'    => 'factchecker',
							'version' => '1',
						),
					),
				)
			);
			if ( in_array( $init['status'], array( 401, 403 ), true ) ) {
				return array(
					'status' => 'rejected',
					'tools'  => null,
				);
			}
			if ( '' !== $init['session'] ) {
				$headers['Mcp-Session-Id'] = $init['session'];
			}
			if ( $init['status'] >= 200 && $init['status'] < 300 ) {
				self::rpc(
					$url,
					$headers,
					array(
						'jsonrpc' => '2.0',
						'method'  => 'notifications/initialized',
					)
				);
			}
			$list = self::rpc(
				$url,
				$headers,
				array(
					'jsonrpc' => '2.0',
					'id'      => 2,
					'method'  => 'tools/list',
				)
			);
		} catch ( AiException $e ) {
			unset( $e );
			return array(
				'status' => 'unreachable',
				'tools'  => null,
			);
		}
		if ( in_array( $list['status'], array( 401, 403 ), true ) ) {
			return array(
				'status' => 'rejected',
				'tools'  => null,
			);
		}
		$names = self::tool_names( $list['data'] );
		if ( $list['status'] < 200 || $list['status'] >= 300 || null === $names ) {
			return array(
				'status' => 'unusable',
				'tools'  => null,
			);
		}
		return array(
			'status' => $names ? 'ok' : 'empty',
			'tools'  => $names,
		);
	}

	/**
	 * One JSON-RPC post. The answer may be plain JSON or a server-sent event.
	 *
	 * @param string              $url     Address.
	 * @param array<string,string> $headers Headers.
	 * @param array<string,mixed> $payload Message.
	 * @return array{status:int,data:mixed,session:string}
	 * @throws AiException On network errors.
	 */
	private static function rpc( string $url, array $headers, array $payload ): array {
		list( $status, $data, $received, $raw ) = Http::request_full( 'POST', $url, $headers, $payload, 30 );
		if ( ! is_array( $data ) && '' !== $raw ) {
			$data = self::from_event_stream( $raw );
		}
		return array(
			'status'  => $status,
			'data'    => $data,
			'session' => (string) ( $received['mcp-session-id'] ?? '' ),
		);
	}

	/**
	 * The JSON message in a text/event-stream body (last "data:" line that decodes).
	 *
	 * @param string $raw Body.
	 * @return array<mixed>|null
	 */
	public static function from_event_stream( string $raw ): ?array {
		$found = null;
		foreach ( preg_split( '/\r?\n/', $raw ) ?: array() as $line ) {
			if ( str_starts_with( $line, 'data:' ) ) {
				$decoded = json_decode( trim( substr( $line, 5 ) ), true );
				if ( is_array( $decoded ) ) {
					$found = $decoded;
				}
			}
		}
		return $found;
	}

	/**
	 * Tool names in a tools/list answer, or null when the answer is no list.
	 *
	 * @param mixed $data Decoded answer.
	 * @return array<int,string>|null
	 */
	public static function tool_names( $data ): ?array {
		if ( ! is_array( $data ) || ! isset( $data['result']['tools'] ) || ! is_array( $data['result']['tools'] ) ) {
			return null;
		}
		$names = array();
		foreach ( $data['result']['tools'] as $tool ) {
			if ( is_array( $tool ) && '' !== (string) ( $tool['name'] ?? '' ) ) {
				$names[] = (string) $tool['name'];
			}
		}
		return $names;
	}

	/**
	 * Normalised connector entries from what an OpenHands agent reports.
	 *
	 * @param array<mixed> $answer Agent answer {"servers":[{"name":"","tools":[""]}]}.
	 * @return array<string,mixed>
	 */
	public static function from_agent_report( array $answer ): array {
		$result = array(
			'checked' => time(),
			'mode'    => 'agent',
			'servers' => array(),
		);
		foreach ( (array) ( $answer['servers'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry ) || '' === trim( (string) ( $entry['name'] ?? '' ) ) ) {
				continue;
			}
			$name                = trim( (string) $entry['name'] );
			$result['servers'][] = array(
				'name'     => $name,
				'host'     => '',
				'service'  => self::service_for_name( $name ),
				'allowed'  => null,
				'per_day'  => null,
				'tools'    => is_array( $entry['tools'] ?? null ) ? count( $entry['tools'] ) : null,
				'names'    => is_array( $entry['tools'] ?? null ) ? array_values( array_filter( array_map( 'strval', $entry['tools'] ) ) ) : array(),
				'missing'  => array(),
				'status'   => 'reported',
				'warnings' => array(),
			);
		}
		if ( ! $result['servers'] ) {
			$result['mode'] = 'none';
		}
		return $result;
	}

	/**
	 * Service for a server name given by an agent (e.g. "apify", "tavily-mcp").
	 *
	 * @param string $name Name.
	 */
	public static function service_for_name( string $name ): string {
		$name = strtolower( $name );
		foreach ( array_unique( array_values( self::services() ) ) as $service ) {
			$key = strtolower( preg_replace( '/[^a-z0-9]/i', '', (string) $service ) );
			if ( '' !== $key && str_contains( preg_replace( '/[^a-z0-9]/', '', $name ), $key ) ) {
				return (string) $service;
			}
		}
		return '';
	}

	/**
	 * Plain lines of a stored result for the provider tab.
	 *
	 * @param array<string,mixed> $r Result.
	 * @return array<int,array{0:string,1:string}> [kind ok|warn|bad|info, text].
	 */
	public static function lines( array $r ): array {
		$lines = array();
		$mode  = (string) ( $r['mode'] ?? 'none' );
		if ( 'unsupported' === $mode ) {
			return array( array( 'info', __( 'This provider has no connector (MCP) support in the plugin.', 'cross-source-fact-check' ) ) );
		}
		if ( 'unreadable' === $mode ) {
			return array( array( 'info', (string) ( $r['note'] ?? __( 'The connectors cannot be read.', 'cross-source-fact-check' ) ) ) );
		}
		if ( 'none' === $mode || empty( $r['servers'] ) ) {
			return array( array( 'info', __( 'No connector linked.', 'cross-source-fact-check' ) ) );
		}
		foreach ( (array) $r['servers'] as $s ) {
			$service = '' !== (string) $s['service'] ? (string) $s['service'] : __( 'unknown', 'cross-source-fact-check' );
			$tools   = null === ( $s['tools'] ?? null ) ? '' : ' (' . sprintf( /* translators: %d: number of tools */ _n( '%d tool', '%d tools', (int) $s['tools'], 'cross-source-fact-check' ), (int) $s['tools'] ) . ')';
			$host    = '' !== (string) ( $s['host'] ?? '' ) ? ' · ' . $s['host'] : '';
			$kind    = in_array( $s['status'], array( 'ok', 'reported' ), true ) ? 'ok' : 'info';
			if ( in_array( $s['status'], array( 'rejected', 'unreachable', 'unusable', 'not_https', 'no_token' ), true ) ) {
				$kind = 'bad';
			}
			$lines[] = array( $kind, $service . ' – ' . (string) $s['name'] . $host . $tools . ': ' . self::status_text( (string) $s['status'] ) );
			foreach ( (array) ( $s['warnings'] ?? array() ) as $code ) {
				$lines[] = array( 'warn', self::warning_text( (string) $code, $s ) );
			}
		}
		return $lines;
	}

	/**
	 * One-line summary for the overview, e.g. "Apify (4 tools)".
	 *
	 * @param array<string,mixed>|null $r Result.
	 */
	public static function summary( ?array $r ): string {
		if ( ! $r || empty( $r['servers'] ) ) {
			return '';
		}
		$parts = array();
		foreach ( (array) $r['servers'] as $s ) {
			$name    = '' !== (string) $s['service'] ? (string) $s['service'] : (string) $s['name'];
			$parts[] = $name . ( null !== ( $s['tools'] ?? null ) ? ' (' . (int) $s['tools'] . ')' : '' );
		}
		return implode( ', ', $parts );
	}

	/**
	 * Text of a server status.
	 *
	 * @param string $status Status code.
	 */
	private static function status_text( string $status ): string {
		switch ( $status ) {
			case 'ok':
				return __( 'reachable, tools listed', 'cross-source-fact-check' );
			case 'empty':
				return __( 'reachable, but no tools offered', 'cross-source-fact-check' );
			case 'rejected':
				return __( 'token rejected', 'cross-source-fact-check' );
			case 'unreachable':
				return __( 'server not reachable', 'cross-source-fact-check' );
			case 'unusable':
				return __( 'answer is no tool list', 'cross-source-fact-check' );
			case 'not_https':
				return __( 'address is not https', 'cross-source-fact-check' );
			case 'no_token':
				return __( 'token missing', 'cross-source-fact-check' );
			case 'reported':
				return __( 'reported by the agent (not verified)', 'cross-source-fact-check' );
		}
		return __( 'not checked', 'cross-source-fact-check' );
	}

	/**
	 * Text of a warning.
	 *
	 * @param string              $code Warning code.
	 * @param array<string,mixed> $s    Server entry.
	 */
	private static function warning_text( string $code, array $s ): string {
		switch ( $code ) {
			case 'no_limit':
				return __( 'No daily limit is set for checks with tools: the connector will not run, or would run unlimited if one is set later. Set a limit.', 'cross-source-fact-check' );
			case 'empty_allow':
				return __( 'The list of allowed tools is empty: no tool can run.', 'cross-source-fact-check' );
			case 'off':
				return __( 'This connector is switched off.', 'cross-source-fact-check' );
			case 'write_tools':
				/* translators: %s: tool names */
				return sprintf( __( 'These allowed tools look as if they change data (delete, create, update, send): %s. Allow read-only tools only.', 'cross-source-fact-check' ), implode( ', ', (array) ( $s['write'] ?? array() ) ) );
			case 'unknown_service':
				return __( 'The address belongs to no known service. Check what it costs.', 'cross-source-fact-check' );
			case 'missing_tools':
				/* translators: %s: tool names */
				return sprintf( __( 'Allowed but not offered by the server: %s', 'cross-source-fact-check' ), implode( ', ', (array) ( $s['missing'] ?? array() ) ) );
		}
		return $code;
	}
}
