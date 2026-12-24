<?php
/**
 * Current state of a limit or balance at the provider or in our own counter.
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

/**
 * Kind: percent (used/limit), unlimited, free (free tier) or unknown (not queryable).
 */
final class Quota {

	public const PERCENT   = 'percent';
	public const UNLIMITED = 'unlimited';
	public const FREE      = 'free';
	public const UNKNOWN   = 'unknown';

	/** Units in which providers bill: calls, US dollars, credits or tokens. */
	public const CALLS   = 'calls';
	public const USD     = 'usd';
	public const CREDITS = 'credits';
	public const TOKENS  = 'tokens';

	/**
	 * Known units.
	 *
	 * @return string[]
	 */
	public static function units(): array {
		return array( self::CALLS, self::USD, self::CREDITS, self::TOKENS );
	}

	/**
	 * Creates a quota.
	 *
	 * @param string     $kind   percent|unlimited|free|unknown.
	 * @param float|null $used   Used amount.
	 * @param float|null $limit  Limit.
	 * @param string     $unit   calls|usd|credits|tokens.
	 * @param string     $source provider|own.
	 */
	public function __construct(
		public readonly string $kind = self::UNKNOWN,
		public readonly ?float $used = null,
		public readonly ?float $limit = null,
		public readonly string $unit = 'calls',
		public readonly string $source = 'provider'
	) {}

	/**
	 * Share of the limit in percent (0..100+), or null when not computable.
	 */
	public function percent(): ?float {
		if ( self::PERCENT !== $this->kind || null === $this->used || null === $this->limit || $this->limit <= 0 ) {
			return null;
		}
		return round( $this->used / $this->limit * 100, 1 );
	}

	/**
	 * Array form for storage.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'kind'   => $this->kind,
			'used'   => $this->used,
			'limit'  => $this->limit,
			'unit'   => $this->unit,
			'source' => $this->source,
		);
	}

	/**
	 * Restores a quota from its array form.
	 *
	 * @param array<string,mixed> $a Data.
	 */
	public static function from_array( array $a ): self {
		return new self(
			(string) ( $a['kind'] ?? self::UNKNOWN ),
			isset( $a['used'] ) ? (float) $a['used'] : null,
			isset( $a['limit'] ) ? (float) $a['limit'] : null,
			(string) ( $a['unit'] ?? 'calls' ),
			(string) ( $a['source'] ?? 'provider' )
		);
	}
}
