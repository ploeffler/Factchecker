<?php

namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\AI\OpenAI;
use Factchecker\AI\Registry;
use Factchecker\AI\Tools;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Usage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

final class OpenAiMcpTest extends TestCase {

	private const KEY = 'sk-proj-SECRETSECRET1234';
	private const TOK = 'mcp-token-0123456789';

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		Registry::register();
	}

	private function conn( array $settings = array(), array $over = array() ): Connection {
		return Connection::from_array(
			array_merge(
				array(
					'id'          => 'openai-1',
					'driver'      => 'openai',
					'label'       => 'OpenAI',
					'purposes'    => array( 'check' ),
					'limit_calls' => 10,
					'settings'    => array_merge(
						array(
							'api_key'        => self::KEY,
							'mcp_enabled'    => '1',
							'mcp_url'        => 'https://mcp.apify.com',
							'mcp_name'       => 'apify',
							'mcp_token'      => self::TOK,
							'mcp_tools'      => 'search-actors, call-actor',
							'mcp_per_day'    => '2',
							'mcp_cost_limit' => '5',
						),
						$settings
					),
				),
				$over
			)
		);
	}

	private function answer( array $output, array $usage = array(
		'input_tokens'  => 1000,
		'output_tokens' => 100,
	) ): void {
		$GLOBALS['fc_ai_http'] = static fn(): array => array(
			200,
			array(
				'status' => 'completed',
				'output' => $output,
				'usage'  => $usage,
			),
		);
	}

	private function message( string $json ): array {
		return array(
			'type'    => 'message',
			'content' => array(
				array(
					'type' => 'output_text',
					'text' => $json,
				),
			),
		);
	}

	public function test_request_has_the_mcp_tool_with_allow_list_and_schema(): void {
		$p    = new OpenAI( $this->conn() );
		$body = $p->responses_body( 'sys', 'user', array( 'type' => 'object' ), Tools::config( $this->conn() ) );
		$tool = $body['tools'][0];
		$this->assertSame( 'mcp', $tool['type'] );
		$this->assertSame( 'apify', $tool['server_label'] );
		$this->assertSame( array( 'search-actors', 'call-actor' ), $tool['allowed_tools'] );
		$this->assertSame( 'never', $tool['require_approval'] );
		$this->assertSame( 'json_schema', $body['text']['format']['type'] );
		$this->assertSame( 'gpt-6.1-terra', $body['model'] );
		$this->assertArrayNotHasKey( 'max_output_tokens', $body );
		$this->assertSame( 16, $p->responses_body( 's', 'u', null, Tools::config( $this->conn() ), 16 )['max_output_tokens'] );
	}

	public function test_complete_with_tools_returns_answer_log_and_counts_one_check(): void {
		$this->answer(
			array(
				array(
					'type'  => 'mcp_list_tools',
					'tools' => array( array( 'name' => 'search-actors' ) ),
				),
				array(
					'type'         => 'mcp_call',
					'name'         => 'search-actors',
					'server_label' => 'apify',
					'arguments'    => '{"q":"x"}',
					'output'       => 'found https://example.org/a',
					'error'        => null,
				),
				$this->message( '{"ok":true}' ),
			)
		);
		$c = $this->conn();
		$p = new OpenAI( $c );
		$this->assertTrue( $p->tools_ready() );
		$res = $p->complete_with_tools( 's', 'u', array( 'type' => 'object' ) );
		$this->assertSame( array( 'ok' => true ), $res['answer'] );
		$this->assertSame( 'search-actors', $res['tools'][0]['tool'] );
		$this->assertSame( array( 'https://example.org/a' ), $res['tools'][0]['urls'] );
		$this->assertSame( 1, Tools::used_today( $c ) );
		$this->assertSame( 1, Usage::today( $c )['calls'] );
		$sent = json_decode( (string) $GLOBALS['fc_ai_calls'][0]['args']['body'], true );
		$this->assertStringEndsWith( '/responses', $GLOBALS['fc_ai_calls'][0]['url'] );
		$this->assertSame( self::TOK, $sent['tools'][0]['authorization'] );
	}

	public function test_incomplete_settings_do_not_run_tools(): void {
		$this->assertFalse( ( new OpenAI( $this->conn( array( 'mcp_tools' => '' ) ) ) )->tools_ready() );
		$this->assertFalse( ( new OpenAI( $this->conn( array( 'mcp_url' => 'http://plain.example' ) ) ) )->tools_ready() );
		$this->expectException( AiException::class );
		( new OpenAI( $this->conn( array( 'mcp_enabled' => '0' ) ) ) )->complete_with_tools( 's', 'u', array() );
	}

	public function test_probe_incomplete_sends_nothing(): void {
		$r = ( new OpenAI( $this->conn( array( 'mcp_token' => '' ) ) ) )->probe();
		$this->assertSame( 'incomplete', $r['status'] );
		$this->assertSame( array(), $GLOBALS['fc_ai_calls'] );
		$this->assertSame( 'warn', OpenAI::probe_lines( $r )[0][0] );
	}

	public function test_probe_success_counts_tools_and_tokens(): void {
		$this->answer(
			array(
				array(
					'type'  => 'mcp_list_tools',
					'tools' => array( array( 'name' => 'a' ), array( 'name' => 'b' ) ),
				),
				$this->message( 'OK' ),
			),
			array(
				'input_tokens'  => 800,
				'output_tokens' => 5,
			)
		);
		$c = $this->conn();
		$r = ( new OpenAI( $c ) )->probe();
		$this->assertSame( 'ok', $r['status'] );
		$this->assertSame( 2, $r['tools'] );
		$this->assertSame( array( 800, 5 ), $r['tokens'] );
		$this->assertSame( 1, Tools::used_today( $c ) );
		$this->assertSame( 'ok', OpenAI::probe_lines( $r )[0][0] );
		$this->assertSame( 16, json_decode( (string) $GLOBALS['fc_ai_calls'][0]['args']['body'], true )['max_output_tokens'] );
	}

	public function test_probe_blocked_server_is_reported_without_the_token(): void {
		$GLOBALS['fc_ai_http'] = static fn(): array => array( 424, array( 'error' => array( 'message' => 'Error retrieving tool list from MCP server (' . self::TOK . ')' ) ) );
		$r                     = ( new OpenAI( $this->conn() ) )->probe();
		$this->assertSame( 'error', $r['status'] );
		$this->assertStringNotContainsString( self::TOK, wp_json_encode( $r ) );
		$this->answer(
			array(
				array(
					'type'  => 'mcp_list_tools',
					'tools' => array(),
					'error' => 'Access denied',
				),
				$this->message( 'OK' ),
			)
		);
		$r2 = ( new OpenAI( $this->conn() ) )->probe();
		$this->assertSame( 'rejected', $r2['status'] );
		$this->assertSame( 'bad', OpenAI::probe_lines( $r2 )[0][0] );
	}

	public function test_probe_rejected_key(): void {
		$GLOBALS['fc_ai_http'] = static fn(): array => array( 401, array( 'error' => array( 'message' => 'bad' ) ) );
		$this->assertSame( 'rejected', ( new OpenAI( $this->conn() ) )->probe()['status'] );
	}

	public function test_daily_limit_of_checks_with_tools_stops_the_probe(): void {
		$this->answer(
			array(
				array(
					'type'  => 'mcp_list_tools',
					'tools' => array( array( 'name' => 'a' ) ),
				),
				$this->message( 'OK' ),
			)
		);
		$c = $this->conn( array( 'mcp_per_day' => '1' ) );
		$this->assertSame( 'ok', ( new OpenAI( $c ) )->probe()['status'] );
		$n = count( $GLOBALS['fc_ai_calls'] );
		$r = ( new OpenAI( $c ) )->probe();
		$this->assertSame( 'limit', $r['status'] );
		$this->assertCount( $n, $GLOBALS['fc_ai_calls'], 'no second call' );
	}

	public function test_call_limit_of_the_connection_blocks_the_probe(): void {
		$c = $this->conn( array(), array( 'limit_calls' => null ) );
		$r = ( new OpenAI( $c ) )->probe();
		$this->assertSame( 'blocked', $r['status'] );
		$this->assertSame( array(), $GLOBALS['fc_ai_calls'] );
	}

	public function test_parse_refusal_and_cut_off(): void {
		try {
			OpenAI::parse_response(
				array(
					'output' => array(
						array(
							'type'    => 'message',
							'content' => array(
								array(
									'type'    => 'refusal',
									'refusal' => 'no',
								),
							),
						),
					),
				)
			);
			$this->fail( 'refusal' );
		} catch ( AiException $e ) {
			$this->assertStringContainsString( 'no', $e->getMessage() );
		}
		$this->expectException( AiException::class );
		OpenAI::parse_response(
			array(
				'status' => 'incomplete',
				'output' => array(),
			)
		);
	}

	public function test_without_any_limit_tools_stay_off(): void {
		foreach ( array(
			'mcp_cost_limit' => '',
			'mcp_per_day'    => '0',
			'mcp_max_calls'  => '0',
		) as $field => $value ) {
			$this->assertNull( Tools::config( $this->conn( array( $field => $value ) ) ), $field );
		}
		$this->assertSame( 5, Tools::config( $this->conn() )['max_calls'], 'default 5 calls' );
	}

	public function test_call_cap_goes_to_the_request_and_the_rules_to_the_prompt(): void {
		$c    = $this->conn(
			array(
				'mcp_max_calls' => '3',
				'mcp_run_cap'   => '0.25',
			)
		);
		$conf = Tools::config( $c );
		$this->assertSame( 3, ( new OpenAI( $c ) )->responses_body( 's', 'u', null, $conf )['max_tool_calls'] );
		$rules = Tools::rules( $conf );
		$this->assertStringContainsString( 'at most 3 times', $rules );
		$this->assertStringContainsString( 'limit its price to 0.25 US dollars', $rules );
		$this->answer( array( $this->message( '{"ok":true}' ) ) );
		( new OpenAI( $c ) )->complete_with_tools( 'sys', 'u', array( 'type' => 'object' ) );
		$sent = json_decode( (string) $GLOBALS['fc_ai_calls'][0]['args']['body'], true );
		$this->assertStringContainsString( 'at most 3 times', $sent['instructions'] );
	}

	public function test_cost_limit_ends_tools_for_the_day_and_cost_is_shown_in_the_site_currency(): void {
		$c = $this->conn(
			array(
				'mcp_cost_limit' => '0.01',
				'mcp_per_day'    => '9',
			)
		);
		$this->answer(
			array( $this->message( '{"ok":true}' ) ),
			array(
				'input_tokens'  => 100000,
				'output_tokens' => 10000,
			)
		);
		$p = new OpenAI( $c );
		$this->assertTrue( $p->tools_ready() );
		$p->complete_with_tools( 's', 'u', array( 'type' => 'object' ) );
		$this->assertGreaterThan( 0.01, Tools::cost_today( $c ) );
		$this->assertFalse( $p->tools_ready(), 'limit reached: the check goes on without tools' );
		$line = Tools::usage_line( $c );
		$this->assertStringContainsString( '1 of 9 checks', $line );
		$this->assertStringContainsString( '≈', $line, 'approximation marked' );
		$this->assertStringContainsString( 'Tools are off', Tools::usage_line( $this->conn( array( 'mcp_cost_limit' => '' ) ) ) );
	}
}
