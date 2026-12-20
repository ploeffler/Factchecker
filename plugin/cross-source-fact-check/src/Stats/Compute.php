<?php
/**
 * Daily counters per source and section, from plain arrays (no database here).
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

use Factchecker\Fetch\Tier;

defined( 'ABSPATH' ) || exit;

/**
 * Counting rules. Rows are keyed "source|ressort"; see Table for the columns.
 */
final class Compute {

	/**
	 * Empty row.
	 *
	 * @param int    $source_id Source.
	 * @param string $ressort   Section.
	 * @param string $publisher Name.
	 * @return array<string,mixed>
	 */
	public static function blank( int $source_id, string $ressort, string $publisher = '' ): array {
		return array(
			'source_id'    => $source_id,
			'ressort'      => $ressort,
			'publisher'    => $publisher,
			'articles'     => 0,
			'full_text'    => 0,
			'teaser'       => 0,
			'meta'         => 0,
			'checked'      => 0,
			'templates'    => 0,
			'derived'      => 0,
			'events'       => 0,
			'firsts'       => 0,
			'lags'         => array(),
			'supports'     => 0,
			'confirmed'    => 0,
			'contradicted' => 0,
			'disputes'     => 0,
		);
	}

	/**
	 * Row of a source and section, created when missing.
	 *
	 * @param array<string,array<string,mixed>> $rows      Rows.
	 * @param int                               $source_id Source.
	 * @param string                            $ressort   Section.
	 * @param string                            $publisher Name.
	 */
	private static function &row( array &$rows, int $source_id, string $ressort, string $publisher = '' ): array {
		$key = $source_id . '|' . $ressort;
		if ( ! isset( $rows[ $key ] ) ) {
			$rows[ $key ] = self::blank( $source_id, $ressort, $publisher );
		}
		if ( '' === $rows[ $key ]['publisher'] && '' !== $publisher ) {
			$rows[ $key ]['publisher'] = $publisher;
		}
		return $rows[ $key ];
	}

	/**
	 * Articles that arrived, by text tier.
	 *
	 * @param array<string,array<string,mixed>>  $rows     Rows (changed).
	 * @param array<int,array<string,mixed>>     $articles Articles: source_id, publisher, text_origin, title, text, event_id.
	 * @param array<int,string>                  $ressorts Section by event id.
	 */
	public static function articles( array &$rows, array $articles, array $ressorts ): void {
		foreach ( $articles as $a ) {
			$row = &self::row( $rows, (int) $a['source_id'], (string) ( $ressorts[ (int) ( $a['event_id'] ?? 0 ) ] ?? '' ), (string) ( $a['publisher'] ?? '' ) );
			++$row['articles'];
			$tier = Tier::of( (string) ( $a['text_origin'] ?? 'rss' ), (string) ( $a['title'] ?? '' ), (string) ( $a['text'] ?? '' ) );
			if ( Tier::FULL === $tier ) {
				++$row['full_text'];
			} elseif ( Tier::TEASER === $tier ) {
				++$row['teaser'];
			} else {
				++$row['meta'];
			}
			unset( $row );
		}
	}

	/**
	 * Speed: who reported an event first and how far the others were behind. Only events with two or more sources.
	 *
	 * @param array<string,array<string,mixed>> $rows   Rows (changed).
	 * @param array<int,array<string,mixed>>    $events Events: ressort, articles (source_id, publisher, t = published or first seen time).
	 */
	public static function speed( array &$rows, array $events ): void {
		foreach ( $events as $event ) {
			$first = array();
			$names = array();
			foreach ( (array) $event['articles'] as $a ) {
				$id = (int) $a['source_id'];
				$t  = (int) $a['t'];
				if ( $t > 0 && ( ! isset( $first[ $id ] ) || $t < $first[ $id ] ) ) {
					$first[ $id ] = $t;
				}
				$names[ $id ] = (string) ( $a['publisher'] ?? '' );
			}
			if ( count( $first ) < 2 ) {
				continue;
			}
			asort( $first );
			$leader = (int) array_key_first( $first );
			$start  = $first[ $leader ];
			foreach ( $first as $id => $t ) {
				$row = &self::row( $rows, (int) $id, (string) $event['ressort'], $names[ $id ] ?? '' );
				++$row['events'];
				if ( $id === $leader ) {
					++$row['firsts'];
				} else {
					$row['lags'][] = (int) round( ( $t - $start ) / 60 );
				}
				unset( $row );
			}
		}
	}

	/**
	 * Quality: what the claims of checked events say about each source, kept apart from the articles (which are deleted later).
	 *
	 * @param array<string,array<string,mixed>> $rows   Rows (changed).
	 * @param array<int,array<string,mixed>>    $claims Claims: ressort, rating, evidence (source_id, stance, publisher).
	 */
	public static function claims( array &$rows, array $claims ): void {
		foreach ( $claims as $claim ) {
			foreach ( (array) $claim['evidence'] as $item ) {
				$row = &self::row( $rows, (int) $item['source_id'], (string) $claim['ressort'], (string) ( $item['publisher'] ?? '' ) );
				if ( 'stuetzt' === $item['stance'] ) {
					++$row['supports'];
					if ( in_array( $claim['rating'], array( 'multiple', 'official' ), true ) ) {
						++$row['confirmed'];
					} elseif ( 'contradictory' === $claim['rating'] ) {
						++$row['contradicted'];
					}
				} elseif ( 'widerspricht' === $item['stance'] ) {
					++$row['disputes'];
				}
				unset( $row );
			}
		}
	}

	/**
	 * Same origin: articles of one cluster (see Check\Independence) from different sources. The oldest is the template,
	 * the others are derived from it; which source takes over from which is counted in pairs.
	 *
	 * @param array<string,array<string,mixed>> $rows   Rows (changed).
	 * @param array<int,array<string,mixed>>    $checks Checked events: ressort, members (article id => {source_id, publisher, t}), clusters (article id => number).
	 * @return array<string,int> Pairs "derived|template" => number.
	 */
	public static function copies( array &$rows, array $checks ): array {
		$pairs = array();
		foreach ( $checks as $check ) {
			$groups = array();
			foreach ( (array) $check['members'] as $article_id => $m ) {
				$row = &self::row( $rows, (int) $m['source_id'], (string) $check['ressort'], (string) ( $m['publisher'] ?? '' ) );
				++$row['checked'];
				unset( $row );
				$cluster = $check['clusters'][ $article_id ] ?? null;
				if ( null !== $cluster ) {
					$groups[ $cluster ][ (int) $article_id ] = $m;
				}
			}
			foreach ( $groups as $members ) {
				$sources = array_unique( array_map( static fn( array $m ): int => (int) $m['source_id'], $members ) );
				if ( count( $sources ) < 2 ) {
					continue;
				}
				uasort( $members, static fn( array $a, array $b ): int => ( (int) $a['t'] ?: PHP_INT_MAX ) <=> ( (int) $b['t'] ?: PHP_INT_MAX ) );
				$template = (int) reset( $members )['source_id'];
				$done     = array();
				foreach ( $members as $m ) {
					$id = (int) $m['source_id'];
					if ( isset( $done[ $id ] ) ) {
						continue;
					}
					$done[ $id ] = true;
					$row         = &self::row( $rows, $id, (string) $check['ressort'] );
					if ( $id === $template ) {
						++$row['templates'];
					} else {
						++$row['derived'];
						$key           = $id . '|' . $template;
						$pairs[ $key ] = ( $pairs[ $key ] ?? 0 ) + 1;
					}
					unset( $row );
				}
			}
		}
		return $pairs;
	}
}
