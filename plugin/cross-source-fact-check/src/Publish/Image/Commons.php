<?php
/**
 * Wikimedia Commons as a free image source (stage 2 of the image order).
 *
 * @package Factchecker
 */

namespace Factchecker\Publish\Image;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Driver;
use Factchecker\Connections\Gate;
use Factchecker\Connections\Quota;
use Factchecker\Connections\Repository;
use Factchecker\Connections\Secrets;
use Factchecker\Connections\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Searches Commons, keeps only files with an allowed licence, an author and
 * enough quality, and remembers each answer so the same place is never
 * queried twice in a week. A Q-ID from Wikidata sharpens the search, and a
 * place that comes up again and again gets a picture that was not used lately.
 */
final class Commons implements Driver {

	public const API             = 'https://commons.wikimedia.org/w/api.php';
	public const HOST            = 'commons.wikimedia.org';
	public const UPLOAD_HOST     = 'upload.wikimedia.org';
	public const EMAIL_OPTION    = 'factchecker_image_contact_email';
	public const CC_BY_SA_OPTION = 'factchecker_image_cc_by_sa';
	public const PURPOSE         = 'image-search';

	/** A hit is kept for a week, a search without hits for a day, an error for an hour. */
	public const CACHE_HIT   = 7 * DAY_IN_SECONDS;
	public const CACHE_MISS  = DAY_IN_SECONDS;
	public const CACHE_ERROR = HOUR_IN_SECONDS;

	private const MAX_RESULTS = 10;
	// A used file stays avoided for a month; only the last few are remembered, so a search can still rotate.
	private const RECENT_TTL  = 30 * DAY_IN_SECONDS;
	private const RECENT_KEEP = 5;
	private const MIN_WIDTH   = 1200;
	private const MIN_RATIO   = 1.3;
	/** Minimum relevance (see score()): a featured or quality file, or a title that names the search term. */
	public const MIN_SCORE    = 20;
	private const TIMEOUT     = 8;

	private const PEOPLE  = '/(*UCP)\b(man|men|woman|women|person\w*|people|human\w*|child\w*|kid|kids|boy|girl|baby|face|faces|portrait\w*|selfie\w*|crowd\w*|protest\w*|demonstrat\w*|soldier\w*|policeman|policemen|police\w*|officer\w*|politician\w*|president|minister|speak\w*|visit\w*|meet\w*|interview\w*|funeral\w*|victim\w*|refugee\w*|migrant\w*|mensch\w*|menschen|personen|porträt\w*|opfer\w*|begräbnis\w*)\b/iu';
	private const EXCLUDE = '/(*UCP)\b(logo|logos|map|maps|diagram\w*|chart\w*|coat of arms|wappen|karte|diagramm|sign|signs)\b/iu';

	/**
	 * Adds the driver to the connection registry.
	 */
	public static function register(): void {
		add_filter(
			'factchecker_connection_drivers',
			static function ( $drivers ) {
				$drivers[ self::id() ] = self::class;
				return $drivers;
			}
		);
	}

	/** {@inheritDoc} */
	public static function id(): string {
		return 'commons';
	}

	/** {@inheritDoc} */
	public static function type(): string {
		return self::PURPOSE;
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return 'Wikimedia Commons';
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array();
	}

	/** {@inheritDoc} */
	public static function paid(): bool {
		return false;
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => 'Wikimedia Commons (https://commons.wikimedia.org, https://upload.wikimedia.org)',
			'purpose'     => 'Searches free photos for a place or institution and downloads the chosen file into the media library.',
			'data'        => 'The search terms (place and institution only, no headline, no reader data). The user agent carries the contact address set in the image settings, by default the admin email of the site.',
			'terms_url'   => 'https://foundation.wikimedia.org/wiki/Policy:Terms_of_Use',
			'privacy_url' => 'https://foundation.wikimedia.org/wiki/Policy:Privacy_policy',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		return null;
	}

	/** {@inheritDoc} */
	public function status( Connection $c ): Status {
		$start = microtime( true );
		try {
			self::request( self::API . '?action=query&meta=siteinfo&format=json&formatversion=2' );
		} catch ( \Throwable $e ) {
			return new Status( Status::ERROR, null, null, null, null, null, Secrets::mask( $e->getMessage(), $c ), time(), null, time() );
		}
		return new Status( Status::OK, true, true, self::label(), null, new Quota( Quota::FREE, null, null, 'calls', 'own' ), null, null, (int) round( ( microtime( true ) - $start ) * 1000 ), time() );
	}

	/**
	 * Enabled image-search connections that may run now.
	 *
	 * @return Connection[]
	 */
	public static function usable(): array {
		return array_values(
			array_filter(
				Repository::for_purpose( self::PURPOSE ),
				static fn( Connection $c ): bool => null === Gate::check( $c, 0.0 )
			)
		);
	}

	/**
	 * Whether Commons may be searched now.
	 */
	public static function available(): bool {
		return (bool) self::usable();
	}

	/**
	 * Contact address for the user agent: the setting, otherwise the admin email of the site.
	 */
	public static function contact_email(): string {
		$set = self::sanitize_email( (string) get_option( self::EMAIL_OPTION, '' ) );
		return '' !== $set ? $set : self::sanitize_email( (string) get_option( 'admin_email', '' ) );
	}

	/**
	 * Cleans an email address; an invalid value becomes empty.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function sanitize_email( $value ): string {
		$email = trim( (string) $value );
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : '';
	}

	/**
	 * Whether CC BY-SA files may be used (on by default, can be switched off).
	 */
	public static function cc_by_sa(): bool {
		return (bool) get_option( self::CC_BY_SA_OPTION, true );
	}

	/**
	 * User agent for Wikimedia: plugin, site address and contact email.
	 */
	public static function user_agent(): string {
		$site    = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
		$contact = array_values( array_filter( array( $site, self::contact_email() ) ) );
		return 'Cross-Source-Fact-Check/' . ( defined( 'FACTCHECKER_VERSION' ) ? FACTCHECKER_VERSION : '1.0' )
		. ( $contact ? ' (+' . implode( '; ', $contact ) . ')' : '' );
	}

	/**
	 * Address of the Commons search for one term or one Q-ID.
	 *
	 * A Q-ID searches the files that depict that item; the term then only ranks the answer.
	 *
	 * @param string $query Search term.
	 * @param string $qid   Q-ID of the place, empty for a text search.
	 */
	public static function search_url( string $query, string $qid = '' ): string {
		$search = self::is_qid( $qid ) ? 'haswbstatement:P180=' . $qid : trim( $query );
		$params = array(
			'action'        => 'query',
			'format'        => 'json',
			'formatversion' => '2',
			'generator'     => 'search',
			'gsrnamespace'  => '6',
			'gsrsearch'     => $search . ' filetype:bitmap',
			'gsrlimit'      => (string) self::MAX_RESULTS,
			'prop'          => 'imageinfo',
			'iiprop'        => 'url|size|mime|extmetadata',
			'iiurlwidth'    => '1600',
		);
		return self::API . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * First usable file for the search terms, most concrete term first.
	 *
	 * A term with a Q-ID is searched by that ID first and by its text after an
	 * empty answer; a file that was used lately gives way to an unused one.
	 *
	 * @param string[]             $queries Up to three search terms.
	 * @param array<string,string> $qids    Q-ID per search term; a term without an entry is searched as text.
	 * @return array{title:string,page:string,url:string,author:string,license:string,license_url:string,width:int,height:int,score:int}|null
	 */
	public static function find( array $queries, array $qids = array() ): ?array {
		if ( ! self::available() ) {
			return null;
		}
		foreach ( array_slice( array_values( array_filter( array_map( 'strval', $queries ) ) ), 0, 3 ) as $query ) {
			$qid = self::qid_of( $query, $qids );
			foreach ( '' !== $qid ? array( $qid, '' ) : array( '' ) as $id ) {
				$hits = self::search( $query, $id );
				if ( ! $hits ) {
					continue;
				}
				$hit = self::pick( $hits, $query, $id );
				self::remember( $query, $id, (string) $hit['title'] );
				return $hit;
			}
		}
		return null;
	}

	/**
	 * Usable files for one search term or Q-ID, best first (cached for seven days, a miss for one day).
	 *
	 * @param string $query Search term.
	 * @param string $qid   Q-ID of the place, empty for a text search.
	 * @return array<int,array{title:string,page:string,url:string,author:string,license:string,license_url:string,width:int,height:int,score:int}>
	 */
	public static function search( string $query, string $qid = '' ): array {
		$query = trim( $query );
		$qid   = self::is_qid( $qid ) ? $qid : '';
		if ( '' === $query && '' === $qid ) {
			return array();
		}
		$key    = self::cache_key( $query, $qid );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return (array) ( $cached['hits'] ?? array() );
		}
		$connections = self::usable();
		if ( ! $connections ) {
			return array();
		}
		try {
			$data = Gate::call(
				$connections[0],
				static fn(): array => self::request( self::search_url( $query, $qid ) ),
				0.0
			);
			$hits = self::parse( $data, $query );
		} catch ( \Throwable $e ) {
			set_transient( $key, array( 'error' => 1 ), self::CACHE_ERROR );
			return array();
		}
		set_transient( $key, array( 'hits' => $hits ), $hits ? self::CACHE_HIT : self::CACHE_MISS );
		return $hits;
	}

	/**
	 * Cache key of a search term or Q-ID (also follows the CC BY-SA switch).
	 *
	 * A Q-ID alone determines the request, so terms that share it share the entry.
	 *
	 * @param string $query Search term.
	 * @param string $qid   Q-ID of the place, empty for a text search.
	 */
	public static function cache_key( string $query, string $qid = '' ): string {
		$part = self::is_qid( $qid ) ? 'qid:' . $qid : 'term:' . mb_strtolower( trim( $query ) );
		return 'fc_commons_' . md5( $part . '|' . ( self::cc_by_sa() ? 'sa' : 'no-sa' ) );
	}

	/**
	 * Whether a value is a Wikidata item ID (Q and digits, no leading zero).
	 *
	 * @param string $qid Candidate.
	 */
	public static function is_qid( string $qid ): bool {
		return (bool) preg_match( '/^Q[1-9][0-9]*$/', $qid );
	}

	/**
	 * Q-ID that belongs to one search term, empty when none is given.
	 *
	 * @param string               $query Search term.
	 * @param array<string,string> $qids  Q-ID per search term.
	 */
	private static function qid_of( string $query, array $qids ): string {
		foreach ( $qids as $term => $qid ) {
			if ( is_string( $term ) && is_string( $qid ) && 0 === strcasecmp( trim( $term ), $query ) && self::is_qid( $qid ) ) {
				return $qid;
			}
		}
		return '';
	}

	/**
	 * Best hit that was not used lately; when every hit was used, the best one starts a new round.
	 *
	 * @param array<int,array{title:string,page:string,url:string,author:string,license:string,license_url:string,width:int,height:int,score:int}> $hits Usable files, best first.
	 * @param string $query Search term.
	 * @param string $qid   Q-ID of the place, empty for a text search.
	 * @return array{title:string,page:string,url:string,author:string,license:string,license_url:string,width:int,height:int,score:int}
	 */
	private static function pick( array $hits, string $query, string $qid ): array {
		$recent = self::recent( $query, $qid );
		foreach ( $hits as $hit ) {
			if ( ! isset( $recent[ (string) $hit['title'] ] ) ) {
				return $hit;
			}
		}
		return $hits[0];
	}

	/**
	 * Notes that a file was used for a search term or Q-ID.
	 *
	 * @param string $query Search term.
	 * @param string $qid   Q-ID of the place, empty for a text search.
	 * @param string $title File title.
	 */
	private static function remember( string $query, string $qid, string $title ): void {
		$recent           = self::recent( $query, $qid );
		$recent[ $title ] = time();
		arsort( $recent );
		set_transient( self::recent_key( $query, $qid ), array_slice( $recent, 0, self::RECENT_KEEP, true ), self::RECENT_TTL );
	}

	/**
	 * Files used for a search term within the last month, newest first.
	 *
	 * @param string $query Search term.
	 * @param string $qid   Q-ID of the place, empty for a text search.
	 * @return array<string,int> File title => time of use.
	 */
	private static function recent( string $query, string $qid ): array {
		$used = get_transient( self::recent_key( $query, $qid ) );
		if ( ! is_array( $used ) ) {
			return array();
		}
		$now    = time();
		$recent = array();
		foreach ( $used as $title => $when ) {
			if ( is_string( $title ) && is_int( $when ) && $now - $when < self::RECENT_TTL ) {
				$recent[ $title ] = $when;
			}
		}
		return $recent;
	}

	/**
	 * Key of the list of recently used files for a search term or Q-ID.
	 *
	 * @param string $query Search term.
	 * @param string $qid   Q-ID of the place, empty for a text search.
	 */
	private static function recent_key( string $query, string $qid ): string {
		return self::cache_key( $query, $qid ) . '_used';
	}

	/**
	 * Filters and ranks the files of one API answer.
	 *
	 * @param array<string,mixed> $data  Decoded answer.
	 * @param string              $query Search term.
	 * @return array<int,array{title:string,page:string,url:string,author:string,license:string,license_url:string,width:int,height:int,score:int}>
	 */
	public static function parse( array $data, string $query ): array {
		$pages = $data['query']['pages'] ?? array();
		if ( ! is_array( $pages ) ) {
			return array();
		}
		$hits = array();
		foreach ( $pages as $page ) {
			if ( ! is_array( $page ) ) {
				continue;
			}
			$info = $page['imageinfo'][0] ?? null;
			if ( ! is_array( $info ) ) {
				continue;
			}
			$hit = self::candidate( $page, $info, $query );
			if ( $hit ) {
				$hits[] = $hit;
			}
		}
		usort( $hits, static fn( array $a, array $b ): int => $b['score'] <=> $a['score'] );
		return $hits;
	}

	/**
	 * One usable file, or null when licence, author, quality or content does not fit.
	 *
	 * @param array<string,mixed> $page  Search result.
	 * @param array<string,mixed> $info  Image info.
	 * @param string              $query Search term.
	 * @return array{title:string,page:string,url:string,author:string,license:string,license_url:string,width:int,height:int,score:int}|null
	 */
	private static function candidate( array $page, array $info, string $query ): ?array {
		$title    = (string) ( $page['title'] ?? '' );
		$url      = (string) ( ! empty( $info['thumburl'] ) ? $info['thumburl'] : ( $info['url'] ?? '' ) );
		$page_url = (string) ( $info['descriptionurl'] ?? '' );
		$mime     = (string) ( $info['mime'] ?? '' );
		$width    = (int) ( $info['width'] ?? 0 );
		$height   = (int) ( $info['height'] ?? 0 );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) || $width < self::MIN_WIDTH || $height <= 0 || $width / $height < self::MIN_RATIO ) {
			return null;
		}
		if ( ! self::own_url( $url, self::UPLOAD_HOST ) || ( '' !== $page_url && ! self::own_url( $page_url, self::HOST ) ) ) {
			return null;
		}
		$meta   = is_array( $info['extmetadata'] ?? null ) ? $info['extmetadata'] : array();
		$author = self::clean( self::meta_value( $meta, 'Artist' ) );
		if ( '' === $author || '' !== self::meta_value( $meta, 'Restrictions' ) ) {
			return null;
		}
		$license = self::clean( self::meta_value( $meta, 'LicenseShortName' ) );
		if ( ! self::license_allowed( $meta ) ) {
			return null;
		}
		$text = $title . ' ' . self::clean( self::meta_value( $meta, 'ImageDescription' ) ) . ' ' . self::clean( self::meta_value( $meta, 'Categories' ) );
		if ( preg_match( self::PEOPLE, $text ) || preg_match( self::EXCLUDE, $text ) ) {
			return null;
		}
		$license_url = trim( self::meta_value( $meta, 'LicenseUrl' ) );
		if ( ! str_starts_with( $license_url, 'https://' ) ) {
			$license_url = '';
		}
		$score = self::score( $title, $width, $height, $meta, $query );
		if ( $score < self::MIN_SCORE ) {
			return null; // Weak match: the AI image or the default image is better than an unrelated photo.
		}
		return array(
			'title'       => $title,
			'page'        => $page_url,
			'url'         => $url,
			'author'      => mb_substr( $author, 0, 200 ),
			'license'     => mb_substr( $license, 0, 100 ),
			'license_url' => $license_url,
			'width'       => $width,
			'height'      => $height,
			'score'       => $score,
		);
	}

	/**
	 * Whether the licence of a file is allowed: CC0/PD, CC BY, and CC BY-SA while switched on.
	 *
	 * @param array<string,mixed> $meta Extmetadata.
	 */
	public static function license_allowed( array $meta ): bool {
		$text = self::license_text( $meta );
		if ( '' === $text ) {
			return false;
		}
		if ( preg_match( '/\b(nc|nd|noncommercial|noderiv\w*|nonfree|fair use)\b/', $text ) ) {
			return false;
		}
		if ( str_contains( $text, 'cc0' ) || str_contains( $text, 'public domain' ) || preg_match( '/\bpd\b|pd old|pd usgov|pd self|pd art/', $text ) ) {
			return true;
		}
		$share = str_contains( $text, 'by sa' ) || str_contains( $text, 'sharealike' );
		$by    = preg_match( '/\bby\b/', $text ) || str_contains( $text, 'attribution' );
		$gfdl  = str_contains( $text, 'gfdl' );
		if ( $share ) {
			return self::cc_by_sa();
		}
		return $by && ! $gfdl;
	}

	/**
	 * Normalized licence text from short name, usage terms and licence address.
	 *
	 * @param array<string,mixed> $meta Extmetadata.
	 */
	private static function license_text( array $meta ): string {
		$text = self::meta_value( $meta, 'LicenseShortName' ) . ' ' . self::meta_value( $meta, 'UsageTerms' ) . ' ' . self::meta_value( $meta, 'LicenseUrl' );
		$text = strtolower( self::clean( $text ) );
		return trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', $text ) );
	}

	/**
	 * Value of one extmetadata field.
	 *
	 * @param array<string,mixed> $meta Extmetadata.
	 * @param string              $key  Field.
	 */
	private static function meta_value( array $meta, string $key ): string {
		$value = $meta[ $key ]['value'] ?? '';
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Plain text from a possibly HTML value.
	 *
	 * @param string $value Raw value.
	 */
	private static function clean( string $value ): string {
		$value = html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * Ranking: featured and quality images first, then resolution, format and a title match.
	 *
	 * @param string              $title  File title.
	 * @param int                 $width  Width.
	 * @param int                 $height Height.
	 * @param array<string,mixed> $meta   Extmetadata.
	 * @param string              $query  Search term.
	 */
	private static function score( string $title, int $width, int $height, array $meta, string $query ): int {
		$categories = strtolower( self::clean( self::meta_value( $meta, 'Categories' ) ) );
		$score      = 0;
		if ( str_contains( $categories, 'featured pictures' ) ) {
			$score += 30;
		} elseif ( str_contains( $categories, 'quality images' ) ) {
			$score += 20;
		}
		$score += min( 10, intdiv( $width, 500 ) );
		$ratio  = $width / max( 1, $height );
		$score += max( 0, 10 - (int) round( abs( $ratio - 16 / 9 ) * 5 ) );
		if ( '' !== $query && str_contains( strtolower( $title ), strtolower( $query ) ) ) {
			$score += 10;
		}
		return $score;
	}

	/**
	 * Whether an address is https and on the expected Wikimedia host.
	 *
	 * @param string $url  Address.
	 * @param string $host Host.
	 */
	private static function own_url( string $url, string $host ): bool {
		return str_starts_with( $url, 'https://' ) && strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === $host;
	}

	/**
	 * One GET request with the Wikimedia user agent.
	 *
	 * @param string $url Address.
	 * @return array<string,mixed>
	 * @throws \RuntimeException On network errors, non-2xx answers and invalid JSON.
	 */
	private static function request( string $url ): array {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'User-Agent' => self::user_agent(),
					'Accept'     => 'application/json',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new \RuntimeException( $response->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped on output.
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			throw new \RuntimeException( 'HTTP ' . $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text.
		}
		if ( ! is_array( $data ) ) {
			throw new \RuntimeException( 'Invalid answer' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text.
		}
		return $data;
	}
}
