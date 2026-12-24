<?php
/**
 * Coordinates of feed items in GeoRSS (georss:point) or W3C geo (geo:lat, geo:long) form.
 *
 * Earthquake feeds (INGV, GFZ, USGS, EMSC) reach the plugin through the normal rss path;
 * this only reads and checks the position, which is stored on the article as "lat,lon".
 */

namespace Factchecker\Fetch;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property names.

final class GeoRss {

	public const NS_GEORSS = 'http://www.georss.org/georss';
	public const NS_GEO    = 'http://www.w3.org/2003/01/geo/wgs84_pos#';

	/**
	 * Normalises a georss:point text ("lat lon") to "lat,lon".
	 *
	 * @param string $point Text of georss:point.
	 * @return string "lat,lon" or "" if it is not a valid position.
	 */
	public static function from_point( string $point ): string {
		$parts = preg_split( '/[\s,]+/', trim( $point ), -1, PREG_SPLIT_NO_EMPTY );
		if ( 2 !== count( $parts ?: array() ) ) {
			return '';
		}
		return self::checked( (float) $parts[0], (float) $parts[1], is_numeric( $parts[0] ) && is_numeric( $parts[1] ) );
	}

	/**
	 * Normalises a W3C geo latitude and longitude pair.
	 *
	 * @param string $lat Latitude text.
	 * @param string $lon Longitude text.
	 * @return string "lat,lon" or "".
	 */
	public static function from_geo( string $lat, string $lon ): string {
		return self::checked( (float) $lat, (float) $lon, is_numeric( trim( $lat ) ) && is_numeric( trim( $lon ) ) );
	}

	/**
	 * Positions of the items of a feed document, for tests and checks.
	 *
	 * @param string $xml Feed XML.
	 * @return array<int,array{title:string,geo:string}>
	 */
	public static function items( string $xml ): array {
		$doc = new \DOMDocument();
		$old = libxml_use_internal_errors( true );
		$ok  = $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $old );
		if ( ! $ok ) {
			return array();
		}
		$out = array();
		foreach ( $doc->getElementsByTagName( 'item' ) as $item ) {
			$geo   = '';
			$title = '';
			$lat   = '';
			$lon   = '';
			foreach ( $item->childNodes as $child ) {
				if ( ! $child instanceof \DOMElement ) {
					continue;
				}
				if ( 'title' === $child->localName ) {
					$title = trim( $child->textContent );
				}
				if ( 'point' === $child->localName && self::NS_GEORSS === $child->namespaceURI ) {
					$geo = self::from_point( $child->textContent );
				}
				if ( 'lat' === $child->localName && self::NS_GEO === $child->namespaceURI ) {
					$lat = trim( $child->textContent );
				}
				if ( 'long' === $child->localName && self::NS_GEO === $child->namespaceURI ) {
					$lon = trim( $child->textContent );
				}
			}
			if ( '' === $geo && '' !== $lat && '' !== $lon ) {
				$geo = self::from_geo( $lat, $lon );
			}
			$out[] = array(
				'title' => $title,
				'geo'   => $geo,
			);
		}
		return $out;
	}

	/**
	 * Position of a feed item as read by SimplePie.
	 *
	 * @param \SimplePie_Item|\SimplePie\Item $item Feed item.
	 * @return string "lat,lon" or "".
	 */
	public static function of_item( $item ): string {
		$point = $item->get_item_tags( self::NS_GEORSS, 'point' );
		if ( is_array( $point ) && isset( $point[0]['data'] ) ) {
			$geo = self::from_point( (string) $point[0]['data'] );
			if ( '' !== $geo ) {
				return $geo;
			}
		}
		$lat = $item->get_item_tags( self::NS_GEO, 'lat' );
		$lon = $item->get_item_tags( self::NS_GEO, 'long' );
		if ( is_array( $lat ) && is_array( $lon ) && isset( $lat[0]['data'], $lon[0]['data'] ) ) {
			return self::from_geo( (string) $lat[0]['data'], (string) $lon[0]['data'] );
		}
		return '';
	}

	/**
	 * Checks ranges and formats the pair.
	 *
	 * @param float $lat Latitude.
	 * @param float $lon Longitude.
	 * @param bool  $ok  Whether both values were numbers.
	 */
	private static function checked( float $lat, float $lon, bool $ok ): string {
		if ( ! $ok || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 ) {
			return '';
		}
		return round( $lat, 5 ) . ',' . round( $lon, 5 );
	}
}
