<?php
use Factchecker\Check\ClaimStatus;
use Factchecker\Fetch\Tier;
use Factchecker\Publish\ClaimReview;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post, $key = '', $single = false ) {
		return $GLOBALS['fc_test_meta'][ $post ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $post, $key, $value ) {
		$GLOBALS['fc_test_meta'][ $post ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_post_field' ) ) {
	function get_post_field( $field, $post = 0, $context = 'display' ) {
		return $GLOBALS['fc_test_post_content'][ $post ] ?? '';
	}
}
if ( ! function_exists( 'wp_slash' ) ) {
	function wp_slash( $value ) {
		return $value;
	}
}

final class ClaimStageThreeTest extends TestCase {

	private const POST = 41;

	protected function setUp(): void {
		$GLOBALS['fc_test_meta']         = array();
		$GLOBALS['fc_test_post_content'] = array();
	}

	private static function evidence( int $source, string $stance, string $quote = 'Belegzitat' ): array {
		return array(
			'source_id' => $source,
			'stance'    => $stance,
			'quote'     => $quote,
		);
	}

	private static function claim( array $evidence, string $kind = 'tatsache' ): array {
		return array(
			'kind'     => $kind,
			'evidence' => $evidence,
		);
	}

	public function test_every_status_and_rule_is_covered_by_mock_data(): void {
		$cases = array(
			'covered / anchor'                 => array(
				self::claim( array( self::evidence( 1, 'stuetzt' ) ) ),
				array(),
				array( 1 => true ),
				array(),
				false,
				array( 'status' => ClaimStatus::COVERED, 'rule' => 'anchor', 'flags' => array(), 'independent' => 1 ),
			),
			'covered / independent'            => array(
				self::claim( array( self::evidence( 1, 'stuetzt' ), self::evidence( 2, 'stuetzt' ) ) ),
				array( 1 => 1, 2 => 2 ),
				array(),
				array(),
				false,
				array( 'status' => ClaimStatus::COVERED, 'rule' => 'independent', 'flags' => array(), 'independent' => 2 ),
			),
			'partial / single'                 => array(
				self::claim( array( self::evidence( 1, 'stuetzt' ) ) ),
				array( 1 => 1 ),
				array(),
				array(),
				false,
				array( 'status' => ClaimStatus::PARTIAL, 'rule' => 'single', 'flags' => array(), 'independent' => 1 ),
			),
			'partial / partial_support'        => array(
				self::claim( array( self::evidence( 1, 'teilweise' ) ) ),
				array( 1 => 1 ),
				array(),
				array(),
				false,
				array( 'status' => ClaimStatus::PARTIAL, 'rule' => 'partial_support', 'flags' => array( 'partial_support' ), 'independent' => 0 ),
			),
			'partial / teaser'                 => array(
				self::claim( array( self::evidence( 1, 'stuetzt' ) ) ),
				array(),
				array(),
				array( 1 => true ),
				false,
				array( 'status' => ClaimStatus::PARTIAL, 'rule' => 'teaser', 'flags' => array( 'teaser_basis' ), 'independent' => 1 ),
			),
			'contradicted / contradicted'      => array(
				self::claim( array( self::evidence( 2, 'widerspricht' ) ) ),
				array(),
				array(),
				array(),
				false,
				array( 'status' => ClaimStatus::CONTRADICTED, 'rule' => 'contradicted', 'flags' => array(), 'independent' => 0 ),
			),
			'conflicting / anchor_conflict'    => array(
				self::claim( array( self::evidence( 1, 'stuetzt' ), self::evidence( 2, 'widerspricht' ) ) ),
				array(),
				array( 1 => true, 2 => true ),
				array(),
				false,
				array( 'status' => ClaimStatus::CONFLICTING, 'rule' => 'anchor_conflict', 'flags' => array(), 'independent' => 1 ),
			),
			'conflicting / anchor_contradicted' => array(
				self::claim( array( self::evidence( 1, 'stuetzt' ), self::evidence( 2, 'widerspricht' ) ) ),
				array(),
				array( 1 => true ),
				array(),
				false,
				array( 'status' => ClaimStatus::CONFLICTING, 'rule' => 'anchor_contradicted', 'flags' => array(), 'independent' => 1 ),
			),
			'unverifiable / no_evidence'       => array(
				self::claim( array() ),
				array(),
				array(),
				array(),
				false,
				array( 'status' => ClaimStatus::UNVERIFIABLE, 'rule' => 'no_evidence', 'flags' => array(), 'independent' => 0 ),
			),
			'unverifiable / no_quote'          => array(
				self::claim( array( self::evidence( 1, 'stuetzt', '   ' ) ) ),
				array(),
				array(),
				array(),
				false,
				array( 'status' => ClaimStatus::UNVERIFIABLE, 'rule' => 'no_quote', 'flags' => array(), 'independent' => 0 ),
			),
			'unverifiable / not_a_fact'        => array(
				self::claim( array( self::evidence( 1, 'stuetzt' ) ), 'meinung' ),
				array(),
				array( 1 => true ),
				array(),
				false,
				array( 'status' => ClaimStatus::UNVERIFIABLE, 'rule' => 'not_a_fact', 'flags' => array(), 'independent' => 0 ),
			),
			'unverifiable / no_support'        => array(
				self::claim( array( self::evidence( 2, 'widerspricht' ) ) ),
				array(),
				array(),
				array( 2 => true ),
				false,
				array( 'status' => ClaimStatus::UNVERIFIABLE, 'rule' => 'no_support', 'flags' => array(), 'independent' => 0 ),
			),
			'pending / limit_reached'          => array(
				self::claim( array( self::evidence( 1, 'stuetzt' ) ) ),
				array(),
				array( 1 => true ),
				array(),
				true,
				array( 'status' => ClaimStatus::PENDING, 'rule' => 'limit_reached', 'flags' => array( 'pending' ), 'independent' => 0 ),
			),
		);

		foreach ( $cases as $label => $case ) {
			$this->assertSame(
				$case[5],
				ClaimStatus::status( $case[0], $case[1], $case[2], $case[3], $case[4] ),
				$label
			);
		}
	}

	public function test_second_pass_samples_only_covered_claims_deterministically(): void {
		$covered = array( 'status' => ClaimStatus::COVERED );

		$this->assertFalse( ClaimStatus::second_pass( $covered, 'Der Zug entgleiste am Bahnhof.', 0 ) );
		$this->assertTrue( ClaimStatus::second_pass( $covered, 'Der Zug entgleiste am Bahnhof.', 100 ) );
		$this->assertFalse( ClaimStatus::second_pass( array( 'status' => ClaimStatus::PARTIAL ), 'Der Zug entgleiste am Bahnhof.', 100 ) );
		$this->assertSame(
			ClaimStatus::second_pass( $covered, 'Der Zug entgleiste am Bahnhof.', 10, 'rules-1.15' ),
			ClaimStatus::second_pass( $covered, 'Der Zug entgleiste am Bahnhof.', 10, 'rules-1.15' )
		);
	}

	private static function data( array $over = array() ): array {
		return $over + array(
			'status'  => 'checked',
			'body'    => 'Der Zug entgleiste am Bahnhof.',
			'summary' => 'Kurzfassung.',
			'check'   => array(
				'date'    => 1700000000,
				'sources' => 2,
				'model'   => 'mock',
				'rules'   => ClaimReview::RULES,
			),
			'sources' => array(
				array(
					'key'      => 'publisher-a.at',
					'publisher' => 'a.at',
					'tier'     => Tier::FULL,
					'secured'  => false,
					'count'    => 1,
				),
				array(
					'key'      => 'publisher-b.at',
					'publisher' => 'b.at',
					'tier'     => Tier::FULL,
					'secured'  => false,
					'count'    => 2,
				),
			),
			'shared'  => array(
				array( 'publishers' => array( 'a.at', 'b.at' ) ),
			),
			'claims'  => array(
				array(
					'text'     => 'Der Zug entgleiste am Bahnhof.',
					'rating'   => 'multiple',
					'evidence' => array(
						array(
							'source'    => 'publisher-a.at',
							'stance'    => 'stuetzt',
							'quote'     => 'Der Zug entgleiste am Bahnhof.',
							'url'       => 'https://a.at/1',
							'publisher' => 'a.at',
						),
					),
				),
			),
		);
	}

	public function test_fingerprint_covers_text_sources_and_rule_version(): void {
		$data = self::data();
		$key  = ClaimReview::fingerprint( $data );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $key );
		$this->assertSame( $key, ClaimReview::fingerprint( $data ) );
		$this->assertSame( $key, ClaimReview::fingerprint( $data, trim( $data['body'] . "\n" . $data['summary'] ) ) );

		$reordered          = $data;
		$reordered['sources'] = array_reverse( $reordered['sources'] );
		$reordered['shared']  = array_reverse( $reordered['shared'] );
		$this->assertSame( $key, ClaimReview::fingerprint( $reordered ), 'source order does not matter' );

		$changed_text            = $data;
		$changed_text['body']   .= ' Neue Zeile.';
		$this->assertNotSame( $key, ClaimReview::fingerprint( $changed_text ) );

		$changed_source            = $data;
		$changed_source['sources'][1]['count'] = 3;
		$this->assertNotSame( $key, ClaimReview::fingerprint( $changed_source ), 'more reports change the state' );

		$changed_tier            = $data;
		$changed_tier['sources'][1]['tier'] = Tier::TEASER;
		$this->assertNotSame( $key, ClaimReview::fingerprint( $changed_tier ), 'the text tier changes the state' );

		$changed_secured            = $data;
		$changed_secured['sources'][1]['secured'] = true;
		$this->assertNotSame( $key, ClaimReview::fingerprint( $changed_secured ), 'a secured source changes the state' );

		$changed_shared            = $data;
		$changed_shared['shared'] = array();
		$this->assertNotSame( $key, ClaimReview::fingerprint( $changed_shared ), 'copies of one report change the state' );

		$this->assertNotSame(
			ClaimReview::fingerprint( $data, 'Text A' ),
			ClaimReview::fingerprint( $data, 'Text B' )
		);
	}

	public function test_unchanged_compares_the_stored_key_without_side_effect(): void {
		$data = self::data();
		$key  = ClaimReview::fingerprint( $data );

		$this->assertTrue( ClaimReview::unchanged( $key, $data ) );
		$this->assertFalse( ClaimReview::unchanged( '', $data ) );
		$this->assertFalse( ClaimReview::unchanged( $key, self::data( array( 'body' => 'Anderer Text.' ) ) ) );
		$this->assertSame( array(), $GLOBALS['fc_test_meta'] );
	}

	public function test_unchanged_state_does_not_trigger_a_new_check_or_rewrite(): void {
		$data = self::data();
		ClaimReview::save( self::POST, $data );

		$key = $GLOBALS['fc_test_meta'][ self::POST ][ ClaimReview::KEY ];
		$this->assertSame( ClaimReview::fingerprint( $data ), $key );
		$this->assertTrue( ClaimReview::current( self::POST, $data ) );
		$this->assertFalse( ClaimReview::needs_check( self::POST, $data ) );

		$GLOBALS['fc_test_meta'][ self::POST ][ ClaimReview::META ] = 'unverändert';
		ClaimReview::save( self::POST, $data );
		$this->assertSame( 'unverändert', $GLOBALS['fc_test_meta'][ self::POST ][ ClaimReview::META ] );
		$this->assertSame( $key, $GLOBALS['fc_test_meta'][ self::POST ][ ClaimReview::KEY ] );

		$changed = self::data( array( 'body' => 'Ein neuer Beitragstext.' ) );
		$this->assertTrue( ClaimReview::needs_check( self::POST, $changed ) );
		ClaimReview::save( self::POST, $changed );
		$this->assertNotSame( 'unverändert', $GLOBALS['fc_test_meta'][ self::POST ][ ClaimReview::META ] );
		$this->assertSame( ClaimReview::fingerprint( $changed ), $GLOBALS['fc_test_meta'][ self::POST ][ ClaimReview::KEY ] );
	}

	public function test_pending_claims_are_stored_without_rating_and_checked_again(): void {
		$data = self::data(
			array(
				'status' => ClaimStatus::PENDING,
				'claims' => array(
					array(
						'text'     => 'Zehn Menschen wurden verletzt.',
						'rating'   => 'multiple',
						'evidence' => array(),
					),
				),
			)
		);

		$document = ClaimReview::claims( $data );
		$this->assertSame( 3, $document['v'] );
		$this->assertTrue( $document['check']['pending'] );
		$this->assertSame( ClaimStatus::PENDING, $document['claims'][0]['status'] );
		$this->assertSame( 'limit_reached', $document['claims'][0]['rule'] );
		$this->assertSame( '', $document['claims'][0]['rating'] );
		$this->assertSame( array(), $document['claims'][0]['appearance'] );
		$this->assertSame(
			array(),
			ClaimReview::graph(
				$document['claims'],
				array(
					'site_name' => 'Beispiel',
					'site_url'  => 'https://example.org/',
				)
			)
		);

		ClaimReview::save( self::POST, $data );
		$this->assertTrue( ClaimReview::pending( self::POST ) );
		$this->assertTrue( ClaimReview::needs_check( self::POST, $data ), 'a pending check always runs again' );
	}

	public function test_hand_edited_post_keeps_its_review_and_is_not_checked_again(): void {
		$data = self::data();
		$GLOBALS['fc_test_meta'][ self::POST ] = array(
			'_fc_content_hash' => 'content-hash',
			'_fc_saved_hash'   => md5( 'Der Text, den das Plugin geschrieben hat.' ),
			ClaimReview::META  => 'unangetastet',
			ClaimReview::KEY   => ClaimReview::fingerprint( $data ),
		);
		$GLOBALS['fc_test_post_content'][ self::POST ] = 'Von Hand geändert.';

		$this->assertTrue( ClaimReview::edited( self::POST ) );
		$this->assertTrue( ClaimReview::current( self::POST, $data ) );
		$this->assertFalse( ClaimReview::needs_check( self::POST, $data ) );

		ClaimReview::save( self::POST, $data );
		$this->assertSame( 'unangetastet', $GLOBALS['fc_test_meta'][ self::POST ][ ClaimReview::META ] );
	}

	public function test_search_log_is_recorded_at_the_pruefstand_without_duplicates(): void {
		ClaimReview::save( self::POST, self::data() );

		ClaimReview::record_log( self::POST, array( 'yep: Zug entgleist', 'yep: Zug entgleist', '' ), array( 'https://a.at/1', 'https://a.at/1' ) );
		$this->assertSame( array( 'yep: Zug entgleist' ), ClaimReview::log( self::POST )['search'] );
		$this->assertSame( array( 'https://a.at/1' ), ClaimReview::log( self::POST )['hits'] );

		ClaimReview::record_log( self::POST, array( 'tavily: Unfall' ), array( 'https://b.at/2' ) );
		$this->assertSame( array( 'yep: Zug entgleist', 'tavily: Unfall' ), ClaimReview::log( self::POST )['search'] );
		$this->assertSame( array( 'https://a.at/1', 'https://b.at/2' ), ClaimReview::log( self::POST )['hits'] );

		$check = ClaimReview::check( self::POST );
		$this->assertSame( 'mock', $check['model'] );
		$this->assertSame( ClaimReview::log( self::POST ), $check['log'] );
	}

	public function test_display_reads_the_anchor_from_the_source_like_the_check(): void {
		$GLOBALS['fc_test_meta'][977] = array( 'fc_genre' => 'official' );
		$source = array(
			'key'       => 'source-977',
			'publisher' => 'amt.example',
			'title'     => 'Warnung',
			'genre'     => 'authority/institution',
			'secured'   => false,
		);

		$this->assertTrue( \Factchecker\Check\Anchor::is_anchor( 977 ) );
		$this->assertStringContainsString( '1 anchor', \Factchecker\Publish\Renderer::coverage_line( array( 'media' => 1 ), array( $source ) ) );
		unset( $GLOBALS['fc_test_meta'][977] );
	}
}
