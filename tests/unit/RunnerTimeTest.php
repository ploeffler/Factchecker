<?php
/**
 * A run over the web stays below the time limit of the server.
 *
 * @package Factchecker
 */

use Factchecker\Run\Runner;
use PHPUnit\Framework\TestCase;

/**
 * Seconds left in a run.
 */
final class RunnerTimeTest extends TestCase {

	/**
	 * Sets the start of the run.
	 *
	 * @param float $started Time.
	 */
	private function started( float $started ): void {
		( new ReflectionProperty( Runner::class, 'started' ) )->setValue( null, $started );
	}

	protected function tearDown(): void {
		$this->started( 0.0 );
	}

	public function test_web_run_counts_from_the_start_of_the_whole_run(): void {
		$this->started( 1000.0 );
		$this->assertSame( (float) Runner::WEB_SECONDS, Runner::seconds_left( 1000.0, 'cgi-fcgi' ) );
		$this->assertSame( Runner::WEB_SECONDS - 170.0, Runner::seconds_left( 1170.0, 'cgi-fcgi' ) );
		$this->assertLessThan( 0, Runner::seconds_left( 1000.0 + Runner::WEB_SECONDS + 1, 'cgi-fcgi' ) );
	}

	public function test_command_line_and_single_calls_have_no_limit(): void {
		$this->assertNull( Runner::seconds_left( 1000.0, 'cgi-fcgi' ) );
		$this->started( 1000.0 );
		$this->assertNull( Runner::seconds_left( 1170.0, 'cli' ) );
	}
}
