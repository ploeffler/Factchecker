<?php

namespace Factchecker\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Guards for the live bench in tests/live: nothing runs without Peter's approval, the hard daily
 * limit cannot be raised, a dry run prints no key and leaves the cost ledger alone. Every call here
 * is a dry run or stops before the first request, so the suite stays free of live calls.
 */
final class LiveBenchTest extends TestCase {

	private const SCRIPT = __DIR__ . '/../live/mcp-pruefstand.php';
	private const LEDGER = __DIR__ . '/../live/.mcp-pruefstand-kosten.json';
	private const DUMMY  = 'dummy-key-0123456789abcdef';

	/**
	 * Runs the bench with a clean environment (no real keys reach the child process).
	 *
	 * @param array<string,string> $env  Environment.
	 * @param string[]             $args Arguments.
	 * @return array{0:int,1:string,2:string} Exit code, stdout, stderr.
	 */
	private function bench( array $env, array $args ): array {
		if ( ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'proc_open is not available.' );
		}
		$handle = proc_open(
			array_merge( array( PHP_BINARY, (string) realpath( self::SCRIPT ) ), $args ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			dirname( __DIR__, 2 ),
			$env + array( 'PATH' => (string) getenv( 'PATH' ) )
		);
		$this->assertIsResource( $handle );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		return array( proc_close( $handle ), $out, $err );
	}

	public function test_refuses_to_run_without_approval(): void {
		list( $code, $out, $err ) = $this->bench( array( 'ANTHROPIC_API_KEY' => self::DUMMY ), array( 'anthropic' ) );
		$this->assertSame( 3, $code );
		$this->assertStringContainsString( 'FC_LIVE_OK', $err );
		$this->assertSame( '', $out, 'No request is built without approval.' );
	}

	public function test_hard_daily_limit_cannot_be_raised(): void {
		list( $code, , $err ) = $this->bench(
			array(
				'FC_LIVE_OK'      => 'ja',
				'FC_LIVE_MAX_EUR' => '5.01',
			),
			array( 'anthropic', '--dry' )
		);
		$this->assertSame( 3, $code );
		$this->assertStringContainsString( '5.00', $err );
	}

	public function test_dry_run_masks_keys_and_leaves_the_ledger_alone(): void {
		$before = is_file( self::LEDGER ) ? (string) file_get_contents( self::LEDGER ) : null;
		list( $code, $out, $err ) = $this->bench(
			array(
				'ANTHROPIC_API_KEY' => self::DUMMY,
				'APIFY_TOKEN'       => self::DUMMY,
				'TAVILY_KEY'        => self::DUMMY,
			),
			array( 'anthropic', '--two', '--dry' )
		);
		$this->assertSame( 0, $code, $err );
		$this->assertStringContainsString( '[dry]', $out );
		$this->assertStringContainsString( '"authorization_token":"***"', $out );
		$this->assertStringNotContainsString( self::DUMMY, $out . $err, 'A key must never be printed.' );
		$this->assertSame( $before, is_file( self::LEDGER ) ? (string) file_get_contents( self::LEDGER ) : null, 'A dry run books nothing.' );
	}

	public function test_dry_run_of_a_managed_session_keeps_keys_out_of_the_requests(): void {
		list( $code, $out, $err ) = $this->bench(
			array(
				'OPENHANDS_API_KEY'   => self::DUMMY,
				'TAVILY_KEY'          => self::DUMMY,
				'FC_MANAGED_MCP_URL'  => 'https://mcp.tavily.com/mcp',
			),
			array( 'managed', '--session', '--vault', '--dry' )
		);
		$this->assertSame( 0, $code, $err );
		$this->assertStringContainsString( 'max_budget_per_run', $out );
		$this->assertStringContainsString( '"value":"***"', $out );
		$this->assertStringNotContainsString( self::DUMMY, $out . $err, 'A key must never be printed.' );
	}
}
