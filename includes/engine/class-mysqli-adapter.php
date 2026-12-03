<?php
/**
 * mysqli database adapter (standalone restore script).
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Adapter over a mysqli connection.
 */
class Mysqli_Adapter implements Db_Adapter {

	/**
	 * Connection.
	 *
	 * @var \mysqli
	 */
	private $link;

	/**
	 * Constructor.
	 *
	 * @param \mysqli $link Connection.
	 */
	public function __construct( $link ) {
		$this->link = $link;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $sql SQL.
	 */
	public function query( $sql ) {
		try {
			return false !== mysqli_query( $this->link, $sql ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $sql SQL.
	 */
	public function get_results( $sql ) {
		try {
			$res = mysqli_query( $this->link, $sql ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
		} catch ( \Exception $e ) {
			return false;
		}
		if ( ! $res || true === $res ) {
			return false === $res ? false : array();
		}
		$rows = array();
		while ( $row = mysqli_fetch_assoc( $res ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, WordPress.DB.RestrictedFunctions.mysql_mysqli_fetch_assoc
			$rows[] = $row;
		}
		mysqli_free_result( $res ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_free_result
		return $rows;
	}

	/**
	 * {@inheritdoc}
	 */
	public function last_error() {
		return mysqli_error( $this->link ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_error
	}

	/**
	 * {@inheritdoc}
	 */
	public function engine() {
		return 'mysql';
	}
}
