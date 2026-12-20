<?php
/**
 * Names of the standard sections in several languages, so "Sport" and
 * "Sports", "Politik" and "Politics" are recognised as the same section
 * instead of becoming two categories.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

defined( 'ABSPATH' ) || exit;

/**
 * Equivalent section names.
 */
final class SectionNames {

	/**
	 * Groups of names that mean the same section.
	 *
	 * @return array<string,string[]>
	 */
	public static function groups(): array {
		return array(
			'news'     => array( 'News', 'Nachrichten', 'Actualités', 'Noticias', 'Notizie', 'Nieuws', 'Wiadomości', 'Hírek', 'Správy', 'Zprávy' ),
			'breaking' => array( 'Breaking news', 'Eilmeldung', 'Eilmeldungen', 'Dernière minute', 'Última hora', 'Ultime notizie', 'Laatste nieuws', 'Najnowsze', 'Friss', 'Aktuálne' ),
			'politics' => array( 'Politics', 'Politik', 'Politique', 'Política', 'Politica', 'Politiek', 'Polityka', 'Politika' ),
			'business' => array( 'Business', 'Wirtschaft', 'Économie', 'Economie', 'Economía', 'Economia', 'Economie', 'Gospodarka', 'Gazdaság', 'Ekonomika', 'Ekonomika', 'Finanzen' ),
			'local'    => array( 'Local & crime', 'Chronik', 'Lokales', 'Crime', 'Faits divers', 'Sucesos', 'Cronaca', 'Kronika', 'Krónika', 'Černá kronika' ),
			'world'    => array( 'World', 'Welt', 'International', 'Ausland', 'Monde', 'Mundo', 'Mondo', 'Wereld', 'Świat', 'Svět', 'Svet', 'Külföld', 'Zahraničí', 'Zahraničie' ),
			'science'  => array( 'Science', 'Wissenschaft', 'Wissen', 'Sciences', 'Ciencia', 'Scienza', 'Wetenschap', 'Nauka', 'Tudomány', 'Věda', 'Veda' ),
			'culture'  => array( 'Culture', 'Kultur', 'Cultura', 'Cultuur', 'Kultura', 'Kultúra', 'Kultura' ),
			'sports'   => array( 'Sports', 'Sport', 'Deportes', 'Deporte', 'Sporty' ),
			'regional' => array( 'Regional', 'Regionales', 'Régional', 'Regionalnie', 'Regionální', 'Regionális', 'Regionálne', 'Regio' ),
			'other'    => array( 'Other', 'Sonstiges', 'Divers', 'Otros', 'Altro', 'Overig', 'Inne', 'Egyéb', 'Iné', 'Ostatní' ),
		);
	}

	/**
	 * Group of a name, empty when it is not a standard name.
	 *
	 * @param string $name Section name.
	 */
	public static function group( string $name ): string {
		$key = Sections::key( $name );
		if ( '' === $key ) {
			return '';
		}
		foreach ( self::groups() as $group => $names ) {
			foreach ( $names as $candidate ) {
				if ( Sections::key( $candidate ) === $key ) {
					return $group;
				}
			}
		}
		return '';
	}

	/**
	 * Whether two names mean the same section (equal, or in one group).
	 *
	 * @param string $a Name.
	 * @param string $b Name.
	 */
	public static function same( string $a, string $b ): bool {
		$ka = Sections::key( $a );
		if ( '' === $ka ) {
			return false;
		}
		if ( Sections::key( $b ) === $ka ) {
			return true;
		}
		$group = self::group( $a );
		return '' !== $group && self::group( $b ) === $group;
	}

	/**
	 * Which of the given category names stands for each standard section.
	 *
	 * @param string[] $names Names of existing categories (under the parent category).
	 * @return array<string,string[]> Group => the existing names that belong to it (empty when none).
	 */
	public static function assign( array $names ): array {
		$out = array();
		foreach ( array_keys( self::groups() ) as $group ) {
			$out[ $group ] = array();
		}
		foreach ( $names as $name ) {
			$group = self::group( (string) $name );
			if ( '' !== $group ) {
				$out[ $group ][] = (string) $name;
			}
		}
		return $out;
	}
}
