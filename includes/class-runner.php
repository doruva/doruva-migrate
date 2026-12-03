<?php
/**
 * Dispatches job steps.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Runs steps of any job type with locking and error handling.
 */
class Runner {

	/**
	 * Handlers per job type.
	 *
	 * @return array
	 */
	private static function handlers() {
		/**
		 * Filters the job handlers. Each handler class needs static step( Job ) and cancel( Job ).
		 *
		 * @param array $handlers Map of type => class.
		 */
		return apply_filters(
			'doruva_mig_job_handlers',
			array(
				'export'   => Export_Job::class,
				'import'   => Import_Job::class,
				'replace'  => Replace_Job::class,
				'download' => Download_Job::class,
			)
		);
	}

	/**
	 * Run one step.
	 *
	 * @param Job $job Job.
	 * @return Job
	 */
	public static function step( Job $job ) {
		if ( ! $job->is_running() ) {
			return $job;
		}
		$handlers = self::handlers();
		$type     = $job->data['type'];
		if ( ! isset( $handlers[ $type ] ) ) {
			$job->fail( __( 'Unknown job type.', 'doruva-migrate' ) );
			return $job;
		}
		if ( ! $job->lock() ) {
			// Another request is still working on this job; report the current state.
			return Job::load( $job->id );
		}
		Environment::raise_limits();
		try {
			call_user_func( array( $handlers[ $type ], 'step' ), $job );
		} catch ( \Throwable $e ) {
			$job->fail( $e->getMessage() );
			unset( $job->data['enc_key'] );
			$job->save();
			if ( 'export' === $type && ! empty( $job->data['archive']['path'] ) && is_file( $job->data['archive']['path'] ) ) {
				wp_delete_file( $job->data['archive']['path'] );
			}
		}
		$job->unlock();
		return $job;
	}

	/**
	 * Cancel.
	 *
	 * @param Job $job Job.
	 * @return bool
	 */
	public static function cancel( Job $job ) {
		if ( ! $job->is_running() ) {
			return true;
		}
		$handlers = self::handlers();
		$type     = $job->data['type'];
		$locked   = false;
		for ( $i = 0; $i < 60 && ! $locked; $i++ ) {
			$locked = $job->lock();
			if ( ! $locked ) {
				usleep( 250000 );
			}
		}
		$job = Job::load( $job->id );
		if ( ! $job || ! $job->is_running() ) {
			return true;
		}
		if ( 'replace' === $type ) {
			$job->data['status']  = 'cancelled';
			$job->data['message'] = __( 'Cancelled. Changes made before cancelling are kept.', 'doruva-migrate' );
			$job->save();
			return true;
		}
		$res = isset( $handlers[ $type ] ) && method_exists( $handlers[ $type ], 'cancel' ) ? call_user_func( array( $handlers[ $type ], 'cancel' ), $job ) : false;
		return false !== $res;
	}

	/**
	 * Run until finished (CLI, cron).
	 *
	 * @param Job           $job         Job.
	 * @param int           $max_seconds Stop after this many seconds (0 = no limit).
	 * @param callable|null $tick        Called after every step with the job.
	 * @return Job
	 */
	public static function run( Job $job, $max_seconds = 0, $tick = null ) {
		$start = time();
		while ( $job && $job->is_running() ) {
			$job = self::step( $job );
			if ( $tick ) {
				call_user_func( $tick, $job );
			}
			if ( $max_seconds && time() - $start >= $max_seconds ) {
				break;
			}
			$job = Job::load( $job->id );
		}
		return $job;
	}
}
