<?php
/**
 * Persistent job state.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * A long running task (export, import, replace, download) split into steps.
 *
 * State lives in a JSON file in the protected backup folder, not in the
 * database, so it survives the database being replaced during an import.
 */
class Job {

	/**
	 * Id.
	 *
	 * @var string
	 */
	public $id;

	/**
	 * Data.
	 *
	 * @var array
	 */
	public $data = array();

	/**
	 * Lock handle.
	 *
	 * @var resource|null
	 */
	private $lock = null;

	/**
	 * Create a job.
	 *
	 * @param string $type Type.
	 * @param array  $data Initial data.
	 * @return Job
	 */
	public static function create( $type, array $data = array() ) {
		$job       = new self();
		$job->id   = strtolower( wp_generate_password( 16, false, false ) );
		$job->data = array_merge(
			array(
				'type'     => $type,
				'status'   => 'running',
				'stage'    => 'init',
				'progress' => 0,
				'message'  => '',
				'created'  => time(),
				'updated'  => time(),
				'started'  => microtime( true ),
				'user_id'  => get_current_user_id(),
				'key'      => wp_generate_password( 32, false, false ),
				'stats'    => array(),
				'result'   => array(),
				'warnings' => array(),
			),
			$data
		);
		wp_mkdir_p( $job->dir() );
		Storage::protect( $job->dir() );
		$job->save();
		return $job;
	}

	/**
	 * Load a job.
	 *
	 * @param string $id Id.
	 * @return Job|null
	 */
	public static function load( $id ) {
		$id = strtolower( (string) $id );
		if ( ! preg_match( '/^[a-z0-9]{8,40}$/', $id ) ) {
			return null;
		}
		$file = Storage::jobs_dir() . '/' . $id . '/job.json';
		if ( ! is_file( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $data ) ) {
			return null;
		}
		$job       = new self();
		$job->id   = $id;
		$job->data = $data;
		return $job;
	}

	/**
	 * Job directory.
	 *
	 * @return string
	 */
	public function dir() {
		return Storage::jobs_dir() . '/' . $this->id;
	}

	/**
	 * Persist (atomically).
	 */
	public function save() {
		$this->data['updated'] = time();
		$file                  = $this->dir() . '/job.json';
		$tmp                   = $file . '.tmp';
		file_put_contents( $tmp, wp_json_encode( $this->data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
			copy( $tmp, $file );
			wp_delete_file( $tmp );
		}
	}

	/**
	 * Acquire an exclusive lock (non blocking).
	 *
	 * @return bool
	 */
	public function lock() {
		$fh = @fopen( $this->dir() . '/lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $fh ) {
			return false;
		}
		if ( ! flock( $fh, LOCK_EX | LOCK_NB ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		$this->lock = $fh;
		return true;
	}

	/**
	 * Release the lock.
	 */
	public function unlock() {
		if ( $this->lock ) {
			flock( $this->lock, LOCK_UN );
			fclose( $this->lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$this->lock = null;
		}
	}

	/**
	 * Whether the job is still running.
	 *
	 * @return bool
	 */
	public function is_running() {
		return 'running' === $this->data['status'];
	}

	/**
	 * Mark as failed.
	 *
	 * @param string $message Message.
	 */
	public function fail( $message ) {
		$this->data['status']  = 'error';
		$this->data['message'] = $message;
		$this->save();
	}

	/**
	 * Check a job key.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public function check_key( $key ) {
		return is_string( $key ) && '' !== $key && hash_equals( (string) $this->data['key'], $key );
	}

	/**
	 * Public representation (no secrets).
	 *
	 * @return array
	 */
	public function to_public() {
		$d = $this->data;
		return array(
			'id'       => $this->id,
			'type'     => $d['type'],
			'status'   => $d['status'],
			'stage'    => $d['stage'],
			'progress' => round( (float) $d['progress'], 1 ),
			'message'  => $d['message'],
			'stats'    => $d['stats'],
			'result'   => $d['result'],
			'warnings' => $d['warnings'],
			'elapsed'  => round( microtime( true ) - (float) $d['started'], 1 ),
			'auth'     => ! empty( $d['key_auth'] ) ? 'key' : 'cookie',
		);
	}

	/**
	 * Remove old job folders (older than one day, not running).
	 */
	public static function cleanup_old() {
		foreach ( (array) glob( Storage::jobs_dir() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$file = $dir . '/job.json';
			$age  = time() - (int) @filemtime( is_file( $file ) ? $file : $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $age > DAY_IN_SECONDS ) {
				Storage::rrmdir( $dir );
			}
		}
		foreach ( (array) glob( Storage::uploads_dir() . '/*' ) as $file ) {
			if ( is_file( $file ) && time() - (int) filemtime( $file ) > DAY_IN_SECONDS && ! in_array( basename( $file ), array( 'index.php', 'index.html', '.htaccess', 'web.config' ), true ) ) {
				wp_delete_file( $file );
			}
		}
		// Restore scripts that were generated but never downloaded.
		foreach ( (array) glob( Storage::jobs_dir() . '/restore-*.txt' ) as $file ) {
			if ( time() - (int) filemtime( $file ) > HOUR_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
		foreach ( (array) glob( Storage::dir() . '/*.doruva.part' ) as $file ) {
			if ( time() - (int) filemtime( $file ) > DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}
}
