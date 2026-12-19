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
					'edit_item'     => __( 'Quelle bearbeiten', 'factchecker' ),
					'all_items'     => __( 'Quellen', 'factchecker' ),
					'search_items'  => __( 'Quellen durchsuchen', 'factchecker' ),
					'not_found'     => __( 'Keine Quellen gefunden.', 'factchecker' ),
				),
				'public'       => false,
				'show_ui'      => true,
				'show_in_rest' => true,
				'menu_icon'    => 'dashicons-rss',
				'show_in_menu' => 'factchecker',
				'supports'     => array( 'title' ),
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
			'fc_fulltext'         => array( 'boolean', false ),
			'fc_active'           => array( 'boolean', true ),
			'fc_breaking_feed'    => array( 'boolean', false ),
			'fc_owner'            => array( 'string', '' ),
			'fc_financing'        => array( 'string', '' ),
			'fc_genre'            => array( 'string', '' ),
			'fc_country'          => array( 'string', '' ),
			'fc_press_council'    => array( 'string', '' ),
			'fc_reliability'      => array( 'string', 'normal' ),
			'fc_reliability_note' => array( 'string', '' ),
			'fc_last_fetch'       => array( 'integer', 0 ),
			'fc_last_error'       => array( 'string', '' ),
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
	 * Choices for reliability. Only administrators may set "secured".
	 *
	 * @return array<string,string>
	 */
	public static function reliability_options(): array {
		return array(
			'normal'  => __( 'normal', 'factchecker' ),
			'secured' => __( 'gesichert (amtliche oder Primärquelle)', 'factchecker' ),
		);
	}

	/**
	 * Choices for financing.
	 *
	 * @return array<string,string>
	 */
	public static function financing_options(): array {
		return array(
			''           => __( 'unbekannt', 'factchecker' ),
			'private'    => __( 'privatwirtschaftlich', 'factchecker' ),
			'public'     => __( 'öffentlich-rechtlich (Gebühren/Beitrag)', 'factchecker' ),
			'state'      => __( 'staatlich', 'factchecker' ),
			'nonprofit'  => __( 'gemeinnützig/Stiftung', 'factchecker' ),
			'membership' => __( 'Mitglieder/Abos/Spenden', 'factchecker' ),
			'party'      => __( 'Partei oder Verband', 'factchecker' ),
		);
	}

	/**
	 * Choices for genre.
	 *
	 * @return array<string,string>
	 */
	public static function genre_options(): array {
		return array(
			''          => __( 'unbekannt', 'factchecker' ),
			'agency'    => __( 'Nachrichtenagentur', 'factchecker' ),
			'broadcast' => __( 'Rundfunk', 'factchecker' ),
			'quality'   => __( 'Tages-/Wochenzeitung', 'factchecker' ),
			'tabloid'   => __( 'Boulevard', 'factchecker' ),
			'regional'  => __( 'Regionalmedium', 'factchecker' ),
			'online'    => __( 'reines Onlinemedium', 'factchecker' ),
			'trade'     => __( 'Fachmedium', 'factchecker' ),
			'official'  => __( 'Behörde/Institution', 'factchecker' ),
			'blog'      => __( 'Blog/Newsletter', 'factchecker' ),
		);
	}

	/**
	 * Choices for press council membership.
	 *
	 * @return array<string,string>
	 */
	public static function press_council_options(): array {
		return array(
			''    => __( 'unbekannt', 'factchecker' ),
			'yes' => __( 'unterliegt einem Presserat', 'factchecker' ),
			'no'  => __( 'kein Presserat', 'factchecker' ),
		);
	}
}
