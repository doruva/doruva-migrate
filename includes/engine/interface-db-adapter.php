<?php
/**
 * Minimal database adapter used by the engine.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Database adapter. Implemented with $wpdb inside WordPress and with mysqli in
 * the standalone restore script.
 */
interface Db_Adapter {

	/**
	 * Run a statement.
	 *
	 * @param string $sql SQL.
	 * @return bool
	 */
	public function query( $sql );

	/**
	 * Fetch rows as associative arrays.
	 *
	 * @param string $sql SQL.
	 * @return array|false
	 */
	public function get_results( $sql );

	/**
	 * Last error message.
	 *
	 * @return string
	 */
	public function last_error();

	/**
	 * Engine: "mysql" or "sqlite".
	 *
	 * @return string
	 */
	public function engine();
}
