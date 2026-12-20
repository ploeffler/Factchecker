<?php
use FcDevAccess\Authenticator;
use PHPUnit\Framework\TestCase;

final class AuthenticatorTest extends TestCase {

	private const TOKEN = 'testtoken-testtoken-testtoken-testtoken-0123456789';

	private array $fails = array();

	private function server( array $over = array() ): array {
		return $over + array(
			'REMOTE_ADDR'            => '203.0.113.9',
			'HTTPS'                  => 'on',
			'SERVER_PORT'            => '443',
			'HTTP_X_FORWARDED_PROTO' => '',
			'REQUEST_URI'            => '/wp-json/wp/v2/users/me',
			'QUERY_REST_ROUTE'       => '',
			'TOKEN'                  => self::TOKEN,
		);
	}

	private function config( array $over = array() ): array {
		return $over + array(
			'hash'        => hash( 'sha256', self::TOKEN ),
			'user'        => 'fc-test',
			'allow_admin' => false,
			'trust_proxy' => false,
			'max_fails'   => 3,
			'lock_secs'   => 900,
			'rest_prefix' => 'wp-json',
		);
	}

	private function run_eval( array $server, array $config, ?array $user = array( 'id' => 7, 'is_admin' => false ) ): array {
		return Authenticator::evaluate(
			$server,
			$config,
			fn( $spec ) => $user,
			fn( $ip ) => $this->fails[ $ip ] ?? 0,
			function ( $ip, $count, $ttl ) {
				$this->fails[ $ip ] = $count;
			},
			function ( $ip ) {
				unset( $this->fails[ $ip ] );
			}
		);
	}

	public function test_valid_token_logs_in_fixed_user(): void {
		$this->assertSame( array( 'status' => 'ok', 'user_id' => 7 ), $this->run_eval( $this->server(), $this->config() ) );
	}

	public function test_uppercase_hash_in_config_is_accepted(): void {
		$r = $this->run_eval( $this->server(), $this->config( array( 'hash' => strtoupper( hash( 'sha256', self::TOKEN ) ) ) ) );
		$this->assertSame( 'ok', $r['status'] );
	}

	public function test_wrong_token_is_rejected_and_counted(): void {
		$r = $this->run_eval( $this->server( array( 'TOKEN' => str_repeat( 'x', 40 ) ) ), $this->config() );
		$this->assertSame( 'bad_token', $r['status'] );
		$this->assertSame( 1, $this->fails['203.0.113.9'] );
	}

	public function test_short_token_is_rejected(): void {
		$this->assertSame( 'bad_token', $this->run_eval( $this->server( array( 'TOKEN' => 'abc' ) ), $this->config() )['status'] );
	}

	public function test_lockout_after_max_fails_even_with_correct_token(): void {
		$bad = $this->server( array( 'TOKEN' => str_repeat( 'x', 40 ) ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->run_eval( $bad, $this->config() );
		}
		$this->assertSame( 'locked', $this->run_eval( $this->server(), $this->config() )['status'] );
	}

	public function test_success_resets_counter(): void {
		$this->run_eval( $this->server( array( 'TOKEN' => str_repeat( 'x', 40 ) ) ), $this->config() );
		$this->run_eval( $this->server(), $this->config() );
		$this->assertArrayNotHasKey( '203.0.113.9', $this->fails );
	}

	public function test_other_ip_is_not_locked(): void {
		$bad = $this->server( array( 'TOKEN' => str_repeat( 'x', 40 ) ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->run_eval( $bad, $this->config() );
		}
		$this->assertSame( 'ok', $this->run_eval( $this->server( array( 'REMOTE_ADDR' => '198.51.100.1' ) ), $this->config() )['status'] );
	}

	public function test_plain_http_is_ignored(): void {
		$s = $this->server( array( 'HTTPS' => '', 'SERVER_PORT' => '80' ) );
		$this->assertSame( 'ignored', $this->run_eval( $s, $this->config() )['status'] );
		$this->assertSame( array(), $this->fails );
	}

	public function test_forwarded_proto_only_with_trust_flag(): void {
		$s = $this->server( array( 'HTTPS' => '', 'SERVER_PORT' => '80', 'HTTP_X_FORWARDED_PROTO' => 'https' ) );
		$this->assertSame( 'ignored', $this->run_eval( $s, $this->config() )['status'] );
		$this->assertSame( 'ok', $this->run_eval( $s, $this->config( array( 'trust_proxy' => true ) ) )['status'] );
	}

	public function test_non_rest_request_is_ignored(): void {
		$s = $this->server( array( 'REQUEST_URI' => '/wp-admin/admin-ajax.php' ) );
		$this->assertSame( 'ignored', $this->run_eval( $s, $this->config() )['status'] );
	}

	public function test_rest_route_query_and_custom_prefix(): void {
		$this->assertSame( 'ok', $this->run_eval( $this->server( array( 'REQUEST_URI' => '/index.php?rest_route=/wp/v2/posts', 'QUERY_REST_ROUTE' => '/wp/v2/posts' ) ), $this->config() )['status'] );
		$this->assertSame( 'ok', $this->run_eval( $this->server( array( 'REQUEST_URI' => '/blog/api/wp/v2/posts?x=1' ) ), $this->config( array( 'rest_prefix' => 'api' ) ) )['status'] );
	}

	public function test_missing_or_invalid_hash_makes_plugin_inert(): void {
		foreach ( array( '', 'nothex', substr( hash( 'sha256', self::TOKEN ), 1 ) ) as $h ) {
			$this->assertSame( 'ignored', $this->run_eval( $this->server(), $this->config( array( 'hash' => $h ) ) )['status'] );
		}
	}

	public function test_missing_user_constant_makes_plugin_inert(): void {
		$this->assertSame( 'ignored', $this->run_eval( $this->server(), $this->config( array( 'user' => '' ) ) )['status'] );
	}

	public function test_unknown_user_is_rejected(): void {
		$this->assertSame( 'bad_user', $this->run_eval( $this->server(), $this->config(), null )['status'] );
	}

	public function test_admin_user_refused_unless_allowed(): void {
		$admin = array( 'id' => 1, 'is_admin' => true );
		$this->assertSame( 'bad_user', $this->run_eval( $this->server(), $this->config(), $admin )['status'] );
		$this->assertSame( 'ok', $this->run_eval( $this->server(), $this->config( array( 'allow_admin' => true ) ), $admin )['status'] );
	}
}
