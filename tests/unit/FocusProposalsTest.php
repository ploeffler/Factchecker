<?php
namespace Factchecker\Tests;

use Factchecker\AI\Provider;
use Factchecker\Focus\Proposals;
use Factchecker\Focus\Suggest;
use PHPUnit\Framework\TestCase;

final class FocusProposalsTest extends TestCase {
	protected function setUp(): void {
		factchecker_test_reset();
		unset( $_GET[ Proposals::SHOW_ARG ], $_GET[ Suggest::SHOW_ARG ] );
		if ( ! function_exists( 'wp_nonce_url' ) ) {
			eval( 'function wp_nonce_url( $url, $action = -1 ) { return $url . "&_wpnonce=nonce"; }' );
		}
		if ( ! function_exists( 'add_query_arg' ) ) {
			eval( 'function add_query_arg( $args, $url = "" ) { return $url . "?" . http_build_query( $args ); }' );
		}
		if ( ! function_exists( 'get_current_user_id' ) ) {
			eval( 'function get_current_user_id() { return 1; }' );
		}
		if ( ! function_exists( 'get_permalink' ) ) {
			eval( 'function get_permalink( $id ) { return "https://site.example/?p=" . $id; }' );
		}
	}

	private function cluster( int $id, int $event_id, string $country, string $title, int $reports = 3, int $time = 1000, array $keywords = array( 'Bahn', 'Streik' ) ): array {
		return array(
			'id'            => $id,
			'event_id'      => $event_id,
			'time'          => $time,
			'article_count' => $reports,
			'title'         => $title,
			'summary'       => 'Kurzfassung zu ' . $title . '.',
			'keywords'      => $keywords,
			'country'       => $country,
		);
	}

	private function provider( array $answer ): Provider {
		return new class( $answer ) implements Provider {
			public int $calls = 0;
			public array $seen = array();
			private array $answer;

			public function __construct( array $answer ) {
				$this->answer = $answer;
			}

			public static function id(): string {
				return 'fake';
			}

			public static function label(): string {
				return 'Fake';
			}

			public static function fields(): array {
				return array();
			}

			public function complete( string $system, string $user, array $schema ): array {
				++$this->calls;
				$this->seen = array( $system, $user, $schema );
				return $this->answer;
			}

			public function test(): string {
				return 'ok';
			}
		};
	}

	private function answer( array $proposals ): array {
		return array( 'proposals' => $proposals );
	}

	public function test_render_shows_proposals_with_create_and_reject_and_no_form(): void {
		update_option( Proposals::OPTION, true );
		$_GET[ Proposals::SHOW_ARG ] = '1';
		set_transient(
			'factchecker_focus_proposals_state_1',
			array(
				'at'        => 1000,
				'error'     => '',
				'proposals' => array(
					array(
						'country'  => 'Österreich',
						'name'     => 'Bahnstreik',
						'reason'   => 'Seit Tagen steht der Verkehr.',
						'rules'    => array( 'Bahn', 'ÖBB' ),
						'examples' => array(
							array( 'id' => 12, 'title' => 'Streik bei der Bahn' ),
						),
					),
				),
			)
		);
		$html = Proposals::render();
		$this->assertStringContainsString( 'Bahnstreik', $html );
		$this->assertStringContainsString( 'Österreich', $html );
		$this->assertStringContainsString( 'Bahn, ÖBB', $html );
		$this->assertStringContainsString( 'Streik bei der Bahn', $html );
		$this->assertStringContainsString( 'do=accept', $html );
		$this->assertStringContainsString( 'do=reject', $html );
		$this->assertStringContainsString( 'do=generate', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_render_keeps_the_cached_result_hidden_on_a_plain_page_load(): void {
		update_option( Proposals::OPTION, true );
		set_transient(
			'factchecker_focus_proposals_state_1',
			array(
				'at'        => 1000,
				'error'     => '',
				'proposals' => array(
					array(
						'country'  => 'Österreich',
						'name'     => 'Bahnstreik',
						'reason'   => 'Seit Tagen steht der Verkehr.',
						'rules'    => array( 'Bahn' ),
						'examples' => array(),
					),
				),
			)
		);
		$html = Proposals::render();
		$this->assertStringContainsString( 'Create proposal', $html );
		$this->assertStringNotContainsString( 'Bahnstreik', $html );
		$this->assertStringNotContainsString( 'do=accept', $html );
	}

	public function test_result_url_carries_the_marker_for_the_click(): void {
		$url = Proposals::result_url();
		$this->assertStringContainsString( 'tab=focus', $url );
		$this->assertStringContainsString( Proposals::SHOW_ARG . '=1', $url );
		$this->assertStringContainsString( Suggest::SHOW_ARG . '=1', $url );
	}

	public function test_requested_reads_only_the_marker_value(): void {
		$this->assertFalse( Proposals::requested( array() ) );
		$this->assertFalse( Proposals::requested( array( Proposals::SHOW_ARG => '0' ) ) );
		$this->assertFalse( Proposals::requested( array( Proposals::SHOW_ARG => 'yes' ) ) );
		$this->assertTrue( Proposals::requested( array( Proposals::SHOW_ARG => '1' ) ) );
		$this->assertTrue( Proposals::requested( array( Proposals::SHOW_ARG => 1 ) ) );
	}

	public function test_render_without_the_switch_shows_no_button(): void {
		$html = Proposals::render();
		$this->assertStringContainsString( 'switched off', $html );
		$this->assertStringNotContainsString( 'do=generate', $html );
	}

	public function test_switch_is_off_by_default_and_no_ai_call_happens(): void {
		$fake = $this->provider( $this->answer( array( array( 'country' => 'Österreich', 'name' => 'Bahnstreik', 'reason' => 'Seit Tagen.', 'rules' => array( 'Bahn' ) ) ) ) );
		$this->assertFalse( Proposals::enabled() );
		$this->assertSame( array(), Proposals::generate( array( $this->cluster( 1, 1, 'Österreich', 'Bahnstreik' ) ), array(), array(), $fake ) );
		$this->assertSame( 0, $fake->calls );
	}

	public function test_select_keeps_only_clusters_with_three_reports_and_one_country(): void {
		$rows = array(
			$this->cluster( 1, 1, 'Österreich', 'Zu klein', 2 ),
			$this->cluster( 2, 2, 'Österreich', 'Ohne Land', 3 ),
			$this->cluster( 3, 3, '', 'Leeres Land', 3 ),
			$this->cluster( 4, 4, 'Österreich', '', 3 ),
			$this->cluster( 5, 5, 'Deutschland', 'Gültig', 3 ),
		);
		$rows[1]['country'] = '';
		$this->assertSame( array( 5 ), array_map( static fn( array $row ): int => (int) $row['id'], Proposals::select( $rows, 0, 0 ) ) );
	}

	public function test_select_keeps_one_row_per_event_and_at_most_twenty_candidates(): void {
		$rows = array(
			$this->cluster( 1, 7, 'Österreich', 'Alt', 3, 100 ),
			$this->cluster( 2, 7, 'Österreich', 'Neu', 4, 200 ),
		);
		for ( $i = 10; $i < 34; $i++ ) {
			$rows[] = $this->cluster( $i, $i, 'Österreich', 'Thema ' . $i, 3, 100 + $i );
		}
		$selected = Proposals::select( $rows, 0, 0 );
		$this->assertCount( Proposals::MAX_CLUSTERS, $selected );
		$this->assertSame( 'Neu', $selected[0]['title'] );
		$this->assertSame( 1, count( array_filter( $selected, static fn( array $row ): bool => 7 === (int) $row['event_id'] ) ) );
		$this->assertSame( array(), Proposals::select( $rows, 300, 0 ) );
	}

	public function test_parse_places_each_proposal_under_exactly_one_given_country(): void {
		$clusters = array(
			$this->cluster( 1, 1, 'Österreich', 'Bahnstreik' ),
			$this->cluster( 2, 2, 'Deutschland', 'Tarifstreit' ),
		);
		$answer   = $this->answer(
			array(
				array( 'country' => 'Österreich', 'name' => 'Bahnstreik', 'reason' => 'A', 'rules' => array( 'Bahn' ) ),
				array( 'country' => 'deutschland', 'name' => 'Tarifstreit', 'reason' => 'B', 'rules' => array( 'Tarif' ) ),
				array( 'country' => 'Frankreich', 'name' => 'Erfunden', 'reason' => 'C', 'rules' => array( 'X' ) ),
				array( 'country' => '', 'name' => 'Ohne Land', 'reason' => 'D', 'rules' => array( 'X' ) ),
				array( 'country' => 'Österreich', 'name' => 'Bahnstreik', 'reason' => 'Doppelt', 'rules' => array( 'Bahn' ) ),
				array( 'country' => 'Österreich', 'name' => 'Zweiter', 'reason' => 'E', 'rules' => array( 'Zug' ) ),
				array( 'country' => 'Österreich', 'name' => 'Dritter', 'reason' => 'F', 'rules' => array( 'Gleis' ) ),
				array( 'country' => 'Österreich', 'name' => 'Vierter', 'reason' => 'G', 'rules' => array( 'Signal' ) ),
			)
		);
		$proposals = Proposals::parse( $answer, $clusters );
		$this->assertLessThanOrEqual( Proposals::MAX_PROPOSALS, count( $proposals ) );
		$this->assertCount( 5, $proposals );
		foreach ( $proposals as $proposal ) {
			$this->assertContains( $proposal['country'], array( 'Österreich', 'Deutschland' ) );
			$this->assertIsString( $proposal['country'] );
		}
		$this->assertSame( 'Österreich', $proposals[0]['country'] );
		$this->assertSame( 'Deutschland', $proposals[1]['country'] );
	}

	public function test_parse_skips_existing_rejected_and_duplicate_names(): void {
		$clusters = array( $this->cluster( 1, 1, 'Österreich', 'Bahnstreik' ) );
		$answer   = $this->answer(
			array(
				array( 'country' => 'Österreich', 'name' => 'Bestehend', 'reason' => 'A', 'rules' => array( 'Bahn' ) ),
				array( 'country' => 'Österreich', 'name' => 'Verworfen', 'reason' => 'B', 'rules' => array( 'Zug' ) ),
				array( 'country' => 'Österreich', 'name' => 'Neu', 'reason' => 'C', 'rules' => array( 'Gleis' ) ),
				array( 'country' => 'Österreich', 'name' => 'neu', 'reason' => 'D', 'rules' => array( 'Signal' ) ),
			)
		);
		$proposals = Proposals::parse( $answer, $clusters, array( 'Bestehend' ), array( 'verworfen' ) );
		$this->assertCount( 1, $proposals );
		$this->assertSame( 'Neu', $proposals[0]['name'] );
	}

	public function test_parse_uses_cluster_keywords_when_the_model_returns_no_rules(): void {
		$clusters = array( $this->cluster( 1, 1, 'Österreich', 'Bahnstreik', 3, 1000, array( 'Bahn', 'ÖBB', 'Wien' ) ) );
		$answer   = $this->answer( array( array( 'country' => 'Österreich', 'name' => 'Bahnstreik', 'reason' => 'A', 'rules' => array() ) ) );
		$proposals = Proposals::parse( $answer, $clusters );
		$this->assertSame( array( 'Bahn', 'ÖBB', 'Wien' ), $proposals[0]['rules'] );
		$this->assertSame( 'Bahnstreik', $proposals[0]['examples'][0]['title'] );
	}

	public function test_prompt_contains_country_title_summary_and_keywords(): void {
		$prompt = Proposals::prompt( array( $this->cluster( 1, 1, 'Österreich', 'Bahnstreik', 3, 1000, array( 'Bahn', 'ÖBB' ) ) ), array( 'Ukraine' ), array( 'Alt' ) );
		$this->assertStringContainsString( 'Countries: Österreich.', $prompt );
		$this->assertStringContainsString( 'Country: Österreich', $prompt );
		$this->assertStringContainsString( 'Event: Bahnstreik', $prompt );
		$this->assertStringContainsString( 'Summary: Kurzfassung zu Bahnstreik.', $prompt );
		$this->assertStringContainsString( 'Keywords: Bahn, ÖBB', $prompt );
		$this->assertStringContainsString( 'Existing focus topics', $prompt );
		$this->assertStringContainsString( 'Rejected before', $prompt );
		$this->assertStringContainsString( 'last 14 days', $prompt );
		$this->assertStringContainsString( 'in German', Proposals::system( 'German' ) );
	}

	public function test_schema_allows_only_candidate_countries_and_five_proposals(): void {
		$schema = Proposals::schema( array( $this->cluster( 1, 1, 'Österreich', 'A' ), $this->cluster( 2, 2, 'Deutschland', 'B' ) ) );
		$this->assertSame( array( 'Österreich', 'Deutschland' ), $schema['properties']['proposals']['items']['properties']['country']['enum'] );
		$this->assertContains( 'rules', $schema['properties']['proposals']['items']['required'] );
	}

	public function test_schema_uses_no_length_keywords_the_structured_output_rejects(): void {
		$unsupported = array( 'maxItems', 'minItems', 'uniqueItems', 'minLength', 'maxLength', 'minimum', 'maximum', 'pattern' );
		$found       = array();
		$walk        = static function ( $node ) use ( &$walk, &$found, $unsupported ): void {
			if ( ! is_array( $node ) ) {
				return;
			}
			foreach ( $node as $key => $value ) {
				if ( in_array( $key, $unsupported, true ) ) {
					$found[] = (string) $key;
				}
				$walk( $value );
			}
		};
		$walk( Proposals::schema( array( $this->cluster( 1, 1, 'Österreich', 'A' ) ) ) );
		$this->assertSame( array(), $found );
	}

	public function test_parse_enforces_five_proposals_and_eight_rules_without_schema_limits(): void {
		$clusters = array( $this->cluster( 1, 1, 'Österreich', 'Bahnstreik' ) );
		$items    = array();
		for ( $i = 1; $i <= 7; $i++ ) {
			$items[] = array(
				'country' => 'Österreich',
				'name'    => 'Thema ' . $i,
				'reason'  => 'A',
				'rules'   => array_map( static fn( int $r ): string => 'Regel ' . $i . '-' . $r, range( 1, 12 ) ),
			);
		}
		$proposals = Proposals::parse( $this->answer( $items ), $clusters );
		$this->assertCount( Proposals::MAX_PROPOSALS, $proposals );
		foreach ( $proposals as $proposal ) {
			$this->assertCount( Proposals::MAX_RULES, $proposal['rules'] );
		}
	}

	public function test_generate_caches_identical_requests_and_asks_once(): void {
		update_option( Proposals::OPTION, true );
		$fake     = $this->provider( $this->answer( array( array( 'country' => 'Österreich', 'name' => 'Bahnstreik', 'reason' => 'A', 'rules' => array( 'Bahn' ) ) ) ) );
		$clusters = array( $this->cluster( 1, 1, 'Österreich', 'Bahnstreik' ) );

		$first  = Proposals::generate( $clusters, array( 'Ukraine' ), array(), $fake );
		$second = Proposals::generate( $clusters, array( 'Ukraine' ), array(), $fake );

		$this->assertSame( 1, $fake->calls );
		$this->assertSame( $first, $second );
		$this->assertSame( 'Bahnstreik', $first[0]['name'] );
	}

	public function test_generate_asks_again_when_existing_or_rejected_names_change(): void {
		update_option( Proposals::OPTION, true );
		$fake     = $this->provider( $this->answer( array( array( 'country' => 'Österreich', 'name' => 'Bahnstreik', 'reason' => 'A', 'rules' => array( 'Bahn' ) ) ) ) );
		$clusters = array( $this->cluster( 1, 1, 'Österreich', 'Bahnstreik' ) );

		Proposals::generate( $clusters, array( 'Ukraine' ), array(), $fake );
		Proposals::generate( $clusters, array(), array( 'Alt' ), $fake );
		Proposals::remember_rejected( 'Bahnstreik' );
		$third = Proposals::generate( $clusters, array(), Proposals::rejected_names(), $fake );

		$this->assertSame( 3, $fake->calls );
		$this->assertSame( array(), $third );
	}

	public function test_rejected_name_is_remembered_once_regardless_of_case(): void {
		Proposals::remember_rejected( 'Bahnstreik' );
		Proposals::remember_rejected( 'bahnstreik' );
		$this->assertSame( array( 'bahnstreik' ), Proposals::rejected_names() );
	}

	public function test_fingerprint_ignores_order_and_changes_with_the_request(): void {
		$clusters = array( $this->cluster( 1, 1, 'Österreich', 'A' ) );
		$this->assertSame(
			Proposals::fingerprint( $clusters, array( 'A', 'B' ), array( 'C' ) ),
			Proposals::fingerprint( $clusters, array( 'B', 'A' ), array( 'C' ) )
		);
		$this->assertNotSame(
			Proposals::fingerprint( $clusters, array( 'A' ), array() ),
			Proposals::fingerprint( array( $this->cluster( 2, 2, 'Deutschland', 'B' ) ), array( 'A' ), array() )
		);
	}
}
