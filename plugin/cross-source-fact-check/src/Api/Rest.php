<?php
/**
 * REST routes of the public interface.
 *
 * @package Factchecker
 */

namespace Factchecker\Api;

use Factchecker\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Routes under factchecker/v1: events, ai, usage and jobs.
 */
final class Rest {

	public const NS = 'factchecker/v1';

	/**
	 * Registers the routes.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * The routes.
	 */
	public static function routes(): void {
		$read   = static fn(): bool => self::allowed( 'read' );
		$manage = static fn(): bool => self::allowed( 'manage' );

		register_rest_route(
			self::NS,
			'/events',
			array(
				'methods'             => 'GET',
				'permission_callback' => $read,
				'callback'            => static fn( $request ) => Api::events( $request->get_params() ),
				'args'                => array(
					'page'     => array( 'type' => 'integer' ),
					'per_page' => array( 'type' => 'integer' ),
					'breaking' => array( 'type' => 'boolean' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/events/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => $read,
				'callback'            => static fn( $request ) => Api::event( (int) $request['id'] ) ?? new \WP_Error( 'factchecker_not_found', 'No such event.', array( 'status' => 404 ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/runs',
			array(
				'methods'             => 'GET',
				'permission_callback' => $manage,
				'callback'            => static fn() => array(
					'runs'    => \Factchecker\Run\RunLog::all(),
					'current' => get_option( \Factchecker\Run\Trace::OPTION, array() ),
					'failed'  => get_option( \Factchecker\Run\Trace::FAILED, array() ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/ai',
			array(
				'methods'             => 'POST',
				'permission_callback' => $manage,
				'callback'            => static fn( $request ) => Api::ai( (array) $request->get_json_params() ),
			)
		);
		register_rest_route(
			self::NS,
			'/usage',
			array(
				'methods'             => 'GET',
				'permission_callback' => $manage,
				'callback'            => static fn( $request ) => (object) Api::usage( (int) ( $request['days'] ?? 1 ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs',
			array(
				'methods'             => 'POST',
				'permission_callback' => $manage,
				'callback'            => array( self::class, 'create_job' ),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<id>[a-z0-9]+)',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $manage,
					'callback'            => static fn( $request ) => Api::job( (string) $request['id'] ),
				),
				array(
					'methods'             => 'DELETE',
					'permission_callback' => $manage,
					'callback'            => static fn( $request ) => Api::job_cancel( (string) $request['id'] ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<id>[a-z0-9]+)/result',
			array(
				'methods'             => 'POST',
				// The one-time upload token of the job is the credential; Jobs::receive() checks it.
				'permission_callback' => '__return_true',
				'callback'            => static fn( $request ) => Jobs::receive(
					(string) $request['id'],
					(string) $request->get_header( 'x-factchecker-token' ),
					(array) ( $request->get_file_params()['file'] ?? array() )
				),
			)
		);
	}

	/**
	 * Capability check. Reading needs edit_posts, everything that costs money
	 * or changes data needs manage_options.
	 *
	 * @param string $action read or manage.
	 */
	public static function allowed( string $action ): bool {
		/**
		 * Filters the capability the interface asks for.
		 *
		 * @param string $capability Capability.
		 * @param string $action     read or manage.
		 */
		return current_user_can( (string) apply_filters( 'factchecker_api_capability', 'read' === $action ? 'edit_posts' : 'manage_options', $action ) );
	}

	/**
	 * POST /jobs. Over REST no server file paths are accepted.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function create_job( $request ) {
		$params = (array) $request->get_json_params();
		foreach ( array( $params['inputs'] ?? array(), $params['setup']['files'] ?? array() ) as $list ) {
			foreach ( (array) $list as $file ) {
				if ( is_array( $file ) && isset( $file['path'] ) ) {
					return new \WP_Error( 'factchecker_invalid', 'path is only allowed in PHP calls.', array( 'status' => 400 ) );
				}
			}
		}
		return Api::job_create( $params );
	}
}
