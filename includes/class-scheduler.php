<?php
/**
 * Scheduled backups (WP-Cron).
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Runs scheduled exports in the background.
 */
class Scheduler {

	const HOOK          = 'doruva_mig_scheduled_backup';
	const CONTINUE_HOOK = 'doruva_mig_continue_job';
	const BUDGET        = 25;

	/**
	 * Hooks.
	 */
	public function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
		add_action( self::HOOK, array( __CLASS__, 'run_scheduled' ) );
		add_action( self::CONTINUE_HOOK, array( __CLASS__, 'continue_job' ) );
	}

	/**
	 * Monthly interval.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function schedules( $schedules ) {
		$schedules['doruva_mig_monthly'] = array(
			'interval' => 30 * DAY_IN_SECONDS,
			'display'  => __( 'Once a month (Doruva Migrate)', 'doruva-migrate' ),
		);
		return $schedules;
	}

	/**
	 * (Re)create the recurring event from the settings.
	 */
	public static function reschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		$s = Settings::get();
		if ( 'off' === $s['schedule'] || is_multisite() ) {
			return;
		}
		$map  = array(
			'daily'   => 'daily',
			'weekly'  => 'weekly',
			'monthly' => 'doruva_mig_monthly',
		);
		$tz   = wp_timezone();
		$next = new \DateTime( 'today', $tz );
		$next->setTime( (int) $s['schedule_hour'], 0 );
		if ( $next->getTimestamp() <= time() ) {
			$next->modify( '+1 day' );
		}
		if ( ! has_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ) ) {
			add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
		}
		wp_schedule_event( $next->getTimestamp(), $map[ $s['schedule'] ], self::HOOK );
	}

	/**
	 * Start a scheduled export.
	 */
	public static function run_scheduled() {
		$s     = Settings::get();
		$flags = array();
		foreach ( (array) $s['schedule_exclude'] as $f ) {
			$flags[ $f ] = true;
		}
		$flags['label'] = __( 'Scheduled backup', 'doruva-migrate' );
		try {
			$job = Export_Job::start( $flags, 'scheduled' );
		} catch ( \Exception $e ) {
			return;
		}
		self::work( $job->id );
	}

	/**
	 * Continue a background job.
	 *
	 * @param string $id Job id.
	 */
	public static function continue_job( $id ) {
		self::work( $id );
	}

	/**
	 * Work on a job for a while, then hand over to the next cron run.
	 *
	 * @param string $id Job id.
	 */
	private static function work( $id ) {
		$job = Job::load( $id );
		if ( ! $job || ! $job->is_running() ) {
			return;
		}
		$job = Runner::run( $job, self::BUDGET );
		if ( $job && $job->is_running() ) {
			wp_schedule_single_event( time() + 5, self::CONTINUE_HOOK, array( $id ) );
		}
	}

	/**
	 * Keep only the newest N scheduled backups.
	 */
	public static function prune() {
		$s     = Settings::get();
		$keep  = max( 1, (int) $s['keep'] );
		$count = 0;
		foreach ( Storage::list_backups() as $item ) {
			if ( isset( $item['trigger'] ) && 'scheduled' === $item['trigger'] ) {
				++$count;
				if ( $count > $keep ) {
					Storage::delete_backup( $item['name'] );
				}
			}
		}
	}

	/**
	 * Next scheduled run timestamp.
	 *
	 * @return int|false
	 */
	public static function next_run() {
		return wp_next_scheduled( self::HOOK );
	}
}
