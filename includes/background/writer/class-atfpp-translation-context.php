<?php
/**
 * Scoped "translation in progress" flags.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Translation_Context' ) ) {
	/**
	 * Tells the rest of the plugin that a translation is being written.
	 *
	 * The plugin's code reads these flags instead of a global constant, so it can
	 * ask by name and the check is easy to test. A flag can be entered several
	 * times (nested) and stays on until leave() was called as often as enter().
	 * Code that never calls leave() keeps its flag on for the rest of the PHP
	 * request.
	 */
	final class ATFPP_Translation_Context {

		/**
		 * Flag: a bulk translation is being written.
		 *
		 * @var string
		 */
		const BULK = 'bulk';

		/**
		 * Flag: the translation writer is writing a target.
		 *
		 * @var string
		 */
		const WRITING = 'writing';

		/**
		 * Flag: the content that is being written is the structure of the source with translated text, so the whole-content
		 * filter of the clone code is skipped. The writer applies the WordPress rule itself (wp_kses_post() for a user
		 * without the capability unfiltered_html).
		 *
		 * @var string
		 */
		const TRUSTED_CONTENT = 'trusted_content';

		/**
		 * How many times each flag was entered and not left.
		 *
		 * @var array<string, int>
		 */
		private static $flags = array();

		/**
		 * Switch a flag on. A flag that is already on stays on and needs one more leave().
		 *
		 * @param string $flag Flag name, for example ATFPP_Translation_Context::BULK.
		 * @return void
		 */
		public static function enter( $flag ) {
			$flag = (string) $flag;

			self::$flags[ $flag ] = isset( self::$flags[ $flag ] ) ? self::$flags[ $flag ] + 1 : 1;
		}

		/**
		 * Leave a flag once. The flag goes off when it was left as often as it was entered. Leaving a flag that is not
		 * on does nothing.
		 *
		 * @param string $flag Flag name.
		 * @return void
		 */
		public static function leave( $flag ) {
			$flag = (string) $flag;

			if ( ! isset( self::$flags[ $flag ] ) ) {
				return;
			}

			if ( self::$flags[ $flag ] > 1 ) {
				--self::$flags[ $flag ];
				return;
			}

			unset( self::$flags[ $flag ] );
		}

		/**
		 * Whether a flag is on.
		 *
		 * @param string $flag Flag name.
		 * @return bool
		 */
		public static function is( $flag ) {
			return isset( self::$flags[ (string) $flag ] );
		}
	}
}
