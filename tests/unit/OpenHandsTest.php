<?php

namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\AI\Http;
use Factchecker\AI\OpenHands;
use Factchecker\Connections\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

/**
 * OpenHands: parser, idle timeout, pending task, correction round and restart,
 * against a fake server with a fake clock.
 */
final class OpenHandsTest extends TestCase {

	/** @var int Fake time. */
	private int $time = 1000000;
	/** @var array<int,array<string,mixed>> Events of the fake conversation. */
	private array $events = array();
	/** @var array<int,string> Markers sent. */
	private array $sent = array();
	/** @var callable Called on every poll with (this, poll number). */
	private $on_poll;
	private int $polls = 0;
	private int $inits = 0;

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		$this->time             = 1000000;
		$this->events           = array();
		$this->sent             = array();
		$this->polls            = 0;
		$this->inits            = 0;
		$this->on_poll          = static function (): void {};
		OpenHands::$clock       = fn(): int => $this->time;
		OpenHands::$sleeper     = function ( int $s ): void {
			$this->time += $s;
		};
		update_option( OpenHands::OPT_CONVERSATION, 'conv-1' );
		update_option( OpenHands::OPT_SANDBOX, 'sb-1' );
		$GLOBALS['fc_ai_http'] = function ( string $url, array $args ): array {
			if ( str_contains( $url, '/send-message' ) ) {
				$body = json_decode( $args['body'], true );
				preg_match( '/Task ID: (\S+)/', $body['content'][0]['text'], $m );
				$this->sent[]   = $m[1];
				$this->events[] = $this->event( 'user', 'MessageEvent', $body['content'][0]['text'] );
				return array( 200, array( 'success' => true ) );
			}
			if ( str_contains( $url, '/events/search' ) ) {
				++$this->polls;
				( $this->on_poll )( $this->polls );
				// Like the real API: oldest first unless asked otherwise, at most 100 per page.
				$all = str_contains( $url, 'sort_order=TIMESTAMP_DESC' ) ? array_reverse( $this->events ) : $this->events;
				$at  = preg_match( '/page_id=(\d+)/', $url, $p ) ? (int) $p[1] : 0;
				return array(
					200,
					array(
						'items'        => array_slice( $all, $at, 100 ),
						'next_page_id' => count( $all ) > $at + 100 ? (string) ( $at + 100 ) : null,
					),
				);
			}
			if ( str_contains( $url, '/api/v1/app-conversations?ids=' ) ) {
				return array(
					200,
					array(
						array(
							'sandbox_status'      => 'RUNNING',
							'sandbox_id'          => 'sb-1',
							'conversation_ui_url' => 'https://x',
						),
					),
				);
			}
			if ( str_contains( $url, '/api/v1/sandboxes' ) ) {
				++$this->inits;
				return array( 200, array( 'id' => 'sb-new' ) );
			}
			if ( str_contains( $url, '/api/v1/app-conversations' ) ) {
				return array( 200, array( 'app_conversation_id' => 'conv-new' ) );
			}
			return array( 200, array() );
		};
	}

	protected function tearDown(): void {
		OpenHands::$clock   = null;
		OpenHands::$sleeper = null;
	}

	private function event( string $source, string $kind, string $text ): array {
		static $n = 0;
		return array(
			'id'          => 'e' . ++$n,
			'timestamp'   => gmdate( 'Y-m-d\TH:i:s', $this->time ) . sprintf( '.%06d', $n ),
			'source'      => $source,
			'kind'        => $kind,
			'llm_message' => array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => $text,
					),
				),
			),
		);
	}

	private function provider( array $settings = array() ): OpenHands {
		return new OpenHands(
			Connection::from_array(
				array(
					'id'          => 'openhands-1',
					'driver'      => 'openhands',
					'label'       => 'OH',
					'purposes'    => array( 'check' ),
					'limit_calls' => 100,
					'settings'    => array_merge(
						array(
							'base_url' => 'https://oh.example',
							'api_key'  => 'oh-key-0123456789',
						),
						$settings
					),
				)
			)
		);
	}

	private function ask( OpenHands $p, string $user = 'Pruefe' ): array {
		return $p->complete( 'system', $user, array( 'type' => 'object' ) );
	}

	public function test_parser_takes_the_last_object_and_ignores_braces_in_strings(): void {
		$this->assertSame( array( 'a' => 'x}y' ), Http::try_json( 'Notiz {nicht json} dann {"a":"x}y"}' ) );
		$this->assertSame( array( 'b' => 2 ), Http::try_json( "Erst {\"a\":1}\nDann\n```json\n{\"b\":2}\n```" ) );
		$this->assertSame( array( 'n' => array( 'k' => 1 ) ), Http::try_json( 'Text {"n":{"k":1}} Ende' ) );
		$this->assertNull( Http::try_json( 'Ich schaue mal nach.' ) );
	}

	public function test_answer_after_two_minutes(): void {
		$this->on_poll = function ( int $n ): void {
			if ( 1 === $n ) {
				$this->time    += 100;
				$this->events[] = $this->event( 'agent', 'ActionEvent', 'denkt' );
			}
			if ( 3 === $n ) {
				$this->events[] = $this->event( 'agent', 'MessageEvent', '{"ok":true}' );
			}
		};
		$this->assertSame( array( 'ok' => true ), $this->ask( $this->provider() ) );
		$this->assertNull( OpenHands::pending() );
	}

	public function test_answer_in_a_conversation_with_more_than_a_page_of_events(): void {
		for ( $i = 0; $i < 250; $i++ ) {
			$this->events[] = $this->event( 'agent', 'ActionEvent', 'alt ' . $i );
		}
		$this->on_poll = function ( int $n ): void {
			if ( 1 === $n ) {
				// The agent works for more than a page before it answers.
				for ( $i = 0; $i < 130; $i++ ) {
					$this->events[] = $this->event( 'agent', 'ActionEvent', 'neu ' . $i );
				}
				$this->events[] = $this->event( 'agent', 'MessageEvent', '{"ok":true}' );
			}
		};
		$this->assertSame( array( 'ok' => true ), $this->ask( $this->provider( array( 'idle_timeout' => '300' ) ) ) );
	}

	public function test_answer_after_more_than_the_old_300_seconds_while_events_keep_coming(): void {
		$this->on_poll = function ( int $n ): void {
			$this->time    += 120; // Each poll finds a new event, so the idle clock restarts.
			$this->events[] = $this->event( 'agent', 'ActionEvent', 'arbeitet ' . $n );
			if ( 8 === $n ) {
				$this->events[] = $this->event( 'agent', 'MessageEvent', '{"done":1}' );
			}
		};
		$start         = $this->time;
		$this->assertSame( array( 'done' => 1 ), $this->ask( $this->provider() ) );
		$this->assertGreaterThan( 900, $this->time - $start );
	}

	public function test_no_sign_of_life_ends_the_wait_but_keeps_the_task_pending(): void {
		$p = $this->provider( array( 'idle_timeout' => '300' ) );
		try {
			$this->ask( $p );
			$this->fail( 'timeout expected' );
		} catch ( AiException $e ) {
			$this->assertStringContainsString( 'no sign of life', $e->getMessage() );
		}
		$this->assertNotNull( OpenHands::pending() );
		$this->assertCount( 1, $this->sent );
	}

	public function test_a_second_task_is_refused_while_the_first_is_alive(): void {
		$p = $this->provider( array( 'idle_timeout' => '300' ) );
		update_option(
			OpenHands::OPT_PENDING,
			array(
				'marker'       => 'fc-alt',
				'conversation' => 'conv-1',
				'hash'         => 'x',
				'text'         => 't',
				'started'      => $this->time - 120,
				'activity'     => $this->time - 20,
				'sig'          => '',
			)
		);
		$this->expectException( AiException::class );
		$this->expectExceptionMessage( 'still pending' );
		$this->ask( $p, 'anderes' );
	}

	public function test_late_answer_is_picked_up_without_a_second_send(): void {
		$p = $this->provider( array( 'idle_timeout' => '300' ) );
		try {
			$this->ask( $p );
		} catch ( AiException $e ) {
			unset( $e );
		}
		$this->events[] = $this->event( 'agent', 'MessageEvent', "Fertig:\n```json\n{\"spaet\":true}\n```" );
		$this->assertSame( array( 'spaet' => true ), $this->ask( $p ) );
		$this->assertCount( 1, $this->sent, 'no second task' );
		$this->assertNull( OpenHands::pending() );
	}

	public function test_stale_pending_task_does_not_block_a_new_one(): void {
		$p = $this->provider( array( 'idle_timeout' => '300' ) );
		try {
			$this->ask( $p );
		} catch ( AiException $e ) {
			unset( $e );
		}
		$this->time   += 4000;
		$this->on_poll = function (): void {
			$this->events[] = $this->event( 'agent', 'MessageEvent', '{"neu":1}' );
		};
		$this->assertSame( array( 'neu' => 1 ), $this->ask( $p, 'anderes' ) );
		$this->assertCount( 2, $this->sent );
	}

	public function test_prose_then_correction_round_gives_json(): void {
		$this->on_poll = function ( int $n ): void {
			if ( 1 === $n ) {
				$this->events[] = $this->event( 'agent', 'MessageEvent', 'Ich habe nachgesehen, es sieht gut aus.' );
			}
			if ( count( $this->sent ) >= 2 && 'agent' !== end( $this->events )['source'] ) {
				$this->events[] = $this->event( 'agent', 'MessageEvent', '{"ok":true}' );
			}
		};
		$this->assertSame( array( 'ok' => true ), $this->ask( $this->provider() ) );
		$this->assertCount( 2, $this->sent, 'task plus correction' );
		$this->assertSame( 0, $this->inits );
	}

	public function test_prose_twice_restarts_sandbox_and_asks_again(): void {
		$this->on_poll = function (): void {
			$last = end( $this->events );
			if ( 'user' === $last['source'] ) {
				$text           = $this->inits > 0 ? '{"neu":true}' : 'Nur Prosa.';
				$this->events[] = $this->event( 'agent', 'MessageEvent', $text );
			}
		};
		$this->assertSame( array( 'neu' => true ), $this->ask( $this->provider() ) );
		$this->assertSame( 1, $this->inits );
		$this->assertSame( 'conv-new', get_option( OpenHands::OPT_CONVERSATION ) );
		$this->assertCount( 3, $this->sent );
	}

	public function test_settings_are_clamped(): void {
		$fields = OpenHands::fields();
		$this->assertSame( '180', $fields['start_timeout'][2] );
		$this->assertSame( '600', $fields['idle_timeout'][2] );
		$this->assertArrayHasKey( '1800', $fields['idle_timeout'][3] );
		$this->assertArrayNotHasKey( '3600', $fields['idle_timeout'][3] );
	}

	public function test_connection_test_uses_the_real_path(): void {
		$this->on_poll = function (): void {
			$last = end( $this->events );
			if ( 'user' === $last['source'] ) {
				$this->events[] = $this->event( 'agent', 'MessageEvent', '{"ok":true}' );
			}
		};
		$text          = $this->provider()->test();
		$this->assertStringContainsString( 'test task answered', $text );
		$this->assertCount( 1, $this->sent );
	}
}
