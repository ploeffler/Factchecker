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

defined( 'ABSPATH' ) || exit;

/**
 * Turns stored articles into events.
 */
final class Grouper {

	public const CROSS_OPTION = 'factchecker_cross_language';

	/**
	 * Hooks the stage.
	 */
	public static function register(): void {
		add_action( 'factchecker_stage_group', array( self::class, 'run' ) );
	}

	/**
	 * Runs pair judging (if enabled) and grouping.
	 *
	 * @return array<string,mixed> Summary.
	 */
	public static function run(): array {
		$now       = time();
		$window    = max( 6, (int) get_option( 'factchecker_group_window_hours', 48 ) );
		$articles  = Store::recent_articles( $now - $window * HOUR_IN_SECONDS );
		$decisions = Store::decisions();
		$judged    = self::judge( $articles, $decisions, $now );
		$decisions = $judged['decisions'] + $decisions;
		$groups    = ( new EventMatcher( $decisions, (bool) get_option( self::CROSS_OPTION, true ) ) )->grouping( $articles );
		$events    = 0;
		$touched   = array();
		foreach ( $groups as $group ) {
			$touched[] = self::save_group( $group, $now );
			++$events;
		}
		Store::refresh_event_stats( $touched );
		Store::delete_empty_events();
		$summary = array(
			'at'       => $now,
			'articles' => count( $articles ),
			'events'   => $events,
			'judged'   => count( $judged['decisions'] ),
			'error'    => $judged['error'],
		);
		update_option( 'factchecker_last_group_summary', $summary, false );
		return $summary;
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
		$pairs = PairJudge::pending_pairs( $articles, $decisions, $now, (bool) get_option( self::CROSS_OPTION, true ) );
		if ( ! $pairs ) {
			return $none;
		}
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
			min( 600, max( 10, (int) get_option( 'factchecker_pair_budget', PairJudge::TIME_BUDGET_S ) ) )
		);
		Store::save_decisions( $result['decisions'], $provider::id() );
		return $result;
	}

	/**
	 * Stores one group as an event. The group keeps the smallest event id
	 * among its members, so an event and its later post stay the same.
	 *
	 * @param array<int,array<string,mixed>> $group Articles of one event.
	 * @param int                            $now   Current time.
	 * @return int Event id.
	 */
	private static function save_group( array $group, int $now ): int {
		$existing = array_filter( array_map( static fn( array $a ): int => (int) $a['event_id'], $group ) );
		$event_id = $existing ? min( $existing ) : 0;
		$ages     = array_map( array( EventMatcher::class, 'age' ), $group );
		$oldest   = $group[ array_search( min( $ages ), $ages, true ) ];
		$row      = array(
			'headline'        => mb_substr( (string) $oldest['title'], 0, 1000 ),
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
