<?php
/**
 * Catch-up picture briefing for posts from before the briefing: one small model
 * call turns the headline and the summary of a post into the briefing of the
 * check (kind, search terms, sensitivity, scene, picture allowed) with the same
 * rules (Checker::IMAGE_INSTRUCTION, normalized by Checker::verify). Nothing runs
 * by itself: the repair shows the number of calls and the cost first.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish\Image;

use Factchecker\AI\AiException;
use Factchecker\AI\Provider;
use Factchecker\Check\Checker;
use Factchecker\Connections\Pricing;
use Factchecker\Data\Schema;
use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Prompt, normalization and storage of the catch-up briefing.
 */
final class Briefing {

	/**
	 * Fields of the answer: the briefing of the check, place included because the
	 * instructions of the check ask for it.
	 */
	public const FIELDS = array( 'place', 'image_kind', 'image_query', 'image_sensitivity', 'image_scene', 'image_ok' );

	/**
	 * Fields that belong to the briefing of the stored check (place is kept when the check has one).
	 */
	public const STORED = array( 'image_kind', 'image_query', 'image_sensitivity', 'image_scene', 'image_ok' );

	/**
	 * Output tokens assumed for one briefing in the cost preview.
	 */
	public const OUTPUT_TOKENS = 200;

	/**
	 * Calls one click makes at most (click again to go on).
	 */
	public const PER_CLICK = 20;

	/**
	 * Instructions: the rules of the check, without claims and headlines.
	 */
	public static function system(): string {
		return 'You write the picture briefing for the title image of one news post. You receive only its headline and its summary. '
			. Checker::IMAGE_INSTRUCTION
			. ' Answer only as JSON following the schema.';
	}

	/**
	 * JSON schema of the answer: only the briefing fields of the check.
	 *
	 * @return array<string,mixed>
	 */
	public static function schema(): array {
		$check      = Checker::schema();
		$properties = array();
		foreach ( self::FIELDS as $field ) {
			$properties[ $field ] = $check['properties'][ $field ];
		}
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => self::FIELDS,
			'properties'           => $properties,
		);
	}

	/**
	 * User message: headline and summary of the post.
	 *
	 * @param string $title   Headline of the post.
	 * @param string $summary Summary of the check.
	 */
	public static function prompt( string $title, string $summary ): string {
		return 'Headline: ' . trim( $title )
			. ( '' !== trim( $summary ) ? "\nSummary: " . trim( $summary ) : '' )
			. "\n\nGive the picture briefing for this post.";
	}

	/**
	 * Whether a stored check has no briefing yet (written before the briefing existed).
	 *
	 * @param array<string,mixed> $details Stored check details.
	 */
	public static function missing( array $details ): bool {
		return ! in_array( (string) ( $details['image_kind'] ?? '' ), Checker::IMAGE_KINDS, true );
	}

	/**
	 * One small call: headline and summary in, normalized briefing out.
	 *
	 * @param Provider $provider Language model.
	 * @param string   $title    Headline of the post.
	 * @param string   $summary  Summary of the check.
	 * @return array{place:string,image_kind:string,image_query:string[],image_sensitivity:string,image_scene:string,image_ok:bool}
	 * @throws AiException When the model fails or names no kind.
	 */
	public static function ask( Provider $provider, string $title, string $summary ): array {
		$briefing = self::parse( $provider->complete( self::system(), self::prompt( $title, $summary ), self::schema() ) );
		if ( '' === $briefing['image_kind'] ) {
			throw new AiException( 'The model named no kind of picture.' );
		}
		return $briefing;
	}

	/**
	 * Normalizes an answer with the rules of the check: violence and "no picture"
	 * leave neither scene nor search terms, search terms are cleaned, deduplicated
	 * and limited to three.
	 *
	 * @param array<mixed> $answer Decoded answer.
	 * @return array{place:string,image_kind:string,image_query:string[],image_sensitivity:string,image_scene:string,image_ok:bool}
	 */
	public static function parse( array $answer ): array {
		$briefing = Checker::verify( $answer, array() );
		return array(
			'place'             => $briefing['place'],
			'image_kind'        => $briefing['image_kind'],
			'image_query'       => $briefing['image_query'],
			'image_sensitivity' => $briefing['image_sensitivity'],
			'image_scene'       => $briefing['image_scene'],
			'image_ok'          => $briefing['image_ok'],
		);
	}

	/**
	 * Details of a check with the briefing of the answer. A place the check found
	 * itself stays, so the catch-up only fills what is empty.
	 *
	 * @param array<string,mixed> $details  Stored check details.
	 * @param array<string,mixed> $briefing Briefing from parse().
	 * @return array<string,mixed>
	 */
	public static function merged( array $details, array $briefing ): array {
		if ( '' === trim( (string) ( $details['place'] ?? '' ) ) ) {
			$details['place'] = (string) ( $briefing['place'] ?? '' );
		}
		foreach ( self::STORED as $field ) {
			$details[ $field ] = $briefing[ $field ];
		}
		return $details;
	}

	/**
	 * Writes the briefing into the details of the check of an event, so the image
	 * repair of that post finds search terms and scene from now on.
	 *
	 * @param int                 $event_id Event.
	 * @param array<string,mixed> $briefing Briefing from parse().
	 * @return bool Whether the check was written.
	 */
	public static function save( int $event_id, array $briefing ): bool {
		$event = Store::event( $event_id );
		$check = $event ? (int) $event->check_id : 0;
		if ( $check <= 0 ) {
			return false;
		}
		$details = Store::check_details( array( $check ) )[ $check ] ?? array();
		if ( ! $details ) {
			return false;
		}
		global $wpdb;
		return 1 === $wpdb->update(
			Schema::table( 'checks' ),
			array( 'details' => (string) wp_json_encode( self::merged( $details, $briefing ) ) ),
			array( 'id' => $check )
		);
	}

	/**
	 * Estimated use and cost of the catch-up.
	 *
	 * @param string $model   Model name ('' = unknown).
	 * @param int[]  $lengths Characters of the prompt of each post (without the fixed instruction).
	 * @return array{posts:int,input:int,output:int,usd:float|null}
	 */
	public static function estimate( string $model, array $lengths ): array {
		$fixed  = (int) ceil( strlen( self::system() ) / 3 );
		$input  = 0;
		$output = 0;
		foreach ( $lengths as $chars ) {
			$input  += $fixed + (int) ceil( max( 0, (int) $chars ) / 3 );
			$output += self::OUTPUT_TOKENS;
		}
		return array(
			'posts'  => count( $lengths ),
			'input'  => $input,
			'output' => $output,
			'usd'    => '' !== $model ? Pricing::cost( $model, $input, $output ) : null,
		);
	}
}
