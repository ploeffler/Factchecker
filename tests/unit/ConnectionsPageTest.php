<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\AI\Registry;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Repository;
use Factchecker\Connections\Status;
use Factchecker\Connections\StatusStore;
use Factchecker\Connections\Usage;
use Factchecker\Publish\Image\Fal;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AdminWpStubs.php';

final class ConnectionsPageTest extends TestCase {

	private const KEY = 'sk-ant-supersecret-0123456789';

	protected function setUp(): void {
		factchecker_test_reset();
		if ( isset( $GLOBALS['fc_wp'] ) ) {
			$GLOBALS['fc_wp']['can'] = true;
		}
		Registry::register();
	}

	private function claude( array $over = array() ): Connection {
		return Connection::from_array( array_merge( array( 'id' => 'anthropic-1', 'driver' => 'anthropic', 'label' => 'Claude', 'purposes' => array( 'check' ), 'settings' => array( 'api_key' => self::KEY, 'model' => 'claude-opus-5-5' ), 'limit_calls' => 10 ), $over ) );
	}

	public function test_quota_views(): void {
		$v = ConnectionsPage::quota_view( new Quota( Quota::UNLIMITED ) );
		$this->assertSame( array( 'unlimited', 'unlimited', null ), array( $v['kind'], $v['text'], $v['percent'] ) );
		$this->assertSame( 'free', ConnectionsPage::quota_view( new Quota( Quota::FREE ) )['text'] );

		$own = ConnectionsPage::quota_view( new Quota( Quota::UNKNOWN, 12.0, null, 'calls', 'own' ) );
		$this->assertStringContainsString( 'not queryable', $own['text'] );
		$this->assertStringContainsString( '12', $own['text'] );

		$calls = ConnectionsPage::quota_view( new Quota( Quota::PERCENT, 12.0, 50.0, 'calls', 'own' ) );
		$this->assertSame( 24.0, $calls['percent'] );
		$this->assertStringContainsString( '12 of 50', $calls['text'] );

		$credits = ConnectionsPage::quota_view( new Quota( Quota::PERCENT, 1210.0, 3000.0, 'credits', 'provider' ) );
		$this->assertSame( 40.3, $credits['percent'] );
		$this->assertStringContainsString( '1,210 of 3,000 credits used', $credits['text'] );

		$tokens = ConnectionsPage::quota_view( new Quota( Quota::PERCENT, 120000.0, 200000.0, 'tokens', 'own' ) );
		$this->assertStringContainsString( '120,000 of 200,000 tokens used', $tokens['text'] );
		$this->assertStringContainsString( 'own counter', $tokens['text'] );

		$c   = $this->claude( array( 'limit_calls' => null, 'limit_amount' => array( 'amount' => 5.0, 'currency' => 'EUR', 'rate' => 0.92, 'date' => '2026-12-20' ) ) );
		$usd = ConnectionsPage::quota_view( new Quota( Quota::PERCENT, 3.0, $c->limit_usd(), 'usd', 'own' ), $c );
		$this->assertStringContainsString( '55 %', $usd['text'] );
		$this->assertStringContainsString( "5,00\u{a0}€", $usd['text'] );
		$this->assertSame( 'full', ConnectionsPage::quota_view( new Quota( Quota::PERCENT, 7.0, 5.0, 'usd' ) )['kind'] );
		$this->assertSame( 100.0, ConnectionsPage::quota_view( new Quota( Quota::PERCENT, 7.0, 5.0, 'usd' ) )['percent'], 'bar is capped' );
	}

	public function test_standing_prefers_provider_figure_then_own_counter(): void {
		$c = $this->claude();
		Usage::record( $c );
		$this->assertStringContainsString( '1 of 10', ConnectionsPage::standing( $c, null )['text'] );

		$provider = new Status( Status::OK, true, true, null, null, new Quota( Quota::PERCENT, 63.0, 100.0, 'credits', 'provider' ) );
		$this->assertStringContainsString( '63 %', ConnectionsPage::standing( $c, $provider )['text'] );

		$tavily_free = new Status( Status::OK, true, true, null, null, new Quota( Quota::FREE, null, null, 'credits', 'provider' ) );
		$this->assertSame( 'free', ConnectionsPage::standing( $c, $tavily_free )['text'] );

		$ollama = new Connection( 'ollama-1', 'ollama', 'O', true );
		$this->assertSame( 'unlimited', ConnectionsPage::standing( $ollama, null )['text'] );
		$this->assertSame( 'missing', ConnectionsPage::standing( $this->claude( array( 'limit_calls' => null ) ), null )['kind'] );
	}

	public function test_row_data(): void {
		$off = ConnectionsPage::row_data( $this->claude( array( 'enabled' => false ) ), null );
		$this->assertSame( 'off', $off['state'] );

		$none = ConnectionsPage::row_data( $this->claude( array( 'limit_calls' => null ) ), null );
		$this->assertStringContainsString( 'Limit missing', $none['blocked'] );
		$this->assertSame( 'unchecked', $none['state'] );

		$err = new Status( Status::ERROR, true, false, 'Acme', 'm', null, 'Key rejected (401).', 1800000000, 120, 1800000000 );
		$row = ConnectionsPage::row_data( $this->claude( array( 'limit_adopted' => true ) ), $err );
		$this->assertSame( '✕', $row['symbol'] );
		$this->assertSame( 'Acme · m · 120 ms', $row['detail'] );
		$this->assertStringContainsString( 'Key rejected (401).', $row['error'] );
		$this->assertStringContainsString( 'taken over', $row['adopted'] );
	}

	public function test_apply_post_keeps_and_replaces_keys_and_confirms_the_adopted_limit(): void {
		$c = $this->claude( array( 'limit_adopted' => true ) );

		$kept = ConnectionsPage::apply_post( $c, array( 'label' => 'Neu', 'enabled' => '1', 'f' => array( 'api_key' => '', 'model' => 'claude-sonnet-5-5', 'effort' => '', 'workspace_id' => '' ), 'limit_calls' => '25' ) );
		$this->assertSame( self::KEY, $kept->get( 'api_key' ) );
		$this->assertSame( 'claude-sonnet-5-5', $kept->get( 'model' ) );
		$this->assertSame( 'Neu', $kept->label );
		$this->assertSame( 25, $kept->limit_calls );
		$this->assertFalse( $kept->limit_adopted );
		$this->assertTrue( $kept->enabled );

		$new = ConnectionsPage::apply_post( $kept, array( 'enabled' => '1', 'f' => array( 'api_key' => ' sk-ant-new-key ' ) ) );
		$this->assertSame( 'sk-ant-new-key', $new->get( 'api_key' ) );

		$cleared = ConnectionsPage::apply_post( $kept, array( 'f' => array( 'api_key' => '' ), 'clear' => array( 'api_key' => '1' ) ) );
		$this->assertSame( '', $cleared->get( 'api_key' ) );
		$this->assertFalse( $cleared->enabled, 'unchecked box switches it off' );
		$this->assertNull( $cleared->limit_calls );
	}

	public function test_apply_post_amount_limit_keeps_its_rate_when_unchanged(): void {
		$base = $this->claude( array( 'limit_calls' => null ) );
		$one  = ConnectionsPage::apply_post( $base, array( 'limit_amount' => '5,50', 'limit_currency' => 'EUR' ) );
		$this->assertSame( 5.5, $one->limit_amount['amount'] );
		$this->assertSame( 'EUR', $one->limit_amount['currency'] );
		$this->assertGreaterThan( 0, $one->limit_usd() );

		$old = $one->with( array( 'limit_amount' => array( 'amount' => 5.5, 'currency' => 'EUR', 'rate' => 0.5, 'date' => '2026-01-01' ) ) );
		$same = ConnectionsPage::apply_post( $old, array( 'limit_amount' => '5.5', 'limit_currency' => 'EUR' ) );
		$this->assertSame( 0.5, $same->limit_amount['rate'], 'saving other fields does not change the rate' );
		$other = ConnectionsPage::apply_post( $old, array( 'limit_amount' => '6', 'limit_currency' => 'EUR' ) );
		$this->assertNotSame( 0.5, $other->limit_amount['rate'] );
		$none = ConnectionsPage::apply_post( $old, array( 'limit_amount' => '' ) );
		$this->assertNull( $none->limit_amount );

		$tokens = ConnectionsPage::apply_post( $base, array( 'limit_amount' => '150000', 'limit_unit' => 'tokens' ) );
		$this->assertSame( 'tokens', $tokens->limit_unit() );
		$this->assertSame( 150000.0, $tokens->limit_value() );
		$this->assertNull( $tokens->limit_usd() );

		$credits = ConnectionsPage::apply_post( $base, array( 'limit_amount' => '2500', 'limit_unit' => 'credits' ) );
		$this->assertSame( 'credits', $credits->limit_unit() );
		$this->assertSame( 2500.0, $credits->limit_value() );

		$back_to_usd = ConnectionsPage::apply_post( $credits, array( 'limit_amount' => '5,50', 'limit_currency' => 'EUR', 'limit_unit' => 'usd' ) );
		$this->assertSame( 'usd', $back_to_usd->limit_unit() );
		$this->assertGreaterThan( 0, $back_to_usd->limit_usd() );
		$bad = ConnectionsPage::apply_post( $old, array( 'limit_amount' => '3', 'limit_currency' => 'XXX' ) );
		$this->assertContains( $bad->limit_amount['currency'], \Factchecker\Connections\Currency::supported() );
	}

	public function test_apply_post_validates_select_and_url_fields(): void {
		$c = new Connection( 'openai_compatible-1', 'openai_compatible', 'LM', true );
		$r = ConnectionsPage::apply_post( $c, array( 'enabled' => '1', 'f' => array( 'base_url' => 'javascript:alert(1)', 'free' => 'maybe', 'model' => 'm' ) ) );
		$this->assertSame( '', $r->get( 'base_url' ) );
		$this->assertSame( '0', $r->get( 'free', '0' ) );
		$ok = ConnectionsPage::apply_post( $c, array( 'f' => array( 'base_url' => 'http://lm:1234/v1', 'free' => '1' ) ) );
		$this->assertSame( '1', $ok->get( 'free' ) );
		$this->assertSame( 'http://lm:1234/v1', $ok->get( 'base_url' ) );
	}

	public function test_new_connection(): void {
		$ai = ConnectionsPage::new_connection( 'ollama', '' );
		$this->assertSame( 'Ollama (local)', $ai->label );
		$this->assertContains( 'check', $ai->purposes );
		$this->assertNull( ConnectionsPage::new_connection( 'nope' ) );
		$this->assertSame( 'Mein Claude', ConnectionsPage::new_connection( 'anthropic', ' Mein Claude ' )->label );
	}

	public function test_page_has_tabs_status_in_titles_and_never_prints_a_key(): void {
		Repository::save( $this->claude() );
		Repository::save( new Connection( '', 'ollama', 'Lokal', true, array( 'check' ), array( 'model' => 'm' ) ) );
		Registry::set_active( 'anthropic-1' );
		StatusStore::put( 'anthropic-1', new Status( Status::ERROR, true, false, null, null, null, 'Key rejected (401). ' . self::KEY, time(), 50, time() ) );

		$_GET['section'] = 'ai';
		ob_start();
		ConnectionsPage::render();
		$html = (string) ob_get_clean();
		unset( $_GET['section'] );

		$this->assertStringNotContainsString( self::KEY, $html );
		$this->assertStringNotContainsString( 'fc-conn-table', $html, 'the overview table has its own section' );
		$this->assertStringNotContainsString( 'supersecret', $html );
		$this->assertStringContainsString( 'role="tablist"', $html );
		$this->assertSame( 2, substr_count( $html, 'role="tab"' ) );
		$this->assertSame( 2, substr_count( $html, 'role="tabpanel"' ) );
		$this->assertStringContainsString( '✓ in use', $html, 'active connection is marked in the tab title' );
		$this->assertStringContainsString( 'fc-state-error', $html );
		$this->assertStringContainsString( 'Error', $html );
		$this->assertStringContainsString( 'type="password"', $html );
		$this->assertStringContainsString( 'value=""', $html );
		$this->assertStringContainsString( 'saved – leave empty to keep it', $html );
		$this->assertStringContainsString( 'unlimited', $html, 'Ollama shows unlimited' );
	}

	public function test_image_size_select_lists_all_presets_without_a_request(): void {
		require_once __DIR__ . '/Support/HttpStubs.php';
		$GLOBALS['fc_http_queue'] = array();
		$GLOBALS['fc_http_log']   = array();
		Fal::register();
		Repository::save( new Connection( '', 'fal', 'fal.ai', true, array( 'image' ), array( 'key' => 'fal-key', 'size' => 'square_hd' ), 5 ) );

		$html = $this->page( array( 'section' => 'image' ) );

		$this->assertSame( array(), $GLOBALS['fc_http_log'], 'rendering the page makes no request' );
		$this->assertSame( 1, preg_match( '#<select id="fc-fal-1-size" name="f\[size\]">(.*?)</select>#s', $html, $m ), 'the size dropdown is rendered' );
		$this->assertSame( 3, substr_count( $m[1], '<option' ) );
		foreach ( array( 'landscape_16_9' => '1024 × 576', 'landscape_4_3' => '1024 × 768', 'square_hd' => '1024 × 1024' ) as $value => $label ) {
			$this->assertStringContainsString( '<option value="' . $value . '"', $m[1] );
			$this->assertStringContainsString( $label, $m[1] );
		}
		$this->assertMatchesRegularExpression( '#<option value="square_hd"\s+selected="selected">#', $m[1], 'the saved size is selected' );
	}

	public function test_image_size_select_defaults_to_landscape_16_9_and_keeps_only_known_presets(): void {
		require_once __DIR__ . '/Support/HttpStubs.php';
		$GLOBALS['fc_http_queue'] = array();
		$GLOBALS['fc_http_log']   = array();
		Fal::register();
		$c = Repository::save( new Connection( '', 'fal', 'fal.ai', true, array( 'image' ), array( 'key' => 'fal-key' ), 5 ) );

		$html = $this->page( array( 'section' => 'image' ) );

		$this->assertSame( array(), $GLOBALS['fc_http_log'], 'rendering the page makes no request' );
		$this->assertSame( 1, preg_match( '#<select id="fc-fal-1-size" name="f\[size\]">(.*?)</select>#s', $html, $m ), 'the size dropdown is rendered' );
		$this->assertSame( 3, substr_count( $m[1], '<option' ), 'the dropdown offers the three presets' );
		$this->assertMatchesRegularExpression( '#<option value="landscape_16_9"\s+selected="selected">#', $m[1], 'without a saved size the default is selected' );

		$saved = ConnectionsPage::apply_post( $c, array( 'enabled' => '1', 'f' => array( 'size' => 'square_hd' ), 'limit_calls' => '5' ) );
		$this->assertSame( 'square_hd', $saved->get( 'size' ), 'a known preset is stored' );
		$unknown = ConnectionsPage::apply_post( $saved, array( 'enabled' => '1', 'f' => array( 'size' => 'huge' ), 'limit_calls' => '5' ) );
		$this->assertSame( 'landscape_16_9', $unknown->get( 'size' ), 'a value outside the presets falls back to the default' );
	}

	private function page( array $get ): string {
		$_GET = $get;
		ob_start();
		ConnectionsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		return $html;
	}

	public function test_cost_rows_use_the_unit_of_the_provider_and_sum_each_period(): void {
		$ai  = $this->claude( array( 'limit_amount' => array( 'amount' => 100000.0, 'unit' => 'tokens' ) ) );
		$fal = new Connection( 'fal-1', 'fal', 'fal.ai', true, array( 'image' ), array( 'key' => 'fal-key' ), null, array( 'amount' => 5.0, 'currency' => 'USD', 'rate' => 1.0 ) );
		$groups = ConnectionsPage::cost_rows(
			array( $ai, $fal ),
			array(
				1  => array(
					$ai->id   => array( 'tokens' => 120, 'usd' => 0.02 ),
					$fal->id  => array( 'usd' => 1.5 ),
				),
				7  => array(
					$ai->id   => array( 'tokens' => 900, 'usd' => 0.1 ),
					$fal->id  => array( 'usd' => 3.0 ),
				),
				30 => array(
					$ai->id   => array( 'tokens' => 4000, 'usd' => 0.4 ),
					$fal->id  => array( 'usd' => 9.0 ),
				),
			),
			array( 'anthropic' => \Factchecker\AI\Anthropic::class, 'fal' => Fal::class )
		);

		$this->assertCount( 1, $groups['ai'] );
		$this->assertCount( 1, $groups['other'] );
		$this->assertSame( 'tokens', $groups['ai'][0]['unit'] );
		$this->assertSame( 120.0, $groups['ai'][0]['today'] );
		$this->assertSame( 900.0, $groups['ai'][0]['week'] );
		$this->assertSame( 4000.0, $groups['ai'][0]['month'] );
		$this->assertSame( 100000.0, $groups['ai'][0]['limit'] );
		$this->assertEqualsWithDelta( 0.4, $groups['ai'][0]['usd_month'], 1e-9 );
		$this->assertSame( 'usd', $groups['other'][0]['unit'] );
		$this->assertEqualsWithDelta( 1.5, $groups['other'][0]['today'], 1e-9 );
		$this->assertEqualsWithDelta( 5.0, $groups['other'][0]['limit'], 1e-9 );
	}

	public function test_costs_page_shows_the_sums_of_the_own_counter(): void {
		$this->assertSame( 'factchecker-costs', ConnectionsPage::COSTS_SLUG );
		Repository::save( $this->claude( array( 'limit_amount' => array( 'amount' => 100000.0, 'unit' => 'tokens' ) ) ) );
		Usage::record( $this->claude(), 0.02, 120 );

		ob_start();
		ConnectionsPage::render_costs();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Costs', $html );
		$this->assertStringContainsString( 'AI providers', $html );
		$this->assertStringContainsString( 'fc-costs', $html );
		$this->assertStringContainsString( 'Tokens', $html );
		$this->assertStringContainsString( '120', $html );
		$this->assertStringContainsString( '100,000', $html );
		$this->assertStringContainsString( 'Cost today (USD)', $html );
	}

	public function test_costs_show_usd_primary_with_currency_extra_and_mark_missing_limit(): void {
		$money = $this->claude( array( 'limit_calls' => null, 'limit_amount' => array( 'amount' => 5.0, 'currency' => 'EUR', 'rate' => 0.92, 'date' => '2026-12-20' ) ) );
		$none  = $this->claude( array( 'id' => 'anthropic-2', 'limit_calls' => null ) );
		Repository::save( $money );
		Repository::save( $none );
		Usage::record( $money, 1.5, 0 );
		Usage::record( $none, 0.02, 120 );

		ob_start();
		ConnectionsPage::render_costs();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'USD', $html, 'the unit of the provider is USD' );
		$this->assertStringContainsString( 'fc-cost-converted', $html, 'the site currency is an extra' );
		$this->assertStringContainsString( 'fc-cost-none', $html, 'a missing limit is marked' );
		$this->assertStringContainsString( 'no limit set', $html, 'the footnote explains the dash' );
	}

	public function test_overview_is_its_own_section_with_check_all(): void {
		Repository::save( $this->claude() );
		$html = $this->page( array() );
		$this->assertStringContainsString( 'fc-conn-table', $html );
		$this->assertStringContainsString( 'id="fc-check-all"', $html );
		$this->assertStringContainsString( 'External services', $html );
		$this->assertStringNotContainsString( 'role="tabpanel"', $html, 'no connection form beside the overview' );
		$this->assertStringNotContainsString( 'fc-currency-code', $html );
	}

	public function test_section_navigation_has_one_tab_per_service_group_and_works_as_plain_links(): void {
		$html = $this->page( array() );
		foreach ( array( 'Overview', 'AI providers', 'Image services', 'News search', 'Page text', 'Currency' ) as $title ) {
			$this->assertMatchesRegularExpression( '#<a class="nav-tab[^"]*" href="[^"]*section=[a-z]+"[^>]*>' . preg_quote( $title, '#' ) . '</a>#', $html, $title );
		}
		$this->assertSame( 1, substr_count( $html, 'nav-tab nav-tab-active' ) );
	}

	public function test_direct_search_and_fetch_connections_are_named_as_replacement(): void {
		\Factchecker\Fetch\Providers::register();
		foreach ( array( 'search', 'fetch' ) as $section ) {
			$this->assertStringContainsString( 'are the replacement', $this->page( array( 'section' => $section ) ), $section );
		}
		$this->assertStringNotContainsString( 'are the replacement', $this->page( array( 'section' => 'ai' ) ) );
	}

	public function test_currency_and_group_sections_show_only_their_own_content(): void {
		Repository::save( $this->claude() );
		$currency = $this->page( array( 'section' => 'currency' ) );
		$this->assertStringContainsString( 'fc-currency-code', $currency );
		$this->assertStringNotContainsString( 'fc-conn-table', $currency );
		$this->assertStringNotContainsString( 'role="tabpanel"', $currency );
		$ai = $this->page( array( 'section' => 'ai' ) );
		$this->assertStringContainsString( 'role="tabpanel"', $ai );
		$this->assertStringNotContainsString( 'fc-currency-code', $ai );
	}

	public function test_old_tab_address_opens_the_section_of_that_connection(): void {
		Repository::save( $this->claude() );
		$this->assertSame( 'ai', ConnectionsPage::section_of_tab( 'anthropic-1', Repository::all() ) );
		$this->assertSame( 'overview', ConnectionsPage::section_of_tab( 'gone', Repository::all() ) );
		$html = $this->page( array( 'tab' => 'anthropic-1' ) );
		$this->assertStringContainsString( 'role="tabpanel"', $html );
		$this->assertStringNotContainsString( 'fc-conn-table', $html );
		$this->assertStringNotContainsString( 'fc-currency-code', $this->page( array( 'section' => 'bogus' ) ), 'unknown section falls back to the overview' );
	}

	public function test_old_page_slug_is_known(): void {
		$this->assertSame( 'factchecker-ai', ConnectionsPage::OLD_SLUG );
		$this->assertSame( 'factchecker-connections', ConnectionsPage::SLUG );
	}
}
