<?php
/**
 * Stage "fetch": reads due feeds, stores new and changed articles and, where
 * enabled for a source, the text of the linked article page.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch;

use Factchecker\Data\Store;
use Factchecker\Grouping\Text;
use Factchecker\Sources\Filter;
use Factchecker\Sources\FailCount;
use Factchecker\Sources\Folders;
use Factchecker\Sources\SourcePostType;
use Factchecker\Run\RunLog;

defined( 'ABSPATH' ) || exit;

/**
 * Feed fetching in bounded batches.
 */
final class Fetcher {

	public const DEFAULT_INTERVAL = 15;
	private const MAX_ITEMS       = 100;
	private const TIME_BUDGET_S   = 60;
	private const FEED_TIMEOUT_S  = 20;

	/**
	 * Hooks the stage.
	 */
	public static function register(): void {
		add_action( 'factchecker_stage_fetch', array( self::class, 'run' ) );
		add_action( 'wp_feed_options', array( self::class, 'feed_options' ) );
	}

	/**
	 * Raises SimplePie's 10-second default so slow but working feeds are not cut off.
	 *
	 * @param object $feed SimplePie instance handed over by fetch_feed().
	 */
	public static function feed_options( $feed ): void {
		if ( is_object( $feed ) && method_exists( $feed, 'set_timeout' ) ) {
			$feed->set_timeout( self::FEED_TIMEOUT_S );
		}
	}

	/**
	 * Reads a feed under the plugin's own name. Some servers refuse WordPress's
	 * default "WordPress/x" user agent. The name is set for this call only, so
	 * feeds read by WordPress or other plugins stay as they are.
	 *
	 * @param string $url Feed address.
	 * @return \SimplePie|\SimplePie\SimplePie|\WP_Error
	 */
	public static function read_feed( string $url ) {
		require_once ABSPATH . WPINC . '/feed.php';
		$agent = array( self::class, 'identify' );
		add_action( 'wp_feed_options', $agent );
		try {
			return fetch_feed( $url );
		} finally {
			remove_action( 'wp_feed_options', $agent );
		}
	}

	/**
	 * Sets the user agent of one feed request.
	 *
	 * @param object $feed SimplePie instance handed over by fetch_feed().
	 */
	public static function identify( $feed ): void {
		if ( is_object( $feed ) && method_exists( $feed, 'set_useragent' ) ) {
			$feed->set_useragent( 'Factchecker/' . FACTCHECKER_VERSION . ' (+' . home_url( '/' ) . ')' );
		}
	}

	/**
	 * Fetches due sources, oldest fetch first, within the batch and time budget.
	 *
	 * @return array{sources:int,new:int,updated:int,texts:int,removed:int}
	 */
	public static function run(): array {
		$now     = time();
		$start   = microtime( true );
		$batch   = max( 1, (int) get_option( 'factchecker_fetch_batch', 20 ) );
		$texts   = max( 0, (int) get_option( 'factchecker_fulltext_per_run', 12 ) );
		$summary = array(
			'sources' => 0,
			'new'     => 0,
			'updated' => 0,
			'texts'   => 0,
			'removed' => 0,
		);
		foreach ( self::due_sources( $now ) as $source ) {
			if ( $summary['sources'] >= $batch || microtime( true ) - $start > self::TIME_BUDGET_S ) {
				break;
			}
			++$summary['sources'];
			$result              = self::fetch_source( $source, $now );
			$summary['new']     += $result['new'];
			$summary['updated'] += $result['updated'];
			if ( $texts > 0 && get_post_meta( $source->ID, 'fc_fulltext', true ) ) {
				$done              = self::fetch_texts( $source->ID, $now, $texts );
				$texts            -= $done;
				$summary['texts'] += $done;
			}
		}
		$days               = max( 1, (int) get_option( 'factchecker_retention_days', 14 ) );
		$summary['removed'] = Store::cleanup( $now - $days * DAY_IN_SECONDS );
		update_option( 'factchecker_last_fetch_summary', $summary + array( 'at' => $now ), false );
		RunLog::record( 'fetch', $summary, $now );
		return $summary;
	}

	/**
	 * Active sources whose interval has passed, oldest fetch first.
	 *
	 * @param int $now Current time.
	 * @return \WP_Post[]
	 */
	public static function due_sources( int $now ): array {
		$posts = get_posts(
			array(
				'post_type'      => SourcePostType::NAME,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		$due   = array();
		foreach ( $posts as $post ) {
			$type = WebSource::type( get_post_meta( $post->ID, 'fc_source_type', true ) );
			if ( ! get_post_meta( $post->ID, 'fc_active', true ) || '' === (string) get_post_meta( $post->ID, 'fc_feed_url', true ) ) {
				continue;
			}
			$interval = max( 1, (int) get_post_meta( $post->ID, 'fc_fetch_interval', true ) ?: self::DEFAULT_INTERVAL );
			if ( WebSource::is_web( $type ) ) {
				$interval = max( $interval, WebSource::MIN_INTERVAL );
			}
			$last = (int) get_post_meta( $post->ID, 'fc_last_fetch', true );
			if ( $now - $last >= $interval * MINUTE_IN_SECONDS - 30 ) {
				$due[ $last . '.' . $post->ID ] = $post;
			}
		}
		ksort( $due, SORT_NATURAL );
		return array_values( $due );
	}

	/**
	 * Reads one feed and stores its items.
	 *
	 * @param \WP_Post $source Source post.
	 * @param int      $now    Current time.
	 * @return array{new:int,updated:int}
	 */
	public static function fetch_source( \WP_Post $source, int $now ): array {
		$type = WebSource::type( get_post_meta( $source->ID, 'fc_source_type', true ) );
		if ( 'cap' === $type ) {
			return Cap::fetch( $source, $now );
		}
		if ( WebSource::is_web( $type ) ) {
			return WebSource::fetch( $source, $now );
		}
		$feed_url = (string) get_post_meta( $source->ID, 'fc_feed_url', true );
		$ttl      = static fn(): int => 5 * MINUTE_IN_SECONDS;
		add_filter( 'wp_feed_cache_transient_lifetime', $ttl );
		$feed     = self::read_feed( $feed_url );
		remove_filter( 'wp_feed_cache_transient_lifetime', $ttl );
		update_post_meta( $source->ID, 'fc_last_fetch', $now );
		if ( is_wp_error( $feed ) ) {
			update_post_meta( $source->ID, 'fc_last_error', mb_substr( $feed->get_error_message(), 0, 300 ) );
			update_post_meta( $source->ID, 'fc_last_count', 0 );
			FailCount::record( $source->ID, false );
			return array(
				'new'     => 0,
				'updated' => 0,
			);
		}
		$items    = array();
		$rules    = Filter::parse( Folders::rules_for( $source->ID ) );
		$language = strtolower( (string) ( $feed->get_language() ?: get_post_meta( $source->ID, 'fc_language', true ) ) );
		foreach ( $feed->get_items( 0, self::MAX_ITEMS ) as $item ) {
			$article = self::item( $item, $feed_url, $source->ID, $now );
			if ( ! $article ) {
				continue;
			}
			if ( $rules && ! Filter::passes( $rules, self::filter_view( $item, $article, $language ), $now ) ) {
				continue;
			}
			$items[ $article['uid'] ] = $article;
		}
		$result = self::store( $items, $now );
		update_post_meta( $source->ID, 'fc_last_error', '' );
		FailCount::record( $source->ID, true );
		update_post_meta( $source->ID, 'fc_last_count', count( $items ) );
		update_post_meta( $source->ID, 'fc_last_new', $result['new'] );
		return $result;
	}

	/**
	 * What the filter rules see of an item.
	 *
	 * @param \SimplePie_Item|\SimplePie\Item $item     Feed item.
	 * @param array<string,mixed>             $article  Article row.
	 * @param string                          $language Feed language.
	 * @return array{title:string,text:string,sections:string[],language:string,published:int}
	 */
	private static function filter_view( $item, array $article, string $language ): array {
		$sections = self::feed_categories( $item );
		return array(
			'title'     => (string) $article['title'],
			'text'      => (string) $article['rss_text'],
			'sections'  => $sections,
			'language'  => $language,
			'published' => (int) $article['published_at'],
		);
	}

	/**
	 * Categories of a feed item (category, dc:subject), at most 8 short names.
	 *
	 * @param \SimplePie_Item|\SimplePie\Item $item Feed item.
	 * @return string[]
	 */
	public static function feed_categories( $item ): array {
		$names = array();
		foreach ( (array) $item->get_categories() as $category ) {
			$label = trim( (string) ( $category->get_label() ?: $category->get_term() ) );
			if ( '' !== $label && mb_strlen( $label ) <= 60 ) {
				$names[ mb_strtolower( $label ) ] = $names[ mb_strtolower( $label ) ] ?? $label;
			}
		}
		return array_slice( array_values( $names ), 0, 8 );
	}

	/**
	 * One feed item as an article row, or null without headline.
	 *
	 * @param \SimplePie_Item|\SimplePie\Item $item     Feed item.
	 * @param string                          $feed_url Feed URL.
	 * @param int                             $source   Source post id.
	 * @param int                             $now      Current time.
	 * @return array<string,mixed>|null
	 */
	private static function item( $item, string $feed_url, int $source, int $now ): ?array {
		$title = Text::prose( (string) $item->get_title() );
		if ( '' === $title ) {
			return null;
		}
		$url       = (string) $item->get_permalink();
		$published = (int) $item->get_date( 'U' );
		return array(
			'uid'           => Url::identity( $url, $title, $feed_url ),
			'source_id'     => $source,
			'publisher'     => mb_substr( Url::host( $url ) ?: Url::host( $feed_url ), 0, 190 ),
			'url'           => $url,
			'title'         => $title,
			'rss_text'      => mb_substr( Text::prose( (string) ( $item->get_content() ?: $item->get_description() ) ), 0, 24000 ),
			'image_url'     => self::feed_image( $item, $url ),
			'categories'    => (string) wp_json_encode( self::feed_categories( $item ) ),
			'published_at'  => $published > 0 ? min( $published, $now ) : 0,
			'geo'           => GeoRss::of_item( $item ),
			'first_seen_at' => $now,
			'updated_at'    => $now,
		);
	}

	/**
	 * Image address of a feed item: media thumbnail or image enclosure.
	 *
	 * @param \SimplePie_Item|\SimplePie\Item $item Feed item.
	 * @param string                          $page Article URL, to resolve relative addresses.
	 */
	private static function feed_image( $item, string $page ): string {
		$thumbnail = $item->get_thumbnail();
		$found     = is_array( $thumbnail ) ? (string) ( $thumbnail['url'] ?? '' ) : '';
		if ( '' === $found ) {
			foreach ( (array) $item->get_enclosures() as $enclosure ) {
				$type = strtolower( (string) $enclosure->get_type() );
				if ( ( 'image' === $enclosure->get_medium() || str_starts_with( $type, 'image/' ) ) && $enclosure->get_link() ) {
					$found = (string) $enclosure->get_link();
					break;
				}
			}
		}
		return '' === $found ? '' : mb_substr( Url::absolute( $page, $found ), 0, 1000 );
	}

	/**
	 * Inserts new articles and updates changed headlines or feed texts.
	 *
	 * @param array<string,array<string,mixed>> $items Article rows by uid.
	 * @param int                               $now   Current time.
	 * @return array{new:int,updated:int}
	 */
	public static function store( array $items, int $now ): array {
		$existing = Store::existing( array_keys( $items ) );
		$new      = 0;
		$updated  = 0;
		foreach ( $items as $uid => $row ) {
			$old = $existing[ $uid ] ?? null;
			if ( ! $old ) {
				Store::insert_article( $row + array( 'text' => $row['rss_text'] ) );
				++$new;
				continue;
			}
			if ( '' === (string) ( $old->categories ?? '' ) && '[]' !== $row['categories'] ) {
				Store::update_article( (int) $old->id, array( 'categories' => $row['categories'] ) );
			}
			if ( $old->title !== $row['title'] || $old->rss_text !== $row['rss_text'] ) {
				$change = array(
					'title'      => $row['title'],
					'rss_text'   => $row['rss_text'],
					'updated_at' => $now,
				);
				if ( 'rss' === $old->text_origin ) {
					$change['text'] = $row['rss_text'];
				}
				Store::update_article( (int) $old->id, $change );
				++$updated;
			}
			$alert = array();
			foreach ( array( 'alert_breaking', 'expires_at' ) as $key ) {
				if ( isset( $row[ $key ] ) && (int) $old->$key !== (int) $row[ $key ] ) {
					$alert[ $key ] = (int) $row[ $key ];
				}
			}
			if ( $alert ) {
				Store::update_article( (int) $old->id, $alert );
			}
		}
		return array(
			'new'     => $new,
			'updated' => $updated,
		);
	}

	/**
	 * Fetches article pages for feed items with too little text.
	 *
	 * @param int $source_id Source post id.
	 * @param int $now       Current time.
	 * @param int $budget    Most pages to download.
	 * @return int Pages downloaded.
	 */
	public static function fetch_texts( int $source_id, int $now, int $budget ): int {
		$done  = 0;
		$stats = (array) get_post_meta( $source_id, 'fc_fulltext_stats', true );
		foreach ( Store::needing_text( $source_id, $now - DAY_IN_SECONDS ) as $row ) {
			if ( $done >= $budget ) {
				break;
			}
			if ( self::fetch_row_text( $row, $now, $stats ) ) {
				++$done;
			}
		}
		if ( $done > 0 ) {
			update_post_meta( $source_id, 'fc_fulltext_stats', $stats );
		}
		return $done;
	}

	/**
	 * Downloads the article page of one stored report when it needs a text and
	 * is due for a new attempt.
	 *
	 * @param object               $row   Article row (id, url, title, rss_text, image_url, fetch_status, fetch_attempt_at).
	 * @param int                  $now   Current time.
	 * @param array<string,mixed>  $stats Statistics of the source, updated.
	 * @return bool Whether a page was downloaded.
	 */
	public static function fetch_row_text( object $row, int $now, array &$stats ): bool {
		if ( FullText::usable( $row->title, $row->rss_text ) || ! Url::allowed( $row->url ) ) {
			return false;
		}
		$retry = in_array( $row->fetch_status, array( 'consent_or_login', 'paywall', 'robots_blocked', 'tdm_reserved' ), true ) ? 6 * HOUR_IN_SECONDS : 30 * MINUTE_IN_SECONDS;
		if ( $now - (int) $row->fetch_attempt_at < $retry ) {
			return false;
		}
		$result = self::download_text( $row->title, $row->url );
		$change = array(
			'fetch_status'     => $result['status'],
			'fetch_attempt_at' => $now,
		);
		if ( 'success' === $result['status'] ) {
			$change['text']        = $result['text'];
			$change['text_origin'] = 'linked_article';
		} elseif ( 'paywall' === $result['status'] && mb_strlen( (string) ( $result['teaser'] ?? '' ) ) > mb_strlen( (string) $row->rss_text ) ) {
			// Metadata teaser (Open Graph, schema.org) as fallback; the paywall stays untouched.
			$change['text']        = $result['teaser'];
			$change['text_origin'] = 'meta';
		}
		if ( ! empty( $result['image'] ) && '' === (string) ( $row->image_url ?? '' ) ) {
			$change['image_url'] = $result['image'];
		}
		Store::update_article( (int) $row->id, $change );
		$stats = FullText::record( $stats, $result['status'] );
		return true;
	}

	/**
	 * Downloads a public page of the same site (at most five redirects) and extracts the text.
	 *
	 * @param string $title Headline.
	 * @param string $url   Article URL.
	 * @return array<string,string>
	 */
	public static function download_text( string $title, string $url ): array {
		if ( ! Robots::url_allowed( $url ) ) {
			return array( 'status' => 'robots_blocked' );
		}
		$current = $url;
		for ( $hop = 0; $hop <= 5; $hop++ ) {
			if ( ! Url::same_site( $url, $current ) || ! Url::allowed( $current, true ) ) {
				return array( 'status' => 'redirect_rejected' );
			}
			$response = wp_safe_remote_get(
				$current,
				array(
					'timeout'             => 10,
					'redirection'         => 0,
					'limit_response_size' => FullText::MAX_BYTES,
					'user-agent'          => 'Factchecker/' . FACTCHECKER_VERSION . ' (WordPress; article text)',
					'headers'             => array( 'Accept' => 'text/html,application/xhtml+xml' ),
				)
			);
			if ( is_wp_error( $response ) ) {
				return array( 'status' => 'network_error' );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 && wp_remote_retrieve_header( $response, 'location' ) ) {
				$current = Url::absolute( $current, (string) wp_remote_retrieve_header( $response, 'location' ) );
				continue;
			}
			if ( 200 !== $code ) {
				return array( 'status' => 'http_error' );
			}
			$header = strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) );
			if ( ! in_array( trim( explode( ';', $header )[0] ), array( 'text/html', 'application/xhtml+xml' ), true ) ) {
				return array( 'status' => 'not_html' );
			}
			$body = (string) wp_remote_retrieve_body( $response );
			if ( preg_match( '/charset=["\']?([\w-]+)/', $header, $m ) && 'utf-8' !== $m[1] && in_array( strtoupper( $m[1] ), array_map( 'strtoupper', mb_list_encodings() ), true ) ) {
				$body = (string) mb_convert_encoding( $body, 'UTF-8', $m[1] );
			}
			if ( '1' === trim( (string) wp_remote_retrieve_header( $response, 'tdm-reservation' ) ) ) {
				return array( 'status' => 'tdm_reserved' );
			}
			$result          = FullText::extract( $title, $url, $current, $body );
			$result['image'] = FullText::image( $body, $current );
			if ( 'paywall' === $result['status'] ) {
				$result['teaser'] = FullText::teaser( $body );
			}
			return $result;
		}
		return array( 'status' => 'redirect_rejected' );
	}
}
