<?php
namespace Factchecker\Tests;

use Factchecker\Mirror\LanguageAdapter;
use Factchecker\Mirror\Sync;
use Factchecker\Mirror\Translations;
use PHPUnit\Framework\TestCase;

/**
 * Stand-in for Polylang or WPML: remembers what it was told.
 */
final class FakeLanguages implements LanguageAdapter {
	/** @var array<string,string> */
	public array $known;
	/** @var array<int,array{0:int,1:string,2:array<string,int>}> */
	public array $calls = array();

	public function __construct( array $known ) {
		$this->known = $known;
	}

	public function languages(): array {
		return $this->known;
	}

	public function assign( int $post_id, string $slug, array $siblings ): void {
		$this->calls[] = array( $post_id, $slug, $siblings );
	}
}

final class TranslationLinkTest extends TestCase {

	private function plugin(): FakeLanguages {
		return new FakeLanguages( array( 'de' => 'de_DE', 'en' => 'en_US', 'pt-br' => 'pt_BR', 'fr' => 'fr_FR' ) );
	}

	public function test_slug_matching_exact_locale_and_language_part(): void {
		$l = $this->plugin()->languages();
		$this->assertSame( 'de', Translations::slug_for( 'de', $l ) );
		$this->assertSame( 'de', Translations::slug_for( 'de_DE', $l ) );
		$this->assertSame( 'de', Translations::slug_for( 'de_AT', $l ), 'Regional variant finds the language.' );
		$this->assertSame( 'pt-br', Translations::slug_for( 'pt_BR', $l ) );
		$this->assertSame( 'pt-br', Translations::slug_for( 'pt_PT', $l ), 'Language part of pt matches the slug base.' );
		$this->assertSame( '', Translations::slug_for( 'ro_RO', $l ) );
		$this->assertSame( '', Translations::slug_for( '', $l ) );
	}

	public function test_post_gets_its_language_and_the_siblings_in_other_languages(): void {
		$plugin = $this->plugin();
		$this->assertTrue( Translations::assign_with( $plugin, 10, 'de_DE', array( 11 => 'en_US', 12 => 'fr_FR' ) ) );
		$this->assertSame( array( array( 10, 'de', array( 'en' => 11, 'fr' => 12 ) ) ), $plugin->calls );
	}

	public function test_unknown_language_changes_nothing(): void {
		$plugin = $this->plugin();
		$this->assertFalse( Translations::assign_with( $plugin, 10, 'ro_RO', array( 11 => 'en_US' ) ) );
		$this->assertSame( array(), $plugin->calls );
	}

	public function test_siblings_in_the_same_or_an_unknown_language_are_not_linked(): void {
		$plugin = $this->plugin();
		Translations::assign_with( $plugin, 10, 'de_DE', array( 11 => 'de_AT', 12 => 'ro_RO', 13 => 'en_US', 14 => 'en_GB' ) );
		$this->assertSame( array( 'en' => 13 ), $plugin->calls[0][2], 'One version per language.' );
	}

	public function test_without_a_group_there_are_no_siblings(): void {
		$plugin = $this->plugin();
		Translations::assign_with( $plugin, 10, 'en_US', array() );
		$this->assertSame( array( array( 10, 'en', array() ) ), $plugin->calls );
	}

	public function test_language_and_group_travel_with_the_post_meta(): void {
		$this->assertContains( Translations::META_LANG, Sync::META );
		$this->assertContains( Translations::META_GROUP, Sync::META );
	}
}
