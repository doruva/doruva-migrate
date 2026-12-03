<?php
/**
 * Chunked, resumable SQL dump.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text. They are never echoed as HTML: the REST layer returns them as JSON and the admin UI renders them with textContent.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Dumps tables as one statement per line:
 *
 *   DROP TABLE IF EXISTS `t`;
 *   CREATE TABLE `t` (...);
 *   INSERT INTO `t` (`a`,`b`) VALUES (...),(...);
 *
 * Newlines inside values are escaped, so every line is a complete statement.
 * Rows are read in chunks using the primary key (keyset pagination) when it
 * is a single integer column, otherwise with ordered LIMIT/OFFSET.
 */
class Sql_Dumper {

	const STATEMENT_BYTES = 524288;
	const MAX_CHUNK_BYTES = 8388608;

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
	 * Output callback, receives a string.
	 *
	 * @var callable
	 */
	private $write;

	/**
	 * Optional export-time replacer.
	 *
	 * @var Replacer|null
	 */
	private $replacer;

	/**
	 * Build an initial state.
	 *
	 * @param array $tables List of array( 'name' => table, 'where' => SQL condition or '' ).
	 * @return array
	 */
	public static function initial_state( array $tables ) {
		return array(
			'tables'    => array_values( $tables ),
			'ti'        => 0,
			'phase'     => 'ddl',
			'meta'      => null,
			'last'      => null,
			'offset'    => 0,
			'chunk'     => 1000,
			'rows'      => 0,
			'rows_done' => 0,
			'bytes'     => 0,
		);
	}

	/**
	 * Constructor.
	 *
	 * @param Db_Adapter    $db       Adapter.
	 * @param array         $state    State.
	 * @param callable      $write    Writer.
	 * @param Replacer|null $replacer Replacer applied to values.
	 */
	public function __construct( Db_Adapter $db, array $state, $write, $replacer = null ) {
		$this->db       = $db;
		$this->state    = $state;
		$this->write    = $write;
		$this->replacer = ( $replacer && ! $replacer->is_empty() ) ? $replacer : null;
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
	 * Output a line.
	 *
	 * @param string $line Statement.
	 */
	private function out( $line ) {
		$this->state['bytes'] += strlen( $line ) + 1;
		call_user_func( $this->write, $line . "\n" );
	}

	/**
	 * Progress of the current table, 0..1 per table.
	 *
	 * @return float
	 */
	public function progress() {
		$n = count( $this->state['tables'] );
		if ( ! $n ) {
			return 1.0;
		}
		$part = 0;
		if ( $this->state['rows'] > 0 ) {
			$part = min( 1, $this->state['rows_done'] / $this->state['rows'] );
		}
		return min( 1, ( $this->state['ti'] + $part ) / $n );
	}

	/**
	 * Name of the table being dumped.
	 *
	 * @return string
	 */
	public function current_table() {
		return isset( $this->state['tables'][ $this->state['ti'] ] ) ? $this->state['tables'][ $this->state['ti'] ]['name'] : '';
	}

	/**
	 * Run until done or the deadline.
	 *
	 * @param float $deadline Deadline.
	 * @return bool Done.
	 * @throws \RuntimeException On database errors.
	 */
	public function run( $deadline ) {
		if ( 0 === $this->state['ti'] && 'ddl' === $this->state['phase'] && 0 === $this->state['bytes'] ) {
			$this->out( '-- Doruva Migrate SQL dump. One statement per line.' );
		}
		while ( $this->state['ti'] < count( $this->state['tables'] ) ) {
			$table = $this->state['tables'][ $this->state['ti'] ];
			if ( 'ddl' === $this->state['phase'] ) {
				$this->dump_ddl( $table['name'] );
				$this->state['phase']     = 'data';
				$this->state['last']      = null;
				$this->state['offset']    = 0;
				$this->state['rows_done'] = 0;
				$this->state['chunk']     = 1000;
			}
			while ( true ) {
				$more = $this->dump_chunk( $table );
				if ( ! $more ) {
					break;
				}
				if ( microtime( true ) > $deadline ) {
					return false;
				}
			}
			++$this->state['ti'];
			$this->state['phase'] = 'ddl';
			$this->state['meta']  = null;
			if ( microtime( true ) > $deadline ) {
				return $this->state['ti'] >= count( $this->state['tables'] );
			}
		}
		return true;
	}

	/**
	 * Dump the table structure.
	 *
	 * @param string $name Table.
	 * @throws \RuntimeException On errors.
	 */
	private function dump_ddl( $name ) {
		$rows = $this->db->get_results( 'SHOW CREATE TABLE ' . Sql::ident( $name ) );
		if ( ! $rows ) {
			throw new \RuntimeException( sprintf( 'Could not read the structure of table %s: %s', $name, $this->db->last_error() ) );
		}
		$row = $rows[0];
		$ddl = isset( $row['Create Table'] ) ? $row['Create Table'] : (string) end( $row );
		$ddl = trim( preg_replace( '/\s*[\r\n]+\s*/', ' ', $ddl ) );
		$ddl = rtrim( $ddl, ';' );
		$this->out( 'DROP TABLE IF EXISTS ' . Sql::ident( $name ) . ';' );
		$this->out( $ddl . ';' );

		$cols = $this->db->get_results( 'SHOW COLUMNS FROM ' . Sql::ident( $name ) );
		if ( ! is_array( $cols ) || ! $cols ) {
			throw new \RuntimeException( sprintf( 'Could not read the columns of table %s: %s', $name, $this->db->last_error() ) );
		}
		$meta = array(
			'cols'   => array(),
			'binary' => array(),
			'pk'     => array(),
			'keyset' => false,
		);
		foreach ( $cols as $c ) {
			$extra = isset( $c['Extra'] ) ? strtoupper( (string) $c['Extra'] ) : '';
			if ( false !== strpos( $extra, 'GENERATED' ) ) {
				continue;
			}
			$meta['cols'][]   = $c['Field'];
			$meta['binary'][] = Sql::is_binary_type( $c['Type'] );
			if ( isset( $c['Key'] ) && 'PRI' === $c['Key'] ) {
				$meta['pk'][] = array( $c['Field'], $c['Type'] );
			}
		}
		$meta['keyset'] = 1 === count( $meta['pk'] ) && Sql::is_int_type( $meta['pk'][0][1] );

		$table = $this->state['tables'][ $this->state['ti'] ];
		$where = ! empty( $table['where'] ) ? ' WHERE ' . $table['where'] : '';
		$cnt   = $this->db->get_results( 'SELECT COUNT(*) AS c FROM ' . Sql::ident( $name ) . $where );
		if ( false === $cnt && $where ) {
			// The filter may not apply to this engine; dump everything instead.
			$this->state['tables'][ $this->state['ti'] ]['where'] = '';
			$cnt = $this->db->get_results( 'SELECT COUNT(*) AS c FROM ' . Sql::ident( $name ) );
		}
		$this->state['rows'] = $cnt ? (int) $cnt[0]['c'] : 0;
		$this->state['meta'] = $meta;
	}

	/**
	 * Dump one chunk of rows.
	 *
	 * @param array $table Table definition.
	 * @return bool Whether more rows may follow.
	 * @throws \RuntimeException On errors.
	 */
	private function dump_chunk( array $table ) {
		$meta  = $this->state['meta'];
		$table = $this->state['tables'][ $this->state['ti'] ];
		$name  = $table['name'];
		$cols  = $meta['cols'];
		if ( ! $cols ) {
			return false;
		}
		$conds = array();
		if ( ! empty( $table['where'] ) ) {
			$conds[] = '(' . $table['where'] . ')';
		}
		$order = '';
		if ( $meta['keyset'] ) {
			$pk = $meta['pk'][0][0];
			if ( null !== $this->state['last'] ) {
				$conds[] = Sql::ident( $pk ) . ' > ' . (int) $this->state['last'];
			}
			$order = ' ORDER BY ' . Sql::ident( $pk ) . ' ASC';
			$limit = ' LIMIT ' . (int) $this->state['chunk'];
		} else {
			if ( $meta['pk'] ) {
				$order = ' ORDER BY ' . implode( ', ', array_map( array( 'Doruva\\Migrate\\Sql', 'ident' ), array_column( $meta['pk'], 0 ) ) );
			}
			$limit = ' LIMIT ' . (int) $this->state['chunk'] . ' OFFSET ' . (int) $this->state['offset'];
		}
		$sql  = 'SELECT ' . implode( ', ', array_map( array( 'Doruva\\Migrate\\Sql', 'ident' ), $cols ) ) . ' FROM ' . Sql::ident( $name )
			. ( $conds ? ' WHERE ' . implode( ' AND ', $conds ) : '' ) . $order . $limit;
		$rows = $this->db->get_results( $sql );
		if ( false === $rows ) {
			throw new \RuntimeException( sprintf( 'Could not read rows of table %s: %s', $name, $this->db->last_error() ) );
		}
		if ( ! $rows ) {
			return false;
		}

		$head   = 'INSERT INTO ' . Sql::ident( $name ) . ' (' . implode( ', ', array_map( array( 'Doruva\\Migrate\\Sql', 'ident' ), $cols ) ) . ') VALUES ';
		$values = array();
		$size   = 0;
		$bytes  = 0;
		foreach ( $rows as $row ) {
			$tuple = array();
			$i     = 0;
			foreach ( $cols as $col ) {
				$v = array_key_exists( $col, $row ) ? $row[ $col ] : null;
				if ( $meta['binary'][ $i ] ) {
					$tuple[] = Sql::hex( $v );
				} else {
					if ( $this->replacer && null !== $v ) {
						$v = $this->replacer->replace( $v );
					}
					$tuple[] = Sql::quote( $v );
				}
				++$i;
			}
			$t        = '(' . implode( ',', $tuple ) . ')';
			$values[] = $t;
			$size    += strlen( $t ) + 1;
			$bytes   += strlen( $t );
			if ( $size >= self::STATEMENT_BYTES ) {
				$this->out( $head . implode( ',', $values ) . ';' );
				$values = array();
				$size   = 0;
			}
		}
		if ( $values ) {
			$this->out( $head . implode( ',', $values ) . ';' );
		}

		$requested                 = (int) $this->state['chunk'];
		$n                         = count( $rows );
		$this->state['rows_done'] += $n;
		if ( $meta['keyset'] ) {
			$last                 = end( $rows );
			$this->state['last']  = (int) $last[ $meta['pk'][0][0] ];
		} else {
			$this->state['offset'] += $n;
		}
		// Adapt the chunk size to the row size.
		if ( $bytes > self::MAX_CHUNK_BYTES && $this->state['chunk'] > 10 ) {
			$this->state['chunk'] = max( 10, (int) floor( $this->state['chunk'] / 2 ) );
		} elseif ( $bytes < self::MAX_CHUNK_BYTES / 4 && $this->state['chunk'] < 5000 ) {
			$this->state['chunk'] = min( 5000, $this->state['chunk'] * 2 );
		}
		return $n >= $requested;
	}
}
