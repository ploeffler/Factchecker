<?php
/**
 * Pull, display side: fetches changed posts from the executor and applies them locally,
 * then applies the clean-up plan the executor sends. The executor wins: local changes are overwritten.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Driver;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Repository;
use Factchecker\Connections\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Driver "mirror_pull" ("Executor (pull)") and the pull run.
 */
final class Puller implements Driver {

	public const HOOK   = 'factchecker_mirror_pull';
	public const STATE  = 'factchecker_mirror_pull_state';
	public const EVERY  = 900;
	public const ROUNDS = 10;

	/**
	 * Registers the driver and the cron hook.
	 */
	public static function register(): void {
		add_filter(
			'factchecker_connection_drivers',
			static function ( $drivers ) {
				$drivers[ self::id() ] = self::class;
				return $drivers;
			}
		);
		add_action( self::HOOK, array( self::class, 'cron' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ), 30 );
	}

	/** {@inheritDoc} */
	public static function id(): string {
		return 'mirror_pull';
	}

	/** {@inheritDoc} */
	public static function type(): string {
		return 'mirror';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return __( 'Executor (pull, on the display instance)', 'cross-source-fact-check' );
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'base_url'   => array( __( 'Address of the executor (https)', 'cross-source-fact-check' ), 'url', '' ),
			'pickup_key' => array( __( 'Pickup key (created on the executor for this display instance)', 'cross-source-fact-check' ), 'password', '' ),
			'author_id'  => array( __( 'Author of the pulled posts: user ID here (empty = the executor sends none, the first administrator is used)', 'cross-source-fact-check' ), 'text', '' ),
		);
	}

	/**
	 * Encrypts the pickup key when the form is saved.
	 *
	 * @param string $field Field key.
	 * @param string $value Value.
	 */
	public static function protect_secret( string $field, string $value ): string {
		return 'pickup_key' === $field ? Vault::protect( $value ) : $value;
	}

	/** {@inheritDoc} */
	public static function paid(): bool {
		return false;
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => __( 'Executor (a WordPress site you run)', 'cross-source-fact-check' ),
			'purpose'     => __( 'Fetches the posts of the executor to show them on this site.', 'cross-source-fact-check' ),
			'data'        => __( 'The pickup key is sent to the address you enter; the posts, categories, tags and featured images come back. Nothing is fetched without a connection.', 'cross-source-fact-check' ),
			'terms_url'   => '',
			'privacy_url' => '',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		return null;
	}

	/** {@inheritDoc} */
	public function status( Connection $c ): Status {
		$now = time();
		if ( '' === $c->get( 'base_url' ) || '' === $c->get( 'pickup_key' ) ) {
			return new Status( Status::NOT_CONFIGURED, null, false, null, null, null, __( 'Address and pickup key are missing.', 'cross-source-fact-check' ), $now, null, $now );
		}
		$start = microtime( true );
		try {
			$data = self::fetch( $c, $now, 1 );
		} catch ( \Throwable $e ) {
			return new Status( Status::ERROR, true, null, null, null, null, self::mask( $c, $e->getMessage() ), $now, (int) round( ( microtime( true ) - $start ) * 1000 ), $now );
		}
		$version = (string) ( $data['version'] ?? '' );
		$note    = '' === $version ? null : ( defined( 'FACTCHECKER_VERSION' ) && FACTCHECKER_VERSION !== $version
			/* translators: 1: version on the executor, 2: version here */
			? sprintf( __( 'plugin there %1$s differs from %2$s here: please update', 'cross-source-fact-check' ), $version, FACTCHECKER_VERSION )
			/* translators: %s: version */
			: sprintf( __( 'plugin there %s', 'cross-source-fact-check' ), $version ) );
		return new Status( Status::OK, true, true, null, $note, new Quota( Quota::UNLIMITED, null, null, 'calls', 'provider' ), null, null, (int) round( ( microtime( true ) - $start ) * 1000 ), $now );
	}

	/**
	 * Removes the key from a message.
	 *
	 * @param Connection $c    Connection.
	 * @param string     $text Text.
	 */
	private static function mask( Connection $c, string $text ): string {
		$key = Vault::reveal( $c->get( 'pickup_key' ) );
		return strlen( $key ) >= 4 ? str_replace( $key, '***', $text ) : $text;
	}

	/**
	 * One request to the pickup route.
	 *
	 * @param Connection    $c    Connection.
	 * @param int           $since Changes after this time.
	 * @param int           $page  Page.
	 * @param callable|null $http  fn(string $url, array $headers): array{0:int,1:mixed}; default wp_remote_get.
	 * @return array<string,mixed>
	 * @throws MirrorException On failure.
	 */
	public static function fetch( Connection $c, int $since, int $page, ?callable $http = null ): array {
		$base = untrailingslashit( trim( $c->get( 'base_url' ) ) );
		if ( 'https' !== strtolower( (string) wp_parse_url( $base, PHP_URL_SCHEME ) ) ) {
			throw new MirrorException( esc_html__( 'The address of the executor must use https.', 'cross-source-fact-check' ) );
		}
		$url                   = $base . '/wp-json/factchecker/v1/mirror/pickup?' . http_build_query(
			array(
				'since' => $since,
				'page'  => $page,
			)
		);
		$headers               = array(
			'Accept'       => 'application/json',
			Pickup::HEADER => Vault::reveal( $c->get( 'pickup_key' ) ),
		);
		$http                  = $http ?? static function ( string $url, array $headers ): array {
			$response = wp_remote_get(
				$url,
				array(
					'timeout' => 30,
					'headers' => $headers,
				)
			);
			if ( is_wp_error( $response ) ) {
				throw new MirrorException( esc_html( $response->get_error_message() ) );
			}
			return array( (int) wp_remote_retrieve_response_code( $response ), json_decode( (string) wp_remote_retrieve_body( $response ), true ) );
		};
		list( $status, $data ) = $http( $url, $headers );
		if ( 401 === $status || 403 === $status ) {
			throw new MirrorException( esc_html__( 'Pickup key rejected.', 'cross-source-fact-check' ), (int) $status );
		}
		if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) {
			/* translators: %d: HTTP status */
			throw new MirrorException( esc_html( sprintf( __( 'The executor answered with HTTP %d.', 'cross-source-fact-check' ), $status ) ), (int) $status );
		}
		return $data;
	}

	/**
	 * Works one connection: fetches all pages since the last run, applies them, applies the clean-up plan.
	 *
	 * @param Connection    $c     Connection.
	 * @param Store         $store Local posts.
	 * @param callable|null $http  See fetch().
	 * @param int           $now   Time.
	 * @return array{posts:int,pruned:int}
	 * @throws MirrorException On failure; the position is only moved after a complete run.
	 */
	public static function pull( Connection $c, Store $store, ?callable $http = null, int $now = 0 ): array {
		$now    = $now ? $now : time();
		$state  = (array) get_option( self::STATE, array() );
		$since  = (int) ( $state[ $c->id ]['since'] ?? 0 );
		$count  = 0;
		$author = max( 0, (int) $c->get( 'author_id' ) );
		$plan   = array();
		$mark   = $now;
		for ( $page = 1; $page <= self::ROUNDS; ++$page ) {
			$data = self::fetch( $c, $since, $page, $http );
			$mark = min( $mark, (int) ( $data['now'] ?? $now ) );
			$plan = (array) ( $data['prune'] ?? array() );
			foreach ( (array) ( $data['posts'] ?? array() ) as $post ) {
				if ( is_array( $post ) && (int) ( $post['id'] ?? 0 ) > 0 ) {
					$store->save( $c->id, (int) $post['id'], $post, $author );
					++$count;
				}
			}
			if ( empty( $data['more'] ) ) {
				$state[ $c->id ] = array(
					'since'   => $mark,
					'last_ok' => $now,
				);
				update_option( self::STATE, $state, false );
				return array(
					'posts'  => $count,
					'pruned' => self::prune( $c->id, $store, $plan, $now ),
				);
			}
			// Position inside a long run: the next call continues from the same time, pages move on.
		}
		return array(
			'posts'  => $count,
			'pruned' => 0,
		);
	}

	/**
	 * Applies the clean-up plan of the executor to the pulled posts.
	 *
	 * @param string              $conn  Connection id.
	 * @param Store               $store Local posts.
	 * @param array<string,mixed> $plan  keep_days, trash_days.
	 * @param int                 $now   Time.
	 * @return int Number of posts trashed or deleted.
	 */
	public static function prune( string $conn, Store $store, array $plan, int $now ): int {
		$n    = 0;
		$keep = (int) ( $plan['keep_days'] ?? 0 );
		if ( $keep > 0 ) {
			foreach ( $store->published_before( $conn, $now - $keep * DAY_IN_SECONDS ) as $id ) {
				$store->trash( $id );
				++$n;
			}
		}
		$days = (int) ( $plan['trash_days'] ?? 0 );
		if ( $days > 0 ) {
			foreach ( $store->trashed_before( $conn, $now - $days * DAY_IN_SECONDS ) as $id ) {
				$store->delete( $id );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Cron: pulls every switched-on pull connection, then plans the next run.
	 */
	public static function cron(): void {
		$store = new WpStore();
		foreach ( Repository::all() as $c ) {
			if ( self::id() === $c->driver && $c->enabled && '' !== $c->get( 'base_url' ) && '' !== $c->get( 'pickup_key' ) ) {
				try {
					self::pull( $c, $store );
				} catch ( \Throwable $e ) {
					$state                    = (array) get_option( self::STATE, array() );
					$state[ $c->id ]['error'] = substr( self::mask( $c, $e->getMessage() ), 0, 300 );
					update_option( self::STATE, $state, false );
				}
			}
		}
		wp_schedule_single_event( time() + self::EVERY, self::HOOK );
	}

	/**
	 * Starts the cycle when a pull connection exists and nothing is planned.
	 */
	public static function ensure_scheduled(): void {
		if ( wp_next_scheduled( self::HOOK ) ) {
			return;
		}
		foreach ( Repository::all() as $c ) {
			if ( self::id() === $c->driver && $c->enabled ) {
				wp_schedule_single_event( time() + 60, self::HOOK );
				return;
			}
		}
	}
}
