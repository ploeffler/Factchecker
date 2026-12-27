<?php
/**
 * Repair for stories that were published twice as two events: compares the
 * posts of the last days, keeps the older one, moves the reports to it, puts
 * the newer one in the trash and redirects its address.
 *
 * The preview asks the language model and stores the answers; applying uses
 * only stored answers, so it does exactly what the preview showed.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\AI\AiException;
use Factchecker\AI\Registry;
use Factchecker\Data\Store;
use Factchecker\Grouping\EventMerger;
use Factchecker\Grouping\Grouper;

defined( 'ABSPATH' ) || exit;

/**
 * Repair task "stories".
 */
final class StoryRepair {

	public const TASK   = 'stories';
	public const OPTION = 'factchecker_redirects';
	public const HOURS  = 72;

	/** Periods offered for the comparison, in hours. */
	public const PERIODS = array( 3, 6, 12, 24, 48, 72, 168 );

	/** Redirects kept, oldest dropped first. */
	private const MAX_REDIRECTS = 300;

	/**
	 * Error of the model in this request.
	 *
	 * @var string
	 */
	private static string $error = '';

	/**
	 * Whether candidates were left without an answer in this request.
	 *
	 * @var bool
	 */
	private static bool $open = false;

	/**
	 * Hooks the task and the redirect.
	 */
	public static function register(): void {
		add_filter( 'factchecker_repair_tasks', array( self::class, 'task' ) );
		add_filter( 'factchecker_repair_form_' . self::TASK, array( self::class, 'form_html' ) );
		add_filter( 'factchecker_repair_run_' . self::TASK, array( self::class, 'run' ), 10, 2 );
		add_filter( 'factchecker_repair_after_' . self::TASK, array( self::class, 'detail' ) );
		add_action( 'template_redirect', array( self::class, 'redirect' ) );
	}

	/**
	 * Adds the task to the list.
	 *
	 * @param array<string,array{label:string,text:string}> $tasks Tasks.
	 * @return array<string,array{label:string,text:string}>
	 */
	public static function task( array $tasks ): array {
		$tasks[ self::TASK ] = array(
			'label' => __( 'Merge posts about the same story', 'cross-source-fact-check' ),
			'text'  => __( 'Compares the posts of the chosen period; the AI decides whether two report the same event (the preview uses AI credits). The older post stays, the newer one goes to the trash and its address leads to the older one.', 'cross-source-fact-check' ),
		);
		return $tasks;
	}

	/**
	 * The dropdown with the period.
	 *
	 * @param string $html Markup so far.
	 */
	public static function form_html( string $html ): string {
		$chosen = self::hours();
		$html  .= ' <label>' . esc_html__( 'Period', 'cross-source-fact-check' ) . ' <select name="hours">';
		foreach ( self::PERIODS as $hours ) {
			$html .= '<option value="' . (int) $hours . '"' . ( $chosen === $hours ? ' selected="selected"' : '' ) . '>' . (int) $hours . ' h</option>';
		}
		return $html . '</select></label>';
	}

	/**
	 * Period of this request, else the one the user used last, so that
	 * "Apply" after a preview covers the same posts.
	 */
	public static function hours(): int {
		$key = 'factchecker_repair_hours_' . get_current_user_id();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Repair checks the nonce before it runs a task.
		$asked = isset( $_GET['hours'] ) ? absint( $_GET['hours'] ) : 0;
		if ( in_array( $asked, self::PERIODS, true ) ) {
			set_transient( $key, $asked, HOUR_IN_SECONDS );
			return $asked;
		}
		$last = (int) get_transient( $key );
		return in_array( $last, self::PERIODS, true ) ? $last : self::HOURS;
	}

	/**
	 * Previews or applies.
	 *
	 * @param int  $count Unused.
	 * @param bool $apply False asks the model and only counts.
	 * @return int Posts trashed (or that would be).
	 */
	public static function run( $count, bool $apply ): int {
		$posts       = self::posts();
		self::$error = '';
		self::$open  = false;
		if ( ! $apply ) {
			self::ask( $posts );
		}
		$plan = self::plan( $posts, Store::decisions() );
		if ( $apply ) {
			foreach ( $plan as $step ) {
				self::apply( $step[0], $step[1] );
			}
		}
		return count( $plan );
	}

	/**
	 * The pairs found, as a list under the result of the preview.
	 */
	public static function detail(): string {
		$out  = '';
		$rows = self::plan( self::posts(), Store::decisions() );
		foreach ( $rows as $step ) {
			/* translators: 1: title of the post that stays, 2: title of the post that goes to the trash */
			$out .= '<li>' . esc_html( sprintf( __( 'Stays: %1$s. Goes to the trash: %2$s.', 'cross-source-fact-check' ), get_the_title( $step[0]['id'] ), get_the_title( $step[1]['id'] ) ) ) . '</li>';
		}
		$out = '' === $out ? '' : '<ul>' . $out . '</ul>';
		if ( '' !== self::$error ) {
			/* translators: %s: error message */
			$out .= '<p>' . esc_html( sprintf( __( 'The AI could not be asked: %s', 'cross-source-fact-check' ), self::$error ) ) . '</p>';
		} elseif ( self::$open ) {
			$out .= '<p>' . esc_html__( 'Not all posts were compared yet. Run the preview again.', 'cross-source-fact-check' ) . '</p>';
		}
		return $out;
	}

	/**
	 * Which post goes into which: the oldest of a story stays. A post joins only
	 * with a "yes" to one of its posts and no "no" to any; a post edited by hand
	 * is never trashed.
	 *
	 * @param array<int,array{id:int,event:int,locked:bool}> $posts    Posts, oldest first.
	 * @param array<string,mixed>                            $verdicts Stored answers by key.
	 * @return array<int,array{0:array,1:array}> Pairs of kept and trashed post.
	 */
	public static function plan( array $posts, array $verdicts ): array {
		$stories = array();
		$plan    = array();
		foreach ( $posts as $post ) {
			foreach ( $stories as $index => $story ) {
				$answers = array_map( static fn( array $p ) => $verdicts[ self::key( $p['event'], $post['event'] ) ] ?? null, $story );
				if ( ! $post['locked'] && in_array( true, $answers, true ) && ! in_array( false, $answers, true ) ) {
					$stories[ $index ][] = $post;
					$plan[]              = array( $story[0], $post );
					continue 2;
				}
			}
			$stories[] = array( $post );
		}
		return $plan;
	}

	/**
	 * Key of the stored answer about two events.
	 *
	 * @param int $first  Event id.
	 * @param int $second Event id.
	 */
	public static function key( int $first, int $second ): string {
		return 'r:' . min( $first, $second ) . '|' . max( $first, $second );
	}

	/**
	 * Target of a trashed address, following later merges.
	 *
	 * @param array<int,array{path:string,to:int}> $map  Redirects by old post id.
	 * @param string                               $path Requested path.
	 * @param int                                  $id   Requested post id (?p=), 0 if none.
	 * @return int Post id, 0 if none.
	 */
	public static function target( array $map, string $path, int $id ): int {
		$path = rtrim( $path, '/' );
		if ( ! isset( $map[ $id ] ) ) {
			$id = 0;
			foreach ( $map as $old => $entry ) {
				if ( '' !== $path && rtrim( (string) $entry['path'], '/' ) === $path ) {
					$id = (int) $old;
					break;
				}
			}
		}
		$to   = 0;
		$seen = array();
		while ( isset( $map[ $id ] ) && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ] = true;
			$id          = (int) $map[ $id ]['to'];
			$to          = $id;
		}
		return $to;
	}

	/**
	 * Sends visitors of a merged post to the one that stayed.
	 */
	public static function redirect(): void {
		if ( ! is_404() ) {
			return;
		}
		$map = get_option( self::OPTION, array() );
		if ( ! $map || ! is_array( $map ) ) {
			return;
		}
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		$to   = self::target( $map, $path, (int) get_query_var( 'p' ) );
		if ( $to && 'publish' === get_post_status( $to ) ) {
			wp_safe_redirect( get_permalink( $to ), 301 );
			exit;
		}
	}

	/**
	 * Recent event posts with their reports, oldest first. Follow-ups stay out.
	 *
	 * @return array<int,array{id:int,event:int,locked:bool,reports:array<int,array<string,mixed>>}>
	 */
	private static function posts(): array {
		$ids  = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'meta_key'       => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin tool, run on request.
				'date_query'     => array(
					array(
						'column' => 'post_date_gmt',
						'after'  => gmdate( 'Y-m-d H:i:s', time() - self::hours() * HOUR_IN_SECONDS ),
					),
				),
				'posts_per_page' => -1,
				'orderby'        => array(
					'date' => 'ASC',
					'ID'   => 'ASC',
				),
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$rows = array();
		foreach ( $ids as $id ) {
			$id       = (int) $id;
			$post     = get_post( $id );
			$event_id = (int) get_post_meta( $id, '_fc_event_id', true );
			$event    = $event_id ? Store::event( $event_id ) : null;
			if ( ! $post || ! $event || (int) $event->post_id !== $id || get_post_meta( $id, '_fc_previous_post', true ) || get_post_meta( $id, '_fc_next_post', true ) ) {
				continue;
			}
			$reports = array_map( static fn( array $a ): array => array( 'event_id' => $event_id ) + $a, Store::event_articles( $event_id ) );
			if ( $reports ) {
				$rows[] = array(
					'id'      => $id,
					'event'   => $event_id,
					'locked'  => Repair::locked( $post ),
					'reports' => $reports,
				);
			}
		}
		return $rows;
	}

	/**
	 * Asks the model about pairs without a stored answer.
	 *
	 * @param array<int,array<string,mixed>> $posts Posts.
	 */
	private static function ask( array $posts ): void {
		$known = Store::decisions();
		$open  = array();
		$keys  = array();
		$heads = Store::headings( array_column( $posts, 'event' ) );
		$found = EventMerger::candidates( array_column( $posts, 'reports' ), array(), array(), time(), (bool) get_option( Grouper::CROSS_OPTION, true ), 2 * self::HOURS * HOUR_IN_SECONDS, $heads );
		foreach ( $found as $pair ) {
			$key = self::key( (int) $pair[0][0]['event_id'], (int) $pair[1][0]['event_id'] );
			if ( ! array_key_exists( $key, $known ) ) {
				$open[] = $pair;
				$keys[ EventMerger::key( $pair[0], $pair[1] ) ] = $key;
			}
		}
		if ( ! $open ) {
			return;
		}
		try {
			$provider = \Factchecker\AI\Base::tiered( Registry::make(), 'routine' );
		} catch ( AiException $e ) {
			self::$error = $e->getMessage();
			return;
		}
		$result  = EventMerger::judge( $provider, $open, $heads );
		$answers = array();
		foreach ( $result['decisions'] as $key => $same ) {
			$answers[ $keys[ $key ] ] = $same;
		}
		Store::save_decisions( $answers, $provider::id() );
		self::$error = $result['error'];
		self::$open  = count( $answers ) < count( $open );
	}

	/**
	 * Merges one post into another.
	 *
	 * @param array{id:int,event:int} $keep Post that stays.
	 * @param array{id:int,event:int} $drop Post that goes.
	 */
	private static function apply( array $keep, array $drop ): void {
		$path = 'publish' === get_post_status( $drop['id'] ) ? (string) wp_parse_url( (string) get_permalink( $drop['id'] ), PHP_URL_PATH ) : '';
		if ( ! wp_trash_post( $drop['id'] ) ) {
			return;
		}
		$map                = (array) get_option( self::OPTION, array() );
		$map[ $drop['id'] ] = array(
			'path' => strlen( $path ) > 1 ? $path : '',
			'to'   => $keep['id'],
		);
		update_option( self::OPTION, array_slice( $map, -self::MAX_REDIRECTS, null, true ), false );

		Store::move_event( $drop['event'], $keep['event'] );
		// The grouping keeps these reports together from now on.
		Store::save_decisions( array( 'j:' . $keep['event'] => true ), 'repair' );
		$event = Store::event( $keep['event'] );
		if ( $event ) {
			// Without this the grown event would get a follow-up post instead of an update.
			update_post_meta( $keep['id'], '_fc_article_count', (int) $event->article_count );
			Publisher::publish_event( $keep['event'] );
		}
	}
}
