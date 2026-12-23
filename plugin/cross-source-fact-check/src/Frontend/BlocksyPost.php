<?php
/**
 * Single post choice for the Blocksy theme: the theme's post layout or the
 * FactChecker post. The choice lives in the Customizer; the FactChecker layout
 * replaces the whole single template through the Blocksy hook
 * "blocksy:single:canvas:custom-output" on single blog posts.
 *
 * @package Factchecker
 */

namespace Factchecker\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the Customizer panel "FactChecker Single Post" next to "Blog Posts" and
 * renders the FactChecker layout when the author chooses it.
 */
final class BlocksyPost {

	public const PANEL   = 'factchecker_post';
	public const SECTION = 'factchecker_post_section';
	public const LAYOUT  = 'factchecker_post_layout';
	public const STYLE   = 'factchecker-customizer';

	public const LAYOUT_THEME       = 'theme';
	public const LAYOUT_FACTCHECKER = 'factchecker';

	/** Blocksy applies this filter in template-parts/single.php (checked in 2.1.66, since 2.1.47). */
	public const FILTER = 'blocksy:single:canvas:custom-output';

	/**
	 * Narrower Blocksy hook that replaces only the post content area. Kept for
	 * the hook check in docs/blocksy-einzelseite.md; not hooked.
	 */
	public const CONTENT_FILTER = 'blocksy:single:content:custom-output';

	/**
	 * Hooks the Customizer, its stylesheet and the Blocksy output.
	 */
	public static function register(): void {
		add_action( 'customize_register', array( self::class, 'customize' ) );
		add_action( 'customize_controls_enqueue_scripts', array( self::class, 'styles' ) );
		add_filter( self::FILTER, array( self::class, 'output' ) );
	}

	/**
	 * Adds the panel, its section and the layout setting to the Customizer.
	 *
	 * @param \WP_Customize_Manager $wp_customize Customizer.
	 */
	public static function customize( $wp_customize ): void {
		$wp_customize->add_panel(
			self::PANEL,
			array(
				'title'       => __( 'FactChecker Single Post', 'cross-source-fact-check' ),
				'description' => __( 'Takes effect with the Blocksy theme on single blog posts. Pages, archives and other post types keep their theme layout.', 'cross-source-fact-check' ),
				'priority'    => 2,
			)
		);

		$wp_customize->add_section(
			self::SECTION,
			array(
				'title'       => __( 'Single Post Layout', 'cross-source-fact-check' ),
				'panel'       => self::PANEL,
				'description' => __( 'Choose what a single blog post shows. "Blocksy Post" keeps the theme layout; "FactChecker Post" replaces it with the plugin layout.', 'cross-source-fact-check' ),
			)
		);

		$wp_customize->add_setting(
			self::LAYOUT,
			array(
				'default'           => self::LAYOUT_THEME,
				'transport'         => 'refresh',
				'sanitize_callback' => array( self::class, 'sanitize_layout' ),
			)
		);

		$wp_customize->add_control(
			new TileRadio(
				$wp_customize,
				self::LAYOUT,
				array(
					'label'   => __( 'Single Post', 'cross-source-fact-check' ),
					'section' => self::SECTION,
					'choices' => self::choices(),
				)
			)
		);
	}

	/**
	 * Loads the stylesheet that draws the preview tiles in the Customizer.
	 */
	public static function styles(): void {
		wp_enqueue_style(
			self::STYLE,
			plugins_url( 'assets/customizer.css', self::plugin_file() ),
			array(),
			defined( 'FACTCHECKER_VERSION' ) ? FACTCHECKER_VERSION : false
		);
	}

	/**
	 * Preview tiles: the Blocksy post and the FactChecker post.
	 *
	 * @return array<string,array{title:string,src:string}>
	 */
	public static function choices(): array {
		return array(
			self::LAYOUT_THEME       => array(
				'title' => __( 'Blocksy Post', 'cross-source-fact-check' ),
				'src'   => self::asset( 'single-post-blocksy.svg' ),
			),
			self::LAYOUT_FACTCHECKER => array(
				'title' => __( 'FactChecker Post', 'cross-source-fact-check' ),
				'src'   => self::asset( 'single-post-factchecker.svg' ),
			),
		);
	}

	/**
	 * Replaces the Blocksy single template with the FactChecker layout.
	 *
	 * Blocksy short-circuits its whole single template for a non-empty value.
	 * The first other value wins, so a content block in canvas mode keeps its
	 * place.
	 *
	 * @param string|null $output Output of an earlier filter.
	 * @return string|null
	 */
	public static function output( $output ) {
		if ( ! is_singular( 'post' ) || ! self::active() ) {
			return $output;
		}
		if ( is_string( $output ) && '' !== trim( $output ) ) {
			return $output;
		}
		$html = self::render();
		if ( '' === $html ) {
			return $output;
		}
		return $html;
	}

	/**
	 * Builds the FactChecker post: title, date and author, featured image and
	 * the filtered content. The content filters carry the check report.
	 */
	public static function render(): string {
		$title   = trim( (string) get_the_title() );
		$content = (string) apply_filters( 'the_content', (string) get_the_content() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.

		if ( '' === $title && '' === trim( wp_strip_all_tags( $content ) ) ) {
			return '';
		}

		$html  = '<div class="fc-single ct-container">';
		$html .= '<article class="fc-single-post">';
		$html .= '<header class="fc-single-post__header">';
		if ( '' !== $title ) {
			$html .= '<h1 class="fc-single-post__title">' . esc_html( $title ) . '</h1>';
		}
		$html .= self::meta();
		$html .= '</header>';
		if ( has_post_thumbnail() ) {
			$html .= '<figure class="fc-single-post__media">' . get_the_post_thumbnail( null, 'large' ) . '</figure>';
		}
		$html .= '<div class="entry-content fc-single-post__content">' . $content . '</div>';
		$html .= '</article>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * Date and author line; empty parts are left out.
	 */
	private static function meta(): string {
		$parts = array();

		$date = (string) get_the_date();
		if ( '' !== trim( $date ) ) {
			$parts[] = '<time datetime="' . esc_attr( (string) get_the_date( 'c' ) ) . '">' . esc_html( $date ) . '</time>';
		}

		$author = (string) get_the_author();
		if ( '' !== trim( $author ) ) {
			$parts[] = '<span class="fc-single-post__author">' . esc_html( $author ) . '</span>';
		}

		if ( array() === $parts ) {
			return '';
		}

		return '<p class="fc-single-post__meta">' . implode( ' · ', $parts ) . '</p>';
	}

	/**
	 * Whether the FactChecker layout owns single blog posts.
	 */
	public static function active(): bool {
		return self::LAYOUT_FACTCHECKER === self::layout();
	}

	/**
	 * Chosen layout, "theme" or "factchecker".
	 */
	public static function layout(): string {
		$value = get_theme_mod( self::LAYOUT, self::LAYOUT_THEME );
		return self::LAYOUT_FACTCHECKER === $value ? self::LAYOUT_FACTCHECKER : self::LAYOUT_THEME;
	}

	/**
	 * Cleans the layout choice.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function sanitize_layout( $value ): string {
		return self::LAYOUT_FACTCHECKER === $value ? self::LAYOUT_FACTCHECKER : self::LAYOUT_THEME;
	}

	/**
	 * URL of a file in the plugin's assets folder.
	 *
	 * @param string $file File name.
	 */
	private static function asset( string $file ): string {
		return plugins_url( 'assets/' . $file, self::plugin_file() );
	}

	/**
	 * Main plugin file; the constant ships with the plugin, the fallback keeps
	 * the class usable in tests.
	 */
	private static function plugin_file(): string {
		return defined( 'FACTCHECKER_FILE' ) ? FACTCHECKER_FILE : dirname( __DIR__, 2 ) . '/cross-source-fact-check.php';
	}
}
