<?php
/**
 * Shared parts of the AI providers: they are connection drivers and answer prompts.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Driver;
use Factchecker\Connections\Gate;
use Factchecker\Connections\LimitException;
use Factchecker\Connections\Pricing;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Repository;
use Factchecker\Connections\Secrets;
use Factchecker\Connections\Status;
use Factchecker\Connections\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Base class: holds the connection, reads fields from it and routes calls through the gate.
 */
abstract class Base implements Provider, Driver {

	/**
	 * Purposes an AI connection serves by default.
	 */
	public const PURPOSES = array( 'check', 'group', 'translate', 'categorize' );

	/**
	 * Tasks with their own model: routine (small, frequent), check (default), hard (retries).
	 */
	public const TIERS = array( 'routine', 'check', 'hard' );

	/**
	 * The connection this provider works for.
	 */
	protected Connection $connection;

	/**
	 * Task tier this instance works for (see model()).
	 */
	protected string $tier = 'check';

	/**
	 * Creates the provider for a connection. Without one, the active connection of this
	 * kind is used, or a connection built from the old 1.6 options.
	 *
	 * @param Connection|null $connection Connection.
	 */
	public function __construct( ?Connection $connection = null ) {
		$this->connection = $connection ?? Registry::connection_for_driver( static::id() );
	}

	/** {@inheritDoc} */
	public static function type(): string {
		return 'ai';
	}

	/** {@inheritDoc} */
	public static function paid(): bool {
		return true;
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => static::label(),
			'purpose'     => '',
			'data'        => '',
			'terms_url'   => '',
			'privacy_url' => '',
		);
	}

	/**
	 * The connection.
	 */
	public function connection(): Connection {
		return $this->connection;
	}

	/**
	 * Value of a field of the connection, falling back to the field's default.
	 *
	 * @param string $field Field key.
	 */
	protected function setting( string $field ): string {
		return $this->connection->get( $field, (string) ( static::fields()[ $field ][2] ?? '' ) );
	}

	/**
	 * Copy of this provider that uses the model of a task tier.
	 *
	 * @param string $tier routine|check|hard.
	 */
	public function for_tier( string $tier ): static {
		$copy       = clone $this;
		$copy->tier = in_array( $tier, self::TIERS, true ) ? $tier : 'check';
		return $copy;
	}

	/**
	 * Provider of a task tier; other providers (fakes, filters) are returned unchanged.
	 *
	 * @param Provider $provider Provider.
	 * @param string   $tier     routine|check|hard.
	 */
	public static function tiered( Provider $provider, string $tier ): Provider {
		return $provider instanceof self ? $provider->for_tier( $tier ) : $provider;
	}

	/**
	 * The tier of this instance.
	 */
	public function tier(): string {
		return $this->tier;
	}

	/**
	 * Configured model for the tier of this instance, for calls and the log.
	 *
	 * Order: model set for the tier; else the model set for checks (so nothing changes
	 * for connections that already name a model); else the recommended model of the tier;
	 * else the default of the check field.
	 */
	public function model(): string {
		$fields = static::fields();
		$main   = isset( $fields['model'] ) ? 'model' : ( isset( $fields['llm_model'] ) ? 'llm_model' : '' );
		if ( '' === $main ) {
			return '';
		}
		$extra = array(
			'routine' => 'model_routine',
			'hard'    => 'model_hard',
		)[ $this->tier ] ?? '';
		if ( '' !== $extra && isset( $fields[ $extra ] ) ) {
			$own = $this->connection->get( $extra );
			if ( '' !== $own ) {
				return $own;
			}
			$explicit = $this->connection->get( $main );
			if ( '' !== $explicit ) {
				return $explicit;
			}
			if ( '' !== (string) $fields[ $extra ][2] ) {
				return (string) $fields[ $extra ][2];
			}
		}
		return $this->setting( $main );
	}

	/**
	 * Old 1.6 settings of this driver (options factchecker_ai_{id}_{field}) as a connection,
	 * or null when the driver was never configured. The connection that was active in 1.6
	 * and costs money gets the one-time adoption limit.
	 *
	 * @param bool $configured_when_empty Count the driver as configured even without any stored value.
	 */
	protected static function legacy_connection( bool $configured_when_empty = false ): ?Connection {
		$settings = array();
		foreach ( array_keys( static::fields() ) as $field ) {
			$value = (string) get_option( Settings::option( static::id(), $field ), '' );
			if ( '' !== $value ) {
				$settings[ $field ] = $value;
			}
		}
		$active = (string) get_option( Registry::OPTION, 'ollama' ) === static::id();
		if ( ! $settings && ! $active && ! $configured_when_empty ) {
			return null;
		}
		$limit = $active && static::paid() ? Repository::adopted_call_limit() : 0;
		return new Connection(
			static::id() . '-1',
			static::id(),
			static::label(),
			true,
			self::PURPOSES,
			$settings,
			$limit > 0 ? $limit : null,
			null,
			$active ? 1 : 2,
			$limit > 0
		);
	}

	/**
	 * Runs one provider call through the gate and turns a closed gate into an AiException.
	 *
	 * @param callable $call Returns array{0:array,1:float}: the answer and its cost in USD.
	 * @param float|null $estimate_usd Expected cost.
	 * @return array<mixed> Answer.
	 * @throws AiException When the gate is closed or the call fails.
	 */
	protected function guarded( callable $call, ?float $estimate_usd ): array {
		try {
			$result = Gate::call(
				$this->connection,
				$call,
				$estimate_usd,
				static fn( $r ): float => (float) $r[1],
				static fn( $r ): int => isset( $r[2] ) && is_array( $r[2] ) ? (int) ( $r[2][0] ?? 0 ) + (int) ( $r[2][1] ?? 0 ) : 0
			);
		} catch ( LimitException $e ) {
			throw new AiException( esc_html( $this->connection->label . ': ' . $e->getMessage() ) );
		}
		if ( isset( $result[2] ) && is_array( $result[2] ) ) {
			TokenLog::record( $this->connection, $this->model(), (int) ( $result[2][0] ?? 0 ), (int) ( $result[2][1] ?? 0 ), (int) ( $result[2][2] ?? 0 ) );
		}
		return $result[0];
	}

	/**
	 * Estimated cost of one call, or null when the model's price is unknown.
	 *
	 * @param string $system System prompt.
	 * @param string $user   User prompt.
	 */
	protected function estimate( string $system, string $user ): ?float {
		return Pricing::estimate( $this->model(), strlen( $system ) + strlen( $user ) );
	}

	/**
	 * Cost of a call from its token counts, 0 when the price is unknown.
	 *
	 * @param int $input_tokens  Input tokens.
	 * @param int $output_tokens Output tokens.
	 */
	protected function cost( int $input_tokens, int $output_tokens ): float {
		return (float) Pricing::cost( $this->model(), $input_tokens, $output_tokens );
	}

	/**
	 * Builds a status from a free check. Never throws; errors are masked and in plain text.
	 *
	 * @param callable $check Returns array{account?:string,model?:string,quota?:Quota,reachable?:bool} or throws.
	 * @param bool     $needs_key Driver cannot work without a key.
	 */
	protected function run_status( callable $check, bool $needs_key = true ): Status {
		$now = time();
		if ( $needs_key && $this->lacks_key() ) {
			return new Status( Status::NOT_CONFIGURED, null, false, null, null, Usage::quota( $this->connection ), __( 'Key is missing.', 'cross-source-fact-check' ), $now, null, $now );
		}
		$start = microtime( true );
		try {
			$info = $check();
		} catch ( \Throwable $e ) {
			$text = self::friendly( Secrets::mask( $e->getMessage(), $this->connection ) );
			return new Status(
				Status::ERROR,
				! preg_match( '/^HTTP \d/', $e->getMessage() ) ? false : true,
				preg_match( '/^HTTP (401|403)/', $e->getMessage() ) ? false : null,
				null,
				null,
				Usage::quota( $this->connection ),
				$text,
				$now,
				(int) round( ( microtime( true ) - $start ) * 1000 ),
				$now
			);
		}
		return new Status(
			Status::OK,
			$info['reachable'] ?? true,
			true,
			$info['account'] ?? null,
			$info['model'] ?? null,
			$info['quota'] ?? Usage::quota( $this->connection ),
			null,
			null,
			(int) round( ( microtime( true ) - $start ) * 1000 ),
			$now
		);
	}

	/**
	 * Quota for a service without a provider-side balance: own counter, "free" or "unlimited".
	 *
	 * @param bool $unlimited Own server, no cost.
	 */
	protected function own_quota( bool $unlimited = false ): Quota {
		return $unlimited ? new Quota( Quota::UNLIMITED, null, null, 'calls', 'provider' ) : Usage::quota( $this->connection );
	}

	/**
	 * True when every password field is empty.
	 */
	protected function lacks_key(): bool {
		$has    = false;
		$fields = static::fields();
		foreach ( $fields as $field => $def ) {
			if ( 'password' === $def[1] && ( 'api_key' === $field || ! isset( $fields['api_key'] ) ) ) {
				$has = true;
				if ( '' !== $this->setting( $field ) ) {
					return false;
				}
			}
		}
		return $has;
	}

	/**
	 * Plain-text version of an error message such as "HTTP 401 ...".
	 *
	 * @param string $message Raw message.
	 */
	public static function friendly( string $message ): string {
		if ( preg_match( '/^HTTP (\d{3})/', $message, $m ) ) {
			$code = (int) $m[1];
			if ( 401 === $code || 403 === $code ) {
				/* translators: %d: HTTP status */
				return sprintf( __( 'Key rejected (%d).', 'cross-source-fact-check' ), $code );
			}
			if ( 404 === $code ) {
				return __( 'Not found (404): address or model is wrong.', 'cross-source-fact-check' );
			}
			if ( 429 === $code ) {
				return __( 'Too many requests or limit reached at the provider (429).', 'cross-source-fact-check' );
			}
			if ( $code >= 500 ) {
				/* translators: %d: HTTP status */
				return sprintf( __( 'The server reports an error (%d).', 'cross-source-fact-check' ), $code );
			}
			return $message;
		}
		if ( preg_match( '/timed out|timeout|Operation timed out/i', $message ) ) {
			return __( 'No answer in time (timeout).', 'cross-source-fact-check' );
		}
		if ( preg_match( '/resolve|connect|refused|cURL error/i', $message ) ) {
			return __( 'Server not reachable.', 'cross-source-fact-check' );
		}
		return $message;
	}
}
