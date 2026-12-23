<?php
/**
 * Anchors: secured sources and official sources from the authority feeds, and
 * the evidence check for findings of the external search.
 *
 * An anchor counts as the main evidence for a claim. There are two kinds: a
 * source an administrator classified as secured (with a reason), and an
 * official source from the authority feed lists shipped with the plugin.
 *
 * A finding of the external evidence search counts as evidence only when the
 * plugin has stored the text itself and the quote of the hit occurs verbatim in
 * that stored text. Paywall and consent pages never count, so no barrier is
 * bypassed.
 *
 * @package Factchecker
 */

namespace Factchecker\Check;

use Factchecker\Data\Store;
use Factchecker\Fetch\FullText;
use Factchecker\Sources\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a source is an anchor and why.
 */
final class Anchor {

	/**
	 * Catalog lists with official authority feeds.
	 */
	private const OFFICIAL_LISTS = array( 'official-core', 'official-more' );

	/**
	 * Official feed addresses with their catalog entries, built once.
	 *
	 * @var array<string,array<string,mixed>>|null
	 */
	private static ?array $official = null;

	/**
	 * Whether a source is an anchor.
	 *
	 * @param mixed $source Source id, post object or source array.
	 */
	public static function is_anchor( $source ): bool {
		return self::classify( $source )['anchor'];
	}

	/**
	 * Reason why a source is an anchor; empty for a source that is none.
	 *
	 * @param mixed $source Source id, post object or source array.
	 */
	public static function reason( $source ): string {
		return self::classify( $source )['reason'];
	}

	/**
	 * Anchor decision with its kind ("secured", "official" or "") and reason.
	 *
	 * @param mixed $source Source id, post object or source array.
	 * @return array{anchor:bool,kind:string,reason:string}
	 */
	public static function classify( $source ): array {
		$fields = self::fields( $source );
		if ( $fields['secured'] ) {
			$reason = $fields['note'];
			if ( '' === $reason ) {
				$reason = __( 'Classified as secured by an administrator.', 'cross-source-fact-check' );
			}
			return array(
				'anchor' => true,
				'kind'   => 'secured',
				'reason' => $reason,
			);
		}
		$entry = self::official_entry( $fields['feed_url'] );
		if ( null !== $entry || 'official' === $fields['genre'] ) {
			$reason = (string) ( $entry['settings']['reliability_note'] ?? '' );
			if ( '' === $reason ) {
				/* translators: %s: name of the authority or institution */
				$reason = sprintf( __( 'Official source from the authority feeds: %s', 'cross-source-fact-check' ), self::label( $entry, $fields ) );
			}
			return array(
				'anchor' => true,
				'kind'   => 'official',
				'reason' => $reason,
			);
		}
		return array(
			'anchor' => false,
			'kind'   => '',
			'reason' => '',
		);
	}

	/**
	 * Whether a source was classified as secured by an administrator.
	 *
	 * @param mixed $source Source id, post object or source array.
	 */
	public static function is_secured( $source ): bool {
		return self::fields( $source )['secured'];
	}

	/**
	 * Whether a source is an official source from the authority feeds.
	 *
	 * @param mixed $source Source id, post object or source array.
	 */
	public static function is_official( $source ): bool {
		$fields = self::fields( $source );
		return null !== self::official_entry( $fields['feed_url'] ) || 'official' === $fields['genre'];
	}

	/**
	 * Evidence from a finding of the external search, or the reason it is none.
	 *
	 * The finding counts only when the store returned an id, the stored row
	 * carries a text the plugin fetched itself (text_origin external_search),
	 * the text is no paywall or consent page and the quote occurs verbatim in
	 * the stored text.
	 *
	 * @param int                      $article_id Id the store returned for the text.
	 * @param string                   $quote      Quote of the hit.
	 * @param array<string,mixed>|null $stored     Stored row with title, text and text_origin; null reads it by id.
	 * @return array{evidence:array{source_id:int,stance:string,quote:string}|null,reason:string}
	 */
	public static function evidence( int $article_id, string $quote, ?array $stored = null ): array {
		$quote = trim( $quote );
		if ( 0 >= $article_id ) {
			return self::no_evidence( 'not_stored' );
		}
		if ( null === $stored ) {
			$stored = Store::article( $article_id );
		}
		$text = is_array( $stored ) ? (string) ( $stored['text'] ?? '' ) : '';
		if ( '' === trim( $text ) || ExternalSearch::ORIGIN !== (string) ( $stored['text_origin'] ?? '' ) ) {
			return self::no_evidence( 'not_stored' );
		}
		$barrier = FullText::barrier( array(), $text );
		if ( null !== $barrier ) {
			return self::no_evidence( $barrier );
		}
		$source = array(
			'title' => (string) ( $stored['title'] ?? '' ),
			'text'  => $text,
		);
		if ( ! Checker::quote_found( $quote, $source ) ) {
			return self::no_evidence( 'quote' );
		}
		return array(
			'evidence' => array(
				'source_id' => $article_id,
				'stance'    => ExternalSearch::STANCE,
				'quote'     => $quote,
			),
			'reason'   => '',
		);
	}

	/**
	 * Empty evidence result with its reason: not_stored, quote, paywall or consent_or_login.
	 *
	 * @param string $reason Reason code.
	 * @return array{evidence:null,reason:string}
	 */
	private static function no_evidence( string $reason ): array {
		return array(
			'evidence' => null,
			'reason'   => $reason,
		);
	}

	/**
	 * Official feed addresses with their catalog entries.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function official_feeds(): array {
		if ( null === self::$official ) {
			self::$official = array();
			foreach ( self::OFFICIAL_LISTS as $id ) {
				foreach ( Catalog::entries( $id ) as $entry ) {
					self::$official[ self::url_key( (string) $entry['feed_url'] ) ] = $entry;
				}
			}
		}
		return self::$official;
	}

	/**
	 * Catalog entry of an official feed address.
	 *
	 * @param string $feed_url Feed address.
	 * @return array<string,mixed>|null
	 */
	private static function official_entry( string $feed_url ): ?array {
		if ( '' === $feed_url ) {
			return null;
		}
		return self::official_feeds()[ self::url_key( $feed_url ) ] ?? null;
	}

	/**
	 * Comparison key of a feed address: lower-case scheme and host, no trailing
	 * slash in the path, query kept.
	 *
	 * @param string $url Feed address.
	 */
	private static function url_key( string $url ): string {
		$url   = trim( $url );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return rtrim( $url, '/' );
		}
		return strtolower( (string) ( $parts['scheme'] ?? '' ) ) . '://'
			. strtolower( (string) $parts['host'] )
			. ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' )
			. rtrim( (string) ( $parts['path'] ?? '' ), '/' )
			. ( isset( $parts['query'] ) ? '?' . (string) $parts['query'] : '' );
	}

	/**
	 * Name of an official source for a reason.
	 *
	 * @param array<string,mixed>|null $entry  Catalog entry, if the feed is listed.
	 * @param array<string,mixed>      $fields Fields of the source.
	 */
	private static function label( ?array $entry, array $fields ): string {
		$label = (string) ( $entry['settings']['owner'] ?? '' );
		if ( '' === $label ) {
			$label = (string) ( $entry['title'] ?? '' );
		}
		if ( '' === $label ) {
			$label = $fields['title'];
		}
		if ( '' === $label ) {
			$parts = wp_parse_url( $fields['feed_url'] );
			$label = is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';
		}
		return '' !== $label ? $label : __( 'authority', 'cross-source-fact-check' );
	}

	/**
	 * Normalized fields of a source: id, feed address, secured flag, genre,
	 * reason note and name.
	 *
	 * @param mixed $source Source id, post object or source array.
	 * @return array{source_id:int,feed_url:string,secured:bool,genre:string,note:string,title:string}
	 */
	private static function fields( $source ): array {
		$fields = array(
			'source_id' => 0,
			'feed_url'  => '',
			'secured'   => false,
			'genre'     => '',
			'note'      => '',
			'title'     => '',
		);
		if ( is_numeric( $source ) ) {
			$fields['source_id'] = (int) $source;
		} elseif ( is_object( $source ) ) {
			$fields['source_id'] = (int) ( $source->ID ?? $source->id ?? 0 );
		} elseif ( is_array( $source ) ) {
			$settings            = (array) ( $source['settings'] ?? array() );
			$fields['source_id'] = (int) ( $source['source_id'] ?? $source['id'] ?? 0 );
			$fields['feed_url']  = (string) ( $source['feed_url'] ?? '' );
			$fields['genre']     = (string) ( $source['genre'] ?? $settings['genre'] ?? '' );
			$fields['note']      = (string) ( $source['reliability_note'] ?? $source['reason'] ?? $settings['reliability_note'] ?? '' );
			$fields['title']     = (string) ( $source['title'] ?? $source['publisher'] ?? '' );
			if ( array_key_exists( 'secured', $source ) ) {
				$fields['secured'] = (bool) $source['secured'];
			} elseif ( isset( $source['reliability'] ) || isset( $settings['reliability'] ) ) {
				$fields['secured'] = 'secured' === ( $source['reliability'] ?? $settings['reliability'] );
			}
		}
		if ( 0 < $fields['source_id'] && function_exists( 'get_post_meta' ) ) {
			$id                = $fields['source_id'];
			$fields['secured'] = $fields['secured'] || 'secured' === get_post_meta( $id, 'fc_reliability', true );
			if ( '' === $fields['note'] ) {
				$fields['note'] = (string) get_post_meta( $id, 'fc_reliability_note', true );
			}
			if ( '' === $fields['feed_url'] ) {
				$fields['feed_url'] = (string) get_post_meta( $id, 'fc_feed_url', true );
			}
			if ( '' === $fields['genre'] ) {
				$fields['genre'] = (string) get_post_meta( $id, 'fc_genre', true );
			}
		}
		return $fields;
	}
}
