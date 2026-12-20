<?php
/**
 * Backend page "Factchecker › Einstellungen": run interval, triggers,
 * grouping and check limits, retention, cron URL.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

use Factchecker\Breaking\Banner;
use Factchecker\Breaking\BreakingStage;
use Factchecker\Breaking\Detector;
use Factchecker\Check\CheckStage;
use Factchecker\Check\Length;
use Factchecker\Publish\Categories;
use Factchecker\Publish\Images;
use Factchecker\Publish\ClaimReview;
use Factchecker\Publish\Publisher;
use Factchecker\Lang\Target;
use Factchecker\Run\Triggers;

defined( 'ABSPATH' ) || exit;

/**
 * General settings.
 */
final class SettingsPage {

	public const SLUG   = 'factchecker-settings';
	private const GROUP = 'factchecker_settings';

	/**
	 * Registers menu and settings.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 25 );
		add_action( 'admin_init', array( self::class, 'settings' ) );
	}

	/**
	 * Number settings: option => default, min, max, label.
	 *
	 * @return array<string,array{0:int,1:int,2:int,3:string}>
	 */
	public static function numbers(): array {
		return array(
			'factchecker_interval_minutes'   => array( 15, 1, 1440, __( 'Run every this many minutes (page-view trigger and Docker cron)', 'cross-source-fact-check' ) ),
			'factchecker_fetch_batch'        => array( 20, 1, 500, __( 'At most this many feeds per run', 'cross-source-fact-check' ) ),
			'factchecker_fulltext_per_run'   => array( 12, 0, 100, __( 'Load at most this many article pages per run', 'cross-source-fact-check' ) ),
			'factchecker_group_window_hours' => array( 48, 6, 336, __( 'Grouping window in hours', 'cross-source-fact-check' ) ),
			'factchecker_pair_max'           => array( 40, 0, 200, __( 'At most this many AI borderline cases per run', 'cross-source-fact-check' ) ),
			'factchecker_retention_days'     => array( 14, 1, 365, __( 'Delete reports without a post after this many days', 'cross-source-fact-check' ) ),
			Images::AI_DAY_OPTION            => array( 5, 0, 100, __( 'At most this many AI images per day as featured image (0 = none)', 'cross-source-fact-check' ) ),
			Images::DEFAULT_OPTION           => array( 0, 0, 999999999, __( 'Default featured image (media ID, 0 = none)', 'cross-source-fact-check' ) ),
			Publisher::THRESHOLD_OPTION      => array( 2, 1, 10, __( 'Post from this many outlets (officially confirmed events always)', 'cross-source-fact-check' ) ),
		) + CheckStage::settings();
	}

	/**
	 * Checkbox settings: option => default, label.
	 *
	 * @return array<string,array{0:bool,1:string}>
	 */
	public static function switches(): array {
		return array(
			'factchecker_trigger_on_visit' => array( true, __( 'Page views in frontend and admin start a due run', 'cross-source-fact-check' ) ),
			'factchecker_pair_judge'       => array( true, __( 'Let the language model decide borderline grouping cases', 'cross-source-fact-check' ) ),
			ClaimReview::OPTION            => array( true, __( 'Add fact-check markup (schema.org ClaimReview) to event posts', 'cross-source-fact-check' ) ),
		);
	}

	/**
	 * Adds the page.
	 */
	public static function menu(): void {
		add_submenu_page( EventsPage::SLUG, __( 'Settings', 'cross-source-fact-check' ), __( 'Settings', 'cross-source-fact-check' ), 'manage_options', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Registers the options.
	 */
	public static function settings(): void {
		foreach ( self::numbers() as $option => [ $default, $min, $max ] ) {
			register_setting(
				self::GROUP,
				$option,
				array(
					'type'              => 'integer',
					'default'           => $default,
					'sanitize_callback' => static fn( $value ): int => min( $max, max( $min, (int) $value ) ),
				)
			);
		}
		register_setting(
			self::GROUP,
			Publisher::MODE_OPTION,
			array(
				'type'              => 'string',
				'default'           => 'after_check',
				'sanitize_callback' => static fn( $value ): string => isset( Publisher::modes()[ $value ] ) ? (string) $value : 'after_check',
			)
		);
		register_setting(
			self::GROUP,
			Images::MODE_OPTION,
			array(
				'type'              => 'string',
				'default'           => 'source_ai',
				'sanitize_callback' => static fn( $value ): string => isset( Images::modes()[ $value ] ) ? (string) $value : 'source_ai',
			)
		);
		register_setting(
			self::GROUP,
			Target::OPTION,
			array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( Target::class, 'sanitize' ),
			)
		);
		register_setting(
			self::GROUP,
			Length::OPTION,
			array(
				'type'              => 'string',
				'default'           => Length::DEFAULT_LEVEL,
				'sanitize_callback' => array( Length::class, 'sanitize' ),
			)
		);
		register_setting(
			self::GROUP,
			Length::LANGUAGES_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Length::class, 'sanitize_languages' ),
			)
		);
		register_setting(
			self::GROUP,
			Categories::PARENT_OPTION,
			array(
				'type'              => 'integer',
				'sanitize_callback' => static fn( $value ): int => max( 0, (int) $value ),
			)
		);
		register_setting(
			self::GROUP,
			Categories::RESSORTS_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => static fn( $value ): string => implode( "\n", Categories::parse( sanitize_textarea_field( (string) $value ) ) ),
			)
		);
		register_setting(
			self::GROUP,
			Publisher::AUTHOR_OPTION,
			array(
				'type'              => 'integer',
				'sanitize_callback' => static fn( $value ): int => max( 0, (int) $value ),
			)
		);
		register_setting(
			self::GROUP,
			BreakingStage::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize_breaking' ),
			)
		);
		register_setting(
			self::GROUP,
			Banner::AUTO_OPTION,
			array(
				'type'              => 'string',
				'default'           => '1',
				'sanitize_callback' => static fn( $value ): string => $value ? '1' : '0',
			)
		);
		register_setting(
			self::GROUP,
			'factchecker_filter_rules',
			array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_textarea_field',
			)
		);
		foreach ( self::switches() as $option => [ $default ] ) {
			register_setting(
				self::GROUP,
				$option,
				array(
					'type'              => 'boolean',
					'default'           => $default,
					'sanitize_callback' => static fn( $value ): bool => (bool) $value,
				)
			);
		}
	}

	/**
	 * Breaking-news numbers: key => label, with bounds from Detector::settings().
	 *
	 * @return array<string,string>
	 */
	public static function breaking_numbers(): array {
		return array(
			'freshness_minutes' => __( 'Newest report at most this many minutes old', 'cross-source-fact-check' ),
			'window_minutes'    => __( 'Second source within this many minutes', 'cross-source-fact-check' ),
			'max_age_hours'     => __( 'Event began at most this many hours ago', 'cross-source-fact-check' ),
			'display_hours'     => __( 'Show as breaking news for this many hours', 'cross-source-fact-check' ),
			'min_publishers'    => __( 'At least this many outlets (except when marked)', 'cross-source-fact-check' ),
			'max_per_day'       => __( 'At most this many breaking news per day', 'cross-source-fact-check' ),
			'interval_minutes'  => __( 'At least this many minutes apart', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Cleans the breaking-news settings.
	 *
	 * @param mixed $value Submitted value.
	 * @return array<string,mixed>
	 */
	public static function sanitize_breaking( $value ): array {
		$value  = is_array( $value ) ? $value : array();
		$region = sanitize_textarea_field( (string) ( $value['region'] ?? '' ) );
		$clean  = Detector::settings(
			array(
				'enabled' => ! empty( $value['enabled'] ),
				'region'  => $region,
			) + array_map( 'intval', array_intersect_key( $value, self::breaking_numbers() ) )
		);
		unset( $clean['breaking_sources'] );
		return $clean;
	}

	/**
	 * Renders the breaking-news section.
	 */
	private static function render_breaking(): void {
		$s    = BreakingStage::settings();
		$name = BreakingStage::OPTION;
		echo '<h2>' . esc_html__( 'Breaking news alerts', 'cross-source-fact-check' ) . '</h2><p>' . esc_html__( 'Breaking news is published at once as a post with the note "Check in progress", in the category "Breaking news" and in the banner. Its AI check comes first. The mark ends after the set number of hours, the post stays. Only events that began recently count. Mark breaking feeds on the source.', 'cross-source-fact-check' ) . '</p><table class="form-table" role="presentation">';
		echo '<tr><th>' . esc_html__( 'Detection', 'cross-source-fact-check' ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $name ) . '[enabled]" value="1"' . checked( $s['enabled'], true, false ) . '> ' . esc_html__( 'on', 'cross-source-fact-check' ) . '</label></td></tr>';
		foreach ( self::breaking_numbers() as $key => $label ) {
			$min = Detector::settings( array( $key => PHP_INT_MIN ) )[ $key ];
			$max = Detector::settings( array( $key => PHP_INT_MAX ) )[ $key ];
			echo '<tr><th><label for="fc_breaking_' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><input type="number" id="fc_breaking_' . esc_attr( $key ) . '" name="' . esc_attr( $name . '[' . $key . ']' ) . '" min="' . (int) $min . '" max="' . (int) $max . '" value="' . (int) $s[ $key ] . '"></td></tr>';
		}
		echo '<tr><th><label for="fc_breaking_region">' . esc_html__( 'Region', 'cross-source-fact-check' ) . '</label></th><td><textarea id="fc_breaking_region" name="' . esc_attr( $name ) . '[region]" rows="8" cols="30">' . esc_textarea( $s['region'] ) . '</textarea><p class="description">' . esc_html__( 'Places, countries and institutions of your region, one per line; a trailing * matches any ending. Urgent events there (storms, power cuts, major emergencies …) become breaking news from the minimum number of outlets. Empty turns the rule off.', 'cross-source-fact-check' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Banner', 'cross-source-fact-check' ) . '</th><td><input type="hidden" name="' . esc_attr( Banner::AUTO_OPTION ) . '" value="0"><label><input type="checkbox" name="' . esc_attr( Banner::AUTO_OPTION ) . '" value="1"' . checked( (string) get_option( Banner::AUTO_OPTION, '1' ), '1', false ) . '> ' . esc_html__( 'show at the top of every page', 'cross-source-fact-check' ) . '</label><p class="description">' . esc_html__( 'Otherwise anywhere with the block "Breaking news" or the shortcode [factchecker_breaking].', 'cross-source-fact-check' ) . '</p></td></tr></table>';
	}

	/**
	 * Renders the page.
	 */
	public static function render(): void {
		echo '<div class="wrap">';
		Branding::heading( __( 'Settings', 'cross-source-fact-check' ) );
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		echo '<table class="form-table" role="presentation">';
		foreach ( self::numbers() as $option => [ $default, $min, $max, $label ] ) {
			echo '<tr><th><label for="' . esc_attr( $option ) . '">' . esc_html( $label ) . '</label></th><td><input type="number" id="' . esc_attr( $option ) . '" name="' . esc_attr( $option ) . '" min="' . (int) $min . '" max="' . (int) $max . '" value="' . (int) get_option( $option, $default ) . '"></td></tr>';
		}
		foreach ( self::switches() as $option => [ $default, $label ] ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td><input type="hidden" name="' . esc_attr( $option ) . '" value="0"><label><input type="checkbox" name="' . esc_attr( $option ) . '" value="1"' . checked( (bool) get_option( $option, $default ), true, false ) . '> ' . esc_html__( 'on', 'cross-source-fact-check' ) . '</label></td></tr>';
		}
		echo '</table><h2>' . esc_html__( 'Posts', 'cross-source-fact-check' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th>' . esc_html__( 'Publishing', 'cross-source-fact-check' ) . '</th><td>';
		foreach ( Publisher::modes() as $key => $label ) {
			echo '<label><input type="radio" name="' . esc_attr( Publisher::MODE_OPTION ) . '" value="' . esc_attr( $key ) . '"' . checked( Publisher::mode(), $key, false ) . '> ' . esc_html( $label ) . '</label><br>';
		}
		echo '</td></tr><tr><th><label for="fc_target_language">' . esc_html__( 'Language of posts', 'cross-source-fact-check' ) . '</label></th><td><select id="fc_target_language" name="' . esc_attr( Target::OPTION ) . '">';
		$chosen = Target::sanitize( get_option( Target::OPTION, '' ) );
		/* translators: %s: language of the WordPress site */
		echo '<option value=""' . selected( $chosen, '', false ) . '>' . esc_html( sprintf( __( 'Language of this site (%s)', 'cross-source-fact-check' ), Target::name( (string) get_locale() ) ) ) . '</option>';
		foreach ( Target::names() as $code => $name ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $chosen, $code, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Summary, claims, section names and labels of the posts are written in this language, whatever language the sources use. Quotes stay in their original language. Labels such as ratings are translated only for languages with a translation of this plugin (English and German); the AI text follows any language.', 'cross-source-fact-check' ) . '</p>';
		echo '</td></tr><tr><th>' . esc_html__( 'Featured image', 'cross-source-fact-check' ) . '</th><td>';
		foreach ( Images::modes() as $key => $label ) {
			echo '<label><input type="radio" name="' . esc_attr( Images::MODE_OPTION ) . '" value="' . esc_attr( $key ) . '"' . checked( Images::mode(), $key, false ) . '> ' . esc_html( $label ) . '</label><br>';
		}
		$state = Images::ai_ready()
			? sprintf( /* translators: %d: number */ __( 'AI images: ready, %d left today.', 'cross-source-fact-check' ), Images::ai_left() )
			: ( '' === \Factchecker\AI\Settings::get( \Factchecker\AI\OpenAI::class, 'api_key' ) ? __( 'AI images: not possible, no OpenAI key in the AI settings.', 'cross-source-fact-check' ) : __( 'AI images: daily limit reached or set to 0.', 'cross-source-fact-check' ) );
		$error = (array) get_option( Images::ERROR_OPTION, array() );
		if ( ! empty( $error['message'] ) ) {
			$state .= ' ' . sprintf( /* translators: 1: time, 2: message */ __( 'Last error (%1$s): %2$s', 'cross-source-fact-check' ), wp_date( 'j.n. H:i', (int) $error['at'] ), $error['message'] );
		}
		echo '<p><strong>' . esc_html( $state ) . '</strong></p>';
		echo '<p class="description">' . esc_html__( 'Source images are shown with credit; copyright stays with the owner, switch it off per source if needed. AI illustrations need an OpenAI key (AI settings), are marked as AI-generated in alt text and caption and never show real people or events. A featured image you set yourself is never replaced.', 'cross-source-fact-check' ) . '</p>';
		echo '</td></tr><tr><th>' . esc_html__( 'Length of posts', 'cross-source-fact-check' ) . '</th><td>';
		foreach ( Length::labels() as $key => $label ) {
			echo '<label><input type="radio" name="' . esc_attr( Length::OPTION ) . '" value="' . esc_attr( $key ) . '"' . checked( Length::level(), $key, false ) . '> ' . esc_html( $label ) . '</label><br>';
		}
		$overrides = '';
		foreach ( (array) get_option( Length::LANGUAGES_OPTION, array() ) as $code => $level ) {
			$overrides .= $code . '=' . $level . "\n";
		}
		echo '<p class="description">' . esc_html__( 'The word count is a guideline for the AI, not a hard limit. Longer texts only use statements from the sources and mark them with [Q1], [Q2] …', 'cross-source-fact-check' ) . '</p>';
		echo '<p><label for="fc_length_languages">' . esc_html__( 'Different length per language (one "code=level" per line, e.g. en=long)', 'cross-source-fact-check' ) . '</label><br><textarea id="fc_length_languages" name="' . esc_attr( Length::LANGUAGES_OPTION ) . '" rows="3" cols="20">' . esc_textarea( $overrides ) . '</textarea></p>';
		echo '</td></tr><tr><th><label for="fc_parent">' . esc_html__( 'Parent category', 'cross-source-fact-check' ) . '</label></th><td>';
		wp_dropdown_categories(
			array(
				'name'              => Categories::PARENT_OPTION,
				'id'                => 'fc_parent',
				'hide_empty'        => false,
				'hierarchical'      => true,
				'selected'          => Categories::parent(),
				'show_option_none'  => __( '– none –', 'cross-source-fact-check' ),
				'option_none_value' => 0,
			)
		);
		echo '<p class="description">' . esc_html__( 'All sections are children of this category.', 'cross-source-fact-check' ) . '</p></td></tr>';
		echo '<tr><th><label for="fc_ressorts">' . esc_html__( 'Sections', 'cross-source-fact-check' ) . '</label></th><td><textarea id="fc_ressorts" name="' . esc_attr( Categories::RESSORTS_OPTION ) . '" rows="9" cols="30">' . esc_textarea( implode( "\n", Categories::ressorts() ) ) . '</textarea><p class="description">' . esc_html__( 'One per line. The AI assigns each event to one of them and never adds new ones; "Other" is always included.', 'cross-source-fact-check' ) . '</p></td></tr>';
		echo '<tr><th><label for="fc_author">' . esc_html__( 'Author of posts', 'cross-source-fact-check' ) . '</label></th><td>';
		wp_dropdown_users(
			array(
				'name'             => Publisher::AUTHOR_OPTION,
				'id'               => 'fc_author',
				'selected'         => (int) get_option( Publisher::AUTHOR_OPTION, 0 ),
				'show_option_none' => __( 'first administrator', 'cross-source-fact-check' ),
				'capability'       => array( 'edit_posts' ),
			)
		);
		echo '</td></tr></table>';
		echo '<h2>' . esc_html__( 'Filters for all sources', 'cross-source-fact-check' ) . '</h2><table class="form-table" role="presentation"><tr><th><label for="fc_filter_rules">' . esc_html__( 'Rules', 'cross-source-fact-check' ) . '</label></th><td><textarea id="fc_filter_rules" name="factchecker_filter_rules" class="large-text code" rows="5">' . esc_textarea( (string) get_option( 'factchecker_filter_rules', '' ) ) . '</textarea>';
		SourcesAdmin::rules_help();
		echo '</td></tr></table>';
		self::render_breaking();
		submit_button();
		echo '</form><h2>' . esc_html__( 'External cron', 'cross-source-fact-check' ) . '</h2><p>' . esc_html__( 'This address starts a run, for example from a system cron or an uptime service. It contains a secret key.', 'cross-source-fact-check' ) . '</p>';
		echo '<p><code>' . esc_html( add_query_arg( 'key', Triggers::key(), rest_url( 'factchecker/v1/run' ) ) ) . '</code></p>';
		echo '<p>' . esc_html__( 'Or on the server:', 'cross-source-fact-check' ) . ' <code>wp factchecker run</code></p></div>';
	}
}
