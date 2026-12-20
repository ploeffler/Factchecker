<?php
/**
 * Approximate model prices in USD per million tokens, for cost limits.
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

/**
 * Prices change: the list is approximate and can be replaced with the filter
 * "factchecker_model_prices". Unknown models have no price (null).
 */
final class Pricing {

	/**
	 * Model name prefix => [input, output] USD per 1M tokens. Longest prefix wins.
	 */
	private const TABLE = array(
		'claude-opus'     => array( 5.0, 25.0 ),
		'claude-opus-5'   => array( 4.0, 20.0 ),
		'claude-sonnet-5' => array( 2.0, 10.0 ),
		'claude-haiku-5'  => array( 0.1, 0.5 ),
		'claude-fable'    => array( 8.0, 40.0 ),
		'gpt-6-luna'      => array( 0.1, 0.5 ),
		'gpt-6.1-terra'   => array( 1.0, 5.0 ),
		'gpt-6.2-sol'     => array( 2.0, 10.0 ),
		'gpt-6.3-astra'   => array( 8.0, 40.0 ),
		'claude-sonnet'   => array( 3.0, 15.0 ),
		'claude-haiku'    => array( 1.0, 5.0 ),
		'gpt-5-mini'      => array( 0.25, 2.0 ),
		'gpt-5'           => array( 1.25, 10.0 ),
		'gpt-4o-mini'     => array( 0.15, 0.6 ),
		'gpt-4o'          => array( 2.5, 10.0 ),
	);

	/**
	 * Output tokens assumed when estimating a call before it runs.
	 */
	public const ESTIMATE_OUTPUT_TOKENS = 3000;

	/**
	 * Price pair for a model, or null when unknown.
	 *
	 * @param string $model Model name.
	 * @return array{0:float,1:float}|null
	 */
	public static function price( string $model ): ?array {
		/**
		 * Filters the model price list (prefix => [input, output] USD per 1M tokens).
		 *
		 * @param array<string,array{0:float,1:float}> $table Prices.
		 */
		$table = (array) apply_filters( 'factchecker_model_prices', self::TABLE );
		$model = strtolower( $model );
		$best  = null;
		$len   = 0;
		foreach ( $table as $prefix => $pair ) {
			if ( str_starts_with( $model, (string) $prefix ) && strlen( (string) $prefix ) > $len && is_array( $pair ) ) {
				$best = array( (float) $pair[0], (float) $pair[1] );
				$len  = strlen( (string) $prefix );
			}
		}
		return $best;
	}

	/**
	 * Cost of a call in USD, or null when the price is unknown.
	 *
	 * @param string $model         Model.
	 * @param int    $input_tokens  Input tokens.
	 * @param int    $output_tokens Output tokens.
	 */
	public static function cost( string $model, int $input_tokens, int $output_tokens ): ?float {
		$p = self::price( $model );
		return $p ? ( $input_tokens * $p[0] + $output_tokens * $p[1] ) / 1000000 : null;
	}

	/**
	 * Estimated cost before a call from the prompt length (about 3 characters per token).
	 *
	 * @param string $model Model.
	 * @param int    $chars Characters sent.
	 */
	public static function estimate( string $model, int $chars ): ?float {
		return self::cost( $model, (int) ceil( $chars / 3 ), self::ESTIMATE_OUTPUT_TOKENS );
	}
}
