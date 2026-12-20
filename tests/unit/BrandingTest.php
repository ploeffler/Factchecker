<?php
namespace Factchecker\Tests;

use Factchecker\Admin\Branding;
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

	public function test_updater_icons_point_to_the_repo_assets(): void {
		$icons = GitHubUpdater::icons();
		$this->assertStringEndsWith( '/assets/icon-128x128.png', $icons['1x'] );
		$this->assertStringEndsWith( '/assets/icon-256x256.png', $icons['2x'] );
	}
}
