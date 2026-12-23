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
	 * Query string of the settings tab that shows the repair tools (the anchor is the section itself).
	 */
	public const SETTINGS_QUERY = 'page=factchecker-settings&tab=repair#fc-repair';

	/**
	 * Empty forms of tasks with options, id => action URL, printed after the settings form.
	 *
	 * @var array<string,string>
	 */
	private static array $forms = array();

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
			'duplicates' => array(
				'label' => __( 'Remove duplicate event posts', 'cross-source-fact-check' ),
				'text'  => __( 'If several posts exist for one event, keeps the oldest and moves the others to the trash (they can be restored). Follow-up posts and posts you edited yourself are kept.', 'cross-source-fact-check' ),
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
	public static function locked( \WP_Post $post ): bool {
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
	 * Moves surplus posts of the same event to the trash; the oldest stays.
	 *
	 * @param bool $apply False only counts.
	 * @return int Posts trashed (or that would be).
	 */
	public static function duplicates( bool $apply ): int {
		$ids  = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'meta_key'       => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin tool, run on request.
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$rows = array();
		foreach ( $ids as $id ) {
			$id     = (int) $id;
			$post   = get_post( $id );
			$rows[] = array(
				'id'        => $id,
				'event'     => (int) get_post_meta( $id, '_fc_event_id', true ),
				'follow_up' => (bool) ( get_post_meta( $id, '_fc_previous_post', true ) || get_post_meta( $id, '_fc_next_post', true ) ),
				'locked'    => ! $post || self::locked( $post ),
			);
		}
		$surplus = self::surplus( $rows );
		if ( $apply ) {
			foreach ( $surplus as $id ) {
				wp_trash_post( $id );
			}
		}
		return count( $surplus );
	}

	/**
	 * Picks the posts to trash: per event the oldest stays; follow-ups, posts edited by hand and posts without event stay too.
	 *
	 * @param array<int,array{id:int,event:int,follow_up:bool,locked:bool}> $rows Posts, oldest first.
	 * @return int[] Post ids to trash.
	 */
	public static function surplus( array $rows ): array {
		$seen = array();
		$out  = array();
		foreach ( $rows as $row ) {
			if ( $row['follow_up'] || ! $row['event'] ) {
				continue; // Follow-ups share the event on purpose.
			}
			if ( ! isset( $seen[ $row['event'] ] ) ) {
				$seen[ $row['event'] ] = $row['id'];
				continue;
			}
			if ( ! $row['locked'] ) {
				$out[] = $row['id'];
			}
		}
		return $out;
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
		if ( 'duplicates' === $task ) {
			return self::duplicates( $apply );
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
		wp_safe_redirect( admin_url( 'admin.php?' . self::SETTINGS_QUERY ) );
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
	 * Markup of the section with the tasks, their previews and results. The tasks
	 * and their buttons form the left table; the result of the last preview sits
	 * beside the table and fills the free width to its right.
	 */
	public static function render(): string {
		self::forget_forms();
		$last      = get_transient( self::ACTION . '_' . get_current_user_id() );
		$last_task = is_array( $last ) ? (string) ( $last['task'] ?? '' ) : '';
		$apply     = is_array( $last ) && ! empty( $last['apply'] );
		$count     = is_array( $last ) ? (int) ( $last['count'] ?? 0 ) : 0;
		$out       = '<div id="fc-repair" class="fc-repair"><h3>' . esc_html__( 'Repair existing posts', 'cross-source-fact-check' ) . '</h3>';
		$out      .= '<p class="description">' . esc_html__( 'Nothing here runs by itself. Preview first, then apply. Posts you edited yourself are skipped.', 'cross-source-fact-check' ) . '</p>';
		$out      .= '<div class="fc-repair-grid"><table class="widefat striped fc-repair-list"><tbody>';
		$result    = '';
		foreach ( self::tasks() as $key => $task ) {
			$form = (string) apply_filters( 'factchecker_repair_form_' . $key, '' );
			$has  = $last_task === $key;
			$out .= '<tr><td class="fc-repair-task"><strong>' . esc_html( $task['label'] ) . '</strong> – ' . esc_html( $task['text'] );
			if ( '' !== $form ) {
				// Task with its own options: a small GET form, the buttons carry apply=0|1. It must NOT be nested in the settings
				// form (the browser drops the start tag and the end tag closes the settings form early, so the tabs after it
				// stay hidden). forms() prints the empty form after the settings form; the fields point to it by the form attribute.
				$fid                 = 'fc-repair-form-' . sanitize_html_class( (string) $key );
				$attr                = ' form="' . esc_attr( $fid ) . '"';
				self::$forms[ $fid ] = admin_url( 'admin-post.php' );
				$out                .= '<div class="fc-repair-fields">'
					. '<input type="hidden"' . $attr . ' name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '">'
					. '<input type="hidden"' . $attr . ' name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden"' . $attr . ' name="task" value="' . esc_attr( $key ) . '">'
					. (string) preg_replace( '/<(input|select|textarea|button)\b/i', '<$1' . $attr, $form )
					. '</div>';
			}
			$out .= '</td><td class="fc-repair-actions">';
			if ( '' === $form ) {
				$out .= '<a class="button" href="' . esc_url( self::url( $key, false ) ) . '">' . esc_html__( 'Preview', 'cross-source-fact-check' ) . '</a>';
				if ( $has && ! $apply && $count > 0 ) {
					$out .= '<a class="button button-primary" href="' . esc_url( self::url( $key, true ) ) . '">' . esc_html__( 'Apply', 'cross-source-fact-check' ) . '</a>';
				}
			} else {
				$out .= '<button type="submit"' . $attr . ' class="button" name="apply" value="0">' . esc_html__( 'Preview', 'cross-source-fact-check' ) . '</button>'
					. ( $has && $count > 0 ? '<button type="submit"' . $attr . ' class="button button-primary" name="apply" value="1">' . esc_html__( 'Apply', 'cross-source-fact-check' ) . '</button>' : '' );
			}
			$out .= '</td></tr>';
			if ( ! $has ) {
				continue;
			}
			$status = '';
			if ( $apply ) {
				/* translators: %d: number of posts */
				$status = '<p role="status">' . esc_html( sprintf( _n( '%d post corrected.', '%d posts corrected.', $count, 'cross-source-fact-check' ), $count ) ) . '</p>';
			} elseif ( $count > 0 ) {
				/* translators: %d: number of posts */
				$status = '<p role="status">' . esc_html( sprintf( _n( '%d post would change.', '%d posts would change.', $count, 'cross-source-fact-check' ), $count ) ) . '</p>';
			}
			$detail = (string) apply_filters( 'factchecker_repair_after_' . $key, '' );
			if ( '' !== $status || '' !== $detail ) {
				$result = '<h4 class="fc-repair-result-title">' . esc_html( $task['label'] ) . '</h4>' . $status . $detail;
			}
		}
		$out .= '</tbody></table><div class="fc-repair-results" aria-live="polite">' . $result . '</div></div>';
		return $out . '</div>';
	}

	/**
	 * Forgets the forms of an earlier render().
	 */
	private static function forget_forms(): void {
		self::$forms = array();
	}

	/**
	 * The empty forms that the task fields of render() belong to. Print them outside every other form.
	 */
	public static function forms(): string {
		$out = '';
		foreach ( self::$forms as $id => $action ) {
			$out .= '<form method="get" id="' . esc_attr( $id ) . '" action="' . esc_url( $action ) . '"></form>';
		}
		return $out;
	}
}
