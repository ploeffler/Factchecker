<?php
/**
 * Local models through Ollama's native API (default in the Docker stack).
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Status;
use Factchecker\Mcp\Loop;
use Factchecker\Mcp\ToolChat;

defined( 'ABSPATH' ) || exit;

/**
 * Ollama provider. Uses /api/chat with a JSON schema in "format" and thinking off,
 * which keeps small models fast on CPU.
 */
final class Ollama extends Base implements ToolCapable, ToolChat {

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
			'base_url'      => array( __( 'Server URL', 'cross-source-fact-check' ), 'url', 'http://ollama:11434' ),
			'model'         => array( __( 'Model for checks', 'cross-source-fact-check' ), 'text', 'qwen3.5:4b' ),
			'model_routine' => array( __( 'Model for routine tasks (empty = same as checks)', 'cross-source-fact-check' ), 'text', '' ),
			'model_hard'    => array( __( 'Model for hard cases (empty = same as checks)', 'cross-source-fact-check' ), 'text', '' ),
			'connectors'    => Tools::fields()['connectors'],
		);
	}

	/** {@inheritDoc} */
	public static function paid(): bool {
		return false;
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => 'Ollama (' . __( 'your own server', 'cross-source-fact-check' ) . ')',
			'purpose'     => __( 'Checks and grouping decisions by a local model.', 'cross-source-fact-check' ),
			'data'        => __( 'Titles and texts of the reports of an event. Runs on your infrastructure.', 'cross-source-fact-check' ),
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
		$self = new self( $c );
		return $self->run_status(
			function () use ( $self ): array {
				$data  = Http::ok( 'GET', $self->base() . '/api/tags', array(), null, 8 );
				$model = $self->setting( 'model' );
				if ( ! in_array( $model, array_column( (array) ( $data['models'] ?? array() ), 'name' ), true ) ) {
					/* translators: %s: model name */
					throw new AiException( esc_html( sprintf( __( 'Ollama is reachable, but model %s is not loaded.', 'cross-source-fact-check' ), $model ) ) );
				}
				return array(
					'model' => $model,
					'quota' => $self->own_quota( true ),
				);
			},
			false
		);
	}

	/**
	 * Server URL without trailing slash.
	 */
	private function base(): string {
		return untrailingslashit( $this->setting( 'base_url' ) );
	}

	/** {@inheritDoc} */
	public function complete( string $system, string $user, array $schema ): array {
		return $this->guarded(
			function () use ( $system, $user, $schema ): array {
				$data = $this->chat( $system, $user, $schema );
				return array( self::parse( $data ), 0.0, array( (int) ( is_array( $data ) ? ( $data['prompt_eval_count'] ?? 0 ) : 0 ), (int) ( is_array( $data ) ? ( $data['eval_count'] ?? 0 ) : 0 ), 0 ) );
			},
			0.0
		);
	}

	/**
	 * Sends the /api/chat request.
	 *
	 * @param string              $system System prompt.
	 * @param string              $user   User prompt.
	 * @param array<string,mixed> $schema JSON schema.
	 * @return mixed Decoded response.
	 * @throws AiException On failure.
	 */
	private function chat( string $system, string $user, array $schema ) {
		return Http::ok(
			'POST',
			$this->base() . '/api/chat',
			array(),
			array(
				'model'    => $this->model(),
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
	}

	/** {@inheritDoc} */
	public function tools_ready(): bool {
		return Tools::ready( $this->connection );
	}

	/** {@inheritDoc} */
	public function complete_with_tools( string $system, string $user, array $schema ): array {
		$out = $this->guarded(
			function () use ( $system, $user, $schema ): array {
				$run = Loop::run( $this, $this->connection, $system, $user, $schema );
				return array( $run, 0.0, array( $run['tokens'][0], $run['tokens'][1], 0 ) );
			},
			0.0
		);
		return array(
			'answer' => $out['answer'],
			'tools'  => $out['tools'],
		);
	}

	/** {@inheritDoc} */
	public function tool_round( array $messages, array $functions ): array {
		$data    = Http::ok( 'POST', $this->base() . '/api/chat', array(), $this->tool_body( $messages, $functions, null ), 600 );
		$message = is_array( $data ) && is_array( $data['message'] ?? null ) ? $data['message'] : array();
		$calls   = array();
		foreach ( (array) ( $message['tool_calls'] ?? array() ) as $i => $call ) {
			$fn   = is_array( $call ) ? (array) ( $call['function'] ?? array() ) : array();
			$args = $fn['arguments'] ?? array();
			if ( is_string( $args ) ) {
				$args = json_decode( $args, true );
			}
			if ( '' !== (string) ( $fn['name'] ?? '' ) ) {
				$calls[] = array(
					'id'   => (string) ( $call['id'] ?? 'call_' . $i ),
					'name' => (string) $fn['name'],
					'args' => is_array( $args ) ? $args : array(),
				);
			}
		}
		return array(
			'message' => $message,
			'content' => (string) ( $message['content'] ?? '' ),
			'calls'   => $calls,
			'tokens'  => array( (int) ( $data['prompt_eval_count'] ?? 0 ), (int) ( $data['eval_count'] ?? 0 ) ),
		);
	}

	/** {@inheritDoc} */
	public function tool_result( string $id, string $name, string $text ): array {
		return array(
			'role'      => 'tool',
			'tool_name' => $name,
			'content'   => $text,
		);
	}

	/** {@inheritDoc} */
	public function tool_final( array $messages, array $schema ): array {
		$data = Http::ok( 'POST', $this->base() . '/api/chat', array(), $this->tool_body( $messages, array(), $schema ), 600 );
		return array(
			'answer' => self::parse( $data ),
			'tokens' => array( (int) ( $data['prompt_eval_count'] ?? 0 ), (int) ( $data['eval_count'] ?? 0 ) ),
		);
	}

	/**
	 * Body of an /api/chat request in the tool loop.
	 *
	 * @param array<int,array<string,mixed>> $messages  Messages.
	 * @param array<int,array<string,mixed>> $functions Function definitions (empty = none).
	 * @param array<string,mixed>|null       $schema    Answer schema or null.
	 * @return array<string,mixed>
	 */
	private function tool_body( array $messages, array $functions, ?array $schema ): array {
		$body = array(
			'model'    => $this->model(),
			'stream'   => false,
			'think'    => false,
			'options'  => array( 'temperature' => 0 ),
			'messages' => $messages,
		);
		if ( $functions ) {
			$body['tools'] = array_map(
				static fn( array $f ): array => array(
					'type'     => 'function',
					'function' => $f,
				),
				$functions
			);
		}
		if ( null !== $schema ) {
			$body['format'] = $schema;
		}
		return $body;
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
		$model = $this->setting( 'model' );
		$names = array_column( (array) ( $data['models'] ?? array() ), 'name' );
		if ( ! in_array( $model, $names, true ) ) {
			/* translators: %s: model name */
			throw new AiException( esc_html( sprintf( __( 'Ollama is reachable, but model %s is not loaded.', 'cross-source-fact-check' ), $model ) ) );
		}
		/* translators: %s: model name */
		return sprintf( __( 'Ollama is reachable, model %s is loaded.', 'cross-source-fact-check' ), $model );
	}
}
