<?php
/**
 * $wpdb based database adapter.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Executes the engine's SQL through the active WordPress database connection.
 *
 * A backup/migration tool has to run arbitrary, dynamically generated SQL
 * (CREATE TABLE statements and multi-row INSERTs from the archive), so the
 * queries cannot go through $wpdb->prepare(). All values are escaped by
 * Sql::quote() / Sql::hex() and identifiers by Sql::ident().
 *
 * On MySQL the underlying mysqli link is used directly because wpdb::query()
 * rejects any statement containing bytes that are not valid in the table
 * charset, which would silently drop rows during a restore. On SQLite the
 * driver of the SQLite Database Integration plugin is used for the same
 * reason when it is available.
 */
class Wpdb_Adapter implements Db_Adapter {

	/**
	 * Last error.
	 *
	 * @var string
	 */
	private $error = '';

	/**
	 * Engine cache.
	 *
	 * @var string|null
	 */
	private static $engine = null;

	/**
	 * Detect the database engine.
	 *
	 * @return string "mysql" or "sqlite".
	 */
	public static function detect_engine() {
		if ( null === self::$engine ) {
			global $wpdb;
			$is_sqlite = ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE )
				|| ( defined( 'DATABASE_TYPE' ) && 'sqlite' === DATABASE_TYPE )
				|| ( class_exists( 'WP_SQLite_DB', false ) && $wpdb instanceof \WP_SQLite_DB );
			self::$engine = $is_sqlite ? 'sqlite' : 'mysql';
		}
		return self::$engine;
	}

	/**
	 * {@inheritdoc}
	 */
	public function engine() {
		return self::detect_engine();
	}

	/**
	 * Native mysqli link when available.
	 *
	 * @return \mysqli|null
	 */
	private function mysqli() {
		global $wpdb;
		if ( 'mysql' !== $this->engine() ) {
			return null;
		}
		$dbh = $wpdb->dbh;
		return ( $dbh instanceof \mysqli ) ? $dbh : null;
	}

	/**
	 * SQLite driver when available.
	 *
	 * @return object|null
	 */
	private function sqlite_driver() {
		global $wpdb;
		if ( 'sqlite' !== $this->engine() || ! method_exists( $wpdb, 'get_driver' ) ) {
			return null;
		}
		try {
			$driver = $wpdb->get_driver();
		} catch ( \Throwable $e ) {
			return null;
		}
		return ( is_object( $driver ) && method_exists( $driver, 'query' ) && class_exists( 'PDO', false ) ) ? $driver : null;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $sql SQL.
	 */
	public function query( $sql ) {
		global $wpdb;
		$this->error = '';
		$link        = $this->mysqli();
		if ( $link ) {
			try {
				$ok = mysqli_query( $link, $sql ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
			} catch ( \Throwable $e ) {
				$this->error = $e->getMessage();
				return false;
			}
			if ( false === $ok ) {
				$this->error = mysqli_error( $link ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_error
				return false;
			}
			if ( $ok instanceof \mysqli_result ) {
				mysqli_free_result( $ok ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_free_result
			}
			return true;
		}
		$driver = $this->sqlite_driver();
		if ( $driver ) {
			try {
				$stmt = $driver->query( $sql );
				if ( is_object( $stmt ) && method_exists( $stmt, 'closeCursor' ) ) {
					$stmt->closeCursor();
				}
				return true;
			} catch ( \Throwable $e ) {
				$this->error = $e->getMessage();
				return false;
			}
		}
		$res = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( false === $res ) {
			$this->error = $wpdb->last_error;
			return false;
		}
		return true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $sql SQL.
	 */
	public function get_results( $sql ) {
		global $wpdb;
		$this->error = '';
		$link        = $this->mysqli();
		if ( $link ) {
			try {
				$res = mysqli_query( $link, $sql ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
			} catch ( \Throwable $e ) {
				$this->error = $e->getMessage();
				return false;
			}
			if ( false === $res ) {
				$this->error = mysqli_error( $link ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_error
				return false;
			}
			if ( true === $res ) {
				return array();
			}
			$rows = mysqli_fetch_all( $res, MYSQLI_ASSOC ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_fetch_all
			mysqli_free_result( $res ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_free_result
			return $rows;
		}
		$driver = $this->sqlite_driver();
		if ( $driver ) {
			try {
				$stmt = $driver->query( $sql, constant( 'PDO::FETCH_ASSOC' ) );
				if ( ! is_object( $stmt ) ) {
					return array();
				}
				$rows = $stmt->fetchAll( constant( 'PDO::FETCH_ASSOC' ) );
				return is_array( $rows ) ? $rows : array();
			} catch ( \Throwable $e ) {
				$this->error = $e->getMessage();
				return false;
			}
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( $wpdb->last_error ) {
			$this->error = $wpdb->last_error;
			return false;
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * {@inheritdoc}
	 */
	public function last_error() {
		return $this->error;
	}

	/**
	 * List the base tables that start with a prefix.
	 *
	 * @param string $prefix Prefix.
	 * @return array
	 */
	public function tables_with_prefix( $prefix ) {
		$rows   = $this->get_results( 'mysql' === $this->engine() ? 'SHOW FULL TABLES' : 'SHOW TABLES' );
		$tables = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$vals = array_values( $row );
				$name = (string) $vals[0];
				if ( isset( $vals[1] ) && 'VIEW' === strtoupper( (string) $vals[1] ) ) {
					continue;
				}
				if ( '' !== $prefix && 0 === strpos( $name, $prefix ) ) {
					$tables[] = $name;
				}
			}
		}
		sort( $tables );
		return $tables;
	}

	/**
	 * Database server version string.
	 *
	 * @return string
	 */
	public function server_version() {
		global $wpdb;
		if ( 'sqlite' === $this->engine() ) {
			return class_exists( 'SQLite3' ) ? 'SQLite ' . \SQLite3::version()['versionString'] : 'SQLite';
		}
		$v = $wpdb->db_server_info();
		return is_string( $v ) ? $v : (string) $wpdb->db_version();
	}
}
