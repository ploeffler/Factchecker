<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\AI\Checks;
use Factchecker\AI\Connectors;
use Factchecker\AI\OpenHands;
use Factchecker\AI\Registry;
use Factchecker\Connections\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';
require_once __DIR__ . '/Support/AdminWpStubs.php';

final class ConnectorsTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		Registry::register();
	}

	private function claude( array $settings = array() ): Connection {
		return Connection::from_array(
			array(
				'id'          => 'anthropic-1',
				'driver'      => 'anthropic',
				'label'       => 'Claude',
				'purposes'    => array( 'check' ),
				'limit_calls' => 10,
				'settings'    => array_merge(
					array(
						'api_key'     => 'sk-ant-api03-AAAAAAAAAAAA',
						'model'       => 'claude-opus-5-5',
						'mcp_enabled' => '1',
						'mcp_url'     => 'https://mcp.apify.com',
						'mcp_name'    => 'apify',
						'mcp_token'   => 'apify_api_TOKEN0123456789',
						'mcp_tools'   => 'search-actors, call-actor',
						'mcp_per_day' => '3',
					),
					$settings
				),
			)
		);
	}

	/** @param callable $handler Receives (method name from the body, url, args). */
	private function mcp( callable $handler ): void {
		$GLOBALS['fc_ai_http'] = static function ( string $url, array $args ) use ( $handler ): array {
			$body = json_decode( (string) ( $args['body'] ?? '' ), true ) ?: array();
			return $handler( (string) ( $body['method'] ?? '' ), $url, $args );
		};
	}

	public function test_address_to_service(): void {
		$this->assertSame( 'Apify', Connectors::service_for_url( 'https://mcp.apify.com/sse' ) );
		$this->assertSame( 'Tavily', Connectors::service_for_url( 'https://mcp.tavily.com/mcp/' ) );
		$this->assertSame( 'fal.ai', Connectors::service_for_url( 'https://mcp.fal.ai/x' ) );
		$this->assertSame( '', Connectors::service_for_url( 'https://evilapify.com/' ), 'only the host or its subdomains' );
		$this->assertSame( '', Connectors::service_for_url( 'https://example.org/' ) );
		$this->assertSame( 'Apify', Connectors::service_for_name( 'apify-actors' ) );
	}

	public function test_table_can_be_extended(): void {
		add_filter( 'factchecker_connector_services', static fn( array $m ): array => $m + array( 'example.org' => 'Example' ) );
		$this->assertSame( 'Example', Connectors::service_for_url( 'https://example.org/mcp' ) );
	}

	public function test_lists_tools_with_session_and_counts_them(): void {
		$this->mcp(
			static function ( string $method, string $url, array $args ): array {
				if ( 'initialize' === $method ) {
					return array( 200, array( 'result' => array() ), array( 'Mcp-Session-Id' => 'sess-1' ) );
				}
				if ( 'tools/list' === $method ) {
					return 'sess-1' === ( $args['headers']['Mcp-Session-Id'] ?? '' )
						? array( 200, array( 'result' => array( 'tools' => array( array( 'name' => 'search-actors' ), array( 'name' => 'call-actor' ), array( 'name' => 'other' ) ) ) ) )
						: array( 400, array() );
				}
				return array( 202, '' );
			}
		);
		$r = Connectors::inspect_tools( $this->claude() );
		$s = $r['servers'][0];
		$this->assertSame( 'Apify', $s['service'] );
		$this->assertSame( 'ok', $s['status'] );
		$this->assertSame( 3, $s['tools'] );
		$this->assertSame( array(), $s['warnings'] );
		$this->assertStringContainsString( 'Apify', Connectors::summary( $r ) );
		$this->assertSame( 'Apify (3)', Connectors::summary( $r ) );
		$this->assertStringContainsString( '3 tools', Connectors::lines( $r )[0][1] );
		foreach ( $GLOBALS['fc_ai_calls'] as $call ) {
			$this->assertStringContainsString( 'Bearer apify_api_TOKEN', $call['args']['headers']['Authorization'] );
		}
	}

	public function test_event_stream_answer_is_read(): void {
		$this->mcp(
			static function ( string $method ): array {
				return 'tools/list' === $method
					? array( 200, "event: message\ndata: {\"jsonrpc\":\"2.0\",\"id\":2,\"result\":{\"tools\":[{\"name\":\"search-actors\"}]}}\n\n" )
					: array( 200, "event: message\ndata: {\"result\":{}}\n\n" );
			}
		);
		$s = Connectors::inspect_tools( $this->claude() )['servers'][0];
		$this->assertSame( 1, $s['tools'] );
		$this->assertSame( array( 'call-actor' ), $s['missing'] );
		$this->assertContains( 'missing_tools', $s['warnings'] );
	}

	public function test_rejected_token_empty_list_and_garbage(): void {
		$this->mcp( static fn(): array => array( 401, array() ) );
		$this->assertSame( 'rejected', Connectors::inspect_tools( $this->claude() )['servers'][0]['status'] );

		$this->mcp( static fn( string $m ): array => array( 200, 'tools/list' === $m ? array( 'result' => array( 'tools' => array() ) ) : array( 'result' => array() ) ) );
		$s = Connectors::inspect_tools( $this->claude() )['servers'][0];
		$this->assertSame( 'empty', $s['status'] );
		$this->assertSame( 0, $s['tools'] );

		$this->mcp( static fn(): array => array( 200, 'kein json' ) );
		$this->assertSame( 'unusable', Connectors::inspect_tools( $this->claude() )['servers'][0]['status'] );
	}

	public function test_no_connector_and_warnings(): void {
		$none = Connectors::inspect_tools( $this->claude( array( 'mcp_enabled' => '0' ) ) );
		$this->assertSame( 'none', $none['mode'] );
		$this->assertSame( 'No connector linked.', Connectors::lines( $none )[0][1] );
		$this->assertSame( '', Connectors::summary( $none ) );

		$this->mcp( static fn(): array => array( 200, array( 'result' => array( 'tools' => array( array( 'name' => 'x' ) ) ) ) ) );
		$r = Connectors::inspect_tools(
			$this->claude(
				array(
					'mcp_tools'   => '',
					'mcp_per_day' => '0',
					'mcp_url'     => 'https://mcp.example.org',
				)
			)
		);
		$w = $r['servers'][0]['warnings'];
		$this->assertContains( 'empty_allow', $w );
		$this->assertContains( 'no_limit', $w );
		$this->assertContains( 'unknown_service', $w );
		$text = implode( "\n", array_column( Connectors::lines( $r ), 1 ) );
		$this->assertStringContainsString( 'No daily limit', $text );
		$this->assertStringContainsString( 'unknown', $text );
	}

	public function test_non_https_address_is_not_called(): void {
		$r = Connectors::inspect_tools( $this->claude( array( 'mcp_url' => 'http://mcp.apify.com' ) ) );
		$this->assertSame( 'not_https', $r['servers'][0]['status'] );
		$this->assertSame( array(), $GLOBALS['fc_ai_calls'] );
	}

	public function test_agent_report_is_marked_as_not_verified(): void {
		$r = Connectors::from_agent_report(
			array(
				'servers' => array(
					array(
						'name'  => 'tavily-mcp',
						'tools' => array( 'search', 'extract' ),
					),
					array( 'name' => '' ),
					'x',
				),
			)
		);
		$this->assertCount( 1, $r['servers'] );
		$this->assertSame( 'Tavily', $r['servers'][0]['service'] );
		$this->assertSame( 2, $r['servers'][0]['tools'] );
		$this->assertStringContainsString( 'not verified', Connectors::lines( $r )[0][1] );
		$this->assertSame( 'none', Connectors::from_agent_report( array( 'servers' => array() ) )['mode'] );
	}

	public function test_openhands_with_tools_off_asks_nothing(): void {
		$oh = new OpenHands(
			Connection::from_array(
				array(
					'id'       => 'openhands-1',
					'driver'   => 'openhands',
					'label'    => 'OH',
					'purposes' => array( 'check' ),
					'settings' => array(
						'base_url' => 'https://oh.example',
						'api_key'  => 'k',
						'tools'    => '0',
					),
				)
			)
		);
		$this->assertSame( 'none', $oh->connectors()['mode'] );
		$this->assertSame( array(), $GLOBALS['fc_ai_calls'] );
	}

	public function test_result_is_stored_per_provider_and_shown_in_the_overview(): void {
		Checks::put(
			'anthropic-1',
			Connectors::KIND,
			array(
				'checked' => 1,
				'mode'    => 'settings',
				'servers' => array(
					array(
						'name'     => 'apify',
						'host'     => 'mcp.apify.com',
						'service'  => 'Apify',
						'allowed'  => 2,
						'per_day'  => 3,
						'tools'    => 4,
						'missing'  => array(),
						'status'   => 'ok',
						'warnings' => array(),
					),
				),
			)
		);
		$this->assertNull( Checks::get( 'openhands-1', Connectors::KIND ), 'per provider' );
		\Factchecker\Connections\Repository::save( $this->claude() );
		$_GET = array();
		ob_start();
		ConnectionsPage::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Linked: Apify (4)', $html );
		$_GET = array( 'section' => 'ai' );
		ob_start();
		ConnectionsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'Linked connectors (MCP)', $html );
		$this->assertStringContainsString( 'Check connectors', $html );
		$this->assertStringNotContainsString( 'apify_api_TOKEN', $html );
	}

	public function test_check_of_a_connector_lists_its_tools_and_warns_about_write_tools(): void {
		$this->mcp(
			static fn( string $m ): array => array( 200, 'tools/list' === $m ? array( 'result' => array( 'tools' => array( array( 'name' => 'search-actors' ), array( 'name' => 'delete-actor' ) ) ) ) : array( 'result' => array() ) )
		);
		$k = \Factchecker\Connectors\Repository::save(
			new \Factchecker\Connectors\Connector( '', 'apify', 'Apify', true, 'https://mcp.apify.com', 'apify', 'apify_api_TOKEN0123456789', 'search-actors, delete-actor, gone-tool', 2, 4, '5' )
		);
		$s = Connectors::inspect_connector( $k );
		$this->assertSame( 'ok', $s['status'] );
		$this->assertSame( 2, $s['tools'] );
		$this->assertSame( array( 'gone-tool' ), $s['missing'] );
		$this->assertSame( array( 'delete-actor' ), $s['write'] );
		$this->assertContains( 'write_tools', $s['warnings'] );
		$this->assertContains( 'missing_tools', $s['warnings'] );
		$this->assertStringContainsString(
			'delete-actor',
			implode(
				"\n",
				array_column(
					Connectors::lines(
						array(
							'mode'    => 'settings',
							'servers' => array( $s ),
						)
					),
					1
				)
			)
		);
		$this->assertStringNotContainsString( 'apify_api_TOKEN', serialize( $s ) );

		$off = Connectors::inspect_connector(
			$k->with(
				array(
					'enabled' => false,
					'per_day' => 0,
				)
			)
		);
		$this->assertContains( 'off', $off['warnings'] );
		$this->assertContains( 'no_limit', $off['warnings'] );
	}

	public function test_inspect_tools_reads_every_assigned_connector(): void {
		$this->mcp( static fn( string $m ): array => array( 200, 'tools/list' === $m ? array( 'result' => array( 'tools' => array( array( 'name' => 'a' ) ) ) ) : array( 'result' => array() ) ) );
		$a = \Factchecker\Connectors\Repository::save( new \Factchecker\Connectors\Connector( '', 'apify', 'A', true, 'https://mcp.apify.com', 'apify', 'tok-aaaaaaaaaa', 'a', 1, 1, '1' ) );
		$t = \Factchecker\Connectors\Repository::save( new \Factchecker\Connectors\Connector( '', 'tavily', 'T', true, 'https://mcp.tavily.com/mcp/', 'tavily', 'tok-bbbbbbbbbb', 'a', 1, 1, '1' ) );
		$c = \Factchecker\Connectors\Repository::assign( $this->claude( array( 'mcp_enabled' => '0' ) ), array( $a->id, $t->id ) );
		$r = Connectors::inspect_tools( $c );
		$this->assertSame( array( 'Apify', 'Tavily' ), array_column( $r['servers'], 'service' ) );
		$this->assertSame( 'Apify (1), Tavily (1)', Connectors::summary( $r ) );
	}
}
