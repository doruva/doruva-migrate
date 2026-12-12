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
		$urls    = self::db_urls( (string) content_url(), (string) $uploads['baseurl'] );
		return array(
			'home'                => get_option( 'home' ),
			'siteurl'             => get_option( 'siteurl' ),
			'home_db'             => $urls['home_db'],
			'siteurl_db'          => $urls['siteurl_db'],
			'source_urls'         => $urls['source_urls'],
			'abspath'             => ABSPATH,
			'content_dir'         => WP_CONTENT_DIR,
			'content_url'         => content_url(),
			'content_url_db'      => $urls['content_url_db'],
			'uploads_dir'         => $uploads['basedir'],
			'uploads_url'         => $uploads['baseurl'],
			'uploads_url_db'      => $urls['uploads_url_db'],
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
	 * An option exactly as stored in the database.
	 *
	 * get_option( 'home' ) and get_option( 'siteurl' ) are filtered by
	 * _config_wp_home() / _config_wp_siteurl() when WP_HOME / WP_SITEURL are
	 * defined, so they return the address of the current request on sites
	 * that build those constants dynamically (Docker, reverse proxies,
	 * tunnels, Local, Bedrock). The content still contains the stored value.
	 *
	 * @param string $name Option name.
	 * @return string Empty string when the row does not exist.
	 */
	public static function raw_option( $name ) {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The unfiltered stored value is needed on purpose.
		return null === $value ? '' : untrailingslashit( (string) $value );
	}

	/**
	 * Stored (unfiltered) URLs and every distinct root URL of this site.
	 *
	 * @param string $content_url content_url().
	 * @param string $uploads_url Upload base URL.
	 * @return array home_db, siteurl_db, content_url_db, uploads_url_db, source_urls.
	 */
	public static function db_urls( $content_url, $uploads_url ) {
		$home    = untrailingslashit( (string) get_option( 'home' ) );
		$siteurl = untrailingslashit( (string) get_option( 'siteurl' ) );
		$home_db = self::raw_option( 'home' );
		$site_db = self::raw_option( 'siteurl' );
		$home_db = '' !== $home_db ? $home_db : $home;
		$site_db = '' !== $site_db ? $site_db : $siteurl;
		$aliases = array(
			array( $siteurl, $site_db ),
			array( $home, $home_db ),
		);
		return array(
			'home_db'        => $home_db,
			'siteurl_db'     => $site_db,
			'content_url_db' => Replace_Plan::rebase( $content_url, $aliases ),
			'uploads_url_db' => Replace_Plan::rebase( $uploads_url, $aliases ),
			'source_urls'    => Replace_Plan::unique_urls( array( $home, $siteurl, $home_db, $site_db ) ),
		);
	}

	/**
	 * Whether the stored home / site URL differ from the ones in use (WP_HOME / WP_SITEURL).
	 *
	 * @return array|null array( stored, current ) or null when they match.
	 */
	public static function url_mismatch() {
		$pairs = array(
			array( self::raw_option( 'home' ), untrailingslashit( (string) get_option( 'home' ) ) ),
			array( self::raw_option( 'siteurl' ), untrailingslashit( (string) get_option( 'siteurl' ) ) ),
		);
		foreach ( $pairs as $p ) {
			if ( '' !== $p[0] && '' !== $p[1] && ! Replace_Plan::same_url( $p[0], $p[1] ) ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * The subset used to build the replacement plan.
	 *
	 * @param array $site Site description.
	 * @return array
	 */
	public static function plan_keys( array $site ) {
		$keys = array( 'home', 'siteurl', 'uploads_url', 'content_url', 'uploads_dir', 'content_dir', 'abspath', 'home_db', 'siteurl_db', 'uploads_url_db', 'content_url_db' );
		$out  = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = isset( $site[ $k ] ) ? (string) $site[ $k ] : '';
		}
		$out['source_urls'] = isset( $site['source_urls'] ) && is_array( $site['source_urls'] ) ? array_values( array_filter( $site['source_urls'], 'is_string' ) ) : array();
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
