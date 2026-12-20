<?php
/**
 * Optional ability of a provider: let the provider's own tools (MCP connectors) work while it answers.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

/**
 * Providers without this interface behave exactly as before.
 */
interface ToolCapable {

	/**
	 * True when tools are switched on and complete (address, token, allow-list, daily limit left).
	 */
	public function tools_ready(): bool;

	/**
	 * Like Provider::complete(), but the provider may call its tools.
	 *
	 * @param string              $system System prompt.
	 * @param string              $user   User prompt.
	 * @param array<string,mixed> $schema JSON schema.
	 * @return array{answer:array<mixed>,tools:array<int,array<string,mixed>>} Answer and the log of tool calls.
	 * @throws AiException On failure; the caller then asks again without tools.
	 */
	public function complete_with_tools( string $system, string $user, array $schema ): array;
}
