<?php
/**
 * Hint in an event post: which official alert source confirmed the event.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the official confirmation of an event to its post.
 */
final class Confirmations {

	/**
	 * Hooks the hint into the post content.
	 */
	public static function register(): void {
		add_filter( 'the_content', array( self::class, 'on_content' ), 6 );
	}

	/**
	 * Appends the hint to the report of an event post.
	 *
	 * Read at render time, so a confirmation shows up without republishing.
	 *
	 * @param string $content Post content.
	 */
	public static function on_content( $content ) {
		if ( ! is_string( $content ) || ! str_contains( $content, 'fc-report' ) ) {
			return $content;
		}
		$event_id = (int) get_post_meta( (int) get_the_ID(), '_fc_event_id', true );
		if ( ! $event_id ) {
			return $content;
		}
		$rows = Store::confirmations_of( array( $event_id ) );
		return self::inject( (string) $content, self::html( $rows[ $event_id ] ?? array() ) );
	}

	/**
	 * Puts the hint inside the report, so it shares its colours.
	 *
	 * @param string $content Report HTML.
	 * @param string $html    Hint HTML, empty for none.
	 */
	public static function inject( string $content, string $html ): string {
		if ( '' === $html ) {
			return $content;
		}
		$close = strrpos( $content, '</div>' );
		if ( false === $close ) {
			return $content . $html;
		}
		return substr( $content, 0, $close ) . $html . substr( $content, $close );
	}

	/**
	 * One line naming the official sources that confirmed the event.
	 *
	 * @param array<int,array<string,mixed>|object> $rows Alert articles of the event.
	 */
	public static function html( array $rows ): string {
		$names = array();
		foreach ( $rows as $row ) {
			$row       = (array) $row;
			$publisher = (string) ( $row['publisher'] ?? '' );
			if ( '' === $publisher || isset( $names[ $publisher ] ) ) {
				continue;
			}
			$name = esc_html( $publisher );
			$url  = (string) ( $row['url'] ?? '' );
			if ( '' !== $url ) {
				$name = '<a href="' . esc_url( $url ) . '" rel="nofollow noopener">' . $name . '</a>';
			}
			$names[ $publisher ] = $name;
		}
		if ( ! $names ) {
			return '';
		}
		return '<p class="fc-confirmed"><strong>' . sprintf(
			/* translators: %s: official source or list of sources */
			esc_html__( 'Official confirmation by %s', 'cross-source-fact-check' ),
			implode( ', ', array_values( $names ) )
		) . '</strong></p>';
	}
}
