<?php
/**
 * Site currency and conversion from USD. No live lookup: rates are a built-in
 * table with a date or set by hand with a date.
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Providers bill in USD; limits are shown and entered in the site's currency.
 */
final class Currency {

	public const CODE_OPTION = 'factchecker_currency';
	public const RATE_OPTION = 'factchecker_currency_rates';
	public const TABLE_DATE  = '2026-12-20';

	/**
	 * Built-in approximate rates: units of currency per 1 USD.
	 */
	private const TABLE = array(
		'USD' => 1.0,
		'EUR' => 0.92,
		'GBP' => 0.78,
		'CHF' => 0.88,
		'PLN' => 3.95,
		'HUF' => 365.0,
		'CZK' => 22.5,
		'SEK' => 10.5,
		'DKK' => 6.9,
		'NOK' => 10.8,
		'CAD' => 1.37,
		'AUD' => 1.52,
		'JPY' => 150.0,
	);

	private const SYMBOLS = array(
		'USD' => '$',
		'EUR' => '€',
		'GBP' => '£',
		'CHF' => 'CHF',
		'PLN' => 'zł',
		'HUF' => 'Ft',
		'CZK' => 'Kč',
		'SEK' => 'kr',
		'DKK' => 'kr',
		'NOK' => 'kr',
		'CAD' => 'CA$',
		'AUD' => 'A$',
		'JPY' => '¥',
	);

	private const REGIONS = array(
		'US' => 'USD',
		'GB' => 'GBP',
		'CH' => 'CHF',
		'LI' => 'CHF',
		'PL' => 'PLN',
		'HU' => 'HUF',
		'CZ' => 'CZK',
		'SE' => 'SEK',
		'DK' => 'DKK',
		'NO' => 'NOK',
		'CA' => 'CAD',
		'AU' => 'AUD',
		'JP' => 'JPY',
	);

	/**
	 * Currencies the operator can pick.
	 *
	 * @return string[]
	 */
	public static function supported(): array {
		return array_keys( self::table() );
	}

	/**
	 * Currency code of the site: chosen option, else derived from the locale, else EUR.
	 */
	public static function code(): string {
		$chosen = strtoupper( (string) get_option( self::CODE_OPTION, '' ) );
		if ( '' !== $chosen && isset( self::table()[ $chosen ] ) ) {
			return $chosen;
		}
		return self::from_locale( (string) get_locale() );
	}

	/**
	 * Currency for a locale like "de_CH" (EUR when unknown).
	 *
	 * @param string $locale Locale.
	 */
	public static function from_locale( string $locale ): string {
		$region = strtoupper( substr( strrchr( '_' . $locale, '_' ) ?: '', 1, 2 ) );
		return self::REGIONS[ $region ] ?? 'EUR';
	}

	/**
	 * Units of the currency per 1 USD (hand-set rate first, else the table).
	 *
	 * @param string|null $code Currency; default the site currency.
	 */
	public static function rate( ?string $code = null ): float {
		$code   = strtoupper( $code ?? self::code() );
		$manual = (array) ( ( (array) get_option( self::RATE_OPTION, array() ) )[ $code ] ?? array() );
		if ( (float) ( $manual['rate'] ?? 0 ) > 0 ) {
			return (float) $manual['rate'];
		}
		return (float) ( self::table()[ $code ] ?? 1.0 );
	}

	/**
	 * Date (Y-m-d) of the rate in use: the hand-set date or the table's date.
	 *
	 * @param string|null $code Currency; default the site currency.
	 */
	public static function rate_date( ?string $code = null ): string {
		$code   = strtoupper( $code ?? self::code() );
		$manual = (array) ( ( (array) get_option( self::RATE_OPTION, array() ) )[ $code ] ?? array() );
		if ( (float) ( $manual['rate'] ?? 0 ) > 0 ) {
			return (string) ( $manual['date'] ?? '' );
		}
		return self::TABLE_DATE;
	}

	/**
	 * Sets a rate by hand with today's date.
	 *
	 * @param string $code Currency.
	 * @param float  $rate Units per 1 USD (> 0).
	 */
	public static function set_rate( string $code, float $rate ): void {
		$rates = (array) get_option( self::RATE_OPTION, array() );
		$code  = strtoupper( $code );
		if ( $rate > 0 ) {
			$rates[ $code ] = array(
				'rate' => $rate,
				'date' => gmdate( 'Y-m-d' ),
			);
		} else {
			unset( $rates[ $code ] );
		}
		update_option( self::RATE_OPTION, $rates, false );
	}

	/**
	 * Converts a USD amount to the currency.
	 *
	 * @param float       $usd  Amount in USD.
	 * @param string|null $code Currency; default the site currency.
	 */
	public static function from_usd( float $usd, ?string $code = null ): float {
		return $usd * self::rate( $code );
	}

	/**
	 * Converts an amount in a currency to USD.
	 *
	 * @param float  $amount Amount.
	 * @param string $code   Currency (unused for the maths, kept for clarity).
	 * @param float  $rate   Units per 1 USD.
	 */
	public static function to_usd( float $amount, string $code, float $rate ): float {
		unset( $code );
		return $rate > 0 ? $amount / $rate : 0.0;
	}

	/**
	 * Limit array for a connection from an entered amount, using the current rate.
	 *
	 * @param float       $amount Amount in the currency.
	 * @param string|null $code   Currency; default the site currency.
	 * @return array{amount:float,currency:string,rate:float,date:string}
	 */
	public static function limit( float $amount, ?string $code = null ): array {
		$code = strtoupper( $code ?? self::code() );
		return array(
			'amount'   => $amount,
			'currency' => $code,
			'rate'     => self::rate( $code ),
			'date'     => self::rate_date( $code ),
		);
	}

	/**
	 * Shows a USD amount as "≈ 4,60 €" in the site currency.
	 *
	 * @param float       $usd  Amount in USD.
	 * @param string|null $code Currency; default the site currency.
	 */
	public static function format_usd( float $usd, ?string $code = null ): string {
		$code = strtoupper( $code ?? self::code() );
		return '≈ ' . self::format( self::from_usd( $usd, $code ), $code );
	}

	/**
	 * Formats an amount with the currency symbol, decimal style by site language.
	 *
	 * @param float  $amount Amount.
	 * @param string $code   Currency.
	 */
	public static function format( float $amount, string $code ): string {
		$lang   = strtolower( substr( (string) get_locale(), 0, 2 ) );
		$number = self::number( $amount, $code );
		$symbol = self::SYMBOLS[ $code ] ?? $code;
		return in_array( $lang, array( 'en' ), true ) && in_array( $code, array( 'USD', 'GBP', 'CAD', 'AUD', 'JPY' ), true )
			? $symbol . $number
			: $number . "\u{a0}" . $symbol;
	}

	/**
	 * Formats an amount with the ISO code, e.g. "4,94 USD". Used where the
	 * currency itself is the unit, so a bare "$" cannot be mistaken for another
	 * dollar currency.
	 *
	 * @param float  $amount Amount.
	 * @param string $code   Currency.
	 */
	public static function format_code( float $amount, string $code ): string {
		$code = strtoupper( $code );
		return self::number( $amount, $code ) . "\u{a0}" . $code;
	}

	/**
	 * Number with the decimal style of the site language.
	 *
	 * @param float  $amount Amount.
	 * @param string $code   Currency.
	 */
	private static function number( float $amount, string $code ): string {
		$lang   = strtolower( substr( (string) get_locale(), 0, 2 ) );
		$digits = 'JPY' === $code || 'HUF' === $code ? 0 : 2;
		if ( in_array( $lang, array( 'de', 'es', 'it', 'nl', 'pt', 'tr', 'id' ), true ) ) {
			return number_format( $amount, $digits, ',', '.' );
		}
		if ( in_array( $lang, array( 'fr', 'pl', 'sk', 'hu', 'cs', 'sv', 'nb', 'da', 'ru', 'uk' ), true ) ) {
			return number_format( $amount, $digits, ',', "\u{a0}" );
		}
		return number_format( $amount, $digits, '.', ',' );
	}

	/**
	 * Rate table, filterable.
	 *
	 * @return array<string,float>
	 */
	private static function table(): array {
		/**
		 * Filters the built-in approximate rates (units per 1 USD).
		 *
		 * @param array<string,float> $table Rates.
		 */
		return (array) apply_filters( 'factchecker_currency_rates', self::TABLE );
	}
}
