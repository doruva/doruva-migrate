<?php
/**
 * Source URL discovery and post-migration checks.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Finds every address a site was written with and counts what is left after a replacement.
 *
 * - recover_source(): reads the stored home / siteurl of an imported options
 *   table, so archives whose manifest only knows the WP_HOME constant are
 *   still migrated completely.
 * - leftovers(): counts rows that still contain an old address.
 * - suggest_hosts(): frequent hosts in posts.guid that are not a known
 *   address (for example an old staging domain). Only suggested, never replaced.
 *
 * No WordPress dependencies (also used by the standalone restore script).
 */
class Url_Audit {

	/**
	 * Columns checked after a migration, by table suffix.
	 *
	 * @var array
	 */
	const COLUMNS = array(
		array( 'posts', 'post_content' ),
		array( 'posts', 'guid' ),
		array( 'postmeta', 'meta_value' ),
		array( 'options', 'option_value' ),
	);

	/**
	 * Add the stored home / siteurl of an imported options table to the source description.
	 *
	 * @param Db_Adapter $db            Database.
	 * @param string     $options_table Real name of the imported options table.
	 * @param array      $source        Source description (manifest "site").
	 * @return array array( source, list of URLs that were not known from the manifest ).
	 */
	public static function recover_source( Db_Adapter $db, $options_table, array $source ) {
		$known = array();
		foreach ( array( 'home', 'siteurl', 'home_db', 'siteurl_db' ) as $k ) {
			if ( ! empty( $source[ $k ] ) ) {
				$known[] = (string) $source[ $k ];
			}
		}
		if ( isset( $source['source_urls'] ) && is_array( $source['source_urls'] ) ) {
			$known = array_merge( $known, array_filter( $source['source_urls'], 'is_string' ) );
		} else {
			$source['source_urls'] = array();
		}
		$added = array();
		foreach ( array( 'home', 'siteurl' ) as $name ) {
			$rows  = $db->get_results( 'SELECT option_value FROM ' . Sql::ident( $options_table ) . ' WHERE option_name = ' . Sql::quote( $name ) . ' LIMIT 1' );
			$value = $rows ? rtrim( trim( (string) $rows[0]['option_value'] ), '/' ) : '';
			if ( '' === $value || ! Replace_Plan::split_url( $value ) ) {
				continue;
			}
			$is_new = true;
			foreach ( $known as $k ) {
				if ( Replace_Plan::same_url( $k, $value ) ) {
					$is_new = false;
					break;
				}
			}
			if ( empty( $source[ $name . '_db' ] ) ) {
				$source[ $name . '_db' ] = $value;
			} elseif ( $is_new ) {
				$source['source_urls'][] = $value;
			}
			if ( $is_new ) {
				$known[] = $value;
				$added[] = $value;
			}
		}
		$source['source_urls'] = Replace_Plan::unique_urls( $source['source_urls'] );
		return array( $source, $added );
	}

	/**
	 * Count rows that still contain an old address.
	 *
	 * @param Db_Adapter $db     Database.
	 * @param string     $prefix Table prefix of the migrated tables.
	 * @param array      $roots  Result of Replace_Plan::leftover_roots().
	 * @param array      $tables Optional map of final table name => real table name.
	 * @return array List of array( url, replace, counts => array( "table.column" => n ), total ).
	 */
	public static function leftovers( Db_Adapter $db, $prefix, array $roots, array $tables = array() ) {
		$out = array();
		foreach ( $roots as $root ) {
			$needles = array( self::needle( $root['needle'] ) );
			if ( false !== strpos( $needles[0], '/' ) ) {
				$needles[] = str_replace( '/', '\\/', $needles[0] );
			}
			$counts = array();
			$total  = 0;
			foreach ( self::COLUMNS as $c ) {
				$final = $prefix . $c[0];
				$table = isset( $tables[ $final ] ) ? $tables[ $final ] : $final;
				$or    = array();
				foreach ( $needles as $n ) {
					$or[] = Sql::ident( $c[1] ) . ' LIKE ' . Sql::quote( '%' . Sql::like( $n ) . '%' );
				}
				$where = '(' . implode( ' OR ', $or ) . ')';
				if ( 'options' === $c[0] ) {
					$where .= " AND option_name NOT IN ('home', 'siteurl')";
				}
				$rows = $db->get_results( 'SELECT COUNT(*) AS n FROM ' . Sql::ident( $table ) . ' WHERE ' . $where );
				$n    = $rows ? (int) reset( $rows[0] ) : 0;

				$counts[ $c[0] . '.' . $c[1] ] = $n;
				$total                        += $n;
			}
			$out[] = array(
				'url'     => $root['url'],
				'replace' => $root['replace'],
				'counts'  => $counts,
				'total'   => $total,
			);
		}
		return $out;
	}

	/**
	 * Hosts that occur often in posts.guid (attachment file URLs included) but are not a known address.
	 *
	 * @param Db_Adapter $db         Database.
	 * @param string     $posts      Real name of the posts table.
	 * @param array      $known_urls Every known source and target URL.
	 * @param int        $limit      Rows to inspect.
	 * @return array List of array( host, url, count, share ), most frequent first, at most 5.
	 */
	public static function suggest_hosts( Db_Adapter $db, $posts, array $known_urls, $limit = 20000 ) {
		$known = array();
		foreach ( $known_urls as $u ) {
			$s = Replace_Plan::split_url( (string) $u );
			if ( $s ) {
				$known[ self::bare_host( $s['host'] ) ] = true;
			}
		}
		$rows = $db->get_results( 'SELECT guid FROM ' . Sql::ident( $posts ) . " WHERE guid LIKE 'http%' ORDER BY ID DESC LIMIT " . max( 1, (int) $limit ) );
		$all  = 0;
		$hits = array();
		foreach ( (array) $rows as $r ) {
			$s = Replace_Plan::split_url( (string) $r['guid'] );
			if ( ! $s ) {
				continue;
			}
			++$all;
			$host = self::bare_host( $s['host'] );
			if ( isset( $known[ $host ] ) ) {
				continue;
			}
			if ( ! isset( $hits[ $host ] ) ) {
				$hits[ $host ] = array(
					'count'   => 0,
					'schemes' => array(),
					'host'    => $s['host'],
				);
			}
			++$hits[ $host ]['count'];
			$scheme = '' !== $s['scheme'] ? $s['scheme'] : 'http';

			$hits[ $host ]['schemes'][ $scheme ] = isset( $hits[ $host ]['schemes'][ $scheme ] ) ? $hits[ $host ]['schemes'][ $scheme ] + 1 : 1;
		}
		$out = array();
		foreach ( $hits as $h ) {
			$share = $all ? $h['count'] / $all : 0;
			if ( $h['count'] < 3 || $share < 0.01 ) {
				continue;
			}
			arsort( $h['schemes'] );
			$out[] = array(
				'host'  => $h['host'],
				'url'   => key( $h['schemes'] ) . '://' . $h['host'],
				'count' => $h['count'],
				'share' => round( $share * 100, 1 ),
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['count'] - $a['count'];
			}
		);
		return array_slice( $out, 0, 5 );
	}

	/**
	 * Host without "www." for comparisons.
	 *
	 * @param string $host Host[:port].
	 * @return string
	 */
	private static function bare_host( $host ) {
		$host = strtolower( (string) $host );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Count needle: host[:port][/path] without a leading "www." so both spellings are counted.
	 *
	 * @param string $rest Host and path.
	 * @return string
	 */
	private static function needle( $rest ) {
		return 0 === strpos( $rest, 'www.' ) ? substr( $rest, 4 ) : $rest;
	}
}
