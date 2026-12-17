<?php
/**
 * REST API.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

/**
 * REST routes under doruva-migrate/v1. Every route requires manage_options,
 * except stepping an import whose database was just swapped: at that point
 * the browser's login cookie belongs to the old user table, so the import is
 * finished with the secret job key that was handed to the admin who started it.
 */
class Rest {

	const NS = 'doruva-migrate/v1';

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		// After the database swap the plugins of the imported site are active. Some of them
		// reject REST requests without a login; a request that carries the valid job key
		// is ours and must still reach the import.
		add_filter( 'rest_authentication_errors', array( $this, 'allow_job_key' ), PHP_INT_MAX );
		add_filter( 'rest_pre_dispatch', array( $this, 'allow_job_key_dispatch' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Whether a route and key belong to a running, key-authenticated import step.
	 *
	 * @param string $route Route, e.g. /doruva-migrate/v1/jobs/abc/step.
	 * @param string $key   X-Doruva-Key header.
	 * @return bool
	 */
	private static function is_key_request( $route, $key ) {
		if ( '' === $key || ! preg_match( '#^/' . preg_quote( self::NS, '#' ) . '/jobs/([a-z0-9]{8,40})(?:/step)?/?$#', (string) $route, $m ) ) {
			return false;
		}
		$job = Job::load( $m[1] );
		return $job && ! empty( $job->data['key_auth'] ) && 'import' === $job->data['type'] && $job->check_key( $key );
	}

	/**
	 * Clear authentication errors added by other plugins for our key requests.
	 *
	 * @param \WP_Error|null|true $result Result so far.
	 * @return \WP_Error|null|true
	 */
	public function allow_job_key( $result ) {
		if ( ! is_wp_error( $result ) || empty( $_SERVER['HTTP_X_DORUVA_KEY'] ) ) {
			return $result;
		}
		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? $GLOBALS['wp']->query_vars['rest_route'] : '';
		$key   = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_DORUVA_KEY'] ) );
		return self::is_key_request( $route, $key ) ? null : $result;
	}

	/**
	 * Same for plugins that short-circuit the dispatch.
	 *
	 * @param mixed            $result  Response so far.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function allow_job_key_dispatch( $result, $server, $request ) {
		if ( ! is_wp_error( $result ) ) {
			return $result;
		}
		return self::is_key_request( $request->get_route(), (string) $request->get_header( 'x_doruva_key' ) ) ? null : $result;
	}

	/**
	 * Capability check.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_options' ) && ! is_multisite();
	}

	/**
	 * Register routes.
	 */
	public function routes() {
		$admin = array( __CLASS__, 'can_manage' );
		$name  = '(?P<name>[A-Za-z0-9][A-Za-z0-9._\-]{0,180}\.doruva)';

		register_rest_route(
			self::NS,
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'status' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/export',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'export' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<id>[a-z0-9]{8,40})',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'job_get' ),
				'permission_callback' => array( $this, 'can_job' ),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<id>[a-z0-9]{8,40})/step',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'job_step' ),
				'permission_callback' => array( $this, 'can_job' ),
			)
		);
		register_rest_route(
			self::NS,
			'/jobs/(?P<id>[a-z0-9]{8,40})/cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'job_cancel' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/backups',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'backups' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/backups/' . $name,
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'backup_update' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'backup_delete' ),
					'permission_callback' => $admin,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/backups/' . $name . '/inspect',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'backup_inspect' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/import',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'import' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/import-url',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'import_url' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/uploads',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'upload_init' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/uploads/(?P<id>[a-z0-9]{20})/chunk',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'upload_chunk' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/uploads/(?P<id>[a-z0-9]{20})/complete',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'upload_complete' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/tables',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'tables' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/replace',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'replace' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/import-check',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'import_check_dismiss' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NS,
			'/restore-script',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restore_script' ),
				'permission_callback' => $admin,
			)
		);
	}

	/**
	 * Error response helper.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return \WP_Error
	 */
	private static function error( $message, $status = 400 ) {
		return new \WP_Error( 'doruva_mig_error', $message, array( 'status' => $status ) );
	}

	/**
	 * Permission for job routes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function can_job( $request ) {
		if ( self::can_manage() ) {
			return true;
		}
		$job = Job::load( $request['id'] );
		if ( ! $job || empty( $job->data['key_auth'] ) || 'import' !== $job->data['type'] ) {
			return false;
		}
		return $job->check_key( (string) $request->get_header( 'x_doruva_key' ) );
	}

	/**
	 * GET /status.
	 *
	 * @return \WP_REST_Response
	 */
	public function status() {
		return rest_ensure_response(
			array(
				'preflight' => Preflight::checks(),
				'site'      => array_intersect_key( Environment::site(), array_flip( array( 'home', 'siteurl', 'wp_version', 'db_engine', 'table_prefix' ) ) ),
			)
		);
	}

	/**
	 * POST /export.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function export( $request ) {
		$params = $request->get_json_params();
		try {
			$job = Export_Job::start( is_array( $params ) ? $params : array(), 'manual' );
		} catch ( \Exception $e ) {
			return self::error( $e->getMessage() );
		}
		return rest_ensure_response( array_merge( $job->to_public(), array( 'key' => $job->data['key'] ) ) );
	}

	/**
	 * GET /jobs/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function job_get( $request ) {
		$job = Job::load( $request['id'] );
		if ( ! $job ) {
			return self::error( __( 'Job not found.', 'doruva-migrate' ), 404 );
		}
		return rest_ensure_response( $job->to_public() );
	}

	/**
	 * POST /jobs/{id}/step.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function job_step( $request ) {
		$job = Job::load( $request['id'] );
		if ( ! $job ) {
			return self::error( __( 'Job not found.', 'doruva-migrate' ), 404 );
		}
		$job = Runner::step( $job );
		return rest_ensure_response( $job->to_public() );
	}

	/**
	 * POST /jobs/{id}/cancel.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function job_cancel( $request ) {
		$job = Job::load( $request['id'] );
		if ( ! $job ) {
			return self::error( __( 'Job not found.', 'doruva-migrate' ), 404 );
		}
		if ( ! Runner::cancel( $job ) ) {
			return self::error( __( 'This job can no longer be cancelled: the new database is already active. Let it finish.', 'doruva-migrate' ), 409 );
		}
		$job = Job::load( $job->id );
		return rest_ensure_response( $job->to_public() );
	}

	/**
	 * GET /backups.
	 *
	 * @return \WP_REST_Response
	 */
	public function backups() {
		$items = Storage::list_backups();
		foreach ( $items as &$item ) {
			$item['download'] = Admin::download_url( $item['name'] );
		}
		return rest_ensure_response(
			array(
				'items'    => $items,
				'free'     => Storage::free_space(),
				'next_run' => Scheduler::next_run(),
			)
		);
	}

	/**
	 * POST /backups/{name}: label and notes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function backup_update( $request ) {
		$name = Storage::valid_name( $request['name'] );
		if ( ! $name || ! Storage::path( $name ) ) {
			return self::error( __( 'Backup not found.', 'doruva-migrate' ), 404 );
		}
		$meta = Storage::read_meta( $name );
		if ( null !== $request->get_param( 'label' ) ) {
			$meta['label'] = sanitize_text_field( (string) $request->get_param( 'label' ) );
		}
		if ( null !== $request->get_param( 'notes' ) ) {
			$meta['notes'] = sanitize_textarea_field( (string) $request->get_param( 'notes' ) );
		}
		Storage::write_meta( $name, $meta );
		return rest_ensure_response( $meta );
	}

	/**
	 * DELETE /backups/{name}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function backup_delete( $request ) {
		if ( ! Storage::delete_backup( $request['name'] ) ) {
			return self::error( __( 'Backup not found or could not be deleted.', 'doruva-migrate' ), 404 );
		}
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * GET /backups/{name}/inspect.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function backup_inspect( $request ) {
		$path = Storage::path( $request['name'] );
		if ( ! $path ) {
			return self::error( __( 'Backup not found.', 'doruva-migrate' ), 404 );
		}
		try {
			$info = Import_Job::inspect( $path );
		} catch ( \Exception $e ) {
			return self::error( $e->getMessage() );
		}
		$info['name'] = basename( $path );
		return rest_ensure_response( $info );
	}

	/**
	 * POST /import.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import( $request ) {
		$path = Storage::path( (string) $request->get_param( 'name' ) );
		if ( ! $path ) {
			return self::error( __( 'Backup not found.', 'doruva-migrate' ), 404 );
		}
		if ( ! rest_sanitize_boolean( $request->get_param( 'confirm' ) ) ) {
			return self::error( __( 'Please confirm that this site will be overwritten.', 'doruva-migrate' ) );
		}
		try {
			$job = Import_Job::start(
				$path,
				(string) $request->get_param( 'password' ),
				array( 'ignore_errors' => rest_sanitize_boolean( $request->get_param( 'ignore_errors' ) ) )
			);
		} catch ( \Exception $e ) {
			return self::error( $e->getMessage() );
		}
		return rest_ensure_response( array_merge( $job->to_public(), array( 'key' => $job->data['key'] ) ) );
	}

	/**
	 * POST /import-url.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import_url( $request ) {
		try {
			$job = Download_Job::start( (string) $request->get_param( 'url' ) );
		} catch ( \Exception $e ) {
			return self::error( $e->getMessage() );
		}
		return rest_ensure_response( array_merge( $job->to_public(), array( 'key' => $job->data['key'] ) ) );
	}

	/**
	 * POST /uploads.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function upload_init( $request ) {
		try {
			return rest_ensure_response( Uploader::init( (string) $request->get_param( 'name' ), (int) $request->get_param( 'size' ) ) );
		} catch ( \Exception $e ) {
			return self::error( $e->getMessage() );
		}
	}

	/**
	 * POST /uploads/{id}/chunk?offset=N with a raw body.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function upload_chunk( $request ) {
		try {
			$received = Uploader::chunk( $request['id'], (int) $request->get_param( 'offset' ), (string) $request->get_body() );
		} catch ( \Exception $e ) {
			return self::error( $e->getMessage() );
		}
		return rest_ensure_response( array( 'received' => $received ) );
	}

	/**
	 * POST /uploads/{id}/complete.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function upload_complete( $request ) {
		try {
			$name = Uploader::complete( $request['id'] );
		} catch ( \Exception $e ) {
			return self::error( $e->getMessage() );
		}
		return rest_ensure_response( array( 'name' => $name ) );
	}

	/**
	 * GET /tables.
	 *
	 * @return \WP_REST_Response
	 */
	public function tables() {
		global $wpdb;
		$adapter = new Wpdb_Adapter();
		return rest_ensure_response(
			array(
				'tables' => $adapter->tables_with_prefix( $wpdb->prefix ),
				'home'   => home_url(),
			)
		);
	}

	/**
	 * POST /replace.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function replace( $request ) {
		$pairs  = $request->get_param( 'pairs' );
		$tables = $request->get_param( 'tables' );
		$pairs  = is_array( $pairs ) ? $pairs : array();
		$tables = is_array( $tables ) ? array_map( 'sanitize_text_field', $tables ) : array();
		$clean  = array();
		foreach ( $pairs as $p ) {
			if ( is_array( $p ) && isset( $p['search'] ) ) {
				$clean[] = array(
					'search'  => (string) $p['search'],
					'replace' => isset( $p['replace'] ) ? (string) $p['replace'] : '',
				);
			}
		}
		try {
			$job = Replace_Job::start(
				$clean,
				$tables,
				rest_sanitize_boolean( $request->get_param( 'dry_run' ) ),
				rest_sanitize_boolean( $request->get_param( 'smart' ) ),
				rest_sanitize_boolean( $request->get_param( 'case_insensitive' ) )
			);
		} catch ( \Exception $e ) {
			return self::error( $e->getMessage() );
		}
		return rest_ensure_response( array_merge( $job->to_public(), array( 'key' => $job->data['key'] ) ) );
	}

	/**
	 * DELETE /import-check: forget the result of the check after the last import.
	 *
	 * @return \WP_REST_Response
	 */
	public function import_check_dismiss() {
		Import_Job::clear_check();
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * POST /restore-script.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore_script() {
		try {
			$info = Restore_Script::generate();
		} catch ( \Exception $e ) {
			return self::error( $e->getMessage() );
		}
		return rest_ensure_response( $info );
	}
}
