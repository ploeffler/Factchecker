<?php
/**
 * Display of the claim statuses (issue #251, package 251-A): four symbols with
 * colour, the label always written out, the summary at the top of the block and
 * the fixed rules behind the badges.
 *
 * @package Factchecker
 */

namespace {
	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}
	if ( ! function_exists( 'get_post_meta' ) ) {
		function get_post_meta( $post, $key = '', $single = false ) {
			return '';
		}
	}
	if ( ! function_exists( 'wp_date' ) ) {
		function wp_date( $format, $time = null ) {
			return gmdate( $format, (int) ( $time ?? time() ) );
		}
	}
}

namespace Factchecker\Tests {

	use Factchecker\Check\ClaimStatus;
	use Factchecker\Fetch\Tier;
	use Factchecker\Publish\Publisher;
	use Factchecker\Publish\Renderer;
	use PHPUnit\Framework\TestCase;

	/**
	 * Database stand-in for one stored check.
	 */
	final class RendererStatusFakeWpdb {

		public string $prefix = 'wp_';

		/**
		 * Hands the statement back unchanged; the arguments do not matter here.
		 *
		 * @param string $query Statement.
		 * @param mixed  ...$args Arguments.
		 */
		public function prepare( string $query, ...$args ): string {
			return $query;
		}

		/**
		 * Rows of the stored articles, claims, check and reviews.
		 *
		 * @param string $query Statement.
		 * @return array<int,mixed>
		 */
		public function get_results( $query ) {
			if ( str_contains( (string) $query, 'wp_fc_articles' ) ) {
				return array(
					array(
						'id'            => 1,
						'source_id'     => 11,
						'publisher'     => 'a.at',
						'url'           => 'https://a.at/1',
						'title'         => 'Unfall am Bahnhof',
						'text'          => 'Der Zug entgleiste am Bahnhof.',
						'text_origin'   => 'rss',
						'fetch_status'  => 'ok',
						'image_url'     => '',
						'categories'    => '',
						'published_at'  => 1700000000,
						'first_seen_at' => 1700000000,
					),
					array(
						'id'            => 2,
						'source_id'     => 12,
						'publisher'     => 'b.at',
						'url'           => 'https://b.at/1',
						'title'         => 'Zug steht still',
						'text'          => 'Der Zug entgleiste am Bahnhof.',
						'text_origin'   => 'rss',
						'fetch_status'  => 'ok',
						'image_url'     => '',
						'categories'    => '',
						'published_at'  => 1700000000,
						'first_seen_at' => 1700000000,
					),
				);
			}
			if ( str_contains( (string) $query, 'wp_fc_claims' ) ) {
				return array(
					(object) array(
						'id'       => 7,
						'event_id' => 1,
						'position' => 0,
						'claim'    => 'Die Stadt sollte mehr Bäume pflanzen.',
						'kind'     => 'meinung',
						'rating'   => 'unverifiable',
						'flags'    => '',
						'evidence' => array(),
					),
				);
			}
			if ( str_contains( (string) $query, 'wp_fc_checks' ) ) {
				return array(
					(object) array(
						'id'      => 5,
						'details' => (string) json_encode( array() ),
					),
				);
			}
			return array();
		}
	}

	final class RendererStatusTest extends TestCase {

		/**
		 * Event data with two independent full-text sources.
		 *
		 * @param array<int,array<string,mixed>> $claims Claims.
		 * @param array<string,mixed>            $over   Overrides.
		 * @return array<string,mixed>
		 */
		private static function data( array $claims, array $over = array() ): array {
			return $over + array(
				'status'  => 'checked',
				'body'    => 'Der Zug entgleiste am Bahnhof.',
				'check'   => array(
					'date'    => 1700000000,
					'sources' => 2,
					'model'   => 'mock',
					'rules'   => '1.17.1',
				),
				'sources' => array(
					array(
						'key'       => 'a.at',
						'publisher' => 'a.at',
						'tier'      => Tier::FULL,
						'secured'   => false,
						'count'     => 1,
					),
					array(
						'key'       => 'b.at',
						'publisher' => 'b.at',
						'tier'      => Tier::FULL,
						'secured'   => false,
						'count'     => 1,
					),
				),
				'claims'  => $claims,
			);
		}

		/**
		 * Claim with a status but without evidence, as the renderer receives it from
		 * the stored review.
		 *
		 * @param string              $status Status key.
		 * @param array<string,mixed> $over   Overrides.
		 * @return array<string,mixed>
		 */
		private static function claim( string $status, array $over = array() ): array {
			return $over + array(
				'text'   => 'Der Zug entgleiste am Bahnhof.',
				'status' => $status,
				'rating' => '',
			);
		}

		/**
		 * Evidence with a quote.
		 *
		 * @param string $source Source key.
		 * @param string $stance Stored stance.
		 * @param string $quote  Quote.
		 * @return array<string,string>
		 */
		private static function evidence( string $source, string $stance, string $quote ): array {
			return array(
				'source'    => $source,
				'stance'    => $stance,
				'quote'     => $quote,
				'publisher' => $source,
			);
		}

		/**
		 * The summary paragraph of a rendered block.
		 *
		 * @param string $html Rendered block.
		 */
		private function summary( string $html ): string {
			$this->assertSame( 1, preg_match( '/<p class="fc-summary">.*?<\/p>/s', $html, $match ), 'the block carries a summary' );
			return $match[0];
		}

		/**
		 * Row of the first claim in the evidence matrix.
		 *
		 * @param string $html Rendered block.
		 */
		private function claim_row( string $html ): string {
			$this->assertSame( 1, preg_match( '/<tr><th scope="row">.*?<\/th>/s', $html, $match ), 'the matrix carries the claim' );
			return $match[0];
		}

		public function test_the_ampel_has_four_symbols_with_colour(): void {
			$symbols = array();
			foreach ( Renderer::AMPEL as $status => $display ) {
				$this->assertContains( $status, ClaimStatus::KEYS, 'every Ampel entry belongs to a status' );
				$this->assertCount( 3, $display, 'symbol, colour and background colour' );
				$symbols[] = $display[0];
			}
			$this->assertEqualsCanonicalizing( array( '✓', '◐', '✕', '?' ), array_values( array_unique( $symbols ) ), 'exactly four symbols' );

			$this->assertSame( array( '✓', '--fc-official', '--fc-official-bg' ), Renderer::AMPEL[ ClaimStatus::COVERED ] );
			$this->assertSame( array( '◐', '--fc-single', '--fc-single-bg' ), Renderer::AMPEL[ ClaimStatus::PARTIAL ] );
			$this->assertSame( array( '✕', '--fc-contradictory', '--fc-contradictory-bg' ), Renderer::AMPEL[ ClaimStatus::CONTRADICTED ] );
			$this->assertSame( array( '✕', '--fc-contradictory', '--fc-contradictory-bg' ), Renderer::AMPEL[ ClaimStatus::CONFLICTING ] );
			$this->assertSame( array( '?', '--fc-neutral', '--fc-neutral-bg' ), Renderer::AMPEL[ ClaimStatus::UNVERIFIABLE ] );
			$this->assertSame( array( '?', '--fc-neutral', '--fc-neutral-bg' ), Renderer::AMPEL[ ClaimStatus::PENDING ] );
		}

		public function test_the_badge_names_the_status_so_the_colour_is_never_alone(): void {
			foreach ( ClaimStatus::KEYS as $status ) {
				$badge = Renderer::status_badge( $status );
				$this->assertStringContainsString( Renderer::AMPEL[ $status ][0], $badge, 'symbol of ' . $status );
				$this->assertStringContainsString( ClaimStatus::label( $status ), $badge, 'written label of ' . $status );
				$this->assertStringContainsString( 'color:var(' . Renderer::AMPEL[ $status ][1] . ')', $badge, 'colour of ' . $status );
				$this->assertStringContainsString( 'background:var(' . Renderer::AMPEL[ $status ][2] . ')', $badge, 'background of ' . $status );
			}
			$this->assertStringContainsString( ClaimStatus::label( ClaimStatus::PENDING ), Renderer::status_badge( '' ), 'empty while the check runs' );
			$this->assertStringContainsString( ClaimStatus::label( ClaimStatus::UNVERIFIABLE ), Renderer::status_badge( 'unbekannt' ), 'unknown status' );
		}

		public function test_summary_sits_at_the_top_of_the_block_and_counts_the_four_statuses(): void {
			$claims = array_merge(
				array_fill( 0, 4, self::claim( ClaimStatus::COVERED ) ),
				array( self::claim( ClaimStatus::PARTIAL ) ),
				array_fill( 0, 2, self::claim( ClaimStatus::UNVERIFIABLE ) )
			);
			$html    = Renderer::render( self::data( $claims ) );
			$summary = $this->summary( $html );

			$this->assertStringContainsString( '<div class="fc-report"><p class="fc-summary">', $html, 'the summary is the first part of the block' );
			$this->assertStringContainsString( '7 claims:', $summary );
			foreach ( array( '4 Covered', '1 Partially covered', '0 Contradicted', '2 Not verifiable' ) as $part ) {
				$this->assertStringContainsString( $part, $summary );
			}
			$this->assertSame( 4, substr_count( $summary, 'class="fc-badge fc-status"' ), 'one badge per status' );
			foreach ( array( '✓', '◐', '✕', '?' ) as $symbol ) {
				$this->assertStringContainsString( $symbol, $summary );
			}
		}

		public function test_pending_claims_get_their_own_count_instead_of_a_partial_status(): void {
			$claims  = array( self::claim( ClaimStatus::PENDING ), self::claim( ClaimStatus::PENDING ) );
			$summary = $this->summary( Renderer::render( self::data( $claims, array( 'status' => 'pending', 'pending' => true ) ) ) );

			$this->assertStringContainsString( '2 Pending', $summary );
			$this->assertSame( 5, substr_count( $summary, 'class="fc-badge fc-status"' ), 'the four statuses plus pending' );
		}

		public function test_status_comes_from_the_rules_when_nothing_is_stored(): void {
			$covered = array(
				'text'     => 'Der Zug entgleiste am Bahnhof.',
				'rating'   => 'multiple',
				'evidence' => array(
					self::evidence( 'a.at', 'stuetzt', 'Der Zug entgleiste am Bahnhof.' ),
					self::evidence( 'b.at', 'stuetzt', 'Der Zug entgleiste am Bahnhof.' ),
				),
			);
			$this->assertStringContainsString( '1 Covered', $this->summary( Renderer::render( self::data( array( $covered ) ) ) ) );

			$contradicted = array(
				'text'     => 'Der Zug entgleiste am Bahnhof.',
				'rating'   => 'contradictory',
				'evidence' => array(
					self::evidence( 'a.at', 'stuetzt', 'Der Zug entgleiste am Bahnhof.' ),
					self::evidence( 'b.at', 'widerspricht', 'Der Zug fuhr planmäßig durch.' ),
				),
			);
			$this->assertStringContainsString( '1 Contradicted', $this->summary( Renderer::render( self::data( array( $contradicted ) ) ) ) );
		}

		public function test_an_opinion_is_not_verifiable_even_with_two_supports(): void {
			$claim = array(
				'text'     => 'Die Stadt sollte mehr Bäume pflanzen.',
				'kind'     => 'meinung',
				'rating'   => 'unverifiable',
				'evidence' => array(
					self::evidence( 'a.at', 'stuetzt', 'Zitat A' ),
					self::evidence( 'b.at', 'stuetzt', 'Zitat B' ),
				),
			);
			$html    = Renderer::render( self::data( array( $claim ) ) );
			$summary = $this->summary( $html );
			$row     = $this->claim_row( $html );

			$this->assertStringContainsString( '0 Covered', $summary );
			$this->assertStringContainsString( '1 Not verifiable', $summary );
			$this->assertStringContainsString( ClaimStatus::label( ClaimStatus::UNVERIFIABLE ), $row );
			$this->assertStringContainsString( '?', $row );
			$this->assertStringNotContainsString( 'Covered', $row, 'opinions are not covered' );
		}

		public function test_a_stored_status_wins_over_the_rules(): void {
			$claim = array(
				'text'     => 'Der Zug entgleiste am Bahnhof.',
				'status'   => ClaimStatus::CONTRADICTED,
				'rating'   => '',
				'evidence' => array(
					self::evidence( 'a.at', 'stuetzt', 'Der Zug entgleiste am Bahnhof.' ),
					self::evidence( 'b.at', 'stuetzt', 'Der Zug entgleiste am Bahnhof.' ),
				),
			);
			$this->assertStringContainsString( '1 Contradicted', $this->summary( Renderer::render( self::data( array( $claim ) ) ) ) );
		}

		public function test_the_publisher_passes_the_claim_kind_to_the_status(): void {
			$GLOBALS['wpdb'] = new RendererStatusFakeWpdb();
			$event           = (object) array(
				'id'          => 1,
				'summary'     => 'Kurzfassung.',
				'rating'      => 'unverifiable',
				'status'      => 'checked',
				'breaking_at' => 0,
				'check_id'    => 5,
			);
			try {
				$data = Publisher::data( $event );
				$this->assertSame( 'meinung', $data['claims'][0]['kind'], 'the kind survives the way from the database to the display' );

				$summary = $this->summary( Renderer::render( $data ) );
				$this->assertStringContainsString( '1 Not verifiable', $summary );
				$this->assertStringContainsString( '0 Covered', $summary );
			} finally {
				unset( $GLOBALS['wpdb'] );
			}
		}
	}
}
