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
	 * Variants are compared folded; the display keeps the source text.
	 *
	 * @var array<string,string[]>
	 */
	private const PLACE_ALIASES = array(
		'kiew'   => array( 'Kiew', 'Kyjiw', 'Kyiv', 'Kiev', 'Kijów', 'Kijow', 'Kijowa', 'Kijowie', 'Київ', 'Киев' ),
		'danzig' => array( 'Danzig', 'Gdańsk', 'Gdansk' ),
		'prag'   => array( 'Prag', 'Praha' ),
	);

	/**
	 * Folded spelling => canonical key, built once from PLACE_ALIASES.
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
	 * Canonical key of a place name: spellings listed in PLACE_ALIASES map to
	 * one key, everything else stays its folded self.
	 *
	 * @param string $place Place name as captured from the text.
	 */
	public static function canonical_place( string $place ): string {
		if ( null === self::$place_keys ) {
			self::$place_keys = array();
			foreach ( self::PLACE_ALIASES as $canonical => $variants ) {
				self::$place_keys[ $canonical ] = $canonical;
				foreach ( $variants as $variant ) {
					self::$place_keys[ Text::fold( $variant ) ] = $canonical;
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
		return ! ( $pa && $pb && ! array_intersect_key( $pa, $pb ) );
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
		foreach ( $articles as $article ) {
			$placed = false;
			foreach ( $groups as $index => $group ) {
				$all = true;
				foreach ( $group as $other ) {
					if ( ! $this->same_event( $article, $other ) ) {
						$all = false;
						break;
					}
				}
				if ( $all ) {
					$groups[ $index ][] = $article;
					$placed             = true;
					break;
				}
			}
			if ( ! $placed ) {
				$groups[] = array( $article );
			}
		}
		return $groups;
	}
}
