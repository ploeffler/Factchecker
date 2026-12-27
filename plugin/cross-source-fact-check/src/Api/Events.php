<?php
/**
 * Read access to events for other plugins.
 *
 * @package Factchecker
 */

namespace Factchecker\Api;

use Factchecker\Check\Review;
use Factchecker\Data\Schema;
use Factchecker\Data\Store;
use Factchecker\Fetch\Tier;
use Factchecker\Mirror\Translations;
use Factchecker\Publish\Categories;
use Factchecker\Publish\Publisher;
use Factchecker\Sources\SourcePostType;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables, no object cache layer.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table names are fixed, every value goes through prepare().

/**
 * Only events whose post is published and not password protected are visible.
 */
final class Events {

	public const MAX_PER_PAGE = 100;

	/**
	 * Filtered, paged list.
	 *
	 * @param array<string,mixed> $args Arguments, see Factchecker\Api::events().
	 * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,pages:int}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$page                   = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page               = min( self::MAX_PER_PAGE, max( 1, (int) ( $args['per_page'] ?? 20 ) ) );
		list( $where, $values ) = self::where( $args );
		$events                 = Schema::table( 'events' );
		$from                   = "FROM {$events} e INNER JOIN {$wpdb->posts} p ON p.ID = e.post_id WHERE {$where}";
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- the filter placeholders are in $from.
		$total = (int) $wpdb->get_var( $values ? $wpdb->prepare( "SELECT COUNT(*) {$from}", $values ) : "SELECT COUNT(*) {$from}" );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT e.* {$from} ORDER BY e.last_at DESC, e.id DESC LIMIT %d OFFSET %d", array_merge( $values, array( $per_page, ( $page - 1 ) * $per_page ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- the filter placeholders are in $from.
		return array(
			'items'    => self::format( $rows ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * One visible event.
	 *
	 * @param int $event_id Event id.
	 * @return array<string,mixed>|null
	 */
	public static function one( int $event_id ): ?array {
		global $wpdb;
		$events                 = Schema::table( 'events' );
		list( $where, $values ) = self::where( array() );
		$values[]               = $event_id;
		$row                    = $wpdb->get_row( $wpdb->prepare( "SELECT e.* FROM {$events} e INNER JOIN {$wpdb->posts} p ON p.ID = e.post_id WHERE {$where} AND e.id = %d", $values ) );
		return $row ? self::format( array( $row ) )[0] : null;
	}

	/**
	 * WHERE clause with its values.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return array{0:string,1:array<int,mixed>}
	 */
	public static function where( array $args ): array {
		global $wpdb;
		$where  = array( "p.post_status = 'publish'", "p.post_password = ''", "p.post_type = 'post'" );
		$values = array();
		$since  = self::time( $args['since'] ?? null );
		if ( null !== $since ) {
			$where[]  = 'e.last_at >= %d';
			$values[] = $since;
		}
		$until = self::time( $args['until'] ?? null );
		if ( null !== $until ) {
			$where[]  = 'e.first_at <= %d';
			$values[] = $until;
		}
		$changed = self::time( $args['changed_since'] ?? null );
		if ( null !== $changed ) {
			$reviews = Schema::table( 'claim_reviews' );
			$where[] = "(e.updated_at >= %d OR e.checked_at >= %d OR e.breaking_at >= %d OR p.post_modified_gmt >= %s OR EXISTS (SELECT 1 FROM {$reviews} r WHERE r.event_id = e.id AND r.updated_at >= %d))";
			array_push( $values, $changed, $changed, $changed, gmdate( 'Y-m-d H:i:s', $changed ), $changed );
		}
		foreach ( array( 'rating', 'status' ) as $column ) {
			$value = sanitize_key( (string) ( $args[ $column ] ?? '' ) );
			if ( '' !== $value ) {
				$where[]  = "e.{$column} = %s";
				$values[] = $value;
			}
		}
		if ( isset( $args['breaking'] ) && '' !== $args['breaking'] ) {
			$where[] = filter_var( $args['breaking'], FILTER_VALIDATE_BOOLEAN ) ? 'e.breaking_at > 0' : 'e.breaking_at = 0';
		}
		$section = trim( (string) ( $args['section'] ?? '' ) );
		if ( '' !== $section ) {
			$where[]  = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} s WHERE s.post_id = p.ID AND s.meta_key = '_fc_section_path' AND (s.meta_value = %s OR s.meta_value LIKE %s))";
			$values[] = $section;
			$values[] = $wpdb->esc_like( $section . Categories::SEPARATOR ) . '%';
		}
		$language = preg_replace( '/[^A-Za-z_]/', '', (string) ( $args['language'] ?? '' ) );
		if ( '' !== $language ) {
			$meta = Translations::META_LANG;
			// "de" matches de_DE and de_AT; "de_DE" only itself.
			$where[]  = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} l WHERE l.post_id = p.ID AND l.meta_key = '{$meta}' AND (l.meta_value = %s OR l.meta_value LIKE %s))";
			$values[] = $language;
			$values[] = $wpdb->esc_like( $language . '_' ) . '%';
		}
		return array( implode( ' AND ', $where ), $values );
	}

	/**
	 * Unix time from a number or a date text; null when empty or unreadable.
	 *
	 * @param mixed $value Value.
	 */
	public static function time( $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( is_numeric( $value ) ) {
			return max( 0, (int) $value );
		}
		$time = strtotime( (string) $value . ( preg_match( '/(Z|[+-]\d\d:?\d\d)$/', (string) $value ) ? '' : ' UTC' ) );
		return false === $time ? null : max( 0, $time );
	}

	/**
	 * Public shape of event rows.
	 *
	 * @param object[] $rows Event rows that have a published post.
	 * @return array<int,array<string,mixed>>
	 */
	private static function format( array $rows ): array {
		$ids     = array_map( static fn( object $r ): int => (int) $r->id, $rows );
		$claims  = Store::claims_of( $ids );
		$reviews = Review::of_events( $ids );
		$now     = time();
		$out     = array();
		foreach ( $rows as $row ) {
			$id       = (int) $row->id;
			$post_id  = (int) $row->post_id;
			$path     = array_values( array_filter( explode( Categories::SEPARATOR, (string) get_post_meta( $post_id, '_fc_section_path', true ) ), 'strlen' ) );
			$articles = array();
			$sources  = array();
			foreach ( Store::event_articles( $id ) as $a ) {
				$articles[ (int) $a['id'] ] = $a;
				$sources[]                  = self::source( $a );
			}
			$list = array();
			foreach ( $claims[ $id ] ?? array() as $claim ) {
				$review   = $reviews[ $id ][ Review::key( $id, (string) $claim->claim ) ] ?? null;
				$evidence = array();
				foreach ( $claim->evidence as $e ) {
					$article    = $articles[ (int) $e->article_id ] ?? null;
					$evidence[] = array(
						'article_id' => (int) $e->article_id,
						'publisher'  => $article ? (string) $article['publisher'] : '',
						'url'        => $article ? (string) $article['url'] : '',
						'stance'     => (string) $e->stance,
						'quote'      => (string) $e->quote,
					);
				}
				$list[] = array(
					'text'              => (string) $claim->claim,
					'kind'              => (string) ( $claim->kind ?? '' ),
					'rating'            => (string) $claim->rating,
					'flags'             => array_values( array_filter( explode( ',', (string) $claim->flags ) ) ),
					'editorial_verdict' => $review ? (string) $review->verdict : '',
					'evidence'          => $evidence,
				);
			}
			$out[] = array(
				'id'              => $id,
				'title'           => (string) get_post_field( 'post_title', $post_id, 'raw' ),
				'headline'        => (string) get_post_meta( $post_id, '_fc_headline_long', true ),
				'source_headline' => (string) $row->headline,
				'summary'         => (string) $row->summary,
				'status'          => (string) $row->status,
				'rating'          => (string) $row->rating,
				'first_at'        => (int) $row->first_at,
				'last_at'         => (int) $row->last_at,
				'checked_at'      => (int) $row->checked_at,
				'updated_at'      => (int) $row->updated_at,
				'breaking'        => (int) $row->breaking_at > 0,
				'breaking_at'     => (int) $row->breaking_at,
				'breaking_active' => Publisher::breaking_until( $row ) > $now,
				'post_id'         => $post_id,
				'post'            => array(
					'url'          => (string) get_permalink( $post_id ),
					'language'     => (string) get_post_meta( $post_id, Translations::META_LANG, true ),
					'section'      => (string) ( $path[0] ?? '' ),
					'section_path' => $path,
					'modified_at'  => (int) strtotime( (string) get_post_field( 'post_modified_gmt', $post_id, 'raw' ) . ' UTC' ),
				),
				'claims'          => $list,
				'sources'         => $sources,
			);
		}
		return $out;
	}

	/**
	 * One report behind an event, without its text.
	 *
	 * @param array<string,mixed> $article Article row.
	 * @return array<string,mixed>
	 */
	private static function source( array $article ): array {
		$source_id = (int) $article['source_id'];
		return array(
			'article_id'   => (int) $article['id'],
			'publisher'    => (string) $article['publisher'],
			'title'        => (string) $article['title'],
			'url'          => (string) $article['url'],
			'published_at' => (int) ( $article['published_at'] ?: $article['first_seen_at'] ),
			'tier'         => Tier::of( (string) ( $article['text_origin'] ?? 'rss' ), (string) $article['title'], (string) ( $article['text'] ?? '' ) ),
			'secured'      => $source_id && SourcePostType::is_secured( $source_id ),
			'country'      => $source_id ? (string) get_post_meta( $source_id, 'fc_country', true ) : '',
			'genre'        => $source_id ? (string) get_post_meta( $source_id, 'fc_genre', true ) : '',
		);
	}
}
