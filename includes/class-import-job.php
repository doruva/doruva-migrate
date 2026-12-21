<?php
/**
 * Import job.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Restores a .doruva archive in resumable steps:
 *
 *   verify   - every block is decoded and checksummed before anything is touched
 *   files    - files are extracted (each file atomically via a temp file)
 *   database - the dump is imported into temporary tables (live site untouched)
 *   replace  - smart URL/path replacement on the temporary tables
 *   prepare  - table prefix keys, preserved options, plugin state, transients
 *   swap     - temporary tables replace the live tables (atomic RENAME on MySQL)
 *   finalize - runs in a fresh request on the new database: permalinks, caches, DB upgrade
 */
class Import_Job {

	/**
	 * Drop-ins that are never restored (they belong to the target server).
	 *
	 * @var array
	 */
	const SKIP_DROPINS = array( 'db.php', 'object-cache.php', 'advanced-cache.php', 'db-error.php' );

	/**
	 * Read the manifest and evaluate compatibility.
	 *
	 * @param string $path Archive path.
	 * @return array
	 */
	public static function inspect( $path ) {
		$reader   = new Archive_Reader( $path );
		$manifest = $reader->manifest();
		$enc      = $reader->is_encrypted();
		$size     = $reader->size();
		$reader->close();

		$target   = Environment::site();
		$source   = isset( $manifest['site'] ) && is_array( $manifest['site'] ) ? $manifest['site'] : array();
		$warnings = array();
		$errors   = array();

		if ( ! empty( $source['multisite'] ) ) {
			$errors[] = __( 'This archive comes from a multisite network. Multisite is not supported by Doruva Migrate 1.0.', 'doruva-migrate' );
		}
		if ( is_multisite() ) {
			$errors[] = __( 'This site is part of a multisite network. Multisite is not supported by Doruva Migrate 1.0.', 'doruva-migrate' );
		}
		if ( $enc && ! Crypto::available() ) {
			$errors[] = __( 'The archive is encrypted but the OpenSSL PHP extension is not available here.', 'doruva-migrate' );
		}
		if ( ! empty( $source['wp_version'] ) && version_compare( $source['wp_version'], $target['wp_version'], '>' ) ) {
			/* translators: 1: source WordPress version, 2: this site's version */
			$warnings[] = sprintf( __( 'The archive was made with WordPress %1$s but this site runs %2$s. Update WordPress here first for best results.', 'doruva-migrate' ), $source['wp_version'], $target['wp_version'] );
		}
		if ( ! empty( $source['php_version'] ) && version_compare( PHP_VERSION, $source['php_version'], '<' ) && version_compare( substr( PHP_VERSION, 0, 3 ), substr( $source['php_version'], 0, 3 ), '<' ) ) {
			/* translators: 1: source PHP version, 2: this server's PHP version */
			$warnings[] = sprintf( __( 'The source site ran PHP %1$s, this server runs PHP %2$s. Some plugins or themes may need the newer version.', 'doruva-migrate' ), $source['php_version'], PHP_VERSION );
		}
		if ( ! empty( $source['db_engine'] ) && $source['db_engine'] !== $target['db_engine'] ) {
			/* translators: 1: source database engine, 2: target database engine */
			$warnings[] = sprintf( __( 'The source database is %1$s and this site uses %2$s. Cross-engine imports are supported for standard WordPress tables; check plugin specific tables after the import.', 'doruva-migrate' ), strtoupper( $source['db_engine'] ), strtoupper( $target['db_engine'] ) );
		}
		if ( ! empty( $source['table_prefix'] ) && $source['table_prefix'] !== $target['table_prefix'] ) {
			/* translators: 1: source prefix, 2: target prefix */
			$warnings[] = sprintf( __( 'Table prefix will be converted from %1$s to %2$s.', 'doruva-migrate' ), $source['table_prefix'], $target['table_prefix'] );
		}
		if ( isset( $manifest['contents']['themes'] ) && ! $manifest['contents']['themes'] && ! empty( $source['stylesheet'] ) && ! wp_get_theme( $source['stylesheet'] )->exists() ) {
			/* translators: %s: theme folder */
			$warnings[] = sprintf( __( 'The archive does not contain themes and the active theme "%s" is not installed here.', 'doruva-migrate' ), $source['stylesheet'] );
		}
		$need = isset( $manifest['content_bytes'] ) ? (int) $manifest['content_bytes'] : $size;
		$free = Storage::free_space();
		if ( null !== $free && $free < $need * 1.1 ) {
			/* translators: 1: needed size, 2: free size */
			$warnings[] = sprintf( __( 'Low disk space: about %1$s is needed but only %2$s is free.', 'doruva-migrate' ), size_format( $need * 1.1 ), size_format( $free ) );
		}

		return array(
			'manifest'       => array(
				'created'   => isset( $manifest['created'] ) ? (int) $manifest['created'] : 0,
				'site'      => array_intersect_key( $source, array_flip( array( 'home', 'siteurl', 'wp_version', 'php_version', 'db_engine', 'db_server', 'table_prefix', 'blogname', 'theme_name', 'abspath', 'multisite' ) ) ),
				'contents'  => isset( $manifest['contents'] ) ? $manifest['contents'] : array(),
				'stats'     => isset( $manifest['stats'] ) ? $manifest['stats'] : array(),
				'plugins'   => isset( $source['active_plugins'] ) ? count( (array) $source['active_plugins'] ) : 0,
				'version'   => isset( $manifest['plugin_version'] ) ? $manifest['plugin_version'] : '',
				'encrypted' => $enc,
			),
			'target'         => array_intersect_key( $target, array_flip( array( 'home', 'siteurl', 'wp_version', 'db_engine', 'table_prefix', 'abspath' ) ) ),
			'mapping'        => Replace_Plan::summary( Environment::plan_keys( $source ), Environment::plan_keys( $target ) ),
			'size'           => $size,
			'needs_password' => $enc,
			'warnings'       => $warnings,
			'errors'         => $errors,
		);
	}

	/**
	 * Start an import.
	 *
	 * @param string $path     Archive path.
	 * @param string $password Password (encrypted archives).
	 * @param array  $options  Options: ignore_errors.
	 * @return Job
	 * @throws \RuntimeException On validation errors.
	 */
	public static function start( $path, $password = '', array $options = array() ) {
		$info = self::inspect( $path );
		if ( $info['errors'] ) {
			throw new \RuntimeException( esc_html( implode( ' ', $info['errors'] ) ) );
		}
		$reader   = new Archive_Reader( $path );
		$manifest = $reader->manifest();
		$key      = '';
		if ( $reader->is_encrypted() ) {
			$key = $reader->unlock( $password );
			if ( false === $key ) {
				$reader->close();
				throw new \RuntimeException( esc_html( __( 'The password is not correct.', 'doruva-migrate' ) ) );
			}
		}
		$reader->close();
		Job::cleanup_old();

		$job = Job::create(
			'import',
			array(
				'stage'    => 'verify',
				'archive'  => array(
					'path' => $path,
					'name' => basename( $path ),
				),
				'enc_key'  => '' !== $key ? bin2hex( $key ) : '',
				'source'   => isset( $manifest['site'] ) ? $manifest['site'] : array(),
				'contents' => isset( $manifest['contents'] ) ? $manifest['contents'] : array(),
				'checksum' => isset( $manifest['checksum'] ) ? $manifest['checksum'] : '',
				'target'   => Environment::site(),
				'options'  => array(
					'ignore_errors' => ! empty( $options['ignore_errors'] ),
				),
				'verify'   => array(
					'offset'  => Archive_Format::HEADER_SIZE,
					'chain'   => '',
					'entries' => 0,
				),
				'extract'  => array(
					'offset'  => Archive_Format::HEADER_SIZE,
					'cur'     => null,
					'files'   => 0,
					'bytes'   => 0,
					'skipped' => 0,
					'failed'  => 0,
				),
				'stats'    => array(
					'archive_size' => filesize( $path ),
					'files'        => isset( $manifest['stats']['files'] ) ? (int) $manifest['stats']['files'] : 0,
					'files_done'   => 0,
					'bytes_done'   => 0,
				),
			)
		);
		return $job;
	}

	/**
	 * Binary key.
	 *
	 * @param Job $job Job.
	 * @return string|null
	 */
	private static function key( Job $job ) {
		return ! empty( $job->data['enc_key'] ) ? hex2bin( $job->data['enc_key'] ) : null;
	}

	/**
	 * Open the archive reader.
	 *
	 * @param Job $job Job.
	 * @return Archive_Reader
	 * @throws \RuntimeException When the archive is gone.
	 */
	private static function reader( Job $job ) {
		if ( ! is_file( $job->data['archive']['path'] ) ) {
			throw new \RuntimeException( esc_html( __( 'The archive file is no longer available.', 'doruva-migrate' ) ) );
		}
		$reader = new Archive_Reader( $job->data['archive']['path'] );
		$key    = self::key( $job );
		if ( $key ) {
			$reader->set_key( $key );
		}
		return $reader;
	}

	/**
	 * Run one step.
	 *
	 * @param Job $job Job.
	 * @throws \Exception Passed through to the runner.
	 */
	public static function step( Job $job ) {
		$deadline = microtime( true ) + Environment::step_seconds();
		try {
			switch ( $job->data['stage'] ) {
				case 'verify':
					self::stage_verify( $job, $deadline );
					break;
				case 'files':
					self::stage_files( $job, $deadline );
					break;
				case 'database':
					self::stage_database( $job, $deadline );
					break;
				case 'replace':
					self::stage_replace( $job, $deadline );
					break;
				case 'prepare':
					self::stage_prepare( $job );
					break;
				case 'swap':
					self::stage_swap( $job );
					break;
				case 'finalize':
					self::stage_finalize( $job );
					break;
			}
		} catch ( \Exception $e ) {
			self::cleanup_db( $job );
			if ( 'verify' === $job->data['stage'] ) {
				throw new \RuntimeException( esc_html( $e->getMessage() . ' ' . __( 'Nothing was changed on this site.', 'doruva-migrate' ) ) );
			}
			if ( empty( $job->data['swapped'] ) && in_array( $job->data['stage'], array( 'database', 'replace', 'prepare', 'swap' ), true ) ) {
				throw new \RuntimeException( esc_html( $e->getMessage() . ' ' . __( 'The database of this site was not changed.', 'doruva-migrate' ) ) );
			}
			throw $e;
		}
	}

	/**
	 * Overall progress from a stage and its fraction.
	 *
	 * @param string $stage Stage.
	 * @param float  $frac  0..1.
	 * @return float
	 */
	private static function progress( $stage, $frac ) {
		$ranges = array(
			'verify'   => array( 0, 15 ),
			'files'    => array( 15, 55 ),
			'database' => array( 55, 80 ),
			'replace'  => array( 80, 93 ),
			'prepare'  => array( 93, 95 ),
			'swap'     => array( 95, 97 ),
			'finalize' => array( 97, 100 ),
		);
		$r = isset( $ranges[ $stage ] ) ? $ranges[ $stage ] : array( 0, 100 );
		return $r[0] + ( $r[1] - $r[0] ) * max( 0, min( 1, $frac ) );
	}

	/**
	 * Verify the whole archive before touching anything.
	 *
	 * @param Job   $job      Job.
	 * @param float $deadline Deadline.
	 * @throws \RuntimeException On corruption.
	 */
	private static function stage_verify( Job $job, $deadline ) {
		$reader = self::reader( $job );
		$v      = $job->data['verify'];
		$reader->seek( $v['offset'] );
		$end = false;
		while ( microtime( true ) < $deadline ) {
			$rec = $reader->next( true );
			if ( null === $rec ) {
				throw new \RuntimeException( esc_html( __( 'The archive ended unexpectedly. It is truncated or corrupted.', 'doruva-migrate' ) ) );
			}
			if ( 'END' === $rec['t'] ) {
				$end = true;
				break;
			}
			if ( 'E' === $rec['t'] ) {
				// Absolute paths, drive letters, ".." and NUL bytes reject the whole archive before anything is written.
				if ( false === Archive_Format::safe_path( preg_replace( '#/+#', '/', rtrim( str_replace( '\\', '/', $rec['path'] ), '/' ) ) ) ) {
					throw new \RuntimeException( esc_html( __( 'The archive contains an unsafe file path and was rejected.', 'doruva-migrate' ) ) );
				}
				$v['chain'] = Archive_Format::chain( $v['chain'], 'E' . $rec['path'] );
			} elseif ( 'B' === $rec['t'] ) {
				$v['chain'] = Archive_Format::chain( $v['chain'], sprintf( '%08x', $rec['crc'] ) . ':' . $rec['raw_len'] );
			} else {
				$v['chain'] = Archive_Format::chain( $v['chain'], 'Z' . $rec['size'] );
				++$v['entries'];
			}
			$v['offset'] = $reader->tell();
		}
		$content_end = $reader->content_end();
		$expected    = $reader->chain();
		$count       = $reader->entry_count();
		$reader->close();
		$job->data['verify']   = $v;
		$job->data['progress'] = self::progress( 'verify', $v['offset'] / max( 1, $content_end ) );
		if ( $end ) {
			$chain = str_pad( $v['chain'], 40, '0' );
			if ( ! hash_equals( str_pad( $expected, 40, '0' ), $chain ) || ( $job->data['checksum'] && ! hash_equals( str_pad( $job->data['checksum'], 40, '0' ), $chain ) ) || $count !== $v['entries'] ) {
				throw new \RuntimeException( esc_html( __( 'The archive checksum does not match. The file is corrupted or was modified. Nothing was changed on this site.', 'doruva-migrate' ) ) );
			}
			$job->data['stage'] = 'files';
		}
		$job->save();
	}

	/**
	 * Where an archive entry goes.
	 *
	 * @param Job    $job  Job.
	 * @param string $path Archive path.
	 * @return array type: file|db|skip, dest.
	 */
	private static function map_entry( Job $job, $path ) {
		if ( Archive_Format::DATABASE_NAME === $path ) {
			return array( 'type' => 'db' );
		}
		$safe = Archive_Format::safe_path( $path );
		if ( false === $safe ) {
			return array(
				'type'   => 'skip',
				'unsafe' => true,
			);
		}
		$slash = strpos( $safe, '/' );
		if ( false === $slash ) {
			return array( 'type' => 'skip' );
		}
		$root = substr( $safe, 0, $slash );
		$rel  = substr( $safe, $slash + 1 );
		$t    = $job->data['target'];
		if ( 'uploads' === $root ) {
			return array(
				'type' => 'file',
				'dest' => wp_normalize_path( untrailingslashit( $t['uploads_dir'] ) ) . '/' . $rel,
			);
		}
		if ( 'content' !== $root ) {
			return array( 'type' => 'skip' );
		}
		// Protected names are compared case-insensitively and without trailing dots
		// or spaces, because Windows and macOS file systems treat them as the same name.
		$parts = explode( '/', $rel );
		$cmp   = array_map(
			static function ( $part ) {
				return strtolower( rtrim( $part, ' .' ) );
			},
			$parts
		);
		$own   = strtolower( basename( DORUVA_MIG_DIR ) );
		if ( 1 === count( $parts ) && in_array( $cmp[0], self::SKIP_DROPINS, true ) ) {
			return array(
				'type'   => 'skip',
				'dropin' => $parts[0],
			);
		}
		if ( 0 === strpos( $cmp[0], 'doruva-migrate-' ) || false !== stripos( $rel, '.ht.sqlite' ) ) {
			return array( 'type' => 'skip' );
		}
		if ( 'plugins' === $cmp[0] && isset( $cmp[1] ) && $own === $cmp[1] ) {
			return array( 'type' => 'skip' );
		}
		if ( 'sqlite' === $t['db_engine'] && ( ( 'plugins' === $cmp[0] && isset( $cmp[1] ) && 'sqlite-database-integration' === $cmp[1] ) || 'database' === $cmp[0] ) ) {
			return array( 'type' => 'skip' );
		}
		// Plugins and themes go to the folders this site is configured with, which
		// are not always inside wp-content (WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, theme root).
		$base = wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) );
		$dirs = array(
			'plugins'    => WP_PLUGIN_DIR,
			'mu-plugins' => WPMU_PLUGIN_DIR,
			'themes'     => get_theme_root(),
		);
		if ( isset( $parts[1] ) && isset( $dirs[ $cmp[0] ] ) ) {
			$base = wp_normalize_path( untrailingslashit( $dirs[ $cmp[0] ] ) );
			$rel  = implode( '/', array_slice( $parts, 1 ) );
		}
		return array(
			'type' => 'file',
			'dest' => $base . '/' . $rel,
		);
	}

	/**
	 * Extract files.
	 *
	 * @param Job   $job      Job.
	 * @param float $deadline Deadline.
	 */
	private static function stage_files( Job $job, $deadline ) {
		$reader = self::reader( $job );
		$x      = $job->data['extract'];
		$reader->seek( $x['offset'] );
		$fh     = null;
		$end    = false;
		if ( $x['cur'] && 'skip' !== $x['cur']['type'] ) {
			$fh = @fopen( $x['cur']['tmp'], 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $fh ) {
				ftruncate( $fh, $x['cur']['written'] );
				fseek( $fh, $x['cur']['written'] );
			}
		}
		$db_file = $job->dir() . '/database.sql';
		while ( microtime( true ) < $deadline ) {
			$rec = $reader->next( true );
			if ( null === $rec ) {
				throw new \RuntimeException( esc_html( __( 'The archive ended unexpectedly.', 'doruva-migrate' ) ) );
			}
			if ( 'END' === $rec['t'] ) {
				$end = true;
				break;
			}
			if ( 'E' === $rec['t'] ) {
				$map = self::map_entry( $job, $rec['path'] );
				$cur = array(
					'type'    => $map['type'],
					'path'    => $rec['path'],
					'mtime'   => $rec['mtime'],
					'written' => 0,
				);
				if ( 'db' === $map['type'] ) {
					$cur['dest'] = $db_file;
					$cur['tmp']  = $db_file;
				} elseif ( 'file' === $map['type'] ) {
					$cur['dest'] = $map['dest'];
					$cur['tmp']  = $map['dest'] . '.drvtmp';
					if ( is_dir( $cur['dest'] ) ) {
						$cur['type'] = 'skip';
						++$x['failed'];
					} elseif ( ! is_dir( dirname( $cur['dest'] ) ) && ! wp_mkdir_p( dirname( $cur['dest'] ) ) ) {
						$cur['type'] = 'skip';
						++$x['failed'];
					}
				} else {
					++$x['skipped'];
					if ( ! empty( $map['dropin'] ) ) {
						/* translators: %s: file name */
						$job->data['warnings'][] = sprintf( __( 'The drop-in %s from the source was not restored; this server keeps its own.', 'doruva-migrate' ), $map['dropin'] );
					}
				}
				if ( 'skip' !== $cur['type'] ) {
					$fh = @fopen( $cur['tmp'], 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
					if ( ! $fh ) {
						$cur['type'] = 'skip';
						++$x['failed'];
						if ( count( $job->data['warnings'] ) < 30 ) {
							/* translators: %s: file path */
							$job->data['warnings'][] = sprintf( __( 'Could not write %s', 'doruva-migrate' ), $cur['dest'] );
						}
					}
				}
				$x['cur'] = $cur;
			} elseif ( 'B' === $rec['t'] ) {
				if ( $fh && $x['cur'] && 'skip' !== $x['cur']['type'] ) {
					$len = strlen( $rec['data'] );
					if ( fwrite( $fh, $rec['data'] ) !== $len ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
						fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						throw new \RuntimeException( esc_html( __( 'Could not write a file. The disk may be full.', 'doruva-migrate' ) ) );
					}
					$x['cur']['written'] += $len;
					$x['bytes']          += $len;
				}
			} elseif ( 'Z' === $rec['t'] ) {
				if ( $fh ) {
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					$fh = null;
				}
				if ( $x['cur'] && 'file' === $x['cur']['type'] ) {
					if ( ! @rename( $x['cur']['tmp'], $x['cur']['dest'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
						wp_delete_file( $x['cur']['dest'] );
						if ( ! @rename( $x['cur']['tmp'], $x['cur']['dest'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
							++$x['failed'];
							wp_delete_file( $x['cur']['tmp'] );
						}
					}
					if ( $x['cur']['mtime'] && is_file( $x['cur']['dest'] ) ) {
						@touch( $x['cur']['dest'], $x['cur']['mtime'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Keep the original modification time of restored files.
					}
					++$x['files'];
				} elseif ( $x['cur'] && 'db' === $x['cur']['type'] ) {
					$job->data['has_db'] = true;
				}
				$x['cur'] = null;
			}
			$x['offset'] = $reader->tell();
		}
		if ( $fh ) {
			fflush( $fh );
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		$content_end = $reader->content_end();
		$reader->close();
		$job->data['extract']             = $x;
		$job->data['stats']['files_done'] = $x['files'];
		$job->data['stats']['bytes_done'] = $x['bytes'];
		$job->data['progress']            = self::progress( 'files', $x['offset'] / max( 1, $content_end ) );
		if ( $end ) {
			if ( ! empty( $job->data['has_db'] ) ) {
				$prefix                  = 'dmt' . strtolower( wp_generate_password( 4, false, false ) ) . '_';
				$job->data['importer']   = Sql_Importer::initial_state(
					array(
						'src_prefix'    => isset( $job->data['source']['table_prefix'] ) ? $job->data['source']['table_prefix'] : '',
						'dst_prefix'    => $job->data['target']['table_prefix'],
						'tmp_prefix'    => $prefix,
						'collations'    => Environment::collations(),
						'ignore_errors' => $job->data['options']['ignore_errors'],
					)
				);
				$job->data['stage']      = 'database';
				$job->data['db_size']    = (int) filesize( $db_file );
			} else {
				$job->data['stage']    = 'finalize';
				$job->data['key_auth'] = false;
			}
		}
		$job->save();
	}

	/**
	 * Import the database into temporary tables.
	 *
	 * @param Job   $job      Job.
	 * @param float $deadline Deadline.
	 */
	private static function stage_database( Job $job, $deadline ) {
		$importer = new Sql_Importer( new Wpdb_Adapter(), $job->data['importer'] );
		try {
			$done = $importer->run( $job->dir() . '/database.sql', $deadline );
		} finally {
			$job->data['importer'] = $importer->state();
		}
		$job->data['stats']['statements'] = $job->data['importer']['statements'];
		$job->data['stats']['tables']     = count( $job->data['importer']['tables'] );
		$job->data['progress']            = self::progress( 'database', $job->data['importer']['offset'] / max( 1, (int) $job->data['db_size'] ) );
		if ( $done ) {
			$tables = $job->data['importer']['tables'];
			$labels = array_flip( $tables );
			self::recover_source_urls( $job, $tables );
			$job->data['replace'] = Table_Replacer::initial_state( array_values( $tables ), false, $labels );
			$job->data['stage']   = 'replace';
		}
		$job->save();
	}

	/**
	 * Add the home / siteurl stored in the imported database to the source addresses.
	 *
	 * Archives made by 1.0.4 and earlier only know the address returned by
	 * get_option(), which is the WP_HOME constant when one is defined. The
	 * content was written with the stored value, so it is read from the
	 * imported options table before the replacement starts.
	 *
	 * @param Job   $job    Job.
	 * @param array $tables Map of final table name => temporary table name.
	 */
	private static function recover_source_urls( Job $job, array $tables ) {
		$opt = $job->data['target']['table_prefix'] . 'options';
		if ( ! isset( $tables[ $opt ] ) ) {
			return;
		}
		list( $source, $added ) = Url_Audit::recover_source( new Wpdb_Adapter(), $tables[ $opt ], (array) $job->data['source'] );
		$job->data['source'] = $source;
		foreach ( $added as $url ) {
			/* translators: %s: URL */
			$job->data['warnings'][] = sprintf( __( 'The imported database was written for %s. That address is replaced as well.', 'doruva-migrate' ), $url );
		}
	}

	/**
	 * Count what is left of the old addresses and look for unknown hosts.
	 *
	 * @param Job $job Job.
	 * @return array leftovers, suggestions, remaining (total rows).
	 */
	public static function check( Job $job ) {
		global $wpdb;
		$db        = new Wpdb_Adapter();
		$from      = Environment::plan_keys( $job->data['source'] );
		$to        = Environment::plan_keys( $job->data['target'] );
		$leftovers = Url_Audit::leftovers( $db, $wpdb->prefix, Replace_Plan::leftover_roots( $from, $to ) );
		$known     = array( $to['home'], $to['siteurl'], $from['home'], $from['siteurl'], $from['home_db'], $from['siteurl_db'] );
		$known     = array_merge( $known, $from['source_urls'] );
		$remaining = 0;
		foreach ( $leftovers as $l ) {
			$remaining += $l['total'];
		}
		return array(
			'leftovers'   => $leftovers,
			'suggestions' => Url_Audit::suggest_hosts( $db, $wpdb->posts, array_filter( $known ) ),
			'remaining'   => $remaining,
			'home'        => untrailingslashit( $to['home'] ),
		);
	}

	/**
	 * File that keeps the last check. It lives in the protected backup folder,
	 * not in the database, so the old addresses it lists are not left behind
	 * in the migrated tables.
	 *
	 * @return string
	 */
	private static function check_file() {
		return Storage::dir() . '/import-check.json';
	}

	/**
	 * Remember the check of the last import (shown on the Find & Replace screen).
	 *
	 * @param array $check Result of check().
	 */
	public static function save_check( array $check ) {
		$check['time'] = time();
		file_put_contents( self::check_file(), wp_json_encode( $check ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * The check of the last import.
	 *
	 * @return array|null
	 */
	public static function load_check() {
		$file = self::check_file();
		if ( ! is_file( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Forget the check of the last import.
	 */
	public static function clear_check() {
		if ( is_file( self::check_file() ) ) {
			wp_delete_file( self::check_file() );
		}
	}

	/**
	 * File that names an import whose database is active but which has not finalized yet.
	 *
	 * @return string
	 */
	private static function pending_file() {
		return Storage::dir() . '/import-pending.json';
	}

	/**
	 * Remember (or forget, with '') the import that still has to finalize.
	 *
	 * @param string $id Job id.
	 */
	private static function set_pending( $id ) {
		$file = self::pending_file();
		if ( '' === $id ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
			return;
		}
		file_put_contents( $file, wp_json_encode( array( 'id' => $id ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Finish an import whose browser lost the connection after the database swap,
	 * for example because a plugin of the imported site blocked the REST request.
	 * Runs for an administrator on the next admin page load.
	 *
	 * @return Job|null The finished job, or null when nothing was pending.
	 */
	public static function resume_pending() {
		$file = self::pending_file();
		if ( ! is_file( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$job  = is_array( $data ) && ! empty( $data['id'] ) && is_string( $data['id'] ) ? Job::load( $data['id'] ) : null;
		if ( ! $job || 'import' !== $job->data['type'] || empty( $job->data['swapped'] ) || ! $job->is_running() ) {
			self::set_pending( '' );
			return null;
		}
		$job = Runner::step( $job );
		if ( ! $job->is_running() ) {
			self::set_pending( '' );
		}
		return $job;
	}

	/**
	 * Replacement pairs for this migration.
	 *
	 * @param Job $job Job.
	 * @return array
	 */
	public static function pairs( Job $job ) {
		$pairs = Replace_Plan::build( Environment::plan_keys( $job->data['source'] ), Environment::plan_keys( $job->data['target'] ) );
		/**
		 * Filters the replacement pairs used after an import.
		 *
		 * @param array $pairs  List of array( search, replace, boundary ).
		 * @param array $source Source site description.
		 * @param array $target Target site description.
		 */
		return apply_filters( 'doruva_mig_import_pairs', $pairs, $job->data['source'], $job->data['target'] );
	}

	/**
	 * Smart replacement on the temporary tables.
	 *
	 * @param Job   $job      Job.
	 * @param float $deadline Deadline.
	 */
	private static function stage_replace( Job $job, $deadline ) {
		$replacer = new Replacer( self::pairs( $job ) );
		$tr       = new Table_Replacer( new Wpdb_Adapter(), $replacer, $job->data['replace'] );
		$done     = $tr->run( $deadline );
		$job->data['replace']             = $tr->state();
		$job->data['stats']['replaced']   = $job->data['replace']['replacements'];
		$job->data['stats']['table']      = isset( $job->data['replace']['labels'][ $tr->current_table() ] ) ? $job->data['replace']['labels'][ $tr->current_table() ] : '';
		$job->data['progress']            = self::progress( 'replace', $tr->progress() );
		if ( $done ) {
			$job->data['stage'] = 'prepare';
		}
		$job->save();
	}

	/**
	 * Prefix keys, preserved options and plugin state on the temporary tables.
	 *
	 * @param Job $job Job.
	 * @throws \RuntimeException On errors.
	 */
	private static function stage_prepare( Job $job ) {
		global $wpdb;
		$db     = new Wpdb_Adapter();
		$tables = $job->data['importer']['tables'];
		$src    = isset( $job->data['source']['table_prefix'] ) ? (string) $job->data['source']['table_prefix'] : '';
		$dst    = (string) $job->data['target']['table_prefix'];
		$opt_t  = isset( $tables[ $dst . 'options' ] ) ? $tables[ $dst . 'options' ] : '';
		$um_t   = isset( $tables[ $dst . 'usermeta' ] ) ? $tables[ $dst . 'usermeta' ] : '';

		if ( '' === $opt_t || '' === $um_t || ! isset( $tables[ $dst . 'users' ] ) ) {
			throw new \RuntimeException( esc_html( __( 'The archive database does not contain the WordPress core tables (options, users, usermeta). Nothing was changed in the database.', 'doruva-migrate' ) ) );
		}

		// 1. Table prefix dependent keys.
		if ( '' !== $src && $src !== $dst ) {
			$rows = $db->get_results( 'SELECT umeta_id, meta_key FROM ' . Sql::ident( $um_t ) . ' WHERE meta_key LIKE ' . Sql::quote( $src . '%' ) );
			foreach ( (array) $rows as $r ) {
				if ( 0 === strpos( $r['meta_key'], $src ) ) {
					$db->query( 'UPDATE ' . Sql::ident( $um_t ) . ' SET meta_key = ' . Sql::quote( $dst . substr( $r['meta_key'], strlen( $src ) ) ) . ' WHERE umeta_id = ' . (int) $r['umeta_id'] );
				}
			}
			$db->query( 'DELETE FROM ' . Sql::ident( $opt_t ) . ' WHERE option_name = ' . Sql::quote( $dst . 'user_roles' ) );
			$db->query( 'UPDATE ' . Sql::ident( $opt_t ) . ' SET option_name = ' . Sql::quote( $dst . 'user_roles' ) . ' WHERE option_name = ' . Sql::quote( $src . 'user_roles' ) );
		}

		// 2. Options preserved from this site: URLs and Doruva Migrate's own settings.
		$preserve = array_merge( array( 'siteurl', 'home' ), Plugin::OPTIONS );
		foreach ( $preserve as $name ) {
			$live = $db->get_results( 'SELECT option_value, autoload FROM ' . Sql::ident( $wpdb->options ) . ' WHERE option_name = ' . Sql::quote( $name ) . ' LIMIT 1' );
			$db->query( 'DELETE FROM ' . Sql::ident( $opt_t ) . ' WHERE option_name = ' . Sql::quote( $name ) );
			if ( $live ) {
				$db->query( 'INSERT INTO ' . Sql::ident( $opt_t ) . ' (option_name, option_value, autoload) VALUES (' . Sql::quote( $name ) . ', ' . Sql::quote( $live[0]['option_value'] ) . ', ' . Sql::quote( $live[0]['autoload'] ) . ')' );
			}
		}

		// 3. Keep this plugin (and the SQLite driver on SQLite sites) active.
		$row     = $db->get_results( 'SELECT option_value FROM ' . Sql::ident( $opt_t ) . " WHERE option_name = 'active_plugins' LIMIT 1" );
		$plugins = array();
		if ( $row ) {
			$val     = @unserialize( $row[0]['option_value'], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
			$plugins = is_array( $val ) ? array_values( array_filter( $val, 'is_string' ) ) : array();
		}
		$must = array( DORUVA_MIG_BASENAME );
		if ( 'sqlite' === $job->data['target']['db_engine'] && in_array( 'sqlite-database-integration/load.php', (array) $job->data['target']['active_plugins'], true ) ) {
			$must[] = 'sqlite-database-integration/load.php';
		}
		foreach ( $must as $p ) {
			if ( ! in_array( $p, $plugins, true ) ) {
				$plugins[] = $p;
			}
		}
		$serialized = serialize( $plugins ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$db->query( 'DELETE FROM ' . Sql::ident( $opt_t ) . " WHERE option_name = 'active_plugins'" );
		$db->query( 'INSERT INTO ' . Sql::ident( $opt_t ) . " (option_name, option_value, autoload) VALUES ('active_plugins', " . Sql::quote( $serialized ) . ", 'yes')" );

		// 4. Caches and state that must not travel.
		$rows = $db->get_results( 'SELECT option_id, option_name FROM ' . Sql::ident( $opt_t ) . " WHERE option_name LIKE '%transient%'" );
		$ids  = array();
		foreach ( (array) $rows as $r ) {
			if ( 0 === strpos( $r['option_name'], '_transient_' ) || 0 === strpos( $r['option_name'], '_site_transient_' ) ) {
				$ids[] = (int) $r['option_id'];
			}
		}
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$db->query( 'DELETE FROM ' . Sql::ident( $opt_t ) . ' WHERE option_id IN (' . implode( ',', $chunk ) . ')' );
		}
		$db->query( 'DELETE FROM ' . Sql::ident( $opt_t ) . " WHERE option_name IN ('rewrite_rules', 'recently_activated')" );
		$db->query( 'INSERT INTO ' . Sql::ident( $opt_t ) . " (option_name, option_value, autoload) VALUES ('recently_activated', 'a:0:{}', 'no')" );

		/**
		 * Fires before the imported tables replace the live ones.
		 *
		 * @param array $tables Map of final table name => temporary table name.
		 * @param Job   $job    Job.
		 */
		do_action( 'doruva_mig_import_before_swap', $tables, $job );

		$job->data['stage']    = 'swap';
		$job->data['progress'] = self::progress( 'prepare', 1 );
		$job->save();
	}

	/**
	 * Swap the tables. After this step the current login is no longer valid.
	 *
	 * @param Job $job Job.
	 */
	private static function stage_swap( Job $job ) {
		$db       = new Wpdb_Adapter();
		$importer = new Sql_Importer( $db, $job->data['importer'] );
		$existing = $db->tables_with_prefix( $job->data['target']['table_prefix'] );
		$importer->swap( $existing );
		$job->data['swapped']  = true;
		$job->data['key_auth'] = true;
		$job->data['stage']    = 'finalize';
		$job->data['progress'] = self::progress( 'swap', 1 );
		wp_delete_file( $job->dir() . '/database.sql' );
		$job->save();
		self::set_pending( $job->id );
	}

	/**
	 * Finalize on the new database.
	 *
	 * @param Job $job Job.
	 */
	private static function stage_finalize( Job $job ) {
		global $wp_db_version, $wp_rewrite;
		$notes = array();

		wp_cache_flush();

		if ( ! empty( $job->data['swapped'] ) ) {
			$current = (int) get_option( 'db_version' );
			if ( $current && $current < (int) $wp_db_version ) {
				require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				wp_upgrade();
				$notes[] = __( 'The database was upgraded to this WordPress version.', 'doruva-migrate' );
			}
		}

		// Permalinks: keep the source structure and regenerate rules / .htaccess.
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( $wp_rewrite instanceof \WP_Rewrite ) {
			$wp_rewrite->init();
		}
		delete_option( 'rewrite_rules' );
		flush_rewrite_rules( true );
		$structure = (string) get_option( 'permalink_structure' );
		$server    = self::server_software();
		if ( '' !== $structure ) {
			if ( 'nginx' === $server ) {
				$notes[] = __( 'This server runs nginx: make sure the site configuration contains "try_files $uri $uri/ /index.php?$args;" so pretty permalinks work.', 'doruva-migrate' );
			} elseif ( 'apache' === $server && ! got_mod_rewrite() ) {
				$notes[] = __( 'Apache mod_rewrite was not detected. Re-save Settings > Permalinks if links return 404.', 'doruva-migrate' );
			} elseif ( 'apache' === $server ) {
				$htaccess = get_home_path() . '.htaccess';
				if ( ! wp_is_writable( file_exists( $htaccess ) ? $htaccess : get_home_path() ) ) {
					$notes[] = __( '.htaccess is not writable. Copy the rewrite rules from Settings > Permalinks.', 'doruva-migrate' );
				}
			}
		}

		// Elementor stores generated CSS with absolute URLs.
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
			$notes[] = __( 'Elementor CSS cache was regenerated.', 'doruva-migrate' );
		}

		Scheduler::reschedule();
		wp_cache_flush();

		$check = null;
		if ( ! empty( $job->data['swapped'] ) ) {
			try {
				$check = self::check( $job );
			} catch ( \Exception $e ) {
				$check = null;
			}
			if ( $check && ( $check['remaining'] || $check['suggestions'] ) ) {
				self::save_check( $check );
			} else {
				self::clear_check();
			}
		}
		$after_login = $check && ( $check['remaining'] || $check['suggestions'] ) ? admin_url( 'admin.php?page=doruva-migrate-replace#dmig-import-check' ) : admin_url( 'admin.php?page=doruva-migrate' );

		$report = isset( $job->data['replace']['report'] ) ? $job->data['replace']['report'] : array();
		$job->data['status']   = 'done';
		$job->data['stage']    = 'done';
		$job->data['progress'] = 100;
		unset( $job->data['enc_key'] );
		$job->data['result'] = array(
			'mapping'      => Replace_Plan::summary( Environment::plan_keys( $job->data['source'] ), Environment::plan_keys( $job->data['target'] ) ),
			'replacements' => isset( $job->data['replace']['replacements'] ) ? (int) $job->data['replace']['replacements'] : 0,
			'rows'         => isset( $job->data['replace']['rows_changed'] ) ? (int) $job->data['replace']['rows_changed'] : 0,
			'tables'       => count( $report ),
			'tables_total' => isset( $job->data['importer']['tables'] ) ? count( $job->data['importer']['tables'] ) : 0,
			'skipped'      => isset( $job->data['replace']['skipped'] ) ? (int) $job->data['replace']['skipped'] : 0,
			'report'       => $report,
			'files'        => (int) $job->data['extract']['files'],
			'files_failed' => (int) $job->data['extract']['failed'],
			'database'     => ! empty( $job->data['swapped'] ),
			'notes'        => $notes,
			'check'        => $check,
			'login_url'    => wp_login_url( $after_login ),
			'check_url'    => admin_url( 'admin.php?page=doruva-migrate-replace#dmig-import-check' ),
			'home'         => home_url( '/' ),
		);
		$job->save();
		self::set_pending( '' );

		/**
		 * Fires after an import finished.
		 *
		 * @param Job $job Job.
		 */
		do_action( 'doruva_mig_import_done', $job );
	}

	/**
	 * Detect the web server.
	 *
	 * @return string apache|nginx|iis|other
	 */
	private static function server_software() {
		$s = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		if ( false !== strpos( $s, 'nginx' ) ) {
			return 'nginx';
		}
		if ( false !== strpos( $s, 'apache' ) || false !== strpos( $s, 'litespeed' ) ) {
			return 'apache';
		}
		if ( false !== strpos( $s, 'iis' ) ) {
			return 'iis';
		}
		return 'other';
	}

	/**
	 * Drop temporary tables (before the swap only).
	 *
	 * @param Job $job Job.
	 */
	public static function cleanup_db( Job $job ) {
		if ( ! empty( $job->data['swapped'] ) || empty( $job->data['importer'] ) ) {
			return;
		}
		$importer = new Sql_Importer( new Wpdb_Adapter(), $job->data['importer'] );
		$importer->drop_temp_tables();
		wp_delete_file( $job->dir() . '/database.sql' );
	}

	/**
	 * Cancel (only before the swap).
	 *
	 * @param Job $job Job.
	 * @return bool
	 */
	public static function cancel( Job $job ) {
		if ( ! empty( $job->data['swapped'] ) || in_array( $job->data['stage'], array( 'swap', 'finalize' ), true ) ) {
			return false;
		}
		self::cleanup_db( $job );
		unset( $job->data['enc_key'] );
		$files                   = (int) $job->data['extract']['files'];
		$job->data['status']     = 'cancelled';
		$job->data['message']    = $files
			/* translators: %d: number of files */
			? sprintf( __( 'Import cancelled. The database was not changed. %d files had already been restored and were kept.', 'doruva-migrate' ), $files )
			: __( 'Import cancelled. Nothing was changed on this site.', 'doruva-migrate' );
		$job->save();
		return true;
	}
}
