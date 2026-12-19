<?php
/**
 * OpenAI API.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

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
			'api_key' => array( __( 'API key', 'cross-source-fact-check' ), 'password', '' ),
			'model'   => array( __( 'Model', 'cross-source-fact-check' ), 'text', '' ),
		);
	}

	/** {@inheritDoc} */
	protected function base(): string {
		return 'https://api.openai.com/v1';
	}
}
