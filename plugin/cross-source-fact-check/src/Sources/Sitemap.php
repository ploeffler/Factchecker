<?php
/**
 * Sitemaps and news sitemaps as a source of article addresses.
 *
 * @package Factchecker
 */

namespace Factchecker\Sources;

use DOMDocument;
use Factchecker\Fetch\Url;

/**
 * Pure parsers for sitemap files and robots.txt sitemap entries.
 */
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property names.
final class Sitemap {

	/**
	 * Well-known sitemap locations, tried when robots.txt names none.
	 *
	 * @param string $site Any address of the site.
	 * @return string[]
	 */
	public static function known_paths( string $site ): array {
		$origin = self::origin( $site );
		if ( '' === $origin ) {
			return array();
		}
		return array(
			$origin . '/news-sitemap.xml',
			$origin . '/sitemap-news.xml',
			$origin . '/sitemap_news.xml',
			$origin . '/sitemap.xml',
			$origin . '/sitemap_index.xml',
		);
	}

	/**
	 * Scheme and host of an address.
	 *
	 * @param string $url Address.
	 */
	public static function origin( string $url ): string {
		$p = wp_parse_url( $url );
		if ( empty( $p['host'] ) || ! in_array( $p['scheme'] ?? '', array( 'http', 'https' ), true ) ) {
			return '';
		}
		return $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}

	/**
	 * Sitemap addresses a robots.txt announces.
	 *
	 * @param string $robots robots.txt content.
	 * @return string[]
	 */
	public static function from_robots( string $robots ): array {
		preg_match_all( '/^\s*sitemap\s*:\s*(\S+)/im', $robots, $m );
		return array_values( array_unique( array_filter( $m[1], static fn( string $u ): bool => (bool) preg_match( '#^https?://#i', $u ) ) ) );
	}

	/**
	 * Whether a body looks like a sitemap or sitemap index.
	 *
	 * @param string $body Response body.
	 */
	public static function is_sitemap( string $body ): bool {
		return (bool) preg_match( '/<(?:urlset|sitemapindex)\b/i', substr( $body, 0, 4096 ) );
	}

	/**
	 * Reads a sitemap: a list of articles, or a list of further sitemaps.
	 *
	 * @param string $xml  Sitemap text.
	 * @param string $base Address of the sitemap (relative addresses and same-site check).
	 * @return array{index:string[],entries:array<int,array{url:string,title:string,published:int}>}
	 */
	public static function parse( string $xml, string $base = '' ): array {
		$out      = array(
			'index'   => array(),
			'entries' => array(),
		);
		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$ok       = $dom->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $ok ) {
			return $out;
		}
		foreach ( $dom->getElementsByTagName( 'sitemap' ) as $node ) {
			$loc = self::child( $node, 'loc' );
			if ( preg_match( '#^https?://#i', $loc ) ) {
				$out['index'][] = $loc;
			}
		}
		foreach ( $dom->getElementsByTagName( 'url' ) as $node ) {
			$loc = self::child( $node, 'loc' );
			if ( ! preg_match( '#^https?://#i', $loc ) || ( '' !== $base && ! Url::same_site( $base, $loc ) ) ) {
				continue;
			}
			$date             = self::child( $node, 'publication_date' ) ?: self::child( $node, 'lastmod' );
			$out['entries'][] = array(
				'url'       => $loc,
				'title'     => trim( (string) preg_replace( '/\s+/u', ' ', self::child( $node, 'title' ) ) ),
				'published' => '' === $date ? 0 : max( 0, (int) strtotime( $date ) ),
			);
		}
		usort( $out['entries'], static fn( array $a, array $b ): int => $b['published'] <=> $a['published'] );
		return $out;
	}

	/**
	 * Text of the first descendant with a local name, whatever its namespace.
	 *
	 * @param \DOMElement $node Element.
	 * @param string      $name Local name.
	 */
	private static function child( \DOMElement $node, string $name ): string {
		foreach ( $node->getElementsByTagName( '*' ) as $child ) {
			if ( $child->localName === $name ) {
				return trim( (string) $child->textContent );
			}
		}
		return '';
	}
}
