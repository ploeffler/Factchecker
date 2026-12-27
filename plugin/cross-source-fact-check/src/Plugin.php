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
		Lang\LocaleFallback::register();
		add_action( 'init', array( self::class, 'load_textdomain' ), 0 );
		add_action( 'init', array( Sources\SourcePostType::class, 'register' ) );
		add_action( 'init', array( Sources\Folders::class, 'register' ) );
		Data\Schema::maybe_install();
		AI\Registry::register();
		Connections\Repository::register();
		Connectors\Repository::register();
		Fetch\Providers::register();
		Mirror\Display::register();
		Mirror\Queue::register();
		Mirror\Receiver::register();
		Mirror\Translations::register();
		Mirror\Pickup::register();
		Mirror\Puller::register();
		Mirror\Reconcile::register();
		Stats\Nightly::register();
		Stats\Evaluation::register();
		Stats\SourceQualityCommand::register();
		Run\Triggers::register();
		Fetch\Fetcher::register();
		Fetch\TextPriority::register();
		Grouping\Grouper::register();
		Check\CheckStage::register();
		Breaking\BreakingStage::register();
		Breaking\Banner::register();
		Breaking\Ticker::register();
		Keywords\TopKeywords::register();
		Display\Limits::register();
		Display\Dedupe::register();
		Display\SourceArchive::register();
		Focus\Focus::register();
		Related\Related::register();
		Focus\Page::register();
		Focus\FocusList::register();
		Display\HomeFeed::register();
		Frontend\BlocksyHome::register();
		Frontend\BlocksyPost::register();
		Frontend\BlocksyHeader::register();
		Frontend\HeaderAmpel::register();
		Focus\Menu::register();
		Focus\Suggest::register();
		Focus\Reassign::register();
		Focus\Proposals::register();
		Focus\Description::register();
		Focus\DescribeNow::register();
		add_filter( 'factchecker_repair_tasks', array( Keywords\Tags::class, 'add_task' ) );
		add_filter( 'factchecker_repair_run_tags', static fn( $count, $apply ) => Keywords\Tags::run( (bool) $apply ), 10, 2 );
		Publish\Publisher::register();
		Publish\Backfill::register();
		Publish\Repair::register();
		Publish\StoryRepair::register();
		Publish\ImageRepair::register();
		Publish\ImageButton::register();
		Publish\TitleRepair::register();
		Publish\Rights::register();
		Publish\Approvals::register();
		Display\Frontend::register();
		Display\Confirmations::register();
		Display\EventList::register();
		Display\Sidebar::register();
		Help\View::register();
		// The GitHub and Docker builds update themselves from GitHub releases;
		// the WordPress.org build ships without this class and updates from there.
		if ( class_exists( Update\GitHubUpdater::class ) ) {
			Update\GitHubUpdater::register();
		}
		if ( is_admin() ) {
			Admin\Branding::register();
			Admin\EventsPage::register();
			Admin\StatsPage::register();
			Admin\SourcesAdmin::register();
			Admin\SourcesDrawer::register();
			Admin\WebSourcesAdmin::register();
			Admin\ConnectionsPage::register();
			Admin\SettingsPage::register();
			Admin\ResetPage::register();
			Admin\HelpPage::register();
		}
		Api\Hooks::register();
		Api\Rest::register();
		Api\Jobs::register();
		/**
		 * Fires when Factchecker is ready; other plugins start their integration here.
		 *
		 * @param string $api_version Version of the interface (FACTCHECKER_API_VERSION).
		 */
		do_action( 'factchecker_loaded', FACTCHECKER_API_VERSION );
	}

	/**
	 * Loads the bundled translations (WordPress.org language packs take precedence).
	 */
	public static function load_textdomain(): void {
		load_plugin_textdomain( 'cross-source-fact-check', false, dirname( plugin_basename( FACTCHECKER_FILE ) ) . '/languages' );
	}

	/**
	 * Loads the plugin's translation file of a given locale, if it ships one.
	 *
	 * @param string $locale Locale such as fr_FR.
	 */
	public static function load_textdomain_for( string $locale ): void {
		unload_textdomain( 'cross-source-fact-check' );
		$file = Lang\LocaleFallback::mofile( FACTCHECKER_DIR . 'languages/cross-source-fact-check-' . $locale . '.mo', 'cross-source-fact-check' );
		if ( preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?$/', $locale ) && is_readable( $file ) ) {
			load_textdomain( 'cross-source-fact-check', $file );
		}
	}

	/**
	 * Runs on plugin activation.
	 */
	public static function activate(): void {
		Sources\SourcePostType::register();
		Sources\Folders::register();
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
