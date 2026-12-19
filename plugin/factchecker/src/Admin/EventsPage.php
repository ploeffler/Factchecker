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
use Factchecker\Data\Store;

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
	}

	/**
	 * Adds the top-level menu with this page as its first entry.
	 */
	public static function menu(): void {
		add_menu_page( 'Factchecker', 'Factchecker', 'edit_posts', self::SLUG, array( self::class, 'render' ), 'dashicons-search', 58 );
		add_submenu_page( self::SLUG, __( 'Ereignisse', 'factchecker' ), __( 'Ereignisse', 'factchecker' ), 'edit_posts', self::SLUG, array( self::class, 'render' ) );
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
		return '' === $rating ? '–' : ( Rating::LABELS[ $rating ] ?? $rating );
	}

	/**
	 * Claims with their rating and verbatim evidence.
	 *
	 * @param object[]          $claims   Claims with evidence.
	 * @param array<int,object> $articles Articles by id.
	 */
	private static function render_claims( array $claims, array $articles ): void {
		if ( ! $claims ) {
			return;
		}
		$stances = array(
			'stuetzt'      => __( 'stützt', 'factchecker' ),
			'widerspricht' => __( 'widerspricht', 'factchecker' ),
		);
		$flags   = array(
			'contradicts_secured'     => __( 'andere Medien widersprechen der gesicherten Quelle', 'factchecker' ),
			'contradicted_by_secured' => __( 'eine gesicherte Quelle widerspricht', 'factchecker' ),
		);
		echo '<ol>';
		foreach ( $claims as $claim ) {
			echo '<li><strong>' . esc_html( self::rating_label( (string) $claim->rating ) ) . ':</strong> ' . esc_html( $claim->claim );
			foreach ( array_filter( explode( ',', (string) $claim->flags ) ) as $flag ) {
				echo ' <span style="color:#b32d2e">(' . esc_html( $flags[ $flag ] ?? $flag ) . ')</span>';
			}
			echo '<ul>';
			foreach ( $claim->evidence as $item ) {
				$article = $articles[ (int) $item->article_id ] ?? null;
				echo '<li><span class="description">' . esc_html( ( $article ? $article->publisher : '?' ) . ' ' . ( $stances[ $item->stance ] ?? $item->stance ) ) . ':</span> „' . esc_html( $item->quote ) . '“</li>';
			}
			echo '</ul></li>';
		}
		echo '</ol>';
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
				sprintf( _n( '%d Medium', '%d Medien', (int) $coverage['media'], 'factchecker' ), (int) $coverage['media'] ),
			);
			if ( ! empty( $coverage['secured'] ) ) {
				/* translators: %d: number of secured sources */
				$parts[] = sprintf( _n( '%d gesicherte Quelle', '%d gesicherte Quellen', (int) $coverage['secured'], 'factchecker' ), (int) $coverage['secured'] );
			}
			if ( ! empty( $coverage['owners'] ) ) {
				/* translators: %s: owners */
				$parts[] = sprintf( __( 'Eigentümer: %s', 'factchecker' ), implode( ', ', $coverage['owners'] ) );
			}
			if ( ! empty( $coverage['countries'] ) ) {
				/* translators: %s: countries */
				$parts[] = sprintf( __( 'Länder: %s', 'factchecker' ), implode( ', ', $coverage['countries'] ) );
			}
			$clusters = array_unique( array_values( (array) ( $details['clusters'] ?? array() ) ) );
			if ( $clusters && count( $clusters ) < (int) $coverage['media'] ) {
				/* translators: %d: independent texts */
				$parts[] = sprintf( __( 'davon %d unabhängige Texte (übernommene Agenturtexte zählen einmal)', 'factchecker' ), count( $clusters ) );
			}
			echo '<p class="description">' . esc_html( implode( ' · ', $parts ) ) . '</p>';
		}
		foreach ( (array) ( $details['conflicts'] ?? array() ) as $conflict ) {
			if ( isset( $conflict['metric'] ) ) {
				$values = array();
				foreach ( $conflict['values'] as $value ) {
					$values[] = ( isset( $articles[ (int) $value['source_id'] ] ) ? $articles[ (int) $value['source_id'] ]->publisher : '?' ) . ': ' . $value['value'];
				}
				$label = 'injured' === $conflict['metric'] ? __( 'Verletzte', 'factchecker' ) : __( 'Tote', 'factchecker' );
				echo '<p style="color:#b32d2e">' . esc_html( sprintf( /* translators: 1: metric, 2: values */ __( 'Abweichende Zahl %1$s: %2$s', 'factchecker' ), $label, implode( ', ', $values ) ) ) . '</p>';
			} else {
				$label = 'negation' === $conflict['kind'] ? __( 'Verneinung', 'factchecker' ) : __( 'Unsicherheit', 'factchecker' );
				echo '<p style="color:#b32d2e">' . esc_html( sprintf( /* translators: 1: kind, 2: quote, 3: quote */ __( 'Abweichung (%1$s): „%2$s“ gegenüber „%3$s“', 'factchecker' ), $label, $conflict['quotes'][0] ?? '', $conflict['quotes'][1] ?? '' ) ) . '</p>';
			}
		}
	}

	/**
	 * Checks one event right away (button in the overview).
	 */
	public static function action_check(): void {
		$id = isset( $_POST['event'] ) ? absint( $_POST['event'] ) : 0;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'factchecker' ), 403 );
		}
		check_admin_referer( 'factchecker_check_event_' . $id );
		$result  = CheckStage::check_event( $id );
		$message = match ( $result['status'] ) {
			'checked' => sprintf( /* translators: %s: rating */ __( 'Geprüft: %s.', 'factchecker' ), self::rating_label( (string) $result['rating'] ) ),
			'held'    => __( 'Zurückgestellt: Die KI hat Belege genannt, die nicht wörtlich in den Quellen stehen.', 'factchecker' ),
			default   => __( 'Prüfung fehlgeschlagen:', 'factchecker' ) . ' ' . ( $result['error'] ?? '' ),
		};
		set_transient( 'factchecker_check_notice_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Renders the page.
	 */
	public static function render(): void {
		$events   = Store::latest_events( 100 );
		$ids      = array_map( static fn( $e ): int => (int) $e->id, $events );
		$articles = Store::articles_of( $ids );
		$claims   = Store::claims_of( $ids );
		$details  = Store::check_details( array_map( static fn( $e ): int => (int) $e->check_id, $events ) );
		$fetch    = (array) get_option( 'factchecker_last_fetch_summary', array() );
		$group    = (array) get_option( 'factchecker_last_group_summary', array() );
		echo '<div class="wrap"><h1>' . esc_html__( 'Ereignisse', 'factchecker' ) . '</h1>';
		echo '<p>';
		if ( $fetch ) {
			printf(
				/* translators: 1: time, 2: sources, 3: new articles, 4: article texts */
				esc_html__( 'Letzter Abruf %1$s: %2$d Quellen, %3$d neue Meldungen, %4$d Artikeltexte geladen.', 'factchecker' ),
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
				esc_html__( 'Gruppierung: %1$d Meldungen in %2$d Ereignissen, %3$d Grenzfälle von der KI entschieden.', 'factchecker' ),
				(int) ( $group['articles'] ?? 0 ),
				(int) ( $group['events'] ?? 0 ),
				(int) ( $group['judged'] ?? 0 )
			);
			if ( ! empty( $group['error'] ) ) {
				echo ' <strong>' . esc_html__( 'KI nicht erreichbar, es galten nur die Regeln:', 'factchecker' ) . '</strong> ' . esc_html( $group['error'] );
			}
		}
		$check = (array) get_option( 'factchecker_last_check_summary', array() );
		if ( $check ) {
			echo ' ';
			printf(
				/* translators: 1: checked events, 2: held events */
				esc_html__( 'Prüfung: %1$d Ereignisse geprüft, %2$d zurückgestellt.', 'factchecker' ),
				(int) ( $check['checked'] ?? 0 ),
				(int) ( $check['held'] ?? 0 )
			);
			if ( ! empty( $check['limited'] ) ) {
				echo ' ' . esc_html__( 'Tageslimit erreicht.', 'factchecker' );
			}
			if ( ! empty( $check['error'] ) ) {
				echo ' <strong>' . esc_html__( 'KI-Fehler:', 'factchecker' ) . '</strong> ' . esc_html( $check['error'] );
			}
		}
		echo '</p>';
		$notice = get_transient( 'factchecker_check_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'factchecker_check_notice_' . get_current_user_id() );
			echo '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>';
		}
		if ( current_user_can( 'manage_options' ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'factchecker_run' );
			echo '<input type="hidden" name="action" value="factchecker_run">';
			submit_button( __( 'Jetzt abrufen (läuft im Hintergrund)', 'factchecker' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		if ( ! $events ) {
			echo '<p>' . esc_html__( 'Noch keine Ereignisse. Lege Quellen an oder importiere eine OPML-Liste.', 'factchecker' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Ereignis', 'factchecker' ) . '</th><th>' . esc_html__( 'Bewertung', 'factchecker' ) . '</th><th>' . esc_html__( 'Medien', 'factchecker' ) . '</th><th>' . esc_html__( 'Meldungen', 'factchecker' ) . '</th><th>' . esc_html__( 'Zuerst', 'factchecker' ) . '</th><th>' . esc_html__( 'Zuletzt', 'factchecker' ) . '</th></tr></thead><tbody>';
		foreach ( $events as $event ) {
			$id     = (int) $event->id;
			$by_art = array();
			foreach ( $articles[ $id ] ?? array() as $article ) {
				$by_art[ (int) $article->id ] = $article;
			}
			echo '<tr><td><details><summary><strong>' . esc_html( $event->headline ) . '</strong></summary>';
			if ( '' !== (string) $event->summary ) {
				echo '<p><em>' . esc_html( $event->summary ) . '</em></p>';
			}
			self::render_details( $details[ (int) $event->check_id ] ?? array(), $by_art );
			self::render_claims( $claims[ $id ] ?? array(), $by_art );
			echo '<ul>';
			foreach ( $articles[ $id ] ?? array() as $article ) {
				echo '<li><a href="' . esc_url( $article->url ) . '" target="_blank" rel="noopener">' . esc_html( $article->title ) . '</a> <span class="description">' . esc_html( $article->publisher . ' · ' . self::when( (int) ( $article->published_at ?: $article->first_seen_at ) ) ) . '</span></li>';
			}
			echo '</ul>';
			if ( current_user_can( 'manage_options' ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'factchecker_check_event_' . $id );
				echo '<input type="hidden" name="action" value="factchecker_check_event"><input type="hidden" name="event" value="' . (int) $id . '">';
				submit_button( (int) $event->checked_at ? __( 'Erneut prüfen', 'factchecker' ) : __( 'Jetzt prüfen', 'factchecker' ), 'small', 'submit', false );
				echo '</form>';
			}
			echo '</details></td><td>' . esc_html( self::rating_label( (string) $event->rating ) ) . '</td><td>' . (int) $event->publisher_count . '</td><td>' . (int) $event->article_count . '</td><td>' . esc_html( self::when( (int) $event->first_at ) ) . '</td><td>' . esc_html( self::when( (int) $event->last_at ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
