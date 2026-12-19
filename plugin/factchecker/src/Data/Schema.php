<?php
/**
 * Own tables: articles, events and model decisions for article pairs.
 *
 * @package Factchecker
 */

namespace Factchecker\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the tables with dbDelta.
 */
final class Schema {

	public const VERSION = '1';
	public const OPTION  = 'factchecker_db_version';

	/**
	 * Table name with prefix.
	 *
	 * @param string $name articles, events or pairs.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'fc_' . $name;
	}

	/**
	 * Installs or upgrades when the stored version differs.
	 */
	public static function maybe_install(): void {
		if ( get_option( self::OPTION ) !== self::VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates or upgrades all tables.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset  = $wpdb->get_charset_collate();
		$articles = self::table( 'articles' );
		$events   = self::table( 'events' );
		$pairs    = self::table( 'pairs' );
		dbDelta(
			"CREATE TABLE {$articles} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uid char(24) NOT NULL,
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  publisher varchar(190) NOT NULL DEFAULT '',
  url text NOT NULL,
  title text NOT NULL,
  rss_text mediumtext NOT NULL,
  text mediumtext NOT NULL,
  text_origin varchar(20) NOT NULL DEFAULT 'rss',
  fetch_status varchar(30) NOT NULL DEFAULT '',
  fetch_attempt_at int(10) unsigned NOT NULL DEFAULT 0,
  published_at int(10) unsigned NOT NULL DEFAULT 0,
  first_seen_at int(10) unsigned NOT NULL DEFAULT 0,
  updated_at int(10) unsigned NOT NULL DEFAULT 0,
  event_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY uid (uid),
  KEY source_id (source_id),
  KEY event_id (event_id),
  KEY first_seen_at (first_seen_at)
) {$charset};
CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  headline text NOT NULL,
  first_at int(10) unsigned NOT NULL DEFAULT 0,
  last_at int(10) unsigned NOT NULL DEFAULT 0,
  article_count int(10) unsigned NOT NULL DEFAULT 0,
  publisher_count int(10) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'new',
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY last_at (last_at),
  KEY status (status)
) {$charset};
CREATE TABLE {$pairs} (
  pair_key varchar(64) NOT NULL,
  same tinyint(1) NOT NULL DEFAULT 0,
  model varchar(190) NOT NULL DEFAULT '',
  decided_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (pair_key)
) {$charset};"
		);
		update_option( self::OPTION, self::VERSION );
	}

	/**
	 * Removes all tables and options (uninstall).
	 */
	public static function drop(): void {
		global $wpdb;
		foreach ( array( 'articles', 'events', 'pairs' ) as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table( $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- fixed table names.
		}
		delete_option( self::OPTION );
	}
}
