<?php
/**
 * The Translation Queue tab of the AutoPoly dashboard.
 *
 * @package ATFP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFP_Queue_Screen' ) ) {
	/**
	 * The tab is a part of the AutoPoly dashboard (capability `manage_options`). It holds a skeleton of the table and a small script that
	 * fills it from the REST routes `queue/list`, `queue/cancel`, `queue/cancel-all` and `queue/clear-finished`, so the rules of who may
	 * see or change a job stay in those routes. Restarting a translation is a feature of AutoPoly Pro: its buttons are links to Pro.
	 */
	final class ATFP_Queue_Screen {

		/**
		 * The slug of the AutoPoly page and the name of the tab.
		 */
		const PAGE = 'polylang-atfp-dashboard';
		const TAB  = 'queue';

		/**
		 * Handle of the script and of the style.
		 */
		const HANDLE = 'atfp-queue';

		/**
		 * The numbers of rows a page that the user can choose, and the first one.
		 */
		const PER_PAGE_CHOICES = array( 10, 20, 50, 100 );

		/**
		 * Hook the script.
		 *
		 * @return void
		 */
		public static function boot() {
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		}

		/**
		 * Load the script and the style on the queue tab.
		 *
		 * @return void
		 */
		public static function enqueue() {
			if ( ! self::is_queue_tab() || ! current_user_can( 'manage_options' ) ) {
				return;
			}

			wp_enqueue_style( self::HANDLE, ATFP_URL . 'admin/atfp-dashboard/css/atfp-queue.min.css', array(), ATFP_V );
			wp_enqueue_script( self::HANDLE, ATFP_URL . 'admin/atfp-dashboard/js/atfp-queue.min.js', array(), ATFP_V, true );
			wp_add_inline_script( self::HANDLE, 'window.atfpQueue = ' . wp_json_encode( self::script_data() ) . ';', 'before' );
		}

		/**
		 * Whether the queue tab of the AutoPoly page is open.
		 *
		 * @return bool
		 */
		private static function is_queue_tab() {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only compared with the slug of the page and the name of the tab; nothing is changed.
			return is_admin()
				&& isset( $_GET['page'], $_GET['tab'] )
				&& self::PAGE === sanitize_key( wp_unslash( $_GET['page'] ) )
				&& self::TAB === sanitize_key( wp_unslash( $_GET['tab'] ) );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
		}

		/**
		 * The Polylang languages by slug, with the name and the flag, for the column Language.
		 *
		 * @return array[]
		 */
		private static function languages() {
			$languages = array();

			if ( function_exists( 'PLL' ) && is_object( PLL() ) && isset( PLL()->model ) ) {
				foreach ( PLL()->model->get_languages_list() as $language ) {
					$languages[ $language->slug ] = array(
						'name' => $language->name,
						'flag' => $language->flag_url,
					);
				}
			}

			return $languages;
		}

		/**
		 * What the script needs: the routes, the nonce, the page sizes and every text that it shows.
		 *
		 * @return array
		 */
		private static function script_data() {
			$utm = class_exists( 'ATFP_Helper' ) ? ATFP_Helper::utm_source_text() : 'utm_source=atfp_plugin';

			return array(
				'routeUrl'      => rest_url( ATFPP_Queue_REST::REST_NAMESPACE . '/queue' ),
				'adminUrl'      => admin_url(),
				'nonce'         => wp_create_nonce( 'wp_rest' ),
				'languages'     => self::languages(),
				'proUrl'        => esc_url_raw( 'https://coolplugins.net/product/autopoly-ai-translation-for-polylang/?' . sanitize_text_field( $utm ) . '&utm_medium=inside&utm_campaign=get_pro&utm_content=' ),
				'providers'     => array(
					'google-translate'   => 'Google Translate',
					'yandex-translate'   => 'Yandex Translate',
					'chrome-built-in-ai' => 'Chrome Built-in AI',
					'edge-built-in-ai'   => 'Edge Built-in AI',
				),
				'perPage'       => self::PER_PAGE_CHOICES,
				'refreshMs'     => 10000,
				'refreshHidden' => 30000,
				'i18n'          => array(
					'views'          => array(
						'all'     => __( 'All', 'automatic-translations-for-polylang' ),
						'open'    => __( 'In Progress', 'automatic-translations-for-polylang' ),
						'done'    => __( 'Completed', 'automatic-translations-for-polylang' ),
						'failed'  => __( 'Failed', 'automatic-translations-for-polylang' ),
						'stopped' => __( 'Cancelled or Skipped', 'automatic-translations-for-polylang' ),
					),
					'columns'        => array(
						'job_id'   => __( 'ID', 'automatic-translations-for-polylang' ),
						'title'    => __( 'Content', 'automatic-translations-for-polylang' ),
						'language' => __( 'Target Language', 'automatic-translations-for-polylang' ),
						'provider' => __( 'Translation Provider', 'automatic-translations-for-polylang' ),
						'state'    => __( 'Status', 'automatic-translations-for-polylang' ),
						'progress' => __( 'Progress', 'automatic-translations-for-polylang' ),
						'message'  => __( 'Last message', 'automatic-translations-for-polylang' ),
						'queued'   => __( 'Started', 'automatic-translations-for-polylang' ),
						'actions'  => __( 'Actions', 'automatic-translations-for-polylang' ),
					),
					'sortOptions'    => array(
						'job_id:desc'  => __( 'Newest first', 'automatic-translations-for-polylang' ),
						'job_id:asc'   => __( 'Oldest first', 'automatic-translations-for-polylang' ),
						'title:asc'    => __( 'Post A to Z', 'automatic-translations-for-polylang' ),
						'title:desc'   => __( 'Post Z to A', 'automatic-translations-for-polylang' ),
						'language:asc' => __( 'Language', 'automatic-translations-for-polylang' ),
						'provider:asc' => __( 'Provider', 'automatic-translations-for-polylang' ),
						'state:asc'    => __( 'Status', 'automatic-translations-for-polylang' ),
					),
					'states'         => array(
						'queued'       => __( 'Queued', 'automatic-translations-for-polylang' ),
						'claimed'      => __( 'Translating', 'automatic-translations-for-polylang' ),
						'translating'  => __( 'Translating', 'automatic-translations-for-polylang' ),
						'writing'      => __( 'Translating', 'automatic-translations-for-polylang' ),
						'parked'       => __( 'Queued', 'automatic-translations-for-polylang' ),
						'browser_wait' => __( 'Waiting for browser tab', 'automatic-translations-for-polylang' ),
						'browser_run'  => __( 'Translating', 'automatic-translations-for-polylang' ),
						'cancelling'   => __( 'Cancelling', 'automatic-translations-for-polylang' ),
						'done'         => __( 'Completed', 'automatic-translations-for-polylang' ),
						'done_warn'    => __( 'Completed with warnings', 'automatic-translations-for-polylang' ),
						'failed'       => __( 'Failed', 'automatic-translations-for-polylang' ),
						'cancelled'    => __( 'Cancelled', 'automatic-translations-for-polylang' ),
						'skipped'      => __( 'Skipped', 'automatic-translations-for-polylang' ),
					),
					/* translators: 1: lines translated so far, 2: lines of the page. */
					'lines'          => __( '%1$s of %2$s lines', 'automatic-translations-for-polylang' ),
					'untitled'       => __( 'Untitled', 'automatic-translations-for-polylang' ),
					'justNow'        => __( 'Just now', 'automatic-translations-for-polylang' ),
					'live'           => __( 'Live: updates every 10 seconds', 'automatic-translations-for-polylang' ),
					'emptyTitle'     => __( 'No translations yet', 'automatic-translations-for-polylang' ),
					'emptyHint'      => __( 'Select a page or post in the list and use AI Translate. Every translation you start shows up here.', 'automatic-translations-for-polylang' ),
					'emptyViewTitle' => __( 'Nothing in this view', 'automatic-translations-for-polylang' ),
					'emptyViewHint'  => __( 'No translation has this status right now.', 'automatic-translations-for-polylang' ),
					'showAll'        => __( 'Show all', 'automatic-translations-for-polylang' ),
					'loadFailed'     => __( 'The queue could not be loaded.', 'automatic-translations-for-polylang' ),
					'reload'         => __( 'Try again', 'automatic-translations-for-polylang' ),
					'cancel'         => __( 'Cancel', 'automatic-translations-for-polylang' ),
					'retry'          => __( 'Restart', 'automatic-translations-for-polylang' ),
					'proHint'        => __( 'Restarting a translation is a Pro feature. Get AutoPoly Pro.', 'automatic-translations-for-polylang' ),
					'view'           => __( 'View', 'automatic-translations-for-polylang' ),
					'edit'           => __( 'Edit', 'automatic-translations-for-polylang' ),
					'viewWarning'    => __( 'View warning', 'automatic-translations-for-polylang' ),
					'hideWarning'    => __( 'Hide warning', 'automatic-translations-for-polylang' ),
					'warningIntro'   => __( 'These lines could not be translated and are still in the original language:', 'automatic-translations-for-polylang' ),
					/* translators: %d: number of lines that are not shown. */
					'moreLines'      => __( '+%d more', 'automatic-translations-for-polylang' ),
					/* translators: 1: first row of the page, 2: last row of the page, 3: all rows. */
					'rows'           => __( 'Showing %1$s to %2$s of %3$s', 'automatic-translations-for-polylang' ),
					/* translators: 1: the page, 2: all pages. */
					'pageOf'         => __( 'Page %1$s of %2$s', 'automatic-translations-for-polylang' ),
					/* translators: %d: the number of a translation job. */
					'cancelLabel'    => __( 'Cancel translation #%d', 'automatic-translations-for-polylang' ),
					/* translators: %d: the number of a translation job. */
					'retryLabel'     => __( 'Restart translation #%d', 'automatic-translations-for-polylang' ),
					/* translators: %d: the number of a translation job. */
					'warningLabel'   => __( 'Warnings of translation #%d', 'automatic-translations-for-polylang' ),
					'cancelAsk'      => __( "Cancel All Translations?\n\nAre you sure you want to cancel all pending and ongoing translations? Your completed translations will remain unchanged.", 'automatic-translations-for-polylang' ),
					/* translators: %d: number of translations that were cancelled. */
					'cancelAllDone'  => __( '%d translations were cancelled.', 'automatic-translations-for-polylang' ),
					'cancelNone'     => __( 'There were no running or waiting translations to cancel.', 'automatic-translations-for-polylang' ),
					'clearConfirm'   => __( "Clear Finished Entries?\n\nAre you sure you want to remove all finished entries from the translation queue? The translated pages stay as they are.", 'automatic-translations-for-polylang' ),
					/* translators: %d: number of entries that were removed. */
					'cleared'        => __( '%d finished entries were removed.', 'automatic-translations-for-polylang' ),
					'nothingCleared' => __( 'There are no finished entries to remove.', 'automatic-translations-for-polylang' ),
					'actionFailed'   => __( 'That did not work. Please try again.', 'automatic-translations-for-polylang' ),
				),
			);
		}
	}
}
