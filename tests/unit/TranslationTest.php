<?php
/**
 * The German translation covers every string of the template.
 *
 * @package Factchecker
 */

use PHPUnit\Framework\TestCase;

final class TranslationTest extends TestCase {

	private const DIR = __DIR__ . '/../../plugin/cross-source-fact-check/languages/';

	/**
	 * Msgids of a PO/POT file (context and plural joined), with their translations.
	 *
	 * @return array<string,string[]>
	 */
	private static function entries( string $file ): array {
		$entries = array();
		foreach ( preg_split( '/\n\s*\n/', (string) file_get_contents( $file ) ) as $block ) {
			if ( ! preg_match( '/^msgid ((?:".*"\n?)+)/m', $block, $id ) ) {
				continue;
			}
			$msgid = self::join( $id[1] );
			if ( '' === $msgid ) {
				continue;
			}
			preg_match_all( '/^msgstr(?:\[\d\])? ((?:".*"\n?)+)/m', $block, $strs );
			$entries[ $msgid ] = array_map( array( self::class, 'join' ), $strs[1] );
		}
		return $entries;
	}

	private static function join( string $lines ): string {
		$out = '';
		foreach ( explode( "\n", trim( $lines ) ) as $line ) {
			$out .= json_decode( $line );
		}
		return $out;
	}

	/**
	 * Position of the first difference between two lists, null when they match.
	 *
	 * @param string[] $expected Expected list.
	 * @param string[] $actual   Actual list.
	 */
	private static function first_mismatch( array $expected, array $actual ): ?int {
		$shared = min( count( $expected ), count( $actual ) );
		for ( $i = 0; $i < $shared; $i++ ) {
			if ( $expected[ $i ] !== $actual[ $i ] ) {
				return $i;
			}
		}
		return count( $expected ) === count( $actual ) ? null : $shared;
	}

	/**
	 * Languages shipped with the plugin.
	 *
	 * @return array<string,array{0:string,1:int}> Locale => number of plural forms.
	 */
	public static function languages(): array {
		return array(
			'de_DE' => array( 'de_DE', 2 ),
			'fr_FR' => array( 'fr_FR', 2 ),
			'hu_HU' => array( 'hu_HU', 2 ),
			'pl_PL' => array( 'pl_PL', 3 ),
			'sk_SK' => array( 'sk_SK', 3 ),
			'cs_CZ' => array( 'cs_CZ', 3 ),
			'hr'    => array( 'hr', 3 ),
			'nl_NL' => array( 'nl_NL', 2 ),
			'pt_PT' => array( 'pt_PT', 2 ),
			'ro_RO' => array( 'ro_RO', 3 ),
			'bg_BG' => array( 'bg_BG', 2 ),
			'es_ES' => array( 'es_ES', 2 ),
			'it_IT' => array( 'it_IT', 2 ),
			'da_DK' => array( 'da_DK', 2 ),
			'sv_SE' => array( 'sv_SE', 2 ),
			'ga_IE' => array( 'ga_IE', 5 ),
			'mt_MT' => array( 'mt_MT', 4 ),
		);
	}

	/**
	 * @dataProvider languages
	 */
	public function test_translation_is_complete_and_keeps_placeholders( string $locale, int $forms ): void {
		$pot = self::entries( self::DIR . 'cross-source-fact-check.pot' );
		$po  = self::entries( self::DIR . "cross-source-fact-check-$locale.po" );
		$this->assertNotEmpty( $pot );

		// PHPUnit exports every value it is given, so the whole tables never go into an
		// assertion: 1500 strings per call made the suite hit the execution time limit.
		$this->assertSame( array(), array_slice( array_keys( array_diff_key( $pot, $po ) ), 0, 5 ), "$locale misses strings of the template" );
		$this->assertSame( array(), array_slice( array_keys( array_diff_key( $po, $pot ) ), 0, 5 ), "$locale has strings the template does not" );
		$this->assertSame( count( $pot ), count( $po ), "$locale has a different number of strings" );

		$pot_keys = array_keys( $pot );
		$po_keys  = array_keys( array_intersect_key( $po, $pot ) );
		$first    = self::first_mismatch( $pot_keys, $po_keys );
		$hint     = null === $first ? '' : ( $pot_keys[ $first ] ?? '' );
		$this->assertNull( $first, "$locale does not keep the order of the template, first difference at: $hint" );

		foreach ( $pot as $msgid => $template ) {
			if ( ! isset( $po[ $msgid ] ) ) {
				continue;
			}
			$translations = $po[ $msgid ];
			$this->assertCount( count( $template ) > 1 ? $forms : 1, $translations, "$locale plural forms: $msgid" );
			foreach ( $translations as $translation ) {
				$this->assertNotSame( '', $translation, "$locale untranslated: $msgid" );
				preg_match_all( '/%(\d\$)?[sd]/', $msgid, $a );
				preg_match_all( '/%(\d\$)?[sd]/', $translation, $b );
				$this->assertEqualsCanonicalizing( array_unique( $a[0] ), array_unique( $b[0] ), "$locale placeholders: $msgid" );
			}
		}
		$this->assertFileExists( self::DIR . "cross-source-fact-check-$locale.mo" );
		$this->assertCount( 7, glob( self::DIR . "cross-source-fact-check-$locale-*.json" ), "$locale needs a JSON file per block script" );
		$header = (string) file_get_contents( self::DIR . "cross-source-fact-check-$locale.po" );
		$this->assertStringContainsString( 'nplurals=' . $forms, $header );
	}

	public function test_machine_translations_carry_a_notice(): void {
		foreach ( array( 'fr_FR', 'hu_HU', 'pl_PL', 'sk_SK', 'cs_CZ', 'hr', 'es_ES', 'it_IT', 'nl_NL', 'pt_PT', 'ro_RO', 'bg_BG', 'da_DK', 'sv_SE', 'ga_IE', 'mt_MT' ) as $locale ) {
			$header = (string) file_get_contents( self::DIR . "cross-source-fact-check-$locale.po" );
			$this->assertStringContainsString( 'Machine translation', $header );
		}
	}

	public function test_romanian_and_bulgarian_are_target_languages_with_their_locale_files(): void {
		$this->assertSame( 'Bulgarian', \Factchecker\Lang\Target::names()['bg'] );
		$this->assertSame( 'Romanian', \Factchecker\Lang\Target::names()['ro'] );
		foreach ( array( 'ro' => 'ro_RO', 'bg' => 'bg_BG' ) as $code => $locale ) {
			$this->assertSame( $locale, \Factchecker\Lang\Target::locales()[ $code ] );
			$this->assertFileExists( self::DIR . "cross-source-fact-check-$locale.mo" );
		}
	}

	public function test_danish_and_swedish_carry_their_locale_and_plural_rule(): void {
		foreach ( array( 'da_DK' => 'Danish', 'sv_SE' => 'Swedish' ) as $locale => $name ) {
			$header = (string) file_get_contents( self::DIR . "cross-source-fact-check-$locale.po" );
			$this->assertStringContainsString( "Language: $locale", $header );
			$this->assertStringContainsString( "Language-Team: $name (machine translation)", $header );
			$this->assertStringContainsString( 'nplurals=2; plural=(n != 1);', $header );
		}
	}

	public function test_plural_rules_of_the_new_languages(): void {
		$ro = (string) file_get_contents( self::DIR . 'cross-source-fact-check-ro_RO.po' );
		$bg = (string) file_get_contents( self::DIR . 'cross-source-fact-check-bg_BG.po' );
		$this->assertStringContainsString( 'plural=(n==1 ? 0 : (n==0 || (n%100>0 && n%100<20)) ? 1 : 2)', $ro );
		$this->assertStringContainsString( 'Language: bg_BG', $bg );
		$this->assertStringContainsString( 'Language-Team: Romanian (machine translation)', $ro );
	}

	public function test_irish_and_maltese_carry_their_locale_and_plural_rule(): void {
		foreach ( array( 'ga_IE' => array( 'Irish', 5 ), 'mt_MT' => array( 'Maltese', 4 ) ) as $locale => $expected ) {
			$header = (string) file_get_contents( self::DIR . "cross-source-fact-check-$locale.po" );
			$this->assertStringContainsString( "Language: $locale", $header );
			$this->assertStringContainsString( sprintf( 'Language-Team: %s (machine translation)', $expected[0] ), $header );
			$this->assertStringContainsString( 'nplurals=' . $expected[1], $header );
		}
	}
}
