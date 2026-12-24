<?php
namespace Factchecker\Tests;

use Factchecker\Breaking\Detector;
use Factchecker\Display\Limits;
use Factchecker\Fetch\Cap;
use PHPUnit\Framework\TestCase;

/**
 * CAP alerts as breaking news and their expiry. Local fixtures only, no HTTP.
 */
final class CapBreakingTest extends TestCase {

	private const NOW = 1800000000;

	private function fixture( string $name ): string {
		return (string) file_get_contents( __DIR__ . '/../fixtures/cap/' . $name );
	}

	private function alert( string $name ): array {
		$alert = Cap::parse( $this->fixture( $name ) );
		$this->assertNotNull( $alert );
		return (array) $alert;
	}

	public function test_severity_levels_come_from_the_source_setting(): void {
		$this->assertSame( array( 'Severe', 'Extreme' ), Cap::levels( 'severe' ) );
		$this->assertSame( array( 'Extreme' ), Cap::levels( 'extreme' ) );
		$this->assertSame( array(), Cap::levels( 'none' ) );
		$this->assertSame( Cap::BREAKING, Cap::levels( 'unknown' ), 'unset falls back to Severe and Extreme' );
		$this->assertSame( Cap::levels( 'severe' ), Cap::levels( '' ), 'a source without the setting keeps the default' );
		$this->assertSame( array( 'severe', 'extreme', 'none' ), array_keys( Cap::level_options() ) );
	}

	public function test_severe_and_extreme_follow_the_source_level(): void {
		$severe  = $this->alert( 'meteoalarm-at-severe.xml' );
		$extreme = $this->alert( 'aemet-es-extreme.xml' );

		$this->assertTrue( Cap::is_breaking( $severe ) );
		$this->assertTrue( Cap::is_breaking( $extreme ) );
		$this->assertFalse( Cap::is_breaking( $severe, Cap::levels( 'extreme' ) ), 'Severe is below an Extreme-only source' );
		$this->assertTrue( Cap::is_breaking( $extreme, Cap::levels( 'extreme' ) ) );
		$this->assertFalse( Cap::is_breaking( $extreme, Cap::levels( 'none' ) ) );
	}

	public function test_moderate_is_never_breaking(): void {
		$this->assertFalse( Cap::is_breaking( $this->alert( 'alertswiss-alert.xml' ) ) );
		$this->assertFalse( Cap::is_breaking( $this->alert( 'alertswiss-alert.xml' ), Cap::levels( 'severe' ) ) );
	}

	public function test_a_cancellation_is_not_breaking_and_ends_at_its_sent_time(): void {
		$alert             = $this->alert( 'alertswiss-alert.xml' );
		$alert['msg_type'] = 'Cancel';
		$alert['sent']     = '2026-12-23T10:00:00+01:00';

		$this->assertFalse( Cap::is_breaking( $alert ) );
		$this->assertSame( (int) strtotime( '2026-12-23T10:00:00+01:00' ), Cap::expires( $alert, self::NOW ) );
	}

	public function test_item_records_breaking_and_expiry(): void {
		$item = (array) Cap::item( $this->alert( 'meteoalarm-at-severe.xml' ), 7, 'https://meteoalarm.example/feed.xml', self::NOW );

		$this->assertSame( 1, $item['alert_breaking'] );
		$this->assertSame( (int) strtotime( '2026-12-23T20:00:00+01:00' ), $item['expires_at'] );
	}

	public function test_item_respects_the_source_level(): void {
		$item = (array) Cap::item( $this->alert( 'meteoalarm-at-severe.xml' ), 7, 'https://meteoalarm.example/feed.xml', self::NOW, Cap::levels( 'extreme' ) );

		$this->assertSame( 0, $item['alert_breaking'] );
	}

	public function test_update_takes_the_new_expiry(): void {
		$item = (array) Cap::item( $this->alert( 'alertswiss-update.xml' ), 7, 'https://alertswiss.example/feed.xml', self::NOW );

		$this->assertSame( 1, $item['alert_breaking'] );
		$this->assertSame( (int) strtotime( '2026-12-24T02:00:00+01:00' ), $item['expires_at'] );
	}

	private function article( array $overrides = array() ): array {
		return $overrides + array(
			'title'          => 'Orangene Windwarnung für Wien',
			'text'           => 'Südwestwind mit Böen bis 90 km/h.',
			'publisher'      => 'warnings@meteoalarm.example',
			'source_id'      => 7,
			'published_at'   => self::NOW - 600,
			'first_seen_at'  => self::NOW - 600,
			'alert_breaking' => 1,
			'expires_at'     => self::NOW + 3600,
		);
	}

	public function test_a_severe_alert_is_breaking_news_on_its_own(): void {
		$this->assertSame( array( 'marked', 1 ), Detector::assess( array( $this->article() ), Detector::settings( array() ), self::NOW ) );
	}

	public function test_an_expired_alert_does_not_make_breaking_news(): void {
		$article                 = $this->article();
		$article['expires_at']   = self::NOW - 1;

		$this->assertSame( array( '', 0 ), Detector::assess( array( $article ), Detector::settings( array() ), self::NOW ) );
	}

	public function test_expired_posts_are_hidden_from_the_front_page(): void {
		$rows = array(
			array(
				'id'      => 1,
				'source'  => 7,
				'section' => 'Chronik',
				'exempt'  => true,
				'expired' => true,
			),
			array(
				'id'      => 2,
				'source'  => 7,
				'section' => 'Chronik',
				'exempt'  => false,
				'expired' => false,
			),
		);

		$this->assertSame( array( 1 ), Limits::hidden( $rows, static fn( int $source ): int => 1, 0 ), 'an expired post is hidden even when exempt' );
	}
}
