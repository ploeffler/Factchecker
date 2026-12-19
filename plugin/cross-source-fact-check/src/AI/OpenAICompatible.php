<?php
/**
 * Any server speaking the OpenAI Chat Completions API (LM Studio, vLLM,
 * llama.cpp server, OpenRouter, Mistral, …).
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

defined( 'ABSPATH' ) || exit;

/**
 * OpenAI-compatible provider with configurable base URL.
 */
class OpenAICompatible implements Provider {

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
		);
	}

	/**
	 * Request headers.
	 *
	 * @return array<string,string>
	 */
	protected function headers(): array {
		$key = Settings::get( static::class, 'api_key' );
		return '' === $key ? array() : array( 'Authorization' => 'Bearer ' . $key );
	}

	/**
	 * Base URL without trailing slash.
	 */
	protected function base(): string {
		return untrailingslashit( Settings::get( static::class, 'base_url' ) );
	}

	/** {@inheritDoc} */
	public function complete( string $system, string $user, array $schema ): array {
		$body                  = array(
			'model'           => Settings::get( static::class, 'model' ),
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
			$body['messages'][0]['content'] .= "\n\nAntworte ausschließlich mit JSON nach diesem Schema:\n" . wp_json_encode( $schema );
			$data                            = Http::ok( 'POST', $this->base() . '/chat/completions', $this->headers(), $body, 600 );
		} elseif ( $status < 200 || $status >= 300 ) {
			throw new AiException( esc_html( sprintf( 'HTTP %d', $status ) ) );
		}
		return self::parse( $data );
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
