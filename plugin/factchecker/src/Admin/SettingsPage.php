<?php
/**
 * Backend page "Factchecker › Einstellungen": run interval, triggers,
 * grouping and check limits, retention, cron URL.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

use Factchecker\Check\CheckStage;
use Factchecker\Publish\Categories;
use Factchecker\Publish\Publisher;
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
			'factchecker_interval_minutes'   => array( 15, 1, 1440, __( 'Lauf alle so vielen Minuten (Seitenaufruf-Auslöser und Docker-Cron)', 'factchecker' ) ),
			'factchecker_fetch_batch'        => array( 20, 1, 500, __( 'Höchstens so viele Feeds je Lauf', 'factchecker' ) ),
			'factchecker_fulltext_per_run'   => array( 12, 0, 100, __( 'Höchstens so viele Artikelseiten je Lauf laden', 'factchecker' ) ),
			'factchecker_group_window_hours' => array( 48, 6, 336, __( 'Gruppierungsfenster in Stunden', 'factchecker' ) ),
			'factchecker_pair_max'           => array( 40, 0, 200, __( 'Höchstens so viele KI-Grenzfälle je Lauf', 'factchecker' ) ),
			'factchecker_retention_days'     => array( 14, 1, 365, __( 'Meldungen ohne Beitrag nach so vielen Tagen löschen', 'factchecker' ) ),
			Publisher::THRESHOLD_OPTION      => array( 2, 1, 10, __( 'Beitrag ab so vielen Medien (amtlich bestätigte Ereignisse immer)', 'factchecker' ) ),
		) + CheckStage::settings();
	}

	/**
	 * Checkbox settings: option => default, label.
	 *
	 * @return array<string,array{0:bool,1:string}>
	 */
	public static function switches(): array {
		return array(
			'factchecker_trigger_on_visit' => array( true, __( 'Seitenaufrufe im Frontend und Backend stoßen einen fälligen Lauf an', 'factchecker' ) ),
			'factchecker_pair_judge'       => array( true, __( 'Grenzfälle der Gruppierung vom Sprachmodell entscheiden lassen', 'factchecker' ) ),
		);
	}

	/**
	 * Adds the page.
	 */
	public static function menu(): void {
		add_submenu_page( EventsPage::SLUG, __( 'Einstellungen', 'factchecker' ), __( 'Einstellungen', 'factchecker' ), 'manage_options', self::SLUG, array( self::class, 'render' ) );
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
	 * Renders the page.
	 */
	public static function render(): void {
		echo '<div class="wrap"><h1>' . esc_html__( 'Einstellungen', 'factchecker' ) . '</h1><form method="post" action="options.php">';
		settings_fields( self::GROUP );
		echo '<table class="form-table" role="presentation">';
		foreach ( self::numbers() as $option => [ $default, $min, $max, $label ] ) {
			echo '<tr><th><label for="' . esc_attr( $option ) . '">' . esc_html( $label ) . '</label></th><td><input type="number" id="' . esc_attr( $option ) . '" name="' . esc_attr( $option ) . '" min="' . (int) $min . '" max="' . (int) $max . '" value="' . (int) get_option( $option, $default ) . '"></td></tr>';
		}
		foreach ( self::switches() as $option => [ $default, $label ] ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td><input type="hidden" name="' . esc_attr( $option ) . '" value="0"><label><input type="checkbox" name="' . esc_attr( $option ) . '" value="1"' . checked( (bool) get_option( $option, $default ), true, false ) . '> ' . esc_html__( 'an', 'factchecker' ) . '</label></td></tr>';
		}
		echo '</table><h2>' . esc_html__( 'Beiträge', 'factchecker' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th>' . esc_html__( 'Veröffentlichung', 'factchecker' ) . '</th><td>';
		foreach ( Publisher::modes() as $key => $label ) {
			echo '<label><input type="radio" name="' . esc_attr( Publisher::MODE_OPTION ) . '" value="' . esc_attr( $key ) . '"' . checked( Publisher::mode(), $key, false ) . '> ' . esc_html( $label ) . '</label><br>';
		}
		echo '</td></tr><tr><th><label for="fc_parent">' . esc_html__( 'Mutterkategorie', 'factchecker' ) . '</label></th><td>';
		wp_dropdown_categories(
			array(
				'name'              => Categories::PARENT_OPTION,
				'id'                => 'fc_parent',
				'hide_empty'        => false,
				'hierarchical'      => true,
				'selected'          => Categories::parent(),
				'show_option_none'  => __( '– keine –', 'factchecker' ),
				'option_none_value' => 0,
			)
		);
		echo '<p class="description">' . esc_html__( 'Alle Ressorts liegen unter dieser Kategorie.', 'factchecker' ) . '</p></td></tr>';
		echo '<tr><th><label for="fc_ressorts">' . esc_html__( 'Ressorts', 'factchecker' ) . '</label></th><td><textarea id="fc_ressorts" name="' . esc_attr( Categories::RESSORTS_OPTION ) . '" rows="9" cols="30">' . esc_textarea( implode( "\n", Categories::ressorts() ) ) . '</textarea><p class="description">' . esc_html__( 'Eines je Zeile. Die KI ordnet jedes Ereignis einem davon zu und legt keine neuen an; „Sonstiges“ ist immer dabei.', 'factchecker' ) . '</p></td></tr>';
		echo '<tr><th><label for="fc_author">' . esc_html__( 'Autor der Beiträge', 'factchecker' ) . '</label></th><td>';
		wp_dropdown_users(
			array(
				'name'             => Publisher::AUTHOR_OPTION,
				'id'               => 'fc_author',
				'selected'         => (int) get_option( Publisher::AUTHOR_OPTION, 0 ),
				'show_option_none' => __( 'erster Administrator', 'factchecker' ),
				'capability'       => array( 'edit_posts' ),
			)
		);
		echo '</td></tr></table>';
		submit_button();
		echo '</form><h2>' . esc_html__( 'Externer Cron', 'factchecker' ) . '</h2><p>' . esc_html__( 'Diese Adresse startet einen Lauf, z. B. per System-Cron oder Uptime-Dienst. Sie enthält einen geheimen Schlüssel.', 'factchecker' ) . '</p>';
		echo '<p><code>' . esc_html( add_query_arg( 'key', Triggers::key(), rest_url( 'factchecker/v1/run' ) ) ) . '</code></p>';
		echo '<p>' . esc_html__( 'Alternativ auf dem Server:', 'factchecker' ) . ' <code>wp factchecker run</code></p></div>';
	}
}
