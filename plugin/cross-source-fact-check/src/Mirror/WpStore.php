<?php
/**
 * The store on a real WordPress.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * Posts, categories, tags and the featured image through the WordPress functions.
 */
final class WpStore implements Store {

	/** {@inheritDoc} */
	public function find( string $conn, int $remote ): int {
		$ids = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_fc_pulled_' . $conn, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed lookup of one post.
				'meta_value'     => $remote, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/** {@inheritDoc} */
	public function save( string $conn, int $remote, array $post, int $author ): int {
		$id   = $this->find( $conn, $remote );
		$args = array(
			'post_type'     => 'post',
			'post_title'    => (string) $post['title'],
			'post_content'  => (string) $post['content'],
			'post_excerpt'  => (string) $post['excerpt'],
			'post_status'   => 'trash' === $post['status'] ? 'draft' : (string) $post['status'],
			'post_name'     => (string) $post['slug'],
			'post_date_gmt' => str_replace( 'T', ' ', (string) $post['date_gmt'] ),
			'post_date'     => get_date_from_gmt( str_replace( 'T', ' ', (string) $post['date_gmt'] ) ),
		);
		if ( $author > 0 ) {
			$args['post_author'] = $author;
		}
		if ( $id > 0 ) {
			$args['ID'] = $id;
			$id         = (int) wp_update_post( $args );
		} else {
			$id = (int) wp_insert_post( $args );
		}
		if ( $id < 1 ) {
			throw new MirrorException( esc_html__( 'The post could not be saved.', 'cross-source-fact-check' ) );
		}
		update_post_meta( $id, '_fc_pulled_' . $conn, $remote );
		$cats = array();
		foreach ( (array) $post['categories'] as $path ) {
			$parent = 0;
			foreach ( (array) $path as $name ) {
				$parent = (int) wp_create_category( (string) $name, $parent );
				$cats[] = $parent;
			}
		}
		wp_set_post_categories( $id, array_values( array_unique( $cats ) ) );
		wp_set_post_tags( $id, array_map( 'strval', (array) $post['tags'] ) );
		foreach ( (array) ( $post['meta'] ?? array() ) as $key => $value ) {
			if ( in_array( $key, Sync::META, true ) ) {
				update_post_meta( $id, $key, (string) $value );
			}
		}
		$this->thumbnail( $id, (array) ( $post['thumb'] ?? array() ) );
		Translations::apply( $id );
		if ( 'trash' === $post['status'] ) {
			wp_trash_post( $id );
		}
		return $id;
	}

	/**
	 * Fetches the featured image into the media library, once per source file name.
	 *
	 * @param int                 $id    Local post.
	 * @param array<string,mixed> $thumb Image: url, name, alt.
	 */
	private function thumbnail( int $id, array $thumb ): void {
		$url = (string) ( $thumb['url'] ?? '' );
		if ( '' === $url || 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || get_post_meta( $id, '_fc_pulled_image', true ) === $url ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$tmp = download_url( $url, 30 );
		if ( is_wp_error( $tmp ) ) {
			return;
		}
		$attachment = media_handle_sideload(
			array(
				'name'     => (string) ( $thumb['name'] ?? basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ),
				'tmp_name' => $tmp,
			),
			$id
		);
		if ( is_wp_error( $attachment ) ) {
			wp_delete_file( $tmp );
			return;
		}
		set_post_thumbnail( $id, (int) $attachment );
		update_post_meta( (int) $attachment, '_wp_attachment_image_alt', (string) ( $thumb['alt'] ?? '' ) );
		update_post_meta( $id, '_fc_pulled_image', $url );
	}

	/** {@inheritDoc} */
	public function trash( int $id ): void {
		wp_trash_post( $id );
	}

	/** {@inheritDoc} */
	public function published_before( string $conn, int $before ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'post',
					'post_status'    => 'publish',
					'posts_per_page' => 100,
					'fields'         => 'ids',
					'meta_key'       => '_fc_pulled_' . $conn, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only our posts, nightly.
					'date_query'     => array(
				array(
				'before' => gmdate( 'Y-m-d H:i:s', $before ),
				'column' => 'post_date_gmt',
					),
				),
				)
			)
		);
	}

	/** {@inheritDoc} */
	public function trashed_before( string $conn, int $before ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'post',
					'post_status'    => 'trash',
					'posts_per_page' => 100,
					'fields'         => 'ids',
					'meta_key'       => '_fc_pulled_' . $conn, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only our posts, nightly.
					'date_query'     => array(
				array(
				'before' => gmdate( 'Y-m-d H:i:s', $before ),
				'column' => 'post_modified_gmt',
					),
				),
				)
			)
		);
	}

	/** {@inheritDoc} */
	public function delete( int $id ): void {
		wp_delete_post( $id, true );
	}
}
