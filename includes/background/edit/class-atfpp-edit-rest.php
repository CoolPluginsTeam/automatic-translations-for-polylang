<?php
/**
 * REST routes of the translation popup of the editor.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Edit_REST' ) ) {
	/**
	 * The routes under `atfp-translate/v1/popup/`. Every route needs the `wp_rest` nonce in the `X-WP-Nonce` header, a logged-in user
	 * and the capability `edit_posts` (the check of ATFPP_Queue_REST::can_use()); the page must be one that the user may edit. A session
	 * belongs to the user who made it. The browser sends refs, never the text that is to be translated.
	 */
	final class ATFPP_Edit_REST {

		/**
		 * Register the hooks.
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
			$token = array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			);

			register_rest_route(
				ATFPP_Queue_REST::REST_NAMESPACE,
				'/popup/start',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'start' ),
					'permission_callback' => array( 'ATFPP_Queue_REST', 'can_use' ),
					'args'                => array(
						'provider'    => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'target_id'   => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'source_id'   => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'target_lang' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_key',
						),
					),
				)
			);

			register_rest_route(
				ATFPP_Queue_REST::REST_NAMESPACE,
				'/popup/translated',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'translated' ),
					'permission_callback' => array( 'ATFPP_Queue_REST', 'can_use' ),
					'args'                => array(
						'token'        => $token,
						'translations' => array(
							'type'              => 'object',
							'required'          => true,
							'sanitize_callback' => array( __CLASS__, 'sanitize_translations' ),
						),
					),
				)
			);

			register_rest_route(
				ATFPP_Queue_REST::REST_NAMESPACE,
				'/popup/result',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'result' ),
					'permission_callback' => array( 'ATFPP_Queue_REST', 'can_use' ),
					'args'                => array(
						'token' => $token,
						'edits' => array(
							'type'              => 'object',
							'required'          => false,
							'default'           => array(),
							'sanitize_callback' => array( __CLASS__, 'sanitize_translations' ),
						),
					),
				)
			);

			register_rest_route(
				ATFPP_Queue_REST::REST_NAMESPACE,
				'/popup/cancel',
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'cancel' ),
					'permission_callback' => array( 'ATFPP_Queue_REST', 'can_use' ),
					'args'                => array(
						'token' => $token,
					),
				)
			);
		}

		/**
		 * `POST popup/start`: read the source page and make the session. `target_id` is the page that is open in the editor, `source_id`
		 * the page it is translated from.
		 *
		 * Answer: `token`, `rows` (every row has `ref`, `field`, `type`, `label`, `source`, `text`, `translation` and `from`) and `counts`.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function start( $request ) {
			if ( ! function_exists( 'pll_languages_list' ) || ! function_exists( 'pll_get_post_language' ) ) {
				return new WP_Error( 'atfpp_polylang_missing', __( 'Polylang is not available.', 'automatic-translations-for-polylang' ), array( 'status' => 500 ) );
			}

			$provider = ATFPP_Queue_REST::provider( (string) $request->get_param( 'provider' ) );

			if ( is_wp_error( $provider ) ) {
				return $provider;
			}

			$target_id   = absint( $request->get_param( 'target_id' ) );
			$source_id   = absint( $request->get_param( 'source_id' ) );
			$target_lang = (string) $request->get_param( 'target_lang' );
			$target      = get_post( $target_id );
			$source      = $source_id !== $target_id ? get_post( $source_id ) : null;

			if ( ! $target instanceof WP_Post || 'trash' === $target->post_status || ! current_user_can( 'edit_post', $target_id ) ) {
				return new WP_Error( 'rest_forbidden', __( 'You are not allowed to translate this page.', 'automatic-translations-for-polylang' ), array( 'status' => 403 ) );
			}

			if ( ! $source instanceof WP_Post || 'trash' === $source->post_status ) {
				return new WP_Error( 'atfpp_source_missing', __( 'The original page could not be found.', 'automatic-translations-for-polylang' ), array( 'status' => 400 ) );
			}

			if ( ! current_user_can( 'edit_post', $source_id ) ) {
				return new WP_Error( 'rest_forbidden', __( 'You are not allowed to translate this page.', 'automatic-translations-for-polylang' ), array( 'status' => 403 ) );
			}

			$source_lang = (string) pll_get_post_language( $source_id, 'slug' );

			if ( '' === $source_lang || '' === $target_lang || $source_lang === $target_lang || ! in_array( $target_lang, pll_languages_list(), true ) || (string) pll_get_post_language( $target_id, 'slug' ) !== $target_lang ) {
				return new WP_Error( 'atfpp_language_invalid', __( 'The languages of this translation are not valid.', 'automatic-translations-for-polylang' ), array( 'status' => 400 ) );
			}

			// A page that a job of the list screen is translating is not translated here at the same time.
			if ( null !== ATFPP_Queue_Table::find_open( 'post', $source_id, $target_lang ) ) {
				return new WP_Error( 'atfpp_pair_busy', __( 'This page is being translated in the background. Please wait until it is finished.', 'automatic-translations-for-polylang' ), array( 'status' => 409 ) );
			}

			$result = ATFPP_Edit_Batch::start(
				array(
					'user'        => get_current_user_id(),
					'source_id'   => $source_id,
					'target_id'   => $target_id,
					'source_lang' => $source_lang,
					'target_lang' => $target_lang,
					'provider'    => $provider,
				)
			);

			if ( is_wp_error( $result ) && is_callable( array( 'Atfp_Dashboard', 'record_event' ) ) && class_exists( 'CPT_Translation_Stats' ) ) {
				Atfp_Dashboard::record_event(
					array(
						'provider'        => $provider,
						'mode'            => 'single-page',
						'editor'          => class_exists( 'ATFPP_Editor_Detector' ) ? ATFPP_Editor_Detector::detect( $source_id ) : 'unknown',
						'object_type'     => (string) get_post_type( $source_id ),
						'source_language' => $source_lang,
						'target_language' => $target_lang,
						'result'          => 'failed',
						'error_code'      => CPT_Translation_Stats::classify_error_code( (string) $result->get_error_code(), (string) $result->get_error_message(), 'parser' ),
						'error_location'  => 'ATFPP_Edit_Batch::start',
						'error_message'   => (string) $result->get_error_message(),
					)
				);
			}

			return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
		}

		/**
		 * `POST popup/translated`: the cells that a browser provider (Google, Yandex, Chrome AI, Edge AI) translated in the modal.
		 *
		 * Answer: `translations` (the lines that are kept), `invalid` and `unknown` (lists of refs) and `counts`.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function translated( $request ) {
			$result = ATFPP_Edit_Batch::accept( (string) $request->get_param( 'token' ), get_current_user_id(), (array) $request->get_param( 'translations' ) );

			return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
		}

		/**
		 * `POST popup/result`: the data that Update Content puts into the editor. `edits` holds the cells that the user edited (text by
		 * ref). Nothing of the page is written.
		 *
		 * Answer: `title`, `excerpt`, `slug`, `content` (`elements` for Elementor), `meta`, `missing` and `counts`.
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function result( $request ) {
			$result = ATFPP_Edit_Result::build( (string) $request->get_param( 'token' ), get_current_user_id(), (array) $request->get_param( 'edits' ) );

			return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
		}

		/**
		 * `POST popup/cancel`: the modal was closed. The session is deleted; the record that Update Content keeps for the Save is not
		 * touched: the user may still save the page.
		 *
		 * Answer: `cancelled` (true when a session of this user was deleted).
		 *
		 * @param WP_REST_Request $request The request.
		 * @return WP_REST_Response
		 */
		public static function cancel( $request ) {
			return rest_ensure_response( array( 'cancelled' => ATFPP_Edit_Session::delete( (string) $request->get_param( 'token' ), get_current_user_id() ) ) );
		}

		/**
		 * The translated cells of a request: text by ref. A ref is only compared with the refs of the page; the text is checked by the
		 * limits of the batch class and by the placeholders of the engine.
		 *
		 * @param mixed $value The value of the request.
		 * @return array
		 */
		public static function sanitize_translations( $value ) {
			if ( ! is_array( $value ) ) {
				return array();
			}

			$cells = array();

			foreach ( array_slice( $value, 0, ATFPP_Edit_Batch::MAX_ROWS, true ) as $ref => $text ) {
				if ( is_string( $text ) && strlen( (string) $ref ) <= 300 ) {
					$cells[ (string) $ref ] = $text;
				}
			}

			return $cells;
		}
	}
}
