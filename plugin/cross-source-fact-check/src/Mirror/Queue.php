<?php
/**
 * Queue of transfers to display instances, with retries and status.
 *
 * Every change of a post becomes one entry per display connection (a later change replaces an
 * earlier one, so a repeated transfer is harmless). A run works the due entries; a failure
 * schedules the next try after 1, 5, 15 and 60 minutes, then hourly, up to 10 tries, and then
 * waits for "Retry".
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Option-based queue plus WordPress hooks that fill it.
 */
final class Queue {

	public const OPTION   = 'factchecker_mirror_queue';
	public const STATE    = 'factchecker_mirror_state';
	public const HOOK     = 'factchecker_mirror_run';
	public const MAX_TRY  = 10;
	public const SETTLE   = 60;
	public const BATCH    = 20;
	public const DEGRADED = 3;

	/**
	 * Waiting times after a failed try, in seconds; the last one repeats.
	 */
	private const BACKOFF = array( 60, 300, 900, 3600 );

	/**
	 * Registers the hooks that queue changes and the cron hook that works the queue.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'updated_post_meta', array( self::class, 'on_meta' ), 10, 3 );
		add_action( 'added_post_meta', array( self::class, 'on_meta' ), 10, 3 );
		add_action( 'save_post_post', array( self::class, 'on_save' ), 20, 1 );
		add_action( 'wp_trash_post', array( self::class, 'on_trash' ) );
		add_action( 'untrashed_post', array( self::class, 'on_save' ) );
		add_action( 'before_delete_post', array( self::class, 'on_delete' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ), 30 );
	}

	/**
	 * Delay in seconds before the next try after $tries failed tries.
	 *
	 * @param int $tries Failed tries so far (1 = the first one failed).
	 */
	public static function backoff( int $tries ): int {
		return self::BACKOFF[ min( max( $tries, 1 ), count( self::BACKOFF ) ) - 1 ];
	}

	/**
	 * Entries.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all(): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Replaces the stored entries.
	 *
	 * @param array<string,array<string,mixed>> $items Entries.
	 */
	private static function save( array $items ): void {
		update_option( self::OPTION, $items, false );
	}

	/**
	 * Display connections that are switched on and complete.
	 *
	 * @return Connection[]
	 */
	public static function targets(): array {
		return array_values(
			array_filter(
				Repository::all(),
				static fn( Connection $c ): bool => Display::id() === $c->driver && $c->enabled && 'pull' !== $c->get( 'transfer', 'push' ) && '' !== $c->get( 'base_url' ) && '' !== $c->get( 'user' ) && '' !== $c->get( 'app_password' )
			)
		);
	}

	/**
	 * Queues a change for every display connection. A newer entry replaces an older one.
	 *
	 * @param int    $post_id Local post.
	 * @param string $action  upsert|trash|delete.
	 * @param int    $delay   Seconds until the first try.
	 * @param array<string,int> $remote Remote ids by connection (for delete, when the post is gone).
	 * @param string|null       $only   Only this connection (reconciliation); null = every one.
	 */
	public static function enqueue( int $post_id, string $action, int $delay = self::SETTLE, array $remote = array(), ?string $only = null ): void {
		$items = self::all();
		$now   = time();
		foreach ( self::targets() as $c ) {
			if ( null !== $only && $c->id !== $only ) {
				continue;
			}
			$items[ $c->id . ':' . $post_id ] = array(
				'conn'   => $c->id,
				'post'   => $post_id,
				'action' => $action,
				'remote' => (int) ( $remote[ $c->id ] ?? 0 ),
				'tries'  => 0,
				'next'   => $now + $delay,
				'queued' => $now,
				'error'  => '',
				'failed' => false,
			);
		}
		self::save( $items );
		self::schedule();
	}

	/**
	 * Whether a post comes from the checking pipeline (only those are transferred).
	 *
	 * @param int $post_id Post id.
	 */
	public static function is_ours( int $post_id ): bool {
		return 'post' === get_post_type( $post_id ) && ( '' !== (string) get_post_meta( $post_id, '_fc_event_id', true ) || '' !== (string) get_post_meta( $post_id, '_fc_content_hash', true ) );
	}

	/**
	 * Meta hook: the publisher stores the content hash last, so that is the moment the post is complete.
	 *
	 * @param int    $meta_id  Meta id.
	 * @param int    $post_id  Post id.
	 * @param string $meta_key Key.
	 */
	public static function on_meta( $meta_id, $post_id, $meta_key ): void {
		unset( $meta_id );
		if ( in_array( $meta_key, array( '_fc_content_hash', '_thumbnail_id' ), true ) && self::targets() && self::is_ours( (int) $post_id ) ) {
			self::enqueue( (int) $post_id, 'upsert' );
		}
	}

	/**
	 * Save hook: edits of a post that is already ours, and restoring from the trash.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_save( $post_id ): void {
		if ( ! wp_is_post_revision( (int) $post_id ) && ! wp_is_post_autosave( (int) $post_id ) && self::targets() && self::is_ours( (int) $post_id ) ) {
			self::enqueue( (int) $post_id, 'upsert' );
		}
	}

	/**
	 * Trash hook.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_trash( $post_id ): void {
		if ( self::targets() && self::is_ours( (int) $post_id ) ) {
			self::enqueue( (int) $post_id, 'trash', 0 );
		}
	}

	/**
	 * Delete hook: deleting for good here means trash there. The remote ids are taken now, the post is about to vanish.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_delete( $post_id ): void {
		if ( ! self::targets() || ! self::is_ours( (int) $post_id ) ) {
			return;
		}
		$remote = array();
		foreach ( self::targets() as $c ) {
			$remote[ $c->id ] = State::remote_id( $c->id, (int) $post_id );
		}
		self::enqueue( (int) $post_id, 'delete', 0, $remote );
	}

	/**
	 * Works the due entries (cron hook). Runs at most BATCH entries.
	 *
	 * @param callable|null $runner Called with (entry); throws MirrorException on failure. Default: transfer for real.
	 * @param int           $now    Time.
	 * @return array{done:int,failed:int}
	 */
	public static function run( ?callable $runner = null, int $now = 0 ): array {
		$now    = $now ? $now : time();
		$runner = $runner ?? array( self::class, 'transfer' );
		$items  = self::all();
		$done   = 0;
		$failed = 0;
		$count  = 0;
		foreach ( $items as $key => $item ) {
			if ( ! empty( $item['failed'] ) || (int) $item['next'] > $now ) {
				continue;
			}
			if ( ++$count > self::BATCH ) {
				break;
			}
			try {
				$runner( $item );
				unset( $items[ $key ] );
				self::note( (string) $item['conn'], true, '', $now );
				++$done;
			} catch ( \Throwable $e ) {
				++$items[ $key ]['tries'];
				$items[ $key ]['error'] = substr( $e->getMessage(), 0, 300 );
				if ( $items[ $key ]['tries'] >= self::MAX_TRY ) {
					$items[ $key ]['failed'] = true;
				} else {
					$items[ $key ]['next'] = $now + self::backoff( (int) $items[ $key ]['tries'] );
				}
				self::note( (string) $item['conn'], false, $items[ $key ]['error'], $now );
				++$failed;
			}
		}
		self::save( $items );
		self::schedule();
		return array(
			'done'   => $done,
			'failed' => $failed,
		);
	}

	/**
	 * The real transfer of one entry.
	 *
	 * @param array<string,mixed> $item Entry.
	 * @throws MirrorException On failure.
	 */
	public static function transfer( array $item ): void {
		$c = Repository::get( (string) $item['conn'] );
		if ( ! $c || Display::id() !== $c->driver ) {
			return; // Connection removed: nothing to do.
		}
		$sync = new Sync( new Client( $c ) );
		$post = (int) $item['post'];
		if ( 'delete' === $item['action'] ) {
			$sync->trash( $post, (int) $item['remote'] );
			return;
		}
		if ( 'trash' === $item['action'] ) {
			$sync->trash( $post );
			return;
		}
		$snap = Snapshot::of( $post );
		if ( null !== $snap ) {
			$sync->upsert( $snap );
		}
	}

	/**
	 * Keeps the success and failure counters of a connection.
	 *
	 * @param string $conn  Connection id.
	 * @param bool   $ok    Result.
	 * @param string $error Error text.
	 * @param int    $now   Time.
	 */
	private static function note( string $conn, bool $ok, string $error, int $now ): void {
		$all = get_option( self::STATE, array() );
		$all = is_array( $all ) ? $all : array();
		$row = (array) ( $all[ $conn ] ?? array() );
		if ( $ok ) {
			$row['fails']   = 0;
			$row['last_ok'] = $now;
		} else {
			$row['fails']      = (int) ( $row['fails'] ?? 0 ) + 1;
			$row['last_error'] = $error;
			$row['error_at']   = $now;
		}
		$all[ $conn ] = $row;
		update_option( self::STATE, $all, false );
	}

	/**
	 * Counters of a connection: queued, failed (waiting for "Retry"), tries so far, failures in a row, last success and error.
	 *
	 * @param string $conn Connection id.
	 * @return array<string,mixed>
	 */
	public static function summary( string $conn ): array {
		$queued  = 0;
		$failed  = 0;
		$retried = 0;
		foreach ( self::all() as $item ) {
			if ( $item['conn'] !== $conn ) {
				continue;
			}
			if ( ! empty( $item['failed'] ) ) {
				++$failed;
			} else {
				++$queued;
			}
			if ( (int) $item['tries'] > 0 ) {
				++$retried;
			}
		}
		$all   = get_option( self::STATE, array() );
		$state = is_array( $all ) ? (array) ( $all[ $conn ] ?? array() ) : array();
		$fails = (int) ( $state['fails'] ?? 0 );
		return array(
			'queued'     => $queued,
			'failed'     => $failed,
			'retrying'   => $retried,
			'fails'      => $fails,
			'degraded'   => $fails >= self::DEGRADED,
			'warning'    => $fails >= 1 || $retried > 0,
			'last_ok'    => (int) ( $state['last_ok'] ?? 0 ),
			'last_error' => (string) ( $state['last_error'] ?? '' ),
			'error_at'   => (int) ( $state['error_at'] ?? 0 ),
		);
	}

	/**
	 * Makes failed entries of a connection due again ("Retry").
	 *
	 * @param string $conn Connection id.
	 * @return int Number of entries.
	 */
	public static function retry( string $conn ): int {
		$items = self::all();
		$n     = 0;
		foreach ( $items as $key => $item ) {
			if ( $item['conn'] === $conn && ( ! empty( $item['failed'] ) || (int) $item['tries'] > 0 ) ) {
				$items[ $key ]['failed'] = false;
				$items[ $key ]['tries']  = 0;
				$items[ $key ]['next']   = time();
				++$n;
			}
		}
		self::save( $items );
		self::schedule();
		return $n;
	}

	/**
	 * Queues every post of the pipeline for one connection (first transfer or full resend).
	 *
	 * @param string $conn Connection id.
	 * @return int Number of posts.
	 */
	public static function enqueue_all( string $conn ): int {
		$c = Repository::get( $conn );
		if ( ! $c || Display::id() !== $c->driver || 'pull' === $c->get( 'transfer', 'push' ) ) {
			return 0;
		}
		$ids   = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one admin action.
			)
		);
		$items = self::all();
		$now   = time();
		foreach ( $ids as $i => $id ) {
			$items[ $conn . ':' . $id ] = array(
				'conn'   => $conn,
				'post'   => (int) $id,
				'action' => 'upsert',
				'remote' => 0,
				'tries'  => 0,
				'next'   => $now + (int) floor( $i / 5 ) * 30, // A few posts every half minute.
				'queued' => $now,
				'error'  => '',
				'failed' => false,
			);
		}
		self::save( $items );
		self::schedule();
		return count( $ids );
	}

	/**
	 * Schedules the cron run for the earliest due entry.
	 */
	public static function schedule(): void {
		$next = null;
		foreach ( self::all() as $item ) {
			if ( empty( $item['failed'] ) && ( null === $next || (int) $item['next'] < $next ) ) {
				$next = (int) $item['next'];
			}
		}
		if ( null === $next ) {
			return;
		}
		$at       = max( $next, time() + 5 );
		$existing = wp_next_scheduled( self::HOOK );
		if ( ! $existing || $existing > $at + 60 ) {
			wp_schedule_single_event( $at, self::HOOK );
		}
	}

	/**
	 * Self-healing: entries without a scheduled run get one.
	 */
	public static function ensure_scheduled(): void {
		if ( self::all() && ! wp_next_scheduled( self::HOOK ) ) {
			self::schedule();
		}
	}
}
