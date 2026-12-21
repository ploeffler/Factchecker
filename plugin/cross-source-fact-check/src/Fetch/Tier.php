<?php
/**
 * How much of an article was available: full text, teaser or metadata only.
 * Derived from the stored text and its origin, no paywall is bypassed.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch;

defined( 'ABSPATH' ) || exit;

/**
 * Availability tier of one article.
 */
final class Tier {

	public const FULL   = 'full';
	public const TEASER = 'teaser';
	public const META   = 'meta';

	private const MIN_TEASER_CHARS = 40;

	/**
	 * Tier of an article.
	 *
	 * @param string $origin Text origin: rss, linked_article or meta.
	 * @param string $title  Headline.
	 * @param string $text   Stored text.
	 */
	public static function of( string $origin, string $title, string $text ): string {
		$text = trim( $text );
		if ( in_array( $origin, array( 'linked_article', 'connector_article' ), true ) && '' !== $text ) {
			return self::FULL;
		}
		if ( 'meta' === $origin && mb_strlen( $text ) >= self::MIN_TEASER_CHARS ) {
			return self::TEASER;
		}
		if ( FullText::usable( $title, $text ) ) {
			return self::FULL;
		}
		return mb_strlen( $text ) >= self::MIN_TEASER_CHARS ? self::TEASER : self::META;
	}

	/**
	 * Labels of the tiers.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			self::FULL   => __( 'full text', 'cross-source-fact-check' ),
			self::TEASER => __( 'teaser only', 'cross-source-fact-check' ),
			self::META   => __( 'metadata only', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Counts of tiers over articles.
	 *
	 * @param array<int,array<string,mixed>|object> $rows Articles with text_origin, title, text.
	 * @return array<string,int>
	 */
	public static function counts( array $rows ): array {
		$counts = array(
			self::FULL   => 0,
			self::TEASER => 0,
			self::META   => 0,
		);
		foreach ( $rows as $row ) {
			$row = (array) $row;
			++$counts[ self::of( (string) ( $row['text_origin'] ?? 'rss' ), (string) ( $row['title'] ?? '' ), (string) ( $row['text'] ?? '' ) ) ];
		}
		return $counts;
	}

	/**
	 * Basis of a whole event: full when at least one source gave its full text,
	 * else teaser (some teaser) or meta.
	 *
	 * @param string[] $tiers Tier of each source.
	 */
	public static function basis( array $tiers ): string {
		if ( ! $tiers || in_array( self::FULL, $tiers, true ) ) {
			return self::FULL;
		}
		return in_array( self::TEASER, $tiers, true ) ? self::TEASER : self::META;
	}

	/**
	 * Short notice for the top of a post and its excerpt; empty with a full text.
	 *
	 * @param string $basis Result of basis().
	 */
	public static function basis_notice( string $basis ): string {
		if ( self::TEASER === $basis ) {
			return __( 'Only teasers evaluated', 'cross-source-fact-check' );
		}
		if ( self::META === $basis ) {
			return __( 'Only metadata evaluated', 'cross-source-fact-check' );
		}
		return '';
	}

	/**
	 * Sentence for a post: which sources only gave a teaser or metadata.
	 *
	 * @param array<int,array<string,mixed>> $sources Sources with publisher and tier.
	 */
	public static function note( array $sources ): string {
		$teaser = array();
		$meta   = array();
		foreach ( $sources as $source ) {
			if ( self::TEASER === ( $source['tier'] ?? '' ) ) {
				$teaser[] = (string) $source['publisher'];
			} elseif ( self::META === ( $source['tier'] ?? '' ) ) {
				$meta[] = (string) $source['publisher'];
			}
		}
		$parts = array();
		if ( $teaser ) {
			/* translators: %s: list of outlets */
			$parts[] = sprintf( __( 'Only a teaser was available from: %s.', 'cross-source-fact-check' ), implode( ', ', $teaser ) );
		}
		if ( $meta ) {
			/* translators: %s: list of outlets */
			$parts[] = sprintf( __( 'Only metadata (headline, date) was available from: %s.', 'cross-source-fact-check' ), implode( ', ', $meta ) );
		}
		return implode( ' ', $parts );
	}
}
