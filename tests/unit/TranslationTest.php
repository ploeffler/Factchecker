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
			'sl_SI' => array( 'sl_SI', 4 ),
			'el'    => array( 'el', 2 ),
			'fi'    => array( 'fi', 2 ),
			'et'    => array( 'et', 2 ),
			'lt_LT' => array( 'lt_LT', 3 ),
			'lv'    => array( 'lv', 3 ),
		);
	}

	/**
	 * @dataProvider languages
	 */
	public function test_translation_is_complete_and_keeps_placeholders( string $locale, int $forms ): void {
		$pot = self::entries( self::DIR . 'cross-source-fact-check.pot' );
		$po  = self::entries( self::DIR . "cross-source-fact-check-$locale.po" );
		$this->assertNotEmpty( $pot );
		// Only the first offenders are compared: with more than 1500 strings, comparing the
		// whole arrays costs more time than the check itself.
		$missing = array();
		$wrong   = array();
		$empty   = array();
		$marks   = array();
		foreach ( $pot as $msgid => $forms_expected ) {
			if ( ! isset( $po[ $msgid ] ) ) {
				$missing[] = $msgid;
				continue;
			}
			if ( count( $po[ $msgid ] ) !== ( count( $forms_expected ) > 1 ? $forms : 1 ) ) {
				$wrong[] = $msgid;
			}
			foreach ( $po[ $msgid ] as $translation ) {
				if ( '' === $translation ) {
					$empty[] = $msgid;
					continue;
				}
				preg_match_all( '/%(\d\$)?[sd]/', $msgid, $in_template );
				preg_match_all( '/%(\d\$)?[sd]/', $translation, $in_translation );
				$wanted = array_values( array_unique( $in_template[0] ) );
				$found  = array_values( array_unique( $in_translation[0] ) );
				sort( $wanted );
				sort( $found );
				if ( $wanted !== $found ) {
					$marks[] = $msgid;
				}
			}
		}
		$this->assertSame( array(), array_slice( $missing, 0, 5 ), "$locale missing: " . implode( ' | ', array_slice( $missing, 0, 5 ) ) );
		$this->assertSame( array(), array_slice( $wrong, 0, 5 ), "$locale plural forms: " . implode( ' | ', array_slice( $wrong, 0, 5 ) ) );
		$this->assertSame( array(), array_slice( array_values( array_unique( $empty ) ), 0, 5 ), "$locale untranslated: " . implode( ' | ', array_slice( array_unique( $empty ), 0, 5 ) ) );
		$this->assertSame( array(), array_slice( array_values( array_unique( $marks ) ), 0, 5 ), "$locale placeholders: " . implode( ' | ', array_slice( array_unique( $marks ), 0, 5 ) ) );
		$extra = array_values( array_diff( array_keys( $po ), array_keys( $pot ) ) );
		$this->assertSame( array(), array_slice( $extra, 0, 5 ), "$locale has strings the template does not: " . implode( ' | ', array_slice( $extra, 0, 5 ) ) );
		// The order of the shared strings stays the order of the template.
		$order = array_keys( array_intersect_key( $po, $pot ) );
		$first = null;
		foreach ( array_keys( $pot ) as $i => $msgid ) {
			if ( ( $order[ $i ] ?? null ) !== $msgid ) {
				$first = $msgid;
				break;
			}
		}
		$this->assertNull( $first, "$locale changes the order at: $first" );
		$this->assertCount( count( $pot ), $po, "$locale has strings the template does not" );
		$this->assertFileExists( self::DIR . "cross-source-fact-check-$locale.mo" );
		$this->assertCount( 7, glob( self::DIR . "cross-source-fact-check-$locale-*.json" ), "$locale needs a JSON file per block script" );
		$header = (string) file_get_contents( self::DIR . "cross-source-fact-check-$locale.po" );
		$this->assertStringContainsString( 'nplurals=' . $forms, $header );
	}

	public function test_machine_translations_carry_a_notice(): void {
		foreach ( array( 'fr_FR', 'hu_HU', 'pl_PL', 'sk_SK', 'cs_CZ', 'hr', 'es_ES', 'it_IT', 'nl_NL', 'pt_PT', 'ro_RO', 'bg_BG', 'da_DK', 'sv_SE', 'ga_IE', 'mt_MT', 'sl_SI', 'el', 'fi', 'et', 'lt_LT', 'lv' ) as $locale ) {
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
