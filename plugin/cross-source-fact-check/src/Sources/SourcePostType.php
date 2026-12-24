<?php
/**
 * Post type for news sources (feeds and pages). There is no limit on how many
 * sources can be added.
 *
 * @package Factchecker
 */

namespace Factchecker\Sources;

use Factchecker\Fetch\Cap;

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
					'name'          => __( 'Sources', 'cross-source-fact-check' ),
					'singular_name' => __( 'Source', 'cross-source-fact-check' ),
					'add_new_item'  => __( 'New source', 'cross-source-fact-check' ),
					'edit_item'     => __( 'Edit source', 'cross-source-fact-check' ),
					'all_items'     => __( 'Sources', 'cross-source-fact-check' ),
					'search_items'  => __( 'Search sources', 'cross-source-fact-check' ),
					'not_found'     => __( 'No sources found.', 'cross-source-fact-check' ),
				),
				'public'       => false,
				'show_ui'      => true,
				'show_in_rest' => true,
				'menu_icon'    => 'dashicons-rss',
				'show_in_menu' => 'factchecker',
				// The REST controller of WordPress exposes registered meta fields only when the post type supports custom fields.
				'supports'     => array( 'title', 'custom-fields' ),
			)
		);

		foreach ( self::fields() as $key => $spec ) {
			register_post_meta(
				self::NAME,
				$key,
				array(
					'type'          => $spec[0],
					'single'        => true,
					'default'       => $spec[1],
					'show_in_rest'  => true,
					'auth_callback' => str_starts_with( $key, 'fc_reliability' )
						? static fn(): bool => current_user_can( 'manage_options' )
						: static fn(): bool => current_user_can( 'edit_posts' ),
				)
			);
		}
	}

	/**
	 * Meta fields with type and default. Besides feed data, every source has
	 * verifiable attributes (owner, financing, genre, country, press council)
	 * instead of a left/right label.
	 *
	 * @return array<string,array{0:string,1:mixed}>
	 */
	public static function fields(): array {
		return array(
			'fc_feed_url'         => array( 'string', '' ),
			'fc_site_url'         => array( 'string', '' ),
			'fc_language'         => array( 'string', 'de' ),
			'fc_source_type'      => array( 'string', 'rss' ),
			'fc_fetch_interval'   => array( 'integer', 15 ),
			'fc_display_limit'    => array( 'string', '' ),
			'fc_fulltext'         => array( 'boolean', false ),
			'fc_active'           => array( 'boolean', true ),
			'fc_breaking_feed'    => array( 'boolean', false ),
			'fc_cap_severity'     => array( 'string', 'severe' ),
			'fc_owner'            => array( 'string', '' ),
			'fc_financing'        => array( 'string', '' ),
			'fc_genre'            => array( 'string', '' ),
			'fc_country'          => array( 'string', '' ),
			'fc_press_council'    => array( 'string', '' ),
			'fc_filter_rules'     => array( 'string', '' ),
			'fc_page_rules'       => array( 'string', '' ),
			'fc_search_query'     => array( 'string', '' ),
			'fc_section'          => array( 'string', '' ),
			'fc_role'             => array( 'string', 'news' ),
			'fc_license_note'     => array( 'string', '' ),
			'fc_reliability'      => array( 'string', 'normal' ),
			'fc_reliability_note' => array( 'string', '' ),
			'fc_last_fetch'       => array( 'integer', 0 ),
			'fc_last_error'       => array( 'string', '' ),
			'fc_fail_count'       => array( 'integer', 0 ),
			'fc_last_count'       => array( 'integer', 0 ),
			'fc_last_new'         => array( 'integer', 0 ),
		);
	}

	/**
	 * Whether a source is classified as secured (official primary source).
	 *
	 * @param int $source_id Source post id.
	 */
	public static function is_secured( int $source_id ): bool {
		return 'secured' === get_post_meta( $source_id, 'fc_reliability', true );
	}

	/**
	 * Whether a source is an alert feed (civil protection, weather, CERT and
	 * product warnings). Alert feeds are collected but kept out of grouping,
	 * breaking news and the cross-source check.
	 *
	 * @param int $source_id Source post id.
	 */
	public static function is_alert( int $source_id ): bool {
		return 'alert' === get_post_meta( $source_id, 'fc_role', true );
	}

	/**
	 * Choices for the role of a source.
	 *
	 * @return array<string,string>
	 */
	public static function role_options(): array {
		return array(
			'news'  => __( 'news source (grouped and checked)', 'cross-source-fact-check' ),
			'alert' => __( 'alert feed (warnings and alarms, collected but not checked as news)', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Choices for the CAP severity that counts as breaking news for a source.
	 *
	 * @return array<string,string>
	 */
	public static function cap_severity_options(): array {
		return Cap::level_options();
	}

	/**
	 * Choices for reliability. Only administrators may set "secured".
	 *
	 * @return array<string,string>
	 */
	public static function reliability_options(): array {
		return array(
			'normal'  => __( 'normal', 'cross-source-fact-check' ),
			'secured' => __( 'secured (official or primary source)', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Choices for financing.
	 *
	 * @return array<string,string>
	 */
	public static function financing_options(): array {
		return array(
			''           => __( 'unknown', 'cross-source-fact-check' ),
			'private'    => __( 'commercial', 'cross-source-fact-check' ),
			'public'     => __( 'public service (licence fee)', 'cross-source-fact-check' ),
			'state'      => __( 'state-run', 'cross-source-fact-check' ),
			'nonprofit'  => __( 'non-profit/foundation', 'cross-source-fact-check' ),
			'membership' => __( 'members/subscriptions/donations', 'cross-source-fact-check' ),
			'party'      => __( 'party or association', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Choices for genre.
	 *
	 * @return array<string,string>
	 */
	public static function genre_options(): array {
		return array(
			''          => __( 'unknown', 'cross-source-fact-check' ),
			'agency'    => __( 'news agency', 'cross-source-fact-check' ),
			'broadcast' => __( 'broadcaster', 'cross-source-fact-check' ),
			'quality'   => __( 'daily/weekly newspaper', 'cross-source-fact-check' ),
			'tabloid'   => __( 'tabloid', 'cross-source-fact-check' ),
			'regional'  => __( 'regional outlet', 'cross-source-fact-check' ),
			'online'    => __( 'online-only outlet', 'cross-source-fact-check' ),
			'trade'     => __( 'trade publication', 'cross-source-fact-check' ),
			'official'  => __( 'authority/institution', 'cross-source-fact-check' ),
			'blog'      => __( 'blog/newsletter', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Choices for press council membership.
	 *
	 * @return array<string,string>
	 */
	public static function press_council_options(): array {
		return array(
			''    => __( 'unknown', 'cross-source-fact-check' ),
			'yes' => __( 'member of a press council', 'cross-source-fact-check' ),
			'no'  => __( 'no press council', 'cross-source-fact-check' ),
		);
	}
}
