<?php
/**
 * Plugin Name:       Doruva Migrate
 * Plugin URI:        https://doruva.com/en/products/wordpress-plugins/doruva-migrate/
 * Description:       Backup and one-click migration for WordPress. Export the whole site into a single streamable archive, import it anywhere and let the smart URL and path replacement do the rest.
 * Version:           1.0.4
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Doruva
 * Author URI:        https://doruva.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       doruva-migrate
 * Domain Path:       /languages
 *
 * @package Doruva\Migrate
 */

defined( 'ABSPATH' ) || exit;

define( 'DORUVA_MIG_VERSION', '1.0.4' );
define( 'DORUVA_MIG_FILE', __FILE__ );
define( 'DORUVA_MIG_DIR', plugin_dir_path( __FILE__ ) );
define( 'DORUVA_MIG_URL', plugin_dir_url( __FILE__ ) );
define( 'DORUVA_MIG_BASENAME', plugin_basename( __FILE__ ) );

spl_autoload_register(
	static function ( $class_name ) {
		$ns = 'Doruva\\Migrate\\';
		if ( 0 !== strpos( $class_name, $ns ) ) {
			return;
		}
		$short = strtolower( str_replace( '_', '-', substr( $class_name, strlen( $ns ) ) ) );
		$dirs  = array( DORUVA_MIG_DIR . 'includes/', DORUVA_MIG_DIR . 'includes/engine/' );
		foreach ( $dirs as $dir ) {
			foreach ( array( 'class-', 'interface-' ) as $kind ) {
				$file = $dir . $kind . $short . '.php';
				if ( is_readable( $file ) ) {
					require_once $file;
					return;
				}
			}
		}
	}
);

register_activation_hook( __FILE__, array( 'Doruva\\Migrate\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Doruva\\Migrate\\Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Doruva\\Migrate\\Plugin', 'instance' ) );

/*
 * Bundled translations (Turkish) for just-in-time loading. Language packs
 * from wordpress.org in wp-content/languages take precedence when present.
 */
add_filter(
	'lang_dir_for_domain',
	static function ( $path, $domain ) {
		if ( 'doruva-migrate' === $domain && ! $path ) {
			return DORUVA_MIG_DIR . 'languages/';
		}
		return $path;
	},
	10,
	2
);
add_action(
	'init',
	static function () {
		// WordPress < 6.6 has no lang_dir_for_domain filter.
		if ( version_compare( get_bloginfo( 'version' ), '6.6', '<' ) && ! is_textdomain_loaded( 'doruva-migrate' ) ) {
			load_textdomain( 'doruva-migrate', DORUVA_MIG_DIR . 'languages/doruva-migrate-' . determine_locale() . '.mo' );
		}
	}
);
