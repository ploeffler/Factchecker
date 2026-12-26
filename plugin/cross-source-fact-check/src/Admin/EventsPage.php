<?php
/**
 * Backend page "Factchecker › Ereignisse": events found by grouping, with
 * their reports, plus the status of the last runs and a run button.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

use Factchecker\Check\CheckStage;
use Factchecker\Check\Rating;
use Factchecker\Check\Review;
use Factchecker\Connections\Repository;
use Factchecker\Connections\Secrets;
use Factchecker\Data\Store;
use Factchecker\Publish\Rights;

defined( 'ABSPATH' ) || exit;

/**
 * Overview of events.
 */
final class EventsPage {

	public const SLUG = 'factchecker';

	/**
	 * Registers the menu.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 9 );
		add_action( 'admin_post_factchecker_check_event', array( self::class, 'action_check' ) );
		add_action( 'admin_post_factchecker_claim_review', array( self::class, 'action_claim_review' ) );
	}

	/**
	 * Adds the top-level menu with this page as its first entry.
	 */
	public static function menu(): void {
		add_menu_page( 'Factchecker', 'Factchecker', 'edit_posts', self::SLUG, array( self::class, 'render' ), Branding::menu_icon(), 58 );
		add_submenu_page( self::SLUG, __( 'Events', 'cross-source-fact-check' ), __( 'Events', 'cross-source-fact-check' ), 'edit_posts', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Formats a Unix time in the site's time zone.
	 *
	 * @param int $time Unix time.
	 */
	private static function when( int $time ): string {
		return $time ? wp_date( 'j.n.Y H:i', $time ) : '–';
	}

	/**
	 * Human label of a rating.
	 *
	 * @param string $rating Rating key.
	 */
	public static function rating_label( string $rating ): string {
		return '' === $rating ? '–' : Rating::label( $rating );
	}

	/**
	 * Claims with their rating, verbatim evidence, the editorial feedback
	 * and the hiding form.
	 *
	 * @param object[]             $claims   Claims with evidence (hidden claims included).
	 * @param array<int,object>    $articles Articles by id.
	 * @param int                  $event_id Event id.
	 * @param array<string,object> $reviews  Feedback by claim key.
	 */
	private static function render_claims( array $claims, array $articles, int $event_id, array $reviews = array() ): void {
		if ( ! $claims ) {
			return;
		}
		$stances = array(
			'stuetzt'      => __( 'supports', 'cross-source-fact-check' ),
			'teilweise'    => __( 'partly supports', 'cross-source-fact-check' ),
			'widerspricht' => __( 'contradicts', 'cross-source-fact-check' ),
		);
		$flags   = array(
			'contradicts_secured'     => __( 'other media contradict the secured source', 'cross-source-fact-check' ),
			'contradicted_by_secured' => __( 'a secured source contradicts', 'cross-source-fact-check' ),
		);
		echo '<ol>';
		foreach ( $claims as $claim ) {
			$review  = $reviews[ Review::key( $event_id, (string) $claim->claim ) ] ?? null;
			$verdict = $review ? (string) $review->verdict : '';
			$note    = $review ? (string) $review->note : '';
			$hidden  = $review ? ! empty( $review->hidden ) : false;
			echo '<li><strong>' . esc_html( self::rating_label( (string) $claim->rating ) ) . ':</strong> ' . esc_html( $claim->claim );
			foreach ( array_filter( explode( ',', (string) $claim->flags ) ) as $flag ) {
				echo ' <span style="color:#b32d2e">(' . esc_html( $flags[ $flag ] ?? $flag ) . ')</span>';
			}
			if ( '' !== $verdict ) {
				echo ' <span class="description">' . esc_html( sprintf( /* translators: %s: editorial verdict */ __( 'Editorial: %s', 'cross-source-fact-check' ), Review::label( $verdict ) ) ) . ( '' !== $note ? ' – ' . esc_html( $note ) : '' ) . '</span>';
			}
			if ( $hidden ) {
				echo ' <strong style="color:#b32d2e">' . esc_html( sprintf( /* translators: %s: reason for hiding */ __( 'Hidden: %s', 'cross-source-fact-check' ), (string) $review->hide_reason ) ) . '</strong>';
			}
			self::render_review_form( $event_id, (string) $claim->claim, $verdict, $note, $hidden );
			echo '<ul>';
			foreach ( $claim->evidence as $item ) {
				$article = $articles[ (int) $item->article_id ] ?? null;
				echo '<li><span class="description">' . esc_html( ( $article ? $article->publisher : '?' ) . ' ' . ( $stances[ $item->stance ] ?? $item->stance ) ) . ':</span> ' . esc_html( sprintf( /* translators: %s: quoted text */ __( '"%s"', 'cross-source-fact-check' ), $item->quote ) ) . '</li>';
			}
			echo '</ul></li>';
		}
		echo '</ol>';
	}

	/**
	 * Buttons for the verdict and for hiding one claim.
	 *
	 * @param int    $event_id Event id.
	 * @param string $claim    Claim text.
	 * @param string $verdict  Current verdict.
	 * @param string $note     Current note.
	 * @param bool   $hidden   Whether the claim is hidden.
	 */
	private static function render_review_form( int $event_id, string $claim, string $verdict, string $note, bool $hidden ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:.4em 0;display:flex;flex-wrap:wrap;gap:.3em;align-items:center">';
		wp_nonce_field( 'factchecker_claim_review_' . $event_id );
		echo '<input type="hidden" name="action" value="factchecker_claim_review">';
		echo '<input type="hidden" name="event" value="' . (int) $event_id . '">';
		echo '<input type="hidden" name="claim" value="' . esc_attr( $claim ) . '">';
		foreach ( Review::labels() as $key => $label ) {
			echo '<button type="submit" name="do" value="' . esc_attr( $key ) . '" class="button button-small' . ( $verdict === $key ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button>';
		}
		echo '<input type="text" name="note" value="' . esc_attr( $note ) . '" placeholder="' . esc_attr__( 'Note', 'cross-source-fact-check' ) . '" style="width:10em">';
		if ( $hidden ) {
			echo '<button type="submit" name="do" value="show" class="button button-small">' . esc_html__( 'Show again', 'cross-source-fact-check' ) . '</button>';
		} else {
			echo '<input type="text" name="reason" placeholder="' . esc_attr__( 'Reason for hiding (required)', 'cross-source-fact-check' ) . '" style="width:14em">';
			echo '<button type="submit" name="do" value="hide" class="button button-small">' . esc_html__( 'Hide', 'cross-source-fact-check' ) . '</button>';
		}
		echo '</form>';
	}

	/**
	 * Changelog of the editorial feedback and the hidden claims.
	 *
	 * @param object[] $rows Log rows, newest first.
	 */
	/**
	 * Image choice of the posts of an event: each stage with its status or reason, and the AI prompt used.
	 *
	 * @param int $event_id Event id.
	 */
	private static function render_image_decision( int $event_id ): void {
		$posts = get_posts(
			array(
				'post_type'   => 'post',
				'post_status' => 'any',
				'numberposts' => 5,
				'fields'      => 'ids',
				'meta_key'    => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only posts of events.
				'meta_value'  => $event_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one event.
			)
		);
		if ( ! $posts ) {
			return;
		}
		echo '<details><summary>' . esc_html__( 'Image choice', 'cross-source-fact-check' ) . '</summary>';
		foreach ( $posts as $post_id ) {
			$decision = \Factchecker\Publish\Images::decision( (int) $post_id );
			echo '<h4>' . esc_html( get_the_title( (int) $post_id ) ) . '</h4>';
			if ( ! $decision ) {
				echo '<p class="description">' . esc_html__( 'No image run recorded yet.', 'cross-source-fact-check' ) . '</p>';
				continue;
			}
			$chosen = (string) ( $decision['chosen'] ?? '' );
			$order  = (array) ( $decision['order'] ?? array() );
			$why    = (array) ( $decision['reasons'] ?? array() );
			$names  = \Factchecker\Publish\Images::stage_names();
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Stage', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Status', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
			foreach ( array( 'source', 'commons', 'ai', 'focus' ) as $stage ) {
				if ( $chosen === $stage ) {
					$status = __( 'taken', 'cross-source-fact-check' );
				} elseif ( ! empty( $why[ $stage ] ) ) {
					$status = (string) $why[ $stage ];
				} elseif ( ! in_array( $stage, $order, true ) ) {
					$status = __( 'not in the list', 'cross-source-fact-check' );
				} else {
					$status = __( 'not reached', 'cross-source-fact-check' );
				}
				echo '<tr><td>' . esc_html( (string) ( $names[ $stage ] ?? $stage ) ) . '</td><td>' . esc_html( $status ) . '</td></tr>';
			}
			echo '</tbody></table>';
			echo '<p>' . esc_html( sprintf( /* translators: %s: chosen stage or default image */ __( 'Image taken: %s', 'cross-source-fact-check' ), '' !== $chosen ? $chosen : __( 'none', 'cross-source-fact-check' ) ) ) . '</p>';
			if ( ! empty( $decision['prompt'] ) ) {
				echo '<details><summary>' . esc_html__( 'AI prompt', 'cross-source-fact-check' ) . '</summary><pre style="white-space:pre-wrap">' . esc_html( (string) $decision['prompt'] ) . '</pre></details>';
			}
		}
		echo '</details>';
	}

	private static function render_log( array $rows ): void {
		if ( ! $rows ) {
			return;
		}
		$actions = array(
			'verdict' => __( 'Feedback', 'cross-source-fact-check' ),
			'hide'    => __( 'Hidden', 'cross-source-fact-check' ),
			'show'    => __( 'Shown again', 'cross-source-fact-check' ),
		);
		echo '<h2>' . esc_html__( 'Changelog', 'cross-source-fact-check' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Time', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Event', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Claim', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Action', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Reason', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'User', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$action = (string) $row->action;
			$label  = $actions[ $action ] ?? $action;
			if ( 'verdict' === $action && '' !== (string) $row->verdict ) {
				$label .= ': ' . Review::label( (string) $row->verdict );
			}
			$user = (int) $row->user_id;
			$name = '–';
			if ( $user > 0 ) {
				$data = function_exists( 'get_userdata' ) ? get_userdata( $user ) : false;
				$name = $data ? (string) $data->display_name : '#' . $user;
			}
			echo '<tr><td>' . esc_html( self::when( (int) $row->created_at ) ) . '</td><td>' . (int) $row->event_id . '</td><td>' . esc_html( (string) $row->claim ) . '</td><td>' . esc_html( $label ) . '</td><td>' . esc_html( (string) $row->reason ) . '</td><td>' . esc_html( $name ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Coverage and rule-based conflicts of the last check.
	 *
	 * @param array<string,mixed> $details  Check details.
	 * @param array<int,object>   $articles Articles by id.
	 */
	private static function render_details( array $details, array $articles ): void {
		$coverage = (array) ( $details['coverage'] ?? array() );
		if ( $coverage ) {
			$parts = array(
				/* translators: %d: number of media */
				sprintf( _n( '%d outlet', '%d outlets', (int) $coverage['media'], 'cross-source-fact-check' ), (int) $coverage['media'] ),
			);
			if ( ! empty( $coverage['secured'] ) ) {
				/* translators: %d: number of secured sources */
				$parts[] = sprintf( _n( '%d secured source', '%d secured sources', (int) $coverage['secured'], 'cross-source-fact-check' ), (int) $coverage['secured'] );
			}
			if ( ! empty( $coverage['owners'] ) ) {
				/* translators: %s: owners */
				$parts[] = sprintf( __( 'Owners: %s', 'cross-source-fact-check' ), implode( ', ', $coverage['owners'] ) );
			}
			if ( ! empty( $coverage['countries'] ) ) {
				/* translators: %s: countries */
				$parts[] = sprintf( __( 'Countries: %s', 'cross-source-fact-check' ), implode( ', ', $coverage['countries'] ) );
			}
			$clusters = array_unique( array_values( (array) ( $details['clusters'] ?? array() ) ) );
			if ( $clusters && count( $clusters ) < (int) $coverage['media'] ) {
				/* translators: %d: independent texts */
				$parts[] = sprintf( __( 'of which %d independent texts (reused agency copy counts once)', 'cross-source-fact-check' ), count( $clusters ) );
			}
			echo '<p class="description">' . esc_html( implode( ' · ', $parts ) ) . '</p>';
		}
		if ( ! empty( $details['tools'] ) && is_array( $details['tools'] ) ) {
			echo wp_kses_post( self::tools_html( $details['tools'] ) );
		}
		foreach ( (array) ( $details['conflicts'] ?? array() ) as $conflict ) {
			if ( isset( $conflict['metric'] ) ) {
				$values = array();
				foreach ( $conflict['values'] as $value ) {
					$values[] = ( isset( $articles[ (int) $value['source_id'] ] ) ? $articles[ (int) $value['source_id'] ]->publisher : '?' ) . ': ' . $value['value'];
				}
				$label = 'injured' === $conflict['metric'] ? __( 'injured', 'cross-source-fact-check' ) : __( 'dead', 'cross-source-fact-check' );
				echo '<p style="color:#b32d2e">' . esc_html( sprintf( /* translators: 1: metric, 2: values */ __( 'Different number of %1$s: %2$s', 'cross-source-fact-check' ), $label, implode( ', ', $values ) ) ) . '</p>';
			} else {
				$label = 'negation' === $conflict['kind'] ? __( 'negation', 'cross-source-fact-check' ) : __( 'uncertainty', 'cross-source-fact-check' );
				echo '<p style="color:#b32d2e">' . esc_html( sprintf( /* translators: 1: kind, 2: quote, 3: quote */ __( 'Difference (%1$s): "%2$s" versus "%3$s"', 'cross-source-fact-check' ), $label, $conflict['quotes'][0] ?? '', $conflict['quotes'][1] ?? '' ) ) . '</p>';
			}
		}
	}

	/**
	 * Masks every secret of every connection and the usual key patterns.
	 *
	 * @param string $text Text.
	 */
	public static function mask_all( string $text ): string {
		foreach ( Repository::all() as $c ) {
			$text = Secrets::mask( $text, $c );
		}
		return Secrets::mask( $text );
	}

	/**
	 * Read-only view of the tool log and the hints of a check. Hints are sources to look at, never evidence.
	 *
	 * @param array<string,mixed> $tools Stored report: calls, hints, error.
	 * @return string HTML (escaped); empty when there is nothing to show.
	 */
	public static function tools_html( array $tools ): string {
		$calls = (array) ( $tools['calls'] ?? array() );
		$hints = (array) ( $tools['hints'] ?? array() );
		$error = trim( (string) ( $tools['error'] ?? '' ) );
		if ( ! $calls && ! $hints && '' === $error ) {
			return '';
		}
		$out = '<h4>' . esc_html__( 'Tools in this check', 'cross-source-fact-check' ) . '</h4>';
		if ( '' !== $error ) {
			/* translators: %s: error message */
			$out .= '<p style="color:#b32d2e">' . esc_html( sprintf( __( 'Tools were tried and failed, the check went on without them: %s', 'cross-source-fact-check' ), self::mask_all( $error ) ) ) . '</p>';
		}
		if ( $calls ) {
			$out .= '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Tool', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Server', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Request', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Result', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
			foreach ( $calls as $call ) {
				$call = (array) $call;
				$out .= '<tr><td>' . esc_html( self::mask_all( (string) ( $call['tool'] ?? '' ) ) ) . '</td><td>' . esc_html( self::mask_all( (string) ( $call['server'] ?? '' ) ) ) . '</td><td><code>' . esc_html( self::mask_all( (string) ( $call['input'] ?? '' ) ) ) . '</code></td><td>'
					. ( empty( $call['ok'] ) ? esc_html__( 'Error', 'cross-source-fact-check' ) . ': ' : '' )
					. esc_html( self::mask_all( (string) ( $call['excerpt'] ?? '' ) ) ) . '</td></tr>';
			}
			$out .= '</tbody></table>';
		}
		if ( $hints ) {
			$out .= '<p>' . esc_html__( 'Sources to check (found by tools, not evidence):', 'cross-source-fact-check' ) . '</p><ul>';
			foreach ( $hints as $url ) {
				$url  = self::mask_all( (string) $url );
				$out .= '<li>' . ( preg_match( '#^https?://#i', $url ) ? '<a href="' . esc_url( $url ) . '" rel="nofollow noopener noreferrer" target="_blank">' . esc_html( $url ) . '</a>' : esc_html( $url ) ) . '</li>';
			}
			$out .= '</ul>';
		}
		return $out;
	}

	/**
	 * Similarity values of the reports of an event, only with the diagnostic switch on.
	 *
	 * @param int $event_id Event id.
	 */
	private static function render_similarity( int $event_id ): void {
		if ( ! get_option( \Factchecker\Check\Independence::OPTION_DEBUG, false ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$pairs = \Factchecker\Check\Independence::pairs( \Factchecker\Data\Store::event_articles( $event_id ) );
		if ( ! $pairs ) {
			return;
		}
		echo '<table class="widefat"><caption>' . esc_html__( 'Similarity of the reports (percent)', 'cross-source-fact-check' ) . '</caption><thead><tr><th>' . esc_html__( 'Pair', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Text', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Opening', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Facts', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Agency', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Same origin', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $pairs as $pair ) {
			echo '<tr><td>' . esc_html( $pair['a'] . ' / ' . $pair['b'] ) . '</td><td>' . (int) round( $pair['shingle'] * 100 ) . '</td><td>' . (int) round( $pair['lead'] * 100 ) . '</td><td>' . (int) round( $pair['facts'] * 100 ) . '</td><td>' . esc_html( $pair['agency'] ) . '</td><td>' . esc_html( $pair['related'] ? __( 'yes', 'cross-source-fact-check' ) : __( 'no', 'cross-source-fact-check' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Section path of an event, from its last check ('' if not checked yet).
	 *
	 * @param int $event_id Event id.
	 */
	private static function event_path( int $event_id ): string {
		$event = Store::event( $event_id );
		if ( ! $event || ! (int) $event->check_id ) {
			return '';
		}
		return Rights::event_path( Store::check_details( array( (int) $event->check_id ) )[ (int) $event->check_id ] ?? array() );
	}

	/**
	 * Whether the current user may check an event: administrators, and groups that have the right in its section.
	 *
	 * @param int $event_id Event id.
	 */
	private static function can_check( int $event_id ): bool {
		return current_user_can( 'manage_options' ) || ( current_user_can( 'edit_posts' ) && Rights::can( 'check', self::event_path( $event_id ) ) );
	}

	/**
	 * Checks one event right away (button in the overview).
	 */
	public static function action_check(): void {
		$id = isset( $_POST['event'] ) ? absint( $_POST['event'] ) : 0;
		if ( ! self::can_check( $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( 'factchecker_check_event_' . $id );
		$result  = \Factchecker\Publish\Rights::internal( static fn(): array => CheckStage::check_event( $id ) );
		$message = match ( $result['status'] ) {
			'checked' => sprintf( /* translators: %s: rating */ __( 'Checked: %s.', 'cross-source-fact-check' ), self::rating_label( (string) $result['rating'] ) ),
			'held'    => __( 'Held: the AI cited evidence that does not appear verbatim in the sources.', 'cross-source-fact-check' ),
			default   => __( 'Check failed:', 'cross-source-fact-check' ) . ' ' . ( $result['error'] ?? '' ),
		};
		set_transient( 'factchecker_check_notice_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Saves the editorial verdict, hides a claim with a reason, or shows a
	 * hidden claim again. Every change goes into the changelog.
	 */
	public static function action_claim_review(): void {
		$event_id = isset( $_POST['event'] ) ? absint( $_POST['event'] ) : 0;
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( 'factchecker_claim_review_' . $event_id );
		$claim   = isset( $_POST['claim'] ) ? sanitize_text_field( wp_unslash( $_POST['claim'] ) ) : '';
		$do      = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$note    = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '';
		$reason  = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
		$user_id = (int) get_current_user_id();
		$done    = false;
		if ( in_array( $do, Review::KEYS, true ) ) {
			$done = Review::save( $event_id, $claim, $do, $note, $user_id );
		} elseif ( 'hide' === $do ) {
			$done = Review::hide( $event_id, $claim, $reason, $user_id );
		} elseif ( 'show' === $do ) {
			$done = Review::show( $event_id, $claim, $reason, $user_id );
		}
		if ( $done ) {
			$message = __( 'The editorial feedback was saved.', 'cross-source-fact-check' );
			if ( 'hide' === $do ) {
				$message = __( 'The claim is hidden and the reason is in the changelog.', 'cross-source-fact-check' );
			} elseif ( 'show' === $do ) {
				$message = __( 'The claim is visible again.', 'cross-source-fact-check' );
			}
		} else {
			$message = __( 'Nothing was saved. Hiding a claim needs a reason; showing it needs an existing feedback entry.', 'cross-source-fact-check' );
		}
		set_transient( 'factchecker_review_notice_' . $user_id, $message, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Names the limit that stopped the check run and links to its setting.
	 *
	 * @param array<string,mixed> $check Summary of the last check run.
	 * @return string HTML.
	 */
	public static function limit_html( array $check ): string {
		$used  = (int) ( $check['used'] ?? 0 );
		$daily = (int) ( $check['daily'] ?? 0 );
		$url   = admin_url( 'admin.php?page=factchecker-settings&tab=check' );
		if ( $used < $daily ) {
			$text = esc_html__( 'Stopped by the limit of checks per run.', 'cross-source-fact-check' );
		} else {
			$text = sprintf(
				/* translators: 1: checks in the last 24 hours, 2: limit */
				esc_html__( 'Daily limit for checks reached: %1$d of %2$d in the last 24 hours.', 'cross-source-fact-check' ),
				$used,
				$daily
			);
		}
		return $text . ' <a href="' . esc_url( $url . ( $used < $daily ? '#fc_factchecker_check_per_run' : '#fc_factchecker_check_daily_limit' ) ) . '">' . esc_html__( 'Change in Settings, Grouping & check', 'cross-source-fact-check' ) . '</a>';
	}

	/**
	 * Renders the page.
	 */
	public static function render(): void {
		$events   = Store::latest_events( 100 );
		$details  = Store::check_details( array_map( static fn( $e ): int => (int) $e->check_id, $events ) );
		$events   = array_values( array_filter( $events, static fn( $e ): bool => Rights::can( 'view', Rights::event_path( $details[ (int) $e->check_id ] ?? array() ) ) ) );
		$ids      = array_map( static fn( $e ): int => (int) $e->id, $events );
		$articles = Store::articles_of( $ids );
		$claims   = Store::claims_of( $ids, true );
		$reviews  = Review::of_events( $ids );
		$confirm  = Store::confirmations_of( $ids );
		$fetch    = (array) get_option( 'factchecker_last_fetch_summary', array() );
		$group    = (array) get_option( 'factchecker_last_group_summary', array() );
		echo '<div class="wrap">';
		Branding::heading( __( 'Events', 'cross-source-fact-check' ) );
		Branding::nav( self::SLUG );
		echo '<p>';
		if ( $fetch ) {
			printf(
				/* translators: 1: time, 2: sources, 3: new articles, 4: article texts */
				esc_html__( 'Last fetch %1$s: %2$d sources, %3$d new reports, %4$d article texts loaded.', 'cross-source-fact-check' ),
				esc_html( self::when( (int) ( $fetch['at'] ?? 0 ) ) ),
				(int) ( $fetch['sources'] ?? 0 ),
				(int) ( $fetch['new'] ?? 0 ),
				(int) ( $fetch['texts'] ?? 0 )
			);
			echo ' ';
		}
		if ( $group ) {
			printf(
				/* translators: 1: articles, 2: events, 3: pairs decided by the model */
				esc_html__( 'Grouping: %1$d reports in %2$d events, %3$d borderline cases decided by the AI.', 'cross-source-fact-check' ),
				(int) ( $group['articles'] ?? 0 ),
				(int) ( $group['events'] ?? 0 ),
				(int) ( $group['judged'] ?? 0 )
			);
			if ( ! empty( $group['error'] ) ) {
				echo ' <strong>' . esc_html__( 'AI not reachable, only the rules applied:', 'cross-source-fact-check' ) . '</strong> ' . esc_html( $group['error'] );
			}
		}
		$check = (array) get_option( 'factchecker_last_check_summary', array() );
		if ( $check ) {
			echo ' ';
			printf(
				/* translators: 1: checked events, 2: held events */
				esc_html__( 'Check: %1$d events checked, %2$d held.', 'cross-source-fact-check' ),
				(int) ( $check['checked'] ?? 0 ),
				(int) ( $check['held'] ?? 0 )
			);
			if ( ! empty( $check['limited'] ) ) {
				echo ' ' . wp_kses_post( self::limit_html( $check ) );
			}
			if ( ! empty( $check['error'] ) ) {
				echo ' <strong>' . esc_html__( 'AI error:', 'cross-source-fact-check' ) . '</strong> ' . esc_html( $check['error'] );
			}
		}
		echo '</p>';
		$notice = get_transient( 'factchecker_check_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'factchecker_check_notice_' . get_current_user_id() );
			echo '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		$review_notice = get_transient( 'factchecker_review_notice_' . get_current_user_id() );
		if ( $review_notice ) {
			delete_transient( 'factchecker_review_notice_' . get_current_user_id() );
			echo '<div class="notice notice-info"><p>' . esc_html( $review_notice ) . '</p></div>';
		}
		if ( current_user_can( 'manage_options' ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'factchecker_run' );
			echo '<input type="hidden" name="action" value="factchecker_run">';
			submit_button( __( 'Fetch now (runs in the background)', 'cross-source-fact-check' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		if ( ! $events ) {
			echo '<p>' . esc_html__( 'No events yet. Add sources or import an OPML list.', 'cross-source-fact-check' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Event', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Rating', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Outlets', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Reports', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'First', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Last', 'cross-source-fact-check' ) . '</th></tr></thead><tbody>';
		foreach ( $events as $event ) {
			$id     = (int) $event->id;
			$by_art = array();
			foreach ( $articles[ $id ] ?? array() as $article ) {
				$by_art[ (int) $article->id ] = $article;
			}
			echo '<tr><td><details><summary><strong>' . esc_html( '' !== \Factchecker\Publish\Publisher::event_title( $event ) ? \Factchecker\Publish\Publisher::event_title( $event ) : __( '(headline is being translated)', 'cross-source-fact-check' ) ) . '</strong></summary>';
			if ( '' !== (string) $event->summary ) {
				echo '<p><em>' . esc_html( $event->summary ) . '</em></p>';
			}
			self::render_details( $details[ (int) $event->check_id ] ?? array(), $by_art );
			self::render_similarity( $id );
			self::render_image_decision( $id );
			self::render_claims( $claims[ $id ] ?? array(), $by_art, $id, $reviews[ $id ] ?? array() );
			echo '<ul>';
			foreach ( $articles[ $id ] ?? array() as $article ) {
				echo '<li><a href="' . esc_url( $article->url ) . '" target="_blank" rel="noopener">' . esc_html( $article->title ) . '</a> <span class="description">' . esc_html( $article->publisher . ' · ' . self::when( (int) ( $article->published_at ?: $article->first_seen_at ) ) ) . '</span></li>';
			}
			echo '</ul>';
			echo wp_kses_post( \Factchecker\Display\Confirmations::html( $confirm[ $id ] ?? array() ) );
			if ( current_user_can( 'manage_options' ) || ( current_user_can( 'edit_posts' ) && Rights::can( 'check', Rights::event_path( $details[ (int) $event->check_id ] ?? array() ) ) ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'factchecker_check_event_' . $id );
				echo '<input type="hidden" name="action" value="factchecker_check_event"><input type="hidden" name="event" value="' . (int) $id . '">';
				submit_button( (int) $event->checked_at ? __( 'Check again', 'cross-source-fact-check' ) : __( 'Check now', 'cross-source-fact-check' ), 'small', 'submit', false );
				echo '</form>';
			}
			echo '</details></td><td>' . esc_html( self::rating_label( (string) $event->rating ) ) . '</td><td>' . (int) $event->publisher_count . '</td><td>' . (int) $event->article_count . '</td><td>' . esc_html( self::when( (int) $event->first_at ) ) . '</td><td>' . esc_html( self::when( (int) $event->last_at ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		self::render_log( Review::recent_log( $ids, 30 ) );
		echo '</div>';
	}
}
