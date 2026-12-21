<?php

namespace Factchecker\Tests;

use Factchecker\Connectors\Connector;
use Factchecker\OAuth\Admin;
use Factchecker\OAuth\Link;
use Factchecker\OAuth\Store;
use Factchecker\OAuth\Token;
use PHPUnit\Framework\TestCase;

final class OAuthLinkTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
	}

	private static function connector(): Connector {
		return new Connector( 'c1', 'custom', 'Test', true, 'https://mcp.example.com/mcp' );
	}

	private static function get(): callable {
		return static function ( string $url ): ?array {
			if ( str_contains( $url, 'oauth-protected-resource' ) ) {
				return array( 'authorization_servers' => array( 'https://auth.example.com' ) );
			}
			return str_contains( $url, 'oauth-authorization-server' ) ? array(
				'issuer'                           => 'https://auth.example.com',
				'authorization_endpoint'           => 'https://auth.example.com/authorize',
				'token_endpoint'                   => 'https://auth.example.com/token',
				'registration_endpoint'            => 'https://auth.example.com/register',
				'code_challenge_methods_supported' => array( 'S256' ),
			) : null;
		};
	}

	private static function state_of( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		return (string) $q['state'];
	}

	public function test_begin_registers_once_and_returns_the_provider_address(): void {
		$registered = 0;
		$link       = new Link(
			self::get(),
			static function () use ( &$registered ): array {
				++$registered;
				return array( 'status' => 201, 'data' => array( 'client_id' => 'client-xyz' ) );
			}
		);
		$r = $link->begin( self::connector(), 7 );
		$this->assertStringStartsWith( 'https://auth.example.com/authorize?', $r['url'] );
		$this->assertStringContainsString( 'client_id=client-xyz', $r['url'] );
		$this->assertStringContainsString( 'code_challenge_method=S256', $r['url'] );
		$link->begin( self::connector(), 7 );
		$this->assertSame( 1, $registered, 'the client is registered only once' );
		$this->assertTrue( Link::linked( 'c1' ) );
	}

	public function test_begin_fails_without_pkce_server_or_registration(): void {
		$none = new Link( static fn(): ?array => null );
		$this->assertSame( array( 'error' => 'discovery' ), $none->begin( self::connector(), 7 ) );
		$refused = new Link( self::get(), static fn(): array => array( 'status' => 400, 'data' => null ) );
		$this->assertSame( array( 'error' => 'registration' ), $refused->begin( self::connector(), 7 ) );
		$http = new Connector( 'c2', 'custom', 'X', true, 'http://mcp.example.com' );
		$this->assertSame( array( 'error' => 'address' ), $refused->begin( $http, 7 ) );
	}

	public function test_finish_exchanges_the_code_once_for_the_right_user(): void {
		$sent = array();
		$link = new Link(
			self::get(),
			static fn(): array => array( 'status' => 201, 'data' => array( 'client_id' => 'cid' ) ),
			static function ( string $url, array $f ) use ( &$sent ): array {
				$sent = $f;
				return array( 'status' => 200, 'data' => array( 'access_token' => 'ACCESS-1', 'refresh_token' => 'REFRESH-1', 'expires_in' => 3600 ) );
			}
		);
		$state = self::state_of( $link->begin( self::connector(), 7 )['url'] );
		$this->assertSame( array( 'error' => 'state' ), $link->finish( array( 'state' => $state, 'code' => 'abc' ), 8, 1000 ), 'another user' );
		factchecker_test_reset();
		$link  = new Link( self::get(), static fn(): array => array( 'status' => 201, 'data' => array( 'client_id' => 'cid' ) ), static function ( string $url, array $f ) use ( &$sent ): array {
			$sent = $f;
			return array( 'status' => 200, 'data' => array( 'access_token' => 'ACCESS-1', 'refresh_token' => 'REFRESH-1', 'expires_in' => 3600 ) );
		} );
		$state = self::state_of( $link->begin( self::connector(), 7 )['url'] );
		$this->assertSame( array( 'error' => 'state' ), $link->finish( array( 'state' => 'forged', 'code' => 'abc' ), 7, 1000 ) );
		$this->assertSame( array( 'id' => 'c1' ), $link->finish( array( 'state' => $state, 'code' => 'abc' ), 7, 1000 ) );
		$this->assertSame( 'authorization_code', $sent['grant_type'] );
		$this->assertNotSame( '', $sent['code_verifier'] );
		$this->assertSame( array( 'error' => 'state' ), $link->finish( array( 'state' => $state, 'code' => 'abc' ), 7, 1000 ), 'state works once' );
		$this->assertSame( 'ACCESS-1', Store::get( 'c1' )['token']->access );
	}

	public function test_a_linked_connector_carries_the_token_for_use(): void {
		$this->assertSame( '', Link::resolve( self::connector() )->token );
		Store::save_client( 'c1', array( 'token_endpoint' => 'https://a/t' ), 'cid' );
		Store::save_token( 'c1', new Token( 'ACCESS-1', 'REFRESH-1', time() + 3600 ) );
		$this->assertSame( 'ACCESS-1', Link::resolve( self::connector() )->token );
		$this->assertSame( 'signed-in', Link::placeholder( self::connector() )->token );
		$this->assertSame( 'signed_in', Admin::status( 'c1', time() ) );
		$this->assertSame( 'renew', Admin::status( 'c1', time() + 99999 ) );
	}

	public function test_status_and_local_addresses(): void {
		$this->assertSame( 'signed_out', Admin::status( 'none', 1000 ) );
		Store::save_client( 'c3', array(), 'cid' );
		$this->assertSame( 'again', Admin::status( 'c3', 1000 ) );
		Store::save_token( 'c3', new Token( 'A1234', '', 1050 ) );
		$this->assertSame( 'again', Admin::status( 'c3', 1000 ), 'expiring without a refresh token' );
		Store::save_token( 'c3', new Token( 'A1234', 'R1234', 1050 ) );
		$this->assertSame( 'renew', Admin::status( 'c3', 1000 ) );
		$this->assertTrue( Link::is_local( 'http://localhost:8080/wp-admin/' ) );
		$this->assertTrue( Link::is_local( 'https://10.0.0.5/wp-admin/' ) );
		$this->assertTrue( Link::is_local( 'https://blog.test/wp-admin/' ) );
		$this->assertFalse( Link::is_local( 'https://blog.example.org/wp-admin/' ) );
	}
}
