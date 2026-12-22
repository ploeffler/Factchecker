<?php
/**
 * Side panel (drawer) on the list of sources: a click on a row opens the main
 * fields next to the list, so filter, sort order and position stay. Row
 * actions "Fetch now" and "Test feed". The long form stays reachable as
 * "Advanced". Works on the standard list; without JavaScript the list and the
 * edit screen behave as before.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

use Factchecker\Fetch\Fetcher;
use Factchecker\Fetch\Url;
use Factchecker\Fetch\WebSource;
use Factchecker\Publish\Images;
use Factchecker\Sources\FailCount;
use Factchecker\Sources\Folders;
use Factchecker\Sources\SourcePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Drawer of the source list.
 */
final class SourcesDrawer {

	public const NONCE = 'factchecker_drawer';

	/**
	 * Hooks screen assets and the Ajax actions.
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_footer-edit.php', array( self::class, 'markup' ) );
		add_filter( 'post_row_actions', array( self::class, 'row_actions' ), 10, 2 );
		foreach ( array( 'get', 'save', 'fetch', 'test' ) as $action ) {
			add_action( 'wp_ajax_factchecker_source_' . $action, array( self::class, 'ajax_' . $action ) );
		}
	}

	/**
	 * Whether the current screen is the list of sources.
	 */
	private static function on_list(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && 'edit' === $screen->base && SourcePostType::NAME === $screen->post_type;
	}

	/**
	 * Loads script and style on the list.
	 */
	public static function enqueue(): void {
		if ( ! self::on_list() ) {
			return;
		}
		wp_enqueue_style( 'factchecker-sources', plugins_url( 'assets/admin-sources.css', FACTCHECKER_FILE ), array(), FACTCHECKER_VERSION );
		wp_enqueue_script( 'factchecker-sources', plugins_url( 'assets/admin-sources.js', FACTCHECKER_FILE ), array(), FACTCHECKER_VERSION, true );
		wp_localize_script(
			'factchecker-sources',
			'fcSources',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( self::NONCE ),
				'text'  => array(
					'loading' => __( 'Loading …', 'cross-source-fact-check' ),
					'saved'   => __( 'Saved.', 'cross-source-fact-check' ),
					'failed'  => __( 'Something went wrong. Please try again.', 'cross-source-fact-check' ),
					'working' => __( 'Working …', 'cross-source-fact-check' ),
				),
			)
		);
	}

	/**
	 * Adds "Details" to the row actions; it opens the drawer.
	 *
	 * @param array<string,string> $actions Actions.
	 * @param \WP_Post             $post    Post.
	 * @return array<string,string>
	 */
	public static function row_actions( $actions, $post ) {
		if ( is_array( $actions ) && $post instanceof \WP_Post && SourcePostType::NAME === $post->post_type && current_user_can( 'edit_post', $post->ID ) ) {
			$actions = array(
				'fc_details' => '<button type="button" class="button-link fc-open-drawer" data-id="' . (int) $post->ID . '">' . esc_html__( 'Details', 'cross-source-fact-check' ) . '</button>',
			) + $actions;
		}
		return $actions;
	}

	/**
	 * Markup of the drawer (empty; the script fills it).
	 */
	public static function markup(): void {
		if ( ! self::on_list() ) {
			return;
		}
		echo '<aside id="fc-drawer" class="fc-drawer" role="dialog" aria-modal="true" aria-labelledby="fc-drawer-title" hidden tabindex="-1">'
			. '<div class="fc-drawer-head"><h2 id="fc-drawer-title"></h2><button type="button" class="button-link fc-drawer-close" aria-label="' . esc_attr__( 'Close', 'cross-source-fact-check' ) . '"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button></div>'
			. '<div class="fc-drawer-body" aria-live="polite"></div></aside>';
	}

	/**
	 * Checks nonce and rights; ends the request when not allowed.
	 *
	 * @return \WP_Post The source.
	 */
	private static function guard(): \WP_Post {
		check_ajax_referer( self::NONCE, 'nonce' );
		$id   = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || SourcePostType::NAME !== $post->post_type || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'cross-source-fact-check' ) ), 403 );
		}
		return $post;
	}

	/**
	 * Fields of one source.
	 *
	 * @param \WP_Post $post Source.
	 * @return array<string,mixed>
	 */
	public static function fields( \WP_Post $post ): array {
		$folders = get_terms(
			array(
				'taxonomy'   => Folders::TAXONOMY,
				'hide_empty' => false,
			)
		);
		$current = wp_get_object_terms( $post->ID, Folders::TAXONOMY, array( 'fields' => 'ids' ) );
		$last    = (int) get_post_meta( $post->ID, 'fc_last_fetch', true );
		$error   = (string) get_post_meta( $post->ID, 'fc_last_error', true );
		$fails   = FailCount::of( $post->ID );
		return array(
			'id'             => $post->ID,
			'title'          => $post->post_title,
			'feed_url'       => (string) get_post_meta( $post->ID, 'fc_feed_url', true ),
			'folder'         => is_array( $current ) && $current ? (int) $current[0] : 0,
			'folders'        => array_map(
				static fn( \WP_Term $t ): array => array(
					'id'   => $t->term_id,
					'name' => $t->name,
				),
				is_array( $folders ) ? $folders : array()
			),
			'active'         => (bool) get_post_meta( $post->ID, 'fc_active', true ),
			'interval'       => (int) ( get_post_meta( $post->ID, 'fc_fetch_interval', true ) ?: 15 ),
			'fulltext'       => (bool) get_post_meta( $post->ID, 'fc_fulltext', true ),
			'web'            => WebSource::is_web( WebSource::type( get_post_meta( $post->ID, 'fc_source_type', true ) ) ),
			'status'         => self::status_text( $last, $error, $fails ),
			'edit_url'       => get_edit_post_link( $post->ID, 'raw' ),
			'rights'         => Images::rights( $post->ID ),
			'labels'         => array(
				'title'    => __( 'Name', 'cross-source-fact-check' ),
				'feed'     => __( 'Feed address', 'cross-source-fact-check' ),
				'folder'   => __( 'Folder', 'cross-source-fact-check' ),
				'none'     => __( '– none –', 'cross-source-fact-check' ),
				'active'   => __( 'Active', 'cross-source-fact-check' ),
				'interval' => __( 'Fetch every (minutes)', 'cross-source-fact-check' ),
				'fulltext' => __( 'Load article text', 'cross-source-fact-check' ),
				'save'     => __( 'Save', 'cross-source-fact-check' ),
				'fetch'    => __( 'Fetch now', 'cross-source-fact-check' ),
				'test'     => __( 'Test feed', 'cross-source-fact-check' ),
				'advanced' => __( 'Advanced settings …', 'cross-source-fact-check' ),
				'webnote'  => __( 'This is a web source: its address and rules are in the advanced settings.', 'cross-source-fact-check' ),
				'rights'   => __( 'Image rights', 'cross-source-fact-check' ),
			),
			'rights_choices' => SourcesAdmin::image_rights_options(),
		);
	}

	/**
	 * Status of a source as a sentence.
	 *
	 * @param int    $last  Time of the last fetch.
	 * @param string $error Last error.
	 * @param int    $fails Failures in a row.
	 */
	public static function status_text( int $last, string $error, int $fails ): string {
		if ( ! $last ) {
			return __( 'Not fetched yet.', 'cross-source-fact-check' );
		}
		$when = wp_date( 'j.n.Y H:i', $last );
		if ( '' === $error ) {
			/* translators: %s: date and time */
			return sprintf( __( 'Last fetch %s: ok.', 'cross-source-fact-check' ), $when );
		}
		$label = FailCount::is_error( $fails, $error ) ? __( 'error', 'cross-source-fact-check' ) : __( 'failed, trying again', 'cross-source-fact-check' );
		/* translators: 1: date and time, 2: error or failed, 3: message */
		return sprintf( __( 'Last fetch %1$s: %2$s – %3$s', 'cross-source-fact-check' ), $when, $label, $error );
	}

	/**
	 * Ajax: fields of a source.
	 */
	public static function ajax_get(): void {
		wp_send_json_success( self::fields( self::guard() ) );
	}

	/**
	 * Ajax: saves the main fields.
	 */
	public static function ajax_save(): void {
		$post = self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$value = static fn( string $key ): string => isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		$title = trim( $value( 'title' ) );
		if ( '' !== $title && $title !== $post->post_title ) {
			wp_update_post(
				array(
					'ID'         => $post->ID,
					'post_title' => $title,
				)
			);
		}
		if ( ! WebSource::is_web( WebSource::type( get_post_meta( $post->ID, 'fc_source_type', true ) ) ) ) {
			update_post_meta( $post->ID, 'fc_feed_url', esc_url_raw( $value( 'feed_url' ) ) );
		}
		update_post_meta( $post->ID, 'fc_active', '1' === $value( 'active' ) );
		update_post_meta( $post->ID, 'fc_fulltext', '1' === $value( 'fulltext' ) );
		update_post_meta( $post->ID, 'fc_fetch_interval', min( 1440, max( 1, (int) $value( 'interval' ) ?: 15 ) ) );
		$folder = absint( $value( 'folder' ) );
		wp_set_object_terms( $post->ID, $folder && term_exists( $folder, Folders::TAXONOMY ) ? array( $folder ) : array(), Folders::TAXONOMY );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		wp_send_json_success( self::fields( get_post( $post->ID ) ) );
	}

	/**
	 * Ajax: fetches the source now.
	 */
	public static function ajax_fetch(): void {
		$post   = self::guard();
		$result = Fetcher::fetch_source( $post, time() );
		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %d: new reports */
					_n( '%d new report.', '%d new reports.', (int) $result['new'], 'cross-source-fact-check' ),
					(int) $result['new']
				),
				'status'  => self::status_text( (int) get_post_meta( $post->ID, 'fc_last_fetch', true ), (string) get_post_meta( $post->ID, 'fc_last_error', true ), FailCount::of( $post->ID ) ),
			)
		);
	}

	/**
	 * Ajax: tests a feed address without storing anything.
	 */
	public static function ajax_test(): void {
		$post = self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$url = isset( $_POST['feed_url'] ) ? esc_url_raw( wp_unslash( $_POST['feed_url'] ) ) : (string) get_post_meta( $post->ID, 'fc_feed_url', true );
		if ( '' === $url || ! Url::allowed( $url ) ) {
			wp_send_json_success( array( 'message' => __( 'This address cannot be fetched.', 'cross-source-fact-check' ) ) );
		}
		require_once ABSPATH . WPINC . '/feed.php';
		$ttl  = static fn(): int => 60;
		add_filter( 'wp_feed_cache_transient_lifetime', $ttl );
		$feed = fetch_feed( $url );
		remove_filter( 'wp_feed_cache_transient_lifetime', $ttl );
		if ( is_wp_error( $feed ) ) {
			wp_send_json_success( array( 'message' => sprintf( /* translators: %s: error */ __( 'Test failed: %s', 'cross-source-fact-check' ), mb_substr( $feed->get_error_message(), 0, 200 ) ) ) );
		}
		$items = $feed->get_items( 0, 5 );
		$first = $items ? wp_strip_all_tags( (string) $items[0]->get_title() ) : '';
		wp_send_json_success(
			array(
				'message' => $items
					? sprintf( /* translators: %s: headline of the newest item */ __( 'The feed works. Newest item: "%s"', 'cross-source-fact-check' ), mb_substr( $first, 0, 120 ) )
					: __( 'The feed can be read but has no items.', 'cross-source-fact-check' ),
			)
		);
	}
}
