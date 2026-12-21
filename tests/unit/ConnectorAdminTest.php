<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\AI\Connectors as Inspect;
use Factchecker\AI\Registry;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository as Connections;
use Factchecker\Connectors\Admin;
use Factchecker\Connectors\Budget;
use Factchecker\Connectors\Connector;
use Factchecker\Connectors\Repository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AdminWpStubs.php';

final class ConnectorAdminTest extends TestCase {

	private const TOKEN = 'apify_api_TOKEN0123456789';

	protected function setUp(): void {
		factchecker_test_reset();
		if ( isset( $GLOBALS['fc_wp'] ) ) {
			$GLOBALS['fc_wp']['can'] = true;
		}
		Registry::register();
	}

	private function saved( string $service = 'apify', array $over = array() ): Connector {
		return Repository::save( Admin::new_connector( $service )->with( array_merge( array( 'token' => self::TOKEN ), $over ) ) );
	}

	private function claude(): Connection {
		return Connection::from_array(
			array(
				'id'       => 'anthropic-1',
				'driver'   => 'anthropic',
				'label'    => 'Claude',
				'purposes' => array( 'check' ),
				'settings' => array( 'api_key' => 'sk-ant-key-0123456789' ),
			)
		);
	}

	public function test_new_connector_from_catalog_starts_off_without_limits(): void {
		$k = Admin::new_connector( 'tavily' );
		$this->assertSame( 'tavily', $k->service );
		$this->assertFalse( $k->enabled );
		$this->assertSame( 'https://mcp.tavily.com/mcp/', $k->url );
		$this->assertSame( 0, $k->per_day );
		$this->assertNull( $k->config() );
		$custom = Admin::new_connector( 'custom', 'Mein Server' );
		$this->assertSame( 'Mein Server', $custom->label );
		$this->assertSame( '', $custom->url );
	}

	public function test_form_keeps_token_and_catalog_address(): void {
		$k    = $this->saved();
		$post = array(
			'label'   => 'Apify Suche',
			'enabled' => '1',
			'f'       => array(
				'url'        => 'https://evil.example/mcp',
				'name'       => 'apify!',
				'token'      => '',
				'tools'      => 'search-actors, call-actor',
				'per_day'    => '4',
				'max_calls'  => '3',
				'cost_limit' => '2,5',
				'run_cap'    => '0.4',
			),
		);
		$n    = Admin::apply_post( $k, $post );
		$this->assertSame( self::TOKEN, $n->token, 'empty field keeps the token' );
		$this->assertSame( 'https://mcp.apify.com', $n->url, 'the address of a catalog service cannot be changed' );
		$this->assertSame( 'apify', $n->name );
		$this->assertTrue( $n->enabled );
		$this->assertSame( 4, $n->per_day );
		$this->assertSame( '2.5', $n->cost_limit );
		$this->assertNotNull( $n->config() );
		$this->assertSame(
			'',
			Admin::apply_post(
				$n,
				array(
					'clear_token' => '1',
					'f'           => array(),
				)
			)->token
		);
		$this->assertSame( 'NEW-token-123456', Admin::apply_post( $n, array( 'f' => array( 'token' => 'NEW-token-123456' ) ) )->token );
	}

	public function test_own_connector_address_can_be_entered(): void {
		$k = Admin::apply_post( Admin::new_connector( 'custom' ), array( 'f' => array( 'url' => 'https://tools.example.org/mcp' ) ) );
		$this->assertSame( 'https://tools.example.org/mcp', $k->url );
	}

	public function test_warnings(): void {
		$this->assertSame( array( 'delete-task', 'createPost' ), Inspect::write_tools( array( 'search', 'delete-task', 'createPost', 'get_updates' ) ) );
		$k    = $this->saved(
			'apify',
			array(
				'enabled'    => true,
				'tools'      => 'search-actors, delete-actor',
				'per_day'    => 2,
				'cost_limit' => '5',
			)
		);
		$text = implode( "\n", Admin::warning_lines( $k ) );
		$this->assertStringContainsString( 'delete-actor', $text );
		$this->assertStringNotContainsString( 'No daily limit', $text );

		$empty = implode(
			"\n",
			Admin::warning_lines(
				$this->saved(
					'apify',
					array(
						'enabled' => true,
						'tools'   => '',
					)
				)
			)
		);
		$this->assertStringContainsString( 'list of allowed tools is empty', $empty );
		$this->assertStringContainsString( 'Not complete', $empty );

		$unknown = implode(
			"\n",
			Admin::warning_lines(
				Admin::new_connector( 'custom' )->with(
					array(
						'url'   => 'https://mcp.example.org',
						'token' => 'x-token-123456',
					)
				)
			)
		);
		$this->assertStringContainsString( 'no known service', $unknown );
	}

	public function test_oauth_hint_disappears_after_sign_in(): void {
		$k = $this->saved( 'fal', array( 'url' => 'https://mcp.fal.ai/mcp-relay' ) );
		$this->assertStringContainsString( 'needs a sign-in (OAuth)', implode( "\n", Admin::warning_lines( $k ) ) );
		\Factchecker\OAuth\Store::save_client( $k->id, array( 'authorization_endpoint' => 'https://x.example/a' ), 'client-1' );
		$this->assertStringContainsString( 'needs a sign-in (OAuth)', implode( "\n", Admin::warning_lines( $k ) ), 'Registered but no token yet.' );
		\Factchecker\OAuth\Store::save_token( $k->id, new \Factchecker\OAuth\Token( 'ACCESS-1', 'REFRESH-1', time() + 3600 ) );
		$this->assertStringNotContainsString( 'sign-in (OAuth)', implode( "\n", Admin::warning_lines( $k ) ) );
	}

	public function test_assignment_from_form_is_limited_to_existing_connectors_and_three(): void {
		$ids = array();
		foreach ( array( 'apify', 'tavily', 'yep', 'custom' ) as $service ) {
			$ids[] = $this->saved( $service )->id;
		}
		$this->assertSame( array_slice( $ids, 0, 3 ), Admin::posted_assignment( array( 'connectors' => array_merge( $ids, array( 'ghost-9' ) ) ) ) );
		$this->assertSame( array(), Admin::posted_assignment( array() ), 'default none' );
		$this->assertSame( array( $ids[1] ), Admin::posted_assignment( array( 'connectors' => array( 'ghost-9', $ids[1], $ids[1] ) ) ) );
	}

	public function test_connection_form_saves_the_assignment(): void {
		$a = $this->saved( 'apify' );
		$t = $this->saved( 'tavily' );
		$c = ConnectionsPage::apply_post( $this->claude(), array( 'connectors' => array( $a->id, $t->id ) ) );
		$this->assertSame( array( $a->id, $t->id ), Repository::assigned_ids( $c ) );
		$none = ConnectionsPage::apply_post( $c, array() );
		$this->assertSame( array(), Repository::assigned_ids( $none ), 'unchecking everything removes the assignment' );
		$this->assertSame( 'sk-ant-key-0123456789', $none->get( 'api_key' ), 'the key stays' );
	}

	public function test_section_lists_connectors_without_printing_a_token(): void {
		$k = $this->saved(
			'apify',
			array(
				'enabled'    => true,
				'per_day'    => 3,
				'cost_limit' => '5',
				'tools'      => 'search-actors',
			)
		);
		Connections::save( Repository::assign( $this->claude(), array( $k->id ) ) );
		Budget::count( $k );
		Budget::set_total_limit( 10, '20' );
		$_GET = array( 'section' => 'connectors' );
		ob_start();
		ConnectionsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'Connectors', $html );
		$this->assertStringContainsString( 'Apify', $html );
		$this->assertStringContainsString( 'Today: 1 of 3 checks', $html );
		$this->assertStringContainsString( 'Assigned to: Claude', $html );
		$this->assertStringContainsString( 'Total limit of all connectors', $html );
		$this->assertStringContainsString( 'saved – leave empty to keep it', $html );
		$this->assertStringNotContainsString( self::TOKEN, $html );
		$this->assertStringContainsString( 'name="f[token]"', $html );
	}

	public function test_connectors_are_tabs_and_only_the_chosen_one_is_open(): void {
		$a = $this->saved( 'apify', array( 'label' => 'Erste' ) );
		$b = Repository::save( Admin::new_connector( 'custom', 'Zweite' ) );
		$this->assertSame( $a->id, Admin::selected_id( array( $a, $b ), '' ), 'first one by default' );
		$this->assertSame( $a->id, Admin::selected_id( array( $a, $b ), 'unknown' ) );
		$this->assertSame( $b->id, Admin::selected_id( array( $a, $b ), $b->id ) );
		$this->assertSame( '', Admin::selected_id( array(), 'x' ) );

		$_GET = array(
			'section' => 'connectors',
			'tab'     => $b->id,
		);
		ob_start();
		ConnectionsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'role="tablist"', $html );
		$this->assertMatchesRegularExpression( '/section=connectors(&#038;|&amp;|&)tab=' . preg_quote( $a->id, '/' ) . '/', $html, 'tabs are plain links, usable without JavaScript' );
		$this->assertSame( 2, substr_count( $html, 'role="tabpanel"' ) );
		$this->assertSame( 1, substr_count( $html, 'aria-selected="true"' ) );
		$this->assertMatchesRegularExpression( '/id="fc-conn-' . preg_quote( $a->id, '/' ) . '"[^>]* hidden>/', $html );
		$this->assertDoesNotMatchRegularExpression( '/id="fc-conn-' . preg_quote( $b->id, '/' ) . '"[^>]* hidden>/', $html );
	}

	public function test_connection_tab_shows_the_choice_for_every_provider(): void {
		$k = $this->saved();
		Connections::save( Repository::assign( $this->claude(), array( $k->id ) ) );
		Connections::save(
			Connection::from_array(
				array(
					'id'       => 'ollama-1',
					'driver'   => 'ollama',
					'label'    => 'Lokal',
					'purposes' => array( 'check' ),
					'settings' => array( 'model' => 'm' ),
				)
			)
		);
		$_GET = array( 'section' => 'ai' );
		ob_start();
		ConnectionsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertSame( 2, substr_count( $html, 'name="connectors[]"' ), 'one choice in each of the two tabs' );
		$this->assertMatchesRegularExpression( '/value="' . preg_quote( $k->id, '/' ) . '"\s+checked="checked"/', $html );
		$this->assertStringNotContainsString( 'Not effective yet for this provider', $html, 'Ollama can use connectors now' );
		$this->assertStringNotContainsString( self::TOKEN, $html );
	}
}
