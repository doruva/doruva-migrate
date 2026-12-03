<?php
/**
 * Information about the current site and server.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Site environment description (used for manifests and replacement plans).
 */
class Environment {

	/**
	 * Describe the current site.
	 *
	 * @return array
	 */
	public static function site() {
		global $wpdb, $wp_version, $wp_db_version;
		$uploads = wp_get_upload_dir();
		$adapter = new Wpdb_Adapter();
		$theme   = wp_get_theme();
		return array(
			'home'                => get_option( 'home' ),
			'siteurl'             => get_option( 'siteurl' ),
			'abspath'             => ABSPATH,
			'content_dir'         => WP_CONTENT_DIR,
			'content_url'         => content_url(),
			'uploads_dir'         => $uploads['basedir'],
			'uploads_url'         => $uploads['baseurl'],
			'plugins_dir'         => WP_PLUGIN_DIR,
			'table_prefix'        => $wpdb->prefix,
			'wp_version'          => $wp_version,
			'db_version'          => (int) get_option( 'db_version' ),
			'core_db_version'     => (int) $wp_db_version,
			'php_version'         => PHP_VERSION,
			'db_engine'           => $adapter->engine(),
			'db_server'           => $adapter->server_version(),
			'charset'             => $wpdb->charset,
			'collate'             => $wpdb->collate,
			'multisite'           => is_multisite(),
			'active_plugins'      => array_values( (array) get_option( 'active_plugins', array() ) ),
			'stylesheet'          => get_stylesheet(),
			'template'            => get_template(),
			'theme_name'          => $theme->get( 'Name' ),
			'permalink_structure' => (string) get_option( 'permalink_structure' ),
			'blogname'            => get_option( 'blogname' ),
			'plugin_version'      => DORUVA_MIG_VERSION,
			'os'                  => PHP_OS_FAMILY,
		);
	}

	/**
	 * The subset used to build the replacement plan.
	 *
	 * @param array $site Site description.
	 * @return array
	 */
	public static function plan_keys( array $site ) {
		$keys = array( 'home', 'siteurl', 'uploads_url', 'content_url', 'uploads_dir', 'content_dir', 'abspath' );
		$out  = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = isset( $site[ $k ] ) ? (string) $site[ $k ] : '';
		}
		return $out;
	}

	/**
	 * Size of a PHP ini value in bytes.
	 *
	 * @param string $key Ini key.
	 * @return int
	 */
	public static function ini_bytes( $key ) {
		$v = ini_get( $key );
		return false === $v ? 0 : (int) wp_convert_hr_to_bytes( $v );
	}

	/**
	 * Seconds of work per step.
	 *
	 * @return int
	 */
	public static function step_seconds() {
		$settings = Settings::get();
		$seconds  = isset( $settings['step_seconds'] ) ? (int) $settings['step_seconds'] : 8;
		$max      = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$seconds = min( $seconds, max( 2, (int) floor( $max * 0.5 ) ) );
		}
		/**
		 * Filters the time budget of one step in seconds.
		 *
		 * @param int $seconds Seconds.
		 */
		return max( 2, min( 25, (int) apply_filters( 'doruva_mig_step_seconds', $seconds ) ) );
	}

	/**
	 * Raise limits for a step.
	 */
	public static function raise_limits() {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Long running backup step.
		}
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
	}

	/**
	 * Supported collations on MySQL (null on SQLite).
	 *
	 * @return array|null
	 */
	public static function collations() {
		$adapter = new Wpdb_Adapter();
		if ( 'mysql' !== $adapter->engine() ) {
			return null;
		}
		$rows = $adapter->get_results( 'SHOW COLLATION' );
		if ( ! $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$out[] = isset( $r['Collation'] ) ? $r['Collation'] : reset( $r );
		}
		return $out;
	}

	/**
	 * Estimated database size in bytes.
	 *
	 * @return int
	 */
	public static function database_size() {
		global $wpdb;
		$adapter = new Wpdb_Adapter();
		if ( 'sqlite' === $adapter->engine() ) {
			if ( defined( 'FQDB' ) && is_file( FQDB ) ) {
				return (int) filesize( FQDB );
			}
			return 0;
		}
		$rows = $adapter->get_results( 'SHOW TABLE STATUS LIKE ' . Sql::quote( Sql::like( $wpdb->prefix ) . '%' ) );
		$size = 0;
		foreach ( (array) $rows as $r ) {
			$size += (int) $r['Data_length'];
		}
		return $size;
	}
}
