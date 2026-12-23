<?php
/**
 * W9: where the featured images come from (source, Commons, AI, focus, default), estimated cost per AI image.
 * Pure counting from the image rows; the query only reads the posts and their image meta, nothing new is stored.
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

use Factchecker\Connections\Repository;
use Factchecker\Connections\StatusStore;
use Factchecker\Publish\Image\Fal;
use Factchecker\Publish\Image\OpenAIImage;
use Factchecker\Publish\Images;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own read of the post table, no object cache layer.

/**
 * Image shares and estimated cost.
 */
final class Pictures {

	/**
	 * Kinds of featured images; "other" is a picture set by hand.
	 */
	public const KINDS = array( 'source', 'commons', 'ai', 'focus', 'default', 'other', 'none' );

	/**
	 * Most posts read for one evaluation.
	 */
	public const LIMIT = 5000;

	/**
	 * Price of one image from the nested map provider => model => USD.
	 *
	 * @param array<string,array<string,float>> $prices   Prices.
	 * @param string                            $provider Driver id.
	 * @param string                            $model    Model.
	 */
	private static function price( array $prices, string $provider, string $model ): ?float {
		if ( isset( $prices[ $provider ][ $model ] ) && is_numeric( $prices[ $provider ][ $model ] ) ) {
			return (float) $prices[ $provider ][ $model ];
		}
		if ( isset( $prices[ $provider ][''] ) && is_numeric( $prices[ $provider ][''] ) ) {
			return (float) $prices[ $provider ][''];
		}
		return null;
	}

	/**
	 * Shares and estimated cost.
	 *
	 * @param array<int,array<string,mixed>>    $images Rows: kind, provider, model.
	 * @param array<string,array<string,float>> $prices Prices per provider and model, see prices().
	 * @return array<string,mixed> total, kinds, shares (null below the minimum), ai (images, known, unknown, cost, per_image), providers.
	 */
	public static function figures( array $images, array $prices = array() ): array {
		$kinds     = array_fill_keys( self::KINDS, 0 );
		$total     = 0;
		$ai        = array(
			'images'    => 0,
			'known'     => 0,
			'unknown'   => 0,
			'cost'      => 0.0,
			'per_image' => null,
		);
		$providers = array();
		foreach ( $images as $image ) {
			$kind = (string) ( $image['kind'] ?? '' );
			$kind = in_array( $kind, self::KINDS, true ) ? $kind : 'other';
			++$kinds[ $kind ];
			++$total;
			if ( 'ai' !== $kind ) {
				continue;
			}
			$provider = (string) ( $image['provider'] ?? '' );
			$model    = (string) ( $image['model'] ?? '' );
			$key      = $provider . '|' . $model;
			++$ai['images'];
			$providers[ $key ] ??= array(
				'provider' => $provider,
				'model'    => $model,
				'images'   => 0,
				'known'    => 0,
				'cost'     => 0.0,
			);
			++$providers[ $key ]['images'];
			$price = self::price( $prices, $provider, $model );
			if ( null === $price ) {
				++$ai['unknown'];
				continue;
			}
			++$ai['known'];
			$ai['cost'] += $price;
			++$providers[ $key ]['known'];
			$providers[ $key ]['cost'] += $price;
		}
		$enough = $total >= Report::min();
		$shares = array();
		foreach ( $kinds as $kind => $n ) {
			$shares[ $kind ] = $enough ? $n / $total : null;
		}
		$ai['cost']      = $ai['known'] > 0 ? $ai['cost'] : null;
		$ai['per_image'] = $ai['known'] > 0 ? $ai['cost'] / $ai['known'] : null;
		$list            = array_values( $providers );
		usort(
			$list,
			static fn( array $a, array $b ): int => ( $b['images'] <=> $a['images'] ) ?: strcasecmp( (string) $a['provider'], (string) $b['provider'] )
		);
		return array(
			'total'     => $total,
			'kinds'     => $kinds,
			'shares'    => $shares,
			'ai'        => $ai,
			'providers' => $list,
		);
	}

	/**
	 * Published posts of a period with the kind of their featured image.
	 *
	 * @param int $from Unix time.
	 * @param int $to   Unix time.
	 * @return array<int,array<string,mixed>> kind, provider, model.
	 */
	public static function rows( int $from, int $to ): array {
		global $wpdb;
		$posts  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, pm.meta_value AS thumb FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_thumbnail_id' WHERE p.post_type = 'post' AND p.post_status = 'publish' AND p.post_date_gmt >= %s AND p.post_date_gmt < %s ORDER BY p.ID DESC LIMIT %d",
				gmdate( 'Y-m-d H:i:s', $from ),
				gmdate( 'Y-m-d H:i:s', $to ),
				self::LIMIT
			)
		);
		$thumbs = array_values( array_filter( array_map( static fn( $post ): int => (int) $post->thumb, $posts ) ) );
		if ( $thumbs ) {
			update_meta_cache( 'post', $thumbs );
		}
		$out = array();
		foreach ( $posts as $post ) {
			$thumb = (int) $post->thumb;
			if ( $thumb <= 0 ) {
				$out[] = array(
					'kind'     => 'none',
					'provider' => '',
					'model'    => '',
				);
				continue;
			}
			$kind = (string) get_post_meta( $thumb, Images::META, true );
			if ( '' === $kind ) {
				$kind = Images::is_default( $thumb ) ? 'default' : 'other';
			}
			$out[] = array(
				'kind'     => $kind,
				'provider' => (string) get_post_meta( $thumb, '_fc_image_provider', true ),
				'model'    => (string) get_post_meta( $thumb, '_fc_image_model', true ),
			);
		}
		return $out;
	}

	/**
	 * Remembered prices per provider and model; no request is made. An unknown price stays empty.
	 *
	 * @return array<string,array<string,float>>
	 */
	public static function prices(): array {
		$out = array();
		foreach ( Repository::all() as $connection ) {
			if ( 'openai-image' === $connection->driver ) {
				$out['openai-image'][ $connection->get( 'model', OpenAIImage::MODEL ) ] = OpenAIImage::PRICE;
			}
			if ( 'fal' === $connection->driver ) {
				$meta  = StatusStore::meta( $connection->id );
				$model = Fal::model( $connection );
				if ( isset( $meta['price'], $meta['price_model'] ) && $meta['price_model'] === $model && is_numeric( $meta['price'] ) ) {
					$out['fal'][ $model ] = (float) $meta['price'] * Fal::megapixels( $connection );
				}
			}
		}
		return $out;
	}
}
