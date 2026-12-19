<?php

namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\AI\Anthropic;
use Factchecker\AI\Http;
use Factchecker\AI\Ollama;
use Factchecker\AI\OpenAICompatible;
use Factchecker\AI\OpenHands;
use PHPUnit\Framework\TestCase;

final class ProviderParsingTest extends TestCase {

	public function test_json_from_text_accepts_fences_and_surrounding_text(): void {
		$this->assertSame( array( 'a' => 1 ), Http::json_from_text( "```json\n{\"a\":1}\n```" ) );
		$this->assertSame( array( 'a' => 1 ), Http::json_from_text( 'Hier: {"a":1} fertig' ) );
	}

	public function test_json_from_text_rejects_prose(): void {
		$this->expectException( AiException::class );
		Http::json_from_text( 'Keine Ahnung.' );
	}

	public function test_ollama(): void {
		$this->assertSame( array( 'ok' => true ), Ollama::parse( array( 'message' => array( 'content' => '{"ok":true}' ) ) ) );
	}

	public function test_openai_compatible(): void {
		$data = array( 'choices' => array( array( 'message' => array( 'content' => '{"ok":true}' ) ) ) );
		$this->assertSame( array( 'ok' => true ), OpenAICompatible::parse( $data ) );
	}

	public function test_openai_refusal(): void {
		$this->expectException( AiException::class );
		OpenAICompatible::parse( array( 'choices' => array( array( 'message' => array( 'refusal' => 'nein' ) ) ) ) );
	}

	public function test_anthropic_reads_text_block_after_thinking(): void {
		$data = array(
			'stop_reason' => 'end_turn',
			'content'     => array(
				array( 'type' => 'thinking', 'thinking' => '' ),
				array( 'type' => 'text', 'text' => '{"ok":true}' ),
			),
		);
		$this->assertSame( array( 'ok' => true ), Anthropic::parse( $data ) );
	}

	public function test_anthropic_refusal_and_truncation(): void {
		foreach ( array( 'refusal', 'max_tokens' ) as $stop ) {
			try {
				Anthropic::parse( array( 'stop_reason' => $stop, 'content' => array() ) );
				$this->fail( 'Erwartete Ausnahme für ' . $stop );
			} catch ( AiException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
	}

	public function test_openhands_conversation_id_from_start_task(): void {
		$this->assertSame( '', OpenHands::conversation_id_from_start( array( 'id' => 'task-1', 'status' => 'WORKING' ) ) );
		$this->assertSame( 'conv-1', OpenHands::conversation_id_from_start( array( 'id' => 'task-1', 'app_conversation_id' => 'conv-1' ) ) );
	}

	public function test_openhands_reply_is_first_agent_message_after_marker(): void {
		$events = array(
			'items' => array(
				// Deliberately unsorted; the parser orders by timestamp.
				array( 'kind' => 'MessageEvent', 'source' => 'agent', 'timestamp' => '2026-12-19T10:00:05', 'llm_message' => array( 'content' => array( array( 'type' => 'text', 'text' => '{"antwort":"neu"}' ) ) ) ),
				array( 'kind' => 'MessageEvent', 'source' => 'agent', 'timestamp' => '2026-12-19T09:00:05', 'llm_message' => array( 'content' => array( array( 'type' => 'text', 'text' => '{"antwort":"alt"}' ) ) ) ),
				array( 'kind' => 'MessageEvent', 'source' => 'user', 'timestamp' => '2026-12-19T10:00:00', 'llm_message' => array( 'content' => array( array( 'type' => 'text', 'text' => "Auftrags-ID: fc-abc\n..." ) ) ) ),
				array( 'kind' => 'MessageEvent', 'source' => 'user', 'timestamp' => '2026-12-19T09:00:00', 'llm_message' => array( 'content' => array( array( 'type' => 'text', 'text' => "Auftrags-ID: fc-old\n..." ) ) ) ),
			),
		);
		$this->assertSame( '{"antwort":"neu"}', OpenHands::reply_after_marker( $events, 'fc-abc' ) );
		$this->assertNull( OpenHands::reply_after_marker( $events, 'fc-fehlt' ) );
	}

	public function test_openhands_waits_while_agent_has_not_answered(): void {
		$events = array(
			array( 'kind' => 'MessageEvent', 'source' => 'user', 'timestamp' => '2026-12-19T10:00:00', 'llm_message' => array( 'content' => array( array( 'type' => 'text', 'text' => 'Auftrags-ID: fc-abc' ) ) ) ),
			array( 'kind' => 'ConversationStateUpdateEvent', 'source' => 'environment', 'timestamp' => '2026-12-19T10:00:01' ),
		);
		$this->assertNull( OpenHands::reply_after_marker( $events, 'fc-abc' ) );
		$this->assertFalse( OpenHands::has_error_after_marker( $events, 'fc-abc' ) );
		$events[] = array( 'kind' => 'ConversationErrorEvent', 'source' => 'environment', 'timestamp' => '2026-12-19T10:00:02' );
		$this->assertTrue( OpenHands::has_error_after_marker( $events, 'fc-abc' ) );
	}
}
