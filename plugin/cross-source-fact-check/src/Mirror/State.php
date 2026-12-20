<?php
/**
 * What is known about the copy of a post on a display instance: remote ids and caches.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * Remote post id and uploaded image per connection in post meta; terms in an option.
 */
final class State {

	public const TERMS_OPTION  = 'factchecker_mirror_terms';
	public const PLUGIN_OPTION = 'factchecker_mirror_plugin';

	/**
	 * Remote post id, 0 when not transferred yet.
	 *
	 * @param string $conn Connection id.
	 * @param int    $post Local post id.
	 */
	public static function remote_id( string $conn, int $post ): int {
		return (int) get_post_meta( $post, '_fc_mirror_' . $conn, true );
	}

	/**
	 * Remembers the remote post id.
	 *
	 * @param string $conn   Connection id.
	 * @param int    $post   Local post id.
	 * @param int    $remote Remote id; 0 forgets it.
	 */
	public static function set_remote_id( string $conn, int $post, int $remote ): void {
		if ( $remote > 0 ) {
			update_post_meta( $post, '_fc_mirror_' . $conn, $remote );
		} else {
			delete_post_meta( $post, '_fc_mirror_' . $conn );
			delete_post_meta( $post, '_fc_mirror_media_' . $conn );
		}
	}

	/**
	 * Remote media id for a local attachment, 0 when it was not uploaded.
	 *
	 * @param string $conn  Connection id.
	 * @param int    $post  Local post id.
	 * @param int    $local Local attachment id.
	 */
	public static function media( string $conn, int $post, int $local ): int {
		$value = (string) get_post_meta( $post, '_fc_mirror_media_' . $conn, true );
		$parts = explode( ':', $value );
		return 2 === count( $parts ) && (int) $parts[0] === $local ? (int) $parts[1] : 0;
	}

	/**
	 * Remembers an uploaded image.
	 *
	 * @param string $conn   Connection id.
	 * @param int    $post   Local post id.
	 * @param int    $local  Local attachment id.
	 * @param int    $remote Remote media id.
	 */
	public static function set_media( string $conn, int $post, int $local, int $remote ): void {
		update_post_meta( $post, '_fc_mirror_media_' . $conn, $local . ':' . $remote );
	}

	/**
	 * Remote term id from the cache.
	 *
	 * @param string $conn   Connection id.
	 * @param string $key    Cache key.
	 */
	public static function term( string $conn, string $key ): int {
		$all = get_option( self::TERMS_OPTION, array() );
		return is_array( $all ) ? (int) ( $all[ $conn ][ $key ] ?? 0 ) : 0;
	}

	/**
	 * Caches a remote term id.
	 *
	 * @param string $conn Connection id.
	 * @param string $key  Cache key.
	 * @param int    $id   Remote id.
	 */
	public static function set_term( string $conn, string $key, int $id ): void {
		$all = get_option( self::TERMS_OPTION, array() );
		$all = is_array( $all ) ? $all : array();

		$all[ $conn ][ $key ] = $id;
		update_option( self::TERMS_OPTION, $all, false );
	}

	/**
	 * Plugin version on the display instance, cached for ten minutes.
	 *
	 * @param string   $conn  Connection id.
	 * @param callable $fetch Returns the version or null.
	 * @param int      $now   Time.
	 */
	public static function plugin_version( string $conn, callable $fetch, int $now ): ?string {
		$all = get_option( self::PLUGIN_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$row = $all[ $conn ] ?? null;
		if ( is_array( $row ) && $now - (int) $row['at'] < 600 ) {
			return '' === $row['version'] ? null : (string) $row['version'];
		}
		$version = $fetch();

		$all[ $conn ] = array(
			'version' => (string) $version,
			'at'      => $now,
		);
		update_option( self::PLUGIN_OPTION, $all, false );
		return $version;
	}
}
