<?php
/**
 * Post content for an event: summary, check status, statements with their
 * rating and verbatim evidence, coverage, conflicts and source list.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Check\Rating;

/**
 * Builds post HTML (block markup) from prepared event data.
 */
final class Renderer {

	/**
	 * Renders the post body.
	 *
	 * Data keys: summary, rating, status (new, checked, held), claims (text,
	 * rating, flags, evidence: publisher, stance, quote, url), coverage
	 * (media, secured, owners, countries, independent), conflicts (strings),
	 * articles (publisher, title, url, time), previous (url, title).
	 *
	 * @param array<string,mixed> $data Event data.
	 */
	public static function render( array $data ): string {
		$out = array();
		if ( ! empty( $data['previous'] ) ) {
			$out[] = self::paragraph( '<em>' . esc_html__( 'Continued from:', 'cross-source-fact-check' ) . ' <a href="' . esc_url( $data['previous']['url'] ) . '">' . esc_html( $data['previous']['title'] ) . '</a></em>' );
		}
		if ( '' !== (string) ( $data['summary'] ?? '' ) ) {
			$out[] = self::paragraph( esc_html( $data['summary'] ) );
		}
		$out[] = self::paragraph( '<strong>' . esc_html( self::status_line( $data ) ) . '</strong>', 'fc-status fc-rating-' . sanitize_html_class( (string) ( $data['rating'] ?? 'none' ) ) );
		foreach ( (array) ( $data['conflicts'] ?? array() ) as $conflict ) {
			$out[] = self::paragraph( esc_html( $conflict ), 'fc-conflict' );
		}
		$claims = (array) ( $data['claims'] ?? array() );
		if ( $claims ) {
			$out[] = self::heading( __( 'Claims and evidence', 'cross-source-fact-check' ) );
			$items = array();
			foreach ( $claims as $claim ) {
				$item = '<strong>' . esc_html( Rating::label( (string) $claim['rating'] ) ) . ':</strong> ' . esc_html( $claim['text'] );
				foreach ( (array) ( $claim['flags'] ?? array() ) as $flag ) {
					$item .= ' <em>(' . esc_html( self::flag( $flag ) ) . ')</em>';
				}
				$quotes = array();
				foreach ( (array) ( $claim['evidence'] ?? array() ) as $e ) {
					$verb     = 'widerspricht' === $e['stance'] ? __( 'contradicts', 'cross-source-fact-check' ) : __( 'supports', 'cross-source-fact-check' );
					$quotes[] = '<li>' . ( '' !== (string) ( $e['url'] ?? '' ) ? '<a href="' . esc_url( $e['url'] ) . '">' . esc_html( $e['publisher'] ) . '</a>' : esc_html( $e['publisher'] ) ) . ' ' . esc_html( $verb ) . ': ' . esc_html( sprintf( /* translators: %s: quoted text */ __( '"%s"', 'cross-source-fact-check' ), $e['quote'] ) ) . '</li>';
				}
				if ( $quotes ) {
					$item .= '<ul>' . implode( '', $quotes ) . '</ul>';
				}
				$items[] = '<li>' . $item . '</li>';
			}
			$out[] = "<!-- wp:list {\"ordered\":true} -->\n<ol class=\"fc-claims\">" . implode( '', $items ) . "</ol>\n<!-- /wp:list -->";
		}
		$coverage = self::coverage_line( (array) ( $data['coverage'] ?? array() ) );
		if ( '' !== $coverage ) {
			$out[] = self::heading( __( 'Coverage', 'cross-source-fact-check' ) );
			$out[] = self::paragraph( esc_html( $coverage ) );
		}
		$articles = (array) ( $data['articles'] ?? array() );
		if ( $articles ) {
			$out[] = self::heading( __( 'Sources', 'cross-source-fact-check' ) );
			$items = array();
			foreach ( $articles as $a ) {
				$items[] = '<li><a href="' . esc_url( $a['url'] ) . '" rel="nofollow noopener">' . esc_html( $a['title'] ) . '</a> – ' . esc_html( $a['publisher'] ) . ( '' !== (string) ( $a['time'] ?? '' ) ? ', ' . esc_html( $a['time'] ) : '' ) . '</li>';
			}
			$out[] = "<!-- wp:list -->\n<ul class=\"fc-sources\">" . implode( '', $items ) . "</ul>\n<!-- /wp:list -->";
		}
		$out[] = self::paragraph( '<small>' . esc_html__( 'Automatic consistency and evidence check across the sources listed, not an independent determination of truth.', 'cross-source-fact-check' ) . '</small>', 'fc-disclaimer' );
		return implode( "\n\n", $out ) . "\n";
	}

	/**
	 * One line about the check state.
	 *
	 * @param array<string,mixed> $data Event data.
	 */
	public static function status_line( array $data ): string {
		$status = (string) ( $data['status'] ?? '' );
		if ( 'held' === $status ) {
			return __( 'Check held: the evidence could not be found verbatim in the sources.', 'cross-source-fact-check' );
		}
		if ( 'checked' !== $status || '' === (string) ( $data['rating'] ?? '' ) ) {
			return __( 'Check in progress.', 'cross-source-fact-check' );
		}
		/* translators: %s: rating */
		return sprintf( __( 'Rating: %s', 'cross-source-fact-check' ), Rating::label( (string) $data['rating'] ) );
	}

	/**
	 * Coverage as one line, e.g. "3 Medien · 1 gesicherte Quelle · Eigentümer: … · Länder: AT, DE".
	 *
	 * @param array<string,mixed> $c Coverage.
	 */
	public static function coverage_line( array $c ): string {
		if ( empty( $c['media'] ) ) {
			return '';
		}
		/* translators: %d: number of media */
		$parts = array( sprintf( _n( '%d outlet', '%d outlets', (int) $c['media'], 'cross-source-fact-check' ), (int) $c['media'] ) );
		if ( ! empty( $c['independent'] ) && (int) $c['independent'] < (int) $c['media'] ) {
			/* translators: %d: number of independent texts */
			$parts[] = sprintf( __( '%d independent texts', 'cross-source-fact-check' ), (int) $c['independent'] );
		}
		if ( ! empty( $c['secured'] ) ) {
			/* translators: %d: number of secured sources */
			$parts[] = sprintf( _n( '%d secured source', '%d secured sources', (int) $c['secured'], 'cross-source-fact-check' ), (int) $c['secured'] );
		}
		if ( ! empty( $c['owners'] ) ) {
			/* translators: %s: owners */
			$parts[] = sprintf( __( 'Owners: %s', 'cross-source-fact-check' ), implode( ', ', $c['owners'] ) );
		}
		if ( ! empty( $c['countries'] ) ) {
			/* translators: %s: countries */
			$parts[] = sprintf( __( 'Countries: %s', 'cross-source-fact-check' ), implode( ', ', $c['countries'] ) );
		}
		if ( count( (array) ( $c['owners'] ?? array() ) ) === 1 && (int) $c['media'] > 1 ) {
			$parts[] = __( 'all sources belong to one owner', 'cross-source-fact-check' );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Text of a claim flag.
	 *
	 * @param string $flag Flag key.
	 */
	public static function flag( string $flag ): string {
		$labels = array(
			'contradicts_secured'     => __( 'other media contradict the secured source', 'cross-source-fact-check' ),
			'contradicted_by_secured' => __( 'a secured source contradicts', 'cross-source-fact-check' ),
		);
		return $labels[ $flag ] ?? $flag;
	}

	/**
	 * Paragraph block.
	 *
	 * @param string $html      Inner HTML (escaped).
	 * @param string $css_class CSS class.
	 */
	private static function paragraph( string $html, string $css_class = '' ): string {
		$attr = '' === $css_class ? '' : ' {"className":"' . esc_attr( $css_class ) . '"}';
		$cls  = '' === $css_class ? '' : ' class="' . esc_attr( $css_class ) . '"';
		return "<!-- wp:paragraph{$attr} -->\n<p{$cls}>{$html}</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * Heading block (h2).
	 *
	 * @param string $text Text.
	 */
	private static function heading( string $text ): string {
		return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . esc_html( $text ) . "</h2>\n<!-- /wp:heading -->";
	}
}
