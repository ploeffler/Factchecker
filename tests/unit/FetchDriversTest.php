<?php

namespace Factchecker\Tests;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Repository;
use Factchecker\Connections\StatusStore;
use Factchecker\Connections\Usage;
use Factchecker\Fetch\Drivers\Apify;
use Factchecker\Fetch\Drivers\Tavily;
use Factchecker\Fetch\Drivers\Yep;
use Factchecker\Fetch\Providers;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/HttpStubs.php';

final class FetchDriversTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_http_queue'] = array();
		$GLOBALS['fc_http_log']   = array();
		Providers::register();
	}

	private function reply( int $code, $body ): void {
		$GLOBALS['fc_http_queue'][] = array(
			'code'    => $code,
			'headers' => array(),
			'body'    => is_string( $body ) ? $body : json_encode( $body ),
		);
	}

	private function add( string $driver, array $settings, ?int $limit = 5, int $order = 0 ): Connection {
		$purpose = Yep::id() === $driver ? 'search' : 'fetch';
		return Repository::save( new Connection( '', $driver, $driver, true, array( $purpose ), $settings, $limit, null, $order ) );
	}

	private const YEP_ANSWER = array(
		'results'   => array( array( 'url' => 'https://e.org/a-b', 'title' => 'Budget', 'description' => 'Text', 'published_date' => '2026-12-19' ) ),
		'api_cost'  => array( 'cost' => 0.001 ),
		'balance'   => array( 'before' => 14.997, 'after' => 14.996 ),
	);

	public function test_drivers_register_with_expected_types(): void {
		$drivers = Repository::drivers();
		foreach ( array( 'apify', 'tavily', 'yep' ) as $id ) {
			$this->assertArrayHasKey( $id, $drivers );
		}
		$this->assertSame( 'search', Yep::type() );
		$this->assertSame( 'fetch', Apify::type() );
		foreach ( array( Yep::class, Tavily::class, Apify::class ) as $class ) {
			$this->assertTrue( $class::paid() );
			$this->assertNotEmpty( $class::external_service()['terms_url'] );
		}
	}

	public function test_legacy_options_become_connections_with_default_limit(): void {
		update_option( 'factchecker_yep_key', 'yep-key-1' );
		update_option( 'factchecker_tavily_key', 'tav-key-1' );
		update_option( 'factchecker_tavily_per_day', 20 );
		Repository::migrate_legacy();
		$this->assertSame( 50, Repository::get( 'yep-1' )->limit_calls );
		$this->assertSame( 20, Repository::get( 'tavily-1' )->limit_calls );
		$this->assertSame( array( 'search' ), Repository::get( 'yep-1' )->purposes );
		$this->assertNull( Repository::get( 'apify-1' ), 'Apify has no old settings' );
		$this->assertSame( 'yep-key-1', get_option( 'factchecker_yep_key' ), 'old options are kept' );
	}

	public function test_yep_search_counts_cost_and_remembers_balance(): void {
		$c = $this->add( 'yep', array( 'key' => 'yep-secret-key' ), 2 );
		$this->reply( 200, self::YEP_ANSWER );
		$result = Providers::search( 'Budget', array( 'language' => 'de' ) );
		$this->assertSame( 'https://e.org/a-b', $result[0]['url'] );
		$this->assertSame( 1, Usage::today( $c )['calls'] );
		$this->assertEqualsWithDelta( 0.001, Usage::today( $c )['usd'], 1e-9 );
		$this->assertSame( 14.996, StatusStore::meta( $c->id )['balance'] );
		$this->assertStringContainsString( '14.996', ( new Yep() )->status( $c )->account );
		$this->assertSame( 'Bearer yep-secret-key', $GLOBALS['fc_http_log'][0][2]['headers']['Authorization'] );
		$this->assertStringContainsString( '"language":"de"', $GLOBALS['fc_http_log'][0][2]['body'] );
	}

	public function test_no_limit_no_run_and_no_http_call(): void {
		$this->add( 'yep', array( 'key' => 'k' ), null );
		$this->add( 'tavily', array( 'key' => 'k' ), null );
		$this->add( 'apify', array( 'key' => 'k' ), null );
		$this->assertFalse( Providers::available( 'search' ) );
		$this->assertFalse( Providers::available( 'fetch' ) );
		$this->assertNull( Providers::search( 'x' ) );
		$this->assertNull( Providers::extract( 'https://e.org/a-b' ) );
		$this->assertSame( array(), $GLOBALS['fc_http_log'] );
	}

	public function test_daily_limit_stops_calls(): void {
		$this->add( 'yep', array( 'key' => 'k' ), 1 );
		$this->reply( 200, self::YEP_ANSWER );
		$this->assertNotNull( Providers::search( 'x' ) );
		$this->assertFalse( Providers::available( 'search' ) );
		$this->assertNull( Providers::search( 'x' ) );
		$this->assertCount( 1, $GLOBALS['fc_http_log'] );
	}

	public function test_failed_call_returns_null_and_masks_the_key(): void {
		$c = $this->add( 'yep', array( 'key' => 'yep-secret-key' ), 5 );
		$this->reply( 402, array( 'error' => 'no credit for yep-secret-key' ) );
		$this->assertNull( Providers::search( 'x' ) );
		$error = StatusStore::get( $c->id )->error ?? '';
		$this->assertStringContainsString( '402', $error );
		$this->assertStringNotContainsString( 'yep-secret-key', $error );
	}

	public function test_extract_falls_back_to_the_next_connection(): void {
		$this->add( 'tavily', array( 'key' => 'tav' ), 5, 1 );
		$this->add( 'apify', array( 'key' => 'apf' ), 5, 2 );
		$this->reply( 500, 'down' );
		$this->reply( 200, array( array( 'url' => 'https://e.org/a-b', 'text' => " Artikeltext \n" ) ) );
		$this->assertSame( 'Artikeltext', Providers::extract( 'https://e.org/a-b' ) );
		$this->assertStringContainsString( 'api.tavily.com/extract', $GLOBALS['fc_http_log'][0][1] );
		$url = $GLOBALS['fc_http_log'][1][1];
		$this->assertStringContainsString( 'acts/apify~website-content-crawler/run-sync-get-dataset-items', $url );
		$this->assertStringContainsString( 'maxTotalChargeUsd=0.05', $url );
		$this->assertStringContainsString( '"maxCrawlPages":1', $GLOBALS['fc_http_log'][1][2]['body'] );
		$this->assertStringContainsString( '"respectRobotsTxtFile":true', $GLOBALS['fc_http_log'][1][2]['body'] );
	}

	public function test_apify_cost_cap_is_bounded_and_counted(): void {
		$c = $this->add( 'apify', array( 'key' => 'apf', 'cap' => '0,10' ), 5 );
		$this->assertSame( 0.1, Apify::cap( $c ) );
		$this->assertSame( 5.0, Apify::cap( $c->with_settings( array( 'cap' => '99' ) ) ) );
		$this->assertSame( 0.05, Apify::cap( $c->with_settings( array( 'cap' => 'x' ) ) ) );
		$this->reply( 200, array( array( 'markdown' => 'Text' ) ) );
		Providers::extract( 'https://e.org/a-b' );
		$this->assertEqualsWithDelta( 0.1, Usage::today( $c )['usd'], 1e-9, 'the cap is counted as the cost (pessimistic)' );
	}

	public function test_apify_empty_or_failed_run_gives_null(): void {
		$this->add( 'apify', array( 'key' => 'apf' ), 5 );
		$this->reply( 200, array() );
		$this->assertNull( Providers::extract( 'https://e.org/a-b' ) );
		$GLOBALS['fc_http_queue'][] = new \WP_Error( 'timeout', 'cURL error 28' );
		$this->assertNull( Providers::extract( 'https://e.org/a-b' ) );
	}

	public function test_map_uses_tavily_only(): void {
		$this->add( 'apify', array( 'key' => 'apf' ), 5, 1 );
		$this->assertNull( Providers::map( 'https://e.org/' ) );
		$this->add( 'tavily', array( 'key' => 'tav' ), 5, 2 );
		$this->reply( 200, array( 'results' => array( 'https://e.org/a-b', array( 'url' => 'https://e.org/c-d' ) ) ) );
		$this->assertSame( array( 'https://e.org/a-b', 'https://e.org/c-d' ), Providers::map( 'https://e.org/' ) );
	}

	public function test_status_readings(): void {
		$t = Tavily::status_from( array( 'key' => array( 'usage' => 150, 'limit' => 1000 ), 'account' => array( 'current_plan' => 'Researcher', 'plan_usage' => 150, 'plan_limit' => 1000 ) ), 120 );
		$this->assertSame( 15.0, $t->quota->percent() );
		$this->assertSame( 'Researcher', $t->account );

		$account = Tavily::status_from( array( 'key' => array( 'usage' => 1190, 'limit' => 1000 ), 'account' => array( 'plan_usage' => 1210, 'plan_limit' => 1000, 'paygo_limit' => 2000 ) ), 60 );
		$this->assertSame( 3000.0, $account->quota->limit, 'limit is the plan plus the pay-as-you-go budget (Tavily dashboard)' );
		$this->assertSame( 1210.0, $account->quota->used );
		$this->assertEqualsWithDelta( 40.3, $account->quota->percent(), 1e-9 );

		$key_only = Tavily::status_from( array( 'key' => array( 'usage' => 500, 'limit' => 1000 ) ), 60 );
		$this->assertSame( 1000.0, $key_only->quota->limit );
		$this->assertSame( 50.0, $key_only->quota->percent() );
		$a = Apify::status_from( array( 'data' => array( 'current' => array( 'monthlyUsageUsd' => 1.5 ), 'limits' => array( 'maxMonthlyUsageUsd' => 5 ) ) ), array( 'data' => array( 'username' => 'peter' ) ), 80 );
		$this->assertSame( 30.0, $a->quota->percent() );
		$this->assertSame( Quota::UNKNOWN, Apify::status_from( array(), array(), 1 )->quota->kind );
	}

	public function test_status_without_key_is_not_configured_and_makes_no_call(): void {
		$c = new Connection( 'tavily-1', 'tavily', 'T', true, array( 'fetch' ), array() );
		$this->assertSame( 'not_configured', ( new Tavily() )->status( $c )->state );
		$this->assertSame( 'not_configured', ( new Apify() )->status( $c )->state );
		$this->assertSame( array(), $GLOBALS['fc_http_log'] );
	}

	public function test_status_error_is_masked(): void {
		$c = new Connection( 'apify-1', 'apify', 'A', true, array( 'fetch' ), array( 'key' => 'apf-secret-token' ) );
		$this->reply( 401, array( 'error' => array( 'message' => 'bad token apf-secret-token' ) ) );
		$s = ( new Apify() )->status( $c );
		$this->assertSame( 'error', $s->state );
		$this->assertStringNotContainsString( 'apf-secret-token', (string) $s->error );
	}
}
