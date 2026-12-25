<?php
namespace Factchecker\Tests;

use Factchecker\Admin\Branding;
use Factchecker\Admin\ConnectionsPage;
use Factchecker\Admin\EventsPage;
use Factchecker\Admin\HelpPage;
use Factchecker\Admin\SettingsPage;
use Factchecker\Admin\StatsPage;
use Factchecker\Update\GitHubUpdater;
use PHPUnit\Framework\TestCase;

final class BrandingTest extends TestCase {
	public function test_menu_icon_is_a_valid_svg_data_uri(): void {
		$uri = Branding::menu_icon();
		$this->assertStringStartsWith( 'data:image/svg+xml;base64,', $uri );
		$svg = base64_decode( substr( $uri, strlen( 'data:image/svg+xml;base64,' ) ), true );
		$this->assertNotFalse( simplexml_load_string( $svg ) );
		$this->assertStringNotContainsString( '<script', $svg );
	}

	public function test_top_bar_lists_the_work_areas_and_points_to_the_reference_pages(): void {
		$pages = Branding::pages();
		$this->assertArrayHasKey( EventsPage::SLUG, $pages );
		$this->assertArrayNotHasKey( HelpPage::SLUG, $pages );
		$this->assertArrayNotHasKey( StatsPage::SLUG, $pages );
		$this->assertSame( array( HelpPage::SLUG, StatsPage::SLUG ), array_keys( Branding::reference_pages() ) );

		ob_start();
		Branding::nav( EventsPage::SLUG );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'fc-nav__label', $html );
		$this->assertStringContainsString( 'fc-nav__note', $html );
		$this->assertMatchesRegularExpression( '/<a href="[^"]*page=' . preg_quote( EventsPage::SLUG, '/' ) . '"[^>]*class="current"/', $html );

		$connections = strpos( $html, 'page=' . ConnectionsPage::SLUG );
		$costs       = strpos( $html, 'page=' . ConnectionsPage::COSTS_SLUG );
		$settings    = strpos( $html, 'page=' . SettingsPage::SLUG );
		$this->assertLessThan( $costs, $connections, 'Connections before Costs, like the left menu' );
		$this->assertLessThan( $settings, $costs, 'Costs before Settings, like the left menu' );

		$note = substr( $html, (int) strpos( $html, 'fc-nav__note' ) );
		$this->assertStringContainsString( 'page=' . HelpPage::SLUG, $note );
		$this->assertStringContainsString( 'page=' . StatsPage::SLUG, $note );
	}

	public function test_updater_icons_point_to_the_repo_assets(): void {
		$icons = GitHubUpdater::icons();
		$this->assertStringEndsWith( '/assets/icon-128x128.png', $icons['1x'] );
		$this->assertStringEndsWith( '/assets/icon-256x256.png', $icons['2x'] );
	}
}
