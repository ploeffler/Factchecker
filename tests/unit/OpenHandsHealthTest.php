<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\AI\AiException;
use Factchecker\AI\OpenHands;
use Factchecker\Connections\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

final class OpenHandsHealthTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		$GLOBALS['fc_ai_http']  = static function (): array {
			return array( 500, array() );
		};
	}

	private function provider( string $key = 'oh-SECRETSECRET' ): OpenHands {
		return new OpenHands( Connection::from_array( array( 'id' => 'oh-1', 'driver' => 'openhands', 'label' => 'OH', 'purposes' => array( 'check' ), 'settings' => array( 'api_key' => $key, 'base_url' => 'https://app.all-hands.dev', 'llm_model' => '', 'tools' => '0' ) ) ) );
	}

	/**
	 * Result of inspect() as the health function receives it.
	 *
	 * @param array<string,mixed> $over Changed fields.
	 * @return array<string,mixed>
	 */
	private function probe( array $over = array() ): array {
		return array_merge(
			array(
				'provider' => 'openhands',
				'checked'  => 1700000000,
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

	public function test_running_sandbox_with_answering_base_session_is_ready(): void {
		$health = OpenHands::health( $this->probe() );
		$this->assertSame( 'ready', $health['state'] );
		$this->assertStringContainsString( 'running', $health['reason'] );
	}

	public function test_paused_sandbox_is_limited_and_names_the_resume(): void {
		$health = OpenHands::health( $this->probe( array( 'sandbox' => 'PAUSED' ) ) );
		$this->assertSame( 'limited', $health['state'] );
		$this->assertStringContainsString( '"Resume"', $health['reason'] );
	}

	public function test_missing_base_session_points_to_initialize_and_gone_one_to_rebuild(): void {
		$missing = OpenHands::health( $this->probe( array( 'anchor' => 'missing', 'sandbox' => '' ) ) );
		$this->assertSame( 'broken', $missing['state'] );
		$this->assertStringContainsString( '"Initialize"', $missing['reason'] );

		$gone = OpenHands::health( $this->probe( array( 'anchor' => 'gone' ) ) );
		$this->assertSame( 'broken', $gone['state'] );
		$this->assertStringContainsString( '"Rebuild"', $gone['reason'] );
	}

	public function test_missing_or_error_sandbox_is_out_of_order(): void {
		foreach ( array( 'MISSING', 'ERROR' ) as $state ) {
			$health = OpenHands::health( $this->probe( array( 'sandbox' => $state ) ) );
			$this->assertSame( 'broken', $health['state'], $state );
			$this->assertStringContainsString( strtolower( $state ), $health['reason'] );
			$this->assertStringContainsString( '"Rebuild"', $health['reason'] );
		}
	}

	public function test_unknown_or_starting_sandbox_is_limited(): void {
		foreach ( array( 'STARTING', '' ) as $state ) {
			$health = OpenHands::health( $this->probe( array( 'sandbox' => $state ) ) );
			$this->assertSame( 'limited', $health['state'], $state );
			$this->assertStringContainsString( '"Check key and rights"', $health['reason'] );
		}
	}

	public function test_missing_or_rejected_key_is_out_of_order(): void {
		$empty = OpenHands::health( $this->probe( array( 'kind' => 'empty', 'valid' => null, 'http' => null, 'anchor' => 'unknown', 'sandbox' => '' ) ) );
		$this->assertSame( 'broken', $empty['state'] );
		$this->assertStringContainsString( 'No key', $empty['reason'] );

		$rejected = OpenHands::health( $this->probe( array( 'valid' => false, 'http' => 401, 'anchor' => 'unknown', 'sandbox' => '' ) ) );
		$this->assertSame( 'broken', $rejected['state'] );
		$this->assertStringContainsString( '401', $rejected['reason'] );
	}

	public function test_server_error_is_out_of_order_with_its_own_reason(): void {
		$health = OpenHands::health( $this->probe( array( 'error' => 'HTTP 502 bad gateway' ) ) );
		$this->assertSame( 'broken', $health['state'] );
		$this->assertSame( 'HTTP 502 bad gateway', $health['reason'] );
	}

	public function test_not_checked_yet_is_limited_and_asks_for_the_check(): void {
		$health = OpenHands::health( null );
		$this->assertSame( 'limited', $health['state'] );
		$this->assertStringContainsString( '"Check key and rights"', $health['reason'] );
	}

	public function test_pending_task_is_limited(): void {
		$health = OpenHands::health( $this->probe(), true );
		$this->assertSame( 'limited', $health['state'] );
		$this->assertStringContainsString( 'not answered', $health['reason'] );
	}

	public function test_health_is_pure(): void {
		$probe = $this->probe( array( 'sandbox' => 'PAUSED' ) );
		update_option( 'factchecker_unrelated', 'keep' );
		$before = $GLOBALS['factchecker_test_options'];

		OpenHands::health( $probe );
		OpenHands::health( null, true );

		$this->assertSame( array(), $GLOBALS['fc_ai_calls'], 'no request' );
		$this->assertSame( $before, $GLOBALS['factchecker_test_options'], 'no option written' );
		$this->assertSame( 'keep', get_option( 'factchecker_unrelated' ) );
	}

	public function test_health_lines_map_the_three_states_to_a_symbol(): void {
		$ready = ConnectionsPage::health_lines( array( 'state' => 'ready', 'reason' => 'All good.' ) );
		$this->assertSame( 'ok', $ready[0][0] );
		$this->assertStringContainsString( 'Ready: All good.', $ready[0][1] );

		$limited = ConnectionsPage::health_lines( array( 'state' => 'limited', 'reason' => 'Partly.' ) );
		$this->assertSame( 'warn', $limited[0][0] );
		$this->assertStringContainsString( 'Limited: Partly.', $limited[0][1] );

		$broken = ConnectionsPage::health_lines( array( 'state' => 'broken', 'reason' => 'Nothing works.' ) );
		$this->assertSame( 'bad', $broken[0][0] );
		$this->assertStringContainsString( 'Out of order: Nothing works.', $broken[0][1] );

		$unknown = ConnectionsPage::health_lines( array( 'state' => 'invented', 'reason' => 'Hm.' ) );
		$this->assertSame( 'warn', $unknown[0][0] );
		$this->assertStringContainsString( 'Limited: Hm.', $unknown[0][1] );
	}

	public function test_resume_button_only_for_a_sandbox_that_can_be_woken(): void {
		$this->assertTrue( ConnectionsPage::health_can_resume( $this->probe( array( 'sandbox' => 'PAUSED' ) ) ) );
		$this->assertTrue( ConnectionsPage::health_can_resume( $this->probe( array( 'sandbox' => 'STARTING' ) ) ) );
		$this->assertFalse( ConnectionsPage::health_can_resume( $this->probe() ) );
		$this->assertFalse( ConnectionsPage::health_can_resume( $this->probe( array( 'sandbox' => 'MISSING' ) ) ) );
		$this->assertFalse( ConnectionsPage::health_can_resume( $this->probe( array( 'anchor' => 'gone' ) ) ) );
		$this->assertFalse( ConnectionsPage::health_can_resume( null ) );
	}

	public function test_no_key_reaches_the_health_text(): void {
		$GLOBALS['fc_ai_http'] = static function ( string $url ): array {
			return str_contains( $url, '/users/me' ) ? array( 401, array() ) : array( 404, array() );
		};
		$result = $this->provider()->inspect();
		$lines  = ConnectionsPage::health_lines( OpenHands::health( $result ) );
		$this->assertStringNotContainsString( 'SECRETSECRET', implode( "\n", array_column( $lines, 1 ) ) );
	}

	public function test_resume_posts_to_the_resume_endpoint_of_the_stored_sandbox(): void {
		update_option( OpenHands::OPT_SANDBOX, 'sb-1' );
		$GLOBALS['fc_ai_http'] = static function (): array {
			return array( 200, array( 'status' => 'RESUMING' ) );
		};

		$result = $this->provider()->resume();

		$this->assertSame( 'sb-1', $result['sandbox_id'] );
		$this->assertSame( 200, $result['http'] );
		$this->assertCount( 1, $GLOBALS['fc_ai_calls'] );
		$this->assertSame( 'POST', $GLOBALS['fc_ai_calls'][0]['args']['method'] );
		$this->assertStringEndsWith( '/api/v1/sandboxes/sb-1/resume', $GLOBALS['fc_ai_calls'][0]['url'] );
		$this->assertStringNotContainsString( 'SECRETSECRET', (string) wp_json_encode( $result ) );
	}

	public function test_resume_without_a_sandbox_sends_nothing(): void {
		try {
			$this->provider()->resume();
			$this->fail( 'expected AiException' );
		} catch ( AiException $e ) {
			$this->assertStringContainsString( 'no sandbox', $e->getMessage() );
		}
		$this->assertSame( array(), $GLOBALS['fc_ai_calls'] );
	}

	public function test_resume_reports_a_gone_sandbox_and_http_errors(): void {
		update_option( OpenHands::OPT_SANDBOX, 'sb-1' );
		foreach ( array( 404 => 'no longer exists', 500 => 'HTTP 500' ) as $status => $word ) {
			$GLOBALS['fc_ai_http'] = static function () use ( $status ): array {
				return array( $status, array() );
			};
			try {
				$this->provider()->resume();
				$this->fail( 'expected AiException for ' . $status );
			} catch ( AiException $e ) {
				$this->assertStringContainsString( $word, $e->getMessage(), (string) $status );
			}
		}
	}
}
