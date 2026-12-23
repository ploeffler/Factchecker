<?php
/**
 * WP-CLI command for the source-quality measurement on the confirmed test set.
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

use Factchecker\Sources\SourcePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the measurement and stores it for the statistics page.
 */
final class SourceQualityCommand {

	public const COMMAND = 'factchecker sources-quality';

	/**
	 * Registers the command when WP-CLI is active.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( self::COMMAND, array( self::class, 'cli' ) );
		}
	}

	/**
	 * Measures the source evaluation on a confirmed test set and stores the result.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : JSON file with confirmed results ({ergebnisse: [...]}) or a plain list.
	 *
	 * [--min=<n>]
	 * : Confirmed claims per source before a rate is shown. Default 20.
	 *
	 * [--reliability=<file>]
	 * : JSON map source => normal|secured. Default: reliability of this site's sources.
	 *
	 * [--no-save]
	 * : Print only, do not store the result for the statistics page.
	 *
	 * ## EXAMPLES
	 *
	 *     wp factchecker sources-quality tests/faktencheck/ergebnis.json
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Named arguments.
	 */
	public static function cli( array $args, array $assoc_args ): void {
		$file = (string) ( $args[0] ?? '' );
		if ( '' === $file || ! is_readable( $file ) ) {
			\WP_CLI::error( 'File missing or not readable: ' . $file );
		}
		$results = self::read_results( $file );
		$min     = isset( $assoc_args['min'] ) ? max( 1, (int) $assoc_args['min'] ) : SourceQuality::MIN;
		$map     = isset( $assoc_args['reliability'] ) ? self::read_reliability( (string) $assoc_args['reliability'] ) : self::site_reliability();
		try {
			$out = SourceQuality::from_results( $results, $map, $min );
		} catch ( \InvalidArgumentException $e ) {
			\WP_CLI::error( $e->getMessage() );
			return;
		}
		foreach ( SourceQuality::by_reliability( $out['rows'], $min ) as $sum ) {
			\WP_CLI::line(
				sprintf(
					'%s: %d sources, %d claims, %s hit rate',
					$sum['reliability'],
					$sum['sources'],
					$sum['claims'],
					null === $sum['hit_rate'] ? 'too little data' : number_format( $sum['hit_rate'] * 100, 1 ) . ' %'
				)
			);
		}
		\WP_CLI::line( sprintf( '%d confirmed, %d skipped, %d claims, minimum %d claims per source', $out['confirmed'], $out['skipped'], $out['claims'], $min ) );
		foreach ( $out['rows'] as $row ) {
			\WP_CLI::line(
				sprintf(
					"%s\t%s\t%d\t%d\t%d\t%d\t%s",
					$row['source'],
					$row['reliability'],
					$row['claims'],
					$row['gedeckt'],
					$row['teilweise'],
					$row['nicht belegbar'],
					null === $row['hit_rate'] ? '-' : number_format( $row['hit_rate'] * 100, 1 ) . ' %'
				)
			);
		}
		if ( ! isset( $assoc_args['no-save'] ) ) {
			SourceQuality::save(
				$out['rows'],
				array(
					'file'      => $file,
					'sha256'    => (string) hash_file( 'sha256', $file ),
					'min'       => $min,
					'confirmed' => $out['confirmed'],
					'skipped'   => $out['skipped'],
					'claims'    => $out['claims'],
				)
			);
			\WP_CLI::success( 'Stored for the statistics page.' );
			return;
		}
		\WP_CLI::success( 'Not stored (--no-save).' );
	}

	/**
	 * Results of a JSON file: the key "ergebnisse" or a plain list.
	 *
	 * @param string $file Path.
	 * @return array<int,array<string,mixed>>
	 */
	private static function read_results( string $file ): array {
		try {
			$data = json_decode( (string) file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local test-set file.
		} catch ( \JsonException $e ) {
			\WP_CLI::error( 'No valid JSON in ' . $file . ': ' . $e->getMessage() );
			return array();
		}
		if ( is_array( $data ) && isset( $data['ergebnisse'] ) && is_array( $data['ergebnisse'] ) ) {
			return array_values( $data['ergebnisse'] );
		}
		if ( is_array( $data ) && array_is_list( $data ) ) {
			return $data;
		}
		\WP_CLI::error( 'Expected "ergebnisse" or a list in ' . $file );
		return array();
	}

	/**
	 * Reliability map from a JSON file.
	 *
	 * @param string $file Path.
	 * @return array<string,string>
	 */
	private static function read_reliability( string $file ): array {
		if ( ! is_readable( $file ) ) {
			\WP_CLI::error( 'File missing or not readable: ' . $file );
		}
		try {
			$data = json_decode( (string) file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local test-set file.
		} catch ( \JsonException $e ) {
			\WP_CLI::error( 'No valid JSON in ' . $file . ': ' . $e->getMessage() );
			return array();
		}
		return is_array( $data ) ? array_map( 'strval', array_filter( $data, 'is_scalar' ) ) : array();
	}

	/**
	 * Reliability of the sources of this site, by their host.
	 *
	 * @return array<string,string>
	 */
	private static function site_reliability(): array {
		$sources = array();
		$posts   = get_posts(
			array(
				'post_type'      => SourcePostType::NAME,
				'post_status'    => 'any',
				'posts_per_page' => -1,
			)
		);
		foreach ( $posts as $post ) {
			$sources[] = array(
				'url'         => (string) get_post_meta( $post->ID, 'fc_site_url', true ),
				'feed_url'    => (string) get_post_meta( $post->ID, 'fc_feed_url', true ),
				'reliability' => (string) get_post_meta( $post->ID, 'fc_reliability', true ),
			);
		}
		return SourceQuality::reliability_map( $sources );
	}
}
