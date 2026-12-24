<?php
/**
 * Sources without a feed: a sitemap or news sitemap, the links of a front page,
 * or a search at an optional provider. Every request checks robots.txt first,
 * waits the crawl delay and stays on the site.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch;

use Factchecker\Data\Store;
use Factchecker\Grouping\Text;
use Factchecker\Sources\Filter;
use Factchecker\Sources\FailCount;
use Factchecker\Sources\Folders;
use Factchecker\Sources\Listing;
use Factchecker\Sources\Sitemap;

defined( 'ABSPATH' ) || exit;

/**
 * Candidate lists and article rows for sources of type sitemap, page and search.
 */
final class WebSource {

	public const TYPES         = array( 'rss', 'sitemap', 'page', 'search', 'cap' );
	public const MIN_INTERVAL  = 60;
	public const PAGES_OPTION  = 'factchecker_web_pages_per_run';
	private const MAX_DELAY_S  = 10;
	private const MAX_XML      = 5000000;
	private const SITEMAP_HOPS = 3;

	/**
	 * Whether a source type works without a feed.
	 *
	 * @param string $type Source type.
	 */
	public static function is_web( string $type ): bool {
		return in_array( $type, array( 'sitemap', 'page', 'search' ), true );
	}

	/**
	 * Sanitized type, "rss" for anything unknown.
	 *
	 * @param mixed $type Raw value.
	 */
	public static function type( $type ): string {
		return in_array( $type, self::TYPES, true ) ? (string) $type : 'rss';
	}

	/**
	 * Downloads one public page of the same site: robots.txt first, crawl delay
	 * kept, at most five redirects inside the site.
	 *
	 * @param string $url    Address.
	 * @param string $accept Accept header.
	 * @param int    $limit  Most bytes.
	 * @return array{status:string,body:string,final:string,tdm:bool}
	 */
	public static function get( string $url, string $accept = 'text/html,application/xhtml+xml', int $limit = FullText::MAX_BYTES ): array {
		$out    = array(
			'status' => 'network_error',
			'body'   => '',
			'final'  => $url,
			'tdm'    => false,
		);
		$robots = Robots::for_host( $url );
		if ( null === $robots ) {
			return $out;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = ( '' === $path ? '/' : $path ) . ( wp_parse_url( $url, PHP_URL_QUERY ) ? '?' . wp_parse_url( $url, PHP_URL_QUERY ) : '' );
		if ( ! Robots::allows( $robots, $path ) ) {
			$out['status'] = 'robots_blocked';
			return $out;
		}
		$delay = Robots::crawl_delay( $robots );
		if ( $delay > self::MAX_DELAY_S ) {
			$out['status'] = 'crawl_delay';
			return $out;
		}
		$current = $url;
		for ( $hop = 0; $hop <= 5; $hop++ ) {
			if ( ! Url::same_site( $url, $current ) || ! Url::allowed( $current, true ) ) {
				$out['status'] = 'redirect_rejected';
				return $out;
			}
			if ( $delay > 0 && $hop >= 0 ) {
				usleep( (int) ( min( $delay, 3 ) * 1000000 ) );
			}
			$response = wp_safe_remote_get(
				$current,
				array(
					'timeout'             => 10,
					'redirection'         => 0,
					'limit_response_size' => $limit,
					'user-agent'          => 'Factchecker/' . FACTCHECKER_VERSION . ' (WordPress; article text)',
					'headers'             => array( 'Accept' => $accept ),
				)
			);
			if ( is_wp_error( $response ) ) {
				return $out;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 && wp_remote_retrieve_header( $response, 'location' ) ) {
				$current = Url::absolute( $current, (string) wp_remote_retrieve_header( $response, 'location' ) );
				continue;
			}
			$out['final'] = $current;
			if ( 200 !== $code ) {
				$out['status'] = 'http_error';
				return $out;
			}
			$header = strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) );
			$body   = (string) wp_remote_retrieve_body( $response );
			if ( preg_match( '/charset=["\']?([\w-]+)/', $header, $m ) && 'utf-8' !== strtolower( $m[1] ) && in_array( strtoupper( $m[1] ), array_map( 'strtoupper', mb_list_encodings() ), true ) ) {
				$body = (string) mb_convert_encoding( $body, 'UTF-8', $m[1] );
			}
			$out['status'] = 'ok';
			$out['body']   = $body;
			$out['tdm']    = '1' === trim( (string) wp_remote_retrieve_header( $response, 'tdm-reservation' ) );
			$out['type']   = trim( explode( ';', $header )[0] );
			return $out;
		}
		$out['status'] = 'redirect_rejected';
		return $out;
	}

	/**
	 * Candidate articles of a source.
	 *
	 * @param array<string,mixed> $config type, address, rules (text), query, language, country.
	 * @return array{items:array<int,array{url:string,title:string,published:int,text:string}>,error:string}
	 */
	public static function candidates( array $config ): array {
		$type    = self::type( $config['type'] ?? '' );
		$address = (string) ( $config['address'] ?? '' );
		$rules   = Listing::rules( (string) ( $config['rules'] ?? '' ) );
		if ( 'search' === $type ) {
			return self::search( $config, $rules );
		}
		if ( ! Url::allowed( $address, true ) ) {
			return self::failed( __( 'This address cannot be fetched (not public).', 'cross-source-fact-check' ) );
		}
		return 'sitemap' === $type ? self::from_sitemap( $address, $rules ) : self::from_page( $address, $rules );
	}

	/**
	 * Error result.
	 *
	 * @param string $message Message.
	 * @return array{items:array<int,array{url:string,title:string,published:int,text:string}>,error:string}
	 */
	private static function failed( string $message ): array {
		return array(
			'items' => array(),
			'error' => $message,
		);
	}

	/**
	 * Readable text for a failed download.
	 *
	 * @param string $status Status of get().
	 */
	private static function status_text( string $status ): string {
		if ( 'crawl_delay' === $status ) {
			return __( 'The site asks for a crawl delay that is too long.', 'cross-source-fact-check' );
		}
		return ucfirst( FullText::status_labels()[ $status ] ?? $status );
	}

	/**
	 * Articles from a sitemap, a news sitemap or a sitemap index.
	 *
	 * @param string                                                                 $address Sitemap address, or any address of the site.
	 * @param array{pattern:string[],exclude:string[],selector:string,min_title:int} $rules   Rules.
	 * @return array{items:array<int,array{url:string,title:string,published:int,text:string}>,error:string}
	 */
	private static function from_sitemap( string $address, array $rules ): array {
		$queue = array( $address );
		if ( ! preg_match( '/\.xml(?:\.gz)?(?:\?|$)/i', $address ) ) {
			$robots = Robots::for_host( $address );
			$queue  = $robots ? Sitemap::from_robots( $robots ) : array();
			$queue  = $queue ?: Sitemap::known_paths( $address );
		}
		$items = array();
		$seen  = 0;
		$last  = '';
		while ( $queue && $seen < self::SITEMAP_HOPS ) {
			$next = array_shift( $queue );
			++$seen;
			$page = self::get( $next, 'application/xml,text/xml', self::MAX_XML );
			if ( 'ok' !== $page['status'] || ! Sitemap::is_sitemap( $page['body'] ) ) {
				$last = 'ok' === $page['status'] ? __( 'The file is not a sitemap.', 'cross-source-fact-check' ) : self::status_text( $page['status'] );
				continue;
			}
			$parsed = Sitemap::parse( $page['body'], $address );
			foreach ( $parsed['entries'] as $entry ) {
				$items[ $entry['url'] ] = $entry + array( 'text' => '' );
			}
			// News sitemaps first when an index lists several.
			$children = $parsed['index'];
			usort( $children, static fn( string $a, string $b ): int => (int) str_contains( strtolower( $b ), 'news' ) <=> (int) str_contains( strtolower( $a ), 'news' ) );
			$queue = array_merge( $queue, array_slice( $children, 0, 2 ) );
		}
		$items = self::select( array_values( $items ), $rules, false );
		return array(
			'items' => $items,
			'error' => $items ? '' : ( '' !== $last ? $last : __( 'No articles found in the sitemap.', 'cross-source-fact-check' ) ),
		);
	}

	/**
	 * Article links from a front page; Tavily finds links when the page yields none.
	 *
	 * @param string                                                                 $address Page address.
	 * @param array{pattern:string[],exclude:string[],selector:string,min_title:int} $rules   Rules.
	 * @return array{items:array<int,array{url:string,title:string,published:int,text:string}>,error:string}
	 */
	private static function from_page( string $address, array $rules ): array {
		$page = self::get( $address );
		if ( 'ok' !== $page['status'] ) {
			return self::failed( self::status_text( $page['status'] ) );
		}
		$items = array_map(
			static fn( array $link ): array => $link + array(
				'published' => 0,
				'text'      => '',
			),
			Listing::links( $page['body'], $page['final'], $rules )
		);
		if ( ! $items && Providers::available( 'fetch' ) ) {
			foreach ( (array) Providers::map( $address ) as $url ) {
				if ( Url::same_site( $address, $url ) ) {
					$items[] = array(
						'url'       => $url,
						'title'     => '',
						'published' => 0,
						'text'      => '',
					);
				}
			}
			$items = self::select( $items, $rules, true );
		}
		if ( $items ) {
			return array(
				'items' => $items,
				'error' => '',
			);
		}
		$script = (bool) preg_match( '/id=["\'](?:root|__next|__nuxt|app)["\']|__NEXT_DATA__|ng-version/i', $page['body'] ) && substr_count( strtolower( $page['body'] ), '<a ' ) < 10;
		return self::failed( $script ? __( 'The page is built with JavaScript, which is not supported. Use a sitemap or a feed.', 'cross-source-fact-check' ) : __( 'No article links found. Adjust the rules.', 'cross-source-fact-check' ) );
	}

	/**
	 * Search results of the optional provider.
	 *
	 * @param array<string,mixed>                                                    $config Source settings.
	 * @param array{pattern:string[],exclude:string[],selector:string,min_title:int} $rules  Rules (patterns are the allowed domains).
	 * @return array{items:array<int,array{url:string,title:string,published:int,text:string}>,error:string}
	 */
	private static function search( array $config, array $rules ): array {
		$query = trim( (string) ( $config['query'] ?? '' ) );
		if ( '' === $query ) {
			return self::failed( __( 'Enter search terms.', 'cross-source-fact-check' ) );
		}
		if ( ! Providers::available( 'search' ) ) {
			return self::failed( __( 'Search is not available: no connector or replacement (Yep) with a limit left today.', 'cross-source-fact-check' ) );
		}
		$result = Providers::search(
			$query,
			array(
				'language'        => (string) ( $config['language'] ?? '' ),
				'country'         => strtolower( (string) ( $config['country'] ?? '' ) ),
				'include_domains' => $rules['pattern'],
				'since'           => time() - 3 * DAY_IN_SECONDS,
			)
		);
		if ( null === $result ) {
			return self::failed( __( 'The search service did not answer.', 'cross-source-fact-check' ) );
		}
		$items = array();
		foreach ( $result as $row ) {
			if ( Url::allowed( $row['url'] ) ) {
				$items[] = $row;
			}
		}
		return array(
			'items' => self::select( $items, $rules, false, false ),
			'error' => $items ? '' : __( 'The search found nothing.', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Applies the include and exclude rules of a source to candidates.
	 *
	 * @param array<int,array{url:string,title:string,published:int,text:string}>   $items         Candidates.
	 * @param array{pattern:string[],exclude:string[],selector:string,min_title:int} $rules         Rules.
	 * @param bool                                                                   $keep_untitled Keep candidates without headline.
	 * @param bool                                                                   $patterns      Apply the include patterns (not for search, where they are domains).
	 * @return array<int,array{url:string,title:string,published:int,text:string}>
	 */
	private static function select( array $items, array $rules, bool $keep_untitled, bool $patterns = true ): array {
		$out = array();
		foreach ( $items as $item ) {
			if ( $patterns && $rules['pattern'] && ! array_filter( $rules['pattern'], static fn( string $p ): bool => Listing::matches( $item['url'], $p ) ) ) {
				continue;
			}
			if ( array_filter( $rules['exclude'], static fn( string $p ): bool => Listing::matches( $item['url'], $p ) ) ) {
				continue;
			}
			if ( '' !== $item['title'] && mb_strlen( $item['title'] ) < min( $rules['min_title'], 10 ) ) {
				continue;
			}
			if ( '' === $item['title'] && ! $keep_untitled && ! preg_match( '#/[^/]{12,}#', (string) wp_parse_url( $item['url'], PHP_URL_PATH ) ) ) {
				continue;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * What fetching a source would find, without storing anything.
	 *
	 * @param array<string,mixed> $config See candidates().
	 * @return array{items:array<int,array{url:string,title:string,published:int,new:bool}>,error:string}
	 */
	public static function preview( array $config ): array {
		$found = self::candidates( $config );
		$uids  = array();
		foreach ( $found['items'] as $i => $item ) {
			$uids[ $i ] = Url::identity( $item['url'], $item['title'], (string) ( $config['address'] ?? '' ) );
		}
		$known = Store::existing( array_values( $uids ) );
		$rows  = array();
		foreach ( array_slice( $found['items'], 0, 30, true ) as $i => $item ) {
			$rows[] = array(
				'url'       => $item['url'],
				'title'     => $item['title'],
				'published' => $item['published'],
				'new'       => ! isset( $known[ $uids[ $i ] ] ),
			);
		}
		return array(
			'items' => $rows,
			'error' => $found['error'],
		);
	}

	/**
	 * Fetches a source of type sitemap, page or search and stores new articles.
	 *
	 * @param \WP_Post $source Source post.
	 * @param int      $now    Current time.
	 * @return array{new:int,updated:int}
	 */
	public static function fetch( \WP_Post $source, int $now ): array {
		$type    = self::type( get_post_meta( $source->ID, 'fc_source_type', true ) );
		$address = (string) get_post_meta( $source->ID, 'fc_feed_url', true );
		$query   = (string) get_post_meta( $source->ID, 'fc_search_query', true );
		$found   = self::candidates(
			array(
				'type'     => $type,
				'address'  => $address,
				'rules'    => (string) get_post_meta( $source->ID, 'fc_page_rules', true ),
				'query'    => $query,
				'language' => (string) get_post_meta( $source->ID, 'fc_language', true ),
				'country'  => (string) get_post_meta( $source->ID, 'fc_country', true ),
			)
		);
		update_post_meta( $source->ID, 'fc_last_fetch', $now );
		update_post_meta( $source->ID, 'fc_last_error', mb_substr( $found['error'], 0, 300 ) );
		FailCount::record( $source->ID, '' === (string) $found['error'] );
		if ( ! $found['items'] ) {
			update_post_meta( $source->ID, 'fc_last_count', 0 );
			return array(
				'new'     => 0,
				'updated' => 0,
			);
		}
		$identity = 'search' === $type ? 'search:' . $query : $address;
		$uids     = array();
		foreach ( $found['items'] as $i => $item ) {
			$uids[ $i ] = Url::identity( $item['url'], $item['title'], $identity );
		}
		$known  = Store::existing( array_values( $uids ) );
		$rules  = Filter::parse( Folders::rules_for( $source->ID ) );
		$budget = max( 0, min( 30, (int) get_option( self::PAGES_OPTION, 8 ) ) );
		$rows   = array();
		foreach ( $found['items'] as $i => $item ) {
			if ( isset( $known[ $uids[ $i ] ] ) ) {
				continue;
			}
			$row = self::article( $source->ID, $item, $uids[ $i ], $identity, 'page' === $type || 'sitemap' === $type, $budget, $now );
			if ( ! $row ) {
				continue;
			}
			if ( $rules && ! Filter::passes(
				$rules,
				array(
					'title'     => $row['title'],
					'text'      => $row['rss_text'],
					'sections'  => array(),
					'language'  => strtolower( (string) get_post_meta( $source->ID, 'fc_language', true ) ),
					'published' => $row['published_at'],
				),
				$now
			) ) {
				continue;
			}
			$rows[ $row['uid'] ] = $row;
		}
		$result = Fetcher::store( $rows, $now );
		update_post_meta( $source->ID, 'fc_last_count', count( $found['items'] ) );
		update_post_meta( $source->ID, 'fc_last_new', $result['new'] );
		return $result;
	}

	/**
	 * One article row for a candidate; downloads the page within the budget.
	 *
	 * @param int                                                     $source_id Source post id.
	 * @param array{url:string,title:string,published:int,text:string} $item      Candidate.
	 * @param string                                                  $uid       Identity.
	 * @param string                                                  $identity  Feed/identity string.
	 * @param bool                                                    $download  Download the article page.
	 * @param int                                                     $budget    Pages left (by reference).
	 * @param int                                                     $now       Current time.
	 * @return array<string,mixed>|null
	 */
	private static function article( int $source_id, array $item, string $uid, string $identity, bool $download, int &$budget, int $now ): ?array {
		$title     = Text::prose( $item['title'] );
		$text      = Text::prose( $item['text'] );
		$origin    = '' === $text ? 'rss' : 'meta';
		$status    = '';
		$image     = '';
		$published = $item['published'];
		$cache     = 'fc_nonarticle_' . md5( $item['url'] );
		if ( $download ) {
			if ( $budget <= 0 || false !== get_transient( $cache ) ) {
				return null;
			}
			--$budget;
			$page = self::get( $item['url'] );
			if ( 'ok' === $page['status'] && $page['tdm'] ) {
				$page['status'] = 'tdm_reserved';
			}
			if ( 'ok' !== $page['status'] ) {
				$status    = $page['status'];
				$remote_ok = in_array( $status, array( 'network_error', 'http_error' ), true ) && Providers::available( 'fetch' ) && Robots::url_allowed( $item['url'] );
				$remote    = $remote_ok ? Providers::extract_with_origin( $item['url'] ) : null;
				if ( null === $remote || '' === $title ) {
					return null;
				}
				$text   = Text::prose( $remote['text'] );
				$origin = $remote['origin'];
				$status = 'success';
			} else {
				$meta = FullText::page_meta( $page['body'] );
				if ( ! $meta['article'] ) {
					set_transient( $cache, 1, 7 * DAY_IN_SECONDS );
					return null;
				}
				$title     = '' !== $title ? $title : Text::prose( $meta['headline'] );
				$published = $published ?: $meta['published'];
				$image     = FullText::image( $page['body'], $page['final'] );
				$extracted = '' === $title ? array( 'status' => 'no_article_text' ) : FullText::extract( $title, $item['url'], $page['final'], $page['body'] );
				$status    = $extracted['status'];
				if ( 'success' === $status ) {
					$text   = $extracted['text'];
					$origin = 'linked_article';
				} elseif ( 'paywall' === $status || 'no_article_text' === $status || 'title_mismatch' === $status ) {
					// Metadata teaser only; a paywall is never bypassed.
					$text   = Text::prose( $meta['description'] );
					$origin = '' === $text ? 'rss' : 'meta';
				} elseif ( 'tdm_reserved' === $status ) {
					return null;
				}
			}
		}
		if ( '' === $title ) {
			return null;
		}
		return array(
			'uid'              => $uid,
			'source_id'        => $source_id,
			'publisher'        => mb_substr( Url::host( $item['url'] ), 0, 190 ),
			'url'              => $item['url'],
			'title'            => $title,
			'rss_text'         => mb_substr( $text, 0, 24000 ),
			'text'             => mb_substr( $text, 0, 24000 ),
			'text_origin'      => $origin,
			'image_url'        => $image,
			'categories'       => '[]',
			'fetch_status'     => $status,
			'fetch_attempt_at' => $download ? $now : 0,
			'published_at'     => $published > 0 ? min( $published, $now ) : 0,
			'first_seen_at'    => $now,
			'updated_at'       => $now,
		);
	}
}
