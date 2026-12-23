<?php

namespace Factchecker\Tests;

use Factchecker\Check\Review;
use PHPUnit\Framework\TestCase;

/**
 * Stand-in for $wpdb: keeps the two review tables in memory.
 */
final class ReviewFakeWpdb {

	public string $prefix = 'wp_';

	/**
	 * Rows by claim key.
	 *
	 * @var array<string,object>
	 */
	public array $reviews = array();

	/**
	 * Changelog rows.
	 *
	 * @var array<int,object>
	 */
	public array $log = array();

	private array $args = array();

	public function prepare( $query, ...$args ) {
		$this->args = $args;
		return $query;
	}

	public function get_row( $query ) {
		if ( str_contains( (string) $query, 'fc_claim_reviews' ) ) {
			$key = (string) ( $this->args[0] ?? '' );
			return $this->reviews[ $key ] ?? null;
		}
		return null;
	}

	public function update( $table, $row, $where ) {
		if ( str_contains( (string) $table, 'fc_claim_reviews' ) ) {
			$key = (string) ( $where['claim_key'] ?? '' );
			$this->reviews[ $key ] = (object) ( $row + array( 'claim_key' => $key ) );
		}
		return 1;
	}

	public function insert( $table, $row ) {
		if ( str_contains( (string) $table, 'fc_claim_reviews' ) ) {
			$this->reviews[ (string) $row['claim_key'] ] = (object) $row;
		}
		if ( str_contains( (string) $table, 'fc_claim_log' ) ) {
			$this->log[] = (object) ( $row + array( 'id' => count( $this->log ) + 1 ) );
		}
		return 1;
	}

	public function get_results( $query ) {
		$query = (string) $query;
		if ( str_contains( $query, 'fc_claim_reviews' ) ) {
			preg_match( '/event_id IN \(([^)]*)\)/', $query, $m );
			$ids = array_map( 'intval', explode( ',', $m[1] ?? '' ) );
			return array_values( array_filter( $this->reviews, static fn( object $row ): bool => in_array( (int) $row->event_id, $ids, true ) ) );
		}
		return array();
	}
}

final class ReviewTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb'] = new ReviewFakeWpdb();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	public function test_key_is_stable_across_case_and_spacing(): void {
		$this->assertSame( Review::key( 7, 'Der Zug entgleiste.' ), Review::key( 7, "  der   ZUG entgleiste. " ) );
		$this->assertNotSame( Review::key( 7, 'Der Zug entgleiste.' ), Review::key( 8, 'Der Zug entgleiste.' ), 'the event stays part of the key' );
	}

	public function test_feedback_is_stored_and_logged(): void {
		$this->assertTrue( Review::save( 7, 'Der Zug entgleiste.', Review::WRONG, 'Falscher Ort', 3 ) );
		$db = $GLOBALS['wpdb'];
		$row = $db->reviews[ Review::key( 7, 'Der Zug entgleiste.' ) ];
		$this->assertSame( Review::WRONG, $row->verdict );
		$this->assertSame( 'Falscher Ort', $row->note );
		$this->assertSame( 0, $row->hidden );
		$this->assertSame( 'verdict', $db->log[0]->action );
		$this->assertSame( 'Falscher Ort', $db->log[0]->reason );

		$this->assertFalse( Review::save( 7, 'Der Zug entgleiste.', 'vielleicht' ), 'unknown verdict' );
		$this->assertFalse( Review::save( 7, '   ', Review::WRONG ), 'empty claim' );
		$this->assertSame( 1, count( $db->log ), 'a rejected verdict writes nothing' );
	}

	public function test_hiding_needs_a_reason_and_show_restores_the_claim(): void {
		Review::save( 7, 'Der Zug entgleiste.', Review::CORRECT, '', 3 );
		$db = $GLOBALS['wpdb'];
		$this->assertFalse( Review::hide( 7, 'Der Zug entgleiste.', '   ', 3 ) );
		$this->assertCount( 1, $db->log, 'no changelog entry without a reason' );

		$this->assertTrue( Review::hide( 7, 'Der Zug entgleiste.', 'Keine überprüfbare Aussage', 5 ) );
		$row = $db->reviews[ Review::key( 7, 'Der Zug entgleiste.' ) ];
		$this->assertSame( 1, $row->hidden );
		$this->assertSame( 'Keine überprüfbare Aussage', $row->hide_reason );
		$this->assertSame( 'hide', $db->log[1]->action );
		$this->assertTrue( Review::hidden_keys( array( 7 ) )[ Review::key( 7, 'Der Zug entgleiste.' ) ] );

		$this->assertTrue( Review::show( 7, 'Der Zug entgleiste.', 'Doch geprüft', 5 ) );
		$this->assertSame( array(), Review::hidden_keys( array( 7 ) ) );
		$this->assertSame( 'show', $db->log[2]->action );
	}

	public function test_hidden_claims_are_left_out_of_a_list(): void {
		$hidden = array( Review::key( 7, 'Der Zug entgleiste.' ) => true );
		$claims = array(
			(object) array(
				'event_id' => 7,
				'claim'    => 'Der Zug entgleiste.',
			),
			(object) array(
				'event_id' => 7,
				'claim'    => 'Zwei Menschen wurden verletzt.',
			),
		);
		$this->assertSame( array( $claims[1] ), Review::filter_hidden( $claims, $hidden ) );
		$this->assertSame( $claims, Review::filter_hidden( $claims, array() ) );
	}

	public function test_wrong_feedback_moves_an_event_up_and_correct_moves_it_down(): void {
		$reviews = array(
			1 => array(
				(object) array(
					'verdict' => Review::WRONG,
					'hidden'  => 0,
				),
				(object) array(
					'verdict' => Review::CORRECT,
					'hidden'  => 0,
				),
			),
			2 => array(
				(object) array(
					'verdict' => Review::CORRECT,
					'hidden'  => 0,
				),
			),
			3 => array(
				(object) array(
					'verdict' => Review::WRONG,
					'hidden'  => 1,
				),
				(object) array(
					'verdict' => Review::UNCHECKABLE,
					'hidden'  => 0,
				),
			),
		);
		$scores = Review::priority( $reviews );
		$this->assertSame( 2, $scores[1], 'wrong 3, correct -1; hidden claims do not count' );
		$this->assertSame( -1, $scores[2] );
		$this->assertSame( 1, $scores[3] );

		$events = array(
			(object) array( 'id' => 2 ),
			(object) array( 'id' => 1 ),
			(object) array( 'id' => 3 ),
			(object) array( 'id' => 4 ),
		);
		$this->assertSame( array( 1, 3, 4, 2 ), array_column( Review::order( $events, $scores ), 'id' ) );
	}

	public function test_labels_are_visible_for_every_verdict(): void {
		foreach ( Review::KEYS as $key ) {
			$this->assertNotSame( $key, Review::label( $key ) );
		}
	}
}
