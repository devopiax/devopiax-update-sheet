<?php
/**
 * WP-Cron scheduling.
 *
 * Registers a dynamic interval derived from the user's setting and keeps the
 * schedule in sync whenever that setting changes.
 *
 * @package Devopiax_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Devopiax_Sync_Cron
 */
class Devopiax_Sync_Cron {

	/**
	 * Cron hook fired on each scheduled run.
	 */
	const HOOK = 'devopiax_sync_scheduled_event';

	/**
	 * Name of the dynamic schedule.
	 */
	const SCHEDULE = 'devopiax_sync_interval';

	/**
	 * Singleton instance.
	 *
	 * @var Devopiax_Sync_Cron|null
	 */
	protected static $instance = null;

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return Devopiax_Sync_Cron
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor: wire the hooks.
	 */
	protected function __construct() {
		add_filter( 'cron_schedules', array( $this, 'register_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Register the dynamic interval with WP-Cron.
	 *
	 * @param array $schedules Existing schedules.
	 *
	 * @return array
	 */
	public function register_schedule( $schedules ) {
		$minutes = (int) Devopiax_Sync_Settings::get( 'interval_minutes', 0 );

		if ( $minutes < 1 ) {
			return $schedules;
		}

		$schedules[ self::SCHEDULE ] = array(
			'interval' => $minutes * MINUTE_IN_SECONDS,
			'display'  => sprintf(
				/* translators: %d: number of minutes. */
				_n( 'Every %d minute (Devopiax Update Sheet)', 'Every %d minutes (Devopiax Update Sheet)', $minutes, 'devopiax-update-sheet' ),
				$minutes
			),
		);

		return $schedules;
	}

	/**
	 * Ensure the event is scheduled iff an interval is configured.
	 *
	 * Runs on every request but does nothing when the state already matches.
	 *
	 * @return void
	 */
	public static function ensure_scheduled() {
		$minutes = (int) Devopiax_Sync_Settings::get( 'interval_minutes', 0 );
		$next    = wp_next_scheduled( self::HOOK );

		if ( $minutes < 1 ) {
			if ( $next ) {
				self::clear_schedules();
			}

			return;
		}

		if ( ! $next ) {
			wp_schedule_event( time() + ( $minutes * MINUTE_IN_SECONDS ), self::SCHEDULE, self::HOOK );
		}
	}

	/**
	 * Re-create the schedule from scratch. Call after the interval changes.
	 *
	 * @return void
	 */
	public static function reschedule() {
		self::clear_schedules();

		$minutes = (int) Devopiax_Sync_Settings::get( 'interval_minutes', 0 );

		if ( $minutes < 1 ) {
			return;
		}

		wp_schedule_event( time() + ( $minutes * MINUTE_IN_SECONDS ), self::SCHEDULE, self::HOOK );
	}

	/**
	 * Remove every scheduled occurrence of the plugin's event.
	 *
	 * @return void
	 */
	public static function clear_schedules() {
		wp_clear_scheduled_hook( self::HOOK );

		// Defensive sweep for orphaned occurrences with stray arguments.
		$timestamp = wp_next_scheduled( self::HOOK );

		while ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::HOOK );
			$timestamp = wp_next_scheduled( self::HOOK );
		}
	}

	/**
	 * Timestamp of the next scheduled run.
	 *
	 * @return int 0 when cron is disabled.
	 */
	public static function next_run() {
		$next = wp_next_scheduled( self::HOOK );

		return $next ? (int) $next : 0;
	}

	/**
	 * Execute the scheduled synchronisation.
	 *
	 * The lock lives in the engine, so overlapping cron ticks resolve to a
	 * single run without any extra coordination here.
	 *
	 * @return void
	 */
	public function run() {
		$result = Devopiax_Sync_Engine::instance()->run(
			array(
				'source' => 'cron',
				'force'  => false,
			)
		);

		if ( is_wp_error( $result ) ) {
			Devopiax_Sync_Logger::instance()->error( 'Cron run aborted: ' . $result->get_error_message() );
		}
	}
}
