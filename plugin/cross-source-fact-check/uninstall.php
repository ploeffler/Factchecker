<?php
/**
 * Removes the plugin's tables and settings when the plugin is deleted.
 * Sources (fc_source posts) and published posts stay.
 *
 * @package Factchecker
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
foreach ( array( 'articles', 'events', 'pairs', 'checks', 'claims', 'evidence', 'claim_reviews', 'claim_log', 'stats', 'stat_pairs' ) as $factchecker_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'fc_' . $factchecker_table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- fixed table names.
}
delete_option( 'factchecker_db_version' );
delete_option( 'factchecker_api_usage' );
delete_option( 'factchecker_run_stage' );
foreach ( (array) get_option( 'factchecker_jobs', array() ) as $factchecker_job ) {
	wp_clear_scheduled_hook( 'factchecker_job_tick', array( (string) $factchecker_job ) );
	delete_option( 'factchecker_job_' . $factchecker_job );
	delete_option( 'factchecker_job_' . $factchecker_job . '_used' );
	delete_option( 'factchecker_job_' . $factchecker_job . '_lock' );
}
delete_option( 'factchecker_jobs' );
delete_option( 'factchecker_last_fetch_summary' );
delete_option( 'factchecker_last_group_summary' );
delete_option( 'factchecker_last_check_summary' );
delete_option( 'factchecker_last_publish_summary' );
delete_option( 'factchecker_last_breaking_summary' );
delete_option( 'factchecker_run_log' );
delete_option( 'factchecker_run_trace' );
delete_option( 'factchecker_run_trace_failed' );
delete_transient( 'factchecker_model_limit' );
delete_option( 'factchecker_run_log_limit' );
delete_option( 'factchecker_claimreview' );
delete_option( 'factchecker_target_language' );
delete_option( 'factchecker_filter_rules' );
delete_option( 'factchecker_image_mode' );
delete_option( 'factchecker_image_mode_legacy' );
delete_option( 'factchecker_image_modes_migrated' );
delete_option( 'factchecker_image_stages' );
delete_option( 'factchecker_image_stages_migrated' );
delete_option( 'factchecker_image_ai_per_day' );
delete_option( 'factchecker_image_default' );
delete_option( 'factchecker_image_ai_count' );
foreach ( array( 'factchecker_ai_active', 'factchecker_mcp_usage', 'factchecker_connections', 'factchecker_connections_migrated', 'factchecker_connection_usage', 'factchecker_connection_status', 'factchecker_currency', 'factchecker_currency_rates', 'factchecker_openhands_pending', 'factchecker_openhands_warmup_state', 'factchecker_provider_checks', 'factchecker_mirror_queue', 'factchecker_mirror_state', 'factchecker_mirror_terms', 'factchecker_mirror_plugin', 'factchecker_repair', 'factchecker_redirects', 'factchecker_repair_tasks', 'factchecker_title_max', 'factchecker_display_style', 'factchecker_keyword_aliases', 'factchecker_display_limits', 'factchecker_approval_queue', 'factchecker_focus_base', 'factchecker_source_base', 'factchecker_related', 'factchecker_ai_tokens', 'factchecker_mirror_pull_state', 'factchecker_mirror_reconcile', 'factchecker_stats_state', 'factchecker_source_quality', 'factchecker_how_hidden', 'factchecker_how_extra', 'factchecker_how_pos', 'factchecker_how_contact', 'factchecker_how_page', 'factchecker_breaking_category', 'factchecker_connectors', 'factchecker_connectors_migrated', 'factchecker_connector_usage', 'factchecker_connector_total_limit', 'factchecker_openhands_allowed', 'factchecker_oauth', 'factchecker_focus_ai_run', 'factchecker_focus_menu_max', 'factchecker_focus_description', 'factchecker_focus_describe_run', 'factchecker_breaking_retry_hours', 'factchecker_check_daily_limit', 'factchecker_check_per_run', 'factchecker_reset_job', 'factchecker_reset_log', 'factchecker_test_mode' ) as $factchecker_connection_option ) {
	delete_option( $factchecker_connection_option );
}
foreach ( array( 'rating', 'sources', 'basis', 'status', 'topics', 'related' ) as $factchecker_sidebar_part ) {
	delete_option( 'widget_factchecker_' . $factchecker_sidebar_part );
}
foreach ( array( 'factchecker_mirror_run', 'factchecker_mirror_pull', 'factchecker_mirror_nightly', 'factchecker_stats_nightly', 'factchecker_approval_mail', 'factchecker_focus_ai_batch', 'factchecker_focus_description', 'factchecker_focus_describe_step' ) as $factchecker_hook ) {
	wp_clear_scheduled_hook( $factchecker_hook );
}
// Focus topics and source archive terms (the fc_source posts stay).
foreach ( array( 'fc_focus', 'fc_source' ) as $factchecker_taxonomy ) {
	$factchecker_term_ids = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", $factchecker_taxonomy ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall cleanup.
	foreach ( $factchecker_term_ids as $factchecker_term_id ) {
		$wpdb->delete( $wpdb->termmeta, array( 'term_id' => (int) $factchecker_term_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->term_relationships, array( 'term_taxonomy_id' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s", (int) $factchecker_term_id, $factchecker_taxonomy ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->delete(
			$wpdb->term_taxonomy,
			array(
				'term_id'  => (int) $factchecker_term_id,
				'taxonomy' => $factchecker_taxonomy,
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->terms, array( 'term_id' => (int) $factchecker_term_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( '_fc_lead_source', '_fc_multi', '_fc_approved_by', '_fc_related', '_fc_focus_suggest', '_fc_pulled_image', 'fc_display_limit', '_fc_focus_checked', '_fc_focus_rejected', '_fc_headline_long', '_fc_image_started', '_fc_image_tried', '_fc_image_repair', '_fc_image_after_check', '_fc_lang', '_fc_translation_group', '_fc_slug_provisional', '_fc_retry_done' ) OR meta_key LIKE '\\_fc\\_pulled\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixed keys.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_fc\\_kw\\_%' OR option_name LIKE '\\_transient\\_timeout\\_fc\\_kw\\_%' OR option_name LIKE '\\_transient\\_fc\\_focus\\_stats\\_%' OR option_name LIKE '\\_transient\\_timeout\\_fc\\_focus\\_stats\\_%' OR option_name LIKE '\\_transient\\_factchecker\\_pickup\\_key\\_%' OR option_name LIKE '\\_transient\\_timeout\\_factchecker\\_pickup\\_key\\_%' OR option_name IN ( '_transient_fc_limits_hidden', '_transient_timeout_fc_limits_hidden' )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixed transient names.
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_fc\\_mirror\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixed key prefix of the display instance links.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_factchecker\\_oauth\\_%' OR option_name LIKE '\\_transient\\_timeout\\_factchecker\\_oauth\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixed transient names.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_factchecker\\_focus\\_menu%' OR option_name LIKE '\\_transient\\_timeout\\_factchecker\\_focus\\_menu%' OR option_name LIKE '\\_transient\\_factchecker\\_focus\\_ai\\_%' OR option_name LIKE '\\_transient\\_timeout\\_factchecker\\_focus\\_ai\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fixed transient names.
