<?php
/**
 * One connector: an MCP server with token, allow-list and limits (immutable value object).
 *
 * @package Factchecker
 */

namespace Factchecker\Connectors;

use Factchecker\Connections\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Holds a token; never print it. Use mask() for every message.
 */
final class Connector {

	/**
	 * Creates a connector.
	 *
	 * @param string $id         Id, e.g. "apify-1".
	 * @param string $service    Catalog key or "custom".
	 * @param string $label      Name chosen by the operator.
	 * @param bool   $enabled    Active.
	 * @param string $url        https address of the MCP server.
	 * @param string $name       Server name used towards the AI provider.
	 * @param string $token      Bearer token.
	 * @param string $tools      Allowed tools, comma separated.
	 * @param int    $per_day    Checks with this connector per day (0 = off).
	 * @param int    $max_calls  Tool calls in one check (0 = off).
	 * @param string $cost_limit Cost limit per day in the site currency (empty or 0 = off).
	 * @param string $run_cap    Highest price of one service run in US dollars.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $service = 'custom',
		public readonly string $label = '',
		public readonly bool $enabled = false,
		public readonly string $url = '',
		public readonly string $name = 'tools',
		public readonly string $token = '',
		public readonly string $tools = '',
		public readonly int $per_day = 0,
		public readonly int $max_calls = 5,
		public readonly string $cost_limit = '',
		public readonly string $run_cap = '0.5'
	) {}

	/**
	 * Names of the allowed tools.
	 *
	 * @return string[]
	 */
	public function allowed(): array {
		$names = preg_split( '/[\s,;]+/', $this->tools ) ?: array();
		return array_values( array_unique( array_filter( array_map( static fn( string $n ): string => (string) preg_replace( '/[^A-Za-z0-9_.\-]/', '', $n ), $names ) ) ) );
	}

	/**
	 * Daily cost limit in US dollars (from the amount in the site currency, an approximation).
	 */
	public function cost_limit_usd(): float {
		$amount = (float) str_replace( ',', '.', $this->cost_limit );
		return $amount > 0 ? Currency::to_usd( $amount, Currency::code(), Currency::rate() ) : 0.0;
	}

	/**
	 * Complete settings in the shape the providers use, or null when the connector must not run:
	 * it needs to be on, https, a token, an allow-list and all limits (checks, calls, cost).
	 *
	 * @return array{id:string,url:string,name:string,token:string,tools:string[],per_day:int,max_calls:int,cost_limit_usd:float,run_cap:float}|null
	 */
	public function config(): ?array {
		$tools = $this->allowed();
		$cost  = $this->cost_limit_usd();
		$def   = Catalog::get( $this->service );
		if ( $def && ! empty( $def['require_run_cap'] ) && (float) str_replace( ',', '.', $this->run_cap ) <= 0 ) {
			return null; // Paid service: a price cap per run is mandatory.
		}
		if ( ! $this->enabled || 'https' !== strtolower( (string) wp_parse_url( $this->url, PHP_URL_SCHEME ) ) || '' === $this->token || ! $tools || $this->per_day < 1 || $this->max_calls < 1 || $cost <= 0 ) {
			return null;
		}
		$name = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $this->name );
		return array(
			'id'             => $this->id,
			'url'            => $this->url,
			'name'           => '' !== $name ? $name : 'tools',
			'token'          => $this->token,
			'tools'          => $tools,
			'per_day'        => $this->per_day,
			'max_calls'      => $this->max_calls,
			'cost_limit_usd' => $cost,
			'run_cap'        => max( 0.0, (float) str_replace( ',', '.', $this->run_cap ) ),
		);
	}

	/**
	 * Replaces the token in a text by "***".
	 *
	 * @param string $text Message.
	 */
	public function mask( string $text ): string {
		return strlen( $this->token ) >= 4 ? str_replace( $this->token, '***', $text ) : $text;
	}

	/**
	 * Copy with changes.
	 *
	 * @param array<string,mixed> $changes Constructor argument names => new values.
	 */
	public function with( array $changes ): self {
		return self::from_array( array_merge( $this->to_array(), $changes ) );
	}

	/**
	 * Array form for storage.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/**
	 * Restores a connector from its array form.
	 *
	 * @param array<string,mixed> $a Data.
	 */
	public static function from_array( array $a ): self {
		return new self(
			(string) ( $a['id'] ?? '' ),
			(string) ( $a['service'] ?? 'custom' ),
			(string) ( $a['label'] ?? '' ),
			(bool) ( $a['enabled'] ?? false ),
			(string) ( $a['url'] ?? '' ),
			(string) ( $a['name'] ?? 'tools' ),
			(string) ( $a['token'] ?? '' ),
			(string) ( $a['tools'] ?? '' ),
			max( 0, (int) ( $a['per_day'] ?? 0 ) ),
			max( 0, (int) ( $a['max_calls'] ?? 5 ) ),
			(string) ( $a['cost_limit'] ?? '' ),
			(string) ( $a['run_cap'] ?? '0.5' )
		);
	}
}
