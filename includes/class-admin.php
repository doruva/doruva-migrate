<?php
/**
 * Admin screens.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Menu, assets, pages and the protected download handler.
 */
class Admin {

	const SLUG = 'doruva-migrate';

	/**
	 * Hook suffixes of our screens.
	 *
	 * @var array
	 */
	private $hooks = array();

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'resume_import' ) );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'no_auth_check' ), 1 );
		add_action( 'admin_post_doruva_mig_download', array( $this, 'download' ) );
		add_action( 'admin_post_doruva_mig_restore_script', array( $this, 'download_restore_script' ) );
		add_filter( 'plugin_action_links_' . DORUVA_MIG_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Finish an import that stopped after its database was activated.
	 */
	public function resume_import() {
		if ( wp_doing_ajax() || ! Rest::can_manage() ) {
			return;
		}
		$job = Import_Job::resume_pending();
		if ( ! $job ) {
			return;
		}
		$done = 'done' === $job->data['status'];
		add_action(
			'admin_notices',
			static function () use ( $done, $job ) {
				if ( $done ) {
					$check = isset( $job->data['result']['check'] ) ? $job->data['result']['check'] : null;
					echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Doruva Migrate finished the last step of the import (permalinks and caches). The site is ready.', 'doruva-migrate' );
					if ( $check && ( $check['remaining'] || $check['suggestions'] ) ) {
						echo ' <a href="' . esc_url( admin_url( 'admin.php?page=doruva-migrate-replace#dmig-import-check' ) ) . '">' . esc_html__( 'Review the remaining old addresses', 'doruva-migrate' ) . '</a>';
					}
					echo '</p></div>';
				} else {
					/* translators: %s: error message */
					echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( __( 'Doruva Migrate could not finish the last step of the import: %s Re-save Settings > Permalinks and clear your caches.', 'doruva-migrate' ), (string) $job->data['message'] ) ) . '</p></div>';
				}
			}
		);
	}

	/**
	 * Pages: slug suffix => array( menu title, page title ).
	 *
	 * @return array
	 */
	private function pages() {
		return array(
			''          => array( __( 'Export', 'doruva-migrate' ), __( 'Export', 'doruva-migrate' ) ),
			'-import'   => array( __( 'Import', 'doruva-migrate' ), __( 'Import', 'doruva-migrate' ) ),
			'-backups'  => array( __( 'Backups', 'doruva-migrate' ), __( 'Backups', 'doruva-migrate' ) ),
			'-replace'  => array( __( 'Find & Replace', 'doruva-migrate' ), __( 'Find & Replace', 'doruva-migrate' ) ),
			'-settings' => array( __( 'Settings', 'doruva-migrate' ), __( 'Settings', 'doruva-migrate' ) ),
			'-help'     => array( __( 'Help', 'doruva-migrate' ), __( 'Help', 'doruva-migrate' ) ),
		);
	}

	/**
	 * Menu.
	 */
	public function menu() {
		if ( is_multisite() ) {
			return;
		}
		$icon          = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxOTIgMTkyIj48cGF0aCBmaWxsPSJibGFjayIgZD0iTTUwIDI5SDExMEE3MyA2NyAwIDAgMSAxMTAgMTYzSDU2UTQ5IDE2MyA1My41IDE1Ny41TDc3IDEyN0gxMTBBMzUgMzIgMCAwIDAgMTEwIDYzSDY1TDQ2LjUgMzZRNDMuNSAyOSA1MCAyOVpNNDIgNzNhMyAzIDAgMCAxIDMtM2gxOGEzIDMgMCAwIDEgMyAzdjE4YTMgMyAwIDAgMS0zIDNINDVhMyAzIDAgMCAxLTMtM1pNMTAgOTFhMyAzIDAgMCAxIDMtM2gxM2EzIDMgMCAwIDEgMyAzdjEzYTMgMyAwIDAgMS0zIDNIMTNhMyAzIDAgMCAxLTMtM1pNNjcgOTNhMyAzIDAgMCAxIDMtM2gxOGEzIDMgMCAwIDEgMyAzdjE4YTMgMyAwIDAgMS0zIDNINzBhMyAzIDAgMCAxLTMtM1pNMjcgMTExYTMgMyAwIDAgMSAzLTNoMTlhMyAzIDAgMCAxIDMgM3YxOWEzIDMgMCAwIDEtMyAzSDMwYTMgMyAwIDAgMS0zLTNaIi8+PC9zdmc+';
		$this->hooks[] = add_menu_page( __( 'Doruva Migrate', 'doruva-migrate' ), __( 'Doruva Migrate', 'doruva-migrate' ), 'manage_options', self::SLUG, array( $this, 'render' ), $icon, 80 );
		foreach ( $this->pages() as $suffix => $titles ) {
			$this->hooks[] = add_submenu_page( self::SLUG, $titles[1] . ' ‹ ' . __( 'Doruva Migrate', 'doruva-migrate' ), $titles[0], 'manage_options', self::SLUG . $suffix, array( $this, 'render' ) );
		}
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Export / Import', 'doruva-migrate' ) . '</a>' );
		return $links;
	}

	/**
	 * Current page key.
	 *
	 * @return string
	 */
	private function current() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key  = substr( $page, strlen( self::SLUG ) );
		return array_key_exists( $key, $this->pages() ) ? $key : '';
	}

	/**
	 * Assets on our screens only.
	 *
	 * @param string $hook Hook suffix.
	 */
	public function assets( $hook ) {
		if ( ! in_array( $hook, $this->hooks, true ) ) {
			return;
		}
		wp_enqueue_style( 'doruva-mig-admin', DORUVA_MIG_URL . 'assets/css/admin.css', array(), DORUVA_MIG_VERSION );
		wp_enqueue_script( 'doruva-mig-admin', DORUVA_MIG_URL . 'assets/js/admin.js', array( 'wp-i18n' ), DORUVA_MIG_VERSION, true );
		wp_set_script_translations( 'doruva-mig-admin', 'doruva-migrate' );
		$config = array(
			'rest'       => add_query_arg( 'rest_route', '/' . Rest::NS . '/', home_url( '/index.php' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'page'       => ltrim( $this->current(), '-' ),
			'adminUrl'   => admin_url( 'admin.php' ),
			'chunkSize'  => Uploader::chunk_size(),
			'urlImport'  => (bool) Settings::get()['allow_url_import'],
			'crypto'     => Crypto::available(),
			'home'       => home_url(),
			'loginUrl'   => wp_login_url( admin_url( 'admin.php?page=' . self::SLUG ) ),
			'maxUpload'  => wp_max_upload_size(),
			'locale'     => str_replace( '_', '-', get_user_locale() ),
		);
		wp_add_inline_script( 'doruva-mig-admin', 'window.doruvaMig = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * On the import screen the login expires on purpose when the new database
	 * goes live; our own success screen explains it, so the core "session
	 * expired" overlay is not loaded there.
	 *
	 * @param string $hook Hook suffix.
	 */
	public function no_auth_check( $hook ) {
		if ( in_array( $hook, $this->hooks, true ) && '-import' === $this->current() ) {
			remove_action( 'admin_enqueue_scripts', 'wp_auth_check_load' );
		}
	}

	/**
	 * Download URL for an archive.
	 *
	 * @param string $name Archive name.
	 * @return string
	 */
	public static function download_url( $name ) {
		return add_query_arg(
			array(
				'action'   => 'doruva_mig_download',
				'file'     => rawurlencode( $name ),
				'_wpnonce' => wp_create_nonce( 'doruva_mig_download_' . $name ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Stream a file.
	 *
	 * @param string $path     File.
	 * @param string $filename Download name.
	 * @param string $type     MIME type.
	 */
	private static function stream( $path, $filename, $type = 'application/octet-stream' ) {
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $filename ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		$fh = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		while ( $fh && ! feof( $fh ) ) {
			echo fread( $fh, 1048576 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fread
			flush();
		}
		if ( $fh ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * Protected archive download.
	 */
	public function download() {
		$name = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to download backups.', 'doruva-migrate' ), 403 );
		}
		check_admin_referer( 'doruva_mig_download_' . $name );
		$path = Storage::path( $name );
		if ( ! $path ) {
			wp_die( esc_html__( 'Backup not found.', 'doruva-migrate' ), 404 );
		}
		// Only this download needs more time: backup archives can be several gigabytes.
		if ( function_exists( 'set_time_limit' ) && filesize( $path ) > 64 * MB_IN_BYTES ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Streaming a large backup archive.
		}
		self::stream( $path, basename( $path ) );
		exit;
	}

	/**
	 * Download the generated restore script (one time).
	 */
	public function download_restore_script() {
		$token = isset( $_GET['token'] ) ? sanitize_key( wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'doruva-migrate' ), 403 );
		}
		check_admin_referer( 'doruva_mig_restore_script' );
		$file = Restore_Script::pending_file( $token );
		if ( ! $file ) {
			wp_die( esc_html__( 'This download link has expired. Generate a new restore script.', 'doruva-migrate' ), 404 );
		}
		$name = Restore_Script::file_name( $token );
		self::stream( $file, $name, 'application/octet-stream' );
		wp_delete_file( $file );
		exit;
	}

	/**
	 * Inline logo.
	 *
	 * @return string
	 */
	public static function logo() {
		return '<svg class="dmig-logo" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 192 192" width="32" height="32" aria-hidden="true" focusable="false"><defs><linearGradient id="dmigg" x1="40" y1="30" x2="180" y2="165" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#00E89A"/><stop offset=".55" stop-color="#01CF8B"/><stop offset="1" stop-color="#01946B"/></linearGradient><linearGradient id="dmigf" x1="140" y1="80" x2="165" y2="130" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#005E4B"/><stop offset="1" stop-color="#027055"/></linearGradient></defs><path fill="url(#dmigg)" d="M50 29H110A73 67 0 0 1 110 163H56Q49 163 53.5 157.5L77 127H110A35 32 0 0 0 110 63H65L46.5 36Q43.5 29 50 29Z"/><path fill="url(#dmigf)" d="M141.3 81Q164 98 169 128Q150 128 125.5 124A35 32 0 0 0 141.3 81Z"/><g fill="#01D088"><rect x="42" y="70" width="24" height="24" rx="3"/><rect x="10" y="88" width="19" height="19" rx="3"/><rect x="67" y="90" width="24" height="24" rx="3"/><rect x="27" y="108" width="25" height="25" rx="3"/></g></svg>';
	}

	/**
	 * Render the current page.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$current = $this->current();
		echo '<div class="wrap dmig-wrap"><h1 class="screen-reader-text">' . esc_html__( 'Doruva Migrate', 'doruva-migrate' ) . '</h1>';
		echo '<header class="dmig-header">';
		echo '<div class="dmig-brand">' . self::logo() . '<div><span class="dmig-brand-name">' . esc_html__( 'Doruva Migrate', 'doruva-migrate' ) . '</span><span class="dmig-brand-version">v' . esc_html( DORUVA_MIG_VERSION ) . '</span></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<nav class="dmig-nav" aria-label="' . esc_attr__( 'Doruva Migrate sections', 'doruva-migrate' ) . '">';
		foreach ( $this->pages() as $suffix => $titles ) {
			$active = $suffix === $current;
			printf(
				'<a href="%1$s" class="dmig-nav-item%2$s"%3$s>%4$s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG . $suffix ) ),
				$active ? ' is-active' : '',
				$active ? ' aria-current="page"' : '',
				esc_html( $titles[0] )
			);
		}
		echo '</nav></header>';
		echo '<div class="dmig-body" data-dmig-page="' . esc_attr( '' === $current ? 'export' : ltrim( $current, '-' ) ) . '">';
		if ( is_multisite() ) {
			echo '<div class="dmig-alert is-error">' . esc_html__( 'Doruva Migrate 1.0 does not support multisite networks yet.', 'doruva-migrate' ) . '</div>';
		} else {
			switch ( $current ) {
				case '-import':
					$this->page_import();
					break;
				case '-backups':
					$this->page_backups();
					break;
				case '-replace':
					$this->page_replace();
					break;
				case '-settings':
					$this->page_settings();
					break;
				case '-help':
					$this->page_help();
					break;
				default:
					$this->page_export();
			}
		}
		echo '</div></div>';
	}

	/**
	 * A toggle switch.
	 *
	 * @param string $name    Field name.
	 * @param string $label   Label.
	 * @param string $desc    Description.
	 * @param bool   $checked Checked.
	 * @param string $value   Checkbox value.
	 */
	private function toggle( $name, $label, $desc = '', $checked = false, $value = '1' ) {
		$id = 'dmig-' . trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $name . ( '1' === $value ? '' : '-' . $value ) ) ), '-' );
		echo '<label class="dmig-toggle" for="' . esc_attr( $id ) . '">';
		echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" ' . checked( $checked, true, false ) . '>';
		echo '<span class="dmig-switch" aria-hidden="true"></span><span class="dmig-toggle-text"><span class="dmig-toggle-label">' . esc_html( $label ) . '</span>';
		if ( $desc ) {
			echo '<span class="dmig-toggle-desc">' . esc_html( $desc ) . '</span>';
		}
		echo '</span></label>';
	}

	/**
	 * Shared progress / result panel.
	 *
	 * @param string $kind export|import|replace.
	 */
	private function progress_panel( $kind ) {
		$stages = array(
			'export'  => array(
				'init'     => __( 'Preparing', 'doruva-migrate' ),
				'scan'     => __( 'Scanning files', 'doruva-migrate' ),
				'database' => __( 'Exporting database', 'doruva-migrate' ),
				'files'    => __( 'Archiving files', 'doruva-migrate' ),
				'finalize' => __( 'Finishing', 'doruva-migrate' ),
			),
			'import'  => array(
				'upload'   => __( 'Uploading', 'doruva-migrate' ),
				'verify'   => __( 'Verifying archive', 'doruva-migrate' ),
				'files'    => __( 'Restoring files', 'doruva-migrate' ),
				'database' => __( 'Importing database', 'doruva-migrate' ),
				'replace'  => __( 'Replacing URLs & paths', 'doruva-migrate' ),
				'prepare'  => __( 'Preparing tables', 'doruva-migrate' ),
				'swap'     => __( 'Activating new database', 'doruva-migrate' ),
				'finalize' => __( 'Permalinks & caches', 'doruva-migrate' ),
			),
			'replace' => array(
				'replace' => __( 'Scanning tables', 'doruva-migrate' ),
			),
		);
		echo '<section class="dmig-card dmig-progress" data-dmig-progress="' . esc_attr( $kind ) . '" hidden aria-live="polite">';
		echo '<div class="dmig-progress-head"><h2 class="dmig-progress-title"></h2><span class="dmig-progress-pct">0%</span></div>';
		echo '<div class="dmig-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span class="dmig-bar-fill"></span></div>';
		echo '<ol class="dmig-stages">';
		foreach ( $stages[ $kind ] as $id => $label ) {
			echo '<li data-stage="' . esc_attr( $id ) . '"><span class="dmig-stage-dot" aria-hidden="true"></span>' . esc_html( $label ) . '</li>';
		}
		echo '</ol>';
		echo '<dl class="dmig-metrics"></dl>';
		echo '<p class="dmig-progress-detail"></p>';
		echo '<div class="dmig-actions"><button type="button" class="dmig-btn is-ghost" data-dmig-cancel>' . esc_html__( 'Cancel', 'doruva-migrate' ) . '</button></div>';
		echo '</section>';
		echo '<section class="dmig-card dmig-result" data-dmig-result="' . esc_attr( $kind ) . '" hidden></section>';
	}

	/**
	 * Export page.
	 */
	private function page_export() {
		?>
		<div class="dmig-hero-grid">
			<button type="button" class="dmig-hero-card is-primary" data-dmig-start-export>
				<span class="dmig-hero-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28"><path d="M12 3v12m0 0-4.5-4.5M12 15l4.5-4.5M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
				<span class="dmig-hero-title"><?php esc_html_e( 'Export site', 'doruva-migrate' ); ?></span>
				<span class="dmig-hero-desc"><?php esc_html_e( 'Database, media, themes and plugins in one .doruva file — ready to move or keep as a backup.', 'doruva-migrate' ); ?></span>
			</button>
			<a class="dmig-hero-card" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-import' ) ); ?>">
				<span class="dmig-hero-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28"><path d="M12 15V3m0 12-4.5-4.5M12 15l4.5-4.5" transform="rotate(180 12 9)" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></span>
				<span class="dmig-hero-title"><?php esc_html_e( 'Import site', 'doruva-migrate' ); ?></span>
				<span class="dmig-hero-desc"><?php esc_html_e( 'Upload an archive. URLs, paths and the table prefix are adapted to this site automatically.', 'doruva-migrate' ); ?></span>
			</a>
		</div>

		<?php $this->url_mismatch_notice(); ?>
		<div class="dmig-columns">
			<form class="dmig-card dmig-export-form" data-dmig-export-form novalidate>
				<h2 class="dmig-card-title"><?php esc_html_e( 'What to include', 'doruva-migrate' ); ?></h2>
				<p class="dmig-muted"><?php esc_html_e( 'Everything is included by default. Your backup folder, caches, .git and node_modules are always skipped.', 'doruva-migrate' ); ?></p>
				<div class="dmig-toggle-grid">
					<?php
					$this->toggle( 'no_media', __( 'Skip media library', 'doruva-migrate' ), __( 'wp-content/uploads', 'doruva-migrate' ) );
					$this->toggle( 'no_themes', __( 'Skip all themes', 'doruva-migrate' ) );
					$this->toggle( 'no_inactive_themes', __( 'Skip inactive themes', 'doruva-migrate' ) );
					$this->toggle( 'no_plugins', __( 'Skip all plugins', 'doruva-migrate' ) );
					$this->toggle( 'no_inactive_plugins', __( 'Skip inactive plugins', 'doruva-migrate' ) );
					$this->toggle( 'no_spam', __( 'Skip spam comments', 'doruva-migrate' ), '', true );
					$this->toggle( 'no_revisions', __( 'Skip post revisions', 'doruva-migrate' ) );
					$this->toggle( 'no_cache', __( 'Skip cache folders', 'doruva-migrate' ), '', true );
					$this->toggle( 'no_db', __( 'Files only (no database)', 'doruva-migrate' ) );
					$this->toggle( 'db_only', __( 'Database only', 'doruva-migrate' ) );
					?>
				</div>
				<details class="dmig-details">
					<summary><?php esc_html_e( 'Advanced options', 'doruva-migrate' ); ?></summary>
					<div class="dmig-field">
						<label for="dmig-exclude"><?php esc_html_e( 'Exclude paths', 'doruva-migrate' ); ?></label>
						<textarea id="dmig-exclude" name="exclude_paths" rows="3" placeholder="uploads/2019&#10;*.mp4&#10;plugins/query-monitor" aria-describedby="dmig-exclude-help"></textarea>
						<p class="dmig-help" id="dmig-exclude-help"><?php esc_html_e( 'One per line, relative to wp-content. Wildcards (*) are allowed; a plain name matches any file or folder with that name.', 'doruva-migrate' ); ?></p>
					</div>
					<div class="dmig-field">
						<span class="dmig-label"><?php esc_html_e( 'Find & replace in the exported database', 'doruva-migrate' ); ?></span>
						<div class="dmig-pairs" data-dmig-pairs="export"></div>
						<button type="button" class="dmig-btn is-small is-ghost" data-dmig-add-pair="export">+ <?php esc_html_e( 'Add replacement', 'doruva-migrate' ); ?></button>
						<p class="dmig-help"><?php esc_html_e( 'Only the archive is changed, never this site. Not needed for normal migrations: URLs are replaced automatically on import.', 'doruva-migrate' ); ?></p>
					</div>
					<div class="dmig-field">
						<label for="dmig-password"><?php esc_html_e( 'Password protect (AES-256)', 'doruva-migrate' ); ?></label>
						<input type="password" id="dmig-password" name="password" autocomplete="new-password" <?php disabled( ! Crypto::available() ); ?> placeholder="<?php echo esc_attr( Crypto::available() ? __( 'Leave empty for no encryption', 'doruva-migrate' ) : __( 'OpenSSL is not available on this server', 'doruva-migrate' ) ); ?>">
						<p class="dmig-help"><?php esc_html_e( 'The password cannot be recovered. Without it the archive cannot be imported.', 'doruva-migrate' ); ?></p>
					</div>
					<div class="dmig-field">
						<label for="dmig-label"><?php esc_html_e( 'Label', 'doruva-migrate' ); ?></label>
						<input type="text" id="dmig-label" name="label" maxlength="120" placeholder="<?php esc_attr_e( 'e.g. Before redesign', 'doruva-migrate' ); ?>">
					</div>
				</details>
				<div class="dmig-actions">
					<button type="submit" class="dmig-btn is-primary is-large"><?php esc_html_e( 'Export site', 'doruva-migrate' ); ?></button>
				</div>
			</form>
			<aside class="dmig-card dmig-preflight" data-dmig-preflight>
				<h2 class="dmig-card-title"><?php esc_html_e( 'Pre-flight check', 'doruva-migrate' ); ?></h2>
				<div class="dmig-skeleton" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
			</aside>
		</div>
		<?php
		$this->progress_panel( 'export' );
	}

	/**
	 * Import page.
	 */
	private function page_import() {
		$preselect = isset( $_GET['backup'] ) ? Storage::valid_name( sanitize_file_name( wp_unslash( $_GET['backup'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$backups   = Storage::list_backups();
		?>
		<div class="dmig-import" data-dmig-import data-preselect="<?php echo esc_attr( (string) $preselect ); ?>">
			<section class="dmig-card dmig-import-source" data-dmig-import-source>
				<h2 class="dmig-card-title"><?php esc_html_e( 'Import a site', 'doruva-migrate' ); ?></h2>
				<p class="dmig-muted"><?php esc_html_e( 'Choose a .doruva archive. Nothing changes until you review the details and confirm.', 'doruva-migrate' ); ?></p>
				<div class="dmig-dropzone" data-dmig-dropzone tabindex="0" role="button" aria-describedby="dmig-drop-help">
					<svg viewBox="0 0 24 24" width="40" height="40" aria-hidden="true"><path d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5M4 16v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
					<strong><?php esc_html_e( 'Drop your .doruva file here', 'doruva-migrate' ); ?></strong>
					<span id="dmig-drop-help"><?php esc_html_e( 'or click to browse — any size, uploaded in small chunks', 'doruva-migrate' ); ?></span>
					<input type="file" accept=".doruva" data-dmig-file hidden>
				</div>
				<div class="dmig-upload-progress" data-dmig-upload hidden>
					<div class="dmig-progress-head"><strong data-dmig-upload-name></strong><span class="dmig-progress-pct" data-dmig-upload-pct>0%</span></div>
					<div class="dmig-bar"><span class="dmig-bar-fill"></span></div>
					<p class="dmig-progress-detail" data-dmig-upload-detail></p>
					<button type="button" class="dmig-btn is-small is-ghost" data-dmig-upload-cancel><?php esc_html_e( 'Cancel upload', 'doruva-migrate' ); ?></button>
				</div>
				<div class="dmig-or"><span><?php esc_html_e( 'or', 'doruva-migrate' ); ?></span></div>
				<div class="dmig-inline-fields">
					<div class="dmig-field">
						<label for="dmig-backup-select"><?php esc_html_e( 'Use an existing backup', 'doruva-migrate' ); ?></label>
						<select id="dmig-backup-select" data-dmig-backup-select>
							<option value=""><?php esc_html_e( 'Select a backup…', 'doruva-migrate' ); ?></option>
							<?php foreach ( $backups as $b ) : ?>
								<option value="<?php echo esc_attr( $b['name'] ); ?>" <?php selected( $preselect, $b['name'] ); ?>><?php echo esc_html( ( $b['label'] ? $b['label'] . ' — ' : '' ) . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $b['created'] ) . ' (' . size_format( $b['size'] ) . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<?php if ( Settings::get()['allow_url_import'] ) : ?>
					<div class="dmig-field">
						<label for="dmig-import-url"><?php esc_html_e( 'Import from URL', 'doruva-migrate' ); ?></label>
						<div class="dmig-input-group">
							<input type="url" id="dmig-import-url" placeholder="https://example.com/site.doruva" data-dmig-url>
							<button type="button" class="dmig-btn" data-dmig-url-start><?php esc_html_e( 'Download', 'doruva-migrate' ); ?></button>
						</div>
					</div>
					<?php endif; ?>
				</div>
			</section>

			<section class="dmig-card dmig-review" data-dmig-review hidden></section>
		</div>

		<div class="dmig-modal" data-dmig-modal hidden role="dialog" aria-modal="true" aria-labelledby="dmig-modal-title">
			<div class="dmig-modal-box">
				<h2 id="dmig-modal-title"><?php esc_html_e( 'Overwrite this site?', 'doruva-migrate' ); ?></h2>
				<p><?php esc_html_e( 'The database of this site will be replaced and files from the archive will overwrite existing ones. This cannot be undone without a backup.', 'doruva-migrate' ); ?></p>
				<p class="dmig-muted" data-dmig-modal-site></p>
				<label class="dmig-check"><input type="checkbox" data-dmig-modal-ack> <?php esc_html_e( 'I understand and I have a backup of this site (or do not need one).', 'doruva-migrate' ); ?></label>
				<div class="dmig-actions">
					<button type="button" class="dmig-btn is-ghost" data-dmig-modal-close><?php esc_html_e( 'Cancel', 'doruva-migrate' ); ?></button>
					<button type="button" class="dmig-btn is-danger" data-dmig-modal-confirm disabled><?php esc_html_e( 'Yes, import now', 'doruva-migrate' ); ?></button>
				</div>
			</div>
		</div>
		<?php
		$this->progress_panel( 'import' );
	}

	/**
	 * Backups page.
	 */
	private function page_backups() {
		$next = Scheduler::next_run();
		$s    = Settings::get();
		?>
		<div class="dmig-columns is-wide-left">
			<section class="dmig-card" data-dmig-backups>
				<div class="dmig-card-head">
					<h2 class="dmig-card-title"><?php esc_html_e( 'Backups', 'doruva-migrate' ); ?></h2>
					<a class="dmig-btn is-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>"><?php esc_html_e( 'Create backup', 'doruva-migrate' ); ?></a>
				</div>
				<div class="dmig-table-wrap" data-dmig-backup-list><div class="dmig-skeleton" aria-hidden="true"><span></span><span></span><span></span></div></div>
				<p class="dmig-help"><?php echo esc_html( sprintf( /* translators: %s: folder */ __( 'Stored on this server in wp-content/%s (protected from direct access).', 'doruva-migrate' ), Storage::folder_name() ) ); ?></p>
			</section>
			<aside class="dmig-stack">
				<section class="dmig-card">
					<h2 class="dmig-card-title"><?php esc_html_e( 'Scheduled backups', 'doruva-migrate' ); ?></h2>
					<?php if ( 'off' === $s['schedule'] ) : ?>
						<p class="dmig-muted"><?php esc_html_e( 'Automatic backups are off.', 'doruva-migrate' ); ?></p>
					<?php else : ?>
						<p><span class="dmig-chip is-ok"><?php echo esc_html( ucfirst( $s['schedule'] ) ); ?></span></p>
						<p class="dmig-muted">
							<?php
							/* translators: 1: date, 2: number of backups */
							echo esc_html( sprintf( __( 'Next run: %1$s. Keeping the last %2$d.', 'doruva-migrate' ), $next ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) : '—', (int) $s['keep'] ) );
							?>
						</p>
					<?php endif; ?>
					<a class="dmig-btn is-small is-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-settings' ) ); ?>"><?php esc_html_e( 'Configure', 'doruva-migrate' ); ?></a>
				</section>
				<section class="dmig-card" data-dmig-restore-script>
					<h2 class="dmig-card-title"><?php esc_html_e( 'Emergency restore script', 'doruva-migrate' ); ?></h2>
					<p class="dmig-muted"><?php esc_html_e( 'A standalone script for when the admin area cannot be reached: upload it with an archive to the WordPress folder, open it in the browser and it restores the site with the database settings of wp-config.php and replaces URLs.', 'doruva-migrate' ); ?></p>
					<button type="button" class="dmig-btn" data-dmig-generate-script><?php esc_html_e( 'Generate restore script', 'doruva-migrate' ); ?></button>
					<div data-dmig-script-result hidden></div>
				</section>
			</aside>
		</div>
		<?php
	}

	/**
	 * Warning when WP_HOME / WP_SITEURL differ from the addresses stored in the database.
	 */
	private function url_mismatch_notice() {
		$mismatch = Environment::url_mismatch();
		if ( ! $mismatch ) {
			return;
		}
		echo '<div class="dmig-alert is-warning" role="status" data-dmig-url-mismatch><strong>' . esc_html__( 'WP_HOME or WP_SITEURL is defined in wp-config.php.', 'doruva-migrate' ) . '</strong> ';
		echo esc_html(
			sprintf(
				/* translators: 1: address stored in the database, 2: address of the current request */
				__( 'The database stores %1$s, but you are connected through %2$s. Both addresses are recorded in the archive and both will be replaced during the migration.', 'doruva-migrate' ),
				$mismatch[0],
				$mismatch[1]
			)
		);
		echo '</div>';
	}

	/**
	 * Result of the check after the last import (old addresses left, unknown hosts).
	 */
	private function import_check_card() {
		$check = Import_Job::load_check();
		if ( ! is_array( $check ) || ( empty( $check['remaining'] ) && empty( $check['suggestions'] ) ) ) {
			return;
		}
		$data = array(
			'leftovers'   => isset( $check['leftovers'] ) ? array_values( (array) $check['leftovers'] ) : array(),
			'suggestions' => isset( $check['suggestions'] ) ? array_values( (array) $check['suggestions'] ) : array(),
			'remaining'   => isset( $check['remaining'] ) ? (int) $check['remaining'] : 0,
			'home'        => isset( $check['home'] ) ? (string) $check['home'] : home_url(),
		);
		echo '<section class="dmig-card dmig-import-check" id="dmig-import-check" data-dmig-import-check="' . esc_attr( (string) wp_json_encode( $data ) ) . '"></section>';
	}

	/**
	 * Find & Replace page.
	 */
	private function page_replace() {
		$this->import_check_card();
		?>
		<div class="dmig-columns is-wide-left">
			<form class="dmig-card" data-dmig-replace-form novalidate>
				<h2 class="dmig-card-title"><?php esc_html_e( 'Find & Replace', 'doruva-migrate' ); ?></h2>
				<p class="dmig-muted"><?php esc_html_e( 'Serialization-safe search and replace in this site\'s database. Always start with a dry run.', 'doruva-migrate' ); ?></p>
				<div class="dmig-pairs" data-dmig-pairs="replace"></div>
				<button type="button" class="dmig-btn is-small is-ghost" data-dmig-add-pair="replace">+ <?php esc_html_e( 'Add another pair', 'doruva-migrate' ); ?></button>
				<div class="dmig-toggle-grid is-single">
					<?php
					$this->toggle( 'smart', __( 'Smart URL & path mode', 'doruva-migrate' ), __( 'For URLs also replaces http/https, //, www, JSON-escaped and URL-encoded variants. For paths, both slash styles.', 'doruva-migrate' ), true );
					$this->toggle( 'case_insensitive', __( 'Case-insensitive', 'doruva-migrate' ) );
					?>
				</div>
				<details class="dmig-details" data-dmig-tables>
					<summary><?php esc_html_e( 'Tables', 'doruva-migrate' ); ?> <span class="dmig-muted" data-dmig-table-count></span></summary>
					<div class="dmig-table-actions"><button type="button" class="dmig-link" data-dmig-tables-all><?php esc_html_e( 'Select all', 'doruva-migrate' ); ?></button> · <button type="button" class="dmig-link" data-dmig-tables-none><?php esc_html_e( 'Select none', 'doruva-migrate' ); ?></button></div>
					<div class="dmig-table-list" data-dmig-table-list></div>
				</details>
				<div class="dmig-actions">
					<button type="submit" class="dmig-btn is-primary" data-dmig-dry><?php esc_html_e( 'Dry run (preview)', 'doruva-migrate' ); ?></button>
					<button type="button" class="dmig-btn is-danger" data-dmig-run disabled><?php esc_html_e( 'Replace now', 'doruva-migrate' ); ?></button>
				</div>
				<p class="dmig-help"><?php esc_html_e( '"Replace now" becomes available after a dry run with the same settings.', 'doruva-migrate' ); ?></p>
			</form>
			<aside class="dmig-card">
				<h2 class="dmig-card-title"><?php esc_html_e( 'Examples', 'doruva-migrate' ); ?></h2>
				<ul class="dmig-list">
					<li><strong><?php esc_html_e( 'HTTP → HTTPS', 'doruva-migrate' ); ?></strong><br><code>http://example.com</code> → <code>https://example.com</code></li>
					<li><strong><?php esc_html_e( 'Subfolder → root', 'doruva-migrate' ); ?></strong><br><code>https://example.com/new</code> → <code>https://example.com</code></li>
					<li><strong><?php esc_html_e( 'Server path', 'doruva-migrate' ); ?></strong><br><code>/home/old/public_html</code> → <code>/var/www/site</code></li>
				</ul>
				<p class="dmig-help"><?php esc_html_e( 'Serialized PHP data is rewritten with correct string lengths. Values that cannot be processed safely are left untouched and counted as skipped.', 'doruva-migrate' ); ?></p>
			</aside>
		</div>
		<?php
		$this->progress_panel( 'replace' );
	}

	/**
	 * Settings page.
	 */
	private function page_settings() {
		$s     = Settings::get();
		$name  = Settings::OPTION;
		$flags = array(
			'no_media'     => __( 'Skip media library', 'doruva-migrate' ),
			'no_themes'    => __( 'Skip themes', 'doruva-migrate' ),
			'no_plugins'   => __( 'Skip plugins', 'doruva-migrate' ),
			'no_spam'      => __( 'Skip spam comments', 'doruva-migrate' ),
			'no_revisions' => __( 'Skip post revisions', 'doruva-migrate' ),
		);
		settings_errors();
		?>
		<form method="post" action="options.php" class="dmig-card dmig-settings">
			<?php settings_fields( Settings::GROUP ); ?>
			<h2 class="dmig-card-title"><?php esc_html_e( 'Scheduled backups', 'doruva-migrate' ); ?></h2>
			<div class="dmig-inline-fields">
				<div class="dmig-field">
					<label for="dmig-schedule"><?php esc_html_e( 'Frequency', 'doruva-migrate' ); ?></label>
					<select id="dmig-schedule" name="<?php echo esc_attr( $name ); ?>[schedule]">
						<?php
						foreach ( array(
							'off'     => __( 'Off', 'doruva-migrate' ),
							'daily'   => __( 'Daily', 'doruva-migrate' ),
							'weekly'  => __( 'Weekly', 'doruva-migrate' ),
							'monthly' => __( 'Monthly', 'doruva-migrate' ),
						) as $k => $label ) {
							echo '<option value="' . esc_attr( $k ) . '" ' . selected( $s['schedule'], $k, false ) . '>' . esc_html( $label ) . '</option>';
						}
						?>
					</select>
				</div>
				<div class="dmig-field">
					<label for="dmig-hour"><?php esc_html_e( 'Time of day', 'doruva-migrate' ); ?></label>
					<select id="dmig-hour" name="<?php echo esc_attr( $name ); ?>[schedule_hour]">
						<?php for ( $h = 0; $h < 24; $h++ ) : ?>
							<option value="<?php echo esc_attr( (string) $h ); ?>" <?php selected( (int) $s['schedule_hour'], $h ); ?>><?php echo esc_html( sprintf( '%02d:00', $h ) ); ?></option>
						<?php endfor; ?>
					</select>
				</div>
				<div class="dmig-field">
					<label for="dmig-keep"><?php esc_html_e( 'Keep last', 'doruva-migrate' ); ?></label>
					<input type="number" id="dmig-keep" min="1" max="100" name="<?php echo esc_attr( $name ); ?>[keep]" value="<?php echo esc_attr( (string) $s['keep'] ); ?>">
				</div>
			</div>
			<fieldset class="dmig-field">
				<legend class="dmig-label"><?php esc_html_e( 'Scheduled backups exclude', 'doruva-migrate' ); ?></legend>
				<div class="dmig-toggle-grid">
					<?php
					foreach ( $flags as $flag => $label ) {
						$this->toggle( $name . '[schedule_exclude][]', $label, '', in_array( $flag, (array) $s['schedule_exclude'], true ), $flag );
					}
					?>
				</div>
				<p class="dmig-help"><?php esc_html_e( 'Scheduled backups run through WP-Cron, which needs visitors (or a real cron job calling wp-cron.php) to trigger.', 'doruva-migrate' ); ?></p>
			</fieldset>

			<h2 class="dmig-card-title"><?php esc_html_e( 'Import', 'doruva-migrate' ); ?></h2>
			<div class="dmig-toggle-grid is-single">
				<?php $this->toggle( $name . '[allow_url_import]', __( 'Allow import from a URL', 'doruva-migrate' ), __( 'Off by default. When on, administrators can download an archive from a public URL directly to this server.', 'doruva-migrate' ), ! empty( $s['allow_url_import'] ) ); ?>
			</div>

			<h2 class="dmig-card-title"><?php esc_html_e( 'Performance', 'doruva-migrate' ); ?></h2>
			<div class="dmig-field">
				<label for="dmig-step"><?php esc_html_e( 'Seconds of work per request', 'doruva-migrate' ); ?></label>
				<input type="number" id="dmig-step" min="3" max="20" name="<?php echo esc_attr( $name ); ?>[step_seconds]" value="<?php echo esc_attr( (string) $s['step_seconds'] ); ?>">
				<p class="dmig-help"><?php esc_html_e( 'Lower this on hosts with strict timeouts (e.g. 5). Higher values are slightly faster.', 'doruva-migrate' ); ?></p>
			</div>

			<h2 class="dmig-card-title"><?php esc_html_e( 'Uninstall', 'doruva-migrate' ); ?></h2>
			<div class="dmig-toggle-grid is-single">
				<?php $this->toggle( $name . '[delete_on_remove]', __( 'Delete all backup archives when the plugin is deleted', 'doruva-migrate' ), __( 'Settings are always removed. Archives are kept unless this is on.', 'doruva-migrate' ), ! empty( $s['delete_on_remove'] ) ); ?>
			</div>
			<div class="dmig-actions"><?php submit_button( __( 'Save settings', 'doruva-migrate' ), 'dmig-btn is-primary', 'submit', false ); ?></div>
		</form>
		<?php
	}

	/**
	 * Help page.
	 */
	private function page_help() {
		$checks = Preflight::checks();
		$site   = Environment::site();
		?>
		<div class="dmig-columns is-wide-left">
			<div class="dmig-stack">
				<section class="dmig-card">
					<h2 class="dmig-card-title"><?php esc_html_e( 'Move a site in four steps', 'doruva-migrate' ); ?></h2>
					<ol class="dmig-steps">
						<li><strong><?php esc_html_e( 'Export the source site.', 'doruva-migrate' ); ?></strong> <?php esc_html_e( 'Doruva Migrate > Export > Export site, then download the .doruva file.', 'doruva-migrate' ); ?></li>
						<li><strong><?php esc_html_e( 'Install WordPress on the destination', 'doruva-migrate' ); ?></strong> <?php esc_html_e( 'and activate Doruva Migrate there.', 'doruva-migrate' ); ?></li>
						<li><strong><?php esc_html_e( 'Import the archive.', 'doruva-migrate' ); ?></strong> <?php esc_html_e( 'Review the URL mapping and confirm. Uploads of any size work.', 'doruva-migrate' ); ?></li>
						<li><strong><?php esc_html_e( 'Log in with the source site\'s credentials.', 'doruva-migrate' ); ?></strong> <?php esc_html_e( 'Users come from the archive, so your old password applies.', 'doruva-migrate' ); ?></li>
					</ol>
				</section>
				<section class="dmig-card">
					<h2 class="dmig-card-title"><?php esc_html_e( 'What is replaced automatically', 'doruva-migrate' ); ?></h2>
					<ul class="dmig-list">
						<li><?php esc_html_e( 'Site and home URL in every variant: http/https, with or without www, protocol-relative //, JSON-escaped (Elementor, blocks), URL-encoded and double-encoded.', 'doruva-migrate' ); ?></li>
						<li><?php esc_html_e( 'Absolute server paths (ABSPATH, wp-content, uploads) with forward and back slashes.', 'doruva-migrate' ); ?></li>
						<li><?php esc_html_e( 'Serialized PHP data is rewritten with correct string lengths; objects are never instantiated.', 'doruva-migrate' ); ?></li>
						<li><?php esc_html_e( 'Table prefix including user roles and user capabilities keys.', 'doruva-migrate' ); ?></li>
						<li><?php esc_html_e( 'Not changed: base64 encoded data and root-relative links (e.g. "/old-subfolder/page").', 'doruva-migrate' ); ?></li>
					</ul>
				</section>
				<section class="dmig-card">
					<h2 class="dmig-card-title"><?php esc_html_e( 'WP-CLI', 'doruva-migrate' ); ?></h2>
<pre class="dmig-code">wp doruva-migrate export [--exclude=media,themes,plugins,inactive-plugins,inactive-themes,spam,revisions,db,files] [--password=&lt;pw&gt;] [--label=&lt;text&gt;]
wp doruva-migrate import &lt;file&gt; [--password=&lt;pw&gt;] [--yes]
wp doruva-migrate list
wp doruva-migrate search-replace &lt;old&gt; &lt;new&gt; [--dry-run] [--exact]</pre>
				</section>
				<section class="dmig-card">
					<h2 class="dmig-card-title"><?php esc_html_e( 'Frequently asked', 'doruva-migrate' ); ?></h2>
					<details class="dmig-details"><summary><?php esc_html_e( 'I was logged out after the import', 'doruva-migrate' ); ?></summary><p><?php esc_html_e( 'That is expected: the user table now comes from the archive. Log in with a username and password of the source site.', 'doruva-migrate' ); ?></p></details>
					<details class="dmig-details"><summary><?php esc_html_e( 'Links return 404 after the import', 'doruva-migrate' ); ?></summary><p><?php esc_html_e( 'Permalinks are regenerated automatically. On nginx make sure the server configuration passes requests to index.php. Visiting Settings > Permalinks and saving once also helps.', 'doruva-migrate' ); ?></p></details>
					<details class="dmig-details"><summary><?php esc_html_e( 'Does it support multisite?', 'doruva-migrate' ); ?></summary><p><?php esc_html_e( 'Not in version 1.0. Multisite networks are refused with a clear message.', 'doruva-migrate' ); ?></p></details>
					<details class="dmig-details"><summary><?php esc_html_e( 'Can I move between MySQL and SQLite?', 'doruva-migrate' ); ?></summary><p><?php esc_html_e( 'Yes, for WordPress core tables and typical plugin tables. The dump uses MySQL syntax which the SQLite Database Integration plugin translates. Check plugin specific tables after such a move.', 'doruva-migrate' ); ?></p></details>
				</section>
			</div>
			<aside class="dmig-card">
				<h2 class="dmig-card-title"><?php esc_html_e( 'System information', 'doruva-migrate' ); ?></h2>
				<table class="dmig-kv">
					<tr><th><?php esc_html_e( 'Site URL', 'doruva-migrate' ); ?></th><td><code><?php echo esc_html( $site['siteurl'] ); ?></code></td></tr>
					<tr><th><?php esc_html_e( 'Home URL', 'doruva-migrate' ); ?></th><td><code><?php echo esc_html( $site['home'] ); ?></code></td></tr>
					<tr><th><?php esc_html_e( 'WordPress', 'doruva-migrate' ); ?></th><td><?php echo esc_html( $site['wp_version'] ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Table prefix', 'doruva-migrate' ); ?></th><td><code><?php echo esc_html( $site['table_prefix'] ); ?></code></td></tr>
					<?php foreach ( $checks['checks'] as $c ) : ?>
						<tr><th><?php echo esc_html( $c['label'] ); ?></th><td><span class="dmig-dot is-<?php echo esc_attr( $c['status'] ); ?>" aria-hidden="true"></span><?php echo esc_html( $c['value'] ); ?></td></tr>
					<?php endforeach; ?>
				</table>
			</aside>
		</div>
		<?php
	}
}
