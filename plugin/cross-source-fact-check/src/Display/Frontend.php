<?php
/**
 * Shared stylesheet for the check report in posts and the event list.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and loads the stylesheet where it is needed.
 */
final class Frontend {

	public const STYLE = 'factchecker-frontend';

	/**
	 * Hooks the style.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'style' ), 5 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'maybe_enqueue' ) );
		add_filter( 'the_content', array( self::class, 'on_content' ), 5 );
	}

	/**
	 * Registers the stylesheet.
	 */
	public static function style(): void {
		wp_register_style( self::STYLE, plugins_url( 'assets/frontend.css', FACTCHECKER_FILE ), array(), FACTCHECKER_VERSION );
	}

	/**
	 * Loads the stylesheet.
	 */
	public static function enqueue(): void {
		wp_enqueue_style( self::STYLE );
	}

	/**
	 * Loads the stylesheet on the page of an event post.
	 */
	public static function maybe_enqueue(): void {
		if ( is_singular( 'post' ) && get_post_meta( (int) get_queried_object_id(), '_fc_event_id', true ) ) {
			self::enqueue();
		}
	}

	/**
	 * Loads the stylesheet when a check report shows up elsewhere, e.g. in an archive with full posts.
	 *
	 * @param string $content Post content.
	 */
	public static function on_content( $content ) {
		if ( is_string( $content ) && str_contains( $content, 'fc-report' ) ) {
			self::enqueue();
		}
		return $content;
	}
}
