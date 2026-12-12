<?php
/**
 * Template of the standalone emergency restore script.
 *
 * This file is never executed inside WordPress. Restore_Script::generate()
 * takes everything after the body marker below, prepends the
 * WordPress-independent engine classes and a password hash, and offers the
 * result as a download (doruva-restore-<key>.php). The generated script runs
 * on a server without WordPress, so it cannot use WordPress APIs; output is
 * escaped with htmlspecialchars() through the e() helper.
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
	 * Folder of this script (the web root being restored).
	 *
	 * @return string
	 */
	public static function root() {
		return str_replace( '\\', '/', dirname( self::script() ) );
	}

	/**
	 * Absolute path of this script.
	 *
	 * @return string
	 */
	public static function script() {
		return (string) realpath( (string) $_SERVER['SCRIPT_FILENAME'] );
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

	/**
	 * State file path (starts with an exit statement so it is never served).
	 *
	 * @return string
	 */
	private static function state_file() {
		return self::root() . '/.doruva-restore-' . substr( sha1( DORUVA_RESTORE_HASH . self::script() ), 0, 16 ) . '.php';
	}

	/**
	 * Load state.
	 */
	private static function load() {
		$f = self::state_file();
		if ( is_file( $f ) ) {
			$raw = (string) file_get_contents( $f );
			$pos = strpos( $raw, "\n" );
			$d   = json_decode( substr( $raw, false === $pos ? 0 : $pos + 1 ), true );
			self::$state = is_array( $d ) ? $d : array();
		}
	}

	/**
	 * Save state.
	 */
	private static function save() {
		file_put_contents( self::state_file(), "<?php exit; ?>\n" . json_encode( self::$state ), LOCK_EX );
	}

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
		return isset( $_COOKIE['doruva_restore'] ) && hash_equals( self::token(), (string) $_COOKIE['doruva_restore'] );
	}

	/**
	 * Entry point.
	 */
	public static function run() {
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Cache-Control: no-store' );
		header( 'X-Frame-Options: DENY' );
		self::load();
		$a = isset( $_GET['a'] ) ? preg_replace( '/[^a-z]/', '', (string) $_GET['a'] ) : '';
		if ( 'login' === $a && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			self::login();
			return;
		}
		if ( ! self::authed() ) {
			self::page_login( '' );
			return;
		}
		if ( 'POST' === $_SERVER['REQUEST_METHOD'] && ( ! isset( $_POST['t'] ) || ! hash_equals( self::token(), (string) $_POST['t'] ) ) ) {
			http_response_code( 403 );
			echo 'Forbidden';
			return;
		}
		if ( 'setup' === $a && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			self::setup();
			return;
		}
		if ( 'step' === $a && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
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
		$pw = isset( $_POST['password'] ) ? (string) $_POST['password'] : '';
		if ( ! password_verify( $pw, DORUVA_RESTORE_HASH ) ) {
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
		$secure = ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'];
		setcookie( 'doruva_restore', self::token(), array( 'expires' => time() + 86400, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict' ) );
		header( 'Location: ' . self::self_url() );
	}

	/**
	 * URL of this script.
	 *
	 * @return string
	 */
	private static function self_url() {
		return strtok( (string) $_SERVER['REQUEST_URI'], '?' );
	}

	/**
	 * Detect the site URL from the request.
	 *
	 * @return string
	 */
	private static function detect_url() {
		$https  = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) || ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO'] );
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? preg_replace( '/[^A-Za-z0-9.\-:\[\]]/', '', (string) $_SERVER['HTTP_HOST'] ) : 'localhost';
		$path   = rtrim( str_replace( '\\', '/', dirname( self::self_url() ) ), '/' );
		return ( $https ? 'https' : 'http' ) . '://' . $host . $path;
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
		$f = array();
		foreach ( array( 'archive', 'archive_password', 'db_host', 'db_name', 'db_user', 'db_pass', 'db_prefix', 'site_url' ) as $k ) {
			$f[ $k ] = isset( $_POST[ $k ] ) ? trim( (string) $_POST[ $k ] ) : '';
		}
		$f['download_core'] = ! empty( $_POST['download_core'] );
		$archive            = basename( $f['archive'] );
		if ( ! in_array( $archive, self::archives(), true ) ) {
			self::page_setup( 'Choose an archive.', $f );
			return;
		}
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,20}$/', $f['db_prefix'] ) ) {
			self::page_setup( 'The table prefix may only contain letters, numbers and underscores.', $f );
			return;
		}
		if ( ! preg_match( '#^https?://[^\s/]+[^\s]*\z#i', $f['site_url'] ) ) {
			self::page_setup( 'Enter the full site URL, e.g. https://example.com.', $f );
			return;
		}
		try {
			$reader   = new Archive_Reader( self::root() . '/' . $archive );
			$manifest = $reader->manifest();
			$key      = '';
			if ( $reader->is_encrypted() ) {
				$key = $reader->unlock( $f['archive_password'] );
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
		$link = self::connect( $f );
		if ( is_string( $link ) ) {
			self::page_setup( 'Database connection failed: ' . $link, $f );
			return;
		}
		$has_core = ! empty( $manifest['contents']['core'] );
		if ( ! $has_core && ! is_file( self::root() . '/wp-includes/version.php' ) && ! $f['download_core'] ) {
			self::page_setup( 'The archive does not contain WordPress core files and WordPress is not installed here. Tick "Download WordPress" or upload WordPress first.', $f );
			return;
		}
		$f['site_url'] = rtrim( $f['site_url'], '/' );
		self::$state['cfg'] = $f;
		self::$state['job'] = array(
			'archive'   => $archive,
			'key'       => '' !== $key ? bin2hex( $key ) : '',
			'source'    => isset( $manifest['site'] ) ? $manifest['site'] : array(),
			'wp'        => isset( $manifest['site']['wp_version'] ) ? $manifest['site']['wp_version'] : '',
			'need_core' => ! $has_core && ! is_file( self::root() . '/wp-includes/version.php' ),
			'stage'     => 'verify',
			'offset'    => Archive_Format::HEADER_SIZE,
			'chain'     => '',
			'cur'       => null,
			'files'     => 0,
			'progress'  => 0,
			'notes'     => array(),
		);
		self::save();
		header( 'Location: ' . self::self_url() );
	}

	/**
	 * Connect to MySQL.
	 *
	 * @param array $f Config.
	 * @return \mysqli|string
	 */
	private static function connect( array $f ) {
		if ( ! function_exists( 'mysqli_init' ) ) {
			return 'The mysqli PHP extension is missing.';
		}
		mysqli_report( MYSQLI_REPORT_OFF );
		$host = $f['db_host'];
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
		if ( ! @mysqli_real_connect( $link, $host, $f['db_user'], $f['db_pass'], $f['db_name'], $port, $sock ) ) {
			return mysqli_connect_error();
		}
		mysqli_set_charset( $link, 'utf8mb4' );
		return $link;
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
				case 'core':
					self::stage_core( $deadline );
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
			$state_file   = self::state_file();
			@unlink( $state_file );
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
			$r->set_key( hex2bin( self::$state['job']['key'] ) );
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
				$job['stage']  = $job['need_core'] ? 'core' : 'files';
				$job['offset'] = Archive_Format::HEADER_SIZE;
				break;
			}
			if ( 'E' === $rec['t'] ) {
				// Absolute paths, drive letters, ".." and NUL bytes reject the whole archive before anything is written.
				if ( false === Archive_Format::safe_path( preg_replace( '#/+#', '/', rtrim( str_replace( '\\', '/', $rec['path'] ), '/' ) ) ) ) {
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
	 * Download and unpack WordPress core from wordpress.org (explicit opt-in).
	 *
	 * @param float $deadline Deadline.
	 * @throws \RuntimeException On errors.
	 */
	private static function stage_core( $deadline ) {
		$job = &self::$state['job'];
		$zip = self::root() . '/.doruva-core.zip';
		if ( ! is_file( $zip ) ) {
			$ver = preg_match( '/^\d+\.\d+(\.\d+)?$/', (string) $job['wp'] ) ? $job['wp'] : 'latest';
			$url = 'latest' === $ver ? 'https://wordpress.org/latest.zip' : 'https://downloads.wordpress.org/release/wordpress-' . $ver . '.zip';
			if ( ! function_exists( 'curl_init' ) ) {
				throw new \RuntimeException( 'cURL is not available to download WordPress. Upload WordPress manually and reload.' );
			}
			$fh = fopen( $zip . '.tmp', 'wb' );
			$ch = curl_init( $url );
			curl_setopt_array( $ch, array( CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_TIMEOUT => 110, CURLOPT_FAILONERROR => true ) );
			$ok = curl_exec( $ch );
			$er = curl_error( $ch );
			curl_close( $ch );
			fclose( $fh );
			if ( ! $ok ) {
				@unlink( $zip . '.tmp' );
				throw new \RuntimeException( 'Could not download WordPress: ' . $er );
			}
			rename( $zip . '.tmp', $zip );
			$job['core_index'] = 0;
			$job['progress']   = 18;
			return;
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new \RuntimeException( 'ZipArchive is not available to unpack WordPress. Upload WordPress manually and reload.' );
		}
		$z = new \ZipArchive();
		if ( true !== $z->open( $zip ) ) {
			@unlink( $zip );
			throw new \RuntimeException( 'The WordPress download is damaged. Reload to try again.' );
		}
		$n = $z->numFiles;
		for ( $i = (int) $job['core_index']; $i < $n; $i++ ) {
			$name = $z->getNameIndex( $i );
			$rel  = preg_replace( '#^wordpress/#', '', (string) $name );
			if ( '' === $rel || 0 === strpos( $rel, 'wp-content/' ) || false === Archive_Format::safe_path( rtrim( $rel, '/' ) ) ) {
				continue;
			}
			$dest = self::root() . '/' . $rel;
			if ( '/' === substr( $rel, -1 ) ) {
				@mkdir( $dest, 0755, true );
			} else {
				@mkdir( dirname( $dest ), 0755, true );
				file_put_contents( $dest, $z->getFromIndex( $i ) );
			}
			if ( microtime( true ) > $deadline ) {
				$job['core_index'] = $i + 1;
				$job['progress']   = 18 + 7 * $i / max( 1, $n );
				$z->close();
				return;
			}
		}
		$z->close();
		@unlink( $zip );
		$job['stage']    = 'files';
		$job['progress'] = 25;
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
		if ( false !== stripos( $rel, '.ht.sqlite' ) ) {
			return null;
		}
		if ( 'uploads' === $root ) {
			return self::root() . '/wp-content/uploads/' . $rel;
		}
		if ( 'core' === $root ) {
			return in_array( strtolower( rtrim( $rel, ' .' ) ), array( 'wp-config.php', '.htaccess' ), true ) ? null : self::root() . '/' . $rel;
		}
		if ( 'content' === $root ) {
			if ( in_array( strtolower( rtrim( $rel, ' .' ) ), array( 'db.php', 'object-cache.php', 'advanced-cache.php' ), true ) || 0 === stripos( $rel, 'database/' ) ) {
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
		$db = self::root() . '/.doruva-restore-db-' . substr( sha1( DORUVA_RESTORE_HASH ), 0, 12 ) . '.sql.php';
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
				$cur = array( 'dest' => null, 'tmp' => null, 'written' => 0, 'mtime' => $rec['mtime'] );
				if ( 'db' === $d ) {
					$cur['dest']   = $db;
					$cur['tmp']    = $db;
					$job['dbfile'] = $db;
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
					if ( $cur['tmp'] === $db ) {
						// Protect the dump from being served: first line is a comment-safe exit.
						fwrite( $fh, "-- <?php exit; ?>\n" );
						$cur['written'] = 18;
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
		$job['progress'] = 'files' === $job['stage'] ? 25 + 35 * $job['offset'] / max( 1, $r->content_end() ) : 60;
		$r->close();
		if ( 'database' === $job['stage'] ) {
			if ( empty( $job['dbfile'] ) ) {
				throw new \RuntimeException( 'The archive does not contain a database.' );
			}
			$link             = self::connect( self::$state['cfg'] );
			$collations       = array();
			$rows             = ( new Mysqli_Adapter( $link ) )->get_results( 'SHOW COLLATION' );
			foreach ( (array) $rows as $row ) {
				$collations[] = $row['Collation'];
			}
			$job['importer'] = Sql_Importer::initial_state(
				array(
					'src_prefix'    => isset( $job['source']['table_prefix'] ) ? $job['source']['table_prefix'] : '',
					'dst_prefix'    => self::$state['cfg']['db_prefix'],
					'tmp_prefix'    => '',
					'collations'    => $collations,
					'ignore_errors' => false,
				)
			);
			$job['db_size']  = filesize( $job['dbfile'] );
		}
	}

	/**
	 * Import the database.
	 *
	 * @param float $deadline Deadline.
	 * @throws \RuntimeException On errors.
	 */
	private static function stage_database( $deadline ) {
		$job  = &self::$state['job'];
		$link = self::connect( self::$state['cfg'] );
		if ( is_string( $link ) ) {
			throw new \RuntimeException( $link );
		}
		$imp = new Sql_Importer( new Mysqli_Adapter( $link ), $job['importer'] );
		try {
			$done = $imp->run( $job['dbfile'], $deadline );
		} finally {
			$job['importer'] = $imp->state();
		}
		$job['progress'] = 60 + 25 * $job['importer']['offset'] / max( 1, $job['db_size'] );
		if ( $done ) {
			@unlink( $job['dbfile'] );
			// Archives made before 1.0.5 only know the WP_HOME constant; add the address stored in the dump.
			$opt = self::$state['cfg']['db_prefix'] . 'options';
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
		$dir = str_replace( '\\', '/', self::root() );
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
		$job    = &self::$state['job'];
		$link   = self::connect( self::$state['cfg'] );
		$replacer = new Replacer( Replace_Plan::build( self::source(), self::target() ) );
		$tr       = new Table_Replacer( new Mysqli_Adapter( $link ), $replacer, $job['replace'] );
		$done     = $tr->run( $deadline );
		$job['replace']  = $tr->state();
		$job['progress'] = 85 + 10 * $tr->progress();
		if ( $done ) {
			$job['stage'] = 'finish';
		}
	}

	/**
	 * Prefix keys, options, wp-config.php, .htaccess.
	 *
	 * @throws \RuntimeException On errors.
	 */
	private static function stage_finish() {
		$job  = &self::$state['job'];
		$cfg  = self::$state['cfg'];
		$link = self::connect( $cfg );
		$db   = new Mysqli_Adapter( $link );
		$src  = isset( $job['source']['table_prefix'] ) ? (string) $job['source']['table_prefix'] : '';
		$dst  = $cfg['db_prefix'];
		$opt  = Sql::ident( $dst . 'options' );
		$um   = Sql::ident( $dst . 'usermeta' );
		if ( '' !== $src && $src !== $dst ) {
			foreach ( (array) $db->get_results( "SELECT umeta_id, meta_key FROM $um WHERE meta_key LIKE " . Sql::quote( Sql::like( $src ) . '%' ) ) as $row ) {
				$db->query( "UPDATE $um SET meta_key = " . Sql::quote( $dst . substr( $row['meta_key'], strlen( $src ) ) ) . ' WHERE umeta_id = ' . (int) $row['umeta_id'] );
			}
			$db->query( "UPDATE $opt SET option_name = " . Sql::quote( $dst . 'user_roles' ) . ' WHERE option_name = ' . Sql::quote( $src . 'user_roles' ) );
		}
		foreach ( array( 'siteurl', 'home' ) as $name ) {
			$db->query( "UPDATE $opt SET option_value = " . Sql::quote( $cfg['site_url'] ) . ' WHERE option_name = ' . Sql::quote( $name ) );
		}
		$db->query( "DELETE FROM $opt WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%' OR option_name = 'rewrite_rules'" );

		// wp-config.php.
		$config = self::root() . '/wp-config.php';
		if ( is_file( $config ) ) {
			@copy( $config, $config . '.bak-' . gmdate( 'YmdHis' ) );
			$job['notes'][] = 'The existing wp-config.php was backed up and replaced.';
		}
		$salts = '';
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $k ) {
			$salts .= "define( '$k', " . var_export( substr( strtr( base64_encode( random_bytes( 64 ) ), '+/=', '-_.' ), 0, 64 ), true ) . " );\n";
		}
		$php  = "<?php\n/** Generated by the Doruva Migrate restore script. */\n";
		$php .= "define( 'DB_NAME', " . var_export( $cfg['db_name'], true ) . " );\n";
		$php .= "define( 'DB_USER', " . var_export( $cfg['db_user'], true ) . " );\n";
		$php .= "define( 'DB_PASSWORD', " . var_export( $cfg['db_pass'], true ) . " );\n";
		$php .= "define( 'DB_HOST', " . var_export( $cfg['db_host'], true ) . " );\n";
		$php .= "define( 'DB_CHARSET', 'utf8mb4' );\ndefine( 'DB_COLLATE', '' );\n" . $salts;
		$php .= '$table_prefix = ' . var_export( $dst, true ) . ";\n";
		$php .= "define( 'WP_DEBUG', false );\nif ( ! defined( 'ABSPATH' ) ) {\n\tdefine( 'ABSPATH', __DIR__ . '/' );\n}\nrequire_once ABSPATH . 'wp-settings.php';\n";
		if ( false === file_put_contents( $config, $php ) ) {
			throw new \RuntimeException( 'Could not write wp-config.php.' );
		}

		// .htaccess for pretty permalinks on Apache.
		$structure = $db->get_results( "SELECT option_value FROM $opt WHERE option_name = 'permalink_structure'" );
		$server    = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( (string) $_SERVER['SERVER_SOFTWARE'] ) : '';
		if ( $structure && '' !== $structure[0]['option_value'] && ( false !== strpos( $server, 'apache' ) || false !== strpos( $server, 'litespeed' ) ) && ! is_file( self::root() . '/.htaccess' ) ) {
			$base = rtrim( (string) parse_url( $cfg['site_url'], PHP_URL_PATH ), '/' ) . '/';
			file_put_contents( self::root() . '/.htaccess', "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteBase $base\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . {$base}index.php [L]\n</IfModule>\n# END WordPress\n" );
		} elseif ( $structure && '' !== $structure[0]['option_value'] && false !== strpos( $server, 'nginx' ) ) {
			$job['notes'][] = 'nginx: make sure the server block contains "try_files $uri $uri/ /index.php?$args;" for pretty permalinks.';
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
		$job['notes'][] = 'Log in with a username and password of the source site. This restore script has deleted itself. Delete the .doruva archive from this folder too: it can be downloaded by anyone who guesses its name.';
		$job['stage']    = 'done';
		$job['progress'] = 100;
	}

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
			. '.g{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}@media(max-width:560px){.g{grid-template-columns:1fr}}'
			. 'button,.b{display:inline-block;margin-top:20px;background:#0b6347;color:#fff;border:0;border-radius:8px;padding:11px 20px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}'
			. '.err{background:#fee2e2;color:#7f1d1d;border:1px solid #fecaca;border-radius:8px;padding:10px 12px;margin:12px 0}.ok{background:#d3f1e3;color:#0a3d2c;border-radius:8px;padding:10px 12px;margin:8px 0}'
			. '.bar{height:10px;background:#e2e8f0;border-radius:99px;overflow:hidden;margin:16px 0 8px}.bar span{display:block;height:100%;width:0;background:linear-gradient(90deg,#0b6347,#16c784);transition:width .3s}'
			. '.logo{display:flex;align-items:center;gap:10px;margin-bottom:18px;font-weight:600}.logo i{display:inline-flex;width:30px;height:30px;border-radius:8px;background:#0f172a;color:#16c784;align-items:center;justify-content:center;font-style:normal}'
			. '.chk{display:flex;gap:8px;align-items:flex-start;font-weight:400}.chk input{width:auto;margin-top:4px}small{color:#64748b}</style></head><body><div class="w"><div class="logo"><svg width="30" height="30" viewBox="0 0 192 192" aria-hidden="true"><defs><linearGradient id="drsg" x1="40" y1="30" x2="180" y2="165" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#00E89A"/><stop offset=".55" stop-color="#01CF8B"/><stop offset="1" stop-color="#01946B"/></linearGradient></defs><path fill="url(#drsg)" d="M50 29H110A73 67 0 0 1 110 163H56Q49 163 53.5 157.5L77 127H110A35 32 0 0 0 110 63H65L46.5 36Q43.5 29 50 29Z"/><path fill="#027055" d="M141.3 81Q164 98 169 128Q150 128 125.5 124A35 32 0 0 0 141.3 81Z"/><g fill="#01D088"><rect x="42" y="70" width="24" height="24" rx="3"/><rect x="10" y="88" width="19" height="19" rx="3"/><rect x="67" y="90" width="24" height="24" rx="3"/><rect x="27" y="108" width="25" height="25" rx="3"/></g></svg> Doruva Migrate · Emergency restore</div><div class="c">'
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
		$v        = function ( $k, $d = '' ) use ( $f ) {
			return self::e( isset( $f[ $k ] ) && '' !== $f[ $k ] ? $f[ $k ] : $d );
		};
		$b  = '<h1>Restore a site</h1><p class="m">Files are extracted into <code>' . self::e( self::root() ) . '</code> and the database is imported into the database you enter below. URLs and paths are replaced automatically.</p>';
		$b .= $error ? '<div class="err">' . self::e( $error ) . '</div>' : '';
		if ( ! $archives ) {
			$b .= '<div class="err">No .doruva archive found next to this script. Upload one into ' . self::e( self::root() ) . ' and reload.</div>';
			self::layout( 'Restore', $b );
			return;
		}
		$b .= '<form method="post" action="?a=setup"><input type="hidden" name="t" value="' . self::e( self::token() ) . '">';
		$b .= '<label for="archive">Archive</label><select id="archive" name="archive">';
		foreach ( $archives as $a ) {
			$b .= '<option' . ( isset( $f['archive'] ) && $f['archive'] === $a ? ' selected' : '' ) . '>' . self::e( $a ) . '</option>';
		}
		$b .= '</select><label for="ap">Archive password <small>(only for encrypted archives)</small></label><input type="password" id="ap" name="archive_password" autocomplete="off">';
		$b .= '<label for="url">Site URL</label><input type="url" id="url" name="site_url" value="' . $v( 'site_url', self::detect_url() ) . '" required>';
		$b .= '<div class="g"><div><label for="h">Database host</label><input id="h" name="db_host" value="' . $v( 'db_host', 'localhost' ) . '" required></div>';
		$b .= '<div><label for="n">Database name</label><input id="n" name="db_name" value="' . $v( 'db_name' ) . '" required></div>';
		$b .= '<div><label for="u">Database user</label><input id="u" name="db_user" value="' . $v( 'db_user' ) . '" required autocomplete="off"></div>';
		$b .= '<div><label for="p">Database password</label><input type="password" id="p" name="db_pass" autocomplete="off"></div></div>';
		$b .= '<label for="px">Table prefix</label><input id="px" name="db_prefix" value="' . $v( 'db_prefix', 'wp_' ) . '" required>';
		if ( ! is_file( self::root() . '/wp-includes/version.php' ) ) {
			$b .= '<label class="chk"><input type="checkbox" name="download_core" value="1"' . ( ! empty( $f['download_core'] ) ? ' checked' : '' ) . '> <span>Download WordPress from wordpress.org if the archive does not contain WordPress core files</span></label>';
		}
		$b .= '<p class="m" style="margin-top:16px">Existing tables with the same names in this database will be replaced.</p><button type="submit">Start restore</button></form>';
		self::layout( 'Restore', $b );
	}

	/**
	 * Progress page (drives the steps).
	 */
	private static function page_progress() {
		$b  = '<h1>Restoring…</h1><p class="m" id="st">Starting</p><div class="bar"><span id="bar"></span></div><div id="out"></div>';
		$b .= '<script>(function(){var t=' . json_encode( self::token() ) . ',names={verify:"Verifying archive",core:"Installing WordPress core",files:"Restoring files",database:"Importing database",replace:"Replacing URLs and paths",finish:"Writing configuration",done:"Done"},fails=0;'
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
