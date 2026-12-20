<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\AI\Checks;
use Factchecker\AI\OpenAI;
use Factchecker\AI\OpenAICompatible;
use Factchecker\AI\AiException;
use Factchecker\AI\Registry;
use Factchecker\Connections\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

final class OpenAIRightsTest extends TestCase {

	private const KEY = 'sk-proj-ABCDEFGHIJKLMNOP';

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		Registry::register();
	}

	private function provider( string $key = self::KEY, string $model = 'gpt-5' ): OpenAI {
		return new OpenAI( Connection::from_array( array( 'id' => 'openai-1', 'driver' => 'openai', 'label' => 'OpenAI', 'purposes' => array( 'check' ), 'limit_calls' => 10, 'settings' => array( 'api_key' => $key, 'model' => $model ) ) ) );
	}

	private function compatible( string $key = '' ): OpenAICompatible {
		return new OpenAICompatible( Connection::from_array( array( 'id' => 'oc-1', 'driver' => 'openai_compatible', 'label' => 'Own', 'purposes' => array( 'check' ), 'limit_calls' => 10, 'settings' => array( 'base_url' => 'http://localhost:1234/v1', 'api_key' => $key, 'model' => 'local-model' ) ) ) );
	}

	/** @param array<string,array> $routes Path fragment => reply array. */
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

	private function text( array $result ): string {
		return implode( "\n", array_column( ConnectionsPage::rights_lines( $result ), 1 ) );
	}

	public function test_key_kind_from_the_prefix(): void {
		$this->assertSame( 'project', OpenAICompatible::key_kind( 'sk-proj-XXXX' ) );
		$this->assertSame( 'service_account', OpenAICompatible::key_kind( 'sk-svcacct-XXXX' ) );
		$this->assertSame( 'admin', OpenAICompatible::key_kind( 'sk-admin-XXXX' ) );
		$this->assertSame( 'legacy', OpenAICompatible::key_kind( 'sk-XXXX' ) );
		$this->assertSame( 'other', OpenAICompatible::key_kind( 'abc' ) );
		$this->assertSame( 'empty', OpenAICompatible::key_kind( '  ' ) );
	}

	public function test_empty_key_sends_nothing_and_test_refuses(): void {
		$result = $this->provider( '' )->inspect();
		$this->assertSame( 'empty', $result['kind'] );
		$this->assertSame( array(), $GLOBALS['fc_ai_calls'], 'nothing is sent' );
		$this->assertSame( 'bad', ConnectionsPage::rights_lines( $result )[0][0] );
		$this->expectException( AiException::class );
		$this->provider( '' )->test();
	}

	public function test_valid_key_lists_models_and_reads_only(): void {
		$this->server(
			array(
				'/v1/models' => array(
					200,
					array( 'data' => array( array( 'id' => 'gpt-4o' ), array( 'id' => 'gpt-5', 'shutdown_date' => strtotime( '2099-01-01' ) ) ) ),
					array( 'X-RateLimit-Remaining-Requests' => '99' ),
				),
			)
		);
		$result = $this->provider()->inspect();
		$this->assertTrue( $result['valid'] );
		$this->assertSame( 2, $result['models'] );
		$this->assertTrue( $result['model_found'] );
		$this->assertSame( array( 'x-ratelimit-remaining-requests' => '99' ), $result['rate'] );
		foreach ( $GLOBALS['fc_ai_calls'] as $call ) {
			$this->assertSame( 'GET', $call['args']['method'], 'read only' );
		}
		$this->assertStringNotContainsString( 'ABCDEFGHIJKLMNOP', (string) json_encode( $result ) );
		$text = $this->text( $result );
		$this->assertStringContainsString( 'project key', $text );
		$this->assertStringContainsString( '2 models available', $text );
		$this->assertStringContainsString( 'remaining-requests: 99', $text );
		$this->assertStringContainsString( 'not queryable', $text );
	}

	public function test_missing_rate_headers_are_not_an_error(): void {
		$this->server( array( '/v1/models' => array( 200, array( 'data' => array( array( 'id' => 'gpt-5' ) ) ) ) ) );
		$result = $this->provider()->inspect();
		$this->assertSame( array(), $result['rate'] );
		$this->assertStringContainsString( 'Rate limits: not queryable', $this->text( $result ) );
		$this->assertNotContains( 'bad', array_column( ConnectionsPage::rights_lines( $result ), 0 ) );
	}

	public function test_rejected_key_401_and_403(): void {
		foreach ( array( 401, 403 ) as $code ) {
			$this->server( array( '/v1/models' => array( $code, array( 'error' => array( 'message' => 'no' ) ) ) ) );
			$result = $this->provider()->inspect();
			$this->assertFalse( $result['valid'] );
			$this->assertSame( $code, $result['http'] );
			$this->assertStringContainsString( 'rejected', $this->text( $result ) );
		}
	}

	public function test_admin_looking_key_is_hinted_and_the_api_decides(): void {
		$this->server( array( '/v1/models' => array( 403, array() ) ) );
		$result = $this->provider( 'sk-admin-SECRETSECRET' )->inspect();
		$this->assertSame( 'admin', $result['kind'] );
		$this->assertCount( 1, $GLOBALS['fc_ai_calls'] );
		$this->assertStringNotContainsString( 'SECRETSECRET', (string) json_encode( $result ) );
		$this->assertStringContainsString( 'Admin key', $this->text( $result ) );

		$this->server( array( '/v1/models' => array( 200, array( 'data' => array( array( 'id' => 'gpt-5' ) ) ) ) ) );
		$this->assertStringContainsString( 'Admin key', $this->text( $this->provider( 'sk-admin-X' )->inspect() ) );
	}

	public function test_empty_model_list_and_missing_model(): void {
		$this->server( array( '/v1/models' => array( 200, array( 'data' => array() ) ) ) );
		$this->assertStringContainsString( 'list is empty', $this->text( $this->provider()->inspect() ) );

		$this->server( array( '/v1/models' => array( 200, array( 'data' => array( array( 'id' => 'gpt-4o' ) ) ) ) ) );
		$result = $this->provider()->inspect();
		$this->assertFalse( $result['model_found'] );
		$this->assertStringContainsString( 'not in the list', $this->text( $result ) );
	}

	public function test_shutdown_warning(): void {
		$this->server( array( '/v1/models' => array( 200, array( 'data' => array( array( 'id' => 'gpt-5', 'shutdown_date' => time() + 86400 ) ) ) ) ) );
		$this->assertStringContainsString( 'is shut down on', $this->text( $this->provider()->inspect() ) );
	}

	public function test_own_server_without_key_is_queried_and_needs_no_headers(): void {
		$this->server( array( '/v1/models' => array( 200, array( 'data' => array( array( 'id' => 'local-model' ) ) ) ) ) );
		$result = $this->compatible()->inspect();
		$this->assertTrue( $result['valid'] );
		$this->assertCount( 1, $GLOBALS['fc_ai_calls'] );
		$this->assertStringContainsString( 'local-model', $this->text( $result ) );
		$this->assertNotContains( 'bad', array_column( ConnectionsPage::rights_lines( $result ), 0 ) );
	}

	public function test_result_is_stored_with_its_time(): void {
		$this->server( array( '/v1/models' => array( 200, array( 'data' => array() ) ) ) );
		Checks::put( 'openai-1', 'rights', $this->provider()->inspect() );
		$this->assertGreaterThan( 0, Checks::get( 'openai-1', 'rights' )['checked'] );
	}
}
