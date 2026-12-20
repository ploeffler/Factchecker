<?php
/**
 * Result of a free status check of one connection.
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

/**
 * Plain value object; error texts must already be masked.
 */
final class Status {

	public const OK             = 'ok';
	public const ERROR          = 'error';
	public const UNCHECKED      = 'unchecked';
	public const NOT_CONFIGURED = 'not_configured';

	/**
	 * Creates a status.
	 *
	 * @param string     $state      ok|error|unchecked|not_configured.
	 * @param bool|null  $reachable  Server reachable.
	 * @param bool|null  $key_valid  Key accepted.
	 * @param string|null $account   Account or workspace name.
	 * @param string|null $model     Model found.
	 * @param Quota|null $quota      Limit state.
	 * @param string|null $error     Plain-text error (masked).
	 * @param int|null   $error_at   Time of the error.
	 * @param int|null   $latency_ms Response time.
	 * @param int        $checked_at Time of the check.
	 */
	public function __construct(
		public readonly string $state = self::UNCHECKED,
		public readonly ?bool $reachable = null,
		public readonly ?bool $key_valid = null,
		public readonly ?string $account = null,
		public readonly ?string $model = null,
		public readonly ?Quota $quota = null,
		public readonly ?string $error = null,
		public readonly ?int $error_at = null,
		public readonly ?int $latency_ms = null,
		public readonly int $checked_at = 0
	) {}

	/**
	 * Array form for storage.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'state'      => $this->state,
			'reachable'  => $this->reachable,
			'key_valid'  => $this->key_valid,
			'account'    => $this->account,
			'model'      => $this->model,
			'quota'      => $this->quota ? $this->quota->to_array() : null,
			'error'      => $this->error,
			'error_at'   => $this->error_at,
			'latency_ms' => $this->latency_ms,
			'checked_at' => $this->checked_at,
		);
	}

	/**
	 * Restores a status from its array form.
	 *
	 * @param array<string,mixed> $a Data.
	 */
	public static function from_array( array $a ): self {
		return new self(
			(string) ( $a['state'] ?? self::UNCHECKED ),
			isset( $a['reachable'] ) ? (bool) $a['reachable'] : null,
			isset( $a['key_valid'] ) ? (bool) $a['key_valid'] : null,
			isset( $a['account'] ) ? (string) $a['account'] : null,
			isset( $a['model'] ) ? (string) $a['model'] : null,
			is_array( $a['quota'] ?? null ) ? Quota::from_array( $a['quota'] ) : null,
			isset( $a['error'] ) ? (string) $a['error'] : null,
			isset( $a['error_at'] ) ? (int) $a['error_at'] : null,
			isset( $a['latency_ms'] ) ? (int) $a['latency_ms'] : null,
			(int) ( $a['checked_at'] ?? 0 )
		);
	}
}
