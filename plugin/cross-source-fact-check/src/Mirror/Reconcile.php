<?php
/**
 * Comparison of the posts here with the copies on a display instance (button and nightly),
 * and the clean-up plan of a display instance. The executor wins: differences are queued for transfer.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Diff, queueing of repairs, clean-up.
 */
final class Reconcile {

	public const HOOK  = 'factchecker_mirror_nightly';
	public const STATE = 'factchecker_mirror_reconcile';
	public const PAGES = 20;

	/**
	 * Hooks the nightly run.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'nightly' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ), 30 );
	}

	/**
	 * Plans the next night (about 3:30 UTC) when push connections exist and nothing is planned.
	 */
	public static function ensure_scheduled(): void {
		if ( wp_next_scheduled( self::HOOK ) || ! Queue::targets() ) {
			return;
		}
		$at = strtotime( 'tomorrow 03:30 UTC' );
		wp_schedule_single_event( $at ? $at : time() + DAY_IN_SECONDS, self::HOOK );
	}

	/**
	 * Cron: reconciles every push connection, then plans the next night.
	 */
	public static function nightly(): void {
		foreach ( Queue::targets() as $c ) {
			try {
				self::run( $c );
			} catch ( \Throwable $e ) {
				self::remember( $c->id, array( 'error' => substr( ( new Client( $c ) )->mask( $e->getMessage() ), 0, 300 ) ) );
			}
		}
		self::ensure_scheduled();
	}

	/**
	 * Differences between local and remote posts.
	 *
	 * @param array<int,array<string,mixed>> $local  Local id => {remote:int,title,slug,status,date:int}.
	 * @param array<int,array<string,mixed>> $remote Remote id => {title,slug,status}.
	 * @param int                            $cutoff Posts dated before this time are left alone (the clean-up plan removes them there); 0 = none.
	 * @return array{missing:int[],changed:int[],trash:int[]} Local ids: to create again, to overwrite, to trash there.
	 */
	public static function diff( array $local, array $remote, int $cutoff = 0 ): array {
		$out = array(
			'missing' => array(),
			'changed' => array(),
			'trash'   => array(),
		);
		foreach ( $local as $id => $row ) {
			if ( $cutoff > 0 && (int) $row['date'] < $cutoff ) {
				continue;
			}
			$remote_id = (int) $row['remote'];
			$gone      = 'trash' === $row['status'];
			if ( $remote_id < 1 || ! isset( $remote[ $remote_id ] ) ) {
				if ( ! $gone && ! in_array( $row['status'], array( 'auto-draft', 'inherit' ), true ) ) {
					$out['missing'][] = (int) $id;
				}
				continue;
			}
			$there = $remote[ $remote_id ];
			if ( $gone ) {
				if ( 'trash' !== $there['status'] ) {
					$out['trash'][] = (int) $id;
				}
				continue;
			}
			if ( $there['status'] !== $row['status'] || $there['slug'] !== $row['slug'] || self::plain( (string) $there['title'] ) !== self::plain( (string) $row['title'] ) ) {
				$out['changed'][] = (int) $id;
			}
		}
		return $out;
	}

	/**
	 * Title for comparison.
	 *
	 * @param string $title Title.
	 */
	private static function plain( string $title ): string {
		return trim( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Compares one connection and queues the repairs; applies the clean-up plan.
	 *
	 * @param Connection  $c      Connection.
	 * @param Client|null $client Client (tests).
	 * @return array{missing:int,changed:int,trash:int,pruned:int}
	 * @throws MirrorException On failure.
	 */
	public static function run( Connection $c, ?Client $client = null ): array {
		$client = $client ?? new Client( $c );
		$keep   = max( 0, (int) $c->get( 'keep_days' ) );
		$cutoff = $keep > 0 ? time() - $keep * DAY_IN_SECONDS : 0;
		$local  = self::local_rows( $c->id );
		$remote = array_replace( self::remote_rows( $client, 'any' ), self::remote_rows( $client, 'trash' ) );
		$diff   = self::diff( $local, $remote, $cutoff );
		foreach ( array_merge( $diff['missing'], $diff['changed'] ) as $id ) {
			if ( ! empty( $local[ $id ]['remote'] ) && ! isset( $remote[ $local[ $id ]['remote'] ] ) ) {
				State::set_remote_id( $c->id, $id, 0 ); // The copy is gone there: transfer creates it again.
			}
			Queue::enqueue( $id, 'upsert', 0, array(), $c->id );
		}
		foreach ( $diff['trash'] as $id ) {
			Queue::enqueue( $id, 'trash', 0, array(), $c->id );
		}
		$result = array(
			'missing' => count( $diff['missing'] ),
			'changed' => count( $diff['changed'] ),
			'trash'   => count( $diff['trash'] ),
			'pruned'  => self::prune( $c, $client, $local, $remote ),
		);
		self::remember(
			$c->id,
			array(
				'at'     => time(),
				'result' => $result,
				'error'  => '',
			)
		);
		return $result;
	}

	/**
	 * Clean-up plan: posts older than "keep_days" go to the trash there, posts that were in the trash there
	 * longer than "trash_days" are deleted for good. Only copies this site transferred are touched.
	 *
	 * @param Connection                     $c      Connection.
	 * @param Client                         $client Client.
	 * @param array<int,array<string,mixed>> $local  Local rows.
	 * @param array<int,array<string,mixed>> $remote Remote rows.
	 * @return int Number of posts trashed or deleted.
	 */
	private static function prune( Connection $c, Client $client, array $local, array $remote ): int {
		$n    = 0;
		$keep = max( 0, (int) $c->get( 'keep_days' ) );
		$days = max( 0, (int) $c->get( 'trash_days' ) );
		$ours = array();
		foreach ( $local as $local_id => $row ) {
			if ( (int) $row['remote'] > 0 ) {
				$ours[ (int) $row['remote'] ] = (int) $local_id;
			}
		}
		if ( $keep > 0 ) {
			foreach ( $ours as $remote_id => $local_id ) {
				$row = $local[ $local_id ];
				if ( (int) $row['date'] < time() - $keep * DAY_IN_SECONDS && isset( $remote[ $remote_id ] ) && 'trash' !== $remote[ $remote_id ]['status'] ) {
					$client->request( 'DELETE', '/wp/v2/posts/' . $remote_id );
					++$n;
				}
			}
		}
		if ( $days > 0 ) {
			list( , $old ) = $client->request(
				'GET',
				'/wp/v2/posts',
				null,
				array(
					'status'   => 'trash',
					'before'   => gmdate( 'Y-m-d\TH:i:s', time() - $days * DAY_IN_SECONDS ),
					'per_page' => 100,
					'_fields'  => 'id',
					'context'  => 'edit',
				)
			);
			foreach ( (array) $old as $row ) {
				$id = is_array( $row ) ? (int) ( $row['id'] ?? 0 ) : 0;
				if ( $id > 0 && isset( $ours[ $id ] ) ) {
					$client->request( 'DELETE', '/wp/v2/posts/' . $id, null, array( 'force' => 'true' ) );
					State::set_remote_id( $c->id, $ours[ $id ], 0 );
					++$n;
				}
			}
		}
		return $n;
	}

	/**
	 * Local posts of the pipeline with their remote ids.
	 *
	 * @param string $conn Connection id.
	 * @return array<int,array<string,mixed>>
	 */
	private static function local_rows( string $conn ): array {
		$rows = array();
		$ids  = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- nightly job.
			)
		);
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post ) {
				$rows[ (int) $id ] = array(
					'remote' => State::remote_id( $conn, (int) $id ),
					'title'  => (string) $post->post_title,
					'slug'   => (string) $post->post_name,
					'status' => (string) $post->post_status,
					'date'   => (int) strtotime( $post->post_date_gmt . ' UTC' ),
				);
			}
		}
		return $rows;
	}

	/**
	 * Remote posts by id, all pages.
	 *
	 * @param Client $client Client.
	 * @param string $status any|trash.
	 * @return array<int,array<string,string>>
	 */
	private static function remote_rows( Client $client, string $status ): array {
		$rows = array();
		for ( $page = 1; $page <= self::PAGES; ++$page ) {
			list( , $data ) = $client->request(
				'GET',
				'/wp/v2/posts',
				null,
				array(
					'status'   => $status,
					'context'  => 'edit',
					'per_page' => 100,
					'page'     => $page,
					'_fields'  => 'id,title,slug,status',
				)
			);
			if ( ! is_array( $data ) || ! $data ) {
				break;
			}
			foreach ( $data as $row ) {
				if ( is_array( $row ) && (int) ( $row['id'] ?? 0 ) > 0 ) {
					$title                    = $row['title'] ?? '';
					$rows[ (int) $row['id'] ] = array(
						'title'  => is_array( $title ) ? (string) ( $title['raw'] ?? $title['rendered'] ?? '' ) : (string) $title,
						'slug'   => (string) ( $row['slug'] ?? '' ),
						'status' => (string) ( $row['status'] ?? '' ),
					);
				}
			}
			if ( count( $data ) < 100 ) {
				break;
			}
		}
		return $rows;
	}

	/**
	 * Keeps the last result of a connection.
	 *
	 * @param string              $conn Connection id.
	 * @param array<string,mixed> $row  Values.
	 */
	private static function remember( string $conn, array $row ): void {
		$all          = (array) get_option( self::STATE, array() );
		$all[ $conn ] = array_merge( (array) ( $all[ $conn ] ?? array() ), $row );
		update_option( self::STATE, $all, false );
	}

	/**
	 * Last result of a connection: at, result, error.
	 *
	 * @param string $conn Connection id.
	 * @return array<string,mixed>
	 */
	public static function last( string $conn ): array {
		$all = (array) get_option( self::STATE, array() );
		return (array) ( $all[ $conn ] ?? array() );
	}
}
