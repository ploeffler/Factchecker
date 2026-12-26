<?php
/**
 * The button "Generate descriptions now": writes the automatic description of
 * every focus topic that takes part, without waiting for new posts and the
 * nightly job. One AI call per focus topic, in the background and in small
 * steps. The switches, text written by hand, the limit of one generation per
 * day and the AI limit apply as in the nightly job.
 *
 * @package Factchecker
 */

namespace Factchecker\Focus;

use Factchecker\AI\Base;
use Factchecker\AI\Provider;
use Factchecker\AI\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Start, background steps and controls of the run.
 */
final class DescribeNow {

	public const ACTION        = 'factchecker_focus_describe';
	public const HOOK          = 'factchecker_focus_describe_step';
	public const STATE         = 'factchecker_focus_describe_run';
	public const FORM          = 'fc-focus-describe';
	public const TIME_BUDGET_S = 40;
	public const STALE_S       = 900;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'action' ) );
		add_action( self::HOOK, array( self::class, 'step' ) );
	}

	/**
	 * Focus topics a click would generate now. Only term data, no query per topic:
	 * the settings page asks for this on every load.
	 *
	 * @param int $now Now.
	 * @return int[] Term ids.
	 */
	public static function eligible( int $now ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => Focus::TAXONOMY,
				'hide_empty' => true,
			)
		);
		$out   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$id = (int) $term->term_id;
			if ( self::wanted( $id, $now ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Whether the switches, the manual mark and the day limit allow a generation.
	 *
	 * @param int $term_id Term.
	 * @param int $now     Now.
	 */
	private static function wanted( int $term_id, int $now ): bool {
		return Description::enabled_for( $term_id )
			&& ! Description::manual( $term_id )
			&& Description::due( (int) get_term_meta( $term_id, Description::META_AT, true ), $now );
	}

	/**
	 * State of the last run.
	 *
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$state = get_option( self::STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Whether a run is under way. A run without a sign of life counts as ended.
	 *
	 * @param array<string,mixed> $state From state().
	 * @param int                 $now   Now.
	 */
	public static function running( array $state, int $now ): bool {
		return 'running' === ( $state['status'] ?? '' ) && $now - (int) ( $state['at'] ?? 0 ) < self::STALE_S;
	}

	/**
	 * Starts a run in the background.
	 *
	 * @param int $now Now.
	 * @return bool False when switched off, already running or nothing to do.
	 */
	public static function start( int $now ): bool {
		if ( ! Description::enabled() || self::running( self::state(), $now ) ) {
			return false;
		}
		$queue = self::eligible( $now );
		if ( ! $queue ) {
			return false;
		}
		update_option(
			self::STATE,
			array(
				'status'  => 'running',
				'queue'   => $queue,
				'total'   => count( $queue ),
				'written' => 0,
				'error'   => '',
				'at'      => $now,
			),
			false
		);
		self::schedule( 0 );
		return true;
	}

	/**
	 * Plans the next step.
	 *
	 * @param int $delay Seconds from now.
	 */
	private static function schedule( int $delay ): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_schedule_single_event( time() + $delay, self::HOOK );
	}

	/**
	 * One background step: as many focus topics as fit into the time budget.
	 *
	 * @param Provider|null $provider Model (tests); null uses the active connection.
	 * @param callable|null $clock    Returns seconds (tests).
	 * @return int Descriptions written in this step.
	 */
	public static function step( ?Provider $provider = null, ?callable $clock = null ): int {
		$clock = $clock ?? 'time';
		$state = self::state();
		if ( 'running' !== ( $state['status'] ?? '' ) ) {
			return 0;
		}
		if ( ! Description::enabled() ) {
			$state['status'] = 'stopped';
			update_option( self::STATE, $state, false );
			return 0;
		}
		// Picks the run up again should this request die on the way.
		self::schedule( self::STALE_S );
		$start = (int) $clock();
		$done  = 0;
		while ( ! empty( $state['queue'] ) && (int) $clock() - $start < self::TIME_BUDGET_S ) {
			$id          = (int) array_shift( $state['queue'] );
			$state['at'] = (int) $clock();
			update_option( self::STATE, $state, false );
			$term  = get_term( $id, Focus::TAXONOMY );
			$items = $term instanceof \WP_Term && self::wanted( $id, $state['at'] ) ? Description::items( $id ) : array();
			if ( ! $items ) {
				continue;
			}
			try {
				$provider = $provider ?? Base::tiered( Registry::make(), 'routine' );
				$text     = Description::generate( (string) $term->name, $items, $provider );
			} catch ( \Throwable $e ) {
				// AI limit or a broken connection: the next call would fail as well.
				$state['status'] = 'stopped';
				$state['error']  = $e->getMessage();
				break;
			}
			if ( '' !== $text && Description::write( $id, $text, $state['at'] ) ) {
				$state['written'] = (int) ( $state['written'] ?? 0 ) + 1;
				++$done;
			}
		}
		if ( 'running' === $state['status'] && empty( $state['queue'] ) ) {
			$state['status'] = 'done';
		}
		$state['at'] = (int) $clock();
		update_option( self::STATE, $state, false );
		if ( 'running' === $state['status'] ) {
			self::schedule( 0 );
		} else {
			wp_clear_scheduled_hook( self::HOOK );
		}
		return $done;
	}

	/**
	 * Handles the button.
	 */
	public static function action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( self::ACTION );
		self::start( time() );
		wp_safe_redirect( admin_url( 'admin.php?page=factchecker-settings&tab=focus#' . self::FORM . '-box' ) );
		exit;
	}

	/**
	 * Button and progress on the tab "Focus topics". The button belongs to the
	 * form printed by form(), outside the settings form.
	 */
	public static function render(): string {
		$now     = time();
		$state   = self::state();
		$running = self::running( $state, $now );
		$count   = Description::enabled() && ! $running ? count( self::eligible( $now ) ) : 0;
		$written = (int) ( $state['written'] ?? 0 );
		$total   = (int) ( $state['total'] ?? 0 );
		$out     = '<div id="' . self::FORM . '-box">';
		if ( $running ) {
			/* translators: 1: descriptions written, 2: focus topics of this run */
			$out .= '<div class="notice notice-info inline" role="status"><p>' . esc_html( sprintf( __( 'Descriptions are being generated in the background: %1$d of %2$d written. Reload the page to see the progress.', 'cross-source-fact-check' ), $written, $total ) ) . '</p></div>';
		} elseif ( 'stopped' === ( $state['status'] ?? '' ) ) {
			/* translators: 1: descriptions written, 2: focus topics of this run */
			$out .= '<div class="notice notice-warning inline" role="status"><p>' . esc_html( trim( sprintf( __( 'The last run stopped early: %1$d of %2$d descriptions written.', 'cross-source-fact-check' ), $written, $total ) . ' ' . (string) ( $state['error'] ?? '' ) ) ) . '</p></div>';
		} elseif ( 'done' === ( $state['status'] ?? '' ) ) {
			/* translators: 1: descriptions written, 2: focus topics of this run */
			$out .= '<div class="notice notice-success inline" role="status"><p>' . esc_html( sprintf( __( 'Last run finished: %1$d of %2$d descriptions written.', 'cross-source-fact-check' ), $written, $total ) ) . '</p></div>';
		}
		$out .= '<p><button type="submit" class="button" form="' . self::FORM . '"' . ( $count ? '' : ' disabled' ) . '>' . esc_html__( 'Generate descriptions now', 'cross-source-fact-check' ) . '</button></p>';
		if ( ! Description::enabled() ) {
			$hint = __( 'To use this button, switch on the automatic descriptions and save.', 'cross-source-fact-check' );
		} elseif ( $count ) {
			/* translators: %d: number of focus topics */
			$hint = sprintf( __( 'Focus topics to describe: %d, one AI call each. Text marked as written by hand stays; other descriptions are replaced.', 'cross-source-fact-check' ), $count );
		} else {
			$hint = $running ? '' : __( 'No focus topic is waiting: each is switched off, written by hand, without posts or already generated today.', 'cross-source-fact-check' );
		}
		return $out . ( '' !== $hint ? '<p class="description">' . esc_html( $hint ) . '</p>' : '' ) . '</div>';
	}

	/**
	 * The empty form of the button.
	 */
	public static function form(): string {
		return '<form method="post" id="' . self::FORM . '" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. wp_nonce_field( self::ACTION, '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"></form>';
	}
}
