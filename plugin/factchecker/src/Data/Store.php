<?php
/**
 * Database access for articles, events and pair decisions.
 *
 * @package Factchecker
 */

namespace Factchecker\Data;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables, no object cache layer.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from Schema::table(), id lists are intval()ed.

/**
 * Thin wrapper around $wpdb for the plugin tables.
 */
final class Store {

	/**
	 * Existing articles by uid.
	 *
	 * @param string[] $uids Article uids.
	 * @return array<string,object>
	 */
	public static function existing( array $uids ): array {
		global $wpdb;
		if ( ! $uids ) {
			return array();
		}
		$table = Schema::table( 'articles' );
		$place = implode( ',', array_fill( 0, count( $uids ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, uid, title, rss_text, text_origin FROM {$table} WHERE uid IN ({$place})", $uids ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$found = array();
		foreach ( (array) $rows as $row ) {
			$found[ $row->uid ] = $row;
		}
		return $found;
	}

	/**
	 * Inserts an article.
	 *
	 * @param array<string,mixed> $row Column values.
	 */
	public static function insert_article( array $row ): int {
		global $wpdb;
		$wpdb->insert( Schema::table( 'articles' ), $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Updates an article.
	 *
	 * @param int                 $id  Article id.
	 * @param array<string,mixed> $row Column values.
	 */
	public static function update_article( int $id, array $row ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'articles' ), $row, array( 'id' => $id ) );
	}

	/**
	 * Articles of one source that still lack an article text.
	 *
	 * @param int $source_id Source post id.
	 * @param int $since     Only articles first seen after this time.
	 * @return object[]
	 */
	public static function needing_text( int $source_id, int $since ): array {
		global $wpdb;
		$table = Schema::table( 'articles' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, url, title, rss_text, fetch_status, fetch_attempt_at FROM {$table} WHERE source_id = %d AND text_origin = 'rss' AND first_seen_at > %d ORDER BY first_seen_at DESC LIMIT 50", $source_id, $since ) );
	}

	/**
	 * Articles first reported after a time, as arrays for the matcher.
	 *
	 * @param int $since Unix time.
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent_articles( int $since ): array {
		global $wpdb;
		$table = Schema::table( 'articles' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, source_id, publisher, url, title, text, published_at, first_seen_at, event_id FROM {$table} WHERE GREATEST(first_seen_at, published_at) > %d ORDER BY id", $since ), ARRAY_A );
		return array_map(
			static function ( array $row ): array {
				foreach ( array( 'id', 'source_id', 'published_at', 'first_seen_at', 'event_id' ) as $key ) {
					$row[ $key ] = (int) $row[ $key ];
				}
				return $row;
			},
			(array) $rows
		);
	}

	/**
	 * Moves articles to an event.
	 *
	 * @param int[] $ids      Article ids.
	 * @param int   $event_id Event id.
	 */
	public static function assign( array $ids, int $event_id ): void {
		global $wpdb;
		if ( ! $ids ) {
			return;
		}
		$table = Schema::table( 'articles' );
		$list  = implode( ',', array_map( 'intval', $ids ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET event_id = %d WHERE id IN ({$list})", $event_id ) );
	}

	/**
	 * Creates or updates an event row.
	 *
	 * @param int                 $id  Event id, 0 for a new one.
	 * @param array<string,mixed> $row Column values.
	 */
	public static function save_event( int $id, array $row ): int {
		global $wpdb;
		$table = Schema::table( 'events' );
		if ( $id ) {
			$wpdb->update( $table, $row, array( 'id' => $id ) );
			return $id;
		}
		$wpdb->insert( $table, $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Deletes events without articles that have no post yet.
	 */
	public static function delete_empty_events(): int {
		global $wpdb;
		$events   = Schema::table( 'events' );
		$articles = Schema::table( 'articles' );
		return (int) $wpdb->query( "DELETE e FROM {$events} e LEFT JOIN {$articles} a ON a.event_id = e.id WHERE a.id IS NULL AND e.post_id = 0" );
	}

	/**
	 * Latest events for the overview.
	 *
	 * @param int $limit Rows.
	 * @return object[]
	 */
	public static function latest_events( int $limit = 50 ): array {
		global $wpdb;
		$table = Schema::table( 'events' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY publisher_count > 1 DESC, last_at DESC LIMIT %d", $limit ) );
	}

	/**
	 * Articles of some events.
	 *
	 * @param int[] $event_ids Event ids.
	 * @return array<int,object[]> By event id.
	 */
	public static function articles_of( array $event_ids ): array {
		global $wpdb;
		if ( ! $event_ids ) {
			return array();
		}
		$table  = Schema::table( 'articles' );
		$list   = implode( ',', array_map( 'intval', $event_ids ) );
		$rows   = $wpdb->get_results( "SELECT id, event_id, publisher, url, title, published_at, first_seen_at, text_origin FROM {$table} WHERE event_id IN ({$list}) ORDER BY first_seen_at" );
		$result = array();
		foreach ( (array) $rows as $row ) {
			$result[ (int) $row->event_id ][] = $row;
		}
		return $result;
	}

	/**
	 * Stored pair decisions.
	 *
	 * @return array<string,bool>
	 */
	public static function decisions(): array {
		global $wpdb;
		$table  = Schema::table( 'pairs' );
		$result = array();
		foreach ( (array) $wpdb->get_results( "SELECT pair_key, same FROM {$table}" ) as $row ) {
			$result[ $row->pair_key ] = (bool) (int) $row->same;
		}
		return $result;
	}

	/**
	 * Saves pair decisions.
	 *
	 * @param array<string,bool> $decisions By pair key.
	 * @param string             $model     Model that decided.
	 */
	public static function save_decisions( array $decisions, string $model ): void {
		global $wpdb;
		$table = Schema::table( 'pairs' );
		foreach ( $decisions as $key => $same ) {
			$wpdb->replace(
				$table,
				array(
					'pair_key'   => $key,
					'same'       => $same ? 1 : 0,
					'model'      => mb_substr( $model, 0, 190 ),
					'decided_at' => time(),
				)
			);
		}
	}

	/**
	 * Deletes old articles that belong to no published event, and their pair decisions.
	 *
	 * @param int $cutoff Unix time.
	 */
	public static function cleanup( int $cutoff ): int {
		global $wpdb;
		$articles = Schema::table( 'articles' );
		$events   = Schema::table( 'events' );
		$pairs    = Schema::table( 'pairs' );
		$deleted  = (int) $wpdb->query( $wpdb->prepare( "DELETE a FROM {$articles} a LEFT JOIN {$events} e ON e.id = a.event_id WHERE a.first_seen_at < %d AND (e.id IS NULL OR e.post_id = 0)", $cutoff ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$pairs} WHERE decided_at < %d", $cutoff ) );
		self::delete_empty_events();
		return $deleted;
	}

	/**
	 * Article count per source.
	 *
	 * @return array<int,int>
	 */
	public static function counts_by_source(): array {
		global $wpdb;
		$table  = Schema::table( 'articles' );
		$result = array();
		foreach ( (array) $wpdb->get_results( "SELECT source_id, COUNT(*) AS n FROM {$table} GROUP BY source_id" ) as $row ) {
			$result[ (int) $row->source_id ] = (int) $row->n;
		}
		return $result;
	}
}
