<?php
/**
 * Builds the list of search/replace pairs for a migration.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Generates every textual variant of the old URLs and paths.
 *
 * URL variants: http, https, protocol-relative (//host), with and without
 * www, JSON-escaped (http:\/\/host), URL-encoded (upper and lower case hex)
 * and double URL-encoded. Path variants: forward and back slashes, JSON
 * escaped, lower case drive letter. No WordPress dependencies.
 */
class Replace_Plan {

	/**
	 * Split a URL into scheme and "host[:port]/path".
	 *
	 * @param string $url URL.
	 * @return array|null
	 */
	public static function split_url( $url ) {
		$url = rtrim( trim( (string) $url ), '/' );
		if ( preg_match( '#^([a-z][a-z0-9+.\-]*):\/\/(.+)$#i', $url, $m ) ) {
			$scheme = strtolower( $m[1] );
			$rest   = $m[2];
		} elseif ( 0 === strpos( $url, '//' ) ) {
			$scheme = '';
			$rest   = substr( $url, 2 );
		} else {
			return null;
		}
		$slash = strpos( $rest, '/' );
		$host  = false === $slash ? $rest : substr( $rest, 0, $slash );
		if ( '' === $host ) {
			return null;
		}
		return array(
			'scheme' => $scheme,
			'host'   => strtolower( $host ),
			'rest'   => strtolower( $host ) . ( false === $slash ? '' : substr( $rest, $slash ) ),
		);
	}

	/**
	 * JSON-escape slashes.
	 *
	 * @param string $s String.
	 * @return string
	 */
	private static function json( $s ) {
		return str_replace( '/', '\\/', $s );
	}

	/**
	 * URL-encode with lower case hex digits.
	 *
	 * @param string $s Encoded string.
	 * @return string
	 */
	private static function lower_hex( $s ) {
		return preg_replace_callback(
			'/%[0-9A-F]{2}/',
			static function ( $m ) {
				return strtolower( $m[0] );
			},
			$s
		);
	}

	/**
	 * URL pairs.
	 *
	 * @param string $old Old URL.
	 * @param string $new New URL.
	 * @return array List of array( search, replace, true ).
	 */
	public static function url_pairs( $old, $new ) {
		$o = self::split_url( $old );
		$n = self::split_url( $new );
		if ( ! $o || ! $n ) {
			return array();
		}
		$nscheme = '' !== $n['scheme'] ? $n['scheme'] : ( '' !== $o['scheme'] ? $o['scheme'] : 'https' );
		$ncore   = $n['rest'];
		$cores   = array( $o['rest'] );
		$hostnp  = preg_replace( '/:\d+$/', '', $o['host'] );
		if ( ! filter_var( trim( $hostnp, '[]' ), FILTER_VALIDATE_IP ) ) {
			if ( 0 === strpos( $o['rest'], 'www.' ) ) {
				$cores[] = substr( $o['rest'], 4 );
			} else {
				$cores[] = 'www.' . $o['rest'];
			}
		}
		$pairs = array();
		foreach ( $cores as $oc ) {
			$forms = array(
				array( 'http://' . $oc, $nscheme . '://' . $ncore ),
				array( 'https://' . $oc, $nscheme . '://' . $ncore ),
				array( '//' . $oc, '//' . $ncore ),
			);
			foreach ( $forms as $f ) {
				$pairs[] = array( $f[0], $f[1], true );
				$pairs[] = array( self::json( $f[0] ), self::json( $f[1] ), true );
				$enc_s   = rawurlencode( $f[0] );
				$enc_r   = rawurlencode( $f[1] );
				$pairs[] = array( $enc_s, $enc_r, true );
				$pairs[] = array( self::lower_hex( $enc_s ), self::lower_hex( $enc_r ), true );
				$pairs[] = array( rawurlencode( $enc_s ), rawurlencode( $enc_r ), true );
			}
		}
		return $pairs;
	}

	/**
	 * Path pairs.
	 *
	 * @param string $old Old absolute path.
	 * @param string $new New absolute path.
	 * @return array
	 */
	public static function path_pairs( $old, $new ) {
		$of = rtrim( str_replace( '\\', '/', (string) $old ), '/' );
		$nf = rtrim( str_replace( '\\', '/', (string) $new ), '/' );
		if ( strlen( $of ) < 5 || '' === $nf || $of === $nf ) {
			return array();
		}
		// The target's native form: back slashes on Windows targets, forward slashes elsewhere.
		$native = false !== strpos( (string) $new, '\\' ) ? str_replace( '/', '\\', $nf ) : $nf;
		$ob     = str_replace( '/', '\\', $of );

		$base = array(
			array( $of, $nf ),
			array( $ob, $native ),
		);
		if ( preg_match( '/^[A-Z]:/', $of ) ) {
			$base[] = array( lcfirst( $of ), $nf );
			$base[] = array( lcfirst( $ob ), $native );
		}
		$pairs = array();
		foreach ( $base as $b ) {
			$pairs[] = array( $b[0], $b[1], true );
			// JSON escaped: "/" => "\/", "\" => "\\".
			$pairs[] = array( substr( json_encode( $b[0] ), 1, -1 ), substr( json_encode( $b[1] ), 1, -1 ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			// Double backslash escaped (e.g. inside SQL or PHP strings stored as text).
			if ( false !== strpos( $b[0], '\\' ) ) {
				$pairs[] = array( str_replace( '\\', '\\\\', $b[0] ), str_replace( '\\', '\\\\', $b[1] ), true );
			}
		}
		return $pairs;
	}

	/**
	 * Build all pairs from a source and a target environment description.
	 *
	 * Keys: home, siteurl, uploads_url, content_url, uploads_dir, content_dir, abspath.
	 *
	 * @param array $from Source.
	 * @param array $to   Target.
	 * @return array
	 */
	public static function build( array $from, array $to ) {
		$pairs = array();
		foreach ( array( 'uploads_url', 'content_url', 'home', 'siteurl' ) as $k ) {
			if ( ! empty( $from[ $k ] ) && ! empty( $to[ $k ] ) ) {
				$pairs = array_merge( $pairs, self::url_pairs( $from[ $k ], $to[ $k ] ) );
			}
		}
		foreach ( array( 'uploads_dir', 'content_dir', 'abspath' ) as $k ) {
			if ( ! empty( $from[ $k ] ) && ! empty( $to[ $k ] ) ) {
				$pairs = array_merge( $pairs, self::path_pairs( $from[ $k ], $to[ $k ] ) );
			}
		}
		// De-duplicate by search string, first one wins (home before siteurl).
		$seen = array();
		$out  = array();
		foreach ( $pairs as $p ) {
			if ( isset( $seen[ $p[0] ] ) || $p[0] === $p[1] ) {
				continue;
			}
			$seen[ $p[0] ] = true;
			$out[]         = $p;
		}
		return $out;
	}

	/**
	 * Human readable summary of the main mappings.
	 *
	 * @param array $from Source.
	 * @param array $to   Target.
	 * @return array List of array( from, to ).
	 */
	public static function summary( array $from, array $to ) {
		$out = array();
		foreach ( array( 'home', 'siteurl', 'uploads_url', 'abspath', 'content_dir', 'uploads_dir' ) as $k ) {
			if ( ! empty( $from[ $k ] ) && ! empty( $to[ $k ] ) && rtrim( $from[ $k ], '/\\' ) !== rtrim( $to[ $k ], '/\\' ) ) {
				$key         = rtrim( $from[ $k ], '/\\' ) . ' => ' . rtrim( $to[ $k ], '/\\' );
				$out[ $key ] = array( rtrim( $from[ $k ], '/\\' ), rtrim( $to[ $k ], '/\\' ) );
			}
		}
		return array_values( $out );
	}
}
