<?php // phpcs:disable WordPress.Files.FileName -- File name kept; it is loaded by this name.
/**
 * Translation statistics facade for AutoPoly.
 *
 * Delegates all storage and migration to the shared CPT_Translation_Stats class. The class and the option it writes
 * (`cpt_translation_stats`) are the same as in AutoPoly Pro, so a site that upgrades to Pro continues with the same data.
 *
 * @package ATFP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-cpt-translation-stats.php';

if ( ! class_exists( 'Atfp_Dashboard' ) ) {
	/**
	 * AutoPoly translation statistics facade.
	 */
	class Atfp_Dashboard {

		/**
		 * Post meta key that marks a page translated by AutoPoly (the unique count and the translated-by-AutoPoly check).
		 * The key is the same in AutoPoly Pro.
		 */
		const OBJECT_META = '_atfpp_translated_by_autopoly';

		/**
		 * Singleton instance.
		 *
		 * @var self|null
		 */
		private static $init;

		/**
		 * Return the singleton instance.
		 *
		 * @return self
		 */
		public static function instance() {
			if ( ! isset( self::$init ) ) {
				self::$init = new self();
			}

			return self::$init;
		}

		/**
		 * Constructor.
		 */
		public function __construct() {
			add_action( 'admin_init', array( __CLASS__, 'run_migration' ), 20 );

			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				add_action( 'init', array( __CLASS__, 'run_migration' ), 20 );
			}
		}

		/**
		 * Hook callback of the move of the old statistics (an action callback returns nothing).
		 *
		 * @return void
		 */
		public static function run_migration() {
			self::maybe_migrate();
		}

		/**
		 * Move the old statistics (`cpt_dashboard_data`) into `cpt_translation_stats`, when that is not done yet.
		 *
		 * The shared class keeps the progress of the move, so a move that was stopped goes on where it stopped, also when AutoPoly
		 * Pro is installed later.
		 *
		 * @return bool
		 */
		public static function maybe_migrate() {
			// The string counts of a site that comes from a version before 1.4.0 are changed to word counts first, as before.
			$previous_version = get_option( 'atfp-v', false );
			$string_migration = get_option( 'atfp_translation_string_migration', false );

			if ( $previous_version && version_compare( (string) $previous_version, '1.4.0', '<' ) && ! $string_migration && class_exists( 'ATFP_Helper' ) ) {
				ATFP_Helper::translation_data_migration();
			}

			return CPT_Translation_Stats::maybe_migrate( 'atfp', defined( 'ATFP_V' ) ? (string) ATFP_V : '' );
		}

		/**
		 * Return the summary stats array for AutoPoly.
		 *
		 * @return array
		 */
		public static function get_summary() {
			self::maybe_migrate();

			return CPT_Translation_Stats::get_summary( 'atfp' );
		}

		/**
		 * Record a structured AutoPoly translation event into cpt_translation_stats.
		 *
		 * @param array $event Event payload accepted by CPT_Translation_Stats::record().
		 * @return bool
		 */
		public static function record_event( array $event ) {
			if ( ! isset( $event['plugin_version'] ) ) {
				$event['plugin_version'] = defined( 'ATFP_V' ) ? (string) ATFP_V : '';
			}

			return CPT_Translation_Stats::record( 'atfp', $event );
		}

		/**
		 * Record a standalone AutoPoly error or quality warning into cpt_translation_stats.
		 *
		 * @param array $error Error payload accepted by CPT_Translation_Stats::record_error().
		 * @return bool
		 */
		public static function record_error( array $error ) {
			if ( ! isset( $error['plugin_version'] ) ) {
				$error['plugin_version'] = defined( 'ATFP_V' ) ? (string) ATFP_V : '';
			}

			return CPT_Translation_Stats::record_error( 'atfp', $error );
		}

		/**
		 * Record a background queue job outcome (failed, cancelled, skipped, retried) from a job row.
		 *
		 * @param array  $job        Queue job row (from ATFPP_Queue_Table).
		 * @param string $result     Outcome: failed|cancelled|retried|skipped.
		 * @param string $error_code Optional canonical or raw WP_Error code.
		 * @param string $location   Optional Class::method location.
		 * @param string $message    Optional error message.
		 * @return bool
		 */
		public static function record_job_event( array $job, $result, $error_code = '', $location = '', $message = '' ) {
			$source_id   = isset( $job['source_id'] ) ? absint( $job['source_id'] ) : 0;
			$provider    = isset( $job['provider'] ) ? (string) $job['provider'] : '';
			$editor      = 'unknown';
			$object_type = 'unknown';

			if ( $source_id > 0 ) {
				$post_type = get_post_type( $source_id );

				if ( is_string( $post_type ) && '' !== $post_type ) {
					$object_type = $post_type;
				}

				if ( class_exists( 'ATFPP_Editor_Detector' ) ) {
					$editor = ATFPP_Editor_Detector::detect( $source_id );
				}
			}

			$canonical_code = '';

			if ( '' !== $error_code || ( '' !== $message && in_array( $result, array( 'failed', 'retried', 'skipped' ), true ) ) ) {
				$canonical_code = CPT_Translation_Stats::classify_error_code( $error_code, $message, 'browser' );
			} elseif ( 'cancelled' === $result ) {
				$canonical_code = 'queue_cancelled';
			}

			return self::record_event(
				array(
					'provider'        => $provider,
					'model'           => isset( $job['model'] ) ? (string) $job['model'] : '',
					'mode'            => 'bulk',
					'editor'          => $editor,
					'object_type'     => $object_type,
					'object_kind'     => 'post',
					'source_language' => isset( $job['source_lang'] ) ? (string) $job['source_lang'] : '',
					'target_language' => isset( $job['target_lang'] ) ? (string) $job['target_lang'] : '',
					'result'          => $result,
					'error_code'      => $canonical_code,
					'error_location'  => $location,
					'error_message'   => $message,
				)
			);
		}
	}

	CPT_Translation_Stats::set_object_meta( 'atfp', Atfp_Dashboard::OBJECT_META );
}
