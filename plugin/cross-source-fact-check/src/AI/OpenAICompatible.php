<?php
/**
 * Any server speaking the OpenAI Chat Completions API (LM Studio, vLLM,
 * llama.cpp server, OpenRouter, Mistral, …).
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Status;

defined( 'ABSPATH' ) || exit;

/**
 * OpenAI-compatible provider with configurable base URL.
 */
class OpenAICompatible extends Base {

	/** {@inheritDoc} */
	public static function id(): string {
		return 'openai_compatible';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return __( 'OpenAI-compatible', 'cross-source-fact-check' );
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'base_url' => array( __( 'Base URL (ends with /v1)', 'cross-source-fact-check' ), 'url', 'http://localhost:1234/v1' ),
			'api_key'  => array( __( 'API key (if needed)', 'cross-source-fact-check' ), 'password', '' ),
			'model'    => array( __( 'Model', 'cross-source-fact-check' ), 'text', '' ),
			'free'     => array(
				__( 'Free of charge (own server): runs without a limit', 'cross-source-fact-check' ),
				'select',
				'0',
				array(
					'0' => __( 'No, it costs money', 'cross-source-fact-check' ),
					'1' => __( 'Yes, free or local', 'cross-source-fact-check' ),
				),
			),
		);
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => __( 'OpenAI-compatible server at the address you enter', 'cross-source-fact-check' ),
			'purpose'     => __( 'Checks and grouping decisions.', 'cross-source-fact-check' ),
			'data'        => __( 'Titles and texts of the reports of an event and the check instructions.', 'cross-source-fact-check' ),
			'terms_url'   => '',
			'privacy_url' => '',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		return self::legacy_connection();
	}

	/** {@inheritDoc} */
	public function status( Connection $c ): Status {
		$self = new static( $c );
		return $self->run_status(
			function () use ( $self ): array {
				$model = $self->setting( 'model' );
				$data  = Http::ok( 'GET', $self->base() . '/models' . ( static::id() === 'openai' && '' !== $model ? '/' . rawurlencode( $model ) : '' ), $self->headers(), null, 8 );
				$found = null;
				if ( is_array( $data ) && isset( $data['data'] ) && '' !== $model ) {
					$found = in_array( $model, array_column( (array) $data['data'], 'id' ), true );
					if ( false === $found && static::id() === 'openai_compatible' && count( (array) $data['data'] ) > 0 ) {
						/* translators: %s: model name */
						throw new AiException( esc_html( sprintf( __( 'Server reachable, but model %s is not offered.', 'cross-source-fact-check' ), $model ) ) );
					}
				}
				return array(
					'model' => '' !== $model ? $model : null,
					'quota' => $self->own_quota( '1' === $self->setting( 'free' ) ),
				);
			},
			static::paid() && '1' !== $self->setting( 'free' )
		);
	}

	/**
	 * Request headers.
	 *
	 * @return array<string,string>
	 */
	protected function headers(): array {
		$key = $this->setting( 'api_key' );
		return '' === $key ? array() : array( 'Authorization' => 'Bearer ' . $key );
	}

	/**
	 * Base URL without trailing slash.
	 */
	protected function base(): string {
		return untrailingslashit( $this->setting( 'base_url' ) );
	}

	/** {@inheritDoc} */
	public function complete( string $system, string $user, array $schema ): array {
		return $this->guarded(
			function () use ( $system, $user, $schema ): array {
				$data = $this->chat( $system, $user, $schema );
				$use  = is_array( $data ) ? (array) ( $data['usage'] ?? array() ) : array();
				return array( self::parse( $data ), $this->cost( (int) ( $use['prompt_tokens'] ?? 0 ), (int) ( $use['completion_tokens'] ?? 0 ) ) );
			},
			$this->estimate( $system, $user )
		);
	}

	/**
	 * Sends the chat completion request.
	 *
	 * @param string              $system System prompt.
	 * @param string              $user   User prompt.
	 * @param array<string,mixed> $schema JSON schema.
	 * @return mixed Decoded response.
	 * @throws AiException On failure.
	 */
	private function chat( string $system, string $user, array $schema ) {
		$body                  = array(
			'model'           => $this->setting( 'model' ),
			'messages'        => array(
				array(
					'role'    => 'system',
					'content' => $system,
				),
				array(
					'role'    => 'user',
					'content' => $user,
				),
			),
			'response_format' => array(
				'type'        => 'json_schema',
				'json_schema' => array(
					'name'   => 'factchecker',
					'strict' => true,
					'schema' => $schema,
				),
			),
		);
		list( $status, $data ) = Http::request( 'POST', $this->base() . '/chat/completions', $this->headers(), $body, 600 );
		if ( 400 === $status ) {
			// Some compatible servers know only plain JSON mode.
			$body['response_format']         = array( 'type' => 'json_object' );
			$body['messages'][0]['content'] .= "\n\nAnswer only with JSON following this schema:\n" . wp_json_encode( $schema );
			$data                            = Http::ok( 'POST', $this->base() . '/chat/completions', $this->headers(), $body, 600 );
		} elseif ( $status < 200 || $status >= 300 ) {
			throw new AiException( esc_html( sprintf( 'HTTP %d', $status ) ) );
		}
		return $data;
	}

	/**
	 * Extracts the JSON answer from a chat completion.
	 *
	 * @param mixed $data Decoded response.
	 * @return array<mixed>
	 * @throws AiException When the answer is missing or refused.
	 */
	public static function parse( $data ): array {
		$message = is_array( $data ) ? ( $data['choices'][0]['message'] ?? null ) : null;
		if ( ! is_array( $message ) ) {
			throw new AiException( esc_html__( 'Empty answer.', 'cross-source-fact-check' ) );
		}
		if ( ! empty( $message['refusal'] ) ) {
			/* translators: %s: refusal message */
			throw new AiException( esc_html( sprintf( __( 'Declined: %s', 'cross-source-fact-check' ), $message['refusal'] ) ) );
		}
		return Http::json_from_text( (string) ( $message['content'] ?? '' ) );
	}

	/** {@inheritDoc} */
	public function test(): string {
		$data = Http::ok( 'GET', $this->base() . '/models', $this->headers(), null, 15 );
		/* translators: %d: number of models */
		return sprintf( __( 'Connected, %d models available.', 'cross-source-fact-check' ), count( (array) ( $data['data'] ?? array() ) ) );
	}
}
