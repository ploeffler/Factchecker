<?php
/**
 * Rights per section and group (WordPress role): who sees events of a
 * section in the overview, who may check them, who may publish their posts.
 * Also a default page per section. Administrators may always do everything.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Section rights and default pages.
 */
final class Rights {

	public const OPTION = 'factchecker_section_rights';

	/**
	 * Query string of the settings tab that shows the rights and default pages.
	 */
	public const SETTINGS_QUERY = 'page=factchecker-settings&tab=rights';

	/**
	 * True while the plugin itself writes posts (cron, a check started by an editor).
	 *
	 * @var bool
	 */
	private static bool $internal = false;

	/**
	 * Actions: key => label.
	 *
	 * @return array<string,string>
	 */
	public static function actions(): array {
		return array(
			'view'    => __( 'See events', 'cross-source-fact-check' ),
			'check'   => __( 'Check events', 'cross-source-fact-check' ),
			'publish' => __( 'Publish posts', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_filter( 'wp_insert_post_data', array( self::class, 'guard_publish' ), 10, 2 );
		add_filter( 'term_link', array( self::class, 'term_link' ), 10, 3 );
		add_action( 'admin_post_factchecker_section_page', array( self::class, 'action_create_page' ) );
	}

	/**
	 * Runs a function as the plugin itself, without the publish restriction.
	 *
	 * @param callable $task Function.
	 * @return mixed
	 */
	public static function internal( callable $task ) {
		$before         = self::$internal;
		self::$internal = true;
		try {
			return $task();
		} finally {
			self::$internal = $before;
		}
	}

	/**
	 * Stored rights: path => view, check, publish (role lists) and page (id).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function config(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/**
	 * Cleans submitted rights: only known paths, known roles and pages.
	 *
	 * @param mixed    $value Submitted rows: list of path, page, view[], check[], publish[].
	 * @param string[] $paths Known section paths.
	 * @param string[] $roles Known role keys.
	 * @return array<string,array<string,mixed>>
	 */
	public static function sanitize( $value, array $paths, array $roles ): array {
		$clean = array();
		foreach ( (array) $value as $row ) {
			$row  = (array) $row;
			$path = (string) ( $row['path'] ?? '' );
			if ( ! in_array( $path, $paths, true ) ) {
				continue;
			}
			$entry = array( 'page' => max( 0, (int) ( $row['page'] ?? 0 ) ) );
			foreach ( array_keys( self::actions() ) as $action ) {
				$entry[ $action ] = array_values( array_intersect( array_map( 'strval', (array) ( $row[ $action ] ?? array() ) ), $roles ) );
			}
			$mode = (string) ( $row['mode'] ?? '' );
			if ( in_array( $mode, array( 'auto', 'manual' ), true ) ) {
				$entry['mode'] = $mode;
			}
			if ( $entry['page'] || $entry['view'] || $entry['check'] || $entry['publish'] || ! empty( $entry['mode'] ) ) {
				$clean[ $path ] = $entry;
			}
		}
		return $clean;
	}

	/**
	 * Whether a user with some roles may do an action in a section.
	 *
	 * The roles listed for the section or, failing that, for its nearest parent
	 * section are the only ones allowed. Without a list: everyone may see
	 * events and publish posts (as far as WordPress allows it), only
	 * administrators check.
	 *
	 * @param array<string,array<string,mixed>> $config Stored rights.
	 * @param string                            $action view, check or publish.
	 * @param string                            $path   Section path, e.g. "Politics > Domestic".
	 * @param string[]                          $roles  Roles of the user.
	 * @param bool                              $admin  Whether the user is an administrator.
	 */
	public static function allowed( array $config, string $action, string $path, array $roles, bool $admin ): bool {
		if ( $admin ) {
			return true;
		}
		$by_key = array();
		foreach ( $config as $key => $entry ) {
			$by_key[ Sections::key( (string) $key ) ] = (array) $entry;
		}
		$parts = array_map( 'trim', explode( '>', $path ) );
		while ( $parts ) {
			$entry = $by_key[ Sections::key( implode( Categories::SEPARATOR, $parts ) ) ] ?? null;
			if ( $entry && ! empty( $entry[ $action ] ) ) {
				return (bool) array_intersect( (array) $entry[ $action ], $roles );
			}
			array_pop( $parts );
		}
		return 'check' !== $action;
	}

	/**
	 * Publishing mode of a section: "manual" (an editor approves) or "auto" (default).
	 * The setting of the nearest section that has one applies, so sub-sections inherit.
	 *
	 * @param array<string,array<string,mixed>> $config Stored rights.
	 * @param string                            $path   Section path.
	 */
	public static function mode( array $config, string $path ): string {
		$by_key = array();
		foreach ( $config as $key => $entry ) {
			$by_key[ Sections::key( (string) $key ) ] = (array) $entry;
		}
		$parts = array_map( 'trim', explode( '>', $path ) );
		while ( $parts ) {
			$entry = $by_key[ Sections::key( implode( Categories::SEPARATOR, $parts ) ) ] ?? null;
			if ( $entry && ! empty( $entry['mode'] ) ) {
				return 'manual' === $entry['mode'] ? 'manual' : 'auto';
			}
			array_pop( $parts );
		}
		return 'auto';
	}

	/**
	 * Whether the current user may do an action in a section.
	 *
	 * @param string $action view, check or publish.
	 * @param string $path   Section path.
	 */
	public static function can( string $action, string $path ): bool {
		$user = wp_get_current_user();
		return self::allowed( self::config(), $action, $path, (array) $user->roles, current_user_can( 'manage_options' ) );
	}

	/**
	 * Section path of a checked event, from the details of its last check.
	 *
	 * @param array<string,mixed> $details Check details.
	 */
	public static function event_path( array $details ): string {
		$path = array_filter( array_map( 'strval', (array) ( $details['section_path'] ?? array( $details['ressort'] ?? '' ) ) ) );
		return implode( Categories::SEPARATOR, $path );
	}

	/**
	 * Turns a publish by a user into "pending" when the user's groups may not publish in that section.
	 *
	 * @param array<string,mixed> $data    Post data.
	 * @param array<string,mixed> $postarr Submitted data.
	 * @return array<string,mixed>
	 */
	public static function guard_publish( array $data, array $postarr ): array {
		if ( self::$internal || 'publish' !== ( $data['post_status'] ?? '' ) || ! get_current_user_id() ) {
			return $data;
		}
		$id = (int) ( $postarr['ID'] ?? 0 );
		if ( ! $id || 'publish' === get_post_status( $id ) ) {
			return $data;
		}
		$path = (string) get_post_meta( $id, '_fc_section_path', true );
		if ( '' !== $path && ! self::can( 'publish', $path ) ) {
			$data['post_status'] = 'pending';
		}
		return $data;
	}

	/**
	 * Section path of a category: its name and those of its parents below the parent category.
	 *
	 * @param \WP_Term $term Category.
	 */
	private static function term_path( \WP_Term $term ): string {
		$names  = array( $term->name );
		$parent = Categories::parent();
		foreach ( get_ancestors( $term->term_id, 'category', 'taxonomy' ) as $id ) {
			if ( (int) $id === $parent ) {
				break;
			}
			$ancestor = get_term( (int) $id, 'category' );
			if ( $ancestor instanceof \WP_Term ) {
				array_unshift( $names, $ancestor->name );
			}
		}
		return implode( Categories::SEPARATOR, $names );
	}

	/**
	 * Links the category of a section to its default page.
	 *
	 * @param string   $link     Link.
	 * @param \WP_Term $term     Term.
	 * @param string   $taxonomy Taxonomy.
	 */
	public static function term_link( string $link, $term, string $taxonomy ): string {
		static $pages = null;
		if ( 'category' !== $taxonomy || ! $term instanceof \WP_Term ) {
			return $link;
		}
		if ( null === $pages ) {
			$pages = array();
			foreach ( self::config() as $path => $entry ) {
				if ( ! empty( $entry['page'] ) ) {
					$pages[ Sections::key( (string) $path ) ] = (int) $entry['page'];
				}
			}
		}
		if ( ! $pages ) {
			return $link;
		}
		$page = $pages[ Sections::key( self::term_path( $term ) ) ] ?? 0;
		if ( $page && 'publish' === get_post_status( $page ) ) {
			$url = get_permalink( $page );
			return $url ? $url : $link;
		}
		return $link;
	}

	/**
	 * Creates the default page of a section with the list of its events.
	 */
	public static function action_create_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( 'factchecker_section_page' );
		$path  = isset( $_GET['path'] ) ? sanitize_text_field( wp_unslash( $_GET['path'] ) ) : '';
		$paths = Categories::paths( Categories::tree_with_fallback() );
		if ( in_array( $path, $paths, true ) ) {
			$names = array_map( 'trim', explode( '>', $path ) );
			$ids   = Categories::path_ids( $names );
			$term  = $ids ? get_term( (int) end( $ids ), 'category' ) : null;
			$page  = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => (string) end( $names ),
					'post_content' => '[factchecker_events count="20" ressort="' . ( $term instanceof \WP_Term ? $term->slug : '' ) . '"]',
				)
			);
			if ( $page && ! is_wp_error( $page ) ) {
				$config                  = self::config();
				$config[ $path ]         = (array) ( $config[ $path ] ?? array() );
				$config[ $path ]['page'] = (int) $page;
				update_option( self::OPTION, $config );
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?' . self::SETTINGS_QUERY ) );
		exit;
	}
}
