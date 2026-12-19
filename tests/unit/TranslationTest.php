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

	public function test_german_translation_is_complete_and_keeps_placeholders(): void {
		$pot = self::entries( self::DIR . 'cross-source-fact-check.pot' );
		$po  = self::entries( self::DIR . 'cross-source-fact-check-de_DE.po' );
		$this->assertNotEmpty( $pot );
		foreach ( array_keys( $pot ) as $msgid ) {
			$this->assertArrayHasKey( $msgid, $po, "missing: $msgid" );
			foreach ( $po[ $msgid ] as $translation ) {
				$this->assertNotSame( '', $translation, "untranslated: $msgid" );
				preg_match_all( '/%(\d\$)?[sd]/', $msgid, $a );
				preg_match_all( '/%(\d\$)?[sd]/', $translation, $b );
				$this->assertEqualsCanonicalizing( array_unique( $a[0] ), array_unique( $b[0] ), "placeholders: $msgid" );
			}
		}
		$this->assertFileExists( self::DIR . 'cross-source-fact-check-de_DE.mo' );
	}
}
