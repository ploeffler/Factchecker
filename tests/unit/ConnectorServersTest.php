<?php

namespace Factchecker\Tests;

use Factchecker\AI\Anthropic;
use Factchecker\AI\OpenAI;
use Factchecker\AI\Registry;
use Factchecker\AI\Tools;
use Factchecker\Check\Checker;
use Factchecker\Connections\Connection;
use Factchecker\Connectors\Budget;
use Factchecker\Connectors\Connector;
use Factchecker\Connectors\Repository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

final class ConnectorServersTest extends TestCase {

	private const APIFY  = 'apify_api_TOKEN0123456789';
	private const TAVILY = 'tvly-dev-TOKEN9876543210';

	/** @var array<int,array<string,mixed>> */
	private array $bodies = array();

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		$this->bodies           = array();
		Registry::register();
	}

	private function make( string $service, string $url, string $token, array $over = array() ): Connector {
		return Repository::save(
			Connector::from_array(
				array_merge(
					array(
						'id'         => '',
						'service'    => $service,
						'label'      => $service,
						'enabled'    => true,
						'url'        => $url,
						'name'       => $service,
						'token'      => $token,
						'tools'      => 'search',
						'per_day'    => 5,
						'max_calls'  => 4,
						'cost_limit' => '5',
						'run_cap'    => '0',
					),
					$over
				)
			)
		);
	}

	private function two(): array {
		return array(
			$this->make(
				'apify',
				'https://mcp.apify.com',
				self::APIFY,
				array(
					'tools'   => 'search-actors,call-actor',
					'run_cap' => '0.5',
				)
			),
			$this->make(
				'tavily',
				'https://mcp.tavily.com/mcp/',
				self::TAVILY,
				array(
					'tools'     => 'tavily-search',
					'max_calls' => 2,
				)
			),
		);
	}

	private function conn( string $driver, array $ids ): Connection {
		return Repository::assign(
			Connection::from_array(
				array(
					'id'          => $driver . '-1',
					'driver'      => $driver,
					'label'       => $driver,
					'purposes'    => array( 'check' ),
					'limit_calls' => 50,
					'settings'    => array( 'api_key' => 'sk-test-key-0123456789' ),
				)
			),
			$ids
		);
	}

	private function api( array $replies ): void {
		$GLOBALS['fc_ai_http'] = function ( string $url, array $args ) use ( &$replies ): array {
			$this->bodies[] = array(
				'body'    => json_decode( (string) $args['body'], true ),
				'headers' => $args['headers'],
			);
			return array_shift( $replies ) ?? array( 500, array() );
		};
	}

	private static function claude_reply( array $answer, array $calls = array() ): array {
		$content = array();
		foreach ( $calls as $i => $server ) {
			$content[] = array(
				'type'        => 'mcp_tool_use',
				'id'          => 't' . $i,
				'name'        => 'search',
				'server_name' => $server,
				'input'       => array( 'token' => self::TAVILY ),
			);
			$content[] = array(
				'type'        => 'mcp_tool_result',
				'tool_use_id' => 't' . $i,
				'content'     => array(
					array(
						'type' => 'text',
						'text' => 'Found https://neu.example/x Bearer ' . self::TAVILY,
					),
				),
			);
		}
		$content[] = array(
			'type' => 'text',
			'text' => wp_json_encode( $answer ),
		);
		return array(
			200,
			array(
				'content' => $content,
				'usage'   => array(
					'input_tokens'  => 1000,
					'output_tokens' => 100,
				),
			),
		);
	}

	public function test_anthropic_sends_every_server_with_its_own_toolset(): void {
		list( $a, $t ) = $this->two();
		$this->api( array( self::claude_reply( array( 'ok' => true ) ) ) );
		$p      = new Anthropic( $this->conn( 'anthropic', array( $a->id, $t->id ) ) );
		$result = $p->complete_with_tools( 's', 'u', array( 'type' => 'object' ) );
		$body   = $this->bodies[0]['body'];
		$this->assertSame( array( 'apify', 'tavily' ), array_column( $body['mcp_servers'], 'name' ) );
		$this->assertSame( array( self::APIFY, self::TAVILY ), array_column( $body['mcp_servers'], 'authorization_token' ) );
		$this->assertSame( array( 'apify', 'tavily' ), array_column( $body['tools'], 'mcp_server_name' ) );
		$this->assertSame( array( 'search-actors', 'call-actor' ), array_keys( $body['tools'][0]['configs'] ) );
		$this->assertSame( array( 'tavily-search' ), array_keys( $body['tools'][1]['configs'] ) );
		$this->assertStringContainsString( 'mcp-client-', $this->bodies[0]['headers']['anthropic-beta'] );
		$this->assertStringContainsString( 'at most 2 times in total', $body['system'], 'one shared cap: the lowest setting' );
		$this->assertStringContainsString( 'server "apify"', $body['system'] );
		$this->assertSame( array( 'ok' => true ), $result['answer'] );
	}

	public function test_same_server_name_twice_is_made_unique(): void {
		$a = $this->make( 'apify', 'https://mcp.apify.com', self::APIFY, array( 'name' => 'tools' ) );
		$b = $this->make( 'tavily', 'https://mcp.tavily.com/mcp/', self::TAVILY, array( 'name' => 'tools' ) );
		$this->api( array( self::claude_reply( array( 'ok' => true ) ) ) );
		( new Anthropic( $this->conn( 'anthropic', array( $a->id, $b->id ) ) ) )->complete_with_tools( 's', 'u', array() );
		$names = array_column( $this->bodies[0]['body']['mcp_servers'], 'name' );
		$this->assertCount( 2, array_unique( $names ) );
	}

	public function test_counters_and_cost_per_connector_from_the_log(): void {
		list( $a, $t ) = $this->two();
		$this->api( array( self::claude_reply( array( 'ok' => true ), array( 'tavily', 'tavily', 'apify' ) ) ) );
		( new Anthropic( $this->conn( 'anthropic', array( $a->id, $t->id ) ) ) )->complete_with_tools( 's', 'u', array() );
		$this->assertSame( 1, Budget::used_today( $a ) );
		$this->assertSame( 1, Budget::used_today( $t ) );
		$this->assertSame( 2, Budget::total_used_today() );
		$total = Budget::cost_today( $a ) + Budget::cost_today( $t );
		$this->assertGreaterThan( 0, $total );
		$this->assertEqualsWithDelta( $total, Budget::total_cost_today(), 0.000001 );
		$this->assertEqualsWithDelta( 2 * Budget::cost_today( $a ), Budget::cost_today( $t ), 0.000001, 'tavily made two of three calls' );
	}

	public function test_tokens_of_all_connectors_stay_out_of_the_log(): void {
		list( $a, $t ) = $this->two();
		$this->api( array( self::claude_reply( array( 'ok' => true ), array( 'tavily' ) ) ) );
		$result = ( new Anthropic( $this->conn( 'anthropic', array( $a->id, $t->id ) ) ) )->complete_with_tools( 's', 'u', array() );
		$this->assertStringNotContainsString( self::TAVILY, serialize( $result['tools'] ) );
		$this->assertStringContainsString( '***', $result['tools'][0]['excerpt'] );
		$this->assertContains( 'https://neu.example/x', $result['tools'][0]['urls'] );
	}

	public function test_a_used_up_connector_is_left_out_and_blocked_ones_never_sent(): void {
		list( $a, $t ) = $this->two();
		Budget::count( $t );
		Repository::save( $t->with( array( 'per_day' => 1 ) ) );
		$c = $this->conn( 'anthropic', array( $a->id, $t->id ) );
		$this->api( array( self::claude_reply( array( 'ok' => true ) ) ) );
		( new Anthropic( $c ) )->complete_with_tools( 's', 'u', array() );
		$this->assertSame( array( 'apify' ), array_column( $this->bodies[0]['body']['mcp_servers'], 'name' ) );
		$this->assertStringNotContainsString( self::TAVILY, wp_json_encode( $this->bodies[0]['body'] ) );
	}

	public function test_total_limit_stops_tools_and_the_check_falls_back(): void {
		list( $a, $t ) = $this->two();
		Budget::set_total_limit( 1, '' );
		Budget::count( $a );
		$c = $this->conn( 'anthropic', array( $a->id, $t->id ) );
		$p = new Anthropic( $c );
		$this->assertFalse( $p->tools_ready() );
		$this->api( array( self::claude_reply( array( 'ok' => true ) ) ) );
		$this->expectException( \Factchecker\AI\AiException::class );
		$p->complete_with_tools( 's', 'u', array() );
	}

	public function test_failed_request_still_falls_back_without_tools(): void {
		list( $a, $t ) = $this->two();
		$sources       = array(
			array(
				'id'        => 'a',
				'title'     => 'Zugunglück in München',
				'text'      => 'Bei dem Zugunglück wurden zehn Menschen verletzt.',
				'publisher' => 'example.org',
				'url'       => 'https://example.org/a1',
				'secured'   => false,
			),
			array(
				'id'        => 'b',
				'title'     => 'Zugunglück in München, Strecke',
				'text'      => 'Die Bahnstrecke bleibt bis zum Abend gesperrt.',
				'publisher' => 'second.org',
				'url'       => 'https://second.org/b1',
				'secured'   => false,
			),
		);
		$answer        = array(
			'title'   => 'Zugunglück',
			'summary' => 'Zehn Verletzte.',
			'claims'  => array(),
		);
		$this->api( array( array( 500, array( 'error' => array( 'message' => 'tool server failed ' . self::TAVILY ) ) ), self::claude_reply( $answer ) ) );
		$result = Checker::check( new Anthropic( $this->conn( 'anthropic', array( $a->id, $t->id ) ) ), $sources );
		$this->assertArrayHasKey( 'mcp_servers', $this->bodies[0]['body'] );
		$this->assertArrayNotHasKey( 'mcp_servers', $this->bodies[1]['body'] );
		$this->assertStringNotContainsString( self::TAVILY, wp_json_encode( $result ) );
	}

	public function test_openai_sends_every_server_with_one_shared_call_cap(): void {
		list( $a, $t )         = $this->two();
		$GLOBALS['fc_ai_http'] = function ( string $url, array $args ): array {
			$this->bodies[] = array( 'body' => json_decode( (string) $args['body'], true ) );
			return array(
				200,
				array(
					'status' => 'completed',
					'output' => array(
						array(
							'type'         => 'mcp_call',
							'name'         => 'tavily-search',
							'server_label' => 'tavily',
							'arguments'    => '{"q":"x"}',
							'output'       => 'See https://neu.example/y Bearer ' . self::TAVILY,
						),
						array(
							'type'    => 'message',
							'content' => array(
								array(
									'type' => 'output_text',
									'text' => '{"ok":true}',
								),
							),
						),
					),
					'usage'  => array(
						'input_tokens'  => 1000,
						'output_tokens' => 100,
					),
				),
			);
		};
		$p                     = new OpenAI( $this->conn( 'openai', array( $a->id, $t->id ) ) );
		$result                = $p->complete_with_tools( 's', 'u', array( 'type' => 'object' ) );
		$body                  = $this->bodies[0]['body'];
		$this->assertSame( array( 'mcp', 'mcp' ), array_column( $body['tools'], 'type' ) );
		$this->assertSame( array( 'apify', 'tavily' ), array_column( $body['tools'], 'server_label' ) );
		$this->assertSame( array( 'search-actors', 'call-actor' ), $body['tools'][0]['allowed_tools'] );
		$this->assertSame( array( 'tavily-search' ), $body['tools'][1]['allowed_tools'] );
		$this->assertSame( 2, $body['max_tool_calls'] );
		$this->assertSame( array( 'ok' => true ), $result['answer'] );
		$this->assertStringNotContainsString( self::TAVILY, serialize( $result['tools'] ) );
		$this->assertSame( 1, Budget::used_today( $a ) );
		$this->assertGreaterThan( Budget::cost_today( $a ), Budget::cost_today( $t ), 'the call was made on tavily' );
	}

	public function test_without_connectors_nothing_about_tools_is_sent(): void {
		$this->api( array( self::claude_reply( array( 'ok' => true ) ) ) );
		$p = new Anthropic( $this->conn( 'anthropic', array() ) );
		$this->assertFalse( $p->tools_ready() );
		$p->complete( 's', 'u', array( 'type' => 'object' ) );
		$this->assertArrayNotHasKey( 'mcp_servers', $this->bodies[0]['body'] );
		$this->assertSame( array(), Tools::usable( $this->conn( 'anthropic', array() ) ) );
	}
}
