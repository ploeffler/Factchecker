<?php
/**
 * AI assignment to focus topics. The running focus topics (with a short
 * description) are part of the existing check call, so there is no extra AI
 * call. The AI only suggests: a suggestion waits in a queue until an editor
 * confirms it, unless the focus topic is set to "assign automatically".
 *
 * @package Factchecker
 */

namespace Factchecker\Focus;

defined( 'ABSPATH' ) || exit;

/**
 * Suggestions and their queue.
 */
final class Suggest {

	public const META   = '_fc_focus_suggest';
	public const ACTION = 'factchecker_focus_suggestion';
	private const MAX   = 20;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'action' ) );
	}

	/**
	 * Running focus topics the AI may choose from: slug => "Name: description".
	 *
	 * @return array<string,string>
	 */
	public static function options(): array {
		if ( ! function_exists( 'get_terms' ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => Focus::TAXONOMY,
				'hide_empty' => false,
			)
		);
		$out   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$to = Focus::time_of( (string) get_term_meta( $term->term_id, 'fc_to', true ), true );
			if ( ! Rules::running( (string) get_term_meta( $term->term_id, 'fc_status', true ), $to, time() ) ) {
				continue;
			}
			$out[ (string) $term->slug ] = $term->name . ( '' !== trim( (string) $term->description ) ? ': ' . mb_substr( trim( wp_strip_all_tags( (string) $term->description ) ), 0, 160 ) : '' );
			if ( count( $out ) >= self::MAX ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Instruction for the check; empty without running focus topics.
	 *
	 * @param array<string,string> $options From options().
	 */
	public static function instruction( array $options ): string {
		if ( ! $options ) {
			return '';
		}
		$lines = array();
		foreach ( $options as $slug => $text ) {
			$lines[] = $slug . ' = ' . $text;
		}
		return ' Also name in "focus" the slugs of the running focus topics (large subjects such as a conflict or an election) that this event clearly belongs to, or an empty list: ' . implode( '; ', $lines ) . '. Name one only when the event is part of that subject, not when it merely mentions it.';
	}

	/**
	 * Handles the suggested focus topics of a new post: assigns them where the
	 * focus topic is set to automatic, queues the rest.
	 *
	 * @param int      $post_id Post.
	 * @param string[] $slugs   Suggested slugs.
	 */
	public static function handle( int $post_id, array $slugs ): void {
		$queue = array();
		$auto  = array();
		foreach ( $slugs as $slug ) {
			$term = get_term_by( 'slug', (string) $slug, Focus::TAXONOMY );
			if ( ! $term instanceof \WP_Term || has_term( $term->term_id, Focus::TAXONOMY, $post_id ) ) {
				continue;
			}
			if ( '1' === (string) get_term_meta( $term->term_id, 'fc_auto', true ) ) {
				$auto[] = (int) $term->term_id;
			} else {
				$queue[] = $term->slug;
			}
		}
		if ( $auto ) {
			wp_set_object_terms( $post_id, $auto, Focus::TAXONOMY, true );
		}
		if ( $queue ) {
			update_post_meta( $post_id, self::META, array_values( array_unique( $queue ) ) );
		}
	}

	/**
	 * Waiting suggestions: post id => slugs.
	 *
	 * @param int $limit Maximum number of posts.
	 * @return array<int,string[]>
	 */
	public static function pending( int $limit = 50 ): array {
		$ids = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'any',
				'posts_per_page'         => $limit,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_key'               => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- small queue.
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$slugs = array_values( array_filter( array_map( 'strval', (array) get_post_meta( $id, self::META, true ) ) ) );
			if ( $slugs ) {
				$out[ (int) $id ] = $slugs;
			}
		}
		return $out;
	}

	/**
	 * Removes one slug from the queue of a post.
	 *
	 * @param int    $post_id Post.
	 * @param string $slug    Slug.
	 */
	public static function dismiss( int $post_id, string $slug ): void {
		$rest = array_values( array_diff( array_map( 'strval', (array) get_post_meta( $post_id, self::META, true ) ), array( $slug ) ) );
		if ( $rest ) {
			update_post_meta( $post_id, self::META, $rest );
		} else {
			delete_post_meta( $post_id, self::META );
		}
	}

	/**
	 * Confirm or reject a suggestion.
	 */
	public static function action(): void {
		if ( ! current_user_can( 'manage_categories' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		$slug    = isset( $_GET['slug'] ) ? sanitize_title( wp_unslash( (string) $_GET['slug'] ) ) : '';
		$confirm = isset( $_GET['do'] ) && 'confirm' === $_GET['do'];
		if ( $post_id && '' !== $slug && current_user_can( 'edit_post', $post_id ) ) {
			$term = get_term_by( 'slug', $slug, Focus::TAXONOMY );
			if ( $confirm && $term instanceof \WP_Term ) {
				wp_set_object_terms( $post_id, array( (int) $term->term_id ), Focus::TAXONOMY, true );
			}
			if ( ! $confirm ) {
				Reassign::remember( $post_id, Reassign::REJECTED_META, $slug ); // A later AI run does not ask again.
			}
			self::dismiss( $post_id, $slug );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=factchecker-settings&tab=focus' ) );
		exit;
	}

	/**
	 * Link of a button.
	 *
	 * @param int    $post_id Post.
	 * @param string $slug    Slug.
	 * @param string $decision confirm or reject.
	 */
	public static function url( int $post_id, string $slug, string $decision ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'post'   => $post_id,
					'slug'   => $slug,
					'do'     => $decision,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}
}
