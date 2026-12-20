<?php
/**
 * Article text from the linked page, ported from PersonalNewsHost
 * (scripts/article_enrichment.py, GPL-3.0). Only public pages of the same
 * site; consent, login and paywall pages are recognized and skipped.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch;

use DOMDocument;
use DOMElement;
use DOMNode;
use Factchecker\Grouping\Text;

// phpcs:disable WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helpers, also used without WordPress (unit tests).
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property names.
/**
 * Extracts the article body from HTML.
 */
final class FullText {

	public const MAX_BYTES = 2000000;
	public const MIN_CHARS = 160;

	private const BODY_CLASSES = array( 'article-text', 'article-body', 'article__body', 'article-content', 'story-body', 'story-content', 'entry-content', 'story-story' );

	private const PAYWALL_MARKERS = '/nur für abonnent|jetzt abonnieren|weiterlesen mit|zum weiterlesen|plus-artikel|premium-inhalt|bezahlschranke|subscribe to (?:continue|read)|subscribers only|for subscribers/iu';
	private const CONSENT_MARKERS = '/cookies? (?:zustimm|akzeptier)|einwilligung|datenschutzeinstellungen|accept (?:all )?cookies|we value your privacy|privacy settings|consent/iu';
	private const LOGIN_MARKERS   = '/bitte (?:melden sie sich )?an|anmelden,? um|sign in to (?:continue|read)|log ?in to (?:continue|read)|kostenlos registrieren/iu';

	/**
	 * Collected page parts.
	 *
	 * @var array{body:string[],article:string[],main:string[],title:string,h1:string,meta:array<string,string>,canonical:string,json_ld:array<int,mixed>}
	 */
	private array $doc;

	/**
	 * Whether a text is substantial enough to replace the feed text.
	 *
	 * @param string $title Headline.
	 * @param string $text  Text.
	 */
	public static function usable( string $title, string $text ): bool {
		return mb_strlen( $text ) >= self::MIN_CHARS && array() !== Text::evidence_units( $title, $text );
	}

	/**
	 * Whether a page headline belongs to the feed headline.
	 *
	 * @param string $expected Feed headline.
	 * @param string $actual   Page headline.
	 */
	public static function title_matches( string $expected, string $actual ): bool {
		preg_match_all( '/[\p{L}\p{N}\p{M}]+/u', Text::fold( $expected ), $a );
		preg_match_all( '/[\p{L}\p{N}\p{M}]+/u', Text::fold( $actual ), $b );
		$a = $a[0];
		$b = $b[0];
		if ( ! $a || ! $b ) {
			return false;
		}
		if ( str_contains( implode( ' ', $b ), implode( ' ', $a ) ) ) {
			return true;
		}
		$set_a = array_unique( $a );
		if ( count( array_intersect( $set_a, array_unique( $b ) ) ) / max( 1, count( $set_a ) ) < .8 ) {
			return false;
		}
		similar_text( implode( ' ', $a ), implode( ' ', $b ), $percent );
		return $percent >= 65;
	}

	/**
	 * Reason a page gave no text, from locked-content metadata and typical
	 * wording: paywall, consent_or_login, or null when nothing points to a barrier.
	 *
	 * @param array<string,string> $meta Page meta tags.
	 * @param string               $html Page.
	 */
	public static function barrier( array $meta, string $html ): ?string {
		$tier = strtolower( ( $meta['article:content_tier'] ?? '' ) . ' ' . ( $meta['content_tier'] ?? '' ) );
		if ( preg_match( '/locked|premium|metered|paid/', $tier ) ) {
			return 'paywall';
		}
		$text = (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) preg_replace( '#<(script|style)\b.*?</\1>#is', ' ', substr( $html, 0, 400000 ) ) ) );
		if ( preg_match( self::PAYWALL_MARKERS, $text ) ) {
			return 'paywall';
		}
		if ( preg_match( self::LOGIN_MARKERS, $text ) || preg_match( self::CONSENT_MARKERS, $text ) ) {
			return 'consent_or_login';
		}
		return null;
	}

	/**
	 * Readable reasons for the fetch statuses.
	 *
	 * @return array<string,string>
	 */
	public static function status_labels(): array {
		return array(
			'success'            => __( 'text loaded', 'cross-source-fact-check' ),
			'paywall'            => __( 'paywall', 'cross-source-fact-check' ),
			'consent_or_login'   => __( 'consent or login page', 'cross-source-fact-check' ),
			'title_mismatch'     => __( 'page does not match the headline', 'cross-source-fact-check' ),
			'no_article_text'    => __( 'no article text found', 'cross-source-fact-check' ),
			'redirect_rejected'  => __( 'redirect to another site', 'cross-source-fact-check' ),
			'canonical_rejected' => __( 'canonical address on another site', 'cross-source-fact-check' ),
			'network_error'      => __( 'network error', 'cross-source-fact-check' ),
			'http_error'         => __( 'server error', 'cross-source-fact-check' ),
			'not_html'           => __( 'not a web page', 'cross-source-fact-check' ),
			'robots_blocked'     => __( 'blocked by robots.txt', 'cross-source-fact-check' ),
			'tdm_reserved'       => __( 'text and data mining reserved', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Adds one download result to a source's statistics.
	 *
	 * @param array<string,mixed> $stats  Statistics: ok, fail, reasons, last.
	 * @param string              $status Fetch status.
	 * @return array{ok:int,fail:int,reasons:array<string,int>,last:string}
	 */
	public static function record( array $stats, string $status ): array {
		$stats = array(
			'ok'      => (int) ( $stats['ok'] ?? 0 ),
			'fail'    => (int) ( $stats['fail'] ?? 0 ),
			'reasons' => array_map( 'intval', (array) ( $stats['reasons'] ?? array() ) ),
			'last'    => $status,
		);
		if ( 'success' === $status ) {
			++$stats['ok'];
		} else {
			++$stats['fail'];
			$stats['reasons'][ $status ] = ( $stats['reasons'][ $status ] ?? 0 ) + 1;
		}
		if ( $stats['ok'] + $stats['fail'] > 100 ) {
			$stats['ok']      = intdiv( $stats['ok'], 2 );
			$stats['fail']    = intdiv( $stats['fail'], 2 );
			$stats['reasons'] = array_filter( array_map( static fn( int $n ): int => intdiv( $n, 2 ), $stats['reasons'] ) );
		}
		return $stats;
	}

	/**
	 * Whether full text works for a source: unknown (fewer than three tries),
	 * works, partial or fails, plus the most frequent failure reason.
	 *
	 * @param array<string,mixed> $stats Statistics from record().
	 * @return array{verdict:string,reason:string}
	 */
	public static function verdict( array $stats ): array {
		$ok    = (int) ( $stats['ok'] ?? 0 );
		$fail  = (int) ( $stats['fail'] ?? 0 );
		$total = $ok + $fail;
		$why   = (array) ( $stats['reasons'] ?? array() );
		arsort( $why );
		$reason = (string) ( array_key_first( $why ) ?? '' );
		if ( $total < 3 ) {
			return array(
				'verdict' => 'unknown',
				'reason'  => $reason,
			);
		}
		$share   = $ok / $total;
		$verdict = $share >= .7 ? 'works' : ( $share >= .25 ? 'partial' : 'fails' );
		return array(
			'verdict' => $verdict,
			'reason'  => 'works' === $verdict ? '' : $reason,
		);
	}

	/**
	 * Extracts the article text of a downloaded page.
	 *
	 * @param string $title     Feed headline.
	 * @param string $url       Requested URL.
	 * @param string $final_url URL after redirects.
	 * @param string $html      Page body.
	 * @return array<string,string> status plus text, method, canonical_url on success.
	 */
	public static function extract( string $title, string $url, string $final_url, string $html ): array {
		if ( ! Url::same_site( $url, $final_url ) || ! Url::allowed( $final_url ) ) {
			return array( 'status' => 'redirect_rejected' );
		}
		if ( preg_match( '#/(?:consent|login|signin|paywall)(?:/|\b)#i', (string) parse_url( $final_url, PHP_URL_PATH ) ) ) {
			return array( 'status' => 'consent_or_login' );
		}
		$self = new self();
		$self->parse( $html );
		$doc       = $self->doc;
		$canonical = '' !== $doc['canonical'] ? Url::absolute( $final_url, $doc['canonical'] ) : $final_url;
		if ( ! Url::same_site( $final_url, $canonical ) || ! Url::allowed( $canonical ) ) {
			return array( 'status' => 'canonical_rejected' );
		}
		if ( self::tdm_reserved( $doc['meta'] ) ) {
			return array( 'status' => 'tdm_reserved' );
		}
		$records = array();
		foreach ( $doc['json_ld'] as $data ) {
			self::records( $data, $records );
		}
		foreach ( $records as $record ) {
			if ( isset( $record['isAccessibleForFree'] ) && in_array( $record['isAccessibleForFree'], array( false, 'false', 'False' ), true ) ) {
				return array( 'status' => 'paywall' );
			}
		}
		$matched = null;
		foreach ( array( $doc['meta']['og:title'] ?? '', $doc['h1'], $doc['title'] ) as $headline ) {
			$headline = self::plain( $headline );
			if ( '' !== $headline && self::title_matches( $title, $headline ) ) {
				$matched = $headline;
				break;
			}
		}
		if ( null === $matched ) {
			return array( 'status' => self::barrier( $doc['meta'], $html ) ?? 'title_mismatch' );
		}
		$candidates = array();
		foreach ( $records as $record ) {
			if ( isset( $record['articleBody'] ) && is_string( $record['articleBody'] ) && self::title_matches( $title, (string) ( $record['headline'] ?? $matched ) ) ) {
				$candidates['json_ld_article_body'] = self::plain( (string) preg_replace( '/<[^>]+>/', ' ', $record['articleBody'] ) );
			}
		}
		$candidates['article_body_dom'] = implode( "\n\n", array_unique( $doc['body'] ) );
		$candidates['article_dom']      = implode( "\n\n", array_unique( $doc['article'] ) );
		$candidates['main_dom']         = implode( "\n\n", array_unique( $doc['main'] ) );
		foreach ( $candidates as $method => $text ) {
			$text = trim( mb_substr( $text, 0, 24000 ) );
			if ( self::usable( $title, $text ) ) {
				return array(
					'status'        => 'success',
					'text'          => $text,
					'method'        => $method,
					'canonical_url' => $canonical,
				);
			}
		}
		return array( 'status' => self::barrier( $doc['meta'], $html ) ?? 'no_article_text' );
	}

	/**
	 * Whether the page reserves text and data mining rights (TDM
	 * reservation protocol, § 44b UrhG).
	 *
	 * @param array<string,string> $meta Page meta tags.
	 */
	public static function tdm_reserved( array $meta ): bool {
		return '1' === trim( $meta['tdm-reservation'] ?? '' );
	}

	/**
	 * Image address from the Open Graph tag of a page ("" if none).
	 *
	 * @param string $html Page.
	 * @param string $base Page address, to resolve relative addresses.
	 */
	public static function image( string $html, string $base ): string {
		$head = substr( $html, 0, 200000 );
		if ( preg_match( '/<meta\b[^>]*\bproperty=["\']og:image(?::secure_url)?["\'][^>]*\bcontent=["\']([^"\']+)["\']/i', $head, $m ) || preg_match( '/<meta\b[^>]*\bcontent=["\']([^"\']+)["\'][^>]*\bproperty=["\']og:image(?::secure_url)?["\']/i', $head, $m ) ) {
			return mb_substr( Url::absolute( $base, html_entity_decode( trim( $m[1] ), ENT_QUOTES ) ), 0, 1000 );
		}
		return '';
	}

	/**
	 * Teaser of a page from its metadata (Open Graph, schema.org, meta
	 * description). Used as the fallback tier when no article text is
	 * available; never reads hidden article text.
	 *
	 * @param string $html Page.
	 */
	public static function teaser( string $html ): string {
		$self = new self();
		$self->parse( $html );
		$doc = $self->doc;
		if ( self::tdm_reserved( $doc['meta'] ) ) {
			return '';
		}
		$found = array( $doc['meta']['og:description'] ?? '', $doc['meta']['description'] ?? '' );
		$recs  = array();
		foreach ( $doc['json_ld'] as $data ) {
			self::records( $data, $recs );
		}
		foreach ( $recs as $record ) {
			$found[] = is_string( $record['description'] ?? null ) ? $record['description'] : '';
		}
		$best = '';
		foreach ( $found as $text ) {
			$text = mb_substr( self::plain( wp_strip_all_tags( (string) $text ) ), 0, 1000 );
			if ( mb_strlen( $text ) > mb_strlen( $best ) ) {
				$best = $text;
			}
		}
		return $best;
	}

	/**
	 * Headline, publication time and kind of a page from its metadata.
	 * "article" is true for og:type=article or JSON-LD Article/NewsArticle.
	 *
	 * @param string $html Page.
	 * @return array{headline:string,published:int,article:bool,description:string}
	 */
	public static function page_meta( string $html ): array {
		$self = new self();
		$self->parse( $html );
		$doc     = $self->doc;
		$records = array();
		foreach ( $doc['json_ld'] as $data ) {
			self::records( $data, $records );
		}
		$headline = self::plain( (string) ( $doc['meta']['og:title'] ?? '' ) );
		$date     = (string) ( $doc['meta']['article:published_time'] ?? $doc['meta']['og:article:published_time'] ?? '' );
		foreach ( $records as $record ) {
			if ( '' === $headline && is_string( $record['headline'] ?? null ) ) {
				$headline = self::plain( $record['headline'] );
			}
			if ( '' === $date && is_string( $record['datePublished'] ?? null ) ) {
				$date = $record['datePublished'];
			}
		}
		if ( '' === $headline ) {
			$headline = self::plain( $doc['h1'] ) ?: self::plain( $doc['title'] );
		}
		return array(
			'headline'    => mb_substr( html_entity_decode( $headline, ENT_QUOTES ), 0, 300 ),
			'published'   => '' === $date ? 0 : max( 0, (int) strtotime( $date ) ),
			'article'     => 'article' === strtolower( (string) ( $doc['meta']['og:type'] ?? '' ) ) || (bool) $records,
			'description' => self::teaser( $html ),
		);
	}

	/**
	 * Collapses whitespace.
	 *
	 * @param string $text Text.
	 */
	private static function plain( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Article records anywhere in JSON-LD.
	 *
	 * @param mixed                            $value JSON value.
	 * @param array<int,array<string,mixed>> $out   Found records.
	 */
	private static function records( $value, array &$out ): void {
		if ( ! is_array( $value ) ) {
			return;
		}
		$kind = $value['@type'] ?? array();
		$kind = is_string( $kind ) ? array( $kind ) : ( is_array( $kind ) ? $kind : array() );
		if ( array_intersect( $kind, array( 'Article', 'NewsArticle', 'ReportageNewsArticle' ) ) ) {
			$out[] = $value;
		}
		foreach ( $value as $item ) {
			self::records( $item, $out );
		}
	}

	/**
	 * Parses the page into paragraphs per scope, headlines and metadata.
	 *
	 * @param string $html Page.
	 */
	private function parse( string $html ): void {
		$this->doc = array(
			'body'      => array(),
			'article'   => array(),
			'main'      => array(),
			'title'     => '',
			'h1'        => '',
			'meta'      => array(),
			'canonical' => '',
			'json_ld'   => array(),
		);
		$dom       = new DOMDocument();
		$previous  = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8">' . substr( $html, 0, self::MAX_BYTES ), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$this->walk( $dom, false, array() );
	}

	/**
	 * Depth-first walk; skipped parts (navigation, consent, paywall) are inherited.
	 *
	 * @param DOMNode             $node   Node.
	 * @param bool                $skip   Inside a skipped part.
	 * @param array<string,true> $scopes Enclosing body/article scopes.
	 */
	private function walk( DOMNode $node, bool $skip, array $scopes ): void {
		foreach ( $node->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}
			$tag     = strtolower( $child->tagName );
			$classes = preg_split( '/\s+/', trim( $child->getAttribute( 'class' ) ) ) ?: array();
			$keys    = strtolower( $child->getAttribute( 'id' ) . ' ' . implode( ' ', $classes ) );
			$here    = $skip || in_array( $tag, array( 'nav', 'footer', 'aside', 'script', 'style', 'noscript' ), true )
				|| (bool) preg_match( '/consent|privacywall|paywall|cookie-banner|login/', $keys );
			$inner   = $scopes;
			if ( array_intersect( $classes, self::BODY_CLASSES ) || 'articleBody' === $child->getAttribute( 'itemprop' ) ) {
				$inner['body'] = true;
			}
			if ( 'article' === $tag ) {
				$inner['article'] = true;
			}
			if ( 'main' === $tag || 'main' === $child->getAttribute( 'role' ) ) {
				$inner['main'] = true;
			}
			switch ( $tag ) {
				case 'meta':
					$key = strtolower( $child->getAttribute( 'property' ) ?: $child->getAttribute( 'name' ) );
					if ( '' !== $key ) {
						$this->doc['meta'][ $key ] = $child->getAttribute( 'content' );
					}
					break;
				case 'link':
					if ( in_array( 'canonical', explode( ' ', strtolower( $child->getAttribute( 'rel' ) ) ), true ) ) {
						$this->doc['canonical'] = $child->getAttribute( 'href' );
					}
					break;
				case 'script':
					if ( 'application/ld+json' === strtolower( $child->getAttribute( 'type' ) ) ) {
						$data = json_decode( (string) $child->textContent, true );
						if ( null !== $data ) {
							$this->doc['json_ld'][] = $data;
						}
					}
					break;
				case 'title':
					$this->doc['title'] .= $child->textContent;
					break;
				case 'h1':
					if ( ! $here ) {
						$this->doc['h1'] .= $child->textContent;
					}
					break;
				case 'p':
					$value = self::plain( (string) $child->textContent );
					if ( ! $here && $inner && '' !== $value && ! preg_match( '/^(?:Bitte akzeptieren|Um diesen Artikel|Sie entscheiden darüber|Willkommen bei)/iu', $value ) ) {
						foreach ( array_keys( $inner ) as $scope ) {
							$this->doc[ $scope ][] = $value;
						}
					}
					continue 2;
			}
			$this->walk( $child, $here, $inner );
		}
	}
}
