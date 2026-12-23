<?php
/**
 * External evidence search for claims the own stock does not cover: the news
 * search of Yep and the article text of Tavily, only through the existing
 * connections and their gates.
 *
 * A finding counts only when the plugin has stored the text itself and the quote
 * of the hit is found verbatim in it. robots.txt, paywalls and consent pages are
 * never bypassed, and only sources on the allowlist (Budget::evidence_domains())
 * or the include_domains of the search are quoted. The daily limit per article,
 * the price cap per article, the daily price cap over all articles and the off
 * switch after repeated failures come from Budget: an exhausted limit returns the
 * clear fallback code without a request and without counting anything.
 *
 * @package Factchecker
 */

namespace Factchecker\Check;

use Factchecker\Connectors\Budget;
use Factchecker\Data\Store;
use Factchecker\Fetch\Drivers\Tavily;
use Factchecker\Fetch\Drivers\Yep;
use Factchecker\Fetch\FullText;
use Factchecker\Fetch\Providers;
use Factchecker\Fetch\Robots;
use Factchecker\Fetch\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Search for evidence outside the own stock, limited and verified.
 *
 * The services are replaceable for tests, so no request leaves the machine:
 * "search" receives (query, options) and returns the hits of Providers::search()
 * or null, "fetch" receives (url) and returns the article text or null,
 * "robots" receives (url) and returns whether the page may be fetched, "store"
 * receives the row of an article and returns its id, "load" receives that id and
 * returns the stored row or null. With an injected "search" or "fetch" the
 * availability check of the connections is skipped.
 */
final class ExternalSearch {

	/**
	 * Origin of a stored external text: fetched by the plugin, not from a portal source.
	 */
	public const ORIGIN = 'external_search';

	/**
	 * A text shorter than this is a snippet, not an article.
	 */
	public const MIN_CHARS = 400;

	public const MAX_CHARS = 24000;

	/**
	 * Hits of one search that are stored and checked at most.
	 */
	public const MAX_RESULTS = 3;

	/**
	 * Stance of a finding: the search engine proposed the quote for the claim.
	 * A contradiction cannot be told without the model pass and is never guessed here.
	 */
	public const STANCE = 'stuetzt';

	public const FOUND       = 'found';
	public const NONE        = 'none';
	public const UNAVAILABLE = 'unavailable';
	public const FAILED      = 'error';

	/**
	 * Replacement services for tests; null uses the real drivers.
	 *
	 * @var array<string,callable>|null
	 */
	private static ?array $services = null;

	/**
	 * Sets replacement services (tests).
	 *
	 * @param array<string,callable>|null $services Keys search, fetch, robots and store, or null for the drivers.
	 */
	public static function set_services( ?array $services ): void {
		self::$services = $services;
	}

	/**
	 * Drops the replacement services.
	 */
	public static function reset_services(): void {
		self::$services = null;
	}

	/**
	 * Whether a claim needs the external search: a checkable fact without a quoted
	 * piece of evidence from the own stock.
	 *
	 * @param array<string,mixed> $claim Claim with kind, text and evidence (source_id, stance, quote).
	 */
	public static function needs_search( array $claim ): bool {
		if ( '' === trim( (string) ( $claim['text'] ?? '' ) ) ) {
			return false;
		}
		if ( 'tatsache' !== (string) ( $claim['kind'] ?? 'tatsache' ) ) {
			return false;
		}
		foreach ( (array) ( $claim['evidence'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || '' === trim( (string) ( $item['quote'] ?? '' ) ) ) {
				continue;
			}
			if ( in_array( (string) ( $item['stance'] ?? '' ), array( 'stuetzt', 'teilweise', 'widerspricht' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Searches outside evidence for one claim and verifies it against the stored text.
	 *
	 * The status is "found" or "none" after a search, "unavailable" without a usable
	 * connection and the code of Budget::evidence_block() ("article", "limit", "errors")
	 * when the search must not run; "block" names that code ("" when the search may run).
	 * Only "found" and "none" mean a request was made.
	 *
	 * A hit counts only when its host is on the allowlist and in the include_domains of
	 * the search, robots.txt allows the page, the fetched text is no paywall or consent
	 * page, the plugin stored that text itself and Anchor::evidence() finds the quote of
	 * the hit verbatim in the stored row (the row read back by "load").
	 *
	 * @param int                 $article_id Article (Beitrag) id, the key of the daily limit.
	 * @param string              $claim      Checkable claim.
	 * @param array<string,mixed> $options    language, country, include_domains, since (timestamp), limit (hits).
	 * @return array{status:string,searched:bool,query:string,block:string,hits:int,findings:array<int,array<string,mixed>>,evidence:array<int,array<string,mixed>>,protocol:array<int,array<string,mixed>>}
	 */
	public static function find( int $article_id, string $claim, array $options = array() ): array {
		$claim = trim( $claim );
		if ( '' === $claim ) {
			return self::result( self::NONE, '' );
		}
		$block = Budget::evidence_block( $article_id );
		if ( '' !== $block ) {
			return self::result( $block, $claim, $block );
		}
		if ( ! self::available() ) {
			return self::result( self::UNAVAILABLE, $claim );
		}
		$limit    = min( self::MAX_RESULTS, max( 1, (int) ( $options['limit'] ?? self::MAX_RESULTS ) ) );
		$estimate = self::search_cost() + $limit * Tavily::PRICE;
		if ( ! Budget::reserve_evidence( $article_id, $estimate ) ) {
			return self::result( 'limit', $claim, 'limit' );
		}
		$services = self::services();
		$query_op = $options;
		$allow    = Budget::evidence_domains();
		$asked    = Budget::normalize_domains( array_map( 'strval', (array) ( $options['include_domains'] ?? array() ) ) );
		unset( $query_op['limit'] );
		try {
			$hits = ( $services['search'] )( mb_substr( $claim, 0, 300 ), $query_op );
		} catch ( \Throwable $e ) {
			$hits = null;
		}
		if ( ! is_array( $hits ) ) {
			Budget::record_evidence_error();
			Budget::commit_evidence( $article_id, $estimate, self::search_cost() );
			return self::result( self::FAILED, $claim );
		}
		Budget::record_evidence_success();
		$result         = self::result( self::NONE, $claim );
		$result['hits'] = count( $hits );
		$fetches        = 0;
		foreach ( array_slice( array_values( $hits ), 0, $limit ) as $hit ) {
			$url   = is_array( $hit ) ? (string) ( $hit['url'] ?? '' ) : '';
			$title = is_array( $hit ) ? trim( (string) ( $hit['title'] ?? '' ) ) : '';
			$quote = is_array( $hit ) ? trim( (string) ( $hit['text'] ?? '' ) ) : '';
			if ( ! preg_match( '#^https?://#i', $url ) || ! Url::allowed( $url ) ) {
				$result['protocol'][] = self::step( $url, $title, 'address' );
				continue;
			}
			if ( $allow && ! self::host_allowed( $url, $allow ) ) {
				$result['protocol'][] = self::step( $url, $title, 'domain' );
				continue;
			}
			if ( $asked && ! self::host_allowed( $url, $asked ) ) {
				$result['protocol'][] = self::step( $url, $title, 'domain' );
				continue;
			}
			try {
				$robots = (bool) ( $services['robots'] )( $url );
			} catch ( \Throwable $e ) {
				$robots = false;
			}
			if ( ! $robots ) {
				$result['protocol'][] = self::step( $url, $title, 'robots' );
				continue;
			}
			++$fetches;
			try {
				$text = ( $services['fetch'] )( $url );
			} catch ( \Throwable $e ) {
				Budget::record_evidence_error();
				$result['protocol'][] = self::step( $url, $title, 'fetch_error' );
				continue;
			}
			$text = is_string( $text ) ? mb_substr( trim( $text ), 0, self::MAX_CHARS ) : '';
			if ( '' === $text ) {
				$result['protocol'][] = self::step( $url, $title, 'no_text' );
				continue;
			}
			if ( mb_strlen( $text ) < self::MIN_CHARS ) {
				$result['protocol'][] = self::step( $url, $title, 'short' );
				continue;
			}
			$barrier = FullText::barrier( array(), $text );
			if ( null !== $barrier ) {
				$result['protocol'][] = self::step( $url, $title, $barrier );
				continue;
			}
			if ( '' === $quote ) {
				$result['protocol'][] = self::step( $url, $title, 'no_quote' );
				continue;
			}
			$source = array(
				'title' => $title,
				'text'  => $text,
			);
			if ( ! Checker::quote_found( $quote, $source ) ) {
				$result['protocol'][] = self::step( $url, $title, 'quote' );
				continue;
			}
			$now    = time();
			$row    = self::row( $url, $title, $text, (int) ( $hit['published'] ?? 0 ), $now );
			$stored = (int) ( $services['store'] )( $row );
			if ( $stored <= 0 ) {
				$result['protocol'][] = self::step( $url, $title, 'not_stored' );
				continue;
			}
			try {
				$stored_row = ( $services['load'] )( $stored );
			} catch ( \Throwable $e ) {
				$stored_row = null;
			}
			if ( ! is_array( $stored_row ) ) {
				$result['protocol'][] = self::step( $url, $title, 'not_stored' );
				continue;
			}
			$verified = Anchor::evidence( $stored, $quote, $stored_row );
			if ( null === $verified['evidence'] ) {
				$result['protocol'][] = self::step( $url, $title, $verified['reason'] );
				continue;
			}
			$result['findings'][] = array(
				'article_id' => $stored,
				'url'        => $url,
				'publisher'  => (string) $row['publisher'],
				'title'      => $title,
				'quote'      => $quote,
				'stance'     => self::STANCE,
			);
			$result['evidence'][] = $verified['evidence'];
			$result['protocol'][] = self::step( $url, $title, self::FOUND );
		}
		Budget::commit_evidence( $article_id, $estimate, self::search_cost() + $fetches * Tavily::PRICE );
		$result['status']   = $result['findings'] ? self::FOUND : self::NONE;
		$result['searched'] = true;
		return $result;
	}

	/**
	 * Adds the verified findings of the external search to the claims that need it.
	 *
	 * Searching stops as soon as a limit, the off switch or a missing connection blocks it;
	 * the remaining claims keep their evidence unchanged.
	 *
	 * @param int                            $article_id Article (Beitrag) id.
	 * @param array<int,array<string,mixed>> $claims     Claims with kind, text and evidence.
	 * @param array<string,mixed>            $options    As for find().
	 * @return array{claims:array<int,array<string,mixed>>,protocol:array<int,array<string,mixed>>,searched:int,found:int}
	 */
	public static function augment( int $article_id, array $claims, array $options = array() ): array {
		$protocol = array();
		$searched = 0;
		$found    = 0;
		foreach ( $claims as $index => $claim ) {
			if ( ! is_array( $claim ) || ! self::needs_search( $claim ) ) {
				continue;
			}
			$result     = self::find( $article_id, (string) ( $claim['text'] ?? '' ), $options );
			$searched  += $result['searched'] ? 1 : 0;
			$found     += count( $result['findings'] );
			$protocol[] = array(
				'claim'    => (string) ( $claim['text'] ?? '' ),
				'query'    => $result['query'],
				'status'   => $result['status'],
				'block'    => $result['block'],
				'searched' => $result['searched'],
				'hits'     => $result['hits'],
				'findings' => count( $result['findings'] ),
				'protocol' => $result['protocol'],
			);
			if ( $result['evidence'] ) {
				$claims[ $index ]['evidence'] = array_merge(
					(array) ( $claim['evidence'] ?? array() ),
					$result['evidence']
				);
			}
			if ( in_array( $result['status'], array( 'article', 'limit', 'errors', self::UNAVAILABLE ), true ) ) {
				break;
			}
		}
		return array(
			'claims'   => $claims,
			'protocol' => $protocol,
			'searched' => $searched,
			'found'    => $found,
		);
	}

	/**
	 * Whether the drivers may run: the real connections need a search and a text connection,
	 * with injected services the test decides.
	 */
	private static function available(): bool {
		$services = self::$services ?? array();
		if ( ! isset( $services['search'] ) && ! Providers::available( 'search' ) ) {
			return false;
		}
		return isset( $services['fetch'] ) || Providers::available( 'fetch' );
	}

	/**
	 * Whether a host lies on an allowlist: exact host or a subdomain of an entry.
	 * An entry with "*" matches like a wildcard ("*.example.org" matches
	 * "news.example.org", not "example.org").
	 *
	 * @param string   $url     Address.
	 * @param string[] $domains Normalized hosts (see Budget::normalize_domains()).
	 */
	private static function host_allowed( string $url, array $domains ): bool {
		$host = Url::host( $url );
		if ( '' === $host ) {
			return false;
		}
		foreach ( $domains as $domain ) {
			$domain = (string) $domain;
			if ( str_contains( $domain, '*' ) ) {
				$pattern = '#^' . str_replace( '\*', '.*', preg_quote( $domain, '#' ) ) . '$#';
				if ( preg_match( $pattern, $host ) ) {
					return true;
				}
				continue;
			}
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Cost of one search with Yep: its default when the answer carries no api_cost.
	 */
	private static function search_cost(): float {
		return Yep::cost( array() );
	}

	/**
	 * The real services, completed with the replacement ones.
	 *
	 * @return array<string,callable>
	 */
	private static function services(): array {
		$defaults = array(
			'search' => static fn( string $query, array $options ): ?array => Providers::search( $query, $options ),
			'fetch'  => static fn( string $url ): ?string => Providers::extract( $url ),
			'robots' => static fn( string $url ): bool => Robots::url_allowed( $url ),
			'store'  => static fn( array $row ): int => Store::insert_article( $row ),
			'load'   => static fn( int $id ): ?array => Store::article( $id ),
		);
		return array_merge( $defaults, self::$services ?? array() );
	}

	/**
	 * Row of an article for the store: the text the plugin fetched itself, no portal source.
	 *
	 * @param string $url       Address.
	 * @param string $title     Headline.
	 * @param string $text      Stored text.
	 * @param int    $published Publication time, 0 when unknown.
	 * @param int    $now       Current time.
	 * @return array<string,mixed>
	 */
	private static function row( string $url, string $title, string $text, int $published, int $now ): array {
		return array(
			'uid'              => Url::identity( $url, $title ),
			'source_id'        => 0,
			'publisher'        => mb_substr( Url::host( $url ), 0, 190 ),
			'url'              => $url,
			'title'            => $title,
			'rss_text'         => '',
			'text'             => $text,
			'text_origin'      => self::ORIGIN,
			'image_url'        => '',
			'categories'       => '[]',
			'fetch_status'     => 'success',
			'fetch_attempt_at' => $now,
			'published_at'     => $published > 0 ? min( $published, $now ) : 0,
			'first_seen_at'    => $now,
			'updated_at'       => $now,
		);
	}

	/**
	 * One line of the protocol.
	 *
	 * @param string $url    Address.
	 * @param string $title  Headline.
	 * @param string $result Outcome: found, address, domain, robots, fetch_error, no_text, short, paywall, consent_or_login, no_quote, quote, not_stored.
	 * @return array{url:string,title:string,result:string}
	 */
	private static function step( string $url, string $title, string $result ): array {
		return array(
			'url'    => $url,
			'title'  => $title,
			'result' => $result,
		);
	}

	/**
	 * Empty result with a status and the query.
	 *
	 * @param string $status Status code.
	 * @param string $query  Search terms.
	 * @param string $block  Code of Budget::evidence_block(), "" when the search may run.
	 * @return array{status:string,searched:bool,query:string,block:string,hits:int,findings:array<int,array<string,mixed>>,evidence:array<int,array<string,mixed>>,protocol:array<int,array<string,mixed>>}
	 */
	private static function result( string $status, string $query, string $block = '' ): array {
		return array(
			'status'   => $status,
			'searched' => false,
			'query'    => $query,
			'block'    => $block,
			'hits'     => 0,
			'findings' => array(),
			'evidence' => array(),
			'protocol' => array(),
		);
	}
}
