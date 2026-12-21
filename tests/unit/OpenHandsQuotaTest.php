<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\AI\AiException;
use Factchecker\AI\OpenHands;
use Factchecker\Connections\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

/**
 * OpenHands: sandbox starts today from /api/quota/status, the hint before a start
 * and the block at zero. Every HTTP call is answered through pre_http_request.
 */
final class OpenHandsQuotaTest extends TestCase {

	/** @var array<int,array{url:string,args:array<string,mixed>}> */
	private array $calls = array();
	private int $time = 1000000;

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		$GLOBALS['fc_ai_http']  = null;
		$this->calls            = array();
		$this->time             = 1000000;
		OpenHands::$clock       = fn(): int => $this->time;
		OpenHands::$sleeper     = function ( int $s ): void {
			$this->time += $s;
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

	private function connection(): Connection {
		return Connection::from_array(
			array(
				'id'          => 'openhands-1',
				'driver'      => 'openhands',
				'label'       => 'OH',
				'purposes'    => array( 'check' ),
				'limit_calls' => 100,
				'settings'    => array(
					'base_url' => 'https://oh.example',
					'api_key'  => 'oh-key-0123456789',
				),
			)
		);
	}

	private function provider(): OpenHands {
		return new OpenHands( $this->connection() );
	}

	/**
	 * Quota answer of the fake server.
	 *
	 * @param int    $limit     Daily limit.
	 * @param int    $used      Used today.
	 * @param int    $remaining Starts left.
	 * @param string $reset_at  Reset time.
	 * @return array{0:int,1:array<string,mixed>}
	 */
	private function quota( int $limit, int $used, int $remaining, string $reset_at = '2026-12-22T00:00:00Z' ): array {
		return array(
			200,
			array(
				'daily_limit' => $limit,
				'used_today'  => $used,
				'remaining'   => $remaining,
				'reset_at'    => $reset_at,
			),
		);
	}

	public function test_quota_status_is_read_and_kept_for_the_tab(): void {
		$this->mock(
			function ( string $url ): array {
				return str_contains( $url, '/api/quota/status' ) ? $this->quota( 20, 4, 16 ) : array( 404, array() );
			}
		);

		$starts = $this->provider()->starts();

		$this->assertSame( 20, $starts['daily_limit'] );
		$this->assertSame( 4, $starts['used_today'] );
		$this->assertSame( 16, $starts['remaining'] );
		$this->assertSame( '2026-12-22T00:00:00Z', $starts['reset_at'] );
		$this->assertSame( 16, OpenHands::starts_stored()['remaining'] );
		$this->assertCount( 1, $this->calls );
		$this->assertStringContainsString( '/api/quota/status', $this->calls[0]['url'] );
		$this->assertSame( 'GET', $this->calls[0]['args']['method'] );
		$this->assertSame( 'Bearer oh-key-0123456789', $this->calls[0]['args']['headers']['Authorization'] );
	}

	public function test_missing_remaining_is_computed_from_limit_and_used(): void {
		$this->mock(
			function ( string $url ): array {
				return str_contains( $url, '/api/quota/status' )
					? array( 200, array( 'daily_limit' => 20, 'used_today' => 18 ) )
					: array( 404, array() );
			}
		);

		$starts = $this->provider()->starts();

		$this->assertSame( 2, $starts['remaining'] );
	}

	public function test_counter_shows_starts_left_and_turns_red_at_three(): void {
		$lines = ConnectionsPage::openhands_starts_lines(
			array(
				'daily_limit' => 20,
				'used_today'  => 4,
				'remaining'   => 16,
				'reset_at'    => '',
			)
		);
		$this->assertSame( 'ok', $lines[0][0] );
		$this->assertStringContainsString( '16 of 20 sandbox starts left today', $lines[0][1] );
		$this->assertStringContainsString( '1 of 20 starts today', $lines[1][1] );

		foreach ( array( 3, 1 ) as $remaining ) {
			$low = ConnectionsPage::openhands_starts_lines(
				array(
					'daily_limit' => 20,
					'used_today'  => 20 - $remaining,
					'remaining'   => $remaining,
					'reset_at'    => '',
				)
			);
			$this->assertSame( 'bad', $low[0][0], 'red from three remaining' );
			$this->assertStringContainsString( $remaining . ' of 20 sandbox starts left today', $low[0][1] );
		}
	}

	public function test_zero_remaining_explains_the_block_and_the_reset(): void {
		$lines = ConnectionsPage::openhands_starts_lines(
			array(
				'daily_limit' => 20,
				'used_today'  => 20,
				'remaining'   => 0,
				'reset_at'    => '2026-12-22T00:00:00Z',
			)
		);

		$this->assertSame( 'bad', $lines[0][0] );
		$this->assertSame( 'bad', $lines[1][0] );
		$this->assertStringContainsString( 'Running sessions stay usable', $lines[1][1] );
		$this->assertStringContainsString( 'reset at', $lines[1][1] );
	}

	public function test_no_quota_answer_shows_no_numbers(): void {
		$lines = ConnectionsPage::openhands_starts_lines( null );

		$this->assertSame( 'info', $lines[0][0] );
		$this->assertStringContainsString( 'not read yet', $lines[0][1] );
		$this->assertStringNotContainsString( 'of 20', $lines[0][1] );
	}

	public function test_status_refreshes_the_counter(): void {
		$this->mock(
			function ( string $url ): array {
				if ( str_contains( $url, '/api/quota/status' ) ) {
					return $this->quota( 20, 5, 15 );
				}
				if ( str_contains( $url, '/api/v1/users/me' ) ) {
					return array( 200, array( 'email' => 'a@example.org' ) );
				}
				if ( str_contains( $url, '/api/v1/app-conversations?ids=' ) ) {
					return array( 200, array( array( 'sandbox_status' => 'RUNNING' ) ) );
				}
				return array( 404, array() );
			}
		);

		$status = $this->provider()->status( $this->connection() );
		unset( $status );

		$this->assertSame( 15, OpenHands::starts_stored()['remaining'] );
	}

	public function test_zero_remaining_blocks_a_new_sandbox_start(): void {
		$this->mock(
			function ( string $url ): array {
				if ( str_contains( $url, '/api/quota/status' ) ) {
					return $this->quota( 20, 20, 0 );
				}
				return array( 200, array( 'id' => 'sb-new' ) );
			}
		);

		try {
			$this->provider()->initialize();
			$this->fail( 'a new sandbox start must be blocked' );
		} catch ( AiException $e ) {
			$this->assertStringContainsString( 'no sandbox start left today', $e->getMessage() );
		}

		foreach ( $this->calls as $call ) {
			$this->assertSame( 'GET', $call['args']['method'], 'no request that starts a sandbox' );
		}
	}

	public function test_a_start_is_counted_once_the_sandbox_exists(): void {
		$this->mock(
			function ( string $url, array $args ): array {
				if ( str_contains( $url, '/api/quota/status' ) ) {
					return $this->quota( 20, 15, 5 );
				}
				if ( str_contains( $url, '/api/v1/sandboxes' ) ) {
					return array( 200, array( 'id' => 'sb-new' ) );
				}
				if ( str_contains( $url, '/api/v1/app-conversations?ids=' ) ) {
					return array( 200, array( array( 'sandbox_status' => 'RUNNING', 'conversation_ui_url' => 'https://x' ) ) );
				}
				if ( str_contains( $url, '/api/v1/app-conversations' ) ) {
					return array( 200, array( 'app_conversation_id' => 'conv-new' ) );
				}
				return array( 404, array() );
			}
		);

		$result = $this->provider()->initialize();

		$this->assertSame( 'sb-new', $result['sandbox_id'] );
		$this->assertSame( 'conv-new', $result['conversation_id'] );
		$starts = OpenHands::starts_stored();
		$this->assertSame( 16, $starts['used_today'] );
		$this->assertSame( 4, $starts['remaining'] );
	}

	public function test_running_session_stays_usable_when_no_start_is_left(): void {
		$events = array();
		$time   = $this->time;
		$this->mock(
			function ( string $url, array $args ) use ( &$events, $time ): array {
				if ( str_contains( $url, '/api/quota/status' ) ) {
					return $this->quota( 20, 20, 0 );
				}
				if ( str_contains( $url, '/send-message' ) ) {
					$body     = json_decode( (string) $args['body'], true );
					$events[] = array(
						'id'          => 'u1',
						'timestamp'   => gmdate( 'Y-m-d\TH:i:s', $time ),
						'source'      => 'user',
						'kind'        => 'MessageEvent',
						'llm_message' => array( 'content' => array( array( 'type' => 'text', 'text' => $body['content'][0]['text'] ) ) ),
					);
					return array( 200, array( 'success' => true ) );
				}
				if ( str_contains( $url, '/events/search' ) ) {
					if ( $events && 'user' === end( $events )['source'] ) {
						$events[] = array(
							'id'          => 'a1',
							'timestamp'   => gmdate( 'Y-m-d\TH:i:s', $time + 1 ),
							'source'      => 'agent',
							'kind'        => 'MessageEvent',
							'llm_message' => array( 'content' => array( array( 'type' => 'text', 'text' => '{"ok":true}' ) ) ),
						);
					}
					return array( 200, array( 'items' => $events ) );
				}
				if ( str_contains( $url, '/api/v1/app-conversations?ids=' ) ) {
					return array( 200, array( array( 'sandbox_status' => 'RUNNING' ) ) );
				}
				return array( 404, array() );
			}
		);

		$provider = $this->provider();
		$this->assertSame( 0, $provider->starts()['remaining'] );

		$answer = $provider->complete( 'system', 'Pruefe', array( 'type' => 'object' ) );

		$this->assertSame( array( 'ok' => true ), $answer );
		foreach ( $this->calls as $call ) {
			$this->assertStringNotContainsString( '/api/v1/sandboxes', $call['url'], 'no new sandbox' );
		}
		$this->assertSame( 0, OpenHands::starts_stored()['remaining'], 'counter unchanged' );
	}

	public function test_failed_quota_read_does_not_block_a_start(): void {
		$this->mock(
			function ( string $url ): array {
				if ( str_contains( $url, '/api/quota/status' ) ) {
					return array( 500, array( 'detail' => 'unavailable' ) );
				}
				if ( str_contains( $url, '/api/v1/sandboxes' ) ) {
					return array( 200, array( 'id' => 'sb-new' ) );
				}
				if ( str_contains( $url, '/api/v1/app-conversations?ids=' ) ) {
					return array( 200, array( array( 'sandbox_status' => 'RUNNING', 'conversation_ui_url' => 'https://x' ) ) );
				}
				if ( str_contains( $url, '/api/v1/app-conversations' ) ) {
					return array( 200, array( 'app_conversation_id' => 'conv-new' ) );
				}
				return array( 404, array() );
			}
		);

		$this->assertNull( $this->provider()->starts() );
		$this->assertNull( OpenHands::starts_stored() );
		$this->assertSame( 'sb-new', $this->provider()->initialize()['sandbox_id'] );
	}
}
