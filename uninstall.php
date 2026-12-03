<?php
/**
 * Uninstall Doruva Migrate.
 *
 * Settings, scheduled events and temporary job data are always removed.
 * Backup archives are kept unless "Delete all backup archives when the plugin
 * is deleted" was enabled in the settings.
 *
 * @package Doruva\Migrate
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
defined( 'ABSPATH' ) || exit;

$doruva_mig_settings = get_option( 'doruva_mig_settings', array() );
$doruva_mig_delete   = is_array( $doruva_mig_settings ) && ! empty( $doruva_mig_settings['delete_on_remove'] );

wp_clear_scheduled_hook( 'doruva_mig_scheduled_backup' );
wp_clear_scheduled_hook( 'doruva_mig_continue_job' );
delete_option( 'doruva_mig_settings' );
delete_option( 'doruva_mig_version' );
delete_transient( 'doruva_mig_content_size' );

/**
 * Recursively delete a directory.
 *
 * @param string $dir Directory.
 */
function doruva_mig_uninstall_rmdir( $dir ) {
	$items = scandir( $dir );
	foreach ( (array) $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$path = $dir . '/' . $item;
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			doruva_mig_uninstall_rmdir( $path );
		} else {
			wp_delete_file( $path );
		}
	}
	@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}

foreach ( (array) glob( WP_CONTENT_DIR . '/doruva-migrate-*', GLOB_ONLYDIR ) as $doruva_mig_dir ) {
	if ( $doruva_mig_delete ) {
		doruva_mig_uninstall_rmdir( $doruva_mig_dir );
	} else {
		foreach ( array( 'jobs', 'uploads' ) as $doruva_mig_sub ) {
			if ( is_dir( $doruva_mig_dir . '/' . $doruva_mig_sub ) ) {
				doruva_mig_uninstall_rmdir( $doruva_mig_dir . '/' . $doruva_mig_sub );
			}
		}
		foreach ( (array) glob( $doruva_mig_dir . '/*.part' ) as $doruva_mig_part ) {
			wp_delete_file( $doruva_mig_part );
		}
	}
}
