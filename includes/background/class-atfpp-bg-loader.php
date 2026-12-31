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
		 * Load the components and make sure the tables are up to date on every request,
		 * so a plugin update creates the tables without re-activation.
		 *
		 * @return void
		 */
		public static function boot() {
			require_once ATFP_DIR_PATH . 'includes/background/class-atfpp-bg-schema.php';

			// The engine: the text units of an HTML string, then the editor of a post and the segmenter of each editor.
			require_once ATFP_DIR_PATH . 'includes/background/engine/class-atfpp-html-units.php';
			require_once ATFP_DIR_PATH . 'includes/background/engine/class-atfpp-editor-detector.php';
			require_once ATFP_DIR_PATH . 'includes/background/engine/segmenters/class-atfpp-segmenter-gutenberg.php';
			require_once ATFP_DIR_PATH . 'includes/background/engine/segmenters/class-atfpp-segmenter-classic.php';
			require_once ATFP_DIR_PATH . 'includes/background/engine/segmenters/class-atfpp-segmenter-elementor.php';
			require_once ATFP_DIR_PATH . 'includes/background/engine/class-atfpp-meta-rules.php';
			require_once ATFP_DIR_PATH . 'includes/background/engine/segmenters/class-atfpp-segmenter-fields.php';
			require_once ATFP_DIR_PATH . 'includes/background/engine/class-atfpp-page-source.php';

			// The writer helpers: the flags of a translation that is being written, and the place of a translation in the page tree.
			require_once ATFP_DIR_PATH . 'includes/background/writer/class-atfpp-translation-context.php';
			require_once ATFP_DIR_PATH . 'includes/background/writer/class-atfpp-translation-tree.php';
			require_once ATFP_DIR_PATH . 'includes/background/writer/class-atfpp-ledger.php';
			require_once ATFP_DIR_PATH . 'includes/background/writer/class-atfpp-translation-writer.php';
			require_once ATFP_DIR_PATH . 'includes/background/queue/class-atfpp-dispatcher.php';
			require_once ATFP_DIR_PATH . 'includes/background/engine/class-atfpp-segment-engine.php';

			// The queue: the jobs and the runs of the translations that a tab of the browser makes.
			require_once ATFP_DIR_PATH . 'includes/background/queue/class-atfpp-queue-table.php';
			require_once ATFP_DIR_PATH . 'includes/background/queue/class-atfpp-queue-runs.php';
			require_once ATFP_DIR_PATH . 'includes/background/queue/class-atfpp-scheduler.php';
			require_once ATFP_DIR_PATH . 'includes/background/queue/class-atfpp-browser-resume.php';
			require_once ATFP_DIR_PATH . 'includes/background/queue/class-atfpp-browser-jobs.php';
			require_once ATFP_DIR_PATH . 'includes/background/queue/class-atfpp-queue-rest.php';

			// The translation popup of the editor: its session, its rows, its result and what the save of the page writes.
			require_once ATFP_DIR_PATH . 'includes/background/edit/class-atfpp-edit-session.php';
			require_once ATFP_DIR_PATH . 'includes/background/edit/class-atfpp-edit-batch.php';
			require_once ATFP_DIR_PATH . 'includes/background/edit/class-atfpp-edit-result.php';
			require_once ATFP_DIR_PATH . 'includes/background/edit/class-atfpp-edit-tracking.php';
			require_once ATFP_DIR_PATH . 'includes/background/edit/class-atfpp-edit-rest.php';
			require_once ATFP_DIR_PATH . 'includes/background/class-atfpp-app-assets.php';

			add_action( 'init', array( 'ATFPP_BG_Schema', 'maybe_upgrade' ), 5 );

			ATFPP_Scheduler::boot();
			ATFPP_Browser_Resume::boot();
			ATFPP_Browser_Jobs::boot();
			ATFPP_Queue_REST::boot();
			ATFPP_Edit_REST::boot();
			ATFPP_Edit_Tracking::boot();

			// A deleted page takes its rows of the ledger and the pairs table with it.
			add_action( 'deleted_post', array( 'ATFPP_Ledger', 'on_deleted_post' ), 10, 1 );

			// The two meta keys of a queue job belong to one target: Polylang must not copy them to other pages, nor delete them from
			// the target. The clone code (priority 99) sets the list of keys to all keys of both pages, so this runs after it.
			add_filter( 'pll_copy_post_metas', array( 'ATFPP_Translation_Writer', 'exclude_own_meta' ), 100 );
		}
	}
}
