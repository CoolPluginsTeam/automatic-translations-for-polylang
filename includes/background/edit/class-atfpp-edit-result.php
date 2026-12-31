<?php
/**
 * The result of a translation popup of the editor: the page data that Update Content puts into the editor.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Edit_Result' ) ) {
	/**
	 * Takes the translations of a session and the cells that the user edited, checks the cells like machine texts, and builds the data of
	 * the page with the code of the queue writer. Nothing of the page is written: the editor puts the data in and the user saves.
	 */
	final class ATFPP_Edit_Result {

		/**
		 * Build the result of a session.
		 *
		 * @param string $token   The token of the session.
		 * @param int    $user_id The user.
		 * @param array  $edits   The cells that the user edited: text by ref. An empty text takes the translation of the row away.
		 * @return array|WP_Error `title`, `excerpt`, `slug`, `content` (for Elementor `elements`, the JSON of the element tree), `meta` (the
		 *                        custom field values for the live fill, by key), `missing` (refs that keep their source text) and `counts`;
		 *                        or an error whose data has `status` and, for a bad cell, `refs`.
		 */
		public static function build( $token, $user_id, array $edits ) {
			$session = ATFPP_Edit_Session::get( $token, $user_id );

			if ( null === $session ) {
				return self::error( 'atfpp_edit_session_gone', __( 'This translation session has ended. Please start the translation again.', 'automatic-translations-for-polylang' ), 410 );
			}

			$loaded = ATFPP_Edit_Batch::load( $session );

			if ( is_wp_error( $loaded ) ) {
				return $loaded;
			}

			$target = get_post( (int) $session['target_id'] );

			if ( ! $target instanceof WP_Post || ! current_user_can( 'edit_post', $target->ID ) || ! current_user_can( 'edit_post', $loaded['post']->ID ) ) {
				return self::error( 'rest_forbidden', __( 'You are not allowed to translate this page.', 'automatic-translations-for-polylang' ), 403 );
			}

			$translations = (array) $session['t'];
			$unknown      = array();
			$too_long     = array();

			foreach ( $edits as $ref => $text ) {
				$ref = (string) $ref;

				if ( ! isset( $loaded['segments'][ $ref ] ) ) {
					$unknown[] = $ref;
				} elseif ( mb_strlen( (string) $text, 'UTF-8' ) > ATFPP_Edit_Batch::MAX_CELL_CHARS ) {
					$too_long[] = $ref;
				} elseif ( '' === trim( (string) $text ) ) {
					unset( $translations[ $ref ] );
				} else {
					$translations[ $ref ] = (string) $text;
				}
			}

			if ( ! empty( $unknown ) ) {
				return self::error( 'atfpp_edit_unknown_ref', __( 'One of the texts does not belong to this translation.', 'automatic-translations-for-polylang' ), 400, $unknown );
			}

			if ( ! empty( $too_long ) ) {
				return self::error( 'atfpp_edit_text_too_long', __( 'One of the texts is too long.', 'automatic-translations-for-polylang' ), 413, $too_long );
			}

			$engine = ATFPP_Segment_Engine::apply( $loaded['post'], $loaded['payload']['engine'], $translations );
			$fields = is_wp_error( $engine ) ? $engine : ATFPP_Segmenter_Fields::apply( $loaded['post'], $loaded['payload']['fields'], $translations );

			if ( is_wp_error( $engine ) || is_wp_error( $fields ) ) {
				return self::error( 'atfpp_edit_source_changed', __( 'The original page was changed after the translation started. Please start the translation again.', 'automatic-translations-for-polylang' ), 409 );
			}

			$missing = array_values( array_unique( array_merge( (array) $engine['missing'], (array) $fields['missing'] ) ) );

			// An edited cell whose tags or placeholders do not fit is refused and named. A machine text that does not fit keeps the source text.
			$bad_cells = array();

			foreach ( $missing as $ref ) {
				if ( isset( $edits[ $ref ] ) && '' !== trim( (string) $edits[ $ref ] ) ) {
					$bad_cells[] = (string) $ref;
				}
			}

			if ( ! empty( $bad_cells ) ) {
				$cell_msg = __( 'One of the edited texts has tags or placeholders that do not fit. Please check it.', 'automatic-translations-for-polylang' );

				self::record_failure( $session, $loaded, 'quality_placeholder_mismatch', $cell_msg );

				return self::error( 'atfpp_edit_cell_invalid', $cell_msg, 400, $bad_cells );
			}

			$applied = (int) $engine['applied'] + (int) $fields['applied'];

			if ( $applied < 1 ) {
				$nothing_msg = __( 'No line was translated. Nothing was changed.', 'automatic-translations-for-polylang' );

				self::record_failure( $session, $loaded, 'writer_nothing_translated', $nothing_msg );

				return self::error( 'atfpp_nothing_translated', $nothing_msg, 400 );
			}

			$data = ATFPP_Translation_Writer::build_post_data(
				array(
					'engine_result' => $engine,
					'fields_result' => $fields,
					'source_id'     => (int) $session['source_id'],
					'mode'          => (string) $session['mode'],
					'builder'       => (string) $loaded['payload']['builder'],
				)
			);

			// The links to other pages of the site are pointed at the translations of those pages.
			$data = self::map_links( $data, (string) $session['target_lang'], (string) $session['source_lang'] );

			// What is written when the user saves the page (the ledger and the dashboard totals) waits in a record on the target.
			ATFPP_Edit_Tracking::stage( $session, $loaded['segments'], $translations, $missing, $data, (string) $loaded['payload']['builder'] );

			$answer = array(
				'title'   => isset( $data['post_title'] ) ? $data['post_title'] : '',
				'excerpt' => isset( $data['post_excerpt'] ) ? $data['post_excerpt'] : '',
				'slug'    => isset( $data['post_name'] ) ? $data['post_name'] : '',
				'content' => '',
				'meta'    => isset( $data['post_meta_fields'] ) ? $data['post_meta_fields'] : array(),
			);

			if ( ATFPP_Editor_Detector::ELEMENTOR === (string) $loaded['payload']['builder'] ) {
				$answer['elements'] = isset( $data['meta_fields']['_elementor_data'] ) ? $data['meta_fields']['_elementor_data'] : '';
			} else {
				$answer['content'] = isset( $data['post_content'] ) ? $data['post_content'] : '';
			}

			$answer['missing'] = $missing;
			$answer['counts']  = array(
				'applied' => $applied,
				'missing' => count( $missing ),
			);

			return $answer;
		}

		/**
		 * Count a refused result in the shared statistics.
		 *
		 * @param array  $session The session.
		 * @param array  $loaded  The result of ATFPP_Edit_Batch::load().
		 * @param string $code    The canonical error code.
		 * @param string $message The message of the error.
		 * @return void
		 */
		private static function record_failure( array $session, array $loaded, $code, $message ) {
			if ( ! is_callable( array( 'Atfp_Dashboard', 'record_event' ) ) ) {
				return;
			}

			Atfp_Dashboard::record_event(
				array(
					'provider'        => (string) $session['provider'],
					'mode'            => 'single-page',
					'editor'          => (string) $loaded['payload']['builder'],
					'object_type'     => (string) get_post_type( (int) $session['source_id'] ),
					'source_language' => (string) $session['source_lang'],
					'target_language' => (string) $session['target_lang'],
					'result'          => 'failed',
					'error_code'      => $code,
					'error_location'  => 'ATFPP_Edit_Result::build',
					'error_message'   => $message,
				)
			);
		}

		/**
		 * Point the links to other pages of the site, in the content and in the Elementor data, at the translations of those pages.
		 *
		 * @param array  $data   The data of ATFPP_Translation_Writer::build_post_data().
		 * @param string $target Language slug of the translation.
		 * @param string $source Language slug of the source.
		 * @return array
		 */
		private static function map_links( array $data, $target, $source ) {
			if ( '' === $target || '' === $source || $target === $source ) {
				return $data;
			}

			if ( isset( $data['post_content'] ) && is_string( $data['post_content'] ) && '' !== $data['post_content'] ) {
				$data['post_content'] = ATFP_Helper::replace_links_with_translations( $data['post_content'], $target, $source );
			}

			if ( isset( $data['meta_fields']['_elementor_data'] ) && is_string( $data['meta_fields']['_elementor_data'] ) && '' !== $data['meta_fields']['_elementor_data'] ) {
				$data['meta_fields']['_elementor_data'] = ATFP_Helper::replace_links_with_translations( $data['meta_fields']['_elementor_data'], $target, $source );
			}

			return $data;
		}

		/**
		 * An error that the REST layer can answer.
		 *
		 * @param string   $code    The error code.
		 * @param string   $message The message for the user.
		 * @param int      $status  The HTTP status.
		 * @param string[] $refs    The refs of the cells that caused it.
		 * @return WP_Error
		 */
		private static function error( $code, $message, $status, array $refs = array() ) {
			$data = array( 'status' => (int) $status );

			if ( ! empty( $refs ) ) {
				$data['refs'] = $refs;
			}

			return new WP_Error( $code, $message, $data );
		}
	}
}
