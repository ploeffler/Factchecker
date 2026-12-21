<?php
namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\AI\Provider;
use Factchecker\Focus\Reassign;
use PHPUnit\Framework\TestCase;

final class FocusReassignTest extends TestCase {
	private function row( int $id, int $time, array $over = array() ): array {
		return $over + array(
			'id'       => $id,
			'time'     => $time,
			'terms'    => array(),
			'queued'   => array(),
			'rejected' => array(),
			'checked'  => array(),
		);
	}

	public function test_pick_skips_assigned_queued_rejected_and_checked_posts(): void {
		$rows   = array(
			$this->row( 1, 100 ),
			$this->row( 2, 100, array( 'terms' => array( 'ukraine' ) ) ),
			$this->row( 3, 100, array( 'queued' => array( 'ukraine' ) ) ),
			$this->row( 4, 100, array( 'rejected' => array( 'ukraine' ) ) ),
			$this->row( 5, 100, array( 'checked' => array( 'ukraine' ) ) ),
			$this->row(
				6,
				100,
				array(
					'terms'    => array( 'wahl' ),
					'rejected' => array( 'wahl' ),
				)
			),
		);
		$picked = Reassign::pick( $rows, 'ukraine', 0, 0, 50 );
		$this->assertSame( array( 6, 1 ), $picked['ids'] );
		$this->assertSame( 2, $picked['total'] );
	}

	public function test_pick_keeps_to_period_and_limit_newest_first(): void {
		$rows   = array( $this->row( 1, 100 ), $this->row( 2, 200 ), $this->row( 3, 300 ), $this->row( 4, 400 ) );
		$picked = Reassign::pick( $rows, 's', 150, 350, 1 );
		$this->assertSame( array( 3 ), $picked['ids'] );
		$this->assertSame( 2, $picked['total'] );
		$this->assertSame( array(), Reassign::pick( $rows, 's', 0, 0, 0 )['ids'] );
		$this->assertSame( array( 4, 3 ), Reassign::pick( $rows, 's', 0, 0, 2 )['ids'] );
	}

	public function test_parse_reads_boolean_and_words_and_rejects_the_rest(): void {
		$this->assertTrue( Reassign::parse( array( 'belongs' => true ) ) );
		$this->assertFalse( Reassign::parse( array( 'belongs' => false ) ) );
		$this->assertTrue( Reassign::parse( array( 'belongs' => 'Ja' ) ) );
		$this->assertFalse( Reassign::parse( array( 'belongs' => 'no' ) ) );
		$this->assertNull( Reassign::parse( array( 'belongs' => 'maybe' ) ) );
		$this->assertNull( Reassign::parse( array() ) );
	}

	public function test_prompt_names_topic_summary_and_keywords(): void {
		$text = Reassign::prompt(
			'Ukraine war',
			'War since 2022',
			array(
				'title'    => 'Truce talks',
				'summary'  => 'Delegations met.',
				'keywords' => array( 'Kyiv', 'Truce' ),
			)
		);
		$this->assertStringContainsString( 'Focus topic: Ukraine war', $text );
		$this->assertStringContainsString( 'War since 2022', $text );
		$this->assertStringContainsString( 'Report: Truce talks', $text );
		$this->assertStringContainsString( 'Keywords: Kyiv, Truce', $text );
		$this->assertStringNotContainsString( 'About the focus topic', Reassign::prompt( 'X', '', array( 'title' => 'T' ) ) );
	}

	public function test_estimate_sums_tokens_and_uses_the_model_price(): void {
		$none = Reassign::estimate( '', array( 300, 600 ) );
		$this->assertSame( 2, $none['posts'] );
		$this->assertNull( $none['usd'] );
		$this->assertSame( 2 * Reassign::OUTPUT_TOKENS, $none['output'] );
		$priced = Reassign::estimate( 'gpt-4o-mini', array( 3000, 3000 ) );
		$this->assertGreaterThan( 0.0, $priced['usd'] );
		$this->assertSame( 0, Reassign::estimate( 'gpt-4o-mini', array() )['posts'] );
	}

	public function test_ask_uses_the_schema_and_returns_the_verdict(): void {
		$fake = new class() implements Provider {
			public array $seen = array();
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
				$this->seen = array( $system, $user, $schema );
				if ( str_contains( $user, 'boom' ) ) {
					throw new AiException( 'down' );
				}
				return array( 'belongs' => str_contains( $user, 'Truce' ) );
			}
			public function test(): string {
				return 'ok';
			}
		};
		$this->assertTrue( Reassign::ask( $fake, 'Ukraine', '', array( 'title' => 'Truce' ) ) );
		$this->assertFalse( Reassign::ask( $fake, 'Ukraine', '', array( 'title' => 'Football' ) ) );
		$this->assertSame( Reassign::SCHEMA, $fake->seen[2] );
		$this->expectException( AiException::class );
		Reassign::ask( $fake, 'Ukraine', '', array( 'title' => 'boom' ) );
	}
}
