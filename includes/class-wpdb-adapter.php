<?php
/**
 * $wpdb based database adapter.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Executes the engine's SQL through $wpdb.
 *
 * A backup/migration tool has to run arbitrary, dynamically generated SQL
 * (CREATE TABLE statements and multi-row INSERTs from the archive), so the
 * queries cannot go through $wpdb->prepare(). All values are escaped by
 * Sql::quote() / Sql::hex() and identifiers by Sql::ident().
 *
 * wpdb::query() checks every non-ASCII statement against the charset of the
 * table it writes to and refuses it when the table does not exist yet (CREATE
 * TABLE of a restored table) or when a value is not valid in that charset,
 * which would silently drop rows during a restore. While one of our own
 * statements runs, the core "pre_get_table_charset" filter reports "binary",
 * which is how wpdb is told that the statement must be sent unchanged. The
 * filter is removed right after the statement.
 *
 * On SQLite the driver of the SQLite Database Integration plugin is used for
 * the same reason when it is available.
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
	 * Charset reported to wpdb while our statements run.
	 *
	 * @return string
	 */
	public static function raw_charset() {
		return 'binary';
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
	 * Run a statement through $wpdb.
	 *
	 * @param string $sql     SQL.
	 * @param bool   $results Return rows.
	 * @return array|bool Rows, true, or false on error.
	 */
	private function wpdb_run( $sql, $results ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'pre_get_table_charset', array( __CLASS__, 'raw_charset' ), 999 );
		try {
			if ( $results ) {
				$out = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Generated migration SQL, escaped by Sql::quote() / Sql::ident().
				$out = $wpdb->last_error ? false : ( is_array( $out ) ? $out : array() );
			} else {
				$out = false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Generated migration SQL, escaped by Sql::quote() / Sql::ident().
			}
		} finally {
			remove_filter( 'pre_get_table_charset', array( __CLASS__, 'raw_charset' ), 999 );
			$wpdb->suppress_errors( $suppress );
		}
		if ( false === $out ) {
			$this->error = '' !== (string) $wpdb->last_error ? (string) $wpdb->last_error : __( 'The database rejected a statement.', 'doruva-migrate' );
		}
		return $out;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $sql SQL.
	 */
	public function query( $sql ) {
		$this->error = '';
		$driver      = $this->sqlite_driver();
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
		return $this->wpdb_run( $sql, false );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $sql SQL.
	 */
	public function get_results( $sql ) {
		$this->error = '';
		$driver      = $this->sqlite_driver();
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
		return $this->wpdb_run( $sql, true );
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
