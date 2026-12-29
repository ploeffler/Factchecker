<?php
/**
 * Asks the configured language model about borderline article pairs, ported
 * from PersonalNewsHost (scripts/llm_pair_judge.py, GPL-3.0).
 *
 * @package Factchecker
 */

namespace Factchecker\Grouping;

use Factchecker\AI\AiException;
use Factchecker\AI\Provider;

/**
 * Decides borderline pairs: asked in both orders, only a consistent "yes" counts.
 */
final class PairJudge {

	public const MAX_PAIRS     = 40;
	public const TIME_BUDGET_S = 150;

	public const SYSTEM = 'You are a news editor. Decide whether two reports cover the same news about the same specific incident. '
		. 'Answer yes only if both report essentially the same thing (for example both the resignation, both the same accident, both the same decision). '
		. 'Answer no if one report is a consequence, reaction, analysis, background story or another development on the same topic - for example a '
		. 'resignation and a later summons before a committee, a resignation and the proposal of a successor, an incident and a later commemoration, an '
		. 'event and a comment on it. When in doubt, no. '
		. 'The reports may be written in different languages; compare what they say, not the wording. '
		. 'Answer as a JSON object with the field "same": true for yes, false for no.';

	public const SCHEMA = array(
		'type'                 => 'object',
		'properties'           => array( 'same' => array( 'type' => 'boolean' ) ),
		'required'             => array( 'same' ),
		'additionalProperties' => false,
	);

	/**
	 * Borderline pairs of different publishers from the last 24 hours that have
	 * no decision yet, newest first.
	 *
	 * @param array<int,array<string,mixed>> $articles Articles with publisher.
	 * @param array<string,mixed>            $decided  Existing decisions by pair key.
	 * @param int                            $now      Current time.
	 * @param bool                           $cross    Include pairs in different languages.
	 * @return array<int,array{0:array<string,mixed>,1:array<string,mixed>}>
	 */
	public static function pending_pairs( array $articles, array $decided, int $now, bool $cross = true ): array {
		$matcher  = new EventMatcher( array(), $cross );
		$recent   = array_values(
			array_filter(
				$articles,
				static fn( array $a ): bool => ! empty( $a['id'] ) && ! empty( $a['title'] )
					&& $now - DAY_IN_SECONDS < EventMatcher::age( $a ) && EventMatcher::age( $a ) <= $now
			)
		);
		$pairs    = array();
		$count    = count( $recent );
		$possible = $matcher->possible_pairs( $recent );
		for ( $i = 0; $i < $count; $i++ ) {
			foreach ( $possible[ $i ] ?? array() as $j ) {
				$a = $recent[ $i ];
				$b = $recent[ $j ];
				if ( ( $a['publisher'] ?? '' ) === ( $b['publisher'] ?? '' ) || array_key_exists( EventMatcher::pair_key( $a, $b ), $decided ) ) {
					continue;
				}
				if ( $matcher->borderline( $a, $b ) && $matcher->places_compatible( $a, $b ) ) {
					$pairs[] = array( max( EventMatcher::age( $a ), EventMatcher::age( $b ) ), $a, $b );
				}
			}
		}
		usort( $pairs, static fn( array $x, array $y ): int => $y[0] <=> $x[0] );
		return array_map( static fn( array $p ): array => array( $p[1], $p[2] ), $pairs );
	}

	/**
	 * Headline plus the first two usable sentences.
	 *
	 * @param array<string,mixed> $article Article.
	 */
	public static function brief( array $article ): string {
		$units = array_slice( Text::evidence_units( (string) $article['title'], (string) ( $article['text'] ?? '' ), (string) ( $article['language'] ?? 'de' ) ), 0, 2 );
		$lang  = (string) ( $article['language'] ?? '' );
		return trim( ( '' !== $lang ? '[' . $lang . '] ' : '' ) . $article['title'] . ' – ' . implode( ' ', $units ), ' –' );
	}

	/**
	 * One question to the model; null when the answer has no usable verdict.
	 *
	 * @param Provider            $provider Language model.
	 * @param array<string,mixed> $a        Article shown first.
	 * @param array<string,mixed> $b        Article shown second.
	 * @throws AiException When the model cannot be reached.
	 */
	public static function ask( Provider $provider, array $a, array $b ): ?bool {
		$user   = 'Report A: ' . self::brief( $a ) . "\n\nReport B: " . self::brief( $b ) . "\n\nThe same specific event?";
		$answer = $provider->complete( self::SYSTEM, $user, self::SCHEMA );
		return self::verdict( $answer );
	}

	/**
	 * Yes, no or nothing usable in a model answer.
	 *
	 * @param array<string,mixed> $answer Model answer.
	 */
	public static function verdict( array $answer ): ?bool {
		$value = $answer['same'] ?? $answer['gleich'] ?? null;
		if ( is_string( $value ) ) {
			$value = array(
				'ja'    => true,
				'yes'   => true,
				'true'  => true,
				'nein'  => false,
				'no'    => false,
				'false' => false,
			)[ strtolower( trim( $value ) ) ] ?? null;
		}
		return is_bool( $value ) ? $value : null;
	}

	/**
	 * Decides up to $max pairs within the time budget. Stops at the first
	 * unreachable model, so the rules alone apply until the next run.
	 *
	 * @param Provider                                                     $provider Language model.
	 * @param array<int,array{0:array<string,mixed>,1:array<string,mixed>}> $pairs    Pending pairs.
	 * @param int                                                          $max      Most pairs this run.
	 * @param int                                                          $budget   Seconds.
	 * @param callable|null                                                $clock    Returns seconds (tests).
	 * @param callable|null                                                $each     Gets every decision at once, and the pair's number.
	 * @return array{decisions:array<string,bool>,error:string}
	 */
	public static function judge( Provider $provider, array $pairs, int $max = self::MAX_PAIRS, int $budget = self::TIME_BUDGET_S, ?callable $clock = null, ?callable $each = null ): array {
		$clock     = $clock ?? static fn(): float => microtime( true );
		$start     = $clock();
		$decisions = array();
		$error     = '';
		foreach ( array_slice( $pairs, 0, max( 0, $max ) ) as $number => [ $a, $b ] ) {
			if ( $clock() - $start > $budget ) {
				break;
			}
			try {
				$first  = self::ask( $provider, $a, $b );
				$second = self::ask( $provider, $b, $a );
			} catch ( AiException $e ) {
				$error = $e->getMessage();
				break;
			}
			if ( null === $first || null === $second ) {
				continue;
			}
			$key               = EventMatcher::pair_key( $a, $b );
			$decisions[ $key ] = $first && $second;
			if ( $each ) {
				$each( array( $key => $decisions[ $key ] ), $number + 1 );
			}
		}
		return array(
			'decisions' => $decisions,
			'error'     => $error,
		);
	}
}
