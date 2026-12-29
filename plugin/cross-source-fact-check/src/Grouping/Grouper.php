<?php
/**
 * Stage "group": asks the model about borderline pairs, groups recent
 * articles into events and keeps event ids stable between runs.
 *
 * @package Factchecker
 */

namespace Factchecker\Grouping;

use Factchecker\AI\AiException;
use Factchecker\AI\Registry;
use Factchecker\Data\Store;
use Factchecker\Run\RunLog;
use Factchecker\Run\Runner;
use Factchecker\Run\Trace;

defined( 'ABSPATH' ) || exit;

/**
 * Turns stored articles into events.
 */
final class Grouper {

	public const CROSS_OPTION = 'factchecker_cross_language';

	/** Translation calls per run (one per new event whose reports are all in another language). */
	public const TRANSLATIONS_PER_RUN = 10;

	/**
	 * Translation calls made in this run.
	 *
	 * @var int
	 */
	private static int $translated = 0;

	/**
	 * Translator of this run (shared, so one failure or limit stops all further calls).
	 *
	 * @var callable|null
	 */
	private static $translator = null;

	/**
	 * When the model questions of this run have to end; null without a limit.
	 *
	 * @var float|null
	 */
	private static ?float $deadline = null;

	/**
	 * Hooks the stage.
	 */
	public static function register(): void {
		add_action( 'factchecker_stage_group', array( self::class, 'run' ) );
	}

	/**
	 * Starts a run with a fresh translation budget.
	 */
	private static function reset_translation(): void {
		self::$translated = 0;
		self::$translator = null;
	}

	/**
	 * Runs pair judging (if enabled) and grouping.
	 *
	 * @return array<string,mixed> Summary.
	 */
	public static function run(): array {
		self::reset_translation();
		$limit = Trace::model_seconds();
		$left  = Runner::seconds_left();
		if ( null !== $left ) {
			$most  = (int) max( 0, min( $left, Runner::WEB_MODEL_SECONDS ) );
			$limit = null === $limit ? $most : min( $limit, $most );
		}
		self::$deadline = null === $limit ? null : microtime( true ) + $limit;
		$now            = time();
		$window         = max( 6, (int) get_option( 'factchecker_group_window_hours', 48 ) );
		$articles       = Store::recent_articles( $now - $window * HOUR_IN_SECONDS );
		Trace::mark( 'loaded ' . count( $articles ) . ' reports' );
		$decisions = Store::decisions();
		$judged    = self::judge( $articles, $decisions, $now );
		$decisions = $judged['decisions'] + $decisions;
		$cross     = (bool) get_option( self::CROSS_OPTION, true );
		Trace::mark( 'pairs judged: ' . count( $judged['decisions'] ) );
		$groups = ( new EventMatcher( $decisions, $cross ) )->grouping( $articles );
		$posted = Store::posted_events( array_column( $articles, 'event_id' ) );
		Trace::mark( 'grouped into ' . count( $groups ) );
		$merge  = self::judge_events( $groups, $decisions, $posted, $now, $cross );
		$count  = count( $groups );
		$groups = EventMerger::merge( $groups, $merge['decisions'] + $decisions, $posted );
		Trace::mark( 'events compared, ' . count( $groups ) . ' left' );
		$events  = 0;
		$touched = array();
		foreach ( $groups as $index => $group ) {
			$id        = self::save_group( $group, $posted, $now );
			$touched[] = $id;
			foreach ( array_keys( $group ) as $key ) {
				$groups[ $index ][ $key ]['event_id'] = $id;
			}
			++$events;
			if ( 0 === $events % 500 ) {
				Trace::mark( 'saved ' . $events . ' events' );
			}
		}
		// Second look: only now does every event have a headline in the target language,
		// which connects reports in different languages. Before the check and the posts.
		$heads = Store::headings( $touched );
		Trace::mark( 'all ' . $events . ' events saved' );
		$again = self::judge_headlines( $groups, $merge['decisions'] + $decisions, $posted, $now, $cross, $heads );
		$yes   = array_keys( array_filter( $again['decisions'] ) );
		if ( $yes ) {
			// Only the events with a "yes" are merged and saved again.
			$joined = array();
			foreach ( $again['pairs'] as list( $a, $b ) ) {
				if ( in_array( EventMerger::key( $a, $b ), $yes, true ) ) {
					$joined[ $a[0]['event_id'] ] = $a;
					$joined[ $b[0]['event_id'] ] = $b;
				}
			}
			foreach ( EventMerger::merge( array_values( $joined ), $again['decisions'] + $merge['decisions'] + $decisions, $posted ) as $group ) {
				if ( count( array_unique( array_column( $group, 'event_id' ) ) ) > 1 ) {
					$touched[] = self::save_group( $group, $posted, $now );
					--$events;
				}
			}
		}
		Trace::mark( 'headlines compared' );
		Store::refresh_event_stats( $touched );
		Store::delete_empty_events();
		// Alerts never form events of their own; they only confirm an existing event.
		Trace::mark( 'event numbers updated' );
		$alerts  = AlertAssign::run( $now, $window );
		$summary = array(
			'at'       => $now,
			'articles' => count( $articles ),
			'events'   => $events,
			'judged'   => count( $judged['decisions'] ) + count( $merge['decisions'] ) + count( $again['decisions'] ),
			'merged'   => $count - $events,
			'alerts'   => $alerts['assigned'],
			'error'    => $judged['error'] ?: ( $merge['error'] ?: $again['error'] ),
		);
		update_option( 'factchecker_last_group_summary', $summary, false );
		RunLog::record( 'group', $summary );
		return $summary;
	}

	/**
	 * Seconds this run may still ask the model, at most the given number.
	 *
	 * @param int $most Budget without a limit.
	 */
	private static function model_budget( int $most ): int {
		return null === self::$deadline ? $most : max( 0, min( $most, (int) ( self::$deadline - microtime( true ) ) ) );
	}

	/**
	 * Saves each answer at once, so a run the server ends does not ask again.
	 *
	 * @param string $model Model id.
	 */
	private static function keep( string $model ): callable {
		return static function ( array $decision, int $number ) use ( $model ): void {
			Store::save_decisions( $decision, $model );
			Trace::mark( Trace::MODEL . 'answered ' . $number );
		};
	}

	/**
	 * Lets the configured model decide pending borderline pairs.
	 *
	 * @param array<int,array<string,mixed>> $articles  Articles.
	 * @param array<string,bool>             $decisions Known decisions.
	 * @param int                            $now       Current time.
	 * @return array{decisions:array<string,bool>,error:string}
	 */
	private static function judge( array $articles, array $decisions, int $now ): array {
		$none = array(
			'decisions' => array(),
			'error'     => '',
		);
		if ( ! get_option( 'factchecker_pair_judge', true ) ) {
			return $none;
		}
		$pairs  = PairJudge::pending_pairs( $articles, $decisions, $now, (bool) get_option( self::CROSS_OPTION, true ) );
		$budget = self::model_budget( min( 600, max( 10, (int) get_option( 'factchecker_pair_budget', PairJudge::TIME_BUDGET_S ) ) ) );
		if ( ! $pairs || ! $budget ) {
			return $none;
		}
		Trace::mark( Trace::MODEL . 'asked about ' . count( $pairs ) . ' pairs' );
		try {
			$provider = \Factchecker\AI\Base::tiered( Registry::make(), 'routine' );
		} catch ( AiException $e ) {
			return array(
				'decisions' => array(),
				'error'     => $e->getMessage(),
			);
		}
		$result = PairJudge::judge(
			$provider,
			$pairs,
			min( 200, max( 0, (int) get_option( 'factchecker_pair_max', PairJudge::MAX_PAIRS ) ) ),
			$budget,
			null,
			self::keep( $provider::id() )
		);
		return $result;
	}

	/**
	 * Lets the model decide whether two whole events are the same one.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $groups    Events of this run.
	 * @param array<string,bool>                        $decisions Known decisions.
	 * @param int[]                                     $posted    Ids of events that have a post.
	 * @param int                                       $now       Current time.
	 * @param bool                                      $cross     Compare reports in different languages.
	 * @return array{decisions:array<string,bool>,error:string}
	 */
	private static function judge_events( array $groups, array $decisions, array $posted, int $now, bool $cross ): array {
		$none = array(
			'decisions' => array(),
			'error'     => '',
		);
		if ( ! get_option( 'factchecker_pair_judge', true ) || 0 === (int) get_option( 'factchecker_pair_max', PairJudge::MAX_PAIRS ) ) {
			return $none;
		}
		$candidates = EventMerger::candidates( $groups, $decisions, $posted, $now, $cross );
		return self::ask_model( $candidates );
	}

	/**
	 * The second look: pairs that only the headlines of the saved events connect.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $groups    Saved events of this run.
	 * @param array<string,bool>                        $decisions Known decisions.
	 * @param int[]                                     $posted    Ids of events that have a post.
	 * @param int                                       $now       Current time.
	 * @param bool                                      $cross     Compare reports in different languages.
	 * @param array<int,array<string,string>>           $heads     Headline, summary and language by event id.
	 * @return array{decisions:array<string,bool>,error:string,pairs:array<int,array>}
	 */
	private static function judge_headlines( array $groups, array $decisions, array $posted, int $now, bool $cross, array $heads ): array {
		$pairs = array();
		if ( get_option( 'factchecker_pair_judge', true ) && 0 !== (int) get_option( 'factchecker_pair_max', PairJudge::MAX_PAIRS ) ) {
			$pairs = EventMerger::headline_candidates( $groups, $decisions, $posted, $now, $cross, $heads );
		}
		return self::ask_model( $pairs, $heads ) + array( 'pairs' => $pairs );
	}

	/**
	 * Asks the model about event pairs and stores the answers.
	 *
	 * @param array<int,array>                $candidates Event pairs.
	 * @param array<int,array<string,string>> $heads      Headline, summary and language by event id.
	 * @return array{decisions:array<string,bool>,error:string}
	 */
	private static function ask_model( array $candidates, array $heads = array() ): array {
		$none   = array(
			'decisions' => array(),
			'error'     => '',
		);
		$budget = self::model_budget( EventMerger::TIME_BUDGET_S );
		if ( ! $candidates || ! $budget ) {
			return $none;
		}
		Trace::mark( Trace::MODEL . 'asked about ' . count( $candidates ) . ' event pairs' );
		try {
			$provider = \Factchecker\AI\Base::tiered( Registry::make(), 'routine' );
		} catch ( AiException $e ) {
			return array(
				'decisions' => array(),
				'error'     => $e->getMessage(),
			);
		}
		$result = EventMerger::judge( $provider, $candidates, $heads, $budget, self::keep( $provider::id() ) );
		return $result;
	}

	/**
	 * Headline of an event in the target language, never in a foreign one.
	 *
	 * A report in the target language comes first (no AI call). Otherwise an earlier
	 * translation stays (so each event is translated once); a new event is translated
	 * with one small call within the limits of the run. When that is not possible the
	 * headline stays empty and the event is not published until the check gave a title.
	 *
	 * @param array<int,array<string,mixed>> $group    Reports of the event.
	 * @param int                            $event_id Event id (0 if new).
	 * @param string                         $oldest   Title of the oldest report.
	 */
	private static function headline( array $group, int $event_id, string $oldest ): string {
		$target = \Factchecker\Lang\Target::code();
		$titles = array();
		foreach ( $group as $article ) {
			if ( \Factchecker\Lang\Profile::code( (string) ( $article['language'] ?? '' ) ) === $target ) {
				$titles[] = $article;
			}
		}
		if ( ! $titles && $event_id ) {
			$event = Store::event( $event_id );
			$kept  = $event ? trim( (string) $event->headline ) : '';
			if ( '' !== $kept && ! \Factchecker\Breaking\Headline::is_foreign( $kept, $group, $target ) ) {
				return $kept;
			}
		}
		self::$translator = self::$translator ?? \Factchecker\Breaking\Headline::translator( $target, self::model_budget( 1 ) > 0 ? self::TRANSLATIONS_PER_RUN : 0, self::$translated );
		$result           = \Factchecker\Breaking\Headline::localized( $group, $target, $oldest, self::$translator );
		return $result['title'];
	}

	/**
	 * Stores one group as an event. The group keeps the event id that has a post,
	 * else the smallest among its members, so an event and its post stay the same.
	 *
	 * @param array<int,array<string,mixed>> $group  Articles of one event.
	 * @param int[]                          $posted Ids of events that have a post.
	 * @param int                            $now    Current time.
	 * @return int Event id.
	 */
	private static function save_group( array $group, array $posted, int $now ): int {
		$event_id = EventMerger::event_id( $group, $posted );
		$ages     = array_map( array( EventMatcher::class, 'age' ), $group );
		$oldest   = $group[ array_search( min( $ages ), $ages, true ) ];
		$row      = array(
			'headline'        => mb_substr( self::headline( $group, $event_id, (string) $oldest['title'] ), 0, 1000 ),
			'first_at'        => min( $ages ),
			'last_at'         => max( $ages ),
			'article_count'   => count( $group ),
			'publisher_count' => count( array_unique( array_column( $group, 'publisher' ) ) ),
			'updated_at'      => $now,
		);
		$event_id = Store::save_event( $event_id, $row );
		$move     = array();
		foreach ( $group as $article ) {
			if ( (int) $article['event_id'] !== $event_id ) {
				$move[] = (int) $article['id'];
			}
		}
		Store::assign( $move, $event_id );
		return $event_id;
	}
}
