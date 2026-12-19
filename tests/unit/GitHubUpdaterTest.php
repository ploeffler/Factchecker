<?php

namespace Factchecker\Tests;

use Factchecker\Update\GitHubUpdater;
use PHPUnit\Framework\TestCase;

final class GitHubUpdaterTest extends TestCase {

	private function release( array $overrides = array() ): array {
		return array_merge(
			array(
				'tag_name'     => 'v1.2.0',
				'html_url'     => 'https://github.com/ploeffler/Factchecker/releases/tag/v1.2.0',
				'body'         => 'Neu',
				'published_at' => '2026-12-19T10:00:00Z',
				'assets'       => array(
					array( 'name' => 'source.tar.gz', 'browser_download_url' => 'https://example.com/src' ),
					array( 'name' => 'cross-source-fact-check.zip', 'browser_download_url' => 'https://example.com/cross-source-fact-check.zip' ),
				),
			),
			$overrides
		);
	}

	public function test_reads_version_and_zip_asset(): void {
		$parsed = GitHubUpdater::parse_release( $this->release() );
		$this->assertSame( '1.2.0', $parsed['version'] );
		$this->assertSame( 'https://example.com/cross-source-fact-check.zip', $parsed['package'] );
	}

	public function test_ignores_release_without_zip(): void {
		$this->assertNull( GitHubUpdater::parse_release( $this->release( array( 'assets' => array() ) ) ) );
	}

	public function test_ignores_prereleases_and_drafts(): void {
		$this->assertNull( GitHubUpdater::parse_release( $this->release( array( 'prerelease' => true ) ) ) );
		$this->assertNull( GitHubUpdater::parse_release( $this->release( array( 'draft' => true ) ) ) );
	}
}
