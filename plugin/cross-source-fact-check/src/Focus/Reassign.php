<?php
/**
 * AI assignment of existing posts to one focus topic, started by a button per
 * focus topic: period and upper limit, preview with candidates and estimated
 * cost, then a background run in small batches that can be cancelled and
 * resumed. Hits go into the confirmation queue of Suggest (or are assigned
 * where the focus topic is set to automatic). Nothing is removed and nothing
 * runs without a click: the run costs real money.
 *
 * @package Factchecker
 */

namespace Factchecker\Focus;

use Factchecker\AI\AiException;
use Factchecker\AI\Base;
use Factchecker\AI\Provider;
use Factchecker\AI\Registry;
use Factchecker\Connections\Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * Preview, batch run and screen of the AI assignment of existing posts.
 */
final class Reassign {

	public const ACTION        = 'factchecker_focus_ai';
	public const HOOK          = 'factchecker_focus_ai_batch';
	public const STATE         = 'factchecker_focus_ai_run';
	public const REJECTED_META = '_fc_focus_rejected';
	public const CHECKED_META  = '_fc_focus_checked';
	public const BATCH         = 10;
	public const TIME_BUDGET_S = 40;
	public const DEFAULT_LIMIT = 100;
	public const MAX_LIMIT     = 1000;
	public const POOL          = 3000;
	public const OUTPUT_TOKENS = 30;

	/**
	 * Empty forms of the controls on the settings page: id => action URL, printed by forms().
	 *
	 * @var array<string,string>
	 */
	private static array $forms = array();

	public const SYSTEM = 'You are a news editor. Decide whether a news report belongs to one large subject (a focus topic such as a conflict or an election). '
		. 'Answer yes only if the event is clearly part of that subject, not if it merely mentions it. When in doubt, no. '
		. 'Answer as a JSON object with the field "belongs": true for yes, false for no.';

	public const SCHEMA = array(
		'type'                 => 'object',
		'properties'           => array( 'belongs' => array( 'type' => 'boolean' ) ),
		'required'             => array( 'belongs' ),
		'additionalProperties' => false,
	);

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'action' ) );
		add_action( self::HOOK, array( self::class, 'step' ) );
	}

	/**
	 * Candidates: posts in the period that are not yet in the focus topic, not queued, not rejected and not checked before. Newest first, at most $limit.
	 *
	 * @param array<int,array{id:int,time:int,terms:string[],queued:string[],rejected:string[],checked:string[]}> $rows  Event posts.
	 * @param string                                                                                               $slug  Focus topic.
	 * @param int                                                                                                  $from  Start (Unix time, 0 = open).
	 * @param int                                                                                                  $to    End (Unix time, 0 = open).
	 * @param int                                                                                                  $limit Upper limit.
	 * @return array{ids:int[],total:int}
	 */
	public static function pick( array $rows, string $slug, int $from, int $to, int $limit ): array {
		$found = array();
		foreach ( $rows as $row ) {
			if ( ( $from > 0 && $row['time'] < $from ) || ( $to > 0 && $row['time'] > $to ) ) {
				continue;
			}
			if ( in_array( $slug, $row['terms'], true ) || in_array( $slug, $row['queued'], true ) || in_array( $slug, $row['rejected'], true ) || in_array( $slug, $row['checked'], true ) ) {
				continue;
			}
			$found[] = $row;
		}
		usort( $found, static fn( array $a, array $b ): int => $b['time'] <=> $a['time'] ?: $b['id'] <=> $a['id'] );
		return array(
			'ids'   => array_map( static fn( array $r ): int => $r['id'], array_slice( $found, 0, max( 0, $limit ) ) ),
			'total' => count( $found ),
		);
	}

	/**
	 * The question for one post.
	 *
	 * @param string              $name        Name of the focus topic.
	 * @param string              $description Description of the focus topic.
	 * @param array<string,mixed> $post        Keys title, summary, keywords (string[]).
	 */
	public static function prompt( string $name, string $description, array $post ): string {
		$text = 'Focus topic: ' . $name . ( '' !== trim( $description ) ? "\nAbout the focus topic: " . mb_substr( trim( $description ), 0, 300 ) : '' )
			. "\n\nReport: " . trim( (string) ( $post['title'] ?? '' ) );
		if ( '' !== trim( (string) ( $post['summary'] ?? '' ) ) ) {
			$text .= "\nSummary: " . mb_substr( trim( (string) $post['summary'] ), 0, 500 );
		}
		$keywords = array_filter( array_map( 'strval', (array) ( $post['keywords'] ?? array() ) ) );
		if ( $keywords ) {
			$text .= "\nKeywords: " . implode( ', ', array_slice( $keywords, 0, 12 ) );
		}
		return $text . "\n\nDoes this report belong to the focus topic?";
	}

	/**
	 * Verdict of an answer; null without a usable yes/no.
	 *
	 * @param array<mixed> $answer Decoded JSON.
	 */
	public static function parse( array $answer ): ?bool {
		$value = $answer['belongs'] ?? $answer['gehoert_dazu'] ?? null;
		if ( is_string( $value ) ) {
			$value = array(
				'ja'    => true,
				'yes'   => true,
				'true'  => true,
				'nein'  => false,
				'no'    => false,
				'false' => false,
			)[ strtolower( trim( $value ) ) ] ?? null;
		}
		return is_bool( $value ) ? $value : null;
	}

	/**
	 * Estimated use and cost of a run.
	 *
	 * @param string $model   Model name ('' = unknown).
	 * @param int[]  $lengths Characters of the prompt of each post (without the fixed instruction).
	 * @return array{posts:int,input:int,output:int,usd:float|null}
	 */
	public static function estimate( string $model, array $lengths ): array {
		$fixed  = (int) ceil( strlen( self::SYSTEM ) / 3 );
		$input  = 0;
		$output = 0;
		foreach ( $lengths as $chars ) {
			$input  += $fixed + (int) ceil( max( 0, (int) $chars ) / 3 );
			$output += self::OUTPUT_TOKENS;
		}
		return array(
			'posts'  => count( $lengths ),
			'input'  => $input,
			'output' => $output,
			'usd'    => '' !== $model ? Pricing::cost( $model, $input, $output ) : null,
		);
	}

	/**
	 * One question to the model; null without a usable verdict.
	 *
	 * @param Provider            $provider    Language model.
	 * @param string              $name        Focus topic name.
	 * @param string              $description Focus topic description.
	 * @param array<string,mixed> $post        Post data for prompt().
	 * @throws AiException When the model cannot be reached.
	 */
	public static function ask( Provider $provider, string $name, string $description, array $post ): ?bool {
		return self::parse( $provider->complete( self::SYSTEM, self::prompt( $name, $description, $post ), self::SCHEMA ) );
	}

	/**
	 * Adds a slug to a list meta of a post.
	 *
	 * @param int    $post_id Post.
	 * @param string $meta    Meta key.
	 * @param string $slug    Focus topic slug.
	 */
	public static function remember( int $post_id, string $meta, string $slug ): void {
		$list   = array_values( array_filter( array_map( 'strval', (array) get_post_meta( $post_id, $meta, true ) ) ) );
		$list[] = $slug;
		update_post_meta( $post_id, $meta, array_values( array_unique( $list ) ) );
	}

	/**
	 * Data of the event posts in the period as input of pick().
	 *
	 * @param int $from Start.
	 * @param int $to   End.
	 * @return array<int,array{id:int,time:int,terms:string[],queued:string[],rejected:string[],checked:string[]}>
	 */
	private static function rows( int $from, int $to ): array {
		$args = array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => self::POOL,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'meta_key'       => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- run on request.
		);
		if ( $from > 0 || $to > 0 ) {
			$range = array( 'column' => 'post_date_gmt' );
			if ( $from > 0 ) {
				$range['after'] = gmdate( 'Y-m-d H:i:s', $from - 1 );
			}
			if ( $to > 0 ) {
				$range['before'] = gmdate( 'Y-m-d H:i:s', $to + 1 );
			}
			$args['date_query'] = array( $range );
		}
		$rows = array();
		foreach ( get_posts( $args ) as $id ) {
			$id     = (int) $id;
			$terms  = wp_get_object_terms( $id, Focus::TAXONOMY, array( 'fields' => 'slugs' ) );
			$rows[] = array(
				'id'       => $id,
				'time'     => (int) get_post_time( 'U', true, $id ),
				'terms'    => is_array( $terms ) ? array_map( 'strval', $terms ) : array(),
				'queued'   => array_map( 'strval', (array) get_post_meta( $id, Suggest::META, true ) ),
				'rejected' => array_map( 'strval', (array) get_post_meta( $id, self::REJECTED_META, true ) ),
				'checked'  => array_map( 'strval', (array) get_post_meta( $id, self::CHECKED_META, true ) ),
			);
		}
		return $rows;
	}

	/**
	 * What the model is shown of a post.
	 *
	 * @param int $post_id Post.
	 * @return array{title:string,summary:string,keywords:string[]}
	 */
	private static function post_data( int $post_id ): array {
		$post    = get_post( $post_id );
		$summary = $post ? trim( (string) $post->post_excerpt ) : '';
		if ( '' === $summary && $post ) {
			$summary = mb_substr( trim( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ) ), 0, 500 );
		}
		$tags = wp_get_post_tags( $post_id, array( 'fields' => 'names' ) );
		return array(
			'title'    => get_the_title( $post_id ),
			'summary'  => $summary,
			'keywords' => is_array( $tags ) ? array_map( 'strval', $tags ) : array(),
		);
	}

	/**
	 * The language model for the routine tier.
	 *
	 * @throws AiException When no connection is usable.
	 */
	private static function provider(): Provider {
		return Base::tiered( Registry::make(), 'routine' );
	}

	/**
	 * Preview: candidates and estimated cost. Nothing is asked.
	 *
	 * @param \WP_Term $term  Focus topic.
	 * @param int      $from  Start.
	 * @param int      $to    End.
	 * @param int      $limit Upper limit.
	 * @return array<string,mixed>
	 */
	public static function preview( \WP_Term $term, int $from, int $to, int $limit ): array {
		$picked  = self::pick( self::rows( $from, $to ), $term->slug, $from, $to, $limit );
		$lengths = array();
		foreach ( $picked['ids'] as $id ) {
			$lengths[] = strlen( self::prompt( $term->name, $term->description, self::post_data( $id ) ) );
		}
		$model = '';
		try {
			$provider = self::provider();
			$model    = $provider instanceof Base ? $provider->model() : '';
		} catch ( \Throwable $e ) {
			$model = '';
		}
		return array(
			'slug'     => $term->slug,
			'from'     => $from,
			'to'       => $to,
			'limit'    => $limit,
			'total'    => $picked['total'],
			'model'    => $model,
			'estimate' => self::estimate( $model, $lengths ),
		);
	}

	/**
	 * Current run state.
	 *
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		return (array) get_option( self::STATE, array() );
	}

	/**
	 * Starts a run with the candidates found now.
	 *
	 * @param \WP_Term $term  Focus topic.
	 * @param int      $from  Start.
	 * @param int      $to    End.
	 * @param int      $limit Upper limit.
	 * @return bool False when a run is active or nothing is left to check.
	 */
	public static function start( \WP_Term $term, int $from, int $to, int $limit ): bool {
		$state = self::state();
		if ( in_array( $state['status'] ?? '', array( 'running', 'paused' ), true ) ) {
			return false;
		}
		$picked = self::pick( self::rows( $from, $to ), $term->slug, $from, $to, $limit );
		if ( ! $picked['ids'] ) {
			return false;
		}
		update_option(
			self::STATE,
			array(
				'status'  => 'running',
				'slug'    => $term->slug,
				'queue'   => $picked['ids'],
				'total'   => count( $picked['ids'] ),
				'done'    => 0,
				'hits'    => 0,
				'error'   => '',
				'started' => time(),
			),
			false
		);
		self::schedule( 5 );
		return true;
	}

	/**
	 * Plans the next batch.
	 *
	 * @param int $delay Seconds.
	 */
	private static function schedule( int $delay ): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK );
		}
	}

	/**
	 * Cancels a run; the rest of the queue stays and can be resumed.
	 */
	public static function cancel(): void {
		$state = self::state();
		if ( in_array( $state['status'] ?? '', array( 'running', 'paused' ), true ) ) {
			$state['status'] = 'cancelled';
			update_option( self::STATE, $state, false );
		}
	}

	/**
	 * Resumes a cancelled or paused run.
	 */
	public static function resume(): void {
		$state = self::state();
		if ( in_array( $state['status'] ?? '', array( 'cancelled', 'paused' ), true ) && ! empty( $state['queue'] ) ) {
			$state['status'] = 'running';
			$state['error']  = '';
			update_option( self::STATE, $state, false );
			self::schedule( 5 );
		}
	}

	/**
	 * Treats one batch of the queue. Pauses at the first unreachable model.
	 *
	 * @param Provider|null $provider Model (tests); null uses the connection.
	 * @param callable|null $clock    Returns seconds (tests).
	 * @return int Posts checked.
	 */
	public static function step( ?Provider $provider = null, ?callable $clock = null ): int {
		$state = self::state();
		if ( 'running' !== ( $state['status'] ?? '' ) ) {
			return 0;
		}
		$term = get_term_by( 'slug', (string) $state['slug'], Focus::TAXONOMY );
		if ( ! $term instanceof \WP_Term ) {
			$state['status'] = 'paused';
			$state['error']  = __( 'The focus topic no longer exists.', 'cross-source-fact-check' );
			update_option( self::STATE, $state, false );
			return 0;
		}
		try {
			$provider = $provider ?? self::provider();
		} catch ( AiException $e ) {
			$state['status'] = 'paused';
			$state['error']  = $e->getMessage();
			update_option( self::STATE, $state, false );
			return 0;
		}
		$clock   = $clock ?? static fn(): float => microtime( true );
		$start   = $clock();
		$checked = 0;
		$queue   = array_map( 'intval', (array) $state['queue'] );
		while ( $queue && $checked < self::BATCH && $clock() - $start <= self::TIME_BUDGET_S ) {
			$id = $queue[0];
			if ( has_term( $term->term_id, Focus::TAXONOMY, $id ) ) {
				array_shift( $queue ); // Assigned by hand in the meantime.
				continue;
			}
			try {
				$verdict = self::ask( $provider, $term->name, (string) $term->description, self::post_data( $id ) );
			} catch ( AiException $e ) {
				$state['status'] = 'paused';
				$state['error']  = $e->getMessage();
				break;
			}
			array_shift( $queue );
			++$checked;
			if ( null === $verdict ) {
				continue; // No usable answer: asked again by a later run.
			}
			self::remember( $id, self::CHECKED_META, $term->slug );
			if ( $verdict ) {
				Suggest::handle( $id, array( $term->slug ) );
				++$state['hits'];
			}
		}
		$state['queue'] = $queue;
		$state['done']  = (int) $state['total'] - count( $queue );
		if ( ! $queue && 'running' === $state['status'] ) {
			$state['status'] = 'done';
		}
		update_option( self::STATE, $state, false );
		if ( 'running' === $state['status'] ) {
			self::schedule( 20 );
		}
		return $checked;
	}

	/**
	 * Handles the buttons of the screen.
	 */
	public static function action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$do        = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$slug      = isset( $_POST['slug'] ) ? sanitize_title( wp_unslash( (string) $_POST['slug'] ) ) : '';
		$term      = '' !== $slug ? get_term_by( 'slug', $slug, Focus::TAXONOMY ) : false;
		$from_date = isset( $_POST['from'] ) ? preg_replace( '/[^0-9-]/', '', sanitize_text_field( wp_unslash( (string) $_POST['from'] ) ) ) : '';
		$to_date   = isset( $_POST['to'] ) ? preg_replace( '/[^0-9-]/', '', sanitize_text_field( wp_unslash( (string) $_POST['to'] ) ) ) : '';
		$from      = Focus::time_of( (string) $from_date, false );
		$to        = Focus::time_of( (string) $to_date, true );
		$limit     = max( 1, min( self::MAX_LIMIT, isset( $_POST['limit'] ) ? (int) $_POST['limit'] : self::DEFAULT_LIMIT ) );
		$key       = self::ACTION . '_' . get_current_user_id();
		if ( 'cancel' === $do ) {
			self::cancel();
		} elseif ( 'resume' === $do ) {
			self::resume();
		} elseif ( 'clear' === $do ) {
			delete_option( self::STATE );
		} elseif ( $term instanceof \WP_Term && 'preview' === $do ) {
			set_transient(
				$key,
				self::preview( $term, $from, $to, $limit ) + array(
					'from_date' => $from_date,
					'to_date'   => $to_date,
				),
				HOUR_IN_SECONDS
			);
		} elseif ( $term instanceof \WP_Term && 'start' === $do ) {
			delete_transient( $key );
			self::start( $term, $from, $to, $limit );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=factchecker-settings&tab=focus#fc-focus-ai' ) );
		exit;
	}

	/**
	 * Form with the nonce and the fields of one focus topic.
	 *
	 * @param string               $task   preview|start|cancel|resume|clear.
	 * @param string               $label  Button text.
	 * @param string               $css    Button class.
	 * @param array<string,string> $fields Hidden fields.
	 */
	private static function button( string $task, string $label, string $css, array $fields = array() ): string {
		$controls = wp_nonce_field( self::ACTION, '_wpnonce', true, false ) . '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="' . esc_attr( $task ) . '">';
		foreach ( $fields as $name => $value ) {
			$controls .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		$id = 'fc-reassign-b' . count( self::$forms );
		return self::attached( $id, $controls ) . '<button type="submit" form="' . esc_attr( $id ) . '" class="button ' . esc_attr( $css ) . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Points the controls to their own form, printed by forms() after the settings form. A form written inside
	 * the settings form is dropped by the browser, and its end tag closes the settings form early: the save then
	 * posts the wrong action and the browser lands on options.php.
	 *
	 * @param string $id     Form id, unique on the page.
	 * @param string $markup Controls; each input, select, textarea and button gets the form attribute.
	 */
	private static function attached( string $id, string $markup ): string {
		self::$forms[ $id ] = admin_url( 'admin-post.php' );
		return (string) preg_replace( '/<(input|select|textarea|button)\b/i', '<$1 form="' . esc_attr( $id ) . '"', $markup );
	}

	/**
	 * The empty forms of the controls. SettingsPage prints them after the settings form, after render().
	 */
	public static function forms(): string {
		$out = '';
		foreach ( self::$forms as $id => $action ) {
			$out .= '<form method="post" id="' . esc_attr( $id ) . '" action="' . esc_url( $action ) . '"></form>';
		}
		return $out;
	}

	/**
	 * Markup of the section: run in progress, preview and one table with a row per focus topic.
	 * The row holds the name, the status, the number of posts and the controls of the AI check,
	 * so that the settings tab needs no second table. Returns '' without focus topics.
	 */
	public static function render(): string {
		self::$forms = array();
		$terms       = get_terms(
			array(
				'taxonomy'   => Focus::TAXONOMY,
				'hide_empty' => false,
			)
		);
		if ( ! is_array( $terms ) || ! $terms ) {
			return '';
		}
		$out  = '<div id="fc-focus-ai"><h3>' . esc_html__( 'Check existing posts with AI', 'cross-source-fact-check' ) . '</h3>';
		$out .= '<p class="description">' . esc_html__( 'Asks the AI for each existing post of the period whether it belongs to the focus topic. This costs money, so it only runs after you confirm the preview. Hits wait for your confirmation under "Suggestions of the AI" (or are assigned at once if the focus topic is set to assign automatically). Nothing is removed. Posts already assigned, queued, rejected or checked are skipped.', 'cross-source-fact-check' ) . '</p>';
		$out .= self::run_box();
		$out .= self::preview_box();
		$out .= '<table class="widefat striped"><thead><tr>'
			. '<th style="width:22%">' . esc_html__( 'Focus topic', 'cross-source-fact-check' ) . '</th>'
			. '<th style="width:9%">' . esc_html__( 'Status', 'cross-source-fact-check' ) . '</th>'
			. '<th style="width:7%">' . esc_html__( 'Posts', 'cross-source-fact-check' ) . '</th>'
			. '<th style="width:14%">' . esc_html__( 'From', 'cross-source-fact-check' ) . '</th>'
			. '<th style="width:14%">' . esc_html__( 'To', 'cross-source-fact-check' ) . '</th>'
			. '<th style="width:9%">' . esc_html__( 'Upper limit', 'cross-source-fact-check' ) . '</th>'
			. '<th></th>'
			. '</tr></thead><tbody>';
		foreach ( $terms as $term ) {
			$status = (string) get_term_meta( $term->term_id, 'fc_status', true );
			$from   = substr( (string) get_term_meta( $term->term_id, 'fc_from', true ), 0, 10 );
			$to     = substr( (string) get_term_meta( $term->term_id, 'fc_to', true ), 0, 10 );
			$id     = 'fc-ai-' . (int) $term->term_id;
			$out   .= '<tr>'
				. '<td><a href="' . esc_url( get_edit_term_link( $term, Focus::TAXONOMY ) ?: '' ) . '">' . esc_html( $term->name ) . '</a></td>'
				. '<td>' . esc_html( 'closed' === $status ? __( 'closed', 'cross-source-fact-check' ) : __( 'running', 'cross-source-fact-check' ) ) . '</td>'
				. '<td>' . (int) $term->count . '</td>'
				. '<td><label for="' . esc_attr( $id ) . '-from" class="screen-reader-text">' . esc_html__( 'From', 'cross-source-fact-check' ) . '</label>'
				. self::attached( 'fc-reassign-t' . (int) $term->term_id, '<input type="date" id="' . esc_attr( $id ) . '-from" name="from" value="' . esc_attr( $from ) . '" style="width:11em">' ) . '</td>'
				. '<td><label for="' . esc_attr( $id ) . '-to" class="screen-reader-text">' . esc_html__( 'To', 'cross-source-fact-check' ) . '</label>'
				. self::attached( 'fc-reassign-t' . (int) $term->term_id, '<input type="date" id="' . esc_attr( $id ) . '-to" name="to" value="' . esc_attr( $to ) . '" style="width:11em">' ) . '</td>'
				. '<td><label for="' . esc_attr( $id ) . '-limit" class="screen-reader-text">' . esc_html__( 'Upper limit', 'cross-source-fact-check' ) . '</label>'
				. self::attached( 'fc-reassign-t' . (int) $term->term_id, '<input type="number" id="' . esc_attr( $id ) . '-limit" name="limit" min="1" max="' . (int) self::MAX_LIMIT . '" value="' . (int) self::DEFAULT_LIMIT . '" style="width:6em">' ) . '</td>'
				. '<td>' . self::attached(
					'fc-reassign-t' . (int) $term->term_id,
					wp_nonce_field( self::ACTION, '_wpnonce', true, false )
					. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="preview"><input type="hidden" name="slug" value="' . esc_attr( $term->slug ) . '">'
					. '<button type="submit" class="button">' . esc_html__( 'Check existing posts with AI (preview)', 'cross-source-fact-check' ) . '</button>'
				) . '</td>'
				. '</tr>';
		}
		return $out . '</tbody></table></div>';
	}

	/**
	 * Progress of the run with cancel and resume.
	 */
	private static function run_box(): string {
		$state = self::state();
		if ( empty( $state['slug'] ) ) {
			return '';
		}
		$labels = array(
			'running'   => __( 'running in the background', 'cross-source-fact-check' ),
			'paused'    => __( 'paused', 'cross-source-fact-check' ),
			'cancelled' => __( 'cancelled', 'cross-source-fact-check' ),
			'done'      => __( 'finished', 'cross-source-fact-check' ),
		);
		$status = (string) ( $state['status'] ?? '' );
		/* translators: 1: focus topic slug, 2: status, 3: posts checked, 4: all posts, 5: hits */
		$line = sprintf( __( '%1$s: %2$s. %3$d of %4$d posts checked, %5$d hits.', 'cross-source-fact-check' ), (string) $state['slug'], $labels[ $status ] ?? $status, (int) ( $state['done'] ?? 0 ), (int) ( $state['total'] ?? 0 ), (int) ( $state['hits'] ?? 0 ) );
		$out  = '<div class="notice notice-info inline" role="status"><p>' . esc_html( $line );
		if ( ! empty( $state['error'] ) ) {
			$out .= ' ' . esc_html( (string) $state['error'] );
		}
		$out .= ' ';
		if ( in_array( $status, array( 'running', 'paused' ), true ) ) {
			$out .= self::button( 'cancel', __( 'Cancel', 'cross-source-fact-check' ), '' );
		}
		if ( in_array( $status, array( 'cancelled', 'paused' ), true ) && ! empty( $state['queue'] ) ) {
			$out .= ' ' . self::button( 'resume', __( 'Resume', 'cross-source-fact-check' ), 'button-primary' );
		}
		if ( 'running' !== $status ) {
			$out .= ' ' . self::button( 'clear', __( 'Dismiss', 'cross-source-fact-check' ), '' );
		}
		return $out . '</p></div>';
	}

	/**
	 * The preview of the last click with the confirmation button.
	 */
	private static function preview_box(): string {
		$last = get_transient( self::ACTION . '_' . get_current_user_id() );
		if ( ! is_array( $last ) ) {
			return '';
		}
		$est = (array) $last['estimate'];
		if ( 0 === (int) $est['posts'] ) {
			return '<div class="notice notice-warning inline" role="status"><p>' . esc_html__( 'Nothing to check: no post of the period is left that was not assigned, queued, rejected or checked.', 'cross-source-fact-check' ) . '</p></div>';
		}
		$cost = null !== $est['usd']
			/* translators: %s: amount in USD */
			? sprintf( __( 'about %s USD', 'cross-source-fact-check' ), number_format_i18n( (float) $est['usd'], 3 ) )
			: __( 'price of the model unknown', 'cross-source-fact-check' );
		/* translators: 1: focus topic slug, 2: posts to check, 3: all candidates, 4: input tokens, 5: output tokens, 6: cost, 7: model */
		$line = sprintf( __( 'Preview for %1$s: %2$d of %3$d candidate posts would be checked (about %4$d input and %5$d output tokens, %6$s, model %7$s).', 'cross-source-fact-check' ), (string) $last['slug'], (int) $est['posts'], (int) $last['total'], (int) $est['input'], (int) $est['output'], $cost, '' !== $last['model'] ? (string) $last['model'] : '–' );
		return '<div class="notice notice-warning inline" role="status"><p>' . esc_html( $line ) . ' '
			. self::button(
				'start',
				__( 'Start the check', 'cross-source-fact-check' ),
				'button-primary',
				array(
					'slug'  => (string) $last['slug'],
					'from'  => (string) $last['from_date'],
					'to'    => (string) $last['to_date'],
					'limit' => (string) (int) $last['limit'],
				)
			) . '</p></div>';
	}
}
