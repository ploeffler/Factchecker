<?php
/**
 * The side of the display instance when the plugin runs there too (optional): lets the
 * executor read the plugin version and write the check data as post meta.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * Meta fields and a ping route, both for users who can edit posts only.
 */
final class Receiver {

	/**
	 * Hooks the meta fields and the route.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_meta' ) );
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
	}

	/**
	 * Makes the check data writable through the REST API.
	 */
	public static function register_meta(): void {
		foreach ( Sync::META as $key ) {
			register_post_meta(
				'post',
				$key,
				array(
					'type'          => 'string',
					'single'        => true,
					'show_in_rest'  => true,
					'auth_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				)
			);
		}
	}

	/**
	 * The ping route: answers with the plugin version.
	 */
	public static function register_route(): void {
		register_rest_route(
			'factchecker/v1',
			'/mirror/ping',
			array(
				'methods'             => 'GET',
				'callback'            => static fn(): array => array( 'version' => defined( 'FACTCHECKER_VERSION' ) ? FACTCHECKER_VERSION : '' ),
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
			)
		);
	}
}
