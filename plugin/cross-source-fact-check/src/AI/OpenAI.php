<?php
/**
 * OpenAI API.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

use Factchecker\Connections\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * OpenAI provider: the compatible client with OpenAI's fixed endpoint.
 */
final class OpenAI extends OpenAICompatible {

	/** {@inheritDoc} */
	public static function id(): string {
		return 'openai';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return 'OpenAI';
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'api_key'       => array( __( 'API key', 'cross-source-fact-check' ), 'password', '' ),
			'model'         => array( __( 'Model for checks', 'cross-source-fact-check' ), 'text', 'gpt-6.1-terra' ),
			'model_routine' => array( __( 'Model for routine tasks (grouping borderline cases, names)', 'cross-source-fact-check' ), 'text', 'gpt-6-luna' ),
			'model_hard'    => array( __( 'Model for hard cases (second look at conflicts and held checks)', 'cross-source-fact-check' ), 'text', 'gpt-6.2-sol' ),
		);
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => 'OpenAI API (https://api.openai.com)',
			'purpose'     => __( 'Checks and grouping decisions by OpenAI models.', 'cross-source-fact-check' ),
			'data'        => __( 'Titles and texts of the reports of an event and the check instructions.', 'cross-source-fact-check' ),
			'terms_url'   => 'https://openai.com/policies/terms-of-use',
			'privacy_url' => 'https://openai.com/policies/privacy-policy',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		return self::legacy_connection();
	}

	/** {@inheritDoc} */
	protected function base(): string {
		return 'https://api.openai.com/v1';
	}
}
