<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\AI\OpenHands;
use Factchecker\Connections\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

/**
 * OpenHands tab: session limit and model handover in the health block.
 * Every HTTP answer is mocked; no real request and no model call is made.
 */
final class OpenHandsTabTest extends TestCase {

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

	/**
	 * Connection used by the tests.
	 *
	 * @param array<string,string> $settings Changed settings.
	 */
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
							'base_url'  => 'https://oh.example',
							'api_key'   => 'oh-key-0123456789',
							'llm_model' => '',
							'tools'     => '0',
						),
						$settings
					),
				)
			)
		);
	}

	/**
	 * Sessions of the fake account.
	 *
	 * @param int $running Running sessions.
	 * @return array<int,array<string,mixed>>
	 */
	private function sessions( int $running ): array {
		$items = array();
		for ( $i = 0; $i < $running; $i++ ) {
			$items[] = array(
				'id'               => 'conv-' . $i,
				'execution_status' => 'running',
			);
		}
		return $items;
	}

	/**
	 * Fake server for a read-only check: key, session search, quota, balance and conversation.
	 *
	 * @param int    $running  Running sessions.
	 * @param string $sandbox  Sandbox state of the anchor conversation.
	 * @param int    $search   HTTP status of the session search.
	 */
	private function inspect_server( int $running = 2, string $sandbox = 'RUNNING', int $search = 200 ): void {
		$this->mock(
			function ( string $url ) use ( $running, $sandbox, $search ): array {
				if ( str_contains( $url, '/api/v1/users/me' ) ) {
					return array( 200, array( 'email' => 'a@example.org' ) );
				}
				if ( str_contains( $url, '/api/v1/app-conversations/search' ) ) {
					return 200 === $search ? array( 200, array( 'items' => $this->sessions( $running ) ) ) : array( $search, array() );
				}
				if ( str_contains( $url, '/api/v1/app-conversations?ids=' ) ) {
					return array( 200, array( array( 'sandbox_status' => $sandbox ) ) );
				}
				if ( str_contains( $url, '/api/quota/status' ) ) {
					return array(
						200,
						array(
							'daily_limit' => 20,
							'used_today'  => 1,
							'remaining'   => 19,
							'reset_at'    => '',
						),
					);
				}
				if ( str_contains( $url, '/api/billing/credits' ) ) {
					return array( 200, array( 'credits' => 5.0 ) );
				}
				return array( 404, array() );
			}
		);
	}

	/**
	 * Fake server for a start: session search, quota, sandbox, conversation and start.
	 *
	 * @param int $running   Running sessions.
	 * @param int $remaining Sandbox starts left today.
	 */
	private function start_server( int $running = 0, int $remaining = 10 ): void {
		$this->mock(
			function ( string $url ) use ( $running, $remaining ): array {
				if ( str_contains( $url, '/api/v1/app-conversations/search' ) ) {
					return array( 200, array( 'items' => $this->sessions( $running ) ) );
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
	 * Stored result of inspect() as the health function receives it.
	 *
	 * @param array<string,mixed> $over Changed fields.
	 * @return array<string,mixed>
	 */
	private function probe( array $over = array() ): array {
		return array_merge(
			array(
				'provider' => 'openhands',
				'checked'  => 1000000,
				'kind'     => 'key',
				'cloud'    => true,
				'valid'    => true,
				'http'     => 200,
				'account'  => 'a@example.org',
				'anchor'   => 'present',
				'sandbox'  => 'RUNNING',
				'model'    => '',
				'tools'    => false,
				'rate'     => array(),
			),
			$over
		);
	}

	/**
	 * Stored result of inspect() for the rights block.
	 *
	 * @param array<string,mixed> $over Changed fields.
	 * @return array<string,mixed>
	 */
	private function rights_result( array $over = array() ): array {
		return array_merge(
			$this->probe(
				array(
					'calls_limit' => 100,
					'starts'      => array(
						'daily_limit' => 20,
						'used_today'  => 1,
						'remaining'   => 19,
						'reset_at'    => '',
						'fetched_at'  => 1000000,
						'day'         => gmdate( 'Y-m-d' ),
					),
					'credits'     => 5.0,
					'credits_at'  => 1000000,
					'running'     => 0,
				)
			),
			$over
		);
	}

	/**
	 * Texts of the rights block.
	 *
	 * @param array<string,mixed> $result Stored result.
	 */
	private function rights_text( array $result ): string {
		return implode( "\n", array_column( ConnectionsPage::openhands_rights_lines( $result ), 1 ) );
	}

	public function test_inspect_reads_the_running_sessions_and_the_started_model(): void {
		update_option( OpenHands::OPT_MODEL, 'openhands/deepseek-v4.1-flash' );
		$this->inspect_server( 3 );

		$result = $this->provider( array( 'llm_model' => 'openhands/deepseek-v4.1-flash' ) )->inspect();

		$this->assertSame( 3, $result['running'] );
		$this->assertSame( 'openhands/deepseek-v4.1-flash', $result['model_started'] );
		$this->assertSame( 'openhands/deepseek-v4.1-flash', $result['model'] );

		foreach ( $this->calls as $call ) {
			$this->assertSame( 'GET', $call['args']['method'], 'the check only reads' );
		}
		$search = array_values( array_filter( $this->calls, static fn( array $call ): bool => str_contains( $call['url'], '/app-conversations/search' ) ) );
		$this->assertCount( 1, $search );
		$this->assertStringContainsString( 'include_sub_conversations=true', $search[0]['url'] );
	}

	public function test_inspect_tolerates_an_unreadable_session_search(): void {
		$this->inspect_server( 0, 'RUNNING', 500 );

		$result = $this->provider()->inspect();

		$this->assertNull( $result['running'] );
		$this->assertSame( 'RUNNING', $result['sandbox'] );
	}

	public function test_inspect_without_an_anchor_records_no_started_model(): void {
		update_option( OpenHands::OPT_MODEL, 'openhands/old' );
		delete_option( OpenHands::OPT_CONVERSATION );
		$this->inspect_server( 0 );

		$result = $this->provider()->inspect();

		$this->assertSame( 'missing', $result['anchor'] );
		$this->assertNull( $result['model_started'] );
	}

	public function test_initialize_stores_the_model_that_was_handed_over(): void {
		$this->start_server();

		$this->provider( array( 'llm_model' => ' openhands/sonnet-4.6 ' ) )->initialize();

		$this->assertSame( 'openhands/sonnet-4.6', OpenHands::model_started() );
		$this->assertSame( 'openhands/sonnet-4.6', $this->start_body()['llm_model'] );
	}

	public function test_initialize_stores_the_account_default_as_an_empty_model(): void {
		$this->start_server();

		$this->provider()->initialize();

		$this->assertSame( '', OpenHands::model_started() );
		$this->assertArrayNotHasKey( 'llm_model', $this->start_body() );
	}

	public function test_a_rebuild_updates_the_stored_model(): void {
		update_option( OpenHands::OPT_MODEL, 'openhands/old' );
		$this->start_server();

		$this->provider( array( 'llm_model' => 'openhands/new' ) )->initialize();

		$this->assertSame( 'openhands/new', OpenHands::model_started() );
	}

	public function test_health_shows_the_session_count_against_the_limit(): void {
		$health = OpenHands::health( $this->probe( array( 'running' => 2 ) ) );

		$this->assertSame( 'ready', $health['state'] );
		$this->assertSame( 'info', $health['notes'][0][0] );
		$this->assertStringContainsString( 'Sessions: 2 of 5 running', $health['notes'][0][1] );
	}

	public function test_health_warns_when_all_session_places_are_in_use(): void {
		$health = OpenHands::health( $this->probe( array( 'running' => OpenHands::MAX_RUNNING ) ) );

		$this->assertSame( 'ready', $health['state'], 'the running base session stays usable' );
		$this->assertSame( 'warn', $health['notes'][0][0] );
		$this->assertStringContainsString( '5 of 5 running', $health['notes'][0][1] );
		$this->assertStringContainsString( 'No new start until one ends', $health['notes'][0][1] );
		$this->assertStringContainsString( 'stay usable', $health['notes'][0][1] );
	}

	public function test_health_says_when_the_session_count_is_not_readable(): void {
		$health = OpenHands::health( $this->probe( array( 'running' => null ) ) );

		$this->assertSame( 'info', $health['notes'][0][0] );
		$this->assertStringContainsString( 'not readable', $health['notes'][0][1] );
	}

	public function test_health_warns_when_the_model_setting_differs_from_the_start(): void {
		$health = OpenHands::health(
			$this->probe(
				array(
					'model'         => 'openhands/new',
					'model_started' => 'openhands/old',
				)
			)
		);

		$this->assertSame( 'warn', $health['notes'][0][0] );
		$this->assertStringContainsString( 'openhands/old', $health['notes'][0][1] );
		$this->assertStringContainsString( 'openhands/new', $health['notes'][0][1] );
		$this->assertStringContainsString( 'keeps it', $health['notes'][0][1] );
		$this->assertStringContainsString( '"Rebuild"', $health['notes'][0][1] );
	}

	public function test_health_names_the_account_default_in_the_model_handover(): void {
		$started_default = OpenHands::health(
			$this->probe(
				array(
					'model'         => 'openhands/new',
					'model_started' => '',
				)
			)
		);
		$this->assertStringContainsString( 'the account default', $started_default['notes'][0][1] );
		$this->assertStringContainsString( 'openhands/new', $started_default['notes'][0][1] );

		$configured_default = OpenHands::health(
			$this->probe(
				array(
					'model'         => '',
					'model_started' => 'openhands/old',
				)
			)
		);
		$this->assertStringContainsString( 'openhands/old', $configured_default['notes'][0][1] );
		$this->assertStringContainsString( 'the account default', $configured_default['notes'][0][1] );
	}

	public function test_health_confirms_a_matching_model(): void {
		$health = OpenHands::health(
			$this->probe(
				array(
					'model'         => 'openhands/sonnet',
					'model_started' => 'openhands/sonnet',
				)
			)
		);

		$this->assertSame( 'info', $health['notes'][0][0] );
		$this->assertStringContainsString( 'handed over at the last start', $health['notes'][0][1] );
	}

	public function test_health_has_no_notes_without_a_recorded_start(): void {
		$this->assertSame( array(), OpenHands::health( $this->probe() )['notes'] );
		$this->assertSame( array(), OpenHands::health( null )['notes'] );
		$this->assertSame( array(), OpenHands::health( $this->probe( array( 'valid' => false, 'http' => 401, 'running' => 5 ) ) )['notes'] );
		$this->assertSame( array(), OpenHands::health( $this->probe( array( 'anchor' => 'gone', 'running' => 5 ) ) )['notes'] );
	}

	public function test_health_lines_append_the_session_and_model_notes(): void {
		$lines = ConnectionsPage::health_lines(
			array(
				'state'  => 'ready',
				'reason' => 'All good.',
				'notes'  => array(
					array( 'warn', 'Sessions: 5 of 5 running.' ),
					array( 'info', 'Model: openhands/sonnet, handed over at the last start.' ),
				),
			)
		);

		$this->assertCount( 3, $lines );
		$this->assertSame( 'ok', $lines[0][0] );
		$this->assertSame( 'warn', $lines[1][0] );
		$this->assertSame( 'info', $lines[2][0] );
	}

	public function test_rights_lines_show_sessions_and_the_model_handover(): void {
		$text = $this->rights_text(
			$this->rights_result(
				array(
					'running'       => 4,
					'model'         => 'openhands/sonnet',
					'model_started' => 'openhands/sonnet',
				)
			)
		);

		$this->assertStringContainsString( 'Sessions: 4 of 5 running', $text );
		$this->assertStringContainsString( 'Model: openhands/sonnet, handed over at the last start', $text );
	}

	public function test_rights_lines_warn_when_the_setting_differs_from_the_start(): void {
		$lines = ConnectionsPage::openhands_rights_lines(
			$this->rights_result(
				array(
					'model'         => 'openhands/new',
					'model_started' => 'openhands/old',
				)
			)
		);
		$warn  = array_values( array_filter( $lines, static fn( array $line ): bool => 'warn' === $line[0] && str_contains( $line[1], 'Model handover' ) ) );

		$this->assertCount( 1, $warn );
		$this->assertStringContainsString( 'openhands/old', $warn[0][1] );
		$this->assertStringContainsString( 'openhands/new', $warn[0][1] );
		$this->assertStringContainsString( '"Rebuild"', $warn[0][1] );
	}

	public function test_the_key_reaches_neither_the_health_block_nor_the_rights_block(): void {
		$this->inspect_server( 3 );

		$result = $this->provider()->inspect();
		$lines  = array_merge(
			ConnectionsPage::health_lines( OpenHands::health( $result ) ),
			ConnectionsPage::openhands_rights_lines( $result )
		);

		$this->assertStringNotContainsString( 'oh-key-0123456789', (string) wp_json_encode( $result ) );
		$this->assertStringNotContainsString( 'oh-key-0123456789', implode( "\n", array_column( $lines, 1 ) ) );
	}

	public function test_health_stays_pure_with_session_and_model_notes(): void {
		$probe  = $this->probe(
			array(
				'running'       => 5,
				'model'         => 'openhands/new',
				'model_started' => 'openhands/old',
			)
		);
		$before = $GLOBALS['factchecker_test_options'];

		OpenHands::health( $probe );
		OpenHands::health( null, true );

		$this->assertSame( array(), $GLOBALS['fc_ai_calls'], 'no request' );
		$this->assertSame( $before, $GLOBALS['factchecker_test_options'], 'no option written' );
	}
}
