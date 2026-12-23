<?php
/**
 * Shows a post only once across the query blocks of the front page.
 *
 * Query blocks of the start page take part when their additional CSS class
 * contains Dedupe::MARKER. The first participating block that renders a post
 * keeps it; later blocks leave it out and fill their free places with the next
 * matching posts of their own query. Unmarked queries, the archives and the
 * search stay untouched.
 *
 * @package Factchecker
 */

namespace Factchecker\Display;

defined( 'ABSPATH' ) || exit;

/**
 * Shared list of the posts that the query blocks of the front page have shown.
 */
final class Dedupe {

	public const OPTION  = 'factchecker_display_dedupe';
	public const MARKER  = 'fc-dedupe';
	public const CONTEXT = 'factcheckerDedupe';

	/** @var int[] Posts that participating blocks have rendered in this request. */
	private static array $shown = array();

	/**
	 * Hooks the query and the output of the query blocks.
	 */
	public static function register(): void {
		add_filter( 'render_block_context', array( self::class, 'context' ), 10, 3 );
		add_filter( 'query_loop_block_query_vars', array( self::class, 'query_vars' ), 10, 2 );
		add_filter( 'render_block', array( self::class, 'collect' ), 10, 2 );
	}

	/**
	 * Whether the feature is switched on.
	 */
	public static function enabled(): bool {
		return (bool) get_option( self::OPTION, false );
	}

	/**
	 * Cleans the setting.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function sanitize( $value ): bool {
		return ! empty( $value );
	}

	/**
	 * Posts that participating blocks have shown in this request.
	 *
	 * @return int[]
	 */
	public static function shown(): array {
		return self::$shown;
	}

	/**
	 * Adds posts to the list, for example from the own query of [factchecker_events].
	 *
	 * @param int[] $ids Post ids.
	 */
	public static function remember( array $ids ): void {
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! in_array( $id, self::$shown, true ) ) {
				self::$shown[] = $id;
			}
		}
	}

	/**
	 * Forgets the list of shown posts.
	 */
	public static function reset(): void {
		self::$shown = array();
	}

	/**
	 * Hands the mark of a participating query block down to its inner blocks, so
	 * they can apply it to their own query.
	 *
	 * @param array<string,mixed> $context      Context of the inner block.
	 * @param mixed               $block        Inner block.
	 * @param mixed               $parent_block Parent block.
	 * @return array<string,mixed>
	 */
	public static function context( $context, $block = null, $parent_block = null ) {
		if ( is_array( $context ) && self::participates( $parent_block ) ) {
			$context[ self::CONTEXT ] = true;
		}
		return $context;
	}

	/**
	 * Leaves the posts of earlier participating blocks out of a query.
	 *
	 * @param array<string,mixed> $query Query vars of a query block.
	 * @param mixed               $block Block.
	 * @return array<string,mixed>
	 */
	public static function query_vars( $query, $block = null ) {
		if ( ! is_array( $query ) ) {
			return $query;
		}
		return self::exclude( $query, self::participates( $block ) ? self::$shown : array() );
	}

	/**
	 * Adds posts to post__not_in.
	 *
	 * @param array<string,mixed> $query Query vars.
	 * @param int[]               $ids   Posts to leave out.
	 * @return array<string,mixed>
	 */
	public static function exclude( array $query, array $ids ): array {
		if ( array() === $ids ) {
			return $query;
		}
		$not_in                = isset( $query['post__not_in'] ) ? (array) $query['post__not_in'] : array();
		$query['post__not_in'] = array_values( array_unique( array_merge( array_map( 'intval', $not_in ), array_map( 'intval', $ids ) ) ) );
		return $query;
	}

	/**
	 * Whether a block takes part: the feature is on, this is the start page and
	 * the block is a query block with the mark or an inner block of one.
	 *
	 * @param mixed $block Block (WP_Block in WordPress).
	 */
	public static function participates( $block ): bool {
		if ( ! self::enabled() || ! is_front_page() ) {
			return false;
		}
		if ( self::marked( self::parsed( $block ) ) ) {
			return true;
		}
		return is_object( $block ) && isset( $block->context ) && is_array( $block->context ) && ! empty( $block->context[ self::CONTEXT ] );
	}

	/**
	 * Collects the posts that a participating block has rendered.
	 *
	 * @param string $html  Rendered block.
	 * @param mixed  $block Block.
	 */
	public static function collect( $html, $block = null ): string {
		$html = (string) $html;
		if ( '' !== trim( $html ) && self::participates( $block ) ) {
			self::remember( self::rendered( $html ) );
		}
		return $html;
	}

	/**
	 * Ids of the posts in the markup of a rendered block.
	 *
	 * @param string $html Markup.
	 * @return int[]
	 */
	public static function rendered( string $html ): array {
		$ids = array();
		if ( preg_match_all( '/class="([^"]*)"/', $html, $attributes ) ) {
			foreach ( $attributes[1] as $value ) {
				foreach ( (array) preg_split( '/\s+/', (string) $value ) as $class ) {
					if ( preg_match( '/^post-(\d+)$/', (string) $class, $match ) ) {
						$ids[] = (int) $match[1];
					}
				}
			}
		}
		if ( preg_match_all( '/id="post-(\d+)"/', $html, $matches ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $matches[1] ) );
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Parsed block array of a WP_Block or of the array that render_block passes.
	 *
	 * @param mixed $block Block.
	 * @return array<string,mixed>
	 */
	private static function parsed( $block ): array {
		if ( is_object( $block ) && isset( $block->parsed_block ) && is_array( $block->parsed_block ) ) {
			return $block->parsed_block;
		}
		return is_array( $block ) ? $block : array();
	}

	/**
	 * Whether the parsed block is a query block with the mark in its additional CSS class.
	 *
	 * @param array<string,mixed> $block Parsed block.
	 */
	public static function marked( array $block ): bool {
		if ( 'core/query' !== (string) ( $block['blockName'] ?? '' ) ) {
			return false;
		}
		$attrs   = (array) ( $block['attrs'] ?? array() );
		$classes = (array) preg_split( '/\s+/', trim( (string) ( $attrs['className'] ?? '' ) ) );
		return in_array( self::MARKER, $classes, true );
	}
}
