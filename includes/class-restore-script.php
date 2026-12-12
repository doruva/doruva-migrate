<?php
/**
 * Emergency restore script generator.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a standalone doruva-restore-<key>.php from the template in
 * includes/restore/ and the WordPress-independent engine classes. The script
 * is protected by a one-time password (stored only as a hash inside the
 * script) and deletes itself after a successful restore.
 */
class Restore_Script {

	/**
	 * Engine files bundled into the script, in dependency order.
	 *
	 * @var array
	 */
	const ENGINE = array( 'class-archive-format.php', 'class-crypto.php', 'class-archive-reader.php', 'class-sql.php', 'interface-db-adapter.php', 'class-mysqli-adapter.php', 'class-replacer.php', 'class-replace-plan.php', 'class-url-audit.php', 'class-sql-importer.php', 'class-table-replacer.php' );

	/**
	 * Strip the PHP open tag, namespace and guard of an engine file.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	private static function body( $code ) {
		$code = preg_replace( '/^<\?php\s*/', '', $code );
		$code = preg_replace( '/^namespace Doruva\\\\Migrate;\s*$/m', '', $code );
		$code = preg_replace( '/^defined\( \'ABSPATH\' \).*exit;\s*$/m', '', $code );
		return trim( $code ) . "\n\n";
	}

	/**
	 * Generate the script.
	 *
	 * @return array password, download_url, file_name.
	 * @throws \RuntimeException When the template is missing.
	 */
	public static function generate() {
		$template = DORUVA_MIG_DIR . 'includes/restore/restore-template.php';
		if ( ! is_readable( $template ) ) {
			throw new \RuntimeException( esc_html( __( 'The restore script template is missing.', 'doruva-migrate' ) ) );
		}
		$tpl    = (string) file_get_contents( $template ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$marker = '// @@DORUVA-RESTORE-BODY@@';
		$pos    = strpos( $tpl, $marker );
		if ( false === $pos ) {
			throw new \RuntimeException( esc_html( __( 'The restore script template is invalid.', 'doruva-migrate' ) ) );
		}
		$app = substr( $tpl, $pos + strlen( $marker ) );

		$engine = '';
		foreach ( self::ENGINE as $file ) {
			$engine .= self::body( (string) file_get_contents( DORUVA_MIG_DIR . 'includes/engine/' . $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}

		Job::cleanup_old();

		$token    = strtolower( wp_generate_password( 24, false, false ) );
		$password = wp_generate_password( 16, false, false );
		$hash     = password_hash( $password, PASSWORD_DEFAULT );

		$head  = "<?php\n";
		$head .= "/**\n * Doruva Migrate emergency restore script.\n * Generated " . gmdate( 'Y-m-d H:i' ) . " UTC by Doruva Migrate " . DORUVA_MIG_VERSION . " (https://doruva.com/en/products/wordpress-plugins/doruva-migrate/).\n * Licensed GPL-2.0-or-later. Delete this file when you are done; it deletes itself after a successful restore.\n */\n\n";
		$head .= "namespace Doruva\\Migrate;\n\n";
		$head .= "define( 'DORUVA_MIG_STANDALONE', true );\n";
		$head .= "if ( ! defined( 'ABSPATH' ) ) {\n\tdefine( 'ABSPATH', dirname( (string) realpath( (string) \$_SERVER['SCRIPT_FILENAME'] ) ) . '/' );\n}\n";
		$head .= 'define( \'DORUVA_RESTORE_HASH\', ' . var_export( $hash, true ) . " );\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		$head .= 'define( \'DORUVA_RESTORE_VERSION\', ' . var_export( DORUVA_MIG_VERSION, true ) . " );\n\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export

		$script = $head . $engine . ltrim( $app );
		$file   = self::pending_path( $token );
		if ( false === file_put_contents( $file, $script ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			throw new \RuntimeException( esc_html( __( 'Could not write the restore script.', 'doruva-migrate' ) ) );
		}
		return array(
			'password'     => $password,
			'file_name'    => self::file_name( $token ),
			'download_url' => add_query_arg(
				array(
					'action'   => 'doruva_mig_restore_script',
					'token'    => $token,
					'_wpnonce' => wp_create_nonce( 'doruva_mig_restore_script' ),
				),
				admin_url( 'admin-post.php' )
			),
		);
	}

	/**
	 * Path of a generated, not yet downloaded script.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	private static function pending_path( $token ) {
		return Storage::jobs_dir() . '/restore-' . $token . '.txt';
	}

	/**
	 * Existing pending file or false.
	 *
	 * @param string $token Token.
	 * @return string|false
	 */
	public static function pending_file( $token ) {
		if ( ! preg_match( '/^[a-z0-9]{24}$/', (string) $token ) ) {
			return false;
		}
		$file = self::pending_path( $token );
		if ( ! is_file( $file ) || time() - filemtime( $file ) > HOUR_IN_SECONDS ) {
			return false;
		}
		return $file;
	}

	/**
	 * Download file name.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function file_name( $token ) {
		return 'doruva-restore-' . substr( $token, 0, 12 ) . '.php';
	}
}
