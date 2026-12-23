<?php
	/**
	 * * Editorial feedback on one claim: correct, wrong or not checkable, plus hiding
	 * * a claim with a reason. The feedback survives a new check because it is keyed
	 * * by event and claim text, not by the claim row that a check replaces.
	 * *
	 * * Wrong and not checkable feedback moves an event up in the check selection;
	 * * correct feedback moves it down. Hidden claims stay in the database and in the
	 * * changelog, but they are left out of every display.
	 * *
	 * * @package Factchecker
	 */

namespace Factchecker\Check;

use Factchecker\Data\Schema;
use Factchecker\Grouping\Text;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables, no object cache layer.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from Schema::table(), id lists are intval()ed.

	/**
	 * * Stores the editorial feedback, the hidden claims and their changelog.
	 */
final class Review {

	public const CORRECT     = 'richtig';
	public const WRONG       = 'falsch';
	public const UNCHECKABLE = 'nicht_pruefbar';

	public const KEYS = array( self::CORRECT, self::WRONG, self::UNCHECKABLE );

	/**
	 * Weight of a verdict for the order of the check selection.
	 */
	private const WEIGHTS = array(
		self::WRONG       => 3,
		self::UNCHECKABLE => 1,
		self::CORRECT     => -1,
	);

	/**
	 * Visible labels of the verdicts.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			self::CORRECT     => __( 'Correct', 'cross-source-fact-check' ),
			self::WRONG       => __( 'Wrong', 'cross-source-fact-check' ),
			self::UNCHECKABLE => __( 'Not checkable', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Label of one verdict, the key itself if unknown.
	 *
	 * @param string $verdict Verdict key.
	 */
	public static function label( string $verdict ): string {
		return self::labels()[ $verdict ] ?? $verdict;
	}

	/**
	 * Stable key of a claim: event and normalised claim text.
	 *
	 * The key does not use the claim row id, because a new check replaces
	 * the rows of an event. Case and whitespace differences keep the
	 * feedback on the same claim.
	 *
	 * @param int    $event_id Event id.
	 * @param string $claim    Claim text.
	 */
	public static function key( int $event_id, string $claim ): string {
		$text = (string) preg_replace( '/\s+/u', ' ', trim( $claim ) );
		return hash( 'sha256', $event_id . '|' . Text::fold( $text ) );
	}

	/**
	 * Stores the verdict of one claim and writes it to the changelog.
	 *
	 * @param int    $event_id Event id.
	 * @param string $claim    Claim text.
	 * @param string $verdict  richtig, falsch or nicht_pruefbar.
	 * @param string $note     Optional note.
	 * @param int    $user_id  Editing user.
	 */
	public static function save( int $event_id, string $claim, string $verdict, string $note = '', int $user_id = 0 ): bool {
		if ( $event_id < 1 || '' === trim( $claim ) || ! in_array( $verdict, self::KEYS, true ) ) {
			return false;
		}
		$state = self::state( self::key( $event_id, $claim ) );
		self::write(
			$event_id,
			$claim,
			array(
				'verdict' => $verdict,
				'note'    => $note,
				'hidden'  => $state['hidden'],
				'reason'  => $state['reason'],
				'user_id' => $user_id,
			)
		);
		self::write_log( $event_id, $claim, 'verdict', $verdict, $note, $user_id );
		return true;
	}

	/**
	 * Hides one claim. A reason is required and goes into the changelog.
	 *
	 * @param int    $event_id Event id.
	 * @param string $claim    Claim text.
	 * @param string $reason   Reason for hiding.
	 * @param int    $user_id  Editing user.
	 */
	public static function hide( int $event_id, string $claim, string $reason, int $user_id = 0 ): bool {
		$reason = trim( $reason );
		if ( $event_id < 1 || '' === trim( $claim ) || '' === $reason ) {
			return false;
		}
		$state = self::state( self::key( $event_id, $claim ) );
		self::write(
			$event_id,
			$claim,
			array(
				'verdict' => $state['verdict'],
				'note'    => $state['note'],
				'hidden'  => 1,
				'reason'  => $reason,
				'user_id' => $user_id,
			)
		);
		self::write_log( $event_id, $claim, 'hide', $state['verdict'], $reason, $user_id );
		return true;
	}

	/**
	 * Shows a hidden claim again. The reason is optional and is logged.
	 *
	 * @param int    $event_id Event id.
	 * @param string $claim    Claim text.
	 * @param string $reason   Reason for showing it again.
	 * @param int    $user_id  Editing user.
	 */
	public static function show( int $event_id, string $claim, string $reason = '', int $user_id = 0 ): bool {
		$state = self::state( self::key( $event_id, $claim ) );
		if ( $event_id < 1 || '' === trim( $claim ) || ! $state['exists'] ) {
			return false;
		}
		self::write(
			$event_id,
			$claim,
			array(
				'verdict' => $state['verdict'],
				'note'    => $state['note'],
				'hidden'  => 0,
				'reason'  => '',
				'user_id' => $user_id,
			)
		);
		self::write_log( $event_id, $claim, 'show', $state['verdict'], $reason, $user_id );
		return true;
	}

	/**
	 * Feedback of some events, grouped by event and claim key.
	 *
	 * @param int[] $event_ids Event ids.
	 * @return array<int,array<string,object>>
	 */
	public static function of_events( array $event_ids ): array {
		global $wpdb;
		$event_ids = array_values( array_filter( array_map( 'intval', $event_ids ) ) );
		if ( ! $event_ids ) {
			return array();
		}
		$table = Schema::table( 'claim_reviews' );
		$list  = implode( ',', $event_ids );
		$out   = array();
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE event_id IN ({$list})" ) as $row ) {
			$out[ (int) $row->event_id ][ (string) $row->claim_key ] = $row;
		}
		return $out;
	}

	/**
	 * Keys of the hidden claims of some events.
	 *
	 * @param int[] $event_ids Event ids.
	 * @return array<string,true>
	 */
	public static function hidden_keys( array $event_ids ): array {
		$hidden = array();
		foreach ( self::of_events( $event_ids ) as $rows ) {
			foreach ( $rows as $key => $row ) {
				if ( ! empty( $row->hidden ) ) {
					$hidden[ $key ] = true;
				}
			}
		}
		return $hidden;
	}

	/**
	 * Removes hidden claims from a list. Each claim carries event_id and claim.
	 *
	 * @param array<int,object|array<string,mixed>> $claims Claims of one event or several events.
	 * @param array<string,true>                    $hidden Hidden claim keys.
	 * @return array<int,object|array<string,mixed>>
	 */
	public static function filter_hidden( array $claims, array $hidden ): array {
		if ( ! $hidden ) {
			return array_values( $claims );
		}
		$out = array();
		foreach ( $claims as $claim ) {
			$event_id = is_object( $claim ) ? (int) ( $claim->event_id ?? 0 ) : (int) ( $claim['event_id'] ?? 0 );
			$text     = is_object( $claim ) ? (string) ( $claim->claim ?? '' ) : (string) ( $claim['claim'] ?? '' );
			if ( isset( $hidden[ self::key( $event_id, $text ) ] ) ) {
				continue;
			}
			$out[] = $claim;
		}
		return $out;
	}

	/**
	 * Score of every event from its feedback. Wrong counts most, not
	 * checkable less, correct lowers the score. Hidden claims do not count.
	 *
	 * @param array<int,array<string,object|array<string,mixed>>> $reviews Feedback by event and claim key.
	 * @return array<int,int>
	 */
	public static function priority( array $reviews ): array {
		$scores = array();
		foreach ( $reviews as $event_id => $rows ) {
			$score = 0;
			foreach ( (array) $rows as $row ) {
				$hidden  = is_object( $row ) ? ! empty( $row->hidden ) : ! empty( $row['hidden'] );
				$verdict = is_object( $row ) ? (string) ( $row->verdict ?? '' ) : (string) ( $row['verdict'] ?? '' );
				if ( $hidden ) {
					continue;
				}
				$score += self::WEIGHTS[ $verdict ] ?? 0;
			}
			$scores[ (int) $event_id ] = $score;
		}
		return $scores;
	}

	/**
	 * Feedback scores of some events.
	 *
	 * @param object[] $events Events with id.
	 * @return array<int,int>
	 */
	public static function scores( array $events ): array {
		$ids = array();
		foreach ( $events as $event ) {
			$ids[] = (int) ( $event->id ?? 0 );
		}
		return self::priority( self::of_events( $ids ) );
	}

	/**
	 * Orders events by feedback, highest score first, otherwise unchanged.
	 *
	 * @param object[]   $events Events with id.
	 * @param array<int,int> $scores Score by event id.
	 * @return object[]
	 */
	public static function order( array $events, array $scores ): array {
		$rows = array();
		foreach ( array_values( $events ) as $index => $event ) {
			$rows[] = array(
				'index' => $index,
				'event' => $event,
				'score' => (int) ( $scores[ (int) ( $event->id ?? 0 ) ] ?? 0 ),
			);
		}
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				if ( $a['score'] !== $b['score'] ) {
					return $b['score'] <=> $a['score'];
				}
				return $a['index'] <=> $b['index'];
			}
		);
		return array_column( $rows, 'event' );
	}

	/**
	 * Changelog entries, newest first.
	 *
	 * @param int[] $event_ids Only these events; empty for all.
	 * @param int   $limit     Rows.
	 * @return object[]
	 */
	public static function recent_log( array $event_ids = array(), int $limit = 20 ): array {
		global $wpdb;
		$table = Schema::table( 'claim_log' );
		$limit = min( 200, max( 1, $limit ) );
		$ids   = array_values( array_filter( array_map( 'intval', $event_ids ) ) );
		if ( $ids ) {
			$list = implode( ',', $ids );
			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_id IN ({$list}) ORDER BY id DESC LIMIT %d", $limit ) );
		}
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) );
	}

	/**
	 * Current state of one claim.
	 *
	 * @param string $key Claim key.
	 * @return array{exists:bool,verdict:string,note:string,hidden:int,reason:string}
	 */
	private static function state( string $key ): array {
		global $wpdb;
		$table = Schema::table( 'claim_reviews' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE claim_key = %s", $key ) );
		if ( ! $row ) {
			return array(
				'exists'  => false,
				'verdict' => '',
				'note'    => '',
				'hidden'  => 0,
				'reason'  => '',
			);
		}
		return array(
			'exists'  => true,
			'verdict' => (string) $row->verdict,
			'note'    => (string) $row->note,
			'hidden'  => empty( $row->hidden ) ? 0 : 1,
			'reason'  => (string) $row->hide_reason,
		);
	}

	/**
	 * Writes the current state of one claim.
	 *
	 * @param int                 $event_id Event id.
	 * @param string              $claim    Claim text.
	 * @param array<string,mixed> $values   verdict, note, hidden, reason, user_id.
	 */
	private static function write( int $event_id, string $claim, array $values ): void {
		global $wpdb;
		$table = Schema::table( 'claim_reviews' );
		$row   = array(
			'event_id'    => $event_id,
			'claim'       => trim( $claim ),
			'verdict'     => (string) $values['verdict'],
			'note'        => (string) $values['note'],
			'hidden'      => (int) $values['hidden'],
			'hide_reason' => (string) $values['reason'],
			'user_id'     => (int) $values['user_id'],
			'updated_at'  => time(),
		);
		$key   = self::key( $event_id, $claim );
		$wpdb->update( $table, $row, array( 'claim_key' => $key ) );
		if ( ! $wpdb->get_row( $wpdb->prepare( "SELECT claim_key FROM {$table} WHERE claim_key = %s", $key ) ) ) {
			$wpdb->insert( $table, $row + array( 'claim_key' => $key ) );
		}
	}

	/**
	 * Appends one entry to the changelog.
	 *
	 * @param int    $event_id Event id.
	 * @param string $claim    Claim text.
	 * @param string $action   verdict, hide or show.
	 * @param string $verdict  Verdict at that moment.
	 * @param string $reason   Note or reason.
	 * @param int    $user_id  Editing user.
	 */
	private static function write_log( int $event_id, string $claim, string $action, string $verdict, string $reason, int $user_id ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'claim_log' ),
			array(
				'event_id'   => $event_id,
				'claim_key'  => self::key( $event_id, $claim ),
				'claim'      => trim( $claim ),
				'action'     => $action,
				'verdict'    => $verdict,
				'reason'     => $reason,
				'user_id'    => $user_id,
				'created_at' => time(),
			)
		);
	}
}
