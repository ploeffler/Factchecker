<?php

namespace Factchecker\Tests;

use Factchecker\AI\Registry;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository;
use Factchecker\Mirror\Client;
use Factchecker\Mirror\Display;
use Factchecker\Mirror\Mapping;
use Factchecker\Mirror\MirrorException;
use Factchecker\Mirror\Pickup;
use Factchecker\Mirror\Puller;
use Factchecker\Mirror\Queue;
use Factchecker\Mirror\Reconcile;
use Factchecker\Mirror\State;
use Factchecker\Mirror\Store;
use Factchecker\Mirror\Sync;
use Factchecker\Mirror\Vault;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';
require_once __DIR__ . '/Support/AdminWpStubs.php';
require_once __DIR__ . '/Support/MirrorWpStubs.php';

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $length = 12, $special = true ) {
		return substr( str_repeat( 'abcdefghijklmnopqrstuvwxyz0123456789', 3 ), 0, $length );
	}
}

/** Client that answers from a script. */
final class PullTestClient extends Client {

	/** @var array<int,array{0:string,1:string,2:mixed,3:array}> */
	public array $calls = array();
	/** @var callable */
	public $answer;

	public function request( string $method, string $route, ?array $body = null, array $query = array() ): array {
		$this->calls[] = array( $method, $route, $body, $query );
		return ( $this->answer )( $method, $route, $body, $query );
	}

	public function plugin_version(): ?string {
		return null;
	}
}

/** Store in memory. */
final class MemoryStore implements Store {

	/** @var array<int,array<string,mixed>> */
	public array $posts = array();
	public int $next    = 1;
	/** @var int[] */
	public array $old = array();
	/** @var int[] */
	public array $old_trash = array();
	/** @var int[] */
	public array $trashed = array();
	/** @var int[] */
	public array $deleted = array();

	public function find( string $conn, int $remote ): int {
		foreach ( $this->posts as $id => $p ) {
			if ( $p['conn'] === $conn && $p['remote'] === $remote ) {
				return $id;
			}
		}
		return 0;
	}

	public function save( string $conn, int $remote, array $post, int $author ): int {
		$id                 = $this->find( $conn, $remote ) ?: $this->next++;
		$this->posts[ $id ] = array(
			'conn'   => $conn,
			'remote' => $remote,
			'post'   => $post,
			'author' => $author,
		);
		return $id;
	}

	public function trash( int $id ): void {
		$this->trashed[] = $id;
	}

	public function published_before( string $conn, int $before ): array {
		return $this->old;
	}

	public function trashed_before( string $conn, int $before ): array {
		return $this->old_trash;
	}

	public function delete( int $id ): void {
		$this->deleted[] = $id;
	}
}

final class MirrorPullTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_test_meta'] = array();
		$GLOBALS['fc_scheduled'] = array();
		Registry::register();
		Display::register();
		Puller::register();
	}

	private function conn( array $settings = array(), string $id = 'mirror-1', string $driver = 'mirror' ): Connection {
		return Connection::from_array(
			array(
				'id'       => $id,
				'driver'   => $driver,
				'label'    => 'Anzeige',
				'purposes' => array( 'mirror' ),
				'settings' => array_merge(
					array(
						'base_url'     => 'https://anzeige.example',
						'user'         => 'redaktion',
						'app_password' => Vault::protect( 'abcd efgh ijkl mnop' ),
					),
					$settings
				),
			)
		);
	}

	public function test_section_rules_rename_drop_and_keep_the_rest_of_a_path(): void {
		$rules = 'Politik > Inland = Nachrichten > Deutschland; Sport = ;  Kultur=Feuilleton';
		$paths = array(
			array( 'Politik', 'Inland', 'Wahl' ),
			array( 'Politik', 'Ausland' ),
			array( 'Sport', 'Fußball' ),
			array( 'kultur' ),
		);
		$this->assertSame(
			array( array( 'Nachrichten', 'Deutschland', 'Wahl' ), array( 'Politik', 'Ausland' ), array( 'Feuilleton' ) ),
			Mapping::apply( $rules, $paths )
		);
		$this->assertSame( $paths, Mapping::apply( '', $paths ) );
		$this->assertSame( $paths, Mapping::apply( 'no pair here', $paths ) );
	}

	public function test_sections_are_assigned_per_display_instance_when_sending(): void {
		$client         = new PullTestClient( $this->conn( array( 'section_map' => 'Politik > Inland = Nachrichten' ) ) );
		$client->answer = static function ( string $m, string $r, ?array $b ): array {
			if ( 'GET' === $m ) {
				return array( 200, array() );
			}
			return array( 201, array( 'id' => 'posts' === basename( $r ) ? 100 : ( 'Nachrichten' === ( $b['name'] ?? '' ) ? 31 : 32 ) ) );
		};
		( new Sync( $client ) )->upsert(
			array(
				'id'         => 7,
				'title'      => 'T',
				'content'    => '',
				'excerpt'    => '',
				'status'     => 'publish',
				'slug'       => 't',
				'date_gmt'   => '2026-12-20T10:00:00',
				'categories' => array( array( 'Politik', 'Inland' ) ),
				'tags'       => array(),
				'meta'       => array(),
				'thumb'      => null,
			)
		);
		$names = array_values( array_map( static fn( $c ) => $c[2]['name'], array_filter( $client->calls, static fn( $c ) => 'POST' === $c[0] && '/wp/v2/categories' === $c[1] ) ) );
		$this->assertSame( array( 'Nachrichten' ), $names );
	}

	public function test_author_fixed_or_taken_over_by_name(): void {
		$answer = static function ( string $m, string $r, ?array $b ): array {
			if ( 'GET' === $m && '/wp/v2/users' === $r ) {
				return array(
					200,
					array(
						array(
							'id'   => 9,
							'name' => 'Erika Muster',
						),
					),
				);
			}
			return 'GET' === $m ? array( 200, array() ) : array( 201, array( 'id' => 100 ) );
		};
		$snap   = array(
			'id'         => 7,
			'title'      => 'T',
			'content'    => '',
			'excerpt'    => '',
			'status'     => 'publish',
			'slug'       => 't',
			'date_gmt'   => '2026-12-20T10:00:00',
			'categories' => array(),
			'tags'       => array(),
			'meta'       => array(),
			'thumb'      => null,
			'author'     => 'Erika Muster',
		);
		$post   = static fn( PullTestClient $c ) => array_values( array_filter( $c->calls, static fn( $x ) => 'POST' === $x[0] && '/wp/v2/posts' === $x[1] ) )[0][2];

		$fixed         = new PullTestClient( $this->conn( array( 'author_id' => '4' ) ) );
		$fixed->answer = $answer;
		( new Sync( $fixed ) )->upsert( $snap );
		$this->assertSame( 4, $post( $fixed )['author'] );

		$take         = new PullTestClient(
			$this->conn(
				array(
					'author_mode' => 'take',
					'author_id'   => '4',
				),
				'mirror-2'
			)
		);
		$take->answer = $answer;
		( new Sync( $take ) )->upsert( $snap );
		$this->assertSame( 9, $post( $take )['author'] );

		$unknown         = new PullTestClient(
			$this->conn(
				array(
					'author_mode' => 'take',
					'author_id'   => '4',
				),
				'mirror-3'
			)
		);
		$unknown->answer = static fn( string $m, string $r ): array => 'GET' === $m ? array( 200, array() ) : array( 201, array( 'id' => 100 ) );
		( new Sync( $unknown ) )->upsert( $snap );
		$this->assertSame( 4, $post( $unknown )['author'], 'unknown name: the fixed author stays' );

		$none         = new PullTestClient( $this->conn( array(), 'mirror-4' ) );
		$none->answer = $answer;
		( new Sync( $none ) )->upsert( $snap );
		$this->assertArrayNotHasKey( 'author', $post( $none ), 'the user of the connection' );
	}

	public function test_diff_finds_missing_changed_and_trashed(): void {
		$local  = array(
			1 => array(
				'remote' => 101,
				'title'  => 'Gleich',
				'slug'   => 'gleich',
				'status' => 'publish',
				'date'   => 2000,
			),
			2 => array(
				'remote' => 102,
				'title'  => 'Neu',
				'slug'   => 'a',
				'status' => 'publish',
				'date'   => 2000,
			),
			3 => array(
				'remote' => 103,
				'title'  => 'Weg',
				'slug'   => 'weg',
				'status' => 'trash',
				'date'   => 2000,
			),
			4 => array(
				'remote' => 0,
				'title'  => 'Nie',
				'slug'   => 'nie',
				'status' => 'publish',
				'date'   => 2000,
			),
			5 => array(
				'remote' => 105,
				'title'  => 'Verschwunden',
				'slug'   => 'v',
				'status' => 'publish',
				'date'   => 2000,
			),
			6 => array(
				'remote' => 106,
				'title'  => 'Alt',
				'slug'   => 'alt',
				'status' => 'publish',
				'date'   => 10,
			),
			7 => array(
				'remote' => 0,
				'title'  => 'Papierkorb',
				'slug'   => 'p',
				'status' => 'trash',
				'date'   => 2000,
			),
		);
		$remote = array(
			101 => array(
				'title'  => 'Gleich',
				'slug'   => 'gleich',
				'status' => 'publish',
			),
			102 => array(
				'title'  => 'Geändert hier',
				'slug'   => 'a',
				'status' => 'publish',
			),
			103 => array(
				'title'  => 'Weg',
				'slug'   => 'weg',
				'status' => 'publish',
			),
		);
		$diff   = Reconcile::diff( $local, $remote, 1000 );
		$this->assertSame( array( 4, 5 ), $diff['missing'] );
		$this->assertSame( array( 2 ), $diff['changed'] );
		$this->assertSame( array( 3 ), $diff['trash'] );
		$this->assertSame(
			array(
				'missing' => array(),
				'changed' => array(),
				'trash'   => array(),
			),
			Reconcile::diff( array_slice( $local, 0, 1, true ), $remote )
		);
	}

	public function test_titles_with_entities_do_not_count_as_different(): void {
		$diff = Reconcile::diff(
			array(
				1 => array(
					'remote' => 5,
					'title'  => 'Tom & Jerry',
					'slug'   => 's',
					'status' => 'publish',
					'date'   => 1,
				),
			),
			array(
				5 => array(
					'title'  => 'Tom &amp; Jerry',
					'slug'   => 's',
					'status' => 'publish',
				),
			)
		);
		$this->assertSame( array(), $diff['changed'] );
	}

	public function test_pull_applies_posts_and_moves_the_position_only_after_a_full_run(): void {
		$c     = $this->conn(
			array(
				'base_url'   => 'https://exec.example',
				'pickup_key' => Vault::protect( 'pickupkey-pickupkey-1234' ),
				'author_id'  => '3',
			),
			'pull-1',
			'mirror_pull'
		);
		$store = new MemoryStore();
		$seen  = array();
		$http  = static function ( string $url, array $headers ) use ( &$seen ): array {
			$seen[] = array( $url, $headers );
			$page   = (int) preg_replace( '/^.*page=(\d+).*$/', '$1', $url );
			if ( 1 === $page ) {
				return array(
					200,
					array(
						'now'   => 5000,
						'more'  => true,
						'posts' => array(
							array(
								'id'    => 11,
								'title' => 'Eins',
							),
						),
						'prune' => array(),
					),
				);
			}
			return array(
				200,
				array(
					'now'   => 5001,
					'more'  => false,
					'posts' => array(
						array(
							'id'    => 12,
							'title' => 'Zwei',
						),
					),
					'prune' => array( 'keep_days' => 0 ),
				),
			);
		};
		$r     = Puller::pull( $c, $store, $http, 6000 );
		$this->assertSame( 2, $r['posts'] );
		$this->assertCount( 2, $store->posts );
		$this->assertSame( 3, $store->posts[1]['author'] );
		$this->assertSame( 'pickupkey-pickupkey-1234', $seen[0][1][ Pickup::HEADER ], 'key revealed for the request' );
		$this->assertStringContainsString( 'since=0', $seen[0][0] );
		$this->assertSame( 5000, ( (array) get_option( Puller::STATE ) )['pull-1']['since'] );
		Puller::pull( $c, $store, $http, 7000 );
		$this->assertStringContainsString( 'since=5000', $seen[2][0] );
		$this->assertCount( 2, $store->posts, 'same posts are updated, not doubled' );
	}

	public function test_failed_pull_keeps_the_position_and_wrong_key_is_named(): void {
		$c = $this->conn(
			array(
				'base_url'   => 'https://exec.example',
				'pickup_key' => Vault::protect( 'pickupkey-pickupkey-1234' ),
			),
			'pull-1',
			'mirror_pull'
		);
		update_option( Puller::STATE, array( 'pull-1' => array( 'since' => 123 ) ) );
		try {
			Puller::pull( $c, new MemoryStore(), static fn(): array => array( 401, array() ) );
			$this->fail( 'expected exception' );
		} catch ( MirrorException $e ) {
			$this->assertSame( 401, $e->http );
		}
		$this->assertSame( 123, ( (array) get_option( Puller::STATE ) )['pull-1']['since'] );
		$this->expectException( MirrorException::class );
		Puller::fetch(
			$this->conn(
				array(
					'base_url'   => 'http://plain.example',
					'pickup_key' => 'x',
				),
				'p',
				'mirror_pull'
			),
			0,
			1,
			static fn(): array => array( 200, array() )
		);
	}

	public function test_cleanup_plan_trashes_old_posts_and_deletes_old_trash(): void {
		$store            = new MemoryStore();
		$store->old       = array( 4, 5 );
		$store->old_trash = array( 6 );
		$this->assertSame(
			3,
			Puller::prune(
				'pull-1',
				$store,
				array(
					'keep_days'  => 30,
					'trash_days' => 14,
				),
				100000000
			)
		);
		$this->assertSame( array( 4, 5 ), $store->trashed );
		$this->assertSame( array( 6 ), $store->deleted );
		$store2      = new MemoryStore();
		$store2->old = array( 1 );
		$this->assertSame( 0, Puller::prune( 'pull-1', $store2, array(), 1 ), 'no plan, nothing removed' );
	}

	public function test_pickup_key_is_stored_as_hash_and_finds_only_its_pull_connection(): void {
		Repository::save( $this->conn( array( 'transfer' => 'pull' ), 'mirror-1' ) );
		$c   = Repository::get( 'mirror-1' );
		$key = Pickup::create_key( $c );
		$this->assertSame( 40, strlen( $key ) );
		$saved = Repository::get( 'mirror-1' );
		$this->assertSame( Pickup::hash( $key ), $saved->get( 'pickup_hash' ) );
		$this->assertStringNotContainsString( $key, (string) wp_json_encode( $saved->settings ) );
		$this->assertSame( 'mirror-1', Pickup::connection_for( $key )->id );
		$this->assertNull( Pickup::connection_for( 'x' . $key ) );
		$this->assertNull( Pickup::connection_for( 'short' ) );
		Repository::save( $saved->with_settings( array_merge( $saved->settings, array( 'transfer' => 'push' ) ) ) );
		$this->assertNull( Pickup::connection_for( $key ), 'only in pull mode' );
	}

	public function test_pull_connections_are_not_pushed_to(): void {
		Repository::save( $this->conn( array( 'transfer' => 'pull' ), 'mirror-1' ) );
		Repository::save( $this->conn( array(), 'mirror-2' ) );
		$this->assertSame( array( 'mirror-2' ), array_map( static fn( $c ) => $c->id, Queue::targets() ) );
	}

	public function test_comparison_queues_repairs_for_this_connection_only(): void {
		Repository::save( $this->conn( array(), 'mirror-1' ) );
		Repository::save( $this->conn( array(), 'mirror-2' ) );
		$GLOBALS['fc_post_type'][7] = 'post';
		$client                     = new PullTestClient( $this->conn( array(), 'mirror-1' ) );
		$client->answer             = static fn(): array => array( 200, array() );
		$ref                        = new \ReflectionMethod( Reconcile::class, 'remote_rows' );
		$ref->setAccessible( true );
		$this->assertSame( array(), $ref->invoke( null, $client, 'any' ) );
		Queue::enqueue( 7, 'upsert', 0, array(), 'mirror-1' );
		$keys = array_keys( Queue::all() );
		$this->assertSame( array( 'mirror-1:7' ), $keys );
	}
}
