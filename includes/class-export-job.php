<?php
/**
 * Export job.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a .doruva archive in resumable steps:
 * init -> scan -> database -> files -> finalize -> done.
 */
class Export_Job {

	/**
	 * Boolean export flags.
	 *
	 * @var array
	 */
	const FLAGS = array( 'no_db', 'db_only', 'no_media', 'no_themes', 'no_inactive_themes', 'no_plugins', 'no_inactive_plugins', 'no_spam', 'no_revisions', 'no_cache', 'include_core' );

	/**
	 * Folders of other backup tools that are never exported.
	 *
	 * @var array
	 */
	const FOREIGN_BACKUP_DIRS = array( 'ai1wm-backups', 'updraft', 'backups-dup-lite', 'backups-dup-pro', 'wpvividbackups', 'backwpup-temp', 'backup-db', 'backups', 'upgrade', 'upgrade-temp-backup' );

	/**
	 * Cache folders skipped when "no_cache" is set (default).
	 *
	 * @var array
	 */
	const CACHE_DIRS = array( 'cache', 'et-cache', 'litespeed', 'wpo-cache', 'w3tc-cache', 'wflogs', 'breeze-config', 'autoptimize' );

	/**
	 * Names skipped everywhere.
	 *
	 * @var array
	 */
	const SKIP_NAMES = array( '.git', '.svn', '.hg', 'node_modules', '.DS_Store', 'Thumbs.db', '.idea', '.vscode' );

	/**
	 * Sanitize export options.
	 *
	 * @param array $in Raw options.
	 * @return array
	 */
	public static function sanitize_options( array $in ) {
		$out = array();
		foreach ( self::FLAGS as $flag ) {
			$out[ $flag ] = ! empty( $in[ $flag ] ) && 'false' !== $in[ $flag ];
		}
		if ( ! array_key_exists( 'no_cache', $in ) ) {
			$out['no_cache'] = true;
		}
		if ( $out['db_only'] ) {
			$out['no_db'] = false;
		}
		$exclude = isset( $in['exclude_paths'] ) ? ( is_array( $in['exclude_paths'] ) ? implode( "\n", $in['exclude_paths'] ) : (string) $in['exclude_paths'] ) : '';
		$lines   = array();
		foreach ( preg_split( '/[\r\n,]+/', $exclude ) as $line ) {
			$line = trim( sanitize_text_field( $line ) );
			$line = ltrim( str_replace( '\\', '/', $line ), '/' );
			if ( '' !== $line && false === strpos( $line, '..' ) ) {
				$lines[] = $line;
			}
		}
		$out['exclude_paths'] = array_slice( array_values( array_unique( $lines ) ), 0, 100 );
		$pairs          = array();
		if ( ! empty( $in['replace'] ) && is_array( $in['replace'] ) ) {
			foreach ( $in['replace'] as $pair ) {
				if ( ! is_array( $pair ) ) {
					continue;
				}
				$s = isset( $pair['search'] ) ? (string) wp_unslash( $pair['search'] ) : ( isset( $pair[0] ) ? (string) $pair[0] : '' );
				$r = isset( $pair['replace'] ) ? (string) wp_unslash( $pair['replace'] ) : ( isset( $pair[1] ) ? (string) $pair[1] : '' );
				if ( '' !== $s && $s !== $r ) {
					$pairs[] = array( $s, $r );
				}
			}
		}
		$out['replace']  = array_slice( $pairs, 0, 50 );
		$out['password'] = isset( $in['password'] ) ? (string) $in['password'] : '';
		$out['label']    = isset( $in['label'] ) ? sanitize_text_field( (string) $in['label'] ) : '';
		$out['notes']    = isset( $in['notes'] ) ? sanitize_textarea_field( (string) $in['notes'] ) : '';
		return $out;
	}

	/**
	 * Start an export.
	 *
	 * @param array  $options Raw options.
	 * @param string $trigger manual|scheduled|cli.
	 * @return Job
	 * @throws \RuntimeException When the site cannot be exported.
	 */
	public static function start( array $options, $trigger = 'manual' ) {
		if ( is_multisite() ) {
			throw new \RuntimeException( esc_html( __( 'Multisite networks are not supported by Doruva Migrate 1.0.', 'doruva-migrate' ) ) );
		}
		$opts = self::sanitize_options( $options );
		if ( '' !== $opts['password'] && ! Crypto::available() ) {
			throw new \RuntimeException( esc_html( __( 'Encryption needs the OpenSSL PHP extension, which is not available on this server.', 'doruva-migrate' ) ) );
		}
		Job::cleanup_old();
		$password = $opts['password'];
		unset( $opts['password'] );
		$job = Job::create(
			'export',
			array(
				'options' => $opts,
				'trigger' => $trigger,
				'stage'   => 'init',
			)
		);
		if ( '' !== $password ) {
			$salt                       = random_bytes( 16 );
			$job->data['enc_salt']      = bin2hex( $salt );
			$job->data['enc_key']       = bin2hex( Crypto::derive_key( $password, $salt ) );
			$job->data['options']['encrypted'] = true;
		}
		$job->save();
		return $job;
	}

	/**
	 * Binary key of the job or null.
	 *
	 * @param Job $job Job.
	 * @return string|null
	 */
	private static function key( Job $job ) {
		return ! empty( $job->data['enc_key'] ) ? hex2bin( $job->data['enc_key'] ) : null;
	}

	/**
	 * Run one step.
	 *
	 * @param Job $job Job.
	 */
	public static function step( Job $job ) {
		$deadline = microtime( true ) + Environment::step_seconds();
		switch ( $job->data['stage'] ) {
			case 'init':
				self::stage_init( $job );
				break;
			case 'scan':
				self::stage_scan( $job, $deadline );
				break;
			case 'database':
				self::stage_database( $job, $deadline );
				break;
			case 'files':
				self::stage_files( $job, $deadline );
				break;
			case 'finalize':
				self::stage_finalize( $job );
				break;
		}
	}

	/**
	 * Init: archive file and roots.
	 *
	 * @param Job $job Job.
	 */
	private static function stage_init( Job $job ) {
		$opts = $job->data['options'];
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );
		$base = ( $host ? $host : 'site' ) . ( $port ? '-' . $port : '' ) . '-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 4, false, false ) );
		$name = Storage::unique_name( $base );
		$path = Storage::dir() . '/' . $name . '.part';

		$salt  = ! empty( $job->data['enc_salt'] ) ? hex2bin( $job->data['enc_salt'] ) : '';
		$state = Archive_Writer::create( $path, self::key( $job ), $salt );

		$roots = array();
		if ( ! $opts['db_only'] ) {
			$roots['content'] = wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) );
			// Plugins and themes can live outside wp-content (WP_PLUGIN_DIR, register_theme_directory).
			// They are scanned from their real location and stored as content/plugins and content/themes.
			foreach ( self::extra_roots() as $extra_key => $extra_dir ) {
				if ( $extra_dir !== $roots['content'] . '/' . $extra_key && is_dir( $extra_dir ) ) {
					$roots[ $extra_key ] = $extra_dir;
				}
			}
			$uploads          = wp_get_upload_dir();
			if ( ! $opts['no_media'] && ! empty( $uploads['basedir'] ) && is_dir( $uploads['basedir'] ) ) {
				$roots['uploads'] = wp_normalize_path( untrailingslashit( $uploads['basedir'] ) );
			}
			if ( $opts['include_core'] ) {
				$roots['core'] = wp_normalize_path( untrailingslashit( ABSPATH ) );
			}
		}
		$uploads = wp_get_upload_dir();
		$active  = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $p ) {
			$active[] = false !== strpos( $p, '/' ) ? dirname( $p ) : $p;
		}

		$job->data['archive']  = array(
			'name' => $name,
			'path' => $path,
		);
		$job->data['writer']   = $state;
		$job->data['roots']    = $roots;
		$job->data['scan']     = array(
			'stack' => array_map(
				static function ( $k ) {
					return array( $k, '' );
				},
				array_keys( $roots )
			),
			'files' => 0,
			'bytes' => 0,
		);
		$job->data['ctx']      = array(
			'backup_dir'     => wp_normalize_path( Storage::dir() ),
			'uploads_dir'    => wp_normalize_path( untrailingslashit( $uploads['basedir'] ) ),
			'db_dir'         => defined( 'FQDBDIR' ) ? wp_normalize_path( untrailingslashit( FQDBDIR ) ) : '',
			'own_plugin'     => basename( DORUVA_MIG_DIR ),
			'active_plugins' => array_values( array_unique( $active ) ),
			'themes'         => array_values( array_unique( array( get_stylesheet(), get_template() ) ) ),
		);
		$job->data['stats']    = array(
			'files'      => 0,
			'file_bytes' => 0,
			'files_done' => 0,
			'bytes_done' => 0,
			'db_bytes'   => 0,
			'tables'     => 0,
			'size'       => $state['size'],
		);
		$job->data['stage']    = $opts['db_only'] ? 'database' : 'scan';
		$job->data['progress'] = 1;
		if ( $opts['db_only'] ) {
			self::prepare_database( $job );
		}
		$job->save();
	}

	/**
	 * Configured plugin and theme folders.
	 *
	 * @return array Root key => absolute path.
	 */
	private static function extra_roots() {
		return array(
			'plugins' => wp_normalize_path( untrailingslashit( WP_PLUGIN_DIR ) ),
			'themes'  => wp_normalize_path( untrailingslashit( get_theme_root() ) ),
		);
	}

	/**
	 * Archive path prefix of a root.
	 *
	 * @param string $key Root key.
	 * @return string
	 */
	private static function archive_prefix( $key ) {
		return in_array( $key, array( 'plugins', 'themes' ), true ) ? 'content/' . $key : $key;
	}

	/**
	 * Should a path be excluded.
	 *
	 * @param Job    $job    Job.
	 * @param string $key    Root key.
	 * @param string $rel    Relative path (to the root).
	 * @param string $abs    Absolute path.
	 * @param bool   $is_dir Directory.
	 * @return bool
	 */
	private static function excluded( Job $job, $key, $rel, $abs, $is_dir ) {
		$opts  = $job->data['options'];
		$ctx   = $job->data['ctx'];
		$roots = $job->data['roots'];
		if ( 'plugins' === $key || 'themes' === $key ) {
			// Separate plugin/theme roots follow the same rules as wp-content/plugins and wp-content/themes.
			$rel = $key . '/' . $rel;
			$key = 'content';
		}
		$name = basename( $rel );
		if ( in_array( $name, self::SKIP_NAMES, true ) ) {
			return true;
		}
		if ( $abs === $ctx['backup_dir'] || ( '' !== $ctx['db_dir'] && $abs === $ctx['db_dir'] ) ) {
			return true;
		}
		if ( ! $is_dir && ( false !== strpos( $name, '.ht.sqlite' ) || '.doruva.part' === substr( $name, -12 ) ) ) {
			return true;
		}
		$parts = explode( '/', $rel );
		$top   = $parts[0];
		$depth = count( $parts );

		if ( 'content' === $key ) {
			if ( $abs === $ctx['uploads_dir'] ) {
				return true; // Handled by the uploads root (or excluded with no_media).
			}
			if ( 1 === $depth && $is_dir && $abs === $roots['content'] . '/' . $top && isset( $roots[ $top ] ) && in_array( $top, array( 'plugins', 'themes' ), true ) ) {
				return true; // A stale wp-content/plugins or wp-content/themes; the configured folder is its own root.
			}
			if ( 1 === $depth ) {
				if ( $is_dir && ( in_array( $top, self::FOREIGN_BACKUP_DIRS, true ) || 0 === strpos( $top, 'doruva-migrate-' ) ) ) {
					return true;
				}
				if ( $is_dir && $opts['no_cache'] && in_array( $top, self::CACHE_DIRS, true ) ) {
					return true;
				}
				if ( ! $is_dir && in_array( $top, array( 'debug.log', 'error_log' ), true ) ) {
					return true;
				}
				if ( 'plugins' === $top && $opts['no_plugins'] ) {
					return true;
				}
				if ( 'themes' === $top && $opts['no_themes'] ) {
					return true;
				}
				if ( 'database' === $top && $is_dir && file_exists( $abs . '/.ht.sqlite' ) ) {
					return true;
				}
			}
			if ( 2 === $depth && 'plugins' === $top ) {
				$plugin = $parts[1];
				if ( $plugin === $ctx['own_plugin'] ) {
					return true;
				}
				if ( $opts['no_inactive_plugins'] && ! in_array( $plugin, $ctx['active_plugins'], true ) && ! in_array( $plugin, array( 'index.php' ), true ) ) {
					return true;
				}
			}
			if ( 2 === $depth && 'themes' === $top && $is_dir && $opts['no_inactive_themes'] && ! in_array( $parts[1], $ctx['themes'], true ) ) {
				return true;
			}
		} elseif ( 'uploads' === $key ) {
			if ( 1 === $depth && $is_dir && $opts['no_cache'] && in_array( $top, array( 'cache', 'wpo-cache', 'et-cache' ), true ) ) {
				return true;
			}
		} elseif ( 'core' === $key ) {
			if ( 1 === $depth ) {
				if ( $is_dir ) {
					return ! in_array( $top, array( 'wp-admin', 'wp-includes' ), true );
				}
				return in_array( $top, array( 'wp-config.php', '.htaccess', 'web.config', '.user.ini', 'php.ini', 'error_log', 'debug.log' ), true ) || '.php' !== substr( $top, -4 ) && ! in_array( $top, array( 'license.txt', 'readme.html' ), true );
			}
		}

		if ( $opts['exclude_paths'] ) {
			$display = ( 'uploads' === $key ? 'uploads/' : ( 'core' === $key ? '' : '' ) ) . $rel;
			foreach ( $opts['exclude_paths'] as $pattern ) {
				$p = rtrim( $pattern, '/' );
				if ( '' === $p ) {
					continue;
				}
				if ( false !== strpbrk( $p, '*?[' ) ) {
					if ( fnmatch( $p, $display ) || fnmatch( $p, $name ) ) {
						return true;
					}
				} elseif ( false !== strpos( $p, '/' ) ) {
					if ( $display === $p || 0 === strpos( $display, $p . '/' ) ) {
						return true;
					}
				} elseif ( $name === $p ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Scan: build the file list.
	 *
	 * @param Job   $job      Job.
	 * @param float $deadline Deadline.
	 */
	private static function stage_scan( Job $job, $deadline ) {
		$list  = $job->dir() . '/files.txt';
		$out   = fopen( $list, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $out ) {
			throw new \RuntimeException( esc_html( __( 'Could not open the export file list.', 'doruva-migrate' ) ) );
		}
		$scan  = $job->data['scan'];
		$roots = $job->data['roots'];
		while ( $scan['stack'] && microtime( true ) < $deadline ) {
			list( $key, $rel ) = array_pop( $scan['stack'] );
			$dir               = $roots[ $key ] . ( '' === $rel ? '' : '/' . $rel );
			$items             = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $items ) {
				$job->data['warnings'][] = sprintf( /* translators: %s: folder */ __( 'Folder could not be read and was skipped: %s', 'doruva-migrate' ), $dir );
				continue;
			}
			$buffer = '';
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$child_rel = '' === $rel ? $item : $rel . '/' . $item;
				$abs       = $dir . '/' . $item;
				$is_dir    = is_dir( $abs );
				if ( $is_dir && is_link( $abs ) ) {
					continue;
				}
				if ( false !== strpbrk( $child_rel, "\t\n\r" ) || self::excluded( $job, $key, $child_rel, $abs, $is_dir ) ) {
					continue;
				}
				if ( $is_dir ) {
					$scan['stack'][] = array( $key, $child_rel );
				} elseif ( is_file( $abs ) && is_readable( $abs ) ) {
					$size    = (int) @filesize( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$buffer .= $key . "\t" . $child_rel . "\t" . $size . "\n";
					++$scan['files'];
					$scan['bytes'] += $size;
				}
			}
			$written = fwrite( $out, $buffer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( strlen( $buffer ) !== $written ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				throw new \RuntimeException( esc_html( __( 'Could not write the export file list. The disk may be full.', 'doruva-migrate' ) ) );
			}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$job->data['scan']                = $scan;
		$job->data['stats']['files']      = $scan['files'];
		$job->data['stats']['file_bytes'] = $scan['bytes'];
		$job->data['progress']            = min( 4, 1 + $scan['files'] / 5000 );
		if ( ! $scan['stack'] ) {
			$job->data['files_offset'] = 0;
			if ( $job->data['options']['no_db'] ) {
				$job->data['stage'] = 'files';
				$job->data['db_weight'] = 0;
			} else {
				self::prepare_database( $job );
				$job->data['stage'] = 'database';
			}
		}
		$job->save();
	}

	/**
	 * Prepare the database dump state.
	 *
	 * @param Job $job Job.
	 */
	private static function prepare_database( Job $job ) {
		global $wpdb;
		$opts    = $job->data['options'];
		$adapter = new Wpdb_Adapter();
		$tables  = array();
		foreach ( $adapter->tables_with_prefix( $wpdb->prefix ) as $t ) {
			$where = '';
			if ( $opts['no_spam'] && $t === $wpdb->comments ) {
				$where = "comment_approved <> 'spam'";
			} elseif ( $opts['no_spam'] && $t === $wpdb->commentmeta ) {
				$where = 'comment_id NOT IN (SELECT comment_ID FROM ' . Sql::ident( $wpdb->comments ) . " WHERE comment_approved = 'spam')";
			} elseif ( $opts['no_revisions'] && $t === $wpdb->posts ) {
				$where = "post_type <> 'revision'";
			} elseif ( $opts['no_revisions'] && $t === $wpdb->postmeta ) {
				$where = 'post_id NOT IN (SELECT ID FROM ' . Sql::ident( $wpdb->posts ) . " WHERE post_type = 'revision')";
			}
			$tables[] = array(
				'name'  => $t,
				'where' => $where,
			);
		}
		$job->data['dump']               = Sql_Dumper::initial_state( $tables );
		$job->data['stats']['tables']    = count( $tables );
		$db_est                          = max( 1, Environment::database_size() );
		$files                           = (int) $job->data['stats']['file_bytes'];
		$job->data['db_weight']          = $files > 0 ? $db_est / ( $db_est + $files ) : 1;
		$job->data['stats']['db_tables'] = wp_list_pluck( $tables, 'name' );
	}

	/**
	 * Replacer for export-time find/replace.
	 *
	 * @param Job $job Job.
	 * @return Replacer|null
	 */
	private static function export_replacer( Job $job ) {
		if ( empty( $job->data['options']['replace'] ) ) {
			return null;
		}
		$pairs = array();
		foreach ( $job->data['options']['replace'] as $p ) {
			if ( preg_match( '#^(https?:)?//#i', $p[0] ) && preg_match( '#^(https?:)?//#i', $p[1] ) ) {
				$pairs = array_merge( $pairs, Replace_Plan::url_pairs( $p[0], $p[1] ) );
			} else {
				$pairs[] = array( $p[0], $p[1], false );
			}
		}
		return new Replacer( $pairs );
	}

	/**
	 * Database stage.
	 *
	 * @param Job   $job      Job.
	 * @param float $deadline Deadline.
	 */
	private static function stage_database( Job $job, $deadline ) {
		$writer = new Archive_Writer( $job->data['writer'], self::key( $job ) );
		if ( ! $writer->in_entry() ) {
			$writer->begin_entry( Archive_Format::DATABASE_NAME, 0, time(), true );
		}
		$buffer = '';
		$flush  = static function ( $force = false ) use ( &$buffer, $writer ) {
			if ( $force || strlen( $buffer ) >= Archive_Format::BLOCK_SIZE ) {
				$writer->write( $buffer );
				$buffer = '';
			}
		};
		$dumper = new Sql_Dumper(
			new Wpdb_Adapter(),
			$job->data['dump'],
			static function ( $line ) use ( &$buffer, $flush ) {
				$buffer .= $line;
				$flush();
			},
			self::export_replacer( $job )
		);
		$done = $dumper->run( $deadline );
		$flush( true );
		if ( $done ) {
			$writer->end_entry();
		}
		$job->data['writer']            = $writer->state();
		$writer->close();
		$job->data['dump']              = $dumper->state();
		$job->data['stats']['db_bytes'] = $job->data['dump']['bytes'];
		$job->data['stats']['size']     = $job->data['writer']['size'];
		$job->data['stats']['table']    = $dumper->current_table();
		$job->data['progress']          = 5 + 90 * $job->data['db_weight'] * $dumper->progress();
		if ( $done ) {
			$job->data['stage'] = $job->data['options']['db_only'] ? 'finalize' : 'files';
		}
		$job->save();
	}

	/**
	 * Files stage.
	 *
	 * @param Job   $job      Job.
	 * @param float $deadline Deadline.
	 */
	private static function stage_files( Job $job, $deadline ) {
		$list = $job->dir() . '/files.txt';
		if ( ! is_file( $list ) ) {
			$job->data['stage'] = 'finalize';
			$job->save();
			return;
		}
		$writer = new Archive_Writer( $job->data['writer'], self::key( $job ) );
		$fh     = fopen( $list, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fseek( $fh, (int) $job->data['files_offset'] );
		$roots = $job->data['roots'];
		$done  = false;
		while ( microtime( true ) < $deadline ) {
			$pos  = ftell( $fh );
			$line = fgets( $fh );
			if ( false === $line ) {
				$done = true;
				break;
			}
			$parts = explode( "\t", rtrim( $line, "\n" ) );
			if ( count( $parts ) < 3 || ! isset( $roots[ $parts[0] ] ) ) {
				$job->data['files_offset'] = ftell( $fh );
				continue;
			}
			$abs  = $roots[ $parts[0] ] . '/' . $parts[1];
			$rel  = self::archive_prefix( $parts[0] ) . '/' . $parts[1];
			$full = $writer->add_file( $abs, $rel, $deadline );
			if ( ! $full ) {
				// Large file continues in the next step; re-read this line then.
				$job->data['files_offset'] = $pos;
				break;
			}
			$job->data['files_offset'] = ftell( $fh );
			++$job->data['stats']['files_done'];
			$job->data['stats']['bytes_done'] += (int) $parts[2];
			$job->data['stats']['file']        = $parts[1];
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$job->data['writer']        = $writer->state();
		$job->data['stats']['size'] = $job->data['writer']['size'];
		$writer->close();

		$total = max( 1, (int) $job->data['stats']['file_bytes'] );
		$w     = (float) $job->data['db_weight'];
		$part  = $job->data['stats']['bytes_done'];
		if ( ! empty( $job->data['writer']['entry'] ) ) {
			$part += (int) $job->data['writer']['entry']['src_pos'];
		}
		$job->data['progress'] = 5 + 90 * ( $w + ( 1 - $w ) * min( 1, $part / $total ) );
		if ( $done ) {
			$job->data['stage'] = 'finalize';
		}
		$job->save();
	}

	/**
	 * Finalize: manifest, trailer, rename, metadata.
	 *
	 * @param Job $job Job.
	 */
	private static function stage_finalize( Job $job ) {
		$opts   = $job->data['options'];
		$writer = new Archive_Writer( $job->data['writer'], self::key( $job ) );
		$site   = Environment::site();
		$adapter_tables = isset( $job->data['stats']['db_tables'] ) ? $job->data['stats']['db_tables'] : array();

		$public_opts = $opts;
		unset( $public_opts['replace'] );
		$manifest = array(
			'format'         => 'doruva-migrate',
			'format_version' => Archive_Format::VERSION,
			'plugin_version' => DORUVA_MIG_VERSION,
			'created'        => time(),
			'site'           => $site,
			'contents'       => array(
				'database' => ! $opts['no_db'],
				'media'    => ! $opts['db_only'] && ! $opts['no_media'],
				'themes'   => ! $opts['db_only'] && ! $opts['no_themes'],
				'plugins'  => ! $opts['db_only'] && ! $opts['no_plugins'],
				'core'     => ! $opts['db_only'] && $opts['include_core'],
			),
			'options'        => $public_opts,
			'export_replace' => count( $opts['replace'] ),
			'encrypted'      => ! empty( $job->data['enc_key'] ),
			'tables'         => array_values( $adapter_tables ),
			'stats'          => array(
				'files'      => (int) $job->data['stats']['files_done'],
				'file_bytes' => (int) $job->data['stats']['bytes_done'],
				'db_bytes'   => (int) $job->data['stats']['db_bytes'],
				'tables'     => count( $adapter_tables ),
			),
		);
		$manifest = $writer->finish( $manifest );
		$state    = $writer->state();
		$writer->close();

		$final = Storage::dir() . '/' . $job->data['archive']['name'];
		if ( ! @rename( $job->data['archive']['path'], $final ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			$job->fail( __( 'The finished archive could not be moved into the backups folder.', 'doruva-migrate' ) );
			return;
		}
		$meta = Storage::meta_from_manifest(
			$final,
			$manifest,
			array(
				'label'   => $opts['label'],
				'notes'   => $opts['notes'],
				'trigger' => $job->data['trigger'],
			)
		);
		Storage::write_meta( $job->data['archive']['name'], $meta );

		unset( $job->data['enc_key'] );
		wp_delete_file( $job->dir() . '/files.txt' );
		$job->data['status']   = 'done';
		$job->data['stage']    = 'done';
		$job->data['progress'] = 100;
		$job->data['result']   = array(
			'name'     => $job->data['archive']['name'],
			'size'     => $state['size'],
			'files'    => $manifest['stats']['files'],
			'tables'   => $manifest['stats']['tables'],
			'checksum' => $manifest['checksum'],
		);
		$job->data['stats']['size'] = $state['size'];
		$job->save();

		/**
		 * Fires after an export archive was completed.
		 *
		 * @param string $path     Archive path.
		 * @param array  $manifest Manifest.
		 * @param Job    $job      Job.
		 */
		do_action( 'doruva_mig_export_done', $final, $manifest, $job );

		if ( 'scheduled' === $job->data['trigger'] ) {
			Scheduler::prune();
		}
	}

	/**
	 * Cancel and clean up.
	 *
	 * @param Job $job Job.
	 */
	public static function cancel( Job $job ) {
		if ( ! empty( $job->data['archive']['path'] ) && is_file( $job->data['archive']['path'] ) ) {
			wp_delete_file( $job->data['archive']['path'] );
		}
		unset( $job->data['enc_key'] );
		$job->data['status']  = 'cancelled';
		$job->data['message'] = __( 'Export cancelled. The partial archive was deleted.', 'doruva-migrate' );
		$job->save();
		wp_delete_file( $job->dir() . '/files.txt' );
	}
}
