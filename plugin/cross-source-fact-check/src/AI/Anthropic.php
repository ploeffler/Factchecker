<?php
/**
 * Anthropic Claude through the Messages API.
 *
 * Raw HTTP via the WordPress HTTP API, so the plugin ZIP needs no Composer
 * dependencies at runtime.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Anthropic provider with structured JSON output.
 */
final class Anthropic extends Base implements ToolCapable {

	private const ENDPOINT    = 'https://api.anthropic.com/v1/messages';
	private const VERSION     = '2026-10-21';
	private const MCP_BETA    = 'mcp-client-2026-11-21';
	private const AGENTS_BETA = 'managed-agents-2026-04-01';
	private const API         = 'https://api.anthropic.com';

	/** {@inheritDoc} */
	public static function id(): string {
		return 'anthropic';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return 'Anthropic (Claude)';
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'api_key'       => array( __( 'API key', 'cross-source-fact-check' ), 'password', '' ),
			'model'         => array( __( 'Model for checks', 'cross-source-fact-check' ), 'text', 'claude-sonnet-5-5' ),
			'model_routine' => array( __( 'Model for routine tasks (grouping borderline cases, names)', 'cross-source-fact-check' ), 'text', 'claude-haiku-5-5' ),
			'model_hard'    => array( __( 'Model for hard cases (second look at conflicts and held checks)', 'cross-source-fact-check' ), 'text', 'claude-opus-5-5' ),
			'effort'        => array( __( 'Effort (low, medium, high)', 'cross-source-fact-check' ), 'text', 'medium' ),
			'workspace_id'  => array( __( 'Workspace ID (optional, only for keys tied to a workspace)', 'cross-source-fact-check' ), 'text', '' ),
		) + Tools::fields();
	}

	/**
	 * Request headers.
	 *
	 * @return array<string,string>
	 */
	private function headers(): array {
		return self::build_headers( $this->setting( 'api_key' ), $this->setting( 'workspace_id' ) );
	}

	/** {@inheritDoc} */
	public function tools_ready(): bool {
		return Tools::ready( $this->connection );
	}

	/** {@inheritDoc} */
	public function complete_with_tools( string $system, string $user, array $schema ): array {
		$config = Tools::start( $this->connection );
		if ( ! $config ) {
			throw new AiException( esc_html__( 'Tools are not set up.', 'cross-source-fact-check' ) );
		}
		$log    = array();
		$answer = $this->guarded(
			function () use ( $system, $user, $schema, $config, &$log ): array {
				$data = $this->request( $system . "\n\n" . Tools::rules( $config ), $user, $schema, $config );
				$use  = is_array( $data ) ? (array) ( $data['usage'] ?? array() ) : array();
				$log  = is_array( $data ) ? Tools::log_from_blocks( (array) ( $data['content'] ?? array() ), $this->connection ) : array();
				$cost = $this->cost( (int) ( $use['input_tokens'] ?? 0 ), (int) ( $use['output_tokens'] ?? 0 ) );
				Tools::settle( $this->connection, $config, $cost, $log );
				return array( self::parse( $data ), $cost, array( (int) ( $use['input_tokens'] ?? 0 ), (int) ( $use['output_tokens'] ?? 0 ), 0 ) );
			},
			$this->estimate( $system, $user )
		);
		return array(
			'answer' => $answer,
			'tools'  => $log,
		);
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => 'Anthropic API (https://api.anthropic.com)',
			'purpose'     => __( 'Checks and grouping decisions by the Claude models.', 'cross-source-fact-check' ),
			'data'        => __( 'Titles and texts of the reports of an event and the check instructions.', 'cross-source-fact-check' ),
			'terms_url'   => 'https://www.anthropic.com/legal/commercial-terms',
			'privacy_url' => 'https://www.anthropic.com/legal/privacy',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		return self::legacy_connection();
	}

	/** {@inheritDoc} */
	public function status( Connection $c ): Status {
		$self = new self( $c );
		return $self->run_status(
			function () use ( $self ): array {
				$kind = self::key_kind( $self->setting( 'api_key' ) );
				if ( 'admin' === $kind ) {
					throw new AiException( esc_html__( 'This is an Admin key. It manages the organization but cannot call Claude. Use a normal API key from the Console.', 'cross-source-fact-check' ) );
				}
				if ( 'subscription' === $kind ) {
					throw new AiException( esc_html__( 'This looks like a subscription sign-in token. The plugin needs an API key from the Console.', 'cross-source-fact-check' ) );
				}
				$model = $self->setting( 'model' );
				$data  = Http::ok( 'GET', 'https://api.anthropic.com/v1/models/' . rawurlencode( $model ), $self->headers(), null, 8 );
				$id    = is_array( $data ) ? (string) ( $data['display_name'] ?? $data['id'] ?? $model ) : $model;
				$ws    = $self->setting( 'workspace_id' );
				return array(
					'model'   => $id,
					'account' => '' !== $ws ? 'Workspace ' . $ws : null,
					'quota'   => $self->own_quota(),
				);
			}
		);
	}

	/**
	 * Kind of key from its prefix, checked locally. The prefix is neither stored nor shown.
	 *
	 * @param string $key API key.
	 * @return string empty|admin|subscription|standard.
	 */
	public static function key_kind( string $key ): string {
		$key = trim( $key );
		if ( '' === $key ) {
			return 'empty';
		}
		if ( str_starts_with( $key, 'sk-ant-admin01-' ) ) {
			return 'admin';
		}
		if ( str_starts_with( $key, 'sk-ant-oat' ) ) {
			return 'subscription';
		}
		return 'standard';
	}

	/**
	 * Names of the capabilities a model supports, from the models list.
	 *
	 * @param array<mixed> $model Model entry.
	 * @return array<int,string>
	 */
	public static function capabilities( array $model ): array {
		$out = array();
		foreach ( (array) ( $model['capabilities'] ?? array() ) as $name => $value ) {
			if ( true === $value || ( is_array( $value ) && ! empty( $value['supported'] ) ) ) {
				$out[] = (string) $name;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Reads what the key can do. Only read calls, no tokens used; nothing is created.
	 *
	 * @return array<string,mixed> Result, see keys below; also stored by the caller.
	 */
	public function inspect(): array {
		$now    = time();
		$kind   = self::key_kind( $this->setting( 'api_key' ) );
		$result = array(
			'checked'      => $now,
			'kind'         => $kind,
			'valid'        => null,
			'http'         => null,
			'models'       => null,
			'model'        => $this->setting( 'model' ),
			'model_found'  => null,
			'capabilities' => array(),
			'retires_at'   => '',
			'agents'       => 'unknown',
			'environments' => 'unknown',
			'rate'         => array(),
		);
		if ( 'empty' === $kind || 'admin' === $kind || 'subscription' === $kind ) {
			return $result; // Nothing is sent: an admin or subscription token cannot call Claude here.
		}
		$headers = $this->headers();
		try {
			list( $status, $data, $received ) = Http::request_full( 'GET', self::API . '/v1/models?limit=1000', $headers, null, 15 );
		} catch ( AiException $e ) {
			$result['error'] = Base::friendly( \Factchecker\Connections\Secrets::mask( $e->getMessage(), $this->connection ) );
			return $result;
		}
		$result['http']  = $status;
		$result['valid'] = $status >= 200 && $status < 300;
		$result['rate']  = self::rate_limits( $received );
		if ( $result['valid'] ) {
			$list                  = is_array( $data ) ? (array) ( $data['data'] ?? array() ) : array();
			$result['models']      = count( $list );
			$result['model_found'] = false;
			foreach ( $list as $model ) {
				if ( is_array( $model ) && ( $model['id'] ?? '' ) === $result['model'] ) {
					$result['model_found']  = true;
					$result['capabilities'] = self::capabilities( $model );
					$result['retires_at']   = (string) ( $model['retires_at'] ?? '' );
				}
			}
			$beta                   = $headers;
			$beta['anthropic-beta'] = self::AGENTS_BETA;
			foreach ( array(
				'agents'       => '/v1/agents?limit=1',
				'environments' => '/v1/environments?limit=1',
			) as $field => $path ) {
				try {
					list( $code, , $received ) = Http::request_full( 'GET', self::API . $path, $beta, null, 15 );
				} catch ( AiException $e ) {
					continue;
				}
				$result[ $field ] = $code >= 200 && $code < 300 ? 'yes' : ( in_array( $code, array( 401, 403, 404 ), true ) ? 'no' : 'unknown' );
				$result['rate']   = $result['rate'] + self::rate_limits( $received );
			}
		}
		return $result;
	}

	/**
	 * The anthropic-ratelimit-* headers of a response.
	 *
	 * @param array<string,string> $headers Headers, names in lower case.
	 * @return array<string,string>
	 */
	public static function rate_limits( array $headers ): array {
		$out = array();
		foreach ( $headers as $name => $value ) {
			if ( str_starts_with( $name, 'anthropic-ratelimit-' ) ) {
				$out[ $name ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Whether a model retires within $days (or already has), from its retires_at date.
	 *
	 * @param string $retires_at Date or timestamp, empty when none.
	 * @param int    $days       Warning window.
	 * @param int    $now        Time.
	 */
	public static function retires_soon( string $retires_at, int $days = 90, int $now = 0 ): bool {
		$time = '' !== $retires_at ? strtotime( $retires_at ) : false;
		return false !== $time && $time <= ( $now ? $now : time() ) + $days * DAY_IN_SECONDS;
	}

	/**
	 * Request headers; the workspace header only when a workspace ID is set.
	 *
	 * @param string $api_key      API key.
	 * @param string $workspace_id Workspace ID or empty.
	 * @return array<string,string>
	 */
	public static function build_headers( string $api_key, string $workspace_id = '' ): array {
		$headers = array(
			'x-api-key'         => $api_key,
			'anthropic-version' => self::VERSION,
			'anthropic-beta'    => 'server-side-fallback-2026-07-01',
		);
		$id      = trim( $workspace_id );
		if ( '' !== $id ) {
			$headers['anthropic-workspace-id'] = $id;
		}
		return $headers;
	}

	/** {@inheritDoc} */
	public function complete( string $system, string $user, array $schema ): array {
		return $this->guarded(
			function () use ( $system, $user, $schema ): array {
				$data = $this->request( $system, $user, $schema );
				$use  = is_array( $data ) ? (array) ( $data['usage'] ?? array() ) : array();
				return array( self::parse( $data ), $this->cost( (int) ( $use['input_tokens'] ?? 0 ), (int) ( $use['output_tokens'] ?? 0 ) ), array( (int) ( $use['input_tokens'] ?? 0 ), (int) ( $use['output_tokens'] ?? 0 ), 0 ) );
			},
			$this->estimate( $system, $user )
		);
	}

	/**
	 * Sends the Messages API request.
	 *
	 * @param string              $system System prompt.
	 * @param string              $user   User prompt.
	 * @param array<string,mixed> $schema JSON schema.
	 * @param array<mixed>|null $tools One config (see Tools::config()) or a list of configs (see Tools::usable()), or null.
	 * @return mixed Decoded response.
	 * @throws AiException On failure.
	 */
	private function request( string $system, string $user, array $schema, ?array $tools = null ) {
		$headers = $this->headers();
		$extra   = array();
		if ( $tools ) {
			$tools                      = isset( $tools['url'] ) ? array( $tools ) : $tools; // One config or a list.
			$headers['anthropic-beta'] .= ',' . self::MCP_BETA;
			$extra                      = array(
				'mcp_servers' => array(),
				'tools'       => array(),
			);
			foreach ( $tools as $server ) {
				$extra['mcp_servers'][] = array(
					'type'                => 'url',
					'url'                 => $server['url'],
					'name'                => $server['name'],
					'authorization_token' => $server['token'],
				);
				$extra['tools'][]       = array(
					'type'            => 'mcp_toolset',
					'mcp_server_name' => $server['name'],
					'default_config'  => array( 'enabled' => false ),
					'configs'         => array_fill_keys( $server['tools'], array( 'enabled' => true ) ),
				);
			}
		}
		return Http::ok(
			'POST',
			self::ENDPOINT,
			$headers,
			$extra + array(
				'model'         => $this->model(),
				'max_tokens'    => 16000,
				'system'        => $system,
				'messages'      => array(
					array(
						'role'    => 'user',
						'content' => $user,
					),
				),
				'output_config' => array(
					'effort' => $this->setting( 'effort' ),
					'format' => array(
						'type'   => 'json_schema',
						'schema' => $schema,
					),
				),
				// Routes safety-classifier refusals to a suitable fallback model.
				'fallbacks'     => 'default',
			),
			600
		);
	}

	/**
	 * Extracts the JSON answer from a Messages API response.
	 *
	 * @param mixed $data Decoded response.
	 * @return array<mixed>
	 * @throws AiException On refusal, truncation or missing text.
	 */
	public static function parse( $data ): array {
		if ( ! is_array( $data ) ) {
			throw new AiException( esc_html__( 'Claude: empty answer.', 'cross-source-fact-check' ) );
		}
		$stop = $data['stop_reason'] ?? '';
		if ( 'refusal' === $stop ) {
			/* translators: %s: refusal category */
			throw new AiException( esc_html( sprintf( __( 'Claude declined: %s', 'cross-source-fact-check' ), $data['stop_details']['category'] ?? '' ) ) );
		}
		if ( 'max_tokens' === $stop ) {
			throw new AiException( esc_html__( 'Claude: answer cut off (max_tokens).', 'cross-source-fact-check' ) );
		}
		$texts = array();
		foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
			if ( is_array( $block ) && 'text' === ( $block['type'] ?? '' ) ) {
				$texts[] = (string) $block['text'];
			}
		}
		if ( $texts ) {
			// Without tools there is one text block. With tools the model may talk before it answers: the last one is the answer.
			return Http::json_from_text( (string) end( $texts ) );
		}
		throw new AiException( esc_html__( 'Claude: no text block in the answer.', 'cross-source-fact-check' ) );
	}

	/** {@inheritDoc} */
	public function test(): string {
		$kind = self::key_kind( $this->setting( 'api_key' ) );
		if ( 'admin' === $kind ) {
			throw new AiException( esc_html__( 'This is an Admin key. It manages the organization but cannot call Claude. Use a normal API key from the Console.', 'cross-source-fact-check' ) );
		}
		if ( 'subscription' === $kind ) {
			throw new AiException( esc_html__( 'This looks like a subscription sign-in token. The plugin needs an API key from the Console.', 'cross-source-fact-check' ) );
		}
		$model = $this->setting( 'model' );
		Http::ok( 'GET', 'https://api.anthropic.com/v1/models/' . rawurlencode( $model ), $this->headers(), null, 15 );
		/* translators: %s: model name */
		return sprintf( __( 'Key valid, model %s available.', 'cross-source-fact-check' ), $model );
	}
}
