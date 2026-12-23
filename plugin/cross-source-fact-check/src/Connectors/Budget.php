<?php
/**
 * Daily counters and limits of the connectors: one set per connector and a total over all of them.
 *
 * Checks and fetching share it: reserve() before work, commit() after it. The external evidence
 * search has its own daily limit per article, a daily price cap over all articles, an allowlist of
 * domains and switches off for the day after repeated failures.
 *
 * @package Factchecker
 */

namespace Factchecker\Connectors;

use Factchecker\Connections\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Counters live in the option factchecker_connector_usage (one day, then reset); the total limit in
 * factchecker_connector_total_limit and the limit of the evidence search in factchecker_evidence_limit.
 * A total limit of 0 means "no extra cap" (each connector still needs its own limits).
 */
final class Budget {

	public const USAGE_OPTION = 'factchecker_connector_usage';
	public const TOTAL_OPTION = 'factchecker_connector_total_limit';

	/**
	 * Own limits per scope (ressort) inside the total limit option.
	 */
	public const SCOPES_KEY = 'scopes';

	public const EVIDENCE_OPTION = 'factchecker_evidence_limit';

	public const EVIDENCE_DOMAINS_OPTION = 'factchecker_evidence_domains';

	public const EVIDENCE_DAILY_OPTION = 'factchecker_evidence_daily_limit';

	/**
	 * Failures of the evidence search in a row that switch it off for the rest of the day.
	 */
	public const EVIDENCE_MAX_ERRORS = 3;

	public const EVIDENCE_DEFAULT_SEARCHES = 4;
	public const EVIDENCE_DEFAULT_COST     = '0.20';

	/**
	 * Daily price cap of the evidence search over all articles: 1 EUR, approved for real trial runs.
	 * The amount is kept in the site currency like every other limit.
	 */
	public const EVIDENCE_DEFAULT_DAILY_COST = '1.00';

	/**
	 * Total limit over all connectors per day, for one ressort when a scope key is given.
	 * Without a scope key, and for a scope without own values, the global limit applies.
	 *
	 * @param string $scope Optional scope key (ressort).
	 * @return array{checks:int,cost:string} Checks (0 = no cap) and cost in the site currency (empty/0 = no cap).
	 */
	public static function total_limit( string $scope = '' ): array {
		$o      = (array) get_option( self::TOTAL_OPTION, array() );
		$scoped = '' !== $scope && isset( $o[ self::SCOPES_KEY ][ $scope ] );
		$own    = $scoped ? (array) $o[ self::SCOPES_KEY ][ $scope ] : $o;
		return array(
			'checks' => max( 0, (int) ( $own['checks'] ?? 0 ) ),
			'cost'   => (string) ( $own['cost'] ?? '' ),
		);
	}

	/**
	 * Saves the total limit, for one ressort when a scope key is given.
	 *
	 * @param int    $checks Checks per day, 0 = no cap.
	 * @param string $cost   Cost per day in the site currency, empty or 0 = no cap.
	 * @param string $scope  Optional scope key (ressort).
	 */
	public static function set_total_limit( int $checks, string $cost, string $scope = '' ): void {
		$row = array(
			'checks' => max( 0, $checks ),
			'cost'   => $cost,
		);
		if ( '' === $scope ) {
			update_option( self::TOTAL_OPTION, $row, false );
			return;
		}
		$o                               = (array) get_option( self::TOTAL_OPTION, array() );
		$o[ self::SCOPES_KEY ][ $scope ] = $row;
		update_option( self::TOTAL_OPTION, $o, false );
	}

	/**
	 * Total cost limit in US dollars, 0 = no cap, for one ressort when a scope key is given.
	 *
	 * @param string $scope Optional scope key (ressort).
	 */
	public static function total_cost_limit_usd( string $scope = '' ): float {
		$amount = (float) str_replace( ',', '.', self::total_limit( $scope )['cost'] );
		return $amount > 0 ? Currency::to_usd( $amount, Currency::code(), Currency::rate() ) : 0.0;
	}

	/**
	 * Checks with this connector today.
	 *
	 * @param Connector $c Connector.
	 */
	public static function used_today( Connector $c ): int {
		return (int) ( self::today()['checks'][ $c->id ] ?? 0 );
	}

	/**
	 * Cost of this connector today in US dollars.
	 *
	 * @param Connector $c Connector.
	 */
	public static function cost_today( Connector $c ): float {
		return (float) ( self::today()['usd'][ $c->id ] ?? 0 );
	}

	/**
	 * Checks with any connector today.
	 */
	public static function total_used_today(): int {
		return (int) ( self::today()['total_checks'] ?? 0 );
	}

	/**
	 * Cost of all connectors today in US dollars.
	 */
	public static function total_cost_today(): float {
		return (float) ( self::today()['total_usd'] ?? 0 );
	}

	/**
	 * Whether the connector has room today: its own limits and the total limit.
	 *
	 * @param Connector $c Connector.
	 */
	public static function allows( Connector $c ): bool {
		$config = $c->config();
		if ( null === $config || self::used_today( $c ) >= $config['per_day'] || self::cost_today( $c ) >= $config['cost_limit_usd'] ) {
			return false;
		}
		return self::total_allows();
	}

	/**
	 * Whether the total limit still has room (always true without a total limit).
	 */
	public static function total_allows(): bool {
		$total = self::total_limit();
		if ( $total['checks'] > 0 && self::total_used_today() >= $total['checks'] ) {
			return false;
		}
		$usd = self::total_cost_limit_usd();
		return ! ( $usd > 0 && self::total_cost_today() >= $usd );
	}

	/**
	 * Takes one check and an estimated cost before work starts. False (nothing counted) when a limit is reached
	 * or the estimate would pass the cost limit of the connector or the total.
	 *
	 * @param Connector $c        Connector.
	 * @param float     $estimate Estimated cost in US dollars.
	 */
	public static function reserve( Connector $c, float $estimate = 0.0 ): bool {
		$estimate = max( 0.0, $estimate );
		$config   = $c->config();
		if ( null === $config || ! self::allows( $c ) ) {
			return false;
		}
		if ( $estimate > 0 && self::cost_today( $c ) + $estimate > $config['cost_limit_usd'] ) {
			return false;
		}
		$usd = self::total_cost_limit_usd();
		if ( $estimate > 0 && $usd > 0 && self::total_cost_today() + $estimate > $usd ) {
			return false;
		}
		$data                     = self::today();
		$data['checks'][ $c->id ] = (int) ( $data['checks'][ $c->id ] ?? 0 ) + 1;
		$data['total_checks']     = (int) ( $data['total_checks'] ?? 0 ) + 1;
		$data['usd'][ $c->id ]    = (float) ( $data['usd'][ $c->id ] ?? 0 ) + $estimate;
		$data['total_usd']        = (float) ( $data['total_usd'] ?? 0 ) + $estimate;
		update_option( self::USAGE_OPTION, $data, false );
		return true;
	}

	/**
	 * Replaces the estimate taken by reserve() with the real cost.
	 *
	 * @param Connector $c        Connector.
	 * @param float     $reserved Estimate given to reserve().
	 * @param float     $actual   Real cost in US dollars.
	 */
	public static function commit( Connector $c, float $reserved, float $actual ): void {
		self::add_cost( $c, max( 0.0, $actual ) - max( 0.0, $reserved ) );
	}

	/**
	 * Adds (or, when negative, takes back) cost without counting a check.
	 *
	 * @param Connector $c   Connector.
	 * @param float     $usd Difference in US dollars.
	 */
	public static function add_cost( Connector $c, float $usd ): void {
		$data                  = self::today();
		$data['usd'][ $c->id ] = max( 0.0, (float) ( $data['usd'][ $c->id ] ?? 0 ) + $usd );
		$data['total_usd']     = max( 0.0, (float) ( $data['total_usd'] ?? 0 ) + $usd );
		update_option( self::USAGE_OPTION, $data, false );
	}

	/**
	 * Counts one check without reserving cost (a provider made one request that used the connector).
	 *
	 * @param Connector $c Connector.
	 */
	public static function count( Connector $c ): void {
		$data                     = self::today();
		$data['checks'][ $c->id ] = (int) ( $data['checks'][ $c->id ] ?? 0 ) + 1;
		$data['total_checks']     = (int) ( $data['total_checks'] ?? 0 ) + 1;
		update_option( self::USAGE_OPTION, $data, false );
	}

	/**
	 * Drops the counters of a removed connector.
	 *
	 * @param string $id Connector id.
	 */
	public static function forget( string $id ): void {
		$data = self::today();
		unset( $data['checks'][ $id ], $data['usd'][ $id ] );
		update_option( self::USAGE_OPTION, $data, false );
	}

	/**
	 * Daily limit of the external evidence search per article.
	 *
	 * @return array{searches:int,cost:string} Searches (0 = no cap) and cost in the site currency (empty/0 = no cap).
	 */
	public static function evidence_limit(): array {
		$o = (array) get_option( self::EVIDENCE_OPTION, array() );
		return array(
			'searches' => max( 0, (int) ( $o['searches'] ?? self::EVIDENCE_DEFAULT_SEARCHES ) ),
			'cost'     => (string) ( $o['cost'] ?? self::EVIDENCE_DEFAULT_COST ),
		);
	}

	/**
	 * Saves the limit of the evidence search.
	 *
	 * @param int    $searches Searches per article and day, 0 = no cap.
	 * @param string $cost     Cost per article and day in the site currency, empty or 0 = no cap.
	 */
	public static function set_evidence_limit( int $searches, string $cost ): void {
		update_option(
			self::EVIDENCE_OPTION,
			array(
				'searches' => max( 0, $searches ),
				'cost'     => trim( $cost ),
			),
			false
		);
	}

	/**
	 * Domains the evidence search may quote from ("Erlaubnisliste"), lower case and without
	 * scheme, path, port or "www."; empty means every public site.
	 *
	 * @return string[]
	 */
	public static function evidence_domains(): array {
		$stored = get_option( self::EVIDENCE_DOMAINS_OPTION, array() );
		$list   = is_array( $stored ) ? $stored : (array) preg_split( '/[\s,;]+/', (string) $stored );
		return self::normalize_domains( $list );
	}

	/**
	 * Saves the allowlist of the evidence search; an empty list allows every public site.
	 *
	 * @param string[]|string $domains Hosts, one per entry or separated by spaces, commas or semicolons.
	 */
	public static function set_evidence_domains( $domains ): void {
		$list = is_array( $domains ) ? $domains : (array) preg_split( '/[\s,;]+/', (string) $domains );
		update_option( self::EVIDENCE_DOMAINS_OPTION, self::normalize_domains( $list ), false );
	}

	/**
	 * Normalizes hosts of the allowlist. Entries that are not a host name are dropped, so a
	 * typo cannot silently open the list. A leading "*." is kept and matches subdomains.
	 *
	 * @param array<int,mixed> $domains Hosts or addresses.
	 * @return string[]
	 */
	public static function normalize_domains( array $domains ): array {
		$out = array();
		foreach ( $domains as $domain ) {
			$value = strtolower( trim( (string) $domain ) );
			$value = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $value );
			$value = (string) preg_replace( '~[/?#].*$~', '', $value );
			$value = (string) preg_replace( '#:\d+$#', '', $value );
			$value = trim( $value, '.' );
			$value = str_starts_with( $value, 'www.' ) ? substr( $value, 4 ) : $value;
			if ( '' !== $value && preg_match( '/^\*?\.?[a-z0-9]([a-z0-9.*-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9.*-]*[a-z0-9])?)+$/', $value ) ) {
				$out[ $value ] = $value;
			}
		}
		return array_values( $out );
	}

	/**
	 * Cost limit of the evidence search per article and day in US dollars, 0 = no cap.
	 */
	public static function evidence_cost_limit_usd(): float {
		$amount = (float) str_replace( ',', '.', self::evidence_limit()['cost'] );
		return $amount > 0 ? Currency::to_usd( $amount, Currency::code(), Currency::rate() ) : 0.0;
	}

	/**
	 * Daily price cap of the evidence search over all articles, in the site currency.
	 * Empty or 0 = no cap; the default is 1 EUR per day.
	 *
	 * @return array{cost:string}
	 */
	public static function evidence_daily_limit(): array {
		$o = (array) get_option( self::EVIDENCE_DAILY_OPTION, array() );
		return array(
			'cost' => (string) ( $o['cost'] ?? self::EVIDENCE_DEFAULT_DAILY_COST ),
		);
	}

	/**
	 * Saves the daily price cap of the evidence search; empty or 0 = no cap.
	 *
	 * @param string $cost Cost per day in the site currency.
	 */
	public static function set_evidence_daily_limit( string $cost ): void {
		update_option( self::EVIDENCE_DAILY_OPTION, array( 'cost' => trim( $cost ) ), false );
	}

	/**
	 * Daily price cap of the evidence search over all articles in US dollars, 0 = no cap.
	 */
	public static function evidence_daily_cost_limit_usd(): float {
		$amount = (float) str_replace( ',', '.', self::evidence_daily_limit()['cost'] );
		return $amount > 0 ? Currency::to_usd( $amount, Currency::code(), Currency::rate() ) : 0.0;
	}

	/**
	 * Cost of the evidence search over all articles today in US dollars.
	 */
	public static function evidence_cost_total_today(): float {
		$data = self::today();
		return (float) ( $data['evidence_total_usd'] ?? 0.0 );
	}

	/**
	 * Searches of the evidence search for this article today.
	 *
	 * @param int $article_id Article (Beitrag) id.
	 */
	public static function evidence_searches_today( int $article_id ): int {
		return self::evidence_usage( $article_id )['searches'];
	}

	/**
	 * Cost of the evidence search for this article today in US dollars.
	 *
	 * @param int $article_id Article (Beitrag) id.
	 */
	public static function evidence_cost_today( int $article_id ): float {
		return self::evidence_usage( $article_id )['usd'];
	}

	/**
	 * Whether the evidence search may run for this article: its own daily limit and no off switch.
	 *
	 * @param int $article_id Article (Beitrag) id.
	 */
	public static function evidence_allows( int $article_id ): bool {
		return '' === self::evidence_block( $article_id );
	}

	/**
	 * Why the evidence search must not run for this article, as a short code: "" (may run), "article"
	 * (no article given), "limit" (its daily limit, its price cap or the daily cap over all articles
	 * is used up) or "errors" (off for today after repeated failures).
	 *
	 * A limit that is used up is not a failure: the caller returns its fallback (no hits) without a
	 * request and nothing is counted.
	 *
	 * @param int $article_id Article (Beitrag) id.
	 */
	public static function evidence_block( int $article_id ): string {
		if ( $article_id <= 0 ) {
			return 'article';
		}
		if ( self::evidence_off() ) {
			return 'errors';
		}
		$limit = self::evidence_limit();
		if ( $limit['searches'] > 0 && self::evidence_searches_today( $article_id ) >= $limit['searches'] ) {
			return 'limit';
		}
		$usd = self::evidence_cost_limit_usd();
		if ( $usd > 0 && self::evidence_cost_today( $article_id ) >= $usd ) {
			return 'limit';
		}
		$daily = self::evidence_daily_cost_limit_usd();
		return $daily > 0 && self::evidence_cost_total_today() >= $daily ? 'limit' : '';
	}

	/**
	 * Takes one search of this article and an estimated cost before work starts. False (nothing
	 * counted) when a limit is used up, the search is off, or the estimate would pass the price cap
	 * of the article or the daily cap over all articles.
	 *
	 * @param int   $article_id Article (Beitrag) id.
	 * @param float $estimate   Estimated cost in US dollars.
	 */
	public static function reserve_evidence( int $article_id, float $estimate = 0.0 ): bool {
		$estimate = max( 0.0, $estimate );
		if ( '' !== self::evidence_block( $article_id ) ) {
			return false;
		}
		$usd = self::evidence_cost_limit_usd();
		if ( $estimate > 0 && $usd > 0 && self::evidence_cost_today( $article_id ) + $estimate > $usd ) {
			return false;
		}
		$daily = self::evidence_daily_cost_limit_usd();
		if ( $estimate > 0 && $daily > 0 && self::evidence_cost_total_today() + $estimate > $daily ) {
			return false;
		}
		$data                            = self::today();
		$row                             = (array) ( $data['evidence'][ $article_id ] ?? array() );
		$data['evidence'][ $article_id ] = array(
			'searches' => (int) ( $row['searches'] ?? 0 ) + 1,
			'usd'      => (float) ( $row['usd'] ?? 0 ) + $estimate,
		);
		$data['evidence_total_usd']      = (float) ( $data['evidence_total_usd'] ?? 0 ) + $estimate;
		update_option( self::USAGE_OPTION, $data, false );
		return true;
	}

	/**
	 * Replaces the estimate taken by reserve_evidence() with the real cost.
	 *
	 * @param int   $article_id Article (Beitrag) id.
	 * @param float $reserved   Estimate given to reserve_evidence().
	 * @param float $actual     Real cost in US dollars.
	 */
	public static function commit_evidence( int $article_id, float $reserved, float $actual ): void {
		$difference = max( 0.0, $actual ) - max( 0.0, $reserved );
		if ( 0.0 === $difference ) {
			return;
		}
		$data                            = self::today();
		$row                             = (array) ( $data['evidence'][ $article_id ] ?? array() );
		$data['evidence'][ $article_id ] = array(
			'searches' => (int) ( $row['searches'] ?? 0 ),
			'usd'      => max( 0.0, (float) ( $row['usd'] ?? 0 ) + $difference ),
		);
		$data['evidence_total_usd']      = max( 0.0, (float) ( $data['evidence_total_usd'] ?? 0 ) + $difference );
		update_option( self::USAGE_OPTION, $data, false );
	}

	/**
	 * Consecutive failures of the evidence search today (0 = working).
	 */
	public static function evidence_errors(): int {
		return (int) ( self::today()['evidence_errors'] ?? 0 );
	}

	/**
	 * Whether the evidence search is off for the rest of the day after repeated failures.
	 */
	public static function evidence_off(): bool {
		return self::evidence_errors() >= self::EVIDENCE_MAX_ERRORS;
	}

	/**
	 * Counts one failure. At EVIDENCE_MAX_ERRORS in a row the search stays off until the day ends.
	 */
	public static function record_evidence_error(): void {
		$data                    = self::today();
		$data['evidence_errors'] = (int) ( $data['evidence_errors'] ?? 0 ) + 1;
		update_option( self::USAGE_OPTION, $data, false );
	}

	/**
	 * One answer clears the failures of the day.
	 */
	public static function record_evidence_success(): void {
		if ( 0 === self::evidence_errors() ) {
			return;
		}
		$data                    = self::today();
		$data['evidence_errors'] = 0;
		update_option( self::USAGE_OPTION, $data, false );
	}

	/**
	 * Counters of the evidence search for one article today.
	 *
	 * @param int $article_id Article (Beitrag) id.
	 * @return array{searches:int,usd:float}
	 */
	private static function evidence_usage( int $article_id ): array {
		$data = self::today();
		$row  = (array) ( $data['evidence'][ $article_id ] ?? array() );
		return array(
			'searches' => (int) ( $row['searches'] ?? 0 ),
			'usd'      => (float) ( $row['usd'] ?? 0 ),
		);
	}

	/**
	 * Today's counters (a new day starts empty).
	 *
	 * @return array<string,mixed>
	 */
	private static function today(): array {
		$data = (array) get_option( self::USAGE_OPTION, array() );
		return ( $data['day'] ?? '' ) === gmdate( 'Y-m-d' ) ? $data : array( 'day' => gmdate( 'Y-m-d' ) );
	}
}
