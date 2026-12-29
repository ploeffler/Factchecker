<?php
/**
 * Second look after grouping: compares whole events with each other.
 *
 * Grouping needs every report to match every other one, so one pair of very
 * different headlines splits a story into two events. Here the language model
 * sees several reports of both events at once.
 *
 * @package Factchecker
 */

namespace Factchecker\Grouping;

use Factchecker\AI\AiException;
use Factchecker\AI\Provider;
use Factchecker\Lang\Profile;

/**
 * Merges events the model calls the same one. An event that already has a post
 * is never merged with another posted one, so no published post is orphaned.
 */
final class EventMerger {

	public const MAX_PER_RUN   = 10;
	public const TIME_BUDGET_S = 60;

	/** Reports of each event shown to the model. */
	private const REPORTS = 3;

	/**
	 * Undecided event pairs worth asking about, newest first: two reports of
	 * them, or their headlines in the target language, are close enough to be a
	 * borderline or headline match, and the places of both events do not
	 * contradict each other. Headlines connect events whose reports share no
	 * words because they are in different languages (Kuba, Cuba, Куба).
	 *
	 * @param array<int,array<int,array<string,mixed>>> $groups  Events.
	 * @param array<string,mixed>                       $decided Existing decisions by key.
	 * @param int[]                                     $posted  Ids of events that have a post.
	 * @param int                                       $now     Current time.
	 * @param bool                                      $cross   Include pairs in different languages.
	 * @param int                                       $max_age Only events with a report younger than this, in seconds.
	 * @param array<int,array<string,string>>           $heads   Headline, summary and language by event id.
	 * @return array<int,array{0:array<int,array<string,mixed>>,1:array<int,array<string,mixed>>}>
	 */
	public static function candidates( array $groups, array $decided, array $posted, int $now, bool $cross = true, int $max_age = DAY_IN_SECONDS, array $heads = array() ): array {
		$matcher = new EventMatcher( array(), $cross );
		$recent  = array_values(
			array_filter(
				$groups,
				static fn( array $g ): bool => $now - $max_age < max( array_map( array( EventMatcher::class, 'age' ), $g ) )
			)
		);
		$found   = array();
		$count   = count( $recent );
		// With headlines, events can match without any report matching.
		$possible = $heads ? null : self::possible_events( $matcher, $recent );
		for ( $i = 0; $i < $count; $i++ ) {
			foreach ( $possible[ $i ] ?? ( null === $possible && $i + 1 < $count ? range( $i + 1, $count - 1 ) : array() ) as $j ) {
				$a = $recent[ $i ];
				$b = $recent[ $j ];
				if ( array_key_exists( self::key( $a, $b ), $decided )
					|| count( self::posted_in( array_merge( $a, $b ), $posted ) ) > 1
					|| ! self::linked( $matcher, $a, $b, self::head( $a, $posted, $heads ), self::head( $b, $posted, $heads ) )
					|| ! self::places_fit( $matcher, $a, $b ) ) {
					continue;
				}
				$found[] = array( max( array_map( array( EventMatcher::class, 'age' ), array_merge( $a, $b ) ) ), $a, $b );
			}
		}
		usort( $found, static fn( array $x, array $y ): int => $y[0] <=> $x[0] );
		return array_map( static fn( array $f ): array => array( $f[1], $f[2] ), $found );
	}

	/**
	 * For every event, the later events with a report that can match one of its reports.
	 *
	 * @param EventMatcher                              $matcher Rules.
	 * @param array<int,array<int,array<string,mixed>>> $groups  Events, numbered from 0.
	 * @return array<int,int[]> Number => higher numbers, ascending.
	 */
	private static function possible_events( EventMatcher $matcher, array $groups ): array {
		$reports = array();
		$event   = array();
		foreach ( $groups as $number => $group ) {
			foreach ( $group as $report ) {
				$reports[] = $report;
				$event[]   = $number;
			}
		}
		$events = array();
		foreach ( $matcher->possible_pairs( $reports ) as $i => $later ) {
			foreach ( $later as $j ) {
				if ( $event[ $i ] !== $event[ $j ] ) {
					$events[ min( $event[ $i ], $event[ $j ] ) ][ max( $event[ $i ], $event[ $j ] ) ] = true;
				}
			}
		}
		return array_map(
			static function ( array $later ): array {
				ksort( $later );
				return array_keys( $later );
			},
			$events
		);
	}

	/**
	 * Undecided event pairs that only their headlines connect, newest first.
	 * For the second look of a run: the reports themselves were compared before,
	 * so comparing them again for every pair would double the work of the step.
	 * Headlines are all in the target language, and a match needs two shared
	 * words, so only events that share two words are looked at.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $groups  Events.
	 * @param array<string,mixed>                       $decided Existing decisions by key.
	 * @param int[]                                     $posted  Ids of events that have a post.
	 * @param int                                       $now     Current time.
	 * @param bool                                      $cross   Include pairs in different languages.
	 * @param array<int,array<string,string>>           $heads   Headline, summary and language by event id.
	 * @param int                                       $max_age Only events with a report younger than this, in seconds.
	 * @return array<int,array{0:array<int,array<string,mixed>>,1:array<int,array<string,mixed>>}>
	 */
	public static function headline_candidates( array $groups, array $decided, array $posted, int $now, bool $cross, array $heads, int $max_age = DAY_IN_SECONDS ): array {
		$matcher = new EventMatcher( array(), $cross );
		$items   = array();
		$index   = array();
		$found   = array();
		foreach ( $groups as $group ) {
			$ages = array_map( array( EventMatcher::class, 'age' ), $group );
			$head = $now - $max_age < max( $ages ) ? self::head( $group, $posted, $heads ) : null;
			if ( ! $head ) {
				continue;
			}
			// Compared by headline only: the summaries name further places of the background.
			$head   = array( 'text' => '' ) + $head;
			$shared = array();
			foreach ( array_keys( Stemmer::stems( (string) $head['title'], (string) $head['language'] ) ) as $stem ) {
				foreach ( $index[ $stem ] ?? array() as $other ) {
					$shared[ $other ] = ( $shared[ $other ] ?? 0 ) + 1;
				}
				$index[ $stem ][] = count( $items );
			}
			foreach ( $shared as $other => $count ) {
				list( $a, $x, $x_ages ) = $items[ $other ];
				if ( $count < 2
					|| array_key_exists( self::key( $a, $group ), $decided )
					|| count( self::posted_in( array_merge( $a, $group ), $posted ) ) > 1
					|| ! ( $matcher->borderline( $x, $head ) || $matcher->title_match( $x, $head ) )
					|| ! $matcher->places_compatible( $x, $head )
					|| ! self::near( $x_ages, $ages )
					|| ! self::places_fit( $matcher, $a, $group ) ) {
					continue;
				}
				$found[] = array( max( max( $x_ages ), max( $ages ) ), $a, $group );
			}
			$items[] = array( $group, $head, $ages );
		}
		usort( $found, static fn( array $x, array $y ): int => $y[0] <=> $x[0] );
		return array_map( static fn( array $f ): array => array( $f[1], $f[2] ), $found );
	}

	/**
	 * Whether any two reports of two events are close enough in time.
	 *
	 * @param int[] $first  Report times.
	 * @param int[] $second Report times.
	 */
	private static function near( array $first, array $second ): bool {
		foreach ( $first as $a ) {
			foreach ( $second as $b ) {
				if ( abs( $a - $b ) <= EventMatcher::PAIR_MAX_HOURS_APART * HOUR_IN_SECONDS ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Asks about each pair in both orders; only a consistent "yes" counts.
	 *
	 * @param Provider                  $provider Language model.
	 * @param array<int,array{0:array,1:array}> $pairs Candidates.
	 * @param array<int,array<string,string>>   $heads Headline, summary and language by event id.
	 * @return array{decisions:array<string,bool>,error:string}
	 */
	public static function judge( Provider $provider, array $pairs, array $heads = array(), int $budget = self::TIME_BUDGET_S, ?callable $each = null ): array {
		$start     = microtime( true );
		$decisions = array();
		$error     = '';
		foreach ( array_slice( $pairs, 0, self::MAX_PER_RUN ) as $number => [ $a, $b ] ) {
			if ( microtime( true ) - $start > $budget ) {
				break;
			}
			try {
				// The headline of the event goes first, in the same language on both sides.
				$x      = array_merge( array_filter( array( self::head( $a, array(), $heads ) ) ), $a );
				$y      = array_merge( array_filter( array( self::head( $b, array(), $heads ) ) ), $b );
				$first  = self::ask( $provider, $x, $y );
				$second = self::ask( $provider, $y, $x );
			} catch ( AiException $e ) {
				$error = $e->getMessage();
				break;
			}
			if ( null !== $first && null !== $second ) {
				$key               = self::key( $a, $b );
				$decisions[ $key ] = $first && $second;
				if ( $each ) {
					$each( array( $key => $decisions[ $key ] ), $number + 1 );
				}
			}
		}
		return array(
			'decisions' => $decisions,
			'error'     => $error,
		);
	}

	/**
	 * Joins the events with a "yes". A stored "no" between any two parts, or a
	 * second post, keeps them apart.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $groups    Events.
	 * @param array<string,mixed>                       $decisions By key.
	 * @param int[]                                     $posted    Ids of events that have a post.
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	public static function merge( array $groups, array $decisions, array $posted ): array {
		$merged   = array();
		$partners = self::partners( $decisions );
		$places   = array(); // Oldest report id of a joined part => number of the merged event.
		foreach ( self::join_repaired( $groups, $decisions ) as $group ) {
			$oldest = min( array_column( $group, 'id' ) );
			// Only an event the model said "yes" about can be joined; comparing all of them took too long.
			$near = array();
			foreach ( $partners[ $oldest ] ?? array() as $partner ) {
				if ( isset( $places[ $partner ] ) ) {
					$near[ $places[ $partner ] ] = true;
				}
			}
			ksort( $near );
			foreach ( array_keys( $near ) as $index ) {
				$parts   = $merged[ $index ];
				$answers = array_map( static fn( array $part ) => $decisions[ self::key( $part, $group ) ] ?? null, $parts );
				if ( in_array( true, $answers, true ) && ! in_array( false, $answers, true )
					&& count( self::posted_in( array_merge( $group, ...$parts ), $posted ) ) <= 1 ) {
					$merged[ $index ][] = $group;
					$places[ $oldest ]  = $index;
					continue 2;
				}
			}
			$places[ $oldest ] = count( $merged );
			$merged[]          = array( $group );
		}
		return array_map( static fn( array $parts ): array => array_merge( ...$parts ), $merged );
	}

	/**
	 * Oldest report ids the model joined, from the "yes" decisions on events.
	 *
	 * @param array<string,mixed> $decisions By key, see key().
	 * @return array<string,string[]>
	 */
	private static function partners( array $decisions ): array {
		$partners = array();
		foreach ( $decisions as $key => $same ) {
			$ids = true === $same && str_starts_with( (string) $key, 'g:' ) ? explode( '|', substr( (string) $key, 2 ) ) : array();
			if ( 2 === count( $ids ) ) {
				$partners[ $ids[0] ][] = $ids[1];
				$partners[ $ids[1] ][] = $ids[0];
			}
		}
		return $partners;
	}

	/**
	 * Keeps together what the repair tool joined (decision "j:<event id>"):
	 * the rules alone would split these reports again.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $groups    Events.
	 * @param array<string,mixed>                       $decisions By key.
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	private static function join_repaired( array $groups, array $decisions ): array {
		$out   = array();
		$first = array();
		foreach ( $groups as $group ) {
			$target = null;
			$ids    = array();
			foreach ( $group as $report ) {
				$id = (int) ( $report['event_id'] ?? 0 );
				if ( $id && ! empty( $decisions[ 'j:' . $id ] ) ) {
					$ids[ $id ] = true;
					$target     = $target ?? ( $first[ $id ] ?? null );
				}
			}
			if ( null === $target ) {
				$target = count( $out );
				$out[]  = $group;
			} else {
				$out[ $target ] = array_merge( $out[ $target ], $group );
			}
			foreach ( array_keys( $ids ) as $id ) {
				$first[ $id ] = $first[ $id ] ?? $target;
			}
		}
		return $out;
	}

	/**
	 * Event id a group keeps: the one with a post, else the smallest, else 0.
	 *
	 * @param array<int,array<string,mixed>> $group  Reports.
	 * @param int[]                          $posted Ids of events that have a post.
	 */
	public static function event_id( array $group, array $posted ): int {
		$ids = self::posted_in( $group, $posted );
		$ids = $ids ? $ids : array_filter( array_map( static fn( array $a ): int => (int) ( $a['event_id'] ?? 0 ), $group ) );
		return $ids ? min( $ids ) : 0;
	}

	/**
	 * Decision key of two events, by the oldest report id of each.
	 *
	 * @param array<int,array<string,mixed>> $first  Reports.
	 * @param array<int,array<string,mixed>> $second Reports.
	 */
	public static function key( array $first, array $second ): string {
		$ids = array( min( array_column( $first, 'id' ) ), min( array_column( $second, 'id' ) ) );
		sort( $ids );
		return 'g:' . implode( '|', $ids );
	}

	/**
	 * Posted event ids among the reports.
	 *
	 * @param array<int,array<string,mixed>> $reports Reports.
	 * @param int[]                          $posted  Ids of events that have a post.
	 * @return int[]
	 */
	private static function posted_in( array $reports, array $posted ): array {
		return array_values( array_unique( array_intersect( array_map( static fn( array $a ): int => (int) ( $a['event_id'] ?? 0 ), $reports ), $posted ) ) );
	}

	/**
	 * The headline of a group's event as if it were a report, or null.
	 *
	 * @param array<int,array<string,mixed>>  $group  Reports.
	 * @param int[]                           $posted Ids of events that have a post.
	 * @param array<int,array<string,string>> $heads  Headline, summary and language by event id.
	 * @return array<string,mixed>|null
	 */
	private static function head( array $group, array $posted, array $heads ): ?array {
		if ( ! $heads ) {
			return null; // Called for every pair of events: without headlines there is nothing to work out.
		}
		$id = self::event_id( $group, $posted );
		if ( '' === trim( (string) ( $heads[ $id ]['title'] ?? '' ) ) ) {
			return null;
		}
		return array(
			'id'       => 'event-' . $id,
			'title'    => $heads[ $id ]['title'],
			'text'     => (string) ( $heads[ $id ]['summary'] ?? '' ),
			'language' => (string) ( $heads[ $id ]['language'] ?? '' ),
		);
	}

	/**
	 * Whether any two reports of the events are close to each other, or their
	 * headlines are and the events happened at about the same time.
	 *
	 * @param EventMatcher                   $matcher Rules.
	 * @param array<int,array<string,mixed>> $first   Reports.
	 * @param array<int,array<string,mixed>> $second  Reports.
	 * @param array<string,mixed>|null       $head_a  Headline of the first event.
	 * @param array<string,mixed>|null       $head_b  Headline of the second event.
	 */
	private static function linked( EventMatcher $matcher, array $first, array $second, ?array $head_a = null, ?array $head_b = null ): bool {
		$heads = false;
		if ( $head_a && $head_b ) {
			// Compared by headline only: the summaries name further places of the background.
			$x     = array( 'text' => '' ) + $head_a;
			$y     = array( 'text' => '' ) + $head_b;
			$heads = ( $matcher->borderline( $x, $y ) || $matcher->title_match( $x, $y ) ) && $matcher->places_compatible( $x, $y );
		}
		foreach ( $first as $a ) {
			foreach ( $second as $b ) {
				$near = abs( EventMatcher::age( $a ) - EventMatcher::age( $b ) ) <= EventMatcher::PAIR_MAX_HOURS_APART * HOUR_IN_SECONDS;
				if ( $near && ( $heads || ( ( $matcher->borderline( $a, $b ) || $matcher->title_match( $a, $b ) ) && $matcher->places_compatible( $a, $b ) ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether the places of both events, per language, do not contradict each other.
	 *
	 * @param EventMatcher                   $matcher Rules.
	 * @param array<int,array<string,mixed>> $first   Reports.
	 * @param array<int,array<string,mixed>> $second  Reports.
	 */
	private static function places_fit( EventMatcher $matcher, array $first, array $second ): bool {
		$places = static function ( array $reports ) use ( $matcher ): array {
			$result = array();
			foreach ( $reports as $report ) {
				$lang            = Profile::code( (string) ( $report['language'] ?? '' ) );
				$result[ $lang ] = ( $result[ $lang ] ?? array() ) + $matcher->article_places( $report );
			}
			return $result;
		};
		$other  = $places( $second );
		foreach ( $places( $first ) as $lang => $set ) {
			if ( isset( $other[ $lang ] ) && ! EventMatcher::places_fit( $set, $other[ $lang ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One question to the model; null when the answer has no usable verdict.
	 *
	 * @param Provider                       $provider Language model.
	 * @param array<int,array<string,mixed>> $first    Reports shown first.
	 * @param array<int,array<string,mixed>> $second   Reports shown second.
	 * @throws AiException When the model cannot be reached.
	 */
	private static function ask( Provider $provider, array $first, array $second ): ?bool {
		$list   = static fn( array $g ): string => '- ' . implode( "\n- ", array_map( array( PairJudge::class, 'brief' ), array_slice( $g, 0, self::REPORTS ) ) );
		$user   = "Each group holds reports about one story.\n\nGroup A:\n" . $list( $first ) . "\n\nGroup B:\n" . $list( $second ) . "\n\nDo both groups cover the same specific event?";
		$answer = $provider->complete( PairJudge::SYSTEM, $user, PairJudge::SCHEMA );
		return PairJudge::verdict( $answer );
	}
}
