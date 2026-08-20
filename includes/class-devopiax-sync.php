<?php
/**
 * Plugin container.
 *
 * A single, explicit composition root: every module is instantiated here and
 * exposed as a read-only property, so there is exactly one place to look when
 * tracing behaviour.
 *
 * @package Devopiax_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Devopiax_Sync
 */
final class Devopiax_Sync {

	/**
	 * Singleton instance.
	 *
	 * @var Devopiax_Sync|null
	 */
	protected static $instance = null;

	/**
	 * Logger module.
	 *
	 * @var Devopiax_Sync_Logger
	 */
	public $logger;

	/**
	 * Core sync engine.
	 *
	 * @var Devopiax_Sync_Engine
	 */
	public $engine;

	/**
	 * Cron handler.
	 *
	 * @var Devopiax_Sync_Cron
	 */
	public $cron;

	/**
	 * REST controller.
	 *
	 * @var Devopiax_Sync_REST
	 */
	public $rest;

	/**
	 * Admin UI. Null on front-end requests.
	 *
	 * @var Devopiax_Sync_Admin|null
	 */
	public $admin = null;

	/**
	 * Dashboard widget. Null on front-end requests.
	 *
	 * @var Devopiax_Sync_Dashboard_Widget|null
	 */
	public $widget = null;

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return Devopiax_Sync
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}

		return self::$instance;
	}

	/**
	 * Private constructor — use instance().
	 */
	private function __construct() {}

	/**
	 * Prevent cloning.
	 *
	 * @return void
	 */
	private function __clone() {}

	/**
	 * Prevent unserialisation.
	 *
	 * @throws Exception Always.
	 *
	 * @return void
	 */
	public function __wakeup() {
		throw new Exception( 'Devopiax_Sync is a singleton and cannot be unserialised.' );
	}

	/**
	 * Instantiate the modules and register global hooks.
	 *
	 * @return void
	 */
	protected function init() {
		$this->logger = Devopiax_Sync_Logger::instance();
		$this->engine = Devopiax_Sync_Engine::instance();
		$this->cron   = Devopiax_Sync_Cron::instance();
		$this->rest   = Devopiax_Sync_REST::instance();

		if ( is_admin() ) {
			$this->admin  = Devopiax_Sync_Admin::instance();
			$this->widget = Devopiax_Sync_Dashboard_Widget::instance();
		}

		add_action( 'init', array( $this, 'load_textdomain' ) );

		/**
		 * Fires once every module has been instantiated.
		 *
		 * The canonical place for third-party integrations to attach.
		 *
		 * @since 1.0.0
		 *
		 * @param Devopiax_Sync $plugin The plugin container.
		 */
		do_action( 'devopiax_sync_loaded', $this );
	}

	/**
	 * Load translations.
	 *
	 * @return void
	 */
	public function load_textdomain() {
		load_plugin_textdomain(
			'devopiax-update-sheet',
			false,
			dirname( DEVOPIAX_SYNC_BASENAME ) . '/languages'
		);
	}

	/**
	 * Convenience proxy: run a synchronisation.
	 *
	 * @param array $args Run arguments. See Devopiax_Sync_Engine::run().
	 *
	 * @return array|WP_Error
	 */
	public function sync( $args = array() ) {
		return $this->engine->run( $args );
	}
}

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- devopiax_sync() is a deliberate, minimal global accessor for the singleton above; splitting it into its own file would be pure ceremony for one line.
/**
 * Global accessor.
 *
 * Usage: `devopiax_sync()->sync( array( 'source' => 'my-integration' ) );`
 *
 * @return Devopiax_Sync
 */
function devopiax_sync() {
	return Devopiax_Sync::instance();
}
