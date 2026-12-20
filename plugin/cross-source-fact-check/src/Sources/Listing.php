<?php
/**
 * Article links from the front page of a site without a feed, with selection
 * rules per source.
 *
 * @package Factchecker
 */

namespace Factchecker\Sources;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Factchecker\Fetch\Url;

/**
 * Pure link extraction.
 */
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property names.
final class Listing {

	public const DEFAULT_MIN_TITLE = 25;
	private const MAX_LINKS        = 60;

	/**
	 * Parses the rules of a source, one per line: "pattern: /news/",
	 * "exclude: /tag/", "selector: main a", "min_title: 30". Lines with # are comments.
	 *
	 * @param string $text Rules.
	 * @return array{pattern:string[],exclude:string[],selector:string,min_title:int}
	 */
	public static function rules( string $text ): array {
		$rules = array(
			'pattern'   => array(),
			'exclude'   => array(),
			'selector'  => '',
			'min_title' => self::DEFAULT_MIN_TITLE,
		);
		foreach ( preg_split( '/\R/', $text ) ?: array() as $line ) {
			$line = trim( (string) preg_replace( '/^\s*#.*$/', '', $line ) );
			if ( ! preg_match( '/^(pattern|exclude|selector|min_title)\s*:\s*(.+)$/i', $line, $m ) ) {
				continue;
			}
			$key   = strtolower( $m[1] );
			$value = trim( $m[2] );
			if ( 'pattern' === $key || 'exclude' === $key ) {
				$rules[ $key ][] = $value;
			} elseif ( 'min_title' === $key ) {
				$rules['min_title'] = min( 200, max( 0, (int) $value ) );
			} else {
				$rules['selector'] = mb_substr( $value, 0, 200 );
			}
		}
		return $rules;
	}

	/**
	 * Whether an address matches a pattern: a plain part of the address, "*" matches anything.
	 *
	 * @param string $url     Address.
	 * @param string $pattern Pattern.
	 */
	public static function matches( string $url, string $pattern ): bool {
		$regex = '#' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . '#i';
		return (bool) preg_match( $regex, $url );
	}

	/**
	 * XPath for a small CSS subset: tag, .class, #id, tag.class and descendants separated by spaces.
	 * Returns "" for anything it does not understand.
	 *
	 * @param string $selector Selector.
	 */
	public static function xpath( string $selector ): string {
		$path = '';
		foreach ( preg_split( '/\s+/', trim( $selector ) ) ?: array() as $part ) {
			if ( ! preg_match( '/^([a-z][a-z0-9]*|\*)?(?:#([\w-]+))?((?:\.[\w-]+)*)$/i', $part, $m ) || '' === $part ) {
				return '';
			}
			$tag   = '' !== ( $m[1] ?? '' ) ? strtolower( $m[1] ) : '*';
			$conds = '';
			if ( '' !== ( $m[2] ?? '' ) ) {
				$conds .= '[@id="' . $m[2] . '"]';
			}
			foreach ( array_filter( explode( '.', $m[3] ?? '' ) ) as $class ) {
				$conds .= '[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]';
			}
			$path .= '//' . $tag . $conds;
		}
		return $path;
	}

	/**
	 * Article candidates on a page.
	 *
	 * @param string                                                                 $html  Page.
	 * @param string                                                                 $base  Page address.
	 * @param array{pattern:string[],exclude:string[],selector:string,min_title:int} $rules Rules.
	 * @return array<int,array{url:string,title:string}>
	 */
	public static function links( string $html, string $base, array $rules ): array {
		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8">' . substr( $html, 0, 1500000 ), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xp    = new DOMXPath( $dom );
		$scope = '' !== $rules['selector'] ? self::xpath( $rules['selector'] ) : '';
		$nodes = array();
		foreach ( $xp->query( '' !== $scope ? $scope : '//a[@href]' ) ?: array() as $node ) {
			if ( ! $node instanceof DOMElement ) {
				continue;
			}
			if ( 'a' === strtolower( $node->tagName ) ) {
				$nodes[] = $node;
				continue;
			}
			foreach ( $node->getElementsByTagName( 'a' ) as $inner ) {
				$nodes[] = $inner;
			}
		}
		$found = array();
		foreach ( $nodes as $link ) {
			if ( '' === $link->getAttribute( 'href' ) ) {
				continue;
			}
			if ( '' === $rules['selector'] && self::in_furniture( $link ) ) {
				continue;
			}
			$url = self::clean( Url::absolute( $base, $link->getAttribute( 'href' ) ) );
			if ( ! preg_match( '#^https?://#i', $url ) || ! Url::same_site( $base, $url ) || ! self::has_path( $url, $base ) ) {
				continue;
			}
			$title = self::title( $link );
			if ( mb_strlen( $title ) < $rules['min_title'] || isset( $found[ $url ] ) ) {
				continue;
			}
			if ( $rules['pattern'] && ! array_filter( $rules['pattern'], static fn( string $p ): bool => self::matches( $url, $p ) ) ) {
				continue;
			}
			if ( array_filter( $rules['exclude'], static fn( string $p ): bool => self::matches( $url, $p ) ) ) {
				continue;
			}
			$found[ $url ] = array(
				'url'   => $url,
				'title' => $title,
			);
			if ( count( $found ) >= self::MAX_LINKS ) {
				break;
			}
		}
		return array_values( $found );
	}

	/**
	 * Whether a link sits in navigation, header, footer, a side column or a cookie dialog.
	 *
	 * @param DOMElement $node Link.
	 */
	private static function in_furniture( DOMElement $node ): bool {
		for ( $parent = $node->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
			if ( in_array( strtolower( $parent->tagName ), array( 'nav', 'header', 'footer', 'aside', 'menu', 'form' ), true ) ) {
				return true;
			}
			if ( preg_match( '/(^|[\s_-])(nav|navigation|menu|footer|header|cookie|consent|breadcrumb|sidebar|social|share)($|[\s_-])/i', $parent->getAttribute( 'class' ) . ' ' . $parent->getAttribute( 'id' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Address without fragment and tracking parameters.
	 *
	 * @param string $url Address.
	 */
	private static function clean( string $url ): string {
		$url = (string) preg_replace( '/#.*$/', '', $url );
		$url = (string) preg_replace( '/([?&])(?:utm_[a-z]+|fbclid|gclid|ref)=[^&]*&?/i', '$1', $url );
		return rtrim( $url, '?&' );
	}

	/**
	 * Whether an address leads below the front page (not the start page itself, not a bare section).
	 *
	 * @param string $url  Address.
	 * @param string $base Front page.
	 */
	private static function has_path( string $url, string $base ): bool {
		$path  = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$depth = substr_count( $path, '/' ) + ( preg_match( '/[-_]/', $path ) ? 1 : 0 );
		return '' !== $path && trim( (string) wp_parse_url( $base, PHP_URL_PATH ), '/' ) !== $path && $depth > 0;
	}

	/**
	 * Headline of a link: its text, else a heading inside, else the title attribute.
	 *
	 * @param DOMElement $link Link.
	 */
	private static function title( DOMElement $link ): string {
		$text = '';
		foreach ( array( 'h1', 'h2', 'h3', 'h4' ) as $tag ) {
			foreach ( $link->getElementsByTagName( $tag ) as $heading ) {
				$text = (string) $heading->textContent;
				break 2;
			}
		}
		if ( '' === trim( $text ) ) {
			$text = (string) $link->textContent;
		}
		if ( '' === trim( $text ) ) {
			$text = $link->getAttribute( 'title' );
		}
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}
}
