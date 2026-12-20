<?php
/**
 * Reads OPML lists and finds feeds behind ordinary web pages.
 *
 * @package Factchecker
 */

namespace Factchecker\Sources;

use DOMDocument;
use Factchecker\Fetch\Url;

/**
 * Pure parsers for source import.
 */
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property names.
final class Discovery {

	/**
	 * Feeds of an OPML document, in order, without duplicates.
	 *
	 * @param string $xml OPML text.
	 * @return array<int,array{feed_url:string,title:string,site_url:string,folder:string}>
	 */
	public static function opml( string $xml ): array {
		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$ok       = $dom->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $ok ) {
			return array();
		}
		$feeds = array();
		foreach ( $dom->getElementsByTagName( 'outline' ) as $outline ) {
			$url = trim( $outline->getAttribute( 'xmlUrl' ) );
			if ( '' === $url || ! preg_match( '#^https?://#i', $url ) || isset( $feeds[ $url ] ) ) {
				continue;
			}
			$feeds[ $url ] = array(
				'feed_url' => $url,
				'title'    => trim( $outline->getAttribute( 'title' ) ?: $outline->getAttribute( 'text' ) ),
				'site_url' => trim( $outline->getAttribute( 'htmlUrl' ) ),
				'folder'   => self::folder_of( $outline ),
			);
		}
		return array_values( $feeds );
	}

	/**
	 * Name of the nearest enclosing outline without feed address (the OPML folder).
	 *
	 * @param \DOMElement $outline Feed outline.
	 */
	private static function folder_of( \DOMElement $outline ): string {
		for ( $parent = $outline->parentNode; $parent instanceof \DOMElement && 'outline' === $parent->tagName; $parent = $parent->parentNode ) {
			if ( '' === trim( $parent->getAttribute( 'xmlUrl' ) ) ) {
				return trim( $parent->getAttribute( 'title' ) ?: $parent->getAttribute( 'text' ) );
			}
		}
		return '';
	}

	/**
	 * Whether a response body is an RSS, Atom or RDF feed.
	 *
	 * @param string $body Response body.
	 */
	public static function is_feed( string $body ): bool {
		return (bool) preg_match( '/^\s*(?:<\?xml[^>]*>\s*)?(?:<!--.*?-->\s*|<\?xml-stylesheet[^>]*>\s*)*<(?:rss|feed|rdf:RDF)\b/is', substr( $body, 0, 4096 ) );
	}

	/**
	 * Feed links a page announces with link rel="alternate".
	 *
	 * @param string $html Page.
	 * @param string $base Page URL.
	 * @return array<int,array{feed_url:string,title:string}>
	 */
	public static function feed_links( string $html, string $base ): array {
		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8">' . substr( $html, 0, 500000 ), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$found = array();
		foreach ( $dom->getElementsByTagName( 'link' ) as $link ) {
			$rel  = explode( ' ', strtolower( $link->getAttribute( 'rel' ) ) );
			$type = strtolower( trim( $link->getAttribute( 'type' ) ) );
			if ( ! in_array( 'alternate', $rel, true ) || ! in_array( $type, array( 'application/rss+xml', 'application/atom+xml', 'application/rdf+xml', 'application/feed+json' ), true ) ) {
				continue;
			}
			$url = Url::absolute( $base, $link->getAttribute( 'href' ) );
			if ( preg_match( '#^https?://#i', $url ) && ! isset( $found[ $url ] ) ) {
				$found[ $url ] = array(
					'feed_url' => $url,
					'title'    => trim( $link->getAttribute( 'title' ) ),
				);
			}
		}
		return array_values( $found );
	}

	/**
	 * Well-known feed addresses to try when a page announces none.
	 *
	 * @param string $page Any address of the site.
	 * @return string[]
	 */
	public static function feed_paths( string $page ): array {
		$origin = Sitemap::origin( $page );
		if ( '' === $origin ) {
			return array();
		}
		return array_map( static fn( string $path ): string => $origin . $path, array( '/feed', '/rss', '/rss.xml', '/atom.xml', '/index.xml', '/feed.xml' ) );
	}

	/**
	 * URLs from free text: one per line, or separated by spaces or commas.
	 *
	 * @param string $text Input.
	 * @return string[]
	 */
	public static function urls( string $text ): array {
		preg_match_all( '#https?://[^\s,<>"\']+#i', $text, $m );
		return array_values( array_unique( $m[0] ) );
	}
}
