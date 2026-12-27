<?php
/**
 * Focus topics ("Schwerpunkte"): a taxonomy that groups the events of a large
 * subject (a conflict, an election). Terms carry image, period, status and
 * keyword rules; the rules assign new posts, and with a preview existing ones.
 *
 * @package Factchecker
 */

namespace Factchecker\Focus;

use Factchecker\Keywords\Tags;

defined( 'ABSPATH' ) || exit;

/**
 * Taxonomy, term fields and assignment.
 */
final class Focus {

	private const MAX_POSTS = 1000;

	public const TAXONOMY = 'fc_focus';

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
		add_action( self::TAXONOMY . '_add_form_fields', array( self::class, 'add_fields' ) );
		add_action( self::TAXONOMY . '_edit_form_fields', array( self::class, 'edit_fields' ) );
		add_action( 'created_' . self::TAXONOMY, array( self::class, 'save' ) );
		add_action( 'edited_' . self::TAXONOMY, array( self::class, 'save' ) );
		add_filter( 'factchecker_repair_tasks', array( self::class, 'add_task' ) );
		add_filter( 'factchecker_repair_run_focus', static fn( $count, $apply ) => self::apply_to_existing( (bool) $apply ), 10, 2 );
	}

	/**
	 * Base of the archive address: "schwerpunkt" for German sites, else "focus".
	 */
	public static function base(): string {
		return str_starts_with( (string) get_locale(), 'de' ) ? 'schwerpunkt' : 'focus';
	}

	/**
	 * Registers the taxonomy.
	 */
	public static function init(): void {
		register_taxonomy(
			self::TAXONOMY,
			'post',
			array(
				'labels'            => array(
					'name'          => __( 'Focus topics', 'cross-source-fact-check' ),
					'singular_name' => __( 'Focus topic', 'cross-source-fact-check' ),
					'menu_name'     => __( 'Focus topics', 'cross-source-fact-check' ),
					'add_new_item'  => __( 'Add focus topic', 'cross-source-fact-check' ),
					'edit_item'     => __( 'Edit focus topic', 'cross-source-fact-check' ),
					'all_items'     => __( 'All focus topics', 'cross-source-fact-check' ),
				),
				'public'            => true,
				'hierarchical'      => true,
				'show_ui'           => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'show_in_menu'      => true,
				'rewrite'           => array(
					'slug'       => self::base(),
					'with_front' => false,
				),
			)
		);
		foreach ( array(
			'fc_image_url'          => 'string',
			'fc_from'               => 'string',
			'fc_to'                 => 'string',
			'fc_status'             => 'string',
			'fc_rules'              => 'string',
			'fc_auto'               => 'string',
			'fc_focus_text_auto_on' => 'string',
			'fc_focus_text_manual'  => 'string',
		) as $key => $type ) {
			register_term_meta(
				self::TAXONOMY,
				$key,
				array(
					'type'          => $type,
					'single'        => true,
					'show_in_rest'  => true,
					'auth_callback' => static fn(): bool => current_user_can( 'manage_categories' ),
				)
			);
		}
		if ( get_option( 'factchecker_focus_base' ) !== self::base() ) {
			flush_rewrite_rules( false );
			update_option( 'factchecker_focus_base', self::base() );
		}
	}

	/**
	 * Term fields: key => label, in form order.
	 *
	 * @return array<string,string>
	 */
	private static function fields(): array {
		return array(
			'fc_image_url'          => __( 'Image (address)', 'cross-source-fact-check' ),
			'fc_from'               => __( 'From', 'cross-source-fact-check' ),
			'fc_to'                 => __( 'To', 'cross-source-fact-check' ),
			'fc_status'             => __( 'Status', 'cross-source-fact-check' ),
			'fc_rules'              => __( 'Keyword rules', 'cross-source-fact-check' ),
			'fc_auto'               => __( 'AI assignment', 'cross-source-fact-check' ),
			'fc_focus_text_auto_on' => __( 'Automatic description', 'cross-source-fact-check' ),
			'fc_focus_text_manual'  => __( 'Description by hand', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Input for one field.
	 *
	 * @param string $key   Field.
	 * @param string $value Current value.
	 */
	private static function input( string $key, string $value ): string {
		switch ( $key ) {
			case 'fc_from':
			case 'fc_to':
				return '<input type="date" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
			case 'fc_status':
				return '<select name="fc_status"><option value="running"' . selected( $value, 'running', false ) . '>' . esc_html__( 'running', 'cross-source-fact-check' ) . '</option><option value="closed"' . selected( $value, 'closed', false ) . '>' . esc_html__( 'closed', 'cross-source-fact-check' ) . '</option></select>';
			case 'fc_rules':
				return '<textarea name="fc_rules" rows="5" class="large-text">' . esc_textarea( $value ) . '</textarea><p class="description">' . esc_html__( 'One keyword per line. Posts with one of these keywords (or an alias from the keyword aliases) join this focus topic when they are published, within the period. Existing posts: see the tab Focus topics in the settings.', 'cross-source-fact-check' ) . '</p>';
			case 'fc_auto':
				return '<label><input type="checkbox" name="fc_auto" value="1"' . checked( '1', $value, false ) . '> ' . esc_html__( 'assign automatically', 'cross-source-fact-check' ) . '</label><p class="description">' . esc_html__( 'The AI suggests posts for a running focus topic while it checks them (no extra AI call). By default suggestions wait for your confirmation in the settings tab Focus topics; with this option they are assigned at once.', 'cross-source-fact-check' ) . '</p>';
			case 'fc_focus_text_auto_on':
				return '<input type="hidden" name="fc_focus_text_auto_on" value="0"><label><input type="checkbox" name="fc_focus_text_auto_on" value="1"' . checked( '1', '' === $value ? '1' : $value, false ) . '> ' . esc_html__( 'update automatically when new posts arrive', 'cross-source-fact-check' ) . '</label><p class="description">' . esc_html__( 'At most one new description per day, and only when new posts were assigned since the last one. The description is written from the titles and short summaries of the latest posts.', 'cross-source-fact-check' ) . '</p>';
			case 'fc_focus_text_manual':
				return '<input type="hidden" name="fc_focus_text_manual" value="0"><label><input type="checkbox" name="fc_focus_text_manual" value="1"' . checked( '1', $value, false ) . '> ' . esc_html__( 'keep the description as written', 'cross-source-fact-check' ) . '</label><p class="description">' . esc_html__( 'A description changed by hand is protected automatically. Clear this option to let the automatic description take over again.', 'cross-source-fact-check' ) . '</p>';
			default:
				return '<input type="url" class="large-text" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		}
	}

	/**
	 * Fields on the add form.
	 */
	public static function add_fields(): void {
		foreach ( self::fields() as $key => $label ) {
			echo '<div class="form-field"><label for="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label>' . self::input( $key, 'fc_status' === $key ? 'running' : '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in input().
		}
	}

	/**
	 * Fields on the edit form.
	 *
	 * @param \WP_Term $term Term.
	 */
	public static function edit_fields( $term ): void {
		foreach ( self::fields() as $key => $label ) {
			$value = (string) get_term_meta( $term->term_id, $key, true );
			echo '<tr class="form-field"><th scope="row"><label for="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>' . self::input( $key, '' === $value && 'fc_status' === $key ? 'running' : $value ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in input().
		}
	}

	/**
	 * Saves the term fields of the term form. Other updates (REST, WP-CLI, quick
	 * edit) do not send them and must leave the stored values alone.
	 *
	 * @param int $term_id Term.
	 */
	public static function save( int $term_id ): void {
		if ( Description::is_writing( $term_id ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_categories' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the term form of WordPress checks its nonce before these actions.
		// The status list is always part of the term form; the check boxes are not when unticked.
		if ( ! isset( $_POST['fc_status'] ) ) {
			return;
		}
		$text = static fn( string $key ): string => isset( $_POST[ $key ] ) ? wp_unslash( (string) $_POST[ $key ] ) : '';
		update_term_meta( $term_id, 'fc_image_url', esc_url_raw( $text( 'fc_image_url' ) ) );
		foreach ( array( 'fc_from', 'fc_to' ) as $key ) {
			$date = $text( $key );
			update_term_meta( $term_id, $key, preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : '' );
		}
		update_term_meta( $term_id, 'fc_status', 'closed' === $text( 'fc_status' ) ? 'closed' : 'running' );
		update_term_meta( $term_id, 'fc_rules', sanitize_textarea_field( $text( 'fc_rules' ) ) );
		update_term_meta( $term_id, 'fc_auto', '1' === $text( 'fc_auto' ) ? '1' : '0' );
		// phpcs:enable
		delete_transient( 'fc_focus_stats_' . $term_id );
	}

	/**
	 * Unix time of a date field; the end date counts to the end of that day.
	 *
	 * @param string $date  Y-m-d or empty.
	 * @param bool   $end   End of day.
	 */
	public static function time_of( string $date, bool $end ): int {
		if ( '' === $date ) {
			return 0;
		}
		$time = strtotime( $date . ' ' . ( $end ? '23:59:59' : '00:00:00' ) . ' ' . wp_timezone_string() );
		return $time ? (int) $time : 0;
	}

	/**
	 * Country term of a proposed focus topic; creates the country when missing.
	 *
	 * @param string $name Country name.
	 */
	public static function country_term( string $name ): ?\WP_Term {
		$name = trim( wp_strip_all_tags( $name ) );
		if ( '' === $name ) {
			return null;
		}
		$term = get_term_by( 'name', $name, self::TAXONOMY );
		if ( ! $term instanceof \WP_Term ) {
			$term = get_term_by( 'slug', sanitize_title( $name ), self::TAXONOMY );
		}
		if ( $term instanceof \WP_Term ) {
			return $term;
		}
		$created = wp_insert_term( $name, self::TAXONOMY );
		if ( is_wp_error( $created ) ) {
			return null;
		}
		$term = get_term( (int) ( $created['term_id'] ?? 0 ), self::TAXONOMY );
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		update_term_meta( $term->term_id, 'fc_status', 'running' );
		update_term_meta( $term->term_id, 'fc_auto', '0' );
		return $term;
	}

	/**
	 * Focus topics with rules: id => rules, period, status.
	 *
	 * @return array<int,array{rules:string,from:int,to:int,status:string}>
	 */
	public static function with_rules(): array {
		$out   = array();
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$rules = (string) get_term_meta( $term->term_id, 'fc_rules', true );
			if ( '' === trim( $rules ) ) {
				continue;
			}
			$out[ (int) $term->term_id ] = array(
				'rules'  => $rules,
				'from'   => self::time_of( (string) get_term_meta( $term->term_id, 'fc_from', true ), false ),
				'to'     => self::time_of( (string) get_term_meta( $term->term_id, 'fc_to', true ), true ),
				'status' => (string) get_term_meta( $term->term_id, 'fc_status', true ),
			);
		}
		return $out;
	}

	/**
	 * Focus topics a post matches by its keywords.
	 *
	 * @param int  $post_id Post.
	 * @param bool $skip_closed Leave out closed focus topics (new posts).
	 * @return int[] Term ids.
	 */
	public static function matching( int $post_id, bool $skip_closed ): array {
		$names   = wp_get_post_tags( $post_id, array( 'fields' => 'names' ) );
		$aliases = Tags::parse_aliases( (string) get_option( Tags::ALIAS_OPTION, '' ) );
		$time    = (int) get_post_time( 'U', true, $post_id );
		$out     = array();
		foreach ( self::with_rules() as $id => $focus ) {
			if ( $skip_closed && 'closed' === $focus['status'] ) {
				continue;
			}
			if ( Rules::matches( is_array( $names ) ? $names : array(), $focus['rules'], $aliases, $focus['from'], $focus['to'], $time ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Assigns a (new) post by the rules; existing assignments stay.
	 *
	 * @param int $post_id Post.
	 */
	public static function assign( int $post_id ): void {
		$ids = self::matching( $post_id, true );
		if ( $ids ) {
			wp_set_object_terms( $post_id, $ids, self::TAXONOMY, true );
			Description::touch( $ids );
		}
	}

	/**
	 * Repair task entry.
	 *
	 * @param array<string,array{label:string,text:string}> $tasks Tasks.
	 * @return array<string,array{label:string,text:string}>
	 */
	public static function add_task( array $tasks ): array {
		$tasks['focus'] = array(
			'label' => __( 'Assign existing posts to focus topics', 'cross-source-fact-check' ),
			'text'  => __( 'Applies the keyword rules of all focus topics to existing posts. Nothing is removed. The preview counts the assignments that would be added.', 'cross-source-fact-check' ),
		);
		return $tasks;
	}

	/**
	 * Applies the rules to existing posts.
	 *
	 * @param bool $apply False only counts.
	 * @return int Assignments added (or that would be added).
	 */
	public static function apply_to_existing( bool $apply ): int {
		$ids   = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'posts_per_page'         => self::MAX_POSTS,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_key'               => '_fc_event_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only event posts.
			)
		);
		$count = 0;
		foreach ( $ids as $id ) {
			$have = wp_get_object_terms( $id, self::TAXONOMY, array( 'fields' => 'ids' ) );
			$new  = array_diff( self::matching( (int) $id, false ), is_array( $have ) ? array_map( 'intval', $have ) : array() );
			if ( $new ) {
				$count += count( $new );
				if ( $apply ) {
					wp_set_object_terms( (int) $id, array_values( $new ), self::TAXONOMY, true );
					Description::touch( $new );
				}
			}
		}
		return $count;
	}
}
