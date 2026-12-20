<?php
/**
 * Folders for sources (for example by country, type or region). A folder can
 * carry filter rules and applies shared settings to all its sources.
 *
 * @package Factchecker
 */

namespace Factchecker\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * Taxonomy fc_folder on fc_source.
 */
final class Folders {

	public const TAXONOMY = 'fc_folder';
	public const RULES    = 'fc_folder_rules';

	/**
	 * Registers the taxonomy.
	 */
	public static function register(): void {
		register_taxonomy(
			self::TAXONOMY,
			SourcePostType::NAME,
			array(
				'labels'            => array(
					'name'          => __( 'Folders', 'cross-source-fact-check' ),
					'singular_name' => __( 'Folder', 'cross-source-fact-check' ),
					'menu_name'     => __( 'Folders', 'cross-source-fact-check' ),
					'all_items'     => __( 'All folders', 'cross-source-fact-check' ),
					'edit_item'     => __( 'Edit folder', 'cross-source-fact-check' ),
					'add_new_item'  => __( 'Add new folder', 'cross-source-fact-check' ),
					'search_items'  => __( 'Search folders', 'cross-source-fact-check' ),
					'not_found'     => __( 'No folders found.', 'cross-source-fact-check' ),
				),
				'public'            => false,
				'show_ui'           => true,
				'show_in_rest'      => true,
				'hierarchical'      => true,
				'show_admin_column' => true,
				'show_in_menu'      => true,
				'rewrite'           => false,
				'capabilities'      => array(
					'manage_terms' => 'manage_options',
					'edit_terms'   => 'manage_options',
					'delete_terms' => 'manage_options',
					'assign_terms' => 'edit_posts',
				),
			)
		);
		register_term_meta(
			self::TAXONOMY,
			self::RULES,
			array(
				'type'              => 'string',
				'single'            => true,
				'sanitize_callback' => 'sanitize_textarea_field',
				'auth_callback'     => static fn(): bool => current_user_can( 'manage_options' ),
			)
		);
	}

	/**
	 * Finds or creates a folder by name and returns its term id, 0 on failure.
	 *
	 * @param string $name Folder name.
	 */
	public static function ensure( string $name ): int {
		$name = trim( mb_substr( $name, 0, 100 ) );
		if ( '' === $name ) {
			return 0;
		}
		$term = term_exists( $name, self::TAXONOMY );
		if ( ! $term ) {
			$term = wp_insert_term( $name, self::TAXONOMY );
		}
		return is_wp_error( $term ) ? 0 : (int) ( is_array( $term ) ? $term['term_id'] : $term );
	}

	/**
	 * Rule text valid for a source: global rules, the rules of its folders with
	 * their parent folders, and its own rules.
	 *
	 * @param int $source_id Source id.
	 */
	public static function rules_for( int $source_id ): string {
		$parts = array( (string) get_option( 'factchecker_filter_rules', '' ) );
		$terms = wp_get_object_terms( $source_id, self::TAXONOMY );
		$seen  = array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				foreach ( array_merge( array( $term->term_id ), get_ancestors( $term->term_id, self::TAXONOMY, 'taxonomy' ) ) as $id ) {
					if ( ! isset( $seen[ $id ] ) ) {
						$seen[ $id ] = true;
						$parts[]     = (string) get_term_meta( (int) $id, self::RULES, true );
					}
				}
			}
		}
		$parts[] = (string) get_post_meta( $source_id, 'fc_filter_rules', true );
		return implode( "\n", array_filter( $parts ) );
	}

	/**
	 * Ids of all sources in a folder including its subfolders.
	 *
	 * @param int $term_id Folder id.
	 * @return int[]
	 */
	public static function source_ids( int $term_id ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => SourcePostType::NAME,
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- admin action on a few hundred sources.
						array(
							'taxonomy'         => self::TAXONOMY,
							'field'            => 'term_id',
							'terms'            => array( $term_id ),
							'include_children' => true,
						),
					),
				)
			)
		);
	}

	/**
	 * Sets shared values on sources. Keys: active, fulltext, clear_errors (bool), interval (int minutes);
	 * missing keys stay unchanged.
	 *
	 * @param int[]               $ids      Source ids.
	 * @param array<string,mixed> $settings Settings.
	 * @return int Sources changed.
	 */
	public static function apply( array $ids, array $settings ): int {
		foreach ( $ids as $id ) {
			if ( isset( $settings['active'] ) ) {
				update_post_meta( $id, 'fc_active', (bool) $settings['active'] );
			}
			if ( isset( $settings['fulltext'] ) ) {
				update_post_meta( $id, 'fc_fulltext', (bool) $settings['fulltext'] );
			}
			if ( ! empty( $settings['clear_errors'] ) ) {
				delete_post_meta( $id, 'fc_last_error' );
				delete_post_meta( $id, FailCount::META );
			}
			if ( isset( $settings['interval'] ) ) {
				update_post_meta( $id, 'fc_fetch_interval', min( 1440, max( 1, (int) $settings['interval'] ) ) );
			}
		}
		return count( $ids );
	}
}
