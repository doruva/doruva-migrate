<?php
/**
 * Import-from-URL download job (opt-in).
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads an archive in ranged chunks so large files work within short requests.
 */
class Download_Job {

	const CHUNK = 8388608;

	/**
	 * Start.
	 *
	 * @param string $url URL.
	 * @return Job
	 * @throws \RuntimeException When disabled or invalid.
	 */
	public static function start( $url ) {
		$settings = Settings::get();
		if ( empty( $settings['allow_url_import'] ) ) {
			throw new \RuntimeException( esc_html( __( 'Import from URL is disabled. Enable it in Doruva Migrate > Settings.', 'doruva-migrate' ) ) );
		}
		$url = esc_url_raw( trim( (string) $url ), array( 'http', 'https' ) );
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			throw new \RuntimeException( esc_html( __( 'Enter a valid public http(s) URL.', 'doruva-migrate' ) ) );
		}
		$path = wp_parse_url( $url, PHP_URL_PATH );
		$base = $path ? basename( $path ) : 'download';
		$name = Storage::unique_name( preg_replace( '/\.doruva$/i', '', $base ) . '-' . gmdate( 'Ymd-His' ) );
		return Job::create(
			'download',
			array(
				'stage'  => 'download',
				'url'    => $url,
				'name'   => $name,
				'tmp'    => Storage::uploads_dir() . '/' . $name . '.dl',
				'offset' => 0,
				'total'  => 0,
			)
		);
	}

	/**
	 * Step.
	 *
	 * @param Job $job Job.
	 * @throws \RuntimeException On HTTP errors.
	 */
	public static function step( Job $job ) {
		$d     = &$job->data;
		$start = (int) $d['offset'];
		$args  = array(
			'timeout'  => 60,
			'stream'   => true,
			'filename' => $d['tmp'] . '.chunk',
			'headers'  => array( 'Range' => 'bytes=' . $start . '-' . ( $start + self::CHUNK - 1 ) ),
		);
		// Never let a download fill the disk (also when the server ignores the range).
		$free = Storage::free_space();
		if ( null !== $free ) {
			if ( $free < self::CHUNK + 10 * MB_IN_BYTES ) {
				wp_delete_file( $d['tmp'] );
				throw new \RuntimeException( esc_html( __( 'There is not enough free disk space for this upload.', 'doruva-migrate' ) ) );
			}
			$args['limit_response_size'] = (int) ( $free - 10 * MB_IN_BYTES );
		}
		$res = wp_safe_remote_get( $d['url'], $args );
		if ( is_wp_error( $res ) ) {
			wp_delete_file( $d['tmp'] . '.chunk' );
			throw new \RuntimeException( esc_html( $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 206 !== $code && 200 !== $code ) {
			wp_delete_file( $d['tmp'] . '.chunk' );
			/* translators: %d: HTTP status code */
			throw new \RuntimeException( esc_html( sprintf( __( 'Download failed with HTTP status %d.', 'doruva-migrate' ), $code ) ) );
		}
		$chunk = $d['tmp'] . '.chunk';
		$len   = is_file( $chunk ) ? (int) filesize( $chunk ) : 0;
		$in    = fopen( $chunk, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out   = fopen( $d['tmp'], 200 === $code ? 'wb' : 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		stream_copy_to_stream( $in, $out );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		wp_delete_file( $chunk );

		$done = false;
		if ( 200 === $code ) {
			// Server ignored the range: the whole file was transferred at once.
			$d['offset'] = $len;
			$d['total']  = $len;
			$done        = true;
		} else {
			$d['offset'] = $start + $len;
			$range       = wp_remote_retrieve_header( $res, 'content-range' );
			if ( is_string( $range ) && preg_match( '#/(\d+)$#', $range, $m ) ) {
				$d['total'] = (int) $m[1];
			}
			$done = $len < self::CHUNK || ( $d['total'] && $d['offset'] >= $d['total'] );
		}
		$d['progress'] = $d['total'] ? 100 * $d['offset'] / $d['total'] : 50;
		$d['stats']    = array(
			'bytes' => $d['offset'],
			'total' => $d['total'],
		);
		if ( $done ) {
			$final = Storage::dir() . '/' . $d['name'];
			try {
				$reader = new Archive_Reader( $d['tmp'] );
				$reader->manifest();
				$reader->close();
			} catch ( \Exception $e ) {
				wp_delete_file( $d['tmp'] );
				throw new \RuntimeException( esc_html( $e->getMessage() ) );
			}
			if ( ! @rename( $d['tmp'], $final ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				throw new \RuntimeException( esc_html( __( 'Could not move the downloaded archive.', 'doruva-migrate' ) ) );
			}
			$reader = new Archive_Reader( $final );
			Storage::write_meta( $d['name'], Storage::meta_from_manifest( $final, $reader->manifest(), array( 'trigger' => 'url' ) ) );
			$reader->close();
			$d['status']   = 'done';
			$d['stage']    = 'done';
			$d['progress'] = 100;
			$d['result']   = array(
				'name' => $d['name'],
				'size' => filesize( $final ),
			);
		}
		$job->save();
	}

	/**
	 * Cancel.
	 *
	 * @param Job $job Job.
	 */
	public static function cancel( Job $job ) {
		wp_delete_file( $job->data['tmp'] );
		wp_delete_file( $job->data['tmp'] . '.chunk' );
		$job->data['status']  = 'cancelled';
		$job->data['message'] = __( 'Download cancelled.', 'doruva-migrate' );
		$job->save();
	}
}
