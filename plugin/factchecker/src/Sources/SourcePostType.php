<?php
/**
 * Post type for news sources (feeds and pages). There is no limit on how many
 * sources can be added.
 *
 * @package Factchecker
 */

namespace Factchecker\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the fc_source post type.
 */
final class SourcePostType {

	public const NAME = 'fc_source';

	/**
	 * Registers the post type and its meta fields.
	 */
	public static function register(): void {
		register_post_type(
			self::NAME,
			array(
				'labels'       => array(
					'name'          => __( 'Quellen', 'factchecker' ),
					'singular_name' => __( 'Quelle', 'factchecker' ),
					'add_new_item'  => __( 'Neue Quelle', 'factchecker' ),
				),
				'public'       => false,
				'show_ui'      => true,
				'show_in_rest' => true,
				'menu_icon'    => 'dashicons-rss',
				'supports'     => array( 'title' ),
			)
		);

		$fields = array(
			'fc_feed_url'       => 'string',
			'fc_site_url'       => 'string',
			'fc_language'       => 'string',
			'fc_source_type'    => 'string',
			'fc_fetch_interval' => 'integer',
			'fc_fulltext'       => 'boolean',
			'fc_active'         => 'boolean',
		);
		foreach ( $fields as $key => $type ) {
			register_post_meta(
				self::NAME,
				$key,
				array(
					'type'         => $type,
					'single'       => true,
					'show_in_rest' => true,
				)
			);
		}
	}
}
