<?php
/**
 * Public interface for other plugins.
 *
 * @package Factchecker
 */

namespace Factchecker;

defined( 'ABSPATH' ) || exit;

/**
 * The stable, versioned facade (see docs/api.md). Other plugins use this class,
 * the REST routes and the documented hooks, nothing else: every other class is
 * internal and may change at any time.
 *
 * The version is FACTCHECKER_API_VERSION. Within one major version only new
 * methods, arguments and fields are added.
 */
final class Api {

	/**
	 * Version of the interface.
	 */
	public static function version(): string {
		return FACTCHECKER_API_VERSION;
	}

	/**
	 * Events that have a published post, newest activity first.
	 *
	 * @param array<string,mixed> $args since, until, changed_since (Unix time or date), section, language, rating, status, breaking, page, per_page.
	 * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,pages:int}
	 */
	public static function events( array $args = array() ): array {
		return Api\Events::query( $args );
	}

	/**
	 * One event with a published post, or null.
	 *
	 * @param int $event_id Event id.
	 * @return array<string,mixed>|null
	 */
	public static function event( int $event_id ): ?array {
		return Api\Events::one( $event_id );
	}

	/**
	 * Sends a text task through the configured AI connections and returns the decoded JSON answer.
	 *
	 * @param array<string,mixed> $request caller (required), prompt (required), system, schema, tier.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function ai( array $request ) {
		return Api\Ai::run( $request );
	}

	/**
	 * Use of the AI connections per calling plugin over the last $days days.
	 *
	 * @param int $days Days, today included.
	 * @return array<string,array{calls:int,usd:float,tokens:int}>
	 */
	public static function usage( int $days = 1 ): array {
		return Connections\CallerUsage::totals( $days );
	}

	/**
	 * Creates a job with a file result for the OpenHands environment.
	 *
	 * @param array<string,mixed> $request See docs/api.md.
	 * @return array<string,mixed>|\WP_Error The job.
	 */
	public static function job_create( array $request ) {
		return Api\Jobs::create( $request );
	}

	/**
	 * State of a job. Also moves it forward: starts a queued job and reads the progress of a running one.
	 *
	 * @param string $job_id Job id.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function job( string $job_id ) {
		return Api\Jobs::advance( $job_id );
	}

	/**
	 * Cancels a job that has not finished.
	 *
	 * @param string $job_id Job id.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function job_cancel( string $job_id ) {
		return Api\Jobs::cancel( $job_id );
	}

	/**
	 * Runs a check command in the sandbox, without an AI model: exit code 0 means "present".
	 *
	 * @param string $command Shell command, e.g. "command -v ffmpeg".
	 * @return array{present:bool,exit_code:int,output:string}|\WP_Error
	 */
	public static function sandbox_check( string $command ) {
		return Api\Jobs::sandbox_check( $command );
	}
}
