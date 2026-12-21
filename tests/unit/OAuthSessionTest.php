<?php

namespace Factchecker\Tests;

use Factchecker\OAuth\Session;
use Factchecker\OAuth\Store;
use Factchecker\OAuth\Token;
use PHPUnit\Framework\TestCase;

final class OAuthSessionTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['factchecker_test_transients'] = array();
		Store::save_client(
			'c1',
			array(
				'token_endpoint'      => 'https://a.example/token',
				'revocation_endpoint' => 'https://a.example/revoke',
			),
			'cid'
		);
	}

	public function test_valid_token_is_used_without_a_call(): void {
		Store::save_token( 'c1', new Token( 'ACC1', 'REF1', 10000 ) );
		$calls = 0;
		$s     = new Session( static function () use ( &$calls ): array {
			++$calls;
			return array( 'status' => 500, 'data' => null );
		} );
		$this->assertSame( 'ACC1', $s->access_token( 'c1', 'https://m.example/mcp', 1000 ) );
		$this->assertSame( 0, $calls );
	}

	public function test_expired_token_is_renewed_and_stored(): void {
		Store::save_token( 'c1', new Token( 'ACC1', 'REF1', 1050 ) );
		$sent = array();
		$s    = new Session( static function ( string $url, array $f ) use ( &$sent ): array {
			$sent = array( $url, $f );
			return array( 'status' => 200, 'data' => array( 'access_token' => 'ACC2', 'expires_in' => 3600 ) );
		} );
		$this->assertSame( 'ACC2', $s->access_token( 'c1', 'https://m.example/mcp', 1000 ) );
		$this->assertSame( 'refresh_token', $sent[1]['grant_type'] );
		$this->assertSame( 'REF1', Store::get( 'c1' )['token']->refresh, 'refresh token kept' );
		$this->assertSame( 4600, Store::get( 'c1' )['token']->expires_at );
		$this->assertFalse( get_transient( 'factchecker_oauth_lock_' . md5( 'c1' ) ), 'lock released' );
	}

	public function test_refused_renewal_asks_for_a_new_sign_in(): void {
		Store::save_token( 'c1', new Token( 'ACC1', 'REF1', 1050 ) );
		$s = new Session( static fn(): array => array( 'status' => 400, 'data' => array( 'error' => 'invalid_grant' ) ) );
		$this->assertSame( '', $s->access_token( 'c1', 'https://m.example/mcp', 1000 ) );
		$this->assertNull( Store::get( 'c1' )['token'] );
	}

	public function test_server_error_keeps_the_tokens(): void {
		Store::save_token( 'c1', new Token( 'ACC1', 'REF1', 1050 ) );
		$s = new Session( static fn(): array => array( 'status' => 503, 'data' => null ) );
		$this->assertSame( '', $s->access_token( 'c1', 'https://m.example/mcp', 1000 ) );
		$this->assertNotNull( Store::get( 'c1' )['token'] );
	}

	public function test_a_parallel_renewal_is_not_started_twice(): void {
		Store::save_token( 'c1', new Token( 'ACC1', 'REF1', 1050 ) );
		set_transient( 'factchecker_oauth_lock_' . md5( 'c1' ), 1, 30 );
		$calls = 0;
		$s     = new Session( static function () use ( &$calls ): array {
			++$calls;
			return array( 'status' => 200, 'data' => array( 'access_token' => 'X' ) );
		} );
		$this->assertSame( 'ACC1', $s->access_token( 'c1', 'https://m.example/mcp', 1000 ), 'still valid for a moment' );
		$this->assertSame( 0, $calls );
	}

	public function test_sign_out_revokes_and_forgets(): void {
		Store::save_token( 'c1', new Token( 'ACC1', 'REF1', 5000 ) );
		$hints = array();
		$s     = new Session( static function ( string $url, array $f ) use ( &$hints ): array {
			$hints[] = $url . ' ' . $f['token_type_hint'];
			return array( 'status' => 200, 'data' => null );
		} );
		$this->assertTrue( $s->sign_out( 'c1' ) );
		$this->assertSame( array( 'https://a.example/revoke refresh_token', 'https://a.example/revoke access_token' ), $hints );
		$this->assertNull( Store::get( 'c1' )['token'] );
	}
}
