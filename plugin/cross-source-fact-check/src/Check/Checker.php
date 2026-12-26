<?php
/**
 * AI check of one event: the model names the core statements and, for every
 * source, whether it supports, contradicts or does not mention each one, with
 * a verbatim quote. PHP then verifies every quote against the stored text
 * (like verify() in PersonalNewsHost). Failing quotes get one correction
 * round; if they still fail, the event is held back.
 *
 * A source is an array with id, title, text, publisher and secured (bool).
 *
 * @package Factchecker
 */

namespace Factchecker\Check;

use Factchecker\AI\AiException;
use Factchecker\AI\Base;
use Factchecker\AI\Provider;
use Factchecker\AI\ToolCapable;
use Factchecker\AI\Tools;
use Factchecker\Fetch\Tier;
use Factchecker\Grouping\Text;

/**
 * Runs and verifies one check.
 */
final class Checker {

	public const MAX_SOURCES      = 8;
	public const MAX_CHARS_SOURCE = 2500;

	/**
	 * Second review pass: at most this many covered claims per call.
	 */
	public const SECOND_CHUNK = 3;

	/**
	 * Instruction of the second review pass. It looks only for contradictions
	 * that the first pass missed; evidence must still be a verbatim quote.
	 */
	public const SECOND_SYSTEM = 'You review claims that a first fact-check marked as covered. Your only task is to look for a contradiction: '
		. 'does any of the given sources say something that contradicts the claim? Answer only with findings you can support by a verbatim, '
		. 'contiguous quote from exactly that source. If no source contradicts a claim, return no finding for it. Invent nothing, add no outside knowledge '
		. 'and do not repeat support that the first check already found.';

	/**
	 * Stances and kinds as the model names them. Stored values stay the
	 * German ones used since 1.0 (see STANCE_STORED and KIND_STORED).
	 */
	public const STANCES = array( 'supports', 'partially_supports', 'contradicts', 'not_mentioned' );
	public const KINDS   = array( 'fact', 'opinion', 'forecast', 'quote' );

	public const STANCE_STORED = array(
		'supports'           => 'stuetzt',
		'partially_supports' => 'teilweise',
		'contradicts'        => 'widerspricht',
	);
	public const KIND_STORED   = array(
		'fact'     => 'tatsache',
		'opinion'  => 'meinung',
		'forecast' => 'prognose',
		'quote'    => 'zitat',
	);

	/**
	 * Instructions to the model. Written in English and independent of the
	 * language of the sources; the target language is added by system().
	 */
	public const SYSTEM = 'You fact-check news across sources. You receive several reports from different sources about one event, '
		. 'each labelled like Q1. Name 3 to ' . Calibration::MAX_CLAIMS . ' checkable core claims of the event (who, what, when, where, numbers) in your own neutral words, the most serious first (deaths, then injuries, then damage, then consequences). '
		. 'Give the kind of each claim: fact, opinion, forecast or quote (a statement by a person without factual content of its own). '
		. 'For every claim and every source say whether the source supports it, contradicts it or does not mention it '
		. '(supports, partially_supports, contradicts, not_mentioned). Use partially_supports when the source confirms only a part of the claim and leaves another part open, '
		. 'for example the number is there but the place is not. For supports, partially_supports and contradicts, "quote" must be a verbatim, contiguous passage from exactly '
		. 'that source, copied character by character in the source\'s original language and never translated, at most one sentence. '
		. 'Invent nothing and add no outside knowledge. For sources marked "teaser only" or "metadata only" you may only support what is '
		. 'literally there; what is missing is not contradicted but not_mentioned. The sources may be in different languages; compare their content regardless of language. '
		. 'Also give the event a short, neutral headline (field "title"): a complete phrase naming first what happened (the event and its victims) and only then its consequences; it is never cut off, so keep it short by choosing fewer words, not by dropping the end. '
		. 'Also give a longer headline (field "headline_long") of one complete, neutral sentence that says what happened, to whom, where and what followed; it opens the article and must not simply repeat the short title. Summarize the event in at most two factual sentences (field "summary"). Assign it to exactly one of the given sections '
		. 'and name up to eight keywords (people, places, organisations) as they appear in the reports. '
		. 'Use plain text in all fields, without Markdown. Answer only as JSON following the schema.';

	/**
	 * Added to the instructions when sections are given.
	 */
	public const SUBSECTION_INSTRUCTION = ' Also name a sub-section ("subsection", at most 40 characters, a short topical name such as a news desk would use, written in the target language): '
		. 'prefer one of the listed sub-sections of the section you chose; if the hints from the sources contain a fitting name, use it, translated. '
		. 'Leave it empty if none fits. Never use an advertising marker, a person\'s name or a whole sentence.';

	/**
	 * Kinds of picture the briefing may ask for.
	 */
	public const IMAGE_KINDS = array( 'institution', 'place', 'landscape', 'object', 'symbol', 'none' );

	/**
	 * Picture rule of a topic that shows an identifiable person with a public
	 * role: an office, a spokesperson role for an authority or company, or an
	 * elected mandate. Only these three roles count as public; everything else,
	 * including every unclear case, is not public.
	 */
	public const IMAGE_PUBLIC_ROLES = array( 'public_office', 'public_spokesperson', 'public_mandate' );

	/**
	 * How sensitive a topic is for a picture, and whether an identifiable person
	 * in it is public (see IMAGE_PUBLIC_ROLES).
	 */
	public const IMAGE_SENSITIVITIES = array( 'none', 'public_office', 'public_spokesperson', 'public_mandate', 'people', 'violence' );

	/**
	 * Fixed style block of the picture briefing: what the picture may and may not
	 * show (rules 1 to 9 of the concept, #228 section 2). Violence covers every
	 * violent topic: only a neutral picture of the place, never the event.
	 * Missing-person reports and identifiable minors or victims get the same neutral
	 * place picture: never a person, the street or the building of the incident, no
	 * police vehicle in focus.
	 *
	 * Used as it is today; a later style editor (#370) replaces this text only, never
	 * the field instructions of IMAGE_INSTRUCTION.
	 */
	public const IMAGE_STYLE = 'show the place, institution, symbolism or setting, never the event itself (a budget row in parliament becomes the parliament building from outside). '
		. 'No people, faces, silhouettes, crowds, uniformed persons, demonstrators, the dead or the injured. '
		. 'No names, flags, logos, brands, lettering, number plates, weapons or vehicles in action. '
		. 'No destruction: no smoke, fire, debris, crater, flooding or blood, not even "afterwards". '
		. 'No reconstruction of a concrete incident and no details the reports do not support (weather, time of day, state). '
		. 'Neutral mood: daylight, calm, no dramatisation. '
		. 'Concrete real places belong to a photo archive; describe only the type of place, never a likeness of a known building. '
		. 'When only an event but no place or symbol is recognisable, the kind is none. '
		. 'Violence covers every violent topic (war, attack, murder, knife attack): only a neutral picture of the place is allowed, for example "Gaza City" or "Vienna", '
		. 'never the scene of the crime, victims, police, traces, craters or smoke; without a usable place there is no picture; '
		. 'for missing-person reports and identifiable minors or victims only a neutral picture of the place is allowed: '
		. 'name only the city, never persons, the street or the building of the incident and never a police vehicle in focus. ';

	/**
	 * Added to the instructions: the picture briefing for the title image, the fixed
	 * style block plus the fields of the answer.
	 */
	public const IMAGE_INSTRUCTION = ' Also give a picture briefing for the title image: '
		. self::IMAGE_STYLE
		. 'Give "place" (where it happens, as the reports name it: city, region or country; empty if unknown), '
		. '"image_kind" (institution, place, landscape, object, symbol or none), '
		. '"image_query" (up to three search terms for a free photo archive, from concrete to general, in English and in the local spelling, '
		. 'for example "United States Capitol", "Kapitol Washington", "Washington D.C. government buildings"; for a public person the terms may name that person, for anyone else never; empty when the kind is none), '
		. '"image_scene" (a neutral description in English of a generic photographic scene for an illustration: place, building type, objects or landscape only, '
		. 'no people, no names, no brands, no text, no flags, nothing that reproduces the event itself; empty for violence), '
		. '"image_sensitivity" (none; public_office, public_spokesperson or public_mandate for a topic about one identifiable person with a public role, '
		. 'that is an office, a spokesperson role for an authority or company, or an elected mandate, because only such a person may be shown; '
		. 'people for every other topic about persons and for every unclear case, because a person is public only with such a role, and for victims, suspects and minors, who are never public; '
		. 'violence for war, attacks, victims, minors or disasters with deaths), '
		. '"image_ok" (false for a topic about persons, public or not, or violence when an illustration could be misleading or tasteless; true otherwise, because for all other topics the plugin decides on its own) and '
		. '"image_reason" (one short reason in the target language, at most 120 characters, why the picture is allowed or why not, for example "Institution ohne Personenbezug" or "Gewalt: nur der Ort, kein Bild vom Tatort"; no speculation).';

	/**
	 * Instructions including the language of the answer.
	 *
	 * @param string $language English name of the target language, e.g. "German"; empty for the language of the reports.
	 * @param int    $title_max Target length of the short title in characters; 0 takes the setting.
	 */
	public static function system( string $language = '', int $title_max = 0 ): string {
		$title_max = $title_max > 0 ? $title_max : \Factchecker\Publish\Publisher::title_max();
		$target    = '' !== $language
			? ' Write the headlines (title, headline_long), summary, claims, image_reason and full text in ' . $language . ', whatever language the sources use. Quotes stay in their original language.'
			: ' Write the headlines (title, headline_long), summary, claims, image_reason and full text in the language of the reports.';
		/* The target length of the short title is a setting; the model keeps to it better when told the number. */
		$length = ' Keep the short headline ("title") within ' . (int) $title_max . ' characters.';
		return self::SYSTEM . $length . self::IMAGE_INSTRUCTION . $target;
	}

	/**
	 * JSON schema of the answer.
	 *
	 * @param string[] $ressorts Allowed ressorts; empty for none.
	 * @param bool     $body     Whether the answer also holds the full text.
	 * @return array<string,mixed>
	 */
	public static function schema( array $ressorts = array(), bool $body = false, array $focus_slugs = array() ): array {
		$extra = array();
		if ( $body ) {
			$extra['body'] = array( 'type' => 'string' );
		}
		$extra['place']             = array( 'type' => 'string' );
		$extra['image_kind']        = array(
			'type' => 'string',
			'enum' => self::IMAGE_KINDS,
		);
		$extra['image_query']       = array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		);
		$extra['image_sensitivity'] = array(
			'type' => 'string',
			'enum' => self::IMAGE_SENSITIVITIES,
		);
		$extra['image_scene']       = array( 'type' => 'string' );
		$extra['image_ok']          = array( 'type' => 'boolean' );
		$extra['image_reason']      = array( 'type' => 'string' );
		$required                   = array( 'title', 'headline_long', 'summary', 'claims', 'place', 'image_kind', 'image_query', 'image_sensitivity', 'image_scene', 'image_ok', 'image_reason' );
		if ( $body ) {
			$required[] = 'body';
		}
		if ( $ressorts ) {
			$extra['section']    = array(
				'type' => 'string',
				'enum' => array_values( $ressorts ),
			);
			$extra['keywords']   = array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			);
			$extra['subsection'] = array( 'type' => 'string' );
			$required[]          = 'section';
			$required[]          = 'subsection';
			$required[]          = 'keywords';
		}
		if ( $focus_slugs ) {
			$extra['focus'] = array(
				'type'  => 'array',
				'items' => array(
					'type' => 'string',
					'enum' => array_values( $focus_slugs ),
				),
			);
			$required[]     = 'focus';
		}
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => $required,
			'properties'           => $extra + array(
				'title'         => array( 'type' => 'string' ),
				'headline_long' => array( 'type' => 'string' ),
				'summary'       => array( 'type' => 'string' ),
				'claims'        => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'claim', 'kind', 'evidence' ),
						'properties'           => array(
							'claim'    => array( 'type' => 'string' ),
							'kind'     => array(
								'type' => 'string',
								'enum' => self::KINDS,
							),
							'evidence' => array(
								'type'  => 'array',
								'items' => array(
									'type'                 => 'object',
									'additionalProperties' => false,
									'required'             => array( 'source', 'stance', 'quote' ),
									'properties'           => array(
										'source' => array( 'type' => 'string' ),
										'stance' => array(
											'type' => 'string',
											'enum' => self::STANCES,
										),
										'quote'  => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * The user message listing the sources as Q1, Q2 …
	 *
	 * @param array<int,array<string,mixed>> $sources Sources.
	 */
	public static function prompt( array $sources ): string {
		$parts = array();
		foreach ( array_values( $sources ) as $index => $source ) {
			$text    = mb_substr( Text::prose( (string) ( $source['text'] ?? '' ) ), 0, self::MAX_CHARS_SOURCE );
			$limited = array(
				Tier::TEASER => ' – teaser only, no full text',
				Tier::META   => ' – metadata only, no text',
			)[ $source['tier'] ?? '' ] ?? '';
			$parts[] = 'Q' . ( $index + 1 ) . ' (' . $source['publisher'] . $limited . ")\nHeadline: " . Text::prose( (string) $source['title'] ) . "\nText: " . $text;
		}
		return implode( "\n\n", $parts );
	}

	/**
	 * Normalizes text for the verbatim comparison: prose, folded case,
	 * typographic quotes and dashes, single spaces.
	 *
	 * @param string $text Text.
	 */
	public static function normalize( string $text ): string {
		$text = str_replace( array( '„', '“', '”', '‚', '‘', '’', '«', '»', '–', '—', "\u{00A0}" ), array( '"', '"', '"', "'", "'", "'", '"', '"', '-', '-', ' ' ), Text::prose( $text ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', Text::fold( $text ) ), " .\"'" );
	}

	/**
	 * Whether a quote occurs verbatim in the source's headline or text.
	 *
	 * @param string              $quote  Quote.
	 * @param array<string,mixed> $source Source.
	 */
	public static function quote_found( string $quote, array $source ): bool {
		$needle = self::normalize( $quote );
		if ( mb_strlen( $needle ) < 8 ) {
			return false;
		}
		$haystack = self::normalize( $source['title'] . ' ' . ( $source['text'] ?? '' ) );
		return str_contains( $haystack, $needle );
	}

	/**
	 * Whether a picture rule names a public role (office, spokesperson or mandate).
	 *
	 * @param string $sensitivity Briefing verdict (image_sensitivity).
	 */
	public static function public_role( string $sensitivity ): bool {
		return in_array( $sensitivity, self::IMAGE_PUBLIC_ROLES, true );
	}

	/**
	 * Normalizes the picture briefing of an answer. Answers from before the briefing
	 * keep their behaviour: no kind, no query, sensitivity none, no reason and
	 * image_ok as given.
	 *
	 * Violence and "no picture" never leave a scene behind, so neither a photo archive
	 * nor the image model can build a picture of the event itself. The model's image_ok
	 * counts for persons (public or not) and violence; for every other topic the plugin
	 * decides, so a cautious "no" of the model does not block the picture there.
	 *
	 * A person rule the model names but that is not one of the known values counts as
	 * non-public: an unclear case is never public.
	 *
	 * @param array<string,mixed> $answer Model answer.
	 * @return array{image_kind:string,image_query:string[],image_sensitivity:string,image_scene:string,image_ok:bool,image_reason:string}
	 */
	private static function briefing( array $answer ): array {
		$kind        = (string) ( $answer['image_kind'] ?? '' );
		$kind        = in_array( $kind, self::IMAGE_KINDS, true ) ? $kind : '';
		$judged      = array_key_exists( 'image_sensitivity', $answer );
		$sensitivity = (string) ( $answer['image_sensitivity'] ?? '' );
		$sensitivity = in_array( $sensitivity, self::IMAGE_SENSITIVITIES, true ) ? $sensitivity : ( $judged ? 'people' : 'none' );
		$queries     = array();
		foreach ( (array) ( $answer['image_query'] ?? array() ) as $query ) {
			$query = mb_substr( trim( Text::prose( Length::plain( (string) $query ) ) ), 0, 120 );
			if ( '' !== $query && ! in_array( $query, $queries, true ) ) {
				$queries[] = $query;
			}
		}
		$scene  = mb_substr( trim( Text::prose( Length::plain( (string) ( $answer['image_scene'] ?? '' ) ) ) ), 0, 300 );
		$reason = mb_substr( trim( Text::prose( Length::plain( (string) ( $answer['image_reason'] ?? '' ) ) ) ), 0, 120 );
		$ok     = ! empty( $answer['image_ok'] );
		if ( 'violence' === $sensitivity || 'none' === $kind ) {
			$scene = '';
			$ok    = false;
		} elseif ( $judged && 'people' !== $sensitivity && ! self::public_role( $sensitivity ) ) {
			$ok = true;
		}
		return array(
			'image_kind'        => $kind,
			'image_query'       => 'none' === $kind ? array() : array_slice( $queries, 0, 3 ),
			'image_sensitivity' => $sensitivity,
			'image_scene'       => $scene,
			'image_ok'          => $ok,
			'image_reason'      => $reason,
		);
	}

	/**
	 * Parses and verifies a model answer.
	 *
	 * @param array<string,mixed>            $answer  Model answer.
	 * @param array<int,array<string,mixed>> $sources Sources in prompt order.
	 * @param string[]                       $ressorts Allowed ressorts.
	 * @return array{title:string,summary:string,body:string,claims:array<int,array<string,mixed>>,failed:array<int,array<string,string>>,ressort:string,subsection:string,tags:string[],place:string,image_kind:string,image_query:string[],image_sensitivity:string,image_scene:string,image_ok:bool,image_reason:string}
	 */
	public static function verify( array $answer, array $sources, array $ressorts = array(), array $focus_slugs = array() ): array {
		$sources = array_values( $sources );
		$claims  = array();
		$failed  = array();
		foreach ( (array) ( $answer['claims'] ?? array() ) as $raw ) {
			$text = Length::plain( (string) ( $raw['claim'] ?? '' ) );
			if ( '' === $text ) {
				continue;
			}
			$kind     = self::KIND_STORED[ in_array( $raw['kind'] ?? '', self::KINDS, true ) ? $raw['kind'] : 'fact' ];
			$evidence = array();
			foreach ( (array) ( $raw['evidence'] ?? array() ) as $item ) {
				$index  = (int) preg_replace( '/\D/', '', (string) ( $item['source'] ?? '' ) ) - 1;
				$stance = (string) ( $item['stance'] ?? '' );
				if ( ! isset( $sources[ $index ] ) || ! in_array( $stance, self::STANCES, true ) || 'not_mentioned' === $stance ) {
					continue;
				}
				$quote = trim( (string) ( $item['quote'] ?? '' ) );
				if ( ! self::quote_found( $quote, $sources[ $index ] ) ) {
					$failed[] = array(
						'source' => 'Q' . ( $index + 1 ),
						'quote'  => $quote,
					);
					continue;
				}
				$evidence[ $index ] = array(
					'source_id' => $sources[ $index ]['id'],
					'stance'    => self::STANCE_STORED[ $stance ],
					'quote'     => $quote,
				);
			}
			$claims[] = array(
				'text'     => $text,
				'kind'     => $kind,
				'evidence' => array_values( $evidence ),
			);
		}
		$ressort = (string) ( $answer['section'] ?? '' );
		$tags    = array();
		foreach ( (array) ( $answer['keywords'] ?? array() ) as $tag ) {
			$tag = trim( Text::prose( (string) $tag ) );
			if ( '' !== $tag && mb_strlen( $tag ) <= 60 ) {
				$tags[ Text::fold( $tag ) ] = $tags[ Text::fold( $tag ) ] ?? $tag;
			}
		}
		$subsection = mb_substr( trim( Text::prose( Length::plain( (string) ( $answer['subsection'] ?? '' ) ) ) ), 0, 40 );
		$briefing   = self::briefing( $answer );
		return array(
			'place'             => mb_substr( trim( Text::prose( Length::plain( (string) ( $answer['place'] ?? '' ) ) ) ), 0, 120 ),
			'image_kind'        => $briefing['image_kind'],
			'image_query'       => $briefing['image_query'],
			'image_sensitivity' => $briefing['image_sensitivity'],
			'image_scene'       => $briefing['image_scene'],
			'image_ok'          => $briefing['image_ok'],
			'image_reason'      => $briefing['image_reason'],
			'subsection'        => $subsection,
			'title'             => mb_substr( trim( Text::prose( Length::plain( (string) ( $answer['title'] ?? '' ) ) ) ), 0, 200 ),
			'headline_long'     => mb_substr( trim( Text::prose( Length::plain( (string) ( $answer['headline_long'] ?? '' ) ) ) ), 0, 400 ),
			'summary'           => Length::plain( (string) ( $answer['summary'] ?? '' ) ),
			'body'              => Length::clean_body( (string) ( $answer['body'] ?? '' ), count( $sources ) ),
			'claims'            => array_slice( $claims, 0, Calibration::MAX_CLAIMS ),
			'failed'            => $failed,
			'ressort'           => in_array( $ressort, $ressorts, true ) ? $ressort : '',
			'tags'              => array_slice( array_values( $tags ), 0, 8 ),
			'focus'             => array_values( array_intersect( array_map( 'strval', (array) ( $answer['focus'] ?? array() ) ), $focus_slugs ) ),
		);
	}

	/**
	 * Lines with the section hints of the sources for the prompt.
	 *
	 * @param array<string,mixed> $hints Hints.
	 */
	private static function hint_lines( array $hints ): string {
		$out = '';
		foreach ( array(
			'feed' => 'Feed categories of the reports',
			'url'  => 'Path names in the addresses',
		) as $key => $label ) {
			$names = array_slice( array_values( array_filter( array_map( 'strval', (array) ( $hints[ $key ] ?? array() ) ) ) ), 0, 8 );
			if ( $names ) {
				$out .= "\n" . $label . ': ' . implode( ', ', $names );
			}
		}
		return $out;
	}

	/**
	 * First request of a check. A provider with tools set up may use them; if that fails
	 * (connector blocked, limit, error) the same request is asked again without tools.
	 *
	 * @param Provider            $provider Language model.
	 * @param string              $system   System prompt.
	 * @param string              $prompt   User prompt.
	 * @param array<string,mixed> $schema   JSON schema.
	 * @param array<string,mixed> $tools    Receives "log" (tool calls) and "error" when tools were tried.
	 * @return array<mixed> Answer.
	 * @throws AiException When the plain request fails as well.
	 */
	private static function first_answer( Provider $provider, string $system, string $prompt, array $schema, array &$tools ): array {
		if ( $provider instanceof ToolCapable && $provider->tools_ready() ) {
			try {
				$with  = $provider->complete_with_tools( $system, $prompt, $schema );
				$tools = array(
					'log'   => $with['tools'],
					'error' => '',
				);
				return $with['answer'];
			} catch ( AiException $e ) {
				$tools = array(
					'log'   => array(),
					'error' => $e->getMessage(),
				);
			}
		}
		return $provider->complete( $system, $prompt, $schema );
	}

	/**
	 * What is stored about tool use: the calls, hints to sources not stored by the plugin, and a failure that led to the fallback.
	 * Findings of tools are hints ("source to check"), never evidence: verify() accepts quotes from stored texts only.
	 *
	 * @param array<string,mixed>            $tools   Result of first_answer().
	 * @param array<int,array<string,mixed>> $sources Stored sources.
	 * @return array<string,mixed>
	 */
	private static function tools_report( array $tools, array $sources ): array {
		return array(
			'calls' => $tools['log'],
			'hints' => Tools::hints( $tools['log'], $sources ),
			'error' => $tools['error'],
		);
	}

	/**
	 * Cache key of a check: a hash over post text, source state and rule version.
	 *
	 * The same text with the same sources under the same rules gives the same key,
	 * so an unchanged state never causes a new call. The order of the sources does
	 * not matter; the text tier and the secured flag do, because they change what
	 * counts as covered. A new rule version (Calibration::RULES) invalidates the key.
	 *
	 * @param array<int,array<string,mixed>> $sources   Sources.
	 * @param string                         $post_text Text of the post, empty while none exists.
	 * @param string                         $rules     Rule version.
	 */
	public static function fingerprint( array $sources, string $post_text = '', string $rules = Calibration::RULES ): string {
		$rows = array();
		foreach ( $sources as $source ) {
			$rows[] = implode(
				'|',
				array(
					(string) ( $source['id'] ?? '' ),
					(string) ( $source['source_id'] ?? '' ),
					(string) ( $source['publisher'] ?? '' ),
					(string) ( $source['url'] ?? '' ),
					(string) ( $source['title'] ?? '' ),
					(string) ( $source['text'] ?? '' ),
					(string) ( $source['tier'] ?? Tier::FULL ),
					empty( $source['secured'] ) ? '0' : '1',
				)
			);
		}
		sort( $rows );
		return md5( implode( "\0", array( $rules, trim( $post_text ), implode( "\n", $rows ) ) ) );
	}

	/**
	 * Whether a stored key still matches the current state, so no new call is due.
	 *
	 * @param string $stored      Stored key.
	 * @param string $fingerprint Current key.
	 */
	public static function unchanged( string $stored, string $fingerprint ): bool {
		return '' !== $stored && '' !== $fingerprint && hash_equals( $stored, $fingerprint );
	}

	/**
	 * Fixed status of every claim (ClaimStatus), with rule, flags and independence.
	 *
	 * @param array<int,array<string,mixed>> $claims        Claims with kind and evidence.
	 * @param array<mixed,int>               $clusters      Independence cluster by source id.
	 * @param array<mixed,bool>              $anchors       Whether a source is an anchor, by id.
	 * @param array<mixed,bool>              $weak          Whether a source gave only a teaser or metadata, by id.
	 * @param bool                           $limit_reached Whether the daily limit is reached, so no claim is decided.
	 * @return array<int,array<string,mixed>>
	 */
	public static function statuses( array $claims, array $clusters, array $anchors, array $weak = array(), bool $limit_reached = false ): array {
		foreach ( $claims as $index => $claim ) {
			$status                           = ClaimStatus::status( $claim, $clusters, $anchors, $weak, $limit_reached );
			$claims[ $index ]['status']       = $status['status'];
			$claims[ $index ]['rule']         = $status['rule'];
			$claims[ $index ]['status_flags'] = $status['flags'];
			$claims[ $index ]['independent']  = $status['independent'];
		}
		return $claims;
	}

	/**
	 * Schema of the second review pass: findings only, each with a claim number.
	 *
	 * @return array<string,mixed>
	 */
	public static function second_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'findings' ),
			'properties'           => array(
				'findings' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'claim', 'source', 'quote' ),
						'properties'           => array(
							'claim'  => array( 'type' => 'integer' ),
							'source' => array( 'type' => 'string' ),
							'quote'  => array( 'type' => 'string' ),
						),
					),
				),
			),
		);
	}

	/**
	 * Result of a check that waits for the daily limit: pending, no claim decided.
	 *
	 * @return array<string,mixed>
	 */
	public static function pending(): array {
		return array(
			'status'        => ClaimStatus::PENDING,
			'pending'       => true,
			'claims'        => array(),
			'rating'        => '',
			'rounds'        => 0,
			'rules'         => Calibration::RULES,
			'second_pass'   => array(
				'sampled'  => 0,
				'calls'    => 0,
				'findings' => 0,
				'error'    => '',
			),
			'error'         => '',
			'summary'       => '',
			'title'         => '',
			'headline_long' => '',
			'body'          => '',
			'conflicts'     => array(),
			'clusters'      => array(),
			'failed'        => array(),
			'ressort'       => '',
			'tags'          => array(),
			'focus'         => array(),
		);
	}

	/**
	 * Second review pass for the sampled covered claims.
	 *
	 * Only covered claims go in, and only a fixed share of them (ClaimStatus::second_pass,
	 * seeded with the rule version). A finding counts only when its quote appears verbatim
	 * in the named source; the new contradiction is added to the claim and the full rule
	 * table decides the status again. A failing second pass never fails the check.
	 *
	 * @param Provider                       $provider Language model.
	 * @param array<int,array<string,mixed>> $claims   Claims with status.
	 * @param array<int,array<string,mixed>> $sources  Sources in prompt order.
	 * @param array<mixed,int>               $clusters Independence cluster by source id.
	 * @param array<mixed,bool>              $anchors  Whether a source is an anchor, by id.
	 * @param array<mixed,bool>              $weak     Whether a source gave only a teaser or metadata, by id.
	 * @return array{claims:array<int,array<string,mixed>>,report:array{sampled:int,calls:int,findings:int,error:string}}
	 */
	public static function second_pass( Provider $provider, array $claims, array $sources, array $clusters = array(), array $anchors = array(), array $weak = array() ): array {
		$sources = array_values( $sources );
		$sampled = array();
		foreach ( $claims as $index => $claim ) {
			if ( ClaimStatus::second_pass( array( 'status' => (string) ( $claim['status'] ?? '' ) ), (string) ( $claim['text'] ?? '' ), ClaimStatus::SAMPLE, Calibration::RULES ) ) {
				$sampled[] = $index;
			}
		}
		$report = array(
			'sampled'  => count( $sampled ),
			'calls'    => 0,
			'findings' => 0,
			'error'    => '',
		);
		if ( ! $sampled ) {
			return array(
				'claims' => $claims,
				'report' => $report,
			);
		}
		$schema = self::second_schema();
		foreach ( array_chunk( $sampled, self::SECOND_CHUNK ) as $chunk ) {
			try {
				$answer = (array) $provider->complete( self::SECOND_SYSTEM, self::second_prompt( $claims, $chunk, $sources ), $schema );
				++$report['calls'];
				self::merge_findings( $claims, $chunk, $sources, $answer, $report );
			} catch ( \Throwable $e ) {
				$report['error'] = $e->getMessage();
				break;
			}
		}
		return array(
			'claims' => self::statuses( $claims, $clusters, $anchors, $weak ),
			'report' => $report,
		);
	}

	/**
	 * Adds verified contradictions of one second-pass answer to the claims.
	 *
	 * Accepts the compact findings of second_schema() and the claim/evidence shape
	 * of the first pass, so a provider that answers the main task again still counts.
	 *
	 * @param array<int,array<string,mixed>> $claims  Claims, by reference.
	 * @param int[]                          $chunk   Positions of the sampled claims.
	 * @param array<int,array<string,mixed>> $sources Sources.
	 * @param array<string,mixed>            $answer  Model answer.
	 * @param array<string,mixed>            $report  Report, by reference.
	 */
	private static function merge_findings( array &$claims, array $chunk, array $sources, array $answer, array &$report ): void {
		if ( isset( $answer['findings'] ) ) {
			$by_text = array();
			foreach ( $chunk as $index ) {
				$by_text[ self::claim_key( (string) ( $claims[ $index ]['text'] ?? '' ) ) ] = $index;
			}
			foreach ( (array) $answer['findings'] as $finding ) {
				$finding = (array) $finding;
				$claim   = $finding['claim'] ?? '';
				if ( is_numeric( $claim ) ) {
					$index = $chunk[ (int) $claim - 1 ] ?? null;
				} else {
					$index = $by_text[ self::claim_key( (string) $claim ) ] ?? null;
				}
				if ( null !== $index ) {
					self::add_contradiction( $claims, $index, (string) ( $finding['source'] ?? '' ), (string) ( $finding['quote'] ?? '' ), $sources, $report );
				}
			}
			return;
		}
		if ( ! isset( $answer['claims'] ) ) {
			return;
		}
		$by_text = array();
		foreach ( $chunk as $index ) {
			$by_text[ self::claim_key( (string) ( $claims[ $index ]['text'] ?? '' ) ) ] = $index;
		}
		foreach ( array_values( (array) $answer['claims'] ) as $position => $raw ) {
			$raw   = (array) $raw;
			$index = $by_text[ self::claim_key( (string) ( $raw['claim'] ?? '' ) ) ] ?? ( $chunk[ $position ] ?? null );
			if ( null === $index ) {
				continue;
			}
			foreach ( (array) ( $raw['evidence'] ?? array() ) as $item ) {
				$item   = (array) $item;
				$stance = (string) ( $item['stance'] ?? '' );
				if ( ! in_array( $stance, array( 'contradicts', 'widerspricht' ), true ) ) {
					continue;
				}
				self::add_contradiction( $claims, $index, (string) ( $item['source'] ?? '' ), (string) ( $item['quote'] ?? '' ), $sources, $report );
			}
		}
	}

	/**
	 * Adds one contradiction if its quote appears verbatim in the named source.
	 *
	 * @param array<int,array<string,mixed>> $claims  Claims, by reference.
	 * @param int                            $index   Claim position.
	 * @param string                         $source  Source label (Q1, Q2, ...).
	 * @param string                         $quote   Quote.
	 * @param array<int,array<string,mixed>> $sources Sources.
	 * @param array<string,mixed>            $report  Report, by reference.
	 */
	private static function add_contradiction( array &$claims, int $index, string $source, string $quote, array $sources, array &$report ): void {
		$source = (int) preg_replace( '/\D/', '', $source ) - 1;
		$quote  = trim( $quote );
		if ( ! isset( $sources[ $source ] ) || ! self::quote_found( $quote, $sources[ $source ] ) ) {
			return;
		}
		$evidence = array(
			'source_id' => $sources[ $source ]['id'] ?? $source + 1,
			'stance'    => self::STANCE_STORED['contradicts'],
			'quote'     => $quote,
		);
		if ( ! in_array( $evidence, (array) ( $claims[ $index ]['evidence'] ?? array() ), true ) ) {
			$claims[ $index ]['evidence'][] = $evidence;
			++$report['findings'];
		}
	}

	/**
	 * Normalized claim text for matching a second answer to the sampled claims.
	 *
	 * @param string $text Claim text.
	 */
	private static function claim_key( string $text ): string {
		return (string) preg_replace( '/\s+/u', ' ', Text::fold( trim( $text ) ) );
	}

	/**
	 * Prompt of one second-pass call: sources and the numbered covered claims.
	 *
	 * @param array<int,array<string,mixed>> $claims  Claims with status.
	 * @param int[]                          $indices Positions of the sampled claims.
	 * @param array<int,array<string,mixed>> $sources Sources.
	 */
	private static function second_prompt( array $claims, array $indices, array $sources ): string {
		$lines  = array();
		$number = 0;
		foreach ( $indices as $index ) {
			++$number;
			$lines[] = $number . '. ' . trim( (string) ( $claims[ $index ]['text'] ?? '' ) );
		}
		return "Sources:\n" . self::prompt( $sources ) . "\n\nClaims marked as covered:\n" . implode( "\n", $lines )
			. "\n\nFind only contradictions. Number the claims as listed here. If a source contradicts a claim, give the source (Q1, Q2, ...) and a verbatim quote.";
	}

	/**
	 * Whether all sources go back to one text and one of them is an anchor. The
	 * second review pass looks for a contradiction between sources, so there is
	 * nothing it could find and its call is saved.
	 *
	 * @param array<mixed,int>  $clusters Independence cluster by source id.
	 * @param array<mixed,bool> $anchors  Whether a source is an anchor, by id.
	 */
	private static function single_trusted_origin( array $clusters, array $anchors ): bool {
		return 1 === count( array_unique( $clusters ) ) && in_array( true, $anchors, true );
	}

	/**
	 * Checks one event.
	 *
	 * @param Provider                       $provider      Language model.
	 * @param array<int,array<string,mixed>> $sources       Sources (articles with publisher and secured).
	 * @param string[]                       $ressorts      Ressorts the model may choose from.
	 * @param string                         $level         Length level (see Length).
	 * @param string                         $language      English name of the target language (empty: language of the reports).
	 * @param array<string,mixed>            $hints         Optional: "tree" (sections with their sub-sections, text), "feed" and "url" (names from the sources).
	 * @param bool                           $second_pass   Whether covered claims get the sampled second review pass.
	 * @param bool                           $limit_reached Whether the daily limit blocks the check, so no call is made.
	 * @return array<string,mixed> status (checked, held, error, pending), summary, claims with status and rating, conflicts, ressort, tags.
	 */
	public static function check( Provider $provider, array $sources, array $ressorts = array(), string $level = 'short', string $language = '', array $hints = array(), bool $second_pass = true, bool $limit_reached = false ): array {
		if ( $limit_reached ) {
			return self::pending();
		}
		$sources   = array_slice( array_values( $sources ), 0, self::MAX_SOURCES );
		$conflicts = array_merge( Conflicts::numeric( $sources ), Conflicts::wording( $sources ) );
		$clusters  = Conflicts::independence( $sources );
		$focus     = \Factchecker\Focus\Suggest::options();
		$schema    = self::schema( $ressorts, Length::target( $level ) > 0, array_keys( $focus ) );
		$system    = self::system( $language ) . ( $ressorts ? self::SUBSECTION_INSTRUCTION : '' ) . Length::instruction( $level ) . \Factchecker\Keywords\Tags::instruction() . \Factchecker\Focus\Suggest::instruction( $focus );

		/**
		 * Filters the hints from the sources that the model sees when it chooses a section.
		 *
		 * @param array<string,mixed> $hints   Hints: "tree", "feed", "url".
		 * @param string[]            $ressorts Sections the model may choose from.
		 */
		$hints = (array) apply_filters( 'factchecker_section_hints', $hints, $ressorts );

		$prompt = self::prompt( $sources ) . ( $ressorts ? "\n\nSections: " . ( '' !== (string) ( $hints['tree'] ?? '' ) ? $hints['tree'] : implode( ', ', $ressorts ) ) . self::hint_lines( $hints ) : '' );
		$rounds = 0;
		$tools  = array();
		try {
			$answer = self::first_answer( $provider, $system, $prompt, $schema, $tools );
			++$rounds;
			$result = self::verify( $answer, $sources, $ressorts, array_keys( $focus ) );
			$hard   = Base::tiered( $provider, 'hard' );
			// A stronger model is worth a second look at held checks and conflicting sources, but only when it is another model.
			$better = $hard !== $provider && $hard instanceof Base && $provider instanceof Base && $hard->model() !== $provider->model();
			if ( $result['failed'] || ( $better && ( ! $result['claims'] || $conflicts ) ) ) {
				$fix = "\n\nThese quotes do not appear verbatim in the given source:\n"
					. implode( "\n", array_map( static fn( array $f ): string => $f['source'] . ': ' . $f['quote'], $result['failed'] ) )
					. "\n\nAnswer the task again. Copy quotes character by character from the respective source or use not_mentioned.";
				if ( ! $result['failed'] ) {
					$fix = '';
				}
				$first  = $result;
				$answer = $hard->complete( $system, $prompt . $fix, $schema );
				++$rounds;
				$result = self::verify( $answer, $sources, $ressorts, array_keys( $focus ) );
				if ( ! $first['failed'] && ( $result['failed'] || ! $result['claims'] ) ) {
					$result = $first; // The second look was only for comfort: keep the clean first answer.
				}
			}
		} catch ( AiException $e ) {
			return array(
				'status' => 'error',
				'error'  => $e->getMessage(),
				'rounds' => $rounds,
			);
		}
		$secured = array();
		$anchors = array();
		$weak    = array();
		foreach ( $sources as $source ) {
			$secured[ $source['id'] ] = ! empty( $source['secured'] );
			$anchors[ $source['id'] ] = $secured[ $source['id'] ] || Anchor::is_anchor( $source );
			$weak[ $source['id'] ]    = isset( $source['tier'] ) && Tier::FULL !== $source['tier'];
		}
		$claims = self::statuses( $result['claims'], $clusters, $anchors, $weak );
		$second = array(
			'sampled'  => 0,
			'calls'    => 0,
			'findings' => 0,
			'error'    => '',
		);
		if ( $second_pass && ! $result['failed'] && $claims && ! self::single_trusted_origin( $clusters, $anchors ) ) {
			$pass    = self::second_pass( $provider, $claims, $sources, $clusters, $anchors, $weak );
			$claims  = $pass['claims'];
			$second  = $pass['report'];
			$rounds += (int) $second['calls'];
		}
		$base = ( $tools ? array( 'tools' => self::tools_report( $tools, $sources ) ) : array() ) + array(
			'title'             => $result['title'],
			'headline_long'     => $result['headline_long'],
			'summary'           => $result['summary'],
			'body'              => $result['body'],
			'conflicts'         => $conflicts,
			'clusters'          => $clusters,
			'rounds'            => $rounds,
			'second_pass'       => $second,
			'rules'             => Calibration::RULES,
			'failed'            => $result['failed'],
			'ressort'           => $result['ressort'],
			'place'             => $result['place'],
			'image_kind'        => $result['image_kind'],
			'image_query'       => $result['image_query'],
			'image_sensitivity' => $result['image_sensitivity'],
			'image_scene'       => $result['image_scene'],
			'image_ok'          => $result['image_ok'],
			'image_reason'      => $result['image_reason'],
			'subsection'        => $result['subsection'],
			'tags'              => $result['tags'],
			'focus'             => $result['focus'] ?? array(),
		);
		if ( $result['failed'] || ! $claims ) {
			return $base + array(
				'status' => 'held',
				'claims' => $claims,
				'rating' => 'held',
			);
		}
		$rated = array();
		foreach ( $claims as $claim ) {
			$rating               = Rating::claim( $claim, $clusters, $secured, $weak );
			$claim['rating']      = $rating['rating'];
			$claim['flags']       = array_values( array_unique( array_merge( $rating['flags'], (array) ( $claim['status_flags'] ?? array() ) ) ) );
			$claim['independent'] = $rating['independent'];
			$rated[]              = $claim;
		}
		return $base + array(
			'status' => 'checked',
			'claims' => $rated,
			'rating' => Rating::event( $rated, (bool) $conflicts ),
		);
	}
}
