<?php

namespace Factchecker\Tests;

use Factchecker\AI\Provider;
use Factchecker\Check\ClaimStatus;
use LogicException;
use PHPUnit\Framework\TestCase;

final class ClaimStatusMockProvider implements Provider {

	public int $calls = 0;

	public static function id(): string {
		return 'mock';
	}

	public static function label(): string {
		return 'Mock';
	}

	public static function fields(): array {
		return array();
	}

	public function complete( string $system, string $user, array $schema ): array {
		++$this->calls;
		throw new LogicException( 'ClaimStatus must not call an AI provider.' );
	}

	public function test(): string {
		return 'ok';
	}
}

final class ClaimStatusTest extends TestCase {

	private static function evidence( int $source, string $stance, string $quote = 'Belegzitat' ): array {
		return array( 'source_id' => $source, 'stance' => $stance, 'quote' => $quote );
	}

	private static function claim( array $evidence, string $kind = 'tatsache' ): array {
		return array( 'kind' => $kind, 'evidence' => $evidence );
	}

	public function test_rule_1_evidence_without_quote_does_not_count(): void {
		$this->assertSame(
			array( 'status' => ClaimStatus::UNVERIFIABLE, 'rule' => 'no_evidence', 'flags' => array(), 'independent' => 0 ),
			ClaimStatus::status( self::claim( array() ), array(), array() )
		);
		$this->assertSame(
			array( 'status' => ClaimStatus::UNVERIFIABLE, 'rule' => 'no_quote', 'flags' => array(), 'independent' => 0 ),
			ClaimStatus::status( self::claim( array( self::evidence( 1, 'stuetzt', '   ' ) ) ), array(), array() )
		);
		$this->assertSame(
			array( 'status' => ClaimStatus::PARTIAL, 'rule' => 'single', 'flags' => array( 'missing_quote' ), 'independent' => 1 ),
			ClaimStatus::status( self::claim( array( self::evidence( 1, 'stuetzt' ), self::evidence( 2, 'stuetzt', '' ) ) ), array(), array() )
		);
	}

	public function test_rule_2_only_facts_are_checkable(): void {
		foreach ( array( 'meinung', 'prognose', 'zitat' ) as $kind ) {
			$this->assertSame(
				array( 'status' => ClaimStatus::UNVERIFIABLE, 'rule' => 'not_a_fact', 'flags' => array(), 'independent' => 0 ),
				ClaimStatus::status( self::claim( array( self::evidence( 1, 'stuetzt' ) ), $kind ), array(), array( 1 => true ) )
			);
		}
	}

	public function test_rule_3_one_anchor_with_full_text_covers(): void {
		$this->assertSame(
			array( 'status' => ClaimStatus::COVERED, 'rule' => 'anchor', 'flags' => array(), 'independent' => 1 ),
			ClaimStatus::status( self::claim( array( self::evidence( 1, 'stuetzt' ) ) ), array(), array( 1 => true ) )
		);
	}

	public function test_rule_4_disagreeing_sources_are_conflicting(): void {
		$this->assertSame(
			array( 'status' => ClaimStatus::CONFLICTING, 'rule' => 'anchor_conflict', 'flags' => array(), 'independent' => 1 ),
			ClaimStatus::status(
				self::claim( array( self::evidence( 1, 'stuetzt' ), self::evidence( 2, 'widerspricht' ) ) ),
				array(),
				array( 1 => true, 2 => true )
			)
		);
		$this->assertSame(
			array( 'status' => ClaimStatus::CONFLICTING, 'rule' => 'anchor_contradicted', 'flags' => array(), 'independent' => 1 ),
			ClaimStatus::status(
				self::claim( array( self::evidence( 1, 'stuetzt' ), self::evidence( 2, 'widerspricht' ) ) ),
				array(),
				array( 1 => true )
			)
		);
	}

	public function test_rule_5_full_text_contradiction_contradicts(): void {
		$this->assertSame(
			array( 'status' => ClaimStatus::CONTRADICTED, 'rule' => 'contradicted', 'flags' => array(), 'independent' => 0 ),
			ClaimStatus::status( self::claim( array( self::evidence( 2, 'widerspricht' ) ) ), array(), array() )
		);
		$this->assertSame(
			array( 'status' => ClaimStatus::CONTRADICTED, 'rule' => 'contradicted', 'flags' => array( 'contradicted_by_anchor' ), 'independent' => 0 ),
			ClaimStatus::status( self::claim( array( self::evidence( 2, 'widerspricht' ) ) ), array(), array( 2 => true ) )
		);
	}

	public function test_rule_6_two_independent_full_sources_cover(): void {
		$this->assertSame(
			array( 'status' => ClaimStatus::COVERED, 'rule' => 'independent', 'flags' => array(), 'independent' => 2 ),
			ClaimStatus::status(
				self::claim( array( self::evidence( 1, 'stuetzt' ), self::evidence( 2, 'stuetzt' ) ) ),
				array( 1 => 1, 2 => 2 ),
				array()
			)
		);
	}

	public function test_rule_7_one_full_source_or_one_cluster_is_partial(): void {
		$this->assertSame(
			array( 'status' => ClaimStatus::PARTIAL, 'rule' => 'single', 'flags' => array(), 'independent' => 1 ),
			ClaimStatus::status( self::claim( array( self::evidence( 1, 'stuetzt' ) ) ), array(), array() )
		);
		$this->assertSame(
			array( 'status' => ClaimStatus::PARTIAL, 'rule' => 'single', 'flags' => array(), 'independent' => 1 ),
			ClaimStatus::status(
				self::claim( array( self::evidence( 1, 'stuetzt' ), self::evidence( 2, 'stuetzt' ) ) ),
				array( 1 => 7, 2 => 7 ),
				array()
			)
		);
	}

	public function test_rule_8_teaser_only_is_partial(): void {
		$this->assertSame(
			array( 'status' => ClaimStatus::PARTIAL, 'rule' => 'teaser', 'flags' => array( 'teaser_basis' ), 'independent' => 1 ),
			ClaimStatus::status( self::claim( array( self::evidence( 1, 'stuetzt' ) ) ), array(), array(), array( 1 => true ) )
		);
	}

	public function test_rule_9_otherwise_is_not_verifiable(): void {
		foreach ( array( 'neutral', 'unklar' ) as $stance ) {
			$this->assertSame(
				array( 'status' => ClaimStatus::UNVERIFIABLE, 'rule' => 'no_evidence', 'flags' => array(), 'independent' => 0 ),
				ClaimStatus::status( self::claim( array( self::evidence( 1, $stance ) ) ), array(), array( 1 => true ) )
			);
		}
	}

	public function test_status_rules_do_not_call_an_ai_provider(): void {
		$provider = new ClaimStatusMockProvider();
		$result   = ClaimStatus::status( self::claim( array( self::evidence( 1, 'stuetzt' ) ) ), array(), array( 1 => true ) );
		$this->assertSame( ClaimStatus::COVERED, $result['status'] );
		$this->assertSame( 0, $provider->calls );
	}

	public function test_every_status_has_a_label(): void {
		$this->assertSame( ClaimStatus::KEYS, array_keys( ClaimStatus::labels() ) );
		$this->assertSame( 'Covered', ClaimStatus::label( ClaimStatus::COVERED ) );
		$this->assertSame( 'unknown', ClaimStatus::label( 'unknown' ) );
	}
}
