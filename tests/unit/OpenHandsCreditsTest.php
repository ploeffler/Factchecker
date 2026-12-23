<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\AI\OpenHands;
use Factchecker\Connections\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

/**
 * OpenHands: credit balance from /api/billing/credits next to the daily start counter.
 * Every HTTP call is answered through pre_http_request; no server is contacted.
 */
final class OpenHandsCreditsTest extends TestCase {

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

	private function connection( string $base = 'https://oh.example' ): Connection {
		return Connection::from_array(
			array(
				'id'          => 'openhands-1',
				'driver'      => 'openhands',
				'label'       => 'OH',
				'purposes'    => array( 'check' ),
				'limit_calls' => 100,
				'settings'    => array(
					'base_url' => $base,
					'api_key'  => 'oh-key-0123456789',
				),
			)
		);
	}

	private function provider( string $base = 'https://oh.example' ): OpenHands {
		return new OpenHands( $this->connection( $base ) );
	}

	public function test_credit_balance_is_read_and_kept_for_the_tab(): void {
		$this->mock(
			function ( string $url ): array {
				return str_contains( $url, '/api/billing/credits' ) ? array( 200, array( 'credits' => 12.5 ) ) : array( 404, array() );
			}
		);

		$credits = $this->provider()->credits();

		$this->assertSame( 12.5, $credits['usd'] );
		$this->assertSame( 1000000, $credits['fetched_at'] );
		$this->assertSame( 12.5, OpenHands::credits_stored()['usd'] );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( 'GET', $this->calls[0]['args']['method'] );
		$this->assertStringEndsWith( '/api/billing/credits', $this->calls[0]['url'] );
		$this->assertSame( 'Bearer oh-key-0123456789', $this->calls[0]['args']['headers']['Authorization'] );
	}

	public function test_balance_also_reads_the_names_balance_and_remaining(): void {
		foreach ( array( 'balance' => 7.25, 'remaining' => 3.0 ) as $field => $value ) {
			$this->mock(
				function ( string $url ) use ( $field, $value ): array {
					return str_contains( $url, '/api/billing/credits' ) ? array( 200, array( $field => $value ) ) : array( 404, array() );
				}
			);

			$this->assertSame( $value, $this->provider()->credits()['usd'], $field );
		}
	}

	public function test_a_failed_read_keeps_the_last_known_balance(): void {
		$this->mock(
			function ( string $url ): array {
				return str_contains( $url, '/api/billing/credits' ) ? array( 200, array( 'credits' => 4.5 ) ) : array( 404, array() );
			}
		);
		$this->provider()->credits();

		$this->mock(
			function (): array {
				return array( 500, array( 'detail' => 'unavailable' ) );
			}
		);

		$this->assertNull( $this->provider()->credits() );
		$this->assertSame( 4.5, OpenHands::credits_stored()['usd'], 'the last known value stays' );
	}

	public function test_an_answer_without_an_amount_is_not_stored(): void {
		$this->mock(
			function ( string $url ): array {
				return str_contains( $url, '/api/billing/credits' ) ? array( 200, array( 'currency' => 'USD' ) ) : array( 404, array() );
			}
		);

		$this->assertNull( $this->provider()->credits() );
		$this->assertNull( OpenHands::credits_stored() );
	}

	public function test_status_refreshes_the_balance(): void {
		$this->mock(
			function ( string $url ): array {
				if ( str_contains( $url, '/api/billing/credits' ) ) {
					return array( 200, array( 'credits' => 9.75 ) );
				}
				if ( str_contains( $url, '/api/quota/status' ) ) {
					return array(
						200,
						array(
							'daily_limit' => 20,
							'used_today'  => 1,
							'remaining'   => 19,
							'reset_at'    => '2099-01-01T00:00:00Z',
						),
					);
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

		$this->provider( 'https://app.all-hands.dev' )->status( $this->connection( 'https://app.all-hands.dev' ) );

		$this->assertSame( 9.75, OpenHands::credits_stored()['usd'] );
		$this->assertSame( 19, OpenHands::starts_stored()['remaining'] );
	}

	public function test_rights_check_reads_starts_and_balance_from_the_cloud(): void {
		$this->mock(
			function ( string $url ): array {
				if ( str_contains( $url, '/api/v1/users/me' ) ) {
					return array( 200, array( 'email' => 'a@example.org' ) );
				}
				if ( str_contains( $url, '/api/quota/status' ) ) {
					return array(
						200,
						array(
							'daily_limit' => 20,
							'used_today'  => 5,
							'remaining'   => 15,
							'reset_at'    => '2099-01-01T00:00:00Z',
						),
					);
				}
				if ( str_contains( $url, '/api/billing/credits' ) ) {
					return array( 200, array( 'credits' => 12.5 ) );
				}
				if ( str_contains( $url, '/api/v1/app-conversations?ids=' ) ) {
					return array( 200, array( array( 'sandbox_status' => 'RUNNING' ) ) );
				}
				return array( 404, array() );
			}
		);

		$result = $this->provider( 'https://app.all-hands.dev' )->inspect();

		$this->assertSame( 15, $result['starts']['remaining'] );
		$this->assertSame( 12.5, $result['credits'] );
		$this->assertSame( 15, OpenHands::starts_stored()['remaining'] );
		$this->assertSame( 12.5, OpenHands::credits_stored()['usd'] );
		$this->assertStringNotContainsString( 'oh-key-0123456789', (string) wp_json_encode( $result ) );
	}

	public function test_overview_standing_shows_starts_and_credit_from_the_api(): void {
		$starts   = array(
			'daily_limit' => 20,
			'used_today'  => 18,
			'remaining'   => 2,
			'reset_at'    => '2099-01-01T00:00:00Z',
			'fetched_at'  => 1000000,
			'day'         => gmdate( 'Y-m-d' ),
		);
		$standing = ConnectionsPage::openhands_standing( $starts, array( 'usd' => 12.5, 'fetched_at' => 1000000 ) );

		$this->assertSame( 'high', $standing['kind'] );
		$this->assertSame( 90.0, $standing['percent'] );
		$this->assertStringContainsString( '2 of 20 sandbox starts left today', $standing['text'] );
		$this->assertStringContainsString( 'credit ≈ 11,50', $standing['text'] );
	}

	public function test_overview_standing_without_read_numbers_says_not_read_yet(): void {
		$standing = ConnectionsPage::openhands_standing( null );

		$this->assertSame( 'unknown', $standing['kind'] );
		$this->assertNull( $standing['percent'] );
		$this->assertStringContainsString( 'not read yet', $standing['text'] );
	}

	public function test_row_data_of_openhands_uses_the_api_counter_and_blocks_at_zero(): void {
		update_option(
			OpenHands::OPT_STARTS,
			array(
				'daily_limit' => 20,
				'used_today'  => 20,
				'remaining'   => 0,
				'reset_at'    => '2099-01-01T00:00:00Z',
				'fetched_at'  => 1000000,
				'day'         => gmdate( 'Y-m-d' ),
			)
		);
		update_option( OpenHands::OPT_CREDITS, array( 'usd' => 3.0, 'fetched_at' => 1000000 ) );

		$row = ConnectionsPage::row_data( $this->connection( 'https://app.all-hands.dev' ), null );

		$this->assertStringContainsString( '0 of 20 sandbox starts left today', $row['standing']['text'] );
		$this->assertStringContainsString( 'No sandbox start left today', $row['blocked'] );
		$this->assertTrue( $row['starts_blocked'] );
		$this->assertStringContainsString( 'Credit balance: ≈ 2,76', implode( "\n", array_column( $row['starts'], 1 ) ) );
	}

	public function test_start_counter_of_an_earlier_day_is_not_shown(): void {
		update_option(
			OpenHands::OPT_STARTS,
			array(
				'daily_limit' => 20,
				'used_today'  => 20,
				'remaining'   => 0,
				'reset_at'    => '2000-01-01T00:00:00Z',
				'fetched_at'  => 1000000,
				'day'         => '2000-01-01',
			)
		);

		$this->assertNull( OpenHands::starts_stored(), 'starts of an earlier day count for that day only' );
		$lines = ConnectionsPage::openhands_starts_lines( OpenHands::starts_stored() );
		$this->assertSame( 'info', $lines[0][0] );
		$this->assertStringContainsString( 'not read yet', $lines[0][1] );
	}

	public function test_start_counter_of_today_is_shown(): void {
		update_option(
			OpenHands::OPT_STARTS,
			array(
				'daily_limit' => 20,
				'used_today'  => 4,
				'remaining'   => 16,
				'reset_at'    => '2099-01-01T00:00:00Z',
				'fetched_at'  => 1000000,
				'day'         => gmdate( 'Y-m-d' ),
			)
		);

		$this->assertSame( 16, OpenHands::starts_stored()['remaining'] );
	}

	public function test_credit_line_says_not_read_yet_or_names_the_balance(): void {
		$unread = ConnectionsPage::openhands_credits_line( null );
		$this->assertSame( 'info', $unread[0] );
		$this->assertStringContainsString( 'not read yet', $unread[1] );

		$read = ConnectionsPage::openhands_credits_line(
			array(
				'usd'        => 12.5,
				'fetched_at' => 1000000,
			)
		);
		$this->assertSame( 'info', $read[0] );
		$this->assertStringContainsString( '11,50', $read[1] );
		$this->assertStringContainsString( 'Read at', $read[1] );
	}

	public function test_rights_block_shows_balance_and_starts_and_keeps_the_key_out(): void {
		$result = array(
			'provider'   => 'openhands',
			'kind'       => 'key',
			'cloud'      => true,
			'valid'      => true,
			'http'       => 200,
			'account'    => 'a@example.org',
			'anchor'     => 'present',
			'sandbox'    => 'RUNNING',
			'model'      => '',
			'tools'      => false,
			'rate'       => array(),
			'calls_limit' => 100,
			'starts'     => array(
				'daily_limit' => 20,
				'used_today'  => 18,
				'remaining'   => 2,
				'reset_at'    => '2099-01-01T00:00:00Z',
				'fetched_at'  => 1000000,
				'day'         => gmdate( 'Y-m-d' ),
			),
			'credits'    => 12.5,
			'credits_at' => 1000000,
		);

		$text = implode( "\n", array_column( ConnectionsPage::openhands_rights_lines( $result ), 1 ) );

		$this->assertStringContainsString( '2 of 20 sandbox starts left today', $text );
		$this->assertStringContainsString( 'Credit balance: ≈ 11,50', $text );
		$this->assertStringNotContainsString( 'account balance: not queryable', $text );
		$this->assertStringNotContainsString( 'oh-key-0123456789', $text );
	}

	public function test_rights_block_keeps_the_old_hint_without_a_balance(): void {
		$result = array(
			'provider'    => 'openhands',
			'kind'        => 'key',
			'cloud'       => true,
			'valid'       => true,
			'http'        => 200,
			'account'     => 'a@example.org',
			'anchor'      => 'present',
			'sandbox'     => 'RUNNING',
			'model'       => '',
			'tools'       => false,
			'rate'        => array(),
			'calls_limit' => 100,
			'starts'      => null,
			'credits'     => null,
			'credits_at'  => 0,
		);

		$text = implode( "\n", array_column( ConnectionsPage::openhands_rights_lines( $result ), 1 ) );

		$this->assertStringContainsString( 'Rate limits and account balance: not queryable', $text );
	}
}
