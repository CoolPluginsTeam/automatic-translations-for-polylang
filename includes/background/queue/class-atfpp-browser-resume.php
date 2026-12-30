<?php
/**
 * Resume of the jobs that wait for an open browser tab: the beacon that gives a job back when a page is left, and the sweep of jobs that
 * nobody holds any more.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Browser_Resume' ) ) {
	/**
	 * A browser job is translated only by an open tab. When the tab is closed the job stays in the table: its lease ends, but its state
	 * would still say `browser_run`. This class cleans that up.
	 *
	 * - Beacon: a page that is being left gives its job back with `release-many` (a beacon can not set a header).
	 * - Sweep: a `browser_run` job whose lease ran out goes back to `browser_wait`; a waiting job whose page is gone is skipped.
	 *   It runs at most once a minute (the route `status` and the fallback event of the queue call it).
	 */
	final class ATFPP_Browser_Resume {

		/**
		 * The REST namespace (the same as the queue routes).
		 */
		const REST_NAMESPACE = 'atfp-translate/v1';

		/**
		 * Name of the transient that keeps the sweep to one run a minute, and its length in seconds.
		 */
		const SWEEP_LOCK     = 'atfpp_browser_sweep_lock';
		const SWEEP_INTERVAL = 60;

		/**
		 * Most claims that one call of `release-many` reads, and most jobs one sweep looks at.
		 */
		const MAX_CLAIMS = 20;
		const MAX_JOBS   = 500;

		/**
		 * Hook the route and the sweep.
		 *
		 * @return void
		 */
		public static function boot() {
			add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
			add_action( ATFPP_Scheduler::HOOK_FALLBACK, array( __CLASS__, 'sweep_now' ) );
		}

		/**
		 * Register the route (namespace `atfp-translate/v1`).
		 *
		 * @return void
		 */
		public static function register_routes() {
			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/browser/release-many',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'release_many' ),
					'permission_callback' => array( __CLASS__, 'can_release' ),
					'args'                => array(
						'claims' => array(
							'type'     => 'array',
							'required' => false,
						),
					),
				)
			);
		}

		/**
		 * Permission of `release-many`. A page that is being left can send only a beacon, and a beacon can not set a header, so the
		 * nonce of the `wp_rest` action comes from the body (`_wpnonce`) as well as from the header `X-WP-Nonce`.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return true|WP_Error
		 */
		public static function can_release( $request ) {
			$nonce = (string) $request->get_param( '_wpnonce' );

			if ( '' === $nonce ) {
				$nonce = (string) $request->get_header( 'X-WP-Nonce' );
			}

			if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
				return new WP_Error( 'rest_forbidden', __( 'Invalid nonce.', 'automatic-translations-for-polylang' ), array( 'status' => 403 ) );
			}

			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', __( 'You are not authorized to perform this action.', 'automatic-translations-for-polylang' ), array( 'status' => 401 ) );
			}

			if ( ! current_user_can( 'edit_posts' ) ) {
				return new WP_Error( 'rest_forbidden', __( 'You are not authorized to perform this action.', 'automatic-translations-for-polylang' ), array( 'status' => 403 ) );
			}

			return true;
		}

		/**
		 * `POST queue/browser/release-many`: give back the jobs that a page held when it was left. Each claim (`job_id`, `claim_token`)
		 * is checked like `queue/browser/release`: the job must be the caller's (or the caller manages the site) and the token must be
		 * the one of the claim, so a late beacon can not free a job that another tab took. Claims that do not fit are skipped.
		 *
		 * @param WP_REST_Request $request The request; `claims` is a list of `job_id` and `claim_token` (the first MAX_CLAIMS are read).
		 * @return WP_REST_Response `released`: the ids of the jobs that are `browser_wait` again.
		 */
		public static function release_many( $request ) {
			$claims   = $request->get_param( 'claims' );
			$released = array();
			$runs     = array();

			if ( is_array( $claims ) ) {
				foreach ( array_slice( array_values( $claims ), 0, self::MAX_CLAIMS ) as $claim ) {
					if ( ! is_array( $claim ) || ! isset( $claim['job_id'], $claim['claim_token'] ) || ! is_scalar( $claim['job_id'] ) || ! is_string( $claim['claim_token'] ) ) {
						continue;
					}

					$job_id = absint( $claim['job_id'] );
					$token  = $claim['claim_token'];
					$row    = $job_id > 0 ? ATFPP_Queue_Table::get( $job_id ) : null;

					if ( ! is_array( $row ) || ATFPP_Queue_Table::RUNNER_BROWSER !== $row['runner'] || '' === $token || '' === (string) $row['claim_token'] || ! hash_equals( (string) $row['claim_token'], $token ) ) {
						continue;
					}

					if ( get_current_user_id() !== (int) $row['created_by'] && ! current_user_can( 'manage_options' ) ) {
						continue;
					}

					if ( ATFPP_Queue_Table::release_browser( $job_id, $token ) ) {
						$released[]                   = $job_id;
						$runs[ (int) $row['run_id'] ] = true;
					}
				}
			}

			self::recount( array_keys( $runs ) );

			return rest_ensure_response( array( 'released' => $released ) );
		}

		/**
		 * The fallback event of the queue: run the sweep now (it comes about once a minute on its own).
		 *
		 * @return void
		 */
		public static function sweep_now() {
			self::sweep( false );
		}

		/**
		 * Clean up the browser jobs that nobody holds: a `browser_run` job whose lease ran out goes back to `browser_wait` (the modal
		 * shows "Waiting for browser tab" instead of "Translating"), and a waiting job whose page is gone is skipped. The counters of
		 * the runs that lost a job are recounted.
		 *
		 * @param bool $throttled Whether to run at most once a minute (the default).
		 * @return int Number of jobs changed.
		 */
		public static function sweep( $throttled = true ) {
			if ( $throttled && false !== get_transient( self::SWEEP_LOCK ) ) {
				return 0;
			}

			set_transient( self::SWEEP_LOCK, 1, self::SWEEP_INTERVAL );

			return ATFPP_Queue_Table::release_expired_browser() + self::skip_gone_sources();
		}

		/**
		 * Skip the waiting jobs whose page does not exist any more (deleted, or a page in the Trash). A tab would only claim such a job
		 * and close it, so this just shows it sooner.
		 *
		 * @return int Number of jobs skipped.
		 */
		private static function skip_gone_sources() {
			$waiting  = array();
			$post_ids = array();

			foreach ( ATFPP_Queue_Table::open_browser_jobs( self::MAX_JOBS ) as $row ) {
				if ( ATFPP_Queue_Table::STATE_BROWSER_WAIT !== $row['state'] ) {
					continue;
				}

				$waiting[]  = $row;
				$post_ids[] = (int) $row['source_id'];
			}

			// One query for all pages, so the loop below reads from the cache.
			if ( ! empty( $post_ids ) ) {
				_prime_post_caches( array_unique( $post_ids ), false, false );
			}

			$skipped = 0;
			$runs    = array();

			foreach ( $waiting as $row ) {
				$post = get_post( (int) $row['source_id'] );
				$gone = ! $post instanceof WP_Post || 'trash' === $post->post_status;

				if ( $gone && ATFPP_Queue_Table::close_waiting_browser( (int) $row['job_id'], ATFPP_Queue_Table::STATE_SKIPPED, __( 'The page was deleted or moved to the trash.', 'automatic-translations-for-polylang' ) ) ) {
					++$skipped;
					$runs[ (int) $row['run_id'] ] = true;
				}
			}

			self::recount( array_keys( $runs ) );

			return $skipped;
		}

		/**
		 * Recount the counters of runs that lost an open job.
		 *
		 * @param int[] $run_ids The runs (0 means a job without a run and is left out).
		 * @return void
		 */
		private static function recount( array $run_ids ) {
			foreach ( $run_ids as $run_id ) {
				if ( (int) $run_id > 0 ) {
					ATFPP_Queue_Runs::refresh_counters( (int) $run_id );
				}
			}
		}
	}
}
