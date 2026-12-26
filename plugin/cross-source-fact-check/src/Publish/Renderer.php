<?php
/**
 * Post content for an event, laid out as a check report: lead (long headline), the
 * Ampel summary of the claim statuses, result overview, evidence matrix (claim by
 * source), quotes per claim to expand, coverage by verifiable source attributes
 * and the disclaimer.
 *
 * @package Factchecker
 */

namespace Factchecker\Publish;

use Factchecker\Check\Anchor;
use Factchecker\Check\ClaimStatus;
use Factchecker\Check\Length;
use Factchecker\Check\Rating;
use Factchecker\Fetch\Tier;

/**
 * Builds post HTML (block markup) from prepared event data.
 */
final class Renderer {

	/**
	 * Most sources shown as their own matrix column; the rest are summed up.
	 */
	public const MATRIX_COLUMNS = 6;

	/**
	 * Renders the post body.
	 *
	 * Data keys: summary, rating, status (new, checked, held), claims (text,
	 * rating, status, flags, evidence: publisher, stance, quote, url, source),
	 * coverage (media, secured, owners, countries, independent), check (date,
	 * sources, model, rules), conflicts (strings), articles (publisher, title,
	 * url, time), sources (key, publisher, owner, financing, genre, country,
	 * secured, tier, time, title, url, count), previous (url, title). Without
	 * sources they are taken from the articles.
	 *
	 * @param array<string,mixed> $data Event data.
	 */
	public static function render( array $data ): string {
		$out = array();
		if ( ! empty( $data['previous'] ) ) {
			$out[] = self::paragraph( '<em>' . esc_html__( 'Continued from:', 'cross-source-fact-check' ) . ' <a href="' . esc_url( $data['previous']['url'] ) . '">' . esc_html( $data['previous']['title'] ) . '</a></em>' );
		}
		$notice = Tier::basis_notice( (string) ( $data['basis'] ?? Tier::FULL ) );
		if ( '' !== $notice ) {
			$out[] = self::paragraph( '<strong>' . esc_html( $notice ) . '.</strong> ' . esc_html__( 'The sources of this event were only available as teasers or metadata, so the check is limited and these outlets do not count as independent confirmation.', 'cross-source-fact-check' ), 'fc-basis-note' );
		}
		if ( '' !== (string) ( $data['headline_long'] ?? '' ) ) {
			// The long headline is the lead; the summary is not repeated as a second, nearly identical paragraph.
			$out[] = self::paragraph( esc_html( $data['headline_long'] ), 'fc-lead' );
		} elseif ( '' !== (string) ( $data['summary'] ?? '' ) ) {
			$out[] = self::paragraph( esc_html( $data['summary'] ) );
		}
		$sources = self::sources( $data );
		$out     = array_merge( $out, self::body( (string) ( $data['body'] ?? '' ), $sources ) );
		$claims  = self::claims_with_status( (array) ( $data['claims'] ?? array() ), $data );
		$html    = self::summary( $data, $claims );
		$html   .= self::overview( $data, $claims );
		$html   .= self::conflicts( (array) ( $data['conflicts'] ?? array() ) );
		$html   .= self::tier_note( $sources );
		if ( $claims ) {
			$html .= self::matrix( $claims, $sources );
			$html .= self::evidence( $claims );
		}
		$html .= self::coverage( (array) ( $data['coverage'] ?? array() ), $sources );
		$html .= self::check_state( $data, $sources );
		$html .= self::disclaimer();
		$out[] = "<!-- wp:html -->\n<div class=\"fc-report\">" . $html . "</div>\n<!-- /wp:html -->";
		return implode( "\n\n", $out ) . "\n";
	}

	/**
	 * Blocks of the full text: paragraphs and subheadings ("## "). A reference
	 * [Qn] to one of the sources becomes a link to that source's row in the
	 * "Who reports" table, see sources_table().
	 *
	 * @param string                         $body    Full text.
	 * @param array<int,array<string,mixed>> $sources Sources in the order of their [Qn] numbers.
	 * @return string[]
	 */
	public static function body( string $body, array $sources = array() ): array {
		$blocks = array();
		foreach ( preg_split( '/\n{2,}/', Length::separate_headings( $body ) ) ?: array() as $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				continue;
			}
			if ( str_starts_with( $part, '## ' ) && ! str_contains( $part, "\n" ) ) {
				$blocks[] = self::heading( self::references( esc_html( trim( substr( $part, 3 ) ) ), $sources ) );
				continue;
			}
			$blocks[] = self::paragraph( self::references( nl2br( esc_html( $part ) ), $sources ) );
		}
		return $blocks;
	}

	/**
	 * Turns escaped "[Qn]" references into in-page links to the source row with
	 * the id "fc-q-n". Links work without JavaScript, the text stays "[Qn]" and
	 * the accessible name starts with it. Unknown numbers stay plain text.
	 *
	 * @param string                         $html    Escaped HTML.
	 * @param array<int,array<string,mixed>> $sources Sources in the order of their numbers.
	 */
	private static function references( string $html, array $sources ): string {
		if ( ! $sources ) {
			return $html;
		}
		return (string) preg_replace_callback(
			'/\[Q(\d+)\]/u',
			static function ( array $m ) use ( $sources ): string {
				$n = (int) $m[1];
				if ( $n < 1 || $n > count( $sources ) ) {
					return $m[0];
				}
				/* translators: 1: source number, 2: outlet */
				$label = sprintf( __( '[Q%1$d] %2$s', 'cross-source-fact-check' ), $n, (string) ( $sources[ $n - 1 ]['publisher'] ?? '' ) );
				return '<a class="fc-ref" href="#fc-q-' . $n . '" aria-label="' . esc_attr( $label ) . '">[Q' . $n . ']</a>';
			},
			$html
		);
	}

	/**
	 * A third-level heading block.
	 *
	 * @param string $html Escaped heading text.
	 */
	public static function heading( string $html ): string {
		return "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">" . $html . "</h3>\n<!-- /wp:heading -->";
	}

	/**
	 * Turns "## Heading" lines that ended up inside a paragraph block into
	 * heading blocks, for posts written before the text was split correctly.
	 *
	 * @param string $content Post content.
	 */
	public static function repair_headings( string $content ): string {
		return (string) preg_replace_callback(
			'~<!-- wp:paragraph -->\s*<p>(.*?)</p>\s*<!-- /wp:paragraph -->~su',
			static function ( array $m ): string {
				if ( ! preg_match( '~(?:^|<br\s*/?>\s*)## ~u', $m[1] ) ) {
					return $m[0];
				}
				$out = array();
				$buf = array();
				$cut = static function () use ( &$out, &$buf ): void {
					if ( $buf ) {
						$out[] = self::paragraph( implode( '<br>', $buf ) );
						$buf   = array();
					}
				};
				foreach ( preg_split( '~\s*<br\s*/?>\s*~u', trim( $m[1] ) ) ?: array() as $line ) {
					$line = trim( $line );
					if ( str_starts_with( $line, '## ' ) ) {
						$cut();
						$out[] = self::heading( trim( substr( $line, 3 ) ) );
					} elseif ( '' !== $line ) {
						$buf[] = $line;
					}
				}
				$cut();
				return implode( "\n\n", $out );
			},
			$content
		);
	}

	/**
	 * One line about the check state.
	 *
	 * @param array<string,mixed> $data Event data.
	 */
	public static function status_line( array $data ): string {
		$status = (string) ( $data['status'] ?? '' );
		if ( 'held' === $status ) {
			return __( 'Check held: the evidence could not be found verbatim in the sources.', 'cross-source-fact-check' );
		}
		if ( 'checked' !== $status || '' === (string) ( $data['rating'] ?? '' ) ) {
			return ! empty( $data['breaking'] ) ? __( 'Preliminary headline, check in progress.', 'cross-source-fact-check' ) : __( 'Check in progress.', 'cross-source-fact-check' );
		}
		/* translators: %s: rating */
		return sprintf( __( 'Rating: %s', 'cross-source-fact-check' ), Rating::label( (string) $data['rating'] ) );
	}

	/**
	 * Coverage as one line, e.g. "3 outlets · 1 anchor · Text tiers: 2 full text".
	 *
	 * @param array<string,mixed>            $c       Coverage.
	 * @param array<int,array<string,mixed>> $sources Sources, for anchors and text tiers.
	 */
	public static function coverage_line( array $c, array $sources = array() ): string {
		$media = (int) ( $c['media'] ?? count( $sources ) );
		if ( $media < 1 ) {
			return '';
		}
		/* translators: %d: number of media */
		$parts = array( sprintf( _n( '%d outlet', '%d outlets', $media, 'cross-source-fact-check' ), $media ) );
		if ( ! empty( $c['independent'] ) && (int) $c['independent'] < $media ) {
			/* translators: %d: number of independent texts */
			$parts[] = sprintf( __( '%d independent texts', 'cross-source-fact-check' ), (int) $c['independent'] );
		}
		if ( ! empty( $c['secured'] ) ) {
			/* translators: %d: number of secured sources */
			$parts[] = sprintf( _n( '%d secured source', '%d secured sources', (int) $c['secured'], 'cross-source-fact-check' ), (int) $c['secured'] );
		}
		$counts = self::source_counts( $sources );
		if ( $counts['anchors'] > 0 ) {
			/* translators: %d: number of anchor sources */
			$parts[] = sprintf( _n( '%d anchor', '%d anchors', $counts['anchors'], 'cross-source-fact-check' ), $counts['anchors'] );
		}
		if ( $sources ) {
			$tiers = array();
			foreach ( Tier::labels() as $tier => $label ) {
				if ( ! empty( $counts[ $tier ] ) ) {
					$tiers[] = $counts[ $tier ] . ' ' . $label;
				}
			}
			if ( $tiers ) {
				/* translators: %s: text tier counts */
				$parts[] = sprintf( __( 'Text tiers: %s', 'cross-source-fact-check' ), implode( ', ', $tiers ) );
			}
		}
		if ( ! empty( $c['owners'] ) ) {
			/* translators: %s: owners */
			$parts[] = sprintf( __( 'Owners: %s', 'cross-source-fact-check' ), implode( ', ', $c['owners'] ) );
		}
		if ( ! empty( $c['countries'] ) ) {
			/* translators: %s: countries */
			$parts[] = sprintf( __( 'Countries: %s', 'cross-source-fact-check' ), implode( ', ', $c['countries'] ) );
		}
		if ( count( (array) ( $c['owners'] ?? array() ) ) === 1 && $media > 1 ) {
			$parts[] = __( 'all sources belong to one owner', 'cross-source-fact-check' );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Anchors and text tiers among the sources.
	 *
	 * @param array<int,array<string,mixed>> $sources Sources.
	 * @return array{anchors:int,full:int,teaser:int,meta:int}
	 */
	private static function source_counts( array $sources ): array {
		$counts = array(
			'anchors'    => 0,
			Tier::FULL   => 0,
			Tier::TEASER => 0,
			Tier::META   => 0,
		);
		foreach ( $sources as $source ) {
			if ( self::anchor( $source )['anchor'] ) {
				++$counts['anchors'];
			}
			$tier = (string) ( $source['tier'] ?? Tier::FULL );
			if ( ! isset( $counts[ $tier ] ) ) {
				$tier = Tier::FULL;
			}
			++$counts[ $tier ];
		}
		return $counts;
	}

	/**
	 * Anchor decision of a source; the key "source-<id>" is resolved to its post.
	 *
	 * @param array<string,mixed> $source Source.
	 * @return array{anchor:bool,kind:string,reason:string}
	 */
	private static function anchor( array $source ): array {
		$key = (string) ( $source['key'] ?? '' );
		if ( preg_match( '/^source-(\d+)$/', $key, $match ) ) {
			$source['source_id'] = (int) $match[1];
			// Genre and title here are display texts; the anchor rule reads the source itself, as the check does.
			unset( $source['genre'], $source['title'] );
		}
		return Anchor::classify( $source );
	}

	/**
	 * Check state under the post: date, sources, model and rule version.
	 *
	 * @param array<string,mixed>            $data    Event data.
	 * @param array<int,array<string,mixed>> $sources Sources.
	 */
	private static function check_state( array $data, array $sources ): string {
		$check = (array) ( $data['check'] ?? array() );
		$date  = self::check_date( $check['date'] ?? $data['checked_at'] ?? '' );
		$count = array_key_exists( 'sources', $check ) ? (int) $check['sources'] : count( $sources );
		$model = (string) ( $check['model'] ?? $data['model'] ?? '' );
		$rules = (string) ( $check['rules'] ?? ClaimReview::RULES );
		$items = array(
			/* translators: %s: check date */
			sprintf( __( 'Date: %s', 'cross-source-fact-check' ), '' !== $date ? $date : __( 'not recorded', 'cross-source-fact-check' ) ),
			/* translators: %d: number of sources */
			sprintf( _n( '%d source', '%d sources', $count, 'cross-source-fact-check' ), $count ),
			/* translators: %s: model */
			sprintf( __( 'Model: %s', 'cross-source-fact-check' ), '' !== $model ? $model : __( 'not recorded', 'cross-source-fact-check' ) ),
			/* translators: %s: rule version */
			sprintf( __( 'Rule version: %s', 'cross-source-fact-check' ), $rules ),
		);
		return '<p class="fc-checkstate"><strong>' . esc_html__( 'Check state', 'cross-source-fact-check' ) . ':</strong> ' . esc_html( implode( ' · ', $items ) ) . '</p>';
	}

	/**
	 * ISO date from a timestamp or a date string; empty for an unknown time.
	 *
	 * @param mixed $value Unix time or date string.
	 */
	private static function check_date( $value ): string {
		if ( is_numeric( $value ) ) {
			$time = (int) $value;
			return $time > 0 ? (string) ( function_exists( 'wp_date' ) ? wp_date( 'c', $time ) : gmdate( 'c', $time ) ) : '';
		}
		return (string) $value;
	}

	/**
	 * Always visible notice about what the check is and is not.
	 */
	private static function disclaimer(): string {
		return '<p class="fc-disclaimer">' . esc_html__( 'Automatic review of the source situation. No determination of truth. Automatic consistency and evidence check across the sources listed, not an independent determination of truth.', 'cross-source-fact-check' ) . '</p>';
	}

	/**
	 * Text of a claim flag.
	 *
	 * @param string $flag Flag key.
	 */
	public static function flag( string $flag ): string {
		$labels = array(
			'contradicts_secured'     => __( 'other media contradict the secured source', 'cross-source-fact-check' ),
			'contradicted_by_secured' => __( 'a secured source contradicts', 'cross-source-fact-check' ),
			'teaser_basis'            => __( 'only teasers or metadata, no full text', 'cross-source-fact-check' ),
		);
		return $labels[ $flag ] ?? $flag;
	}

	/**
	 * Symbol shown next to a rating; the label is always written out too.
	 *
	 * @param string $rating Rating key.
	 */
	public static function symbol( string $rating ): string {
		$symbols = array(
			'multiple'      => '✓',
			'official'      => '■',
			'single'        => '◆',
			'contradictory' => '✕',
			'unverifiable'  => '○',
			'held'          => '○',
		);
		return $symbols[ $rating ] ?? '○';
	}

	/**
	 * Rating as a labelled badge.
	 *
	 * @param string $rating Rating key, empty while the check runs.
	 * @param string $text   Text, the rating label by default.
	 */
	public static function badge( string $rating, string $text = '' ): string {
		$key  = '' !== $rating ? $rating : 'pending';
		$text = '' !== $text ? $text : ( '' !== $rating ? Rating::label( $rating ) : __( 'Check in progress', 'cross-source-fact-check' ) );
		return '<span class="fc-badge fc-r-' . esc_attr( sanitize_html_class( $key ) ) . '"><span aria-hidden="true">' . esc_html( self::symbol( $rating ) ) . '</span> ' . esc_html( $text ) . '</span>';
	}

	/**
	 * Ampel: symbol and colour per status. The label is always written out, so the
	 * colour is never the only carrier.
	 */
	public const AMPEL = array(
		ClaimStatus::COVERED      => array( '✓', '--fc-official', '--fc-official-bg' ),
		ClaimStatus::PARTIAL      => array( '◐', '--fc-single', '--fc-single-bg' ),
		ClaimStatus::CONTRADICTED => array( '✕', '--fc-contradictory', '--fc-contradictory-bg' ),
		ClaimStatus::CONFLICTING  => array( '✕', '--fc-contradictory', '--fc-contradictory-bg' ),
		ClaimStatus::UNVERIFIABLE => array( '?', '--fc-neutral', '--fc-neutral-bg' ),
		ClaimStatus::PENDING      => array( '?', '--fc-neutral', '--fc-neutral-bg' ),
	);

	/**
	 * Status as an Ampel badge: symbol, label and colour.
	 *
	 * @param string $status Status key, empty while the check runs.
	 * @param string $text   Text, the status label by default.
	 */
	public static function status_badge( string $status, string $text = '' ): string {
		$key   = '' === $status ? ClaimStatus::PENDING : ( in_array( $status, ClaimStatus::KEYS, true ) ? $status : ClaimStatus::UNVERIFIABLE );
		$ampel = self::AMPEL[ $key ];
		$text  = '' !== $text ? $text : ClaimStatus::label( $key );
		return '<span class="fc-badge fc-status" style="color:var(' . $ampel[1] . ');background:var(' . $ampel[2] . ')"><span aria-hidden="true">' . esc_html( $ampel[0] ) . '</span> ' . esc_html( $text ) . '</span>';
	}

	/**
	 * Summary above the report block: one count per Ampel status, including the
	 * statuses that do not occur, plus pending when the check waits for the daily
	 * limit, and the date of the check.
	 *
	 * @param array<string,mixed>            $data   Event data.
	 * @param array<int,array<string,mixed>> $claims Claims with status.
	 */
	public static function summary( array $data, array $claims ): string {
		if ( ! $claims ) {
			return '';
		}
		$counts = array_fill_keys( ClaimStatus::KEYS, 0 );
		foreach ( $claims as $claim ) {
			$status = (string) ( $claim['status'] ?? '' );
			++$counts[ in_array( $status, ClaimStatus::KEYS, true ) ? $status : ClaimStatus::UNVERIFIABLE ];
		}
		$groups = array(
			ClaimStatus::COVERED      => $counts[ ClaimStatus::COVERED ],
			ClaimStatus::PARTIAL      => $counts[ ClaimStatus::PARTIAL ],
			ClaimStatus::CONTRADICTED => $counts[ ClaimStatus::CONTRADICTED ] + $counts[ ClaimStatus::CONFLICTING ],
			ClaimStatus::UNVERIFIABLE => $counts[ ClaimStatus::UNVERIFIABLE ],
		);
		if ( 0 < $counts[ ClaimStatus::PENDING ] ) {
			$groups[ ClaimStatus::PENDING ] = $counts[ ClaimStatus::PENDING ];
		}
		$parts = array();
		foreach ( $groups as $status => $count ) {
			$parts[] = self::status_badge( $status, $count . ' ' . ClaimStatus::label( $status ) );
		}
		/* translators: %d: number of claims */
		$head = sprintf( _n( '%d claim', '%d claims', count( $claims ), 'cross-source-fact-check' ), count( $claims ) );
		$html = '<p class="fc-summary"><strong>' . esc_html( $head . ':' ) . '</strong> ' . implode( ' · ', $parts );
		$date = self::summary_date( $data );
		if ( '' !== $date ) {
			/* translators: %s: date of the check */
			$html .= ' <span class="fc-muted">' . esc_html( sprintf( __( 'As of: %s', 'cross-source-fact-check' ), $date ) ) . '</span>';
		}
		return $html . '</p>';
	}

	/**
	 * Date of the check for the summary, empty when none is recorded.
	 *
	 * @param array<string,mixed> $data Event data.
	 */
	private static function summary_date( array $data ): string {
		$check = (array) ( $data['check'] ?? array() );
		$value = $check['date'] ?? $data['checked_at'] ?? '';
		$time  = is_numeric( $value ) ? (int) $value : (int) strtotime( (string) $value );
		if ( $time < 1 ) {
			return is_numeric( $value ) ? '' : (string) $value;
		}
		return (string) ( function_exists( 'wp_date' ) ? wp_date( 'j.n.Y', $time ) : gmdate( 'j.n.Y', $time ) );
	}

	/**
	 * Claims with their status: a status stored with the review wins, otherwise
	 * the fixed rules decide from the evidence.
	 *
	 * @param array<int,array<string,mixed>> $claims Claims.
	 * @param array<string,mixed>            $data   Event data.
	 * @return array<int,array<string,mixed>>
	 */
	private static function claims_with_status( array $claims, array $data ): array {
		$context = self::status_context( $data );
		$pending = self::pending( $data );
		foreach ( $claims as $i => $claim ) {
			$stored = (string) ( $claim['status'] ?? '' );
			if ( in_array( $stored, ClaimStatus::KEYS, true ) ) {
				$claims[ $i ]['status'] = $stored;
				continue;
			}
			$claims[ $i ]['status'] = self::status_from_rules( (array) $claim, $context, $pending );
		}
		return $claims;
	}

	/**
	 * Status of one claim from the fixed rules of ClaimStatus.
	 *
	 * @param array<string,mixed> $claim   Claim with evidence.
	 * @param array<mixed>        $context Clusters, anchors and teaser sources.
	 * @param bool                $pending Whether the daily limit blocks the check.
	 */
	private static function status_from_rules( array $claim, array $context, bool $pending ): string {
		$evidence = array();
		foreach ( (array) ( $claim['evidence'] ?? array() ) as $e ) {
			$evidence[] = array(
				'source_id' => (string) ( $e['source'] ?? $e['source_id'] ?? '' ),
				'stance'    => (string) ( $e['stance'] ?? '' ),
				'quote'     => (string) ( $e['quote'] ?? '' ),
			);
		}
		$status = ClaimStatus::status(
			array(
				'kind'     => (string) ( $claim['kind'] ?? 'tatsache' ),
				'evidence' => $evidence,
			),
			$context[0],
			$context[1],
			$context[2],
			$pending
		);
		return (string) $status['status'];
	}

	/**
	 * Independence clusters, anchors and teaser sources by source key, as the
	 * stored review uses them.
	 *
	 * @param array<string,mixed> $data Event data.
	 * @return array{0:array<string,string>,1:array<string,bool>,2:array<string,bool>}
	 */
	private static function status_context( array $data ): array {
		$clusters   = array();
		$anchors    = array();
		$weak       = array();
		$publishers = array();
		foreach ( self::sources( $data ) as $source ) {
			$key = (string) ( $source['key'] ?? '' );
			if ( '' === $key ) {
				continue;
			}
			$weak[ $key ]       = Tier::FULL !== (string) ( $source['tier'] ?? Tier::FULL );
			$anchors[ $key ]    = self::anchor( $source )['anchor'];
			$clusters[ $key ]   = $key;
			$publishers[ $key ] = (string) ( $source['publisher'] ?? '' );
		}
		foreach ( (array) ( $data['shared'] ?? array() ) as $group ) {
			$names = array_map( 'strval', (array) ( $group['publishers'] ?? array() ) );
			$keys  = array_keys( array_intersect( $publishers, $names ) );
			if ( count( $keys ) < 2 ) {
				continue;
			}
			foreach ( $keys as $key ) {
				$clusters[ $key ] = (string) $keys[0];
			}
		}
		return array( $clusters, $anchors, $weak );
	}

	/**
	 * Whether the check waits for the daily limit, so no claim is decided.
	 *
	 * @param array<string,mixed> $data Event data.
	 */
	private static function pending( array $data ): bool {
		$check = (array) ( $data['check'] ?? array() );
		return ! empty( $data['pending'] ) || ! empty( $data['limit_reached'] ) || ! empty( $check['pending'] ) || ClaimStatus::PENDING === (string) ( $data['status'] ?? '' );
	}

	/**
	 * Sources of the event, from the data or derived from the articles.
	 *
	 * @param array<string,mixed> $data Event data.
	 * @return array<int,array<string,mixed>>
	 */
	public static function sources( array $data ): array {
		if ( ! empty( $data['sources'] ) ) {
			return array_values( (array) $data['sources'] );
		}
		$sources = array();
		foreach ( (array) ( $data['articles'] ?? array() ) as $a ) {
			$key = (string) $a['publisher'];
			if ( ! isset( $sources[ $key ] ) ) {
				$sources[ $key ] = array(
					'key'       => $key,
					'publisher' => $key,
					'title'     => (string) $a['title'],
					'url'       => (string) $a['url'],
					'time'      => (string) ( $a['time'] ?? '' ),
					'count'     => 0,
				);
			}
			++$sources[ $key ]['count'];
		}
		return array_values( $sources );
	}

	/**
	 * Stance of a source towards a claim: supports, contradicts or none.
	 *
	 * @param array<string,mixed> $claim  Claim.
	 * @param array<string,mixed> $source Source.
	 */
	public static function stance( array $claim, array $source ): string {
		$stance = 'none';
		foreach ( (array) ( $claim['evidence'] ?? array() ) as $e ) {
			$key = (string) ( $e['source'] ?? $e['publisher'] );
			if ( $key !== (string) $source['key'] ) {
				continue;
			}
			if ( 'widerspricht' === $e['stance'] ) {
				return 'contradicts';
			}
			if ( 'stuetzt' === $e['stance'] ) {
				$stance = 'supports';
			} elseif ( 'teilweise' === $e['stance'] && 'none' === $stance ) {
				$stance = 'partial';
			}
		}
		return $stance;
	}

	/**
	 * Sources that get a matrix column: secured ones first, then those
	 * with the most evidence, in their original order otherwise.
	 *
	 * @param array<int,array<string,mixed>> $claims  Claims.
	 * @param array<int,array<string,mixed>> $sources Sources.
	 * @return array{0:array<int,array<string,mixed>>,1:array<int,array<string,mixed>>} Shown and remaining sources.
	 */
	public static function columns( array $claims, array $sources ): array {
		$weight = array();
		foreach ( $sources as $i => $source ) {
			$hits = 0;
			foreach ( $claims as $claim ) {
				$hits += 'none' !== self::stance( $claim, $source ) ? 1 : 0;
			}
			$weight[ $i ] = array( empty( $source['secured'] ) ? 1 : 0, -$hits, $i );
		}
		uksort( $weight, static fn( $a, $b ): int => $weight[ $a ] <=> $weight[ $b ] );
		$order = array();
		foreach ( array_keys( $weight ) as $i ) {
			$order[] = $sources[ $i ];
		}
		return array( array_slice( $order, 0, self::MATRIX_COLUMNS ), array_slice( $order, self::MATRIX_COLUMNS ) );
	}

	/**
	 * Result overview: rating, claims by rating, outlets, secured sources and countries.
	 *
	 * @param array<string,mixed>            $data   Event data.
	 * @param array<int,array<string,mixed>> $claims Claims.
	 */
	private static function overview( array $data, array $claims ): string {
		$checked = 'checked' === ( $data['status'] ?? '' ) && '' !== (string) ( $data['rating'] ?? '' );
		$rating  = $checked ? self::badge( (string) $data['rating'] ) : self::badge( 'held' === ( $data['status'] ?? '' ) ? 'held' : '', self::status_line( $data ) );
		$items   = array( array( __( 'Overall rating', 'cross-source-fact-check' ), $rating ) );
		if ( $claims ) {
			$counts = array();
			foreach ( $claims as $claim ) {
				$counts[ (string) $claim['rating'] ] = ( $counts[ (string) $claim['rating'] ] ?? 0 ) + 1;
			}
			$parts = array();
			foreach ( Rating::KEYS as $key ) {
				if ( ! empty( $counts[ $key ] ) ) {
					$parts[] = $counts[ $key ] . ' × ' . Rating::label( $key );
				}
			}
			$items[] = array( __( 'Claims', 'cross-source-fact-check' ), implode( '<br>', array_map( 'esc_html', $parts ) ) );
		}
		$c = (array) ( $data['coverage'] ?? array() );
		if ( ! empty( $c['media'] ) ) {
			$media   = (int) $c['media'];
			$indep   = (int) ( $c['independent'] ?? 0 );
			$items[] = array( __( 'Outlets / independent texts', 'cross-source-fact-check' ), esc_html( $indep ? $media . ' / ' . $indep : (string) $media ) );
			foreach ( (array) ( $data['shared'] ?? array() ) as $group ) {
				$list = implode( ', ', $group['publishers'] );
				if ( '' !== (string) $group['agency'] ) {
					/* translators: 1: news agency, 2: list of outlets */
					$text = sprintf( __( 'Same report (%1$s): %2$s', 'cross-source-fact-check' ), $group['agency'], $list );
				} else {
					/* translators: %s: list of outlets */
					$text = sprintf( __( 'Same report or shared template: %s', 'cross-source-fact-check' ), $list );
				}
				$items[] = array( __( 'Common origin', 'cross-source-fact-check' ), esc_html( $text ) );
			}
			$items[] = array( __( 'Secured sources · countries', 'cross-source-fact-check' ), esc_html( (int) ( $c['secured'] ?? 0 ) . ( ! empty( $c['countries'] ) ? ' · ' . implode( ', ', (array) $c['countries'] ) : '' ) ) );
		}
		$html = '<dl class="fc-overview">';
		foreach ( $items as $item ) {
			$html .= '<div><dt>' . esc_html( $item[0] ) . '</dt><dd>' . $item[1] . '</dd></div>';
		}
		return $html . '</dl>';
	}

	/**
	 * Conflicting accounts between the outlets.
	 *
	 * @param string[] $conflicts Conflict texts.
	 */
	private static function conflicts( array $conflicts ): string {
		if ( ! $conflicts ) {
			return '';
		}
		$html = '<div class="fc-conflicts"><strong>' . esc_html__( 'Reported differently', 'cross-source-fact-check' ) . '</strong><ul>';
		foreach ( $conflicts as $conflict ) {
			$html .= '<li>' . esc_html( $conflict ) . '</li>';
		}
		return $html . '</ul></div>';
	}

	/**
	 * Notice about sources whose text was only available as teaser or metadata.
	 *
	 * @param array<int,array<string,mixed>> $sources Sources with tier.
	 */
	private static function tier_note( array $sources ): string {
		$note = Tier::note( $sources );
		return '' === $note ? '' : '<p class="fc-tier-note"><strong>' . esc_html__( 'Basis of the check:', 'cross-source-fact-check' ) . '</strong> ' . esc_html( $note ) . ' ' . esc_html__( 'These outlets could only be compared on that basis; no paywall was bypassed.', 'cross-source-fact-check' ) . '</p>';
	}

	/**
	 * Evidence matrix: one row per claim, one column per source.
	 *
	 * @param array<int,array<string,mixed>> $claims  Claims.
	 * @param array<int,array<string,mixed>> $sources Sources.
	 */
	private static function matrix( array $claims, array $sources ): string {
		list( $shown, $rest ) = self::columns( $claims, $sources );
		$marks                = array(
			'supports'    => array( '✓', __( 'supports', 'cross-source-fact-check' ) ),
			'partial'     => array( '◐', __( 'partly supports', 'cross-source-fact-check' ) ),
			'contradicts' => array( '✕', __( 'contradicts', 'cross-source-fact-check' ) ),
			'none'        => array( '–', __( 'does not mention it', 'cross-source-fact-check' ) ),
		);
		$html                 = '<h2 class="fc-heading">' . esc_html__( 'Evidence matrix', 'cross-source-fact-check' ) . '</h2>';
		$html                .= '<p class="fc-legend">' . esc_html__( 'Which source supports or contradicts which claim.', 'cross-source-fact-check' ) . ' ';
		$legend               = array();
		foreach ( $marks as $key => $mark ) {
			$legend[] = '<span class="fc-m-' . $key . '" aria-hidden="true">' . $mark[0] . '</span> ' . esc_html( $mark[1] );
		}
		$html .= implode( ' · ', $legend ) . '</p>';
		$html .= '<div class="fc-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Evidence matrix', 'cross-source-fact-check' ) . '"><table class="fc-matrix"><thead><tr><th scope="col">' . esc_html__( 'Claim', 'cross-source-fact-check' ) . '</th>';
		foreach ( $shown as $source ) {
			$html .= '<th scope="col" class="fc-col-source">' . esc_html( $source['publisher'] ) . ( ! empty( $source['secured'] ) ? ' <span class="fc-secured">' . esc_html__( 'secured', 'cross-source-fact-check' ) . '</span>' : '' ) . '</th>';
		}
		if ( $rest ) {
			/* translators: %d: number of further sources */
			$html .= '<th scope="col" class="fc-col-source">' . esc_html( sprintf( _n( '+%d more', '+%d more', count( $rest ), 'cross-source-fact-check' ), count( $rest ) ) ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $claims as $n => $claim ) {
			$text = '<span class="fc-num">' . ( $n + 1 ) . '</span> ' . esc_html( $claim['text'] );
			foreach ( (array) ( $claim['flags'] ?? array() ) as $flag ) {
				$text .= '<br><small class="fc-flag">' . esc_html( self::flag( $flag ) ) . '</small>';
			}
			$status = (string) ( $claim['status'] ?? '' );
			$state  = self::status_badge( $status );
			if ( '' !== (string) ( $claim['rating'] ?? '' ) && Rating::label( (string) $claim['rating'] ) !== ClaimStatus::label( $status ) ) {
				$state .= ' ' . self::badge( (string) $claim['rating'] );
			}
			$html .= '<tr><th scope="row">' . $text . '<br>' . $state . '</th>';
			foreach ( $shown as $source ) {
				$stance = self::stance( $claim, $source );
				$html  .= '<td class="fc-cell fc-m-' . $stance . '"><span aria-hidden="true">' . $marks[ $stance ][0] . '</span><span class="fc-sr">' . esc_html( $marks[ $stance ][1] ) . '</span></td>';
			}
			if ( $rest ) {
				$sum = array(
					'supports'    => 0,
					'partial'     => 0,
					'contradicts' => 0,
					'none'        => 0,
				);
				foreach ( $rest as $source ) {
					++$sum[ self::stance( $claim, $source ) ];
				}
				$parts = array();
				foreach ( $sum as $stance => $count ) {
					if ( $count ) {
						$parts[] = $count . ' <span class="fc-m-' . $stance . '" aria-hidden="true">' . $marks[ $stance ][0] . '</span><span class="fc-sr"> ' . esc_html( $marks[ $stance ][1] ) . '</span>';
					}
				}
				$html .= '<td class="fc-cell fc-rest">' . implode( ' ', $parts ) . '</td>';
			}
			$html .= '</tr>';
		}
		return $html . '</tbody></table></div>';
	}

	/**
	 * Verbatim quotes per claim, collapsed; claims with a contradiction start open.
	 *
	 * @param array<int,array<string,mixed>> $claims Claims.
	 */
	private static function evidence( array $claims ): string {
		$html = '';
		foreach ( $claims as $n => $claim ) {
			$evidence = (array) ( $claim['evidence'] ?? array() );
			if ( ! $evidence ) {
				continue;
			}
			$open  = 'contradictory' === $claim['rating'] ? ' open' : '';
			$items = '';
			foreach ( $evidence as $e ) {
				$kinds  = array(
					'widerspricht' => array( 'contradicts', '✕', __( 'contradicts', 'cross-source-fact-check' ) ),
					'teilweise'    => array( 'partial', '◐', __( 'partly supports', 'cross-source-fact-check' ) ),
				);
				$kind   = $kinds[ $e['stance'] ] ?? array( 'supports', '✓', __( 'supports', 'cross-source-fact-check' ) );
				$items .= '<li><span class="fc-m-' . $kind[0] . '" aria-hidden="true">' . $kind[1] . '</span> <strong>' . esc_html( $e['publisher'] ) . '</strong> <span class="fc-stance">' . esc_html( $kind[2] ) . '</span>: <q>' . esc_html( $e['quote'] ) . '</q>';
				if ( '' !== (string) ( $e['url'] ?? '' ) ) {
					$items .= ' <a href="' . esc_url( $e['url'] ) . '" rel="nofollow noopener">' . esc_html__( 'Article', 'cross-source-fact-check' ) . '</a>';
				}
				$items .= '</li>';
			}
			/* translators: 1: claim number, 2: number of quotes */
			$html .= '<details class="fc-evidence"' . $open . '><summary>' . esc_html( sprintf( __( 'Evidence for claim %1$d (%2$d)', 'cross-source-fact-check' ), $n + 1, count( $evidence ) ) ) . '</summary><ul>' . $items . '</ul></details>';
		}
		return $html;
	}

	/**
	 * Coverage: bars by type and country, then the table of sources.
	 *
	 * @param array<string,mixed>            $c       Coverage.
	 * @param array<int,array<string,mixed>> $sources Sources.
	 */
	private static function coverage( array $c, array $sources ): string {
		if ( ! $sources ) {
			return '';
		}
		$line  = self::coverage_line( $c, $sources );
		$html  = '<h2 class="fc-heading">' . esc_html__( 'Coverage', 'cross-source-fact-check' ) . '</h2>';
		$html .= '<p class="fc-legend">' . esc_html( $line ) . ( '' !== $line ? ' · ' : '' ) . esc_html__( 'Sources are described by verifiable attributes, not by political leaning.', 'cross-source-fact-check' ) . '</p>';
		$bars  = '';
		foreach ( array(
			'genre'   => __( 'Type', 'cross-source-fact-check' ),
			'country' => __( 'Country', 'cross-source-fact-check' ),
		) as $field => $label ) {
			$bars .= self::bar( $label, $sources, $field );
		}
		if ( '' !== $bars ) {
			$html .= '<div class="fc-bars">' . $bars . '</div>';
		}
		$html .= '<div class="fc-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Who reports', 'cross-source-fact-check' ) . '"><table class="fc-sources"><thead><tr>';
		foreach ( array( __( 'Outlet', 'cross-source-fact-check' ), __( 'Owner', 'cross-source-fact-check' ), __( 'Funding', 'cross-source-fact-check' ), __( 'Type', 'cross-source-fact-check' ), __( 'Country', 'cross-source-fact-check' ), __( 'Text', 'cross-source-fact-check' ), __( 'First report', 'cross-source-fact-check' ) ) as $head ) {
			$html .= '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		$html  .= '</tr></thead><tbody>';
		$owners = array();
		foreach ( $sources as $i => $s ) {
			$owner = (string) ( $s['owner'] ?? '' );
			if ( '' !== $owner ) {
				$owners[ $owner ][] = (string) $s['publisher'];
			}
			$name   = esc_html( $s['publisher'] ) . ( ! empty( $s['secured'] ) ? ' <span class="fc-secured">' . esc_html__( 'secured', 'cross-source-fact-check' ) . '</span>' : '' );
			$anchor = self::anchor( $s );
			if ( ! empty( $anchor['anchor'] ) ) {
				$name .= ' <span class="fc-anchor" title="' . esc_attr( $anchor['reason'] ) . '">' . esc_html__( 'anchor', 'cross-source-fact-check' ) . '</span>';
			}
			if ( '' !== (string) ( $s['url'] ?? '' ) ) {
				$name .= '<br><a href="' . esc_url( $s['url'] ) . '" rel="nofollow noopener">' . esc_html( $s['title'] ) . '</a>';
				if ( (int) ( $s['count'] ?? 1 ) > 1 ) {
					/* translators: %d: number of further articles */
					$name .= ' <small>' . esc_html( sprintf( _n( '+%d article', '+%d articles', (int) $s['count'] - 1, 'cross-source-fact-check' ), (int) $s['count'] - 1 ) ) . '</small>';
				}
			}
			$html .= '<tr id="fc-q-' . ( $i + 1 ) . '"><th scope="row">' . $name . '</th>';
			foreach ( array( 'owner', 'financing', 'genre', 'country' ) as $field ) {
				$value = (string) ( $s[ $field ] ?? '' );
				$html .= '<td>' . ( '' !== $value ? esc_html( $value ) : '<span class="fc-muted">–</span>' ) . '</td>';
			}
			$tier  = (string) ( $s['tier'] ?? Tier::FULL );
			$html .= '<td>' . esc_html( Tier::labels()[ $tier ] ?? $tier ) . '</td>';
			$value = (string) ( $s['time'] ?? '' );
			$html .= '<td class="fc-nowrap">' . ( '' !== $value ? esc_html( $value ) : '<span class="fc-muted">–</span>' ) . '</td>';
			$html .= '</tr>';
		}
		$html .= '</tbody></table></div>';
		foreach ( $owners as $owner => $names ) {
			if ( count( $names ) > 1 ) {
				/* translators: 1: outlets, 2: owner */
				$html .= '<p class="fc-legend">' . esc_html( sprintf( __( '%1$s belong to the same owner (%2$s).', 'cross-source-fact-check' ), implode( ', ', $names ), $owner ) ) . '</p>';
			}
		}
		return $html;
	}

	/**
	 * Stacked bar with the share of sources per value of one attribute.
	 * The bar is decoration; the legend below carries the numbers.
	 *
	 * @param string                         $label   Heading.
	 * @param array<int,array<string,mixed>> $sources Sources.
	 * @param string                         $field   Attribute.
	 */
	private static function bar( string $label, array $sources, string $field ): string {
		$counts = array();
		foreach ( $sources as $s ) {
			$value            = (string) ( $s[ $field ] ?? '' );
			$value            = '' !== $value ? $value : __( 'unknown', 'cross-source-fact-check' );
			$counts[ $value ] = ( $counts[ $value ] ?? 0 ) + 1;
		}
		if ( count( $counts ) < 1 || ( 1 === count( $counts ) && isset( $counts[ __( 'unknown', 'cross-source-fact-check' ) ] ) ) ) {
			return '';
		}
		arsort( $counts );
		$segments = '';
		$legend   = array();
		$i        = 0;
		foreach ( $counts as $value => $count ) {
			$seg       = 'fc-seg fc-seg-' . ( min( $i, 3 ) + 1 );
			$segments .= '<span class="' . $seg . '" style="flex-grow:' . (int) $count . '"></span>';
			$legend[]  = '<span class="fc-key"><span class="' . $seg . '" aria-hidden="true"></span>' . esc_html( $value . ' ' . $count ) . '</span>';
			++$i;
		}
		return '<div class="fc-bar-group"><h3>' . esc_html( $label ) . '</h3><div class="fc-bar" aria-hidden="true">' . $segments . '</div><p class="fc-bar-legend">' . implode( ' ', $legend ) . '</p></div>';
	}

	/**
	 * Paragraph block.
	 *
	 * @param string $html      Inner HTML (escaped).
	 * @param string $css_class CSS class.
	 */
	private static function paragraph( string $html, string $css_class = '' ): string {
		$attr = '' === $css_class ? '' : ' {"className":"' . esc_attr( $css_class ) . '"}';
		$cls  = '' === $css_class ? '' : ' class="' . esc_attr( $css_class ) . '"';
		return "<!-- wp:paragraph{$attr} -->\n<p{$cls}>{$html}</p>\n<!-- /wp:paragraph -->";
	}
}
