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
	private const ERROR_TTL = 5 * MINUTE_IN_SECONDS;
	private const DEBOUNCE  = 'factchecker_update_check_last';
	private const ACTION    = 'factchecker_check_update';
	private const RESULT    = 'factchecker_update_result_';

	/**
	 * Registers the update hooks.
	 */
	public static function register(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( self::class, 'inject_update' ) );
		add_filter( 'plugins_api', array( self::class, 'plugin_info' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( self::class, 'clear_cache' ) );
		add_filter( 'plugin_row_meta', array( self::class, 'row_meta' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_check' ) );
		add_action( 'admin_notices', array( self::class, 'render_notice' ) );
		add_action( 'network_admin_notices', array( self::class, 'render_notice' ) );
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
		$result = self::fetch();
		// Failures are cached briefly (as an empty array) so an outage does not slow down every admin page.
		set_site_transient( self::CACHE, $result['release'] ? $result['release'] : array(), $result['release'] || 'no_release' === $result['error'] ? self::CACHE_TTL : self::ERROR_TTL );
		return $result['release'];
	}

	/**
	 * Asks GitHub for the latest release and reports why it failed, if it did.
	 *
	 * @return array{release:?array<string,string>,error:string}
	 */
	private static function fetch(): array {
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
		if ( is_wp_error( $response ) ) {
			return array(
				'release' => null,
				'error'   => 'unreachable',
			);
		}
		return self::interpret(
			(int) wp_remote_retrieve_response_code( $response ),
			(string) wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' ),
			json_decode( (string) wp_remote_retrieve_body( $response ), true )
		);
	}

	/**
	 * Turns a GitHub answer into a release or an error code.
	 *
	 * @param int    $code      HTTP status.
	 * @param string $remaining Value of X-RateLimit-Remaining ('' when absent).
	 * @param mixed  $data      Decoded JSON.
	 * @return array{release:?array<string,string>,error:string}
	 */
	public static function interpret( int $code, string $remaining, $data ): array {
		if ( 429 === $code || ( 403 === $code && '0' === $remaining ) ) {
			$error = 'rate_limit';
		} elseif ( 404 === $code ) {
			$error = 'no_release';
		} elseif ( 200 !== $code ) {
			$error = 'unreachable';
		} else {
			$release = self::parse_release( $data );
			return array(
				'release' => $release,
				'error'   => $release ? '' : 'no_release',
			);
		}
		return array(
			'release' => null,
			'error'   => $error,
		);
	}

	/**
	 * Checks GitHub right now, bypassing the caches.
	 *
	 * @return array{status:string,version?:string,error?:string}
	 */
	public static function check_now(): array {
		$last = (int) get_site_transient( self::DEBOUNCE );
		if ( $last && time() - $last < MINUTE_IN_SECONDS ) {
			return array( 'status' => 'wait' );
		}
		set_site_transient( self::DEBOUNCE, time(), MINUTE_IN_SECONDS );
		delete_site_transient( self::CACHE );
		delete_site_transient( 'update_plugins' );
		$result = self::fetch();
		set_site_transient( self::CACHE, $result['release'] ? $result['release'] : array(), $result['release'] || 'no_release' === $result['error'] ? self::CACHE_TTL : self::ERROR_TTL );
		if ( $result['error'] ) {
			return array(
				'status' => 'error',
				'error'  => $result['error'],
			);
		}
		if ( function_exists( 'wp_update_plugins' ) ) {
			wp_update_plugins();
		}
		$version = $result['release']['version'];
		return array(
			'status'  => version_compare( $version, FACTCHECKER_VERSION, '>' ) ? 'available' : 'current',
			'version' => $version,
		);
	}

	/**
	 * Adds "Check for updates" to the plugin row.
	 *
	 * @param array<int,string> $links Row meta links.
	 * @param string            $file  Plugin basename.
	 * @return array<int,string>
	 */
	public static function row_meta( $links, $file ) {
		if ( self::basename() !== $file || ! current_user_can( 'update_plugins' ) ) {
			return $links;
		}
		$links[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION ) ) . '">' . esc_html__( 'Check for updates', 'cross-source-fact-check' ) . '</a>';
		return $links;
	}

	/**
	 * Handles the click: checks, stores the result for this user and goes back to the plugin list.
	 */
	public static function handle_check(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to update plugins.', 'cross-source-fact-check' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		set_site_transient( self::RESULT . get_current_user_id(), self::check_now(), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Shows the outcome of the last manual check once, on the plugin screen.
	 */
	public static function render_notice(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$key    = self::RESULT . get_current_user_id();
		$result = get_site_transient( $key );
		if ( ! is_array( $result ) || empty( $result['status'] ) ) {
			return;
		}
		delete_site_transient( $key );
		list( $class, $text ) = self::notice_text( $result );
		echo '<div class="notice notice-' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Notice class and text for a check result.
	 *
	 * @param array<string,string> $result Result of check_now().
	 * @return array{0:string,1:string}
	 */
	public static function notice_text( array $result ): array {
		$version = (string) ( $result['version'] ?? '' );
		switch ( $result['status'] ) {
			case 'available':
				/* translators: %s: version number. */
				return array( 'warning', sprintf( __( 'Factchecker: version %s is available. You can update it in the plugin list.', 'cross-source-fact-check' ), $version ) );
			case 'current':
				/* translators: %s: version number. */
				return array( 'success', sprintf( __( 'Factchecker is up to date (version %s).', 'cross-source-fact-check' ), $version ) );
			case 'wait':
				return array( 'info', __( 'Please wait a moment before checking again.', 'cross-source-fact-check' ) );
		}
		$messages = array(
			'rate_limit' => __( 'GitHub rate limit reached, please try again later.', 'cross-source-fact-check' ),
			'no_release' => __( 'No matching release found.', 'cross-source-fact-check' ),
		);
		return array( 'error', $messages[ $result['error'] ?? '' ] ?? __( 'GitHub cannot be reached.', 'cross-source-fact-check' ) );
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
		$installed = self::installed_version( $transient );
		$release   = self::latest_release();
		$item      = (object) array(
			'id'          => 'github.com/' . self::REPO,
			'slug'        => 'factchecker',
			'plugin'      => self::basename(),
			'new_version' => $release ? $release['version'] : $installed,
			'url'         => $release ? $release['url'] : 'https://github.com/' . self::REPO,
			'package'     => $release ? $release['package'] : '',
			'icons'       => self::icons(),
		);
		if ( $release && version_compare( $release['version'], $installed, '>' ) ) {
			$transient->response[ self::basename() ] = $item;
		} else {
			// Listing it as up to date also enables the auto-update toggle on the plugins screen.
			$transient->no_update[ self::basename() ] = $item;
		}
		return $transient;
	}

	/**
	 * Version of the plugin files on disk.
	 *
	 * WordPress reads it from the file header into $transient->checked, the same value it
	 * uses for its own comparisons. The FACTCHECKER_VERSION constant can still hold the old
	 * number right after an upgrade (stale PHP opcode cache, or the upgrade request itself),
	 * and then the release that was just installed would be offered again.
	 *
	 * @param object $transient Update transient.
	 */
	private static function installed_version( $transient ): string {
		$checked = (string) ( $transient->checked[ self::basename() ] ?? '' );
		return '' !== $checked ? $checked : FACTCHECKER_VERSION;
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
	 * Forgets the cached release and the update list after any upgrade, so the next page
	 * load rebuilds them from the installed version instead of showing the old offer again.
	 */
	public static function clear_cache(): void {
		delete_site_transient( self::CACHE );
		delete_site_transient( 'update_plugins' );
	}
}
