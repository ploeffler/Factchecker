<?php
/**
 * What a chat-style provider offers the tool loop: one round with function definitions,
 * the message that carries a tool result, and the final answer in the schema.
 *
 * @package Factchecker
 */

namespace Factchecker\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by providers without a built-in MCP client (Ollama, OpenAI-compatible).
 */
interface ToolChat {

	/**
	 * One request with function definitions (no answer schema).
	 *
	 * @param array<int,array<string,mixed>> $messages  Messages in the provider's own format.
	 * @param array<int,array<string,mixed>> $functions Function definitions: name, description, parameters.
	 * @return array{message:array<string,mixed>,content:string,calls:array<int,array{id:string,name:string,args:array<string,mixed>}>,tokens:array{0:int,1:int}}
	 * @throws \Factchecker\AI\AiException On failure.
	 */
	public function tool_round( array $messages, array $functions ): array;

	/**
	 * The message that carries the result of a tool call.
	 *
	 * @param string $id   Call id (may be empty).
	 * @param string $name Function name.
	 * @param string $text Result text.
	 * @return array<string,mixed>
	 */
	public function tool_result( string $id, string $name, string $text ): array;

	/**
	 * The last request: no tools, the answer in the schema.
	 *
	 * @param array<int,array<string,mixed>> $messages Messages so far.
	 * @param array<string,mixed>            $schema   JSON schema.
	 * @return array{answer:array<mixed>,tokens:array{0:int,1:int}}
	 * @throws \Factchecker\AI\AiException On failure.
	 */
	public function tool_final( array $messages, array $schema ): array;
}
