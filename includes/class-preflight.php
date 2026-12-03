<?php
/**
 * Pre-flight / system checks.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Server capability checks shown before an export or import.
 */
class Preflight {

	/**
	 * Estimated size of wp-content (bytes), computed with a time limit and cached.
	 *
	 * @return array size, files, complete.
	 */
	public static function content_size() {
		$cached = get_transient( 'doruva_mig_content_size' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$deadline = microtime( true ) + 3;
		$size     = 0;
		$files    = 0;
		$complete = true;
		$skip     = array_merge( Export_Job::SKIP_NAMES, Export_Job::CACHE_DIRS, Export_Job::FOREIGN_BACKUP_DIRS, array( basename( Storage::dir() ) ) );
		$stack    = array( wp_normalize_path( WP_CONTENT_DIR ) );
		while ( $stack ) {
			if ( microtime( true ) > $deadline ) {
				$complete = false;
				break;
			}
			$dir   = array_pop( $stack );
			$items = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $items ) {
				continue;
			}
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item || in_array( $item, $skip, true ) ) {
					continue;
				}
				$p = $dir . '/' . $item;
				if ( is_dir( $p ) ) {
					if ( ! is_link( $p ) ) {
						$stack[] = $p;
					}
				} else {
					$size += (int) @filesize( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					++$files;
				}
			}
		}
		$out = array(
			'size'     => $size,
			'files'    => $files,
			'complete' => $complete,
		);
		set_transient( 'doruva_mig_content_size', $out, HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * Run all checks.
	 *
	 * @return array
	 */
	public static function checks() {
		$checks  = array();
		$adapter = new Wpdb_Adapter();
		$content = self::content_size();
		$db_size = Environment::database_size();
		$free    = Storage::free_space();
		$estim   = (int) ( $content['size'] * 0.85 + $db_size * 0.5 );

		$checks[] = array(
			'id'     => 'php',
			'label'  => __( 'PHP version', 'doruva-migrate' ),
			'value'  => PHP_VERSION,
			'status' => version_compare( PHP_VERSION, '7.4', '>=' ) ? 'ok' : 'error',
		);
		$checks[] = array(
			'id'     => 'php64',
			'label'  => __( '64-bit PHP', 'doruva-migrate' ),
			'value'  => PHP_INT_SIZE >= 8 ? __( 'Yes', 'doruva-migrate' ) : __( 'No', 'doruva-migrate' ),
			'status' => PHP_INT_SIZE >= 8 ? 'ok' : 'warn',
			'hint'   => PHP_INT_SIZE >= 8 ? '' : __( 'Archives larger than 2 GB need 64-bit PHP.', 'doruva-migrate' ),
		);
		$mem      = Environment::ini_bytes( 'memory_limit' );
		$checks[] = array(
			'id'     => 'memory',
			'label'  => __( 'Memory limit', 'doruva-migrate' ),
			'value'  => (string) ini_get( 'memory_limit' ),
			'status' => ( $mem <= 0 || $mem >= 64 * MB_IN_BYTES ) ? 'ok' : 'warn',
			'hint'   => __( 'Doruva Migrate works in 1 MB blocks; 64 MB is plenty.', 'doruva-migrate' ),
		);
		$met      = (int) ini_get( 'max_execution_time' );
		$checks[] = array(
			'id'     => 'time',
			'label'  => __( 'Max execution time', 'doruva-migrate' ),
			'value'  => $met > 0 ? $met . ' s' : __( 'Unlimited', 'doruva-migrate' ),
			'status' => ( 0 === $met || $met >= 10 ) ? 'ok' : 'warn',
			/* translators: %d: seconds */
			'hint'   => sprintf( __( 'Work runs in steps of %d seconds, so short limits are fine.', 'doruva-migrate' ), Environment::step_seconds() ),
		);
		$checks[] = array(
			'id'     => 'upload',
			'label'  => __( 'Upload limit', 'doruva-migrate' ),
			'value'  => size_format( wp_max_upload_size() ),
			'status' => 'ok',
			/* translators: %s: chunk size */
			'hint'   => sprintf( __( 'Not a problem: archives are uploaded in %s chunks.', 'doruva-migrate' ), size_format( Uploader::chunk_size() ) ),
		);
		$checks[] = array(
			'id'     => 'zlib',
			'label'  => __( 'Compression (zlib)', 'doruva-migrate' ),
			'value'  => function_exists( 'gzdeflate' ) ? __( 'Available', 'doruva-migrate' ) : __( 'Missing', 'doruva-migrate' ),
			'status' => function_exists( 'gzdeflate' ) ? 'ok' : 'error',
		);
		$checks[] = array(
			'id'     => 'zip',
			'label'  => __( 'ZipArchive', 'doruva-migrate' ),
			'value'  => class_exists( 'ZipArchive' ) ? __( 'Available', 'doruva-migrate' ) : __( 'Missing', 'doruva-migrate' ),
			'status' => class_exists( 'ZipArchive' ) ? 'ok' : 'info',
			'hint'   => __( 'Not required: archives use their own streaming format. Only the emergency restore script uses it to unpack WordPress core.', 'doruva-migrate' ),
		);
		$checks[] = array(
			'id'     => 'openssl',
			'label'  => __( 'Encryption (OpenSSL)', 'doruva-migrate' ),
			'value'  => Crypto::available() ? __( 'Available', 'doruva-migrate' ) : __( 'Missing', 'doruva-migrate' ),
			'status' => Crypto::available() ? 'ok' : 'info',
			'hint'   => Crypto::available() ? '' : __( 'Password protected archives are not available.', 'doruva-migrate' ),
		);
		$writable = wp_is_writable( Storage::dir() );
		$checks[] = array(
			'id'     => 'backup_dir',
			'label'  => __( 'Backup folder writable', 'doruva-migrate' ),
			'value'  => 'wp-content/' . Storage::folder_name(),
			'status' => $writable ? 'ok' : 'error',
		);
		$cw       = wp_is_writable( WP_CONTENT_DIR );
		$checks[] = array(
			'id'     => 'content_dir',
			'label'  => __( 'wp-content writable', 'doruva-migrate' ),
			'value'  => $cw ? __( 'Yes', 'doruva-migrate' ) : __( 'No', 'doruva-migrate' ),
			'status' => $cw ? 'ok' : 'warn',
			'hint'   => $cw ? '' : __( 'Imports need to write themes, plugins and uploads.', 'doruva-migrate' ),
		);
		$checks[] = array(
			'id'     => 'database',
			'label'  => __( 'Database', 'doruva-migrate' ),
			'value'  => $adapter->server_version(),
			'status' => 'ok',
		);
		$checks[] = array(
			'id'     => 'estimate',
			'label'  => __( 'Estimated archive size', 'doruva-migrate' ),
			/* translators: 1: size, 2: number of files */
			'value'  => sprintf( __( '~%1$s (%2$s files)', 'doruva-migrate' ), size_format( max( $estim, 1 ) ), number_format_i18n( $content['files'] ) . ( $content['complete'] ? '' : '+' ) ),
			'status' => 'info',
		);
		$checks[] = array(
			'id'     => 'disk',
			'label'  => __( 'Free disk space', 'doruva-migrate' ),
			'value'  => null === $free ? __( 'Unknown', 'doruva-migrate' ) : size_format( $free ),
			'status' => ( null === $free || $free > $estim * 1.2 ) ? 'ok' : 'error',
			'hint'   => ( null === $free || $free > $estim * 1.2 ) ? '' : __( 'Not enough space for a full export. Exclude media or free up space.', 'doruva-migrate' ),
		);
		if ( is_multisite() ) {
			$checks[] = array(
				'id'     => 'multisite',
				'label'  => __( 'Multisite', 'doruva-migrate' ),
				'value'  => __( 'Not supported', 'doruva-migrate' ),
				'status' => 'error',
			);
		}
		return array(
			'checks'        => $checks,
			'content_bytes' => $content['size'],
			'db_bytes'      => $db_size,
			'estimate'      => $estim,
			'free'          => $free,
		);
	}
}
