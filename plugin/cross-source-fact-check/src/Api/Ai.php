<?php
/**
 * AI text tasks of other plugins over the configured connections.
 *
 * @package Factchecker
 */

namespace Factchecker\Api;

use Factchecker\AI\AiException;
use Factchecker\AI\Base;
use Factchecker\AI\Registry;
use Factchecker\Connections\CallerUsage;
use Factchecker\Connections\Connection;
use Factchecker\Connections\Secrets;
use Factchecker\Connections\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * The active connection is asked first, then the other AI connections used for
 * checking, in their order. Limits, amounts and cost counting are those of the
 * connection; the caller's share is counted on top.
 */
final class Ai {

	/**
	 * Longest system plus prompt text in bytes.
	 */
	public const MAX_INPUT = 400000;

	/**
	 * Runs one task.
	 *
	 * @param array<string,mixed> $request caller, prompt, system, schema, tier.
	 * @return array<string,mixed>|\WP_Error data, connection, provider, usage.
	 */
	public static function run( array $request ) {
		$caller = sanitize_key( (string) ( $request['caller'] ?? '' ) );
		$prompt = (string) ( $request['prompt'] ?? '' );
		$system = (string) ( $request['system'] ?? '' );
		if ( '' === $caller || '' === trim( $prompt ) ) {
			return new \WP_Error( 'factchecker_invalid', 'caller and prompt are required.', array( 'status' => 400 ) );
		}
		if ( strlen( $system ) + strlen( $prompt ) > self::MAX_INPUT ) {
			return new \WP_Error( 'factchecker_too_large', 'The text is too long.', array( 'status' => 413 ) );
		}
		$schema = isset( $request['schema'] ) && is_array( $request['schema'] ) && $request['schema'] ? $request['schema'] : array(
			'type'                 => 'object',
			'properties'           => array( 'text' => array( 'type' => 'string' ) ),
			'required'             => array( 'text' ),
			'additionalProperties' => false,
		);
		$errors = array();
		$spent  = null;
		try {
			$result = Usage::measure(
				static function () use ( $request, $system, $prompt, $schema, &$errors ) {
					$providers = Registry::providers();
					foreach ( self::connections() as $c ) {
						try {
							$provider = Base::tiered( new $providers[ $c->driver ]( $c ), (string) ( $request['tier'] ?? 'check' ) );
							return array(
								'data'       => $provider->complete( $system, $prompt, $schema ),
								'connection' => $c->id,
								'provider'   => $c->driver,
							);
						} catch ( AiException $e ) {
							$errors[] = $c->label . ': ' . Secrets::mask( $e->getMessage(), $c );
						}
					}
					return null;
				},
				$spent
			);
		} finally {
			if ( $spent && $spent['calls'] > 0 ) {
				CallerUsage::add( $caller, $spent );
			}
		}
		if ( null === $result ) {
			$message = $errors ? implode( ' | ', $errors ) : 'No AI connection is available.';
			return new \WP_Error( 'factchecker_ai_failed', $message, array( 'status' => 502 ) );
		}
		$result['usage'] = $spent;
		return $result;
	}

	/**
	 * Connections in the order they are tried.
	 *
	 * @return Connection[]
	 */
	public static function connections(): array {
		$providers = Registry::providers();
		$active    = Registry::active_connection();
		$out       = isset( $providers[ $active->driver ] ) && $active->enabled ? array( $active->id => $active ) : array();
		foreach ( Registry::connections() as $c ) {
			if ( $c->enabled && in_array( 'check', $c->purposes, true ) ) {
				$out += array( $c->id => $c );
			}
		}
		return array_values( $out );
	}
}
