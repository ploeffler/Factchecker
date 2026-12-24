<?php
/**
 * Breaking-news rules, ported from PersonalNewsHost (scripts/short_updates.py).
 * Judges events, not single reports: a marked headline or a breaking feed is
 * enough on its own; severity, a change in a top office or an urgent event in
 * the configured region need a second medium within the window.
 *
 * Pure PHP apart from translations, so it can be unit tested.
 *
 * @package Factchecker
 */

namespace Factchecker\Breaking;

use Factchecker\Grouping\Text;

defined( 'ABSPATH' ) || exit;

/**
 * Detects and selects breaking news.
 */
final class Detector {

	public const MARKED = '/(*UCP)\b(eilmeldung|eil|breaking)\b|\+\+\+/iu';
	// "Tote" only as a capitalised noun so "400 toten Schweinen" does not count as deaths.
	public const DEATHS  = '/(*UCP)\bTote[nr]?\b|\bTodesopfer\b|\bgetötet\b|\bist tot\b|\btot aufgefunden\b|\btot gefunden\b|\btot in\b/u';
	public const SERIOUS = '/(*UCP)\b(explosion\w*|explodiert|anschlag|attentat|terror\w*|erdbeben|tsunami|evakuiert|evakuierung|geiselnahme|absturz|abgestürzt|stürzt ab|amoklauf|schüsse|erschossen|großbrand|einsturz|eingestürzt|killed|dead|earthquake|explosion|attack|shooting)\b/iu';
	public const ANIMALS = '/(*UCP)\b(schwein\w*|rind\w*|kühe|kuh|tier\w*|fisch\w*|vögel|vogel\w*|hühner|hund\w*|katze\w*|tauben?|wölfe?|wolf|bär\w*|hahn|pferd\w*)\b/iu';
	// Looking back (commemoration, anniversary): never breaking news, even when the headline names an attack.
	public const RETROSPECT    = '/(*UCP)\b(gedenk\w*|gedenkminute|erinner\w*|jahrestag\w*|jährt|jähren|trauerfeier\w*|trauergottesdienst\w*|mahnwache\w*|jahre[n]? (nach|danach|später)|vor (\w+ )?(jahren|monaten)|(\w+ )?jahre[n]? (her|zurück)|anniversar\w*|years? (after|ago|since|on)|remember\w*|commemorat\w*|memorial|tribute|anniversaire|commémor\w*|hommage|souvenir|il y a (\w+ )?(ans|années|mois)|ans après|ans plus tard)\b/iu';
	public const TOP_OFFICE    = '/(*UCP)\b(kanzler\w*|präsident\w*|minister\w*|regierung\w*|ceo|chef\w*|papst|bürgermeister\w*|landeshauptm\w*|president|prime minister)\b/iu';
	public const OFFICE_CHANGE = '/(*UCP)\b(rücktritt|tritt zurück|zurückgetreten|entlassen|abgesetzt|gestorben|verstorben|festgenommen|resigns|resigned|fired|dies|died)\b/iu';
	public const URGENT        = '/(*UCP)\b(droht|drohung|warnt|warnung|alarm|notstand|neuwahl\w*|regierungskrise|koalitionsbruch|misstrauen\w*|ausweis\w*|vergeltung|unwetter\w*|hochwasser|überflutung\w*|lawine\w*|stromausfall|blackout|streik\w*|großeinsatz|vermisst\w*|festgenommen|razzia)\b/iu';

	/*
	 * Built-in defaults of the editable word lists, one term per line. A
	 * trailing * matches any ending. They mirror the fixed patterns above,
	 * which stay for callers without settings (headline picking, tests).
	 */
	public const DEFAULT_MARKED        = "eilmeldung\neil\nbreaking\n+++";
	public const DEFAULT_DEATHS        = "Tote*\nTodesopfer\ngetötet\nist tot\ntot aufgefunden\ntot gefunden\ntot in";
	public const DEFAULT_SERIOUS       = "explosion*\nexplodiert\nanschlag\nattentat\nterror*\nerdbeben\ntsunami\nevakuiert\nevakuierung\ngeiselnahme\nabsturz\nabgestürzt\nstürzt ab\namoklauf\nschüsse\nerschossen\ngroßbrand\neinsturz\neingestürzt\nkilled\ndead\nearthquake\nexplosion\nattack\nshooting";
	public const DEFAULT_OFFICE_WORDS  = "kanzler*\npräsident*\nminister*\nregierung*\nceo\nchef*\npapst\nbürgermeister*\nlandeshauptm*\npresident\nprime minister";
	public const DEFAULT_PROMINENT     = '';
	public const DEFAULT_OFFICE_CHANGE = "rücktritt\ntritt zurück\nzurückgetreten\nentlassen\nabgesetzt\ngestorben\nverstorben\nfestgenommen\nresigns\nresigned\nfired\ndies\ndied";
	public const DEFAULT_URGENT        = "droht\ndrohung\nwarnt\nwarnung\nalarm\nnotstand\nneuwahl*\nregierungskrise\nkoalitionsbruch\nmisstrauen*\nausweis*\nvergeltung\nunwetter*\nhochwasser\nüberflutung*\nlawine*\nstromausfall\nblackout\nstreik*\ngroßeinsatz\nvermisst*\nfestgenommen\nrazzia";

	/**
	 * Default region terms (Austria). A trailing * matches any ending.
	 */
	public const DEFAULT_REGION = "Österreich*\nAustria*\nWien*\nNÖ\nOÖ\nNiederösterreich*\nOberösterreich*\nSteiermark\nsteirisch*\nKärnten\nKärntner*\nTirol*\nSalzburg*\nVorarlberg*\nBurgenland*\nGraz*\nLinz*\nInnsbruck*\nKlagenfurt*\nVillach*\nSt. Pölten\nBregenz*\nEisenstadt*\nWels\nLeoben\nBundesheer\nNationalrat\nBundesregierung\nBundeskanzler*\nBundespräsident*\nÖBB\nAsfinag\nÖVP\nSPÖ\nFPÖ\nNeos";

	/**
	 * Reasons with labels.
	 *
	 * @return array<string,string>
	 */
	public static function reasons(): array {
		return array(
			'marked'   => __( 'Marked', 'cross-source-fact-check' ),
			'severe'   => __( 'Severity', 'cross-source-fact-check' ),
			'office'   => __( 'Top office', 'cross-source-fact-check' ),
			'regional' => __( 'Regional relevance', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Settings with defaults, clamped like in PersonalNewsHost.
	 *
	 * @param array<string,mixed> $raw Raw values.
	 * @return array<string,mixed>
	 */
	public static function settings( array $raw ): array {
		$s = $raw + array(
			'enabled'             => true,
			'freshness_minutes'   => 60,
			'window_minutes'      => 180,
			'max_age_hours'       => 12,
			'display_hours'       => 6,
			'min_publishers'      => 2,
			'max_per_day'         => 6,
			'interval_minutes'    => 15,
			'region'              => self::DEFAULT_REGION,
			'marked_words'        => self::DEFAULT_MARKED,
			'death_words'         => self::DEFAULT_DEATHS,
			'serious_words'       => self::DEFAULT_SERIOUS,
			'office_words'        => self::DEFAULT_OFFICE_WORDS,
			'prominent_words'     => self::DEFAULT_PROMINENT,
			'office_change_words' => self::DEFAULT_OFFICE_CHANGE,
			'urgent_words'        => self::DEFAULT_URGENT,
			'breaking_sources'    => array(),
		);
		return array(
			'enabled'             => (bool) $s['enabled'],
			'freshness_minutes'   => min( 120, max( 5, (int) $s['freshness_minutes'] ) ),
			'window_minutes'      => min( 720, max( 30, (int) $s['window_minutes'] ) ),
			'max_age_hours'       => min( 72, max( 1, (int) $s['max_age_hours'] ) ),
			'display_hours'       => min( 72, max( 1, (int) $s['display_hours'] ) ),
			'min_publishers'      => min( 5, max( 1, (int) $s['min_publishers'] ) ),
			'max_per_day'         => min( 48, max( 0, (int) $s['max_per_day'] ) ),
			'interval_minutes'    => min( 1440, max( 15, (int) $s['interval_minutes'] ) ),
			'region'              => (string) $s['region'],
			'marked_words'        => (string) $s['marked_words'],
			'death_words'         => (string) $s['death_words'],
			'serious_words'       => (string) $s['serious_words'],
			'office_words'        => (string) $s['office_words'],
			'prominent_words'     => (string) $s['prominent_words'],
			'office_change_words' => (string) $s['office_change_words'],
			'urgent_words'        => (string) $s['urgent_words'],
			'breaking_sources'    => array_map( 'intval', (array) $s['breaking_sources'] ),
		);
	}

	/**
	 * How long the mark "breaking news" and the banner entry last, in seconds.
	 */
	public static function display_seconds(): int {
		$raw = (array) get_option( 'factchecker_breaking', array() );
		return self::settings( $raw )['display_hours'] * HOUR_IN_SECONDS;
	}

	/**
	 * Regular expression for the region terms, or '' when none are set.
	 *
	 * @param string $terms One term per line; a trailing * matches any ending.
	 */
	public static function region_pattern( string $terms ): string {
		$parts = array();
		foreach ( preg_split( '/\R/u', $terms ) as $term ) {
			$term = trim( $term );
			if ( '' === $term || '*' === $term ) {
				continue;
			}
			$wild    = str_ends_with( $term, '*' );
			$quoted  = preg_quote( rtrim( $term, '*' ), '/' );
			$parts[] = $quoted . ( $wild ? '\w*' : '' );
		}
		return $parts ? '/(*UCP)(?<!\w)(' . implode( '|', $parts ) . ')(?!\w)/iu' : '';
	}

	/**
	 * Regular expression for a list of words, or '' when the list is empty.
	 * A trailing * matches any ending.
	 *
	 * @param string $terms One term per line.
	 */
	public static function keyword_pattern( string $terms ): string {
		$parts = array();
		foreach ( preg_split( '/\R/u', $terms ) as $term ) {
			$term = trim( $term );
			if ( '' === $term || '*' === $term ) {
				continue;
			}
			$wild = str_ends_with( $term, '*' );
			$base = rtrim( $term, '*' );
			if ( '' === $base ) {
				continue;
			}
			$quoted  = preg_quote( $base, '/' ) . ( $wild ? '\w*' : '' );
			$start   = preg_match( '/^\w/u', $base ) ? '(?<!\w)' : '';
			$end     = ( $wild || preg_match( '/\w$/u', $base ) ) ? '(?!\w)' : '';
			$parts[] = $start . $quoted . $end;
		}
		return $parts ? '/(*UCP)(?:' . implode( '|', $parts ) . ')/iu' : '';
	}

	/**
	 * Whether a headline reports deaths or a disaster (not about animals).
	 *
	 * @param string              $title    Headline.
	 * @param array<string,mixed> $settings Settings from settings().
	 */
	public static function serious( string $title, array $settings = array() ): bool {
		$settings = $settings + self::settings( array() );
		if ( self::retrospect( $title ) ) {
			return false;
		}
		$deaths  = self::keyword_pattern( (string) $settings['death_words'] );
		$serious = self::keyword_pattern( (string) $settings['serious_words'] );
		$hit     = ( '' !== $deaths && preg_match( $deaths, $title ) ) || ( '' !== $serious && preg_match( $serious, $title ) );
		return $hit && ! preg_match( self::ANIMALS, $title );
	}

	/**
	 * Whether a headline looks back (commemoration, anniversary, "two years ago")
	 * instead of reporting a current event.
	 *
	 * @param string $title Headline.
	 */
	public static function retrospect( string $title ): bool {
		return (bool) preg_match( self::RETROSPECT, $title );
	}

	/**
	 * Time of a report: publication time, but never after it was first seen.
	 *
	 * @param array<string,mixed> $article Article with published_at, first_seen_at.
	 */
	public static function time( array $article ): int {
		$seen      = (int) ( $article['first_seen_at'] ?? 0 );
		$published = (int) ( $article['published_at'] ?? 0 );
		return $published > 0 && ( ! $seen || $published < $seen ) ? $published : $seen;
	}

	/**
	 * Judges one event.
	 *
	 * @param array<int,array<string,mixed>> $articles Articles: title, text, publisher, source_id, published_at, first_seen_at.
	 * @param array<string,mixed>            $settings Settings from settings().
	 * @param int                            $now      Current time.
	 * @return array{0:string,1:int} Reason key ('' if none) and number of media in the window.
	 */
	public static function assess( array $articles, array $settings, int $now ): array {
		$settings = $settings + self::settings( array() );
		if ( ! $articles ) {
			return array( '', 0 );
		}
		$articles = array_values(
			array_filter(
				$articles,
				static fn( array $a ): bool => (int) ( $a['expires_at'] ?? 0 ) === 0 || (int) $a['expires_at'] > $now
			)
		);
		if ( ! $articles ) {
			return array( '', 0 ); // The alert has expired.
		}
		$window     = $settings['window_minutes'] * 60;
		$times      = array_map( array( self::class, 'time' ), $articles );
		$publishers = array();
		$titles     = array();
		foreach ( $articles as $i => $a ) {
			if ( $times[ $i ] > $now - $window && $times[ $i ] <= $now ) {
				$publishers[ (string) $a['publisher'] ] = true;
			}
			$titles[] = (string) $a['title'];
		}
		$count = count( $publishers );
		if ( $now - max( $times ) > $settings['freshness_minutes'] * 60 ) {
			return array( '', $count ); // No fresh report in this event.
		}
		if ( $now - min( $times ) > $settings['max_age_hours'] * 3600 ) {
			return array( '', $count ); // The event began too long ago: a running story, not breaking news.
		}
		$marked = self::keyword_pattern( $settings['marked_words'] );
		foreach ( $articles as $a ) {
			if ( ! empty( $a['alert_breaking'] ) ) {
				return array( 'marked', $count ); // A CAP alert at Severe or Extreme, per the source setting.
			}
			if ( ( '' !== $marked && preg_match( $marked, (string) $a['title'] ) ) || in_array( (int) ( $a['source_id'] ?? 0 ), $settings['breaking_sources'], true ) ) {
				return array( 'marked', $count );
			}
		}
		if ( $now - min( $times ) > $window || $count < $settings['min_publishers'] ) {
			return array( '', $count ); // Old story, or not yet confirmed by a second medium.
		}
		foreach ( $titles as $t ) {
			if ( self::serious( $t, $settings ) ) {
				return array( 'severe', $count );
			}
		}
		$roles  = trim( $settings['office_words'] . "\n" . $settings['prominent_words'] );
		$office = self::keyword_pattern( $roles );
		$change = self::keyword_pattern( $settings['office_change_words'] );
		if ( '' !== $office && '' !== $change ) {
			foreach ( $titles as $t ) {
				if ( ! self::retrospect( $t ) && preg_match( $office, $t ) && preg_match( $change, $t ) ) {
					return array( 'office', $count );
				}
			}
		}
		$region = self::region_pattern( $settings['region'] );
		if ( '' !== $region ) {
			$urgent  = self::keyword_pattern( $settings['urgent_words'] );
			$context = '';
			foreach ( $articles as $a ) {
				$first    = Text::sentence_units( (string) ( $a['text'] ?? '' ), (string) ( $a['language'] ?? 'de' ) );
				$context .= ' ' . $a['title'] . ' ' . ( $first[0] ?? '' );
			}
			if ( '' !== $urgent && preg_match( $region, $context ) ) {
				foreach ( $titles as $t ) {
					if ( ! self::retrospect( $t ) && preg_match( $urgent, $t ) ) {
						return array( 'regional', $count );
					}
				}
			}
		}
		return array( '', $count );
	}

	/**
	 * Picks at most one new breaking event, with the brakes: at most
	 * max_per_day per local day, interval_minutes between two, no headline
	 * similar to one of the last 24 hours. Marked events win, then the event
	 * with more media, then the newest.
	 *
	 * @param array<int,array{id:int,headline:string,reason:string,count:int,newest:int}> $candidates Candidates.
	 * @param array<int,array{headline:string,at:int}>                                     $recent     Breaking events of the last 24 hours.
	 * @param int                                                                          $today      Breaking events already today (local day).
	 * @param array<string,mixed>                                                          $settings   Settings.
	 * @param int                                                                          $now        Current time.
	 * @return array<string,mixed>|null The chosen candidate.
	 */
	public static function select( array $candidates, array $recent, int $today, array $settings, int $now ): ?array {
		$last = 0;
		foreach ( $recent as $r ) {
			$last = max( $last, (int) $r['at'] );
		}
		if ( $today >= $settings['max_per_day'] || $now - $last < $settings['interval_minutes'] * 60 ) {
			return null;
		}
		$best = null;
		foreach ( $candidates as $c ) {
			foreach ( $recent as $r ) {
				if ( self::similarity( $c['headline'], $r['headline'] ) > .72 ) {
					continue 2;
				}
			}
			$key = array( 'marked' === $c['reason'] ? 1 : 0, (int) $c['count'], (int) $c['newest'] );
			if ( null === $best || $key > $best[0] ) {
				$best = array( $key, $c );
			}
		}
		return $best ? $best[1] : null;
	}

	/**
	 * Similarity of two headlines between 0 and 1 (case-insensitive).
	 *
	 * @param string $a Headline.
	 * @param string $b Headline.
	 */
	public static function similarity( string $a, string $b ): float {
		$a = mb_strtolower( $a );
		$b = mb_strtolower( $b );
		if ( '' === $a && '' === $b ) {
			return 1.0;
		}
		similar_text( $a, $b, $percent );
		return $percent / 100;
	}
}
