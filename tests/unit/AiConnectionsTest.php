<?php

namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\AI\Anthropic;
use Factchecker\AI\Ollama;
use Factchecker\AI\OpenAICompatible;
use Factchecker\AI\Base;
use Factchecker\AI\OpenAI;
use Factchecker\AI\Registry;
use Factchecker\AI\TokenLog;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Repository;
use Factchecker\Connections\Status;
use Factchecker\Connections\StatusStore;
use Factchecker\Connections\Usage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';

final class AiConnectionsTest extends TestCase {

	private const SCHEMA = array( 'type' => 'object' );

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_ai_calls'] = array();
		$GLOBALS['fc_ai_http']  = static fn( string $url ): array => array( 500, array() );
		Registry::register();
	}

	private function anthropic( array $over = array() ): Connection {
		return Connection::from_array(
			array_merge(
				array(
					'id'          => 'anthropic-1',
					'driver'      => 'anthropic',
					'label'       => 'Claude',
					'purposes'    => array( 'check' ),
					'settings'    => array(
						'api_key' => 'sk-ant-secret-1234567',
						'model'   => 'claude-opus-5-5',
					),
					'limit_calls' => 10,
				),
				$over
			)
		);
	}

	public function test_fresh_install_adopts_only_ollama_without_limit(): void {
		Repository::migrate_legacy();
		$all = Repository::all();
		$this->assertSame( array( 'ollama-1' ), array_map( static fn( $c ) => $c->id, $all ) );
		$this->assertNull( $all[0]->limit_calls );
		$this->assertSame( 'ollama-1', Registry::active_connection()->id );
	}

	public function test_existing_anthropic_is_adopted_with_the_adoption_limit(): void {
		update_option( 'factchecker_ai_provider', 'anthropic' );
		update_option( 'factchecker_ai_anthropic_api_key', 'sk-ant-old-9999999' );
		update_option( 'factchecker_ai_anthropic_model', 'claude-sonnet-5-5' );
		Repository::migrate_legacy();
		$c = Repository::get( 'anthropic-1' );
		$this->assertSame( 200, $c->limit_calls );
		$this->assertTrue( $c->limit_adopted );
		$this->assertSame( 'claude-sonnet-5-5', $c->get( 'model' ) );
		$this->assertNull( Repository::get( 'ollama-1' ), 'an inactive, unconfigured driver is not adopted' );
		$this->assertSame( 'anthropic-1', Registry::active_connection()->id );
		$this->assertSame( 'sk-ant-old-9999999', get_option( 'factchecker_ai_anthropic_api_key' ), 'old options stay' );
		$this->assertSame( 'anthropic', Registry::make()::id() );
	}

	public function test_before_the_takeover_the_old_options_still_work(): void {
		update_option( 'factchecker_ai_provider', 'anthropic' );
		update_option( 'factchecker_ai_anthropic_api_key', 'sk-ant-old-9999999' );
		$p = Registry::make();
		$this->assertInstanceOf( Anthropic::class, $p );
		$this->assertSame( 'sk-ant-old-9999999', $p->connection()->get( 'api_key' ) );
	}

	public function test_two_connections_of_one_type(): void {
		Repository::save(
			new Connection(
				'',
				'ollama',
				'A',
				true,
				array( 'check' ),
				array(
					'base_url' => 'http://a:11434',
					'model'    => 'm',
				)
			)
		);
		Repository::save(
			new Connection(
				'',
				'ollama',
				'B',
				true,
				array( 'check' ),
				array(
					'base_url' => 'http://b:11434',
					'model'    => 'm',
				)
			)
		);
		$GLOBALS['fc_ai_http'] = static fn(): array => array( 200, array( 'message' => array( 'content' => '{"x":1}' ) ) );
		$this->assertSame( array( 'x' => 1 ), Registry::make( 'ollama-2' )->complete( 's', 'u', self::SCHEMA ) );
		$this->assertSame( 'http://b:11434/api/chat', $GLOBALS['fc_ai_calls'][0]['url'] );
		Registry::set_active( 'ollama-2' );
		$this->assertSame( 'ollama-2', Registry::active_connection()->id );
		$this->assertSame( 'ollama', Registry::active_id() );
	}

	public function test_closed_gate_stops_complete_without_network_call(): void {
		$p = new Anthropic( $this->anthropic( array( 'limit_calls' => null ) ) );
		try {
			$p->complete( 's', 'u', self::SCHEMA );
			$this->fail( 'AiException expected' );
		} catch ( AiException $e ) {
			$this->assertStringContainsString( 'Limit', $e->getMessage() );
		}
		$this->assertCount( 0, $GLOBALS['fc_ai_calls'] );
	}

	public function test_anthropic_complete_counts_calls_and_cost(): void {
		$GLOBALS['fc_ai_http'] = static fn(): array => array(
			200,
			array(
				'stop_reason' => 'end_turn',
				'content'     => array(
					array(
						'type' => 'text',
						'text' => '{"ok":true}',
					),
				),
				'usage'       => array(
					'input_tokens'  => 1000,
					'output_tokens' => 500,
				),
			),
		);
		$c                     = $this->anthropic();
		$this->assertSame( array( 'ok' => true ), ( new Anthropic( $c ) )->complete( 's', 'u', self::SCHEMA ) );
		$today = Usage::today( $c );
		$this->assertSame( 1, $today['calls'] );
		$this->assertEqualsWithDelta( 0.014, $today['usd'], 1e-9 );
		$this->assertSame( 'sk-ant-secret-1234567', $GLOBALS['fc_ai_calls'][0]['args']['headers']['x-api-key'] );
	}

	public function test_model_per_task_uses_the_staged_defaults(): void {
		$c = Connection::from_array(
			array(
				'id'       => 'anthropic-1',
				'driver'   => 'anthropic',
				'label'    => 'Claude',
				'purposes' => array( 'check' ),
				'settings' => array( 'api_key' => 'sk-ant-secret-1234567' ),
			)
		);
		$p = new Anthropic( $c );
		$this->assertSame( 'claude-sonnet-5-5', $p->model() );
		$this->assertSame( 'claude-haiku-5-5', $p->for_tier( 'routine' )->model() );
		$this->assertSame( 'claude-opus-5-5', $p->for_tier( 'hard' )->model() );
		$this->assertSame( 'claude-sonnet-5-5', $p->for_tier( 'unknown' )->model() );
		$o = new OpenAI(
			Connection::from_array(
				array(
					'id'       => 'openai-1',
					'driver'   => 'openai',
					'label'    => 'O',
					'purposes' => array( 'check' ),
					'settings' => array(),
				)
			)
		);
		$this->assertSame( array( 'gpt-6-luna', 'gpt-6.1-terra', 'gpt-6.2-sol' ), array( $o->for_tier( 'routine' )->model(), $o->model(), $o->for_tier( 'hard' )->model() ) );
	}

	public function test_a_connection_with_its_own_model_keeps_it_for_every_task(): void {
		$p = new Anthropic( $this->anthropic() );
		$this->assertSame( 'claude-opus-5-5', $p->for_tier( 'routine' )->model() );
		$c = $this->anthropic(
			array(
				'settings' => array(
					'api_key'       => 'sk-ant-secret-1234567',
					'model'         => 'claude-sonnet-5-5',
					'model_routine' => 'claude-haiku-5-5',
				),
			)
		);
		$q = new Anthropic( $c );
		$this->assertSame( 'claude-haiku-5-5', $q->for_tier( 'routine' )->model() );
		$this->assertSame( 'claude-sonnet-5-5', $q->for_tier( 'hard' )->model() );
	}

	public function test_openai_compatible_and_ollama_tiers_fall_back_to_the_check_model(): void {
		$c = Connection::from_array(
			array(
				'id'       => 'ollama-1',
				'driver'   => 'ollama',
				'label'    => 'O',
				'purposes' => array( 'check' ),
				'settings' => array( 'model' => 'x:1b' ),
			)
		);
		$this->assertSame( 'x:1b', ( new Ollama( $c ) )->for_tier( 'hard' )->model() );
		$this->assertSame( 'x:1b', Base::tiered( new Ollama( $c ), 'routine' )->model() );
	}

	public function test_call_uses_the_tier_model_and_records_tokens(): void {
		$GLOBALS['fc_ai_http'] = static fn(): array => array(
			200,
			array(
				'stop_reason' => 'end_turn',
				'content'     => array(
					array(
						'type' => 'text',
						'text' => '{"ok":true}',
					),
				),
				'usage'       => array(
					'input_tokens'  => 1000,
					'output_tokens' => 500,
				),
			),
		);
		$c                     = Connection::from_array(
			array(
				'id'          => 'anthropic-1',
				'driver'      => 'anthropic',
				'label'       => 'Claude',
				'purposes'    => array( 'check' ),
				'settings'    => array( 'api_key' => 'sk-ant-secret-1234567' ),
				'limit_calls' => 10,
			)
		);
		( new Anthropic( $c ) )->for_tier( 'routine' )->complete( 's', 'u', self::SCHEMA );
		( new Anthropic( $c ) )->for_tier( 'routine' )->complete( 's', 'u', self::SCHEMA );
		$this->assertSame( 'claude-haiku-5-5', $GLOBALS['fc_ai_calls'][0]['args']['body']['model'] ?? json_decode( $GLOBALS['fc_ai_calls'][0]['args']['body'], true )['model'] );
		$rows = TokenLog::for_connection( 'anthropic-1' );
		$this->assertSame( 2, $rows['claude-haiku-5-5']['calls'] );
		$this->assertSame( 2000, $rows['claude-haiku-5-5']['input'] );
		$this->assertSame( 1000, $rows['claude-haiku-5-5']['output'] );
		TokenLog::forget( 'anthropic-1' );
		$this->assertSame( array(), TokenLog::for_connection( 'anthropic-1' ) );
	}

	public function test_amount_limit_with_unknown_model_price_is_blocked(): void {
		$c = $this->anthropic(
			array(
				'limit_calls'  => null,
				'limit_amount' => array(
					'amount'   => 5,
					'currency' => 'USD',
					'rate'     => 1,
				),
				'settings'     => array(
					'api_key' => 'sk-ant-secret-1234567',
					'model'   => 'mystery-model',
				),
			)
		);
		$this->expectException( AiException::class );
		$this->expectExceptionMessage( 'Price unknown' );
		( new Anthropic( $c ) )->complete( 's', 'u', self::SCHEMA );
	}

	public function test_failed_call_is_recorded_without_the_key(): void {
		$GLOBALS['fc_ai_http'] = static fn(): array => array( 401, array( 'error' => array( 'message' => 'invalid x-api-key sk-ant-secret-1234567' ) ) );
		$c                     = $this->anthropic();
		try {
			( new Anthropic( $c ) )->complete( 's', 'u', self::SCHEMA );
			$this->fail( 'AiException expected' );
		} catch ( AiException $e ) {
			$this->assertSame( 'HTTP 401 invalid x-api-key sk-ant-secret-1234567', $e->getMessage(), 'exceptions are passed on unchanged' );
		}
		$s = StatusStore::get( 'anthropic-1' );
		$this->assertSame( Status::ERROR, $s->state );
		$this->assertStringNotContainsString( 'sk-ant-secret', (string) $s->error );
		$this->assertStringNotContainsString( 'sk-ant-secret', serialize( $GLOBALS['factchecker_test_options'] ) );
	}

	public function test_status_ok_error_and_not_configured(): void {
		$c = $this->anthropic(
			array(
				'settings' => array(
					'api_key'      => 'sk-ant-secret-1234567',
					'model'        => 'claude-opus-5-5',
					'workspace_id' => 'wrkspc_1',
				),
			)
		);

		$GLOBALS['fc_ai_http'] = static fn(): array => array(
			200,
			array(
				'id'           => 'claude-opus-5-5',
				'display_name' => 'Claude Opus 5.5',
			),
		);
		$s                     = ( new Anthropic( $c ) )->status( $c );
		$this->assertSame( Status::OK, $s->state );
		$this->assertTrue( $s->key_valid );
		$this->assertSame( 'Claude Opus 5.5', $s->model );
		$this->assertSame( 'Workspace wrkspc_1', $s->account );
		$this->assertSame( Quota::PERCENT, $s->quota->kind, 'own counter against the call limit' );
		$this->assertSame( 'own', $s->quota->source );
		$this->assertNotNull( $s->latency_ms );

		$GLOBALS['fc_ai_http'] = static fn(): array => array( 401, array( 'error' => array( 'message' => 'bad sk-ant-secret-1234567' ) ) );
		$s                     = ( new Anthropic( $c ) )->status( $c );
		$this->assertSame( Status::ERROR, $s->state );
		$this->assertFalse( $s->key_valid );
		$this->assertSame( 'Key rejected (401).', $s->error );

		$GLOBALS['fc_ai_calls'] = array();
		$none                   = $this->anthropic( array( 'settings' => array() ) );
		$s                      = ( new Anthropic( $none ) )->status( $none );
		$this->assertSame( Status::NOT_CONFIGURED, $s->state );
		$this->assertCount( 0, $GLOBALS['fc_ai_calls'], 'no request without a key' );
	}

	public function test_ollama_status(): void {
		$c                     = new Connection( 'ollama-1', 'ollama', 'O', true, array( 'check' ), array( 'model' => 'qwen3.5:4b' ) );
		$GLOBALS['fc_ai_http'] = static fn(): array => array( 200, array( 'models' => array( array( 'name' => 'qwen3.5:4b' ) ) ) );
		$s                     = ( new Ollama( $c ) )->status( $c );
		$this->assertSame( Status::OK, $s->state );
		$this->assertSame( Quota::UNLIMITED, $s->quota->kind );
		$GLOBALS['fc_ai_http'] = static fn(): array => array( 200, array( 'models' => array() ) );
		$s                     = ( new Ollama( $c ) )->status( $c );
		$this->assertSame( Status::ERROR, $s->state );
		$this->assertStringContainsString( 'not loaded', (string) $s->error );
	}

	public function test_openai_compatible_free_runs_without_limit_and_is_unlimited(): void {
		$free                  = new Connection(
			'openai_compatible-1',
			'openai_compatible',
			'LM',
			true,
			array( 'check' ),
			array(
				'base_url' => 'http://lm:1234/v1',
				'model'    => 'm',
				'free'     => '1',
			)
		);
		$GLOBALS['fc_ai_http'] = static fn( string $url ): array => str_ends_with( $url, '/models' ) ? array( 200, array( 'data' => array( array( 'id' => 'm' ) ) ) ) : array( 200, array( 'choices' => array( array( 'message' => array( 'content' => '{"a":1}' ) ) ) ) );
		$this->assertSame( array( 'a' => 1 ), ( new OpenAICompatible( $free ) )->complete( 's', 'u', self::SCHEMA ) );
		$this->assertSame( Quota::UNLIMITED, ( new OpenAICompatible( $free ) )->status( $free )->quota->kind );
		$paid = $free->with_settings(
			array(
				'base_url' => 'http://lm:1234/v1',
				'model'    => 'm',
				'api_key'  => 'k-123456',
			)
		);
		$this->expectException( AiException::class );
		( new OpenAICompatible( $paid ) )->complete( 's', 'u', self::SCHEMA );
	}

	public function test_providers_register_as_drivers(): void {
		$drivers = Repository::drivers();
		foreach ( array( 'ollama', 'openhands', 'anthropic', 'openai', 'openai_compatible' ) as $id ) {
			$this->assertArrayHasKey( $id, $drivers );
			$this->assertSame( 'ai', $drivers[ $id ]::type() );
			$this->assertSame( $id, $drivers[ $id ]::id() );
			$this->assertNotSame( '', $drivers[ $id ]::external_service()['name'] );
		}
		$this->assertFalse( $drivers['ollama']::paid() );
		$this->assertFalse( $drivers['openhands']::paid() );
		$this->assertTrue( $drivers['anthropic']::paid() );
	}
}
