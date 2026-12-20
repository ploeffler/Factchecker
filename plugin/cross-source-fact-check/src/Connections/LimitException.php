<?php
/**
 * Thrown when a connection may not be used (see Gate).
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

/**
 * Carries the gate code.
 */
final class LimitException extends \RuntimeException {

	/**
	 * Creates the exception.
	 *
	 * @param string $code Gate code.
	 * @param string $text Plain-text reason.
	 */
	public function __construct( public readonly string $reason_code, string $text ) {
		parent::__construct( $text );
	}
}
