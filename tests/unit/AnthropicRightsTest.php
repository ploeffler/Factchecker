<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\AI\Anthropic;
use Factchecker\AI\Checks;
use Factchecker\AI\Registry;
use Factchecker\Connections\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

final class AnthropicRightsTest extends TestCase {

	private const KEY = 'sk-ant-api03-ABCDEFGHIJKLMNOP';

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		Registry::register();
	}

	private function provider( string $key = self::KEY ): Anthropic {
		return new Anthropic( Connection::from_array( array( 'id' => 'anthropic-1', 'driver' => 'anthropic', 'label' => 'Claude', 'purposes' => array( 'check' ), 'limit_calls' => 10, 'settings' => array( 'api_key' => $key, 'model' => 'claude-opus-5-5' ) ) ) );
	}

	/** @param array<string,array{0:int,1:mixed}> $routes Path fragment => [status, body]. */
	private function server( array $routes ): void {
		$GLOBALS['fc_ai_http'] = static function ( string $url ) use ( $routes ): array {
			foreach ( $routes as $fragment => $reply ) {
				if ( str_contains( $url, $fragment ) ) {
					return $reply;
				}
			}
			return array( 404, array() );
		};
	}

	public function test_key_kind_from_the_prefix(): void {
		$this->assertSame( 'admin', Anthropic::key_kind( 'sk-ant-admin01-XXXX' ) );
		$this->assertSame( 'subscription', Anthropic::key_kind( 'sk-ant-oat01-XXXX' ) );
		$this->assertSame( 'standard', Anthropic::key_kind( self::KEY ) );
		$this->assertSame( 'empty', Anthropic::key_kind( '  ' ) );
	}

	public function test_admin_key_is_rejected_without_any_request_and_never_shown(): void {
		$result = $this->provider( 'sk-ant-admin01-SECRETSECRET' )->inspect();
		$this->assertSame( 'admin', $result['kind'] );
		$this->assertSame( array(), $GLOBALS['fc_ai_calls'] ?? array(), 'nothing is sent' );
		$this->assertStringNotContainsString( 'SECRETSECRET', (string) json_encode( $result ) );
		$lines = ConnectionsPage::rights_lines( $result );
		$this->assertSame( 'bad', $lines[0][0] );
		$this->assertStringContainsString( 'cannot call Claude', $lines[0][1] );
	}

	public function test_subscription_token_is_recognised_and_rejected(): void {
		$result = $this->provider( 'sk-ant-oat01-ZZZZ' )->inspect();
		$this->assertSame( 'subscription', $result['kind'] );
		$this->assertStringContainsString( 'subscription', ConnectionsPage::rights_lines( $result )[0][1] );
	}

	public function test_valid_key_lists_models_capabilities_agents_and_rate_limits(): void {
		$this->server(
			array(
				'/v1/models'       => array( 200, array( 'data' => array(
					array( 'id' => 'claude-haiku-5-5' ),
					array( 'id' => 'claude-opus-5-5', 'capabilities' => array( 'structured_outputs' => array( 'supported' => true ), 'thinking' => array( 'supported' => false ), 'effort' => true ), 'retires_at' => '2099-01-01' ),
				) ) ),
				'/v1/agents'       => array( 200, array( 'data' => array() ) ),
				'/v1/environments' => array( 200, array( 'data' => array() ) ),
			)
		);
		$result = $this->provider()->inspect();
		$this->assertTrue( $result['valid'] );
		$this->assertSame( 2, $result['models'] );
		$this->assertTrue( $result['model_found'] );
		$this->assertSame( array( 'effort', 'structured_outputs' ), $result['capabilities'] );
		$this->assertSame( 'yes', $result['agents'] );
		$this->assertSame( 'yes', $result['environments'] );
		$agents_call = array_values( array_filter( $GLOBALS['fc_ai_calls'], static fn( $c ) => str_contains( $c['url'], '/v1/agents' ) ) )[0];
		$this->assertStringContainsString( 'managed-agents-2026-04-01', $agents_call['args']['headers']['anthropic-beta'] );
		$this->assertSame( 'GET', $agents_call['args']['method'] );
		foreach ( $GLOBALS['fc_ai_calls'] as $call ) {
			$this->assertSame( 'GET', $call['args']['method'], 'read only' );
		}
		$text = implode( "\n", array_column( ConnectionsPage::rights_lines( $result ), 1 ) );
		$this->assertStringContainsString( 'API key accepted', $text );
		$this->assertStringContainsString( 'structured outputs', $text );
		$this->assertStringContainsString( 'access available', $text );
	}

	public function test_rejected_key_403_and_agents_not_enabled(): void {
		$this->server( array( '/v1/models' => array( 403, array( 'error' => array( 'message' => 'no' ) ) ) ) );
		$result = $this->provider()->inspect();
		$this->assertFalse( $result['valid'] );
		$this->assertSame( 403, $result['http'] );
		$this->assertStringContainsString( 'rejected', ConnectionsPage::rights_lines( $result )[0][1] );

		$this->server(
			array(
				'/v1/models' => array( 200, array( 'data' => array( array( 'id' => 'claude-opus-5-5' ) ) ) ),
				'/v1/agents' => array( 403, array() ),
			)
		);
		$result = $this->provider()->inspect();
		$this->assertSame( 'no', $result['agents'] );
		$this->assertStringContainsString( 'not enabled', implode( "\n", array_column( ConnectionsPage::rights_lines( $result ), 1 ) ) );
	}

	public function test_empty_model_list_and_missing_model(): void {
		$this->server( array( '/v1/models' => array( 200, array( 'data' => array() ) ) ) );
		$result = $this->provider()->inspect();
		$this->assertSame( 0, $result['models'] );
		$this->assertFalse( $result['model_found'] );
		$this->assertStringContainsString( 'not in the list', implode( "\n", array_column( ConnectionsPage::rights_lines( $result ), 1 ) ) );
	}

	public function test_retirement_warning(): void {
		$now = strtotime( '2026-12-20' );
		$this->assertTrue( Anthropic::retires_soon( '2027-02-01', 90, $now ) );
		$this->assertTrue( Anthropic::retires_soon( '2026-01-01', 90, $now ), 'already retired' );
		$this->assertFalse( Anthropic::retires_soon( '2028-01-01', 90, $now ) );
		$this->assertFalse( Anthropic::retires_soon( '', 90, $now ) );
	}

	public function test_result_is_stored_per_connection(): void {
		$this->assertNull( Checks::get( 'anthropic-1', 'rights' ) );
		Checks::put( 'anthropic-1', 'rights', array( 'checked' => 5 ) );
		$this->assertSame( 5, Checks::get( 'anthropic-1', 'rights' )['checked'] );
		Checks::forget( 'anthropic-1' );
		$this->assertNull( Checks::get( 'anthropic-1', 'rights' ) );
	}

	public function test_status_and_test_reject_an_admin_key_without_a_request(): void {
		$p = $this->provider( 'sk-ant-admin01-QQQQQQQQ' );
		$s = $p->status( $p->connection() );
		$this->assertSame( 'error', $s->state );
		$this->assertStringContainsString( 'Admin key', (string) $s->error );
		$this->assertSame( array(), $GLOBALS['fc_ai_calls'] );
	}
}
