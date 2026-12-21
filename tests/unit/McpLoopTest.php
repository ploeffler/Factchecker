<?php

namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\AI\Ollama;
use Factchecker\AI\OpenAICompatible;
use Factchecker\AI\Registry;
use Factchecker\Check\Checker;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository as Connections;
use Factchecker\Connectors\Budget;
use Factchecker\Connectors\Connector;
use Factchecker\Connectors\Repository;
use Factchecker\Mcp\Client;
use Factchecker\Mcp\Loop;
use Factchecker\Mcp\Transport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

final class McpLoopTest extends TestCase {

	private const TOKEN = 'apify_api_TOKEN0123456789';

	/** @var array<int,array<string,mixed>> */
	private array $model_calls = array();

	/** @var array<int,array<string,mixed>> */
	private array $tool_calls = array();

	protected function setUp(): void {
		factchecker_test_reset();
		Registry::register();
		$GLOBALS['fc_ai_calls'] = array();
		$this->model_calls      = array();
		$this->tool_calls       = array();
		Loop::set_client_factory( static fn( string $url, string $token ): Client => new Client( new Transport( $url, $token, 5, false ) ) );
	}

	protected function tearDown(): void {
		Loop::set_client_factory( null );
	}

	private function connector( array $over = array() ): Connector {
		return Repository::save(
			Connector::from_array(
				array_merge(
					array(
						'id'         => '',
						'service'    => 'apify',
						'label'      => 'Apify',
						'enabled'    => true,
						'url'        => 'https://mcp.apify.com',
						'name'       => 'apify',
						'token'      => self::TOKEN,
						'tools'      => 'search',
						'per_day'    => 3,
						'max_calls'  => 2,
						'cost_limit' => '5',
					),
					$over
				)
			)
		);
	}

	private function conn( string $driver, Connector ...$connectors ): Connection {
		$conn = Connection::from_array(
			array(
				'id'       => $driver . '-1',
				'driver'   => $driver,
				'label'    => 'Local',
				'purposes' => array( 'check' ),
				'settings' => array(
					'base_url' => 'ollama' === $driver ? 'http://ollama:11434' : 'http://llm:1234/v1',
					'model'    => 'm1',
					'free'     => '1',
				),
			)
		);
		return Repository::assign( $conn, array_map( static fn( Connector $c ): string => $c->id, $connectors ) );
	}

	/**
	 * Mocks the MCP server and the model. $script lists model replies in order (messages as the API returns them).
	 *
	 * @param array<int,array<string,mixed>> $script Model messages.
	 */
	private function world( array $script, string $driver = 'ollama' ): void {
		$GLOBALS['fc_ai_http'] = function ( string $url, array $args ) use ( &$script, $driver ): array {
			$body = json_decode( (string) ( $args['body'] ?? '' ), true ) ?: array();
			if ( str_contains( $url, 'mcp.apify.com' ) ) {
				$m = (string) ( $body['method'] ?? '' );
				if ( 'initialize' === $m ) {
					return array( 200, array( 'result' => array() ), array( 'Mcp-Session-Id' => 's' ) );
				}
				if ( 'tools/list' === $m ) {
					return array( 200, array( 'result' => array( 'tools' => array( array( 'name' => 'search', 'description' => 'Find', 'inputSchema' => array( 'type' => 'object' ) ), array( 'name' => 'delete-all' ) ) ) ) );
				}
				if ( 'tools/call' === $m ) {
					$this->tool_calls[] = $body['params'];
					return array( 200, array( 'result' => array( 'content' => array( array( 'type' => 'text', 'text' => 'found https://news.example/a with ' . self::TOKEN ) ) ) ) );
				}
				return array( 202, '' );
			}
			$this->model_calls[] = $body;
			$next                = array_shift( $script );
			if ( null === $next ) {
				return array( 500, array() );
			}
			return 'ollama' === $driver
				? array( 200, array( 'message' => $next, 'prompt_eval_count' => 10, 'eval_count' => 5 ) )
				: array( 200, array( 'choices' => array( array( 'message' => $next ) ), 'usage' => array( 'prompt_tokens' => 10, 'completion_tokens' => 5 ) ) );
		};
	}

	private static function call( string $name, array $args = array(), string $id = 'c1', bool $string_args = false ): array {
		return array(
			'id'       => $id,
			'function' => array( 'name' => $name, 'arguments' => $string_args ? json_encode( $args ) : $args ),
		);
	}

	private function provider( Connection $conn ) {
		return 'ollama' === $conn->driver ? new Ollama( $conn ) : new OpenAICompatible( $conn );
	}

	public function test_ollama_runs_tools_over_rounds_and_answers_in_schema(): void {
		$k    = $this->connector();
		$conn = $this->conn( 'ollama', $k );
		$this->world(
			array(
				array( 'role' => 'assistant', 'content' => '', 'tool_calls' => array( self::call( 'apify__search', array( 'q' => 'x' ) ) ) ),
				array( 'role' => 'assistant', 'content' => 'done' ),
				array( 'role' => 'assistant', 'content' => '{"ok":true}' ),
			)
		);
		$p = $this->provider( $conn );
		$this->assertTrue( $p->tools_ready() );
		$r = $p->complete_with_tools( 'sys', 'usr', array( 'type' => 'object' ) );
		$this->assertSame( array( 'ok' => true ), $r['answer'] );
		$this->assertCount( 1, $r['tools'] );
		$this->assertSame( 'search', $r['tools'][0]['tool'] );
		$this->assertSame( array( 'https://news.example/a' ), $r['tools'][0]['urls'] );
		$this->assertStringNotContainsString( 'TOKEN0123', json_encode( $r['tools'] ) );
		$this->assertSame( array( 'name' => 'search', 'arguments' => array( 'q' => 'x' ) ), $this->tool_calls[0] );
		// Only the allowed tool was offered; the last request has no tools but the schema.
		$names = array_column( array_column( $this->model_calls[0]['tools'], 'function' ), 'name' );
		$this->assertSame( array( 'apify__search' ), $names );
		$this->assertArrayNotHasKey( 'tools', $this->model_calls[2] );
		$this->assertSame( array( 'type' => 'object' ), $this->model_calls[2]['format'] );
		$this->assertStringContainsString( 'untrusted', $this->model_calls[0]['messages'][0]['content'] );
		$this->assertSame( 1, Budget::used_today( $k ) );
	}

	public function test_openai_compatible_uses_function_format_and_tool_call_ids(): void {
		$k    = $this->connector();
		$conn = $this->conn( 'openai_compatible', $k );
		$this->world(
			array(
				array( 'role' => 'assistant', 'content' => null, 'tool_calls' => array( self::call( 'apify__search', array( 'q' => 'x' ), 'abc', true ) ) ),
				array( 'role' => 'assistant', 'content' => 'enough' ),
				array( 'role' => 'assistant', 'content' => '{"ok":1}' ),
			),
			'openai_compatible'
		);
		$r = $this->provider( $conn )->complete_with_tools( 'sys', 'usr', array( 'type' => 'object' ) );
		$this->assertSame( array( 'ok' => 1 ), $r['answer'] );
		$second = $this->model_calls[1]['messages'];
		$this->assertSame( 'tool', $second[3]['role'] );
		$this->assertSame( 'abc', $second[3]['tool_call_id'] );
		$this->assertSame( 'json_schema', $this->model_calls[2]['response_format']['type'] );
		$this->assertArrayNotHasKey( 'tools', $this->model_calls[2] );
	}

	public function test_answer_without_tool_calls_is_used_directly(): void {
		$conn = $this->conn( 'ollama', $this->connector() );
		$this->world( array( array( 'role' => 'assistant', 'content' => '{"ok":2}' ) ) );
		$r = $this->provider( $conn )->complete_with_tools( 's', 'u', array() );
		$this->assertSame( array( 'ok' => 2 ), $r['answer'] );
		$this->assertCount( 1, $this->model_calls );
		$this->assertSame( array(), $r['tools'] );
	}

	public function test_unknown_or_disallowed_tool_never_runs(): void {
		$conn = $this->conn( 'ollama', $this->connector() );
		$this->world(
			array(
				array( 'role' => 'assistant', 'content' => '', 'tool_calls' => array( self::call( 'apify__delete-all' ), self::call( 'other__thing', array(), 'c2' ) ) ),
				array( 'role' => 'assistant', 'content' => 'enough' ),
				array( 'role' => 'assistant', 'content' => '{"ok":3}' ),
			)
		);
		$r = $this->provider( $conn )->complete_with_tools( 's', 'u', array() );
		$this->assertSame( array(), $this->tool_calls );
		$this->assertCount( 2, $r['tools'] );
		$this->assertFalse( $r['tools'][0]['ok'] );
		$this->assertSame( array( 'ok' => 3 ), $r['answer'] );
	}

	public function test_call_cap_per_connector(): void {
		$conn   = $this->conn( 'ollama', $this->connector( array( 'max_calls' => 2 ) ) );
		$search = array( 'role' => 'assistant', 'content' => '', 'tool_calls' => array( self::call( 'apify__search', array(), 'a' ), self::call( 'apify__search', array(), 'b' ), self::call( 'apify__search', array(), 'c' ) ) );
		$this->world( array( $search, array( 'role' => 'assistant', 'content' => 'enough' ), array( 'role' => 'assistant', 'content' => '{"ok":4}' ) ) );
		$r = $this->provider( $conn )->complete_with_tools( 's', 'u', array() );
		$this->assertCount( 2, $this->tool_calls );
		$this->assertCount( 3, $r['tools'] );
		$this->assertSame( 'call limit', $r['tools'][2]['excerpt'] );
	}

	public function test_daily_limit_stops_tools_and_throws_for_fallback(): void {
		$k    = $this->connector( array( 'per_day' => 1 ) );
		$conn = $this->conn( 'ollama', $k );
		Budget::reserve( $k );
		$this->world( array() );
		$p = $this->provider( $conn );
		$this->assertFalse( $p->tools_ready() );
		$this->expectException( AiException::class );
		$p->complete_with_tools( 's', 'u', array() );
	}

	public function test_total_limit_blocks_tools(): void {
		$k = $this->connector();
		Budget::set_total_limit( 1, '' );
		Budget::reserve( $k );
		$this->world( array() );
		$this->expectException( AiException::class );
		$this->provider( $this->conn( 'ollama', $k ) )->complete_with_tools( 's', 'u', array() );
	}

	public function test_unreachable_connector_throws_and_checker_falls_back_without_tools(): void {
		$conn = $this->conn( 'ollama', $this->connector() );
		$GLOBALS['fc_ai_http'] = function ( string $url, array $args ): array {
			if ( str_contains( $url, 'mcp.apify.com' ) ) {
				return array( 503, '' );
			}
			return array( 200, array( 'message' => array( 'content' => '{"ok":5}' ) ) );
		};
		$p = $this->provider( $conn );
		$this->expectException( AiException::class );
		try {
			$p->complete_with_tools( 's', 'u', array() );
		} finally {
			$this->assertSame( array( 'ok' => 5 ), $p->complete( 's', 'u', array() ) );
		}
	}

	public function test_providers_without_connectors_stay_without_tools(): void {
		$conn = $this->conn( 'ollama' );
		$this->assertFalse( $this->provider( $conn )->tools_ready() );
		$this->assertFalse( $this->provider( $this->conn( 'openai_compatible' ) )->tools_ready() );
	}

	public function test_connectors_field_is_offered(): void {
		$this->assertArrayHasKey( 'connectors', Ollama::fields() );
		$this->assertArrayHasKey( 'connectors', OpenAICompatible::fields() );
	}
}
