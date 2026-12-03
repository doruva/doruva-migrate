<?php
/**
 * Chunked, resumable SQL import into temporary tables.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text. They are never echoed as HTML: the REST layer returns them as JSON and the admin UI renders them with textContent.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Executes a Doruva SQL dump line by line.
 *
 * Every table name is rewritten from the source prefix to the target prefix
 * and, when a temporary prefix is given, into a temporary table, so the live
 * site keeps working until all data is in place and swap() is called.
 */
class Sql_Importer {

	/**
	 * Adapter.
	 *
	 * @var Db_Adapter
	 */
	private $db;

	/**
	 * State.
	 *
	 * @var array
	 */
	private $state;

	/**
	 * Options.
	 *
	 * @var array
	 */
	private $opts;

	/**
	 * Initial state.
	 *
	 * @param array $opts src_prefix, dst_prefix, tmp_prefix, collations (array|null), ignore_errors (bool).
	 * @return array
	 */
	public static function initial_state( array $opts ) {
		return array(
			'opts'       => $opts,
			'offset'     => 0,
			'statements' => 0,
			'tables'     => array(),
			'ddl'        => array(),
			'errors'     => array(),
			'error_count' => 0,
		);
	}

	/**
	 * Constructor.
	 *
	 * @param Db_Adapter $db    Adapter.
	 * @param array      $state State.
	 */
	public function __construct( Db_Adapter $db, array $state ) {
		$this->db    = $db;
		$this->state = $state;
		$this->opts  = $state['opts'];
	}

	/**
	 * State.
	 *
	 * @return array
	 */
	public function state() {
		return $this->state;
	}

	/**
	 * Final table name for a source table.
	 *
	 * @param string $name Source name.
	 * @return string
	 */
	public function final_name( $name ) {
		$src = (string) $this->opts['src_prefix'];
		if ( '' !== $src && 0 === strpos( $name, $src ) ) {
			return $this->opts['dst_prefix'] . substr( $name, strlen( $src ) );
		}
		return $name;
	}

	/**
	 * Temporary name for a final table name.
	 *
	 * @param string $final Final name.
	 * @return string
	 */
	public function temp_name( $final ) {
		if ( empty( $this->opts['tmp_prefix'] ) ) {
			return $final;
		}
		$t = $this->opts['tmp_prefix'] . $final;
		if ( strlen( $t ) > 64 ) {
			$t = $this->opts['tmp_prefix'] . substr( md5( $final ), 0, 24 );
		}
		return $t;
	}

	/**
	 * Prepare the session.
	 */
	private function session() {
		if ( 'mysql' === $this->db->engine() ) {
			$this->db->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
			$this->db->query( 'SET FOREIGN_KEY_CHECKS = 0' );
			$this->db->query( 'SET UNIQUE_CHECKS = 0' );
		}
	}

	/**
	 * Fix collations / charsets the target server does not know.
	 *
	 * @param string $ddl CREATE TABLE statement.
	 * @return string
	 */
	private function fix_collations( $ddl ) {
		$known = isset( $this->opts['collations'] ) ? $this->opts['collations'] : null;
		if ( ! is_array( $known ) || ! $known ) {
			return $ddl;
		}
		$known = array_flip( array_map( 'strtolower', $known ) );
		if ( ! isset( $known['utf8mb3_general_ci'] ) ) {
			$ddl = preg_replace( '/\butf8mb3\b/i', 'utf8', $ddl );
		}
		return preg_replace_callback(
			'/\b(COLLATE\s*=?\s*)([a-z0-9_]+)/i',
			static function ( $m ) use ( $known ) {
				$c = strtolower( $m[2] );
				if ( isset( $known[ $c ] ) ) {
					return $m[0];
				}
				$charset = strtok( $c, '_' );
				foreach ( array( $charset . '_unicode_520_ci', $charset . '_unicode_ci', $charset . '_general_ci', 'utf8mb4_unicode_ci', 'utf8_general_ci' ) as $alt ) {
					if ( isset( $known[ $alt ] ) ) {
						return $m[1] . $alt;
					}
				}
				return $m[0];
			},
			$ddl
		);
	}

	/**
	 * Transform a statement: table names, constraints, collations.
	 *
	 * Only the statements written by Sql_Dumper are accepted (DROP TABLE IF
	 * EXISTS, CREATE TABLE and INSERT INTO ... VALUES), and only for tables
	 * that carry the site's table prefix, so a modified dump cannot touch
	 * other tables or run other statements.
	 *
	 * @param string $sql Statement.
	 * @return string
	 * @throws \RuntimeException On statements that a Doruva dump never contains.
	 */
	public function transform( $sql ) {
		if ( ! preg_match( '/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO)\s+`((?:[^`]|``)+)`/', $sql, $m ) ) {
			throw new \RuntimeException( 'The database dump contains an unexpected statement: ' . substr( $sql, 0, 80 ) );
		}
		$name  = str_replace( '``', '`', $m[2] );
		$final = $this->final_name( $name );
		$rest  = substr( $sql, strlen( $m[0] ) );
		$ok    = 0 === strpos( $final, (string) $this->opts['dst_prefix'] );
		if ( $ok && 'DROP TABLE IF EXISTS' === $m[1] ) {
			$ok = ';' === trim( $rest );
		} elseif ( $ok && 'CREATE TABLE' === $m[1] ) {
			$ok = (bool) preg_match( '/^\s*\(/', $rest );
		} elseif ( $ok ) {
			$ok = (bool) preg_match( '/^\s*\(\s*`(?:[^`]|``)+`(?:\s*,\s*`(?:[^`]|``)+`)*\s*\)\s*VALUES\s*\(/', $rest );
		}
		if ( ! $ok ) {
			throw new \RuntimeException( 'The database dump contains an unexpected statement: ' . substr( $sql, 0, 80 ) );
		}
		$temp  = $this->temp_name( $final );
		$sql   = $m[1] . ' ' . Sql::ident( $temp ) . substr( $sql, strlen( $m[0] ) );
		if ( 'CREATE TABLE' === $m[1] ) {
			$sql = preg_replace( '/CONSTRAINT\s+`(?:[^`]|``)+`\s+FOREIGN KEY/i', 'FOREIGN KEY', $sql );
			$src = preg_quote( (string) $this->opts['src_prefix'], '/' );
			if ( '' !== $src ) {
				$self = $this;
				$sql  = preg_replace_callback(
					'/REFERENCES\s+`((?:[^`]|``)+)`/i',
					static function ( $r ) use ( $self ) {
						return 'REFERENCES ' . Sql::ident( $self->temp_name( $self->final_name( str_replace( '``', '`', $r[1] ) ) ) );
					},
					$sql
				);
			}
			$sql = $this->fix_collations( $sql );

			$this->state['tables'][ $final ] = $temp;
			$this->state['ddl'][ $final ]    = 'CREATE TABLE ' . Sql::ident( $final ) . substr( $sql, strlen( 'CREATE TABLE ' . Sql::ident( $temp ) ) );
		}
		return $sql;
	}

	/**
	 * Import from a dump file until done or the deadline.
	 *
	 * @param string $file     Dump file.
	 * @param float  $deadline Deadline.
	 * @return bool Done.
	 * @throws \RuntimeException On errors.
	 */
	public function run( $file, $deadline ) {
		$fh = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $fh ) {
			throw new \RuntimeException( 'Could not open the database dump.' );
		}
		$this->session();
		fseek( $fh, $this->state['offset'] );
		$done = false;
		while ( true ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				$done = true;
				break;
			}
			$next = ftell( $fh );
			$sql  = rtrim( $line, "\r\n" );
			if ( '' !== $sql && 0 !== strpos( $sql, '--' ) && 0 !== strpos( $sql, '/*' ) ) {
				if ( ';' !== substr( $sql, -1 ) ) {
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					throw new \RuntimeException( 'The database dump is truncated or corrupted (incomplete statement).' );
				}
				try {
					$sql = $this->transform( $sql );
				} catch ( \RuntimeException $e ) {
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					throw $e;
				}
				if ( null !== $sql && ! $this->db->query( $sql ) ) {
					$err = $this->db->last_error();
					++$this->state['error_count'];
					if ( count( $this->state['errors'] ) < 20 ) {
						$this->state['errors'][] = $err . ' [' . substr( $sql, 0, 160 ) . ']';
					}
					$is_ddl = 0 === strpos( $sql, 'CREATE' ) || 0 === strpos( $sql, 'DROP' );
					if ( $is_ddl || empty( $this->opts['ignore_errors'] ) ) {
						fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						throw new \RuntimeException( 'Database error: ' . $err . ' — ' . substr( $sql, 0, 200 ) );
					}
				}
				++$this->state['statements'];
			}
			$this->state['offset'] = $next;
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $done;
	}

	/**
	 * Drop all temporary tables (cleanup after failure or cancel).
	 */
	public function drop_temp_tables() {
		if ( empty( $this->opts['tmp_prefix'] ) ) {
			return;
		}
		foreach ( $this->state['tables'] as $temp ) {
			$this->db->query( 'DROP TABLE IF EXISTS ' . Sql::ident( $temp ) );
		}
	}

	/**
	 * Replace the live tables by the imported temporary tables.
	 *
	 * MySQL: one atomic RENAME TABLE statement. SQLite (no RENAME TABLE in the
	 * integration driver): recreate and copy inside a transaction.
	 *
	 * @param array $existing Existing live table names.
	 * @return void
	 * @throws \RuntimeException On errors.
	 */
	public function swap( array $existing ) {
		if ( empty( $this->opts['tmp_prefix'] ) ) {
			return;
		}
		$this->session();
		$existing = array_flip( $existing );
		if ( 'mysql' === $this->db->engine() ) {
			$old_prefix = 'dmo' . substr( md5( $this->opts['tmp_prefix'] ), 0, 5 ) . '_';
			$parts      = array();
			$olds       = array();
			foreach ( $this->state['tables'] as $final => $temp ) {
				if ( isset( $existing[ $final ] ) ) {
					$old = $old_prefix . $final;
					if ( strlen( $old ) > 64 ) {
						$old = $old_prefix . substr( md5( $final ), 0, 24 );
					}
					$this->db->query( 'DROP TABLE IF EXISTS ' . Sql::ident( $old ) );
					$parts[] = Sql::ident( $final ) . ' TO ' . Sql::ident( $old );
					$olds[]  = $old;
				}
				$parts[] = Sql::ident( $temp ) . ' TO ' . Sql::ident( $final );
			}
			if ( $parts && ! $this->db->query( 'RENAME TABLE ' . implode( ', ', $parts ) ) ) {
				throw new \RuntimeException( 'Could not activate the imported tables: ' . $this->db->last_error() );
			}
			foreach ( $olds as $old ) {
				$this->db->query( 'DROP TABLE IF EXISTS ' . Sql::ident( $old ) );
			}
			return;
		}

		// SQLite.
		$this->db->query( 'START TRANSACTION' );
		foreach ( $this->state['tables'] as $final => $temp ) {
			$ok = $this->db->query( 'DROP TABLE IF EXISTS ' . Sql::ident( $final ) )
				&& $this->db->query( $this->state['ddl'][ $final ] )
				&& $this->db->query( 'INSERT INTO ' . Sql::ident( $final ) . ' SELECT * FROM ' . Sql::ident( $temp ) );
			if ( ! $ok ) {
				$err = $this->db->last_error();
				$this->db->query( 'ROLLBACK' );
				throw new \RuntimeException( 'Could not activate the imported tables: ' . $err );
			}
		}
		$this->db->query( 'COMMIT' );
		foreach ( $this->state['tables'] as $temp ) {
			$this->db->query( 'DROP TABLE IF EXISTS ' . Sql::ident( $temp ) );
		}
	}
}
