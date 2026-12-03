<?php
/**
 * Standalone find & replace job.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Database search & replace with dry-run.
 */
class Replace_Job {

	/**
	 * Build replacement pairs from user input.
	 *
	 * In "smart" mode, a pair that looks like a URL generates every URL variant
	 * (http/https, //, www, JSON escaped, URL encoded) and a pair that looks
	 * like an absolute path generates every path variant.
	 *
	 * @param array $raw   List of search/replace arrays.
	 * @param bool  $smart Smart mode.
	 * @return array
	 */
	public static function build_pairs( array $raw, $smart = true ) {
		$pairs = array();
		foreach ( $raw as $pair ) {
			if ( ! is_array( $pair ) ) {
				continue;
			}
			$s = isset( $pair['search'] ) ? (string) $pair['search'] : ( isset( $pair[0] ) ? (string) $pair[0] : '' );
			$r = isset( $pair['replace'] ) ? (string) $pair['replace'] : ( isset( $pair[1] ) ? (string) $pair[1] : '' );
			if ( '' === $s || $s === $r ) {
				continue;
			}
			$is_url  = preg_match( '#^(https?:)?//[^/\s]+#i', $s ) && preg_match( '#^(https?:)?//[^/\s]+#i', $r );
			$is_path = preg_match( '#^([a-zA-Z]:[\\\\/]|/)[^\s]{3,}$#', $s ) && preg_match( '#^([a-zA-Z]:[\\\\/]|/)#', $r );
			if ( $smart && $is_url ) {
				$pairs = array_merge( $pairs, Replace_Plan::url_pairs( $s, $r ) );
			} elseif ( $smart && $is_path ) {
				$pairs = array_merge( $pairs, Replace_Plan::path_pairs( $s, $r ) );
			} else {
				$pairs[] = array( $s, $r, false );
			}
		}
		return $pairs;
	}

	/**
	 * Start.
	 *
	 * @param array $raw_pairs Pairs.
	 * @param array $tables    Tables.
	 * @param bool  $dry_run   Dry run.
	 * @param bool  $smart     Smart mode.
	 * @param bool  $ci        Case-insensitive.
	 * @return Job
	 * @throws \RuntimeException On invalid input.
	 */
	public static function start( array $raw_pairs, array $tables, $dry_run = true, $smart = true, $ci = false ) {
		global $wpdb;
		$pairs = self::build_pairs( $raw_pairs, $smart );
		if ( ! $pairs ) {
			throw new \RuntimeException( esc_html( __( 'Enter at least one search value that differs from its replacement.', 'doruva-migrate' ) ) );
		}
		$adapter = new Wpdb_Adapter();
		$valid   = $adapter->tables_with_prefix( $wpdb->prefix );
		$tables  = $tables ? array_values( array_intersect( $valid, $tables ) ) : $valid;
		if ( ! $tables ) {
			throw new \RuntimeException( esc_html( __( 'Select at least one table.', 'doruva-migrate' ) ) );
		}
		Job::cleanup_old();
		return Job::create(
			'replace',
			array(
				'stage'   => 'replace',
				'pairs'   => $pairs,
				'ci'      => (bool) $ci,
				'replace' => Table_Replacer::initial_state( $tables, $dry_run ),
				'dry_run' => (bool) $dry_run,
			)
		);
	}

	/**
	 * Step.
	 *
	 * @param Job $job Job.
	 */
	public static function step( Job $job ) {
		$deadline = microtime( true ) + Environment::step_seconds();
		$replacer = new Replacer( $job->data['pairs'], ! empty( $job->data['ci'] ) );
		$tr       = new Table_Replacer( new Wpdb_Adapter(), $replacer, $job->data['replace'] );
		$done     = $tr->run( $deadline );
		$state    = $tr->state();

		$job->data['replace']  = $state;
		$job->data['progress'] = 100 * $tr->progress();
		$job->data['stats']    = array(
			'table'        => $tr->current_table(),
			'replacements' => $state['replacements'],
			'rows'         => $state['rows_changed'],
			'scanned'      => $state['rows_scanned'],
		);
		if ( $done ) {
			if ( ! $job->data['dry_run'] ) {
				wp_cache_flush();
			}
			$job->data['status']   = 'done';
			$job->data['stage']    = 'done';
			$job->data['progress'] = 100;
			$job->data['result']   = array(
				'dry_run'      => $job->data['dry_run'],
				'replacements' => $state['replacements'],
				'rows'         => $state['rows_changed'],
				'scanned'      => $state['rows_scanned'],
				'skipped'      => $state['skipped'],
				'tables'       => count( $state['report'] ),
				'report'       => $state['report'],
				'variants'     => count( $job->data['pairs'] ),
			);
		}
		$job->save();
	}
}
