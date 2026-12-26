<?php
/**
 * Logo and menu icon of the plugin.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Brand elements for the admin screens.
 */
final class Branding {

	/**
	 * Single-colour mark for the admin menu. WordPress recolours it to the admin colour scheme.
	 */
	private const MENU_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 256 256"><g fill="black"><path fill-rule="evenodd" d="M128 18 223 73v110L128 238 33 183V73zm0 22L52 84v88l76 44 76-44V84z"/><circle cx="128" cy="128" r="46"/></g><path d="M108 130l16 16 30-36" fill="none" stroke="white" stroke-width="14" stroke-linecap="round" stroke-linejoin="round"/></svg>';

	/**
	 * Menu icon as data URI.
	 */
	public static function menu_icon(): string {
		return 'data:image/svg+xml;base64,' . base64_encode( self::MENU_SVG ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Static SVG, the format WordPress expects for menu icons.
	}

	/**
	 * Page heading with the logo mark.
	 *
	 * @param string $title Already translated title.
	 */
	public static function heading( string $title ): void {
		$logo = plugins_url( 'assets/logo-mark.svg', FACTCHECKER_FILE );
		echo '<h1 class="factchecker-title"><img src="' . esc_url( $logo ) . '" alt="" width="32" height="32" style="vertical-align:middle;margin-right:8px"> ' . esc_html( $title ) . '</h1>';
	}

	/**
	 * Source list in the top bar. The folder screen belongs to this work area
	 * and is linked from the source list instead of having its own tab (#489).
	 */
	private const SOURCES_KEY = 'edit.php?post_type=' . \Factchecker\Sources\SourcePostType::NAME;

	/**
	 * Folder screen; stays in the left menu and is linked from the source list (#489).
	 */
	private const FOLDERS_KEY = 'edit-tags.php?taxonomy=' . \Factchecker\Sources\Folders::TAXONOMY . '&post_type=' . \Factchecker\Sources\SourcePostType::NAME;

	/**
	 * Work areas of the plugin: slug or admin URL => label.
	 *
	 * This is the top link bar. The reference pages (How it works, Source
	 * evaluation) are not work areas and stay in the left menu only; see
	 * reference_pages(). The left menu shows all areas. That difference is
	 * deliberate (#492), not an oversight. Folders share the source area and
	 * have no tab of their own (#489).
	 *
	 * @return array<string,string>
	 */
	public static function pages(): array {
		$pages = array(
			EventsPage::SLUG            => __( 'Events', 'cross-source-fact-check' ),
			self::SOURCES_KEY           => __( 'Sources & folders', 'cross-source-fact-check' ),
			SourcesAdmin::IMPORT_SLUG   => __( 'Import / export', 'cross-source-fact-check' ),
			ConnectionsPage::SLUG       => __( 'Connections', 'cross-source-fact-check' ),
			ConnectionsPage::COSTS_SLUG => __( 'Costs', 'cross-source-fact-check' ),
			SettingsPage::SLUG          => __( 'Settings', 'cross-source-fact-check' ),
		);
		if ( \Factchecker\Maintenance\Reset::enabled() ) {
			$pages[ ResetPage::SLUG ] = __( 'Reset', 'cross-source-fact-check' );
		}
		return $pages;
	}

	/**
	 * Reference pages that appear only in the left menu.
	 *
	 * Kept out of pages() on purpose (#492): the top bar lists the work areas,
	 * the left menu lists every area. The nav points here with a short note so
	 * the difference stays visible instead of looking unfinished.
	 *
	 * @return array<string,string>
	 */
	public static function reference_pages(): array {
		return array(
			HelpPage::SLUG  => __( 'How it works', 'cross-source-fact-check' ),
			StatsPage::SLUG => __( 'Source evaluation', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Link bar with the work areas, shown on each of them.
	 *
	 * The reference pages are linked separately at the end, so the bar says
	 * what it is: the work areas, not every page of the plugin.
	 *
	 * @param string $current Key of the current page, as in pages().
	 */
	public static function nav( string $current ): void {
		echo '<nav class="fc-nav" aria-label="' . esc_attr__( 'Factchecker', 'cross-source-fact-check' ) . '">';
		// Screen-reader name only: as visible text it sat in the tab row like an empty tab.
		echo '<span class="fc-nav__label screen-reader-text">' . esc_html__( 'Work areas', 'cross-source-fact-check' ) . '</span>';
		foreach ( self::pages() as $key => $label ) {
			echo '<a href="' . esc_url( self::url( $key ) ) . '"' . ( $key === $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		$links = array();
		foreach ( self::reference_pages() as $key => $label ) {
			$links[] = '<a href="' . esc_url( self::url( $key ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '<span class="fc-nav__note">' . esc_html__( 'For reference in the left menu:', 'cross-source-fact-check' ) . ' ' . implode( ' · ', $links ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- links escaped above.
		echo '</nav>';
	}

	/**
	 * Admin URL of a key from pages() or reference_pages().
	 *
	 * @param string $key Page slug or admin path.
	 */
	private static function url( string $key ): string {
		return false !== strpos( $key, '.php' ) ? admin_url( $key ) : admin_url( 'admin.php?page=' . $key );
	}

	/**
	 * Shows the link bar above the source list and the folder screens.
	 */
	public static function register(): void {
		add_action( 'in_admin_header', array( self::class, 'screen_nav' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
	}

	/**
	 * Marks the plugin's screens in the body class, so the styles can address them
	 * without touching the WordPress shell of other pages.
	 *
	 * @param string $classes Space-separated body classes.
	 */
	public static function body_class( string $classes ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return self::body_class_for( $screen, $classes );
	}

	/**
	 * Body classes for one screen; separate from body_class() so it needs no WordPress.
	 *
	 * @param object|null $screen  Screen with id and post_type, null outside the admin.
	 * @param string      $classes Space-separated body classes.
	 */
	public static function body_class_for( ?object $screen, string $classes ): string {
		$area = self::area( $screen );
		if ( '' === $area ) {
			return trim( $classes );
		}
		return trim( $classes . ' fc-admin fc-area-' . $area );
	}

	/**
	 * Core area of a screen: settings, sources, connections, events, stats, reset or help.
	 *
	 * @param object|null $screen Screen with id and post_type, null outside the admin.
	 */
	public static function area( ?object $screen ): string {
		if ( ! $screen ) {
			return '';
		}
		if ( \Factchecker\Sources\SourcePostType::NAME === (string) ( $screen->post_type ?? '' ) ) {
			return 'sources';
		}
		$id    = (string) ( $screen->id ?? '' );
		$pages = array(
			SettingsPage::SLUG          => 'settings',
			ConnectionsPage::SLUG       => 'connections',
			ConnectionsPage::COSTS_SLUG => 'connections',
			SourcesAdmin::IMPORT_SLUG   => 'sources',
			StatsPage::SLUG             => 'stats',
			ResetPage::SLUG             => 'reset',
			HelpPage::SLUG              => 'help',
			EventsPage::SLUG            => 'events',
		);
		foreach ( $pages as $page => $area ) {
			if ( '' !== $page && substr( $id, -strlen( $page ) ) === $page ) {
				return $area;
			}
		}
		return '';
	}

	/**
	 * Areas whose data tables turn into one block per row on narrow screens.
	 */
	public const STACKED = array( 'events', 'stats' );

	/**
	 * Style of the link bar on the plugin's screens.
	 */
	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && ( \Factchecker\Sources\SourcePostType::NAME === $screen->post_type || false !== strpos( (string) $screen->id, 'factchecker' ) ) ) {
			wp_enqueue_style( 'factchecker-admin', plugins_url( 'assets/admin.css', FACTCHECKER_FILE ), array(), FACTCHECKER_VERSION );
			if ( in_array( self::area( $screen ), self::STACKED, true ) ) {
				wp_enqueue_script( 'factchecker-admin-tables', plugins_url( 'assets/admin-tables.js', FACTCHECKER_FILE ), array(), FACTCHECKER_VERSION, true );
			}
		}
	}

	/**
	 * Title and link bar on the WordPress list screens of sources and folders.
	 *
	 * Both screens belong to one work area (#489): the bar marks "Sources & folders"
	 * as current on both, and the folder screen is linked from the source list.
	 */
	public static function screen_nav(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || \Factchecker\Sources\SourcePostType::NAME !== (string) ( $screen->post_type ?? '' ) ) {
			return;
		}
		$base    = (string) ( $screen->base ?? '' );
		$folders = 'edit-tags' === $base;
		if ( 'edit' !== $base && ! $folders ) {
			return;
		}
		if ( $folders && \Factchecker\Sources\Folders::TAXONOMY !== (string) ( $screen->taxonomy ?? '' ) ) {
			return;
		}
		echo '<div class="fc-nav-wrap">';
		self::heading( $folders ? __( 'Folders', 'cross-source-fact-check' ) : __( 'Sources & folders', 'cross-source-fact-check' ) );
		self::nav( self::SOURCES_KEY );
		if ( ! $folders ) {
			echo '<p class="fc-nav__more"><a href="' . esc_url( admin_url( self::FOLDERS_KEY ) ) . '">' . esc_html__( 'Manage folders', 'cross-source-fact-check' ) . '</a></p>';
		}
		echo '</div>';
	}
}
