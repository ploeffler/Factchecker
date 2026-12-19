<?php
/**
 * Available AI providers and the active one.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Lists providers and builds the configured one.
 */
final class Registry {

	public const OPTION = 'factchecker_ai_provider';

	/**
	 * Provider classes in the order shown in the backend.
	 *
	 * @return array<string,class-string<Provider>>
	 */
	public static function providers(): array {
		$list = array();
		foreach ( array( Ollama::class, OpenHands::class, Anthropic::class, OpenAI::class, OpenAICompatible::class ) as $class ) {
			$list[ $class::id() ] = $class;
		}
		/**
		 * Filters the available AI providers (id => class implementing Provider).
		 *
		 * @param array<string,string> $list Providers.
		 */
		return apply_filters( 'factchecker_ai_providers', $list );
	}

	/**
	 * Id of the active provider.
	 */
	public static function active_id(): string {
		$id = (string) get_option( self::OPTION, 'ollama' );
		return isset( self::providers()[ $id ] ) ? $id : 'ollama';
	}

	/**
	 * Instance of the active provider, or of the given one.
	 *
	 * @param string|null $id Provider id.
	 */
	public static function make( ?string $id = null ): Provider {
		$class = self::providers()[ $id ?? self::active_id() ] ?? Ollama::class;
		return new $class();
	}
}
