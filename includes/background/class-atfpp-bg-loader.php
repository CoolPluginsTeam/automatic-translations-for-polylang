<?php
/**
 * Loader for the background translation engine.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_BG_Loader' ) ) {
	/**
	 * Loads the background translation components and hooks their upgrade routines.
	 */
	final class ATFPP_BG_Loader {

		/**
		 * Load the schema class and make sure the tables are up to date on every request,
		 * so a plugin update creates the tables without re-activation.
		 *
		 * @return void
		 */
		public static function boot() {
			require_once __DIR__ . '/class-atfpp-bg-schema.php';

			add_action( 'init', array( 'ATFPP_BG_Schema', 'maybe_upgrade' ), 5 );
		}
	}
}
