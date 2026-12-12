<?php
/**
 * WP-CLI commands.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Export, import and search-replace with Doruva Migrate.
 */
class Cli {

	/**
	 * Print job progress.
	 *
	 * @param Job $job Job.
	 */
	public static function _tick( $job ) {
		static $last = '';
		if ( ! $job ) {
			return;
		}
		$line = sprintf( '%-10s %5.1f%%', $job->data['stage'], $job->data['progress'] );
		if ( $line !== $last ) {
			\WP_CLI::log( $line );
			$last = $line;
		}
	}

	/**
	 * Export the site to a .doruva archive.
	 *
	 * ## OPTIONS
	 *
	 * [--exclude=<list>]
	 * : Comma separated: media, themes, plugins, inactive-plugins, inactive-themes, spam, revisions, db, files (= database only), cache-off.
	 *
	 * [--exclude-paths=<list>]
	 * : Comma separated path patterns relative to wp-content.
	 *
	 * [--password=<password>]
	 * : Encrypt the archive.
	 *
	 * [--label=<label>]
	 * : Label shown in the backups list.
	 *
	 * [--include-core]
	 * : Also include WordPress core files (for the emergency restore script).
	 *
	 * ## EXAMPLES
	 *
	 *     wp doruva-migrate export --exclude=spam,revisions
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function export( $args, $assoc_args ) {
		$map  = array(
			'media'            => 'no_media',
			'themes'           => 'no_themes',
			'plugins'          => 'no_plugins',
			'inactive-plugins' => 'no_inactive_plugins',
			'inactive-themes'  => 'no_inactive_themes',
			'spam'             => 'no_spam',
			'revisions'        => 'no_revisions',
			'db'               => 'no_db',
			'files'            => 'db_only',
		);
		$opts = array( 'no_cache' => true );
		foreach ( array_filter( array_map( 'trim', explode( ',', (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'exclude', '' ) ) ) ) as $ex ) {
			if ( 'cache-off' === $ex ) {
				$opts['no_cache'] = false;
				continue;
			}
			if ( ! isset( $map[ $ex ] ) ) {
				\WP_CLI::error( "Unknown exclude value: $ex" );
			}
			$opts[ $map[ $ex ] ] = true;
		}
		$opts['exclude_paths'] = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'exclude-paths', '' );
		$opts['password']     = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'password', '' );
		$opts['label']        = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'label', '' );
		$opts['include_core'] = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'include-core', false );
		$mismatch = Environment::url_mismatch();
		if ( $mismatch ) {
			\WP_CLI::warning( sprintf( 'WP_HOME or WP_SITEURL is defined in wp-config.php: the database stores %s, this request uses %s. Both addresses are recorded in the archive and both will be replaced during the migration.', $mismatch[0], $mismatch[1] ) );
		}
		try {
			$job = Export_Job::start( $opts, 'cli' );
		} catch ( \Exception $e ) {
			\WP_CLI::error( html_entity_decode( $e->getMessage(), ENT_QUOTES ) );
		}
		$job = Runner::run( $job, 0, array( __CLASS__, '_tick' ) );
		if ( ! $job || 'done' !== $job->data['status'] ) {
			\WP_CLI::error( $job ? html_entity_decode( (string) $job->data['message'], ENT_QUOTES ) : 'Export failed.' );
		}
		$r = $job->data['result'];
		\WP_CLI::success( sprintf( 'Exported %s (%s, %d files, %d tables).', Storage::dir() . '/' . $r['name'], size_format( $r['size'] ), $r['files'], $r['tables'] ) );
	}

	/**
	 * Import a .doruva archive into this site.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Archive path, or the name of an archive in the backups folder.
	 *
	 * [--password=<password>]
	 * : Password of an encrypted archive.
	 *
	 * [--ignore-sql-errors]
	 * : Continue when single INSERT statements fail.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function import( $args, $assoc_args ) {
		$file = $args[0];
		$path = is_file( $file ) ? $file : Storage::path( $file );
		if ( ! $path ) {
			\WP_CLI::error( 'Archive not found.' );
		}
		$path = wp_normalize_path( realpath( $path ) );
		// Archives outside the backups folder are copied in first so the job can find them later.
		if ( 0 !== strpos( $path, wp_normalize_path( Storage::dir() ) . '/' ) ) {
			$name = Storage::unique_name( basename( $path ) );
			if ( ! copy( $path, Storage::dir() . '/' . $name ) ) {
				\WP_CLI::error( 'Could not copy the archive into the backups folder.' );
			}
			$path = Storage::dir() . '/' . $name;
		}
		try {
			$info = Import_Job::inspect( $path );
		} catch ( \Exception $e ) {
			\WP_CLI::error( html_entity_decode( $e->getMessage(), ENT_QUOTES ) );
		}
		if ( $info['errors'] ) {
			\WP_CLI::error( implode( ' ', $info['errors'] ) );
		}
		\WP_CLI::log( 'Source: ' . ( isset( $info['manifest']['site']['home'] ) ? $info['manifest']['site']['home'] : '?' ) . ' -> ' . home_url() );
		foreach ( $info['warnings'] as $w ) {
			\WP_CLI::warning( $w );
		}
		\WP_CLI::confirm( 'This will overwrite the database and files of this site. Continue?', $assoc_args );
		try {
			$job = Import_Job::start( $path, (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'password', '' ), array( 'ignore_errors' => (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'ignore-sql-errors', false ) ) );
		} catch ( \Exception $e ) {
			\WP_CLI::error( html_entity_decode( $e->getMessage(), ENT_QUOTES ) );
		}
		// Run up to the swap in this process.
		while ( $job && $job->is_running() && 'finalize' !== $job->data['stage'] ) {
			$job = Runner::step( $job );
			self::_tick( $job );
			$job = Job::load( $job->id );
		}
		if ( $job && $job->is_running() ) {
			// Finalize needs a fresh WordPress bootstrap on the new database.
			$cmd = sprintf( 'doruva-migrate finish-import %s', $job->id );
			$res = \WP_CLI::runcommand(
				$cmd,
				array(
					'launch'     => true,
					'return'     => 'all',
					'exit_error' => false,
				)
			);
			if ( $res->stdout ) {
				\WP_CLI::log( trim( $res->stdout ) );
			}
			$job = Job::load( $job->id );
		}
		if ( ! $job || 'done' !== $job->data['status'] ) {
			\WP_CLI::error( $job ? html_entity_decode( (string) $job->data['message'], ENT_QUOTES ) : 'Import failed.' );
		}
		$r = $job->data['result'];
		foreach ( $r['mapping'] as $m ) {
			\WP_CLI::log( '  ' . $m[0] . ' => ' . $m[1] );
		}
		foreach ( (array) $r['notes'] as $n ) {
			\WP_CLI::log( 'Note: ' . $n );
		}
		foreach ( (array) $job->data['warnings'] as $w ) {
			\WP_CLI::warning( $w );
		}
		if ( ! empty( $r['check'] ) ) {
			foreach ( (array) $r['check']['leftovers'] as $l ) {
				$where = array();
				foreach ( $l['counts'] as $col => $n ) {
					if ( $n ) {
						$where[] = "$col: $n";
					}
				}
				\WP_CLI::log( sprintf( 'Check: %s left in %d rows%s', $l['url'], $l['total'], $where ? ' (' . implode( ', ', $where ) . ')' : '' ) );
				if ( $l['total'] ) {
					\WP_CLI::warning( sprintf( 'Fix with: wp doruva-migrate search-replace %s %s', $l['url'], $l['replace'] ) );
				}
			}
			foreach ( (array) $r['check']['suggestions'] as $sg ) {
				\WP_CLI::warning( sprintf( '%s appears in %d post GUIDs but is not an address of the source site. Not changed; if it is an old address run: wp doruva-migrate search-replace %s %s', $sg['url'], $sg['count'], $sg['url'], $r['check']['home'] ) );
			}
		}
		\WP_CLI::success( sprintf( 'Imported. %d replacements in %d tables, %d files restored.', $r['replacements'], $r['tables'], $r['files'] ) );
	}

	/**
	 * Internal: finish an import in a fresh process.
	 *
	 * <id>
	 * : Job id.
	 *
	 * @subcommand finish-import
	 *
	 * @param array $args Args.
	 */
	public function finish_import( $args ) {
		$job = Job::load( $args[0] );
		if ( ! $job ) {
			\WP_CLI::error( 'Job not found.' );
		}
		$job = Runner::step( $job );
		self::_tick( $job );
	}

	/**
	 * List backups.
	 *
	 * [--format=<format>]
	 * : table, json, csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function list( $args, $assoc_args ) {
		$rows = array();
		foreach ( Storage::list_backups() as $b ) {
			$rows[] = array(
				'name'      => $b['name'],
				'date'      => wp_date( 'Y-m-d H:i', (int) $b['created'] ),
				'size'      => size_format( $b['size'] ),
				'label'     => $b['label'],
				'source'    => $b['source'],
				'encrypted' => $b['encrypted'] ? 'yes' : 'no',
				'trigger'   => $b['trigger'],
			);
		}
		\WP_CLI\Utils\format_items( \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' ), $rows, array( 'name', 'date', 'size', 'label', 'source', 'encrypted', 'trigger' ) );
	}

	/**
	 * Serialization-safe search and replace.
	 *
	 * ## OPTIONS
	 *
	 * <old>
	 * : Search.
	 *
	 * <new>
	 * : Replacement.
	 *
	 * [--dry-run]
	 * : Only count.
	 *
	 * [--exact]
	 * : Disable smart URL/path variants.
	 *
	 * [--tables=<list>]
	 * : Comma separated tables (default: all with the site prefix).
	 *
	 * @subcommand search-replace
	 *
	 * @param array $args       Args.
	 * @param array $assoc_args Assoc args.
	 */
	public function search_replace( $args, $assoc_args ) {
		$tables = array_filter( array_map( 'trim', explode( ',', (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'tables', '' ) ) ) );
		$dry    = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		try {
			$job = Replace_Job::start(
				array(
					array(
						'search'  => $args[0],
						'replace' => $args[1],
					),
				),
				$tables,
				$dry,
				! \WP_CLI\Utils\get_flag_value( $assoc_args, 'exact', false )
			);
		} catch ( \Exception $e ) {
			\WP_CLI::error( html_entity_decode( $e->getMessage(), ENT_QUOTES ) );
		}
		$job = Runner::run( $job );
		if ( ! $job || 'done' !== $job->data['status'] ) {
			\WP_CLI::error( $job ? $job->data['message'] : 'Failed.' );
		}
		$r    = $job->data['result'];
		$rows = array();
		foreach ( $r['report'] as $table => $cols ) {
			foreach ( $cols as $col => $n ) {
				$rows[] = array(
					'table'        => $table,
					'column'       => $col,
					'replacements' => $n,
				);
			}
		}
		if ( $rows ) {
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'table', 'column', 'replacements' ) );
		}
		\WP_CLI::success( sprintf( '%s%d replacements in %d rows (%d variants searched, %d skipped).', $dry ? 'Dry run: ' : '', $r['replacements'], $r['rows'], $r['variants'], $r['skipped'] ) );
	}
}
