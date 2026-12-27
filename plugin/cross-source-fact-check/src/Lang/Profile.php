<?php
/**
 * Language profiles for grouping and the rule-based pre-check: stop words,
 * number words, endings, negations, hedge words, month names, abbreviations
 * and the words around casualty counts. Unknown languages get a neutral
 * profile (no stop words, no stemming), so nothing breaks.
 *
 * @package Factchecker
 */

namespace Factchecker\Lang;

/**
 * One language's word lists.
 */
final class Profile {

	public const DEFAULT = 'de';

	/**
	 * Profile data by language code.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function data(): array {
		return array(
			'de' => array(
				'stop'        => array( 'der', 'die', 'das', 'den', 'dem', 'des', 'ein', 'eine', 'einer', 'einem', 'einen', 'eines', 'und', 'oder', 'aber', 'mit', 'von', 'vom', 'zum', 'zur', 'aus', 'für', 'auf', 'bei', 'nach', 'über', 'gegen', 'wegen', 'durch', 'wurde', 'wurden', 'wird', 'werden', 'ist', 'sind', 'hat', 'haben', 'hatte', 'hätten', 'sich', 'nicht', 'mehr', 'neue', 'neuer', 'neues', 'heute', 'jetzt', 'sagt', 'melden', 'meldet', 'berichtet', 'menschen', 'personen' ),
				'numbers'     => array(
					'kein'     => '0',
					'keine'    => '0',
					'keinen'   => '0',
					'ein'      => '1',
					'eine'     => '1',
					'einer'    => '1',
					'zwei'     => '2',
					'drei'     => '3',
					'vier'     => '4',
					'fünf'     => '5',
					'sechs'    => '6',
					'sieben'   => '7',
					'acht'     => '8',
					'neun'     => '9',
					'zehn'     => '10',
					'elf'      => '11',
					'zwölf'    => '12',
					'dreizehn' => '13',
					'vierzehn' => '14',
					'fünfzehn' => '15',
					'zwanzig'  => '20',
				),
				'suffixes'    => array( 'ern', 'en', 'er', 'es', 'em', 'e', 'n', 's' ),
				'negative'    => array( 'nicht', 'kein', 'keine', 'keinen', 'keinem', 'keiner', 'keines', 'nie', 'not', 'no' ),
				'uncertain'   => array( 'möglicherweise', 'vermutlich', 'mutmaßlich', 'angeblich', 'könnte', 'könnten', 'dürfte', 'dürften', 'unbestätigt', 'possibly', 'allegedly', 'reportedly' ),
				'fillers'     => array( 'noch', 'bereits' ),
				'subjects'    => array( 'Menschen', 'Personen', 'Männer', 'Frauen', 'wurden', 'werden', 'sind', 'schwer', 'leicht' ),
				'injured'     => 'Verletzt\w*',
				'dead'        => 'Tote\w*|getötet|gestorben',
				'months'      => array( 'Jänner', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember' ),
				'abbrev'      => array( 'Dr', 'Prof', 'bzw', 'ca', 'Nr', 'Mio', 'Mrd', 'Tsd', 'St', 'Hl', 'Abs', 'Str', 'Bd', 'inkl', 'ggf', 'evtl', 'vgl', 'Mag', 'Ing' ),
				'lower'       => 'a-zäöüß',
				'boilerplate' => 'lesen sie|mehr dazu|jetzt abonnieren|hier klicken|read more',
				'places'      => 'in|bei|nahe|vor|near|at|im',
				'articles'    => 'der|dem|den|die|das|einem|einer',
				'place_kind'  => 'Bezirk|Stadt',
				'upper'       => 'A-ZÄÖÜ',
				'generic'     => array( 'unfall', 'zugunglück', 'erdbeben', 'angriff', 'regierung', 'polizei', 'bericht', 'meldung', 'eilmeldung', 'breaking', 'live', 'krankenhaus', 'untersuchungshaft', 'folge', 'protesten', 'nahen osten' ),
			),
			'en' => array(
				'stop'        => array( 'the', 'a', 'an', 'and', 'or', 'but', 'with', 'from', 'for', 'into', 'onto', 'after', 'before', 'over', 'against', 'about', 'was', 'were', 'will', 'been', 'being', 'is', 'are', 'has', 'have', 'had', 'its', 'their', 'his', 'her', 'not', 'more', 'new', 'says', 'said', 'say', 'today', 'now', 'report', 'reports', 'reported', 'people', 'that', 'this', 'than', 'who', 'what', 'amid', 'as', 'at', 'by', 'in', 'on', 'of', 'to', 'up', 'out' ),
				'numbers'     => array(
					'no'       => '0',
					'one'      => '1',
					'two'      => '2',
					'three'    => '3',
					'four'     => '4',
					'five'     => '5',
					'six'      => '6',
					'seven'    => '7',
					'eight'    => '8',
					'nine'     => '9',
					'ten'      => '10',
					'eleven'   => '11',
					'twelve'   => '12',
					'thirteen' => '13',
					'fourteen' => '14',
					'fifteen'  => '15',
					'twenty'   => '20',
				),
				'suffixes'    => array( 'ing', 'ed', 'es', 'ly', 's' ),
				'negative'    => array( 'not', 'no', 'never', 'none', 'neither', 'nor', 'without', 'denies', 'denied', 'cannot', 'isn', 'wasn', 'aren', 'weren', 'didn', 'doesn', 'don', 'hasn', 'haven' ),
				'uncertain'   => array( 'possibly', 'allegedly', 'reportedly', 'apparently', 'suspected', 'unconfirmed', 'may', 'might', 'could', 'perhaps', 'probably', 'likely' ),
				'fillers'     => array( 'still', 'already', 'yet' ),
				'subjects'    => array( 'people', 'persons', 'men', 'women', 'children', 'were', 'are', 'was', 'seriously', 'slightly', 'severely', 'at', 'least' ),
				'injured'     => 'injured|wounded|hurt',
				'dead'        => 'dead|killed|died|deaths?',
				'months'      => array( 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' ),
				'abbrev'      => array( 'Dr', 'Prof', 'Mr', 'Mrs', 'Ms', 'Jr', 'Sr', 'St', 'No', 'vs', 'etc', 'approx', 'Inc', 'Ltd', 'Corp', 'Gen', 'Sen', 'Rep', 'Gov', 'Col', 'Lt', 'Sgt', 'Mt', 'Jan', 'Feb', 'Mar', 'Apr', 'Jun', 'Jul', 'Aug', 'Sep', 'Sept', 'Oct', 'Nov', 'Dec' ),
				'lower'       => 'a-z',
				'boilerplate' => 'read more|read the full|subscribe now|click here|sign up|related:|more on this',
				'places'      => 'in|at|near|outside|off|from',
				'articles'    => 'the',
				'place_kind'  => 'city|town|district|province',
				'upper'       => 'A-Z',
				'generic'     => array( 'accident', 'earthquake', 'attack', 'government', 'police', 'report', 'news', 'breaking', 'live', 'hospital', 'custody' ),
			),
			'fr' => array(
				'stop'        => array( 'le', 'la', 'les', 'un', 'une', 'des', 'du', 'de', 'et', 'ou', 'mais', 'avec', 'pour', 'dans', 'sur', 'sous', 'par', 'apres', 'après', 'avant', 'contre', 'entre', 'est', 'sont', 'été', 'était', 'ont', 'avait', 'se', 'ne', 'pas', 'plus', 'nouveau', 'nouvelle', 'dit', 'selon', 'aujourd', 'maintenant', 'personnes', 'gens', 'que', 'qui', 'ce', 'cette', 'ces', 'son', 'sa', 'ses', 'leur', 'leurs', 'aux', 'au', 'en' ),
				'numbers'     => array(
					'aucun'    => '0',
					'aucune'   => '0',
					'un'       => '1',
					'une'      => '1',
					'deux'     => '2',
					'trois'    => '3',
					'quatre'   => '4',
					'cinq'     => '5',
					'six'      => '6',
					'sept'     => '7',
					'huit'     => '8',
					'neuf'     => '9',
					'dix'      => '10',
					'onze'     => '11',
					'douze'    => '12',
					'treize'   => '13',
					'quatorze' => '14',
					'quinze'   => '15',
					'vingt'    => '20',
				),
				'suffixes'    => array( 'ements', 'ement', 'ions', 'ion', 'es', 'ent', 's', 'e' ),
				'negative'    => array( 'pas', 'ne', 'non', 'aucun', 'aucune', 'jamais', 'sans', 'nie', 'démenti' ),
				'uncertain'   => array( 'possiblement', 'probablement', 'apparemment', 'présumé', 'présumée', 'supposé', 'selon', 'non-confirmé', 'pourrait', 'pourraient', 'aurait', 'auraient', 'peut-être' ),
				'fillers'     => array( 'encore', 'déjà' ),
				'subjects'    => array( 'personnes', 'hommes', 'femmes', 'enfants', 'ont', 'été', 'sont', 'gravement', 'légèrement' ),
				'injured'     => 'bless\w+',
				'dead'        => 'morts?|tué\w*|décéd\w+|décès',
				'months'      => array( 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre' ),
				'abbrev'      => array( 'Dr', 'Pr', 'M', 'Mme', 'Mlle', 'St', 'Ste', 'env', 'etc', 'cf', 'av', 'bd', 'No' ),
				'lower'       => 'a-zàâçéèêëîïôûùüÿœæ',
				'boilerplate' => 'lire la suite|lire aussi|s.abonner|cliquez ici|en savoir plus|read more',
				'places'      => 'à|a|dans|près de|pres de|en|au|aux|near|at',
				'articles'    => 'le|la|les|l',
				'place_kind'  => 'ville|département|departement|région|region',
				'upper'       => 'A-ZÀÂÇÉÈÊËÎÏÔÛÙÜŸ',
				'generic'     => array( 'accident', 'séisme', 'attaque', 'gouvernement', 'police', 'rapport', 'info', 'urgent', 'direct', 'hôpital' ),
			),
		);
	}

	/**
	 * Codes with a full profile.
	 *
	 * @return string[]
	 */
	public static function supported(): array {
		return array_keys( self::data() );
	}

	/**
	 * Two-letter code of a language tag ("de_AT", "en-GB" become "de", "en").
	 *
	 * @param string $tag Language tag.
	 */
	public static function code( string $tag ): string {
		$tag = strtolower( trim( $tag ) );
		return preg_match( '/^[a-z]{2,3}/', $tag, $m ) ? substr( $m[0], 0, 2 ) : '';
	}

	/**
	 * Profile of a language; unknown or empty codes give the neutral profile.
	 *
	 * @param string $tag Language code or tag.
	 * @return array<string,mixed>
	 */
	public static function get( string $tag ): array {
		$code = self::code( '' === $tag ? self::DEFAULT : $tag );
		$all  = self::data();
		if ( isset( $all[ $code ] ) ) {
			return $all[ $code ];
		}
		return array(
			'stop'        => array(),
			'numbers'     => array(),
			'suffixes'    => array(),
			'negative'    => array(),
			'uncertain'   => array(),
			'fillers'     => array(),
			'subjects'    => array(),
			'injured'     => '(?!)',
			'dead'        => '(?!)',
			'months'      => array(),
			'abbrev'      => array( 'Dr', 'Prof', 'St', 'No' ),
			'lower'       => '\p{Ll}',
			'boilerplate' => 'read more',
			'places'      => 'in|at|near',
			'articles'    => '(?!)',
			'place_kind'  => '(?!)',
			'upper'       => '\p{Lu}',
			'generic'     => array(),
		);
	}

	/**
	 * Whether two language codes can be compared with each other (an unknown language matches all).
	 *
	 * @param string $a First tag.
	 * @param string $b Second tag.
	 */
	public static function same( string $a, string $b ): bool {
		$a = self::code( $a );
		$b = self::code( $b );
		return '' === $a || '' === $b || $a === $b;
	}
}
