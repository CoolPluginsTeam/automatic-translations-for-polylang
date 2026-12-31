<?php
/**
 * The work of the translation popup of the editor: the rows of a page and the translations that the browser sends.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Edit_Batch' ) ) {
	/**
	 * Uses the engine of the queue (the segmenters) without a job. Nothing of the page is written here. The rows of a page are never
	 * stored in the session: every call reads the source page again.
	 */
	final class ATFPP_Edit_Batch {

		/**
		 * Safety limits against abuse. They are high on purpose: a single page is always translated in the popup.
		 */
		const MAX_ROWS        = 20000;
		const MAX_CELL_CHARS  = 100000;
		const MAX_TOTAL_CHARS = 5000000;

		/**
		 * Most refs that one call looks at.
		 */
		const MAX_REFS = 500;

		/**
		 * Read the source page, make the session and give the rows.
		 *
		 * @param array $args `user`, `source_id`, `target_id`, `source_lang`, `target_lang` and `provider` (a browser provider of the queue).
		 * @return array|WP_Error `token`, `rows` and `counts`, or an error whose data has `status`.
		 */
		public static function start( array $args ) {
			$post = get_post( (int) $args['source_id'] );

			if ( ! $post instanceof WP_Post || 'trash' === $post->post_status ) {
				return self::error( 'atfpp_post_not_found', __( 'The original page could not be found.', 'automatic-translations-for-polylang' ), 404 );
			}

			$payload = self::read_source( $post );

			if ( is_wp_error( $payload ) ) {
				return $payload;
			}

			$segments = ATFPP_Page_Source::segment_map( $payload );
			$checked  = self::check_size( $segments );

			if ( is_wp_error( $checked ) ) {
				return $checked;
			}

			$token = ATFPP_Edit_Session::create(
				array(
					'user'        => (int) $args['user'],
					'source_id'   => (int) $args['source_id'],
					'target_id'   => (int) $args['target_id'],
					'source_lang' => (string) $args['source_lang'],
					'target_lang' => (string) $args['target_lang'],
					'provider'    => (string) $args['provider'],
					'runner'      => 'browser',
					'mode'        => 'new',
					'modified'    => (string) $post->post_modified_gmt,
					't'           => array(),
				)
			);

			$rows = array();

			foreach ( $segments as $ref => $segment ) {
				$ref = (string) $ref;

				$rows[] = array(
					'ref'         => $ref,
					'field'       => ATFPP_Ledger::field_for_ref( $ref ),
					'type'        => isset( $segment['type'] ) ? (string) $segment['type'] : 'text',
					'label'       => isset( $segment['label'] ) && '' !== (string) $segment['label'] ? (string) $segment['label'] : $ref,
					'source'      => isset( $segment['source'] ) ? (string) $segment['source'] : (string) $segment['text'],
					'text'        => (string) $segment['text'],
					'translation' => '',
					'from'        => '',
				);
			}

			return array(
				'token'  => $token,
				'rows'   => $rows,
				'counts' => array(
					'rows' => count( $rows ),
				),
			);
		}

		/**
		 * Read the source page into its lines with the shared reader (ATFPP_Page_Source) and give its errors a status.
		 *
		 * @param WP_Post $post The source page.
		 * @return array|WP_Error `builder`, `engine` and `fields`, or an error with a status.
		 */
		private static function read_source( WP_Post $post ) {
			$read = ATFPP_Page_Source::read( $post );

			if ( ! is_wp_error( $read ) ) {
				return $read;
			}

			if ( 'atfpp_ref_collision' === $read->get_error_code() ) {
				return self::error( 'atfpp_ref_collision', __( 'This page can not be translated here because two of its texts have the same name.', 'automatic-translations-for-polylang' ), 400 );
			}

			return self::error( $read->get_error_code(), $read->get_error_message(), 400 );
		}

		/**
		 * The lines of a translation that do not fit the page (a placeholder is missing or out of order), found by the shared trial apply.
		 *
		 * @param WP_Post $post         The source page.
		 * @param array   $payload      The payload (`engine` and `fields`).
		 * @param array   $translations Translated text by ref.
		 * @return string[]|WP_Error The refs, or a 409 error when the page changed.
		 */
		private static function find_invalid( WP_Post $post, array $payload, array $translations ) {
			$bad = ATFPP_Page_Source::invalid_refs( $post, $payload, $translations );

			if ( is_wp_error( $bad ) ) {
				return self::error( 'atfpp_edit_source_changed', __( 'The original page was changed while the translation was starting. Please start again.', 'automatic-translations-for-polylang' ), 409 );
			}

			return $bad;
		}

		/**
		 * Take the cells that a browser provider translated in the modal. The refs and the placeholders are checked like a machine text.
		 *
		 * @param string $token        The token of the session.
		 * @param int    $user_id      The user.
		 * @param array  $translations Text by ref.
		 * @return array|WP_Error `translations` (the lines that are good now), `invalid` and `unknown` (lists of refs) and `counts`.
		 */
		public static function accept( $token, $user_id, array $translations ) {
			$session = ATFPP_Edit_Session::get( $token, $user_id );

			if ( null === $session ) {
				return self::gone();
			}

			$loaded = self::load( $session );

			if ( is_wp_error( $loaded ) ) {
				return $loaded;
			}

			$new     = array();
			$unknown = array();

			foreach ( $translations as $ref => $text ) {
				$ref = (string) $ref;

				if ( ! isset( $loaded['segments'][ $ref ] ) ) {
					$unknown[] = $ref;
				} elseif ( is_string( $text ) && '' !== trim( $text ) && mb_strlen( $text, 'UTF-8' ) <= self::MAX_CELL_CHARS && ! isset( $session['t'][ $ref ] ) ) {
					$new[ $ref ] = $text;
				}
			}

			$merged = self::merge( $token, $user_id, $new, $loaded );

			if ( is_wp_error( $merged ) ) {
				return $merged;
			}

			return array(
				'translations' => self::kept( $new, $merged['session'] ),
				'invalid'      => $merged['invalid'],
				'unknown'      => $unknown,
				'counts'       => self::counts( $loaded['segments'], $merged['session'] ),
			);
		}

		/**
		 * Read the source page again for a call and check that it is the page that the session started with.
		 *
		 * @param array $session The session.
		 * @return array|WP_Error `post`, `payload` (the result of read_source()) and `segments`, or an error (409 when the page was saved since).
		 */
		public static function load( array $session ) {
			$post = get_post( (int) $session['source_id'] );

			if ( ! $post instanceof WP_Post || (string) $post->post_modified_gmt !== (string) $session['modified'] ) {
				return self::error( 'atfpp_edit_source_changed', __( 'The original page was changed after the translation started. Please start the translation again.', 'automatic-translations-for-polylang' ), 409 );
			}

			$payload = self::read_source( $post );

			if ( is_wp_error( $payload ) ) {
				return $payload;
			}

			return array(
				'post'     => $post,
				'payload'  => $payload,
				'segments' => ATFPP_Page_Source::segment_map( $payload ),
			);
		}

		/**
		 * Put new translations into the session, then drop those whose placeholders do not fit the page (a trial apply of the segmenters).
		 *
		 * @param string $token   The token of the session.
		 * @param int    $user_id The user.
		 * @param array  $added   Translation by ref; only refs of the page that have no translation yet are taken.
		 * @param array  $loaded  The result of load().
		 * @return array|WP_Error `session` (the saved one) and `invalid` (refs that were dropped), or an error.
		 */
		private static function merge( $token, $user_id, array $added, array $loaded ) {
			$invalid = array();

			$saved = ATFPP_Edit_Session::update(
				$token,
				$user_id,
				static function ( array $current ) use ( $added, $loaded, &$invalid ) {
					foreach ( $added as $ref => $text ) {
						if ( isset( $loaded['segments'][ $ref ] ) && ! isset( $current['t'][ $ref ] ) ) {
							$current['t'][ $ref ] = $text;
						}
					}

					$bad = self::find_invalid( $loaded['post'], $loaded['payload'], $current['t'] );

					if ( is_wp_error( $bad ) ) {
						return $bad;
					}

					foreach ( $bad as $ref ) {
						if ( isset( $added[ $ref ] ) ) {
							$invalid[] = $ref;
							unset( $current['t'][ $ref ] );
						}
					}

					return $current;
				}
			);

			if ( null === $saved ) {
				return self::gone();
			}

			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			return array(
				'session' => $saved,
				'invalid' => $invalid,
			);
		}

		/**
		 * The new translations that are in the saved session.
		 *
		 * @param array $added   Translation by ref that was asked.
		 * @param array $session The saved session.
		 * @return array Translation by ref.
		 */
		private static function kept( array $added, array $session ) {
			$kept = array();

			foreach ( $added as $ref => $text ) {
				if ( isset( $session['t'][ $ref ] ) && $session['t'][ $ref ] === $text ) {
					$kept[ $ref ] = $text;
				}
			}

			return $kept;
		}

		/**
		 * The counters of a session.
		 *
		 * @param array[] $segments Segments by ref.
		 * @param array   $session  The session.
		 * @return array `rows`, `done` (rows that have a translation) and `open` (rows with a text and no translation).
		 */
		private static function counts( array $segments, array $session ) {
			$done = 0;
			$open = 0;

			foreach ( $segments as $ref => $segment ) {
				if ( isset( $session['t'][ $ref ] ) ) {
					++$done;
				} elseif ( '' !== trim( (string) $segment['text'] ) ) {
					++$open;
				}
			}

			return array(
				'rows' => count( $segments ),
				'done' => $done,
				'open' => $open,
			);
		}

		/**
		 * The error for a session that is not there any more.
		 *
		 * @return WP_Error
		 */
		private static function gone() {
			return self::error( 'atfpp_edit_session_gone', __( 'This translation session has ended. Please start the translation again.', 'automatic-translations-for-polylang' ), 410 );
		}

		/**
		 * Whether a page is inside the safety limits.
		 *
		 * @param array[] $segments Segments by ref.
		 * @return true|WP_Error
		 */
		private static function check_size( array $segments ) {
			if ( count( $segments ) > self::MAX_ROWS ) {
				return self::error( 'atfpp_edit_too_large', __( 'This page has more texts than the translation popup can take. Please contact support.', 'automatic-translations-for-polylang' ), 413 );
			}

			$total = 0;

			foreach ( $segments as $segment ) {
				$length = mb_strlen( (string) $segment['text'], 'UTF-8' );
				$total += $length;

				if ( $length > self::MAX_CELL_CHARS ) {
					return self::error( 'atfpp_edit_text_too_long', __( 'One text of this page is too long for the translation popup. Please contact support.', 'automatic-translations-for-polylang' ), 413 );
				}
			}

			if ( $total > self::MAX_TOTAL_CHARS ) {
				return self::error( 'atfpp_edit_too_large', __( 'This page has more text than the translation popup can take. Please contact support.', 'automatic-translations-for-polylang' ), 413 );
			}

			return true;
		}

		/**
		 * An error that the REST layer can answer.
		 *
		 * @param string $code    The error code.
		 * @param string $message The message for the user.
		 * @param int    $status  The HTTP status.
		 * @return WP_Error
		 */
		private static function error( $code, $message, $status ) {
			return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
		}
	}
}
