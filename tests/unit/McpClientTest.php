<?php

namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\Mcp\Client;
use Factchecker\Mcp\Transport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

final class McpClientTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
	}

	private function client( string $url = 'https://mcp.example.org/mcp' ): Client {
		return new Client( new Transport( $url, 'tok-SECRET-123456', 5, false ) );
	}

	/** @param callable $handler Receives (method, url, args). */
	private function mcp( callable $handler ): void {
		$GLOBALS['fc_ai_http'] = static function ( string $url, array $args ) use ( $handler ): array {
			$body = json_decode( (string) ( $args['body'] ?? '' ), true ) ?: array();
			return $handler( (string) ( $body['method'] ?? '' ), $url, $args );
		};
	}

	public function test_lists_and_calls_tools_with_session_and_bearer(): void {
		$this->mcp(
			static function ( string $method, string $url, array $args ): array {
				switch ( $method ) {
					case 'initialize':
						return array( 200, array( 'result' => array() ), array( 'Mcp-Session-Id' => 's1' ) );
					case 'tools/list':
						return 's1' === ( $args['headers']['Mcp-Session-Id'] ?? '' )
							? array( 200, array( 'result' => array( 'tools' => array( array( 'name' => 'search', 'description' => 'Find', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'q' => array( 'type' => 'string' ) ) ) ), array( 'nope' => 1 ) ) ) ) )
							: array( 400, array() );
					case 'tools/call':
						return array( 200, array( 'result' => array( 'content' => array( array( 'type' => 'text', 'text' => 'hit one' ), array( 'type' => 'image', 'data' => 'x' ), array( 'type' => 'text', 'text' => 'hit two' ) ), 'isError' => false ) ) );
				}
				return array( 202, '' );
			}
		);
		$c     = $this->client();
		$tools = $c->list_tools();
		$this->assertCount( 1, $tools );
		$this->assertSame( 'search', $tools[0]->name );
		$this->assertSame( 'string', $tools[0]->schema['properties']['q']['type'] );
		$r = $c->call_tool( 'search', array( 'q' => 'x' ) );
		$this->assertSame( "hit one\nhit two", $r['text'] );
		$this->assertFalse( $r['error'] );
		$inits = array_filter( $GLOBALS['fc_ai_calls'], static fn( $c ) => str_contains( $c['args']['body'], '"initialize"' ) );
		$this->assertCount( 1, $inits, 'initialize runs once' );
		foreach ( $GLOBALS['fc_ai_calls'] as $call ) {
			$this->assertSame( 'Bearer tok-SECRET-123456', $call['args']['headers']['Authorization'] );
			$this->assertSame( 0, $call['args']['redirection'] );
			$this->assertSame( Transport::MAX_BYTES, $call['args']['limit_response_size'] );
		}
	}

	public function test_event_stream_answer(): void {
		$this->mcp(
			static function ( string $method ): array {
				if ( 'tools/list' === $method ) {
					return array( 200, "event: message\ndata: {\"result\":{\"tools\":[{\"name\":\"a\"}]}}\n\n" );
				}
				return array( 200, array( 'result' => array() ) );
			}
		);
		$this->assertSame( 'a', $this->client()->list_tools()[0]->name );
	}

	public function test_rejects_non_https_and_private_addresses_without_any_call(): void {
		$this->mcp( static fn(): array => array( 200, array() ) );
		foreach ( array( 'http://mcp.example.org/', 'https://127.0.0.1/mcp', 'https://10.0.0.5/mcp', 'https://localhost/mcp', 'https://user:pw@mcp.example.org/', 'ftp://x.org/' ) as $url ) {
			try {
				$this->client( $url )->list_tools();
				$this->fail( "should refuse $url" );
			} catch ( AiException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
		$this->assertSame( array(), $GLOBALS['fc_ai_calls'] );
	}

	public function test_bad_token_error_and_tool_failure_are_reported_without_the_token(): void {
		$this->mcp( static fn(): array => array( 401, array( 'error' => 'tok-SECRET-123456' ) ) );
		try {
			$this->client()->list_tools();
			$this->fail();
		} catch ( AiException $e ) {
			$this->assertStringNotContainsString( 'SECRET', $e->getMessage() );
		}
		$this->mcp(
			static fn( string $m ): array => 'tools/call' === $m
				? array( 200, array( 'error' => array( 'code' => -32602, 'message' => 'unknown tool' ) ) )
				: array( 200, array( 'result' => array() ) )
		);
		$this->expectException( AiException::class );
		$this->client()->call_tool( 'x' );
	}

	public function test_tool_error_flag_and_unreadable_answers(): void {
		$this->mcp(
			static fn( string $m ): array => 'tools/call' === $m
				? array( 200, array( 'result' => array( 'content' => array( array( 'type' => 'text', 'text' => 'boom' ) ), 'isError' => true ) ) )
				: array( 200, array( 'result' => array() ) )
		);
		$r = $this->client()->call_tool( 'x' );
		$this->assertTrue( $r['error'] );
		$this->mcp( static fn( string $m ): array => 'tools/list' === $m ? array( 200, 'not json' ) : array( 200, array( 'result' => array() ) ) );
		$this->expectException( AiException::class );
		$this->client()->list_tools();
	}
}
