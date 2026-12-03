<?php
/**
 * Storage provider contract.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * A place where finished archives are kept. Version 1 ships the local
 * provider only; remote providers (S3, Google Drive, FTP, ...) can be added by
 * an add-on through the "doruva_mig_storage_providers" filter.
 */
interface Storage_Provider {

	/**
	 * Unique id, e.g. "local".
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Human readable label.
	 *
	 * @return string
	 */
	public function label();

	/**
	 * List stored archives.
	 *
	 * @return array List of arrays: name, size, created, meta.
	 */
	public function items();

	/**
	 * Store a finished local archive.
	 *
	 * @param string $local_path Absolute path of the archive.
	 * @param array  $meta       Metadata.
	 * @return bool
	 */
	public function put( $local_path, array $meta );

	/**
	 * Fetch an archive to a local path so it can be restored.
	 *
	 * @param string $name       Archive name.
	 * @param string $local_path Destination path.
	 * @return bool
	 */
	public function fetch( $name, $local_path );

	/**
	 * Delete an archive.
	 *
	 * @param string $name Archive name.
	 * @return bool
	 */
	public function delete( $name );
}
