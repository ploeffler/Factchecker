<?php
/**
 * Local models through Ollama's native API (default in the Docker stack).
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Ollama provider. Uses /api/chat with a JSON schema in "format" and thinking off,
 * which keeps small models fast on CPU.
 */
final class Ollama implements Provider {

	/** {@inheritDoc} */
	public static function id(): string {
		return 'ollama';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return __( 'Ollama (local)', 'cross-source-fact-check' );
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'base_url' => array( __( 'Server URL', 'cross-source-fact-check' ), 'url', 'http://ollama:11434' ),
			'model'    => array( __( 'Model', 'cross-source-fact-check' ), 'text', 'qwen3.5:4b' ),
		);
	}

	/**
	 * Server URL without trailing slash.
	 */
	private function base(): string {
		return untrailingslashit( Settings::get( self::class, 'base_url' ) );
	}

	/** {@inheritDoc} */
	public function complete( string $system, string $user, array $schema ): array {
		$data = Http::ok(
			'POST',
			$this->base() . '/api/chat',
			array(),
			array(
				'model'    => Settings::get( self::class, 'model' ),
				'stream'   => false,
				'think'    => false,
				'format'   => $schema,
				'options'  => array( 'temperature' => 0 ),
				'messages' => array(
					array(
						'role'    => 'system',
						'content' => $system,
					),
					array(
						'role'    => 'user',
						'content' => $user,
					),
				),
			),
			600
		);
		return self::parse( $data );
	}

	/**
	 * Extracts the JSON answer from an /api/chat response.
	 *
	 * @param mixed $data Decoded response.
	 * @return array<mixed>
	 * @throws AiException When the answer is missing.
	 */
	public static function parse( $data ): array {
		$text = is_array( $data ) ? ( $data['message']['content'] ?? null ) : null;
		if ( ! is_string( $text ) ) {
			throw new AiException( esc_html__( 'Ollama: empty answer.', 'cross-source-fact-check' ) );
		}
		return Http::json_from_text( $text );
	}

	/** {@inheritDoc} */
	public function test(): string {
		$data  = Http::ok( 'GET', $this->base() . '/api/tags', array(), null, 15 );
		$model = Settings::get( self::class, 'model' );
		$names = array_column( (array) ( $data['models'] ?? array() ), 'name' );
		if ( ! in_array( $model, $names, true ) ) {
			/* translators: %s: model name */
			throw new AiException( esc_html( sprintf( __( 'Ollama is reachable, but model %s is not loaded.', 'cross-source-fact-check' ), $model ) ) );
		}
		/* translators: %s: model name */
		return sprintf( __( 'Ollama is reachable, model %s is loaded.', 'cross-source-fact-check' ), $model );
	}
}
