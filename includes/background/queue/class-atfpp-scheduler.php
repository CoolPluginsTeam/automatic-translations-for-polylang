<?php
/**
 * Keeps the queue of the browser translations clean: the sweep of jobs that nobody holds and the daily cleanup.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Scheduler' ) ) {
	/**
	 * A browser job is translated only by an open tab, so there is no worker to wake. What still needs a clock:
	 *
	 * - The WP-Cron event `atfpp_queue_fallback`, every minute and only while a job is open: it closes a job that stayed in
	 *   `cancelling` and (through ATFPP_Browser_Resume) gives back a job whose tab is gone.
	 * - The WP-Cron event `atfpp_queue_prune`, every day: it deletes the old jobs and runs.
	 */
	final class ATFPP_Scheduler {

		/**
		 * The WP-Cron fallback event and its schedule.
		 */
		const HOOK_FALLBACK     = 'atfpp_queue_fallback';
		const SCHEDULE_FALLBACK = 'atfpp_fallback_every_minute';

		/**
		 * The daily cleanup of old jobs and runs.
		 */
		const HOOK_PRUNE = 'atfpp_queue_prune';

		/**
		 * Register the hooks.
		 *
		 * @return void
		 */
		public static function boot() {
			add_action( self::HOOK_FALLBACK, array( __CLASS__, 'handle_fallback' ) );
			add_action( self::HOOK_PRUNE, array( __CLASS__, 'prune' ) );
			add_action( 'init', array( __CLASS__, 'maybe_schedule_fallback' ), 21 );
			add_action( 'init', array( __CLASS__, 'maybe_schedule_prune' ), 23 );
			// phpcs:ignore WordPress.WP.CronInterval -- The schedule is one minute: a job whose tab is gone must go back to waiting soon.
			add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		}

		/**
		 * The one-minute schedule of the WP-Cron fallback.
		 *
		 * @param array $schedules The schedules.
		 * @return array
		 */
		public static function cron_schedules( $schedules ) {
			$schedules = is_array( $schedules ) ? $schedules : array();

			if ( ! isset( $schedules[ self::SCHEDULE_FALLBACK ] ) ) {
				$schedules[ self::SCHEDULE_FALLBACK ] = array(
					// phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- A job whose tab is gone must go back to waiting within a minute.
					'interval' => MINUTE_IN_SECONDS,
					'display'  => __( 'Every minute (AutoPoly queue fallback)', 'automatic-translations-for-polylang' ),
				);
			}

			return $schedules;
		}

		/**
		 * Keep the fallback event only while a job is open, so an idle site has no every-minute event.
		 *
		 * @return void
		 */
		public static function maybe_schedule_fallback() {
			if ( ! self::is_background_request() ) {
				return;
			}

			if ( ! ATFPP_Queue_Table::has_open_jobs() ) {
				if ( false !== wp_next_scheduled( self::HOOK_FALLBACK ) ) {
					wp_clear_scheduled_hook( self::HOOK_FALLBACK );
				}

				return;
			}

			if ( false === wp_next_scheduled( self::HOOK_FALLBACK ) ) {
				wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE_FALLBACK, self::HOOK_FALLBACK );
			}
		}

		/**
		 * Keep one daily cleanup planned. Safe to call many times.
		 *
		 * @return void
		 */
		public static function maybe_schedule_prune() {
			if ( ! self::is_background_request() ) {
				return;
			}

			if ( false === wp_next_scheduled( self::HOOK_PRUNE ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK_PRUNE );
			}
		}

		/**
		 * The daily cleanup: finished jobs are slimmed after 30 days and deleted after 180, closed runs without jobs
		 * after 180 days.
		 *
		 * @return void
		 */
		public static function prune() {
			ATFPP_Queue_Table::prune();
			ATFPP_Queue_Runs::prune();
		}

		/**
		 * Remove the events of the queue (plugin deactivation). Open jobs stay in their table and go on when the plugin is
		 * active again.
		 *
		 * @return void
		 */
		public static function unschedule_all() {
			foreach ( array( self::HOOK_FALLBACK, self::HOOK_PRUNE ) as $hook ) {
				wp_unschedule_hook( $hook );
			}
		}

		/**
		 * The fallback event: close a job that stayed in `cancelling`, and stop the event when no job is open any more.
		 *
		 * @return void
		 */
		public static function handle_fallback() {
			ATFPP_Queue_Table::recover_stale();

			if ( ! ATFPP_Queue_Table::has_open_jobs() ) {
				self::maybe_schedule_fallback();
			}
		}

		/**
		 * Whether this request is one in which the queue is looked after (not a page of the front end).
		 *
		 * @return bool
		 */
		private static function is_background_request() {
			return is_admin() || wp_doing_cron() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI );
		}
	}
}
