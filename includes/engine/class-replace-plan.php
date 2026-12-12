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
	 * Compare two URLs by host, port and path (scheme and trailing slash ignored).
	 *
	 * @param string $a URL.
	 * @param string $b URL.
	 * @return bool
	 */
	public static function same_url( $a, $b ) {
		$x = self::split_url( $a );
		$y = self::split_url( $b );
		if ( ! $x || ! $y ) {
			return rtrim( (string) $a, '/' ) === rtrim( (string) $b, '/' );
		}
		return strtolower( $x['rest'] ) === strtolower( $y['rest'] );
	}

	/**
	 * Distinct URLs (compared with same_url), without trailing slashes, first spelling wins.
	 *
	 * @param array $urls URLs.
	 * @return array
	 */
	public static function unique_urls( array $urls ) {
		$out = array();
		foreach ( $urls as $u ) {
			$u = rtrim( trim( (string) $u ), '/' );
			if ( '' === $u || ! self::split_url( $u ) ) {
				continue;
			}
			foreach ( $out as $o ) {
				if ( self::same_url( $o, $u ) ) {
					continue 2;
				}
			}
			$out[] = $u;
		}
		return $out;
	}

	/**
	 * Move a URL from one root to another: rebase( 'https://a.com/wp-content', array( array( 'https://a.com', 'http://b:8080' ) ) )
	 * gives 'http://b:8080/wp-content'. The first matching root wins; the URL is returned unchanged when none matches.
	 *
	 * @param string $url     URL.
	 * @param array  $aliases List of array( current root, alternative root ).
	 * @return string
	 */
	public static function rebase( $url, array $aliases ) {
		$url = rtrim( trim( (string) $url ), '/' );
		$u   = self::split_url( $url );
		if ( ! $u ) {
			return $url;
		}
		foreach ( $aliases as $alias ) {
			$from = self::split_url( $alias[0] );
			$to   = rtrim( trim( (string) $alias[1] ), '/' );
			if ( ! $from || '' === $to ) {
				continue;
			}
			$len = strlen( $from['rest'] );
			if ( 0 === strncasecmp( $u['rest'], $from['rest'], $len ) && ( strlen( $u['rest'] ) === $len || '/' === $u['rest'][ $len ] ) ) {
				return $to . substr( $u['rest'], $len );
			}
		}
		return $url;
	}

	/**
	 * Every alternative spelling of the source root URLs.
	 *
	 * The manifest's home / siteurl are what get_option() returned during the
	 * export, which is the WP_HOME / WP_SITEURL constant when one is defined.
	 * home_db / siteurl_db are the values stored in the database (the ones
	 * the content was written with) and source_urls lists any further root
	 * address of the source (also the stored values found in an imported
	 * dump, which recovers archives made before these keys existed).
	 *
	 * @param array $from Source description.
	 * @return array List of array( url, root key: home|siteurl ).
	 */
	public static function source_roots( array $from ) {
		$roots = array();
		if ( ! empty( $from['siteurl_db'] ) ) {
			$roots[] = array( (string) $from['siteurl_db'], 'siteurl' );
		}
		if ( ! empty( $from['home_db'] ) ) {
			$roots[] = array( (string) $from['home_db'], 'home' );
		}
		$list = isset( $from['source_urls'] ) && is_array( $from['source_urls'] ) ? $from['source_urls'] : array();
		foreach ( $list as $u ) {
			if ( ! is_string( $u ) || '' === trim( $u ) ) {
				continue;
			}
			$is_site = ( ! empty( $from['siteurl'] ) && self::same_url( $u, $from['siteurl'] ) ) || ( ! empty( $from['siteurl_db'] ) && self::same_url( $u, $from['siteurl_db'] ) );
			$is_home = ( ! empty( $from['home'] ) && self::same_url( $u, $from['home'] ) ) || ( ! empty( $from['home_db'] ) && self::same_url( $u, $from['home_db'] ) );
			$roots[] = array( $u, $is_site && ! $is_home ? 'siteurl' : 'home' );
		}
		$out = array();
		foreach ( $roots as $r ) {
			$key = strtolower( (string) ( self::split_url( $r[0] ) ? self::split_url( $r[0] )['rest'] : $r[0] ) ) . '|' . $r[1];
			if ( ! self::split_url( $r[0] ) || isset( $out[ $key ] ) ) {
				continue;
			}
			if ( ! empty( $from[ $r[1] ] ) && self::same_url( $r[0], $from[ $r[1] ] ) ) {
				continue; // Same as the primary root; its pairs exist already.
			}
			$out[ $key ] = array( rtrim( trim( $r[0] ), '/' ), $r[1] );
		}
		return array_values( $out );
	}

	/**
	 * Every source URL that must disappear after the migration, mapped to its target.
	 *
	 * @param array $from Source.
	 * @param array $to   Target.
	 * @return array List of array( old url, new url ), primary roots first.
	 */
	public static function url_map( array $from, array $to ) {
		$keys = array( 'uploads_url', 'content_url', 'home', 'siteurl' );
		$map  = array();
		foreach ( $keys as $k ) {
			if ( ! empty( $from[ $k ] ) && ! empty( $to[ $k ] ) ) {
				$map[] = array( (string) $from[ $k ], (string) $to[ $k ] );
			}
		}
		foreach ( array( 'uploads_url_db' => 'uploads_url', 'content_url_db' => 'content_url' ) as $k => $t ) {
			if ( ! empty( $from[ $k ] ) && ! empty( $to[ $t ] ) ) {
				$map[] = array( (string) $from[ $k ], (string) $to[ $t ] );
			}
		}
		foreach ( self::source_roots( $from ) as $root ) {
			list( $alias, $rk ) = $root;
			if ( empty( $from[ $rk ] ) || empty( $to[ $rk ] ) ) {
				continue;
			}
			foreach ( $keys as $k ) {
				if ( empty( $from[ $k ] ) || empty( $to[ $k ] ) ) {
					continue;
				}
				$src = $k === $rk ? $alias : self::rebase( $from[ $k ], array( array( $from[ $rk ], $alias ) ) );
				if ( $k !== $rk && self::same_url( $src, $from[ $k ] ) ) {
					continue; // Not below this root.
				}
				$map[] = array( $src, (string) $to[ $k ] );
			}
		}
		return $map;
	}

	/**
	 * Build all pairs from a source and a target environment description.
	 *
	 * Keys: home, siteurl, uploads_url, content_url, uploads_dir, content_dir, abspath
	 * and optionally home_db, siteurl_db, uploads_url_db, content_url_db, source_urls.
	 * Every distinct source URL gets every variant; the result has no duplicate
	 * search string and the longest search comes first.
	 *
	 * @param array $from Source.
	 * @param array $to   Target.
	 * @return array
	 */
	public static function build( array $from, array $to ) {
		$pairs = array();
		foreach ( self::url_map( $from, $to ) as $m ) {
			$pairs = array_merge( $pairs, self::url_pairs( $m[0], $m[1] ) );
		}
		foreach ( array( 'uploads_dir', 'content_dir', 'abspath' ) as $k ) {
			if ( ! empty( $from[ $k ] ) && ! empty( $to[ $k ] ) ) {
				$pairs = array_merge( $pairs, self::path_pairs( $from[ $k ], $to[ $k ] ) );
			}
		}
		// De-duplicate by search string, first one wins (primary roots before aliases, home before siteurl).
		$seen = array();
		$out  = array();
		foreach ( $pairs as $p ) {
			if ( isset( $seen[ $p[0] ] ) || $p[0] === $p[1] ) {
				continue;
			}
			$seen[ $p[0] ] = true;
			$out[]         = $p;
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strlen( $b[0] ) - strlen( $a[0] );
			}
		);
		return $out;
	}

	/**
	 * Host-and-path needles of every source root URL, for counting leftovers.
	 *
	 * @param array $from Source.
	 * @param array $to   Target.
	 * @return array List of array( url, needle, replace ). Roots whose text is part of
	 *               the new address (ex.com -> ex.com/sub) are left out because
	 *               a LIKE count cannot tell them apart.
	 */
	public static function leftover_roots( array $from, array $to ) {
		$roots = array();
		foreach ( array( 'home', 'siteurl' ) as $k ) {
			if ( ! empty( $from[ $k ] ) && ! empty( $to[ $k ] ) ) {
				$roots[] = array( (string) $from[ $k ], (string) $to[ $k ] );
			}
		}
		foreach ( self::source_roots( $from ) as $r ) {
			if ( ! empty( $to[ $r[1] ] ) ) {
				$roots[] = array( $r[0], (string) $to[ $r[1] ] );
			}
		}
		$targets = array();
		foreach ( array( 'home', 'siteurl' ) as $k ) {
			$t = ! empty( $to[ $k ] ) ? self::split_url( $to[ $k ] ) : null;
			if ( $t ) {
				$targets[] = strtolower( $t['rest'] );
			}
		}
		$out = array();
		foreach ( $roots as $r ) {
			$s = self::split_url( $r[0] );
			if ( ! $s ) {
				continue;
			}
			$key = strtolower( $s['rest'] );
			$key = 0 === strpos( $key, 'www.' ) ? substr( $key, 4 ) : $key;
			foreach ( $targets as $t ) {
				if ( false !== strpos( $t, $key ) ) {
					continue 2;
				}
			}
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array( rtrim( $r[0], '/' ), rtrim( $r[1], '/' ) );
			}
		}
		$list = array();
		foreach ( $out as $rest => $r ) {
			$list[] = array(
				'url'     => $r[0],
				'needle'  => $rest,
				'replace' => $r[1],
			);
		}
		return $list;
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
		foreach ( self::source_roots( $from ) as $r ) {
			if ( ! empty( $to[ $r[1] ] ) ) {
				$key         = $r[0] . ' => ' . rtrim( $to[ $r[1] ], '/\\' );
				$out[ $key ] = array( $r[0], rtrim( $to[ $r[1] ], '/\\' ) );
			}
		}
		return array_values( $out );
	}
}
