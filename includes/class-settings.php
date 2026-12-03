<?php
/**
 * Settings (Settings API).
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings stored in one option.
 */
class Settings {

	const OPTION = 'doruva_mig_settings';
	const GROUP  = 'doruva_mig_settings_group';

	/**
	 * Export exclusion flags offered for scheduled backups.
	 *
	 * @var array
	 */
	const SCHEDULE_FLAGS = array( 'no_media', 'no_themes', 'no_plugins', 'no_spam', 'no_revisions' );

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'schedule'         => 'off',
			'schedule_hour'    => 3,
			'keep'             => 5,
			'schedule_exclude' => array( 'no_spam', 'no_revisions' ),
			'allow_url_import' => false,
			'step_seconds'     => 8,
			'delete_on_remove' => false,
		);
	}

	/**
	 * Current settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'update_option_' . self::OPTION, array( Scheduler::class, 'reschedule' ) );
		add_action( 'add_option_' . self::OPTION, array( Scheduler::class, 'reschedule' ) );
	}

	/**
	 * Register the setting.
	 */
	public function register_setting() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Sanitize.
	 *
	 * @param mixed $input Input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();

		$schedule        = isset( $input['schedule'] ) ? sanitize_key( $input['schedule'] ) : 'off';
		$out['schedule'] = in_array( $schedule, array( 'off', 'daily', 'weekly', 'monthly' ), true ) ? $schedule : 'off';

		$out['schedule_hour'] = isset( $input['schedule_hour'] ) ? min( 23, max( 0, absint( $input['schedule_hour'] ) ) ) : 3;
		$out['keep']          = isset( $input['keep'] ) ? min( 100, max( 1, absint( $input['keep'] ) ) ) : 5;
		$out['step_seconds']  = isset( $input['step_seconds'] ) ? min( 20, max( 3, absint( $input['step_seconds'] ) ) ) : 8;

		$flags = isset( $input['schedule_exclude'] ) && is_array( $input['schedule_exclude'] ) ? array_map( 'sanitize_key', $input['schedule_exclude'] ) : array();

		$out['schedule_exclude'] = array_values( array_intersect( self::SCHEDULE_FLAGS, $flags ) );
		$out['allow_url_import'] = ! empty( $input['allow_url_import'] );
		$out['delete_on_remove'] = ! empty( $input['delete_on_remove'] );
		return $out;
	}
}
