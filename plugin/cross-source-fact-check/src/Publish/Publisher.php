<?php
/**
 * Stage "publish": turns events into normal WordPress posts and keeps them
 * up to date. Running stories get a new post after 24 hours that links to
 * the previous one. Posts edited by hand are no longer overwritten.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Check\Rating;
use Factchecker\Data\Store;
use Factchecker\Fetch\GeoRss;
use Factchecker\Fetch\Tier;
use Factchecker\Sources\SourcePostType;
use Factchecker\Run\RunLog;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and updates event posts.
 */
final class Publisher {

	public const MODE_OPTION      = 'factchecker_publish_mode';
	public const THRESHOLD_OPTION = 'factchecker_publish_min_publishers';
	public const AUTHOR_OPTION    = 'factchecker_post_author';
	public const BASIS_OPTION     = 'factchecker_publish_basis';
	public const TITLE_MAX_OPTION = 'factchecker_title_max';
	public const RETRY_OPTION     = 'factchecker_breaking_retry_hours';
	public const FOLLOW_UP_AFTER  = DAY_IN_SECONDS;
	private const PER_RUN         = 30;

	/**
	 * Publishing modes.
	 *
	 * @return array<string,string>
	 */
	public static function modes(): array {
		return array(
			'after_check' => __( 'publish only after the AI check', 'cross-source-fact-check' ),
			'immediate'   => __( 'publish at once, the check is added later', 'cross-source-fact-check' ),
			'draft'       => __( 'create as draft, editors publish', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Hooks the stage and the taxonomies.
	 */
	public static function register(): void {
		add_action( 'init', array( Categories::class, 'register' ) );
		add_action( 'factchecker_stage_publish', array( self::class, 'run' ) );
		add_action( 'factchecker_event_checked', array( self::class, 'on_checked' ) );
		ClaimReview::register();
		Images::register();
	}

	/**
	 * Minimum basis for a post.
	 *
	 * @return array<string,string>
	 */
	public static function bases(): array {
		return array(
			'any'      => __( 'as before, with a notice when only teasers were available', 'cross-source-fact-check' ),
			'one_full' => __( 'only when at least one outlet gave its full text', 'cross-source-fact-check' ),
			'two_full' => __( 'only when at least two outlets report and one of them gave its full text', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Configured minimum basis.
	 */
	public static function basis_setting(): string {
		$basis = (string) get_option( self::BASIS_OPTION, 'any' );
		return isset( self::bases()[ $basis ] ) ? $basis : 'any';
	}

	/**
	 * Whether the basis (outlets with full text, outlets in all) is enough.
	 *
	 * @param string $setting   any, one_full or two_full.
	 * @param int    $full      Outlets with full text.
	 * @param int    $publishers Outlets in all.
	 */
	public static function basis_enough( string $setting, int $full, int $publishers ): bool {
		if ( 'one_full' === $setting ) {
			return $full >= 1;
		}
		if ( 'two_full' === $setting ) {
			return $full >= 1 && $publishers >= 2;
		}
		return true;
	}

	/**
	 * What to do with an event.
	 *
	 * @param array<string,mixed> $event Event: publisher_count, rating, status, article_count, breaking (active breaking news).
	 * @param array<string,mixed> $post  Existing post: exists, deleted, locked, published_at, article_count, hash; empty if none.
	 * @param string              $mode  Publishing mode.
	 * @param int                 $min   Minimum number of media.
	 * @param string              $hash  Hash of the freshly rendered content.
	 * @param int                 $now   Current time.
	 * @return string skip, create, update or follow_up.
	 */
	public static function decide( array $event, array $post, string $mode, int $min, string $hash, int $now ): string {
		$official = 'official' === ( $event['rating'] ?? '' );
		$breaking = ! empty( $event['breaking'] );
		/**
		 * Filters the number of media that count for the minimum. The default is the count of the event;
		 * a section-based count (Pro) will count only the sources of the section of the event.
		 *
		 * @param int   $count Number of media of the event.
		 * @param array $event Event.
		 */
		$count = (int) apply_filters( 'factchecker_source_counts_in_section', (int) $event['publisher_count'], $event );
		if ( $count < $min && ! $official && ! $breaking ) {
			return 'skip';
		}
		if ( ! $official && ! $breaking && isset( $event['full_media'] ) && ! self::basis_enough( (string) ( $event['basis_setting'] ?? 'any' ), (int) $event['full_media'], (int) $event['publisher_count'] ) ) {
			return 'skip'; // Not enough full texts yet; the event moves up in the text queue.
		}
		$checked = 'checked' === ( $event['status'] ?? '' ) && '' !== (string) ( $event['rating'] ?? '' );
		if ( empty( $post ) ) {
			// Breaking news appear at once, the check follows.
			return ( 'after_check' !== $mode || $checked || $breaking ) ? 'create' : 'skip';
		}
		if ( ! empty( $post['deleted'] ) || $post['hash'] === $hash ) {
			return 'skip';
		}
		$grown = (int) $event['article_count'] > (int) $post['article_count'];
		if ( $grown && $post['published_at'] && $now - (int) $post['published_at'] >= self::FOLLOW_UP_AFTER ) {
			return 'follow_up';
		}
		return empty( $post['locked'] ) ? 'update' : 'skip';
	}

	/**
	 * Publishes due events.
	 *
	 * @return array<string,int> Counts.
	 */
	public static function run(): array {
		$now     = time();
		$summary = array(
			'created'   => 0,
			'updated'   => 0,
			'follow_up' => 0,
		);
		$done    = 0;
		foreach ( Store::events_to_publish( $now - 2 * DAY_IN_SECONDS, self::threshold(), 'after_check' === self::mode() ) as $event ) {
			if ( $done >= self::PER_RUN ) {
				break;
			}
			$action = self::publish_event( (int) $event->id );
			if ( 'skip' !== $action ) {
				++$done;
				++$summary[ 'create' === $action ? 'created' : ( 'update' === $action ? 'updated' : 'follow_up' ) ];
			}
		}
		update_option( 'factchecker_last_publish_summary', $summary + array( 'at' => $now ), false );
		RunLog::record( 'publish', $summary, $now );
		return $summary;
	}

	/**
	 * Once republishes provisional breaking posts that got no check after some hours:
	 * the title is brought into the target language (translation of the event headline),
	 * and a post whose title cannot be given in the target language goes back to draft.
	 * Each post is handled once; posts an editor changed are left alone.
	 *
	 * @param int $now Current time.
	 * @return int Posts handled.
	 */
	public static function retry_provisional( int $now ): int {
		$hours = min( 72, max( 1, (int) get_option( self::RETRY_OPTION, 6 ) ) );
		$n     = 0;
		foreach ( Store::provisional_breaking( $now - 3 * DAY_IN_SECONDS, $now - $hours * HOUR_IN_SECONDS ) as $event ) {
			$post_id = (int) $event->post_id;
			$post    = $post_id ? get_post( $post_id ) : null;
			if ( ! $post || 'trash' === $post->post_status || get_post_meta( $post_id, '_fc_retry_done', true ) ) {
				continue;
			}
			update_post_meta( $post_id, '_fc_retry_done', $now );
			if ( Repair::locked( $post ) ) {
				continue;
			}
			++$n;
			if ( '' === self::post_title_of( $event ) ) {
				if ( 'publish' === $post->post_status ) {
					wp_update_post(
						array(
							'ID'          => $post_id,
							'post_status' => 'draft',
						)
					);
				}
				continue;
			}
			self::publish_event( (int) $event->id );
		}
		return $n;
	}

	/**
	 * Updates the post right after a check.
	 *
	 * @param int $event_id Event id.
	 */
	public static function on_checked( int $event_id ): void {
		self::publish_event( $event_id );
	}

	/**
	 * Minimum number of media for a post.
	 */
	public static function threshold(): int {
		return min( 10, max( 1, (int) get_option( self::THRESHOLD_OPTION, 2 ) ) );
	}

	/**
	 * Configured mode.
	 */
	public static function mode(): string {
		$mode = (string) get_option( self::MODE_OPTION, 'after_check' );
		return isset( self::modes()[ $mode ] ) ? $mode : 'after_check';
	}

	/**
	 * State of the event's current post.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>
	 */
	private static function post_state( int $post_id ): array {
		if ( ! $post_id ) {
			return array();
		}
		$post = get_post( $post_id );
		if ( ! $post || 'trash' === $post->post_status ) {
			return array( 'deleted' => true );
		}
		$stored = (string) get_post_meta( $post_id, '_fc_content_hash', true );
		return array(
			'deleted'       => false,
			'locked'        => '' !== $stored && md5( $post->post_content ) !== (string) get_post_meta( $post_id, '_fc_saved_hash', true ),
			'published_at'  => 'publish' === $post->post_status ? (int) get_post_time( 'U', true, $post ) : 0,
			'article_count' => (int) get_post_meta( $post_id, '_fc_article_count', true ),
			'hash'          => $stored,
		);
	}

	/**
	 * Outlets that go back to the same text, per cluster of two or more.
	 *
	 * @param array<mixed,int>                $clusters Cluster number by article id.
	 * @param array<int,array<string,mixed>>  $by_id    Articles by id.
	 * @return array<int,array{publishers:string[],agency:string}>
	 */
	public static function shared_origin( array $clusters, array $by_id ): array {
		$groups = array();
		foreach ( $clusters as $article_id => $cluster ) {
			if ( isset( $by_id[ (int) $article_id ] ) ) {
				$groups[ (int) $cluster ][] = $by_id[ (int) $article_id ];
			}
		}
		$out = array();
		foreach ( $groups as $members ) {
			$publishers = array_values( array_unique( array_map( static fn( array $a ): string => (string) $a['publisher'], $members ) ) );
			if ( count( $publishers ) < 2 ) {
				continue;
			}
			$agency = '';
			foreach ( $members as $a ) {
				$agency = '' !== $agency ? $agency : \Factchecker\Check\Independence::agency( (string) $a['title'] . ' ' . (string) ( $a['text'] ?? '' ) );
			}
			$out[] = array(
				'publishers' => $publishers,
				'agency'     => $agency,
			);
		}
		return $out;
	}

	/**
	 * Data for the renderer.
	 *
	 * @param object $event    Event row.
	 * @param int    $previous Previous post id for running stories.
	 * @return array<string,mixed>
	 */
	public static function data( object $event, int $previous = 0 ): array {
		$articles = array();
		$by_id    = array();
		$rows     = Store::event_articles( (int) $event->id );
		foreach ( $rows as $a ) {
			$time                    = (int) ( $a['published_at'] ?: $a['first_seen_at'] );
			$by_id[ (int) $a['id'] ] = $a;
			$articles[]              = array(
				'publisher' => $a['publisher'],
				'title'     => $a['title'],
				'url'       => $a['url'],
				'time'      => $time ? wp_date( 'j.n.Y H:i', $time ) : '',
			);
		}
		$sources = self::sources( $articles, $rows );
		$tiers   = array_column( $sources, 'tier' );
		$claims  = array();
		foreach ( Store::claims_of( array( (int) $event->id ) )[ (int) $event->id ] ?? array() as $c ) {
			$evidence = array();
			foreach ( $c->evidence as $e ) {
				$a          = $by_id[ (int) $e->article_id ] ?? null;
				$evidence[] = array(
					'source'    => $a ? self::source_key( $a ) : '?',
					'publisher' => $a ? $a['publisher'] : '?',
					'url'       => $a ? $a['url'] : '',
					'stance'    => $e->stance,
					'quote'     => $e->quote,
				);
			}
			$claims[] = array(
				'text'     => $c->claim,
				'kind'     => (string) ( $c->kind ?? '' ) ?: 'tatsache',
				'rating'   => $c->rating,
				'flags'    => array_filter( explode( ',', (string) $c->flags ) ),
				'evidence' => $evidence,
			);
		}
		$details  = Store::check_details( array( (int) $event->check_id ) )[ (int) $event->check_id ] ?? array();
		$shared   = self::shared_origin( (array) ( $details['clusters'] ?? array() ), $by_id );
		$coverage = (array) ( $details['coverage'] ?? array() );
		if ( $coverage ) {
			$coverage['independent'] = count( array_unique( array_values( (array) ( $details['clusters'] ?? array() ) ) ) );
		}
		$conflicts = array();
		foreach ( (array) ( $details['conflicts'] ?? array() ) as $conflict ) {
			if ( isset( $conflict['metric'] ) ) {
				$values = array();
				foreach ( $conflict['values'] as $v ) {
					$values[] = ( isset( $by_id[ (int) $v['source_id'] ] ) ? $by_id[ (int) $v['source_id'] ]['publisher'] : '?' ) . ' ' . $v['value'];
				}
				/* translators: 1: Verletzte/Tote, 2: values per medium */
				$conflicts[] = sprintf( __( 'The outlets give different numbers (%1$s): %2$s.', 'cross-source-fact-check' ), 'injured' === $conflict['metric'] ? __( 'injured', 'cross-source-fact-check' ) : __( 'dead', 'cross-source-fact-check' ), implode( ', ', $values ) );
			} else {
				/* translators: 1: quote, 2: quote */
				$conflicts[] = sprintf( __( 'Different account: "%1$s" versus "%2$s"', 'cross-source-fact-check' ), $conflict['quotes'][0] ?? '', $conflict['quotes'][1] ?? '' );
			}
		}
		$data = array(
			'summary'       => (string) $event->summary,
			'headline_long' => (string) ( $details['headline_long'] ?? '' ),
			'body'          => (string) ( $details['body'] ?? '' ),
			'rating'        => (string) $event->rating,
			'status'        => (string) $event->status,
			'breaking'      => (int) ( $event->breaking_at ?? 0 ) > 0,
			'lead'          => self::lead( $rows ),
			'shared'        => $shared,
			'basis'         => Tier::basis( $tiers ),
			'full_media'    => count( array_filter( $tiers, static fn( $t ): bool => Tier::FULL === $t ) ),
			'claims'        => $claims,
			'coverage'      => $coverage,
			'conflicts'     => $conflicts,
			'articles'      => $articles,
			'sources'       => $sources,
			'ressort'       => (string) ( $details['ressort'] ?? '' ),
			'section_path'  => array_values( array_filter( array_map( 'strval', (array) ( $details['section_path'] ?? array( $details['ressort'] ?? '' ) ) ), static fn( string $n ): bool => '' !== $n ) ),
			'tags'          => (array) ( $details['tags'] ?? array() ),
			'focus'         => (array) ( $details['focus'] ?? array() ),
		);
		if ( $previous ) {
			$data['previous'] = array(
				'url'   => (string) get_permalink( $previous ),
				'title' => get_the_title( $previous ),
			);
		}
		return $data;
	}

	/**
	 * Key that ties an article to its source: the source post, else the publisher name.
	 *
	 * @param array<string,mixed> $article Article row.
	 */
	private static function source_key( array $article ): string {
		return (int) $article['source_id'] ? 'source-' . (int) $article['source_id'] : 'publisher-' . $article['publisher'];
	}

	/**
	 * Sources behind the event with their verifiable attributes, in the
	 * order of their first report.
	 *
	 * @param array<int,array<string,string>> $articles Rendered articles, same order as the rows.
	 * @param array<int,array<string,mixed>>  $rows     Article rows.
	 * @return array<int,array<string,mixed>>
	 */
	private static function sources( array $articles, array $rows ): array {
		$sources = array();
		foreach ( $rows as $i => $row ) {
			$key = self::source_key( $row );
			if ( isset( $sources[ $key ] ) ) {
				++$sources[ $key ]['count'];
				continue;
			}
			$id              = (int) $row['source_id'];
			$genre           = $id ? (string) get_post_meta( $id, 'fc_genre', true ) : '';
			$financing       = $id ? (string) get_post_meta( $id, 'fc_financing', true ) : '';
			$sources[ $key ] = array(
				'key'       => $key,
				'publisher' => (string) $row['publisher'],
				'owner'     => $id ? trim( (string) get_post_meta( $id, 'fc_owner', true ) ) : '',
				'financing' => '' !== $financing ? ( SourcePostType::financing_options()[ $financing ] ?? $financing ) : '',
				'genre'     => '' !== $genre ? ( SourcePostType::genre_options()[ $genre ] ?? $genre ) : '',
				'country'   => $id ? (string) get_post_meta( $id, 'fc_country', true ) : '',
				'secured'   => $id && SourcePostType::is_secured( $id ),
				'time'      => (string) ( $articles[ $i ]['time'] ?? '' ),
				'title'     => (string) $row['title'],
				'url'       => (string) $row['url'],
				'geo'       => GeoRss::text( (string) ( $row['geo'] ?? '' ) ),
				'tier'      => Tier::of( (string) ( $row['text_origin'] ?? 'rss' ), (string) $row['title'], (string) ( $row['text'] ?? '' ) ),
				'count'     => 1,
			);
		}
		return array_values( $sources );
	}

	/**
	 * Newest post already created for an event (any status but trash), 0 if none.
	 *
	 * @param int $event_id Event id.
	 */
	private static function find_post( int $event_id ): int {
		$ids = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'meta_key'       => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only when the event has no post yet.
				'meta_value'     => $event_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Creates, updates or continues the post of one event.
	 *
	 * @param int $event_id Event id.
	 * @return string Action taken.
	 */
	public static function publish_event( int $event_id ): string {
		return (string) Rights::internal( static fn(): string => (string) \Factchecker\Lang\Target::run( static fn(): string => self::publish_event_in_language( $event_id ) ) );
	}

	/**
	 * Creates, updates or continues the post; runs in the target language.
	 *
	 * @param int $event_id Event id.
	 * @return string Action taken.
	 */
	private static function publish_event_in_language( int $event_id ): string {
		$event = Store::event( $event_id );
		if ( ! $event ) {
			return 'skip';
		}
		if ( '' === self::post_title_of( $event ) ) {
			return 'skip'; // Only a foreign-language headline is known: wait for the translation or the check.
		}
		$post_id = (int) $event->post_id;
		if ( ! $post_id ) {
			// A run that died after wp_insert_post() (timeout while fetching images) never saved the link.
			$post_id = self::find_post( $event_id );
		}
		$previous = $post_id ? (int) get_post_meta( $post_id, '_fc_previous_post', true ) : 0;
		$data     = self::data( $event, $previous );
		$content  = Renderer::render( $data );
		$hash     = md5( $content . '|' . self::event_title( $event ) . '|' . implode( Categories::SEPARATOR, $data['section_path'] ) . '|' . implode( ',', $data['tags'] ) );
		$state    = self::post_state( $post_id );
		$breaking = self::breaking_until( $event ) > time();
		$action   = self::decide(
			array(
				'breaking'      => $breaking,
				'full_media'    => $data['full_media'],
				'basis_setting' => self::basis_setting(),
			) + (array) $event,
			$state,
			self::mode(),
			self::threshold(),
			$hash,
			time()
		);
		if ( 'skip' === $action ) {
			$waiting = empty( $state['deleted'] ) && (int) $event->article_count > (int) ( $state['article_count'] ?? 0 );
			if ( $state && ! $waiting ) {
				// Remember the state so the post is not picked again until new articles arrive.
				// A locked post that grew keeps waiting for its follow-up.
				update_post_meta( $post_id, '_fc_article_count', (int) $event->article_count );
			}
			return $action;
		}
		if ( 'follow_up' === $action ) {
			$previous = $post_id;
			$data     = self::data( $event, $previous );
			$content  = Renderer::render( $data );
			$post_id  = 0;
		}
		$postarr       = array(
			'post_title'   => self::title( self::event_title( $event ) ),
			'post_content' => $content,
			'post_excerpt' => self::excerpt( (string) $data['headline_long'] ?: (string) $event->summary, (string) $data['lead'], (string) $data['basis'] ),
			'post_type'    => 'post',
		);
		$existing_post = (bool) $post_id;
		$provisional   = '' === trim( (string) ( $event->title ?? '' ) );
		if ( $post_id ) {
			$postarr['ID'] = $post_id;
			if ( ! $provisional && get_post_meta( $post_id, '_fc_slug_provisional', true ) ) {
				// The address was formed from the provisional headline; form it again from the title of the check.
				$postarr['post_name'] = '';
				delete_post_meta( $post_id, '_fc_slug_provisional' );
			}
			$result = wp_update_post( wp_slash( $postarr ), true );
		} else {
			$postarr['post_status'] = Approvals::status_for( 'draft' === self::mode() ? 'draft' : 'publish', implode( Categories::SEPARATOR, $data['section_path'] ), $breaking );
			$postarr['post_author'] = self::author();
			$result                 = wp_insert_post( wp_slash( $postarr ), true );
		}
		if ( is_wp_error( $result ) || ! $result ) {
			return 'skip';
		}
		$post_id = (int) $result;
		if ( ! $existing_post && $provisional ) {
			update_post_meta( $post_id, '_fc_slug_provisional', 1 );
		}
		// Save the link at once: if a later step dies, the next run must find this post instead of creating another.
		Store::save_event( $event_id, array( 'post_id' => $post_id ) );
		update_post_meta( $post_id, '_fc_event_id', $event_id );
		wp_set_post_categories( $post_id, Categories::path_ids( $data['section_path'] ) );
		update_post_meta( $post_id, '_fc_section_path', implode( Categories::SEPARATOR, $data['section_path'] ) );
		update_post_meta( $post_id, '_fc_section_v', Sections::VERSION );
		if ( ! $existing_post && 'pending' === get_post_status( $post_id ) ) {
			Approvals::queue( $post_id );
		}
		if ( $breaking && 'follow_up' !== $action ) {
			self::mark_breaking( $post_id, self::breaking_until( $event ) );
		}
		if ( $data['tags'] ) {
			wp_set_post_tags( $post_id, \Factchecker\Keywords\Tags::normalize( (array) $data['tags'] ) );
		}
		wp_set_object_terms( $post_id, '' !== (string) $event->rating ? array( Categories::rating_term( (string) $event->rating ) ) : array(), Categories::RATING_TAX );
		wp_set_object_terms( $post_id, (array) ( $data['coverage']['countries'] ?? array() ), Categories::REGION_TAX );
		update_post_meta( $post_id, '_fc_event_id', $event_id );
		\Factchecker\Display\Limits::tag_post( $post_id, $event_id );
		\Factchecker\Focus\Focus::assign( $post_id );
		\Factchecker\Focus\Suggest::handle( $post_id, (array) $data['focus'] );
		// Recalculated at the first view (a calculation here would slow every publishing run).
		delete_post_meta( $post_id, '_fc_related' );
		update_post_meta( $post_id, '_fc_basis', $data['basis'] );
		update_post_meta( $post_id, '_fc_summary', (string) $event->summary );
		\Factchecker\Mirror\Translations::stamp( $post_id, $event_id, \Factchecker\Lang\Target::locale() );
		update_post_meta( $post_id, '_fc_headline_long', (string) $data['headline_long'] );
		update_post_meta( $post_id, '_fc_content_hash', $hash );
		update_post_meta( $post_id, '_fc_saved_hash', md5( (string) get_post_field( 'post_content', $post_id, 'raw' ) ) );
		update_post_meta( $post_id, '_fc_article_count', (int) $event->article_count );
		ClaimReview::save( $post_id, $data );
		Images::ensure( $post_id, $event_id );
		if ( $previous && 'follow_up' === $action ) {
			update_post_meta( $post_id, '_fc_previous_post', $previous );
			update_post_meta( $previous, '_fc_next_post', $post_id );
		}
		Store::save_event( $event_id, array( 'post_id' => $post_id ) );
		\Factchecker\Api\Hooks::saved( $event_id, $post_id, $existing_post );
		return $action;
	}

	/**
	 * Title of an event in the target language: the model's headline once the
	 * event was checked, else the headline of the oldest report (source language).
	 *
	 * @param object $event Event row.
	 */
	public static function event_title( object $event ): string {
		$title = trim( (string) ( $event->title ?? '' ) );
		return '' !== $title ? $title : \Factchecker\Breaking\Headline::clean( (string) $event->headline );
	}

	/**
	 * Title of an event for a post: like event_title(), but empty when only a headline in
	 * another language than the target is known. The post then waits for the check (or
	 * for the translation), a foreign title is never published.
	 *
	 * @param object $event Event row.
	 */
	public static function post_title_of( object $event ): string {
		if ( '' !== trim( (string) ( $event->title ?? '' ) ) ) {
			return self::event_title( $event );
		}
		$headline = \Factchecker\Breaking\Headline::clean( (string) $event->headline );
		if ( '' === $headline ) {
			return '';
		}
		$articles = Store::event_articles( (int) $event->id );
		return \Factchecker\Breaking\Headline::is_foreign( $headline, $articles, \Factchecker\Lang\Target::code() ) ? '' : $headline;
	}

	/**
	 * Excerpt of a post: the long headline of the check (its lead), else the
	 * summary, else the opening of the first report; teaser-only posts start with their notice. Never empty when a
	 * report exists, so the theme does not build one from the check report.
	 *
	 * @param string $summary Long headline or summary of the check.
	 * @param string $lead    Opening sentences of the first report.
	 * @param string $basis   full, teaser or meta.
	 */
	public static function excerpt( string $summary, string $lead, string $basis ): string {
		$text   = '' !== trim( $summary ) ? trim( $summary ) : trim( $lead );
		$notice = Tier::basis_notice( $basis );
		return trim( ( '' !== $notice ? $notice . '. ' : '' ) . $text );
	}

	/**
	 * Opening of the first report with a text: the first sentences up to 240 characters.
	 *
	 * @param array<int,array<string,mixed>> $rows Reports, oldest first.
	 */
	public static function lead( array $rows ): string {
		foreach ( $rows as $row ) {
			$units = \Factchecker\Grouping\Text::sentence_units( (string) ( $row['text'] ?? '' ), (string) ( $row['language'] ?? 'de' ) );
			$lead  = '';
			foreach ( array_slice( $units, 0, 3 ) as $sentence ) {
				if ( '' !== $lead && mb_strlen( $lead . ' ' . $sentence ) > 240 ) {
					break;
				}
				$lead .= ( '' !== $lead ? ' ' : '' ) . trim( $sentence );
			}
			if ( '' !== $lead ) {
				return mb_substr( $lead, 0, 300 );
			}
		}
		return '';
	}

	/**
	 * Post title: the headline without breaking markers such as "Eilmeldung:"
	 * or "+++", which the category and the banner show instead. Never cut off:
	 * the model is asked for a short title, a source headline stays whole, and
	 * the cards limit what they show with CSS.
	 *
	 * @param string $headline Headline.
	 */
	public static function title( string $headline ): string {
		return self::clean_title( $headline );
	}

	/**
	 * Target length of the short title in characters (setting "Title length",
	 * 40 to 160, default 90). It is told to the model; nothing is cut by it.
	 */
	public static function title_max(): int {
		return min( 160, max( 40, (int) get_option( self::TITLE_MAX_OPTION, 90 ) ) );
	}

	/**
	 * Post title without breaking markers.
	 *
	 * @param string $headline Headline.
	 */
	private static function clean_title( string $headline ): string {
		$title = trim( preg_replace( '/^\s*(\+{3}\s*)?(eilmeldung|breaking( news)?|eil)\s*[:+\-–—|]+\s*|^\s*\+{3}\s*|\s*\+{3}\s*$/iu', '', wp_strip_all_tags( $headline ) ) );
		return '' !== $title ? $title : wp_strip_all_tags( $headline );
	}

	/**
	 * Adds the category "Eilmeldung" until a time.
	 *
	 * @param int $post_id Post id.
	 * @param int $until   Unix time when the mark ends.
	 */
	public static function mark_breaking( int $post_id, int $until ): void {
		wp_set_post_categories( $post_id, array( Categories::breaking() ), true );
		update_post_meta( $post_id, '_fc_breaking_until', $until );
	}

	/**
	 * Removes the category "Eilmeldung" from posts whose mark has ended.
	 *
	 * @param int $now Current time.
	 * @return int Number of posts.
	 */
	public static function expire_breaking( int $now ): int {
		$term = Categories::breaking( false );
		if ( ! $term ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'cat'            => $term,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- few posts in one category.
					array(
						'key'     => '_fc_breaking_until',
						'value'   => $now,
						'compare' => '<=',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			wp_remove_object_terms( (int) $id, $term, 'category' );
			if ( ! wp_get_post_categories( (int) $id ) ) {
				wp_set_post_categories( (int) $id, array( Categories::category( Categories::fallback() ) ) );
			}
			delete_post_meta( (int) $id, '_fc_breaking_until' );
		}
		return count( $ids );
	}

	/**
	 * End of the breaking-news mark of an event (0 if it never was one).
	 *
	 * @param object $event Event row.
	 */
	public static function breaking_until( object $event ): int {
		$at = (int) ( $event->breaking_at ?? 0 );
		return $at ? $at + \Factchecker\Breaking\Detector::display_seconds() : 0;
	}

	/**
	 * Author of new posts: the configured user or the first administrator.
	 */
	private static function author(): int {
		$author = (int) get_option( self::AUTHOR_OPTION, 0 );
		if ( $author && get_userdata( $author ) ) {
			return $author;
		}
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		return (int) ( $admins[0] ?? 1 );
	}
}
