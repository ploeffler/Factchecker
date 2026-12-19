<?php
/**
 * Anthropic Claude through the Messages API.
 *
 * Raw HTTP via the WordPress HTTP API, so the plugin ZIP needs no Composer
 * dependencies at runtime.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Anthropic provider with structured JSON output.
 */
final class Anthropic implements Provider {

	private const ENDPOINT = 'https://api.anthropic.com/v1/messages';
	private const VERSION  = '2026-10-21';

	/** {@inheritDoc} */
	public static function id(): string {
		return 'anthropic';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return 'Anthropic (Claude)';
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'api_key' => array( 'API-Schlüssel', 'password', '' ),
			'model'   => array( 'Modell', 'text', 'claude-opus-5-5' ),
			'effort'  => array( 'Aufwand (low, medium, high)', 'text', 'medium' ),
		);
	}

	/**
	 * Request headers.
	 *
	 * @return array<string,string>
	 */
	private function headers(): array {
		return array(
			'x-api-key'         => Settings::get( self::class, 'api_key' ),
			'anthropic-version' => self::VERSION,
			'anthropic-beta'    => 'server-side-fallback-2026-07-01',
		);
	}

	/** {@inheritDoc} */
	public function complete( string $system, string $user, array $schema ): array {
		$data = Http::ok(
			'POST',
			self::ENDPOINT,
			$this->headers(),
			array(
				'model'         => Settings::get( self::class, 'model' ),
				'max_tokens'    => 16000,
				'system'        => $system,
				'messages'      => array(
					array(
						'role'    => 'user',
						'content' => $user,
					),
				),
				'output_config' => array(
					'effort' => Settings::get( self::class, 'effort' ),
					'format' => array(
						'type'   => 'json_schema',
						'schema' => $schema,
					),
				),
				// Routes safety-classifier refusals to a suitable fallback model.
				'fallbacks'     => 'default',
			),
			600
		);
		return self::parse( $data );
	}

	/**
	 * Extracts the JSON answer from a Messages API response.
	 *
	 * @param mixed $data Decoded response.
	 * @return array<mixed>
	 * @throws AiException On refusal, truncation or missing text.
	 */
	public static function parse( $data ): array {
		if ( ! is_array( $data ) ) {
			throw new AiException( 'Claude: leere Antwort.' );
		}
		$stop = $data['stop_reason'] ?? '';
		if ( 'refusal' === $stop ) {
			throw new AiException( esc_html( 'Claude hat abgelehnt: ' . ( $data['stop_details']['category'] ?? '' ) ) );
		}
		if ( 'max_tokens' === $stop ) {
			throw new AiException( 'Claude: Antwort abgeschnitten (max_tokens).' );
		}
		foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
			if ( is_array( $block ) && 'text' === ( $block['type'] ?? '' ) ) {
				return Http::json_from_text( (string) $block['text'] );
			}
		}
		throw new AiException( 'Claude: kein Textblock in der Antwort.' );
	}

	/** {@inheritDoc} */
	public function test(): string {
		$model = Settings::get( self::class, 'model' );
		Http::ok( 'GET', 'https://api.anthropic.com/v1/models/' . rawurlencode( $model ), $this->headers(), null, 15 );
		return sprintf( 'Schlüssel gültig, Modell %s verfügbar.', $model );
	}
}
