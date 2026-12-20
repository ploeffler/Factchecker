<?php
use Factchecker\Lang\LocaleFallback;
use Factchecker\Publish\CategoryMerge;
use Factchecker\Publish\SectionNames;
use PHPUnit\Framework\TestCase;

final class SectionNamesTest extends TestCase {

	public function test_regional_variants_use_the_shipped_translation(): void {
		$available = array( 'de_DE', 'fr_FR', 'hu_HU', 'pl_PL', 'sk_SK' );
		$this->assertSame( 'de_DE', LocaleFallback::resolve( 'de_AT', $available ) );
		$this->assertSame( 'de_DE', LocaleFallback::resolve( 'de_CH_informal', $available ) );
		$this->assertSame( 'fr_FR', LocaleFallback::resolve( 'fr_CA', $available ) );
		$this->assertSame( 'de_DE', LocaleFallback::resolve( 'de_DE', $available ) );
		$this->assertSame( 'pt_PT', LocaleFallback::resolve( 'pt_BR', array( 'pt_PT', 'de_DE' ) ) );
		$this->assertSame( 'cs_CZ', LocaleFallback::resolve( 'cs', array( 'cs_CZ' ) ) );
	}

	public function test_english_and_unknown_languages_get_no_fallback(): void {
		$available = array( 'de_DE', 'fr_FR' );
		$this->assertSame( '', LocaleFallback::resolve( 'en_GB', $available ) );
		$this->assertSame( '', LocaleFallback::resolve( 'en_US', $available ) );
		$this->assertSame( '', LocaleFallback::resolve( 'ja', $available ) );
	}

	public function test_missing_mo_file_is_replaced_by_the_base_language_file(): void {
		$dir = sys_get_temp_dir() . '/fc-lang-' . uniqid();
		mkdir( $dir );
		touch( $dir . '/cross-source-fact-check-de_DE.mo' );
		$this->assertSame( $dir . '/cross-source-fact-check-de_DE.mo', LocaleFallback::mofile( $dir . '/cross-source-fact-check-de_AT.mo', 'cross-source-fact-check' ) );
		$this->assertSame( $dir . '/cross-source-fact-check-en_GB.mo', LocaleFallback::mofile( $dir . '/cross-source-fact-check-en_GB.mo', 'cross-source-fact-check' ) );
		$this->assertSame( $dir . '/other-de_AT.mo', LocaleFallback::mofile( $dir . '/other-de_AT.mo', 'other' ) );
		unlink( $dir . '/cross-source-fact-check-de_DE.mo' );
		rmdir( $dir );
	}

	public function test_standard_names_in_other_languages_are_the_same_section(): void {
		$this->assertTrue( SectionNames::same( 'Sports', 'Sport' ) );
		$this->assertTrue( SectionNames::same( 'Politics', 'Politik' ) );
		$this->assertTrue( SectionNames::same( 'World', 'Ausland' ) );
		$this->assertTrue( SectionNames::same( 'World', 'International' ) );
		$this->assertTrue( SectionNames::same( 'Wirtschaft', 'business' ) );
		$this->assertFalse( SectionNames::same( 'Sports', 'Politik' ) );
		$this->assertFalse( SectionNames::same( 'Chronik', 'Zeitgeschehen' ), 'unknown names are not guessed' );
		$this->assertFalse( SectionNames::same( '', '' ) );
	}

	public function test_duplicate_sections_are_merged_into_the_one_in_the_site_language(): void {
		$terms = array(
			array( 'id' => 3, 'parent' => 0, 'name' => 'News', 'count' => 0 ),
			array( 'id' => 45, 'parent' => 3, 'name' => 'Sports', 'count' => 6 ),
			array( 'id' => 46, 'parent' => 45, 'name' => 'Sport', 'count' => 2 ),
			array( 'id' => 84, 'parent' => 3, 'name' => 'Politics', 'count' => 3 ),
			array( 'id' => 90, 'parent' => 3, 'name' => 'Politik', 'count' => 1 ),
			array( 'id' => 27, 'parent' => 3, 'name' => 'Ausland', 'count' => 4 ),
			array( 'id' => 4, 'parent' => 3, 'name' => 'World', 'count' => 5 ),
			array( 'id' => 5, 'parent' => 3, 'name' => 'Chronik', 'count' => 5 ),
		);
		$plan = CategoryMerge::plan( $terms, array( 'Politik', 'Ausland', 'Sport' ) );
		$this->assertContains( array( 'from' => 46, 'into' => 45 ), $plan, 'sub-section repeating its parent' );
		$this->assertContains( array( 'from' => 84, 'into' => 90 ), $plan, 'the name in the language of the posts stays' );
		$this->assertContains( array( 'from' => 4, 'into' => 27 ), $plan );
		$this->assertCount( 3, $plan, 'Chronik has no twin' );
		$this->assertSame( array(), CategoryMerge::plan( array( $terms[0], $terms[5], $terms[7] ) ) );
	}
}
