<?php
/**
 * Start page choice for the Blocksy theme: the theme's blog listing or the
 * FactChecker feed. The choice lives in the Customizer; the feed replaces the
 * posts listing through the Blocksy hook
 * "blocksy:posts-listing:canvas:custom-output" on the front page.
 *
 * @package Factchecker
 */

namespace Factchecker\Frontend;

use Factchecker\Display\HomeFeed;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the Customizer panel "FactChecker Start Page" next to "Blog Posts" and
 * renders the feed on the front page when the author chooses it.
 */
final class BlocksyHome {

	public const PANEL   = 'factchecker_home';
	public const SECTION = 'factchecker_home_section';
	public const LAYOUT  = 'factchecker_home_layout';
	public const AUTO    = 'factchecker_home_auto';
	public const STYLE   = 'factchecker-customizer';

	public const LAYOUT_BLOG = 'blog';
	public const LAYOUT_FEED = 'feed';

	/** Blocksy applies this filter in template-parts/archive.php (checked in 2.1.66). */
	public const FILTER = 'blocksy:posts-listing:canvas:custom-output';

	/**
	 * Hooks the Customizer, its stylesheet and the Blocksy output.
	 */
	public static function register(): void {
		add_action( 'customize_register', array( self::class, 'customize' ) );
		add_action( 'customize_controls_enqueue_scripts', array( self::class, 'styles' ) );
		add_filter( self::FILTER, array( self::class, 'output' ) );
	}

	/**
	 * Adds the panel, its section and both settings to the Customizer.
	 *
	 * @param \WP_Customize_Manager $wp_customize Customizer.
	 */
	public static function customize( $wp_customize ): void {
		$wp_customize->add_panel(
			self::PANEL,
			array(
				'title'       => __( 'FactChecker Start Page', 'cross-source-fact-check' ),
				'description' => __( 'Takes effect with the Blocksy theme when the start page shows the latest posts. A static start page uses the page layout instead.', 'cross-source-fact-check' ),
				'priority'    => 2,
			)
		);

		$wp_customize->add_section(
			self::SECTION,
			array(
				'title'       => __( 'Start Page Layout', 'cross-source-fact-check' ),
				'panel'       => self::PANEL,
				'description' => __( 'Choose what the Blocksy start page shows. "Blog Posts" keeps the theme listing; "FactChecker Start Page" replaces it with the feed [factchecker_home_feed].', 'cross-source-fact-check' ),
			)
		);

		$wp_customize->add_setting(
			self::LAYOUT,
			array(
				'default'           => self::LAYOUT_BLOG,
				'transport'         => 'refresh',
				'sanitize_callback' => array( self::class, 'sanitize_layout' ),
			)
		);

		$wp_customize->add_control(
			new TileRadio(
				$wp_customize,
				self::LAYOUT,
				array(
					'label'   => __( 'Start Page', 'cross-source-fact-check' ),
					'section' => self::SECTION,
					'choices' => self::choices(),
				)
			)
		);

		$wp_customize->add_setting(
			self::AUTO,
			array(
				'default'           => '1',
				'transport'         => 'refresh',
				'sanitize_callback' => array( self::class, 'sanitize_auto' ),
			)
		);

		$wp_customize->add_control(
			self::AUTO,
			array(
				'type'        => 'checkbox',
				'section'     => self::SECTION,
				'label'       => __( 'Show the feed automatically', 'cross-source-fact-check' ),
				'description' => __( 'Turn this off when you place the shortcode [factchecker_home_feed] or the block yourself.', 'cross-source-fact-check' ),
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
	 * Preview tiles: the Blocksy listing and the FactChecker feed.
	 *
	 * @return array<string,array{title:string,src:string}>
	 */
	public static function choices(): array {
		return array(
			self::LAYOUT_BLOG => array(
				'title' => __( 'Blog Posts', 'cross-source-fact-check' ),
				'src'   => self::asset( 'home-feed-blog.svg' ),
			),
			self::LAYOUT_FEED => array(
				'title' => __( 'FactChecker Start Page', 'cross-source-fact-check' ),
				'src'   => self::asset( 'home-feed-startseite.svg' ),
			),
		);
	}

	/**
	 * Replaces the Blocksy posts listing on the front page with the feed.
	 *
	 * Blocksy short-circuits its whole archive template for a non-empty value.
	 * The first other value wins, so a content block in canvas mode keeps its
	 * place.
	 *
	 * @param string|null $output Output of an earlier filter.
	 * @return string|null
	 */
	public static function output( $output ) {
		if ( ! is_front_page() || ! self::active() ) {
			return $output;
		}
		if ( is_string( $output ) && '' !== trim( $output ) ) {
			return $output;
		}
		$html = HomeFeed::render();
		if ( '' === $html ) {
			return $output;
		}
		return '<div class="fc-home-feed ct-container">' . $html . '</div>';
	}

	/**
	 * Whether the feed owns the front page: the author chose it and left the
	 * automatic output switched on.
	 */
	public static function active(): bool {
		return self::LAYOUT_FEED === self::layout() && self::automatic();
	}

	/**
	 * Chosen layout, "blog" or "feed".
	 */
	public static function layout(): string {
		$value = get_theme_mod( self::LAYOUT, self::LAYOUT_BLOG );
		return self::LAYOUT_FEED === $value ? self::LAYOUT_FEED : self::LAYOUT_BLOG;
	}

	/**
	 * Whether the feed appears without a shortcode or block.
	 */
	public static function automatic(): bool {
		return self::truthy( get_theme_mod( self::AUTO, '1' ) );
	}

	/**
	 * Cleans the layout choice.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function sanitize_layout( $value ): string {
		return self::LAYOUT_FEED === $value ? self::LAYOUT_FEED : self::LAYOUT_BLOG;
	}

	/**
	 * Cleans the automatic output switch.
	 *
	 * @param mixed $value Submitted value.
	 */
	public static function sanitize_auto( $value ): string {
		return self::truthy( $value ) ? '1' : '0';
	}

	/**
	 * Reads a yes or no value.
	 *
	 * @param mixed $value Value.
	 */
	private static function truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'true', 'on' ), true );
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
