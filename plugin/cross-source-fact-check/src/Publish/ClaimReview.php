<?php
/**
 * schema.org ClaimReview (JSON-LD) for event posts: one review per checked
 * claim, with the rating as a number and its label, and the source articles
 * as the places where the claim appeared.
 *
 * The claims are stored with the post when it is published, so the page
 * head needs no extra queries. Each stored claim carries its status from the
 * fixed rules (ClaimStatus), and the document carries the check state: date,
 * sources, model and rule version. Posts from before 1.1 get them on their
 * first view; data stored before statuses existed stays readable.
 *
 * A check is not repeated while nothing changed: fingerprint() hashes the post
 * text, the source state and the rule version, so the same text with the same
 * sources under the same rules never causes a new call (needs_check()). Claims
 * that wait for the daily limit are stored as pending and are checked again
 * once the limit allows it. Hand-edited posts keep their text and their stored
 * review. The search log of the external evidence search (Stufe 4) belongs to
 * the Prüfstand: which search ran, which hits it found.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Check\Anchor;
use Factchecker\Check\ClaimStatus;
use Factchecker\Check\Rating;
use Factchecker\Data\Schema;
use Factchecker\Data\Store;
use Factchecker\Fetch\Tier;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and prints the ClaimReview markup.
 */
final class ClaimReview {

	public const OPTION   = 'factchecker_claimreview';
	public const META     = '_fc_claimreview';
	public const KEY      = '_fc_claimreview_key';
	private const VERSION = 3;

	/**
	 * Version of the claim status rules, stored with every check.
	 */
	public const RULES = '1.14';

	/**
	 * Rating scale: worst 1 (contradictory) to best 4 (officially confirmed).
	 * Claims that cannot be checked get no review.
	 */
	public const SCALE = array(
		'contradictory' => 1,
		'single'        => 2,
		'multiple'      => 3,
		'official'      => 4,
	);

	/**
	 * Hooks the output.
	 */
	public static function register(): void {
		add_action( 'wp_head', array( self::class, 'print' ), 20 );
	}

	/**
	 * Whether the markup is switched on.
	 */
	public static function enabled(): bool {
		return (bool) get_option( self::OPTION, true );
	}

	/**
	 * Compact claims to store with a post: only checked events, only claims
	 * with a rating on the scale, only evidence with an address. Every claim
	 * carries its status from the fixed rules; the check state is stored once
	 * per post.
	 *
	 * While the daily limit blocks the check, the claims are kept without a
	 * rating and with the status pending, so the post shows "Ausstehend"
	 * instead of a partial status and the next run picks them up again.
	 *
	 * @param array<string,mixed> $data Event data from Publisher::data().
	 * @return array{v:int,check:array<string,mixed>,claims:array<int,array<string,mixed>>,log:array{search:string[],hits:string[]}}
	 */
	public static function claims( array $data ): array {
		$context  = self::context( $data );
		$clusters = $context[0];
		$anchors  = $context[1];
		$weak     = $context[2];
		$pending  = self::is_pending( $data );
		$claims   = array();
		if ( 'checked' === ( $data['status'] ?? '' ) || $pending ) {
			foreach ( (array) ( $data['claims'] ?? array() ) as $claim ) {
				$text = trim( (string) ( $claim['text'] ?? '' ) );
				if ( '' === $text || ( ! $pending && ! isset( self::SCALE[ $claim['rating'] ?? '' ] ) ) ) {
					continue;
				}
				$appearance = array();
				$evidence   = array();
				foreach ( (array) ( $claim['evidence'] ?? array() ) as $e ) {
					$source = (string) ( $e['source'] ?? $e['source_id'] ?? '' );
					if ( '' === $source ) {
						$source = (string) ( $e['url'] ?? '' );
					}
					if ( '' === $source ) {
						$source = (string) ( $e['publisher'] ?? '' );
					}
					$url        = (string) ( $e['url'] ?? '' );
					$stance     = (string) ( $e['stance'] ?? '' );
					$evidence[] = array(
						'source_id' => $source,
						'stance'    => $stance,
						'quote'     => (string) ( $e['quote'] ?? '' ),
					);
					if ( '' === $url || isset( $appearance[ $url ] ) || ! in_array( $stance, array( 'stuetzt', 'widerspricht' ), true ) ) {
						continue;
					}
					$appearance[ $url ] = array(
						'url'       => $url,
						'publisher' => (string) ( $e['publisher'] ?? '' ),
					);
				}
				$status   = ClaimStatus::status(
					array(
						'kind'     => (string) ( $claim['kind'] ?? 'tatsache' ),
						'evidence' => $evidence,
					),
					$clusters,
					$anchors,
					$weak,
					$pending
				);
				$claims[] = array(
					'text'        => $text,
					'rating'      => $pending ? '' : (string) $claim['rating'],
					'status'      => $status['status'],
					'rule'        => $status['rule'],
					'flags'       => $status['flags'],
					'independent' => $status['independent'],
					'appearance'  => $pending ? array() : array_values( $appearance ),
				);
			}
		}
		return array(
			'v'      => self::VERSION,
			'check'  => self::check_data( $data ),
			'claims' => $claims,
			'log'    => self::log_clean( (array) ( $data['log'] ?? array() ) ),
		);
	}

	/**
	 * Whether the check of an event waits for the daily limit (Ausstehend).
	 *
	 * @param array<string,mixed> $data Event data.
	 */
	private static function is_pending( array $data ): bool {
		$check = (array) ( $data['check'] ?? array() );
		if ( ! empty( $data['pending'] ) || ! empty( $data['limit_reached'] ) || ! empty( $check['pending'] ) ) {
			return true;
		}
		return ClaimStatus::PENDING === (string) ( $data['status'] ?? '' );
	}

	/**
	 * Independence clusters, anchors and text tiers by source key.
	 *
	 * @param array<string,mixed> $data Event data.
	 * @return array{0:array<string,string>,1:array<string,bool>,2:array<string,bool>}
	 */
	private static function context( array $data ): array {
		$clusters   = array();
		$anchors    = array();
		$weak       = array();
		$publishers = array();
		foreach ( (array) ( $data['sources'] ?? array() ) as $source ) {
			$key = (string) ( $source['key'] ?? '' );
			if ( '' === $key ) {
				continue;
			}
			$tier               = (string) ( $source['tier'] ?? Tier::FULL );
			$weak[ $key ]       = Tier::FULL !== $tier;
			$anchors[ $key ]    = ! empty( $source['secured'] ) || self::is_anchor( $key );
			$clusters[ $key ]   = $key;
			$publishers[ $key ] = (string) ( $source['publisher'] ?? '' );
		}
		foreach ( (array) ( $data['shared'] ?? array() ) as $group ) {
			$names = array_map( 'strval', (array) ( $group['publishers'] ?? array() ) );
			$keys  = array_keys( array_intersect( $publishers, $names ) );
			if ( count( $keys ) < 2 ) {
				continue;
			}
			foreach ( $keys as $key ) {
				$clusters[ $key ] = (string) $keys[0];
			}
		}
		return array( $clusters, $anchors, $weak );
	}

	/**
	 * Whether a source key names an anchor source.
	 *
	 * @param string $key Source key, "source-<id>" or "publisher-<name>".
	 */
	private static function is_anchor( string $key ): bool {
		return 1 === preg_match( '/^source-(\d+)$/', $key, $match ) && Anchor::is_anchor( (int) $match[1] );
	}

	/**
	 * Prüfstand of a stored claim review: date, sources, model, rule version and
	 * whether the check still waits for the daily limit.
	 *
	 * @param array<string,mixed> $data Event data.
	 * @return array{date:string,sources:int,model:string,rules:string,pending:bool}
	 */
	private static function check_data( array $data ): array {
		$check = (array) ( $data['check'] ?? array() );
		return array(
			'date'    => self::date( $check['date'] ?? $data['checked_at'] ?? '' ),
			'sources' => array_key_exists( 'sources', $check ) ? (int) $check['sources'] : count( (array) ( $data['sources'] ?? array() ) ),
			'model'   => (string) ( $check['model'] ?? $data['model'] ?? '' ),
			'rules'   => (string) ( $check['rules'] ?? self::RULES ),
			'pending' => self::is_pending( $data ),
		);
	}

	/**
	 * ISO date from a timestamp or a date string; empty for an unknown time.
	 *
	 * @param mixed $value Unix time or date string.
	 */
	private static function date( $value ): string {
		if ( is_numeric( $value ) ) {
			$time = (int) $value;
			return $time > 0 ? (string) ( function_exists( 'wp_date' ) ? wp_date( 'c', $time ) : gmdate( 'c', $time ) ) : '';
		}
		return (string) $value;
	}

	/**
	 * Prüfstand of the event behind a post.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>
	 */
	private static function check_state( int $post_id ): array {
		$event_id = (int) get_post_meta( $post_id, '_fc_event_id', true );
		$event    = $event_id ? Store::event( $event_id ) : null;
		if ( ! $event ) {
			return array();
		}
		return array(
			'date'    => self::date( (int) $event->checked_at ),
			'sources' => (int) $event->publisher_count,
			'model'   => self::check_model( (int) $event->check_id ),
			'rules'   => self::RULES,
		);
	}

	/**
	 * Model of a stored check.
	 *
	 * @param int $check_id Check id.
	 */
	private static function check_model( int $check_id ): string {
		if ( $check_id <= 0 ) {
			return '';
		}
		global $wpdb;
		$table = Schema::table( 'checks' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name comes from Schema::table().
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT model FROM {$table} WHERE id = %d", $check_id ) );
	}

	/**
	 * JSON-LD document for stored claims.
	 *
	 * @param array<int,array<string,mixed>> $claims  Claims from claims().
	 * @param array<string,string>           $context url, date_published, date_modified, language, site_name, site_url.
	 * @return array<string,mixed> Empty if there is nothing to review.
	 */
	public static function graph( array $claims, array $context ): array {
		$author = array(
			'@type' => 'Organization',
			'name'  => (string) $context['site_name'],
			'url'   => (string) $context['site_url'],
		);
		$nodes  = array();
		foreach ( $claims as $claim ) {
			if ( ! isset( self::SCALE[ $claim['rating'] ?? '' ] ) ) {
				continue;
			}
			$item = array( '@type' => 'Claim' );
			foreach ( (array) ( $claim['appearance'] ?? array() ) as $a ) {
				$work = array(
					'@type' => 'CreativeWork',
					'url'   => (string) ( $a['url'] ?? '' ),
				);
				if ( '' !== (string) ( $a['publisher'] ?? '' ) ) {
					$work['author'] = array(
						'@type' => 'Organization',
						'name'  => (string) $a['publisher'],
					);
				}
				$item['appearance'][] = $work;
			}
			if ( ! empty( $item['appearance'] ) ) {
				$item['firstAppearance'] = $item['appearance'][0];
			}
			$node = array(
				'@type'         => 'ClaimReview',
				'url'           => (string) $context['url'],
				'claimReviewed' => (string) ( $claim['text'] ?? '' ),
				'itemReviewed'  => $item,
				'author'        => $author,
				'datePublished' => (string) $context['date_published'],
				'reviewRating'  => array(
					'@type'         => 'Rating',
					'ratingValue'   => self::SCALE[ $claim['rating'] ?? '' ],
					'bestRating'    => max( self::SCALE ),
					'worstRating'   => min( self::SCALE ),
					'alternateName' => Rating::label( (string) ( $claim['rating'] ?? '' ) ),
				),
			);
			if ( '' !== (string) ( $context['date_modified'] ?? '' ) ) {
				$node['dateModified'] = (string) $context['date_modified'];
			}
			if ( '' !== (string) ( $context['image'] ?? '' ) ) {
				$node['image'] = (string) $context['image'];
			}
			if ( '' !== (string) ( $context['language'] ?? '' ) ) {
				$node['inLanguage'] = (string) $context['language'];
			}
			$nodes[] = $node;
		}
		if ( ! $nodes ) {
			return array();
		}
		return array(
			'@context' => 'https://schema.org',
			'@graph'   => $nodes,
		);
	}

	/**
	 * Script tag for a JSON-LD document; "<" and ">" are escaped so the
	 * content cannot end the tag.
	 *
	 * @param array<string,mixed> $graph JSON-LD document.
	 */
	public static function script( array $graph ): string {
		if ( ! $graph ) {
			return '';
		}
		$json = json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- the flags matter, wp_json_encode() passes them on unchanged.
		return false === $json ? '' : '<script type="application/ld+json" class="factchecker-claimreview">' . $json . "</script>\n";
	}

	/**
	 * Stores the claims with a post. An unchanged state keeps its stored review,
	 * so the Prüfstand keeps its date; a hand-edited post stays untouched.
	 *
	 * @param int                 $post_id Post id.
	 * @param array<string,mixed> $data    Event data.
	 */
	public static function save( int $post_id, array $data ): void {
		if ( self::edited( $post_id ) ) {
			return;
		}
		if ( ! self::is_pending( $data ) && '' !== (string) get_post_meta( $post_id, self::META, true ) && self::unchanged( (string) get_post_meta( $post_id, self::KEY, true ), $data ) ) {
			return;
		}
		self::write( $post_id, self::build( $post_id, $data ) );
		update_post_meta( $post_id, self::KEY, self::fingerprint( $data ) );
	}

	/**
	 * Stored claims of a post, built from its event if missing. Data written
	 * before statuses existed stays readable.
	 *
	 * @param int $post_id Post id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function stored( int $post_id ): array {
		return self::document( $post_id )['claims'];
	}

	/**
	 * Stored check state of a post: date, sources, model, rule version, pending
	 * state and the search log.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>
	 */
	public static function check( int $post_id ): array {
		$document = self::document( $post_id );
		return (array) $document['check'] + array( 'log' => $document['log'] );
	}

	/**
	 * Cache key of a check: a hash over post text, source state and rule version.
	 *
	 * Same text, same sources and same rules give the same key, so an unchanged
	 * state never causes a new call. The order of the sources does not matter;
	 * the text tier, the number of reports per source and the copies of one
	 * agency report do, because they change what counts as covered.
	 *
	 * @param array<string,mixed> $data Event data.
	 * @param string              $text Post text; empty takes summary and body from the data.
	 */
	public static function fingerprint( array $data, string $text = '' ): string {
		if ( '' === trim( $text ) ) {
			$text = (string) ( $data['body'] ?? '' ) . "\n" . (string) ( $data['summary'] ?? '' );
		}
		$sources = array();
		foreach ( (array) ( $data['sources'] ?? array() ) as $source ) {
			$sources[] = implode(
				'|',
				array(
					(string) ( $source['key'] ?? '' ),
					(string) ( $source['publisher'] ?? '' ),
					(string) ( $source['tier'] ?? Tier::FULL ),
					empty( $source['secured'] ) ? '0' : '1',
					(string) ( $source['count'] ?? 1 ),
				)
			);
		}
		sort( $sources );
		$shared = array();
		foreach ( (array) ( $data['shared'] ?? array() ) as $group ) {
			$names = array_map( 'strval', (array) ( $group['publishers'] ?? array() ) );
			sort( $names );
			$shared[] = implode( ',', $names );
		}
		sort( $shared );
		return md5(
			implode(
				"\0",
				array(
					self::RULES,
					(string) self::VERSION,
					trim( $text ),
					implode( "\n", $sources ),
					implode( "\n", $shared ),
				)
			)
		);
	}

	/**
	 * Whether a stored cache key still matches the input, so no new call is due.
	 *
	 * @param string              $stored Stored key of the post.
	 * @param array<string,mixed> $data   Event data.
	 * @param string              $text   Post text; empty takes summary and body from the data.
	 */
	public static function unchanged( string $stored, array $data, string $text = '' ): bool {
		return '' !== $stored && hash_equals( $stored, self::fingerprint( $data, $text ) );
	}

	/**
	 * Whether the stored check of a post still matches the event, so no new call
	 * is due. A pending check (daily limit) is never current: it was not finished
	 * and runs again once the limit allows it. A hand-edited post stays untouched
	 * and is not checked again either.
	 *
	 * @param int                 $post_id Post id.
	 * @param array<string,mixed> $data    Event data.
	 */
	public static function current( int $post_id, array $data ): bool {
		if ( self::edited( $post_id ) ) {
			return true;
		}
		if ( self::pending( $post_id ) ) {
			return false;
		}
		return self::unchanged( (string) get_post_meta( $post_id, self::KEY, true ), $data );
	}

	/**
	 * Whether a new check is due: changed post text, changed sources, a new rule
	 * version, or a check that still waits for the daily limit.
	 *
	 * @param int                 $post_id Post id.
	 * @param array<string,mixed> $data    Event data.
	 */
	public static function needs_check( int $post_id, array $data ): bool {
		return ! self::current( $post_id, $data );
	}

	/**
	 * Whether the stored check of a post waits for the daily limit (Ausstehend).
	 *
	 * Reads the stored review only, so asking before a run has no side effect.
	 *
	 * @param int $post_id Post id.
	 */
	public static function pending( int $post_id ): bool {
		$stored = json_decode( (string) get_post_meta( $post_id, self::META, true ), true );
		return is_array( $stored ) && is_array( $stored['check'] ?? null ) && ! empty( $stored['check']['pending'] );
	}

	/**
	 * Whether the post was edited by hand after the plugin wrote it.
	 *
	 * Such a post keeps its text and its stored review; the check neither
	 * overwrites the review nor starts again for it.
	 *
	 * @param int $post_id Post id.
	 */
	public static function edited( int $post_id ): bool {
		$saved = (string) get_post_meta( $post_id, '_fc_saved_hash', true );
		if ( '' === $saved || '' === (string) get_post_meta( $post_id, '_fc_content_hash', true ) ) {
			return false;
		}
		return md5( (string) get_post_field( 'post_content', $post_id, 'raw' ) ) !== $saved;
	}

	/**
	 * Search log at the Prüfstand: which search ran, which hits it found.
	 *
	 * Filled by the external evidence search (Stufe 4); empty until then.
	 *
	 * @param int $post_id Post id.
	 * @return array{search:string[],hits:string[]}
	 */
	public static function log( int $post_id ): array {
		return self::document( $post_id )['log'];
	}

	/**
	 * Adds one entry to the search log at the Prüfstand.
	 *
	 * @param int      $post_id Post id.
	 * @param string[] $search  Searches that ran, for example "yep: Unfall A1".
	 * @param string[] $hits    Hits they found, for example a URL.
	 */
	public static function record_log( int $post_id, array $search, array $hits ): void {
		$document        = self::document( $post_id );
		$document['log'] = array(
			'search' => self::log_list( array_merge( $document['log']['search'], $search ) ),
			'hits'   => self::log_list( array_merge( $document['log']['hits'], $hits ) ),
		);
		self::write( $post_id, $document );
	}

	/**
	 * Clean log of a check: searches and hits, empty if none.
	 *
	 * @param array<string,mixed> $log Log with the keys "search" and "hits".
	 * @return array{search:string[],hits:string[]}
	 */
	private static function log_clean( array $log ): array {
		return array(
			'search' => self::log_list( (array) ( $log['search'] ?? array() ) ),
			'hits'   => self::log_list( (array) ( $log['hits'] ?? array() ) ),
		);
	}

	/**
	 * Clean log lines: text only, no duplicates, in the order they came in.
	 *
	 * @param array<mixed,mixed> $lines Log lines.
	 * @return string[]
	 */
	private static function log_list( array $lines ): array {
		$out = array();
		foreach ( $lines as $line ) {
			$line = trim( (string) $line );
			if ( '' !== $line && ! in_array( $line, $out, true ) ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * Full stored document of a post, built from its event if missing. A
	 * hand-edited post keeps its stored review instead of a rebuilt one.
	 *
	 * @param int $post_id Post id.
	 * @return array{v:int,check:array<string,mixed>,claims:array<int,array<string,mixed>>,log:array{search:string[],hits:string[]}}
	 */
	private static function document( int $post_id ): array {
		$stored  = json_decode( (string) get_post_meta( $post_id, self::META, true ), true );
		$version = is_array( $stored ) ? (int) ( $stored['v'] ?? 0 ) : 0;
		if ( is_array( $stored ) && isset( $stored['claims'] ) && is_array( $stored['claims'] ) && $version >= 1 && $version <= self::VERSION ) {
			return array(
				'v'      => $version,
				'check'  => (array) ( $stored['check'] ?? array() ),
				'claims' => (array) $stored['claims'],
				'log'    => self::log_clean( (array) ( $stored['log'] ?? array() ) ),
			);
		}
		$event = Store::event( (int) get_post_meta( $post_id, '_fc_event_id', true ) );
		if ( ! $event || (int) $event->post_id !== $post_id ) {
			// Older posts of a running story: their claims are no longer known.
			$document = self::claims( array() );
			self::keep( $post_id, $document );
			return $document;
		}
		$document = self::build( $post_id, Publisher::data( $event ) );
		self::keep( $post_id, $document );
		return $document;
	}

	/**
	 * Claim review document for event data, with the check state of the post.
	 *
	 * @param int                 $post_id Post id.
	 * @param array<string,mixed> $data    Event data.
	 * @return array{v:int,check:array<string,mixed>,claims:array<int,array<string,mixed>>,log:array{search:string[],hits:string[]}}
	 */
	private static function build( int $post_id, array $data ): array {
		if ( ! isset( $data['check'] ) || ! is_array( $data['check'] ) ) {
			$data['check'] = self::check_state( $post_id );
		}
		return self::claims( $data );
	}

	/**
	 * Stores the document with a post unless the post was edited by hand.
	 *
	 * @param int                 $post_id  Post id.
	 * @param array<string,mixed> $document Claim review document.
	 */
	private static function keep( int $post_id, array $document ): void {
		if ( ! self::edited( $post_id ) ) {
			self::write( $post_id, $document );
		}
	}

	/**
	 * Stores the document with a post.
	 *
	 * @param int                 $post_id  Post id.
	 * @param array<string,mixed> $document Claim review document.
	 */
	private static function write( int $post_id, array $document ): void {
		update_post_meta( $post_id, self::META, wp_slash( (string) wp_json_encode( $document ) ) );
	}

	/**
	 * Prints the markup on the page of a published event post.
	 */
	public static function print(): void {
		if ( ! self::enabled() || ! is_singular( 'post' ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! get_post_meta( $post->ID, '_fc_event_id', true ) ) {
			return;
		}
		$graph = self::graph(
			self::stored( $post->ID ),
			array(
				'url'            => (string) get_permalink( $post ),
				'date_published' => (string) get_post_time( 'c', false, $post ),
				'date_modified'  => (string) get_post_modified_time( 'c', false, $post ),
				'language'       => (string) get_bloginfo( 'language' ),
				'site_name'      => (string) get_bloginfo( 'name' ),
				'site_url'       => (string) home_url( '/' ),
				'image'          => Images::url( $post->ID ),
			)
		);
		/**
		 * Filters the ClaimReview JSON-LD of an event post. Return an empty array to print nothing.
		 *
		 * @param array<string,mixed> $graph JSON-LD document.
		 * @param \WP_Post            $post  Post.
		 */
		$graph = (array) apply_filters( 'factchecker_claimreview', $graph, $post );
		echo self::script( $graph ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with <, > and & escaped.
	}
}
