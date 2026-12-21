<?php

namespace Factchecker\Tests;

use Factchecker\OAuth\Discovery;
use Factchecker\OAuth\Flow;
use Factchecker\OAuth\Pkce;
use Factchecker\OAuth\Store;
use Factchecker\OAuth\Token;
use PHPUnit\Framework\TestCase;

final class OAuthTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
	}

	public function test_pkce_matches_the_rfc_example(): void {
		$this->assertSame( 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', Pkce::challenge( 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk' ) );
		$v = Pkce::verifier();
		$this->assertGreaterThanOrEqual( 43, strlen( $v ) );
		$this->assertLessThanOrEqual( 128, strlen( $v ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+$/', $v );
		$this->assertNotSame( Pkce::state(), Pkce::state() );
	}

	public function test_metadata_addresses(): void {
		$this->assertSame( 'https://mcp.example.com/.well-known/oauth-protected-resource/mcp', Discovery::resource_metadata_url( 'https://mcp.example.com/mcp/' ) );
		$this->assertSame( '', Discovery::resource_metadata_url( 'http://mcp.example.com/mcp' ) );
		$urls = Discovery::server_metadata_urls( 'https://auth.example.com/tenant' );
		$this->assertSame( 'https://auth.example.com/.well-known/oauth-authorization-server/tenant', $urls[0] );
		$this->assertSame( array(), Discovery::server_metadata_urls( 'http://auth.example.com' ) );
		$this->assertSame( 'https://x.example/meta', Discovery::from_challenge( 'Bearer realm="x", resource_metadata="https://x.example/meta"' ) );
		$this->assertSame( '', Discovery::from_challenge( 'Bearer resource_metadata="http://x.example/meta"' ) );
	}

	private static function server_meta( array $over = array() ): array {
		return $over + array(
			'issuer'                           => 'https://auth.example.com',
			'authorization_endpoint'           => 'https://auth.example.com/authorize',
			'token_endpoint'                   => 'https://auth.example.com/token',
			'registration_endpoint'            => 'https://auth.example.com/register',
			'code_challenge_methods_supported' => array( 'S256' ),
		);
	}

	public function test_server_needs_https_and_s256(): void {
		$this->assertSame( 'https://auth.example.com/token', Discovery::parse_server( self::server_meta() )['token_endpoint'] );
		$this->assertNull( Discovery::parse_server( self::server_meta( array( 'code_challenge_methods_supported' => array( 'plain' ) ) ) ) );
		$this->assertNull( Discovery::parse_server( self::server_meta( array( 'token_endpoint' => 'http://auth.example.com/token' ) ) ) );
		$this->assertSame( '', Discovery::parse_server( self::server_meta( array( 'revocation_endpoint' => 'http://insecure' ) ) )['revocation_endpoint'] );
	}

	public function test_discovery_follows_resource_metadata_then_falls_back(): void {
		$seen = array();
		$get  = static function ( string $url ) use ( &$seen ): ?array {
			$seen[] = $url;
			if ( str_contains( $url, 'oauth-protected-resource' ) ) {
				return array( 'authorization_servers' => array( 'https://auth.example.com' ) );
			}
			return str_contains( $url, 'oauth-authorization-server' ) ? self::server_meta() : null;
		};
		$server = Discovery::run( 'https://mcp.example.com/mcp', $get );
		$this->assertSame( 'https://auth.example.com/authorize', $server['authorization_endpoint'] );
		$this->assertCount( 2, $seen );
		$none = Discovery::run( 'https://mcp.example.com/mcp', static fn( string $u ): ?array => null );
		$this->assertNull( $none );
	}

	public function test_authorization_url_and_callback(): void {
		$url = Flow::authorization_url( 'https://auth.example.com/authorize', 'cid', 'https://site.example/wp-admin/admin-post.php?action=x', 'chal', 'st', 'read', 'https://mcp.example.com/mcp' );
		$this->assertStringContainsString( 'code_challenge_method=S256', $url );
		$this->assertStringContainsString( 'redirect_uri=https%3A%2F%2Fsite.example%2Fwp-admin%2Fadmin-post.php%3Faction%3Dx', $url );
		$this->assertStringContainsString( 'resource=https%3A%2F%2Fmcp.example.com%2Fmcp', $url );
		$this->assertSame( array( 'code' => 'abc' ), Flow::callback( array( 'state' => 's1', 'code' => 'abc' ), 's1' ) );
		$this->assertSame( array( 'error' => 'state' ), Flow::callback( array( 'state' => 'other', 'code' => 'abc' ), 's1' ) );
		$this->assertSame( array( 'error' => 'state' ), Flow::callback( array( 'code' => 'abc' ), '' ), 'no stored state: refused' );
		$this->assertSame( array( 'error' => 'access_denied' ), Flow::callback( array( 'state' => 's1', 'error' => 'access_denied' ), 's1' ) );
		$this->assertSame( array( 'error' => 'code' ), Flow::callback( array( 'state' => 's1' ), 's1' ) );
	}

	public function test_requests_and_token_answers(): void {
		$req = Flow::code_request( 'c', 'v', 'cid', 'https://r' );
		$this->assertSame( 'authorization_code', $req['grant_type'] );
		$this->assertArrayNotHasKey( 'resource', $req );
		$this->assertSame( 'refresh_token', Flow::refresh_request( 'r', 'cid', 'https://m' )['grant_type'] );
		$this->assertSame( 'refresh_token', Flow::revoke_request( 't', 'refresh_token', 'cid' )['token_type_hint'] );
		$this->assertSame( 'none', Flow::registration_body( 'https://r', 'FC' )['token_endpoint_auth_method'] );
		$t = Flow::token( array( 'access_token' => 'AAAA1111', 'expires_in' => 3600, 'scope' => 'read' ), 1000, 'OLDREFRESH' );
		$this->assertSame( 'OLDREFRESH', $t->refresh, 'the old refresh token stays' );
		$this->assertSame( 4600, $t->expires_at );
		$this->assertNull( Flow::token( array( 'error' => 'invalid_grant' ), 1000 ) );
		$this->assertNull( Flow::token( array( 'access_token' => 'x', 'token_type' => 'DPoP' ), 1000 ) );
	}

	public function test_token_expiry_and_masking(): void {
		$t = new Token( 'ACCESS-SECRET', 'REFRESH-SECRET', 1000 );
		$this->assertFalse( $t->needs_refresh( 800 ) );
		$this->assertTrue( $t->needs_refresh( 900 ) );
		$this->assertFalse( ( new Token( 'x', '', 0 ) )->needs_refresh( 99999 ), 'unknown expiry: no timer' );
		$this->assertSame( 'a *** b *** c', $t->mask( 'a ACCESS-SECRET b REFRESH-SECRET c' ) );
	}

	public function test_store_keeps_tokens_encrypted(): void {
		Store::save_client( 'apify-1', array( 'token_endpoint' => 'https://a/t' ), 'cid' );
		Store::save_token( 'apify-1', new Token( 'ACCESS-SECRET', 'REFRESH-SECRET', 5000, 'read' ) );
		$raw = (string) json_encode( get_option( Store::OPTION ) );
		if ( function_exists( 'openssl_encrypt' ) ) {
			$this->assertStringNotContainsString( 'ACCESS-SECRET', $raw );
		}
		$got = Store::get( 'apify-1' );
		$this->assertSame( 'cid', $got['client_id'] );
		$this->assertSame( 'ACCESS-SECRET', $got['token']->access );
		Store::clear_token( 'apify-1' );
		$this->assertNull( Store::get( 'apify-1' )['token'] );
		$this->assertSame( 'cid', Store::get( 'apify-1' )['client_id'] );
		Store::forget( 'apify-1' );
		$this->assertSame( '', Store::get( 'apify-1' )['client_id'] );
	}
}
