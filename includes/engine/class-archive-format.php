<?php
/**
 * The .doruva archive container format.
 *
 * Layout (all integers big endian):
 *
 *   Header (64 bytes)  "DORUVAMG" | u8 version | u8 flags | 16 bytes salt | 32 bytes password verifier | padding
 *   Entry              "E" | u16 path length | path | u64 size hint | u32 mtime
 *   Block (0..n)       "B" | u8 flags | u32 stored length | u32 raw length | u32 crc32(raw) | stored bytes
 *   Entry end          "Z" | u64 raw bytes written
 *   ... more entries ...
 *   manifest.json entry (never encrypted, never compressed)
 *   Trailer (64 bytes) "DRVTRAIL" | u64 offset of manifest entry | u64 entry count | 40 chars chain digest
 *
 * The format is append-only, so writing can be resumed in a later request by
 * truncating the file to the last committed offset. Every block carries its
 * own CRC32, and a chained SHA-1 digest over all entries and blocks is stored
 * in the trailer and in the manifest to detect missing, reordered or
 * truncated data.
 *
 * This class has no WordPress dependencies: it is also bundled into the
 * standalone emergency restore script.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Format constants and helpers.
 */
class Archive_Format {

	const MAGIC          = 'DORUVAMG';
	const TRAILER_MAGIC  = 'DRVTRAIL';
	const VERSION        = 1;
	const HEADER_SIZE    = 64;
	const TRAILER_SIZE   = 64;
	const FLAG_ENCRYPTED = 1;
	const BLOCK_DEFLATE  = 1;
	const BLOCK_ENCRYPT  = 2;
	const BLOCK_HEADER   = 14;
	const BLOCK_SIZE     = 1048576;
	const MAX_BLOCK      = 16777216;
	const MANIFEST_NAME  = 'manifest.json';
	const DATABASE_NAME  = 'database.sql';
	const EXTENSION      = 'doruva';

	/**
	 * Pack an unsigned 64 bit integer.
	 *
	 * @param int $n Number.
	 * @return string
	 */
	public static function u64( $n ) {
		return pack( 'J', (int) $n );
	}

	/**
	 * Unpack an unsigned 64 bit integer.
	 *
	 * @param string $s 8 bytes.
	 * @return int
	 */
	public static function read_u64( $s ) {
		$a = unpack( 'J', $s );
		return (int) $a[1];
	}

	/**
	 * Update the chain digest.
	 *
	 * @param string $chain Previous digest.
	 * @param string $piece Piece of data describing the record.
	 * @return string
	 */
	public static function chain( $chain, $piece ) {
		return sha1( $chain . '|' . $piece );
	}

	/**
	 * Whether data of this file is worth compressing.
	 *
	 * @param string $path Relative path.
	 * @return bool
	 */
	public static function is_compressible( $path ) {
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$raw = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp4', 'm4v', 'mov', 'webm', 'mp3', 'm4a', 'ogg', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'woff', 'woff2', 'pdf', 'doruva', 'wpress' );
		return ! in_array( $ext, $raw, true );
	}

	/**
	 * Validate and normalise a relative archive path. Returns false for unsafe paths.
	 *
	 * @param string $path Path stored in the archive.
	 * @return string|false
	 */
	public static function safe_path( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		if ( '' === $path || false !== strpos( $path, "\0" ) || '/' === $path[0] || preg_match( '#^[a-zA-Z]:#', $path ) ) {
			return false;
		}
		foreach ( explode( '/', $path ) as $part ) {
			// "." segments are rejected too: "core/./wp-config.php" must not slip past
			// the protected-name checks that compare path segments.
			if ( '..' === $part || '.' === $part || '' === $part ) {
				return false;
			}
		}
		return $path;
	}
}
