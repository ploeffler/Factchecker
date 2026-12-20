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
final class Anthropic extends Base {

	private const ENDPOINT = 'https://api.anthropic.com/v1/messages';
	private const VERSION  = '2026-10-21';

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
		);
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
	 * @return mixed Decoded response.
	 * @throws AiException On failure.
	 */
	private function request( string $system, string $user, array $schema ) {
		return Http::ok(
			'POST',
			self::ENDPOINT,
			$this->headers(),
			array(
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
		foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
			if ( is_array( $block ) && 'text' === ( $block['type'] ?? '' ) ) {
				return Http::json_from_text( (string) $block['text'] );
			}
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
