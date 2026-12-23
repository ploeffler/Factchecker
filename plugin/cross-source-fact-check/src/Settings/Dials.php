<?php
/**
 * Fixed option keys and default values of the later Pro dials. Only names and
 * defaults live here: nothing reads or writes these options yet, and no admin
 * screen shows them. Every default describes the behaviour of 1.17.1, so wiring
 * a key later changes nothing until a value differs from its default.
 *
 * The retention periods of trash and logs do not belong here; they are part of
 * #373.
 *
 * @package Factchecker
 */

namespace Factchecker\Settings;

use Factchecker\Check\Length;

defined( 'ABSPATH' ) || exit;

/**
 * Setting keys and defaults of the dials.
 */
final class Dials {

	/**
	 * Caution when rating: how much proof a rating needs.
	 */
	public const CAUTION_RATINGS = 'factchecker_dial_caution_ratings';

	/**
	 * Strictness at sources: how far a teaser, a single source or an unsecured
	 * publisher may carry a rating.
	 */
	public const STRICTNESS_SOURCES = 'factchecker_dial_strictness_sources';

	/**
	 * Tone of the generated text.
	 */
	public const TONE = 'factchecker_dial_tone';

	/**
	 * Detail depth of the generated text.
	 */
	public const DETAIL = 'factchecker_dial_detail';

	/**
	 * Handling of statements the sources do not cover.
	 */
	public const UNCERTAIN_CLAIMS = 'factchecker_dial_uncertain_claims';

	/**
	 * Default value per key, each one the behaviour of 1.17.1: the rating rule of
	 * Rating (two independent full-text sources confirm, teasers never do), the
	 * source strictness of 1.17.1, a neutral tone, the length level of Length and
	 * "mark" for statements without evidence (they stay not verifiable and are
	 * never shown as confirmed).
	 *
	 * @var array<string,string>
	 */
	public const DEFAULTS = array(
		self::CAUTION_RATINGS    => 'standard',
		self::STRICTNESS_SOURCES => 'standard',
		self::TONE               => 'neutral',
		self::DETAIL             => Length::DEFAULT_LEVEL,
		self::UNCERTAIN_CLAIMS   => 'mark',
	);
}
