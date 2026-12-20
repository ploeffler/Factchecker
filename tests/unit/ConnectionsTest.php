<?php

namespace Factchecker\Tests;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Currency;
use Factchecker\Connections\Driver;
use Factchecker\Connections\Gate;
use Factchecker\Connections\LimitException;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Repository;
use Factchecker\Connections\Secrets;
use Factchecker\Connections\Status;
use Factchecker\Connections\StatusStore;
use Factchecker\Connections\Usage;
use PHPUnit\Framework\TestCase;

final class FakePaidDriver implements Driver {
	public static function id(): string {
		return 'fakepaid';
	}
	public static function type(): string {
		return 'ai';
	}
	public static function label(): string {
		return 'Fake paid';
	}
	public static function fields(): array {
		return array( 'key' => array( 'Key', 'password', '' ), 'model' => array( 'Model', 'text', 'm1' ) );
	}
	public static function paid(): bool {
		return true;
	}
	public static function external_service(): array {
		return array( 'name' => 'Fake', 'purpose' => '', 'data' => '', 'terms_url' => '', 'privacy_url' => '' );
	}
	public static function legacy(): ?Connection {
		return new Connection( 'fakepaid-1', 'fakepaid', 'Alt', true, array( 'check' ), array( 'key' => 'sk-legacy-123456' ), Repository::adopted_call_limit(), null, 1, true );
	}
	public function status( Connection $c ): Status {
		return new Status( Status::OK );
	}
}

final class FakeFreeDriver implements Driver {
	public static function id(): string {
		return 'fakefree';
	}
	public static function type(): string {
		return 'ai';
	}
	public static function label(): string {
		return 'Fake free';
	}
	public static function fields(): array {
		return array( 'url' => array( 'URL', 'url', 'http://localhost' ) );
	}
	public static function paid(): bool {
		return false;
	}
	public static function external_service(): array {
		return array( 'name' => '', 'purpose' => '', 'data' => '', 'terms_url' => '', 'privacy_url' => '' );
	}
	public static function legacy(): ?Connection {
		return null;
	}
	public function status( Connection $c ): Status {
		return new Status( Status::OK, true, null, null, null, new Quota( Quota::UNLIMITED ) );
	}
}

final class ConnectionsTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		add_filter(
			'factchecker_connection_drivers',
			static function ( array $list ): array {
				$list['fakepaid'] = FakePaidDriver::class;
				$list['fakefree'] = FakeFreeDriver::class;
				return $list;
			}
		);
	}

	private function paid( array $over = array() ): Connection {
		return Connection::from_array( array_merge( array( 'id' => 'fakepaid-1', 'driver' => 'fakepaid', 'label' => 'P', 'purposes' => array( 'check' ), 'settings' => array( 'key' => 'sk-secret-abcdef123' ) ), $over ) );
	}

	public function test_save_load_order_and_ids(): void {
		$a = Repository::save( new Connection( '', 'fakefree', 'A', true, array( 'check' ) ) );
		$b = Repository::save( new Connection( '', 'fakefree', 'B', true, array( 'check', 'group' ) ) );
		$this->assertSame( 'fakefree-1', $a->id );
		$this->assertSame( 'fakefree-2', $b->id );
		Repository::save( $b->with_order( 0 )->with_order( -1 ) );
		$this->assertSame( array( 'fakefree-2', 'fakefree-1' ), array_map( static fn( $c ) => $c->id, Repository::all() ) );
		$this->assertSame( array( 'fakefree-2' ), array_map( static fn( $c ) => $c->id, Repository::for_purpose( 'group' ) ) );
		Repository::save( $a->with_enabled( false ) );
		$this->assertCount( 1, Repository::for_purpose( 'check' ), 'inactive connections are left out' );
		Repository::delete( 'fakefree-2' );
		$this->assertNull( Repository::get( 'fakefree-2' ) );
		$this->assertSame( 'A', Repository::get( 'fakefree-1' )->label );
	}

	public function test_gate_codes(): void {
		$this->assertSame( 'inactive', Gate::check( $this->paid( array( 'enabled' => false ) ) ) );
		$this->assertSame( 'no_key', Gate::check( $this->paid( array( 'settings' => array(), 'limit_calls' => 5 ) ) ) );
		$this->assertSame( 'limit_missing', Gate::check( $this->paid() ) );
		$this->assertNull( Gate::check( $this->paid( array( 'limit_calls' => 2 ) ) ) );
		$free = new Connection( 'fakefree-1', 'fakefree', 'F', true, array( 'check' ) );
		$this->assertNull( Gate::check( $free ), 'free services need no limit' );
		$this->assertStringContainsString( 'Limit', Gate::reason_text( 'limit_missing', $this->paid() ) );
	}

	public function test_calls_limit_and_day_change(): void {
		$c = $this->paid( array( 'limit_calls' => 2 ) );
		Usage::record( $c );
		Usage::record( $c );
		$this->assertSame( 'calls_reached', Gate::check( $c ) );
		$data        = get_option( Usage::OPTION );
		$data['day'] = '2000-01-01';
		update_option( Usage::OPTION, $data );
		$this->assertNull( Gate::check( $c ), 'counters reset on a new day' );
		$this->assertSame( 0, Usage::today( $c )['calls'] );
	}

	public function test_amount_limit(): void {
		$c = $this->paid( array( 'limit_amount' => array( 'amount' => 4.6, 'currency' => 'EUR', 'rate' => 0.92 ) ) );
		$this->assertEqualsWithDelta( 5.0, $c->limit_usd(), 1e-9 );
		$this->assertNull( Gate::check( $c, 1.0 ) );
		Usage::record( $c, 4.5 );
		$this->assertNull( Gate::check( $c, 0.2 ) );
		$this->assertSame( 'amount_reached', Gate::check( $c, 0.6 ) );
		Usage::record( $c, 1.0 );
		$this->assertSame( 'amount_reached', Gate::check( $c, 0.0 ) );
	}

	public function test_unknown_price_with_only_amount_limit_is_blocked(): void {
		$amount = array( 'amount' => 5.0, 'currency' => 'USD', 'rate' => 1.0 );
		$this->assertSame( 'price_unknown', Gate::check( $this->paid( array( 'limit_amount' => $amount ) ), null ) );
		$this->assertNull( Gate::check( $this->paid( array( 'limit_amount' => $amount, 'limit_calls' => 10 ) ), null ) );
	}

	public function test_call_records_success_cost_and_masks_errors(): void {
		$c = $this->paid( array( 'limit_calls' => 5 ) );
		$r = Gate::call( $c, static fn() => 'ok', 0.01, static fn( $res ) => 0.25 );
		$this->assertSame( 'ok', $r );
		$this->assertSame( 1, Usage::today( $c )['calls'] );
		$this->assertEqualsWithDelta( 0.25, Usage::today( $c )['usd'], 1e-9 );
		$this->assertSame( Status::OK, StatusStore::get( 'fakepaid-1' )->state );

		try {
			Gate::call( $c, static function () {
				throw new \RuntimeException( 'HTTP 401 invalid key sk-secret-abcdef123 and Bearer abcdefghijkl' );
			} );
			$this->fail( 'exception expected' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'sk-secret', $e->getMessage(), 'original exception is passed on unchanged' );
		}
		$st = StatusStore::get( 'fakepaid-1' );
		$this->assertSame( Status::ERROR, $st->state );
		$this->assertStringNotContainsString( 'sk-secret', (string) $st->error );
		$this->assertStringNotContainsString( 'abcdefghijkl', (string) $st->error );
		$this->assertNotNull( $st->error_at );
		$this->assertStringNotContainsString( 'sk-secret', serialize( $GLOBALS['factchecker_test_options'] ), 'no key in any stored option' );
		$this->assertSame( 2, Usage::today( $c )['calls'] );
	}

	public function test_closed_gate_throws_without_calling(): void {
		$called = false;
		try {
			Gate::call( $this->paid(), static function () use ( &$called ) {
				$called = true;
			} );
			$this->fail( 'LimitException expected' );
		} catch ( LimitException $e ) {
			$this->assertSame( 'limit_missing', $e->reason_code );
		}
		$this->assertFalse( $called );
	}

	public function test_last_error_survives_a_later_success(): void {
		StatusStore::record_error( 'x', 'HTTP 500' );
		StatusStore::put( 'x', new Status( Status::OK, true, true, null, null, null, null, null, 120, time() ) );
		$s = StatusStore::get( 'x' );
		$this->assertSame( Status::OK, $s->state );
		$this->assertSame( 'HTTP 500', $s->error );
		$this->assertNotNull( StatusStore::fresh( 'x' ) );
		StatusStore::record_meta( 'x', array( 'balance' => 3.5 ) );
		$this->assertSame( 3.5, StatusStore::meta( 'x' )['balance'] );
	}

	public function test_quota_and_status_round_trip(): void {
		$q = new Quota( Quota::PERCENT, 63.0, 100.0, 'usd', 'provider' );
		$this->assertSame( 63.0, $q->percent() );
		$this->assertNull( ( new Quota( Quota::UNLIMITED ) )->percent() );
		$s = new Status( Status::OK, true, true, 'Acme', 'm1', $q, null, null, 80, 1000 );
		$this->assertEquals( $s, Status::from_array( $s->to_array() ) );
	}

	public function test_currency(): void {
		$this->assertSame( 'EUR', Currency::code() );
		$GLOBALS['factchecker_test_locale'] = 'de_CH';
		$this->assertSame( 'CHF', Currency::code() );
		$GLOBALS['factchecker_test_locale'] = 'pl_PL';
		$this->assertSame( 'PLN', Currency::code() );
		$GLOBALS['factchecker_test_locale'] = 'xx';
		$this->assertSame( 'EUR', Currency::code() );
		update_option( Currency::CODE_OPTION, 'usd' );
		$this->assertSame( 'USD', Currency::code() );
		delete_option( Currency::CODE_OPTION );

		$GLOBALS['factchecker_test_locale'] = 'de_DE';
		Currency::set_rate( 'EUR', 0.5 );
		$this->assertSame( 0.5, Currency::rate( 'EUR' ) );
		$this->assertSame( gmdate( 'Y-m-d' ), Currency::rate_date( 'EUR' ) );
		$this->assertSame( "≈ 4,60\u{a0}€", Currency::format_usd( 9.2, 'EUR' ) );
		$this->assertEqualsWithDelta( 9.2, Currency::to_usd( 4.6, 'EUR', 0.5 ), 1e-9 );
		Currency::set_rate( 'EUR', 0 );
		$this->assertSame( Currency::TABLE_DATE, Currency::rate_date( 'EUR' ) );
		$limit = Currency::limit( 5.0, 'EUR' );
		$this->assertSame( 'EUR', $limit['currency'] );
		$this->assertGreaterThan( 0, $limit['rate'] );
		$GLOBALS['factchecker_test_locale'] = 'en_US';
		$this->assertSame( '≈ $1,234.50', Currency::format_usd( 1234.5, 'USD' ) );
	}

	public function test_legacy_is_adopted_once_with_adopted_limit_and_old_options_stay(): void {
		update_option( 'factchecker_ai_fakepaid_key', 'sk-legacy-123456' );
		Repository::migrate_legacy();
		$c = Repository::get( 'fakepaid-1' );
		$this->assertNotNull( $c );
		$this->assertSame( 200, $c->limit_calls );
		$this->assertTrue( $c->limit_adopted );
		$this->assertNull( Gate::check( $c ), 'adopted connection keeps running with its limit' );
		$this->assertSame( 'sk-legacy-123456', get_option( 'factchecker_ai_fakepaid_key' ), 'old options are not deleted' );
		$this->assertContains( 'fakepaid', get_option( Repository::MIGRATED_OPTION ) );

		Repository::save( $c->with_limit_calls( 7 ) );
		Repository::migrate_legacy();
		$this->assertSame( 7, Repository::get( 'fakepaid-1' )->limit_calls, 'second run changes nothing' );
		$this->assertFalse( Repository::get( 'fakepaid-1' )->limit_adopted, 'editing the limit clears the review marker' );
	}

	public function test_adopted_limit_is_filterable(): void {
		add_filter( 'factchecker_adopted_call_limit', static fn() => 50 );
		$this->assertSame( 50, Repository::adopted_call_limit() );
	}

	public function test_secrets_mask(): void {
		$c = $this->paid();
		$t = Secrets::mask( 'x sk-secret-abcdef123 y https://a.example/?api_key=ZZZZZZZZ Authorization: Bearer 12345678abcd', $c );
		$this->assertStringNotContainsString( 'sk-secret', $t );
		$this->assertStringNotContainsString( 'ZZZZZZZZ', $t );
		$this->assertStringNotContainsString( '12345678abcd', $t );
		$this->assertStringContainsString( '***', $t );
	}

	public function test_connection_value_object(): void {
		$c = $this->paid( array( 'limit_calls' => 3 ) );
		$this->assertTrue( $c->has_limit() );
		$this->assertSame( 'm1', $c->get( 'model', 'm1' ) );
		$d = $c->with_enabled( false );
		$this->assertTrue( $c->enabled );
		$this->assertFalse( $d->enabled );
		$this->assertEquals( $c, Connection::from_array( $c->to_array() ) );
		$this->assertFalse( $this->paid()->has_limit() );
	}
}
