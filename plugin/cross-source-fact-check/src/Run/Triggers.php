<?php
/**
 * Ways to start a run: external cron via a secret URL, WP-CLI, page views in
 * frontend or backend, and manual buttons.
 *
 * @package Factchecker
 */

namespace Factchecker\Run;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the run triggers.
 */
final class Triggers {

	public const KEY_OPTION = 'factchecker_cron_key';

	/**
	 * Registers REST route, CLI command and the page-view trigger.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
		add_action( 'shutdown', array( self::class, 'on_page_view' ) );
		add_action( 'admin_post_factchecker_run', array( self::class, 'on_button' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'factchecker run', array( self::class, 'cli' ) );
		}
	}

	/**
	 * Secret key for the external cron URL; created on first use.
	 */
	public static function key(): string {
		$key = (string) get_option( self::KEY_OPTION, '' );
		if ( '' === $key ) {
			$key = wp_generate_password( 32, false );
			update_option( self::KEY_OPTION, $key, false );
		}
		return $key;
	}

	/**
	 * POST|GET /wp-json/factchecker/v1/run?key=… for an external cron.
	 */
	public static function register_route(): void {
		register_rest_route(
			'factchecker/v1',
			'/run',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'permission_callback' => static fn( \WP_REST_Request $request ): bool => hash_equals( self::key(), (string) $request->get_param( 'key' ) ),
				'callback'            => static function ( \WP_REST_Request $request ) {
					$trigger = in_array( $request->get_param( 'trigger' ), array( 'visit', 'manual' ), true ) ? $request->get_param( 'trigger' ) : 'cron';
					return array( 'started' => Runner::run( $trigger ) );
				},
			)
		);
	}

	/**
	 * After a frontend or backend page has been served, starts a background
	 * run when one is due. The visitor never waits for it.
	 */
	public static function on_page_view(): void {
		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! get_option( 'factchecker_trigger_on_visit', true ) ) {
			return;
		}
		if ( Runner::is_due() ) {
			self::spawn( 'visit' );
		}
	}

	/**
	 * Fires a non-blocking loopback request to the run endpoint.
	 *
	 * @param string $trigger Trigger name.
	 */
	public static function spawn( string $trigger ): void {
		// Mark the attempt first so concurrent visitors do not all spawn a run.
		update_option( Runner::LAST_RUN, time(), false );
		wp_remote_post(
			add_query_arg(
				array(
					'key'     => self::key(),
					'trigger' => $trigger,
				),
				rest_url( 'factchecker/v1/run' )
			),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
			)
		);
	}

	/**
	 * Backend button "Jetzt abrufen und prüfen".
	 */
	public static function on_button(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cross-source-fact-check' ), 403 );
		}
		check_admin_referer( 'factchecker_run' );
		self::spawn( 'manual' );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Runs the pipeline.
	 *
	 * ## OPTIONS
	 *
	 * [--stages=<stages>]
	 * : Comma-separated stages: fetch,group,breaking,check,publish
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Named arguments.
	 */
	public static function cli( array $args, array $assoc_args ): void {
		$stages = isset( $assoc_args['stages'] ) ? array_map( 'trim', explode( ',', $assoc_args['stages'] ) ) : Runner::STAGES;
		if ( Runner::run( 'cli', $stages ) ) {
			\WP_CLI::success( __( 'Run finished.', 'cross-source-fact-check' ) );
		} else {
			\WP_CLI::warning( __( 'Another run is still active.', 'cross-source-fact-check' ) );
		}
	}
}
