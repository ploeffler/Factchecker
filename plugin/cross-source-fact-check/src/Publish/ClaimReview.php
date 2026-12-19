<?php
/**
 * schema.org ClaimReview (JSON-LD) for event posts: one review per checked
 * claim, with the rating as a number and its label, and the source articles
 * as the places where the claim appeared.
 *
 * The claims are stored with the post when it is published, so the page
 * head needs no extra queries. Posts from before 1.1 get them on their
 * first view.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Check\Rating;
use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and prints the ClaimReview markup.
 */
final class ClaimReview {

	public const OPTION   = 'factchecker_claimreview';
	public const META     = '_fc_claimreview';
	private const VERSION = 1;

	/**
	 * Rating scale: worst 1 (contradictory) to best 4 (officially confirmed).
	 * Claims that cannot be checked get no review.
	 */
	public const SCALE = array(
		'contradictory' => 1,
		'single'        => 2,
		'multiple'      => 3,
		'official'      => 4,
	);

	/**
	 * Hooks the output.
	 */
	public static function register(): void {
		add_action( 'wp_head', array( self::class, 'print' ), 20 );
	}

	/**
	 * Whether the markup is switched on.
	 */
	public static function enabled(): bool {
		return (bool) get_option( self::OPTION, true );
	}

	/**
	 * Compact claims to store with a post: only checked events, only claims
	 * with a rating on the scale, only evidence with an address.
	 *
	 * @param array<string,mixed> $data Event data from Publisher::data().
	 * @return array{v:int,claims:array<int,array<string,mixed>>}
	 */
	public static function claims( array $data ): array {
		$claims = array();
		if ( 'checked' === ( $data['status'] ?? '' ) ) {
			foreach ( (array) ( $data['claims'] ?? array() ) as $claim ) {
				$text = trim( (string) ( $claim['text'] ?? '' ) );
				if ( '' === $text || ! isset( self::SCALE[ $claim['rating'] ?? '' ] ) ) {
					continue;
				}
				$appearance = array();
				foreach ( (array) ( $claim['evidence'] ?? array() ) as $e ) {
					$url = (string) ( $e['url'] ?? '' );
					if ( '' === $url || isset( $appearance[ $url ] ) || ! in_array( $e['stance'] ?? '', array( 'stuetzt', 'widerspricht' ), true ) ) {
						continue;
					}
					$appearance[ $url ] = array(
						'url'       => $url,
						'publisher' => (string) ( $e['publisher'] ?? '' ),
					);
				}
				$claims[] = array(
					'text'       => $text,
					'rating'     => (string) $claim['rating'],
					'appearance' => array_values( $appearance ),
				);
			}
		}
		return array(
			'v'      => self::VERSION,
			'claims' => $claims,
		);
	}

	/**
	 * JSON-LD document for stored claims.
	 *
	 * @param array<int,array<string,mixed>> $claims  Claims from claims().
	 * @param array<string,string>           $context url, date_published, date_modified, language, site_name, site_url.
	 * @return array<string,mixed> Empty if there is nothing to review.
	 */
	public static function graph( array $claims, array $context ): array {
		$author = array(
			'@type' => 'Organization',
			'name'  => (string) $context['site_name'],
			'url'   => (string) $context['site_url'],
		);
		$nodes  = array();
		foreach ( $claims as $claim ) {
			if ( ! isset( self::SCALE[ $claim['rating'] ] ) ) {
				continue;
			}
			$item = array( '@type' => 'Claim' );
			foreach ( (array) $claim['appearance'] as $a ) {
				$work = array(
					'@type' => 'CreativeWork',
					'url'   => (string) $a['url'],
				);
				if ( '' !== (string) $a['publisher'] ) {
					$work['author'] = array(
						'@type' => 'Organization',
						'name'  => (string) $a['publisher'],
					);
				}
				$item['appearance'][] = $work;
			}
			if ( ! empty( $item['appearance'] ) ) {
				$item['firstAppearance'] = $item['appearance'][0];
			}
			$node = array(
				'@type'         => 'ClaimReview',
				'url'           => (string) $context['url'],
				'claimReviewed' => (string) $claim['text'],
				'itemReviewed'  => $item,
				'author'        => $author,
				'datePublished' => (string) $context['date_published'],
				'reviewRating'  => array(
					'@type'         => 'Rating',
					'ratingValue'   => self::SCALE[ $claim['rating'] ],
					'bestRating'    => max( self::SCALE ),
					'worstRating'   => min( self::SCALE ),
					'alternateName' => Rating::label( (string) $claim['rating'] ),
				),
			);
			if ( '' !== (string) ( $context['date_modified'] ?? '' ) ) {
				$node['dateModified'] = (string) $context['date_modified'];
			}
			if ( '' !== (string) ( $context['image'] ?? '' ) ) {
				$node['image'] = (string) $context['image'];
			}
			if ( '' !== (string) ( $context['language'] ?? '' ) ) {
				$node['inLanguage'] = (string) $context['language'];
			}
			$nodes[] = $node;
		}
		if ( ! $nodes ) {
			return array();
		}
		return array(
			'@context' => 'https://schema.org',
			'@graph'   => $nodes,
		);
	}

	/**
	 * Script tag for a JSON-LD document; "<" and ">" are escaped so the
	 * content cannot end the tag.
	 *
	 * @param array<string,mixed> $graph JSON-LD document.
	 */
	public static function script( array $graph ): string {
		if ( ! $graph ) {
			return '';
		}
		$json = json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- the flags matter, wp_json_encode() passes them on unchanged.
		return false === $json ? '' : '<script type="application/ld+json" class="factchecker-claimreview">' . $json . "</script>\n";
	}

	/**
	 * Stores the claims with a post.
	 *
	 * @param int                 $post_id Post id.
	 * @param array<string,mixed> $data    Event data.
	 */
	public static function save( int $post_id, array $data ): void {
		update_post_meta( $post_id, self::META, wp_slash( (string) wp_json_encode( self::claims( $data ) ) ) );
	}

	/**
	 * Stored claims of a post, built from its event if missing.
	 *
	 * @param int $post_id Post id.
	 * @return array<int,array<string,mixed>>
	 */
	public static function stored( int $post_id ): array {
		$stored = json_decode( (string) get_post_meta( $post_id, self::META, true ), true );
		if ( is_array( $stored ) && self::VERSION === ( $stored['v'] ?? 0 ) ) {
			return (array) $stored['claims'];
		}
		$event = Store::event( (int) get_post_meta( $post_id, '_fc_event_id', true ) );
		if ( ! $event || (int) $event->post_id !== $post_id ) {
			// Older posts of a running story: their claims are no longer known.
			update_post_meta( $post_id, self::META, wp_slash( (string) wp_json_encode( self::claims( array() ) ) ) );
			return array();
		}
		$data = Publisher::data( $event );
		self::save( $post_id, $data );
		return self::claims( $data )['claims'];
	}

	/**
	 * Prints the markup on the page of a published event post.
	 */
	public static function print(): void {
		if ( ! self::enabled() || ! is_singular( 'post' ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! get_post_meta( $post->ID, '_fc_event_id', true ) ) {
			return;
		}
		$graph = self::graph(
			self::stored( $post->ID ),
			array(
				'url'            => (string) get_permalink( $post ),
				'date_published' => (string) get_post_time( 'c', false, $post ),
				'date_modified'  => (string) get_post_modified_time( 'c', false, $post ),
				'language'       => (string) get_bloginfo( 'language' ),
				'site_name'      => (string) get_bloginfo( 'name' ),
				'site_url'       => (string) home_url( '/' ),
				'image'          => Images::url( $post->ID ),
			)
		);
		/**
		 * Filters the ClaimReview JSON-LD of an event post. Return an empty array to print nothing.
		 *
		 * @param array<string,mixed> $graph JSON-LD document.
		 * @param \WP_Post            $post  Post.
		 */
		$graph = (array) apply_filters( 'factchecker_claimreview', $graph, $post );
		echo self::script( $graph ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with <, > and & escaped.
	}
}
