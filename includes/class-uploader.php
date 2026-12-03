<?php
/**
 * Chunked uploads.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Receives archives in raw-body chunks. Raw request bodies are not limited
 * by upload_max_filesize, only by post_max_size, and the chunk size is chosen
 * below that limit.
 */
class Uploader {

	/**
	 * Chunk size the browser should use.
	 *
	 * @return int
	 */
	public static function chunk_size() {
		$post = Environment::ini_bytes( 'post_max_size' );
		$size = 5 * MB_IN_BYTES;
		if ( $post > 0 ) {
			$size = min( $size, (int) floor( $post * 0.8 ) );
		}
		return max( 256 * KB_IN_BYTES, $size );
	}

	/**
	 * Begin an upload.
	 *
	 * @param string $name Original file name.
	 * @param int    $size Total size.
	 * @return array
	 * @throws \RuntimeException On invalid input.
	 */
	public static function init( $name, $size ) {
		$name = sanitize_file_name( (string) $name );
		if ( ! preg_match( '/\.doruva$/i', $name ) ) {
			throw new \RuntimeException( esc_html( __( 'Please choose a .doruva archive created by Doruva Migrate.', 'doruva-migrate' ) ) );
		}
		$size = (int) $size;
		if ( $size < Archive_Format::HEADER_SIZE + Archive_Format::TRAILER_SIZE ) {
			throw new \RuntimeException( esc_html( __( 'The file is too small to be a valid archive.', 'doruva-migrate' ) ) );
		}
		$free = Storage::free_space();
		if ( null !== $free && $free < $size + 10 * MB_IN_BYTES ) {
			throw new \RuntimeException( esc_html( __( 'There is not enough free disk space for this upload.', 'doruva-migrate' ) ) );
		}
		Job::cleanup_old();
		$id   = strtolower( wp_generate_password( 20, false, false ) );
		$meta = array(
			'name' => $name,
			'size' => $size,
			'user' => get_current_user_id(),
		);
		file_put_contents( Storage::uploads_dir() . '/' . $id . '.json', wp_json_encode( $meta ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( Storage::uploads_dir() . '/' . $id . '.part', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return array(
			'id'         => $id,
			'chunk_size' => self::chunk_size(),
		);
	}

	/**
	 * Load upload metadata.
	 *
	 * @param string $id Id.
	 * @return array
	 * @throws \RuntimeException When unknown.
	 */
	private static function meta( $id ) {
		if ( ! preg_match( '/^[a-z0-9]{20}$/', (string) $id ) ) {
			throw new \RuntimeException( esc_html( __( 'Unknown upload.', 'doruva-migrate' ) ) );
		}
		$file = Storage::uploads_dir() . '/' . $id . '.json';
		if ( ! is_file( $file ) ) {
			throw new \RuntimeException( esc_html( __( 'Unknown upload.', 'doruva-migrate' ) ) );
		}
		$meta = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $meta ) ) {
			throw new \RuntimeException( esc_html( __( 'Unknown upload.', 'doruva-migrate' ) ) );
		}
		return $meta;
	}

	/**
	 * Append a chunk.
	 *
	 * @param string $id     Id.
	 * @param int    $offset Offset of this chunk.
	 * @param string $body   Bytes.
	 * @return int Bytes received so far.
	 * @throws \RuntimeException On mismatch.
	 */
	public static function chunk( $id, $offset, $body ) {
		$meta = self::meta( $id );
		$part = Storage::uploads_dir() . '/' . $id . '.part';
		clearstatcache( true, $part );
		$have = (int) filesize( $part );
		if ( (int) $offset !== $have ) {
			if ( (int) $offset < $have && (int) $offset + strlen( $body ) <= $have ) {
				return $have; // Retry of a chunk we already have.
			}
			/* translators: 1: expected offset, 2: received offset */
			throw new \RuntimeException( esc_html( sprintf( __( 'Upload out of sync (expected byte %1$d, got %2$d).', 'doruva-migrate' ), $have, (int) $offset ) ) );
		}
		if ( $have + strlen( $body ) > $meta['size'] ) {
			throw new \RuntimeException( esc_html( __( 'The upload is larger than announced.', 'doruva-migrate' ) ) );
		}
		$fh = fopen( $part, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh || fwrite( $fh, $body ) !== strlen( $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			throw new \RuntimeException( esc_html( __( 'Could not write the uploaded chunk. The disk may be full.', 'doruva-migrate' ) ) );
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $have + strlen( $body );
	}

	/**
	 * Finish: validate and move into the backups folder.
	 *
	 * @param string $id Id.
	 * @return string Archive name.
	 * @throws \RuntimeException On invalid archives.
	 */
	public static function complete( $id ) {
		$meta = self::meta( $id );
		$part = Storage::uploads_dir() . '/' . $id . '.part';
		clearstatcache( true, $part );
		if ( (int) filesize( $part ) !== (int) $meta['size'] ) {
			throw new \RuntimeException( esc_html( __( 'The upload is incomplete.', 'doruva-migrate' ) ) );
		}
		try {
			$reader   = new Archive_Reader( $part );
			$manifest = $reader->manifest();
			$reader->close();
		} catch ( \Exception $e ) {
			if ( isset( $reader ) ) {
				$reader->close();
			}
			wp_delete_file( $part );
			wp_delete_file( Storage::uploads_dir() . '/' . $id . '.json' );
			throw new \RuntimeException( esc_html( $e->getMessage() ) );
		}
		$name  = Storage::unique_name( $meta['name'] );
		$final = Storage::dir() . '/' . $name;
		if ( ! @rename( $part, $final ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			throw new \RuntimeException( esc_html( __( 'Could not store the uploaded archive.', 'doruva-migrate' ) ) );
		}
		wp_delete_file( Storage::uploads_dir() . '/' . $id . '.json' );
		Storage::write_meta( $name, Storage::meta_from_manifest( $final, $manifest, array( 'trigger' => 'upload' ) ) );
		return $name;
	}
}
