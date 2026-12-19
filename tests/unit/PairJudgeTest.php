<?php

namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\AI\Provider;
use Factchecker\Grouping\PairJudge;
use PHPUnit\Framework\TestCase;

final class FakeJudge implements Provider {
	/** @var array<int,mixed> */
	public array $answers;
	public int $calls = 0;
	public function __construct( array $answers ) {
		$this->answers = $answers;
	}
	public static function id(): string {
		return 'fake';
	}
	public static function label(): string {
		return 'Fake';
	}
	public static function fields(): array {
		return array();
	}
	public function complete( string $system, string $user, array $schema ): array {
		++$this->calls;
		$answer = array_shift( $this->answers );
		if ( $answer instanceof AiException ) {
			throw $answer;
		}
		return array( 'gleich' => $answer );
	}
	public function test(): string {
		return 'ok';
	}
}

final class PairJudgeTest extends TestCase {

	private const NOW = 1800000000;

	private static function article( string $id, string $title, string $host, string $text = '', int $minutes_ago = 10 ): array {
		$t = self::NOW - $minutes_ago * 60;
		return array( 'id' => $id, 'title' => $title, 'text' => '' === $text ? $title . '.' : $text, 'publisher' => $host, 'published_at' => $t, 'first_seen_at' => $t );
	}

	private static function store(): array {
		$huang = self::article( 'a', 'Nvidia-Chef Huang legt alle Ämter zurück', 'orf.at', 'Jensen Huang legt alle Ämter bei Nvidia zurück.' );
		$why   = self::article( 'b', 'Spionage und Affären: Warum Nvidias CEO Jensen Huang zurückgetreten ist', 'derstandard.at', 'Der Nvidia-Chef ist nach der Spionageaffäre zurückgetreten.' );
		$other = self::article( 'c', 'Wetter: Schnee in Tirol', 'krone.at' );
		$same  = array_merge( $huang, array( 'id' => 'd' ) );
		return array( $huang, $why, $other, $same );
	}

	public function test_pending_pairs_are_borderline_cross_publisher_and_undecided(): void {
		$keys = array_map( static fn( $p ) => $p[0]['id'] . '|' . $p[1]['id'], PairJudge::pending_pairs( self::store(), array(), self::NOW ) );
		$this->assertSame( array( 'a|b', 'b|d' ), $keys );
		$this->assertSame( array(), PairJudge::pending_pairs( self::store(), array( 'a|b' => true, 'b|d' => false ), self::NOW ) );
	}

	public function test_only_consistent_yes_counts_and_unclear_answers_are_skipped(): void {
		$pairs = PairJudge::pending_pairs( self::store(), array(), self::NOW );
		$fake  = new FakeJudge( array( true, false, 'ja', 'JA' ) );
		$this->assertSame( array( 'a|b' => false, 'b|d' => true ), PairJudge::judge( $fake, $pairs )['decisions'] );
		$fake = new FakeJudge( array( true, 'vielleicht', true, true ) );
		$this->assertSame( array( 'b|d' => true ), PairJudge::judge( $fake, $pairs )['decisions'] );
	}

	public function test_unreachable_model_stops_the_run(): void {
		$pairs  = PairJudge::pending_pairs( self::store(), array(), self::NOW );
		$fake   = new FakeJudge( array( new AiException( 'Verbindung abgelehnt' ) ) );
		$result = PairJudge::judge( $fake, $pairs );
		$this->assertSame( array(), $result['decisions'] );
		$this->assertSame( 'Verbindung abgelehnt', $result['error'] );
		$this->assertSame( 1, $fake->calls );
	}

	public function test_pair_limit_and_time_budget(): void {
		$pairs = PairJudge::pending_pairs( self::store(), array(), self::NOW );
		$fake  = new FakeJudge( array( true, true, true, true ) );
		$this->assertCount( 1, PairJudge::judge( $fake, $pairs, 1 )['decisions'] );
		$t     = 0;
		$clock = static function () use ( &$t ): float {
			$t += 100;
			return $t;
		};
		$fake  = new FakeJudge( array( true, true, true, true ) );
		$this->assertCount( 1, PairJudge::judge( $fake, $pairs, 40, 150, $clock )['decisions'] );
	}
}
