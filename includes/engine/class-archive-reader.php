<?php
/**
 * Streaming archive reader.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text. They are never echoed as HTML: the REST layer returns them as JSON and the admin UI renders them with textContent.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Reads .doruva archives record by record from any offset.
 */
class Archive_Reader {

	/**
	 * File handle.
	 *
	 * @var resource
	 */
	private $fh;

	/**
	 * Archive path.
	 *
	 * @var string
	 */
	private $path;

	/**
	 * File size.
	 *
	 * @var int
	 */
	private $size;

	/**
	 * Header flags.
	 *
	 * @var int
	 */
	private $flags = 0;

	/**
	 * Salt.
	 *
	 * @var string
	 */
	private $salt = '';

	/**
	 * Verifier.
	 *
	 * @var string
	 */
	private $verifier = '';

	/**
	 * Offset of the manifest entry (= end of content).
	 *
	 * @var int
	 */
	private $manifest_offset = 0;

	/**
	 * Number of entries (excluding manifest).
	 *
	 * @var int
	 */
	private $entry_count = 0;

	/**
	 * Chain digest from the trailer.
	 *
	 * @var string
	 */
	private $chain = '';

	/**
	 * Binary key.
	 *
	 * @var string|null
	 */
	private $key = null;

	/**
	 * Open and validate the container structure.
	 *
	 * @param string $path Archive path.
	 * @throws \RuntimeException When the file is not a valid, complete archive.
	 */
	public function __construct( $path ) {
		$this->path = $path;
		$this->fh   = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $this->fh ) {
			throw new \RuntimeException( 'The archive file could not be opened.' );
		}
		fseek( $this->fh, 0, SEEK_END );
		$this->size = ftell( $this->fh );
		if ( $this->size < Archive_Format::HEADER_SIZE + Archive_Format::TRAILER_SIZE ) {
			throw new \RuntimeException( 'The file is too small to be a Doruva Migrate archive.' );
		}
		fseek( $this->fh, 0 );
		$header = fread( $this->fh, Archive_Format::HEADER_SIZE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( Archive_Format::MAGIC !== substr( $header, 0, 8 ) ) {
			throw new \RuntimeException( 'This is not a Doruva Migrate archive (.doruva).' );
		}
		if ( ord( $header[8] ) > Archive_Format::VERSION ) {
			throw new \RuntimeException( 'This archive was created by a newer version of Doruva Migrate. Please update the plugin.' );
		}
		$this->flags    = ord( $header[9] );
		$this->salt     = substr( $header, 10, 16 );
		$this->verifier = substr( $header, 26, 32 );

		fseek( $this->fh, $this->size - Archive_Format::TRAILER_SIZE );
		$trailer = fread( $this->fh, Archive_Format::TRAILER_SIZE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( Archive_Format::TRAILER_MAGIC !== substr( $trailer, 0, 8 ) ) {
			throw new \RuntimeException( 'The archive is incomplete or truncated (missing end marker). It was probably not fully uploaded or downloaded.' );
		}
		$this->manifest_offset = Archive_Format::read_u64( substr( $trailer, 8, 8 ) );
		$this->entry_count     = Archive_Format::read_u64( substr( $trailer, 16, 8 ) );
		$this->chain           = rtrim( substr( $trailer, 24, 40 ), "\0" );
		if ( $this->manifest_offset < Archive_Format::HEADER_SIZE || $this->manifest_offset >= $this->size - Archive_Format::TRAILER_SIZE ) {
			throw new \RuntimeException( 'The archive end marker is corrupted.' );
		}
		fseek( $this->fh, Archive_Format::HEADER_SIZE );
	}

	/**
	 * Close the file.
	 */
	public function close() {
		if ( $this->fh ) {
			fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$this->fh = null;
		}
	}

	/**
	 * Whether the archive is password protected.
	 *
	 * @return bool
	 */
	public function is_encrypted() {
		return (bool) ( $this->flags & Archive_Format::FLAG_ENCRYPTED );
	}

	/**
	 * Salt used for key derivation.
	 *
	 * @return string
	 */
	public function salt() {
		return $this->salt;
	}

	/**
	 * Check a password and remember the key when correct.
	 *
	 * @param string $password Password.
	 * @return string|false Binary key or false.
	 */
	public function unlock( $password ) {
		if ( ! $this->is_encrypted() ) {
			return '';
		}
		if ( ! Crypto::available() ) {
			throw new \RuntimeException( 'This archive is encrypted but OpenSSL is not available on this server.' );
		}
		$key = Crypto::derive_key( $password, $this->salt );
		if ( ! hash_equals( $this->verifier, Crypto::verifier( $key ) ) ) {
			return false;
		}
		$this->key = $key;
		return $key;
	}

	/**
	 * Set an already derived key.
	 *
	 * @param string $key Binary key.
	 * @return bool
	 */
	public function set_key( $key ) {
		if ( ! hash_equals( $this->verifier, Crypto::verifier( $key ) ) ) {
			return false;
		}
		$this->key = $key;
		return true;
	}

	/**
	 * Archive size in bytes.
	 *
	 * @return int
	 */
	public function size() {
		return $this->size;
	}

	/**
	 * Offset where content ends (manifest entry start).
	 *
	 * @return int
	 */
	public function content_end() {
		return $this->manifest_offset;
	}

	/**
	 * Expected chain digest.
	 *
	 * @return string
	 */
	public function chain() {
		return $this->chain;
	}

	/**
	 * Number of entries.
	 *
	 * @return int
	 */
	public function entry_count() {
		return $this->entry_count;
	}

	/**
	 * Read and decode the manifest.
	 *
	 * @return array
	 * @throws \RuntimeException When missing or invalid.
	 */
	public function manifest() {
		$pos  = $this->tell();
		$json = '';
		$this->seek( $this->manifest_offset );
		$this->reading_manifest = true;
		try {
			$rec = $this->next();
			if ( ! $rec || 'E' !== $rec['t'] || Archive_Format::MANIFEST_NAME !== $rec['path'] ) {
				throw new \RuntimeException( 'The archive manifest is missing.' );
			}
			while ( true ) {
				$rec = $this->next();
				if ( ! $rec || 'Z' === $rec['t'] ) {
					break;
				}
				if ( 'B' === $rec['t'] ) {
					$json .= $rec['data'];
					if ( strlen( $json ) > Archive_Format::MAX_BLOCK ) {
						throw new \RuntimeException( 'The archive manifest is invalid.' );
					}
				}
			}
		} finally {
			$this->reading_manifest = false;
			$this->seek( $pos );
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['format'] ) || 'doruva-migrate' !== $data['format'] ) {
			throw new \RuntimeException( 'The archive manifest is invalid.' );
		}
		return $data;
	}

	/**
	 * Current offset.
	 *
	 * @return int
	 */
	public function tell() {
		return ftell( $this->fh );
	}

	/**
	 * Seek to an offset.
	 *
	 * @param int $offset Offset.
	 */
	public function seek( $offset ) {
		fseek( $this->fh, (int) $offset );
	}

	/**
	 * Read exactly $n bytes.
	 *
	 * @param int $n Bytes.
	 * @return string
	 * @throws \RuntimeException When the file ends early.
	 */
	private function read( $n ) {
		if ( $n <= 0 ) {
			return '';
		}
		$buf = '';
		while ( strlen( $buf ) < $n ) {
			$chunk = fread( $this->fh, $n - strlen( $buf ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk || '' === $chunk ) {
				throw new \RuntimeException( 'Unexpected end of archive. The file is truncated or corrupted.' );
			}
			$buf .= $chunk;
		}
		return $buf;
	}

	/**
	 * Read the next record.
	 *
	 * Returns array with key 't':
	 *   'E' => path, size, mtime
	 *   'B' => data (decoded raw bytes; or null when $decode is false), raw_len, crc
	 *   'Z' => size
	 *   'END' when the content area is exhausted (manifest reached).
	 *
	 * @param bool $decode Decode block payloads.
	 * @return array|null
	 * @throws \RuntimeException On corruption.
	 */
	public function next( $decode = true ) {
		$pos = $this->tell();
		if ( $pos === $this->manifest_offset && ! $this->reading_manifest ) {
			return array( 't' => 'END' );
		}
		if ( $pos >= $this->size - Archive_Format::TRAILER_SIZE ) {
			return null;
		}
		$type = $this->read( 1 );
		if ( 'E' === $type ) {
			$len   = unpack( 'n', $this->read( 2 ) );
			$path  = $this->read( $len[1] );
			$size  = Archive_Format::read_u64( $this->read( 8 ) );
			$mtime = unpack( 'N', $this->read( 4 ) );
			return array(
				't'     => 'E',
				'path'  => $path,
				'size'  => $size,
				'mtime' => $mtime[1],
			);
		}
		if ( 'B' === $type ) {
			$head   = $this->read( 13 );
			$flags  = ord( $head[0] );
			$stored = unpack( 'N', substr( $head, 1, 4 ) );
			$raw    = unpack( 'N', substr( $head, 5, 4 ) );
			$crc    = unpack( 'N', substr( $head, 9, 4 ) );
			$stored = $stored[1];
			$raw    = $raw[1];
			$crc    = $crc[1];
			if ( $stored > Archive_Format::MAX_BLOCK || $raw > Archive_Format::MAX_BLOCK ) {
				throw new \RuntimeException( 'Corrupted block header in archive.' );
			}
			if ( ! $decode ) {
				$this->seek( $this->tell() + $stored );
				return array(
					't'       => 'B',
					'data'    => null,
					'raw_len' => $raw,
					'crc'     => $crc,
				);
			}
			$payload = $this->read( $stored );
			if ( $flags & Archive_Format::BLOCK_ENCRYPT ) {
				if ( ! $this->key ) {
					throw new \RuntimeException( 'This archive is encrypted. A password is required.' );
				}
				$payload = Crypto::decrypt( $payload, $this->key );
				if ( false === $payload ) {
					throw new \RuntimeException( 'Could not decrypt a block of the archive (wrong password or corrupted data).' );
				}
			}
			if ( $flags & Archive_Format::BLOCK_DEFLATE ) {
				// Never inflate more than the announced raw length (decompression bombs).
				$payload = @gzinflate( $payload, max( 1, $raw ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( false === $payload ) {
					throw new \RuntimeException( 'Could not decompress a block of the archive (corrupted data).' );
				}
			}
			if ( strlen( $payload ) !== $raw || crc32( $payload ) !== $crc ) {
				throw new \RuntimeException( sprintf( 'Checksum mismatch at byte %d of the archive. The file is corrupted.', $pos ) );
			}
			return array(
				't'       => 'B',
				'data'    => $payload,
				'raw_len' => $raw,
				'crc'     => $crc,
			);
		}
		if ( 'Z' === $type ) {
			return array(
				't'    => 'Z',
				'size' => Archive_Format::read_u64( $this->read( 8 ) ),
			);
		}
		throw new \RuntimeException( sprintf( 'Unknown record type at byte %d of the archive. The file is corrupted.', $pos ) );
	}

	/**
	 * Set while the manifest itself is being read.
	 *
	 * @var bool
	 */
	private $reading_manifest = false;
}
