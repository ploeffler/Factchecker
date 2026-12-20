<?php
/**
 * Sources without a feed in the admin: type and rules in the edit box, the
 * preview of what a fetch would find, and creation of such a source.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

use Factchecker\Fetch\Providers;
use Factchecker\Fetch\Url;
use Factchecker\Fetch\WebSource;
use Factchecker\Sources\Discovery;
use Factchecker\Sources\Folders;
use Factchecker\Sources\Listing;
use Factchecker\Sources\Sitemap;
use Factchecker\Sources\SourcePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Edit box rows, preview and creation.
 */
final class WebSourcesAdmin {

	public const PREVIEW_SLUG = 'factchecker-preview';

	/**
	 * Hooks the admin actions.
	 */
	public static function register(): void {
		add_action( 'admin_post_factchecker_preview', array( self::class, 'action_preview' ) );
		add_action( 'admin_post_factchecker_create_web', array( self::class, 'action_create' ) );
	}

	/**
	 * Names of the source types.
	 *
	 * @return array<string,string>
	 */
	public static function type_labels(): array {
		return array(
			'rss'     => __( 'Feed (RSS or Atom)', 'cross-source-fact-check' ),
			'sitemap' => __( 'Sitemap or news sitemap', 'cross-source-fact-check' ),
			'page'    => __( 'Links from a web page (no feed)', 'cross-source-fact-check' ),
			'search'  => __( 'News search (Yep, needs a key)', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Rows for the edit box of a source.
	 *
	 * @param \WP_Post $post Source.
	 */
	public static function box_rows( \WP_Post $post ): void {
		$m = static fn( string $key ) => get_post_meta( $post->ID, $key, true );
		echo '<tr><th><label for="fc_source_type">' . esc_html__( 'Source type', 'cross-source-fact-check' ) . '</label></th><td><select name="fc_source_type" id="fc_source_type">';
		foreach ( self::type_labels() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( WebSource::type( $m( 'fc_source_type' ) ), $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <span class="description">' . esc_html__( 'Without a feed the address is a sitemap or a front page. robots.txt is respected, the minimum interval is 60 minutes.', 'cross-source-fact-check' ) . '</span></td></tr>';
		echo '<tr><th><label for="fc_page_rules">' . esc_html__( 'Selection rules', 'cross-source-fact-check' ) . '</label></th><td><textarea class="large-text code" rows="4" id="fc_page_rules" name="fc_page_rules">' . esc_textarea( (string) $m( 'fc_page_rules' ) ) . '</textarea>';
		echo '<p class="description">' . esc_html( self::rules_help() ) . '</p></td></tr>';
		echo '<tr><th><label for="fc_search_query">' . esc_html__( 'Search terms', 'cross-source-fact-check' ) . '</label></th><td><input class="regular-text" type="text" id="fc_search_query" name="fc_search_query" value="' . esc_attr( (string) $m( 'fc_search_query' ) ) . '"> <span class="description">' . esc_html__( 'Only for the news search.', 'cross-source-fact-check' ) . '</span></td></tr>';
		if ( $post->ID && '' !== (string) $m( 'fc_feed_url' ) && WebSource::is_web( WebSource::type( $m( 'fc_source_type' ) ) ) ) {
			$link = wp_nonce_url( admin_url( 'admin-post.php?action=factchecker_preview&source=' . (int) $post->ID ), 'factchecker_preview' );
			echo '<tr><th></th><td><a class="button" href="' . esc_url( $link ) . '">' . esc_html__( 'Preview: which articles would be fetched?', 'cross-source-fact-check' ) . '</a></td></tr>';
		}
	}

	/**
	 * Help for the rules field.
	 */
	public static function rules_help(): string {
		return __( 'One rule per line: "pattern: /news/" (the address must contain it, * matches anything; for the news search these are allowed domains), "exclude: /tag/", "selector: main a" (tag, .class, #id, descendants) and "min_title: 30" (shortest headline in characters).', 'cross-source-fact-check' );
	}

	/**
	 * Saves the fields of the edit box (nonce already checked by the caller).
	 *
	 * @param int                 $post_id Source id.
	 * @param array<string,mixed> $post    Posted values.
	 */
	public static function save( int $post_id, array $post ): void {
		$type = WebSource::type( isset( $post['fc_source_type'] ) ? sanitize_key( wp_unslash( (string) $post['fc_source_type'] ) ) : 'rss' );
		update_post_meta( $post_id, 'fc_source_type', $type );
		update_post_meta( $post_id, 'fc_page_rules', isset( $post['fc_page_rules'] ) ? sanitize_textarea_field( wp_unslash( (string) $post['fc_page_rules'] ) ) : '' );
		$query = isset( $post['fc_search_query'] ) ? sanitize_text_field( wp_unslash( (string) $post['fc_search_query'] ) ) : '';
		update_post_meta( $post_id, 'fc_search_query', $query );
		if ( 'search' === $type && '' !== $query ) {
			update_post_meta( $post_id, 'fc_feed_url', self::search_address( $query ) );
		}
	}

	/**
	 * Address that stands for a search source (unique per search terms, never fetched).
	 *
	 * @param string $query Search terms.
	 */
	public static function search_address( string $query ): string {
		return 'https://yep.com/search?q=' . rawurlencode( $query );
	}

	/**
	 * Form for a source without a feed on the import page.
	 */
	public static function render_form(): void {
		echo '<h2 id="web-source">' . esc_html__( 'Source without a feed', 'cross-source-fact-check' ) . '</h2>';
		echo '<p>' . esc_html__( 'For sites without RSS: a sitemap, a news sitemap or the front page. You see which articles would be fetched before the source is saved. Pages built with JavaScript are not supported.', 'cross-source-fact-check' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'factchecker_preview' );
		echo '<input type="hidden" name="action" value="factchecker_preview">';
		echo '<p><label for="fc_web_address"><strong>' . esc_html__( 'Addresses', 'cross-source-fact-check' ) . '</strong></label><br><input type="url" id="fc_web_address" name="address" class="regular-text" placeholder="https://www.example.org"></p>';
		echo '<p><label for="fc_web_type"><strong>' . esc_html__( 'Source type', 'cross-source-fact-check' ) . '</strong></label><br><select id="fc_web_type" name="type">';
		foreach ( array_diff_key( self::type_labels(), array( 'rss' => 1 ) ) as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label for="fc_web_rules"><strong>' . esc_html__( 'Selection rules', 'cross-source-fact-check' ) . '</strong></label><br><textarea id="fc_web_rules" name="rules" rows="3" class="large-text code"></textarea><br><span class="description">' . esc_html( self::rules_help() ) . '</span></p>';
		echo '<p><label for="fc_web_query"><strong>' . esc_html__( 'Search terms', 'cross-source-fact-check' ) . '</strong></label><br><input type="text" id="fc_web_query" name="query" class="regular-text"></p>';
		submit_button( __( 'Preview', 'cross-source-fact-check' ), 'secondary' );
		echo '</form>';
	}

	/**
	 * Shows what a source would fetch, with a button to create it.
	 */
	public static function action_preview(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'factchecker_preview' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- verified above.
		$request = array_merge( $_GET, $_POST );
		$source  = isset( $request['source'] ) ? (int) $request['source'] : 0;
		if ( $source && SourcePostType::NAME === get_post_type( $source ) && current_user_can( 'edit_post', $source ) ) {
			$config = array(
				'type'     => get_post_meta( $source, 'fc_source_type', true ),
				'address'  => get_post_meta( $source, 'fc_feed_url', true ),
				'rules'    => get_post_meta( $source, 'fc_page_rules', true ),
				'query'    => get_post_meta( $source, 'fc_search_query', true ),
				'language' => get_post_meta( $source, 'fc_language', true ),
				'country'  => get_post_meta( $source, 'fc_country', true ),
			);
		} else {
			$config = array(
				'type'     => WebSource::type( isset( $request['type'] ) ? sanitize_key( wp_unslash( (string) $request['type'] ) ) : '' ),
				'address'  => isset( $request['address'] ) ? esc_url_raw( trim( wp_unslash( (string) $request['address'] ) ) ) : '',
				'rules'    => isset( $request['rules'] ) ? sanitize_textarea_field( wp_unslash( (string) $request['rules'] ) ) : '',
				'query'    => isset( $request['query'] ) ? sanitize_text_field( wp_unslash( (string) $request['query'] ) ) : '',
				'language' => '',
				'country'  => '',
			);
			if ( 'search' === $config['type'] ) {
				$config['address'] = self::search_address( (string) $config['query'] );
			}
		}
		// phpcs:enable
		$result = WebSource::preview( $config );
		echo '<div class="wrap">';
		Branding::heading( __( 'Preview', 'cross-source-fact-check' ) );
		echo '<p>' . esc_html( self::type_labels()[ $config['type'] ] ?? '' ) . ': <code>' . esc_html( (string) $config['address'] ) . '</code></p>';
		if ( '' !== $result['error'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $result['error'] ) . '</p></div>';
		}
		if ( $result['items'] ) {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Article', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Time', 'cross-source-fact-check' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $result['items'] as $row ) {
				echo '<tr><td><a href="' . esc_url( $row['url'] ) . '" target="_blank" rel="noopener">' . esc_html( '' !== $row['title'] ? $row['title'] : $row['url'] ) . '</a></td><td>' . esc_html( $row['published'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $row['published'] ) : '–' ) . '</td><td>' . ( $row['new'] ? esc_html__( 'new', 'cross-source-fact-check' ) : '' ) . '</td></tr>';
			}
			echo '</tbody></table>';
			echo '<p class="description">' . esc_html__( 'The list shows candidates. Article pages are checked when fetching: only pages that announce themselves as articles are kept, and paywalls are never bypassed.', 'cross-source-fact-check' ) . '</p>';
		}
		if ( ! $source && $result['items'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'factchecker_create_web' );
			echo '<input type="hidden" name="action" value="factchecker_create_web">';
			foreach ( array( 'type', 'address', 'rules', 'query' ) as $key ) {
				echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $config[ $key ] ) . '">';
			}
			submit_button( __( 'Create source', 'cross-source-fact-check' ) );
			echo '</form>';
		}
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . SourcesAdmin::IMPORT_SLUG ) ) . '">' . esc_html__( 'Back', 'cross-source-fact-check' ) . '</a></p></div>';
	}

	/**
	 * Creates a source without a feed from the preview.
	 */
	public static function action_create(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'factchecker_create_web' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$type    = WebSource::type( isset( $_POST['type'] ) ? sanitize_key( wp_unslash( (string) $_POST['type'] ) ) : '' );
		$address = isset( $_POST['address'] ) ? esc_url_raw( wp_unslash( (string) $_POST['address'] ) ) : '';
		$query   = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['query'] ) ) : '';
		$rules   = isset( $_POST['rules'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['rules'] ) ) : '';
		// phpcs:enable
		if ( ! WebSource::is_web( $type ) || '' === $address ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . SourcesAdmin::IMPORT_SLUG ) );
			exit;
		}
		$id = SourcesAdmin::create(
			array(
				'feed_url' => $address,
				'title'    => 'search' === $type ? $query : '',
				'site_url' => 'search' === $type ? '' : $address,
				'type'     => $type,
			),
			false
		);
		if ( $id ) {
			update_post_meta( $id, 'fc_page_rules', $rules );
			update_post_meta( $id, 'fc_search_query', $query );
			update_post_meta( $id, 'fc_fetch_interval', WebSource::MIN_INTERVAL );
			wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . $id ) );
			exit;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . SourcesAdmin::IMPORT_SLUG ) );
		exit;
	}

	/**
	 * Feeds or sitemaps of a site that announces no feed: well-known feed
	 * paths first, then sitemaps (robots.txt entry, well-known names).
	 *
	 * @param string $url Address of the site.
	 * @return array<int,array{feed_url:string,title:string,site_url:string,type:string}>
	 */
	public static function probe( string $url ): array {
		foreach ( Discovery::feed_paths( $url ) as $path ) {
			$page = WebSource::get( $path, 'application/rss+xml,application/atom+xml,application/xml,text/xml', 1000000 );
			if ( 'ok' === $page['status'] && Discovery::is_feed( $page['body'] ) ) {
				return array(
					array(
						'feed_url' => $path,
						'title'    => Url::host( $url ),
						'site_url' => $url,
						'type'     => 'rss',
					),
				);
			}
		}
		$candidates = array();
		$robots     = \Factchecker\Fetch\Robots::for_host( $url );
		foreach ( $robots ? Sitemap::from_robots( $robots ) : array() as $found ) {
			$candidates[] = $found;
		}
		$candidates = array_merge( $candidates, Sitemap::known_paths( $url ) );
		foreach ( array_slice( array_unique( $candidates ), 0, 6 ) as $map ) {
			$page = WebSource::get( $map, 'application/xml,text/xml', 2000000 );
			if ( 'ok' === $page['status'] && Sitemap::is_sitemap( $page['body'] ) ) {
				return array(
					array(
						'feed_url' => $map,
						'title'    => Url::host( $url ),
						'site_url' => $url,
						'type'     => 'sitemap',
					),
				);
			}
		}
		return array();
	}

	/**
	 * Settings fields for the optional services.
	 */
	public static function render_providers(): void {
		echo '<p class="description">' . esc_html__( 'Optional paid services next to the built-in fetching. Off without your own key; every request counts against the daily limit. Yep receives search terms, Tavily receives addresses of pages. See "External services" in readme.txt.', 'cross-source-fact-check' ) . '</p>';
		$labels = array(
			'yep'    => array( 'Yep', __( 'News search', 'cross-source-fact-check' ) ),
			'tavily' => array( 'Tavily', __( 'Article text and link finding', 'cross-source-fact-check' ) ),
		);
		foreach ( Providers::services() as $service => $spec ) {
			$stored = (string) get_option( $spec['key'], '' );
			echo '<p><label for="fc_' . esc_attr( $service ) . '_key"><strong>' . esc_html( $labels[ $service ][0] . ' – ' . $labels[ $service ][1] ) . '</strong></label><br>';
			echo '<input type="password" autocomplete="new-password" class="regular-text" id="fc_' . esc_attr( $service ) . '_key" name="' . esc_attr( $spec['key'] ) . '" value="" placeholder="' . esc_attr( '' === $stored ? '' : __( 'saved – leave empty to keep it', 'cross-source-fact-check' ) ) . '"> ';
			echo '<label>' . esc_html__( 'At most this many requests per day', 'cross-source-fact-check' ) . ' <input type="number" min="0" max="10000" name="' . esc_attr( $spec['limit'] ) . '" value="' . esc_attr( (string) (int) get_option( $spec['limit'], $spec['default'] ) ) . '" class="small-text"></label>';
			/* translators: %d: requests today */
			echo ' <span class="description">' . esc_html( sprintf( __( 'Today: %d', 'cross-source-fact-check' ), Providers::used( $service ) ) ) . '</span></p>';
		}
	}
}
