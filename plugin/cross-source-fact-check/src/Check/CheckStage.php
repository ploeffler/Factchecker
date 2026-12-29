<?php
/**
 * Stage "check": picks events whose sources changed since the last check and
 * checks them with the configured model, within per-run and daily limits.
 *
 * @package Factchecker
 */

namespace Factchecker\Check;

use Factchecker\AI\Registry;
use Factchecker\Data\Store;
use Factchecker\Publish\Categories;
use Factchecker\Publish\Sections;
use Factchecker\Fetch\Tier;
use Factchecker\Grouping\Text;
use Factchecker\Sources\SourcePostType;
use Factchecker\Run\RunLog;
use Factchecker\Run\Runner;
use Factchecker\Run\Trace;

defined( 'ABSPATH' ) || exit;

/**
 * Runs checks and stores their results.
 */
final class CheckStage {

	private const TIME_BUDGET_S = 240;

	/**
	 * Hooks the stage.
	 */
	public static function register(): void {
		add_action( 'factchecker_stage_check', array( self::class, 'run' ) );
	}

	/**
	 * Settings with their defaults and bounds.
	 *
	 * @return array<string,array{0:int,1:int,2:int,3:string}> option => default, min, max, label.
	 */
	public static function settings(): array {
		return array(
			'factchecker_check_min_publishers' => array( 2, 1, 10, __( 'Check from this many outlets (secured sources are always checked)', 'cross-source-fact-check' ) ),
			'factchecker_check_per_run'        => array( 5, 0, 50, __( 'At most this many checks per run', 'cross-source-fact-check' ) ),
			'factchecker_check_daily_limit'    => array( 200, 0, 5000, __( 'At most this many checks in 24 hours', 'cross-source-fact-check' ) ),
		);
	}

	/**
	 * Current value of a setting, within its bounds.
	 *
	 * @param string $option Option name.
	 */
	public static function setting( string $option ): int {
		[ $default, $min, $max ] = self::settings()[ $option ];
		return min( $max, max( $min, (int) get_option( $option, $default ) ) );
	}

	/**
	 * Checks due events.
	 *
	 * @return array<string,mixed> Summary.
	 */
	public static function run(): array {
		$now     = time();
		$start   = microtime( true );
		$used    = Store::checks_since( $now - DAY_IN_SECONDS );
		$daily   = self::setting( 'factchecker_check_daily_limit' );
		$left    = min( self::setting( 'factchecker_check_per_run' ), $daily - $used );
		$summary = array(
			'at'      => $now,
			'checked' => 0,
			'held'    => 0,
			'pending' => 0,
			'cached'  => 0,
			'errors'  => 0,
			'error'   => '',
			'limited' => $left <= 0,
			'used'    => $used,
			'daily'   => $daily,
		);
		foreach ( self::due( $now ) as $event ) {
			$run_left = Runner::seconds_left();
			if ( microtime( true ) - $start > self::TIME_BUDGET_S || ( null !== $run_left && $run_left <= 0 ) ) {
				break;
			}
			$event_id    = (int) $event->id;
			$sources     = self::sources( $event_id );
			$fingerprint = self::fingerprint( $sources, self::post_text( (int) ( $event->post_id ?? 0 ) ) );
			if ( self::cached( $event, $fingerprint ) ) {
				++$summary['cached'];
				continue;
			}
			if ( $left <= 0 ) {
				$pending = self::pending_event( $event_id, $fingerprint );
				if ( 'error' === (string) ( $pending['status'] ?? '' ) ) {
					++$summary['errors'];
					$summary['error'] = (string) ( $pending['error'] ?? '' );
					continue;
				}
				++$summary['pending'];
				continue;
			}
			--$left;
			Trace::mark( 'checking event ' . $event_id );
			$result = self::run_check( $event_id, $sources, $fingerprint );
			if ( 'error' === $result['status'] ) {
				++$summary['errors'];
				$summary['error'] = $result['error'];
				break;
			}
			$status = (string) $result['status'];
			++$summary[ in_array( $status, array( 'held', 'pending' ), true ) ? $status : 'checked' ];
		}
		update_option( 'factchecker_last_check_summary', $summary, false );
		RunLog::record( 'check', $summary );
		return $summary;
	}

	/**
	 * Events due for a check: new sources since the last check, active in the
	 * last 48 hours, and enough media or at least one secured source.
	 *
	 * @param int $now Current time.
	 * @return object[]
	 */
	public static function due( int $now ): array {
		$secured = get_posts(
			array(
				'post_type'      => SourcePostType::NAME,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => 'fc_reliability', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- few sources.
				'meta_value'     => 'secured', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- few sources.
			)
		);
		$events  = Store::events_to_check( $now - 2 * DAY_IN_SECONDS, self::setting( 'factchecker_check_min_publishers' ), array_map( 'intval', $secured ) );
		return Review::order( $events, Review::scores( $events ) );
	}

	/**
	 * Sources of an event for the checker: one article per medium (the
	 * newest), with the secured flag of its source.
	 *
	 * @param int $event_id Event id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function sources( int $event_id ): array {
		$by_publisher = array();
		foreach ( Store::event_articles( $event_id ) as $article ) {
			$article['secured']                    = SourcePostType::is_secured( (int) $article['source_id'] );
			$article['tier']                       = Tier::of( (string) ( $article['text_origin'] ?? 'rss' ), (string) $article['title'], (string) ( $article['text'] ?? '' ) );
			$by_publisher[ $article['publisher'] ] = $article;
		}
		$sources = array_values( $by_publisher );
		usort( $sources, static fn( array $a, array $b ): int => (int) $b['secured'] <=> (int) $a['secured'] );
		return $sources;
	}

	/**
	 * Owners, countries, genres and secured sources behind an event.
	 *
	 * @param array<int,array<string,mixed>> $sources Sources.
	 * @return array<string,mixed>
	 */
	public static function coverage( array $sources ): array {
		$owners    = array();
		$countries = array();
		$genres    = array();
		$secured   = 0;
		foreach ( $sources as $source ) {
			$id    = (int) $source['source_id'];
			$owner = trim( (string) get_post_meta( $id, 'fc_owner', true ) );
			if ( '' !== $owner ) {
				$owners[ Text::fold( $owner ) ] = $owner;
			}
			$country = (string) get_post_meta( $id, 'fc_country', true );
			if ( '' !== $country ) {
				$countries[ $country ] = true;
			}
			$genre = (string) get_post_meta( $id, 'fc_genre', true );
			if ( '' !== $genre ) {
				$genres[ $genre ] = true;
			}
			$secured += ! empty( $source['secured'] ) ? 1 : 0;
		}
		return array(
			'media'     => count( $sources ),
			'owners'    => array_values( $owners ),
			'countries' => array_keys( $countries ),
			'genres'    => array_keys( $genres ),
			'secured'   => $secured,
		);
	}

	/**
	 * Section path of an event: fixed source section, feed category, URL path
	 * and AI in this order. A new sub-section name from the feed or the URL is
	 * translated into the post language unless a category of that name exists.
	 *
	 * @param array<string,array>  $tree     Configured sections with fallback.
	 * @param array<string,mixed>  $found    Hints from the articles.
	 * @param array<string,mixed>  $result   Checker result.
	 * @param \Factchecker\AI\Provider $provider Language model.
	 * @return string[]
	 */
	private static function section( array $tree, array $found, array $result, $provider ): array {
		$decision = Sections::decide(
			$tree,
			Categories::max_depth() - 1,
			$found + array(
				'ai'       => array(
					'ressort' => (string) ( $result['ressort'] ?? '' ),
					'sub'     => (string) ( $result['subsection'] ?? '' ),
				),
				'fallback' => Categories::fallback(),
			),
			(string) get_option( Sections::BLOCKLIST_OPTION, Sections::DEFAULT_BLOCKLIST )
		);
		$path     = $decision['path'];
		$name     = $decision['candidate'];
		if ( '' !== $name ) {
			if ( in_array( $decision['origin'], array( 'feed', 'url' ), true ) && ! Categories::child_exists( $path, $name ) && Categories::new_budget_left() > 0 ) {
				$name = Sections::translate( $provider, $name, \Factchecker\Lang\Target::name() );
			}
			$path[] = $name;
		}
		return $path;
	}

	/**
	 * Configured model of a provider, for the log.
	 *
	 * @param \Factchecker\AI\Provider $provider Provider.
	 */
	private static function model_name( $provider ): string {
		return $provider instanceof \Factchecker\AI\Base ? $provider->model() : '';
	}

	/**
	 * Cache key of a check: post text, source state and rule version.
	 *
	 * @param array<int,array<string,mixed>> $sources   Sources.
	 * @param string                         $post_text Text of the post, empty while none exists.
	 * @param string                         $rules     Rule version.
	 */
	public static function fingerprint( array $sources, string $post_text = '', string $rules = Calibration::RULES ): string {
		return Checker::fingerprint( $sources, $post_text, $rules );
	}

	/**
	 * Whether a stored key still matches the current state.
	 *
	 * @param string $stored      Stored key.
	 * @param string $fingerprint Current key.
	 */
	public static function unchanged( string $stored, string $fingerprint ): bool {
		return Checker::unchanged( $stored, $fingerprint );
	}

	/**
	 * Text of the post an event was published as, empty while none exists.
	 *
	 * @param int $post_id Post id.
	 */
	public static function post_text( int $post_id ): string {
		if ( $post_id < 1 || ! function_exists( 'get_post_field' ) ) {
			return '';
		}
		return (string) get_post_field( 'post_content', $post_id );
	}

	/**
	 * Stored cache key of a check, empty when none was recorded.
	 *
	 * @param int $check_id Check id.
	 */
	public static function stored_fingerprint( int $check_id ): string {
		if ( $check_id < 1 ) {
			return '';
		}
		$details = Store::check_details( array( $check_id ) );
		return (string) ( $details[ $check_id ]['fingerprint'] ?? '' );
	}

	/**
	 * Whether the event was already checked with the same text, sources and rules,
	 * so no new call is due. A pending check always runs again once the limit allows it.
	 *
	 * @param object $event       Event row.
	 * @param string $fingerprint Current cache key.
	 */
	public static function cached( object $event, string $fingerprint ): bool {
		if ( ! in_array( (string) ( $event->status ?? '' ), array( 'checked', 'held' ), true ) ) {
			return false;
		}
		if ( function_exists( 'get_transient' ) && false !== get_transient( 'factchecker_check_error_' . (int) ( $event->id ?? 0 ) ) ) {
			return false;
		}
		return Checker::unchanged( self::stored_fingerprint( (int) ( $event->check_id ?? 0 ) ), $fingerprint );
	}

	/**
	 * Stores an event as pending (Ausstehend) while the daily limit blocks the check.
	 * No model is called, no claim is decided, and the event stays due for the next run.
	 *
	 * @param int    $event_id    Event id.
	 * @param string $fingerprint Current cache key.
	 * @return array<string,mixed> Checker result (pending).
	 */
	public static function pending_event( int $event_id, string $fingerprint = '' ): array {
		global $wpdb;
		$event = Store::event( $event_id );
		if ( ! $event ) {
			return array(
				'status' => 'error',
				'error'  => __( 'Event not found.', 'cross-source-fact-check' ),
			);
		}
		if ( '' === $fingerprint ) {
			$fingerprint = self::fingerprint( self::sources( $event_id ), self::post_text( (int) ( $event->post_id ?? 0 ) ) );
		}
		if ( 'pending' === (string) ( $event->status ?? '' ) && Checker::unchanged( self::stored_fingerprint( (int) ( $event->check_id ?? 0 ) ), $fingerprint ) ) {
			return Checker::pending();
		}
		$result   = Checker::pending();
		$previous = (int) ( $event->check_id ?? 0 );
		$details  = (array) ( Store::check_details( array( $previous ) )[ $previous ] ?? array() );
		$details  = array_merge(
			$details,
			array(
				'pending'     => true,
				'fingerprint' => $fingerprint,
				'rules'       => Calibration::RULES,
			)
		);
		$inserted = $wpdb->insert(
			\Factchecker\Data\Schema::table( 'checks' ),
			array(
				'event_id'      => $event_id,
				'provider'      => '',
				'model'         => '',
				'started_at'    => 1, // No call: keeps the pending row out of checks_since() and the statistics.
				'duration_ms'   => 0,
				'rounds'        => 0,
				'status'        => ClaimStatus::PENDING,
				'rating'        => '',
				'article_count' => (int) ( $event->article_count ?? 0 ),
				'details'       => (string) wp_json_encode( $details ),
				'error'         => '',
			)
		);
		$wpdb->update(
			\Factchecker\Data\Schema::table( 'events' ),
			array(
				'status'     => ClaimStatus::PENDING,
				'check_id'   => $inserted ? (int) $wpdb->insert_id : 0,
				'checked_at' => time(),
			),
			array( 'id' => $event_id )
		);
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'factchecker_check_error_' . $event_id );
		}
		return $result;
	}

	/**
	 * Checks one event now and stores the result. A manual check always runs,
	 * even when the cache key is unchanged.
	 *
	 * @param int $event_id Event id.
	 * @return array<string,mixed> Checker result.
	 */
	public static function check_event( int $event_id ): array {
		return (array) \Factchecker\Lang\Target::run( static fn(): array => self::check_event_in_language( $event_id ) );
	}

	/**
	 * Runs one scheduled check in the target language with sources loaded once.
	 *
	 * @param int                            $event_id    Event id.
	 * @param array<int,array<string,mixed>> $sources     Sources.
	 * @param string                         $fingerprint Cache key.
	 * @return array<string,mixed> Checker result.
	 */
	private static function run_check( int $event_id, array $sources, string $fingerprint ): array {
		return (array) \Factchecker\Lang\Target::run( static fn(): array => self::check_event_in_language( $event_id, $sources, $fingerprint ) );
	}

	/**
	 * Checks one event; runs in the target language, so ressort names and labels come out in it.
	 *
	 * @param int                                $event_id    Event id.
	 * @param array<int,array<string,mixed>>|null $sources    Sources, loaded when null.
	 * @param string                             $fingerprint Cache key, computed when empty.
	 * @return array<string,mixed> Checker result.
	 */
	private static function check_event_in_language( int $event_id, ?array $sources = null, string $fingerprint = '' ): array {
		$event = Store::event( $event_id );
		if ( ! $event ) {
			return array(
				'status' => 'error',
				'error'  => __( 'Event not found.', 'cross-source-fact-check' ),
			);
		}
		$sources = null === $sources ? self::sources( $event_id ) : $sources;
		if ( '' === $fingerprint ) {
			$fingerprint = self::fingerprint( $sources, self::post_text( (int) ( $event->post_id ?? 0 ) ) );
		}
		$provider = Registry::make();
		$started  = microtime( true );
		$tree     = Categories::tree_with_fallback();
		$found    = Sections::collect( $sources );
		$result   = Checker::check(
			$provider,
			$sources,
			Categories::ressorts(),
			Length::level( \Factchecker\Lang\Target::code() ),
			\Factchecker\Lang\Target::name(),
			array(
				'tree' => Sections::tree_hint( $tree ),
				'feed' => Sections::by_frequency( $found['feed'] ),
				'url'  => Sections::by_frequency( $found['url'] ),
			)
		);
		$section  = self::section( $tree, $found, $result, $provider );
		$coverage = self::coverage( $sources );
		$check    = array(
			'provider'      => $provider::id(),
			'model'         => mb_substr( self::model_name( $provider ), 0, 190 ),
			'started_at'    => time(),
			'duration_ms'   => (int) round( ( microtime( true ) - $started ) * 1000 ),
			'rounds'        => (int) ( $result['rounds'] ?? 0 ),
			'status'        => $result['status'],
			'rating'        => (string) ( $result['rating'] ?? '' ),
			'article_count' => (int) $event->article_count,
			'details'       => (string) wp_json_encode(
				array(
					'summary'           => $result['summary'] ?? '',
					'headline_long'     => $result['headline_long'] ?? '',
					'body'              => $result['body'] ?? '',
					'conflicts'         => $result['conflicts'] ?? array(),
					'clusters'          => $result['clusters'] ?? array(),
					'failed'            => $result['failed'] ?? array(),
					'coverage'          => $coverage,
					'ressort'           => $section[0] ?? '',
					'section_path'      => $section,
					'tags'              => $result['tags'] ?? array(),
					'focus'             => $result['focus'] ?? array(),
					'place'             => $result['place'] ?? '',
					'image_kind'        => $result['image_kind'] ?? '',
					'image_query'       => $result['image_query'] ?? array(),
					'image_sensitivity' => $result['image_sensitivity'] ?? 'none',
					'image_scene'       => $result['image_scene'] ?? '',
					'image_ok'          => ! empty( $result['image_ok'] ),
					'fingerprint'       => $fingerprint,
					'rules'             => Calibration::RULES,
					'second_pass'       => $result['second_pass'] ?? array(),
				) + ( isset( $result['tools'] ) ? array( 'tools' => $result['tools'] ) : array() )
			),
			'error'         => (string) ( $result['error'] ?? '' ),
		);
		$status   = (string) $result['status'];
		$columns  = array(
			'rating'     => $check['rating'],
			'summary'    => mb_substr( (string) ( $result['summary'] ?? '' ), 0, 2000 ),
			'checked_at' => $check['started_at'],
			'status'     => in_array( $status, array( 'held', 'pending' ), true ) ? $status : 'checked',
		);
		if ( 'pending' !== $status ) {
			$columns['checked_count'] = (int) $event->article_count;
		}
		if ( '' !== trim( (string) ( $result['title'] ?? '' ) ) ) {
			$columns['title'] = mb_substr( (string) $result['title'], 0, 500 );
		}
		$claims = 'checked' === $status ? Calibration::trim_claims( (array) ( $result['claims'] ?? array() ) ) : array();
		Store::save_check( $event_id, $check, $claims, $columns );
		if ( 'error' === $status ) {
			if ( function_exists( 'set_transient' ) ) {
				// No expiry: only a successful check may clear the guard, so a failed event always retries.
				set_transient( 'factchecker_check_error_' . $event_id, time(), 0 );
			}
		} elseif ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'factchecker_check_error_' . $event_id );
		}
		/**
		 * Fires after an event was checked (also when it was held back or failed).
		 *
		 * @param int                 $event_id Event id.
		 * @param array<string,mixed> $result   Checker result.
		 */
		do_action( 'factchecker_event_checked', $event_id, $result );
		return $result;
	}
}
