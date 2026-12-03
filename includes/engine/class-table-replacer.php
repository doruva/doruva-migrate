<?php
/**
 * Database-wide, resumable search and replace.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text. They are never echoed as HTML: the REST layer returns them as JSON and the admin UI renders them with textContent.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Walks tables row by row and applies a Replacer to every text column.
 */
class Table_Replacer {

	const CHUNK = 500;

	/**
	 * Adapter.
	 *
	 * @var Db_Adapter
	 */
	private $db;

	/**
	 * Replacer.
	 *
	 * @var Replacer
	 */
	private $replacer;

	/**
	 * State.
	 *
	 * @var array
	 */
	private $state;

	/**
	 * Initial state.
	 *
	 * @param array $tables  Table names.
	 * @param bool  $dry_run Only count.
	 * @param array $labels  Optional map table => display name.
	 * @return array
	 */
	public static function initial_state( array $tables, $dry_run = false, array $labels = array() ) {
		return array(
			'tables'       => array_values( $tables ),
			'labels'       => $labels,
			'ti'           => 0,
			'meta'         => null,
			'last'         => null,
			'offset'       => 0,
			'dry_run'      => (bool) $dry_run,
			'report'       => array(),
			'rows_changed' => 0,
			'replacements' => 0,
			'skipped'      => 0,
			'rows_scanned' => 0,
		);
	}

	/**
	 * Constructor.
	 *
	 * @param Db_Adapter $db       Adapter.
	 * @param Replacer   $replacer Replacer.
	 * @param array      $state    State.
	 */
	public function __construct( Db_Adapter $db, Replacer $replacer, array $state ) {
		$this->db       = $db;
		$this->replacer = $replacer;
		$this->state    = $state;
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
	 * Progress 0..1.
	 *
	 * @return float
	 */
	public function progress() {
		$n = count( $this->state['tables'] );
		return $n ? min( 1, $this->state['ti'] / $n ) : 1.0;
	}

	/**
	 * Current table.
	 *
	 * @return string
	 */
	public function current_table() {
		return isset( $this->state['tables'][ $this->state['ti'] ] ) ? $this->state['tables'][ $this->state['ti'] ] : '';
	}

	/**
	 * Run until done or the deadline.
	 *
	 * @param float $deadline Deadline.
	 * @return bool Done.
	 * @throws \RuntimeException On database errors.
	 */
	public function run( $deadline ) {
		if ( $this->replacer->is_empty() ) {
			$this->state['ti'] = count( $this->state['tables'] );
			return true;
		}
		while ( $this->state['ti'] < count( $this->state['tables'] ) ) {
			$table = $this->state['tables'][ $this->state['ti'] ];
			if ( null === $this->state['meta'] ) {
				$this->state['meta']   = $this->table_meta( $table );
				$this->state['last']   = null;
				$this->state['offset'] = 0;
			}
			while ( $this->state['meta']['text'] && $this->chunk( $table ) ) {
				if ( microtime( true ) > $deadline ) {
					return false;
				}
			}
			++$this->state['ti'];
			$this->state['meta'] = null;
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		return $this->state['ti'] >= count( $this->state['tables'] );
	}

	/**
	 * Read table metadata.
	 *
	 * @param string $table Table.
	 * @return array
	 * @throws \RuntimeException On errors.
	 */
	private function table_meta( $table ) {
		$cols = $this->db->get_results( 'SHOW COLUMNS FROM ' . Sql::ident( $table ) );
		if ( false === $cols ) {
			throw new \RuntimeException( sprintf( 'Could not read the columns of table %s: %s', $table, $this->db->last_error() ) );
		}
		$meta = array(
			'all'    => array(),
			'text'   => array(),
			'pk'     => array(),
			'keyset' => false,
		);
		foreach ( $cols as $c ) {
			$extra = isset( $c['Extra'] ) ? strtoupper( (string) $c['Extra'] ) : '';
			if ( false !== strpos( $extra, 'GENERATED' ) ) {
				continue;
			}
			$meta['all'][] = $c['Field'];
			if ( Sql::is_text_type( $c['Type'] ) ) {
				$meta['text'][] = $c['Field'];
			}
			if ( isset( $c['Key'] ) && 'PRI' === $c['Key'] ) {
				$meta['pk'][] = array( $c['Field'], $c['Type'] );
			}
		}
		$meta['keyset'] = 1 === count( $meta['pk'] ) && Sql::is_int_type( $meta['pk'][0][1] );
		return $meta;
	}

	/**
	 * SQL LIKE pre-filter so only candidate rows are transferred.
	 *
	 * @param array $cols Text columns.
	 * @return string
	 */
	private function filter( array $cols ) {
		$needles = $this->replacer->needles();
		if ( ! $needles || count( $needles ) * count( $cols ) > 400 ) {
			return '';
		}
		$or = array();
		foreach ( $cols as $c ) {
			foreach ( $needles as $n ) {
				$or[] = Sql::ident( $c ) . ' LIKE ' . Sql::quote( '%' . Sql::like( $n ) . '%' );
			}
		}
		return '(' . implode( ' OR ', $or ) . ')';
	}

	/**
	 * Process one chunk.
	 *
	 * @param string $table Table.
	 * @return bool Whether more rows may follow.
	 * @throws \RuntimeException On errors.
	 */
	private function chunk( $table ) {
		$meta  = $this->state['meta'];
		$conds = array();
		$order = '';
		$keyed = $meta['keyset'];
		if ( $keyed ) {
			$pk     = $meta['pk'][0][0];
			$select = array_unique( array_merge( array( $pk ), $meta['text'] ) );
			if ( null !== $this->state['last'] ) {
				$conds[] = Sql::ident( $pk ) . ' > ' . (int) $this->state['last'];
			}
			$filter = 'mysql' === $this->db->engine() ? $this->filter( $meta['text'] ) : '';
			if ( $filter ) {
				$conds[] = $filter;
			}
			$order = ' ORDER BY ' . Sql::ident( $pk ) . ' ASC LIMIT ' . self::CHUNK;
		} else {
			// Composite or missing primary key: page over all rows so updates cannot shift pages.
			$select = $meta['pk'] ? array_unique( array_merge( array_column( $meta['pk'], 0 ), $meta['text'] ) ) : $meta['all'];
			if ( $meta['pk'] ) {
				$order = ' ORDER BY ' . implode( ', ', array_map( array( 'Doruva\\Migrate\\Sql', 'ident' ), array_column( $meta['pk'], 0 ) ) );
			}
			$order .= ' LIMIT ' . self::CHUNK . ' OFFSET ' . (int) $this->state['offset'];
		}
		$sql  = 'SELECT ' . implode( ', ', array_map( array( 'Doruva\\Migrate\\Sql', 'ident' ), $select ) ) . ' FROM ' . Sql::ident( $table )
			. ( $conds ? ' WHERE ' . implode( ' AND ', $conds ) : '' ) . $order;
		$rows = $this->db->get_results( $sql );
		if ( false === $rows ) {
			throw new \RuntimeException( sprintf( 'Could not read rows of table %s: %s', $table, $this->db->last_error() ) );
		}
		$label = isset( $this->state['labels'][ $table ] ) ? $this->state['labels'][ $table ] : $table;
		foreach ( $rows as $row ) {
			++$this->state['rows_scanned'];
			$set = array();
			foreach ( $meta['text'] as $col ) {
				if ( ! isset( $row[ $col ] ) || ! $this->replacer->matches( $row[ $col ] ) ) {
					continue;
				}
				$before_r = $this->replacer->replacements;
				$before_s = $this->replacer->skipped;
				$new      = $this->replacer->replace( $row[ $col ] );
				$count    = $this->replacer->replacements - $before_r;
				$this->state['skipped'] += $this->replacer->skipped - $before_s;
				if ( $new !== $row[ $col ] && $count > 0 ) {
					$set[ $col ] = $new;
					if ( ! isset( $this->state['report'][ $label ][ $col ] ) ) {
						$this->state['report'][ $label ][ $col ] = 0;
					}
					$this->state['report'][ $label ][ $col ] += $count;
					$this->state['replacements']             += $count;
				}
			}
			if ( ! $set ) {
				continue;
			}
			++$this->state['rows_changed'];
			if ( $this->state['dry_run'] ) {
				continue;
			}
			$assign = array();
			foreach ( $set as $col => $val ) {
				$assign[] = Sql::ident( $col ) . ' = ' . Sql::quote( $val );
			}
			$where = array();
			if ( $meta['pk'] ) {
				foreach ( array_column( $meta['pk'], 0 ) as $pkc ) {
					$where[] = Sql::ident( $pkc ) . ' = ' . Sql::quote( $row[ $pkc ] );
				}
			} else {
				foreach ( $meta['all'] as $c ) {
					$where[] = null === $row[ $c ] ? Sql::ident( $c ) . ' IS NULL' : Sql::ident( $c ) . ' = ' . Sql::quote( $row[ $c ] );
				}
			}
			if ( ! $this->db->query( 'UPDATE ' . Sql::ident( $table ) . ' SET ' . implode( ', ', $assign ) . ' WHERE ' . implode( ' AND ', $where ) ) ) {
				throw new \RuntimeException( sprintf( 'Could not update table %s: %s', $table, $this->db->last_error() ) );
			}
		}
		if ( $keyed ) {
			if ( $rows ) {
				$last                = end( $rows );
				$this->state['last'] = (int) $last[ $meta['pk'][0][0] ];
			}
		} else {
			$this->state['offset'] += count( $rows );
		}
		return count( $rows ) >= self::CHUNK;
	}
}
