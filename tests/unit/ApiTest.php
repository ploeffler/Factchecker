<?php
/**
 * The public interface for other plugins.
 *
 * @package Factchecker
 */

use Factchecker\AI\OpenHands;
use Factchecker\Api;
use Factchecker\Api\Events;
use Factchecker\Api\Jobs;
use Factchecker\Connections\CallerUsage;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository;
use Factchecker\Connections\Usage;
use PHPUnit\Framework\TestCase;

defined( 'FACTCHECKER_API_VERSION' ) || define( 'FACTCHECKER_API_VERSION', '1.0.0' );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error { // phpcs:ignore
		public function __construct( public string $code = '', public string $message = '', public $data = null ) {}
		public function get_error_message() {
			return $this->message;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}
if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( $name ) {
		return trim( preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $name ), '.-' );
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $length = 12, $special = true ) {
		return substr( bin2hex( random_bytes( $length ) ), 0, $length );
	}
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $name, $value = '', $deprecated = '', $autoload = null ) {
		if ( isset( $GLOBALS['factchecker_test_options'][ $name ] ) ) {
			return false;
		}
		$GLOBALS['factchecker_test_options'][ $name ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return 1;
	}
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'https://site.example/wp-json/' . $path;
	}
}
if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		foreach ( $GLOBALS['factchecker_test_filters'][ $hook ] ?? array() as $callback ) {
			$callback( ...$args );
		}
	}
}

final class ApiTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
	}

	private static function openhands(): void {
		Repository::save( new Connection( 'openhands-1', 'openhands', 'OpenHands', true, array( 'check' ), array( 'api_key' => 'secret-key' ) ) );
		update_option( OpenHands::OPT_CONVERSATION, 'anchor' );
		add_filter( 'factchecker_connection_drivers', static fn( $d ) => $d + array( 'openhands' => OpenHands::class ) );
	}

	private static function request( array $over = array() ): array {
		return $over + array(
			'caller' => 'autonewshost',
			'task'   => 'Read the text aloud.',
			'inputs' => array(
				array(
					'name' => 'news.txt',
					'text' => 'Text',
				),
			),
			'output' => array( 'filename' => 'news.mp3' ),
		);
	}

	public function test_measure_adds_up_the_recorded_calls(): void {
		$c     = new Connection( 'ollama-1', 'ollama' );
		$spent = null;
		Usage::measure(
			static function () use ( $c ): void {
				Usage::record( $c, 0.5, 100 );
				Usage::record( $c, 0.25, 50 );
			},
			$spent
		);
		Usage::record( $c, 9.0 );
		$this->assertSame( 2, $spent['calls'] );
		$this->assertSame( 0.75, $spent['usd'] );
		$this->assertSame( 150, $spent['tokens'] );
		CallerUsage::add( 'a', $spent );
		CallerUsage::add( 'a', $spent );
		$this->assertSame( 4, Api::usage( 1 )['a']['calls'] );
	}

	public function test_ai_needs_caller_and_prompt(): void {
		$this->assertSame( 'factchecker_invalid', Api::ai( array( 'prompt' => 'x' ) )->get_error_code() );
		$this->assertSame( 'factchecker_invalid', Api::ai( array( 'caller' => 'a' ) )->get_error_code() );
	}

	public function test_time_accepts_numbers_and_dates(): void {
		$this->assertSame( 100, Events::time( '100' ) );
		$this->assertSame( gmmktime( 0, 0, 0, 12, 1, 2026 ), Events::time( '2026-12-01' ) );
		$this->assertSame( gmmktime( 10, 0, 0, 12, 1, 2026 ), Events::time( '2026-12-01T12:00:00+02:00' ) );
		$this->assertNull( Events::time( 'no date' ) );
	}

	public function test_upload_only_for_public_https_sites(): void {
		$this->assertTrue( Jobs::reachable( 'https://news.example.org/wp-json/' ) );
		foreach ( array( 'http://news.example.org/', 'https://localhost/', 'https://127.0.0.1/', 'https://192.168.1.5/', 'https://wp.local/' ) as $url ) {
			$this->assertFalse( Jobs::reachable( $url ), $url );
		}
	}

	public function test_job_is_queued_without_showing_its_task(): void {
		self::openhands();
		$job = Api::job_create( self::request() );
		$this->assertSame( 'queued', $job['status'] );
		$this->assertSame( 'upload', $job['delivery'] );
		$this->assertArrayNotHasKey( 'request', $job );
	}

	public function test_job_refuses_bad_requests(): void {
		self::openhands();
		foreach ( array(
			array( 'output' => array( 'filename' => 'x.php' ) ),
			array( 'caller' => '' ),
			array( 'inputs' => array( array( 'name' => 'settings.json', 'text' => 'x' ) ) ),
			array( 'inputs' => array( array( 'name' => 'a', 'url' => 'file:///etc/passwd' ) ) ),
		) as $over ) {
			$this->assertInstanceOf( WP_Error::class, Api::job_create( self::request( $over ) ) );
		}
	}

	public function test_job_needs_an_initialized_openhands(): void {
		$this->assertSame( 'factchecker_no_openhands', Api::job_create( self::request() )->get_error_code() );
	}

	public function test_upload_needs_the_token_of_a_running_job(): void {
		self::openhands();
		$id     = Api::job_create( self::request() )['id'];
		$stored = get_option( Jobs::PREFIX . $id );
		// Queued: no upload even with a token.
		$this->assertSame( 'factchecker_forbidden', Jobs::receive( $id, 'x', array() )->get_error_code() );
		$stored['status']     = 'running';
		$stored['token_hash'] = hash( 'sha256', 'right' );
		$stored['deadline']   = time() + 60;
		update_option( Jobs::PREFIX . $id, $stored );
		$this->assertSame( 'factchecker_forbidden', Jobs::receive( $id, 'wrong', array() )->get_error_code() );
		$this->assertSame( 'factchecker_invalid', Jobs::receive( $id, 'right', array() )->get_error_code() );
		$stored['deadline'] = time() - 1;
		update_option( Jobs::PREFIX . $id, $stored );
		$this->assertSame( 'factchecker_forbidden', Jobs::receive( $id, 'right', array() )->get_error_code() );
	}

	public function test_cancel_is_final_and_drops_task_and_token(): void {
		self::openhands();
		$failed = 0;
		add_action(
			'factchecker_job_failed',
			static function () use ( &$failed ): void {
				++$failed;
			}
		);
		$id = Api::job_create( self::request() )['id'];
		$this->assertSame( 'cancelled', Api::job_cancel( $id )['status'] );
		$this->assertSame( 'cancelled', Api::job_cancel( $id )['status'] );
		$this->assertSame( 'cancelled', Api::job( $id )['status'] );
		$this->assertNull( get_option( Jobs::PREFIX . $id )['request'] );
		$this->assertSame( 1, $failed );
	}

	public function test_prompt_names_token_only_for_upload_and_no_connection_key(): void {
		self::openhands();
		$id     = Api::job_create(
			self::request(
				array(
					'setup' => array(
						'check'   => 'command -v ffmpeg',
						'install' => 'apt-get install -y ffmpeg',
					),
				)
			)
		)['id'];
		$job    = get_option( Jobs::PREFIX . $id );
		$upload = Jobs::prompt( $job, 'fc-job-x', 'TOKEN123', 'https://site.example/up' );
		$pickup = Jobs::prompt( $job, 'fc-job-x', '', 'https://site.example/up' );
		$this->assertStringContainsString( 'X-Factchecker-Token: TOKEN123', $upload );
		$this->assertStringContainsString( 'command -v ffmpeg', $upload );
		$this->assertStringNotContainsString( 'curl', $pickup );
		$this->assertStringNotContainsString( 'secret-key', $upload );
	}

	public function test_runtime_is_derived_from_the_conversation_url(): void {
		$runtime = OpenHands::runtime_of(
			array(
				'sandbox_id'       => 's',
				'conversation_url' => 'https://abc.runtime.example/api/conversations/123',
				'session_api_key'  => 'k',
			)
		);
		$this->assertSame( 'https://abc.runtime.example', $runtime['base'] );
		$this->assertNull( OpenHands::runtime_of( array( 'conversation_url' => '' ) ) );
	}
}
