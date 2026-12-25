<?php
/**
 * Accordions of one event for the focus list: the reports the existing
 * grouping assigned to the event and the claims with evidence, as
 * details/summary without JavaScript. The summary is only an opening symbol;
 * its accessible name says what it opens. Empty when there is nothing to show.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

use Factchecker\Check\Rating;
use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the report and claim accordions of one event.
 */
final class EventAccordion {

	/**
	 * Both accordions of one event, each one only when it has content.
	 *
	 * @param int $event_id Event id.
	 */
	public static function render( int $event_id ): string {
		if ( $event_id < 1 ) {
			return '';
		}
		$articles = Store::articles_of( array( $event_id ) )[ $event_id ] ?? array();
		$claims   = Store::claims_of( array( $event_id ) )[ $event_id ] ?? array();
		$html     = self::messages_from( $articles ) . self::claims_from( $claims, $articles );
		return '' === $html ? '' : '<div class="fc-accordions">' . $html . '</div>';
	}

	/**
	 * Accordion with the reports of the event, in the order given.
	 *
	 * @param array<int,object|array<string,mixed>> $articles Articles of the event.
	 */
	public static function messages_from( array $articles ): string {
		$items = '';
		$count = 0;
		foreach ( $articles as $article ) {
			$title     = self::field( $article, 'title' );
			$url       = self::field( $article, 'url' );
			$publisher = self::field( $article, 'publisher' );
			if ( '' === $title && '' === $url ) {
				continue;
			}
			$name   = '' !== $title ? $title : $publisher;
			$items .= '<li>' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '" rel="nofollow noopener">' . esc_html( $name ) . '</a>' : '<span>' . esc_html( $name ) . '</span>' );
			if ( '' !== $publisher && $publisher !== $name ) {
				$items .= ' <span class="fc-accordion__meta">' . esc_html( $publisher ) . '</span>';
			}
			$items .= '</li>';
			++$count;
		}
		if ( 0 === $count ) {
			return '';
		}
		$label = sprintf(
			/* translators: %d: number of reports of an event. */
			_n( 'Show %d report', 'Show %d reports', $count, 'cross-source-fact-check' ),
			$count
		);
		return '<details class="fc-accordion fc-accordion--messages"><summary aria-label="' . esc_attr( $label ) . '"></summary><ul>' . $items . '</ul></details>';
	}

	/**
	 * Accordion with the claims that have a quoted evidence; claims without
	 * evidence are left out. Evidence links to its article when the article is
	 * one of the given ones.
	 *
	 * @param array<int,object|array<string,mixed>> $claims   Claims of the event.
	 * @param array<int,object|array<string,mixed>> $articles Articles of the event, for the evidence links.
	 */
	public static function claims_from( array $claims, array $articles = array() ): string {
		$by_id = array();
		foreach ( $articles as $article ) {
			$id = (int) self::field( $article, 'id' );
			if ( $id > 0 ) {
				$by_id[ $id ] = $article;
			}
		}
		$items = '';
		$count = 0;
		foreach ( $claims as $claim ) {
			$evidence = self::evidence( $claim, $by_id );
			if ( '' === $evidence ) {
				continue;
			}
			$text   = self::field( $claim, 'claim' );
			$rating = Rating::label( self::field( $claim, 'rating' ) );
			$items .= '<li><span class="fc-accordion__claim">' . esc_html( $text ) . '</span>';
			if ( '' !== $rating ) {
				$items .= ' <span class="fc-accordion__rating">' . esc_html( $rating ) . '</span>';
			}
			$items .= '<ul class="fc-accordion__evidence">' . $evidence . '</ul></li>';
			++$count;
		}
		if ( 0 === $count ) {
			return '';
		}
		$label = sprintf(
			/* translators: %d: number of claims with evidence of an event. */
			_n( 'Show %d claim with evidence', 'Show %d claims with evidence', $count, 'cross-source-fact-check' ),
			$count
		);
		return '<details class="fc-accordion fc-accordion--claims"><summary aria-label="' . esc_attr( $label ) . '"></summary><ul>' . $items . '</ul></details>';
	}

	/**
	 * Quoted evidence of one claim as list items; empty without a quote.
	 *
	 * @param object|array<string,mixed>            $claim Claim with evidence.
	 * @param array<int,object|array<string,mixed>> $by_id Articles by id.
	 */
	private static function evidence( $claim, array $by_id ): string {
		$stances = self::stances();
		$list    = is_object( $claim ) ? ( $claim->evidence ?? array() ) : ( $claim['evidence'] ?? array() );
		$items   = '';
		foreach ( (array) $list as $item ) {
			$quote = trim( self::field( $item, 'quote' ) );
			if ( '' === $quote ) {
				continue;
			}
			$stance    = self::field( $item, 'stance' );
			$article   = $by_id[ (int) self::field( $item, 'article_id' ) ] ?? null;
			$publisher = null === $article ? '' : self::field( $article, 'publisher' );
			$url       = null === $article ? '' : self::field( $article, 'url' );
			$items    .= '<li>' . ( isset( $stances[ $stance ] ) ? esc_html( $stances[ $stance ] ) . ': ' : '' );
			if ( '' !== $publisher ) {
				$items .= '<strong>' . esc_html( $publisher ) . '</strong> ';
			}
			$items .= '<q>' . esc_html( $quote ) . '</q>';
			if ( '' !== $url ) {
				$items .= ' <a href="' . esc_url( $url ) . '" rel="nofollow noopener">' . esc_html__( 'Article', 'cross-source-fact-check' ) . '</a>';
			}
			$items .= '</li>';
		}
		return $items;
	}

	/**
	 * Stances of the evidence with their label.
	 *
	 * @return array<string,string>
	 */
	private static function stances(): array {
		return array(
			'stuetzt'      => __( 'supports', 'cross-source-fact-check' ),
			'teilweise'    => __( 'partly supports', 'cross-source-fact-check' ),
			'widerspricht' => __( 'contradicts', 'cross-source-fact-check' ),
		);
	}

	/**
	 * A text field of a row that may be an object or an array.
	 *
	 * @param object|array<string,mixed> $row Row.
	 * @param string                     $key Field name.
	 */
	private static function field( $row, string $key ): string {
		if ( is_object( $row ) ) {
			return (string) ( $row->$key ?? '' );
		}
		if ( is_array( $row ) ) {
			return (string) ( $row[ $key ] ?? '' );
		}
		return '';
	}
}
