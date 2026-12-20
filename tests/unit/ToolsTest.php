<?php

namespace Factchecker\Tests;

use Factchecker\AI\Anthropic;
use Factchecker\AI\Registry;
use Factchecker\AI\Tools;
use Factchecker\Check\Checker;
use Factchecker\Connections\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

final class ToolsTest extends TestCase {

	private const KEY   = 'sk-ant-key-0123456789';
	private const TOKEN = 'apify_api_TOKEN0123456789';

	/** @var array<int,array<string,mixed>> */
	private array $bodies = array();

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		$this->bodies           = array();
		Registry::register();
	}

	private function claude( array $settings = array(), array $over = array() ): Connection {
		return Connection::from_array(
			array_merge(
				array(
					'id'          => 'anthropic-1',
					'driver'      => 'anthropic',
					'label'       => 'Claude',
					'purposes'    => array( 'check' ),
					'limit_calls' => 50,
					'settings'    => array_merge(
						array(
							'api_key' => self::KEY,
							'model'   => 'claude-opus-5-5',
						),
						$settings
					),
				),
				$over
			)
		);
	}

	private function tools_on( array $extra = array() ): array {
		return array_merge(
			array(
				'mcp_enabled'    => '1',
				'mcp_url'        => 'https://mcp.apify.com',
				'mcp_name'       => 'apify',
				'mcp_token'      => self::TOKEN,
				'mcp_tools'      => 'search-actors, call-actor',
				'mcp_per_day'    => '3',
				'mcp_cost_limit' => '5',
			),
			$extra
		);
	}

	/**
	 * Mock of the API: $replies are answers in order; every request body is kept.
	 *
	 * @param array<int,array{0:int,1:mixed}> $replies Status and body.
	 */
	private function api( array $replies ): void {
		$GLOBALS['fc_ai_http'] = function ( string $url, array $args ) use ( &$replies ): array {
			$this->bodies[] = array(
				'body'    => json_decode( (string) $args['body'], true ),
				'headers' => $args['headers'],
			);
			return array_shift( $replies ) ?? array( 500, array() );
		};
	}

	private static function plain( array $answer ): array {
		return array(
			200,
			array(
				'stop_reason' => 'end_turn',
				'content'     => array(
					array(
						'type' => 'text',
						'text' => json_encode( $answer ),
					),
				),
				'usage'       => array(
					'input_tokens'  => 100,
					'output_tokens' => 50,
				),
			),
		);
	}

	private static function with_tools( array $answer ): array {
		return array(
			200,
			array(
				'stop_reason' => 'end_turn',
				'content'     => array(
					array(
						'type' => 'text',
						'text' => 'Ich suche kurz nach dem Vorfall.',
					),
					array(
						'type'        => 'mcp_tool_use',
						'id'          => 'tu1',
						'name'        => 'search-actors',
						'server_name' => 'apify',
						'input'       => array(
							'q'     => 'zugunglück münchen',
							'token' => self::TOKEN,
						),
					),
					array(
						'type'        => 'mcp_tool_result',
						'tool_use_id' => 'tu1',
						'is_error'    => false,
						'content'     => array(
							array(
								'type' => 'text',
								'text' => 'Gefunden: https://neu.example/bericht und https://example.org/a1. Bearer ' . self::TOKEN,
							),
						),
					),
					array(
						'type' => 'text',
						'text' => json_encode( $answer ),
					),
				),
				'usage'       => array(
					'input_tokens'  => 400,
					'output_tokens' => 200,
				),
			),
		);
	}

	private static function sources(): array {
		return array(
			array(
				'id'        => 'a',
				'title'     => 'Zugunglück in München: Zehn Menschen verletzt',
				'text'      => 'Bei dem Zugunglück wurden zehn Menschen verletzt. Die Polizei ermittelt zur Ursache.',
				'publisher' => 'example.org',
				'url'       => 'https://example.org/a1',
				'secured'   => false,
			),
			array(
				'id'        => 'b',
				'title'     => 'Zugunglück in München: Strecke gesperrt',
				'text'      => 'Bei dem Zugunglück wurden zehn Menschen verletzt. Die Bahnstrecke bleibt bis zum Abend gesperrt.',
				'publisher' => 'second.org',
				'url'       => 'https://second.org/b1',
				'secured'   => false,
			),
		);
	}

	private static function answer( string $quote_b ): array {
		return array(
			'title'   => 'Zugunglück in München',
			'summary' => 'Bei einem Zugunglück in München wurden zehn Menschen verletzt.',
			'claims'  => array(
				array(
					'claim'    => 'Zehn Menschen wurden verletzt.',
					'kind'     => 'fact',
					'evidence' => array(
						array(
							'source' => 'Q1',
							'stance' => 'supports',
							'quote'  => 'Bei dem Zugunglück wurden zehn Menschen verletzt.',
						),
						array(
							'source' => 'Q2',
							'stance' => 'supports',
							'quote'  => $quote_b,
						),
					),
				),
			),
		);
	}

	public function test_config_needs_https_token_allow_list_and_daily_limit(): void {
		$this->assertNull( Tools::config( $this->claude() ), 'off by default' );
		$this->assertNotNull( Tools::config( $this->claude( $this->tools_on() ) ) );
		foreach ( array( array( 'mcp_url' => 'http://mcp.example' ), array( 'mcp_token' => '' ), array( 'mcp_tools' => ' , ' ), array( 'mcp_per_day' => '0' ), array( 'mcp_enabled' => '0' ) ) as $change ) {
			$this->assertNull( Tools::config( $this->claude( $this->tools_on( $change ) ) ), json_encode( $change ) );
		}
		$this->assertSame( array( 'search-actors', 'call-actor' ), Tools::config( $this->claude( $this->tools_on() ) )['tools'] );
	}

	public function test_without_tools_nothing_about_tools_is_sent(): void {
		$this->api( array( self::plain( array( 'ok' => true ) ) ) );
		$p = new Anthropic( $this->claude() );
		$this->assertFalse( $p->tools_ready() );
		$p->complete( 's', 'u', array( 'type' => 'object' ) );
		$this->assertArrayNotHasKey( 'mcp_servers', $this->bodies[0]['body'] );
		$this->assertArrayNotHasKey( 'tools', $this->bodies[0]['body'] );
		$this->assertStringNotContainsString( 'mcp-client', $this->bodies[0]['headers']['anthropic-beta'] );
	}

	public function test_request_with_tools_has_server_toolset_allow_list_and_beta_header(): void {
		$this->api( array( self::with_tools( array( 'ok' => true ) ) ) );
		$p      = new Anthropic( $this->claude( $this->tools_on() ) );
		$result = $p->complete_with_tools( 's', 'u', array( 'type' => 'object' ) );
		$body   = $this->bodies[0]['body'];
		$this->assertSame(
			array(
				array(
					'type'                => 'url',
					'url'                 => 'https://mcp.apify.com',
					'name'                => 'apify',
					'authorization_token' => self::TOKEN,
				),
			),
			$body['mcp_servers']
		);
		$this->assertSame( 'mcp_toolset', $body['tools'][0]['type'] );
		$this->assertSame( 'apify', $body['tools'][0]['mcp_server_name'] );
		$this->assertFalse( $body['tools'][0]['default_config']['enabled'] );
		$this->assertSame( array( 'search-actors', 'call-actor' ), array_keys( $body['tools'][0]['configs'] ) );
		$this->assertStringContainsString( 'server-side-fallback-2026-07-01,mcp-client-2026-11-21', $this->bodies[0]['headers']['anthropic-beta'] );
		$this->assertSame( array( 'ok' => true ), $result['answer'], 'the answer is the last text block' );
	}

	public function test_tool_log_has_calls_urls_and_no_token(): void {
		$this->api( array( self::with_tools( array( 'ok' => true ) ) ) );
		$result = ( new Anthropic( $this->claude( $this->tools_on() ) ) )->complete_with_tools( 's', 'u', array() );
		$log    = $result['tools'];
		$this->assertCount( 1, $log );
		$this->assertSame( 'search-actors', $log[0]['tool'] );
		$this->assertTrue( $log[0]['ok'] );
		$this->assertContains( 'https://neu.example/bericht', $log[0]['urls'] );
		$this->assertStringNotContainsString( self::TOKEN, serialize( $log ) );
		$this->assertStringContainsString( '***', $log[0]['excerpt'] );
	}

	public function test_daily_limit_of_checks_with_tools(): void {
		$c = $this->claude( $this->tools_on( array( 'mcp_per_day' => '1' ) ) );
		$this->api( array( self::with_tools( array( 'ok' => true ) ) ) );
		$p = new Anthropic( $c );
		$this->assertTrue( $p->tools_ready() );
		$p->complete_with_tools( 's', 'u', array() );
		$this->assertFalse( $p->tools_ready(), 'one check with tools per day is used up' );
	}

	public function test_tool_findings_are_hints_only_evidence_must_come_from_stored_texts(): void {
		// The model quotes something it found with a tool: it is not in the stored text of Q2.
		$bad = self::answer( 'Laut Bericht auf neu.example sind elf Menschen verletzt.' );
		$this->api( array( self::with_tools( $bad ), self::plain( self::answer( 'Die Bahnstrecke bleibt bis zum Abend gesperrt.' ) ) ) );
		$p      = new Anthropic( $this->claude( $this->tools_on() ) );
		$result = Checker::check( $p, self::sources() );
		$this->assertSame( 'checked', $result['status'] );
		$this->assertSame( 2, $result['rounds'] );
		$this->assertArrayHasKey( 'mcp_servers', $this->bodies[0]['body'] );
		$this->assertArrayNotHasKey( 'mcp_servers', $this->bodies[1]['body'], 'the correction round runs without tools' );
		$this->assertStringContainsString( 'do not appear verbatim', (string) $this->bodies[1]['body']['messages'][0]['content'] );
		$this->assertSame( array( 'https://neu.example/bericht' ), $result['tools']['hints'], 'found address that is not stored: only a hint' );
		$this->assertSame( 'search-actors', $result['tools']['calls'][0]['tool'] );
		$this->assertSame( '', $result['tools']['error'] );
	}

	public function test_blocked_connector_falls_back_to_a_plain_request(): void {
		$this->api(
			array(
				array(
					400,
					array(
						'error' => array(
							'type'    => 'invalid_request_error',
							'message' => 'organization_mcp_servers_disabled',
						),
					),
				),
				self::plain( self::answer( 'Die Bahnstrecke bleibt bis zum Abend gesperrt.' ) ),
			)
		);
		$result = Checker::check( new Anthropic( $this->claude( $this->tools_on() ) ), self::sources() );
		$this->assertSame( 'checked', $result['status'] );
		$this->assertSame( 1, $result['rounds'] );
		$this->assertCount( 2, $this->bodies );
		$this->assertArrayNotHasKey( 'mcp_servers', $this->bodies[1]['body'] );
		$this->assertStringContainsString( 'organization_mcp_servers_disabled', $result['tools']['error'] );
		$this->assertSame( array(), $result['tools']['calls'] );
	}

	public function test_no_tools_key_in_result_when_tools_are_off(): void {
		$this->api( array( self::plain( self::answer( 'Die Bahnstrecke bleibt bis zum Abend gesperrt.' ) ) ) );
		$result = Checker::check( new Anthropic( $this->claude() ), self::sources() );
		$this->assertArrayNotHasKey( 'tools', $result );
		$this->assertCount( 1, $this->bodies );
	}

	public function test_missing_api_key_is_judged_by_api_key_not_by_the_tool_token(): void {
		$c = $this->claude( $this->tools_on( array( 'api_key' => '' ) ), array( 'settings' => $this->tools_on( array( 'model' => 'claude-opus-5-5' ) ) ) );
		$this->assertSame( 'no_key', \Factchecker\Connections\Gate::check( $c ) );
	}

	public function test_openhands_anchor_prompt_allows_tools_only_when_switched_on(): void {
		$this->assertStringContainsString( 'Use no tools', \Factchecker\AI\OpenHands::anchor_prompt() );
		$on = \Factchecker\AI\OpenHands::anchor_prompt( true );
		$this->assertStringNotContainsString( 'Use no tools', $on );
		$this->assertStringContainsString( 'only a hint and never evidence', $on );
	}
}
