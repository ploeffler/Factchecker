<?php
/**
 * OpenAI API.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

use Factchecker\Connections\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * OpenAI provider: the compatible client with OpenAI's fixed endpoint.
 */
final class OpenAI extends OpenAICompatible implements ToolCapable {

	public const MCP_KIND = 'openai_mcp';

	/** {@inheritDoc} */
	public static function id(): string {
		return 'openai';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return 'OpenAI';
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'api_key'       => array( __( 'API key', 'cross-source-fact-check' ), 'password', '' ),
			'model'         => array( __( 'Model for checks', 'cross-source-fact-check' ), 'text', 'gpt-6.1-terra' ),
			'model_routine' => array( __( 'Model for routine tasks (grouping borderline cases, names)', 'cross-source-fact-check' ), 'text', 'gpt-6-luna' ),
			'model_hard'    => array( __( 'Model for hard cases (second look at conflicts and held checks)', 'cross-source-fact-check' ), 'text', 'gpt-6.2-sol' ),
		) + Tools::fields();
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
				$data = $this->respond( $system . "\n\n" . Tools::rules( $config ), $user, $schema, $config );
				$use  = is_array( $data ) ? (array) ( $data['usage'] ?? array() ) : array();
				$log  = is_array( $data ) ? Tools::log_from_responses( (array) ( $data['output'] ?? array() ), $this->connection ) : array();
				$in   = (int) ( $use['input_tokens'] ?? 0 );
				$out  = (int) ( $use['output_tokens'] ?? 0 );
				$cost = $this->cost( $in, $out );
				Tools::settle( $this->connection, $config, $cost, $log );
				return array( self::parse_response( $data ), $cost, array( $in, $out, (int) ( $use['output_tokens_details']['reasoning_tokens'] ?? 0 ) ) );
			},
			$this->estimate( $system, $user )
		);
		return array(
			'answer' => $answer,
			'tools'  => $log,
		);
	}

	/**
	 * Request body of the Responses API with the MCP tool. The tools run without a question to a
	 * person (require_approval never), but only the names on the allow-list are imported at all.
	 * OpenAI charges tokens only (no extra price per call) for listing and calling tools.
	 *
	 * @param string                    $system Instructions.
	 * @param string                    $user   Input.
	 * @param array<string,mixed>|null  $schema JSON schema of the answer, null for a free answer.
	 * @param array<mixed>             $config One config (see Tools::config()) or a list of configs (see Tools::usable()).
	 * @param int                       $max    Output token cap, 0 = none.
	 * @return array<string,mixed>
	 */
	public function responses_body( string $system, string $user, ?array $schema, array $config, int $max = 0 ): array {
		$servers   = isset( $config['url'] ) ? array( $config ) : $config; // One config or a list.
		$body      = array(
			'model'        => $this->model(),
			'instructions' => $system,
			'input'        => $user,
			'tools'        => array(),
		);
		$max_calls = 0;
		foreach ( $servers as $server ) {
			$body['tools'][] = array(
				'type'             => 'mcp',
				'server_label'     => $server['name'],
				'server_url'       => $server['url'],
				'authorization'    => $server['token'],
				'allowed_tools'    => $server['tools'],
				'require_approval' => 'never',
			);
			$max_calls       = 0 === $max_calls ? (int) $server['max_calls'] : min( $max_calls, (int) $server['max_calls'] );
		}
		if ( null !== $schema ) {
			$body['text'] = array(
				'format' => array(
					'type'   => 'json_schema',
					'name'   => 'factchecker',
					'strict' => true,
					'schema' => $schema,
				),
			);
		}
		if ( $max > 0 ) {
			$body['max_output_tokens'] = $max;
		}
		if ( $max_calls > 0 ) {
			$body['max_tool_calls'] = $max_calls; // Hard cap of the Responses API, shared by all servers.
		}
		return $body;
	}

	/**
	 * Sends the request to the Responses API.
	 *
	 * @param string              $system System prompt.
	 * @param string              $user   User prompt.
	 * @param array<string,mixed>|null $schema JSON schema.
	 * @param array<string,mixed> $config Tool settings.
	 * @param int                 $max    Output token cap.
	 * @return mixed Decoded response.
	 * @throws AiException On failure.
	 */
	private function respond( string $system, string $user, ?array $schema, array $config, int $max = 0 ) {
		return Http::ok( 'POST', $this->base() . '/responses', $this->headers(), $this->responses_body( $system, $user, $schema, $config, $max ), 600 );
	}

	/**
	 * Extracts the JSON answer from a Responses API answer: the last message text.
	 *
	 * @param mixed $data Decoded response.
	 * @return array<mixed>
	 * @throws AiException When the answer is missing, refused or cut off.
	 */
	public static function parse_response( $data ): array {
		if ( ! is_array( $data ) ) {
			throw new AiException( esc_html__( 'Empty answer.', 'cross-source-fact-check' ) );
		}
		if ( 'incomplete' === ( $data['status'] ?? '' ) ) {
			throw new AiException( esc_html__( 'Answer cut off.', 'cross-source-fact-check' ) );
		}
		$text = '';
		foreach ( (array) ( $data['output'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || 'message' !== ( $item['type'] ?? '' ) ) {
				continue;
			}
			foreach ( (array) ( $item['content'] ?? array() ) as $part ) {
				if ( is_array( $part ) && 'refusal' === ( $part['type'] ?? '' ) ) {
					/* translators: %s: refusal message */
					throw new AiException( esc_html( sprintf( __( 'Declined: %s', 'cross-source-fact-check' ), (string) ( $part['refusal'] ?? '' ) ) ) );
				}
				if ( is_array( $part ) && 'output_text' === ( $part['type'] ?? '' ) ) {
					$text = (string) $part['text'];
				}
			}
		}
		if ( '' === $text ) {
			throw new AiException( esc_html__( 'Empty answer.', 'cross-source-fact-check' ) );
		}
		return Http::json_from_text( $text );
	}

	/**
	 * Paid check, only on a button: one small call that imports the allowed tools and answers "OK".
	 * It needs complete settings and runs through the gate, so the limits of the connection apply and
	 * it counts as one check with tools today. Never throws; the result is stored by the caller.
	 *
	 * @return array<string,mixed> checked, status (incomplete|limit|blocked|rejected|error|ok), tools (number imported), tokens, error.
	 */
	public function probe(): array {
		$result = array(
			'checked' => time(),
			'status'  => 'incomplete',
			'tools'   => null,
			'tokens'  => array( 0, 0 ),
			'error'   => '',
		);
		$config = Tools::config( $this->connection );
		if ( null === $config || 'empty' === self::key_kind( $this->setting( 'api_key' ) ) ) {
			return $result;
		}
		if ( Tools::used_today( $this->connection ) >= $config['per_day'] ) {
			$result['status'] = 'limit';
			return $result;
		}
		$closed = \Factchecker\Connections\Gate::check( $this->connection, $this->estimate( 'OK', 'OK' ) );
		if ( null !== $closed ) {
			$result['status'] = 'blocked';
			$result['error']  = \Factchecker\Connections\Gate::reason_text( $closed, $this->connection );
			return $result;
		}
		Tools::count( $this->connection );
		try {
			$data = $this->guarded(
				function () use ( $config ): array {
					$data = $this->respond( 'Reply with the single word OK. Do not call any tool.', 'Check.', null, $config, 16 );
					$use  = is_array( $data ) ? (array) ( $data['usage'] ?? array() ) : array();
					$in   = (int) ( $use['input_tokens'] ?? 0 );
					$out  = (int) ( $use['output_tokens'] ?? 0 );
					return array( is_array( $data ) ? $data : array(), $this->cost( $in, $out ), array( $in, $out, 0 ) );
				},
				$this->estimate( 'OK', 'OK' )
			);
		} catch ( \Throwable $e ) {
			$text             = Base::friendly( \Factchecker\Connections\Secrets::mask( $e->getMessage(), $this->connection ) );
			$result['status'] = preg_match( '/\(40[13]\)|rejected/i', $text ) ? 'rejected' : 'error';
			$result['error']  = $text;
			return $result;
		}
		$use              = (array) ( $data['usage'] ?? array() );
		$result['tokens'] = array( (int) ( $use['input_tokens'] ?? 0 ), (int) ( $use['output_tokens'] ?? 0 ) );
		foreach ( (array) ( $data['output'] ?? array() ) as $item ) {
			if ( is_array( $item ) && 'mcp_list_tools' === ( $item['type'] ?? '' ) ) {
				if ( ! empty( $item['error'] ) ) {
					$result['status'] = 'rejected';
					$result['error']  = \Factchecker\Connections\Secrets::mask( (string) ( is_scalar( $item['error'] ) ? $item['error'] : wp_json_encode( $item['error'] ) ), $this->connection );
					return $result;
				}
				$result['tools'] = count( (array) ( $item['tools'] ?? array() ) );
			}
		}
		$result['status'] = null === $result['tools'] ? 'error' : 'ok';
		if ( 'error' === $result['status'] ) {
			$result['error'] = __( 'OpenAI did not list any tools of the server.', 'cross-source-fact-check' );
		}
		return $result;
	}

	/**
	 * Lines for the stored probe result.
	 *
	 * @param array<string,mixed> $r Result of probe().
	 * @return array<int,array{0:string,1:string}> [kind ok|warn|bad|info, text].
	 */
	public static function probe_lines( array $r ): array {
		switch ( (string) ( $r['status'] ?? '' ) ) {
			case 'ok':
				/* translators: 1: number of tools, 2: input tokens, 3: output tokens */
				return array( array( 'ok', sprintf( __( 'OpenAI can use the connector: %1$d tools imported (%2$d input and %3$d output tokens used).', 'cross-source-fact-check' ), (int) $r['tools'], (int) ( $r['tokens'][0] ?? 0 ), (int) ( $r['tokens'][1] ?? 0 ) ) ) );
			case 'incomplete':
				return array( array( 'warn', __( 'Settings are incomplete: tools on, https address, token, allowed tools, daily number of checks and the OpenAI key are needed. Nothing was sent.', 'cross-source-fact-check' ) ) );
			case 'limit':
				return array( array( 'warn', __( 'The daily number of checks with tools is used up. Nothing was sent.', 'cross-source-fact-check' ) ) );
			case 'blocked':
				return array( array( 'warn', __( 'Blocked by the limit of this connection:', 'cross-source-fact-check' ) . ' ' . (string) ( $r['error'] ?? '' ) ) );
			case 'rejected':
				return array( array( 'bad', __( 'The server or its token was rejected:', 'cross-source-fact-check' ) . ' ' . (string) ( $r['error'] ?? '' ) ) );
			case 'error':
				return array( array( 'bad', (string) ( $r['error'] ?? '' ) ) );
		}
		return array();
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => 'OpenAI API (https://api.openai.com)',
			'purpose'     => __( 'Checks and grouping decisions by OpenAI models.', 'cross-source-fact-check' ),
			'data'        => __( 'Titles and texts of the reports of an event and the check instructions.', 'cross-source-fact-check' ),
			'terms_url'   => 'https://openai.com/policies/terms-of-use',
			'privacy_url' => 'https://openai.com/policies/privacy-policy',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		return self::legacy_connection();
	}

	/** {@inheritDoc} */
	protected function base(): string {
		return 'https://api.openai.com/v1';
	}
}
