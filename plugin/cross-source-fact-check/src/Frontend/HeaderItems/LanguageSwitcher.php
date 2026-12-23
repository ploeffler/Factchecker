<?php
/**
 * Language switch for the header: the language versions of the current page from
 * Polylang or WPML. Without a multilingual plugin the element stays empty.
 *
 * @package Factchecker
 */

namespace Factchecker\Frontend\HeaderItems;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the language versions and renders the links for the Blocksy header element.
 */
final class LanguageSwitcher {

	/** Links for other plugins or tests; null asks the multilingual plugin. */
	public const FILTER = 'factchecker_language_links';

	public const LABEL_NAME = 'name';
	public const LABEL_CODE = 'code';

	/**
	 * Markup of the language switch; empty with fewer than two languages.
	 *
	 * @param array<string,mixed> $atts Settings of the header element.
	 */
	public static function render( array $atts = array() ): string {
		$links = self::links();
		if ( count( $links ) < 2 ) {
			return '';
		}

		$label = self::sanitize_label( (string) ( $atts['factchecker_language_label'] ?? self::LABEL_NAME ) );

		$items   = '';
		$current = '';
		foreach ( $links as $link ) {
			$text   = self::LABEL_CODE === $label ? strtoupper( $link['slug'] ) : $link['label'];
			$items .= self::item( $link, $text );
			if ( $link['current'] ) {
				$current = $text;
			}
		}

		if ( '' === $current ) {
			$current = self::LABEL_CODE === $label ? strtoupper( $links[0]['slug'] ) : $links[0]['label'];
		}

		return '<nav class="fc-language fc-language--' . esc_attr( $label ) . '" aria-label="' . esc_attr__( 'Language', 'cross-source-fact-check' ) . '">'
			. '<details class="fc-language__details">'
			. '<summary class="fc-language__summary">' . esc_html( $current ) . '</summary>'
			. '<ul class="fc-language__list">' . $items . '</ul>'
			. '</details>'
			. '</nav>';
	}

	/**
	 * Language versions of the current page, in the order of the multilingual plugin.
	 *
	 * @return array<int,array{slug:string,locale:string,label:string,url:string,current:bool}>
	 */
	public static function links(): array {
		$provided = apply_filters( self::FILTER, null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- prefixed constant.
		if ( is_array( $provided ) ) {
			return self::normalize( $provided );
		}

		if ( function_exists( 'pll_the_languages' ) ) {
			return self::from_polylang( (array) pll_the_languages( array( 'raw' => 1 ) ) );
		}

		$wpml = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook of WPML.
		return is_array( $wpml ) ? self::from_wpml( $wpml ) : array();
	}

	/**
	 * Languages from Polylang's "raw" output; pages without a translation are left out.
	 *
	 * @param array<mixed> $languages Output of pll_the_languages().
	 * @return array<int,array{slug:string,locale:string,label:string,url:string,current:bool}>
	 */
	public static function from_polylang( array $languages ): array {
		$links = array();
		foreach ( $languages as $language ) {
			if ( ! is_array( $language ) || ! empty( $language['no_translation'] ) ) {
				continue;
			}
			$links[] = array(
				'slug'    => (string) ( $language['slug'] ?? '' ),
				'locale'  => (string) ( $language['locale'] ?? '' ),
				'label'   => (string) ( $language['name'] ?? '' ),
				'url'     => (string) ( $language['url'] ?? '' ),
				'current' => ! empty( $language['current_lang'] ),
			);
		}
		return self::normalize( $links );
	}

	/**
	 * Languages from WPML's "wpml_active_languages" filter.
	 *
	 * @param array<mixed> $languages Filter result.
	 * @return array<int,array{slug:string,locale:string,label:string,url:string,current:bool}>
	 */
	public static function from_wpml( array $languages ): array {
		$links = array();
		foreach ( $languages as $code => $language ) {
			if ( ! is_array( $language ) ) {
				continue;
			}
			$links[] = array(
				'slug'    => (string) ( $language['language_code'] ?? $code ),
				'locale'  => (string) ( $language['default_locale'] ?? '' ),
				'label'   => (string) ( $language['native_name'] ?? ( $language['translated_name'] ?? $code ) ),
				'url'     => (string) ( $language['url'] ?? '' ),
				'current' => ! empty( $language['active'] ),
			);
		}
		return self::normalize( $links );
	}

	/**
	 * Cleans the label mode; anything but "code" shows the language name.
	 *
	 * @param string $value Submitted value.
	 */
	public static function sanitize_label( string $value ): string {
		return self::LABEL_CODE === strtolower( trim( $value ) ) ? self::LABEL_CODE : self::LABEL_NAME;
	}

	/**
	 * Link, or a plain span for the language of the current page.
	 *
	 * @param array{slug:string,locale:string,label:string,url:string,current:bool} $link Language version.
	 * @param string                                                                $text Visible text.
	 */
	private static function item( array $link, string $text ): string {
		$lang = '' !== $link['locale'] ? $link['locale'] : $link['slug'];

		if ( $link['current'] ) {
			return '<li class="fc-language__item is-current">'
				. '<span class="fc-language__current" aria-current="true" lang="' . esc_attr( $lang ) . '">' . esc_html( $text ) . '</span>'
				. '</li>';
		}

		return '<li class="fc-language__item">'
			. '<a class="fc-language__link" href="' . esc_url( $link['url'] ) . '" hreflang="' . esc_attr( $link['slug'] ) . '" lang="' . esc_attr( $lang ) . '">' . esc_html( $text ) . '</a>'
			. '</li>';
	}

	/**
	 * Turns provider data into clean entries: one per language, only http(s) or
	 * path-absolute links, with a label.
	 *
	 * @param array<mixed> $links Provider entries.
	 * @return array<int,array{slug:string,locale:string,label:string,url:string,current:bool}>
	 */
	public static function normalize( array $links ): array {
		$clean = array();
		$seen  = array();

		foreach ( $links as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}

			$slug = self::token( (string) ( $link['slug'] ?? ( $link['code'] ?? ( $link['language_code'] ?? '' ) ) ) );
			$url  = self::url( (string) ( $link['url'] ?? '' ) );
			if ( '' === $slug || '' === $url || isset( $seen[ $slug ] ) ) {
				continue;
			}

			$label         = trim( (string) ( $link['label'] ?? ( $link['name'] ?? ( $link['native_name'] ?? '' ) ) ) );
			$seen[ $slug ] = true;
			$clean[]       = array(
				'slug'    => $slug,
				'locale'  => self::token( (string) ( $link['locale'] ?? '' ) ),
				'label'   => '' !== $label ? $label : $slug,
				'url'     => $url,
				'current' => ! empty( $link['current'] ) || ! empty( $link['active'] ),
			);
		}

		return $clean;
	}

	/**
	 * Accepts the language slug or locale only ("pt-br", "de_DE").
	 *
	 * @param string $value Raw value.
	 */
	private static function token( string $value ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', trim( $value ) );
	}

	/**
	 * http(s) or a path on this site; empty for everything else.
	 *
	 * @param string $url Raw URL.
	 */
	private static function url( string $url ): string {
		$url    = trim( $url );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

		if ( '' === $scheme ) {
			return str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ? $url : '';
		}

		return in_array( $scheme, array( 'http', 'https' ), true ) ? $url : '';
	}
}
