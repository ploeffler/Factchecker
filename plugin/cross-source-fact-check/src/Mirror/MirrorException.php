<?php
/**
 * Failure of a transfer to a display instance (message already masked).
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

/**
 * Carries the HTTP status when there was one.
 */
final class MirrorException extends \RuntimeException {

	/**
	 * Creates the exception.
	 *
	 * @param string $message Plain, masked message.
	 * @param int    $http    HTTP status or 0.
	 */
	public function __construct( string $message, public readonly int $http = 0 ) {
		parent::__construct( $message );
	}
}
