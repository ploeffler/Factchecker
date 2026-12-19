<?php
/**
 * Backend page "Factchecker › Einstellungen": run interval, triggers,
 * grouping and check limits, retention, cron URL.
 *
 * @package Factchecker
 */

namespace Factchecker\Admin;

use Factchecker\Check\CheckStage;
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
		echo '</table>';
		submit_button();
		echo '</form><h2>' . esc_html__( 'Externer Cron', 'factchecker' ) . '</h2><p>' . esc_html__( 'Diese Adresse startet einen Lauf, z. B. per System-Cron oder Uptime-Dienst. Sie enthält einen geheimen Schlüssel.', 'factchecker' ) . '</p>';
		echo '<p><code>' . esc_html( add_query_arg( 'key', Triggers::key(), rest_url( 'factchecker/v1/run' ) ) ) . '</code></p>';
		echo '<p>' . esc_html__( 'Alternativ auf dem Server:', 'factchecker' ) . ' <code>wp factchecker run</code></p></div>';
	}
}
