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
		Run\Triggers::register();
		Update\GitHubUpdater::register();
		if ( is_admin() ) {
			Admin\AiSettingsPage::register();
		}
	}

	/**
	 * Runs on plugin activation.
	 */
	public static function activate(): void {
		Sources\SourcePostType::register();
		flush_rewrite_rules();
	}

	/**
	 * Runs on plugin deactivation.
	 */
	public static function deactivate(): void {
		flush_rewrite_rules();
	}
}
