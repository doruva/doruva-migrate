<?php
/**
 * SQL literal helpers.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Static SQL helpers (MySQL dialect, also understood by the SQLite integration).
 */
class Sql {

	/**
	 * Quote an identifier.
	 *
	 * @param string $name Identifier.
	 * @return string
	 */
	public static function ident( $name ) {
		return '`' . str_replace( '`', '``', (string) $name ) . '`';
	}

	/**
	 * Quote a string literal. Newlines are escaped so a statement never spans lines.
	 *
	 * @param string|null $value Value.
	 * @return string
	 */
	public static function quote( $value ) {
		if ( null === $value ) {
			return 'NULL';
		}
		return "'" . strtr(
			(string) $value,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				"\x1a" => '\\Z',
			)
		) . "'";
	}

	/**
	 * Hex literal for binary data.
	 *
	 * @param string|null $value Value.
	 * @return string
	 */
	public static function hex( $value ) {
		if ( null === $value ) {
			return 'NULL';
		}
		if ( '' === $value ) {
			return "''";
		}
		return "X'" . bin2hex( $value ) . "'";
	}

	/**
	 * Escape a LIKE pattern part (backslash is the escape character).
	 *
	 * @param string $s String.
	 * @return string
	 */
	public static function like( $s ) {
		return addcslashes( (string) $s, '_%\\' );
	}

	/**
	 * Whether a column type is binary.
	 *
	 * @param string $type Column type.
	 * @return bool
	 */
	public static function is_binary_type( $type ) {
		return (bool) preg_match( '/^(tiny|medium|long)?blob|^(var)?binary|^bit/i', (string) $type );
	}

	/**
	 * Whether a column type stores text that may contain URLs.
	 *
	 * @param string $type Column type.
	 * @return bool
	 */
	public static function is_text_type( $type ) {
		return (bool) preg_match( '/char|text|json|enum|set/i', (string) $type ) && ! self::is_binary_type( $type );
	}

	/**
	 * Whether a column type is an integer.
	 *
	 * @param string $type Column type.
	 * @return bool
	 */
	public static function is_int_type( $type ) {
		return (bool) preg_match( '/int/i', (string) $type );
	}
}
