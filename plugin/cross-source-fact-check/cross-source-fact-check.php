<?php
/**
 * Plugin Name:       Cross-Source Fact Check
 * Plugin URI:        https://github.com/ploeffler/Factchecker
 * Description:       Collects news from any number of RSS feeds, groups the reports into events and checks each event across sources with AI.
 * Version:           2.2.1
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            ploeffler
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       cross-source-fact-check
 * Domain Path:       /languages
 *
 * @package Factchecker
 */

defined( 'ABSPATH' ) || exit;

define( 'FACTCHECKER_VERSION', '2.2.1' );
define( 'FACTCHECKER_API_VERSION', '1.0.0' ); // Interface for other plugins, see docs/api.md.
define( 'FACTCHECKER_FILE', __FILE__ );
define( 'FACTCHECKER_DIR', plugin_dir_path( __FILE__ ) );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Factchecker\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$relative = str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) );
		$file     = FACTCHECKER_DIR . 'src/' . $relative . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( \Factchecker\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Factchecker\Plugin::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \Factchecker\Plugin::class, 'boot' ) );
