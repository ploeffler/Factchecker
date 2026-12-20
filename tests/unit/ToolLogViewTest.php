<?php

namespace Factchecker\Tests;

use Factchecker\Admin\EventsPage;
use Factchecker\AI\Registry;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';
require_once __DIR__ . '/Support/AdminWpStubs.php';

final class ToolLogViewTest extends TestCase {

	private const TOKEN = 'apify_api_SECRETTOKEN123456';

	protected function setUp(): void {
		factchecker_test_reset();
		Registry::register();
		Repository::save(
			Connection::from_array(
				array(
					'id'       => 'anthropic-1',
					'driver'   => 'anthropic',
					'label'    => 'Claude',
					'purposes' => array( 'check' ),
					'settings' => array(
						'api_key'   => 'sk-ant-api03-ZZZZZZZZZZZZ',
						'mcp_token' => self::TOKEN,
					),
				)
			)
		);
	}

	public function test_nothing_to_show_gives_nothing(): void {
		$this->assertSame( '', EventsPage::tools_html( array() ) );
		$this->assertSame(
			'',
			EventsPage::tools_html(
				array(
					'calls' => array(),
					'hints' => array(),
					'error' => '',
				)
			)
		);
	}

	public function test_shows_calls_hints_and_error_escaped_and_masked(): void {
		$html = EventsPage::tools_html(
			array(
				'calls' => array(
					array(
						'tool'    => 'search-actors',
						'server'  => 'apify',
						'input'   => '{"q":"<b>x</b>","auth":"Bearer abcdefgh12345678"}',
						'ok'      => true,
						'excerpt' => 'found ' . self::TOKEN,
					),
					array(
						'tool'    => 'call-actor',
						'server'  => 'apify',
						'input'   => '{}',
						'ok'      => false,
						'excerpt' => 'denied',
					),
				),
				'hints' => array( 'https://example.org/a?x=1&y=2', 'javascript:alert(1)' ),
				'error' => 'HTTP 424 with key sk-ant-api03-ZZZZZZZZZZZZ',
			)
		);
		$this->assertStringContainsString( 'search-actors', $html );
		$this->assertStringNotContainsString( self::TOKEN, $html );
		$this->assertStringNotContainsString( 'abcdefgh12345678', $html );
		$this->assertStringNotContainsString( 'sk-ant-api03-ZZZZZZZZZZZZ', $html );
		$this->assertStringNotContainsString( '<b>x</b>', $html, 'escaped' );
		$this->assertStringContainsString( 'Error: denied', $html );
		$this->assertStringContainsString( 'Sources to check', $html );
		$this->assertStringContainsString( 'rel="nofollow noopener noreferrer"', $html );
		$this->assertStringNotContainsString( 'href="javascript', $html, 'only http(s) addresses are links' );
		$this->assertStringContainsString( 'went on without them', $html );
	}
}
