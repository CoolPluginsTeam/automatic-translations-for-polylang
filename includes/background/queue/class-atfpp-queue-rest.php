<?php
/**
 * REST routes of the background translation queue: start, status and cancel.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Queue_REST' ) ) {
	/**
	 * The routes under `atfp-translate/v1/queue/`. Every route needs the `wp_rest` nonce in the `X-WP-Nonce` header, a logged-in
	 * user and the capability `edit_posts`. A user works only on the jobs and runs that they started, a user with `manage_options`
	 * on all. The answers never hold `claim_token`, `payload` or `partial`. The routes of the tab that translates are in
	 * ATFPP_Browser_Jobs and ATFPP_Browser_Resume.
	 */
	final class ATFPP_Queue_REST {

		/**
		 * The REST namespace of the plugin.
		 */
		const REST_NAMESPACE = 'atfp-translate/v1';

		/**
		 * Limits of one call to `queue/start`: the free plugin translates one page at a time, into any of the languages of the site.
		 */
		const MAX_POSTS = 1;
		const MAX_PAIRS = 100;

		/**
		 * Most job ids of one call.
		 */
		const MAX_IDS = 200;

		/**
		 * Most rows that `queue/list` gives in one answer.
		 */
		const MAX_PER_PAGE = 100;

		/**
		 * The providers that translate in an open browser tab.
		 */
		const BROWSER_PROVIDERS = array( 'google-translate', 'chrome-built-in-ai', 'edge-built-in-ai', 'yandex-translate' );

		/**
		 * Register the hooks. Called when the background layer is loaded, before Polylang reads `pll_context`.
		 *
		 * @return void
		 */
		public static function boot() {
			add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
			add_filter( 'pll_context', array( __CLASS__, 'polylang_context' ) );
		}

		/**
		 * The routes `queue/browser/*` write the page that a tab translated. Writing needs the Polylang admin context that a REST
		 * request does not get. For these routes Polylang is told to load it.
		 *
		 * @param string $context The Polylang class that was chosen for this request.
		 * @return string
		 */
		public static function polylang_context( $context ) {
			if ( 'PLL_Admin' === $context || ! class_exists( 'PLL_Admin' ) || ! isset( $_SERVER['REQUEST_URI'] ) ) {
				return $context;
			}

			$uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only compared with a fixed route; the route checks its own nonce.
			$route = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : '';
			$path  = '/' . self::REST_NAMESPACE . '/queue/browser/';

			if ( false !== strpos( $uri, $path ) || false !== strpos( $route, $path ) ) {
				return 'PLL_Admin';
			}

			return $context;
		}

		/**
		 * Register the routes.
		 *
		 * @return void
		 */
		public static function register_routes() {
			$ids_arg = array(
				'type'              => 'array',
				'items'             => array( 'type' => 'integer' ),
				'required'          => false,
				'sanitize_callback' => array( __CLASS__, 'sanitize_ids' ),
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/start',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'start' ),
					'permission_callback' => array( __CLASS__, 'can_use' ),
					'args'                => array(
						'post_ids'  => $ids_arg,
						'languages' => array(
							'type'              => 'array',
							'items'             => array( 'type' => 'string' ),
							'required'          => true,
							'sanitize_callback' => array( __CLASS__, 'sanitize_slugs' ),
						),
						'provider'  => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'run_id'    => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/status',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'status' ),
					'permission_callback' => array( __CLASS__, 'can_use' ),
					'args'                => array(
						'run_id'  => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'job_ids' => array(
							'type'              => array( 'array', 'string' ),
							'required'          => false,
							'sanitize_callback' => array( __CLASS__, 'sanitize_ids' ),
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/cancel',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'cancel' ),
					'permission_callback' => array( __CLASS__, 'can_use' ),
					'args'                => array(
						'run_id'  => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'job_ids' => array(
							'type'              => array( 'array', 'string' ),
							'required'          => false,
							'sanitize_callback' => array( __CLASS__, 'sanitize_ids' ),
						),
					),
				)
			);

			// The "Cancel All" button of the queue tab: every open job the user may see, in one call.
			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/cancel-all',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'cancel_all' ),
					'permission_callback' => array( __CLASS__, 'can_use' ),
				)
			);

			// The list of the Translation Queue tab.
			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/list',
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'list_jobs' ),
					'permission_callback' => array( __CLASS__, 'can_use' ),
					'args'                => array(
						'page'     => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 1,
							'sanitize_callback' => 'absint',
						),
						'per_page' => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 20,
							'sanitize_callback' => 'absint',
						),
						'state'    => array(
							'type'              => 'string',
							'required'          => false,
							'default'           => '',
							'sanitize_callback' => array( __CLASS__, 'sanitize_states' ),
						),
						'run_id'   => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'orderby'  => array(
							'type'              => 'string',
							'required'          => false,
							'default'           => 'job_id',
							'sanitize_callback' => array( __CLASS__, 'sanitize_orderby' ),
						),
						'order'    => array(
							'type'              => 'string',
							'required'          => false,
							'default'           => 'desc',
							'sanitize_callback' => array( __CLASS__, 'sanitize_order' ),
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/clear-finished',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'clear_finished' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				)
			);
		}

		/**
		 * Sanitize the sort key of the list.
		 *
		 * @param mixed $value The value of the request.
		 * @return string A key of ATFPP_Queue_Table::SORT_COLUMNS.
		 */
		public static function sanitize_orderby( $value ) {
			return is_string( $value ) && isset( ATFPP_Queue_Table::SORT_COLUMNS[ $value ] ) ? $value : 'job_id';
		}

		/**
		 * Sanitize the sort direction of the list.
		 *
		 * @param mixed $value The value of the request.
		 * @return string `asc` or `desc`.
		 */
		public static function sanitize_order( $value ) {
			return is_string( $value ) && 'asc' === strtolower( $value ) ? 'asc' : 'desc';
		}

		/**
		 * Sanitize the state filter of the list: `open`, `finished`, or states joined with commas.
		 *
		 * @param mixed $value The value of the request.
		 * @return string
		 */
		public static function sanitize_states( $value ) {
			return is_string( $value ) ? (string) preg_replace( '/[^a-z_,]/', '', strtolower( $value ) ) : '';
		}

		/**
		 * Sanitize a list of ids (an array, or a string such as "3,5,8").
		 *
		 * @param mixed $value The value of the request.
		 * @return int[]
		 */
		public static function sanitize_ids( $value ) {
			if ( is_string( $value ) ) {
				$value = explode( ',', $value );
			}

			return is_array( $value ) ? array_values( array_unique( array_filter( array_map( 'absint', $value ) ) ) ) : array();
		}

		/**
		 * Sanitize a list of language slugs.
		 *
		 * @param mixed $value The value of the request.
		 * @return string[]
		 */
		public static function sanitize_slugs( $value ) {
			if ( is_string( $value ) ) {
				$value = explode( ',', $value );
			}

			return is_array( $value ) ? array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $value ) ) ) ) ) : array();
		}

		/**
		 * Permission of the routes that every writer of posts may use.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return true|WP_Error
		 */
		public static function can_use( $request ) {
			return self::check( $request, 'edit_posts' );
		}

		/**
		 * Permission of the routes of the site administrator.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return true|WP_Error
		 */
		public static function can_manage( $request ) {
			return self::check( $request, 'manage_options' );
		}

		/**
		 * The nonce, the login and the capability.
		 *
		 * @param WP_REST_Request $request    The request.
		 * @param string          $capability The capability the route needs.
		 * @return true|WP_Error
		 */
		private static function check( $request, $capability ) {
			if ( ! wp_verify_nonce( (string) $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) ) {
				return new WP_Error( 'rest_forbidden', __( 'Invalid nonce.', 'automatic-translations-for-polylang' ), array( 'status' => 403 ) );
			}

			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'rest_forbidden', __( 'You are not authorized to perform this action.', 'automatic-translations-for-polylang' ), array( 'status' => 401 ) );
			}

			if ( ! current_user_can( $capability ) ) {
				return new WP_Error( 'rest_forbidden', __( 'You are not authorized to perform this action.', 'automatic-translations-for-polylang' ), array( 'status' => 403 ) );
			}

			return true;
		}

		/**
		 * `POST queue/start`: make the jobs of the pairs page x language.
		 *
		 * Answer: `run_id`, `counts`, `jobs` (the new ones, the open ones of the same pair and the skipped ones),
		 * `already_translated` (pairs that are not queued), `unsupported_editor` (post ids of an editor that free can not read), `forbidden` (post ids the user may not translate) and `invalid`.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function start( $request ) {
			if ( ! function_exists( 'pll_languages_list' ) ) {
				return new WP_Error( 'atfpp_polylang_missing', __( 'Polylang is not available.', 'automatic-translations-for-polylang' ), array( 'status' => 500 ) );
			}

			$provider = self::provider( (string) $request->get_param( 'provider' ) );

			if ( is_wp_error( $provider ) ) {
				return $provider;
			}

			$post_ids  = self::sanitize_ids( $request->get_param( 'post_ids' ) );
			$languages = self::sanitize_slugs( $request->get_param( 'languages' ) );
			$known     = pll_languages_list();

			if ( empty( $post_ids ) || empty( $languages ) ) {
				return new WP_Error( 'atfpp_nothing_selected', __( 'Select a page and at least one language.', 'automatic-translations-for-polylang' ), array( 'status' => 400 ) );
			}

			if ( array_diff( $languages, $known ) ) {
				return new WP_Error( 'atfpp_language_invalid', __( 'One of the languages is not a language of this site.', 'automatic-translations-for-polylang' ), array( 'status' => 400 ) );
			}

			if ( count( $post_ids ) > self::MAX_POSTS || count( $post_ids ) * count( $languages ) > self::MAX_PAIRS ) {
				return new WP_Error( 'atfpp_too_many', __( 'Translate one page at a time. Translating several pages at once is available in AutoPoly Pro.', 'automatic-translations-for-polylang' ), array( 'status' => 400 ) );
			}

			$run_id = absint( $request->get_param( 'run_id' ) );

			if ( $run_id > 0 ) {
				$run = ATFPP_Queue_Runs::get( $run_id );

				if ( null === $run || ! self::can_see( (int) $run['created_by'] ) ) {
					return new WP_Error( 'atfpp_run_not_found', __( 'This translation run does not exist.', 'automatic-translations-for-polylang' ), array( 'status' => 404 ) );
				}
			}

			$plan = self::plan( $post_ids, $languages, $provider );

			if ( empty( $plan['rows'] ) && empty( $plan['already_translated'] ) && empty( $plan['unsupported_editor'] ) ) {
				if ( ! empty( $plan['forbidden'] ) && empty( $plan['invalid'] ) ) {
					return new WP_Error( 'rest_forbidden', __( 'You are not allowed to translate these pages.', 'automatic-translations-for-polylang' ), array( 'status' => 403 ) );
				}

				return new WP_Error( 'atfpp_nothing_to_translate', __( 'There is nothing to translate in this selection.', 'automatic-translations-for-polylang' ), array( 'status' => 400 ) );
			}

			$counts = array(
				'browser_wait'       => 0,
				'skipped'            => 0,
				'existing'           => 0,
				'already_translated' => count( $plan['already_translated'] ),
				'unsupported_editor' => count( $plan['unsupported_editor'] ),
				'forbidden'          => count( $plan['forbidden'] ),
				'invalid'            => count( $plan['invalid'] ),
			);

			$job_ids = array();

			if ( ! empty( $plan['rows'] ) ) {
				if ( $run_id < 1 ) {
					$run_id = ATFPP_Queue_Runs::create(
						array(
							'created_by' => get_current_user_id(),
							'provider'   => $provider,
							'mode'       => 'new',
							'kind'       => 'post',
							'total'      => count( $plan['rows'] ),
						)
					);

					if ( $run_id < 1 ) {
						return new WP_Error( 'atfpp_run_failed', __( 'The translation could not be queued. Please try again.', 'automatic-translations-for-polylang' ), array( 'status' => 500 ) );
					}
				}

				foreach ( $plan['rows'] as $row ) {
					$row['run_id']     = $run_id;
					$row['created_by'] = get_current_user_id();

					if ( ATFPP_Queue_Table::STATE_SKIPPED === $row['state'] ) {
						$job_id = ATFPP_Queue_Table::add( $row );
						$key    = 'skipped';

						if ( $job_id > 0 && is_callable( array( 'Atfp_Dashboard', 'record_job_event' ) ) ) {
							Atfp_Dashboard::record_job_event( $row, 'skipped', '', 'ATFPP_Queue_REST::plan', isset( $row['last_error'] ) ? (string) $row['last_error'] : '' );
						}
					} else {
						$added  = ATFPP_Queue_Table::add_unique( $row );
						$job_id = (int) $added['job_id'];
						$key    = $added['created'] ? 'browser_wait' : 'existing';
					}

					if ( $job_id > 0 ) {
						$job_ids[]      = $job_id;
						$counts[ $key ] = $counts[ $key ] + 1;
					}
				}

				ATFPP_Queue_Runs::refresh_counters( $run_id );

				// A tab claims the jobs; the one minute sweep gives them back if that tab is closed.
				ATFPP_Scheduler::maybe_schedule_fallback();
			}

			return rest_ensure_response(
				array(
					'run_id'             => $run_id,
					'counts'             => $counts,
					'jobs'               => self::public_jobs( ATFPP_Queue_Table::get_many( $job_ids ) ),
					'already_translated' => $plan['already_translated'],
					'unsupported_editor' => $plan['unsupported_editor'],
					'forbidden'          => $plan['forbidden'],
					'invalid'            => $plan['invalid'],
				)
			);
		}

		/**
		 * `GET queue/status`: the jobs of a run, or the jobs with the given ids, and the counters of the run.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function status( $request ) {
			$run_id = absint( $request->get_param( 'run_id' ) );
			$ids    = self::sanitize_ids( $request->get_param( 'job_ids' ) );

			if ( $run_id < 1 && empty( $ids ) ) {
				return new WP_Error( 'atfpp_nothing_selected', __( 'Send a run id or job ids.', 'automatic-translations-for-polylang' ), array( 'status' => 400 ) );
			}

			$run = null;

			// A job of a tab that is gone is shown as waiting, not as translating (at most once a minute).
			ATFPP_Browser_Resume::sweep();

			if ( $run_id > 0 ) {
				$run = self::own_run( $run_id );

				if ( is_wp_error( $run ) ) {
					return $run;
				}

				$rows = ATFPP_Queue_Table::run_jobs( $run_id );
			} else {
				$rows = self::own_rows( array_slice( $ids, 0, self::MAX_IDS ) );
			}

			return rest_ensure_response(
				array(
					'run'  => null === $run ? null : self::public_run( $run ),
					'jobs' => self::public_jobs( $rows ),
				)
			);
		}

		/**
		 * `POST queue/cancel`: the Cancel button for some jobs or for a whole run.
		 *
		 * A job that waits is cancelled at once. A job that a tab holds becomes `cancelling`, and the tab closes it with its next call.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function cancel( $request ) {
			// A run-wide cancel reads only the jobs that can still be cancelled; request_cancel() leaves a finished job alone anyway.
			$rows = self::target_rows( $request, array_merge( ATFPP_Queue_Table::IDLE_STATES, ATFPP_Queue_Table::IN_FLIGHT_STATES, array( ATFPP_Queue_Table::STATE_BROWSER_RUN ) ) );

			if ( is_wp_error( $rows ) ) {
				return $rows;
			}

			$result = array();
			$runs   = array();

			foreach ( $rows as $row ) {
				$state = ATFPP_Queue_Table::request_cancel( (int) $row['job_id'] );

				if ( '' !== $state ) {
					$result[ (int) $row['job_id'] ] = $state;
					$runs[ (int) $row['run_id'] ]   = true;
				}
			}

			foreach ( array_keys( $runs ) as $run_id ) {
				ATFPP_Queue_Runs::refresh_counters( $run_id );
			}

			return rest_ensure_response(
				array(
					'cancelled' => $result,
					'jobs'      => self::public_jobs( ATFPP_Queue_Table::get_many( array_keys( $result ) ) ),
				)
			);
		}

		/**
		 * `POST queue/cancel-all`: the "Cancel All" button. Works like `queue/cancel`, but on every job that can still be cancelled and that
		 * the current user may see: their own jobs, or the jobs of every user with `manage_options`. A job that waits is `cancelled` at once,
		 * a job that a tab holds becomes `cancelling` and the tab closes it. Finished jobs are not touched.
		 *
		 * @return WP_REST_Response `cancelled` (job id => state after the call) and `jobs` (those jobs).
		 */
		public static function cancel_all() {
			$owner  = current_user_can( 'manage_options' ) ? 0 : get_current_user_id();
			$states = implode( ',', array_merge( ATFPP_Queue_Table::IDLE_STATES, ATFPP_Queue_Table::IN_FLIGHT_STATES, array( ATFPP_Queue_Table::STATE_BROWSER_RUN ) ) );
			$result = array();
			$runs   = array();
			$guard  = 0;

			do {
				$found = ATFPP_Queue_Table::list_jobs(
					array(
						'created_by' => $owner,
						'state'      => $states,
						'per_page'   => 500,
						'orderby'    => 'job_id',
						'order'      => 'asc',
					)
				);
				$rows  = $found['rows'];
				$read  = count( $rows );
				$moved = 0;

				// A cancelled job leaves these states, so the first page is read again until no job that can be cancelled is left.
				foreach ( $rows as $row ) {
					$state = ATFPP_Queue_Table::request_cancel( (int) $row['job_id'] );

					if ( '' !== $state ) {
						$result[ (int) $row['job_id'] ] = $state;
						$runs[ (int) $row['run_id'] ]   = true;
						++$moved;
					}
				}

				++$guard;
			} while ( $read > 0 && $moved > 0 && $guard < 200 );

			foreach ( array_keys( $runs ) as $run_id ) {
				ATFPP_Queue_Runs::refresh_counters( $run_id );
			}

			return rest_ensure_response(
				array(
					'cancelled' => $result,
					'jobs'      => self::public_jobs( ATFPP_Queue_Table::get_many( array_keys( $result ) ) ),
				)
			);
		}

		/**
		 * `GET queue/list`: a page of jobs for the queue tab. A user sees their own jobs, a user with `manage_options` sees all.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response
		 */
		public static function list_jobs( $request ) {
			$per_page = max( 1, min( self::MAX_PER_PAGE, absint( $request->get_param( 'per_page' ) ) ) );
			$page     = max( 1, absint( $request->get_param( 'page' ) ) );
			$owner    = current_user_can( 'manage_options' ) ? 0 : get_current_user_id();

			ATFPP_Browser_Resume::sweep();

			$result = ATFPP_Queue_Table::list_jobs(
				array(
					'created_by'      => $owner,
					'latest_per_pair' => true,
					'run_id'          => absint( $request->get_param( 'run_id' ) ),
					'state'           => (string) $request->get_param( 'state' ),
					'page'            => $page,
					'per_page'        => $per_page,
					'orderby'         => self::sanitize_orderby( $request->get_param( 'orderby' ) ),
					'order'           => self::sanitize_order( $request->get_param( 'order' ) ),
				)
			);

			// The tabs count the rows that are shown: the newest job of each post and target language.
			$counts = ATFPP_Queue_Table::state_counts( $owner, true );

			// Clear finished removes every finished job, also the older ones that the list hides, so the button follows all of them.
			$clearable = array_sum( array_intersect_key( ATFPP_Queue_Table::state_counts( $owner ), array_flip( ATFPP_Queue_Table::FINAL_STATES ) ) );

			return rest_ensure_response(
				array(
					'jobs'      => self::public_jobs( $result['rows'] ),
					'total'     => $result['total'],
					'page'      => $page,
					'per_page'  => $per_page,
					'pages'     => (int) ceil( $result['total'] / $per_page ),
					'counts'    => $counts,
					'clearable' => $clearable,
				)
			);
		}

		/**
		 * `POST queue/clear-finished`: the "Clear Finished Entries" button. Removes the finished jobs of all users (done, done with warnings,
		 * failed, cancelled, skipped) and then the closed runs that have no job left. A job that is not finished is never touched, and the
		 * translated pages and the ledger stay. Only `manage_options` may call it.
		 *
		 * @return WP_REST_Response `deleted` (jobs) and `runs` (runs removed).
		 */
		public static function clear_finished() {
			return rest_ensure_response(
				array(
					'deleted' => ATFPP_Queue_Table::delete_finished(),
					'runs'    => ATFPP_Queue_Runs::prune( 0 ),
				)
			);
		}

		/**
		 * The provider of a request: it must be a browser provider that is switched on in the settings.
		 *
		 * @param string $id The id of the provider.
		 * @return string|WP_Error The provider id.
		 */
		public static function provider( $id ) {
			if ( ! in_array( $id, self::BROWSER_PROVIDERS, true ) ) {
				return new WP_Error( 'atfpp_provider_invalid', __( 'You have not selected a valid provider.', 'automatic-translations-for-polylang' ), array( 'status' => 400 ) );
			}

			// A provider that is switched off in the settings is refused here as well, not only hidden in the screens.
			if ( ! in_array( $id, (array) ATFP_Helper::get_active_providers(), true ) ) {
				return new WP_Error( 'provider_not_active', __( 'This provider is turned off in AutoPoly settings. Turn it on or choose another provider.', 'automatic-translations-for-polylang' ), array( 'status' => 400 ) );
			}

			return $id;
		}

		/**
		 * Work out the rows to write for the pairs of the selection. Nothing is written here.
		 *
		 * A page that already has a translation in a language is listed as already translated: the free plugin does not translate
		 * a page again.
		 *
		 * @param int[]  $post_ids  The selected pages.
		 * @param array  $languages The target languages.
		 * @param string $provider  The provider id.
		 * @return array `rows` (arguments for ATFPP_Queue_Table), `already_translated`, `unsupported_editor`, `forbidden` and `invalid`.
		 */
		private static function plan( array $post_ids, array $languages, $provider ) {
			$plan = array(
				'rows'               => array(),
				'already_translated' => array(),
				'unsupported_editor' => array(),
				'forbidden'          => array(),
				'invalid'            => array(),
			);

			$names = self::language_names();

			foreach ( $post_ids as $post_id ) {
				$post = get_post( $post_id );

				if ( ! $post instanceof WP_Post ) {
					$plan['invalid'][] = array(
						'post_id' => $post_id,
						'reason'  => 'not_found',
					);
					continue;
				}

				$type = get_post_type_object( $post->post_type );

				if ( ! current_user_can( 'edit_post', $post_id ) || null === $type || ! current_user_can( $type->cap->create_posts ) ) {
					$plan['forbidden'][] = $post_id;
					continue;
				}

				if ( 'trash' === $post->post_status ) {
					$plan['invalid'][] = array(
						'post_id' => $post_id,
						'reason'  => 'trashed',
					);
					continue;
				}

				$source_lang = function_exists( 'pll_get_post_language' ) ? (string) pll_get_post_language( $post_id, 'slug' ) : '';

				if ( '' === $source_lang ) {
					$plan['invalid'][] = array(
						'post_id' => $post_id,
						'reason'  => 'no_language',
					);
					continue;
				}

				$builder = ATFPP_Segment_Engine::builder_of( $post );

				foreach ( $languages as $lang ) {
					if ( $lang === $source_lang ) {
						continue;
					}

					$base = array(
						'kind'        => 'post',
						'source_id'   => $post_id,
						'source_lang' => $source_lang,
						'target_lang' => $lang,
						'provider'    => $provider,
						'runner'      => ATFPP_Queue_Table::RUNNER_BROWSER,
						'mode'        => 'new',
					);

					$existing = (int) pll_get_post( $post_id, $lang );

					if ( $existing > 0 ) {
						if ( 'trash' === get_post_status( $existing ) ) {
							$plan['rows'][] = array_merge(
								$base,
								array(
									'state'      => ATFPP_Queue_Table::STATE_SKIPPED,
									'last_error' => sprintf(
										/* translators: %s: language name, for example French. */
										__( 'Skipped: a %s translation of this post is in the Trash. Delete it permanently first to translate again.', 'automatic-translations-for-polylang' ),
										isset( $names[ $lang ] ) ? $names[ $lang ] : $lang
									),
								)
							);
							continue;
						}

						$plan['already_translated'][] = array(
							'post_id' => $post_id,
							'lang'    => $lang,
						);
						continue;
					}

					// An editor that the free plugin can not read (the Classic editor, Divi and other builders): no job is made, the screen shows what Pro does.
					if ( ! isset( ATFPP_Segment_Engine::SEGMENTERS[ $builder ] ) ) {
						if ( ! in_array( $post_id, $plan['unsupported_editor'], true ) ) {
							$plan['unsupported_editor'][] = $post_id;
						}

						continue;
					}

					$plan['rows'][] = array_merge( $base, array( 'state' => ATFPP_Queue_Table::STATE_BROWSER_WAIT ) );
				}
			}

			return $plan;
		}

		/**
		 * The names of the languages of the site, by slug.
		 *
		 * @return string[]
		 */
		private static function language_names() {
			$names = array();

			if ( function_exists( 'pll_languages_list' ) ) {
				$slugs = pll_languages_list( array( 'fields' => 'slug' ) );
				$list  = pll_languages_list( array( 'fields' => 'name' ) );

				foreach ( (array) $slugs as $i => $slug ) {
					$names[ $slug ] = isset( $list[ $i ] ) ? $list[ $i ] : $slug;
				}
			}

			return $names;
		}

		/**
		 * Whether the current user may see the jobs and runs of a user: their own, or all with `manage_options`.
		 *
		 * @param int $owner The id of the user who started the job or run.
		 * @return bool
		 */
		private static function can_see( $owner ) {
			return get_current_user_id() === (int) $owner || current_user_can( 'manage_options' );
		}

		/**
		 * A run that the current user may see.
		 *
		 * @param int $run_id The run.
		 * @return array|WP_Error
		 */
		private static function own_run( $run_id ) {
			$run = ATFPP_Queue_Runs::get( $run_id );

			if ( null === $run || ! self::can_see( (int) $run['created_by'] ) ) {
				return new WP_Error( 'atfpp_run_not_found', __( 'This translation run does not exist.', 'automatic-translations-for-polylang' ), array( 'status' => 404 ) );
			}

			return $run;
		}

		/**
		 * The jobs with the given ids that the current user may see.
		 *
		 * @param int[] $ids Job ids.
		 * @return array[]
		 */
		private static function own_rows( array $ids ) {
			return array_values(
				array_filter(
					ATFPP_Queue_Table::get_many( $ids ),
					static function ( $row ) {
						return self::can_see( (int) $row['created_by'] );
					}
				)
			);
		}

		/**
		 * The jobs that a cancel call works on: the ids it sent, or all jobs of a run.
		 *
		 * @param WP_REST_Request $request The request.
		 * @param string[]        $states  For a whole run, only the jobs in one of these states.
		 * @return array[]|WP_Error
		 */
		private static function target_rows( $request, array $states = array() ) {
			$run_id = absint( $request->get_param( 'run_id' ) );
			$ids    = self::sanitize_ids( $request->get_param( 'job_ids' ) );

			if ( $run_id < 1 && empty( $ids ) ) {
				return new WP_Error( 'atfpp_nothing_selected', __( 'Send a run id or job ids.', 'automatic-translations-for-polylang' ), array( 'status' => 400 ) );
			}

			if ( $run_id > 0 ) {
				$run = self::own_run( $run_id );

				if ( is_wp_error( $run ) ) {
					return $run;
				}

				return ATFPP_Queue_Table::run_jobs( $run_id, $states );
			}

			return self::own_rows( array_slice( $ids, 0, self::MAX_IDS ) );
		}

		/**
		 * The counters of a run, for the answer.
		 *
		 * @param array $run The row of ATFPP_Queue_Runs.
		 * @return array
		 */
		private static function public_run( array $run ) {
			$closed = (int) $run['done'] + (int) $run['warned'] + (int) $run['failed'] + (int) $run['skipped'] + (int) $run['cancelled'];

			return array(
				'run_id'    => (int) $run['run_id'],
				'state'     => (string) $run['state'],
				'total'     => (int) $run['total'],
				'done'      => (int) $run['done'],
				'warned'    => (int) $run['warned'],
				'failed'    => (int) $run['failed'],
				'skipped'   => (int) $run['skipped'],
				'cancelled' => (int) $run['cancelled'],
				'open'      => max( 0, (int) $run['total'] - $closed ),
			);
		}

		/**
		 * The jobs for an answer.
		 *
		 * @param array[] $rows Rows of ATFPP_Queue_Table.
		 * @return array[]
		 */
		private static function public_jobs( array $rows ) {
			$names = self::language_names();
			$jobs  = array();

			foreach ( $rows as $row ) {
				$jobs[] = self::public_job( $row, $names );
			}

			return $jobs;
		}

		/**
		 * A title as plain text: no tags, and the entities that WordPress makes for the screen are turned into their characters.
		 *
		 * @param string $value A title.
		 * @return string
		 */
		private static function plain_text( $value ) {
			return html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' );
		}

		/**
		 * One job for an answer: no claim token, no payload, no partial.
		 *
		 * @param array    $row   The row of ATFPP_Queue_Table.
		 * @param string[] $names The language names by slug.
		 * @return array
		 */
		private static function public_job( array $row, array $names ) {
			$state       = (string) $row['state'];
			$finished    = in_array( $state, ATFPP_Queue_Table::FINAL_STATES, true );
			$source      = get_post( (int) $row['source_id'] );
			$target      = (int) $row['target_id'];
			$warnings    = json_decode( (string) $row['warnings'], true );
			$finished_ok = in_array( $state, array( ATFPP_Queue_Table::STATE_DONE, ATFPP_Queue_Table::STATE_DONE_WARN ), true ) && $target > 0;
			$done        = $finished_ok && null !== get_post( $target );
			$type        = $source instanceof WP_Post ? get_post_type_object( $source->post_type ) : null;

			return array(
				'job_id'          => (int) $row['job_id'],
				'run_id'          => (int) $row['run_id'],
				'kind'            => (string) $row['kind'],
				'source_id'       => (int) $row['source_id'],
				'source_type'     => is_object( $type ) && isset( $type->labels->singular_name ) ? (string) $type->labels->singular_name : '',
				'source_title'    => $source instanceof WP_Post ? self::plain_text( get_the_title( $source ) ) : '',
				'source_lang'     => (string) $row['source_lang'],
				'target_lang'     => (string) $row['target_lang'],
				'target_language' => isset( $names[ $row['target_lang'] ] ) ? $names[ $row['target_lang'] ] : (string) $row['target_lang'],
				'provider'        => (string) $row['provider'],
				'state'           => $state,
				'message'         => (string) $row['last_error'],
				'segments_done'   => (int) $row['segments_done'],
				'char_count'      => isset( $row['char_count'] ) ? (int) $row['char_count'] : 0,
				'segment_count'   => (int) $row['segment_count'],
				'warnings'        => is_array( $warnings ) ? $warnings : array(),
				'target_id'       => $target,
				'target_title'    => $done ? self::plain_text( get_the_title( $target ) ) : '',
				'edit_url'        => $done && current_user_can( 'edit_post', $target ) ? self::review_link( $target ) : '',
				'view_url'        => $done ? (string) get_permalink( $target ) : '',
				'queued_at'       => (string) $row['queued_at'],
				'closed_at'       => (string) $row['closed_at'],
				'can_cancel'      => ! $finished && ATFPP_Queue_Table::STATE_CANCELLING !== $state,
				'can_restart'     => in_array( $state, array( ATFPP_Queue_Table::STATE_FAILED, ATFPP_Queue_Table::STATE_CANCELLED, ATFPP_Queue_Table::STATE_SKIPPED ), true ),
			);
		}

		/**
		 * The Review link of a translated page: the editor that made it (the Elementor editor for an Elementor page).
		 *
		 * @param int $target The translated page.
		 * @return string
		 */
		private static function review_link( $target ) {
			$link = ATFP_Helper::get_post_review_edit_link( $target );

			return '' !== $link ? $link : (string) get_edit_post_link( $target, 'raw' );
		}
	}
}
