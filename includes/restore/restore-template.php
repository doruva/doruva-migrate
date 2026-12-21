<?php
/**
 * Template of the standalone emergency restore script.
 *
 * This file is never executed inside WordPress. Restore_Script::generate()
 * takes everything after the body marker below, prepends the
 * WordPress-independent engine classes and a password hash, and offers the
 * result as a download (doruva-restore-<key>.php).
 *
 * The generated script restores a backup archive over a WordPress
 * installation whose admin area cannot be reached. It runs without loading
 * WordPress, so it cannot use WordPress APIs: request values are sanitized by
 * the input helpers of this class and output is escaped with
 * htmlspecialchars() through the e() helper. It does not download code and
 * does not write wp-config.php or .htaccess: the database settings are read
 * from the existing wp-config.php. Its own state and the temporary database
 * dump are non-executable data files in a protected work folder inside
 * wp-content/uploads, which is removed when the restore finishes.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.WP.AlternativeFunctions, WordPress.DB.RestrictedFunctions, WordPress.PHP.NoSilencedErrors, WordPress.WP.GlobalVariablesOverride, WordPress.PHP.DiscouragedPHPFunctions, WordPress.DateTime.RestrictedFunctions, WordPress.PHP.DevelopmentFunctions, WordPress.WP.EnqueuedResources, WordPress.Security.SafeRedirect, WordPress.NamingConventions.PrefixAllGlobals, Generic.PHP.DisallowShortOpenTag, WordPress.WP.I18n

// @@DORUVA-RESTORE-BODY@@

/**
 * Standalone restore application.
 */
class Restore_App {

	const STEP_SECONDS = 8;

	/**
	 * State.
	 *
	 * @var array
	 */
	private static $state = array();

	/**
	 * Database settings read from wp-config.php.
	 *
	 * @var array|null
	 */
	private static $db = null;

	/**
	 * Folder of this script (the WordPress folder being restored).
	 *
	 * @return string
	 */
	public static function root() {
		return dirname( self::script() );
	}

	/**
	 * Absolute path of this script.
	 *
	 * @return string
	 */
	public static function script() {
		return str_replace( '\\', '/', __FILE__ );
	}

	/**
	 * Escape for HTML.
	 *
	 * @param mixed $s Value.
	 * @return string
	 */
	public static function e( $s ) {
		return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Input. Every value from $_GET, $_POST, $_COOKIE and $_SERVER is read
	 * through one of these helpers.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Plain text from a request array: control characters removed, trimmed, length capped.
	 *
	 * @param array  $src Source array ($_GET, $_POST).
	 * @param string $key Key.
	 * @param int    $max Maximum length.
	 * @return string
	 */
	private static function text( array $src, $key, $max = 2048 ) {
		if ( ! isset( $src[ $key ] ) || ! is_string( $src[ $key ] ) ) {
			return '';
		}
		return substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $src[ $key ] ) ), 0, $max );
	}

	/**
	 * Password from $_POST: control characters removed, spaces kept, length capped.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function secret( $key ) {
		if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
			return '';
		}
		return substr( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $_POST[ $key ] ), 0, 1024 );
	}

	/**
	 * Lowercase hex token from a request array.
	 *
	 * @param array  $src Source array ($_POST, $_COOKIE).
	 * @param string $key Key.
	 * @return string
	 */
	private static function hex( array $src, $key ) {
		if ( ! isset( $src[ $key ] ) || ! is_string( $src[ $key ] ) ) {
			return '';
		}
		return substr( (string) preg_replace( '/[^a-f0-9]/', '', strtolower( $src[ $key ] ) ), 0, 128 );
	}

	/**
	 * Value from $_SERVER restricted to an allow-list of characters.
	 *
	 * @param string $key     Key.
	 * @param string $disallow Regex of characters to remove.
	 * @return string
	 */
	private static function server( $key, $disallow ) {
		if ( ! isset( $_SERVER[ $key ] ) || ! is_scalar( $_SERVER[ $key ] ) ) {
			return '';
		}
		return substr( (string) preg_replace( $disallow, '', (string) $_SERVER[ $key ] ), 0, 2048 );
	}

	/**
	 * Request method.
	 *
	 * @return string
	 */
	private static function method() {
		return strtoupper( self::server( 'REQUEST_METHOD', '/[^A-Za-z]/' ) );
	}

	/**
	 * Whether the request came over HTTPS.
	 *
	 * @return bool
	 */
	private static function is_https() {
		$https = strtolower( self::server( 'HTTPS', '/[^A-Za-z0-9]/' ) );
		$proto = strtolower( self::server( 'HTTP_X_FORWARDED_PROTO', '/[^A-Za-z]/' ) );
		return ( '' !== $https && 'off' !== $https ) || 'https' === $proto;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Work folder and state.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Protected work folder for the state and the database dump. Its name is
	 * derived from the password hash, which only this script knows.
	 *
	 * @param bool $create Create it with its access rules.
	 * @return string
	 */
	private static function work_dir( $create = false ) {
		$dir = self::root() . '/wp-content/uploads/doruva-migrate-restore-' . substr( hash( 'sha256', DORUVA_RESTORE_HASH . '|' . self::script() ), 0, 24 );
		if ( $create && ! is_dir( $dir ) ) {
			if ( ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				throw new \RuntimeException( 'Could not create the folder ' . $dir . '. Make wp-content/uploads writable.' );
			}
			file_put_contents( $dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
			file_put_contents( $dir . '/web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n" );
			file_put_contents( $dir . '/index.html', '' );
		}
		return $dir;
	}

	/**
	 * Remove the work folder.
	 */
	private static function remove_work_dir() {
		$dir = self::work_dir();
		foreach ( array( 'state.json', 'database.sql', '.htaccess', 'web.config', 'index.html' ) as $f ) {
			@unlink( $dir . '/' . $f );
		}
		@rmdir( $dir );
	}

	/**
	 * Load state.
	 */
	private static function load() {
		$f = self::work_dir() . '/state.json';
		if ( is_file( $f ) ) {
			$d           = json_decode( (string) file_get_contents( $f ), true );
			self::$state = is_array( $d ) ? $d : array();
		}
	}

	/**
	 * Save state (JSON data, never executable).
	 */
	private static function save() {
		file_put_contents( self::work_dir( true ) . '/state.json', json_encode( self::$state ), LOCK_EX );
	}

	/**
	 * Encrypt or decrypt the archive key kept in the state, so the state file
	 * alone does not reveal it (XOR with a keystream derived from the hash
	 * that only this script contains).
	 *
	 * @param string $data Binary data.
	 * @return string
	 */
	private static function seal( $data ) {
		$stream = '';
		for ( $i = 0; strlen( $stream ) < strlen( $data ); $i++ ) {
			$stream .= hash_hmac( 'sha256', 'doruva-restore-key|' . $i, DORUVA_RESTORE_HASH, true );
		}
		return $data ^ substr( $stream, 0, strlen( $data ) );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Authentication.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Auth cookie value.
	 *
	 * @return string
	 */
	private static function token() {
		return hash_hmac( 'sha256', 'doruva-restore|' . self::script(), DORUVA_RESTORE_HASH );
	}

	/**
	 * Logged in?
	 *
	 * @return bool
	 */
	private static function authed() {
		return hash_equals( self::token(), self::hex( $_COOKIE, 'doruva_restore' ) );
	}

	/**
	 * Relative address of this script, used for redirects.
	 *
	 * @return string
	 */
	private static function self_url() {
		return './' . rawurlencode( basename( self::script() ) );
	}

	/**
	 * Entry point.
	 */
	public static function run() {
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Cache-Control: no-store' );
		header( 'X-Frame-Options: DENY' );
		self::load();
		$a    = preg_replace( '/[^a-z]/', '', self::text( $_GET, 'a', 16 ) );
		$post = 'POST' === self::method();
		if ( 'login' === $a && $post ) {
			self::login();
			return;
		}
		if ( ! self::authed() ) {
			self::page_login( '' );
			return;
		}
		if ( $post && ! hash_equals( self::token(), self::hex( $_POST, 't' ) ) ) {
			http_response_code( 403 );
			echo 'Forbidden';
			return;
		}
		if ( 'setup' === $a && $post ) {
			self::setup();
			return;
		}
		if ( 'step' === $a && $post ) {
			self::step();
			return;
		}
		if ( ! empty( self::$state['job'] ) ) {
			self::page_progress();
			return;
		}
		self::page_setup( '' );
	}

	/**
	 * Password login with simple lockout.
	 */
	private static function login() {
		$fails = isset( self::$state['fails'] ) ? (int) self::$state['fails'] : 0;
		$until = isset( self::$state['locked_until'] ) ? (int) self::$state['locked_until'] : 0;
		if ( $until > time() ) {
			self::page_login( 'Too many attempts. Try again in 15 minutes.' );
			return;
		}
		if ( ! password_verify( self::secret( 'password' ), DORUVA_RESTORE_HASH ) ) {
			self::$state['fails'] = $fails + 1;
			if ( self::$state['fails'] >= 10 ) {
				self::$state['locked_until'] = time() + 900;
				self::$state['fails']        = 0;
			}
			self::save();
			self::page_login( 'Wrong password.' );
			return;
		}
		self::$state['fails'] = 0;
		self::save();
		setcookie(
			'doruva_restore',
			self::token(),
			array(
				'expires'  => time() + 86400,
				'path'     => '/',
				'secure'   => self::is_https(),
				'httponly' => true,
				'samesite' => 'Strict',
			)
		);
		header( 'Location: ' . self::self_url() );
	}

	/**
	 * Detect the site URL from the request.
	 *
	 * @return string
	 */
	private static function detect_url() {
		$host = self::server( 'HTTP_HOST', '/[^A-Za-z0-9.\-:\[\]]/' );
		$uri  = self::server( 'REQUEST_URI', '#[^A-Za-z0-9._~!$&\'()*+,;=:@%/?-]#' );
		$path = (string) strtok( $uri, '?' );
		$path = rtrim( str_replace( '\\', '/', dirname( '' === $path ? '/' : $path ) ), '/' );
		return ( self::is_https() ? 'https' : 'http' ) . '://' . ( '' === $host ? 'localhost' : $host ) . $path;
	}

	/*
	 * ---------------------------------------------------------------------
	 * WordPress installation and database.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Path of wp-config.php (same lookup as wp-load.php).
	 *
	 * @return string
	 */
	private static function config_file() {
		$root = self::root();
		if ( is_file( $root . '/wp-config.php' ) ) {
			return $root . '/wp-config.php';
		}
		if ( is_file( dirname( $root ) . '/wp-config.php' ) && ! is_file( dirname( $root ) . '/wp-settings.php' ) ) {
			return dirname( $root ) . '/wp-config.php';
		}
		return '';
	}

	/**
	 * Value of a PHP string literal token.
	 *
	 * @param string $lit Literal including quotes.
	 * @return string
	 */
	private static function literal( $lit ) {
		$q    = $lit[0];
		$body = substr( $lit, 1, -1 );
		if ( "'" === $q ) {
			return strtr( $body, array( "\\\\" => "\\", "\\'" => "'" ) );
		}
		return stripcslashes( $body );
	}

	/**
	 * Database settings from wp-config.php. The file is parsed, not executed.
	 *
	 * @return array|string Settings or an error message.
	 */
	private static function db_settings() {
		if ( null !== self::$db ) {
			return self::$db;
		}
		$file = self::config_file();
		if ( '' === $file ) {
			return 'WordPress is not installed in this folder (wp-config.php was not found). Install WordPress here first, for example with your host\'s installer, then open this script again.';
		}
		$tokens = token_get_all( (string) file_get_contents( $file ) );
		$tokens = array_values(
			array_filter(
				$tokens,
				static function ( $t ) {
					return ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
				}
			)
		);
		$out = array( 'prefix' => 'wp_' );
		$n   = count( $tokens );
		for ( $i = 0; $i < $n; $i++ ) {
			$t = $tokens[ $i ];
			if ( is_array( $t ) && T_STRING === $t[0] && 'define' === strtolower( $t[1] ) && $i + 5 < $n
				&& '(' === $tokens[ $i + 1 ]
				&& is_array( $tokens[ $i + 2 ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $i + 2 ][0]
				&& ',' === $tokens[ $i + 3 ]
				&& is_array( $tokens[ $i + 4 ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $i + 4 ][0] ) {
				$name = self::literal( $tokens[ $i + 2 ][1] );
				if ( in_array( $name, array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST' ), true ) ) {
					$out[ $name ] = self::literal( $tokens[ $i + 4 ][1] );
				}
			} elseif ( is_array( $t ) && T_VARIABLE === $t[0] && '$table_prefix' === $t[1] && $i + 2 < $n
				&& '=' === $tokens[ $i + 1 ]
				&& is_array( $tokens[ $i + 2 ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $i + 2 ][0] ) {
				$out['prefix'] = self::literal( $tokens[ $i + 2 ][1] );
			}
		}
		if ( ! isset( $out['DB_NAME'], $out['DB_USER'], $out['DB_HOST'] ) ) {
			return 'The database settings could not be read from ' . $file . '. They must be plain define() calls with quoted values.';
		}
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,40}$/', $out['prefix'] ) ) {
			return 'The table prefix in wp-config.php may only contain letters, numbers and underscores.';
		}
		$out['DB_PASSWORD'] = isset( $out['DB_PASSWORD'] ) ? $out['DB_PASSWORD'] : '';
		self::$db           = $out;
		return $out;
	}

	/**
	 * Connect to MySQL with the settings of wp-config.php.
	 *
	 * @return \mysqli|string Connection or an error message.
	 */
	private static function connect() {
		$cfg = self::db_settings();
		if ( is_string( $cfg ) ) {
			return $cfg;
		}
		if ( ! function_exists( 'mysqli_init' ) ) {
			return 'The mysqli PHP extension is missing.';
		}
		mysqli_report( MYSQLI_REPORT_OFF );
		$host = $cfg['DB_HOST'];
		$port = null;
		$sock = null;
		if ( preg_match( '/^(.+):(\d+)$/', $host, $m ) ) {
			$host = $m[1];
			$port = (int) $m[2];
		} elseif ( preg_match( '/^(.+):(\/.+)$/', $host, $m ) ) {
			$host = $m[1];
			$sock = $m[2];
		}
		$link = mysqli_init();
		if ( ! @mysqli_real_connect( $link, $host, $cfg['DB_USER'], $cfg['DB_PASSWORD'], $cfg['DB_NAME'], $port, $sock ) ) {
			return 'Database connection failed: ' . mysqli_connect_error();
		}
		mysqli_set_charset( $link, 'utf8mb4' );
		return $link;
	}

	/**
	 * Connection or exception.
	 *
	 * @return \mysqli
	 * @throws \RuntimeException When the connection fails.
	 */
	private static function link() {
		$link = self::connect();
		if ( is_string( $link ) ) {
			throw new \RuntimeException( $link );
		}
		return $link;
	}

	/**
	 * Archives next to the script.
	 *
	 * @return array
	 */
	private static function archives() {
		$out = array();
		foreach ( (array) glob( self::root() . '/*.doruva' ) as $f ) {
			$out[] = basename( $f );
		}
		return $out;
	}

	/**
	 * Setup form handler.
	 */
	private static function setup() {
		$f = array(
			'archive'  => basename( self::text( $_POST, 'archive', 255 ) ),
			'site_url' => rtrim( self::text( $_POST, 'site_url', 2048 ), '/' ),
		);
		if ( ! in_array( $f['archive'], self::archives(), true ) ) {
			self::page_setup( 'Choose an archive.', $f );
			return;
		}
		if ( ! preg_match( '#^https?://[A-Za-z0-9.\-:\[\]]+(/[A-Za-z0-9._~!$&\'()*+,;=:@%/-]*)?\z#', $f['site_url'] ) ) {
			self::page_setup( 'Enter the full site URL, e.g. https://example.com.', $f );
			return;
		}
		$link = self::connect();
		if ( is_string( $link ) ) {
			self::page_setup( $link, $f );
			return;
		}
		try {
			$reader   = new Archive_Reader( self::root() . '/' . $f['archive'] );
			$manifest = $reader->manifest();
			$key      = '';
			if ( $reader->is_encrypted() ) {
				$key = $reader->unlock( self::secret( 'archive_password' ) );
				if ( false === $key ) {
					self::page_setup( 'The archive password is not correct.', $f );
					return;
				}
			}
			$reader->close();
		} catch ( \Exception $ex ) {
			self::page_setup( $ex->getMessage(), $f );
			return;
		}
		if ( empty( $manifest['contents']['core'] ) && ! is_file( self::root() . '/wp-includes/version.php' ) ) {
			self::page_setup( 'WordPress core files are missing in this folder and the archive does not contain them. Install WordPress here first.', $f );
			return;
		}
		self::$state['cfg'] = $f;
		self::$state['job'] = array(
			'archive'  => $f['archive'],
			'key'      => '' !== $key ? bin2hex( self::seal( $key ) ) : '',
			'source'   => isset( $manifest['site'] ) ? $manifest['site'] : array(),
			'stage'    => 'verify',
			'offset'   => Archive_Format::HEADER_SIZE,
			'chain'    => '',
			'cur'      => null,
			'files'    => 0,
			'progress' => 0,
			'notes'    => array(),
		);
		self::save();
		header( 'Location: ' . self::self_url() );
	}

	/**
	 * AJAX step.
	 */
	private static function step() {
		header( 'Content-Type: application/json' );
		@set_time_limit( 120 );
		@ignore_user_abort( true );
		$job = &self::$state['job'];
		if ( empty( $job ) ) {
			echo json_encode( array( 'error' => 'No restore in progress.' ) );
			return;
		}
		$deadline = microtime( true ) + self::STEP_SECONDS;
		try {
			switch ( $job['stage'] ) {
				case 'verify':
					self::stage_verify( $deadline );
					break;
				case 'files':
					self::stage_files( $deadline );
					break;
				case 'database':
					self::stage_database( $deadline );
					break;
				case 'replace':
					self::stage_replace( $deadline );
					break;
				case 'finish':
					self::stage_finish();
					break;
			}
		} catch ( \Exception $ex ) {
			$job['error'] = $ex->getMessage();
		}
		$out = array(
			'stage'    => $job['stage'],
			'progress' => round( $job['progress'], 1 ),
			'error'    => isset( $job['error'] ) ? $job['error'] : '',
		);
		if ( 'done' === $job['stage'] ) {
			$out['url']   = self::$state['cfg']['site_url'];
			$out['notes'] = $job['notes'];
			self::remove_work_dir();
			@unlink( self::script() );
			echo json_encode( $out );
			return;
		}
		if ( ! empty( $job['error'] ) ) {
			$err = $job['error'];
			unset( $job['error'] );
			self::save();
			$out['error'] = $err;
			echo json_encode( $out );
			return;
		}
		self::save();
		echo json_encode( $out );
	}

	/**
	 * Reader with key.
	 *
	 * @return Archive_Reader
	 */
	private static function reader() {
		$r = new Archive_Reader( self::root() . '/' . self::$state['job']['archive'] );
		if ( self::$state['job']['key'] ) {
			$r->set_key( self::seal( (string) hex2bin( self::$state['job']['key'] ) ) );
		}
		return $r;
	}

	/**
	 * Verify all blocks.
	 *
	 * @param float $deadline Deadline.
	 * @throws \RuntimeException On corruption.
	 */
	private static function stage_verify( $deadline ) {
		$job = &self::$state['job'];
		$r   = self::reader();
		$r->seek( $job['offset'] );
		while ( microtime( true ) < $deadline ) {
			$rec = $r->next( true );
			if ( null === $rec ) {
				throw new \RuntimeException( 'The archive ended unexpectedly.' );
			}
			if ( 'END' === $rec['t'] ) {
				if ( ! hash_equals( str_pad( $r->chain(), 40, '0' ), str_pad( $job['chain'], 40, '0' ) ) ) {
					throw new \RuntimeException( 'The archive checksum does not match. The file is corrupted.' );
				}
				$job['stage']  = 'files';
				$job['offset'] = Archive_Format::HEADER_SIZE;
				break;
			}
			if ( 'E' === $rec['t'] ) {
				// Absolute paths, drive letters, "." and ".." segments and NUL bytes reject the whole archive before anything is written.
				if ( Archive_Format::DATABASE_NAME !== $rec['path'] && false === Archive_Format::safe_path( $rec['path'] ) ) {
					throw new \RuntimeException( 'The archive contains an unsafe file path and was rejected.' );
				}
				$job['chain'] = Archive_Format::chain( $job['chain'], 'E' . $rec['path'] );
			} elseif ( 'B' === $rec['t'] ) {
				$job['chain'] = Archive_Format::chain( $job['chain'], sprintf( '%08x', $rec['crc'] ) . ':' . $rec['raw_len'] );
			} else {
				$job['chain'] = Archive_Format::chain( $job['chain'], 'Z' . $rec['size'] );
			}
			$job['offset'] = $r->tell();
		}
		$job['progress'] = 'verify' === $job['stage'] ? 15 * $job['offset'] / max( 1, $r->content_end() ) : 15;
		$r->close();
	}

	/**
	 * Destination of an archive entry.
	 *
	 * @param string $path Archive path.
	 * @return string|null Absolute destination, "db" or null to skip.
	 */
	private static function dest( $path ) {
		if ( Archive_Format::DATABASE_NAME === $path ) {
			return 'db';
		}
		$safe = Archive_Format::safe_path( $path );
		if ( false === $safe || false === strpos( $safe, '/' ) ) {
			return null;
		}
		list( $root, $rel ) = explode( '/', $safe, 2 );
		// Protected names are compared per segment, case-insensitively and without trailing dots or spaces.
		$cmp = array_map(
			static function ( $part ) {
				return strtolower( rtrim( $part, ' .' ) );
			},
			explode( '/', $rel )
		);
		if ( false !== stripos( $rel, '.ht.sqlite' ) ) {
			return null;
		}
		if ( 'uploads' === $root ) {
			if ( 0 === strpos( $cmp[0], 'doruva-migrate-restore-' ) ) {
				return null;
			}
			return self::root() . '/wp-content/uploads/' . $rel;
		}
		if ( 'core' === $root ) {
			if ( 1 === count( $cmp ) && ( in_array( $cmp[0], array( 'wp-config.php', '.htaccess', 'web.config', '.user.ini' ), true ) || $cmp[0] === strtolower( basename( self::script() ) ) || '.doruva' === substr( $cmp[0], -7 ) ) ) {
				return null;
			}
			return self::root() . '/' . $rel;
		}
		if ( 'content' === $root ) {
			if ( 1 === count( $cmp ) && in_array( $cmp[0], array( 'db.php', 'object-cache.php', 'advanced-cache.php' ), true ) ) {
				return null;
			}
			if ( 'database' === $cmp[0] || ( 'uploads' === $cmp[0] && isset( $cmp[1] ) && 0 === strpos( $cmp[1], 'doruva-migrate-restore-' ) ) ) {
				return null;
			}
			return self::root() . '/wp-content/' . $rel;
		}
		return null;
	}

	/**
	 * Extract files.
	 *
	 * @param float $deadline Deadline.
	 * @throws \RuntimeException On write errors.
	 */
	private static function stage_files( $deadline ) {
		$job = &self::$state['job'];
		$r   = self::reader();
		$r->seek( $job['offset'] );
		$fh = null;
		if ( $job['cur'] && $job['cur']['tmp'] ) {
			$fh = fopen( $job['cur']['tmp'], 'c+b' );
			ftruncate( $fh, $job['cur']['written'] );
			fseek( $fh, $job['cur']['written'] );
		}
		$db = self::work_dir( true ) . '/database.sql';
		while ( microtime( true ) < $deadline ) {
			$rec = $r->next( true );
			if ( null === $rec ) {
				throw new \RuntimeException( 'The archive ended unexpectedly.' );
			}
			if ( 'END' === $rec['t'] ) {
				$job['stage'] = 'database';
				break;
			}
			if ( 'E' === $rec['t'] ) {
				$d   = self::dest( $rec['path'] );
				$cur = array(
					'dest'    => null,
					'tmp'     => null,
					'written' => 0,
					'mtime'   => $rec['mtime'],
				);
				if ( 'db' === $d ) {
					$cur['dest']   = $db;
					$cur['tmp']    = $db;
					$job['dbfile'] = true;
				} elseif ( $d ) {
					@mkdir( dirname( $d ), 0755, true );
					$cur['dest'] = $d;
					$cur['tmp']  = $d . '.drvtmp';
				}
				if ( $cur['tmp'] ) {
					$fh = fopen( $cur['tmp'], 'wb' );
					if ( ! $fh ) {
						throw new \RuntimeException( 'Could not write ' . $cur['dest'] . '. Check folder permissions.' );
					}
				}
				$job['cur'] = $cur;
			} elseif ( 'B' === $rec['t'] ) {
				if ( $fh ) {
					fwrite( $fh, $rec['data'] );
					$job['cur']['written'] += strlen( $rec['data'] );
				}
			} elseif ( 'Z' === $rec['t'] ) {
				if ( $fh ) {
					fclose( $fh );
					$fh = null;
				}
				if ( $job['cur'] && $job['cur']['tmp'] && $job['cur']['tmp'] !== $job['cur']['dest'] ) {
					if ( ! @rename( $job['cur']['tmp'], $job['cur']['dest'] ) ) {
						@unlink( $job['cur']['dest'] );
						@rename( $job['cur']['tmp'], $job['cur']['dest'] );
					}
					if ( $job['cur']['mtime'] ) {
						@touch( $job['cur']['dest'], $job['cur']['mtime'] );
					}
					++$job['files'];
				}
				$job['cur'] = null;
			}
			$job['offset'] = $r->tell();
		}
		if ( $fh ) {
			fclose( $fh );
		}
		$job['progress'] = 'files' === $job['stage'] ? 15 + 45 * $job['offset'] / max( 1, $r->content_end() ) : 60;
		$r->close();
		if ( 'database' === $job['stage'] ) {
			if ( empty( $job['dbfile'] ) ) {
				throw new \RuntimeException( 'The archive does not contain a database.' );
			}
			$cfg        = self::db_settings();
			$collations = array();
			$rows       = ( new Mysqli_Adapter( self::link() ) )->get_results( 'SHOW COLLATION' );
			foreach ( (array) $rows as $row ) {
				$collations[] = $row['Collation'];
			}
			$job['importer'] = Sql_Importer::initial_state(
				array(
					'src_prefix'    => isset( $job['source']['table_prefix'] ) ? $job['source']['table_prefix'] : '',
					'dst_prefix'    => $cfg['prefix'],
					'tmp_prefix'    => '',
					'collations'    => $collations,
					'ignore_errors' => false,
				)
			);
			$job['db_size']  = filesize( $db );
		}
	}

	/**
	 * Import the database.
	 *
	 * @param float $deadline Deadline.
	 */
	private static function stage_database( $deadline ) {
		$job  = &self::$state['job'];
		$link = self::link();
		$imp  = new Sql_Importer( new Mysqli_Adapter( $link ), $job['importer'] );
		try {
			$done = $imp->run( self::work_dir() . '/database.sql', $deadline );
		} finally {
			$job['importer'] = $imp->state();
		}
		$job['progress'] = 60 + 25 * $job['importer']['offset'] / max( 1, $job['db_size'] );
		if ( $done ) {
			@unlink( self::work_dir() . '/database.sql' );
			$cfg = self::db_settings();
			// Archives made before 1.0.5 only know the WP_HOME constant; add the address stored in the dump.
			$opt = $cfg['prefix'] . 'options';
			if ( isset( $job['importer']['tables'][ $opt ] ) ) {
				list( $job['source'], $added ) = Url_Audit::recover_source( new Mysqli_Adapter( $link ), $job['importer']['tables'][ $opt ], (array) $job['source'] );
				foreach ( $added as $url ) {
					$job['notes'][] = sprintf( 'The imported database was written for %s. That address was replaced as well.', $url );
				}
			}
			$job['replace'] = Table_Replacer::initial_state( array_keys( $job['importer']['tables'] ) );
			$job['stage']   = 'replace';
		}
	}

	/**
	 * Target description.
	 *
	 * @return array
	 */
	private static function target() {
		$url = self::$state['cfg']['site_url'];
		$dir = self::root();
		return array(
			'home'        => $url,
			'siteurl'     => $url,
			'content_url' => $url . '/wp-content',
			'uploads_url' => $url . '/wp-content/uploads',
			'abspath'     => $dir . '/',
			'content_dir' => $dir . '/wp-content',
			'uploads_dir' => $dir . '/wp-content/uploads',
		);
	}

	/**
	 * Source description used for the replacement plan.
	 *
	 * @return array
	 */
	private static function source() {
		$job    = self::$state['job'];
		$source = array();
		foreach ( array( 'home', 'siteurl', 'uploads_url', 'content_url', 'uploads_dir', 'content_dir', 'abspath', 'home_db', 'siteurl_db', 'uploads_url_db', 'content_url_db' ) as $k ) {
			$source[ $k ] = isset( $job['source'][ $k ] ) ? (string) $job['source'][ $k ] : '';
		}
		$source['source_urls'] = isset( $job['source']['source_urls'] ) && is_array( $job['source']['source_urls'] ) ? array_values( array_filter( $job['source']['source_urls'], 'is_string' ) ) : array();
		return $source;
	}

	/**
	 * URL / path replacement.
	 *
	 * @param float $deadline Deadline.
	 */
	private static function stage_replace( $deadline ) {
		$job             = &self::$state['job'];
		$replacer        = new Replacer( Replace_Plan::build( self::source(), self::target() ) );
		$tr              = new Table_Replacer( new Mysqli_Adapter( self::link() ), $replacer, $job['replace'] );
		$done            = $tr->run( $deadline );
		$job['replace']  = $tr->state();
		$job['progress'] = 85 + 10 * $tr->progress();
		if ( $done ) {
			$job['stage'] = 'finish';
		}
	}

	/**
	 * Prefix keys, site address, checks.
	 */
	private static function stage_finish() {
		$job = &self::$state['job'];
		$cfg = self::db_settings();
		$db  = new Mysqli_Adapter( self::link() );
		$src = isset( $job['source']['table_prefix'] ) ? (string) $job['source']['table_prefix'] : '';
		$dst = $cfg['prefix'];
		$opt = Sql::ident( $dst . 'options' );
		$um  = Sql::ident( $dst . 'usermeta' );
		if ( '' !== $src && $src !== $dst ) {
			foreach ( (array) $db->get_results( "SELECT umeta_id, meta_key FROM $um WHERE meta_key LIKE " . Sql::quote( Sql::like( $src ) . '%' ) ) as $row ) {
				$db->query( "UPDATE $um SET meta_key = " . Sql::quote( $dst . substr( $row['meta_key'], strlen( $src ) ) ) . ' WHERE umeta_id = ' . (int) $row['umeta_id'] );
			}
			$db->query( "UPDATE $opt SET option_name = " . Sql::quote( $dst . 'user_roles' ) . ' WHERE option_name = ' . Sql::quote( $src . 'user_roles' ) );
		}
		$site_url = self::$state['cfg']['site_url'];
		foreach ( array( 'siteurl', 'home' ) as $name ) {
			$db->query( "UPDATE $opt SET option_value = " . Sql::quote( $site_url ) . ' WHERE option_name = ' . Sql::quote( $name ) );
		}
		$db->query( "DELETE FROM $opt WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%' OR option_name = 'rewrite_rules'" );

		$structure = $db->get_results( "SELECT option_value FROM $opt WHERE option_name = 'permalink_structure'" );
		if ( $structure && '' !== $structure[0]['option_value'] ) {
			$job['notes'][] = 'The site uses pretty permalinks. If posts return 404 errors, log in and save Settings > Permalinks once.';
		}
		// Check: rows that still contain an old address, and unknown hosts in post GUIDs.
		$tables = $job['importer']['tables'];
		$target = self::target();
		$source = self::source();
		foreach ( Url_Audit::leftovers( $db, $dst, Replace_Plan::leftover_roots( $source, $target ), $tables ) as $left ) {
			if ( $left['total'] > 0 ) {
				$job['notes'][] = sprintf( '%d rows still contain %s. Replace it with %s using a search-replace tool or Doruva Migrate > Find & Replace.', $left['total'], $left['url'], $left['replace'] );
			}
		}
		if ( isset( $tables[ $dst . 'posts' ] ) ) {
			$known = array_merge( array( $target['home'], $source['home'], $source['siteurl'], $source['home_db'], $source['siteurl_db'] ), $source['source_urls'] );
			foreach ( Url_Audit::suggest_hosts( $db, $tables[ $dst . 'posts' ], array_filter( $known ) ) as $s ) {
				$job['notes'][] = sprintf( '%s appears in %d post addresses but is not an address of the source site. It was not changed; replace it after logging in if it is an old address of this site.', $s['url'], $s['count'] );
			}
		}
		$job['notes'][] = sprintf( '%d files restored, %d replacements in the database.', $job['files'], $job['replace']['replacements'] );
		$job['notes'][] = 'Log in with a username and password of the source site. This restore script and its work folder have been deleted. Delete the .doruva archive from this folder too: it can be downloaded by anyone who guesses its name.';
		$job['stage']    = 'done';
		$job['progress'] = 100;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Pages.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Page chrome.
	 *
	 * @param string $title Title.
	 * @param string $body  HTML body (already escaped).
	 */
	private static function layout( $title, $body ) {
		echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . self::e( $title ) . ' · Doruva Migrate Restore</title><style>'
			. '*{box-sizing:border-box}body{margin:0;background:#f1f5f9;color:#0f172a;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}'
			. '.w{max-width:620px;margin:40px auto;padding:0 16px}.c{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:28px;box-shadow:0 1px 3px rgba(15,23,42,.06)}'
			. 'h1{font-size:20px;margin:0 0 6px}.m{color:#64748b;margin:0 0 18px}label{display:block;font-weight:600;font-size:13px;margin:14px 0 6px}'
			. 'input,select{width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font:inherit}input:focus,select:focus{outline:none;border-color:#16c784;box-shadow:0 0 0 3px rgba(20,184,166,.3)}'
			. 'dl{display:grid;grid-template-columns:auto 1fr;gap:4px 14px;margin:14px 0;font-size:14px}dt{color:#64748b}dd{margin:0;font-weight:600;word-break:break-all}'
			. 'button,.b{display:inline-block;margin-top:20px;background:#0b6347;color:#fff;border:0;border-radius:8px;padding:11px 20px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}'
			. '.err{background:#fee2e2;color:#7f1d1d;border:1px solid #fecaca;border-radius:8px;padding:10px 12px;margin:12px 0}.ok{background:#d3f1e3;color:#0a3d2c;border-radius:8px;padding:10px 12px;margin:8px 0}'
			. '.bar{height:10px;background:#e2e8f0;border-radius:99px;overflow:hidden;margin:16px 0 8px}.bar span{display:block;height:100%;width:0;background:linear-gradient(90deg,#0b6347,#16c784);transition:width .3s}'
			. '.logo{display:flex;align-items:center;gap:10px;margin-bottom:18px;font-weight:600}'
			. 'small{color:#64748b}</style></head><body><div class="w"><div class="logo"><svg width="30" height="30" viewBox="0 0 192 192" aria-hidden="true"><defs><linearGradient id="drsg" x1="40" y1="30" x2="180" y2="165" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#00E89A"/><stop offset=".55" stop-color="#01CF8B"/><stop offset="1" stop-color="#01946B"/></linearGradient></defs><path fill="url(#drsg)" d="M50 29H110A73 67 0 0 1 110 163H56Q49 163 53.5 157.5L77 127H110A35 32 0 0 0 110 63H65L46.5 36Q43.5 29 50 29Z"/><path fill="#027055" d="M141.3 81Q164 98 169 128Q150 128 125.5 124A35 32 0 0 0 141.3 81Z"/><g fill="#01D088"><rect x="42" y="70" width="24" height="24" rx="3"/><rect x="10" y="88" width="19" height="19" rx="3"/><rect x="67" y="90" width="24" height="24" rx="3"/><rect x="27" y="108" width="25" height="25" rx="3"/></g></svg> Doruva Migrate · Emergency restore</div><div class="c">'
			. $body . '</div></div></body></html>';
	}

	/**
	 * Login page.
	 *
	 * @param string $error Error.
	 */
	private static function page_login( $error ) {
		$b  = '<h1>Enter the one-time password</h1><p class="m">It was shown when this script was generated in Doruva Migrate.</p>';
		$b .= $error ? '<div class="err">' . self::e( $error ) . '</div>' : '';
		$b .= '<form method="post" action="?a=login"><label for="pw">Password</label><input type="password" id="pw" name="password" autocomplete="off" autofocus><button type="submit">Continue</button></form>';
		self::layout( 'Login', $b );
	}

	/**
	 * Setup page.
	 *
	 * @param string $error Error.
	 * @param array  $f     Previous values.
	 */
	private static function page_setup( $error, array $f = array() ) {
		$archives = self::archives();
		$db       = self::db_settings();
		$b        = '<h1>Restore a site</h1><p class="m">Files are extracted into <code>' . self::e( self::root() ) . '</code> and the database of this WordPress installation is replaced by the one in the archive. URLs and paths are replaced automatically.</p>';
		$b       .= $error ? '<div class="err">' . self::e( $error ) . '</div>' : '';
		if ( is_string( $db ) ) {
			$b .= '<div class="err">' . self::e( $db ) . '</div>';
			self::layout( 'Restore', $b );
			return;
		}
		if ( ! $archives ) {
			$b .= '<div class="err">No .doruva archive found next to this script. Upload one into ' . self::e( self::root() ) . ' and reload.</div>';
			self::layout( 'Restore', $b );
			return;
		}
		$url = isset( $f['site_url'] ) && '' !== $f['site_url'] ? $f['site_url'] : self::detect_url();
		$b  .= '<dl><dt>Database</dt><dd>' . self::e( $db['DB_NAME'] ) . ' on ' . self::e( $db['DB_HOST'] ) . '</dd><dt>Table prefix</dt><dd>' . self::e( $db['prefix'] ) . '</dd></dl><p class="m"><small>Read from wp-config.php, which is not changed.</small></p>';
		$b  .= '<form method="post" action="?a=setup"><input type="hidden" name="t" value="' . self::e( self::token() ) . '">';
		$b  .= '<label for="archive">Archive</label><select id="archive" name="archive">';
		foreach ( $archives as $a ) {
			$b .= '<option' . ( isset( $f['archive'] ) && $f['archive'] === $a ? ' selected' : '' ) . '>' . self::e( $a ) . '</option>';
		}
		$b .= '</select><label for="ap">Archive password <small>(only for encrypted archives)</small></label><input type="password" id="ap" name="archive_password" autocomplete="off">';
		$b .= '<label for="url">Site URL</label><input type="url" id="url" name="site_url" value="' . self::e( $url ) . '" required>';
		$b .= '<p class="m" style="margin-top:16px">Tables with the same names in this database will be replaced.</p><button type="submit">Start restore</button></form>';
		self::layout( 'Restore', $b );
	}

	/**
	 * Progress page (drives the steps).
	 */
	private static function page_progress() {
		$b  = '<h1>Restoring…</h1><p class="m" id="st">Starting</p><div class="bar"><span id="bar"></span></div><div id="out"></div>';
		$b .= '<script>(function(){var t=' . json_encode( self::token() ) . ',names={verify:"Verifying archive",files:"Restoring files",database:"Importing database",replace:"Replacing URLs and paths",finish:"Finishing",done:"Done"},fails=0;'
			. 'function esc(s){var d=document.createElement("div");d.textContent=s;return d.innerHTML.replace(/"/g,"&quot;");}'
			. 'function step(){var f=new FormData();f.append("t",t);fetch("?a=step",{method:"POST",body:f,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(d){fails=0;'
			. 'document.getElementById("bar").style.width=d.progress+"%";document.getElementById("st").textContent=(names[d.stage]||d.stage)+" · "+Math.floor(d.progress)+"%";'
			. 'if(d.error){document.getElementById("out").innerHTML="<div class=err>"+esc(d.error)+"</div><a class=b href=\\"\\">Retry</a>";return;}'
			. 'if(d.stage==="done"){var h="";(d.notes||[]).forEach(function(n){h+="<div class=ok>"+esc(n)+"</div>";});h+="<a class=b href=\\""+esc(d.url)+"/wp-login.php\\">Log in</a> <a class=b style=\\"background:#334155\\" href=\\""+esc(d.url)+"/\\">View site</a>";document.getElementById("out").innerHTML=h;return;}'
			. 'step();}).catch(function(){if(++fails>5){document.getElementById("out").innerHTML="<div class=err>The server did not respond. Reload this page to continue.</div>";return;}setTimeout(step,2000*fails);});}step();})();</script>';
		self::layout( 'Restoring', $b );
	}
}

Restore_App::run();
