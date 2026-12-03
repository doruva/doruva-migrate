<?php
/**
 * Plugin bootstrap.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class and module registry.
 */
class Plugin {

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Loaded modules.
	 *
	 * @var array
	 */
	private $modules = array();

	/**
	 * Option names owned by the plugin. They are preserved when a site is imported.
	 *
	 * @var array
	 */
	const OPTIONS = array( 'doruva_mig_settings', 'doruva_mig_version' );

	/**
	 * Get the instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Boot modules.
	 */
	private function boot() {
		$modules = array(
			'settings'  => Settings::class,
			'rest'      => Rest::class,
			'admin'     => Admin::class,
			'scheduler' => Scheduler::class,
		);

		/**
		 * Filters the module registry. Add-ons can register their own module
		 * classes here; each class receives no arguments and should hook itself
		 * in its constructor or in a register() method.
		 *
		 * @param array $modules Map of id => class name.
		 */
		$modules = apply_filters( 'doruva_mig_modules', $modules );
		foreach ( $modules as $id => $class ) {
			if ( is_string( $class ) && class_exists( $class ) ) {
				$obj = new $class();
				if ( method_exists( $obj, 'register' ) ) {
					$obj->register();
				}
				$this->modules[ $id ] = $obj;
			}
		}

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'doruva-migrate', Cli::class );
		}

		if ( get_option( 'doruva_mig_version' ) !== DORUVA_MIG_VERSION ) {
			update_option( 'doruva_mig_version', DORUVA_MIG_VERSION, false );
		}

		/**
		 * Fires after Doruva Migrate has loaded its modules.
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'doruva_mig_loaded', $this );
	}

	/**
	 * Get a module.
	 *
	 * @param string $id Module id.
	 * @return object|null
	 */
	public function module( $id ) {
		return isset( $this->modules[ $id ] ) ? $this->modules[ $id ] : null;
	}

	/**
	 * Activation.
	 */
	public static function activate() {
		Storage::dir();
		if ( false === get_option( 'doruva_mig_settings' ) ) {
			add_option( 'doruva_mig_settings', Settings::defaults(), '', false );
		}
		Scheduler::reschedule();
	}

	/**
	 * Deactivation.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( Scheduler::HOOK );
		wp_clear_scheduled_hook( Scheduler::CONTINUE_HOOK );
	}
}
