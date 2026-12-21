<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\AI\Checks;
use Factchecker\AI\Connectors as Inspect;
use Factchecker\AI\OpenHands;
use Factchecker\AI\Registry;
use Factchecker\Connections\Connection;
use Factchecker\Connectors\Admin;
use Factchecker\Connectors\Connector;
use Factchecker\Connectors\Repository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AdminWpStubs.php';

final class OpenHandsPermissionTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		if ( isset( $GLOBALS['fc_wp'] ) ) {
			$GLOBALS['fc_wp']['can'] = true;
		}
		Registry::register();
	}

	private function hands( array $settings = array(), array $ids = array() ): Connection {
		return Repository::assign(
			Connection::from_array(
				array(
					'id'       => 'openhands-1',
					'driver'   => 'openhands',
					'label'    => 'OpenHands',
					'purposes' => array( 'check' ),
					'settings' => array_merge(
						array(
							'api_key'  => 'oh-key-0123456789',
							'base_url' => 'https://app.all-hands.dev',
							'tools'    => '1',
						),
						$settings
					),
				)
			),
			$ids
		);
	}

	private function connector( string $name, string $tools, bool $enabled = true ): Connector {
		return Repository::save( new Connector( '', 'custom', $name, $enabled, '', $name, '', $tools ) );
	}

	public function test_prompt_without_assignment_is_as_before(): void {
		$this->assertStringContainsString( 'Use no tools', OpenHands::anchor_prompt() );
		$this->assertStringContainsString(
			'Use no tools',
			OpenHands::anchor_prompt(
				false,
				array(
					array(
						'name'  => 'x',
						'tools' => array( 'y' ),
					),
				)
			)
		);
		$on = OpenHands::anchor_prompt( true, null );
		$this->assertStringContainsString( 'tools of the connected services', $on );
		$this->assertStringNotContainsString( 'Use only these', $on );
	}

	public function test_prompt_names_the_allowed_connectors_and_their_tools(): void {
		$prompt = OpenHands::anchor_prompt(
			true,
			array(
				array(
					'name'  => 'apify',
					'tools' => array( 'search-actors', 'call-actor' ),
				),
				array(
					'name'  => 'tavily',
					'tools' => array( 'tavily-search' ),
				),
			)
		);
		$this->assertStringContainsString( 'Use only these connected services and only these tools: "apify" (tools: search-actors, call-actor); "tavily" (tools: tavily-search). Use no other service or tool.', $prompt );
		$this->assertStringContainsString( 'never evidence', $prompt );
		$this->assertStringContainsString( 'Use no tools', OpenHands::anchor_prompt( true, array() ), 'assigned but nothing allowed: no tools' );
	}

	public function test_permission_from_assigned_connectors(): void {
		$this->assertNull( ( new OpenHands( $this->hands() ) )->allowed_connectors(), 'none assigned: everything set up in OpenHands' );
		$a       = $this->connector( 'apify', 'search-actors' );
		$off     = $this->connector( 'off', 'x', false );
		$none    = $this->connector( 'notools', '' );
		$allowed = ( new OpenHands( $this->hands( array(), array( $a->id, $off->id, $none->id ) ) ) )->allowed_connectors();
		$this->assertSame(
			array(
				array(
					'name'  => 'apify',
					'tools' => array( 'search-actors' ),
				),
			),
			$allowed
		);
		$this->assertSame( array(), ( new OpenHands( $this->hands( array(), array( $off->id ) ) ) )->allowed_connectors() );
	}

	public function test_change_after_initialize_is_noticed(): void {
		$a    = $this->connector( 'apify', 'search-actors' );
		$conn = $this->hands( array(), array( $a->id ) );
		$this->assertFalse( ( new OpenHands( $conn ) )->permission_changed(), 'not initialized yet' );
		update_option( OpenHands::OPT_CONVERSATION, 'conv-1', false );
		update_option( OpenHands::OPT_ALLOWED, 'all', false );
		$this->assertTrue( ( new OpenHands( $conn ) )->permission_changed() );
	}

	public function test_agent_report_keeps_tool_names_and_can_be_taken_over_without_token(): void {
		$report = Inspect::from_agent_report(
			array(
				'servers' => array(
					array(
						'name'  => 'apify-actors',
						'tools' => array( 'search-actors', 'call-actor' ),
					),
					array(
						'name'  => 'my_server',
						'tools' => array(),
					),
				),
			)
		);
		$this->assertSame( array( 'search-actors', 'call-actor' ), $report['servers'][0]['names'] );
		$k = Admin::from_report( $report['servers'][0] );
		$this->assertSame( 'apify', $k->service );
		$this->assertSame( 'https://mcp.apify.com', $k->url );
		$this->assertSame( 'search-actors,call-actor', $k->tools );
		$this->assertSame( '', $k->token );
		$this->assertNull( $k->config(), 'no limits and no token: no API provider runs it' );
		$own = Admin::from_report( $report['servers'][1] );
		$this->assertSame( 'custom', $own->service );
		$this->assertSame( '', $own->url );
	}

	public function test_panel_shows_permission_and_take_over_buttons_without_a_token(): void {
		$conn = $this->hands();
		Checks::put(
			$conn->id,
			Inspect::KIND,
			Inspect::from_agent_report(
				array(
					'servers' => array(
						array(
							'name'  => 'apify-actors',
							'tools' => array( 'search-actors' ),
						),
					),
				)
			)
		);
		\Factchecker\Connections\Repository::save( $conn );
		$_GET = array( 'section' => 'ai' );
		ob_start();
		ConnectionsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'No connector is assigned: the agent may use every connector set up in OpenHands.', $html );
		$this->assertStringContainsString( 'Take over &quot;apify-actors&quot; as a connector (no token)', str_replace( '"', '&quot;', $html ) );
		$this->assertStringContainsString( 'name="action" value="factchecker_connector_adopt"', $html );
		$this->assertStringContainsString( 'For OpenHands the choice is a permission', $html );

		$k = Repository::save(
			Admin::from_report(
				Inspect::from_agent_report(
					array(
						'servers' => array(
							array(
								'name'  => 'apify-actors',
								'tools' => array( 'search-actors' ),
							),
						),
					)
				)['servers'][0]
			)
		);
		\Factchecker\Connections\Repository::save( Repository::assign( $conn, array( $k->id ) ) );
		$_GET = array( 'section' => 'ai' );
		ob_start();
		ConnectionsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'The agent is told to use only: apify-actors (search-actors)', $html );
		$this->assertStringNotContainsString( 'factchecker_connector_adopt', $html, 'already taken over' );
	}
}
