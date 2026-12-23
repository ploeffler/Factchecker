<?php

namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\AI\OpenHands;
use Factchecker\AI\Registry;
use Factchecker\AI\Warmup;
use Factchecker\Connections\Repository;
use Factchecker\Run\Runner;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';
require_once __DIR__ . '/Support/WarmupWpStubs.php';

/**
 * Warm-up at run start: the wake-up runs before the stages, the three sandbox states
 * and the stored state line. Every server answer is mocked; nothing is sent to a real
 * service.
 */
final class WarmupTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		$GLOBALS['fc_ai_http']  = static function (): array {
			throw new \RuntimeException( 'No HTTP call expected in this test.' );
		};
		Registry::register();
		update_option( OpenHands::OPT_CONVERSATION, 'conv-1' );
		update_option( OpenHands::OPT_SANDBOX, 'sb-1' );
		$this->connect( OpenHands::id() );
	}

	private function connect( string $driver, string $key = 'oh-key-0123456789' ): void {
		$settings = OpenHands::id() === $driver
			? array(
				'base_url'  => 'https://oh.example',
				'api_key'   => $key,
				'llm_model' => '',
			)
			: array();
		update_option(
			Repository::OPTION,
			array(
				array(
					'id'          => $driver . '-1',
					'driver'      => $driver,
					'label'       => 'X',
					'purposes'    => array( 'check' ),
					'settings'    => $settings,
					'limit_calls' => 100,
					'order'       => 1,
				),
			)
		);
		update_option( Registry::ACTIVE_OPTION, $driver . '-1' );
	}

	/**
	 * Fake OpenHands server: conversation record and resume answer.
	 *
	 * @param string              $sandbox     Sandbox state in the conversation record.
	 * @param int                 $conversation HTTP status of the conversation call.
	 * @param int                 $resume      HTTP status of the resume call.
	 * @param array<string,mixed> $resume_body Body of the resume answer.
	 */
	private function server( string $sandbox, int $conversation = 200, int $resume = 200, array $resume_body = array() ): void {
		$GLOBALS['fc_ai_http'] = static function ( string $url ) use ( $sandbox, $conversation, $resume, $resume_body ): array {
			if ( str_contains( $url, '/api/v1/app-conversations?ids=' ) ) {
				return array(
					$conversation,
					200 === $conversation ? array( array( 'id' => 'conv-1', 'sandbox_status' => $sandbox, 'sandbox_id' => 'sb-1' ) ) : array(),
				);
			}
			if ( str_contains( $url, '/resume' ) ) {
				return array( $resume, $resume_body );
			}
			return array( 404, array() );
		};
	}

	/** @return array<int,array{url:string,args:array<string,mixed>}> */
	private function calls(): array {
		return $GLOBALS['fc_ai_calls'];
	}

	/** @return string[] */
	private function methods(): array {
		return array_map( static fn( array $call ): string => (string) ( $call['args']['method'] ?? '' ), $this->calls() );
	}

	/** @return string[] */
	private function urls(): array {
		return array_map( static fn( array $call ): string => (string) $call['url'], $this->calls() );
	}

	private function assert_no_creation(): void {
		foreach ( $this->calls() as $call ) {
			if ( 'POST' === ( $call['args']['method'] ?? '' ) ) {
				$this->assertStringEndsWith( '/resume', (string) $call['url'], 'the only write is the resume of the existing sandbox' );
			}
		}
	}

	public function test_sleeping_sandbox_is_woken_before_the_stages(): void {
		$this->server( 'PAUSED' );
		Warmup::before_stages( Runner::STAGES );
		$state = Warmup::state();

		$this->assertSame( OpenHands::WAKE_SLEEPING, $state['state'] );
		$this->assertSame( 'PAUSED', $state['status'] );
		$this->assertGreaterThan( 0, (int) $state['at'] );
		$this->assertSame( array( 'GET', 'POST' ), $this->methods() );
		$this->assertStringContainsString( '/api/v1/sandboxes/sb-1/resume', $this->urls()[1] );
		$this->assertStringContainsString( 'sleeping', Warmup::text( $state ) );
		$this->assertStringContainsString( 'woken', Warmup::text( $state ) );
		$this->assertSame( 'info', Warmup::kind( $state ) );
		$this->assert_no_creation();
	}

	public function test_running_sandbox_is_only_read(): void {
		$this->server( 'RUNNING' );
		Warmup::before_stages( Runner::STAGES );
		$state = Warmup::state();

		$this->assertSame( OpenHands::WAKE_RUNNING, $state['state'] );
		$this->assertSame( array( 'GET' ), $this->methods() );
		$this->assertStringContainsString( 'are running', Warmup::text( $state ) );
		$this->assertSame( 'ok', Warmup::kind( $state ) );
		$this->assert_no_creation();
	}

	public function test_starting_sandbox_is_only_read(): void {
		$this->server( 'STARTING' );
		Warmup::before_stages( Runner::STAGES );
		$state = Warmup::state();

		$this->assertSame( OpenHands::WAKE_STARTING, $state['state'] );
		$this->assertSame( array( 'GET' ), $this->methods() );
		$this->assertStringContainsString( 'starting', strtolower( Warmup::text( $state ) ) );
		$this->assertSame( 'info', Warmup::kind( $state ) );
	}

	public function test_missing_sandbox_is_reported_and_nothing_is_created(): void {
		delete_option( OpenHands::OPT_CONVERSATION );
		Warmup::before_stages( Runner::STAGES );
		$state = Warmup::state();
		$this->assertSame( array(), $this->calls() );
		$this->assertSame( OpenHands::WAKE_MISSING, $state['state'] );
		$this->assertStringContainsString( 'missing', Warmup::text( $state ) );
		$this->assertStringContainsString( 'Initialize', Warmup::text( $state ) );
		$this->assertSame( 'warn', Warmup::kind( $state ) );

		$GLOBALS['fc_ai_calls'] = array();
		update_option( OpenHands::OPT_CONVERSATION, 'conv-1' );
		$this->server( 'PAUSED', 404 );
		Warmup::before_stages( Runner::STAGES );
		$state = Warmup::state();
		$this->assertSame( array( 'GET' ), $this->methods() );
		$this->assertSame( OpenHands::WAKE_MISSING, $state['state'] );
		$this->assertSame( 'gone', $state['status'] );
		$this->assertStringContainsString( 'no longer exists', Warmup::text( $state ) );

		$GLOBALS['fc_ai_calls'] = array();
		$this->server( 'MISSING' );
		Warmup::before_stages( Runner::STAGES );
		$state = Warmup::state();
		$this->assertSame( OpenHands::WAKE_MISSING, $state['state'] );
		$this->assertStringContainsString( 'in state missing', Warmup::text( $state ) );
		$this->assert_no_creation();
	}

	public function test_missing_key_sends_nothing(): void {
		$this->connect( OpenHands::id(), '' );
		Warmup::before_stages( Runner::STAGES );
		$state = Warmup::state();

		$this->assertSame( array(), $this->calls() );
		$this->assertSame( OpenHands::WAKE_MISSING, $state['state'] );
		$this->assertSame( 'nokey', $state['status'] );
		$this->assertStringContainsString( 'No API key', Warmup::text( $state ) );
	}

	public function test_failed_resume_is_stored_without_the_key(): void {
		$this->server( 'PAUSED', 200, 500, array( 'error' => array( 'message' => 'bad oh-key-0123456789' ) ) );
		Warmup::before_stages( Runner::STAGES );
		$state = Warmup::state();

		$this->assertSame( Warmup::ERROR, $state['state'] );
		$this->assertStringContainsString( '***', (string) $state['error'] );
		$this->assertStringNotContainsString( 'oh-key-0123456789', (string) $state['error'] );
		$this->assertStringNotContainsString( 'oh-key-0123456789', Warmup::text( $state ) );
		$this->assertSame( 'bad', Warmup::kind( $state ) );
	}

	public function test_the_wake_up_does_not_wait_long_for_the_server(): void {
		$this->server( 'PAUSED' );
		Warmup::before_stages( Runner::STAGES );

		foreach ( $this->calls() as $call ) {
			$this->assertSame( 10, (int) $call['args']['timeout'], 'the wake-up must not hold up the run' );
		}
	}

	public function test_only_a_run_with_the_check_stage_wakes(): void {
		$this->server( 'PAUSED' );

		$this->assertFalse( Warmup::before_stages( array( 'fetch', 'publish' ) ) );
		$this->assertSame( array(), $this->calls() );
		$this->assertSame( array(), Warmup::state() );

		$this->assertTrue( Warmup::before_stages( array( 'fetch', 'check' ) ) );
		$this->assertSame( array( 'GET', 'POST' ), $this->methods() );
		$this->assertSame( OpenHands::WAKE_SLEEPING, Warmup::state()['state'] );
	}

	public function test_a_run_without_openhands_does_not_wake(): void {
		$this->connect( 'anthropic' );
		Warmup::before_stages( Runner::STAGES );
		$this->assertSame( array(), $this->calls() );
		$this->assertSame( array(), Warmup::state() );
	}

	public function test_runner_wakes_before_the_first_stage(): void {
		$this->server( 'PAUSED' );
		$during_fetch = array();
		add_filter(
			'factchecker_stage_fetch',
			static function () use ( &$during_fetch ): void {
				$during_fetch['calls'] = $GLOBALS['fc_ai_calls'];
				$during_fetch['warm']  = Warmup::state();
				$during_fetch['last']  = (int) get_option( Runner::LAST_RUN, 0 );
			}
		);

		$this->assertTrue( Runner::run( 'test', array( 'fetch', 'check' ) ) );

		$this->assertCount( 2, $during_fetch['calls'], 'the sandbox is woken before the feeds are fetched' );
		$this->assertSame( OpenHands::WAKE_SLEEPING, $during_fetch['warm']['state'], 'the state is visible while the run is still going' );
		$this->assertSame( 0, $during_fetch['last'], 'the wake-up runs before the stages and before the run is recorded' );
		$this->assertGreaterThan( 0, (int) get_option( Runner::LAST_RUN, 0 ) );
		$this->assertFalse( get_transient( 'factchecker_run_lock' ) );
	}

	public function test_a_failed_wake_does_not_stop_the_run(): void {
		$GLOBALS['fc_ai_http'] = static function (): array {
			throw new AiException( 'network down for oh-key-0123456789' );
		};
		$ran = false;
		add_filter(
			'factchecker_stage_fetch',
			static function () use ( &$ran ): void {
				$ran = true;
			}
		);

		$this->assertTrue( Runner::run( 'test', array( 'fetch', 'check' ) ) );

		$state = Warmup::state();
		$this->assertTrue( $ran, 'the stages still run' );
		$this->assertSame( Warmup::ERROR, $state['state'] );
		$this->assertStringContainsString( 'network down', (string) $state['error'] );
		$this->assertStringNotContainsString( 'oh-key-0123456789', (string) $state['error'] );
	}

	public function test_state_line_is_empty_for_unknown_states(): void {
		$this->assertSame( '', Warmup::text( array( 'state' => 'other' ) ) );
		$this->assertSame( 'warn', Warmup::kind( array( 'state' => 'other' ) ) );
	}
}
