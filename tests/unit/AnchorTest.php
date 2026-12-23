<?php
use Factchecker\Check\Anchor;
use Factchecker\Check\ExternalSearch;
use PHPUnit\Framework\TestCase;

final class AnchorTest extends TestCase {

	private const QUOTE = 'Der Zug entgleiste am Bahnhof.';

	private static function stored( string $text, string $origin = ExternalSearch::ORIGIN ): array {
		return array(
			'id'          => 42,
			'title'       => 'Zug entgleist',
			'text'        => $text,
			'text_origin' => $origin,
		);
	}

	private static function article_text( string $sentence ): string {
		return str_repeat( 'Die Feuerwehr rückte mit mehreren Fahrzeugen an und sperrte die Straße für zwei Stunden. ', 6 ) . $sentence;
	}

	public function test_quote_in_the_stored_text_is_evidence(): void {
		$result = Anchor::evidence( 42, self::QUOTE, self::stored( self::article_text( self::QUOTE ) ) );

		$this->assertSame( '', $result['reason'] );
		$this->assertSame(
			array(
				'source_id' => 42,
				'stance'    => ExternalSearch::STANCE,
				'quote'     => self::QUOTE,
			),
			$result['evidence']
		);
	}

	public function test_quote_missing_from_the_stored_text_is_no_evidence(): void {
		$result = Anchor::evidence( 42, self::QUOTE, self::stored( self::article_text( 'Ein ganz anderer Satz steht im Text.' ) ) );

		$this->assertNull( $result['evidence'] );
		$this->assertSame( 'quote', $result['reason'] );
	}

	public function test_text_the_plugin_did_not_store_itself_is_no_evidence(): void {
		$result = Anchor::evidence( 42, self::QUOTE, self::stored( self::article_text( self::QUOTE ), 'rss' ) );

		$this->assertNull( $result['evidence'] );
		$this->assertSame( 'not_stored', $result['reason'] );
	}

	public function test_empty_text_or_missing_id_is_no_evidence(): void {
		$empty = Anchor::evidence( 42, self::QUOTE, self::stored( '   ' ) );
		$this->assertNull( $empty['evidence'] );
		$this->assertSame( 'not_stored', $empty['reason'] );

		$no_id = Anchor::evidence( 0, self::QUOTE, self::stored( self::article_text( self::QUOTE ) ) );
		$this->assertNull( $no_id['evidence'] );
		$this->assertSame( 'not_stored', $no_id['reason'] );
	}

	public function test_paywall_and_consent_texts_are_no_evidence(): void {
		$paywall = Anchor::evidence( 42, self::QUOTE, self::stored( self::article_text( self::QUOTE . ' Jetzt abonnieren und weiterlesen.' ) ) );
		$this->assertNull( $paywall['evidence'] );
		$this->assertSame( 'paywall', $paywall['reason'] );

		$consent = Anchor::evidence( 42, self::QUOTE, self::stored( self::article_text( self::QUOTE . ' Bitte stimmen Sie der Einwilligung zu.' ) ) );
		$this->assertNull( $consent['evidence'] );
		$this->assertSame( 'consent_or_login', $consent['reason'] );
	}

	public function test_quote_shorter_than_eight_characters_is_no_evidence(): void {
		$text   = self::article_text( 'Der Zug hielt.' );
		$result = Anchor::evidence( 42, 'Der Zug', self::stored( $text ) );

		$this->assertNull( $result['evidence'] );
		$this->assertSame( 'quote', $result['reason'] );
	}
}
