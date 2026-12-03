<?php
/**
 * Optional archive encryption (AES-256-CBC per block, PBKDF2 key derivation).
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text. They are never echoed as HTML: the REST layer returns them as JSON and the admin UI renders them with textContent.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Crypto helpers. No WordPress dependencies.
 */
class Crypto {

	const CIPHER     = 'aes-256-cbc';
	const ITERATIONS = 100000;

	/**
	 * Whether encryption is available on this server.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'openssl_encrypt' ) && function_exists( 'hash_pbkdf2' )
			&& in_array( self::CIPHER, array_map( 'strtolower', openssl_get_cipher_methods() ), true );
	}

	/**
	 * Derive a binary 32 byte key from a password.
	 *
	 * @param string $password Password.
	 * @param string $salt     16 byte salt.
	 * @return string
	 */
	public static function derive_key( $password, $salt ) {
		return hash_pbkdf2( 'sha256', (string) $password, $salt, self::ITERATIONS, 32, true );
	}

	/**
	 * Password verifier stored in the archive header.
	 *
	 * @param string $key Binary key.
	 * @return string 32 bytes.
	 */
	public static function verifier( $key ) {
		return hash_hmac( 'sha256', 'doruva-migrate-verifier', $key, true );
	}

	/**
	 * Encrypt a block.
	 *
	 * @param string $data Plain data.
	 * @param string $key  Binary key.
	 * @return string IV + ciphertext.
	 * @throws \RuntimeException When OpenSSL fails.
	 */
	public static function encrypt( $data, $key ) {
		$iv  = random_bytes( 16 );
		$out = openssl_encrypt( $data, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $out ) {
			throw new \RuntimeException( 'Encryption failed.' );
		}
		return $iv . $out;
	}

	/**
	 * Decrypt a block.
	 *
	 * @param string $data IV + ciphertext.
	 * @param string $key  Binary key.
	 * @return string|false
	 */
	public static function decrypt( $data, $key ) {
		if ( strlen( $data ) < 32 ) {
			return false;
		}
		return openssl_decrypt( substr( $data, 16 ), self::CIPHER, $key, OPENSSL_RAW_DATA, substr( $data, 0, 16 ) );
	}
}
