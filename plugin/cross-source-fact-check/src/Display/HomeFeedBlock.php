<?php
/**
 * Block of the front page feed: the options of the shortcode [factchecker_home_feed]
 * set in the sidebar of the block editor. Block and shortcode share the fields of
 * HomeFeed::FIELDS and the render callback.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

use Factchecker\Focus\Focus;
use Factchecker\Publish\Categories;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the block factchecker/home-feed with its editor sidebar.
 */
final class HomeFeedBlock {

	public const SCRIPT = 'factchecker-home-feed-block';

	/**
	 * Hooks the block.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'init' ) );
	}

	/**
	 * Registers the editor script and the block.
	 */
	public static function init(): void {
		wp_register_script( self::SCRIPT, plugins_url( 'assets/home-feed-block.js', FACTCHECKER_FILE ), array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-components', 'wp-block-editor', 'wp-server-side-render' ), FACTCHECKER_VERSION, true );
		wp_set_script_translations( self::SCRIPT, 'cross-source-fact-check', FACTCHECKER_DIR . 'languages' );
		register_block_type(
			HomeFeed::BLOCK,
			array(
				'editor_script'   => self::SCRIPT,
				'style'           => Frontend::STYLE,
				'render_callback' => array( HomeFeed::class, 'block' ),
				'attributes'      => self::attributes(),
			)
		);
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_data' ) );
	}

	/**
	 * Attributes of the block: the fields of the shortcode.
	 *
	 * @return array<string,array{type:string,default:int|string|bool}>
	 */
	public static function attributes(): array {
		$attributes = array();
		foreach ( HomeFeed::FIELDS as $name => $field ) {
			$attributes[ $name ] = array(
				'type'    => $field['type'],
				'default' => $field['default'],
			);
		}
		return $attributes;
	}

	/**
	 * Sections and focus topics for the filter selects; they are read in the editor alone.
	 */
	public static function editor_data(): void {
		wp_add_inline_script( self::SCRIPT, 'window.factcheckerHomeFeed = ' . wp_json_encode( self::choices() ) . ';', 'before' );
	}

	/**
	 * Choices of the filters: sections below the parent category and all focus topics.
	 *
	 * @return array{ressorts:array<int,array{label:string,value:string}>,focus:array<int,array{label:string,value:string}>}
	 */
	public static function choices(): array {
		return array(
			'ressorts' => self::terms( 'category', array( 'parent' => (int) get_option( Categories::PARENT_OPTION, 0 ) ) ),
			'focus'    => self::terms( Focus::TAXONOMY ),
		);
	}

	/**
	 * Terms of a taxonomy as choices for a select.
	 *
	 * @param string              $taxonomy Taxonomy.
	 * @param array<string,mixed> $extra    Extra arguments for get_terms().
	 * @return array<int,array{label:string,value:string}>
	 */
	private static function terms( string $taxonomy, array $extra = array() ): array {
		$args    = array_merge(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			),
			$extra
		);
		$terms   = get_terms( $args );
		$choices = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$choices[] = array(
				'label' => (string) $term->name,
				'value' => (string) $term->slug,
			);
		}
		return $choices;
	}
}
