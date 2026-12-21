<?php
/**
 * Transfers one post to a display instance, or trashes it there. The executor wins:
 * what is on the display instance is overwritten.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * Works on a snapshot of the local post (see Snapshot) and a Client; touches no WordPress data itself
 * except the remote ids kept by State.
 */
final class Sync {

	/**
	 * Post meta that is sent when the plugin runs on the display instance too.
	 */
	public const META = array(
		'_fc_summary',
		'_fc_section_path',
		'_fc_breaking_until',
		'_fc_article_count',
		'_fc_image',
		'_fc_image_provider',
		'_fc_image_model',
		'_fc_image_publisher',
		'_fc_image_page',
		'_fc_claimreview',
		'_fc_lang',
		'_fc_translation_group',
	);

	/**
	 * Client of the display instance.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Id of the connection.
	 *
	 * @var string
	 */
	private string $conn;

	/**
	 * Creates the sync for one connection.
	 *
	 * @param Client $client Client.
	 */
	public function __construct( Client $client ) {
		$this->client = $client;
		$this->conn   = $client->connection()->id;
	}

	/**
	 * Creates or updates the copy of a post.
	 *
	 * @param array<string,mixed> $snap Snapshot of the local post.
	 * @return int Remote post id.
	 * @throws MirrorException On failure.
	 */
	public function upsert( array $snap ): int {
		if ( 'trash' === $snap['status'] ) {
			$this->trash( (int) $snap['id'] );
			return State::remote_id( $this->conn, (int) $snap['id'] );
		}
		$post   = (int) $snap['id'];
		$plugin = null !== State::plugin_version( $this->conn, fn() => $this->client->plugin_version(), time() );
		$body   = array(
			'title'      => (string) $snap['title'],
			'content'    => $this->content( (string) $snap['content'], ! $plugin ),
			'excerpt'    => (string) $snap['excerpt'],
			'status'     => (string) $snap['status'],
			'slug'       => (string) $snap['slug'],
			'date_gmt'   => (string) $snap['date_gmt'],
			'categories' => $this->category_ids( Mapping::apply( $this->client->connection()->get( 'section_map' ), (array) $snap['categories'] ) ),
			'tags'       => $this->tag_ids( (array) $snap['tags'] ),
		);
		$author = $this->author( (string) ( $snap['author'] ?? '' ) );
		if ( $author > 0 ) {
			$body['author'] = $author;
		}
		if ( ! empty( $snap['thumb'] ) ) {
			$body['featured_media'] = $this->media( $post, (array) $snap['thumb'] );
		} else {
			$body['featured_media'] = 0;
		}
		if ( $plugin && ! empty( $snap['meta'] ) ) {
			$body['meta'] = array_intersect_key( array_map( 'strval', (array) $snap['meta'] ), array_flip( self::META ) );
		}

		$remote = State::remote_id( $this->conn, $post );
		if ( $remote > 0 ) {
			list( $status, $data ) = $this->client->request( 'POST', '/wp/v2/posts/' . $remote, $body );
			if ( 404 === $status ) {
				$remote = 0; // Deleted on the display instance: create it again.
				State::set_remote_id( $this->conn, $post, 0 );
			}
		}
		if ( $remote < 1 ) {
			$remote         = $this->find_by_slug( (string) $snap['slug'] );
			list( , $data ) = $remote > 0
				? $this->client->request( 'POST', '/wp/v2/posts/' . $remote, $body )
				: $this->client->request( 'POST', '/wp/v2/posts', $body );
		}
		$id = is_array( $data ?? null ) ? (int) ( $data['id'] ?? 0 ) : 0;
		if ( $id < 1 ) {
			throw new MirrorException( esc_html__( 'The display instance did not return a post id.', 'cross-source-fact-check' ) );
		}
		State::set_remote_id( $this->conn, $post, $id );
		return $id;
	}

	/**
	 * Remote author: the chosen fixed user (empty = the user of the connection), or the user with the name
	 * of the local author when "take over" is chosen and that name exists there; else the fixed one.
	 *
	 * @param string $name Local author name.
	 * @return int Remote user id, 0 = leave to the connection's user.
	 */
	private function author( string $name ): int {
		$conn  = $this->client->connection();
		$fixed = (int) $conn->get( 'author_id' );
		if ( 'take' !== $conn->get( 'author_mode', 'fixed' ) || '' === $name ) {
			return max( 0, $fixed );
		}
		$key = 'user|' . mb_strtolower( $name );
		$id  = State::term( $this->conn, $key );
		if ( $id < 1 ) {
			try {
				list( , $found ) = $this->client->request(
					'GET',
					'/wp/v2/users',
					null,
					array(
						'search'  => $name,
						'context' => 'edit',
						'_fields' => 'id,name',
					)
				);
			} catch ( MirrorException $e ) {
				unset( $e );
				$found = array(); // No right to list users: the fixed author stays.
			}
			foreach ( (array) $found as $row ) {
				if ( is_array( $row ) && 0 === strcasecmp( html_entity_decode( (string) ( $row['name'] ?? '' ) ), $name ) ) {
					$id = (int) $row['id'];
					State::set_term( $this->conn, $key, $id );
					break;
				}
			}
		}
		return $id > 0 ? $id : max( 0, $fixed );
	}

	/**
	 * Moves the copy of a post to the trash of the display instance.
	 *
	 * @param int      $post   Local post id.
	 * @param int|null $remote Remote id when the local post is gone; null = look it up.
	 * @throws MirrorException On failure.
	 */
	public function trash( int $post, ?int $remote = null ): void {
		$remote = null !== $remote ? $remote : State::remote_id( $this->conn, $post );
		if ( $remote < 1 ) {
			return; // Never transferred.
		}
		$this->client->request( 'DELETE', '/wp/v2/posts/' . $remote ); // Without "force": the post goes to the trash. 404 = already gone.
	}

	/**
	 * Post content for the display instance. Without the plugin there, the style of the
	 * report blocks travels with the post (unless switched off).
	 *
	 * @param string $content Content.
	 * @param bool   $style   Prepend the style.
	 */
	private function content( string $content, bool $style ): string {
		if ( ! $style || '0' === $this->client->connection()->get( 'embed_style', '1' ) ) {
			return $content;
		}
		$css = self::style();
		return '' === $css ? $content : "<!-- wp:html -->\n<style>" . $css . "</style>\n<!-- /wp:html -->\n\n" . $content;
	}

	/**
	 * Style of the report blocks (the frontend style of the plugin), minified.
	 */
	public static function style(): string {
		$file = defined( 'FACTCHECKER_DIR' ) ? FACTCHECKER_DIR . 'assets/frontend.css' : '';
		$css  = '' !== $file && is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$css  = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$css  = (string) preg_replace( '/\s+/', ' ', $css );
		return str_replace( '</style', '', trim( $css ) );
	}

	/**
	 * Uploads the featured image once per local attachment.
	 *
	 * @param int                 $post  Local post id.
	 * @param array<string,mixed> $thumb Attachment: id, file, name, mime, alt.
	 * @return int Remote media id.
	 * @throws MirrorException On failure.
	 */
	private function media( int $post, array $thumb ): int {
		$local  = (int) $thumb['id'];
		$remote = State::media( $this->conn, $post, $local );
		if ( $remote > 0 ) {
			return $remote;
		}
		$remote = $this->client->upload( (string) $thumb['file'], (string) $thumb['name'], (string) $thumb['mime'], (string) ( $thumb['alt'] ?? '' ) );
		State::set_media( $this->conn, $post, $local, $remote );
		return $remote;
	}

	/**
	 * Remote category ids for local category paths; every term on a path is assigned.
	 *
	 * @param array<int,array<int,string>> $paths Paths of names from the top.
	 * @return int[]
	 */
	private function category_ids( array $paths ): array {
		$ids = array();
		foreach ( $paths as $path ) {
			$parent_id = 0;
			foreach ( (array) $path as $name ) {
				$parent_id = $this->term( 'categories', (string) $name, $parent_id );
				$ids[]     = $parent_id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Remote tag ids.
	 *
	 * @param string[] $names Tag names.
	 * @return int[]
	 */
	private function tag_ids( array $names ): array {
		$ids = array();
		foreach ( $names as $name ) {
			$ids[] = $this->term( 'tags', (string) $name, 0 );
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Finds or creates a term on the display instance.
	 *
	 * @param string $taxonomy categories|tags.
	 * @param string $name     Name.
	 * @param int    $parent_id Remote parent id (categories).
	 * @throws MirrorException On failure.
	 */
	private function term( string $taxonomy, string $name, int $parent_id ): int {
		$key    = $taxonomy . '|' . $parent_id . '|' . strtolower( $name );
		$cached = State::term( $this->conn, $key );
		if ( $cached > 0 ) {
			return $cached;
		}
		$query = array(
			'search'   => $name,
			'per_page' => 100,
			'_fields'  => 'id,name,parent',
		);
		if ( 'categories' === $taxonomy ) {
			$query['parent'] = $parent_id;
		}
		list( , $found ) = $this->client->request( 'GET', '/wp/v2/' . $taxonomy, null, $query );
		foreach ( (array) $found as $row ) {
			if ( is_array( $row ) && 0 === strcasecmp( html_entity_decode( (string) ( $row['name'] ?? '' ) ), $name ) ) {
				State::set_term( $this->conn, $key, (int) $row['id'] );
				return (int) $row['id'];
			}
		}
		$new = array( 'name' => $name );
		if ( 'categories' === $taxonomy && $parent_id > 0 ) {
			$new['parent'] = $parent_id;
		}
		list( , $data ) = $this->client->request( 'POST', '/wp/v2/' . $taxonomy, $new );
		$id             = is_array( $data ) ? (int) ( $data['id'] ?? 0 ) : 0;
		if ( $id < 1 ) {
			throw new MirrorException( esc_html__( 'The display instance did not return a term id.', 'cross-source-fact-check' ) );
		}
		State::set_term( $this->conn, $key, $id );
		return $id;
	}

	/**
	 * Id of a post with this slug on the display instance (any status), or 0. Makes a repeated
	 * transfer after a lost answer find the copy instead of making a second one.
	 *
	 * @param string $slug Slug.
	 */
	private function find_by_slug( string $slug ): int {
		if ( '' === $slug ) {
			return 0;
		}
		list( , $data ) = $this->client->request(
			'GET',
			'/wp/v2/posts',
			null,
			array(
				'slug'    => $slug,
				'status'  => 'any',
				'context' => 'edit',
				'_fields' => 'id',
			)
		);
		return is_array( $data ) && isset( $data[0]['id'] ) ? (int) $data[0]['id'] : 0;
	}
}
