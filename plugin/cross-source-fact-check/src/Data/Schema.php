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

	public const VERSION = '13';
	public const OPTION  = 'factchecker_db_version';

	/**
	 * Table name with prefix.
	 *
	 * @param string $name articles, events, pairs, checks, claims, evidence, claim_reviews, claim_log, stats, stat_pairs, stat_claims, stat_clusters or stat_report.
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
		$charset     = $wpdb->get_charset_collate();
		$articles    = self::table( 'articles' );
		$events      = self::table( 'events' );
		$pairs       = self::table( 'pairs' );
		$claims      = self::table( 'claims' );
		$evidence    = self::table( 'evidence' );
		$reviews     = self::table( 'claim_reviews' );
		$log         = self::table( 'claim_log' );
		$checks      = self::table( 'checks' );
		$stats       = self::table( 'stats' );
		$pairs_st    = self::table( 'stat_pairs' );
		$claims_st   = self::table( 'stat_claims' );
		$clusters_st = self::table( 'stat_clusters' );
		$report_st   = self::table( 'stat_report' );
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
  image_url text NOT NULL,
  categories text NOT NULL,
  alert_breaking tinyint(1) NOT NULL DEFAULT 0,
  expires_at int(10) unsigned NOT NULL DEFAULT 0,
  geo varchar(60) NOT NULL DEFAULT '',
  fetch_status varchar(30) NOT NULL DEFAULT '',
  fetch_attempt_at int(10) unsigned NOT NULL DEFAULT 0,
  published_at int(10) unsigned NOT NULL DEFAULT 0,
  first_seen_at int(10) unsigned NOT NULL DEFAULT 0,
  updated_at int(10) unsigned NOT NULL DEFAULT 0,
  event_id bigint(20) unsigned NOT NULL DEFAULT 0,
  confirm_event bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY uid (uid),
  KEY source_id (source_id),
  KEY event_id (event_id),
  KEY confirm_event (confirm_event),
  KEY expires_at (expires_at),
  KEY first_seen_at (first_seen_at)
) {$charset};
CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  headline text NOT NULL,
  title text NOT NULL,
  first_at int(10) unsigned NOT NULL DEFAULT 0,
  last_at int(10) unsigned NOT NULL DEFAULT 0,
  article_count int(10) unsigned NOT NULL DEFAULT 0,
  publisher_count int(10) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'new',
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at int(10) unsigned NOT NULL DEFAULT 0,
  rating varchar(20) NOT NULL DEFAULT '',
  summary text NOT NULL,
  checked_at int(10) unsigned NOT NULL DEFAULT 0,
  checked_count int(10) unsigned NOT NULL DEFAULT 0,
  check_id bigint(20) unsigned NOT NULL DEFAULT 0,
  breaking_at int(10) unsigned NOT NULL DEFAULT 0,
  breaking_reason varchar(20) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY last_at (last_at),
  KEY breaking_at (breaking_at),
  KEY status (status)
) {$charset};
CREATE TABLE {$pairs} (
  pair_key varchar(64) NOT NULL,
  same tinyint(1) NOT NULL DEFAULT 0,
  model varchar(190) NOT NULL DEFAULT '',
  decided_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (pair_key)
) {$charset};
CREATE TABLE {$checks} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id bigint(20) unsigned NOT NULL DEFAULT 0,
  provider varchar(40) NOT NULL DEFAULT '',
  model varchar(190) NOT NULL DEFAULT '',
  started_at int(10) unsigned NOT NULL DEFAULT 0,
  duration_ms int(10) unsigned NOT NULL DEFAULT 0,
  rounds tinyint(3) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT '',
  rating varchar(20) NOT NULL DEFAULT '',
  article_count int(10) unsigned NOT NULL DEFAULT 0,
  details mediumtext NOT NULL,
  error text NOT NULL,
  PRIMARY KEY  (id),
  KEY event_id (event_id),
  KEY started_at (started_at)
) {$charset};
CREATE TABLE {$claims} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  check_id bigint(20) unsigned NOT NULL DEFAULT 0,
  event_id bigint(20) unsigned NOT NULL DEFAULT 0,
  position tinyint(3) unsigned NOT NULL DEFAULT 0,
  claim text NOT NULL,
  kind varchar(20) NOT NULL DEFAULT '',
  rating varchar(20) NOT NULL DEFAULT '',
  flags varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY check_id (check_id),
  KEY event_id (event_id)
) {$charset};
CREATE TABLE {$evidence} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  claim_id bigint(20) unsigned NOT NULL DEFAULT 0,
  article_id bigint(20) unsigned NOT NULL DEFAULT 0,
  stance varchar(20) NOT NULL DEFAULT '',
  quote text NOT NULL,
  PRIMARY KEY  (id),
  KEY claim_id (claim_id)
) {$charset};
CREATE TABLE {$reviews} (
  claim_key char(64) NOT NULL,
  event_id bigint(20) unsigned NOT NULL DEFAULT 0,
  claim text NOT NULL,
  verdict varchar(20) NOT NULL DEFAULT '',
  note text NOT NULL,
  hidden tinyint(1) NOT NULL DEFAULT 0,
  hide_reason text NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (claim_key),
  KEY event_id (event_id)
) {$charset};
CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id bigint(20) unsigned NOT NULL DEFAULT 0,
  claim_key char(64) NOT NULL DEFAULT '',
  claim text NOT NULL,
  action varchar(20) NOT NULL DEFAULT '',
  verdict varchar(20) NOT NULL DEFAULT '',
  reason text NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY event_id (event_id),
  KEY created_at (created_at)
) {$charset};
CREATE TABLE {$stats} (
  day date NOT NULL,
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  ressort varchar(60) NOT NULL DEFAULT '',
  publisher varchar(190) NOT NULL DEFAULT '',
  articles int(10) unsigned NOT NULL DEFAULT 0,
  full_text int(10) unsigned NOT NULL DEFAULT 0,
  teaser int(10) unsigned NOT NULL DEFAULT 0,
  meta int(10) unsigned NOT NULL DEFAULT 0,
  checked int(10) unsigned NOT NULL DEFAULT 0,
  templates int(10) unsigned NOT NULL DEFAULT 0,
  derived int(10) unsigned NOT NULL DEFAULT 0,
  events int(10) unsigned NOT NULL DEFAULT 0,
  firsts int(10) unsigned NOT NULL DEFAULT 0,
  lags text NOT NULL,
  supports int(10) unsigned NOT NULL DEFAULT 0,
  confirmed int(10) unsigned NOT NULL DEFAULT 0,
  contradicted int(10) unsigned NOT NULL DEFAULT 0,
  disputes int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,source_id,ressort),
  KEY source_id (source_id)
) {$charset};
CREATE TABLE {$pairs_st} (
  day date NOT NULL,
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  from_id bigint(20) unsigned NOT NULL DEFAULT 0,
  n int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,source_id,from_id),
  KEY from_id (from_id)
) {$charset};
CREATE TABLE {$claims_st} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  day date NOT NULL,
  ressort varchar(60) NOT NULL DEFAULT '',
  event_id bigint(20) unsigned NOT NULL DEFAULT 0,
  check_id bigint(20) unsigned NOT NULL DEFAULT 0,
  claim_key char(64) NOT NULL DEFAULT '',
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  rating varchar(20) NOT NULL DEFAULT '',
  stance varchar(20) NOT NULL DEFAULT '',
  quote_found tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY day_source (day,source_id),
  KEY event_id (event_id),
  KEY claim_key (claim_key)
) {$charset};
CREATE TABLE {$clusters_st} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  day date NOT NULL,
  ressort varchar(60) NOT NULL DEFAULT '',
  event_id bigint(20) unsigned NOT NULL DEFAULT 0,
  check_id bigint(20) unsigned NOT NULL DEFAULT 0,
  article_id bigint(20) unsigned NOT NULL DEFAULT 0,
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  publisher varchar(190) NOT NULL DEFAULT '',
  cluster_no int(10) unsigned NOT NULL DEFAULT 0,
  published_at int(10) unsigned NOT NULL DEFAULT 0,
  first_seen_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY event_article (event_id,article_id),
  KEY day_source (day,source_id),
  KEY event_cluster (event_id,cluster_no)
) {$charset};
CREATE TABLE {$report_st} (
  period smallint(5) unsigned NOT NULL DEFAULT 0,
  ressort varchar(60) NOT NULL DEFAULT '',
  source_id bigint(20) unsigned NOT NULL DEFAULT 0,
  publisher varchar(190) NOT NULL DEFAULT '',
  articles int(10) unsigned NOT NULL DEFAULT 0,
  full_text int(10) unsigned NOT NULL DEFAULT 0,
  teaser int(10) unsigned NOT NULL DEFAULT 0,
  meta int(10) unsigned NOT NULL DEFAULT 0,
  checked int(10) unsigned NOT NULL DEFAULT 0,
  templates int(10) unsigned NOT NULL DEFAULT 0,
  derived int(10) unsigned NOT NULL DEFAULT 0,
  events int(10) unsigned NOT NULL DEFAULT 0,
  firsts int(10) unsigned NOT NULL DEFAULT 0,
  lags text NOT NULL,
  supports int(10) unsigned NOT NULL DEFAULT 0,
  confirmed int(10) unsigned NOT NULL DEFAULT 0,
  contradicted int(10) unsigned NOT NULL DEFAULT 0,
  disputes int(10) unsigned NOT NULL DEFAULT 0,
  generated_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (period,ressort,source_id),
  KEY source_id (source_id)
) {$charset};"
		);
		update_option( self::OPTION, self::VERSION );
	}

	/**
	 * Removes all tables and options (uninstall).
	 */
	public static function drop(): void {
		global $wpdb;
		foreach ( array( 'articles', 'events', 'pairs', 'checks', 'claims', 'evidence', 'claim_reviews', 'claim_log', 'stats', 'stat_pairs', 'stat_claims', 'stat_clusters', 'stat_report' ) as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table( $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- fixed table names.
		}
		delete_option( self::OPTION );
	}
}
