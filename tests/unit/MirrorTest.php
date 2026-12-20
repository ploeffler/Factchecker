<?php

namespace Factchecker\Tests;

use Factchecker\Admin\ConnectionsPage;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Repository;
use Factchecker\AI\Registry;
use Factchecker\Mirror\Client;
use Factchecker\Mirror\Display;
use Factchecker\Mirror\MirrorException;
use Factchecker\Mirror\Queue;
use Factchecker\Mirror\State;
use Factchecker\Mirror\Sync;
use Factchecker\Mirror\Vault;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';
require_once __DIR__ . '/Support/AdminWpStubs.php';
require_once __DIR__ . '/Support/MirrorWpStubs.php';

/** Client that records requests and answers from a script instead of the network. */
final class FakeClient extends Client {

	/** @var array<int,array{0:string,1:string,2:mixed,3:array}> */
	public array $calls = array();
	/** @var callable */
	public $answer;
	public ?string $plugin = null;
	public int $uploads    = 0;

	public function request( string $method, string $route, ?array $body = null, array $query = array() ): array {
		$this->calls[] = array( $method, $route, $body, $query );
		return ( $this->answer )( $method, $route, $body, $query );
	}

	public function upload( string $path, string $filename, string $mime, string $alt = '' ): int {
		++$this->uploads;
		return 900 + $this->uploads;
	}

	public function plugin_version(): ?string {
		return $this->plugin;
	}
}

final class MirrorTest extends TestCase {

	private const PASS = 'abcd efgh ijkl mnop';

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_test_meta'] = array();
		$GLOBALS['fc_scheduled'] = array();
		$GLOBALS['fc_ai_calls']  = array();
		Registry::register();
		Display::register();
	}

	private function conn( array $settings = array(), string $id = 'mirror-1' ): Connection {
		return Connection::from_array( array( 'id' => $id, 'driver' => 'mirror', 'label' => 'Anzeige', 'purposes' => array( 'mirror' ), 'settings' => array_merge( array( 'base_url' => 'https://anzeige.example', 'user' => 'redaktion', 'app_password' => Vault::protect( self::PASS ) ), $settings ) ) );
	}

	private function snap( array $over = array() ): array {
		return array_merge(
			array(
				'id'         => 7,
				'title'      => 'Titel',
				'content'    => '<p>Text</p>',
				'excerpt'    => 'Auszug',
				'status'     => 'publish',
				'slug'       => 'titel',
				'date_gmt'   => '2026-12-20T10:00:00',
				'categories' => array( array( 'Politik', 'Inland' ) ),
				'tags'       => array( 'Wahl' ),
				'meta'       => array( '_fc_summary' => 'Kurz', '_fc_unknown' => 'x' ),
				'thumb'      => array( 'id' => 55, 'file' => '/x.jpg', 'name' => 'x.jpg', 'mime' => 'image/jpeg', 'alt' => 'Alt' ),
			),
			$over
		);
	}

	/** Display instance that creates ids and finds nothing by search. */
	private function remote(): FakeClient {
		$client         = new FakeClient( $this->conn() );
		$client->answer = static function ( string $method, string $route, ?array $body ): array {
			if ( 'GET' === $method ) {
				return array( 200, array() );
			}
			if ( '/wp/v2/categories' === $route ) {
				return array( 201, array( 'id' => 'Inland' === $body['name'] ? 12 : 11 ) );
			}
			if ( '/wp/v2/tags' === $route ) {
				return array( 201, array( 'id' => 21 ) );
			}
			if ( '/wp/v2/posts' === $route ) {
				return array( 201, array( 'id' => 100 ) );
			}
			return array( 200, array( 'id' => (int) substr( $route, strrpos( $route, '/' ) + 1 ) ) );
		};
		return $client;
	}

	public function test_application_password_is_stored_encrypted_and_revealed(): void {
		$stored = Vault::protect( self::PASS );
		$this->assertStringStartsWith( 'fcv1:', $stored );
		$this->assertStringNotContainsString( 'abcd', $stored );
		$this->assertSame( self::PASS, Vault::reveal( $stored ) );
		$this->assertSame( 'old plain', Vault::reveal( 'old plain' ) );
		$this->assertSame( $stored, Vault::protect( $stored ), 'not encrypted twice' );
		$this->assertSame( '', Vault::reveal( 'fcv1:' . base64_encode( 'kaputt' ) ) );
		$this->assertNotSame( $stored, Vault::protect( self::PASS ), 'new iv every time' );
	}

	public function test_form_save_encrypts_the_password_and_never_prints_it(): void {
		$new = ConnectionsPage::apply_post( $this->conn( array( 'app_password' => '' ) ), array( 'f' => array( 'base_url' => 'https://a.example', 'user' => 'r', 'app_password' => self::PASS, 'embed_style' => '1' ) ) );
		$this->assertStringStartsWith( 'fcv1:', $new->settings['app_password'] );
		Repository::save( $new );
		$_GET = array( 'section' => 'mirror' );
		ob_start();
		ConnectionsPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();
		$this->assertStringNotContainsString( self::PASS, $html );
		$this->assertStringNotContainsString( 'fcv1:', $html );
		$this->assertStringContainsString( 'Display instances', $html );
	}

	public function test_first_transfer_creates_terms_image_and_post(): void {
		$client = $this->remote();
		$id     = ( new Sync( $client ) )->upsert( $this->snap() );
		$this->assertSame( 100, $id );
		$this->assertSame( 100, State::remote_id( 'mirror-1', 7 ) );
		$posts = array_values( array_filter( $client->calls, static fn( $c ) => 'POST' === $c[0] && '/wp/v2/posts' === $c[1] ) );
		$this->assertCount( 1, $posts );
		$body = $posts[0][2];
		$this->assertSame( array( 11, 12 ), $body['categories'], 'every term on the path' );
		$this->assertSame( array( 21 ), $body['tags'] );
		$this->assertSame( 901, $body['featured_media'] );
		$this->assertSame( 'publish', $body['status'] );
		$this->assertSame( 'titel', $body['slug'] );
		$this->assertArrayNotHasKey( 'meta', $body, 'no plugin on the display instance: no meta' );
		$sub = array_values( array_filter( $client->calls, static fn( $c ) => '/wp/v2/categories' === $c[1] && 'POST' === $c[0] ) );
		$this->assertSame( 11, $sub[1][2]['parent'], 'Inland below Politik' );
	}

	public function test_second_transfer_updates_and_reuses_terms_and_image(): void {
		$client = $this->remote();
		$sync   = new Sync( $client );
		$sync->upsert( $this->snap() );
		$client->calls = array();
		$sync->upsert( $this->snap( array( 'title' => 'Neu' ) ) );
		$routes = array_map( static fn( $c ) => $c[0] . ' ' . $c[1], $client->calls );
		$this->assertSame( array( 'POST /wp/v2/posts/100' ), $routes, 'no search, no term or image calls again' );
		$this->assertSame( 1, $client->uploads );
	}

	public function test_repeated_transfer_after_a_lost_answer_does_not_duplicate(): void {
		$client         = $this->remote();
		$client->answer = static function ( string $method, string $route, ?array $body, array $query ): array {
			if ( 'GET' === $method && '/wp/v2/posts' === $route ) {
				return array( 200, array( array( 'id' => 77 ) ) ); // The copy exists already.
			}
			if ( 'GET' === $method ) {
				return array( 200, array() );
			}
			return array( 200, array( 'id' => (int) substr( $route, strrpos( $route, '/' ) + 1 ) ?: 5 ) );
		};
		$id = ( new Sync( $client ) )->upsert( $this->snap( array( 'categories' => array(), 'tags' => array(), 'thumb' => null ) ) );
		$this->assertSame( 77, $id );
		$this->assertSame( 'POST /wp/v2/posts/77', $client->calls[1][0] . ' ' . $client->calls[1][1] );
	}

	public function test_post_deleted_on_the_display_instance_is_created_again(): void {
		State::set_remote_id( 'mirror-1', 7, 55 );
		$client         = $this->remote();
		$inner          = $client->answer;
		$client->answer = static fn( $m, $r, $b, $q ) => '/wp/v2/posts/55' === $r ? array( 404, array( 'code' => 'rest_post_invalid_id' ) ) : $inner( $m, $r, $b, $q );
		$this->assertSame( 100, ( new Sync( $client ) )->upsert( $this->snap( array( 'categories' => array(), 'tags' => array(), 'thumb' => null ) ) ) );
		$this->assertSame( 100, State::remote_id( 'mirror-1', 7 ) );
	}

	public function test_meta_travels_only_when_the_plugin_runs_there(): void {
		$client         = $this->remote();
		$client->plugin = '1.8.0';
		( new Sync( $client ) )->upsert( $this->snap() );
		$post = array_values( array_filter( $client->calls, static fn( $c ) => 'POST' === $c[0] && '/wp/v2/posts' === $c[1] ) )[0][2];
		$this->assertSame( array( '_fc_summary' => 'Kurz' ), $post['meta'], 'only known keys' );
		$this->assertStringNotContainsString( '<style', $post['content'], 'no style needed there' );
	}

	public function test_trash_restore_and_delete(): void {
		State::set_remote_id( 'mirror-1', 7, 100 );
		$client = $this->remote();
		$sync   = new Sync( $client );
		$sync->upsert( $this->snap( array( 'status' => 'trash' ) ) );
		$this->assertSame( array( 'DELETE', '/wp/v2/posts/100' ), array( $client->calls[0][0], $client->calls[0][1] ), 'trash, not force' );
		$this->assertArrayNotHasKey( 'force', $client->calls[0][3] );
		$this->assertSame( 100, State::remote_id( 'mirror-1', 7 ), 'kept for restore' );
		$client->calls = array();
		$sync->upsert( $this->snap() );
		$routes = array_map( static fn( $c ) => $c[0] . ' ' . $c[1], $client->calls );
		$this->assertContains( 'POST /wp/v2/posts/100', $routes, 'restore = update with status' );
		$client->calls = array();
		$sync->trash( 8, 321 );
		$this->assertSame( '/wp/v2/posts/321', $client->calls[0][1], 'delete uses the id taken before the post vanished' );
		$sync->trash( 9 );
		$this->assertCount( 1, $client->calls, 'never transferred: nothing to do' );
	}

	public function test_plain_http_and_missing_credentials_are_refused(): void {
		$this->expectException( MirrorException::class );
		( new Client( $this->conn( array( 'base_url' => 'http://anzeige.example' ) ) ) )->request( 'GET', '/wp/v2/posts' );
	}

	public function test_real_client_sends_basic_auth_and_masks_errors(): void {
		$conn                  = $this->conn();
		$GLOBALS['fc_ai_http'] = static fn( string $url, array $args ): array => array( 401, array( 'message' => 'Sorry ' . self::PASS ) );
		try {
			( new Client( $conn ) )->request( 'GET', '/wp/v2/users/me' );
			$this->fail( 'expected' );
		} catch ( MirrorException $e ) {
			$this->assertSame( 401, $e->http );
			$this->assertStringNotContainsString( 'abcd', $e->getMessage() );
		}
		$call = $GLOBALS['fc_ai_calls'][0];
		$this->assertSame( 'https://anzeige.example/wp-json/wp/v2/users/me', $call['url'] );
		$this->assertSame( 'Basic ' . base64_encode( 'redaktion:' . self::PASS ), $call['args']['headers']['Authorization'] );
	}

	public function test_status_ok_401_and_timeout(): void {
		$GLOBALS['fc_ai_http'] = static function ( string $url ): array {
			if ( str_contains( $url, 'users/me' ) ) {
				return array( 200, array( 'name' => 'Redaktion', 'capabilities' => array( 'publish_posts' => true ) ) );
			}
			return array( 404, array() );
		};
		$s = ( new Display() )->status( $this->conn() );
		$this->assertSame( 'ok', $s->state );
		$this->assertSame( 'Redaktion', $s->account );
		$this->assertStringContainsString( 'not installed there', (string) $s->model );

		$GLOBALS['fc_ai_http'] = static fn(): array => array( 401, array( 'message' => 'no' ) );
		$s                     = ( new Display() )->status( $this->conn() );
		$this->assertSame( 'error', $s->state );
		$this->assertFalse( $s->key_valid );
		$this->assertStringContainsString( 'rejected', (string) $s->error );
		$this->assertSame( 'not_configured', ( new Display() )->status( $this->conn( array( 'base_url' => '', 'app_password' => '' ) ) )->state );
	}

	// ------------------------------------------------------------------ queue.

	private function queue_with_target(): void {
		Repository::save( $this->conn() );
		update_post_meta( 7, '_fc_event_id', 3 );
	}

	public function test_enqueue_supersedes_and_schedules_once_per_post(): void {
		$this->queue_with_target();
		Queue::enqueue( 7, 'upsert' );
		Queue::enqueue( 7, 'upsert' );
		Queue::enqueue( 7, 'trash', 0 );
		$all = Queue::all();
		$this->assertCount( 1, $all );
		$this->assertSame( 'trash', $all['mirror-1:7']['action'] );
		$this->assertArrayHasKey( Queue::HOOK, $GLOBALS['fc_scheduled'] );
	}

	public function test_no_target_nothing_queued_and_foreign_posts_ignored(): void {
		Queue::on_meta( 1, 7, '_fc_content_hash' );
		$this->assertSame( array(), Queue::all(), 'no display connection: nothing changes' );
		$this->queue_with_target();
		Queue::on_meta( 1, 8, '_fc_content_hash' );
		$this->assertSame( array(), Queue::all(), 'post 8 is not from the pipeline' );
		Queue::on_meta( 1, 7, '_fc_content_hash' );
		$this->assertCount( 1, Queue::all() );
	}

	public function test_retry_plan_and_stop_after_ten_tries(): void {
		$this->assertSame( array( 60, 300, 900, 3600, 3600 ), array( Queue::backoff( 1 ), Queue::backoff( 2 ), Queue::backoff( 3 ), Queue::backoff( 4 ), Queue::backoff( 9 ) ) );
		$this->queue_with_target();
		Queue::enqueue( 7, 'upsert', 0 );
		$now  = time() + 10;
		$fail = static function (): void {
			throw new MirrorException( 'HTTP 503' );
		};
		for ( $i = 1; $i <= 10; $i++ ) {
			$this->assertSame( array( 'done' => 0, 'failed' => 1 ), Queue::run( $fail, $now ), 'try ' . $i );
			$item = Queue::all()['mirror-1:7'];
			$this->assertSame( $i, $item['tries'] );
			$now = $item['next'] + 1;
		}
		$this->assertTrue( Queue::all()['mirror-1:7']['failed'] );
		$this->assertSame( array( 'done' => 0, 'failed' => 0 ), Queue::run( $fail, $now + 99999 ), 'stopped entries are not tried' );
		$s = Queue::summary( 'mirror-1' );
		$this->assertSame( 1, $s['failed'] );
		$this->assertTrue( $s['degraded'] );
		$this->assertSame( 1, Queue::retry( 'mirror-1' ) );
		$this->assertSame( 0, Queue::all()['mirror-1:7']['tries'] );
		$this->assertFalse( Queue::all()['mirror-1:7']['failed'] );
	}

	public function test_success_removes_entry_and_clears_the_failure_streak(): void {
		$this->queue_with_target();
		Queue::enqueue( 7, 'upsert', 0 );
		Queue::run( static function (): void {
			throw new MirrorException( 'x' );
		}, time() + 5 );
		$this->assertTrue( Queue::summary( 'mirror-1' )['warning'], 'warning from the first failure' );
		$this->assertFalse( Queue::summary( 'mirror-1' )['degraded'] );
		$this->assertSame( array( 'done' => 1, 'failed' => 0 ), Queue::run( static function (): void {}, time() + 4000 ) );
		$s = Queue::summary( 'mirror-1' );
		$this->assertSame( 0, $s['queued'] );
		$this->assertFalse( $s['warning'] );
		$this->assertGreaterThan( 0, $s['last_ok'] );
	}

	public function test_error_status_after_three_failures_in_a_row(): void {
		$this->queue_with_target();
		foreach ( array( 7, 8, 9 ) as $id ) {
			update_post_meta( $id, '_fc_event_id', $id );
			Queue::enqueue( $id, 'upsert', 0 );
		}
		Queue::run( static function (): void {
			throw new MirrorException( 'HTTP 500' );
		}, time() + 5 );
		$s = Queue::summary( 'mirror-1' );
		$this->assertTrue( $s['degraded'] );
		$text = implode( "\n", array_column( ConnectionsPage::mirror_lines( $s ), 1 ) );
		$this->assertStringContainsString( 'Error', $text );
		$this->assertStringContainsString( 'HTTP 500', $text );
	}

	public function test_delete_hook_keeps_the_remote_id(): void {
		$this->queue_with_target();
		State::set_remote_id( 'mirror-1', 7, 321 );
		Queue::on_delete( 7 );
		$item = Queue::all()['mirror-1:7'];
		$this->assertSame( 'delete', $item['action'] );
		$this->assertSame( 321, $item['remote'] );
		$calls = array();
		Queue::run( static function ( array $i ) use ( &$calls ): void {
			$calls[] = $i['action'];
		}, time() + 5 );
		$this->assertSame( array( 'delete' ), $calls );
	}
}
