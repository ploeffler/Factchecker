<?php
/**
 * Export and import of all sources with their settings, as Factchecker JSON
 * or as OPML (folders as nested outlines, settings as attributes in an own
 * namespace that other readers ignore). Contains nothing but source data:
 * no keys, no plugin options, no run state.
 *
 * @package Factchecker
 */

namespace Factchecker\Sources;

use DOMDocument;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property names.

/**
 * Source lists as files.
 */
final class Exporter {

	public const FORMAT = 'factchecker-sources';
	public const NS     = 'https://github.com/ploeffler/factchecker/ns';

	/**
	 * Exported settings: name (meta key without "fc_") => type.
	 *
	 * @return array<string,string>
	 */
	public static function fields(): array {
		return array(
			'site_url'         => 'url',
			'language'         => 'lang',
			'source_type'      => 'text',
			'fetch_interval'   => 'interval',
			'fulltext'         => 'bool',
			'active'           => 'bool',
			'breaking_feed'    => 'bool',
			'no_image'         => 'bool',
			'owner'            => 'text',
			'financing'        => 'financing',
			'genre'            => 'genre',
			'country'          => 'country',
			'press_council'    => 'press_council',
			'filter_rules'     => 'multiline',
			'page_rules'       => 'multiline',
			'search_query'     => 'text',
			'role'             => 'role',
			'license_note'     => 'text',
			'reliability'      => 'reliability',
			'reliability_note' => 'text',
			'section'          => 'text',
		);
	}

	/**
	 * Query parameters that carry access tokens.
	 */
	private const SECRET_PARAMS = array( 'token', 'access_token', 'auth', 'key', 'apikey', 'api_key', 'password', 'pass', 'pwd', 'secret', 'sig', 'signature', 'sid', 'session', 'code' );

	/**
	 * Whether a URL contains credentials ("user:pass@host" or a token in the query).
	 *
	 * @param string $url URL.
	 */
	public static function sensitive( string $url ): bool {
		return self::clean_url( $url ) !== $url;
	}

	/**
	 * URL without user info and token parameters.
	 *
	 * @param string $url URL.
	 */
	public static function clean_url( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! $parts || empty( $parts['host'] ) ) {
			return $url;
		}
		$query = '';
		if ( isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $args );
			$keep = array();
			foreach ( $args as $name => $value ) {
				if ( ! in_array( strtolower( (string) $name ), self::SECRET_PARAMS, true ) ) {
					$keep[ $name ] = $value;
				}
			}
			$query = http_build_query( $keep );
		}
		return ( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '//' )
			. $parts['host']
			. ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' )
			. ( $parts['path'] ?? '' )
			. ( '' !== $query ? '?' . $query : '' )
			. ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
	}

	/**
	 * Whether any address of the sources contains credentials.
	 *
	 * @param array<int,array<string,mixed>> $sources Sources.
	 */
	public static function any_sensitive( array $sources ): bool {
		foreach ( $sources as $source ) {
			if ( self::sensitive( (string) $source['feed_url'] ) || self::sensitive( (string) ( $source['settings']['site_url'] ?? '' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sources without credentials in their addresses.
	 *
	 * @param array<int,array<string,mixed>> $sources Sources.
	 * @return array<int,array<string,mixed>>
	 */
	public static function without_credentials( array $sources ): array {
		foreach ( $sources as &$source ) {
			$source['feed_url'] = self::clean_url( (string) $source['feed_url'] );
			if ( isset( $source['settings']['site_url'] ) ) {
				$source['settings']['site_url'] = self::clean_url( (string) $source['settings']['site_url'] );
			}
		}
		return $sources;
	}

	/**
	 * Cleans one source entry: only known fields, values in their ranges.
	 *
	 * @param array<string,mixed> $raw Entry with feed_url, title, folders (paths) and settings.
	 * @return array<string,mixed>|null Null without a valid feed address.
	 */
	public static function normalize( array $raw ): ?array {
		$feed = trim( (string) ( $raw['feed_url'] ?? '' ) );
		if ( ! preg_match( '#^https?://[^\s]+$#i', $feed ) ) {
			return null;
		}
		$settings = array();
		foreach ( self::fields() as $name => $type ) {
			if ( ! array_key_exists( $name, (array) ( $raw['settings'] ?? array() ) ) ) {
				continue;
			}
			$value = $raw['settings'][ $name ];
			switch ( $type ) {
				case 'url':
					$value = trim( (string) $value );
					$value = preg_match( '#^https?://[^\s]+$#i', $value ) ? $value : '';
					break;
				case 'lang':
					$value = strtolower( substr( (string) preg_replace( '/[^a-z-]/i', '', (string) $value ), 0, 10 ) );
					break;
				case 'country':
					$value = strtoupper( substr( (string) preg_replace( '/[^a-z]/i', '', (string) $value ), 0, 2 ) );
					break;
				case 'interval':
					$value = min( 1440, max( 1, (int) $value ) );
					break;
				case 'bool':
					$value = filter_var( $value, FILTER_VALIDATE_BOOLEAN );
					break;
				case 'multiline':
					$value = mb_substr( str_replace( "\r", '', (string) $value ), 0, 20000 );
					break;
				case 'financing':
				case 'genre':
				case 'press_council':
					$options = array(
						'financing'     => SourcePostType::financing_options(),
						'genre'         => SourcePostType::genre_options(),
						'press_council' => SourcePostType::press_council_options(),
					)[ $type ];
					$value   = isset( $options[ (string) $value ] ) ? (string) $value : '';
					break;
				case 'role':
					$value = isset( SourcePostType::role_options()[ (string) $value ] ) ? (string) $value : 'news';
					break;
				case 'reliability':
					$value = isset( SourcePostType::reliability_options()[ (string) $value ] ) ? (string) $value : 'normal';
					break;
				default:
					$value = mb_substr( trim( (string) $value ), 0, 500 );
			}
			$settings[ $name ] = $value;
		}
		if ( 'alert' === ( $settings['role'] ?? '' ) && isset( $settings['breaking_feed'] ) ) {
			// Alert feeds never run through the breaking-news stage, so the flag would only mislead.
			$settings['breaking_feed'] = false;
		}
		if ( 'secured' === ( $settings['reliability'] ?? '' ) && '' === trim( (string) ( $settings['reliability_note'] ?? '' ) ) ) {
			$settings['reliability'] = 'normal';
		}
		$folders = array();
		foreach ( (array) ( $raw['folders'] ?? array() ) as $folder ) {
			$folder = trim( (string) preg_replace( '/\s*>\s*/u', ' > ', (string) $folder ) );
			if ( '' !== $folder ) {
				$folders[ $folder ] = $folder;
			}
		}
		return array(
			'feed_url' => $feed,
			'title'    => mb_substr( trim( (string) ( $raw['title'] ?? '' ) ), 0, 190 ),
			'folders'  => array_values( $folders ),
			'settings' => $settings,
		);
	}

	/**
	 * JSON file content.
	 *
	 * @param array<int,array<string,mixed>> $sources Entries.
	 * @param string                         $version Plugin version.
	 * @param int                            $time    Export time.
	 */
	public static function to_json( array $sources, string $version, int $time ): string {
		return (string) wp_json_encode(
			array(
				'format'   => self::FORMAT,
				'version'  => 1,
				'plugin'   => $version,
				'exported' => gmdate( 'c', $time ),
				'sources'  => array_values( $sources ),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * Entries from a Factchecker JSON file.
	 *
	 * @param string $json File content.
	 * @return array<int,array<string,mixed>> Valid entries, empty for other content.
	 */
	public static function from_json( string $json ): array {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || self::FORMAT !== ( $data['format'] ?? '' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) ( $data['sources'] ?? array() ) as $raw ) {
			$entry = is_array( $raw ) ? self::normalize( $raw ) : null;
			if ( $entry ) {
				$out[ $entry['feed_url'] ] = $entry;
			}
		}
		return array_values( $out );
	}

	/**
	 * OPML with nested folder outlines and the settings as fc: attributes.
	 *
	 * @param array<int,array<string,mixed>> $sources Entries.
	 * @param string                         $version Plugin version.
	 * @param int                            $time    Export time.
	 */
	public static function to_opml( array $sources, string $version, int $time ): string {
		$dom               = new DOMDocument( '1.0', 'UTF-8' );
		$dom->formatOutput = true;
		$opml              = $dom->createElement( 'opml' );
		$opml->setAttribute( 'version', '2.0' );
		$opml->setAttribute( 'xmlns:fc', self::NS );
		$dom->appendChild( $opml );
		$head = $dom->createElement( 'head' );
		$head->appendChild( $dom->createElement( 'title', 'Factchecker sources' ) );
		$head->appendChild( $dom->createElement( 'dateCreated', gmdate( 'r', $time ) ) );
		$opml->appendChild( $head );
		$body = $dom->createElement( 'body' );
		$opml->appendChild( $body );
		$folders = array();
		foreach ( $sources as $source ) {
			$parent = $body;
			$path   = (string) ( $source['folders'][0] ?? '' );
			$trail  = '';
			foreach ( '' === $path ? array() : array_map( 'trim', explode( '>', $path ) ) as $name ) {
				$trail .= '>' . $name;
				if ( ! isset( $folders[ $trail ] ) ) {
					$folder = $dom->createElement( 'outline' );
					$folder->setAttribute( 'text', $name );
					$folder->setAttribute( 'title', $name );
					$parent->appendChild( $folder );
					$folders[ $trail ] = $folder;
				}
				$parent = $folders[ $trail ];
			}
			$outline = $dom->createElement( 'outline' );
			$outline->setAttribute( 'type', 'rss' );
			$outline->setAttribute( 'text', (string) $source['title'] );
			$outline->setAttribute( 'title', (string) $source['title'] );
			$outline->setAttribute( 'xmlUrl', (string) $source['feed_url'] );
			if ( '' !== (string) ( $source['settings']['site_url'] ?? '' ) ) {
				$outline->setAttribute( 'htmlUrl', (string) $source['settings']['site_url'] );
			}
			foreach ( (array) $source['settings'] as $name => $value ) {
				if ( 'site_url' !== $name ) {
					$outline->setAttributeNS( self::NS, 'fc:' . $name, is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value );
				}
			}
			if ( count( (array) $source['folders'] ) > 1 ) {
				$outline->setAttributeNS( self::NS, 'fc:folders', implode( '|', (array) $source['folders'] ) );
			}
			$parent->appendChild( $outline );
		}
		return (string) $dom->saveXML();
	}

	/**
	 * Entries from an OPML file. Plain OPML gives feed, title, site and
	 * folder; Factchecker OPML gives all settings as well.
	 *
	 * @param string $xml OPML text.
	 * @return array<int,array<string,mixed>>
	 */
	public static function from_opml( string $xml ): array {
		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$ok       = $dom->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $ok ) {
			return array();
		}
		$out = array();
		foreach ( $dom->getElementsByTagName( 'outline' ) as $outline ) {
			$url = trim( $outline->getAttribute( 'xmlUrl' ) );
			if ( '' === $url ) {
				continue;
			}
			$folders = array();
			for ( $parent = $outline->parentNode; $parent instanceof \DOMElement && 'outline' === $parent->tagName; $parent = $parent->parentNode ) {
				if ( '' === trim( $parent->getAttribute( 'xmlUrl' ) ) ) {
					array_unshift( $folders, trim( $parent->getAttribute( 'title' ) ?: $parent->getAttribute( 'text' ) ) );
				}
			}
			$extra = $outline->hasAttributeNS( self::NS, 'folders' ) ? array_filter( explode( '|', $outline->getAttributeNS( self::NS, 'folders' ) ) ) : array();
			$entry = array(
				'feed_url' => $url,
				'title'    => $outline->getAttribute( 'title' ) ?: $outline->getAttribute( 'text' ),
				'folders'  => $extra ?: ( $folders ? array( implode( ' > ', $folders ) ) : array() ),
				'settings' => array(),
			);
			if ( $outline->hasAttribute( 'htmlUrl' ) ) {
				$entry['settings']['site_url'] = trim( $outline->getAttribute( 'htmlUrl' ) );
			}
			foreach ( array_keys( self::fields() ) as $name ) {
				if ( $outline->hasAttributeNS( self::NS, $name ) ) {
					$entry['settings'][ $name ] = $outline->getAttributeNS( self::NS, $name );
				}
			}
			$clean = self::normalize( $entry );
			if ( $clean ) {
				$out[ $clean['feed_url'] ] = $clean;
			}
		}
		return array_values( $out );
	}

	/**
	 * Entries from an uploaded file: Factchecker JSON or OPML.
	 *
	 * @param string $content File content.
	 * @return array<int,array<string,mixed>>
	 */
	public static function parse( string $content ): array {
		return str_starts_with( ltrim( $content, "\xEF\xBB\xBF \t\r\n" ), '{' ) ? self::from_json( $content ) : self::from_opml( $content );
	}

	/**
	 * All sources as entries, optionally only those in a folder (with subfolders).
	 *
	 * @param int $folder Folder term id, 0 for all.
	 * @return array<int,array<string,mixed>>
	 */
	public static function collect( int $folder = 0 ): array {
		$ids = $folder ? Folders::source_ids( $folder ) : array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => SourcePostType::NAME,
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'orderby'        => 'title',
					'order'          => 'ASC',
					'no_found_rows'  => true,
				)
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$settings = array();
			foreach ( array_keys( self::fields() ) as $name ) {
				$value = get_post_meta( $id, 'fc_' . $name, true );
				if ( in_array( $name, array( 'active', 'fulltext', 'breaking_feed', 'no_image' ), true ) ) {
					$value = (bool) $value;
				} elseif ( 'fetch_interval' === $name ) {
					$value = (int) $value ?: 15;
				} elseif ( 'role' === $name ) {
					$value = (string) $value ?: 'news';
				} elseif ( 'reliability' === $name ) {
					$value = (string) $value ?: 'normal';
				}
				$settings[ $name ] = is_bool( $value ) || is_int( $value ) ? $value : (string) $value;
			}
			$folders = array();
			$terms   = wp_get_object_terms( $id, Folders::TAXONOMY );
			foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
				$names = array( $term->name );
				foreach ( get_ancestors( $term->term_id, Folders::TAXONOMY, 'taxonomy' ) as $parent ) {
					$ancestor = get_term( (int) $parent, Folders::TAXONOMY );
					if ( $ancestor instanceof \WP_Term ) {
						array_unshift( $names, $ancestor->name );
					}
				}
				$folders[] = implode( ' > ', $names );
			}
			$entry = self::normalize(
				array(
					'feed_url' => (string) get_post_meta( $id, 'fc_feed_url', true ),
					'title'    => get_the_title( $id ),
					'folders'  => $folders,
					'settings' => $settings,
				)
			);
			if ( $entry ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	/**
	 * Existing sources by feed address.
	 *
	 * @return array<string,int>
	 */
	public static function existing(): array {
		$known = array();
		foreach ( get_posts(
			array(
				'post_type'      => SourcePostType::NAME,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		) as $id ) {
			$known[ (string) get_post_meta( $id, 'fc_feed_url', true ) ] = (int) $id;
		}
		return $known;
	}

	/**
	 * Creates a source from an entry, or updates the existing one.
	 *
	 * @param array<string,mixed> $entry     Normalized entry.
	 * @param int                 $existing  Id of the source with this feed address, 0 if none.
	 * @param bool                $overwrite Update an existing source.
	 * @return string created, updated or skipped.
	 */
	public static function apply( array $entry, int $existing, bool $overwrite ): string {
		if ( $existing && ! $overwrite ) {
			return 'skipped';
		}
		$id = $existing;
		if ( ! $id ) {
			$id = wp_insert_post(
				array(
					'post_type'   => SourcePostType::NAME,
					'post_status' => 'publish',
					'post_title'  => '' !== $entry['title'] ? $entry['title'] : \Factchecker\Fetch\Url::host( $entry['feed_url'] ),
				)
			);
			if ( ! $id || is_wp_error( $id ) ) {
				return 'skipped';
			}
			update_post_meta( $id, 'fc_feed_url', esc_url_raw( $entry['feed_url'] ) );
			update_post_meta( $id, 'fc_active', true );
			update_post_meta( $id, 'fc_fetch_interval', 15 );
		} elseif ( '' !== $entry['title'] ) {
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => $entry['title'],
				)
			);
		}
		foreach ( $entry['settings'] as $name => $value ) {
			$is_url = 'url' === ( self::fields()[ $name ] ?? '' );
			update_post_meta( $id, 'fc_' . $name, $is_url ? esc_url_raw( (string) $value ) : $value );
		}
		$terms = array();
		foreach ( $entry['folders'] as $path ) {
			$parent = 0;
			foreach ( array_map( 'trim', explode( '>', $path ) ) as $name ) {
				$term = term_exists( $name, Folders::TAXONOMY, $parent );
				if ( ! $term ) {
					$term = wp_insert_term( $name, Folders::TAXONOMY, array( 'parent' => $parent ) );
				}
				$parent = is_wp_error( $term ) ? 0 : (int) ( is_array( $term ) ? $term['term_id'] : $term );
			}
			if ( $parent ) {
				$terms[] = $parent;
			}
		}
		if ( $terms ) {
			wp_set_object_terms( $id, $terms, Folders::TAXONOMY );
		}
		return $existing ? 'updated' : 'created';
	}
}
