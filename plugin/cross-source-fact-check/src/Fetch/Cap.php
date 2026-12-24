<?php
/**
 * CAP 1.2 alerts (Common Alerting Protocol): parsing and normalisation to article rows.
 *
 * A source of type "cap" is either one CAP document or an Atom/RSS feed whose entries link
 * to CAP documents. Updates and cancellations replace the alert they reference (same uid),
 * so one warning stays one article.
 */

namespace Factchecker\Fetch;

use Factchecker\Grouping\Text;
use Factchecker\Sources\FailCount;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property names.

final class Cap {

	public const NS        = 'urn:oasis:names:tc:emergency:cap:1.2';
	public const MAX_LINKS = 20;

	/** Severities that count as breaking news (Eilmeldung) by default, see the source setting. */
	public const BREAKING = array( 'Severe', 'Extreme' );

	/** Source setting: which CAP severities count as breaking news. */
	public const SEVERITY_OPTION = 'fc_cap_severity';

	/** Severities per value of the source setting. */
	public const SEVERITY_LEVELS = array(
		'severe'  => array( 'Severe', 'Extreme' ),
		'extreme' => array( 'Extreme' ),
		'none'    => array(),
	);

	/**
	 * Parses one CAP document.
	 *
	 * @param string $xml CAP XML.
	 * @return array<string,mixed>|null Alert, or null if the document is not CAP.
	 */
	public static function parse( string $xml ): ?array {
		$doc = new \DOMDocument();
		$old = libxml_use_internal_errors( true );
		$ok  = $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $old );
		if ( ! $ok || ! $doc->documentElement || 'alert' !== $doc->documentElement->localName || self::NS !== $doc->documentElement->namespaceURI ) {
			return null;
		}
		$xp = new \DOMXPath( $doc );
		$xp->registerNamespace( 'c', self::NS );

		$field = static fn( string $path, $node = null ): string => trim( (string) $xp->evaluate( 'string(' . $path . ')', $node ?? $doc->documentElement ) );
		$infos = array();
		foreach ( $xp->query( 'c:info' ) as $info ) {
			$infos[] = array(
				'language'    => $field( 'c:language', $info ) ?: 'en',
				'event'       => $field( 'c:event', $info ),
				'severity'    => $field( 'c:severity', $info ),
				'urgency'     => $field( 'c:urgency', $info ),
				'certainty'   => $field( 'c:certainty', $info ),
				'expires'     => $field( 'c:expires', $info ),
				'headline'    => $field( 'c:headline', $info ),
				'description' => $field( 'c:description', $info ),
				'web'         => $field( 'c:web', $info ),
				'area'        => $field( 'c:area[1]/c:areaDesc', $info ),
			);
		}
		return array(
			'identifier' => $field( 'c:identifier' ),
			'sender'     => $field( 'c:sender' ),
			'sent'       => $field( 'c:sent' ),
			'status'     => $field( 'c:status' ),
			'msg_type'   => $field( 'c:msgType' ),
			'scope'      => $field( 'c:scope' ),
			'references' => $field( 'c:references' ),
			'infos'      => $infos,
		);
	}

	/**
	 * CAP links of an Atom or RSS feed.
	 *
	 * @param string $xml Feed XML.
	 * @return string[] Addresses of CAP documents, at most MAX_LINKS.
	 */
	public static function feed_links( string $xml ): array {
		$doc = new \DOMDocument();
		$old = libxml_use_internal_errors( true );
		$ok  = $doc->loadXML( $xml, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $old );
		if ( ! $ok ) {
			return array();
		}
		$links = array();
		foreach ( $doc->getElementsByTagName( 'link' ) as $link ) {
			$href = $link->getAttribute( 'href' );
			if ( '' === $href ) {
				$href = trim( $link->textContent );
			}
			$type = $link->getAttribute( 'type' );
			if ( preg_match( '#^https://#', $href ) && ( 'application/cap+xml' === $type || 'application/xml' === $type || 'text/xml' === $type || str_ends_with( strtolower( $href ), '.xml' ) ) ) {
				$links[ $href ] = true;
			}
		}
		foreach ( $doc->getElementsByTagName( 'enclosure' ) as $enclosure ) {
			$href = $enclosure->getAttribute( 'url' );
			if ( preg_match( '#^https://#', $href ) && 'application/cap+xml' === $enclosure->getAttribute( 'type' ) ) {
				$links[ $href ] = true;
			}
		}
		return array_slice( array_keys( $links ), 0, self::MAX_LINKS );
	}

	/**
	 * Identity of an alert. An update or cancellation has the identity of the alert it references.
	 *
	 * @param array<string,mixed> $alert Parsed alert.
	 */
	public static function uid( array $alert ): string {
		$key = (string) $alert['identifier'] . '|' . (string) $alert['sent'];
		if ( in_array( $alert['msg_type'], array( 'Update', 'Cancel' ), true ) ) {
			$parts = preg_split( '/\s+/', trim( (string) $alert['references'] ), -1, PREG_SPLIT_NO_EMPTY );
			$ref   = array_map( 'trim', explode( ',', (string) ( $parts[0] ?? '' ) ) );
			if ( 3 === count( $ref ) && '' !== $ref[1] && '' !== $ref[2] ) {
				$key = $ref[1] . '|' . $ref[2];
			}
		}
		return 'cap-' . substr( sha1( $key ), 0, 20 );
	}

	/**
	 * Info block in the preferred language: German, then English, then the first.
	 *
	 * @param array<string,mixed> $alert Parsed alert.
	 * @return array<string,mixed>
	 */
	public static function info( array $alert ): array {
		$infos = (array) $alert['infos'];
		foreach ( array( 'de', 'en' ) as $prefix ) {
			foreach ( $infos as $info ) {
				if ( str_starts_with( strtolower( (string) $info['language'] ), $prefix ) ) {
					return $info;
				}
			}
		}
		return (array) ( $infos[0] ?? array() );
	}

	/**
	 * Whether an alert is an Eilmeldung by its severity. The source setting
	 * decides which severities count, Severe and Extreme by default.
	 *
	 * @param array<string,mixed> $alert  Parsed alert.
	 * @param string[]|null       $levels Severities that count; null uses BREAKING.
	 */
	public static function is_breaking( array $alert, ?array $levels = null ): bool {
		$info = self::info( $alert );
		return in_array( (string) ( $info['severity'] ?? '' ), $levels ?? self::BREAKING, true ) && 'Cancel' !== $alert['msg_type'];
	}

	/**
	 * Severities that count as breaking news for a source setting.
	 *
	 * @param string $setting Value of SEVERITY_OPTION (severe, extreme or none).
	 * @return string[]
	 */
	public static function levels( string $setting ): array {
		return self::SEVERITY_LEVELS[ $setting ] ?? self::BREAKING;
	}

	/**
	 * Choices for the source setting.
	 *
	 * @return array<string,string>
	 */
	public static function level_options(): array {
		return array(
			'severe'  => __( 'Severe and Extreme', 'cross-source-fact-check' ),
			'extreme' => __( 'Extreme only', 'cross-source-fact-check' ),
			'none'    => __( 'Never', 'cross-source-fact-check' ),
		);
	}

	/**
	 * When an alert stops being shown. A cancellation ends at its sent time.
	 *
	 * @param array<string,mixed> $alert Parsed alert.
	 * @param int                 $now   Current time, used for a cancellation without sent.
	 */
	public static function expires( array $alert, int $now ): int {
		$info = self::info( $alert );
		if ( 'Cancel' === $alert['msg_type'] ) {
			$sent = (int) strtotime( (string) $alert['sent'] );
			return $sent > 0 ? $sent : $now;
		}
		$expires = (int) strtotime( (string) ( $info['expires'] ?? '' ) );
		return $expires > 0 ? $expires : 0;
	}

	/**
	 * Article row of an alert, same shape as the rows of Fetcher::item().
	 *
	 * @param array<string,mixed> $alert     Parsed alert.
	 * @param int                 $source    Source post id.
	 * @param string              $feed_url  Address the alert was read from.
	 * @param int                 $now       Current time.
	 * @param string[]|null       $levels    Severities that count as breaking; null uses BREAKING.
	 * @return array<string,mixed>|null
	 */
	public static function item( array $alert, int $source, string $feed_url, int $now, ?array $levels = null ): ?array {
		$info  = self::info( $alert );
		$title = Text::prose( (string) ( $info['headline'] ?: $info['event'] ) );
		if ( '' === $title || '' === (string) $alert['identifier'] ) {
			return null;
		}
		$text = Text::prose( (string) $info['description'] );
		if ( 'Cancel' === $alert['msg_type'] ) {
			$text = __( 'Cancelled by the issuer.', 'cross-source-fact-check' );
		}
		$sent = (int) strtotime( (string) $alert['sent'] );
		$url  = '' !== (string) $info['web'] && preg_match( '#^https?://#', (string) $info['web'] ) ? (string) $info['web'] : $feed_url;
		return array(
			'uid'            => self::uid( $alert ),
			'source_id'      => $source,
			'publisher'      => mb_substr( (string) $alert['sender'], 0, 190 ),
			'url'            => mb_substr( $url, 0, 2000 ),
			'title'          => $title,
			'rss_text'       => mb_substr( $text, 0, 24000 ),
			'image_url'      => '',
			'categories'     => (string) wp_json_encode( array_values( array_filter( array( (string) $info['event'] ) ) ) ),
			'published_at'   => $sent > 0 ? min( $sent, $now ) : 0,
			'first_seen_at'  => $now,
			'updated_at'     => $now,
			'alert_breaking' => self::is_breaking( $alert, $levels ) ? 1 : 0,
			'expires_at'     => self::expires( $alert, $now ),
		);
	}

	/**
	 * Reads a CAP source: one document or a feed with links to documents.
	 *
	 * @param \WP_Post $source Source post.
	 * @param int      $now    Current time.
	 * @return array{new:int,updated:int}
	 */
	public static function fetch( \WP_Post $source, int $now ): array {
		$address = (string) get_post_meta( $source->ID, 'fc_feed_url', true );
		$levels  = self::levels( (string) get_post_meta( $source->ID, self::SEVERITY_OPTION, true ) );
		$body    = self::get( $address );
		$error   = '';
		$items   = array();
		if ( is_wp_error( $body ) ) {
			$error = $body->get_error_message();
		} else {
			$alerts = array();
			$alert  = self::parse( $body );
			if ( $alert ) {
				$alerts[] = array( $address, $alert );
			} else {
				foreach ( self::feed_links( $body ) as $link ) {
					$doc = self::get( $link );
					if ( is_wp_error( $doc ) ) {
						continue;
					}
					$alert = self::parse( $doc );
					if ( $alert ) {
						$alerts[] = array( $link, $alert );
					}
				}
			}
			foreach ( $alerts as [ $link, $alert ] ) {
				$row = self::item( $alert, $source->ID, $link, $now, $levels );
				if ( $row ) {
					$items[ $row['uid'] ] = $row;
				}
			}
			if ( ! $alerts ) {
				$error = __( 'No CAP alert found at the address.', 'cross-source-fact-check' );
			}
		}
		update_post_meta( $source->ID, 'fc_last_fetch', $now );
		update_post_meta( $source->ID, 'fc_last_error', mb_substr( $error, 0, 300 ) );
		FailCount::record( $source->ID, '' === $error );
		if ( '' !== $error ) {
			update_post_meta( $source->ID, 'fc_last_count', 0 );
			return array(
				'new'     => 0,
				'updated' => 0,
			);
		}
		$result = Fetcher::store( $items, $now );
		update_post_meta( $source->ID, 'fc_last_count', count( $items ) );
		update_post_meta( $source->ID, 'fc_last_new', $result['new'] );
		return $result;
	}

	/**
	 * Downloads one address.
	 *
	 * @param string $url Address (https only).
	 * @return string|\WP_Error
	 */
	private static function get( string $url ) {
		if ( ! preg_match( '#^https://#', $url ) ) {
			return new \WP_Error( 'cap_scheme', __( 'Only https addresses are read.', 'cross-source-fact-check' ) );
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 20,
				'redirection'         => 3,
				'limit_response_size' => 2 * MB_IN_BYTES,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new \WP_Error( 'cap_http', __( 'The address did not return the alert.', 'cross-source-fact-check' ) );
		}
		return (string) wp_remote_retrieve_body( $response );
	}
}
