<?php

namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\AI\OpenHands;
use Factchecker\Connections\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

/**
 * OpenHands: the session limit before a start and the model handover at the start.
 * Every HTTP answer is mocked; no real request and no model call is made.
 */
final class OpenHandsSessionTest extends TestCase {

	/** @var array<int,array{url:string,args:array<string,mixed>}> */
	private array $calls = array();

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		$GLOBALS['fc_ai_http']  = null;
		$this->calls            = array();
		OpenHands::$clock       = static fn(): int => 1000000;
		OpenHands::$sleeper     = static function ( int $seconds ): void {
			unset( $seconds );
		};
		update_option( OpenHands::OPT_CONVERSATION, 'conv-1' );
		update_option( OpenHands::OPT_SANDBOX, 'sb-1' );
	}

	protected function tearDown(): void {
		OpenHands::$clock   = null;
		OpenHands::$sleeper = null;
	}

	/**
	 * Answers every request through the pre_http_request filter, as WordPress does.
	 *
	 * @param callable(string,array<string,mixed>):array{0:int,1:mixed} $handler Status and decoded body.
	 */
	private function mock( callable $handler ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $handler ): array {
				$this->calls[] = array(
					'url'  => $url,
					'args' => $args,
				);
				list( $code, $body ) = $handler( $url, $args );
				return array(
					'headers'  => array(),
					'body'     => is_string( $body ) ? $body : (string) wp_json_encode( $body ),
					'response' => array( 'code' => $code ),
				);
			},
			10,
			3
		);
	}

	private function provider( array $settings = array() ): OpenHands {
		return new OpenHands(
			Connection::from_array(
				array(
					'id'          => 'openhands-1',
					'driver'      => 'openhands',
					'label'       => 'OH',
					'purposes'    => array( 'check' ),
					'limit_calls' => 100,
					'settings'    => array_merge(
						array(
							'base_url' => 'https://oh.example',
							'api_key'  => 'oh-key-0123456789',
						),
						$settings
					),
				)
			)
		);
	}

	/**
	 * Sessions of the fake account: running ones first, then sessions in other states.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function sessions( int $running, int $other = 0 ): array {
		$items = array();
		foreach ( array( 'running', 'idle', 'finished', 'paused', 'waiting_for_confirmation' ) as $state ) {
			$total = 'running' === $state ? $running : $other;
			for ( $i = 0; $i < $total; $i++ ) {
				$items[] = array(
					'id'               => 'conv-' . $state . '-' . $i,
					'execution_status' => $state,
				);
			}
		}
		return $items;
	}

	/**
	 * Fake server for a start: session search, quota, sandbox, conversation and start.
	 *
	 * @param array<int,array<string,mixed>> $sessions Sessions the search returns.
	 * @param int                            $remaining Sandbox starts left today.
	 */
	private function server( array $sessions, int $remaining = 10 ): void {
		$this->mock(
			function ( string $url ) use ( $sessions, $remaining ): array {
				if ( str_contains( $url, '/api/v1/app-conversations/search' ) ) {
					return array( 200, array( 'items' => $sessions ) );
				}
				if ( str_contains( $url, '/api/quota/status' ) ) {
					return array(
						200,
						array(
							'daily_limit' => 20,
							'used_today'  => 20 - $remaining,
							'remaining'   => $remaining,
							'reset_at'    => '',
						),
					);
				}
				if ( str_contains( $url, '/api/v1/app-conversations?ids=' ) ) {
					return array( 200, array( array( 'sandbox_status' => 'RUNNING', 'conversation_ui_url' => 'https://ui' ) ) );
				}
				if ( str_contains( $url, '/api/v1/sandboxes' ) ) {
					return array( 200, array( 'id' => 'sb-new' ) );
				}
				if ( str_contains( $url, '/api/v1/app-conversations' ) ) {
					return array( 200, array( 'app_conversation_id' => 'conv-new' ) );
				}
				return array( 404, array() );
			}
		);
	}

	/**
	 * Body of the start call (POST /api/v1/app-conversations).
	 *
	 * @return array<string,mixed>
	 */
	private function start_body(): array {
		foreach ( $this->calls as $call ) {
			if ( 'POST' === $call['args']['method'] && str_ends_with( $call['url'], '/api/v1/app-conversations' ) ) {
				return (array) json_decode( (string) $call['args']['body'], true );
			}
		}
		$this->fail( 'no start call was sent' );
	}

	/**
	 * URLs of all requests, in order.
	 *
	 * @return array<int,string>
	 */
	private function urls(): array {
		return array_map( static fn( array $call ): string => $call['url'], $this->calls );
	}

	public function test_five_running_sessions_block_a_new_start(): void {
		$this->server( $this->sessions( 5 ) );

		try {
			$this->provider()->initialize();
			$this->fail( 'a start must be blocked at the limit' );
		} catch ( AiException $e ) {
			$this->assertStringContainsString( 'already running', $e->getMessage() );
			$this->assertStringContainsString( 'limit 5', $e->getMessage() );
		}

		foreach ( $this->calls as $call ) {
			$this->assertSame( 'GET', $call['args']['method'], 'nothing is created' );
			$this->assertStringNotContainsString( '/api/v1/sandboxes', $call['url'] );
		}
	}

	public function test_four_running_sessions_allow_a_start(): void {
		$this->server( $this->sessions( 4 ) );

		$result = $this->provider()->initialize();

		$this->assertSame( 'sb-new', $result['sandbox_id'] );
		$this->assertSame( 'conv-new', $result['conversation_id'] );
	}

	public function test_only_sessions_with_execution_status_running_are_counted(): void {
		$this->server( $this->sessions( 4, 6 ) );

		$this->assertSame( 4, $this->provider()->running_sessions() );
	}

	public function test_session_search_asks_for_sub_conversations(): void {
		$this->server( $this->sessions( 1 ) );

		$this->provider()->running_sessions();

		$search = array_values( array_filter( $this->urls(), static fn( string $url ): bool => str_contains( $url, '/app-conversations/search' ) ) );
		$this->assertCount( 1, $search );
		$this->assertStringContainsString( 'limit=100', $search[0] );
		$this->assertStringContainsString( 'include_sub_conversations=true', $search[0] );
	}

	public function test_the_limit_also_counts_sessions_on_a_later_page(): void {
		$this->mock(
			function ( string $url ): array {
				if ( str_contains( $url, '/app-conversations/search' ) && str_contains( $url, 'page_id=p2' ) ) {
					return array( 200, array( 'items' => $this->sessions( 2 ) ) );
				}
				if ( str_contains( $url, '/app-conversations/search' ) ) {
					return array(
						200,
						array(
							'items'        => $this->sessions( 3 ),
							'next_page_id' => 'p2',
						),
					);
				}
				return array( 404, array() );
			}
		);

		try {
			$this->provider()->initialize();
			$this->fail( 'a start must be blocked across pages' );
		} catch ( AiException $e ) {
			$this->assertStringContainsString( 'limit 5', $e->getMessage() );
		}
		$this->assertStringNotContainsString( '/api/v1/sandboxes', implode( ' ', $this->urls() ) );
	}

	public function test_unreadable_session_list_does_not_block_a_start(): void {
		$this->mock(
			function ( string $url ): array {
				if ( str_contains( $url, '/app-conversations/search' ) ) {
					return array( 500, array( 'detail' => 'unavailable' ) );
				}
				if ( str_contains( $url, '/api/quota/status' ) ) {
					return array( 200, array( 'daily_limit' => 20, 'used_today' => 1, 'remaining' => 19 ) );
				}
				if ( str_contains( $url, '/api/v1/app-conversations?ids=' ) ) {
					return array( 200, array( array( 'sandbox_status' => 'RUNNING', 'conversation_ui_url' => 'https://ui' ) ) );
				}
				if ( str_contains( $url, '/api/v1/sandboxes' ) ) {
					return array( 200, array( 'id' => 'sb-new' ) );
				}
				if ( str_contains( $url, '/api/v1/app-conversations' ) ) {
					return array( 200, array( 'app_conversation_id' => 'conv-new' ) );
				}
				return array( 404, array() );
			}
		);

		$this->assertNull( $this->provider()->running_sessions() );
		$this->assertSame( 'sb-new', $this->provider()->initialize()['sandbox_id'] );
	}

	public function test_configured_model_is_sent_with_the_start(): void {
		$this->server( $this->sessions( 0 ) );

		$this->provider( array( 'llm_model' => 'openhands/deepseek-v4.1-flash' ) )->initialize();

		$this->assertSame( 'openhands/deepseek-v4.1-flash', $this->start_body()['llm_model'] );
	}

	public function test_without_a_model_no_model_field_is_sent(): void {
		$this->server( $this->sessions( 0 ) );

		$this->provider()->initialize();

		$this->assertArrayNotHasKey( 'llm_model', $this->start_body() );
	}

	public function test_the_start_carries_no_api_key(): void {
		$this->server( $this->sessions( 0 ) );

		$this->provider( array( 'llm_model' => 'openhands/deepseek-v4.1-flash' ) )->initialize();

		$body = $this->start_body();
		$this->assertArrayNotHasKey( 'secrets', $body );
		$this->assertStringNotContainsString( 'oh-key-0123456789', (string) wp_json_encode( $body ) );
	}
}
