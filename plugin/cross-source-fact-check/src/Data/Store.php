<?php
/**
 * Database access for articles, events and pair decisions.
 *
 * @package Factchecker
 */

namespace Factchecker\Data;

use Factchecker\Check\Review;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables, no object cache layer.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from Schema::table(), id lists are intval()ed.

/**
 * Thin wrapper around $wpdb for the plugin tables.
 */
final class Store {

	/**
	 * Days a post of the plugin may stay in the trash before it is deleted for good (0 = keep it).
	 */
	public const TRASH_OPTION  = 'factchecker_trash_days';
	public const TRASH_DEFAULT = 90;
	public const TRASH_MIN     = 7;
	public const TRASH_MAX     = 365;

	/**
	 * Days the check logs are kept (0 = keep them).
	 */
	public const LOG_OPTION  = 'factchecker_log_days';
	public const LOG_DEFAULT = 90;
	public const LOG_MIN     = 1;
	public const LOG_MAX     = 3650;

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
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, uid, title, rss_text, text_origin, categories, alert_breaking, expires_at FROM {$table} WHERE uid IN ({$place})", $uids ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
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
	 * One article by id, with the text the plugin stored.
	 *
	 * @param int $id Article id.
	 * @return array<string,mixed>|null
	 */
	public static function article( int $id ): ?array {
		global $wpdb;
		if ( 0 >= $id ) {
			return null;
		}
		$table = Schema::table( 'articles' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, source_id, url, title, text, text_origin, publisher, published_at FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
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
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, url, title, rss_text, image_url, fetch_status, fetch_attempt_at FROM {$table} WHERE source_id = %d AND text_origin = 'rss' AND first_seen_at > %d ORDER BY first_seen_at DESC LIMIT 50", $source_id, $since ) );
	}

	/**
	 * Reports without article text that belong to events several media cover.
	 *
	 * @param int $since Only reports first seen after this time.
	 * @param int $limit Most rows.
	 * @return object[]
	 */
	public static function priority_texts( int $since, int $limit ): array {
		global $wpdb;
		$articles = Schema::table( 'articles' );
		$events   = Schema::table( 'events' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT a.id, a.source_id, a.url, a.title, a.rss_text, a.image_url, a.fetch_status, a.fetch_attempt_at, e.publisher_count FROM {$articles} a INNER JOIN {$events} e ON e.id = a.event_id WHERE a.text_origin = 'rss' AND a.first_seen_at > %d AND e.publisher_count >= 2 ORDER BY e.publisher_count DESC, a.first_seen_at DESC LIMIT %d", $since, $limit ) );
	}

	/**
	 * Latest articles of a source for the tier statistics.
	 *
	 * @param int $source_id Source post id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent_texts( int $source_id ): array {
		global $wpdb;
		$table = Schema::table( 'articles' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT title, text, text_origin FROM {$table} WHERE source_id = %d ORDER BY first_seen_at DESC LIMIT 50", $source_id ), ARRAY_A );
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
		// Alert feeds (warnings, alarms) are stored but never grouped, so they cannot become events, breaking news or posts.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, source_id, publisher, url, title, text, published_at, first_seen_at, event_id FROM {$table} WHERE GREATEST(first_seen_at, published_at) > %d AND ( expires_at = 0 OR expires_at > %d ) AND source_id NOT IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'fc_role' AND meta_value = 'alert' ) ORDER BY id", $since, time() ), ARRAY_A );
		return self::with_language(
			array_map(
				static function ( array $row ): array {
					foreach ( array( 'id', 'source_id', 'published_at', 'first_seen_at', 'event_id' ) as $key ) {
						$row[ $key ] = (int) $row[ $key ];
					}
					return $row;
				},
				(array) $rows
			)
		);
	}

	/**
	 * Alert articles without an event, newest first.
	 *
	 * @param int $since Only articles first seen after this time.
	 * @param int $limit Most rows.
	 * @return array<int,array<string,mixed>>
	 */
	public static function alert_articles( int $since, int $limit = 200 ): array {
		global $wpdb;
		$table = Schema::table( 'articles' );
		// Alerts are never grouped; they only confirm an event (confirm_event). An article
		// already in an event stays there, even when its source was switched to the alert role.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, source_id, publisher, url, title, text, published_at, first_seen_at FROM {$table} WHERE GREATEST(first_seen_at, published_at) > %d AND ( expires_at = 0 OR expires_at > %d ) AND event_id = 0 AND confirm_event = 0 AND source_id IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'fc_role' AND meta_value = 'alert' ) ORDER BY id DESC LIMIT %d", $since, time(), $limit ), ARRAY_A );
		return self::with_language(
			array_map(
				static function ( array $row ): array {
					foreach ( array( 'id', 'source_id', 'published_at', 'first_seen_at' ) as $key ) {
						$row[ $key ] = (int) $row[ $key ];
					}
					return $row;
				},
				(array) $rows
			)
		);
	}

	/**
	 * Events an alert may confirm, newest first.
	 *
	 * @param int $since Only events with a report after this time.
	 * @param int $limit Most rows.
	 * @return object[]
	 */
	public static function events_to_confirm( int $since, int $limit = 300 ): array {
		global $wpdb;
		$table = Schema::table( 'events' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, first_at, last_at FROM {$table} WHERE last_at > %d ORDER BY last_at DESC LIMIT %d", $since, $limit ) );
	}

	/**
	 * Links alert articles to the event they confirm.
	 *
	 * The alert stays out of the event itself (event_id 0) so that counts,
	 * check and publication do not change.
	 *
	 * @param int[] $ids      Alert article ids.
	 * @param int   $event_id Event id.
	 * @return int Number of alerts linked by this call.
	 */
	public static function confirm( array $ids, int $event_id ): int {
		global $wpdb;
		if ( ! $ids || ! $event_id ) {
			return 0;
		}
		$table = Schema::table( 'articles' );
		$list  = implode( ',', array_map( 'intval', $ids ) );
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET confirm_event = %d, event_id = 0 WHERE id IN ({$list}) AND event_id = 0 AND confirm_event = 0 AND source_id IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'fc_role' AND meta_value = 'alert' )", $event_id ) );
	}

	/**
	 * Alert articles that confirm events, oldest first.
	 *
	 * @param int[] $event_ids Event ids.
	 * @return array<int,array<int,array<string,mixed>>> By event id.
	 */
	public static function confirmations_of( array $event_ids ): array {
		global $wpdb;
		$event_ids = array_filter( array_map( 'intval', $event_ids ) );
		if ( ! $event_ids ) {
			return array();
		}
		$table  = Schema::table( 'articles' );
		$list   = implode( ',', $event_ids );
		$result = array();
		foreach ( (array) $wpdb->get_results( "SELECT confirm_event, id, source_id, publisher, url, title, published_at, first_seen_at FROM {$table} WHERE confirm_event IN ({$list}) ORDER BY first_seen_at, id", ARRAY_A ) as $row ) {
			$row['confirm_event']              = (int) $row['confirm_event'];
			$result[ $row['confirm_event'] ][] = $row;
		}
		return $result;
	}

	/**
	 * Reports of events an alert may confirm, with their language.
	 *
	 * @param int[] $event_ids Event ids.
	 * @return array<int,array<int,array<string,mixed>>> By event id.
	 */
	public static function articles_to_confirm( array $event_ids ): array {
		global $wpdb;
		$event_ids = array_filter( array_map( 'intval', $event_ids ) );
		if ( ! $event_ids ) {
			return array();
		}
		$table  = Schema::table( 'articles' );
		$list   = implode( ',', $event_ids );
		$rows   = self::with_language( (array) $wpdb->get_results( "SELECT id, event_id, source_id, publisher, title, text, published_at, first_seen_at FROM {$table} WHERE event_id IN ({$list}) ORDER BY first_seen_at", ARRAY_A ) );
		$result = array();
		foreach ( $rows as $row ) {
			foreach ( array( 'id', 'event_id', 'source_id', 'published_at', 'first_seen_at' ) as $key ) {
				$row[ $key ] = (int) $row[ $key ];
			}
			$result[ $row['event_id'] ][] = $row;
		}
		return $result;
	}

	/**
	 * Adds the language of each article's source (setting of the source, default German).
	 *
	 * @param array<int,array<string,mixed>> $rows Article rows with source_id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function with_language( array $rows ): array {
		$cache = array();
		foreach ( $rows as $index => $row ) {
			$id = (int) ( $row['source_id'] ?? 0 );
			if ( ! isset( $cache[ $id ] ) ) {
				$cache[ $id ] = \Factchecker\Lang\Profile::code( (string) get_post_meta( $id, 'fc_language', true ) ) ?: \Factchecker\Lang\Profile::DEFAULT;
			}
			$rows[ $index ]['language'] = $cache[ $id ];
		}
		return $rows;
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
	 * Moves all reports and confirmations of one event to another and empties it.
	 *
	 * @param int $from Event that is emptied.
	 * @param int $to   Event that takes over.
	 */
	public static function move_event( int $from, int $to ): void {
		global $wpdb;
		$table = Schema::table( 'articles' );
		$wpdb->update( $table, array( 'event_id' => $to ), array( 'event_id' => $from ) );
		$wpdb->update( $table, array( 'confirm_event' => $to ), array( 'confirm_event' => $from ) );
		self::refresh_event_stats( array( $to ) );
		self::save_event(
			$from,
			array(
				'article_count'   => 0,
				'publisher_count' => 0,
			)
		);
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
	 * Which of these events already have a post.
	 *
	 * @param int[] $ids Event ids (zeros and repeats are fine).
	 * @return int[]
	 */
	public static function posted_events( array $ids ): array {
		global $wpdb;
		$ids = array_unique( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$table = Schema::table( 'events' );
		$list  = implode( ',', $ids );
		return array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$table} WHERE post_id > 0 AND id IN ({$list})" ) );
	}

	/**
	 * Headline and summary of events, in the target language.
	 *
	 * @param int[] $ids Event ids.
	 * @return array<int,array<string,string>>
	 */
	public static function headings( array $ids ): array {
		global $wpdb;
		$ids = array_unique( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$table    = Schema::table( 'events' );
		$list     = implode( ',', $ids );
		$language = \Factchecker\Lang\Target::code();
		$result   = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, title, headline, summary FROM {$table} WHERE id IN ({$list})" ) as $row ) {
			$result[ (int) $row->id ] = array(
				'title'    => '' !== trim( (string) $row->title ) ? (string) $row->title : (string) $row->headline,
				'summary'  => (string) $row->summary,
				'language' => $language,
			);
		}
		return $result;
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
		$rows   = $wpdb->get_results( "SELECT id, event_id, source_id, publisher, url, title, published_at, first_seen_at, text_origin, geo FROM {$table} WHERE event_id IN ({$list}) ORDER BY first_seen_at" );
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
		$deleted  = (int) $wpdb->query( $wpdb->prepare( "DELETE a FROM {$articles} a LEFT JOIN {$events} e ON e.id = a.event_id LEFT JOIN {$events} c ON c.id = a.confirm_event WHERE a.first_seen_at < %d AND ( a.confirm_event = 0 OR c.id IS NULL ) AND (e.id IS NULL OR e.post_id = 0)", $cutoff ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$pairs} WHERE decided_at < %d", $cutoff ) );
		self::delete_empty_events();
		self::delete_orphans();
		return $deleted;
	}

	/**
	 * Trash deadline in days; 0 = nothing is deleted.
	 */
	public static function trash_days(): int {
		return self::days( self::TRASH_OPTION, self::TRASH_DEFAULT, self::TRASH_MIN, self::TRASH_MAX );
	}

	/**
	 * Log deadline in days; 0 = nothing is deleted.
	 */
	public static function log_days(): int {
		return self::days( self::LOG_OPTION, self::LOG_DEFAULT, self::LOG_MIN, self::LOG_MAX );
	}

	/**
	 * Deadline from an option. 0 stays 0 ("keep"); every other value is held within the range.
	 *
	 * @param string $option   Option name.
	 * @param int    $fallback Days when the option is not set.
	 * @param int    $min      Smallest deadline in days.
	 * @param int    $max      Largest deadline in days.
	 */
	private static function days( string $option, int $fallback, int $min, int $max ): int {
		$value = get_option( $option, $fallback );
		$days  = is_numeric( $value ) ? (int) $value : $fallback;
		return $days <= 0 ? 0 : max( $min, min( $max, $days ) );
	}

	/**
	 * Deletes posts of the plugin that sit in the trash longer than the trash deadline, with their checks.
	 *
	 * Only posts the plugin made (they carry the event id) are touched, so the trash of other posts keeps
	 * its own emptying. Images go with the post: Publish\Images cleans them up on before_delete_post.
	 *
	 * @param int $now Time, 0 = now.
	 * @return int Posts deleted.
	 */
	public static function purge_trash( int $now = 0 ): int {
		$days = self::trash_days();
		if ( 0 === $days ) {
			return 0;
		}
		global $wpdb;
		$posts = $wpdb->posts;
		$meta  = $wpdb->postmeta;
		$due   = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$posts} p INNER JOIN {$meta} m ON m.post_id = p.ID AND m.meta_key = '_fc_event_id' WHERE p.post_type = 'post' AND p.post_status = 'trash' AND p.post_modified_gmt < %s ORDER BY p.ID",
					gmdate( 'Y-m-d H:i:s', ( $now > 0 ? $now : time() ) - $days * DAY_IN_SECONDS )
				)
			)
		);

		$deleted = 0;
		foreach ( $due as $id ) {
			self::forget_event_of_post( $id );
			if ( wp_delete_post( $id, true ) ) {
				++$deleted;
			}
		}
		if ( $due ) {
			self::delete_empty_events();
			self::delete_orphans();
		}
		return $deleted;
	}

	/**
	 * Deletes checks, claims and evidence of the event of a post and takes its post away, so nothing of the
	 * post stays behind.
	 *
	 * @param int $post_id Post id.
	 */
	private static function forget_event_of_post( int $post_id ): void {
		global $wpdb;
		$events = Schema::table( 'events' );
		$ids    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$events} WHERE post_id = %d", $post_id ) ) );
		foreach ( $ids as $event_id ) {
			self::delete_event_data( $event_id );
			$wpdb->update(
				$events,
				array(
					'post_id'  => 0,
					'check_id' => 0,
				),
				array( 'id' => $event_id )
			);
		}
	}

	/**
	 * Deletes the checks, claims and evidence of an event.
	 *
	 * @param int $event_id Event id.
	 */
	private static function delete_event_data( int $event_id ): void {
		global $wpdb;
		$checks   = Schema::table( 'checks' );
		$claims   = Schema::table( 'claims' );
		$evidence = Schema::table( 'evidence' );
		$wpdb->query( $wpdb->prepare( "DELETE v FROM {$evidence} v INNER JOIN {$claims} c ON c.id = v.claim_id WHERE c.event_id = %d", $event_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$claims} WHERE event_id = %d", $event_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$checks} WHERE event_id = %d", $event_id ) );
	}

	/**
	 * Deletes the check logs that are older than the log deadline. The cost counters stay: Usage, TokenLog and
	 * Budget hold today's figures or sums without a date per entry, so nothing in them can fall due.
	 *
	 * @param int $now Time, 0 = now.
	 * @return int Rows deleted.
	 */
	public static function purge_logs( int $now = 0 ): int {
		$days = self::log_days();
		if ( 0 === $days ) {
			return 0;
		}
		global $wpdb;
		$checks = Schema::table( 'checks' );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$checks} WHERE started_at > 0 AND started_at < %d", ( $now > 0 ? $now : time() ) - $days * DAY_IN_SECONDS ) );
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

	/**
	 * Events changed since their last check, active after a time, with
	 * enough media or an article from one of the given sources.
	 *
	 * @param int   $since          Unix time.
	 * @param int   $min_publishers Minimum number of media.
	 * @param int[] $source_ids     Sources that make an event due on their own (secured).
	 * @param int   $limit          Rows.
	 * @return object[]
	 */
	public static function events_to_check( int $since, int $min_publishers, array $source_ids, int $limit = 200 ): array {
		global $wpdb;
		$events   = Schema::table( 'events' );
		$articles = Schema::table( 'articles' );
		$pairs    = Schema::table( 'pairs' );
		$secured  = $source_ids ? implode( ',', array_map( 'intval', $source_ids ) ) : '0';
		// Events the repair tool joined in the last day are checked again even when they are older.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$events} e WHERE e.article_count <> e.checked_count AND ( e.last_at > %d OR e.id IN ( SELECT CAST( SUBSTRING( pair_key, 3 ) AS UNSIGNED ) FROM {$pairs} WHERE pair_key LIKE %s AND decided_at > %d ) )
				AND ( e.publisher_count >= %d OR e.breaking_at > 0 OR EXISTS ( SELECT 1 FROM {$articles} a WHERE a.event_id = e.id AND a.source_id IN ({$secured}) ) )
				ORDER BY e.breaking_at DESC, e.publisher_count DESC, e.last_at DESC LIMIT %d",
				$since,
				'j:%',
				time() - DAY_IN_SECONDS,
				$min_publishers,
				$limit
			)
		);
	}

	/**
	 * One event.
	 *
	 * @param int $id Event id.
	 */
	public static function event( int $id ): ?object {
		global $wpdb;
		$table = Schema::table( 'events' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ) ?: null;
	}

	/**
	 * Full articles of an event, oldest first.
	 *
	 * @param int $event_id Event id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function event_articles( int $event_id ): array {
		global $wpdb;
		$table = Schema::table( 'articles' );
		return self::with_language( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, source_id, publisher, url, title, text, text_origin, fetch_status, image_url, categories, published_at, first_seen_at, alert_breaking, expires_at, geo FROM {$table} WHERE event_id = %d ORDER BY first_seen_at, id", $event_id ), ARRAY_A ) );
	}

	/**
	 * Number of checks started after a time.
	 *
	 * @param int $since Unix time.
	 */
	public static function checks_since( int $since ): int {
		global $wpdb;
		$table = Schema::table( 'checks' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE started_at > %d", $since ) );
	}

	/**
	 * Stores a check, replaces the event's claims and updates the event.
	 *
	 * @param int                 $event_id Event id.
	 * @param array<string,mixed> $check    Row for the checks table.
	 * @param array<int,array>    $claims   Rated claims with evidence (article ids as source_id).
	 * @param array<string,mixed> $event    Event columns to update.
	 */
	public static function save_check( int $event_id, array $check, array $claims, array $event ): int {
		global $wpdb;
		$wpdb->insert( Schema::table( 'checks' ), $check + array( 'event_id' => $event_id ) );
		$check_id = (int) $wpdb->insert_id;
		if ( 'error' === $check['status'] ) {
			return $check_id;
		}
		$claims_table   = Schema::table( 'claims' );
		$evidence_table = Schema::table( 'evidence' );
		$wpdb->query( $wpdb->prepare( "DELETE v FROM {$evidence_table} v JOIN {$claims_table} c ON c.id = v.claim_id WHERE c.event_id = %d", $event_id ) );
		$wpdb->delete( $claims_table, array( 'event_id' => $event_id ) );
		foreach ( array_values( $claims ) as $position => $claim ) {
			$wpdb->insert(
				$claims_table,
				array(
					'check_id' => $check_id,
					'event_id' => $event_id,
					'position' => $position,
					'claim'    => $claim['text'],
					'kind'     => $claim['kind'],
					'rating'   => $claim['rating'] ?? '',
					'flags'    => implode( ',', $claim['flags'] ?? array() ),
				)
			);
			$claim_id = (int) $wpdb->insert_id;
			foreach ( $claim['evidence'] as $item ) {
				$wpdb->insert(
					$evidence_table,
					array(
						'claim_id'   => $claim_id,
						'article_id' => (int) $item['source_id'],
						'stance'     => $item['stance'],
						'quote'      => $item['quote'],
					)
				);
			}
		}
		$details  = isset( $check['details'] ) ? (array) json_decode( (string) $check['details'], true ) : array();
		$day      = gmdate( 'Y-m-d', (int) ( $check['started_at'] ?? 0 ) ?: time() );
		$ressort  = (string) ( $details['ressort'] ?? '' );
		$articles = self::articles_of( array( $event_id ) )[ $event_id ] ?? array();
		self::save_stat_claims( $event_id, $check_id, $day, $ressort, $claims, $articles );
		self::save_stat_clusters( $event_id, $check_id, $day, $ressort, (array) ( $details['clusters'] ?? array() ), $articles );
		$wpdb->update( Schema::table( 'events' ), $event + array( 'check_id' => $check_id ), array( 'id' => $event_id ) );
		return $check_id;
	}

	/**
	 * Stores the durable per-claim and per-source result of a check. Articles and check logs are deleted
	 * after their retention, so the figures of #116 cannot be recomputed from them later.
	 *
	 * @param int                            $event_id Event id.
	 * @param int                            $check_id Check id.
	 * @param string                         $day      Date Y-m-d (UTC).
	 * @param string                         $ressort  Section of the check.
	 * @param array<int,array<string,mixed>> $claims   Rated claims with evidence.
	 * @param object[]                       $articles Articles of the event, to map article ids to source ids.
	 */
	private static function save_stat_claims( int $event_id, int $check_id, string $day, string $ressort, array $claims, array $articles ): void {
		global $wpdb;
		$table = Schema::table( 'stat_claims' );
		$wpdb->delete( $table, array( 'event_id' => $event_id ) );
		$sources = array();
		foreach ( $articles as $article ) {
			$sources[ (int) $article->id ] = (int) ( $article->source_id ?? 0 );
		}
		$ratings = array();
		foreach ( $claims as $claim ) {
			$key             = Review::key( $event_id, (string) ( $claim['text'] ?? '' ) );
			$ratings[ $key ] = (string) ( $claim['rating'] ?? '' );
			foreach ( (array) ( $claim['evidence'] ?? array() ) as $item ) {
				$wpdb->insert(
					$table,
					array(
						'day'         => $day,
						'ressort'     => mb_substr( $ressort, 0, 60 ),
						'event_id'    => $event_id,
						'check_id'    => $check_id,
						'claim_key'   => $key,
						'source_id'   => $sources[ (int) ( $item['source_id'] ?? 0 ) ] ?? (int) ( $item['source_id'] ?? 0 ),
						'rating'      => $ratings[ $key ],
						'stance'      => (string) ( $item['stance'] ?? '' ),
						'quote_found' => 1,
					)
				);
			}
		}
	}

	/**
	 * Stores which article of an event belonged to which similarity cluster, with the times needed to tell
	 * the template (oldest) from the copies later, after the articles themselves are deleted.
	 *
	 * @param int              $event_id Event id.
	 * @param int              $check_id Check id.
	 * @param string           $day      Date Y-m-d (UTC).
	 * @param string           $ressort  Section of the check.
	 * @param array<mixed,int> $clusters Cluster number by article id.
	 * @param object[]         $articles Articles of the event.
	 */
	private static function save_stat_clusters( int $event_id, int $check_id, string $day, string $ressort, array $clusters, array $articles ): void {
		global $wpdb;
		$table = Schema::table( 'stat_clusters' );
		$wpdb->delete( $table, array( 'event_id' => $event_id ) );
		if ( ! $clusters ) {
			return;
		}
		$by_id = array();
		foreach ( $articles as $article ) {
			$by_id[ (int) $article->id ] = $article;
		}
		foreach ( $clusters as $article_id => $cluster ) {
			$article_id = (int) $article_id;
			if ( ! isset( $by_id[ $article_id ] ) ) {
				continue;
			}
			$article = $by_id[ $article_id ];
			$wpdb->insert(
				$table,
				array(
					'day'           => $day,
					'ressort'       => mb_substr( $ressort, 0, 60 ),
					'event_id'      => $event_id,
					'check_id'      => $check_id,
					'article_id'    => $article_id,
					'source_id'     => (int) ( $article->source_id ?? 0 ),
					'publisher'     => mb_substr( (string) ( $article->publisher ?? '' ), 0, 190 ),
					'cluster_no'    => (int) $cluster,
					'published_at'  => (int) ( $article->published_at ?? 0 ),
					'first_seen_at' => (int) ( $article->first_seen_at ?? 0 ),
				)
			);
		}
	}

	/**
	 * Claims with evidence of some events.
	 *
	 * Hidden claims are left out unless asked for (backend page).
	 *
	 * @param int[] $event_ids      Event ids.
	 * @param bool  $include_hidden Whether hidden claims stay in the list.
	 * @return array<int,object[]> Claims by event id; each claim has an evidence list.
	 */
	public static function claims_of( array $event_ids, bool $include_hidden = false ): array {
		global $wpdb;
		if ( ! $event_ids ) {
			return array();
		}
		$claims_table   = Schema::table( 'claims' );
		$evidence_table = Schema::table( 'evidence' );
		$list           = implode( ',', array_map( 'intval', $event_ids ) );
		$claims         = (array) $wpdb->get_results( "SELECT * FROM {$claims_table} WHERE event_id IN ({$list}) ORDER BY event_id, position" );
		if ( ! $claims ) {
			return array();
		}
		if ( ! $include_hidden ) {
			$claims = Review::filter_hidden( $claims, Review::hidden_keys( $event_ids ) );
			if ( ! $claims ) {
				return array();
			}
		}
		$ids      = implode( ',', array_map( static fn( $c ): int => (int) $c->id, $claims ) );
		$evidence = array();
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$evidence_table} WHERE claim_id IN ({$ids})" ) as $row ) {
			$evidence[ (int) $row->claim_id ][] = $row;
		}
		$result = array();
		foreach ( $claims as $claim ) {
			$claim->evidence                    = $evidence[ (int) $claim->id ] ?? array();
			$result[ (int) $claim->event_id ][] = $claim;
		}
		return $result;
	}

	/**
	 * Removes claims, evidence and check logs of events that no longer exist.
	 */
	public static function delete_orphans(): void {
		global $wpdb;
		$events   = Schema::table( 'events' );
		$claims   = Schema::table( 'claims' );
		$evidence = Schema::table( 'evidence' );
		$checks   = Schema::table( 'checks' );
		$wpdb->query( "DELETE v FROM {$evidence} v LEFT JOIN {$claims} c ON c.id = v.claim_id WHERE c.id IS NULL" );
		$wpdb->query( "DELETE c FROM {$claims} c LEFT JOIN {$events} e ON e.id = c.event_id WHERE e.id IS NULL" );
		$wpdb->query( "DELETE k FROM {$checks} k LEFT JOIN {$events} e ON e.id = k.event_id WHERE e.id IS NULL" );
		$wpdb->query( "DELETE v FROM {$evidence} v LEFT JOIN {$claims} c ON c.id = v.claim_id WHERE c.id IS NULL" );
	}

	/**
	 * Decoded details of checks.
	 *
	 * @param int[] $check_ids Check ids.
	 * @return array<int,array<string,mixed>> By check id.
	 */
	public static function check_details( array $check_ids ): array {
		global $wpdb;
		$check_ids = array_filter( array_map( 'intval', $check_ids ) );
		if ( ! $check_ids ) {
			return array();
		}
		$table  = Schema::table( 'checks' );
		$list   = implode( ',', $check_ids );
		$result = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, details FROM {$table} WHERE id IN ({$list})" ) as $row ) {
			$result[ (int) $row->id ] = (array) json_decode( (string) $row->details, true );
		}
		return $result;
	}

	/**
	 * Events without a post yet, or with new articles since their post was
	 * written, active after a time, with enough media or an official rating.
	 *
	 * @param int $since          Unix time.
	 * @param int $min_publishers Minimum number of media.
	 * @param bool $checked_only  Only events that were checked already.
	 * @param int  $limit         Rows.
	 * @return object[]
	 */
	public static function events_to_publish( int $since, int $min_publishers, bool $checked_only = false, int $limit = 200 ): array {
		global $wpdb;
		$events = Schema::table( 'events' );
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.* FROM {$events} e LEFT JOIN {$wpdb->postmeta} m ON m.post_id = e.post_id AND m.meta_key = '_fc_article_count'
				WHERE e.last_at > %d AND ( e.publisher_count >= %d OR e.rating = 'official' OR e.breaking_at > 0 )
				AND ( e.post_id = 0 OR m.meta_value IS NULL OR CAST(m.meta_value AS UNSIGNED) <> e.article_count )
				AND ( %d = 0 OR e.checked_at > 0 )
				ORDER BY e.last_at DESC LIMIT %d",
				$since,
				$min_publishers,
				$checked_only ? 1 : 0,
				$limit
			)
		);
	}

	/**
	 * Breaking events with a post but without a check (provisional posts).
	 *
	 * @param int $since  Breaking since (oldest).
	 * @param int $before Breaking before (newest).
	 * @return object[]
	 */
	public static function provisional_breaking( int $since, int $before ): array {
		global $wpdb;
		$table = Schema::table( 'events' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE breaking_at > %d AND breaking_at <= %d AND post_id > 0 AND title = '' ORDER BY breaking_at DESC LIMIT 100", $since, $before ) );
	}

	/**
	 * Events without the title of a check (a headline in the source language may be stored), newest first.
	 *
	 * @param int $limit Rows.
	 * @return object[]
	 */
	public static function untitled_events( int $limit = 500 ): array {
		global $wpdb;
		$table = Schema::table( 'events' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE title = '' ORDER BY last_at DESC LIMIT %d", $limit ) );
	}

	/**
	 * Recomputes counts and times of events from all their articles (not only
	 * those inside the grouping window).
	 *
	 * @param int[] $event_ids Event ids.
	 */
	public static function refresh_event_stats( array $event_ids ): void {
		global $wpdb;
		$event_ids = array_filter( array_map( 'intval', $event_ids ) );
		if ( ! $event_ids ) {
			return;
		}
		$events   = Schema::table( 'events' );
		$articles = Schema::table( 'articles' );
		foreach ( array_chunk( $event_ids, 500 ) as $chunk ) {
			$list = implode( ',', $chunk );
			$wpdb->query(
				"UPDATE {$events} e JOIN (
					SELECT event_id, COUNT(*) AS n, COUNT(DISTINCT publisher) AS p,
					MIN(IF(published_at > 0, LEAST(first_seen_at, published_at), first_seen_at)) AS f,
					MAX(IF(published_at > 0, LEAST(first_seen_at, published_at), first_seen_at)) AS l
					FROM {$articles} WHERE event_id IN ({$list}) GROUP BY event_id
				) s ON s.event_id = e.id
				SET e.article_count = s.n, e.publisher_count = s.p, e.first_at = s.f, e.last_at = s.l"
			);
		}
	}

	/**
	 * Events with a report after a time that were never breaking news.
	 *
	 * @param int $since Unix time.
	 * @param int $limit Rows.
	 * @return object[]
	 */
	public static function breaking_candidates( int $since, int $limit = 100 ): array {
		global $wpdb;
		$events = Schema::table( 'events' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$events} WHERE last_at > %d AND breaking_at = 0 ORDER BY last_at DESC LIMIT %d", $since, $limit ) );
	}

	/**
	 * Breaking events marked after a time, newest first.
	 *
	 * @param int $since Unix time.
	 * @return object[] Rows with id, headline, breaking_at, breaking_reason, post_id.
	 */
	public static function breaking_since( int $since ): array {
		global $wpdb;
		$events = Schema::table( 'events' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, headline, breaking_at, breaking_reason, post_id FROM {$events} WHERE breaking_at > %d ORDER BY breaking_at DESC", $since ) );
	}

	/**
	 * Events whose alerts have all expired.
	 *
	 * An event stays alive while one of its reports has no expiry or a later one.
	 *
	 * @param int[] $event_ids Event ids.
	 * @param int   $now       Current time.
	 * @return int[]
	 */
	public static function expired_event_ids( array $event_ids, int $now ): array {
		global $wpdb;
		$event_ids = array_filter( array_map( 'intval', $event_ids ) );
		if ( ! $event_ids ) {
			return array();
		}
		$articles = Schema::table( 'articles' );
		$list     = implode( ',', $event_ids );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT event_id FROM {$articles} WHERE event_id IN ({$list}) GROUP BY event_id HAVING MIN(expires_at) > 0 AND MAX(expires_at) <= %d", $now ) ) );
	}

	/**
	 * Posts of events whose alerts have all expired.
	 *
	 * @param int   $now      Current time.
	 * @param int[] $post_ids Restrict to these posts (empty means all).
	 * @return int[]
	 */
	public static function expired_posts( int $now, array $post_ids = array() ): array {
		global $wpdb;
		$events   = Schema::table( 'events' );
		$articles = Schema::table( 'articles' );
		$post_ids = array_filter( array_map( 'intval', $post_ids ) );
		$where    = 'e.post_id > 0';
		if ( $post_ids ) {
			$where .= ' AND e.post_id IN (' . implode( ',', $post_ids ) . ')';
		}
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT e.post_id FROM {$events} e INNER JOIN {$articles} a ON a.event_id = e.id WHERE {$where} GROUP BY e.id, e.post_id HAVING MIN(a.expires_at) > 0 AND MAX(a.expires_at) <= %d", $now ) ) );
	}
}
