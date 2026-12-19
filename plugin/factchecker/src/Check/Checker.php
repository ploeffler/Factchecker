<?php
/**
 * AI check of one event: the model names the core statements and, for every
 * source, whether it supports, contradicts or does not mention each one, with
 * a verbatim quote. PHP then verifies every quote against the stored text
 * (like verify() in PersonalNewsHost). Failing quotes get one correction
 * round; if they still fail, the event is held back.
 *
 * A source is an array with id, title, text, publisher and secured (bool).
 *
 * @package Factchecker
 */

namespace Factchecker\Check;

use Factchecker\AI\AiException;
use Factchecker\AI\Provider;
use Factchecker\Grouping\Text;

/**
 * Runs and verifies one check.
 */
final class Checker {

	public const MAX_SOURCES      = 8;
	public const MAX_CHARS_SOURCE = 2500;

	public const STANCES = array( 'stuetzt', 'widerspricht', 'erwaehnt_nicht' );
	public const KINDS   = array( 'tatsache', 'meinung', 'prognose', 'zitat' );

	public const SYSTEM = 'Du prüfst Nachrichten quellenübergreifend. Du bekommst mehrere Meldungen verschiedener Quellen zu einem Ereignis, '
		. 'jede mit einer Kennung wie Q1. Nenne 3 bis 8 prüfbare Kernaussagen des Ereignisses (wer, was, wann, wo, Zahlen) in eigenen, '
		. 'neutralen Worten. Gib für jede Aussage die Art an: tatsache, meinung, prognose oder zitat (Äußerung einer Person ohne eigenen '
		. 'Tatsachengehalt). Gib für jede Aussage und jede Quelle an, ob die Quelle sie stützt, ihr widerspricht oder sie nicht erwähnt '
		. '(stuetzt, widerspricht, erwaehnt_nicht). Bei stuetzt und widerspricht muss "zitat" eine wörtliche, zusammenhängende Stelle aus '
		. 'genau dieser Quelle sein, Zeichen für Zeichen kopiert, höchstens ein Satz. Erfinde nichts und ergänze kein Wissen von außen. '
		. 'Fasse das Ereignis zusätzlich in höchstens zwei sachlichen Sätzen zusammen. Antworte nur als JSON nach dem Schema.';

	/**
	 * JSON schema of the answer.
	 *
	 * @return array<string,mixed>
	 */
	public static function schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'zusammenfassung', 'aussagen' ),
			'properties'           => array(
				'zusammenfassung' => array( 'type' => 'string' ),
				'aussagen'        => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'aussage', 'art', 'belege' ),
						'properties'           => array(
							'aussage' => array( 'type' => 'string' ),
							'art'     => array(
								'type' => 'string',
								'enum' => self::KINDS,
							),
							'belege'  => array(
								'type'  => 'array',
								'items' => array(
									'type'                 => 'object',
									'additionalProperties' => false,
									'required'             => array( 'quelle', 'haltung', 'zitat' ),
									'properties'           => array(
										'quelle'  => array( 'type' => 'string' ),
										'haltung' => array(
											'type' => 'string',
											'enum' => self::STANCES,
										),
										'zitat'   => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * The user message listing the sources as Q1, Q2 …
	 *
	 * @param array<int,array<string,mixed>> $sources Sources.
	 */
	public static function prompt( array $sources ): string {
		$parts = array();
		foreach ( array_values( $sources ) as $index => $source ) {
			$text    = mb_substr( Text::prose( (string) ( $source['text'] ?? '' ) ), 0, self::MAX_CHARS_SOURCE );
			$parts[] = 'Q' . ( $index + 1 ) . ' (' . $source['publisher'] . ")\nÜberschrift: " . Text::prose( (string) $source['title'] ) . "\nText: " . $text;
		}
		return implode( "\n\n", $parts );
	}

	/**
	 * Normalizes text for the verbatim comparison: prose, folded case,
	 * typographic quotes and dashes, single spaces.
	 *
	 * @param string $text Text.
	 */
	public static function normalize( string $text ): string {
		$text = str_replace( array( '„', '“', '”', '‚', '‘', '’', '«', '»', '–', '—', "\u{00A0}" ), array( '"', '"', '"', "'", "'", "'", '"', '"', '-', '-', ' ' ), Text::prose( $text ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', Text::fold( $text ) ), " .\"'" );
	}

	/**
	 * Whether a quote occurs verbatim in the source's headline or text.
	 *
	 * @param string              $quote  Quote.
	 * @param array<string,mixed> $source Source.
	 */
	public static function quote_found( string $quote, array $source ): bool {
		$needle = self::normalize( $quote );
		if ( mb_strlen( $needle ) < 8 ) {
			return false;
		}
		$haystack = self::normalize( $source['title'] . ' ' . ( $source['text'] ?? '' ) );
		return str_contains( $haystack, $needle );
	}

	/**
	 * Parses and verifies a model answer.
	 *
	 * @param array<string,mixed>            $answer  Model answer.
	 * @param array<int,array<string,mixed>> $sources Sources in prompt order.
	 * @return array{summary:string,claims:array<int,array<string,mixed>>,failed:array<int,array<string,string>>}
	 */
	public static function verify( array $answer, array $sources ): array {
		$sources = array_values( $sources );
		$claims  = array();
		$failed  = array();
		foreach ( (array) ( $answer['aussagen'] ?? array() ) as $raw ) {
			$text = trim( (string) ( $raw['aussage'] ?? '' ) );
			if ( '' === $text ) {
				continue;
			}
			$kind     = in_array( $raw['art'] ?? '', self::KINDS, true ) ? $raw['art'] : 'tatsache';
			$evidence = array();
			foreach ( (array) ( $raw['belege'] ?? array() ) as $item ) {
				$index  = (int) preg_replace( '/\D/', '', (string) ( $item['quelle'] ?? '' ) ) - 1;
				$stance = (string) ( $item['haltung'] ?? '' );
				if ( ! isset( $sources[ $index ] ) || ! in_array( $stance, self::STANCES, true ) || 'erwaehnt_nicht' === $stance ) {
					continue;
				}
				$quote = trim( (string) ( $item['zitat'] ?? '' ) );
				if ( ! self::quote_found( $quote, $sources[ $index ] ) ) {
					$failed[] = array(
						'quelle' => 'Q' . ( $index + 1 ),
						'zitat'  => $quote,
					);
					continue;
				}
				$evidence[ $index ] = array(
					'source_id' => $sources[ $index ]['id'],
					'stance'    => $stance,
					'quote'     => $quote,
				);
			}
			$claims[] = array(
				'text'     => $text,
				'kind'     => $kind,
				'evidence' => array_values( $evidence ),
			);
		}
		return array(
			'summary' => trim( (string) ( $answer['zusammenfassung'] ?? '' ) ),
			'claims'  => array_slice( $claims, 0, 8 ),
			'failed'  => $failed,
		);
	}

	/**
	 * Checks one event.
	 *
	 * @param Provider                       $provider Language model.
	 * @param array<int,array<string,mixed>> $sources  Sources (articles with publisher and secured).
	 * @return array<string,mixed> status (checked, held, error), summary, claims with rating, conflicts, coverage data.
	 */
	public static function check( Provider $provider, array $sources ): array {
		$sources   = array_slice( array_values( $sources ), 0, self::MAX_SOURCES );
		$conflicts = array_merge( Conflicts::numeric( $sources ), Conflicts::wording( $sources ) );
		$clusters  = Conflicts::independence( $sources );
		$schema    = self::schema();
		$prompt    = self::prompt( $sources );
		$rounds    = 0;
		try {
			$answer = $provider->complete( self::SYSTEM, $prompt, $schema );
			++$rounds;
			$result = self::verify( $answer, $sources );
			if ( $result['failed'] ) {
				$fix    = "\n\nDiese Zitate stehen nicht wörtlich in der angegebenen Quelle:\n"
					. implode( "\n", array_map( static fn( array $f ): string => $f['quelle'] . ': ' . $f['zitat'], $result['failed'] ) )
					. "\n\nBeantworte die Aufgabe erneut. Kopiere Zitate Zeichen für Zeichen aus der jeweiligen Quelle oder setze erwaehnt_nicht.";
				$answer = $provider->complete( self::SYSTEM, $prompt . $fix, $schema );
				++$rounds;
				$result = self::verify( $answer, $sources );
			}
		} catch ( AiException $e ) {
			return array(
				'status' => 'error',
				'error'  => $e->getMessage(),
				'rounds' => $rounds,
			);
		}
		$base = array(
			'summary'   => $result['summary'],
			'conflicts' => $conflicts,
			'clusters'  => $clusters,
			'rounds'    => $rounds,
			'failed'    => $result['failed'],
		);
		if ( $result['failed'] || ! $result['claims'] ) {
			return $base + array(
				'status' => 'held',
				'claims' => $result['claims'],
				'rating' => 'held',
			);
		}
		$secured = array();
		foreach ( $sources as $source ) {
			$secured[ $source['id'] ] = ! empty( $source['secured'] );
		}
		$claims = array_map( static fn( array $c ): array => $c + Rating::claim( $c, $clusters, $secured ), $result['claims'] );
		return $base + array(
			'status' => 'checked',
			'claims' => $claims,
			'rating' => Rating::event( $claims, (bool) $conflicts ),
		);
	}
}
