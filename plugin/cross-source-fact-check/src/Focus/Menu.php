<?php
/**
 * Menu placeholder "Running focus topics": a menu entry (custom link with the marker address) that gets the
 * running focus topics as sub-entries whenever the menu is shown, most posts first. Ended and empty topics are
 * left out; without a running topic the placeholder is hidden. A menu without the marker is not touched.
 *
 * @package Factchecker
 */

namespace Factchecker\Focus;

defined( 'ABSPATH' ) || exit;

/**
 * Nav menu integration.
 */
final class Menu {

	public const MARKER     = '#factchecker-running-focus';
	public const MAX_OPTION = 'factchecker_focus_menu_max';
	public const CACHE_KEY  = 'factchecker_focus_menu';
	private const CACHE_TTL = 10 * MINUTE_IN_SECONDS;
	private const ID_STEP   = 100000;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_filter( 'wp_get_nav_menu_items', array( self::class, 'filter' ), 20, 3 );
		add_action( 'admin_head-nav-menus.php', array( self::class, 'add_box' ) );
		foreach ( array( 'created_' . Focus::TAXONOMY, 'edited_' . Focus::TAXONOMY, 'delete_' . Focus::TAXONOMY ) as $hook ) {
			add_action( $hook, array( self::class, 'forget' ) );
		}
		add_action( 'set_object_terms', array( self::class, 'on_terms' ), 10, 6 );
		add_action( 'transition_post_status', array( self::class, 'on_status' ), 10, 3 );
	}

	/**
	 * Whether a menu item is the placeholder.
	 *
	 * @param object $item Menu item.
	 */
	public static function is_marker( $item ): bool {
		return is_object( $item ) && 'custom' === ( $item->type ?? '' ) && self::MARKER === trim( (string) ( $item->url ?? '' ) );
	}

	/**
	 * Replaces the placeholders by the running focus topics; the editor in the backend keeps the placeholder.
	 *
	 * @param mixed $items Menu items.
	 * @param mixed $menu  Menu.
	 * @param mixed $args  Arguments.
	 * @return mixed
	 */
	public static function filter( $items, $menu = null, $args = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- hook signature.
		if ( ! is_array( $items ) || is_admin() ) {
			return $items;
		}
		foreach ( $items as $item ) {
			if ( self::is_marker( $item ) ) {
				return self::expand( $items, self::entries() );
			}
		}
		return $items;
	}

	/**
	 * Puts the entries below each placeholder; a placeholder without entries is removed.
	 *
	 * @param array<int,object>                              $items   Menu items.
	 * @param array<int,array{id:int,name:string,url:string}> $entries Running topics, most posts first.
	 * @return array<int,object>
	 */
	public static function expand( array $items, array $entries ): array {
		$out = array();
		foreach ( $items as $item ) {
			if ( ! self::is_marker( $item ) ) {
				$out[] = $item;
				continue;
			}
			if ( ! $entries ) {
				continue;
			}
			$item      = clone $item; // Cached menu items are shared; do not change them.
			$item->url = '#';
			$out[]     = $item;
			$position  = 0;
			foreach ( $entries as $entry ) {
				$child = clone $item;
				++$position;
				$child->ID                    = -( (int) $item->ID * self::ID_STEP + $position );
				$child->db_id                 = $child->ID;
				$child->menu_item_parent      = (string) $item->ID;
				$child->title                 = $entry['name'];
				$child->post_title            = $entry['name'];
				$child->url                   = $entry['url'];
				$child->type                  = 'taxonomy';
				$child->object                = Focus::TAXONOMY;
				$child->object_id             = (string) $entry['id'];
				$child->type_label            = __( 'Focus topic', 'cross-source-fact-check' );
				$child->classes               = array( 'menu-item', 'fc-focus-menu-item' );
				$child->menu_order            = (int) $item->menu_order + $position;
				$child->current               = false;
				$child->current_item_ancestor = false;
				$child->current_item_parent   = false;
				$out[]                        = $child;
			}
		}
		return $out;
	}

	/**
	 * Running topics for the menu, from the cache for a few minutes.
	 *
	 * @return array<int,array{id:int,name:string,url:string}>
	 */
	public static function entries(): array {
		$cached = get_transient( self::CACHE_KEY );
		if ( ! is_array( $cached ) ) {
			$cached = array();
			foreach ( Page::running_terms() as $term ) {
				$link = get_term_link( $term );
				if ( is_string( $link ) ) {
					$cached[] = array(
						'id'   => (int) $term->term_id,
						'name' => (string) $term->name,
						'url'  => $link,
					);
				}
			}
			set_transient( self::CACHE_KEY, $cached, self::CACHE_TTL );
		}
		return self::limit( $cached, (int) get_option( self::MAX_OPTION, 0 ) );
	}

	/**
	 * At most $max entries; 0 means all.
	 *
	 * @param array<int,mixed> $entries Entries.
	 * @param int              $max     Limit.
	 * @return array<int,mixed>
	 */
	public static function limit( array $entries, int $max ): array {
		return $max > 0 ? array_slice( $entries, 0, $max ) : $entries;
	}

	/**
	 * Drops the cache.
	 */
	public static function forget(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * Drops the cache when the focus topics of a post change.
	 *
	 * @param int    $object_id Object.
	 * @param array  $terms     Terms.
	 * @param array  $tt_ids    Term taxonomy ids.
	 * @param string $taxonomy  Taxonomy.
	 */
	public static function on_terms( $object_id, $terms, $tt_ids, $taxonomy ): void {
		if ( Focus::TAXONOMY === $taxonomy ) {
			self::forget();
		}
	}

	/**
	 * Drops the cache when a post is published or leaves publication (the counts change).
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 */
	public static function on_status( $new_status, $old_status ): void {
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			self::forget();
		}
	}

	/**
	 * Box in Appearance → Menus to add the placeholder.
	 */
	public static function add_box(): void {
		add_meta_box( 'fc-running-focus', __( 'Running focus topics', 'cross-source-fact-check' ), array( self::class, 'box' ), 'nav-menus', 'side', 'default' );
	}

	/**
	 * Content of the box, in the form WordPress' menu script understands.
	 */
	public static function box(): void {
		echo '<div id="fc-running-focus-panel" class="posttypediv"><ul class="categorychecklist form-no-clear"><li>';
		echo '<label class="menu-item-title"><input type="checkbox" class="menu-item-checkbox" name="menu-item[-1][menu-item-object-id]" value="-1"> ' . esc_html__( 'Running focus topics', 'cross-source-fact-check' ) . '</label>';
		echo '<input type="hidden" class="menu-item-type" name="menu-item[-1][menu-item-type]" value="custom">';
		echo '<input type="hidden" class="menu-item-title" name="menu-item[-1][menu-item-title]" value="' . esc_attr__( 'Focus topics', 'cross-source-fact-check' ) . '">';
		echo '<input type="hidden" class="menu-item-url" name="menu-item[-1][menu-item-url]" value="' . esc_attr( self::MARKER ) . '">';
		echo '</li></ul></div>';
		echo '<p class="description">' . esc_html__( 'The entry gets the running focus topics as sub-entries, the one with the most posts first. Without a running topic it is hidden. You can also add a custom link with the address below.', 'cross-source-fact-check' ) . ' <code>' . esc_html( self::MARKER ) . '</code></p>';
		echo '<p class="button-controls wp-clearfix"><span class="add-to-menu"><input type="submit" class="button submit-add-to-menu right" value="' . esc_attr__( 'Add to menu', 'cross-source-fact-check' ) . '" name="add-fc-running-focus" id="submit-fc-running-focus-panel"></span></p>';
	}
}
