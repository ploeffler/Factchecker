<?php
/**
 * Event grouping, ported from PersonalNewsHost (scripts/editorial_pipeline.py,
 * GPL-3.0, ploeffler/PersonalNewsHost): same_event(), grouping() and helpers.
 *
 * An article is an array with id, title, text, published_at, first_seen_at
 * and (for the pair judge) publisher.
 *
 * @package Factchecker
 */

namespace Factchecker\Grouping;

use Factchecker\Lang\Profile;

/**
 * Conservative, rule-based event match with optional model decisions for
 * borderline pairs.
 */
final class EventMatcher {

	/** Reports further apart than this are usually follow-ups of a running story. */
	public const PAIR_MAX_HOURS_APART = 6;

	/**
	 * One place, its spellings across languages: canonical key => variants.
	 *
	 * A place has one spelling per language (exonym, endonym, transliteration).
	 * Grouping compares the canonical key, so these spellings never split one
	 * story into two events; the display keeps the text of the source.
	 *
	 * Maintained by hand, one place per line: add spellings to the list of an
	 * existing key or add a new key. Keys are folded (lower case, ASCII where
	 * possible) and must be unique, spellings must not appear under two keys.
	 * Inflected forms (Polish "Kijowie", Russian "Москве") are listed as
	 * spellings where they are common in the news.
	 *
	 * @var array<string,string[]>
	 */
	public const PLACE_SPELLINGS = array(
		// Deutschland, Österreich, Schweiz.
		'berlin'          => array( 'Berlin', 'Берлин', 'Берлін' ),
		'wien'            => array( 'Wien', 'Vienna', 'Вена', 'Wiedeń' ),
		'bern'            => array( 'Bern', 'Berne', 'Берн', 'Berno' ),
		'muenchen'        => array( 'München', 'Munich', 'Мюнхен', 'Monachium' ),
		'koeln'           => array( 'Köln', 'Cologne', 'Кёльн', 'Kolonia' ),
		'frankfurt'       => array( 'Frankfurt', 'Francfort', 'Франкфурт' ),
		'hamburg'         => array( 'Hamburg', 'Hambourg', 'Гамбург' ),
		'stuttgart'       => array( 'Stuttgart', 'Штутгарт' ),
		'nuernberg'       => array( 'Nürnberg', 'Nuremberg', 'Нюрнберг' ),
		'dresden'         => array( 'Dresden', 'Dresde', 'Дрезден' ),
		'leipzig'         => array( 'Leipzig', 'Лейпциг' ),
		'hannover'        => array( 'Hannover', 'Hanover', 'Ганновер' ),
		'bremen'          => array( 'Bremen', 'Brême', 'Бремен' ),
		'duesseldorf'     => array( 'Düsseldorf', 'Dusseldorf', 'Дюссельдорф' ),
		'graz'            => array( 'Graz', 'Грац' ),
		'linz'            => array( 'Linz', 'Линц' ),
		'salzburg'        => array( 'Salzburg', 'Salzbourg', 'Зальцбург' ),
		'innsbruck'       => array( 'Innsbruck', 'Инсбрук' ),
		'zuerich'         => array( 'Zürich', 'Zurich', 'Цюрих' ),
		'genf'            => array( 'Genf', 'Geneva', 'Genève', 'Женева', 'Genewa' ),
		'basel'           => array( 'Basel', 'Bâle', 'Базель' ),
		// Nachbarländer und Hauptstädte Europas.
		'prag'            => array( 'Prag', 'Prague', 'Praha', 'Praze', 'Прага' ),
		'warschau'        => array( 'Warschau', 'Warsaw', 'Varsovie', 'Warszawa', 'Warszawie', 'Варшава' ),
		'bratislava'      => array( 'Bratislava', 'Pressburg', 'Братислава' ),
		'budapest'        => array( 'Budapest', 'Будапешт' ),
		'ljubljana'       => array( 'Ljubljana', 'Laibach', 'Любляна' ),
		'zagreb'          => array( 'Zagreb', 'Agram', 'Загреб' ),
		'belgrad'         => array( 'Belgrad', 'Belgrade', 'Белград', 'Београд' ),
		'sarajevo'        => array( 'Sarajevo', 'Сарајево', 'Сараево' ),
		'skopje'          => array( 'Skopje', 'Скопје', 'Скопье' ),
		'tirana'          => array( 'Tirana', 'Тирана' ),
		'bukarest'        => array( 'Bukarest', 'Bucharest', 'București', 'Bucuresti', 'Бухарест' ),
		'sofia'           => array( 'Sofia', 'София' ),
		'athen'           => array( 'Athen', 'Athens', 'Athènes', 'Atene', 'Ateny', 'Афины', 'Αθήνα' ),
		'rom'             => array( 'Rom', 'Rome', 'Roma', 'Рим' ),
		'mailand'         => array( 'Mailand', 'Milan', 'Milano', 'Милан' ),
		'venedig'         => array( 'Venedig', 'Venice', 'Venezia', 'Венеция' ),
		'madrid'          => array( 'Madrid', 'Мадрид' ),
		'lissabon'        => array( 'Lissabon', 'Lisbon', 'Lisboa', 'Лиссабон' ),
		'paris'           => array( 'Paris', 'Париж' ),
		'london'          => array( 'London', 'Londres', 'Londyn', 'Лондон' ),
		'dublin'          => array( 'Dublin', 'Дублин' ),
		'amsterdam'       => array( 'Amsterdam', 'Амстердам' ),
		'bruessel'        => array( 'Brüssel', 'Brussels', 'Bruxelles', 'Brussel', 'Брюссель' ),
		'kopenhagen'      => array( 'Kopenhagen', 'Copenhagen', 'Copenhague', 'København', 'Копенгаген' ),
		'stockholm'       => array( 'Stockholm', 'Стокгольм' ),
		'oslo'            => array( 'Oslo', 'Осло' ),
		'helsinki'        => array( 'Helsinki', 'Helsingfors', 'Хельсинки' ),
		// Östliches Europa.
		'moskau'          => array( 'Moskau', 'Moscow', 'Moscou', 'Moskwa', 'Москва', 'Москве' ),
		'kiew'            => array( 'Kiew', 'Kyjiw', 'Kyiv', 'Kiev', 'Kijów', 'Kijow', 'Kijowa', 'Kijowie', 'Київ', 'Києві', 'Киев', 'Киеве' ),
		'minsk'           => array( 'Minsk', 'Mińsk', 'Мінск', 'Минск' ),
		'chisinau'        => array( 'Chișinău', 'Chisinau', 'Kischinau', 'Кишинёв' ),
		'vilnius'         => array( 'Vilnius', 'Wilna', 'Wilno', 'Вильнюс' ),
		'danzig'          => array( 'Danzig', 'Gdańsk', 'Gdansk', 'Гданьск' ),
		'krakau'          => array( 'Krakau', 'Kraków', 'Krakow', 'Cracow', 'Cracovie', 'Краков' ),
		'breslau'         => array( 'Breslau', 'Wrocław', 'Wroclaw', 'Вроцлав' ),
		// Schwerpunktorte in der Ukraine.
		'charkiw'         => array( 'Charkiw', 'Kharkiv', 'Kharkov', 'Charków', 'Харьков', 'Харків' ),
		'odessa'          => array( 'Odessa', 'Odesa', 'Одесса', 'Одеса' ),
		'lwiw'            => array( 'Lwiw', 'Lviv', 'Lwów', 'Lemberg', 'Львов', 'Львів' ),
		'donezk'          => array( 'Donezk', 'Donetsk', 'Donieck', 'Донецк', 'Донецьк' ),
		'saporischschja'  => array( 'Saporischschja', 'Zaporizhzhia', 'Запоріжжя', 'Запорожье' ),
		'cherson'         => array( 'Cherson', 'Kherson', 'Херсон' ),
		'mariupol'        => array( 'Mariupol', 'Маріуполь', 'Мариуполь' ),
		'sewastopol'      => array( 'Sewastopol', 'Sevastopol', 'Севастополь' ),
		'dnjipro'         => array( 'Dnipro', 'Dnjepr', 'Dnepr', 'Dniepr', 'Дніпро', 'Днепр' ),
		'mykolajiw'       => array( 'Mykolajiw', 'Mykolaiv', 'Mikołajów', 'Миколаїв', 'Николаев' ),
		// Naher Osten.
		'jerusalem'       => array( 'Jerusalem', 'Jérusalem', 'Jerozolima', 'Иерусалим' ),
		'tel_aviv'        => array( 'Tel Aviv', 'Тель-Авив' ),
		'gaza'            => array( 'Gaza', 'Газа' ),
		'kairo'           => array( 'Kairo', 'Cairo', 'Le Caire', 'Каир' ),
		'damaskus'        => array( 'Damaskus', 'Damascus', 'Damas', 'Дамаск' ),
		'beirut'          => array( 'Beirut', 'Beyrouth', 'Бейрут' ),
		'teheran'         => array( 'Teheran', 'Tehran', 'Téhéran', 'Тегеран' ),
		'bagdad'          => array( 'Bagdad', 'Baghdad', 'Багдад' ),
		'riad'            => array( 'Riad', 'Riyadh', 'Эр-Рияд' ),
		// Weitere häufige Orte.
		'istanbul'        => array( 'Istanbul', 'Стамбул' ),
		'ankara'          => array( 'Ankara', 'Анкара' ),
		'washington'      => array( 'Washington', 'Вашингтон' ),
		'new_york'        => array( 'New York', 'Нью-Йорк' ),
		'peking'          => array( 'Peking', 'Beijing', 'Pékin', 'Pekin', 'Пекин' ),
		'tokyo'           => array( 'Tokyo', 'Tokio', 'Токио' ),
		// Länder (für den Vergleich von Land und Stadt, siehe CITIES_BY_COUNTRY).
		'deutschland'     => array( 'Deutschland', 'Germany', 'Allemagne', 'Германии', 'Германия' ),
		'oesterreich'     => array( 'Österreich', 'Austria', 'Autriche', 'Австрии', 'Австрия' ),
		'schweiz'         => array( 'Schweiz', 'Switzerland', 'Suisse', 'Швейцарии', 'Швейцария' ),
		'frankreich'      => array( 'Frankreich', 'France', 'Франции', 'Франция' ),
		'italien'         => array( 'Italien', 'Italy', 'Italie', 'Италии', 'Италия' ),
		'spanien'         => array( 'Spanien', 'Spain', 'Espagne', 'Испании', 'Испания' ),
		'portugal'        => array( 'Португалии', 'Португалия' ),
		'niederlande'     => array( 'Niederlanden', 'Niederlande', 'Netherlands', 'Нидерландах' ),
		'belgien'         => array( 'Belgien', 'Belgium', 'Belgique', 'Бельгии' ),
		'polen'           => array( 'Polen', 'Poland', 'Pologne', 'Польше' ),
		'tschechien'      => array( 'Tschechien', 'Czechia', 'Чехии' ),
		'slowakei'        => array( 'Slowakei', 'Slovakia', 'Словакии' ),
		'ungarn'          => array( 'Ungarn', 'Hungary', 'Hongrie', 'Венгрии' ),
		'slowenien'       => array( 'Slowenien', 'Slovenia', 'Словении' ),
		'kroatien'        => array( 'Kroatien', 'Croatia', 'Croatie', 'Хорватии' ),
		'serbien'         => array( 'Serbien', 'Serbia', 'Serbie', 'Сербии' ),
		'bosnien'         => array( 'Bosnien', 'Bosnia', 'Боснии' ),
		'nordmazedonien'  => array( 'Nordmazedonien', 'North Macedonia' ),
		'albanien'        => array( 'Albanien', 'Albania', 'Албании' ),
		'rumaenien'       => array( 'Rumänien', 'Romania', 'Roumanie', 'Румынии' ),
		'bulgarien'       => array( 'Bulgarien', 'Bulgaria', 'Bulgarie', 'Болгарии' ),
		'griechenland'    => array( 'Griechenland', 'Greece', 'Grèce', 'Греции' ),
		'daenemark'       => array( 'Dänemark', 'Denmark', 'Дании' ),
		'schweden'        => array( 'Schweden', 'Sweden', 'Suède', 'Швеции' ),
		'norwegen'        => array( 'Norwegen', 'Norway', 'Норвегии' ),
		'finnland'        => array( 'Finnland', 'Finland', 'Финляндии' ),
		'irland'          => array( 'Irland', 'Ireland', 'Irlande', 'Ирландии' ),
		'grossbritannien' => array( 'Großbritannien', 'Britain', 'England', 'Великобритании' ),
		'russland'        => array( 'Russland', 'Russia', 'Russie', 'России', 'Россия' ),
		'ukraine'         => array( 'Украине', 'Україні', 'Украина', 'Україна' ),
		'belarus'         => array( 'Weißrussland', 'Беларуси' ),
		'moldau'          => array( 'Moldau', 'Moldova', 'Молдове' ),
		'litauen'         => array( 'Litauen', 'Lithuania', 'Литве' ),
		'tuerkei'         => array( 'Türkei', 'Turkey', 'Türkiye', 'Турции' ),
		'aegypten'        => array( 'Ägypten', 'Egypt', 'Египте' ),
		'syrien'          => array( 'Syrien', 'Syria', 'Syrie', 'Сирии' ),
		'libanon'         => array( 'Libanon', 'Lebanon', 'Liban', 'Ливане' ),
		'israel'          => array( 'Israël', 'Израиле', 'Израиль' ),
		'iran'            => array( 'Иране', 'Иран' ),
		'irak'            => array( 'Irak', 'Iraq', 'Ираке' ),
		'saudi_arabien'   => array( 'Saudi-Arabien', 'Saudi Arabia' ),
		'usa'             => array( 'United States', 'Vereinigten Staaten', 'США' ),
		'china'           => array( 'Chine', 'Китае', 'Китай' ),
		'japan'           => array( 'Japon', 'Японии' ),
	);

	/**
	 * Listed cities by country: a report naming only the country and one
	 * naming a city in it do not contradict each other.
	 *
	 * @var array<string,string[]>
	 */
	public const CITIES_BY_COUNTRY = array(
		'deutschland'     => array( 'berlin', 'muenchen', 'koeln', 'frankfurt', 'hamburg', 'stuttgart', 'nuernberg', 'dresden', 'leipzig', 'hannover', 'bremen', 'duesseldorf' ),
		'oesterreich'     => array( 'wien', 'graz', 'linz', 'salzburg', 'innsbruck' ),
		'schweiz'         => array( 'bern', 'zuerich', 'genf', 'basel' ),
		'tschechien'      => array( 'prag' ),
		'polen'           => array( 'warschau', 'danzig', 'krakau', 'breslau' ),
		'slowakei'        => array( 'bratislava' ),
		'ungarn'          => array( 'budapest' ),
		'slowenien'       => array( 'ljubljana' ),
		'kroatien'        => array( 'zagreb' ),
		'serbien'         => array( 'belgrad' ),
		'bosnien'         => array( 'sarajevo' ),
		'nordmazedonien'  => array( 'skopje' ),
		'albanien'        => array( 'tirana' ),
		'rumaenien'       => array( 'bukarest' ),
		'bulgarien'       => array( 'sofia' ),
		'griechenland'    => array( 'athen' ),
		'italien'         => array( 'rom', 'mailand', 'venedig' ),
		'spanien'         => array( 'madrid' ),
		'portugal'        => array( 'lissabon' ),
		'frankreich'      => array( 'paris' ),
		'grossbritannien' => array( 'london' ),
		'irland'          => array( 'dublin' ),
		'niederlande'     => array( 'amsterdam' ),
		'belgien'         => array( 'bruessel' ),
		'daenemark'       => array( 'kopenhagen' ),
		'schweden'        => array( 'stockholm' ),
		'norwegen'        => array( 'oslo' ),
		'finnland'        => array( 'helsinki' ),
		'russland'        => array( 'moskau' ),
		'ukraine'         => array( 'kiew', 'charkiw', 'odessa', 'lwiw', 'donezk', 'saporischschja', 'cherson', 'mariupol', 'sewastopol', 'dnjipro', 'mykolajiw' ),
		'belarus'         => array( 'minsk' ),
		'moldau'          => array( 'chisinau' ),
		'litauen'         => array( 'vilnius' ),
		'israel'          => array( 'jerusalem', 'tel_aviv' ),
		'aegypten'        => array( 'kairo' ),
		'syrien'          => array( 'damaskus' ),
		'libanon'         => array( 'beirut' ),
		'iran'            => array( 'teheran' ),
		'irak'            => array( 'bagdad' ),
		'saudi_arabien'   => array( 'riad' ),
		'tuerkei'         => array( 'istanbul', 'ankara' ),
		'usa'             => array( 'washington', 'new_york' ),
		'china'           => array( 'peking' ),
		'japan'           => array( 'tokyo' ),
	);

	/**
	 * Folded spelling => canonical key, built once from PLACE_SPELLINGS.
	 *
	 * @var array<string,string>|null
	 */
	private static ?array $place_keys = null;

	/**
	 * Model decisions for borderline pairs, keyed by pair_key().
	 *
	 * @var array<string,bool>
	 */
	private array $decisions;

	/**
	 * Whether reports in different languages may be put to the model.
	 *
	 * @var bool
	 */
	private bool $cross_language;

	/**
	 * Per-article cache of stems and places, keyed by id.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $cache = array();

	/**
	 * Creates a matcher.
	 *
	 * @param array<string,mixed> $decisions      Stored model decisions; non-boolean values are ignored.
	 * @param bool                $cross_language Let the model compare reports in different languages.
	 */
	public function __construct( array $decisions = array(), bool $cross_language = true ) {
		$this->decisions      = array_filter( $decisions, 'is_bool' );
		$this->cross_language = $cross_language;
	}

	/**
	 * Articles in different languages are not compared by word stems; cross_candidate() finds them by names and numbers.
	 *
	 * @param array<string,mixed> $first  Article.
	 * @param array<string,mixed> $second Article.
	 */
	public static function same_language( array $first, array $second ): bool {
		return Profile::same( (string) ( $first['language'] ?? '' ), (string) ( $second['language'] ?? '' ) );
	}

	/**
	 * Order-independent key of a pair.
	 *
	 * @param array<string,mixed> $first  Article.
	 * @param array<string,mixed> $second Article.
	 */
	public static function pair_key( array $first, array $second ): string {
		$ids = array( (string) $first['id'], (string) $second['id'] );
		sort( $ids, SORT_STRING );
		return implode( '|', $ids );
	}

	/**
	 * When an article was first reported: the earlier of publication and first sight.
	 *
	 * @param array<string,mixed> $article Article.
	 */
	public static function age( array $article ): int {
		$first = (int) ( ( $article['first_seen_at'] ?? 0 ) ?: ( $article['published_at'] ?? 0 ) );
		$pub   = (int) ( $article['published_at'] ?? 0 );
		return $pub ? min( $first, $pub ) : $first;
	}

	/**
	 * Canonical key of a place name: spellings listed in PLACE_SPELLINGS map to
	 * one key, everything else stays its folded self.
	 *
	 * @param string $place Place name as captured from the text.
	 */
	public static function canonical_place( string $place ): string {
		if ( null === self::$place_keys ) {
			self::$place_keys = array();
			foreach ( self::PLACE_SPELLINGS as $canonical => $spellings ) {
				self::$place_keys[ $canonical ] = $canonical;
				foreach ( $spellings as $spelling ) {
					self::$place_keys[ Text::fold( $spelling ) ] = $canonical;
				}
			}
		}
		$folded = Text::fold( $place );
		return self::$place_keys[ $folded ] ?? $folded;
	}

	/**
	 * Place names after "in", "bei", "vor" … in a headline or text, as
	 * canonical keys (see canonical_place()).
	 *
	 * @param string $text Text.
	 * @param string $lang Language code of the text.
	 * @return array<string,true>
	 */
	public static function places( string $text, string $lang = Profile::DEFAULT ): array {
		$p       = Profile::get( $lang );
		$kind    = '(?!)' === $p['place_kind'] ? '' : '(?:(?:' . $p['place_kind'] . ')\\s+)?';
		$article = '(?!)' === $p['articles'] ? '' : '(?:(?:' . $p['articles'] . ')\\s+)?';
		$name    = '[' . $p['upper'] . '][\\w\\-]+(?:\\s+[' . $p['upper'] . '][\\w\\-]+){0,1}';
		preg_match_all( '/(*UCP)\\b(?:' . $p['places'] . ')\\s+' . $article . $kind . '(' . $name . ')/u', $text, $matches );
		$result = array();
		foreach ( $matches[1] as $match ) {
			$place = self::canonical_place( $match );
			// German nouns are capitalized: "in Israel Regierungsgegner", "in Folge Tausende".
			$parts = preg_split( '/\s+/u', $match );
			if ( count( $parts ) > 1 && ! isset( self::$place_keys[ $place ] ) ) {
				$first = self::canonical_place( $parts[0] );
				if ( isset( self::$place_keys[ $first ] ) || in_array( $first, $p['generic'], true ) ) {
					$place = $first;
				}
			}
			if ( ! in_array( $place, $p['generic'], true ) && ! Stemmer::is_stop_word( $place, $lang ) ) {
				$result[ $place ] = true;
			}
		}
		return $result;
	}

	/**
	 * First sentence of the article text.
	 *
	 * @param array<string,mixed> $article Article.
	 */
	public static function lead( array $article ): string {
		$units = Text::sentence_units( (string) ( $article['text'] ?? '' ), (string) ( $article['language'] ?? Profile::DEFAULT ) );
		return $units[0] ?? '';
	}

	/**
	 * Cached per-article value.
	 *
	 * @param array<string,mixed> $article Article.
	 * @param string              $kind    title, title_lead, places or anchors.
	 * @return array<string,mixed>
	 */
	private function cached( array $article, string $kind ): array {
		$id = (string) $article['id'] . "\0" . md5( (string) $article['title'] . "\0" . (string) ( $article['text'] ?? '' ) );
		if ( ! isset( $this->cache[ $id ][ $kind ] ) ) {
			$title = (string) $article['title'];
			$text  = (string) ( $article['text'] ?? '' );
			$lang  = (string) ( $article['language'] ?? Profile::DEFAULT );
			switch ( $kind ) {
				case 'title':
					$value = Stemmer::stems( $title, $lang );
					break;
				case 'anchors':
					$value = Text::anchors( $title . '. ' . self::lead( $article ), $lang );
					break;
				case 'title_lead':
					$value = Stemmer::stems( $title . ' ' . self::lead( $article ), $lang );
					break;
				default:
					$value = self::places( $title . '. ' . $text, $lang );
			}
			$this->cache[ $id ][ $kind ] = $value;
		}
		return $this->cache[ $id ][ $kind ];
	}

	/**
	 * Rule-based headline match: at least three shared word stems with high
	 * overlap, or half of the shorter headline plus clearly shared opening sentences.
	 *
	 * @param array<string,mixed> $first  Article.
	 * @param array<string,mixed> $second Article.
	 */
	public function title_match( array $first, array $second ): bool {
		if ( ! self::same_language( $first, $second ) ) {
			return false;
		}
		$a       = $this->cached( $first, 'title' );
		$b       = $this->cached( $second, 'title' );
		$overlap = count( array_intersect_key( $a, $b ) );
		if ( $overlap < 2 ) {
			return false;
		}
		$containment = $overlap / max( 1, min( count( $a ), count( $b ) ) );
		$jaccard     = $overlap / max( 1, count( $a + $b ) );
		$matched     = $overlap >= 3 && $containment >= .75 && $jaccard >= .5;
		if ( ! $matched && $containment >= .5 ) {
			$la      = $this->cached( $first, 'title_lead' );
			$lb      = $this->cached( $second, 'title_lead' );
			$shared  = count( array_intersect_key( $la, $lb ) );
			$matched = $shared >= 5 && $shared / max( 1, min( count( $la ), count( $lb ) ) ) >= .4;
		}
		return $matched;
	}

	/**
	 * Pairs the rules keep apart although the headlines share two or more stems
	 * (or, in different languages, names and numbers) and were first reported
	 * within PAIR_MAX_HOURS_APART hours of each other.
	 *
	 * @param array<string,mixed> $first  Article.
	 * @param array<string,mixed> $second Article.
	 */
	public function borderline( array $first, array $second ): bool {
		if ( abs( self::age( $first ) - self::age( $second ) ) > self::PAIR_MAX_HOURS_APART * HOUR_IN_SECONDS ) {
			return false;
		}
		if ( ! self::same_language( $first, $second ) ) {
			return $this->cross_candidate( $first, $second );
		}
		return count( array_intersect_key( $this->cached( $first, 'title' ), $this->cached( $second, 'title' ) ) ) >= 2
			&& ! $this->title_match( $first, $second );
	}

	/**
	 * Reports in different languages that name the same things: two shared
	 * names, or one shared name and one shared number (not a year). Only a
	 * candidate; the model decides.
	 *
	 * @param array<string,mixed> $first  Article.
	 * @param array<string,mixed> $second Article.
	 */
	public function cross_candidate( array $first, array $second ): bool {
		if ( ! $this->cross_language || self::same_language( $first, $second ) ) {
			return false;
		}
		$a      = $this->cached( $first, 'anchors' );
		$b      = $this->cached( $second, 'anchors' );
		$names  = count( array_intersect_key( $a['names'], $b['names'] ) );
		$number = count( array_intersect_key( $a['numbers'], $b['numbers'] ) );
		return $names >= 2 || ( $names >= 1 && $number >= 1 );
	}

	/**
	 * Distinct places keep stories apart.
	 *
	 * @param array<string,mixed> $first  Article.
	 * @param array<string,mixed> $second Article.
	 */
	public function places_compatible( array $first, array $second ): bool {
		if ( ! self::same_language( $first, $second ) ) {
			return true; // Place names differ between languages (Wien, Vienna); the model decides.
		}
		$pa = $this->cached( $first, 'places' );
		$pb = $this->cached( $second, 'places' );
		return self::places_fit( $pa, $pb );
	}

	/**
	 * Whether two sets of places (canonical keys) can belong to one story:
	 * one side names none, they share one, or one side names only the country
	 * of a city the other side names.
	 *
	 * @param array<string,true> $first  Places.
	 * @param array<string,true> $second Places.
	 */
	public static function places_fit( array $first, array $second ): bool {
		return ! $first || ! $second || array_intersect_key( $first, $second )
			|| self::country_covers( $first, $second ) || self::country_covers( $second, $first );
	}

	/**
	 * Whether $broad names a country, and none of its cities, while $narrow names one of them.
	 *
	 * @param array<string,true> $broad  Places.
	 * @param array<string,true> $narrow Places.
	 */
	private static function country_covers( array $broad, array $narrow ): bool {
		foreach ( self::CITIES_BY_COUNTRY as $country => $cities ) {
			$cities = array_flip( $cities );
			if ( isset( $broad[ $country ] ) && ! array_intersect_key( $broad, $cities ) && array_intersect_key( $narrow, $cities ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Places of one article (title and text).
	 *
	 * @param array<string,mixed> $article Article.
	 * @return array<string,true>
	 */
	public function article_places( array $article ): array {
		return $this->cached( $article, 'places' );
	}

	/**
	 * Conservative event match across publishers: rules first; for borderline
	 * pairs a stored "yes" of the model counts. Distinct places always win.
	 *
	 * @param array<string,mixed> $first  Article.
	 * @param array<string,mixed> $second Article.
	 */
	public function same_event( array $first, array $second ): bool {
		if ( ! ( $this->title_match( $first, $second )
			|| ( true === ( $this->decisions[ self::pair_key( $first, $second ) ] ?? null ) && $this->borderline( $first, $second ) ) ) ) {
			return false;
		}
		return $this->places_compatible( $first, $second );
	}

	/**
	 * Greedy grouping, newest first: an article joins the first group whose
	 * every member is the same event.
	 *
	 * @param array<int,array<string,mixed>> $articles Articles.
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	public function grouping( array $articles ): array {
		usort(
			$articles,
			static fn( array $a, array $b ): int => ( self::age( $b ) <=> self::age( $a ) ) ?: strcmp( (string) $a['id'], (string) $b['id'] )
		);
		$groups = array();
		$index  = array(); // Stem of a group's first headline => group numbers.
		$joined = $this->decided_partners();
		$firsts = array(); // Article id => number of the group it started.
		foreach ( $articles as $article ) {
			$stems  = array_keys( $this->cached( $article, 'title' ) );
			$placed = false;
			foreach ( $this->open_groups( (string) $article['id'], $stems, $index, $joined, $firsts ) as $number ) {
				$all = true;
				foreach ( $groups[ $number ] as $other ) {
					if ( ! $this->same_event( $article, $other ) ) {
						$all = false;
						break;
					}
				}
				if ( $all ) {
					$groups[ $number ][] = $article;
					$placed              = true;
					break;
				}
			}
			if ( ! $placed ) {
				$number = count( $groups );
				foreach ( $stems as $stem ) {
					$index[ $stem ][] = $number;
				}
				$firsts[ (string) $article['id'] ] = $number;
				$groups[]                          = array( $article );
			}
		}
		return $groups;
	}

	/**
	 * Article ids the model joined, both ways round.
	 *
	 * @return array<string,string[]>
	 */
	private function decided_partners(): array {
		$partners = array();
		foreach ( array_keys( array_filter( $this->decisions ) ) as $key ) {
			$ids = explode( '|', (string) $key );
			if ( 2 === count( $ids ) ) {
				$partners[ $ids[0] ][] = $ids[1];
				$partners[ $ids[1] ][] = $ids[0];
			}
		}
		return $partners;
	}

	/**
	 * The groups an article can join at all, in the order they were opened.
	 * Every member has to be the same event, the first one too, and that needs
	 * two shared headline stems or a "yes" of the model. Looking at all other
	 * groups took longer than servers allow once there were many reports.
	 *
	 * @param string                 $id     Article id.
	 * @param array<int,string>      $stems  Stems of its headline.
	 * @param array<string,int[]>    $index  Stem => group numbers.
	 * @param array<string,string[]> $joined Ids the model joined.
	 * @param array<string,int>      $firsts Article id => group it started.
	 * @return int[]
	 */
	private function open_groups( string $id, array $stems, array $index, array $joined, array $firsts ): array {
		$shared = array();
		foreach ( $stems as $stem ) {
			foreach ( $index[ $stem ] ?? array() as $number ) {
				$shared[ $number ] = ( $shared[ $number ] ?? 0 ) + 1;
			}
		}
		$open = array_keys( array_filter( $shared, static fn( int $count ): bool => $count >= 2 ) );
		foreach ( $joined[ $id ] ?? array() as $partner ) {
			if ( isset( $firsts[ $partner ] ) ) {
				$open[] = $firsts[ $partner ];
			}
		}
		$open = array_unique( $open );
		sort( $open );
		return $open;
	}

	/**
	 * For every report, the later reports it can match at all: two shared
	 * headline stems (title_match() and borderline() in one language) or, in
	 * different languages, a shared name (cross_candidate()). Trying every pair
	 * of reports took longer than servers allow once there were many of them.
	 *
	 * @param array<int,array<string,mixed>> $reports Reports, numbered from 0.
	 * @return array<int,int[]> Number => higher numbers, ascending.
	 */
	public function possible_pairs( array $reports ): array {
		$stems = array();
		$names = array();
		$pairs = array();
		foreach ( $reports as $number => $report ) {
			$shared = array();
			foreach ( array_keys( $this->cached( $report, 'title' ) ) as $stem ) {
				foreach ( $stems[ $stem ] ?? array() as $other ) {
					$shared[ $other ] = ( $shared[ $other ] ?? 0 ) + 1;
				}
				$stems[ $stem ][] = $number;
			}
			foreach ( $shared as $other => $count ) {
				if ( $count >= 2 ) {
					$pairs[ $other ][ $number ] = true;
				}
			}
			if ( ! $this->cross_language ) {
				continue;
			}
			foreach ( array_keys( $this->cached( $report, 'anchors' )['names'] ) as $name ) {
				foreach ( $names[ $name ] ?? array() as $other ) {
					if ( ! isset( $pairs[ $other ][ $number ] ) && ! self::same_language( $reports[ $other ], $report ) ) {
						$pairs[ $other ][ $number ] = true;
					}
				}
				$names[ $name ][] = $number;
			}
		}
		return array_map(
			static function ( array $later ): array {
				ksort( $later );
				return array_keys( $later );
			},
			$pairs
		);
	}
}
