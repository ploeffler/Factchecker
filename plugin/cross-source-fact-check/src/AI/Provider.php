<?php
/**
 * Common interface of all AI providers.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

/**
 * An AI provider answers one prompt with JSON matching a schema.
 */
interface Provider {

	/**
	 * Machine name, e.g. "ollama".
	 */
	public static function id(): string;

	/**
	 * Name shown in the backend.
	 */
	public static function label(): string;

	/**
	 * Settings fields: key => [label, type (text|password|url), default].
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public static function fields(): array;

	/**
	 * Sends the prompt and returns the decoded JSON answer.
	 *
	 * @param string              $system Instructions.
	 * @param string              $user   Task with the source texts.
	 * @param array<string,mixed> $schema JSON schema the answer must follow.
	 * @return array<mixed>
	 * @throws AiException On failure.
	 */
	public function complete( string $system, string $user, array $schema ): array;

	/**
	 * Checks credentials and reachability; returns a short status text.
	 *
	 * @throws AiException On failure.
	 */
	public function test(): string;
}
