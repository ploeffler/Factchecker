<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\AI\Checks;
use Factchecker\AI\OpenHands;
use Factchecker\AI\Registry;
use Factchecker\Connections\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

final class OpenHandsRightsTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		Registry::register();
		update_option( OpenHands::OPT_CONVERSATION, 'conv-1' );
	}

	private function provider( string $key = 'oh-SECRETSECRET', string $url = 'https://app.all-hands.dev', string $tools = '0' ): OpenHands {
		return new OpenHands( Connection::from_array( array( 'id' => 'oh-1', 'driver' => 'openhands', 'label' => 'OH', 'purposes' => array( 'check' ), 'settings' => array( 'api_key' => $key, 'base_url' => $url, 'llm_model' => '', 'tools' => $tools ) ) ) );
	}

	private function server( int $me, int $conv = 200, string $sandbox = 'RUNNING', array $headers = array() ): void {
		$GLOBALS['fc_ai_http'] = static function ( string $url ) use ( $me, $conv, $sandbox, $headers ): array {
			if ( str_contains( $url, '/api/v1/users/me' ) ) {
				return array( $me, 200 === $me ? array( 'email' => 'a@example.org' ) : array(), $headers );
			}
			if ( str_contains( $url, '/api/v1/app-conversations' ) ) {
				return array( $conv, 200 === $conv ? array( array( 'id' => 'conv-1', 'sandbox_status' => $sandbox ) ) : array() );
			}
			return array( 404, array() );
		};
	}

	private function text( array $result ): string {
		return implode( "\n", array_column( ConnectionsPage::rights_lines( $result ), 1 ) );
	}

	private function assert_read_only(): void {
		foreach ( $GLOBALS['fc_ai_calls'] as $call ) {
			$this->assertSame( 'GET', $call['args']['method'], 'no write call' );
		}
	}

	public function test_valid_key_shows_account_sandbox_model_and_not_queryable_parts(): void {
		$this->server( 200 );
		$result = $this->provider()->inspect();
		$text   = $this->text( $result );
		$this->assertTrue( $result['valid'] );
		$this->assertStringContainsString( 'OpenHands Cloud', $text );
		$this->assertStringContainsString( 'a@example.org', $text );
		$this->assertStringContainsString( 'sandbox is running', $text );
		$this->assertStringContainsString( 'account default', $text );
		$this->assertStringContainsString( 'Model list and capabilities: not queryable', $text );
		$this->assertStringContainsString( 'Rate limits and account balance: not queryable', $text );
		$this->assertStringNotContainsString( 'SECRETSECRET', (string) json_encode( $result ) );
		$this->assert_read_only();
	}

	public function test_rejected_key_401_and_403(): void {
		foreach ( array( 401, 403 ) as $code ) {
			$this->server( $code );
			$result = $this->provider()->inspect();
			$this->assertFalse( $result['valid'] );
			$this->assertStringContainsString( 'Key rejected', $this->text( $result ) );
		}
		$this->assert_read_only();
	}

	public function test_empty_key_sends_nothing(): void {
		$result = $this->provider( '' )->inspect();
		$this->assertSame( array(), $GLOBALS['fc_ai_calls'] );
		$this->assertStringContainsString( 'No key entered', $this->text( $result ) );
	}

	public function test_anchor_missing_and_conversation_gone(): void {
		$this->server( 200 );
		delete_option( OpenHands::OPT_CONVERSATION );
		$this->assertStringContainsString( 'click "Initialize"', $this->text( $this->provider()->inspect() ) );

		update_option( OpenHands::OPT_CONVERSATION, 'conv-1' );
		$this->server( 200, 404 );
		$this->assertStringContainsString( 'no longer exists', $this->text( $this->provider()->inspect() ) );
		$this->assert_read_only();
	}

	public function test_every_sandbox_state_is_read_without_waking_it(): void {
		foreach ( array( 'RUNNING' => 'running', 'PAUSED' => 'paused', 'MISSING' => 'missing', 'ERROR' => 'error', 'STARTING' => 'starting' ) as $state => $word ) {
			$GLOBALS['fc_ai_calls'] = array();
			$this->server( 200, 200, $state );
			$text = $this->text( $this->provider()->inspect() );
			$this->assertStringContainsString( $word, $text, $state );
			$this->assert_read_only();
		}
		$this->server( 200, 200, 'PAUSED' );
		$this->assertStringContainsString( 'does not wake it', $this->text( $this->provider()->inspect() ) );
	}

	public function test_own_server_and_headers_when_the_server_sends_them(): void {
		$this->server( 200, 200, 'RUNNING', array( 'X-RateLimit-Remaining' => '5' ) );
		$result = $this->provider( 'k', 'https://oh.example.org', '1' )->inspect();
		$text   = $this->text( $result );
		$this->assertFalse( $result['cloud'] );
		$this->assertStringContainsString( 'your own OpenHands server', $text );
		$this->assertStringContainsString( 'x-ratelimit-remaining: 5', $text );
		$this->assertStringContainsString( 'switched on', $text );
		$this->assertStringContainsString( 'without a limit', $text );
	}

	public function test_result_is_stored_with_its_time(): void {
		$this->server( 200 );
		Checks::put( 'oh-1', 'rights', $this->provider()->inspect() );
		$this->assertGreaterThan( 0, Checks::get( 'oh-1', 'rights' )['checked'] );
	}
}
