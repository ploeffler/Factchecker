<?php
/**
 * Offers new releases from the GitHub repository in the normal WordPress
 * update screen, so the plugin updates itself from the repo.
 *
 * @package Factchecker
 */

namespace Factchecker\Update;

defined( 'ABSPATH' ) || exit;

/**
 * Checks the latest GitHub release and feeds it into the plugin update transient.
 */
final class GitHubUpdater {

	public const REPO       = 'ploeffler/Factchecker';
	public const ASSET      = 'cross-source-fact-check.zip';
	private const CACHE     = 'factchecker_latest_release';
	private const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * Registers the update hooks.
	 */
	public static function register(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( self::class, 'inject_update' ) );
		add_filter( 'plugins_api', array( self::class, 'plugin_info' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( self::class, 'clear_cache' ) );
	}

	/**
	 * Plugin basename, e.g. cross-source-fact-check/cross-source-fact-check.php.
	 */
	private static function basename(): string {
		return plugin_basename( FACTCHECKER_FILE );
	}

	/**
	 * Latest release as { version, package, url, notes, published }, or null.
	 *
	 * @return array<string,string>|null
	 */
	public static function latest_release(): ?array {
		$cached = get_site_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached ? $cached : null;
		}
		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'Factchecker-Updater',
				),
			)
		);
		$release  = null;
		if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$release = self::parse_release( json_decode( wp_remote_retrieve_body( $response ), true ) );
		}
		// Cache failures too (as an empty array) so a GitHub outage does not slow down every admin page.
		set_site_transient( self::CACHE, $release ? $release : array(), self::CACHE_TTL );
		return $release;
	}

	/**
	 * Extracts version and ZIP asset from a GitHub release API response.
	 *
	 * @param mixed $data Decoded JSON.
	 * @return array<string,string>|null
	 */
	public static function parse_release( $data ): ?array {
		if ( ! is_array( $data ) || empty( $data['tag_name'] ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			return null;
		}
		foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
			if ( is_array( $asset ) && self::ASSET === ( $asset['name'] ?? '' ) && ! empty( $asset['browser_download_url'] ) ) {
				return array(
					'version'   => ltrim( (string) $data['tag_name'], 'vV' ),
					'package'   => (string) $asset['browser_download_url'],
					'url'       => (string) ( $data['html_url'] ?? 'https://github.com/' . self::REPO ),
					'notes'     => (string) ( $data['body'] ?? '' ),
					'published' => (string) ( $data['published_at'] ?? '' ),
				);
			}
		}
		return null;
	}

	/**
	 * Adds the GitHub release to the update transient when it is newer.
	 *
	 * @param mixed $transient Update transient.
	 * @return mixed
	 */
	public static function inject_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}
		$release = self::latest_release();
		$item    = (object) array(
			'id'          => 'github.com/' . self::REPO,
			'slug'        => 'factchecker',
			'plugin'      => self::basename(),
			'new_version' => $release ? $release['version'] : FACTCHECKER_VERSION,
			'url'         => $release ? $release['url'] : 'https://github.com/' . self::REPO,
			'package'     => $release ? $release['package'] : '',
			'icons'       => self::icons(),
		);
		if ( $release && version_compare( $release['version'], FACTCHECKER_VERSION, '>' ) ) {
			$transient->response[ self::basename() ] = $item;
		} else {
			// Listing it as up to date also enables the auto-update toggle on the plugins screen.
			$transient->no_update[ self::basename() ] = $item;
		}
		return $transient;
	}

	/**
	 * Icon URLs for the plugins and updates screens.
	 *
	 * @return array<string,string>
	 */
	public static function icons(): array {
		$base = 'https://raw.githubusercontent.com/' . self::REPO . '/main/assets/';
		return array(
			'1x'  => $base . 'icon-128x128.png',
			'2x'  => $base . 'icon-256x256.png',
			'svg' => $base . 'icon.svg',
		);
	}

	/**
	 * Supplies the "View details" popup for this plugin.
	 *
	 * @param mixed  $result Default result.
	 * @param string $action API action.
	 * @param object $args   Request arguments.
	 * @return mixed
	 */
	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || 'factchecker' !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$release = self::latest_release();
		return (object) array(
			'name'          => 'Factchecker',
			'slug'          => 'factchecker',
			'version'       => $release ? $release['version'] : FACTCHECKER_VERSION,
			'author'        => 'ploeffler',
			'homepage'      => 'https://github.com/' . self::REPO,
			'download_link' => $release ? $release['package'] : '',
			'last_updated'  => $release ? $release['published'] : '',
			'icons'         => self::icons(),
			'banners'       => array(
				'low'  => 'https://raw.githubusercontent.com/' . self::REPO . '/main/assets/banner-772x250.png',
				'high' => 'https://raw.githubusercontent.com/' . self::REPO . '/main/assets/banner-1544x500.png',
			),
			'sections'      => array(
				'changelog' => $release ? nl2br( esc_html( $release['notes'] ) ) : '',
			),
		);
	}

	/**
	 * Forgets the cached release after an update.
	 */
	public static function clear_cache(): void {
		delete_site_transient( self::CACHE );
	}
}
