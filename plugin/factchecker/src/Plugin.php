<?php
/**
 * Plugin bootstrap.
 *
 * @package Factchecker
 */

namespace Factchecker;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin's components into WordPress.
 */
final class Plugin {

	/**
	 * Registers hooks once WordPress has loaded all plugins.
	 */
	public static function boot(): void {
		add_action( 'init', array( Sources\SourcePostType::class, 'register' ) );
		Data\Schema::maybe_install();
		Run\Triggers::register();
		Fetch\Fetcher::register();
		Grouping\Grouper::register();
		Check\CheckStage::register();
		Breaking\BreakingStage::register();
		Breaking\Banner::register();
		Publish\Publisher::register();
		Update\GitHubUpdater::register();
		if ( is_admin() ) {
			Admin\EventsPage::register();
			Admin\SourcesAdmin::register();
			Admin\AiSettingsPage::register();
			Admin\SettingsPage::register();
		}
	}

	/**
	 * Runs on plugin activation.
	 */
	public static function activate(): void {
		Sources\SourcePostType::register();
		Data\Schema::install();
		flush_rewrite_rules();
	}

	/**
	 * Runs on plugin deactivation.
	 */
	public static function deactivate(): void {
		flush_rewrite_rules();
	}
}
