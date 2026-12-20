<?php
/**
 * Manual approval per section: posts of such a section are created as
 * "pending"; whoever publishes one becomes its author (once). Editors who may
 * publish in the section can edit its pending posts, a list "To approve" shows
 * them, and a collective mail tells the approvers that posts are waiting.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

defined( 'ABSPATH' ) || exit;

/**
 * Approval queue.
 */
final class Approvals {

	public const QUEUE_OPTION = 'factchecker_approval_queue';
	public const MAIL_HOOK    = 'factchecker_approval_mail';
	private const MAX_LIST    = 300;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'transition_post_status', array( self::class, 'approved' ), 10, 3 );
		add_filter( 'map_meta_cap', array( self::class, 'map_cap' ), 10, 4 );
		add_filter( 'views_edit-post', array( self::class, 'views' ) );
		add_action( 'pre_get_posts', array( self::class, 'filter_list' ) );
		add_action( self::MAIL_HOOK, array( self::class, 'send_mail' ) );
	}

	/**
	 * Status of a new post of a section: pending in manual sections, else the given one.
	 *
	 * @param string $status   Status the plugin would use.
	 * @param string $path     Section path.
	 * @param bool   $breaking Breaking news is never held back.
	 */
	public static function status_for( string $status, string $path, bool $breaking ): string {
		if ( 'publish' !== $status || $breaking || '' === $path ) {
			return $status;
		}
		return 'manual' === Rights::mode( Rights::config(), $path ) ? 'pending' : $status;
	}

	/**
	 * Remembers a waiting post for the collective mail.
	 *
	 * @param int $post_id Post.
	 */
	public static function queue( int $post_id ): void {
		$queue   = (array) get_option( self::QUEUE_OPTION, array() );
		$queue[] = $post_id;
		update_option( self::QUEUE_OPTION, array_values( array_unique( array_map( 'intval', $queue ) ) ), false );
		if ( ! wp_next_scheduled( self::MAIL_HOOK ) ) {
			wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, self::MAIL_HOOK );
		}
	}

	/**
	 * Whoever publishes a pending post of an event becomes its author, once.
	 *
	 * @param string   $status New status.
	 * @param string   $old  Old status.
	 * @param \WP_Post $post Post.
	 */
	public static function approved( string $status, string $old, $post ): void {
		$user = get_current_user_id();
		if ( 'publish' !== $status || 'pending' !== $old || ! $user || ! $post instanceof \WP_Post || 'post' !== $post->post_type ) {
			return;
		}
		if ( ! get_post_meta( $post->ID, '_fc_event_id', true ) || get_post_meta( $post->ID, '_fc_approved_by', true ) ) {
			return;
		}
		update_post_meta( $post->ID, '_fc_approved_by', $user );
		if ( (int) $post->post_author !== $user ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_author' => $user ), array( 'ID' => $post->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- no hooks wanted inside the status transition.
			clean_post_cache( $post->ID );
		}
	}

	/**
	 * Lets approvers edit the pending posts of their section.
	 *
	 * @param string[] $caps    Required capabilities.
	 * @param string   $cap     Capability asked for.
	 * @param int      $user_id User.
	 * @param array    $args    Arguments, the first is the post id.
	 * @return string[]
	 */
	public static function map_cap( array $caps, string $cap, int $user_id, array $args ): array {
		if ( 'edit_post' !== $cap || empty( $args[0] ) || ! $user_id ) {
			return $caps;
		}
		$post = get_post( (int) $args[0] );
		if ( ! $post || 'pending' !== $post->post_status || ! get_post_meta( $post->ID, '_fc_event_id', true ) || ! user_can( $user_id, 'edit_posts' ) ) {
			return $caps;
		}
		$path = (string) get_post_meta( $post->ID, '_fc_section_path', true );
		$user = get_userdata( $user_id );
		if ( '' === $path || ! $user || 'manual' !== Rights::mode( Rights::config(), $path ) ) {
			return $caps;
		}
		if ( Rights::allowed( Rights::config(), 'publish', $path, (array) $user->roles, false ) ) {
			return array( 'edit_posts' );
		}
		return $caps;
	}

	/**
	 * Pending posts of events the current user may approve.
	 *
	 * @return int[]
	 */
	public static function waiting_for_me(): array {
		$ids  = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'pending',
				'posts_per_page'         => self::MAX_LIST,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_key'               => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only posts of events.
			)
		);
		$mine = array();
		foreach ( $ids as $id ) {
			$path = (string) get_post_meta( $id, '_fc_section_path', true );
			if ( '' === $path || Rights::can( 'publish', $path ) ) {
				$mine[] = (int) $id;
			}
		}
		return $mine;
	}

	/**
	 * Adds the view "To approve" to the post list.
	 *
	 * @param array<string,string> $views Views.
	 * @return array<string,string>
	 */
	public static function views( array $views ): array {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return $views;
		}
		$count = count( self::waiting_for_me() );
		if ( $count > 0 ) {
			$active = isset( $_GET['fc_approval'] ) ? ' class="current" aria-current="page"' : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			/* translators: %d: number of posts */
			$label                = sprintf( __( 'To approve (%d)', 'cross-source-fact-check' ), $count );
			$views['fc_approval'] = '<a href="' . esc_url( admin_url( 'edit.php?post_status=pending&fc_approval=1' ) ) . '"' . $active . '>' . esc_html( $label ) . '</a>';
		}
		return $views;
	}

	/**
	 * Narrows the post list to the posts the user may approve.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function filter_list( $query ): void {
		if ( ! $query instanceof \WP_Query || ! is_admin() || ! $query->is_main_query() || ! isset( $_GET['fc_approval'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			return;
		}
		$ids = self::waiting_for_me();
		$query->set( 'post__in', $ids ? $ids : array( 0 ) );
		$query->set( 'post_status', 'pending' );
	}

	/**
	 * Users who may approve a section path.
	 *
	 * @param string $path Section path.
	 * @return \WP_User[]
	 */
	private static function approvers( string $path ): array {
		$out = array();
		foreach ( get_users( array( 'number' => 500 ) ) as $user ) {
			if ( user_can( $user, 'publish_posts' ) && Rights::allowed( Rights::config(), 'publish', $path, (array) $user->roles, user_can( $user, 'manage_options' ) ) ) {
				$out[] = $user;
			}
		}
		return $out;
	}

	/**
	 * Sends one mail per approver for all posts that wait.
	 */
	public static function send_mail(): void {
		$queue = array_map( 'intval', (array) get_option( self::QUEUE_OPTION, array() ) );
		delete_option( self::QUEUE_OPTION );
		$by_user = array();
		foreach ( $queue as $id ) {
			$post = get_post( $id );
			if ( ! $post || 'pending' !== $post->post_status ) {
				continue;
			}
			foreach ( self::approvers( (string) get_post_meta( $id, '_fc_section_path', true ) ) as $user ) {
				$by_user[ $user->ID ]['user']     = $user;
				$by_user[ $user->ID ]['titles'][] = get_the_title( $post );
			}
		}
		foreach ( $by_user as $entry ) {
			$lines = array_map( static fn( string $t ): string => '- ' . $t, array_slice( $entry['titles'], 0, 20 ) );
			/* translators: %d: number of posts */
			$subject = sprintf( _n( '%d post waits for your approval', '%d posts wait for your approval', count( $entry['titles'] ), 'cross-source-fact-check' ), count( $entry['titles'] ) );
			$body    = $subject . ":\n\n" . implode( "\n", $lines ) . "\n\n" . admin_url( 'edit.php?post_status=pending&fc_approval=1' );
			wp_mail( $entry['user']->user_email, '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . $subject, $body );
		}
	}
}
