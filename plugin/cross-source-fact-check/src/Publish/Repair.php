<?php
/**
 * Repair tools for posts written by older versions. Nothing runs by itself:
 * an administrator first sees how many posts would change (preview) and then
 * applies the change. Posts an editor changed are never touched.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

defined( 'ABSPATH' ) || exit;

/**
 * Preview and apply of repairs.
 */
final class Repair {

	public const ACTION = 'factchecker_repair';

	/**
	 * Hooks the admin action.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'action' ) );
	}

	/**
	 * Tasks: key => label, description. More tasks can be added with the filter.
	 *
	 * @return array<string,array{label:string,text:string}>
	 */
	public static function tasks(): array {
		$tasks = array(
			'headings'   => array(
				'label' => __( 'Fix headings in posts', 'cross-source-fact-check' ),
				'text'  => __( 'Turns "## Heading" lines that are shown as plain text into real headings.', 'cross-source-fact-check' ),
			),
			'categories' => array(
				'label' => __( 'Merge duplicate sections', 'cross-source-fact-check' ),
				'text'  => __( 'Merges categories that mean the same (for example Sports and Sport) and moves their posts to the one that stays.', 'cross-source-fact-check' ),
			),
		);
		/**
		 * Filters the repair tasks. A task needs the filters factchecker_repair_run_{key}.
		 *
		 * @param array $tasks Tasks.
		 */
		return (array) apply_filters( 'factchecker_repair_tasks', $tasks );
	}

	/**
	 * Ids of the posts of events.
	 *
	 * @return int[]
	 */
	private static function post_ids(): array {
		return array_map( 'intval', get_posts( array( 'posts_per_page' => -1 ) + Backfill::query_args( false ) ) );
	}

	/**
	 * Whether an editor changed the post since the plugin saved it.
	 *
	 * @param \WP_Post $post Post.
	 */
	private static function locked( \WP_Post $post ): bool {
		$stored = (string) get_post_meta( $post->ID, '_fc_content_hash', true );
		return '' !== $stored && md5( $post->post_content ) !== (string) get_post_meta( $post->ID, '_fc_saved_hash', true );
	}

	/**
	 * Fixes the headings of the posts.
	 *
	 * @param bool $apply False only counts.
	 * @return int Posts changed (or that would change).
	 */
	public static function headings( bool $apply ): int {
		$n = 0;
		foreach ( self::post_ids() as $id ) {
			$post = get_post( $id );
			if ( ! $post || self::locked( $post ) ) {
				continue;
			}
			$fixed = Renderer::repair_headings( $post->post_content );
			if ( $fixed === $post->post_content ) {
				continue;
			}
			++$n;
			if ( $apply ) {
				wp_update_post(
					wp_slash(
						array(
							'ID'           => $id,
							'post_content' => $fixed,
						)
					)
				);
				update_post_meta( $id, '_fc_saved_hash', md5( (string) get_post_field( 'post_content', $id, 'raw' ) ) );
			}
		}
		return $n;
	}

	/**
	 * Runs a task.
	 *
	 * @param string $task  Key.
	 * @param bool   $apply False only counts.
	 * @return int Posts changed (or that would change).
	 */
	public static function run( string $task, bool $apply ): int {
		if ( 'headings' === $task ) {
			return self::headings( $apply );
		}
		if ( 'categories' === $task ) {
			return CategoryMerge::run( $apply );
		}
		return (int) apply_filters( 'factchecker_repair_run_' . $task, 0, $apply );
	}

	/**
	 * Handles a click on preview or apply.
	 */
	public static function action(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$task  = isset( $_GET['task'] ) ? sanitize_key( wp_unslash( $_GET['task'] ) ) : '';
		$apply = isset( $_GET['apply'] ) && '1' === $_GET['apply'];
		if ( isset( self::tasks()[ $task ] ) ) {
			set_transient(
				self::ACTION . '_' . get_current_user_id(),
				array(
					'task'  => $task,
					'apply' => $apply,
					'count' => self::run( $task, $apply ),
				),
				HOUR_IN_SECONDS
			);
		}
		wp_safe_redirect( admin_url( 'admin.php?page=factchecker-settings&tab=sections#fc-repair' ) );
		exit;
	}

	/**
	 * Link that starts a task.
	 *
	 * @param string $task  Key.
	 * @param bool   $apply Apply instead of preview.
	 */
	private static function url( string $task, bool $apply ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'task'   => $task,
					'apply'  => $apply ? '1' : '0',
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	/**
	 * Markup of the section with the tasks, their previews and results.
	 */
	public static function render(): string {
		$last = get_transient( self::ACTION . '_' . get_current_user_id() );
		$out  = '<div id="fc-repair" class="fc-repair"><h3>' . esc_html__( 'Repair existing posts', 'cross-source-fact-check' ) . '</h3>';
		$out .= '<p class="description">' . esc_html__( 'Nothing here runs by itself. Preview first, then apply. Posts you edited yourself are skipped.', 'cross-source-fact-check' ) . '</p><ul>';
		foreach ( self::tasks() as $key => $task ) {
			$out .= '<li><strong>' . esc_html( $task['label'] ) . '</strong> – ' . esc_html( $task['text'] ) . ' <a class="button" href="' . esc_url( self::url( $key, false ) ) . '">' . esc_html__( 'Preview', 'cross-source-fact-check' ) . '</a>';
			if ( is_array( $last ) && $last['task'] === $key ) {
				if ( $last['apply'] ) {
					/* translators: %d: number of posts */
					$out .= ' <span role="status">' . esc_html( sprintf( _n( '%d post corrected.', '%d posts corrected.', (int) $last['count'], 'cross-source-fact-check' ), (int) $last['count'] ) ) . '</span>';
				} else {
					/* translators: %d: number of posts */
					$out .= ' <span role="status">' . esc_html( sprintf( _n( '%d post would change.', '%d posts would change.', (int) $last['count'], 'cross-source-fact-check' ), (int) $last['count'] ) ) . '</span>';
					if ( (int) $last['count'] > 0 ) {
						$out .= ' <a class="button button-primary" href="' . esc_url( self::url( $key, true ) ) . '">' . esc_html__( 'Apply', 'cross-source-fact-check' ) . '</a>';
					}
				}
			}
			$out .= '</li>';
		}
		return $out . '</ul></div>';
	}
}
