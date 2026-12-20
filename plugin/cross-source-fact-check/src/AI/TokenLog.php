<?php
/**
 * Token use per connection and model, summed up from the calls (option factchecker_ai_tokens).
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * Counts calls and input, output and thinking tokens, so costs per post are measured, not guessed.
 */
final class TokenLog {

	public const OPTION = 'factchecker_ai_tokens';

	/**
	 * Adds one call. Thinking tokens are part of the output tokens at the provider; they are only shown separately.
	 *
	 * @param Connection $c        Connection.
	 * @param string     $model    Model used.
	 * @param int        $input    Input tokens.
	 * @param int        $output   Output tokens (including thinking).
	 * @param int        $thinking Thinking tokens, when the provider reports them.
	 */
	public static function record( Connection $c, string $model, int $input, int $output, int $thinking = 0 ): void {
		if ( $input <= 0 && $output <= 0 ) {
			return;
		}
		$data = (array) get_option( self::OPTION, array() );
		$key  = '' !== $model ? $model : '-';
		$row  = (array) ( $data[ $c->id ][ $key ] ?? array() );
		if ( ! isset( $data[ $c->id ] ) ) {
			$data[ $c->id ] = array();
		}
		$data[ $c->id ][ $key ] = array(
			'calls'    => (int) ( $row['calls'] ?? 0 ) + 1,
			'input'    => (int) ( $row['input'] ?? 0 ) + max( 0, $input ),
			'output'   => (int) ( $row['output'] ?? 0 ) + max( 0, $output ),
			'thinking' => (int) ( $row['thinking'] ?? 0 ) + max( 0, $thinking ),
			'since'    => (int) ( $row['since'] ?? time() ),
		);
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Sums of a connection per model.
	 *
	 * @param string $id Connection id.
	 * @return array<string,array{calls:int,input:int,output:int,thinking:int,since:int,usd:float|null}>
	 */
	public static function for_connection( string $id ): array {
		$data = (array) get_option( self::OPTION, array() );
		$out  = array();
		foreach ( (array) ( $data[ $id ] ?? array() ) as $model => $row ) {
			$row           = (array) $row;
			$out[ $model ] = array(
				'calls'    => (int) ( $row['calls'] ?? 0 ),
				'input'    => (int) ( $row['input'] ?? 0 ),
				'output'   => (int) ( $row['output'] ?? 0 ),
				'thinking' => (int) ( $row['thinking'] ?? 0 ),
				'since'    => (int) ( $row['since'] ?? 0 ),
				'usd'      => Pricing::cost( (string) $model, (int) ( $row['input'] ?? 0 ), (int) ( $row['output'] ?? 0 ) ),
			);
		}
		return $out;
	}

	/**
	 * Deletes the sums of a connection.
	 *
	 * @param string $id Connection id.
	 */
	public static function forget( string $id ): void {
		$data = (array) get_option( self::OPTION, array() );
		if ( isset( $data[ $id ] ) ) {
			unset( $data[ $id ] );
			update_option( self::OPTION, $data, false );
		}
	}
}
