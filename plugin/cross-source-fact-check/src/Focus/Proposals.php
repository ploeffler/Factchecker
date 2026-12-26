<?php
/**
 * AI proposals for new focus topics: one call per click, clusters of the last
 * 14 days, at most five suggestions with country, reason and keyword rules.
 * A proposal is only a suggestion; nothing is created before an editor
 * confirms it.
 *
 * @package Factchecker
 */

namespace Factchecker\Focus;

use Factchecker\AI\Base;
use Factchecker\AI\Provider;
use Factchecker\AI\Registry;
use Factchecker\Data\Store;
use Factchecker\Keywords\Tags;
use Factchecker\Publish\Categories;

defined( 'ABSPATH' ) || exit;

/**
 * Suggestion list, cache and creation of proposed focus topics.
 */
final class Proposals {

	public const OPTION          = 'factchecker_focus_proposals';
	public const REJECTED_OPTION = 'factchecker_focus_proposals_rejected';
	public const ACTION          = 'factchecker_focus_proposals';
	public const SHOW_ARG        = 'fc_focus_proposals';
	public const DAYS            = 14;
	public const MIN_REPORTS     = 3;
	public const MAX_CLUSTERS    = 20;
	public const MAX_PROPOSALS   = 5;
	public const MAX_RULES       = 8;
	public const MAX_EXAMPLES    = 3;
	private const CACHE          = 'factchecker_focus_proposals_cache_';
	private const STATE          = 'factchecker_focus_proposals_state_';
	private const MAX_POSTS      = 400;
	private const MAX_REJECTED   = 200;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'action' ) );
	}

	/**
	 * Whether the feature is switched on (default: off).
	 */
	public static function enabled(): bool {
		return (bool) get_option( self::OPTION, false );
	}

	/**
	 * Instruction for the model. Names and reasons follow the target language.
	 *
	 * @param string $language English name of the target language, e.g. "German".
	 */
	public static function system( string $language = '' ): string {
		$target = '' !== $language ? ' Write the names and reasons in ' . $language . '.' : '';
		return 'You are a news editor. From clusters of recent events you propose new focus topics, large subjects such as a conflict, an election or a long-running strike. '
			. 'Each proposal belongs to exactly one of the given countries. Use only the clusters you are given and invent nothing. '
			. 'Give a short name (at most 80 characters), one or two neutral sentences as the reason, and two to eight keyword rules, one keyword or short phrase per rule, '
			. 'as they appear in the cluster titles and keywords. The rules must help assign future reports to the topic. '
			. 'Never propose a topic that already exists as a focus topic or was rejected before. '
			. 'Propose at most five topics; fewer is better than a weak topic.' . $target . ' Answer only as JSON following the schema.';
	}

	/**
	 * Recent event clusters, newest and largest first, with one country each.
	 *
	 * @return array<int,array{id:int,event_id:int,time:int,article_count:int,title:string,summary:string,keywords:string[],country:string}>
	 */
	public static function clusters(): array {
		$now  = time();
		$ids  = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'posts_per_page'         => self::MAX_POSTS,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'meta_key'               => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- event posts only.
				'date_query'             => array(
					array(
						'after'  => gmdate( 'Y-m-d H:i:s', $now - self::DAYS * DAY_IN_SECONDS ),
						'column' => 'post_date_gmt',
					),
				),
			)
		);
		$rows = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$id       = (int) $id;
			$event_id = (int) get_post_meta( $id, '_fc_event_id', true );
			$event    = $event_id > 0 ? Store::event( $event_id ) : null;
			if ( ! $event ) {
				continue;
			}
			$countries = wp_get_post_terms( $id, Categories::REGION_TAX, array( 'fields' => 'names' ) );
			$countries = is_array( $countries ) ? array_values( array_filter( array_map( 'strval', $countries ) ) ) : array();
			usort( $countries, 'strcasecmp' );
			$tags    = wp_get_post_tags( $id, array( 'fields' => 'names' ) );
			$summary = (string) get_post_meta( $id, '_fc_summary', true );
			if ( '' === trim( $summary ) ) {
				$post    = get_post( $id );
				$summary = $post ? (string) $post->post_excerpt : '';
			}
			if ( '' === trim( $summary ) ) {
				$summary = (string) ( $event->summary ?? '' );
			}
			$title = get_the_title( $id );
			if ( '' === trim( $title ) ) {
				$title = (string) ( $event->headline ?? '' );
			}
			$rows[] = array(
				'id'            => $id,
				'event_id'      => $event_id,
				'time'          => (int) get_post_time( 'U', true, $id ) ?: (int) ( $event->last_at ?? 0 ),
				'article_count' => (int) ( $event->article_count ?? 0 ),
				'title'         => $title,
				'summary'       => mb_substr( trim( wp_strip_all_tags( $summary ) ), 0, 300 ),
				'keywords'      => is_array( $tags ) ? array_map( 'strval', $tags ) : array(),
				'country'       => $countries[0] ?? '',
			);
		}
		return self::select( $rows, $now - self::DAYS * DAY_IN_SECONDS, $now );
	}

	/**
	 * Local selection of clusters, without AI or network: at least three reports,
	 * one country, at most 20 candidates, largest and newest first.
	 *
	 * @param array<int,array<string,mixed>> $rows Event posts.
	 * @param int                            $from Start (Unix time, 0 = open).
	 * @param int                            $to   End (Unix time, 0 = open).
	 * @return array<int,array<string,mixed>>
	 */
	public static function select( array $rows, int $from = 0, int $to = 0 ): array {
		$found = array();
		foreach ( $rows as $row ) {
			$time = (int) ( $row['time'] ?? 0 );
			if ( ( $from > 0 && $time < $from ) || ( $to > 0 && $time > $to ) ) {
				continue;
			}
			if ( (int) ( $row['article_count'] ?? 0 ) < self::MIN_REPORTS ) {
				continue;
			}
			if ( '' === trim( (string) ( $row['country'] ?? '' ) ) || '' === trim( (string) ( $row['title'] ?? '' ) ) ) {
				continue;
			}
			$key = (int) ( $row['event_id'] ?? 0 ) > 0 ? 'e' . (int) $row['event_id'] : 'p' . (int) ( $row['id'] ?? 0 );
			if ( isset( $found[ $key ] ) && ! self::newer( $row, $found[ $key ] ) ) {
				continue;
			}
			$found[ $key ] = $row;
		}
		$out = array_values( $found );
		usort(
			$out,
			static fn( array $a, array $b ): int => ( (int) ( $b['article_count'] ?? 0 ) <=> (int) ( $a['article_count'] ?? 0 ) )
				?: ( (int) ( $b['time'] ?? 0 ) <=> (int) ( $a['time'] ?? 0 ) )
				?: ( (int) ( $b['id'] ?? 0 ) <=> (int) ( $a['id'] ?? 0 ) )
		);
		return array_slice( $out, 0, self::MAX_CLUSTERS );
	}

	/**
	 * Whether one row wins over another for the same event.
	 *
	 * @param array<string,mixed> $row      New row.
	 * @param array<string,mixed> $previous Kept row.
	 */
	private static function newer( array $row, array $previous ): bool {
		return array( (int) ( $row['time'] ?? 0 ), (int) ( $row['article_count'] ?? 0 ), (int) ( $row['id'] ?? 0 ) )
			> array( (int) ( $previous['time'] ?? 0 ), (int) ( $previous['article_count'] ?? 0 ), (int) ( $previous['id'] ?? 0 ) );
	}

	/**
	 * Countries of the candidates, in cluster order, without duplicates.
	 *
	 * @param array<int,array<string,mixed>> $clusters Candidates.
	 * @return string[]
	 */
	public static function countries( array $clusters ): array {
		$out = array();
		foreach ( $clusters as $cluster ) {
			$country = trim( (string) ( $cluster['country'] ?? '' ) );
			$key     = Tags::key( $country );
			if ( '' !== $key && ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $country;
			}
		}
		return array_values( $out );
	}

	/**
	 * The question with titles, short summaries and keywords; never full texts.
	 *
	 * @param array<int,array<string,mixed>> $clusters Candidates.
	 * @param string[]                       $existing Names of existing focus topics.
	 * @param string[]                       $rejected Names rejected before.
	 */
	public static function prompt( array $clusters, array $existing = array(), array $rejected = array() ): string {
		$countries = self::countries( $clusters );
		$lines     = array( 'Countries: ' . implode( ', ', $countries ) . '.' );
		$lines[]   = '';
		$lines[]   = 'Clusters of the last ' . self::DAYS . ' days:';
		foreach ( array_values( $clusters ) as $index => $cluster ) {
			$keywords = array_slice( array_values( array_filter( array_map( 'strval', (array) ( $cluster['keywords'] ?? array() ) ) ) ), 0, 12 );
			$lines[]  = ( $index + 1 ) . '. Country: ' . trim( (string) ( $cluster['country'] ?? '' ) );
			$lines[]  = '   Event: ' . trim( (string) ( $cluster['title'] ?? '' ) );
			if ( '' !== trim( (string) ( $cluster['summary'] ?? '' ) ) ) {
				$lines[] = '   Summary: ' . trim( (string) $cluster['summary'] );
			}
			if ( $keywords ) {
				$lines[] = '   Keywords: ' . implode( ', ', $keywords );
			}
		}
		if ( $existing ) {
			$lines[] = '';
			$lines[] = 'Existing focus topics (never propose these again): ' . implode( '; ', $existing ) . '.';
		}
		if ( $rejected ) {
			$lines[] = 'Rejected before (never propose these again): ' . implode( '; ', $rejected ) . '.';
		}
		return implode( "\n", $lines );
	}

	/**
	 * JSON schema of the answer. The provider's structured output accepts no
	 * length limits such as maxItems or minItems, so the limits (five proposals,
	 * eight rules) are named in the prompt and enforced in parse() instead.
	 *
	 * @param array<int,array<string,mixed>> $clusters Candidates.
	 * @return array<string,mixed>
	 */
	public static function schema( array $clusters ): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'proposals' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'country' => array(
								'type' => 'string',
								'enum' => self::countries( $clusters ),
							),
							'name'    => array( 'type' => 'string' ),
							'reason'  => array( 'type' => 'string' ),
							'rules'   => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
						),
						'required'             => array( 'country', 'name', 'reason', 'rules' ),
						'additionalProperties' => false,
					),
				),
			),
			'required'             => array( 'proposals' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Cleans the answer: one given country per proposal, no existing or rejected
	 * names, no duplicates, at most five proposals.
	 *
	 * @param array<mixed>                   $answer   Decoded JSON.
	 * @param array<int,array<string,mixed>> $clusters Candidates.
	 * @param string[]                       $existing Names of existing focus topics.
	 * @param string[]                       $rejected Names rejected before.
	 * @return array<int,array{country:string,name:string,reason:string,rules:string[],examples:array<int,array{id:int,title:string}>}>
	 */
	public static function parse( array $answer, array $clusters, array $existing = array(), array $rejected = array() ): array {
		$countries = array();
		foreach ( self::countries( $clusters ) as $country ) {
			$countries[ Tags::key( $country ) ] = $country;
		}
		$blocked = array();
		foreach ( array_merge( $existing, $rejected ) as $name ) {
			$key = Tags::key( (string) $name );
			if ( '' !== $key ) {
				$blocked[ $key ] = true;
			}
		}
		$list = isset( $answer['proposals'] ) && is_array( $answer['proposals'] ) ? $answer['proposals'] : ( array_is_list( $answer ) ? $answer : array() );
		$out  = array();
		$seen = array();
		foreach ( $list as $item ) {
			if ( ! is_array( $item ) || count( $out ) >= self::MAX_PROPOSALS ) {
				continue;
			}
			$country = $countries[ Tags::key( self::text( $item, array( 'country', 'land', 'staat' ) ) ) ] ?? '';
			if ( '' === $country ) {
				continue;
			}
			$name = self::trim_text( self::text( $item, array( 'name', 'title', 'topic', 'thema' ) ), 90 );
			$key  = Tags::key( $name );
			if ( '' === $key || isset( $blocked[ $key ] ) || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'country'  => $country,
				'name'     => $name,
				'reason'   => self::trim_text( self::text( $item, array( 'reason', 'begruendung', 'rationale' ) ), 600 ),
				'rules'    => self::rules( $item, $clusters, $country ),
				'examples' => self::examples( $clusters, $country ),
			);
		}
		return $out;
	}

	/**
	 * One text field of an answer item.
	 *
	 * @param array<mixed> $item Answer item.
	 * @param string[]     $keys Possible field names.
	 */
	private static function text( array $item, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $item[ $key ] ) && is_scalar( $item[ $key ] ) ) {
				return (string) $item[ $key ];
			}
		}
		return '';
	}

	/**
	 * Plain text of a length limit.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Characters.
	 */
	private static function trim_text( string $text, int $limit ): string {
		return mb_substr( trim( wp_strip_all_tags( $text ) ), 0, $limit );
	}

	/**
	 * Keyword rules of a proposal; keywords of its country are the fallback.
	 *
	 * @param array<mixed>                   $item    Answer item.
	 * @param array<int,array<string,mixed>> $clusters Candidates.
	 * @param string                         $country Country.
	 * @return string[]
	 */
	private static function rules( array $item, array $clusters, string $country ): array {
		$raw = $item['rules'] ?? $item['keywords'] ?? $item['stichwoerter'] ?? array();
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/\R|,/', $raw ) ?: array();
		}
		$rules = array();
		foreach ( (array) $raw as $line ) {
			$line = self::trim_text( (string) $line, 80 );
			$key  = Tags::key( $line );
			if ( '' !== $key && ! isset( $rules[ $key ] ) && count( $rules ) < self::MAX_RULES ) {
				$rules[ $key ] = $line;
			}
		}
		if ( $rules ) {
			return array_values( $rules );
		}
		foreach ( self::examples( $clusters, $country ) as $example ) {
			foreach ( (array) ( $example['keywords'] ?? array() ) as $keyword ) {
				$keyword = self::trim_text( (string) $keyword, 80 );
				$key     = Tags::key( $keyword );
				if ( '' !== $key && ! isset( $rules[ $key ] ) && count( $rules ) < self::MAX_RULES ) {
					$rules[ $key ] = $keyword;
				}
			}
		}
		return array_values( $rules );
	}

	/**
	 * Example clusters of a country with their post id and title.
	 *
	 * @param array<int,array<string,mixed>> $clusters Candidates.
	 * @param string                         $country Country.
	 * @return array<int,array{id:int,title:string,keywords:string[]}>
	 */
	private static function examples( array $clusters, string $country ): array {
		$key = Tags::key( $country );
		$out = array();
		foreach ( $clusters as $cluster ) {
			if ( Tags::key( (string) ( $cluster['country'] ?? '' ) ) !== $key || count( $out ) >= self::MAX_EXAMPLES ) {
				continue;
			}
			$out[] = array(
				'id'       => (int) ( $cluster['id'] ?? 0 ),
				'title'    => self::trim_text( (string) ( $cluster['title'] ?? '' ), 160 ),
				'keywords' => array_values( array_filter( array_map( 'strval', (array) ( $cluster['keywords'] ?? array() ) ) ) ),
			);
		}
		return $out;
	}

	/**
	 * Cache key of one identical request.
	 *
	 * @param array<int,array<string,mixed>> $clusters Candidates.
	 * @param string[]                       $existing Names of existing focus topics.
	 * @param string[]                       $rejected Names rejected before.
	 */
	public static function fingerprint( array $clusters, array $existing = array(), array $rejected = array() ): string {
		$rows = array();
		foreach ( $clusters as $cluster ) {
			$rows[] = (int) ( $cluster['event_id'] ?? 0 ) . ':' . Tags::key( (string) ( $cluster['title'] ?? '' ) ) . ':' . Tags::key( (string) ( $cluster['country'] ?? '' ) );
		}
		sort( $rows );
		$blocked = array();
		foreach ( array_merge( $existing, $rejected ) as $name ) {
			$blocked[] = Tags::key( (string) $name );
		}
		sort( $blocked );
		return md5( \Factchecker\Lang\Target::code() . '|' . (string) wp_json_encode( array( $rows, $blocked ) ) );
	}

	/**
	 * One AI call, cached for 24 hours. Nothing is created here.
	 *
	 * @param array<int,array<string,mixed>> $clusters Candidates.
	 * @param string[]                       $existing Names of existing focus topics.
	 * @param string[]                       $rejected Names rejected before.
	 * @param Provider                       $provider Model.
	 * @return array<int,array<string,mixed>>
	 */
	public static function generate( array $clusters, array $existing, array $rejected, Provider $provider ): array {
		if ( ! self::enabled() || ! $clusters ) {
			return array();
		}
		$key    = self::CACHE . self::fingerprint( $clusters, $existing, $rejected );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$answer = $provider->complete( self::system( \Factchecker\Lang\Target::name() ), self::prompt( $clusters, $existing, $rejected ), self::schema( $clusters ) );
		$result = self::parse( $answer, $clusters, $existing, $rejected );
		set_transient( $key, $result, DAY_IN_SECONDS );
		return $result;
	}

	/**
	 * Names of all focus topics, including the countries.
	 *
	 * @return string[]
	 */
	public static function existing_names(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => Focus::TAXONOMY,
				'hide_empty' => false,
			)
		);
		$out   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof \WP_Term && '' !== trim( (string) $term->name ) ) {
				$out[] = (string) $term->name;
			}
		}
		return $out;
	}

	/**
	 * Names rejected before.
	 *
	 * @return string[]
	 */
	public static function rejected_names(): array {
		return array_values( array_filter( array_map( 'strval', (array) get_option( self::REJECTED_OPTION, array() ) ) ) );
	}

	/**
	 * Remembers a rejected name, so it is not offered again.
	 *
	 * @param string $name Proposal name.
	 */
	public static function remember_rejected( string $name ): void {
		$name = self::trim_text( $name, 90 );
		$key  = Tags::key( $name );
		if ( '' === $key ) {
			return;
		}
		$list = array();
		foreach ( self::rejected_names() as $known ) {
			if ( Tags::key( $known ) !== $key ) {
				$list[] = $known;
			}
		}
		$list[] = $name;
		update_option( self::REJECTED_OPTION, array_slice( $list, -self::MAX_REJECTED ), false );
	}

	/**
	 * State of the last click of the current user.
	 *
	 * @return array{at?:int,proposals?:array<int,array<string,mixed>>,error?:string}
	 */
	public static function state(): array {
		$id    = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$state = get_transient( self::STATE . $id );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Stores the state of the last click of the current user.
	 *
	 * @param array<string,mixed> $state State.
	 */
	private static function save_state( array $state ): void {
		$id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		set_transient( self::STATE . $id, $state, DAY_IN_SECONDS );
	}

	/**
	 * Link of a button.
	 *
	 * @param string                $task generate|accept|reject.
	 * @param array<string,int>     $args Extra arguments.
	 */
	public static function url( string $task, array $args = array() ): string {
		return wp_nonce_url(
			add_query_arg(
				array_merge(
					array(
						'action' => self::ACTION,
						'do'     => $task,
					),
					$args
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * Whether the last result may be shown in this request. The settings page
	 * carries the marker only in the redirect after a click, so a plain load
	 * stays empty.
	 *
	 * @param array<string,mixed>|null $query Query to read; the current request by default.
	 */
	public static function requested( ?array $query = null ): bool {
		$query = null === $query ? $_GET : $query; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display marker.
		return isset( $query[ self::SHOW_ARG ] ) && '1' === (string) $query[ self::SHOW_ARG ];
	}

	/**
	 * Address of the tab that shows the last result. It also opens the queue of
	 * suggestions, because both lists belong to the click.
	 */
	public static function result_url(): string {
		return add_query_arg(
			array(
				self::SHOW_ARG    => '1',
				Suggest::SHOW_ARG => '1',
			),
			admin_url( 'admin.php?page=factchecker-settings&tab=focus#fc-focus-proposals' )
		);
	}

	/**
	 * Handles the buttons. Nothing runs unless the feature is switched on.
	 */
	public static function action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$task = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( (string) $_GET['do'] ) ) : '';
		if ( self::enabled() ) {
			$index = isset( $_GET['proposal'] ) ? (int) $_GET['proposal'] : -1;
			if ( 'generate' === $task ) {
				self::run();
			} elseif ( 'accept' === $task ) {
				self::accept( $index );
			} elseif ( 'reject' === $task ) {
				self::reject( $index );
			}
		}
		wp_safe_redirect( self::result_url() );
		exit;
	}

	/**
	 * One click: builds the clusters locally and asks the model once.
	 */
	private static function run(): void {
		$state = array(
			'at'        => time(),
			'proposals' => array(),
			'error'     => '',
		);
		try {
			$clusters = self::clusters();
			if ( ! $clusters ) {
				$state['error'] = __( 'No events of the last 14 days with at least three reports and a country were found.', 'cross-source-fact-check' );
			} else {
				$state['proposals'] = self::generate( $clusters, self::existing_names(), self::rejected_names(), Base::tiered( Registry::make(), 'routine' ) );
				if ( ! $state['proposals'] ) {
					$state['error'] = __( 'The AI proposed no new focus topic.', 'cross-source-fact-check' );
				}
			}
		} catch ( \Throwable $e ) {
			$state['error'] = $e->getMessage();
		}
		self::save_state( $state );
	}

	/**
	 * Creates one proposal after confirmation.
	 *
	 * @param int $index Position in the state.
	 */
	private static function accept( int $index ): void {
		$state    = self::state();
		$proposal = $state['proposals'][ $index ] ?? null;
		if ( ! is_array( $proposal ) || ! self::create( $proposal ) ) {
			if ( is_array( $proposal ) ) {
				$state['error'] = __( 'The focus topic could not be created.', 'cross-source-fact-check' );
				self::save_state( $state );
			}
			return;
		}
		unset( $state['proposals'][ $index ] );
		$state['proposals'] = array_values( (array) $state['proposals'] );
		self::save_state( $state );
	}

	/**
	 * Rejects one proposal and remembers the name.
	 *
	 * @param int $index Position in the state.
	 */
	private static function reject( int $index ): void {
		$state    = self::state();
		$proposal = $state['proposals'][ $index ] ?? null;
		if ( ! is_array( $proposal ) ) {
			return;
		}
		self::remember_rejected( (string) ( $proposal['name'] ?? '' ) );
		unset( $state['proposals'][ $index ] );
		$state['proposals'] = array_values( (array) $state['proposals'] );
		self::save_state( $state );
	}

	/**
	 * Creates a focus topic under its country with keyword rules. The country is
	 * created as a top-level focus topic when it does not exist yet.
	 *
	 * @param array<string,mixed> $proposal From parse().
	 * @return int Term id, 0 on failure.
	 */
	public static function create( array $proposal ): int {
		$name    = self::trim_text( (string) ( $proposal['name'] ?? '' ), 90 );
		$country = trim( (string) ( $proposal['country'] ?? '' ) );
		if ( '' === $name || '' === $country ) {
			return 0;
		}
		$parent = Focus::country_term( $country );
		if ( ! $parent instanceof \WP_Term ) {
			return 0;
		}
		$existing = get_term_by( 'name', $name, Focus::TAXONOMY );
		if ( $existing instanceof \WP_Term ) {
			return (int) $existing->term_id;
		}
		$created = wp_insert_term(
			$name,
			Focus::TAXONOMY,
			array(
				'description' => self::trim_text( (string) ( $proposal['reason'] ?? '' ), 600 ),
				'parent'      => (int) $parent->term_id,
			)
		);
		if ( is_wp_error( $created ) ) {
			return 0;
		}
		$term_id = (int) ( $created['term_id'] ?? 0 );
		if ( $term_id < 1 ) {
			return 0;
		}
		update_term_meta( $term_id, 'fc_rules', implode( "\n", array_map( 'strval', (array) ( $proposal['rules'] ?? array() ) ) ) );
		update_term_meta( $term_id, 'fc_status', 'running' );
		update_term_meta( $term_id, 'fc_auto', '0' );
		delete_transient( 'fc_focus_stats_' . $term_id );
		return $term_id;
	}

	/**
	 * Section on the settings tab Focus topics. No form of its own: the page
	 * has exactly one settings form, and these buttons are plain links.
	 */
	public static function render(): string {
		$out = '<div id="fc-focus-proposals"><h3>' . esc_html__( 'Propose new focus topics', 'cross-source-fact-check' ) . '</h3>';
		if ( ! self::enabled() ) {
			return $out . '<p class="description">' . esc_html__( 'The AI proposal is switched off. Switch it on above to use it.', 'cross-source-fact-check' ) . '</p></div>';
		}
		$out .= '<p class="description">' . esc_html__( 'One AI call per click. The AI proposes at most five new focus topics from the events of the last 14 days, each under one country, with a reason and keyword rules. Nothing is created, changed or assigned before you confirm it. The result is kept for 24 hours, so a second click does not cost again. Rejected and existing focus topics are not offered again.', 'cross-source-fact-check' ) . '</p>';
		$out .= '<p><a class="button" href="' . esc_url( self::url( 'generate' ) ) . '">' . esc_html__( 'Create proposal', 'cross-source-fact-check' ) . '</a></p>';
		if ( ! self::requested() ) {
			return $out . '</div>';
		}
		$state = self::state();
		if ( ! empty( $state['error'] ) ) {
			$out .= '<div class="notice notice-warning inline" role="status"><p>' . esc_html( (string) $state['error'] ) . '</p></div>';
		}
		$proposals = (array) ( $state['proposals'] ?? array() );
		if ( ! $proposals ) {
			if ( ! empty( $state['at'] ) && empty( $state['error'] ) ) {
				$out .= '<p>' . esc_html__( 'No new proposals.', 'cross-source-fact-check' ) . '</p>';
			}
			return $out . '</div>';
		}
		$out .= '<table class="widefat striped" style="max-width:60em"><thead><tr><th>' . esc_html__( 'Country', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Name and reason', 'cross-source-fact-check' ) . '</th><th>' . esc_html__( 'Examples', 'cross-source-fact-check' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $proposals as $index => $proposal ) {
			if ( ! is_array( $proposal ) ) {
				continue;
			}
			$out .= '<tr><td>' . esc_html( (string) ( $proposal['country'] ?? '' ) ) . '</td><td><strong>' . esc_html( (string) ( $proposal['name'] ?? '' ) ) . '</strong><p class="description">' . esc_html( (string) ( $proposal['reason'] ?? '' ) ) . '</p><p class="description">' . esc_html__( 'Keyword rules', 'cross-source-fact-check' ) . ': ' . esc_html( implode( ', ', array_map( 'strval', (array) ( $proposal['rules'] ?? array() ) ) ) ) . '</p></td><td>';
			foreach ( (array) ( $proposal['examples'] ?? array() ) as $example ) {
				$title = (string) ( $example['title'] ?? '' );
				$id    = (int) ( $example['id'] ?? 0 );
				$out  .= '<a href="' . esc_url( $id > 0 ? (string) get_permalink( $id ) : '' ) . '">' . esc_html( $title ) . '</a><br>';
			}
			$out .= '</td><td><a class="button button-primary" href="' . esc_url( self::url( 'accept', array( 'proposal' => (int) $index ) ) ) . '">' . esc_html__( 'Create', 'cross-source-fact-check' ) . '</a> <a class="button" href="' . esc_url( self::url( 'reject', array( 'proposal' => (int) $index ) ) ) . '">' . esc_html__( 'Reject', 'cross-source-fact-check' ) . '</a></td></tr>';
		}
		return $out . '</tbody></table></div>';
	}
}
