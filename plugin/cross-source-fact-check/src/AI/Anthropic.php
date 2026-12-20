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

defined( 'ABSPATH' ) || exit;

/**
 * Anthropic provider with structured JSON output.
 */
final class Anthropic implements Provider {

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
		return self::build_headers( Settings::get( self::class, 'api_key' ), Settings::get( self::class, 'workspace_id' ) );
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
		$data = Http::ok(
			'POST',
			self::ENDPOINT,
			$this->headers(),
			array(
				'model'         => Settings::get( self::class, 'model' ),
				'max_tokens'    => 16000,
				'system'        => $system,
				'messages'      => array(
					array(
						'role'    => 'user',
						'content' => $user,
					),
				),
				'output_config' => array(
					'effort' => Settings::get( self::class, 'effort' ),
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
		return self::parse( $data );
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
		$model = Settings::get( self::class, 'model' );
		Http::ok( 'GET', 'https://api.anthropic.com/v1/models/' . rawurlencode( $model ), $this->headers(), null, 15 );
		/* translators: %s: model name */
		return sprintf( __( 'Key valid, model %s available.', 'cross-source-fact-check' ), $model );
	}
}
