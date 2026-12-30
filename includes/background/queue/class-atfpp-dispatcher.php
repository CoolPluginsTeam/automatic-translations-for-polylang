<?php
/**
 * The steps of a job of the browser: read the page, take the lines that the tab translated, check them and write the translated page.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Dispatcher' ) ) {
	/**
	 * A job is translated by an open tab of the browser. The server does the work that needs the site, in three steps that the routes of
	 * ATFPP_Browser_Jobs call: browser_prepare() reads the page once and keeps its lines in `payload`, browser_merge() keeps the lines that the
	 * tab translated in `partial` (so a tab that is closed loses nothing), and browser_finish() checks the answers and writes the page
	 * through ATFPP_Translation_Writer.
	 *
	 * The job runs as the user who started it, with the rights that user has now.
	 */
	final class ATFPP_Dispatcher {

		/**
		 * The version of the shape of `payload`.
		 */
		const PAYLOAD_VERSION = 1;

		/**
		 * How many times a job is started again from the new content of its page.
		 */
		const MAX_RESTARTS = 1;

		/**
		 * The highest `round` of the state: round 0 is the first asking of the lines, round 1 asks the lines that are missing or invalid again.
		 */
		const MAX_ROUNDS = 2;

		/**
		 * Longest excerpt of a line in a warning, in characters (the editor notice cuts a line at 120).
		 */
		const EXCERPT_LENGTH = 120;

		/**
		 * The steps before the translation of a job: the reading of the page. Called by ATFPP_Browser_Jobs::claim() with a job that the
		 * user's tab has claimed.
		 *
		 * @param array $job The claimed job (`claim_token`, `created_by`, ...).
		 * @return array|null `segments` (the lines that still need a translation: `ref`, `text`, `label`), `done` (lines that have one) and
		 *                    `total`, or null when the job was closed (skipped, failed) or lost.
		 */
		public static function browser_prepare( array $job ) {
			try {
				$prepared = self::prepare_post_job( $job );

				if ( null === $prepared ) {
					return null;
				}

				list( , $payload, $state ) = $prepared;

				return self::open_lines( ATFPP_Page_Source::segment_map( $payload ), $state );
			} finally {
				ATFPP_Queue_Runs::refresh_counters( (int) $job['run_id'] );
			}
		}

		/**
		 * The lines of a job that still need a translation, and how many have one.
		 *
		 * @param array $segments Segments by ref.
		 * @param array $state    The translations.
		 * @return array `segments`, `done` and `total`.
		 */
		private static function open_lines( array $segments, array $state ) {
			$open  = array();
			$total = 0;

			foreach ( $segments as $ref => $segment ) {
				if ( '' === trim( (string) $segment['text'] ) ) {
					continue;
				}

				++$total;

				if ( ! isset( $state['t'][ $ref ] ) ) {
					$open[] = array(
						'ref'   => (string) $ref,
						'text'  => (string) $segment['text'],
						'label' => isset( $segment['label'] ) ? (string) $segment['label'] : (string) $ref,
					);
				}
			}

			return array(
				'segments' => $open,
				'done'     => $total - count( $open ),
				'total'    => $total,
			);
		}

		/**
		 * Put translations that the tab made into the saved state of a job.
		 *
		 * @param array $job          The claimed job.
		 * @param array $translations Translated text by ref.
		 * @return array|null The state after the merge, or null when the job was lost.
		 */
		public static function browser_merge( array $job, array $translations ) {
			$job_id  = (int) $job['job_id'];
			$token   = (string) $job['claim_token'];
			$payload = ATFPP_Queue_Table::read_payload( $job_id );

			if ( ! is_array( $payload ) || ! isset( $payload['v'] ) ) {
				return null;
			}

			$segments = ATFPP_Page_Source::segment_map( $payload );
			$state    = self::read_state( ATFPP_Queue_Table::read_partial( $job_id ) );

			foreach ( $translations as $ref => $text ) {
				if ( isset( $segments[ $ref ] ) && is_string( $text ) && '' !== trim( $text ) ) {
					// A line that the tab translated for the first time counts as characters that went to the translator.
					if ( ! isset( $state['t'][ (string) $ref ] ) ) {
						$state['chars'] += mb_strlen( (string) $segments[ $ref ]['text'], 'UTF-8' );
					}

					$state['t'][ (string) $ref ] = $text;
				}
			}

			if ( ! self::save( $job_id, $token, null, $state, false ) ) {
				return null;
			}

			return $state;
		}

		/**
		 * The last steps of a job after its lines came back: the lines that are missing or have wrong placeholders are listed when the tab
		 * may try them once more; otherwise the page is written with warnings and the job is closed. A page that changed meanwhile starts
		 * the job again.
		 *
		 * @param array $job       The claimed job.
		 * @param bool  $may_retry Whether the tab may translate the missing lines once more.
		 * @return array `status`: `retry` (`segments` to translate again), `restart` (the job waits for a tab again), `closed` (the job is
		 *               done, failed or skipped; read its row) or `lost`.
		 */
		public static function browser_finish( array $job, $may_retry ) {
			$job_id = (int) $job['job_id'];
			$token  = (string) $job['claim_token'];

			try {
				$payload = ATFPP_Queue_Table::read_payload( $job_id );
				$state   = self::read_state( ATFPP_Queue_Table::read_partial( $job_id ) );

				if ( ! is_array( $payload ) || ! isset( $payload['v'] ) ) {
					ATFPP_Queue_Table::fail( $job_id, $token, __( 'The saved lines of this translation were lost. Please try again.', 'automatic-translations-for-polylang' ) );

					return array( 'status' => 'closed' );
				}

				$post     = get_post( (int) $job['source_id'] );
				$segments = ATFPP_Page_Source::segment_map( $payload );

				if ( ! $post instanceof WP_Post ) {
					ATFPP_Queue_Table::skip( $job_id, $token, __( 'The page was deleted or moved to the trash.', 'automatic-translations-for-polylang' ) );

					return array( 'status' => 'closed' );
				}

				$bad = self::find_bad( $post, $payload, $segments, $state );

				if ( $may_retry && ( ! empty( $bad['absent'] ) || ! empty( $bad['invalid'] ) ) && ! empty( $state['t'] ) ) {
					foreach ( $bad['invalid'] as $ref ) {
						unset( $state['t'][ $ref ] );
					}

					$state['round'] = 1;

					if ( ! self::save( $job_id, $token, null, $state, false ) ) {
						return array( 'status' => 'lost' );
					}

					$lines = self::open_lines( $segments, $state );

					return array(
						'status'   => 'retry',
						'segments' => $lines['segments'],
					);
				}

				self::write( $job, $post, $payload, $state, $segments );

				$row = ATFPP_Queue_Table::get( $job_id );

				// The write found that the page changed and gave the job back: the tab starts again with the new lines.
				if ( is_array( $row ) && ATFPP_Queue_Table::STATE_BROWSER_WAIT === $row['state'] ) {
					return array( 'status' => 'restart' );
				}

				return array( 'status' => 'closed' );
			} finally {
				if ( (int) $job['run_id'] > 0 ) {
					ATFPP_Queue_Runs::refresh_counters( (int) $job['run_id'] );
				}
			}
		}

		/**
		 * Whether the user who started a job may still translate its page, with the same rights that queue/start asked for:
		 * `edit_post` on the page (and on its translation in the target language, when there is one) and `create_posts` of its post type.
		 * The rights are read with user_can(), so the answer does not depend on the user of the request.
		 *
		 * @param array   $job     The job (`created_by`).
		 * @param WP_Post $subject The page of the job.
		 * @return string The reason for the user when the job may not run, or an empty string.
		 */
		private static function owner_denied( array $job, WP_Post $subject ) {
			$user_id = isset( $job['created_by'] ) ? (int) $job['created_by'] : 0;

			if ( $user_id < 1 || ! get_userdata( $user_id ) instanceof WP_User ) {
				return __( 'The user who started this translation does not exist any more.', 'automatic-translations-for-polylang' );
			}

			$type = get_post_type_object( $subject->post_type );

			if ( null === $type || ! user_can( $user_id, 'edit_post', $subject->ID ) || ! user_can( $user_id, $type->cap->create_posts ) ) {
				return __( 'The user who started this translation is not allowed to edit this page any more.', 'automatic-translations-for-polylang' );
			}

			// The translation that is updated is a page of its own: the writer asks for the same right, so it is asked before the work is done.
			$target_id = function_exists( 'pll_get_post' ) && ! empty( $job['target_lang'] ) ? (int) pll_get_post( $subject->ID, (string) $job['target_lang'] ) : 0;

			if ( $target_id > 0 && ! user_can( $user_id, 'edit_post', $target_id ) ) {
				return __( 'The user who started this translation is not allowed to change the existing translation.', 'automatic-translations-for-polylang' );
			}

			return '';
		}

		/**
		 * The lines that are missing or that can not be put back into the page.
		 *
		 * @param WP_Post $post     The source page.
		 * @param array   $payload  The payload of the job.
		 * @param array   $segments Segments by ref.
		 * @param array   $state    The translations (`t`).
		 * @return array `absent` and `invalid`, lists of refs.
		 */
		private static function find_bad( WP_Post $post, array $payload, array $segments, array $state ) {
			$absent  = array();
			$invalid = array();

			foreach ( $segments as $ref => $segment ) {
				if ( '' !== trim( (string) $segment['text'] ) && ! isset( $state['t'][ $ref ] ) ) {
					$absent[] = (string) $ref;
				}
			}

			$bad = ATFPP_Page_Source::invalid_refs( $post, $payload, $state['t'] );

			if ( ! is_wp_error( $bad ) ) {
				foreach ( $bad as $ref ) {
					if ( isset( $segments[ $ref ] ) ) {
						$invalid[] = (string) $ref;
					}
				}
			}

			return array(
				'absent'  => $absent,
				'invalid' => array_values( array_unique( $invalid ) ),
			);
		}

		/**
		 * The warnings of a job: one entry for every line that stays in the source language.
		 *
		 * @param string[] $refs         The refs that the segmenters list as missing.
		 * @param array    $segments     Segments by ref.
		 * @param array    $translations Translation by ref.
		 * @return array[] Each has `ref`, `label`, `excerpt` (the text without tags, 120 characters) and `reason` (`missing` or `invalid`).
		 */
		private static function build_warnings( array $refs, array $segments, array $translations ) {
			$warnings = array();

			foreach ( $refs as $ref ) {
				$ref     = (string) $ref;
				$segment = isset( $segments[ $ref ] ) ? $segments[ $ref ] : array();
				$plain   = self::collapse_spaces( wp_strip_all_tags( isset( $segment['text'] ) ? (string) $segment['text'] : '' ) );

				$warnings[] = array(
					'ref'     => $ref,
					'label'   => isset( $segment['label'] ) && '' !== (string) $segment['label'] ? (string) $segment['label'] : $ref,
					'excerpt' => mb_substr( $plain, 0, self::EXCERPT_LENGTH, 'UTF-8' ),
					'reason'  => isset( $translations[ $ref ] ) ? 'invalid' : 'missing',
				);
			}

			return $warnings;
		}

		/**
		 * The last steps: apply the translations to the page, write the translated page, close the job.
		 *
		 * @param array   $job      The claimed job.
		 * @param WP_Post $post     The source page.
		 * @param array   $payload  The payload of the job.
		 * @param array   $state    The translations (`t`).
		 * @param array   $segments Segments by ref.
		 * @return void
		 */
		private static function write( array $job, WP_Post $post, array $payload, array $state, array $segments ) {
			$job_id = (int) $job['job_id'];
			$token  = (string) $job['claim_token'];
			$denied = self::owner_denied( $job, $post );

			// The rights of the user who started the job are checked again just before the write.
			if ( '' !== $denied ) {
				ATFPP_Queue_Table::fail( $job_id, $token, $denied );

				return;
			}

			// Nothing is written after a cancel: the state `writing` can not be set on a job in `cancelling`.
			if ( ! ATFPP_Queue_Table::edit_if_claimed( $job_id, $token, array( 'state' => ATFPP_Queue_Table::STATE_WRITING ) ) ) {
				self::lost( $job_id, $token );

				return;
			}

			// The page may have been edited while it was translated: read it again.
			clean_post_cache( $post->ID );
			$post = get_post( $post->ID );

			if ( ! $post instanceof WP_Post || 'trash' === $post->post_status ) {
				ATFPP_Queue_Table::skip( $job_id, $token, __( 'The page was deleted or moved to the trash.', 'automatic-translations-for-polylang' ) );

				return;
			}

			// The lines whose bold or italic tag the translation lost are counted for this write only.
			ATFPP_Html_Units::take_lost_emphasis();

			$engine = ATFPP_Segment_Engine::apply( $post, $payload['engine'], $state['t'] );
			$fields = is_wp_error( $engine ) ? $engine : ATFPP_Segmenter_Fields::apply( $post, $payload['fields'], $state['t'] );
			$styles = ATFPP_Html_Units::take_lost_emphasis();

			foreach ( array( $engine, $fields ) as $applied ) {
				if ( is_wp_error( $applied ) && 'atfpp_source_changed' === $applied->get_error_code() ) {
					$fresh = self::restart( $job_id, $token, $post, $payload, $state );

					// The job waits for a tab again with the lines that did not change.
					if ( null !== $fresh ) {
						self::settle( ATFPP_Queue_Table::release_browser( $job_id, $token ), $job_id, $token );
					}

					return;
				}

				if ( is_wp_error( $applied ) ) {
					self::close_on_build_error( $job_id, $token, $applied );

					return;
				}
			}

			self::clear_leftover( $job );

			self::bank_work_time( $state );

			$warnings = self::build_warnings( array_values( array_unique( array_merge( (array) $engine['missing'], (array) $fields['missing'] ) ) ), $segments, $state['t'] );

			// A translated line that lost its bold or italic tag is written as translated, with a warning to check its styling.
			foreach ( array_unique( $styles ) as $line ) {
				$warnings[] = array(
					'ref'     => '',
					'label'   => __( 'Bold or italic lost', 'automatic-translations-for-polylang' ),
					'excerpt' => mb_substr( self::collapse_spaces( wp_strip_all_tags( html_entity_decode( (string) $line, ENT_QUOTES, 'UTF-8' ) ) ), 0, self::EXCERPT_LENGTH, 'UTF-8' ),
					'reason'  => 'format',
				);
			}

			$result = ATFPP_Translation_Writer::write(
				array(
					'job_id'        => $job_id,
					'warnings'      => $warnings,
					'source_id'     => $post->ID,
					'source_lang'   => (string) $job['source_lang'],
					'target_lang'   => (string) $job['target_lang'],
					'builder'       => (string) $payload['builder'],
					'engine_result' => $engine,
					'fields_result' => $fields,
					'segments'      => array_values( $segments ),
					'translations'  => $state['t'],
					'origin'        => 'browser',
					'provider'      => (string) $job['provider'],
					'model'         => (string) $job['model'],
					'time_taken'    => (int) $state['secs'],
				)
			);

			if ( is_wp_error( $result ) ) {
				self::handle_write_error( $job, $result );

				return;
			}

			ATFPP_Queue_Table::finish(
				$job_id,
				$token,
				empty( $warnings ) ? ATFPP_Queue_Table::STATE_DONE : ATFPP_Queue_Table::STATE_DONE_WARN,
				array(
					'target_id'     => (int) $result['target_id'],
					'warnings'      => $warnings,
					'segments_done' => count( $state['t'] ),
				)
			);
		}

		/**
		 * Collapse runs of Unicode and ASCII whitespace to a single space and trim.
		 *
		 * @param string $text Input text.
		 * @return string
		 */
		private static function collapse_spaces( $text ) {
			if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
				return '';
			}
			$text = str_replace( array( "\u{0085}", "\u{00A0}", "\u{1680}", "\u{180E}", "\u{2000}", "\u{2001}", "\u{2002}", "\u{2003}", "\u{2004}", "\u{2005}", "\u{2006}", "\u{2007}", "\u{2008}", "\u{2009}", "\u{200A}", "\u{2028}", "\u{2029}", "\u{202F}", "\u{205F}", "\u{3000}" ), ' ', $text );
			$ws   = " \t\n\r\f\x0B";
			$len  = strlen( $text );
			$out  = '';
			$pos  = 0;
			while ( $pos < $len ) {
				$run = strcspn( $text, $ws, $pos );
				if ( $run > 0 ) {
					$out .= substr( $text, $pos, $run );
					$pos += $run;
				}
				if ( $pos < $len ) {
					$out .= ' ';
					$pos += strspn( $text, $ws, $pos );
				}
			}
			return trim( $out, ' ' );
		}

		/**
		 * The first steps of a job: the user and the right to edit, the page, and the payload (made now, or read from the job; a page
		 * that changed since starts the job again). The job is closed here when it can not go on.
		 *
		 * @param array $job The claimed job.
		 * @return array|null `WP_Post`, the payload and the state, or null when the job was closed or lost.
		 */
		private static function prepare_post_job( array $job ) {
			$job_id = (int) $job['job_id'];
			$token  = (string) $job['claim_token'];

			if ( 'new' !== $job['mode'] ) {
				ATFPP_Queue_Table::fail( $job_id, $token, __( 'This kind of translation can not run in the background yet.', 'automatic-translations-for-polylang' ) );

				return null;
			}

			// The job runs with the rights of the user who started it, as they are now.
			$user = (int) $job['created_by'] > 0 ? get_userdata( (int) $job['created_by'] ) : false;

			if ( ! $user instanceof WP_User ) {
				ATFPP_Queue_Table::fail( $job_id, $token, __( 'The user who started this translation does not exist any more.', 'automatic-translations-for-polylang' ) );

				return null;
			}

			wp_set_current_user( $user->ID );

			$post = get_post( (int) $job['source_id'] );

			if ( ! $post instanceof WP_Post || 'trash' === $post->post_status ) {
				ATFPP_Queue_Table::skip( $job_id, $token, __( 'The page was deleted or moved to the trash.', 'automatic-translations-for-polylang' ) );

				return null;
			}

			$denied = self::owner_denied( $job, $post );

			if ( '' !== $denied ) {
				ATFPP_Queue_Table::fail( $job_id, $token, $denied );

				return null;
			}

			$payload = ATFPP_Queue_Table::read_payload( $job_id );
			$state   = self::read_state( ATFPP_Queue_Table::read_partial( $job_id ) );

			if ( ! is_array( $payload ) || ! isset( $payload['v'], $payload['engine'], $payload['fields'] ) ) {
				$payload = self::build_payload( $post, 0 );

				if ( is_wp_error( $payload ) ) {
					self::close_on_build_error( $job_id, $token, $payload );

					return null;
				}

				$state = self::new_state();

				if ( ! self::save( $job_id, $token, $payload, $state, true ) ) {
					self::lost( $job_id, $token );

					return null;
				}
			} elseif ( (string) $payload['modified'] !== (string) $post->post_modified_gmt ) {
				$fresh = self::restart( $job_id, $token, $post, $payload, $state );

				if ( null === $fresh ) {
					return null;
				}

				list( $payload, $state ) = $fresh;
			} elseif ( ! ATFPP_Queue_Table::edit_if_claimed( $job_id, $token, array() ) ) {
				self::lost( $job_id, $token );

				return null;
			}

			return array( $post, $payload, $state );
		}

		/**
		 * Remove the unfinished draft of an earlier try of this same job. A worker that died after the target was made leaves a
		 * draft with the meta of the writer (the id of the job); without this the next try would stop with "already translated"
		 * and the draft would stay for ever. Only a draft that carries this job's id is removed, a translation of the user never.
		 *
		 * @param array $job The claimed job.
		 * @return void
		 */
		private static function clear_leftover( array $job ) {
			if ( ! function_exists( 'pll_get_post' ) ) {
				return;
			}

			$target_id = (int) pll_get_post( (int) $job['source_id'], (string) $job['target_lang'] );

			if ( $target_id < 1 || 'draft' !== get_post_status( $target_id ) || (int) get_post_meta( $target_id, ATFPP_Translation_Writer::PENDING_META, true ) !== (int) $job['job_id'] ) {
				return;
			}

			ATFPP_Ledger::forget_target( $target_id );
			wp_delete_post( $target_id, true );
		}

		/**
		 * Start a job again from the new content of its page. The lines that did not change keep their translation, the
		 * edited lines are asked again. A second change makes the job `failed` and clears what it has.
		 *
		 * @param int     $job_id  The job.
		 * @param string  $token   The claim token.
		 * @param WP_Post $post    The page, as it is now.
		 * @param array   $payload The payload that was made from the old content.
		 * @param array   $state   The translations that were made from the old content.
		 * @return array|null The new payload and state, or null when the job was closed.
		 */
		private static function restart( $job_id, $token, WP_Post $post, array $payload, array $state ) {
			$restarts = isset( $payload['restarts'] ) ? (int) $payload['restarts'] : 0;

			if ( $restarts >= self::MAX_RESTARTS ) {
				ATFPP_Queue_Table::edit_if_claimed(
					$job_id,
					$token,
					array(
						'payload' => null,
						'partial' => null,
					)
				);
				self::settle( ATFPP_Queue_Table::fail( $job_id, $token, __( 'The page kept changing while it was translated. Try again in a little while.', 'automatic-translations-for-polylang' ) ), $job_id, $token );

				return null;
			}

			$fresh = self::build_payload( $post, $restarts + 1 );

			if ( is_wp_error( $fresh ) ) {
				self::close_on_build_error( $job_id, $token, $fresh );

				return null;
			}

			$by_source = array();

			foreach ( ATFPP_Page_Source::segment_map( $payload ) as $ref => $segment ) {
				if ( isset( $state['t'][ $ref ], $segment['source'] ) ) {
					$by_source[ (string) $segment['source'] ] = $state['t'][ $ref ];
				}
			}

			self::bank_work_time( $state );
			$kept         = self::new_state();
			$kept['secs'] = (int) $state['secs'];
			$kept['tick'] = time();

			foreach ( ATFPP_Page_Source::segment_map( $fresh ) as $ref => $segment ) {
				if ( isset( $segment['source'], $by_source[ (string) $segment['source'] ] ) ) {
					$kept['t'][ $ref ] = $by_source[ (string) $segment['source'] ];
				}
			}

			if ( ! self::save( $job_id, $token, $fresh, $kept, true ) ) {
				self::lost( $job_id, $token );

				return null;
			}

			return array( $fresh, $kept );
		}

		/**
		 * Read the segments of a page and make the payload of a job.
		 *
		 * @param WP_Post $post     The page.
		 * @param int     $restarts How many times the job was started again.
		 * @return array|WP_Error
		 */
		private static function build_payload( WP_Post $post, $restarts ) {
			$read = ATFPP_Page_Source::read( $post );

			if ( is_wp_error( $read ) ) {
				return 'atfpp_ref_collision' === $read->get_error_code()
					? new WP_Error( 'atfpp_ref_collision', __( 'The page can not be translated in the background because two of its texts have the same name.', 'automatic-translations-for-polylang' ) )
					: $read;
			}

			return array(
				'v'        => self::PAYLOAD_VERSION,
				'builder'  => $read['builder'],
				'modified' => (string) $post->post_modified_gmt,
				'restarts' => (int) $restarts,
				'engine'   => $read['engine'],
				'fields'   => $read['fields'],
			);
		}

		/**
		 * Add the seconds since the last tick to the worked time, then move the tick to now. A gap can be the whole run of a tab, so it
		 * counts up to six hours.
		 *
		 * @param array $state The job state.
		 * @return void
		 */
		private static function bank_work_time( array &$state ) {
			$now  = time();
			$tick = isset( $state['tick'] ) ? (int) $state['tick'] : 0;

			if ( $tick > 0 && $now > $tick && ( $now - $tick ) <= 6 * HOUR_IN_SECONDS ) {
				$state['secs'] = (int) $state['secs'] + ( $now - $tick );
			}

			$state['tick'] = $now;
		}

		/**
		 * The empty state of the translations of a job.
		 *
		 * @return array `t` (translation by ref), `round` (0 or 1: whether the missing lines are asked a second time), `chars` (the
		 *               characters that went to the translator), `secs` (the seconds already spent translating) and `tick` (the unix time
		 *               of the last bank, or 0).
		 */
		private static function new_state() {
			return array(
				't'     => array(),
				'round' => 0,
				'chars' => 0,
				'secs'  => 0,
				'tick'  => 0,
			);
		}

		/**
		 * The state from the decoded `partial` column.
		 *
		 * @param array $partial The column.
		 * @return array
		 */
		private static function read_state( array $partial ) {
			$state = self::new_state();

			if ( isset( $partial['t'] ) && is_array( $partial['t'] ) ) {
				foreach ( $partial['t'] as $ref => $translated ) {
					if ( is_scalar( $translated ) ) {
						$state['t'][ (string) $ref ] = (string) $translated;
					}
				}
			}

			$state['chars'] = isset( $partial['chars'] ) ? max( 0, (int) $partial['chars'] ) : 0;
			$state['secs']  = isset( $partial['secs'] ) ? max( 0, (int) $partial['secs'] ) : 0;
			$state['tick']  = isset( $partial['tick'] ) ? max( 0, (int) $partial['tick'] ) : 0;
			$state['round'] = isset( $partial['round'] ) ? max( 0, min( self::MAX_ROUNDS, (int) $partial['round'] ) ) : 0;

			return $state;
		}

		/**
		 * Save the payload (when given) and the translations. The job stays in `browser_run`.
		 *
		 * @param int        $job_id  The job.
		 * @param string     $token   The claim token.
		 * @param array|null $payload The payload to save, or null to leave it.
		 * @param array      $state   The translations. The worked seconds are banked into this array.
		 * @param bool       $counts  Whether the number of segments is written too (when the payload is new).
		 * @return bool True when the job still belongs to the tab.
		 */
		private static function save( $job_id, $token, $payload, array &$state, $counts ) {
			self::bank_work_time( $state );

			$args = array(
				'partial'       => $state,
				'segments_done' => count( $state['t'] ),
				// The characters that went to the translator.
				'char_count'    => (int) $state['chars'],
			);

			if ( null !== $payload ) {
				$args['payload'] = $payload;
			}

			if ( $counts && null !== $payload ) {
				$args['segment_count'] = count( ATFPP_Page_Source::segment_map( $payload ) );
			}

			return ATFPP_Queue_Table::edit_if_claimed( $job_id, $token, $args );
		}

		/**
		 * Settle a job after an error of the writer.
		 *
		 * @param array    $job   The claimed job.
		 * @param WP_Error $error The error of ATFPP_Translation_Writer::write().
		 * @return void
		 */
		private static function handle_write_error( array $job, WP_Error $error ) {
			$job_id  = (int) $job['job_id'];
			$token   = (string) $job['claim_token'];
			$code    = $error->get_error_code();
			$message = $error->get_error_message();
			$data    = $error->get_error_data();
			$loc     = 'ATFPP_Translation_Writer::write';

			if ( 'atfpp_target_exists' === $code ) {
				self::settle( ATFPP_Queue_Table::skip( $job_id, $token, __( 'Already translated.', 'automatic-translations-for-polylang' ), $code, $loc ), $job_id, $token );

				return;
			}

			// A target that was created before the error stays a draft. The job is closed with its id; a new attempt would
			// find a translation and stop with "already translated".
			if ( is_array( $data ) && ! empty( $data['target_id'] ) ) {
				ATFPP_Queue_Table::edit_if_claimed( $job_id, $token, array( 'target_id' => (int) $data['target_id'] ) );
			}

			if ( 'atfpp_nothing_translated' === $code ) {
				$message = __( 'No line could be translated. Nothing was saved. Check the translation provider and try again.', 'automatic-translations-for-polylang' );
			}

			// A job of the browser is not tried again by the server: the user sees the error and translates the page again.
			self::settle( ATFPP_Queue_Table::fail( $job_id, $token, $message, $code, $loc ), $job_id, $token );
		}

		/**
		 * Close a job whose page could not be read: an editor that is not supported is `skipped`, any other error is `failed`.
		 *
		 * @param int      $job_id The job.
		 * @param string   $token  The claim token.
		 * @param WP_Error $error  The error of the segment engine.
		 * @return void
		 */
		private static function close_on_build_error( $job_id, $token, WP_Error $error ) {
			$code = (string) $error->get_error_code();
			$loc  = 'ATFPP_Segment_Engine::build';

			if ( 'atfpp_builder_not_supported' === $code ) {
				self::settle( ATFPP_Queue_Table::skip( $job_id, $token, $error->get_error_message(), $code, $loc ), $job_id, $token );

				return;
			}

			self::settle( ATFPP_Queue_Table::fail( $job_id, $token, $error->get_error_message(), $code, $loc ), $job_id, $token );
		}

		/**
		 * Check the answer of a call that changes a job: false means the tab does not own the job any more.
		 *
		 * @param mixed  $changed What the call returned (false, or a value that is not false).
		 * @param int    $job_id  The job.
		 * @param string $token   The claim token.
		 * @return void
		 */
		private static function settle( $changed, $job_id, $token ) {
			if ( false === $changed ) {
				self::lost( $job_id, $token );
			}
		}

		/**
		 * The tab lost its job. When the job is `cancelling` (the Cancel button), it is closed as `cancelled`; in any other case
		 * another tab owns the job and this one stops without touching it.
		 *
		 * @param int    $job_id The job.
		 * @param string $token  The claim token.
		 * @return void
		 */
		private static function lost( $job_id, $token ) {
			$row = ATFPP_Queue_Table::get( $job_id );

			if ( is_array( $row ) && ATFPP_Queue_Table::STATE_CANCELLING === $row['state'] && (string) $row['claim_token'] === (string) $token ) {
				ATFPP_Queue_Table::finish( $job_id, $token, ATFPP_Queue_Table::STATE_CANCELLED );
			}
		}
	}
}
