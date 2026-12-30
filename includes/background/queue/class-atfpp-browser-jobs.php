<?php
/**
 * The REST routes of the jobs that the browser translates: Chrome AI, Edge AI, Google and Yandex.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Browser_Jobs' ) ) {
	/**
	 * A tab takes one `browser_wait` job of its user (`claim`), translates the lines it gets, tells the server now and then what it has
	 * translated (`progress`, which also keeps the lease), and sends the rest (`complete`). The server does the work that needs the site:
	 * it reads the page, checks the answers and writes through the writer. The tab can give a job back (`release`) or say that it can not
	 * translate it (`fail`).
	 *
	 * Every route needs the `wp_rest` nonce and the right to edit posts; a route that names a job also needs its claim token and the
	 * user who started the job (or `manage_options`).
	 */
	final class ATFPP_Browser_Jobs {

		/**
		 * The REST namespace (the same as the queue routes).
		 */
		const REST_NAMESPACE = 'atfp-translate/v1';

		/**
		 * Most bytes of the translations in one call.
		 */
		const MAX_BODY = 1048576;

		/**
		 * The providers that a tab can run (the ids of the queue). A claim names the ones this tab can translate with.
		 */
		const PROVIDERS = array( 'chrome-built-in-ai', 'edge-built-in-ai', 'google-translate', 'yandex-translate' );

		/**
		 * Providers that need a downloaded language pack, so a claim can skip a pair whose pack is missing.
		 */
		const BUILT_IN_AI_PROVIDERS = array( 'chrome-built-in-ai', 'edge-built-in-ai' );

		/**
		 * Seconds to wait for the per-user MySQL claim lock.
		 */
		const CLAIM_LOCK_WAIT = 2;

		/**
		 * What a claim without `providers` takes: the providers of the first version of the worker, so an old cached script never takes a
		 * widget job that it can not translate.
		 */
		const DEFAULT_PROVIDERS = array( 'chrome-built-in-ai', 'edge-built-in-ai' );

		/**
		 * Hook the routes.
		 *
		 * @return void
		 */
		public static function boot() {
			add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		}

		/**
		 * Register the routes.
		 *
		 * @return void
		 */
		public static function register_routes() {
			$job_args = array(
				'job_id'      => array(
					'type'              => 'integer',
					'required'          => true,
					'sanitize_callback' => 'absint',
				),
				'claim_token' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
			);

			$translations = array(
				'type'     => array( 'object', 'array' ),
				'required' => false,
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/browser/claim',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'claim' ),
					'permission_callback' => array( 'ATFPP_Queue_REST', 'can_use' ),
					'args'                => array(
						'run_id'     => array(
							'type'              => 'integer',
							'required'          => false,
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'providers'  => array(
							'type'              => 'array',
							'required'          => false,
							'default'           => array(),
							'items'             => array( 'type' => 'string' ),
							'sanitize_callback' => array( __CLASS__, 'sanitize_providers' ),
						),
						'skip_pairs' => array(
							'type'     => 'array',
							'required' => false,
							'default'  => array(),
							'items'    => array( 'type' => 'object' ),
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/browser/progress',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'progress' ),
					'permission_callback' => array( 'ATFPP_Queue_REST', 'can_use' ),
					'args'                => array_merge( $job_args, array( 'translations' => $translations ) ),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/browser/complete',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'complete' ),
					'permission_callback' => array( 'ATFPP_Queue_REST', 'can_use' ),
					'args'                => array_merge( $job_args, array( 'translations' => $translations ) ),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/browser/fail',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'fail' ),
					'permission_callback' => array( 'ATFPP_Queue_REST', 'can_use' ),
					'args'                => array_merge(
						$job_args,
						array(
							'message'    => array(
								'type'              => 'string',
								'required'          => false,
								'default'           => '',
								'sanitize_callback' => 'sanitize_text_field',
							),
							'error_code' => array(
								'type'              => 'string',
								'required'          => false,
								'default'           => '',
								'sanitize_callback' => 'sanitize_key',
							),
						)
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/queue/browser/release',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'release' ),
					'permission_callback' => array( 'ATFPP_Queue_REST', 'can_use' ),
					'args'                => $job_args,
				)
			);
		}

		/**
		 * Keep only the provider ids that a tab can run, each once.
		 *
		 * @param mixed $value The `providers` parameter.
		 * @return string[]
		 */
		public static function sanitize_providers( $value ) {
			if ( ! is_array( $value ) ) {
				return array();
			}

			$clean = array();

			foreach ( $value as $id ) {
				$id = is_string( $id ) ? sanitize_key( $id ) : '';

				if ( in_array( $id, self::PROVIDERS, true ) && ! in_array( $id, $clean, true ) ) {
					$clean[] = $id;
				}
			}

			return $clean;
		}

		/**
		 * `POST queue/browser/claim`: hand the next waiting job of the user to this tab.
		 *
		 * The answer has `claimed` (false when nothing waits). A claimed job comes with its `claim_token`, the language pair, the
		 * lines that still need a translation (`segments`: `ref`, `text`, `label`), how many lines have one already (`done`), the
		 * number of lines (`total`) and the `lease` in seconds. Only one job of a user is in a tab at a time: a second claim while the
		 * lease of the first holds answers 409 `atfpp_browser_busy`.
		 *
		 * @param WP_REST_Request $request The request; the optional `run_id` limits the claim to the jobs of one run, the optional
		 *                                 `providers` to the providers this tab can translate with (none: Chrome AI and Edge AI).
		 * @return WP_REST_Response|WP_Error
		 */
		public static function claim( $request ) {
			$user_id   = get_current_user_id();
			$run_id    = absint( $request->get_param( 'run_id' ) );
			$providers = self::sanitize_providers( $request->get_param( 'providers' ) );

			$skip_pairs = array();

			foreach ( (array) $request->get_param( 'skip_pairs' ) as $pair ) {
				if ( is_array( $pair ) && isset( $pair['provider'], $pair['source_lang'], $pair['target_lang'] ) && is_string( $pair['provider'] ) && is_string( $pair['source_lang'] ) && is_string( $pair['target_lang'] ) && in_array( $pair['provider'], self::BUILT_IN_AI_PROVIDERS, true ) ) {
					$skip_pairs[] = array( $pair['provider'], sanitize_text_field( $pair['source_lang'] ), sanitize_text_field( $pair['target_lang'] ) );
				}
			}

			if ( empty( $providers ) ) {
				$providers = self::DEFAULT_PROVIDERS;
			}

			// A job that can not be read (skipped, failed) is closed by the steps; the next waiting job is tried.
			for ( $try = 0; $try < 3; $try++ ) {
				$job = self::acquire_for_browser( $user_id, $run_id, $providers, $skip_pairs );

				if ( is_wp_error( $job ) ) {
					return $job;
				}

				if ( null === $job ) {
					break;
				}

				try {
					$prepared = ATFPP_Dispatcher::browser_prepare( $job );
				} catch ( Throwable $error ) {
					ATFPP_Queue_Table::release_browser( (int) $job['job_id'], (string) $job['claim_token'] );

					if ( is_callable( array( 'Atfp_Dashboard', 'record_job_event' ) ) ) {
						Atfp_Dashboard::record_job_event( $job, 'failed', 'browser_prepare_failed', 'ATFPP_Browser_Jobs::claim', $error->getMessage() );
					}

					return new WP_Error( 'atfpp_browser_prepare_failed', __( 'The translation could not be prepared. Please try again.', 'automatic-translations-for-polylang' ), array( 'status' => 500 ) );
				}

				if ( null === $prepared ) {
					continue;
				}

				return rest_ensure_response(
					array(
						'claimed'     => true,
						'job_id'      => (int) $job['job_id'],
						'claim_token' => (string) $job['claim_token'],
						'kind'        => (string) $job['kind'],
						'provider'    => (string) $job['provider'],
						'from_lang'   => (string) $job['source_lang'],
						'to_lang'     => (string) $job['target_lang'],
						'segments'    => $prepared['segments'],
						'done'        => (int) $prepared['done'],
						'total'       => (int) $prepared['total'],
						'lease'       => ATFPP_Queue_Table::BROWSER_LEASE,
					)
				);
			}

			return rest_ensure_response( array( 'claimed' => false ) );
		}

		/**
		 * Claim one waiting browser job under a per-user advisory lock. Only one job of a user is live at a time.
		 *
		 * @param int      $user_id    The user.
		 * @param int      $run_id     Optional run filter.
		 * @param string[] $providers  Providers supported by this tab.
		 * @param array[]  $skip_pairs Language pairs whose pack is not downloaded.
		 * @return array|WP_Error|null Claimed job row, null when nothing waits, or 409 WP_Error when a job of the user is live.
		 */
		private static function acquire_for_browser( $user_id, $run_id, array $providers, array $skip_pairs = array() ) {
			global $wpdb;

			$lock_name = 'atfpp_bc_' . absint( $user_id );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock is not data.
			$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock_name, self::CLAIM_LOCK_WAIT ) );

			if ( '0' === (string) $got ) {
				return self::busy();
			}

			try {
				$live = ATFPP_Queue_Table::live_browser_jobs( $user_id );

				if ( (int) $live['count'] >= 1 ) {
					return self::busy();
				}

				return ATFPP_Queue_Table::claim_for_browser( $user_id, ATFPP_Queue_Table::BROWSER_LEASE, $run_id, $providers, $skip_pairs );
			} finally {
				if ( '1' === (string) $got ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock is not data.
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) );
				}
			}
		}

		/**
		 * The answer when another tab of the user holds a job.
		 *
		 * @return WP_Error
		 */
		private static function busy() {
			return new WP_Error( 'atfpp_browser_busy', __( 'Another tab is translating for you right now. This tab will go on when it is done.', 'automatic-translations-for-polylang' ), array( 'status' => 409 ) );
		}

		/**
		 * `POST queue/browser/progress`: the lines translated since the last report; also the heartbeat that keeps the lease.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function progress( $request ) {
			$job = self::own_claim( $request );

			if ( is_wp_error( $job ) ) {
				return $job;
			}

			$lines = self::lines( $request->get_param( 'translations' ) );

			if ( is_wp_error( $lines ) ) {
				return $lines;
			}

			$state = ATFPP_Dispatcher::browser_merge( $job, $lines );

			if ( null === $state ) {
				return self::gone( $job );
			}

			ATFPP_Queue_Table::extend_lease( (int) $job['job_id'], (string) $job['claim_token'], ATFPP_Queue_Table::BROWSER_LEASE );

			return rest_ensure_response(
				array(
					'ok'    => true,
					'done'  => count( $state['t'] ),
					'lease' => ATFPP_Queue_Table::BROWSER_LEASE,
				)
			);
		}

		/**
		 * `POST queue/browser/complete`: the last lines. The answer says what happened:
		 *
		 * - `retry`: some lines are missing or wrong; the tab translates `segments` once more and completes again.
		 * - `restart`: the page changed meanwhile; the job is waiting again and the tab claims it again.
		 * - `closed`: the job is finished (`state` done, done_warn, failed or skipped, with its `message`).
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function complete( $request ) {
			$job = self::own_claim( $request );

			if ( is_wp_error( $job ) ) {
				return $job;
			}

			$lines = self::lines( $request->get_param( 'translations' ) );

			if ( is_wp_error( $lines ) ) {
				return $lines;
			}

			$polylang = isset( $GLOBALS['polylang'] ) ? $GLOBALS['polylang'] : null;

			if ( ! function_exists( 'pll_get_post' ) || ! is_object( $polylang ) || empty( $polylang->sync ) ) {
				return new WP_Error( 'atfpp_polylang_missing', __( 'Polylang is not ready in this request. Please try again.', 'automatic-translations-for-polylang' ), array( 'status' => 500 ) );
			}

			$state = ATFPP_Dispatcher::browser_merge( $job, $lines );

			if ( null === $state ) {
				return self::gone( $job );
			}

			try {
				$result = ATFPP_Dispatcher::browser_finish( $job, (int) $state['round'] < 1 );
			} catch ( Throwable $error ) {
				ATFPP_Queue_Table::fail( (int) $job['job_id'], (string) $job['claim_token'], __( 'An unexpected error stopped the translation. Please try again.', 'automatic-translations-for-polylang' ) );
				self::recount( $job );

				return new WP_Error( 'atfpp_browser_finish_failed', __( 'The translation could not be saved. Please try again.', 'automatic-translations-for-polylang' ), array( 'status' => 500 ) );
			}

			if ( 'lost' === $result['status'] ) {
				return self::gone( $job );
			}

			if ( 'retry' === $result['status'] ) {
				return rest_ensure_response(
					array(
						'status'   => 'retry',
						'segments' => $result['segments'],
					)
				);
			}

			if ( 'restart' === $result['status'] ) {
				return rest_ensure_response( array( 'status' => 'restart' ) );
			}

			$row = ATFPP_Queue_Table::get( (int) $job['job_id'] );

			return rest_ensure_response(
				array(
					'status'    => 'closed',
					'state'     => is_array( $row ) ? (string) $row['state'] : '',
					'message'   => is_array( $row ) ? (string) $row['last_error'] : '',
					'target_id' => is_array( $row ) ? (int) $row['target_id'] : 0,
				)
			);
		}

		/**
		 * `POST queue/browser/fail`: the tab can not translate this job (a language pair the browser does not support, no Translator).
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function fail( $request ) {
			$job = self::own_claim( $request );

			if ( is_wp_error( $job ) ) {
				return $job;
			}

			$message  = trim( mb_substr( (string) $request->get_param( 'message' ), 0, 500, 'UTF-8' ) );
			$raw_code = sanitize_key( (string) $request->get_param( 'error_code' ) );

			if ( '' === $message ) {
				$message = __( 'The translation could not be made in this browser.', 'automatic-translations-for-polylang' );
			}

			$error_code = class_exists( 'CPT_Translation_Stats' )
				? CPT_Translation_Stats::classify_error_code( $raw_code, $message, 'browser' )
				: ( '' !== $raw_code ? $raw_code : 'browser_failed' );

			ATFPP_Queue_Table::fail( (int) $job['job_id'], (string) $job['claim_token'], $message, $error_code, 'ATFPP_Browser_Jobs::fail' );
			self::recount( $job );

			return rest_ensure_response( array( 'ok' => true ) );
		}

		/**
		 * `POST queue/browser/release`: give the job back (the tab was closed or stopped); the lines that were saved are kept.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function release( $request ) {
			$job = self::own_claim( $request );

			if ( is_wp_error( $job ) ) {
				return $job;
			}

			ATFPP_Queue_Table::release_browser( (int) $job['job_id'], (string) $job['claim_token'] );
			self::recount( $job );

			return rest_ensure_response( array( 'ok' => true ) );
		}

		/**
		 * The job that a request names, when the caller owns it and holds its claim.
		 *
		 * A job that is being cancelled is closed here as `cancelled` and the tab is told with 409 `atfpp_job_cancelled`.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return array|WP_Error The job row, with its `claim_token`.
		 */
		private static function own_claim( $request ) {
			$job_id = absint( $request->get_param( 'job_id' ) );
			$token  = (string) $request->get_param( 'claim_token' );
			$row    = $job_id > 0 ? ATFPP_Queue_Table::get( $job_id ) : null;

			if ( ! is_array( $row ) || 'browser' !== $row['runner'] ) {
				return new WP_Error( 'atfpp_job_not_found', __( 'This translation does not exist.', 'automatic-translations-for-polylang' ), array( 'status' => 404 ) );
			}

			$owner = (int) $row['created_by'];

			if ( get_current_user_id() !== $owner && ! current_user_can( 'manage_options' ) ) {
				return new WP_Error( 'rest_forbidden', __( 'You are not allowed to change this translation.', 'automatic-translations-for-polylang' ), array( 'status' => 403 ) );
			}

			if ( '' === $token || '' === (string) $row['claim_token'] || ! hash_equals( (string) $row['claim_token'], $token ) ) {
				return new WP_Error( 'atfpp_job_not_yours', __( 'This translation is not held by this tab any more.', 'automatic-translations-for-polylang' ), array( 'status' => 409 ) );
			}

			if ( ATFPP_Queue_Table::STATE_CANCELLING === $row['state'] ) {
				ATFPP_Queue_Table::finish( $job_id, $token, ATFPP_Queue_Table::STATE_CANCELLED );
				self::recount( $row );

				return new WP_Error( 'atfpp_job_cancelled', __( 'This translation was cancelled.', 'automatic-translations-for-polylang' ), array( 'status' => 409 ) );
			}

			if ( ! in_array( $row['state'], array( ATFPP_Queue_Table::STATE_BROWSER_RUN, ATFPP_Queue_Table::STATE_WRITING ), true ) ) {
				return new WP_Error( 'atfpp_job_not_yours', __( 'This translation is not held by this tab any more.', 'automatic-translations-for-polylang' ), array( 'status' => 409 ) );
			}

			return $row;
		}

		/**
		 * The translations of a request as a list of text by ref, within the size limit.
		 *
		 * @param mixed $value The parameter `translations`.
		 * @return array|WP_Error
		 */
		private static function lines( $value ) {
			if ( null === $value || '' === $value ) {
				return array();
			}

			if ( ! is_array( $value ) ) {
				return new WP_Error( 'atfpp_translations_invalid', __( 'The translations are not valid.', 'automatic-translations-for-polylang' ), array( 'status' => 400 ) );
			}

			if ( strlen( (string) wp_json_encode( $value ) ) > self::MAX_BODY ) {
				return new WP_Error( 'atfpp_translations_too_big', __( 'The translations are too big for one call.', 'automatic-translations-for-polylang' ), array( 'status' => 413 ) );
			}

			$lines = array();

			foreach ( $value as $ref => $text ) {
				if ( is_string( $text ) ) {
					$lines[ (string) $ref ] = wp_check_invalid_utf8( $text );
				}
			}

			return $lines;
		}

		/**
		 * The answer when the job was lost while the tab was working (a cancel, or a lease that ran out and another tab took it).
		 *
		 * @param array $job The job row.
		 * @return WP_Error
		 */
		private static function gone( array $job ) {
			$row = ATFPP_Queue_Table::get( (int) $job['job_id'] );

			if ( is_array( $row ) && ATFPP_Queue_Table::STATE_CANCELLING === $row['state'] && (string) $row['claim_token'] === (string) $job['claim_token'] ) {
				ATFPP_Queue_Table::finish( (int) $job['job_id'], (string) $job['claim_token'], ATFPP_Queue_Table::STATE_CANCELLED );
				self::recount( $job );

				return new WP_Error( 'atfpp_job_cancelled', __( 'This translation was cancelled.', 'automatic-translations-for-polylang' ), array( 'status' => 409 ) );
			}

			return new WP_Error( 'atfpp_job_not_yours', __( 'This translation is not held by this tab any more.', 'automatic-translations-for-polylang' ), array( 'status' => 409 ) );
		}

		/**
		 * Recount the run of a job.
		 *
		 * @param array $job The job row.
		 * @return void
		 */
		private static function recount( array $job ) {
			if ( (int) $job['run_id'] > 0 ) {
				ATFPP_Queue_Runs::refresh_counters( (int) $job['run_id'] );
			}
		}
	}
}
