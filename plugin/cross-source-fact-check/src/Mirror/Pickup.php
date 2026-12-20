<?php
/**
 * Pull, executor side: the display instance fetches changed posts with a pickup key.
 *
 * Each display connection in "pull" mode has its own key; only a hash of it is stored here.
 * The route answers only to a valid key, never to a logged-in user.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Pickup keys and the answer of the route.
 */
final class Pickup {

	public const PAGE   = 20;
	public const HEADER = 'X-Factchecker-Pickup';

	/**
	 * Hooks the route.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
	}

	/**
	 * Registers factchecker/v1/mirror/pickup.
	 */
	public static function register_route(): void {
		register_rest_route(
			'factchecker/v1',
			'/mirror/pickup',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'handle' ),
				'permission_callback' => array( self::class, 'allowed' ),
			)
		);
	}

	/**
	 * Hash of a key as it is stored.
	 *
	 * @param string $key Key.
	 */
	public static function hash( string $key ): string {
		return hash( 'sha256', $key );
	}

	/**
	 * Makes a new key for a display connection in pull mode and stores its hash. The key is returned once.
	 *
	 * @param Connection $c Connection.
	 * @return string Key in plain text.
	 */
	public static function create_key( Connection $c ): string {
		$key = wp_generate_password( 40, false );
		Repository::save( $c->with_settings( array_merge( $c->settings, array( 'pickup_hash' => self::hash( $key ) ) ) ) );
		return $key;
	}

	/**
	 * Connection (in pull mode, switched on) that a key belongs to.
	 *
	 * @param string $key Key from the request.
	 */
	public static function connection_for( string $key ): ?Connection {
		if ( strlen( $key ) < 20 ) {
			return null;
		}
		$hash = self::hash( $key );
		foreach ( Repository::all() as $c ) {
			if ( Display::id() === $c->driver && $c->enabled && 'pull' === $c->get( 'transfer', 'push' ) && '' !== $c->get( 'pickup_hash' ) && hash_equals( $c->get( 'pickup_hash' ), $hash ) ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * Permission: a valid key.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function allowed( $request ): bool {
		return null !== self::connection_for( (string) $request->get_header( self::HEADER ) );
	}

	/**
	 * Route callback.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	public static function handle( $request ): array {
		$c = self::connection_for( (string) $request->get_header( self::HEADER ) );
		if ( ! $c ) {
			return array();
		}
		return self::payload( $c, (int) $request->get_param( 'since' ), max( 1, (int) $request->get_param( 'page' ) ) );
	}

	/**
	 * Posts changed since a time, as snapshots with this connection's section assignment and author rule applied.
	 *
	 * @param Connection $c     Connection.
	 * @param int        $since Unix time (changes after it).
	 * @param int        $page  Page, from 1.
	 * @return array<string,mixed>
	 */
	public static function payload( Connection $c, int $since, int $page = 1 ): array {
		$ids   = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
				'posts_per_page' => self::PAGE + 1,
				'paged'          => $page,
				'fields'         => 'ids',
				'orderby'        => 'modified',
				'order'          => 'ASC',
				'meta_key'       => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one request per pickup.
				'date_query'     => array(
					array(
						'column' => 'post_modified_gmt',
						'after'  => gmdate( 'Y-m-d H:i:s', $since ),
					),
				),
			)
		);
		$more  = count( $ids ) > self::PAGE;
		$posts = array();
		foreach ( array_slice( $ids, 0, self::PAGE ) as $id ) {
			$snap = Snapshot::of( (int) $id );
			if ( null === $snap ) {
				continue;
			}
			$snap['categories'] = Mapping::apply( $c->get( 'section_map' ), (array) $snap['categories'] );
			if ( ! empty( $snap['thumb'] ) ) {
				$snap['thumb'] = array(
					'url'  => (string) wp_get_attachment_url( (int) $snap['thumb']['id'] ),
					'name' => $snap['thumb']['name'],
					'alt'  => $snap['thumb']['alt'],
				);
			}
			if ( 'take' !== $c->get( 'author_mode', 'fixed' ) ) {
				$snap['author'] = '';
			}
			$posts[] = $snap;
		}
		return array(
			'version' => defined( 'FACTCHECKER_VERSION' ) ? FACTCHECKER_VERSION : '',
			'now'     => time(),
			'more'    => $more,
			'posts'   => $posts,
			'prune'   => array(
				'keep_days'  => max( 0, (int) $c->get( 'keep_days' ) ),
				'trash_days' => max( 0, (int) $c->get( 'trash_days' ) ),
			),
		);
	}
}
