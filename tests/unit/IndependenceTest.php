<?php
use Factchecker\Check\Conflicts;
use Factchecker\Check\Independence;
use Factchecker\Publish\Publisher;
use PHPUnit\Framework\TestCase;

final class IndependenceTest extends TestCase {

	private const AGENCY = 'Beirut (APA) – Bei einer Großkundgebung der Hisbollah in Beirut sind am Sonntag mindestens drei Menschen erschossen worden. Nach Angaben des Gesundheitsministeriums wurden 25 weitere Personen verletzt. Die Armee riegelte das Viertel Dahieh ab und kündigte eine Untersuchung an.';
	private const REWRITE = 'Beirut – Mindestens drei Menschen sind bei einer Großkundgebung der Hisbollah in Beirut am Sonntag erschossen worden, 25 weitere wurden laut Gesundheitsministerium verletzt. Die Armee sperrte das Viertel Dahieh ab und kündigte eine Untersuchung an (APA).';
	private const OTHER   = 'Genf – Der Weltklimarat hat am Montag in Genf seinen neuen Bericht vorgestellt. Darin warnen 234 Fachleute vor häufigeren Hitzewellen. Die Autoren fordern deutlich mehr Geld für die Anpassung der Städte an extreme Wetterlagen.';

	private static function member( int $id, string $publisher, string $title, string $text ): array {
		return array( 'id' => $id, 'publisher' => $publisher, 'title' => $title, 'text' => $text, 'language' => 'de' );
	}

	public function test_word_for_word_copies_are_one_source(): void {
		$c = Independence::clusters( array(
			self::member( 1, 'orf.at', 'Tote bei Kundgebung', self::AGENCY ),
			self::member( 2, 'sn.at', 'Tote bei Kundgebung in Beirut', self::AGENCY ),
		) );
		$this->assertSame( $c[1], $c[2] );
	}

	public function test_lightly_rewritten_agency_report_is_recognised(): void {
		$c = Independence::clusters( array(
			self::member( 1, 'kleinezeitung.at', 'Tödliche Schüsse bei Hisbollah-Kundgebung', self::AGENCY ),
			self::member( 2, 'diepresse.com', 'Drei Tote bei Hisbollah-Großkundgebung', self::REWRITE ),
		) );
		$this->assertSame( $c[1], $c[2], 'same agency, same facts' );
	}

	public function test_independent_reports_stay_apart(): void {
		$c = Independence::clusters( array(
			self::member( 1, 'orf.at', 'Tote bei Kundgebung', self::AGENCY ),
			self::member( 2, 'derstandard.at', 'Klimarat warnt', self::OTHER ),
			self::member( 3, 'sn.at', 'Hisbollah', 'Die Lage in Beirut bleibt angespannt, berichten Augenzeugen. Anwohner sprechen von Panik auf den Straßen. Geschäfte blieben geschlossen, Schulen sagten den Unterricht ab.' ),
		) );
		$this->assertCount( 3, array_unique( $c ) );
	}

	public function test_short_teasers_with_the_same_agency_and_facts(): void {
		$a = self::member( 1, 'a.at', 'Drei Tote in Beirut', 'Beirut (APA) – Bei einer Kundgebung der Hisbollah sind drei Menschen erschossen worden, 25 wurden verletzt.' );
		$b = self::member( 2, 'b.at', 'Beirut: Drei Tote', 'Beirut (APA) – Drei Menschen wurden bei der Hisbollah-Kundgebung erschossen, 25 weitere Personen verletzt.' );
		$c = Independence::clusters( array( $a, $b ) );
		$this->assertSame( $c[1], $c[2] );
	}

	public function test_agency_is_read_from_dateline_or_credit(): void {
		$this->assertSame( 'APA', Independence::agency( 'Wien (APA) – Der Nationalrat hat beschlossen.' ) );
		$this->assertSame( 'dpa', Independence::agency( 'Berlin. Der Bundestag stimmt ab. (dpa/AFP)' ) );
		$this->assertSame( 'ANSA', Independence::agency( 'Roma (ANSA) – Il governo ha deciso.' ) );
		$this->assertSame( '', Independence::agency( 'Die SDA-Partei in Bosnien wählt einen neuen Vorsitzenden.' ) );
		$this->assertSame( '', Independence::agency( 'Ein ganz normaler Text ohne Quelle.' ) );
	}

	public function test_conflicts_independence_uses_the_new_rules(): void {
		$c = Conflicts::independence( array( self::member( 1, 'a', 'x', self::AGENCY ), self::member( 2, 'b', 'y', self::AGENCY ) ) );
		$this->assertSame( $c[1], $c[2] );
	}

	public function test_limits_can_be_set(): void {
		$values = array( 'shingle' => 0.3, 'lead' => 0.0, 'facts' => 0.0, 'agency' => '' );
		$this->assertFalse( Independence::related( $values, array( 'shingle' => 0.5, 'lead' => 0.7, 'facts' => 0.6, 'agency' => 0.25 ) ) );
		$this->assertTrue( Independence::related( $values, array( 'shingle' => 0.3, 'lead' => 0.7, 'facts' => 0.6, 'agency' => 0.25 ) ) );
		$this->assertTrue( Independence::related( array( 'agency' => 'APA' ) + $values, array( 'shingle' => 0.5, 'lead' => 0.7, 'facts' => 0.6, 'agency' => 0.25 ) ) );
	}

	public function test_shared_origin_is_listed_with_agency(): void {
		$by_id  = array(
			1 => array( 'publisher' => 'kleinezeitung.at', 'title' => 'a', 'text' => self::AGENCY ),
			2 => array( 'publisher' => 'sn.at', 'title' => 'b', 'text' => self::REWRITE ),
			3 => array( 'publisher' => 'derstandard.at', 'title' => 'c', 'text' => self::OTHER ),
		);
		$shared = Publisher::shared_origin( array( 1 => 1, 2 => 1, 3 => 2 ), $by_id );
		$this->assertSame( array( array( 'publishers' => array( 'kleinezeitung.at', 'sn.at' ), 'agency' => 'APA' ) ), $shared );
	}
}
