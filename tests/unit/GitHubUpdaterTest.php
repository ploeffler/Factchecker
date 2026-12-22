<?php

namespace Factchecker\Tests;

use Factchecker\Update\GitHubUpdater;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/UpdaterWpStubs.php';

final class GitHubUpdaterTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['fc_wp'] = array(
			'transients' => array(),
			'ttl'        => array(),
			'can'        => true,
			'http'       => null,
			'http_calls' => 0,
			'updates'    => 0,
		);
	}

	private function reply( int $code, $body = array(), array $headers = array() ): void {
		$GLOBALS['fc_wp']['http'] = array(
			'code'    => $code,
			'headers' => $headers,
			'body'    => json_encode( $body ),
		);
	}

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

	public function test_row_meta_link_only_for_this_plugin_and_with_capability(): void {
		$file = 'cross-source-fact-check/cross-source-fact-check.php';
		$this->assertCount( 1, GitHubUpdater::row_meta( array(), $file ) );
		$this->assertStringContainsString( 'action=factchecker_check_update', GitHubUpdater::row_meta( array(), $file )[0] );
		$this->assertStringContainsString( '_wpnonce', GitHubUpdater::row_meta( array(), $file )[0] );
		$this->assertSame( array(), GitHubUpdater::row_meta( array(), 'other/other.php' ) );
		$GLOBALS['fc_wp']['can'] = false;
		$this->assertSame( array(), GitHubUpdater::row_meta( array(), $file ) );
	}

	public function test_check_now_reports_available_and_current(): void {
		$this->reply( 200, $this->release( array( 'tag_name' => 'v1.9.0' ) ) );
		$GLOBALS['fc_wp']['transients']['update_plugins'] = 'old';
		$result = GitHubUpdater::check_now();
		$this->assertSame( 'available', $result['status'] );
		$this->assertSame( '1.9.0', $result['version'] );
		$this->assertArrayNotHasKey( 'update_plugins', $GLOBALS['fc_wp']['transients'] );
		$this->assertSame( 1, $GLOBALS['fc_wp']['updates'] );
		$this->assertSame( 1, $GLOBALS['fc_wp']['http_calls'] );
	}

	public function test_check_now_current_when_not_newer(): void {
		$this->reply( 200, $this->release( array( 'tag_name' => 'v1.6.0' ) ) );
		$this->assertSame( 'current', GitHubUpdater::check_now()['status'] );
	}

	public function test_check_now_ignores_cached_release(): void {
		$GLOBALS['fc_wp']['transients']['factchecker_latest_release'] = array( 'version' => '0.1.0' );
		$this->reply( 200, $this->release() );
		$this->assertSame( '1.2.0', GitHubUpdater::check_now()['version'] );
	}

	public function test_error_codes(): void {
		$this->assertSame( 'rate_limit', GitHubUpdater::interpret( 403, '0', array() )['error'] );
		$this->assertSame( 'rate_limit', GitHubUpdater::interpret( 429, '', array() )['error'] );
		$this->assertSame( 'unreachable', GitHubUpdater::interpret( 403, '12', array() )['error'] );
		$this->assertSame( 'unreachable', GitHubUpdater::interpret( 500, '', array() )['error'] );
		$this->assertSame( 'no_release', GitHubUpdater::interpret( 404, '', array() )['error'] );
		$this->assertSame( 'no_release', GitHubUpdater::interpret( 200, '', $this->release( array( 'assets' => array() ) ) )['error'] );
		$this->assertSame( '', GitHubUpdater::interpret( 200, '', $this->release() )['error'] );
	}

	public function test_failed_check_is_cached_only_briefly(): void {
		$this->reply( 500 );
		$this->assertSame( 'error', GitHubUpdater::check_now()['status'] );
		$this->assertSame( 300, $GLOBALS['fc_wp']['ttl']['factchecker_latest_release'] );
		$this->assertSame( 0, $GLOBALS['fc_wp']['updates'] );
	}

	public function test_wp_error_is_unreachable(): void {
		$GLOBALS['fc_wp']['http'] = new \WP_Error();
		$this->assertSame( 'unreachable', GitHubUpdater::check_now()['error'] );
	}

	public function test_latest_release_uses_short_ttl_on_failure_and_long_on_success(): void {
		$this->reply( 500 );
		$this->assertNull( GitHubUpdater::latest_release() );
		$this->assertSame( 300, $GLOBALS['fc_wp']['ttl']['factchecker_latest_release'] );
		unset( $GLOBALS['fc_wp']['transients']['factchecker_latest_release'] );
		$this->reply( 200, $this->release() );
		$this->assertNotNull( GitHubUpdater::latest_release() );
		$this->assertSame( 6 * 3600, $GLOBALS['fc_wp']['ttl']['factchecker_latest_release'] );
	}

	public function test_manual_checks_are_debounced(): void {
		$this->reply( 200, $this->release() );
		GitHubUpdater::check_now();
		$this->assertSame( 'wait', GitHubUpdater::check_now()['status'] );
		$this->assertSame( 1, $GLOBALS['fc_wp']['http_calls'] );
	}

	private function transient_with_checked( string $version ): object {
		return (object) array(
			'checked'   => array( 'cross-source-fact-check/cross-source-fact-check.php' => $version ),
			'response'  => array(),
			'no_update' => array(),
		);
	}

	public function test_update_not_offered_again_when_installed_header_is_current(): void {
		// Constant still says 1.6.0 (stale), the header on disk already says 1.9.0 after the upgrade.
		$this->reply( 200, $this->release( array( 'tag_name' => 'v1.9.0' ) ) );
		$out = GitHubUpdater::inject_update( $this->transient_with_checked( '1.9.0' ) );
		$this->assertArrayNotHasKey( 'cross-source-fact-check/cross-source-fact-check.php', $out->response );
		$this->assertArrayHasKey( 'cross-source-fact-check/cross-source-fact-check.php', $out->no_update );
	}

	public function test_update_offered_when_installed_header_is_older(): void {
		$this->reply( 200, $this->release( array( 'tag_name' => 'v1.9.0' ) ) );
		$out = GitHubUpdater::inject_update( $this->transient_with_checked( '1.8.0' ) );
		$this->assertArrayHasKey( 'cross-source-fact-check/cross-source-fact-check.php', $out->response );
		$this->assertSame( '1.9.0', $out->response['cross-source-fact-check/cross-source-fact-check.php']->new_version );
	}

	public function test_clear_cache_also_drops_update_list(): void {
		$GLOBALS['fc_wp']['transients']['factchecker_latest_release'] = array( 'version' => '1.9.0' );
		$GLOBALS['fc_wp']['transients']['update_plugins']             = (object) array( 'response' => array() );
		GitHubUpdater::clear_cache();
		$this->assertArrayNotHasKey( 'factchecker_latest_release', $GLOBALS['fc_wp']['transients'] );
		$this->assertArrayNotHasKey( 'update_plugins', $GLOBALS['fc_wp']['transients'] );
	}

	public function test_notice_texts(): void {
		$this->assertSame( 'warning', GitHubUpdater::notice_text( array( 'status' => 'available', 'version' => '1.7.0' ) )[0] );
		$this->assertStringContainsString( '1.7.0', GitHubUpdater::notice_text( array( 'status' => 'current', 'version' => '1.7.0' ) )[1] );
		$this->assertStringContainsString( 'rate limit', GitHubUpdater::notice_text( array( 'status' => 'error', 'error' => 'rate_limit' ) )[1] );
		$this->assertSame( 'error', GitHubUpdater::notice_text( array( 'status' => 'error', 'error' => 'unreachable' ) )[0] );
	}
}
