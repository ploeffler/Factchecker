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
use Factchecker\Fetch\Tier;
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
		. 'genau dieser Quelle sein, Zeichen für Zeichen kopiert, höchstens ein Satz. Erfinde nichts und ergänze kein Wissen von außen. Bei Quellen, die als „nur Anreißer“ oder „nur Metadaten“ gekennzeichnet sind, '
		. 'darfst du nur stützen, was dort wörtlich steht; fehlt etwas, ist es nicht widerlegt, sondern erwaehnt_nicht. '
		. 'Fasse das Ereignis zusätzlich in höchstens zwei sachlichen Sätzen zusammen. Ordne es genau einem der vorgegebenen Ressorts zu '
		. 'und nenne bis zu acht Schlagwörter (Personen, Orte, Organisationen) so, wie sie in den Meldungen stehen. '
		. 'Antworte nur als JSON nach dem Schema.';

	/**
	 * JSON schema of the answer.
	 *
	 * @param string[] $ressorts Allowed ressorts; empty for none.
	 * @param bool     $body     Whether the answer also holds the full text.
	 * @return array<string,mixed>
	 */
	public static function schema( array $ressorts = array(), bool $body = false ): array {
		$extra = array();
		if ( $body ) {
			$extra['fliesstext'] = array( 'type' => 'string' );
		}
		$required = array( 'zusammenfassung', 'aussagen' );
		if ( $body ) {
			$required[] = 'fliesstext';
		}
		if ( $ressorts ) {
			$extra['ressort']       = array(
				'type' => 'string',
				'enum' => array_values( $ressorts ),
			);
			$extra['schlagwoerter'] = array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			);
			$required[]             = 'ressort';
			$required[]             = 'schlagwoerter';
		}
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => $required,
			'properties'           => $extra + array(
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
			$limited = array(
				Tier::TEASER => ' – nur Anreißer verfügbar, kein Volltext',
				Tier::META   => ' – nur Metadaten verfügbar, kein Text',
			)[ $source['tier'] ?? '' ] ?? '';
			$parts[] = 'Q' . ( $index + 1 ) . ' (' . $source['publisher'] . $limited . ")\nÜberschrift: " . Text::prose( (string) $source['title'] ) . "\nText: " . $text;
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
	 * @param string[]                       $ressorts Allowed ressorts.
	 * @return array{summary:string,body:string,claims:array<int,array<string,mixed>>,failed:array<int,array<string,string>>,ressort:string,tags:string[]}
	 */
	public static function verify( array $answer, array $sources, array $ressorts = array() ): array {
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
		$ressort = (string) ( $answer['ressort'] ?? '' );
		$tags    = array();
		foreach ( (array) ( $answer['schlagwoerter'] ?? array() ) as $tag ) {
			$tag = trim( Text::prose( (string) $tag ) );
			if ( '' !== $tag && mb_strlen( $tag ) <= 60 ) {
				$tags[ Text::fold( $tag ) ] = $tags[ Text::fold( $tag ) ] ?? $tag;
			}
		}
		return array(
			'summary' => trim( (string) ( $answer['zusammenfassung'] ?? '' ) ),
			'body'    => Length::clean_body( (string) ( $answer['fliesstext'] ?? '' ), count( $sources ) ),
			'claims'  => array_slice( $claims, 0, 8 ),
			'failed'  => $failed,
			'ressort' => in_array( $ressort, $ressorts, true ) ? $ressort : '',
			'tags'    => array_slice( array_values( $tags ), 0, 8 ),
		);
	}

	/**
	 * Checks one event.
	 *
	 * @param Provider                       $provider Language model.
	 * @param array<int,array<string,mixed>> $sources  Sources (articles with publisher and secured).
	 * @param string[]                       $ressorts Ressorts the model may choose from.
	 * @param string                         $level    Length level (see Length).
	 * @return array<string,mixed> status (checked, held, error), summary, claims with rating, conflicts, ressort, tags.
	 */
	public static function check( Provider $provider, array $sources, array $ressorts = array(), string $level = 'short' ): array {
		$sources   = array_slice( array_values( $sources ), 0, self::MAX_SOURCES );
		$conflicts = array_merge( Conflicts::numeric( $sources ), Conflicts::wording( $sources ) );
		$clusters  = Conflicts::independence( $sources );
		$schema    = self::schema( $ressorts, Length::target( $level ) > 0 );
		$system    = self::SYSTEM . Length::instruction( $level );
		$prompt    = self::prompt( $sources ) . ( $ressorts ? "\n\nRessorts: " . implode( ', ', $ressorts ) : '' );
		$rounds    = 0;
		try {
			$answer = $provider->complete( $system, $prompt, $schema );
			++$rounds;
			$result = self::verify( $answer, $sources, $ressorts );
			if ( $result['failed'] ) {
				$fix    = "\n\nDiese Zitate stehen nicht wörtlich in der angegebenen Quelle:\n"
					. implode( "\n", array_map( static fn( array $f ): string => $f['quelle'] . ': ' . $f['zitat'], $result['failed'] ) )
					. "\n\nBeantworte die Aufgabe erneut. Kopiere Zitate Zeichen für Zeichen aus der jeweiligen Quelle oder setze erwaehnt_nicht.";
				$answer = $provider->complete( $system, $prompt . $fix, $schema );
				++$rounds;
				$result = self::verify( $answer, $sources, $ressorts );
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
			'body'      => $result['body'],
			'conflicts' => $conflicts,
			'clusters'  => $clusters,
			'rounds'    => $rounds,
			'failed'    => $result['failed'],
			'ressort'   => $result['ressort'],
			'tags'      => $result['tags'],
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
