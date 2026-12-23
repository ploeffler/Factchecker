<?php

namespace Factchecker\Tests;

use Factchecker\AI\Registry;
use Factchecker\AI\Tools;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository as Connections;
use Factchecker\Connectors\Budget;
use Factchecker\Connectors\Catalog;
use Factchecker\Connectors\Connector;
use Factchecker\Connectors\Repository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

final class ConnectorCoreTest extends TestCase {

	private const TOKEN = 'apify_api_TOKEN0123456789';

	protected function setUp(): void {
		factchecker_test_reset();
		Registry::register();
	}

	private function connector( array $over = array() ): Connector {
		return Connector::from_array(
			array_merge(
				array(
					'id'         => '',
					'service'    => 'apify',
					'label'      => 'Apify',
					'enabled'    => true,
					'url'        => 'https://mcp.apify.com',
					'name'       => 'apify',
					'token'      => self::TOKEN,
					'tools'      => 'search-actors, call-actor',
					'per_day'    => 3,
					'max_calls'  => 5,
					'cost_limit' => '5',
				),
				$over
			)
		);
	}

	private function claude( array $settings = array() ): Connection {
		return Connection::from_array(
			array(
				'id'       => 'anthropic-1',
				'driver'   => 'anthropic',
				'label'    => 'Claude',
				'purposes' => array( 'check' ),
				'settings' => array_merge( array( 'api_key' => 'sk-ant-key-0123456789' ), $settings ),
			)
		);
	}

	public function test_catalog_lists_curated_services_and_can_be_extended(): void {
		$this->assertSame( array( 'apify', 'tavily', 'fal', 'yep' ), array_keys( Catalog::services() ) );
		$this->assertSame( 'https://mcp.apify.com', Catalog::get( 'apify' )['url'] );
		$this->assertNull( Catalog::get( 'custom' ) );
		add_filter( 'factchecker_connector_catalog', static fn( array $l ): array => $l + array( 'example' => array( 'name' => 'Example', 'url' => 'https://mcp.example.org' ) ) );
		$this->assertSame( 'example', Catalog::key_for_url( 'https://mcp.example.org/x' ) );
		$this->assertSame( 'apify', Catalog::key_for_url( 'https://mcp.apify.com/sse' ) );
		$this->assertSame( '', Catalog::key_for_url( 'https://evilapify.com/' ) );
	}

	public function test_connector_stays_off_without_all_limits(): void {
		$this->assertNotNull( $this->connector()->config() );
		foreach ( array( array( 'per_day' => 0 ), array( 'max_calls' => 0 ), array( 'cost_limit' => '' ), array( 'cost_limit' => '0' ), array( 'tools' => '' ), array( 'token' => '' ), array( 'url' => 'http://mcp.apify.com' ), array( 'enabled' => false ) ) as $over ) {
			$this->assertNull( $this->connector( $over )->config(), wp_json_encode( $over ) );
		}
	}

	public function test_token_is_masked(): void {
		$text = $this->connector()->mask( 'failed with ' . self::TOKEN );
		$this->assertStringNotContainsString( self::TOKEN, $text );
		$this->assertStringContainsString( '***', $text );
	}

	public function test_save_gets_ids_and_delete_removes_assignment_and_counters(): void {
		$a = Repository::save( $this->connector() );
		$b = Repository::save( $this->connector() );
		$this->assertSame( 'apify-1', $a->id );
		$this->assertSame( 'apify-2', $b->id );
		Connections::save( Repository::assign( $this->claude(), array( $a->id, $b->id ) ) );
		Budget::count( $a );
		Repository::delete( $a->id );
		$this->assertNull( Repository::get( 'apify-1' ) );
		$this->assertSame( 'apify-2', Connections::get( 'anthropic-1' )->get( 'connectors' ) );
		$this->assertSame( 0, Budget::used_today( $a ) );
	}

	public function test_assignment_is_limited_to_three(): void {
		$c = Repository::assign( $this->claude(), array( 'a-1', 'b-1', 'c-1', 'd-1', 'a-1' ) );
		$this->assertSame( array( 'a-1', 'b-1', 'c-1' ), Repository::assigned_ids( $c ) );
		$too_many = $this->claude( array( 'connectors' => 'a-1,b-1,c-1,d-1,e-1' ) );
		$this->assertCount( 3, Repository::assigned_ids( $too_many ) );
		$this->assertSame( array(), Repository::assigned_ids( Repository::assign( $c, array() ) ) );
		$this->assertArrayNotHasKey( 'connectors', Repository::assign( $c, array() )->settings );
	}

	public function test_default_is_no_connector(): void {
		$c = $this->claude();
		$this->assertSame( array(), Repository::assigned( $c ) );
		$this->assertNull( Tools::config( $c ) );
		$this->assertFalse( Tools::ready( $c ) );
		$this->assertSame( array(), Tools::configs( $c ) );
	}

	public function test_tools_use_assigned_connectors_and_their_budget(): void {
		$a = Repository::save( $this->connector() );
		$b = Repository::save( $this->connector( array( 'service' => 'tavily', 'url' => 'https://mcp.tavily.com/mcp/', 'name' => 'tavily', 'per_day' => 1 ) ) );
		$c = Repository::assign( $this->claude(), array( $b->id, $a->id ) );
		$this->assertCount( 2, Tools::configs( $c ) );
		$this->assertSame( 'tavily-1', Tools::config( $c )['id'] );
		$this->assertTrue( Tools::ready( $c ) );
		Tools::count( $c );
		$this->assertSame( 1, Budget::used_today( $b ), 'the first connector counts' );
		$this->assertSame( array( 'apify-1' ), array_column( Tools::usable( $c ), 'id' ), 'tavily is used up for today' );
		$this->assertSame( 'apify-1', Tools::config( $c )['id'] );
		Tools::add_cost( $c, 0.25 );
		$this->assertEqualsWithDelta( 0.25, Budget::cost_today( $a ), 0.0001 );
	}

	public function test_old_fields_still_work_without_connectors(): void {
		$c = $this->claude( array( 'mcp_enabled' => '1', 'mcp_url' => 'https://mcp.apify.com', 'mcp_token' => self::TOKEN, 'mcp_tools' => 'a', 'mcp_per_day' => '2', 'mcp_cost_limit' => '5' ) );
		$this->assertSame( '', Tools::config( $c )['id'] );
		$this->assertTrue( Tools::ready( $c ) );
		Tools::count( $c );
		Tools::count( $c );
		$this->assertFalse( Tools::ready( $c ) );
	}

	public function test_total_limit_caps_all_connectors(): void {
		$a = Repository::save( $this->connector( array( 'per_day' => 10 ) ) );
		$b = Repository::save( $this->connector( array( 'per_day' => 10 ) ) );
		Budget::set_total_limit( 2, '' );
		$this->assertTrue( Budget::reserve( $a ) );
		$this->assertTrue( Budget::reserve( $b ) );
		$this->assertSame( 2, Budget::total_used_today() );
		$this->assertFalse( Budget::reserve( $a ), 'total of two checks reached' );
		$this->assertSame( 1, Budget::used_today( $a ) );
		$this->assertSame( array(), Tools::usable( Repository::assign( $this->claude(), array( $a->id, $b->id ) ) ) );
	}

	public function test_without_total_limit_only_own_limits_apply(): void {
		$a = Repository::save( $this->connector( array( 'per_day' => 2 ) ) );
		$this->assertTrue( Budget::reserve( $a ) );
		$this->assertTrue( Budget::reserve( $a ) );
		$this->assertFalse( Budget::reserve( $a ) );
	}

	public function test_total_limit_without_scope_stays_the_global_limit(): void {
		$this->assertSame( array( 'checks' => 0, 'cost' => '' ), Budget::total_limit() );
		$this->assertSame( 0.0, Budget::total_cost_limit_usd() );
		Budget::set_total_limit( 2, '0.1' );
		$global = array( 'checks' => 2, 'cost' => '0.1' );
		$this->assertSame( $global, Budget::total_limit() );
		$this->assertSame( $global, Budget::total_limit( '' ), 'without a scope key the global limit applies' );
		$this->assertSame( $global, Budget::total_limit( 'Politik' ), 'a scope without own limit uses the global one' );
		$this->assertTrue( Budget::total_allows() );
	}

	public function test_scope_key_gets_its_own_limit_and_leaves_the_global_one(): void {
		Budget::set_total_limit( 2, '0.1' );
		Budget::set_total_limit( 5, '2', 'Politik' );
		$this->assertSame( array( 'checks' => 5, 'cost' => '2' ), Budget::total_limit( 'Politik' ) );
		$this->assertSame( array( 'checks' => 2, 'cost' => '0.1' ), Budget::total_limit(), 'the global limit is untouched' );
		$this->assertEqualsWithDelta( 20 * Budget::total_cost_limit_usd(), Budget::total_cost_limit_usd( 'Politik' ), 0.000001 );
		$stored = (array) $GLOBALS['factchecker_test_options'][ Budget::TOTAL_OPTION ];
		$this->assertSame( 2, $stored['checks'], 'the global row stays as it was' );
		$this->assertSame( '0.1', $stored['cost'] );
		$this->assertSame( array( 'checks' => 5, 'cost' => '2' ), $stored[ Budget::SCOPES_KEY ]['Politik'] );
	}

	public function test_cost_reserve_and_commit(): void {
		$a = Repository::save( $this->connector( array( 'per_day' => 10, 'cost_limit' => '1' ) ) );
		$limit = $a->cost_limit_usd();
		$this->assertFalse( Budget::reserve( $a, $limit + 0.5 ), 'estimate over the limit is refused and not counted' );
		$this->assertSame( 0, Budget::used_today( $a ) );
		$this->assertTrue( Budget::reserve( $a, 0.5 ) );
		Budget::commit( $a, 0.5, 0.2 );
		$this->assertEqualsWithDelta( 0.2, Budget::cost_today( $a ), 0.0001 );
		$this->assertEqualsWithDelta( 0.2, Budget::total_cost_today(), 0.0001 );
		Budget::set_total_limit( 0, '0.1' );
		$this->assertFalse( Budget::total_allows(), 'total cost limit reached' );
	}

	public function test_migration_turns_old_fields_into_a_connector_once(): void {
		Connections::save( $this->claude( array( 'mcp_enabled' => '1', 'mcp_url' => 'https://mcp.apify.com/sse', 'mcp_name' => 'apify', 'mcp_token' => self::TOKEN, 'mcp_tools' => 'search-actors', 'mcp_per_day' => '3', 'mcp_max_calls' => '4', 'mcp_cost_limit' => '5', 'mcp_run_cap' => '0.3' ) ) );
		Connections::save( Connection::from_array( array( 'id' => 'ollama-1', 'driver' => 'ollama', 'settings' => array( 'model' => 'x' ) ) ) );
		Repository::migrate();
		$all = Repository::all();
		$this->assertCount( 1, $all );
		$k = $all[0];
		$this->assertSame( 'apify', $k->service );
		$this->assertTrue( $k->enabled );
		$this->assertSame( self::TOKEN, $k->token );
		$this->assertSame( 3, $k->per_day );
		$this->assertSame( 4, $k->max_calls );
		$this->assertSame( '0.3', $k->run_cap );
		$conn = Connections::get( 'anthropic-1' );
		$this->assertSame( $k->id, $conn->get( 'connectors' ) );
		$this->assertSame( '', $conn->get( 'mcp_token' ), 'no second copy of the token' );
		$this->assertSame( '', $conn->get( 'mcp_url' ) );
		$this->assertSame( $k->config()['url'], Tools::config( $conn )['url'], 'behaviour unchanged' );
		$this->assertTrue( Tools::ready( $conn ) );
		Repository::migrate();
		$this->assertCount( 1, Repository::all(), 'idempotent' );
		$this->assertSame( array( 'anthropic-1', 'ollama-1' ), array_values( (array) get_option( Repository::MIGRATED_OPTION ) ) );
	}

	public function test_migration_keeps_unknown_service_as_custom_and_off_state(): void {
		Connections::save( $this->claude( array( 'mcp_enabled' => '0', 'mcp_url' => 'https://tools.example.org/mcp', 'mcp_token' => self::TOKEN ) ) );
		Repository::migrate();
		$k = Repository::all()[0];
		$this->assertSame( 'custom', $k->service );
		$this->assertFalse( $k->enabled );
		$this->assertNull( Tools::config( Connections::get( 'anthropic-1' ) ) );
	}

	public function test_fal_is_listed_read_only_needs_signin_and_a_price_cap(): void {
		$def = Catalog::get( 'fal' );
		$this->assertSame( 'https://mcp.fal.ai/mcp-relay', $def['url'] );
		$this->assertSame( 'oauth', $def['auth'] );
		$this->assertNotContains( 'run_model', $def['tools'] );
		$this->assertNotContains( 'submit_job', $def['tools'] );
		$base = array( 'service' => 'fal', 'url' => $def['url'], 'name' => 'fal', 'token' => 'x-token-123456', 'tools' => 'get_pricing', 'per_day' => 1, 'cost_limit' => '1', 'enabled' => true, 'run_cap' => '0.5' );
		$this->assertNotNull( $this->connector( $base )->config() );
		$this->assertNull( $this->connector( array_merge( $base, array( 'run_cap' => '0' ) ) )->config(), 'no price cap, no run' );
		$this->assertNull( $this->connector( array_merge( $base, array( 'token' => '' ) ) )->config(), 'no sign-in, no run' );
	}
}
