<?php
/**
 * Backend page "Factchecker › Ereignisse": events found by grouping, with
 * their reports, plus the status of the last runs and a run button.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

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
	 * Renders the page.
	 */
	public static function render(): void {
		$events   = Store::latest_events( 100 );
		$articles = Store::articles_of( array_map( static fn( $e ): int => (int) $e->id, $events ) );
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
		echo '</p>';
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
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Ereignis', 'factchecker' ) . '</th><th>' . esc_html__( 'Quellen', 'factchecker' ) . '</th><th>' . esc_html__( 'Meldungen', 'factchecker' ) . '</th><th>' . esc_html__( 'Zuerst', 'factchecker' ) . '</th><th>' . esc_html__( 'Zuletzt', 'factchecker' ) . '</th></tr></thead><tbody>';
		foreach ( $events as $event ) {
			echo '<tr><td><details><summary><strong>' . esc_html( $event->headline ) . '</strong></summary><ul>';
			foreach ( $articles[ (int) $event->id ] ?? array() as $article ) {
				echo '<li><a href="' . esc_url( $article->url ) . '" target="_blank" rel="noopener">' . esc_html( $article->title ) . '</a> <span class="description">' . esc_html( $article->publisher . ' · ' . self::when( (int) ( $article->published_at ?: $article->first_seen_at ) ) ) . '</span></li>';
			}
			echo '</ul></details></td><td>' . (int) $event->publisher_count . '</td><td>' . (int) $event->article_count . '</td><td>' . esc_html( self::when( (int) $event->first_at ) ) . '</td><td>' . esc_html( self::when( (int) $event->last_at ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
