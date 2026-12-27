<?php
/**
 * Actions promised to other plugins.
 *
 * @package Factchecker
 */

namespace Factchecker\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Fires factchecker_event_published and factchecker_event_updated.
 */
final class Hooks {

	/**
	 * Watches posts that are published later (approval, schedule, by hand).
	 */
	public static function register(): void {
		add_action( 'transition_post_status', array( self::class, 'transition' ), 20, 3 );
	}

	/**
	 * A post of an event became public. A post that is being created by the
	 * publishing run has no event id yet; publisher() announces it.
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param object $post       Post.
	 */
	public static function transition( $new_status, $old_status, $post ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status || 'post' !== $post->post_type ) {
			return;
		}
		$event_id = (int) get_post_meta( $post->ID, '_fc_event_id', true );
		if ( $event_id ) {
			self::published( $event_id, (int) $post->ID );
		}
	}

	/**
	 * Called by the publisher after a post was saved completely.
	 *
	 * @param int  $event_id Event id.
	 * @param int  $post_id  Post id.
	 * @param bool $existing The post existed before this run.
	 */
	public static function saved( int $event_id, int $post_id, bool $existing ): void {
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return;
		}
		if ( ! $existing ) {
			self::published( $event_id, $post_id );
			return;
		}
		/**
		 * Fires after the publishing run updated the published post of an event.
		 *
		 * @param int $event_id Event id.
		 * @param int $post_id  Post id.
		 */
		do_action( 'factchecker_event_updated', $event_id, $post_id );
	}

	/**
	 * Fires the "published" action.
	 *
	 * @param int $event_id Event id.
	 * @param int $post_id  Post id.
	 */
	private static function published( int $event_id, int $post_id ): void {
		/**
		 * Fires when the post of an event becomes public.
		 *
		 * @param int $event_id Event id.
		 * @param int $post_id  Post id.
		 */
		do_action( 'factchecker_event_published', $event_id, $post_id );
	}
}
