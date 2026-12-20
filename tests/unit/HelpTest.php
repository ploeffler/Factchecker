<?php

namespace Factchecker\Tests;

use Factchecker\AI\Registry;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository;
use Factchecker\Help\Content;
use Factchecker\Help\View;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

if ( ! function_exists( 'wp_kses_post' ) ) {
	eval( 'function wp_kses_post( $t ) { return strip_tags( (string) $t, "<p><a><strong><em><ul><li>" ); }' );
}

final class HelpTest extends TestCase {

	private const KEY = 'sk-ant-api03-GEHEIMGEHEIM';
	private const URL = 'https://intern.example.org/llm';

	protected function setUp(): void {
		factchecker_test_reset();
		Registry::register();
	}

	private function connect( string $driver, array $settings ): void {
		Repository::save(
			Connection::from_array(
				array(
					'id'       => $driver . '-1',
					'driver'   => $driver,
					'label'    => 'Geheim-Label',
					'purposes' => array( 'check' ),
					'settings' => $settings,
				)
			)
		);
	}

	public function test_all_sections_render_with_folds(): void {
		$html = View::html( false, array() );
		foreach ( array_keys( Content::sections() ) as $id ) {
			$this->assertStringContainsString( 'id="fc-how-' . $id . '"', $html );
		}
		$this->assertStringContainsString( '<details>', $html );
	}

	public function test_sections_can_be_switched_off(): void {
		$html = View::html( false, array( 'privacy', 'ai' ) );
		$this->assertStringNotContainsString( 'id="fc-how-privacy"', $html );
		$this->assertStringNotContainsString( 'id="fc-how-ai"', $html );
		$this->assertStringContainsString( 'id="fc-how-steps"', $html );
	}

	public function test_hidden_setting_is_used(): void {
		update_option( View::HIDDEN, array( 'limits' ) );
		$this->assertStringNotContainsString( 'id="fc-how-limits"', View::html( false ) );
	}

	public function test_extra_section_before_and_after(): void {
		update_option( View::EXTRA, '<p>Unsere Regeln</p>' );
		update_option( View::POS, 'before' );
		$html = View::html( false, array() );
		$this->assertLessThan( strpos( $html, 'fc-how-section' ), strpos( $html, 'Unsere Regeln' ) );
		update_option( View::POS, 'after' );
		$html = View::html( false, array() );
		$this->assertGreaterThan( strrpos( $html, 'fc-how-section' ), strpos( $html, 'Unsere Regeln' ) );
	}

	public function test_contact_text_is_used_and_escaped(): void {
		update_option( View::CONTACT, 'Mail <b>an</b> uns' );
		$html = View::html( false, array() );
		$this->assertStringContainsString( 'Mail &lt;b&gt;an&lt;/b&gt; uns', $html );
	}

	public function test_no_keys_urls_or_labels_in_output(): void {
		$this->connect(
			'anthropic',
			array(
				'api_key'  => self::KEY,
				'base_url' => self::URL,
			)
		);
		foreach ( array( true, false ) as $backend ) {
			$html = View::html( $backend, array() );
			$this->assertStringNotContainsString( self::KEY, $html );
			$this->assertStringNotContainsString( 'intern.example.org', $html );
			$this->assertStringNotContainsString( 'Geheim-Label', $html );
		}
	}

	public function test_ai_kind(): void {
		$this->assertSame( 'local', Content::ai_kind() );
		$this->connect( 'anthropic', array( 'api_key' => self::KEY ) );
		$this->assertSame( 'cloud', Content::ai_kind() );
	}
}
