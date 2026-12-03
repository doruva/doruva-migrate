<?php
/**
 * Local storage: protected backup folder and archive metadata.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Backup folder management. The folder lives in wp-content with a random
 * suffix, is protected by index.php, .htaccess (Apache), web.config (IIS) and
 * never served directly: downloads are streamed through an authenticated
 * handler. Metadata is stored next to each archive in a JSON sidecar so it
 * survives database imports.
 */
class Storage implements Storage_Provider {

	/**
	 * Cached directory.
	 *
	 * @var string|null
	 */
	private static $dir = null;

	/**
	 * Absolute path of the backup folder (created and protected on demand).
	 *
	 * @return string
	 */
	public static function dir() {
		if ( null !== self::$dir && is_dir( self::$dir ) ) {
			return self::$dir;
		}
		$base     = wp_normalize_path( WP_CONTENT_DIR );
		$existing = glob( $base . '/doruva-migrate-*', GLOB_ONLYDIR );
		if ( $existing ) {
			sort( $existing );
			$dir = $existing[0];
		} else {
			$dir = $base . '/doruva-migrate-' . strtolower( wp_generate_password( 12, false, false ) );
			wp_mkdir_p( $dir );
		}
		self::protect( $dir );
		foreach ( array( 'jobs', 'uploads' ) as $sub ) {
			if ( ! is_dir( $dir . '/' . $sub ) ) {
				wp_mkdir_p( $dir . '/' . $sub );
			}
			self::protect( $dir . '/' . $sub );
		}
		self::$dir = $dir;
		return $dir;
	}

	/**
	 * Folder name relative to wp-content.
	 *
	 * @return string
	 */
	public static function folder_name() {
		return basename( self::dir() );
	}

	/**
	 * Write protection files.
	 *
	 * @param string $dir Directory.
	 */
	public static function protect( $dir ) {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'index.html' => '',
			'.htaccess'  => "# Doruva Migrate: deny direct access to backups.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\nOptions -Indexes\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <authorization>\n      <deny users=\"*\" />\n    </authorization>\n    <directoryBrowse enabled=\"false\" />\n  </system.webServer>\n</configuration>\n",
		);
		foreach ( $files as $name => $content ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
	}

	/**
	 * Jobs folder.
	 *
	 * @return string
	 */
	public static function jobs_dir() {
		return self::dir() . '/jobs';
	}

	/**
	 * Uploads folder (chunked uploads in progress).
	 *
	 * @return string
	 */
	public static function uploads_dir() {
		return self::dir() . '/uploads';
	}

	/**
	 * Validate an archive file name.
	 *
	 * @param string $name Name.
	 * @return string|false
	 */
	public static function valid_name( $name ) {
		$name = basename( (string) $name );
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._\-]{0,180}\.doruva$/', $name ) ) {
			return false;
		}
		return $name;
	}

	/**
	 * Absolute path of an existing archive, or false.
	 *
	 * @param string $name Name.
	 * @return string|false
	 */
	public static function path( $name ) {
		$name = self::valid_name( $name );
		if ( ! $name ) {
			return false;
		}
		$path = self::dir() . '/' . $name;
		return is_file( $path ) ? $path : false;
	}

	/**
	 * A unique archive name.
	 *
	 * @param string $base Base name without extension.
	 * @return string
	 */
	public static function unique_name( $base ) {
		$base = sanitize_file_name( $base );
		$base = preg_replace( '/[^A-Za-z0-9._\-]+/', '-', $base );
		$base = trim( preg_replace( '/\.doruva$/i', '', $base ), '.-_' );
		if ( '' === $base ) {
			$base = 'backup';
		}
		$base = substr( $base, 0, 150 );
		$name = $base . '.doruva';
		$i    = 2;
		while ( file_exists( self::dir() . '/' . $name ) || file_exists( self::dir() . '/' . $name . '.part' ) ) {
			$name = $base . '-' . $i . '.doruva';
			++$i;
		}
		return $name;
	}

	/**
	 * Read sidecar metadata.
	 *
	 * @param string $name Archive name.
	 * @return array
	 */
	public static function read_meta( $name ) {
		$file = self::dir() . '/' . $name . '.json';
		if ( ! is_file( $file ) ) {
			return array();
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Write sidecar metadata.
	 *
	 * @param string $name Archive name.
	 * @param array  $meta Metadata.
	 * @return bool
	 */
	public static function write_meta( $name, array $meta ) {
		return false !== file_put_contents( self::dir() . '/' . $name . '.json', wp_json_encode( $meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Build metadata from a manifest (used when the sidecar is missing).
	 *
	 * @param string $path     Archive path.
	 * @param array  $manifest Manifest.
	 * @param array  $extra    Extra fields.
	 * @return array
	 */
	public static function meta_from_manifest( $path, array $manifest, array $extra = array() ) {
		return array_merge(
			array(
				'label'     => '',
				'notes'     => '',
				'created'   => isset( $manifest['created'] ) ? (int) $manifest['created'] : (int) filemtime( $path ),
				'trigger'   => 'upload',
				'encrypted' => ! empty( $manifest['encrypted'] ),
				'source'    => isset( $manifest['site']['home'] ) ? $manifest['site']['home'] : '',
				'contents'  => isset( $manifest['contents'] ) ? $manifest['contents'] : array(),
				'stats'     => isset( $manifest['stats'] ) ? $manifest['stats'] : array(),
				'wp'        => isset( $manifest['site']['wp_version'] ) ? $manifest['site']['wp_version'] : '',
			),
			$extra
		);
	}

	/**
	 * List archives, newest first.
	 *
	 * @return array
	 */
	public static function list_backups() {
		$dir   = self::dir();
		$items = array();
		foreach ( (array) glob( $dir . '/*.doruva' ) as $path ) {
			$name = basename( $path );
			if ( ! self::valid_name( $name ) ) {
				continue;
			}
			$meta = self::read_meta( $name );
			if ( ! $meta ) {
				try {
					$reader = new Archive_Reader( $path );
					$meta   = self::meta_from_manifest( $path, $reader->manifest() );
					$reader->close();
				} catch ( \Exception $e ) {
					$meta = array(
						'created' => (int) filemtime( $path ),
						'invalid' => $e->getMessage(),
					);
				}
				self::write_meta( $name, $meta );
			}
			$items[] = array_merge(
				array(
					'label'     => '',
					'notes'     => '',
					'trigger'   => 'manual',
					'encrypted' => false,
					'contents'  => array(),
					'stats'     => array(),
					'source'    => '',
				),
				$meta,
				array(
					'name' => $name,
					'size' => (int) filesize( $path ),
				)
			);
		}
		usort(
			$items,
			static function ( $a, $b ) {
				return (int) $b['created'] - (int) $a['created'];
			}
		);
		return $items;
	}

	/**
	 * Delete an archive and its sidecar.
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public static function delete_backup( $name ) {
		$path = self::path( $name );
		if ( ! $path ) {
			return false;
		}
		wp_delete_file( $path . '.json' );
		wp_delete_file( $path );
		return ! file_exists( $path );
	}

	/**
	 * Recursively delete a directory inside the backup folder.
	 *
	 * @param string $dir Directory.
	 */
	public static function rrmdir( $dir ) {
		$dir  = wp_normalize_path( $dir );
		$root = wp_normalize_path( self::dir() );
		if ( 0 !== strpos( $dir, $root . '/' ) || ! is_dir( $dir ) ) {
			return;
		}
		$items = scandir( $dir );
		foreach ( (array) $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$p = $dir . '/' . $item;
			if ( is_dir( $p ) && ! is_link( $p ) ) {
				self::rrmdir( $p );
			} else {
				wp_delete_file( $p );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Free disk space in the backup folder, or null if unknown.
	 *
	 * @return float|null
	 */
	public static function free_space() {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}
		$free = @disk_free_space( self::dir() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return false === $free ? null : (float) $free;
	}

	/**
	 * Registered storage providers.
	 *
	 * @return Storage_Provider[]
	 */
	public static function providers() {
		/**
		 * Filters the available storage providers. Each must implement
		 * Doruva\Migrate\Storage_Provider.
		 *
		 * @param Storage_Provider[] $providers Map of id => provider.
		 */
		$providers = apply_filters( 'doruva_mig_storage_providers', array( 'local' => new self() ) );
		return array_filter(
			(array) $providers,
			static function ( $p ) {
				return $p instanceof Storage_Provider;
			}
		);
	}

	/* Storage_Provider implementation (local disk). */

	/**
	 * {@inheritdoc}
	 */
	public function id() {
		return 'local';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label() {
		return __( 'This server', 'doruva-migrate' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function items() {
		return self::list_backups();
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $local_path Path.
	 * @param array  $meta       Meta.
	 */
	public function put( $local_path, array $meta ) {
		return is_file( $local_path ) && self::write_meta( basename( $local_path ), $meta );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $name       Name.
	 * @param string $local_path Destination.
	 */
	public function fetch( $name, $local_path ) {
		$path = self::path( $name );
		return $path && ( $path === $local_path || copy( $path, $local_path ) );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param string $name Name.
	 */
	public function delete( $name ) {
		return self::delete_backup( $name );
	}
}
