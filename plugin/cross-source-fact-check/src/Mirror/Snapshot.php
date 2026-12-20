<?php
/**
 * Reads a local post into the plain array that Sync transfers.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * The only place of the transfer that reads posts, terms and files.
 */
final class Snapshot {

	/**
	 * Snapshot of a post, or null when it is no post to transfer.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>|null
	 */
	public static function of( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post || 'post' !== $post->post_type || in_array( $post->post_status, array( 'auto-draft', 'inherit' ), true ) ) {
			return null;
		}
		$categories = array();
		foreach ( (array) wp_get_post_categories( $post_id, array( 'fields' => 'all' ) ) as $term ) {
			$path = array();
			foreach ( array_reverse( get_ancestors( (int) $term->term_id, 'category', 'taxonomy' ) ) as $ancestor ) {
				$parent = get_term( (int) $ancestor, 'category' );
				if ( $parent && ! is_wp_error( $parent ) ) {
					$path[] = (string) $parent->name;
				}
			}
			$path[]       = (string) $term->name;
			$categories[] = $path;
		}
		$meta = array();
		foreach ( Sync::META as $key ) {
			$value = get_post_meta( $post_id, $key, true );
			if ( '' !== $value && false !== $value ) {
				$meta[ $key ] = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
			}
		}
		$thumb    = null;
		$thumb_id = (int) get_post_thumbnail_id( $post_id );
		$file     = $thumb_id ? get_attached_file( $thumb_id ) : false;
		if ( $thumb_id && $file && is_readable( $file ) ) {
			$type  = wp_check_filetype( $file );
			$thumb = array(
				'id'   => $thumb_id,
				'file' => $file,
				'name' => basename( $file ),
				'mime' => (string) ( $type['type'] ?: 'image/jpeg' ),
				'alt'  => (string) get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ),
			);
		}
		$gmt = '0000-00-00 00:00:00' !== $post->post_date_gmt ? strtotime( $post->post_date_gmt . ' UTC' ) : time();
		return array(
			'id'         => $post_id,
			'title'      => (string) $post->post_title,
			'content'    => (string) $post->post_content,
			'excerpt'    => (string) $post->post_excerpt,
			'status'     => (string) $post->post_status,
			'slug'       => (string) $post->post_name,
			'author'     => (string) get_the_author_meta( 'display_name', (int) $post->post_author ),
			'date_gmt'   => gmdate( 'Y-m-d\TH:i:s', (int) $gmt ),
			'categories' => $categories,
			'tags'       => array_map( 'strval', (array) wp_get_post_tags( $post_id, array( 'fields' => 'names' ) ) ),
			'meta'       => $meta,
			'thumb'      => $thumb,
		);
	}
}
