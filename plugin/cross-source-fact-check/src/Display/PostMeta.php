<?php
/**
 * Meta line of a report: marker of an automatically created post, time and the
 * sections the post is filed in. Reads the fields the single view reads: the
 * event marker "_fc_event_id", the post time and the post's categories.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

defined( 'ABSPATH' ) || exit;

/**
 * Data for the meta line of cards, list lines and the single view.
 */
final class PostMeta {

	/** Post meta that marks the posts the plugin created. */
	public const EVENT_META = '_fc_event_id';

	/**
	 * Whether the plugin created the post.
	 *
	 * @param \WP_Post $post Article.
	 */
	public static function automatic( \WP_Post $post ): bool {
		return (int) get_post_meta( (int) $post->ID, self::EVENT_META, true ) > 0;
	}

	/**
	 * Date and time of the post: only the time for today, else date and time.
	 *
	 * @param \WP_Post $post Article.
	 */
	public static function when( \WP_Post $post ): string {
		return self::time_text(
			(string) get_the_date( '', $post ),
			(string) get_the_time( 'H:i', $post ),
			self::is_today( $post )
		);
	}

	/**
	 * Time of day of the post, e.g. 07:12.
	 *
	 * @param \WP_Post $post Article.
	 */
	public static function clock( \WP_Post $post ): string {
		return (string) get_the_time( 'H:i', $post );
	}

	/**
	 * Machine-readable time of the post.
	 *
	 * @param \WP_Post $post Article.
	 */
	public static function iso( \WP_Post $post ): string {
		return (string) get_the_date( 'c', $post );
	}

	/**
	 * Date and time as text; empty parts are left out.
	 *
	 * @param string $date  Date as the site formats it.
	 * @param string $time  Time of day, e.g. 07:12.
	 * @param bool   $today Whether the post is from today.
	 */
	public static function time_text( string $date, string $time, bool $today ): string {
		$date = trim( $date );
		$time = trim( $time );
		if ( '' === $time ) {
			return $date;
		}
		if ( $today || '' === $date ) {
			return $time;
		}
		return $date . ', ' . $time;
	}

	/**
	 * Whether the post is from today.
	 *
	 * @param \WP_Post $post Article.
	 */
	public static function is_today( \WP_Post $post ): bool {
		return wp_date( 'Y-m-d' ) === get_the_time( 'Y-m-d', $post );
	}

	/**
	 * Names of the sections the post is filed in, in the order of get_the_category().
	 *
	 * @param \WP_Post $post Article.
	 * @return string[]
	 */
	public static function folders( \WP_Post $post ): array {
		$names = array();
		foreach ( (array) get_the_category( (int) $post->ID ) as $term ) {
			$name = trim( (string) ( $term->name ?? '' ) );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}
		return $names;
	}
}
