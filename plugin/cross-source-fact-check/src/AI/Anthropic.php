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

	private const ENDPOINT = 'https://api.anthropic.com/v1/messages';
	private const VERSION  = '2026-10-21';
	private const MCP_BETA = 'mcp-client-2026-11-21';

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
			'api_key'      => array( __( 'API key', 'cross-source-fact-check' ), 'password', '' ),
			'model'        => array( __( 'Model', 'cross-source-fact-check' ), 'text', 'claude-opus-5-5' ),
			'effort'       => array( __( 'Effort (low, medium, high)', 'cross-source-fact-check' ), 'text', 'medium' ),
			'workspace_id' => array( __( 'Workspace ID (optional, only for keys tied to a workspace)', 'cross-source-fact-check' ), 'text', '' ),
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
		$config = Tools::config( $this->connection );
		if ( null === $config ) {
			throw new AiException( esc_html__( 'Tools are not set up.', 'cross-source-fact-check' ) );
		}
		Tools::count( $this->connection );
		$log    = array();
		$answer = $this->guarded(
			function () use ( $system, $user, $schema, $config, &$log ): array {
				$data = $this->request( $system, $user, $schema, $config );
				$use  = is_array( $data ) ? (array) ( $data['usage'] ?? array() ) : array();
				$log  = is_array( $data ) ? Tools::log_from_blocks( (array) ( $data['content'] ?? array() ), $this->connection ) : array();
				return array( self::parse( $data ), $this->cost( (int) ( $use['input_tokens'] ?? 0 ), (int) ( $use['output_tokens'] ?? 0 ) ) );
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
				return array( self::parse( $data ), $this->cost( (int) ( $use['input_tokens'] ?? 0 ), (int) ( $use['output_tokens'] ?? 0 ) ) );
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
	 * @param array<string,mixed>|null $tools Tool settings (see Tools::config()) or null.
	 * @return mixed Decoded response.
	 * @throws AiException On failure.
	 */
	private function request( string $system, string $user, array $schema, ?array $tools = null ) {
		$headers = $this->headers();
		$extra   = array();
		if ( $tools ) {
			$headers['anthropic-beta'] .= ',' . self::MCP_BETA;
			$extra                      = array(
				'mcp_servers' => array(
					array(
						'type'                => 'url',
						'url'                 => $tools['url'],
						'name'                => $tools['name'],
						'authorization_token' => $tools['token'],
					),
				),
				'tools'       => array(
					array(
						'type'            => 'mcp_toolset',
						'mcp_server_name' => $tools['name'],
						'default_config'  => array( 'enabled' => false ),
						'configs'         => array_fill_keys( $tools['tools'], array( 'enabled' => true ) ),
					),
				),
			);
		}
		return Http::ok(
			'POST',
			self::ENDPOINT,
			$headers,
			$extra + array(
				'model'         => $this->setting( 'model' ),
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
		$model = $this->setting( 'model' );
		Http::ok( 'GET', 'https://api.anthropic.com/v1/models/' . rawurlencode( $model ), $this->headers(), null, 15 );
		/* translators: %s: model name */
		return sprintf( __( 'Key valid, model %s available.', 'cross-source-fact-check' ), $model );
	}
}
