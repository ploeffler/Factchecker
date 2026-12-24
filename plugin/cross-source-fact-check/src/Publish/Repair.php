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
	 * AJAX action of the preview (admin-ajax.php).
	 */
	public const AJAX_ACTION = 'factchecker_repair_preview';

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
	 * Hooks the admin action and the preview endpoint.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'action' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( self::class, 'ajax_preview' ) );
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
	 * Last preview or apply of the current user.
	 *
	 * @return array{task:string,apply:bool,count:int}|null
	 */
	private static function last(): ?array {
		$last = get_transient( self::ACTION . '_' . get_current_user_id() );
		if ( ! is_array( $last ) ) {
			return null;
		}
		return array(
			'task'  => (string) ( $last['task'] ?? '' ),
			'apply' => ! empty( $last['apply'] ),
			'count' => absint( $last['count'] ?? 0 ),
		);
	}

	/**
	 * Answers the preview of one task as JSON: the result area right of the table and the apply control.
	 */
	public static function ajax_preview(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'cross-source-fact-check' ) ), 403 );
		}
		if ( ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'The link has expired. Reload the page.', 'cross-source-fact-check' ) ), 403 );
		}
		$task = isset( $_GET['task'] ) ? sanitize_key( wp_unslash( $_GET['task'] ) ) : '';
		if ( ! isset( self::tasks()[ $task ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown task.', 'cross-source-fact-check' ) ), 400 );
		}
		wp_send_json_success( self::preview( $task ) );
	}

	/**
	 * Runs the preview of one task (never apply), keeps it as the last preview of the user and
	 * returns the markup for the script: the result area and the apply control.
	 *
	 * @param string $task Key of a task.
	 * @return array{count:int,result:string,apply:string}
	 */
	public static function preview( string $task ): array {
		$tasks = self::tasks();
		if ( ! isset( $tasks[ $task ] ) ) {
			return array(
				'count'  => 0,
				'result' => '',
				'apply'  => '',
			);
		}
		$count = self::run( $task, false );
		set_transient(
			self::ACTION . '_' . get_current_user_id(),
			array(
				'task'  => $task,
				'apply' => false,
				'count' => $count,
			),
			HOUR_IN_SECONDS
		);
		$has_form = '' !== self::task_form( $task );
		return array(
			'count'  => $count,
			'result' => self::result_html( $task, $tasks[ $task ], false, $count ),
			'apply'  => self::apply_control( $task, $has_form, $count > 0 ),
		);
	}

	/**
	 * Id of the form of a task with options.
	 *
	 * @param string $task Key.
	 */
	private static function form_id( string $task ): string {
		return 'fc-repair-form-' . sanitize_html_class( $task );
	}

	/**
	 * Fields of a task, empty for tasks without options.
	 *
	 * @param string $task Key.
	 */
	private static function task_form( string $task ): string {
		return (string) apply_filters( 'factchecker_repair_form_' . $task, '' );
	}

	/**
	 * Preview button of a task: a link (tasks without options) or a submit button of the task form.
	 *
	 * @param string $task     Key.
	 * @param bool   $has_form Whether the task has its own form.
	 */
	private static function preview_control( string $task, bool $has_form ): string {
		if ( ! $has_form ) {
			return '<a class="button" data-fc-repair-preview="1" href="' . esc_url( self::url( $task, false ) ) . '">' . esc_html__( 'Preview', 'cross-source-fact-check' ) . '</a>';
		}
		return '<button type="submit" form="' . esc_attr( self::form_id( $task ) ) . '" class="button" data-fc-repair-preview="1" name="apply" value="0">' . esc_html__( 'Preview', 'cross-source-fact-check' ) . '</button>';
	}

	/**
	 * Apply control, only after a preview with hits. Applying stays a normal form with nonce.
	 *
	 * @param string $task     Key.
	 * @param bool   $has_form Whether the task has its own form.
	 * @param bool   $show     Whether the preview found posts to change.
	 */
	private static function apply_control( string $task, bool $has_form, bool $show ): string {
		if ( ! $show ) {
			return '';
		}
		if ( ! $has_form ) {
			return '<a class="button button-primary" data-fc-repair-apply="1" href="' . esc_url( self::url( $task, true ) ) . '">' . esc_html__( 'Apply', 'cross-source-fact-check' ) . '</a>';
		}
		return '<button type="submit" form="' . esc_attr( self::form_id( $task ) ) . '" class="button button-primary" data-fc-repair-apply="1" name="apply" value="1">' . esc_html__( 'Apply', 'cross-source-fact-check' ) . '</button>';
	}

	/**
	 * Result area of a task: title, number of posts and the detail of the task.
	 *
	 * @param string                            $task  Key.
	 * @param array{label:string,text:string}   $entry Task.
	 * @param bool                              $apply True after apply, false after preview.
	 * @param int                               $count Posts changed (or that would change).
	 */
	private static function result_html( string $task, array $entry, bool $apply, int $count ): string {
		$status = '';
		if ( $apply ) {
			/* translators: %d: number of posts */
			$status = '<p role="status">' . esc_html( sprintf( _n( '%d post corrected.', '%d posts corrected.', $count, 'cross-source-fact-check' ), $count ) ) . '</p>';
		} elseif ( $count > 0 ) {
			/* translators: %d: number of posts */
			$status = '<p role="status">' . esc_html( sprintf( _n( '%d post would change.', '%d posts would change.', $count, 'cross-source-fact-check' ), $count ) ) . '</p>';
		}
		$detail = (string) apply_filters( 'factchecker_repair_after_' . $task, '' );
		if ( '' === $status && '' === $detail ) {
			return '';
		}
		return '<h4 class="fc-repair-result-title">' . esc_html( $entry['label'] ) . '</h4>' . $status . $detail;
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
		$last      = self::last();
		$last_task = $last['task'] ?? '';
		$apply     = (bool) ( $last['apply'] ?? false );
		$count     = (int) ( $last['count'] ?? 0 );
		$out       = '<div id="fc-repair" class="fc-repair"><h3>' . esc_html__( 'Repair existing posts', 'cross-source-fact-check' ) . '</h3>';
		$out      .= '<p class="description">' . esc_html__( 'Nothing here runs by itself. Preview first, then apply. Posts you edited yourself are skipped.', 'cross-source-fact-check' ) . '</p>';
		$out      .= '<div class="fc-repair-grid"><table class="widefat striped fc-repair-list"><tbody>';
		$result    = '';
		foreach ( self::tasks() as $key => $task ) {
			$key      = (string) $key;
			$form     = self::task_form( $key );
			$has_form = '' !== $form;
			$has      = $last_task === $key;
			$out     .= '<tr><td class="fc-repair-task"><strong>' . esc_html( $task['label'] ) . '</strong> – ' . esc_html( $task['text'] );
			if ( $has_form ) {
				// Task with its own options: a small GET form, the buttons carry apply=0|1. It must NOT be nested in the settings
				// form (the browser drops the start tag and the end tag closes the settings form early, so the tabs after it
				// stay hidden). forms() prints the empty form after the settings form; the fields point to it by the form attribute.
				$fid                 = self::form_id( $key );
				$attr                = ' form="' . esc_attr( $fid ) . '"';
				self::$forms[ $fid ] = admin_url( 'admin-post.php' );
				$out                .= '<div class="fc-repair-fields">'
					. '<input type="hidden"' . $attr . ' name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '">'
					. '<input type="hidden"' . $attr . ' name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden"' . $attr . ' name="task" value="' . esc_attr( $key ) . '">'
					. (string) preg_replace( '/<(input|select|textarea|button)\b/i', '<$1' . $attr, $form )
					. '</div>';
			}
			$show = $has && $count > 0 && ( $has_form || ! $apply );
			$out .= '</td><td class="fc-repair-actions">' . self::preview_control( $key, $has_form ) . self::apply_control( $key, $has_form, $show ) . '</td></tr>';
			if ( ! $has ) {
				continue;
			}
			$result = self::result_html( $key, $task, $apply, $count );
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
