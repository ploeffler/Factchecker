<?php
/**
 * One configured connection (immutable value object).
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

/**
 * Settings may contain keys; never print them.
 */
final class Connection {

	/**
	 * Creates a connection.
	 *
	 * @param string               $id            Id, e.g. "anthropic-1".
	 * @param string               $driver        Driver id.
	 * @param string               $label         Name chosen by the operator.
	 * @param bool                 $enabled       Active.
	 * @param string[]             $purposes      check|group|translate|categorize|image|image-search|search|fetch.
	 * @param array<string,string> $settings      Field values (including keys).
	 * @param int|null             $limit_calls   Calls per day.
	 * @param array<string,mixed>|null $limit_amount {amount, currency, rate} per day; rate = units of currency per 1 USD when saved.
	 * @param int                  $order         Position (lowest first = main provider).
	 * @param bool                 $limit_adopted Limit was set by the 1.7 takeover, shown as "please review".
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $driver,
		public readonly string $label = '',
		public readonly bool $enabled = true,
		public readonly array $purposes = array(),
		public readonly array $settings = array(),
		public readonly ?int $limit_calls = null,
		public readonly ?array $limit_amount = null,
		public readonly int $order = 0,
		public readonly bool $limit_adopted = false
	) {}

	/**
	 * Value of a settings field.
	 *
	 * @param string $field   Field key.
	 * @param string $fallback Fallback.
	 */
	public function get( string $field, string $fallback = '' ): string {
		$value = (string) ( $this->settings[ $field ] ?? '' );
		return '' === $value ? $fallback : $value;
	}

	/**
	 * Whether a usable limit (calls, amount, credits or tokens) is set.
	 */
	public function has_limit(): bool {
		return null !== $this->limit_value();
	}

	/**
	 * Unit in which the limit is set: calls, usd, credits or tokens. Without a limit,
	 * the unit in which the provider bills (see default_unit()).
	 */
	public function limit_unit(): string {
		$l = $this->limit_amount;
		if ( is_array( $l ) && (float) ( $l['amount'] ?? 0 ) > 0 ) {
			$unit = (string) ( $l['unit'] ?? Quota::USD );
			return in_array( $unit, array( Quota::CREDITS, Quota::TOKENS ), true ) ? $unit : Quota::USD;
		}
		if ( null !== $this->limit_calls && $this->limit_calls > 0 ) {
			return Quota::CALLS;
		}
		return self::default_unit( $this->driver );
	}

	/**
	 * Limit in the unit of limit_unit(), or null when none is set.
	 */
	public function limit_value(): ?float {
		$l = $this->limit_amount;
		if ( is_array( $l ) ) {
			$unit = (string) ( $l['unit'] ?? Quota::USD );
			if ( in_array( $unit, array( Quota::CREDITS, Quota::TOKENS ), true ) && (float) ( $l['amount'] ?? 0 ) > 0 ) {
				return (float) $l['amount'];
			}
		}
		$usd = $this->limit_usd();
		if ( null !== $usd ) {
			return $usd;
		}
		return null !== $this->limit_calls && $this->limit_calls > 0 ? (float) $this->limit_calls : null;
	}

	/**
	 * Amount limit converted to USD, or null. Limits in credits or tokens are no money limit.
	 */
	public function limit_usd(): ?float {
		$l = $this->limit_amount;
		if ( ! is_array( $l ) || ! in_array( (string) ( $l['unit'] ?? Quota::USD ), array( Quota::USD, '' ), true ) ) {
			return null;
		}
		if ( (float) ( $l['amount'] ?? 0 ) <= 0 || (float) ( $l['rate'] ?? 0 ) <= 0 ) {
			return null;
		}
		return (float) $l['amount'] / (float) $l['rate'];
	}

	/**
	 * Unit in which a provider bills when the operator sets no unit. Filterable.
	 *
	 * @param string $driver Driver id.
	 */
	public static function default_unit( string $driver ): string {
		$unit = match ( $driver ) {
			'tavily'          => Quota::CREDITS,
			'anthropic', 'openai' => Quota::TOKENS,
			'fal', 'apify', 'openai-image' => Quota::USD,
			default           => Quota::CALLS,
		};
		/**
		 * Filters the unit in which a connection is limited when the form names none.
		 *
		 * @param string $unit   calls|usd|credits|tokens.
		 * @param string $driver Driver id.
		 */
		$filtered = (string) apply_filters( 'factchecker_connection_limit_unit', $unit, $driver );
		return in_array( $filtered, Quota::units(), true ) ? $filtered : $unit;
	}

	/**
	 * Copy with changes.
	 *
	 * @param array<string,mixed> $changes Constructor argument names => new values.
	 */
	public function with( array $changes ): self {
		$a = array_merge( get_object_vars( $this ), $changes );
		return new self( $a['id'], $a['driver'], $a['label'], $a['enabled'], $a['purposes'], $a['settings'], $a['limit_calls'], $a['limit_amount'], $a['order'], $a['limit_adopted'] );
	}

	/**
	 * Copy with a new id.
	 *
	 * @param string $id Id.
	 */
	public function with_id( string $id ): self {
		return $this->with( array( 'id' => $id ) );
	}

	/**
	 * Copy with an enabled flag.
	 *
	 * @param bool $enabled Active.
	 */
	public function with_enabled( bool $enabled ): self {
		return $this->with( array( 'enabled' => $enabled ) );
	}

	/**
	 * Copy with a call limit.
	 *
	 * @param int|null $calls Calls per day.
	 */
	public function with_limit_calls( ?int $calls ): self {
		return $this->with(
			array(
				'limit_calls'   => $calls,
				'limit_adopted' => false,
			)
		);
	}

	/**
	 * Copy with an amount limit.
	 *
	 * @param array<string,mixed>|null $amount {amount, currency, rate}.
	 */
	public function with_limit_amount( ?array $amount ): self {
		return $this->with(
			array(
				'limit_amount'  => $amount,
				'limit_adopted' => false,
			)
		);
	}

	/**
	 * Copy with settings.
	 *
	 * @param array<string,string> $settings Field values.
	 */
	public function with_settings( array $settings ): self {
		return $this->with( array( 'settings' => $settings ) );
	}

	/**
	 * Copy with an order position.
	 *
	 * @param int $order Position.
	 */
	public function with_order( int $order ): self {
		return $this->with( array( 'order' => $order ) );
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
	 * Restores a connection from its array form.
	 *
	 * @param array<string,mixed> $a Data.
	 */
	public static function from_array( array $a ): self {
		$calls = $a['limit_calls'] ?? null;
		return new self(
			(string) ( $a['id'] ?? '' ),
			(string) ( $a['driver'] ?? '' ),
			(string) ( $a['label'] ?? '' ),
			(bool) ( $a['enabled'] ?? true ),
			array_values( array_map( 'strval', (array) ( $a['purposes'] ?? array() ) ) ),
			array_map( 'strval', (array) ( $a['settings'] ?? array() ) ),
			null === $calls || '' === $calls ? null : (int) $calls,
			is_array( $a['limit_amount'] ?? null ) ? $a['limit_amount'] : null,
			(int) ( $a['order'] ?? 0 ),
			(bool) ( $a['limit_adopted'] ?? false )
		);
	}
}
