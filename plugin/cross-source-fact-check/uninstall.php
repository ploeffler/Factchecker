<?php
/**
 * Removes the plugin's tables and settings when the plugin is deleted.
 * Sources (fc_source posts) and published posts stay.
 *
 * @package Factchecker
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
foreach ( array( 'articles', 'events', 'pairs', 'checks', 'claims', 'evidence' ) as $factchecker_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'fc_' . $factchecker_table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- fixed table names.
}
delete_option( 'factchecker_db_version' );
delete_option( 'factchecker_last_fetch_summary' );
delete_option( 'factchecker_last_group_summary' );
delete_option( 'factchecker_last_check_summary' );
delete_option( 'factchecker_last_publish_summary' );
delete_option( 'factchecker_last_breaking_summary' );
delete_option( 'factchecker_claimreview' );
delete_option( 'factchecker_target_language' );
delete_option( 'factchecker_filter_rules' );
delete_option( 'factchecker_image_mode' );
delete_option( 'factchecker_image_ai_per_day' );
delete_option( 'factchecker_image_default' );
delete_option( 'factchecker_image_ai_count' );
foreach ( array( 'factchecker_ai_active', 'factchecker_mcp_usage', 'factchecker_connections', 'factchecker_connections_migrated', 'factchecker_connection_usage', 'factchecker_connection_status', 'factchecker_currency', 'factchecker_currency_rates', 'factchecker_openhands_pending', 'factchecker_provider_checks', 'factchecker_mirror_queue', 'factchecker_mirror_state', 'factchecker_mirror_terms', 'factchecker_mirror_plugin', 'factchecker_repair', 'factchecker_repair_tasks', 'factchecker_title_max', 'factchecker_display_style' ) as $factchecker_connection_option ) {
	delete_option( $factchecker_connection_option );
}
foreach ( array( 'rating', 'sources', 'basis', 'status', 'topics' ) as $factchecker_sidebar_part ) {
	delete_option( 'widget_factchecker_' . $factchecker_sidebar_part );
}
wp_clear_scheduled_hook( 'factchecker_mirror_run' );
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_fc\\_mirror\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixed key prefix of the display instance links.
