<?php
/**
 * Automatic description of a focus topic: two or three sentences from the titles
 * and summaries of its recent posts. A new post only marks the description as
 * stale; one nightly job rewrites at most one description per focus topic and day.
 * Text written by hand is kept until the manual flag is cleared.
 *
 * @package Factchecker
 */

namespace Factchecker\Focus;

use Factchecker\AI\Base;
use Factchecker\AI\Provider;
use Factchecker\AI\Registry;
use Factchecker\Grouping\Text;
use Factchecker\Lang\Target;

defined( 'ABSPATH' ) || exit;

/**
 * Marks, generates and stores the automatic description of focus topics.
 */
final class Description {

	public const OPTION        = 'factchecker_focus_description';
	public const META_AUTO     = 'fc_focus_text_auto_on';
	public const META_MANUAL   = 'fc_focus_text_manual';
	public const META_BASE     = 'fc_focus_text_base';
	public const META_DIRTY    = 'fc_focus_text_dirty';
	public const META_AT       = 'fc_focus_text_at';
	public const HOOK          = 'factchecker_focus_description';
	public const MAX_POSTS     = 20;
	public const MAX_SUMMARY   = 300;
	public const MAX_TEXT      = 600;
	public const MAX_SENTENCES = 3;

	/**
	 * Term whose description this request writes; its save hook must not flag it as manual.
	 */
	private static int $writing = 0;

	/**
	 * Descriptions before a term save, keyed by term id.
	 *
	 * @var array<int,string>
	 */
	private static array $before = array();

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ), 30 );
		add_action( 'set_object_terms', array( self::class, 'on_terms' ), 10, 6 );
		add_action( 'edit_terms', array( self::class, 'remember' ), 10, 2 );
		add_action( 'created_' . Focus::TAXONOMY, array( self::class, 'on_saved' ), 20 );
		add_action( 'edited_' . Focus::TAXONOMY, array( self::class, 'on_saved' ), 20 );
	}

	/**
	 * Whether automatic descriptions are switched on globally (default: on).
	 */
	public static function enabled(): bool {
		return (bool) get_option( self::OPTION, true );
	}

	/**
	 * Whether one focus topic takes part (default: on).
	 *
	 * @param int $term_id Term.
	 */
	public static function enabled_for( int $term_id ): bool {
		return '0' !== (string) get_term_meta( $term_id, self::META_AUTO, true );
	}

	/**
	 * Whether the description was written by hand and must not be overwritten.
	 *
	 * @param int $term_id Term.
	 */
	public static function manual( int $term_id ): bool {
		return '1' === (string) get_term_meta( $term_id, self::META_MANUAL, true );
	}

	/**
	 * Whether new posts arrived since the last generation.
	 *
	 * @param int $term_id Term.
	 */
	public static function dirty( int $term_id ): bool {
		return '1' === (string) get_term_meta( $term_id, self::META_DIRTY, true );
	}

	/**
	 * Whether a term may be generated on this day. One generation per calendar day.
	 *
	 * @param int $last Last generation (Unix time, 0 = never).
	 * @param int $now  Now.
	 */
	public static function due( int $last, int $now ): bool {
		return 0 === $last || gmdate( 'Y-m-d', $last ) !== gmdate( 'Y-m-d', $now );
	}

	/**
	 * Whether this request writes the description of a term.
	 *
	 * @param int $term_id Term.
	 */
	public static function is_writing( int $term_id ): bool {
		return self::$writing === $term_id;
	}

	/**
	 * Marks terms as having new posts.
	 *
	 * @param int[] $term_ids Terms.
	 */
	public static function touch( array $term_ids ): void {
		foreach ( array_unique( array_map( 'intval', $term_ids ) ) as $term_id ) {
			if ( $term_id > 0 ) {
				update_term_meta( $term_id, self::META_DIRTY, '1' );
			}
		}
	}

	/**
	 * Marks the focus topics of a changed post as having a new entry.
	 *
	 * @param int    $object_id Object.
	 * @param mixed  $terms     Terms.
	 * @param mixed  $tt_ids    Term taxonomy ids.
	 * @param string $taxonomy  Taxonomy.
	 */
	public static function on_terms( $object_id, $terms, $tt_ids, $taxonomy ): void {
		if ( Focus::TAXONOMY !== $taxonomy ) {
			return;
		}
		$ids = array();
		foreach ( (array) $tt_ids as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', (int) $tt_id, Focus::TAXONOMY );
			if ( $term instanceof \WP_Term ) {
				$ids[] = (int) $term->term_id;
			}
		}
		if ( $ids ) {
			self::touch( $ids );
		}
	}

	/**
	 * Remembers the description before WordPress updates a term.
	 *
	 * @param int    $term_id  Term.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function remember( $term_id, $taxonomy ): void {
		if ( Focus::TAXONOMY !== $taxonomy ) {
			return;
		}
		$term = get_term( (int) $term_id, Focus::TAXONOMY );
		if ( $term instanceof \WP_Term ) {
			self::$before[ (int) $term_id ] = (string) $term->description;
		}
	}

	/**
	 * Keeps a description written by hand and reads the two switches of the term form.
	 *
	 * @param int $term_id Term.
	 */
	public static function on_saved( int $term_id ): void {
		if ( self::$writing === $term_id ) {
			unset( self::$before[ $term_id ] );
			return;
		}
		$term = get_term( $term_id, Focus::TAXONOMY );
		if ( ! $term instanceof \WP_Term ) {
			return;
		}
		$new = (string) $term->description;
		$old = self::$before[ $term_id ] ?? null;
		unset( self::$before[ $term_id ] );
		if ( null !== $old && $new !== $old ) {
			$manual = '' === trim( $new ) ? '0' : '1';
			update_term_meta( $term_id, self::META_MANUAL, $manual );
		} elseif ( isset( $_POST[ self::META_MANUAL ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the term form of WordPress checks its nonce.
			$manual = '1' === (string) wp_unslash( $_POST[ self::META_MANUAL ] ) ? '1' : '0'; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- flag only.
			update_term_meta( $term_id, self::META_MANUAL, $manual );
		}
		if ( isset( $_POST[ self::META_AUTO ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the term form of WordPress checks its nonce.
			$auto = '1' === (string) wp_unslash( $_POST[ self::META_AUTO ] ) ? '1' : '0'; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- flag only.
			update_term_meta( $term_id, self::META_AUTO, $auto );
		}
	}

	/**
	 * Plans the next nightly run when nothing is planned (about 04:20 UTC).
	 */
	public static function ensure_scheduled(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			$at = strtotime( 'tomorrow 04:20 UTC' );
			wp_schedule_single_event( $at ? $at : time() + DAY_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Nightly job: rewrites the descriptions with new posts, at most once per term and day.
	 *
	 * @param Provider|null $provider Model (tests); null uses the active connection.
	 * @param callable|null $clock    Returns seconds (tests).
	 * @return int Descriptions written.
	 */
	public static function run( ?Provider $provider = null, ?callable $clock = null ): int {
		self::ensure_scheduled();
		if ( ! self::enabled() ) {
			return 0;
		}
		$now   = null === $clock ? time() : (int) $clock();
		$terms = get_terms(
			array(
				'taxonomy'   => Focus::TAXONOMY,
				'hide_empty' => false,
			)
		);
		$done  = 0;
		$model = $provider;
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$id = (int) $term->term_id;
			if ( ! self::enabled_for( $id ) || ! self::dirty( $id ) || self::manual( $id ) ) {
				continue;
			}
			if ( ! self::due( (int) get_term_meta( $id, self::META_AT, true ), $now ) ) {
				continue;
			}
			$items = self::items( $id );
			if ( ! $items ) {
				continue;
			}
			try {
				$model = $model ?? Base::tiered( Registry::make(), 'routine' );
				$text  = self::generate( (string) $term->name, $items, $model );
			} catch ( \Throwable $e ) {
				break;
			}
			if ( '' === $text ) {
				continue;
			}
			if ( self::write( $id, $text, $now ) ) {
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Titles and short summaries of the newest posts of a focus topic.
	 *
	 * @param int $term_id Term.
	 * @return array<int,array{id:int,title:string,summary:string}>
	 */
	public static function items( int $term_id ): array {
		$ids = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'posts_per_page'         => self::MAX_POSTS,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'tax_query'              => array(
					array(
						'taxonomy' => Focus::TAXONOMY,
						'field'    => 'term_id',
						'terms'    => $term_id,
					),
				),
			)
		);
		$out = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$id      = (int) $id;
			$post    = get_post( $id );
			$title   = get_the_title( $id );
			$summary = (string) get_post_meta( $id, '_fc_summary', true );
			if ( '' === trim( $summary ) && $post ) {
				$summary = (string) $post->post_excerpt;
			}
			if ( '' === trim( $title ) && $post ) {
				$title = (string) $post->post_title;
			}
			if ( '' === trim( $title ) ) {
				continue;
			}
			$out[] = array(
				'id'      => $id,
				'title'   => trim( wp_strip_all_tags( $title ) ),
				'summary' => mb_substr( trim( wp_strip_all_tags( $summary ) ), 0, self::MAX_SUMMARY ),
			);
		}
		return $out;
	}

	/**
	 * Instruction for the model.
	 *
	 * @param string $language English name of the target language, e.g. "German".
	 */
	public static function system( string $language = '' ): string {
		$target = '' !== $language ? $language : 'the language of the site';
		return 'You are a news editor. Write a short, neutral description of a focus topic, a large subject such as a conflict or an election, from its recent entries. '
			. 'Use only the given titles and summaries and invent nothing. Write two or three complete sentences in ' . $target . '. '
			. 'Do not use lists, headings or quotations. Answer only as JSON following the schema.';
	}

	/**
	 * The question with titles and short summaries; never full texts.
	 *
	 * @param string                         $name  Focus topic name.
	 * @param array<int,array<string,mixed>> $items From items().
	 */
	public static function prompt( string $name, array $items ): string {
		$lines = array( 'Focus topic: ' . $name, '', 'Recent entries, newest first:' );
		foreach ( array_values( $items ) as $index => $item ) {
			$lines[] = ( $index + 1 ) . '. ' . trim( (string) ( $item['title'] ?? '' ) );
			if ( '' !== trim( (string) ( $item['summary'] ?? '' ) ) ) {
				$lines[] = '   ' . trim( (string) $item['summary'] );
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * JSON schema of the answer.
	 *
	 * @return array<string,mixed>
	 */
	public static function schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'description' => array( 'type' => 'string' ),
			),
			'required'             => array( 'description' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * One AI call and its cleaned text.
	 *
	 * @param string                         $name     Focus topic name.
	 * @param array<int,array<string,mixed>> $items    From items().
	 * @param Provider                       $provider Model.
	 */
	public static function generate( string $name, array $items, Provider $provider ): string {
		if ( ! $items ) {
			return '';
		}
		$answer = $provider->complete( self::system( Target::name() ), self::prompt( $name, $items ), self::schema() );
		return self::parse( $answer );
	}

	/**
	 * Plain text of an answer, at most three sentences.
	 *
	 * @param array<mixed> $answer Decoded JSON.
	 */
	public static function parse( array $answer ): string {
		foreach ( array( 'description', 'summary', 'text', 'beschreibung', 'zusammenfassung' ) as $key ) {
			if ( isset( $answer[ $key ] ) && is_scalar( $answer[ $key ] ) ) {
				return self::sentences( (string) $answer[ $key ] );
			}
		}
		if ( array_is_list( $answer ) && isset( $answer[0] ) && is_scalar( $answer[0] ) ) {
			return self::sentences( (string) $answer[0] );
		}
		return '';
	}

	/**
	 * Plain text with at most three complete sentences and a length limit.
	 *
	 * @param string $text Text.
	 */
	public static function sentences( string $text ): string {
		$text = trim( wp_strip_all_tags( $text ) );
		if ( '' === $text ) {
			return '';
		}
		$units = Text::sentence_units( $text, Target::code() );
		if ( ! $units ) {
			return '';
		}
		$out = trim( implode( ' ', array_map( 'trim', array_slice( $units, 0, self::MAX_SENTENCES ) ) ) );
		return mb_substr( $out, 0, self::MAX_TEXT );
	}

	/**
	 * Writes the description and remembers it as the automatic baseline.
	 *
	 * @param int    $term_id Term.
	 * @param string $text    Description.
	 * @param int    $now     Time.
	 */
	public static function write( int $term_id, string $text, int $now ): bool {
		self::$writing = $term_id;
		try {
			$result = wp_update_term( $term_id, Focus::TAXONOMY, array( 'description' => $text ) );
		} finally {
			self::$writing = 0;
		}
		unset( self::$before[ $term_id ] );
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $result ) ) {
			return false;
		}
		update_term_meta( $term_id, self::META_BASE, $text );
		update_term_meta( $term_id, self::META_MANUAL, '0' );
		delete_term_meta( $term_id, self::META_DIRTY );
		update_term_meta( $term_id, self::META_AT, (string) $now );
		return true;
	}
}
