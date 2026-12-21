<?php
/**
 * A kind of connection (Anthropic, Ollama, Yep, Tavily, Apify, fal.ai, ...).
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

/**
 * Drivers register themselves through the filter "factchecker_connection_drivers"
 * (id => class) in their own register() method.
 */
interface Driver {

	/**
	 * Machine name, e.g. "anthropic", "fal", "apify", "yep".
	 */
	public static function id(): string;

	/**
	 * Kind of service: ai | image | image-search | search | fetch.
	 */
	public static function type(): string;

	/**
	 * Name shown in the backend.
	 */
	public static function label(): string;

	/**
	 * Settings fields: key => [label, type (text|password|url|select), default].
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public static function fields(): array;

	/**
	 * True when the service costs money: it only runs when a limit is set.
	 */
	public static function paid(): bool;

	/**
	 * Text for the "External services" overview.
	 *
	 * @return array{name:string,purpose:string,data:string,terms_url:string,privacy_url:string}
	 */
	public static function external_service(): array;

	/**
	 * Reads the old 1.6 options and returns the connection to adopt, or null.
	 */
	public static function legacy(): ?Connection;

	/**
	 * Free status check (list or account endpoints only, timeout <= 8 s). Never throws.
	 *
	 * @param Connection $c Connection.
	 */
	public function status( Connection $c ): Status;
}
