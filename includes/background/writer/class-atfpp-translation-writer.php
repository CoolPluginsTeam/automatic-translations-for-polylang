<?php
/**
 * Writes a translated post: the one place where a translation of the background engine becomes a target post.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Translation_Writer' ) ) {
	/**
	 * Takes what the segmenters gave back and creates the target post, through the clone code the plugin already has
	 * (ATFPP_Posts_Clone::copy_post(): Polylang link, taxonomies, metas, hooks, Elementor data), and then writes the ledger and
	 * the dashboard statistics.
	 *
	 * Rules:
	 * - A NEW target is created as a draft and gets the status of the option `atfp_bulk_post_status` as the LAST step,
	 *   after everything was written, so a write that fails in the middle never leaves a half-translated page live.
	 * - The content is the structure of the source with the translated text. A user with the capability `unfiltered_html`
	 *   gets it as it is, any other user gets wp_kses_post(), as WordPress does when it saves a post.
	 * - When no line was translated nothing is written (an error is returned).
	 * - Nothing is printed. A `wp_die()` of any code that runs during the write becomes a WP_Error.
	 *
	 * The caller (the worker) sets the current user and has already compared the content hash of the source (the
	 * segmenters do that in apply()).
	 */
	final class ATFPP_Translation_Writer {

		/**
		 * Post meta on a new target that a queue job made and has not finished: its value is the job id.
		 */
		const PENDING_META = '_atfpp_job_pending';

		/**
		 * Post meta on a target: the lines that stayed in the source language, as a JSON list (`ref`, `label`, `excerpt`, `reason`). It
		 * is replaced by every write and removed when a write has no warning.
		 */
		const WARNINGS_META = '_atfpp_translation_warnings';

		/**
		 * The clone object for posts, made once per request.
		 *
		 * @var ATFPP_Posts_Clone|null
		 */
		private static $post_clone = null;

		/**
		 * Write a translated post.
		 *
		 * The job is an array with:
		 * - `source_id`, `source_lang`, `target_lang`: the source post and the Polylang language slugs.
		 * - `builder`: `block` or `elementor` (the `builder` of the extract set).
		 * - `engine_result`: the result of ATFPP_Segment_Engine::apply() (`content`, or `elements` for Elementor, `applied`, `missing`).
		 * - `fields_result`: the result of ATFPP_Segmenter_Fields::apply() (`post`, `meta`, `applied`, `missing`).
		 * - `segments`: the segments that were translated (`ref`, `source`, `text`), `translations`: translated text by ref.
		 * - `origin` (`ai` or `browser`), `provider`, `model` (all optional).
		 * - `job_id` (optional): the queue job. A new target of a job carries the meta PENDING_META until the write is finished.
		 * - `warnings` (optional): the lines that stay in the source language (`ref`, `label`, `excerpt`, `reason`). They are saved in the
		 *   meta WARNINGS_META of the target; a write with none removes the meta.
		 *
		 * @param array $job The job.
		 * @return array|WP_Error `target_id`, `created` (bool), `status`, `edit_link`, `permalink`, `applied`, `missing` (refs) and
		 *                        `ledger_rows`, or an error. An error after the target was created has `target_id` in its data and a
		 *                        new post stays a draft.
		 */
		public static function write( array $job ) {
			global $wpdb;

			$job = self::check_job( $job );

			if ( is_wp_error( $job ) ) {
				return $job;
			}

			// Serialize concurrent target writes for the same source post so Polylang translation groups cannot overwrite each other.
			$lock_name = 'atfpp_w_' . substr( hash( 'sha256', 'post|' . $job['source_id'] ), 0, 32 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock is not data.
			$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock_name, 15 ) );

			ATFPP_Translation_Context::enter( ATFPP_Translation_Context::BULK );
			ATFPP_Translation_Context::enter( ATFPP_Translation_Context::WRITING );
			ATFPP_Translation_Context::enter( ATFPP_Translation_Context::TRUSTED_CONTENT );

			try {
				$result = self::guarded(
					static function () use ( $job ) {
						return self::run( $job );
					},
					$job
				);
			} finally {
				ATFPP_Translation_Context::leave( ATFPP_Translation_Context::TRUSTED_CONTENT );
				ATFPP_Translation_Context::leave( ATFPP_Translation_Context::WRITING );
				ATFPP_Translation_Context::leave( ATFPP_Translation_Context::BULK );

				if ( '1' === (string) $got ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock is not data.
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) );
				}
			}

			return $result;
		}

		/**
		 * Check the job and fill the defaults.
		 *
		 * @param array $job The job.
		 * @return array|WP_Error The job, or an error.
		 */
		private static function check_job( array $job ) {
			$job = array_merge(
				array(
					'source_id'     => 0,
					'source_lang'   => '',
					'target_lang'   => '',
					'builder'       => '',
					'engine_result' => array(),
					'fields_result' => array(),
					'segments'      => array(),
					'translations'  => array(),
					'origin'        => 'browser',
					'provider'      => '',
					'model'         => '',
					'job_id'        => 0,
					'warnings'      => array(),
				),
				$job
			);

			$job['job_id']      = absint( $job['job_id'] );
			$job['source_id']   = absint( $job['source_id'] );
			$job['source_lang'] = strtolower( trim( (string) $job['source_lang'] ) );
			$job['target_lang'] = strtolower( trim( (string) $job['target_lang'] ) );

			if ( $job['source_id'] < 1 || ! get_post( $job['source_id'] ) instanceof WP_Post ) {
				return new WP_Error( 'atfpp_post_missing', __( 'The post could not be found.', 'automatic-translations-for-polylang' ) );
			}

			if ( '' === $job['source_lang'] || '' === $job['target_lang'] || $job['source_lang'] === $job['target_lang'] ) {
				return new WP_Error( 'atfpp_writer_language', __( 'The source and the target language are not valid.', 'automatic-translations-for-polylang' ) );
			}

			if ( ! in_array( $job['builder'], array( ATFPP_Editor_Detector::BLOCK, ATFPP_Editor_Detector::ELEMENTOR ), true ) ) {
				return new WP_Error( 'atfpp_builder_not_supported', __( 'Background translation can not read the editor of this page yet.', 'automatic-translations-for-polylang' ) );
			}

			foreach ( array( 'engine_result', 'fields_result', 'segments', 'translations' ) as $key ) {
				$job[ $key ] = is_array( $job[ $key ] ) ? $job[ $key ] : array();
			}

			return $job;
		}

		/**
		 * The whole write, inside the safety net.
		 *
		 * @param array $job The checked job.
		 * @return array|WP_Error
		 */
		private static function run( array $job ) {
			$source_id = $job['source_id'];
			$engine    = $job['engine_result'];
			$fields    = $job['fields_result'];
			$applied   = ( isset( $engine['applied'] ) ? (int) $engine['applied'] : 0 ) + ( isset( $fields['applied'] ) ? (int) $fields['applied'] : 0 );
			$missing   = array_values( array_unique( array_merge( isset( $engine['missing'] ) ? (array) $engine['missing'] : array(), isset( $fields['missing'] ) ? (array) $fields['missing'] : array() ) ) );

			if ( ! current_user_can( 'edit_post', $source_id ) ) {
				return new WP_Error( 'atfpp_writer_forbidden', __( 'You are not allowed to translate this post.', 'automatic-translations-for-polylang' ) );
			}

			// A new translation is a new post of the type of the source: the user needs the right to create posts of that type.
			$source_type = get_post_type_object( (string) get_post_type( $source_id ) );

			if ( null === $source_type || ! current_user_can( $source_type->cap->create_posts ) ) {
				return new WP_Error( 'atfpp_writer_forbidden', __( 'You are not allowed to create a translation of this post.', 'automatic-translations-for-polylang' ) );
			}

			if ( ! function_exists( 'pll_get_post' ) ) {
				return new WP_Error( 'atfpp_polylang_missing', __( 'Polylang is not available.', 'automatic-translations-for-polylang' ) );
			}

			$languages = pll_languages_list();

			if ( ! in_array( $job['source_lang'], $languages, true ) || ! in_array( $job['target_lang'], $languages, true ) ) {
				return new WP_Error( 'atfpp_writer_language', __( 'The source and the target language are not valid.', 'automatic-translations-for-polylang' ) );
			}

			if ( pll_get_post_language( $source_id, 'slug' ) !== $job['source_lang'] ) {
				return new WP_Error( 'atfpp_writer_language', __( 'The source and the target language are not valid.', 'automatic-translations-for-polylang' ) );
			}

			if ( (int) pll_get_post( $source_id, $job['target_lang'] ) > 0 ) {
				return new WP_Error( 'atfpp_target_exists', __( 'This post already has a translation in this language. Nothing was changed.', 'automatic-translations-for-polylang' ) );
			}

			if ( $applied < 1 ) {
				return new WP_Error( 'atfpp_nothing_translated', __( 'No line was translated. Nothing was saved.', 'automatic-translations-for-polylang' ) );
			}

			$post_data = self::build_post_data( $job );
			$rows      = self::split_meta_rows( $source_id, $post_data );
			$polylang  = self::polylang();

			if ( null === $polylang ) {
				return new WP_Error( 'atfpp_polylang_missing', __( 'Polylang is not available.', 'automatic-translations-for-polylang' ) );
			}

			$post_clone = self::post_clone( $polylang );

			// A new target is created as a draft whatever the setting says. The setting is applied at the end.
			add_filter( 'pre_option_atfp_bulk_post_status', array( __CLASS__, 'draft_status' ) );

			// copy_post() leaves the id of the new post in $_POST['post_tr_lang'] for the rest of the request. A worker writes
			// many posts in one request, so what was there before is put back.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Not read as input, only kept and put back.
			$had_pairs = isset( $_POST['post_tr_lang'] );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Not read as input, only kept and put back.
			$kept_pairs = $had_pairs ? $_POST['post_tr_lang'] : null;

			// A queue job marks the target the moment it is inserted, so a worker that dies before the end leaves a draft that the
			// next try can tell from a translation of the user (the marker is removed in finish()).
			$marker = null;

			if ( $job['job_id'] > 0 ) {
				$marker = self::pending_marker( $job['job_id'], (string) get_post_type( $source_id ) );
				add_action( 'wp_insert_post', $marker, 10, 2 );
			}

			try {
				$written = (int) $post_clone->copy_post( $source_id, $job['source_lang'], $job['target_lang'], false, $post_data );
			} finally {
				if ( null !== $marker ) {
					remove_action( 'wp_insert_post', $marker, 10 );
				}

				remove_filter( 'pre_option_atfp_bulk_post_status', array( __CLASS__, 'draft_status' ) );

				if ( $had_pairs ) {
					$_POST['post_tr_lang'] = $kept_pairs;
				} else {
					unset( $_POST['post_tr_lang'] );
				}
			}

			if ( $written < 1 ) {
				return new WP_Error( 'atfpp_write_failed', __( 'The translated post could not be written.', 'automatic-translations-for-polylang' ) );
			}

			self::write_meta_rows( $written, $rows );

			return self::finish( $job, $written, $applied, $missing );
		}

		/**
		 * Save the warnings of a write on its target, or remove the old ones when there are none.
		 *
		 * @param int   $target_id The target post.
		 * @param array $warnings  The warnings of the write.
		 * @return void
		 */
		private static function save_warnings( $target_id, array $warnings ) {
			if ( empty( $warnings ) ) {
				delete_post_meta( $target_id, self::WARNINGS_META );

				return;
			}

			// update_post_meta() removes slashes, so the JSON is slashed first (an escaped quote or character would be lost).
			update_post_meta( $target_id, self::WARNINGS_META, wp_slash( wp_json_encode( array_values( $warnings ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );
		}

		/**
		 * Keep the two meta keys of the queue out of the Polylang synchronization of custom fields: they belong to one target and
		 * must not be copied to the source or to the other translations.
		 *
		 * @param string[] $keys The meta keys Polylang is about to copy.
		 * @return string[]
		 */
		public static function exclude_own_meta( $keys ) {
			return array_values( array_diff( (array) $keys, array( self::PENDING_META, self::WARNINGS_META ) ) );
		}

		/**
		 * The callback that marks the first post of the source type that is inserted while a new target is made.
		 *
		 * @param int    $job_id    The queue job.
		 * @param string $post_type The post type of the source (the target has the same).
		 * @return callable Hooked to `wp_insert_post` with two arguments.
		 */
		private static function pending_marker( $job_id, $post_type ) {
			$done = false;

			return static function ( $post_id, $post ) use ( $job_id, $post_type, &$done ) {
				if ( $done || ! $post instanceof WP_Post || $post->post_type !== $post_type ) {
					return;
				}

				$done = true;
				update_post_meta( (int) $post_id, self::PENDING_META, (int) $job_id );
			};
		}

		/**
		 * The clone object of the plugin, made once, so that its Polylang filters are added once per request and not once per post.
		 *
		 * @param object $polylang The Polylang object.
		 * @return ATFPP_Posts_Clone
		 */
		private static function post_clone( $polylang ) {
			if ( ! self::$post_clone instanceof ATFPP_Posts_Clone ) {
				self::$post_clone = new ATFPP_Posts_Clone( $polylang );
			}

			return self::$post_clone;
		}

		/**
		 * The Polylang object, when it has what the clone code needs (`model`, `sync` and `options`).
		 *
		 * @return object|null
		 */
		private static function polylang() {
			$polylang = isset( $GLOBALS['polylang'] ) ? $GLOBALS['polylang'] : ( function_exists( 'PLL' ) ? PLL() : null );

			if ( ! is_object( $polylang ) || empty( $polylang->model ) || empty( $polylang->sync ) || ! isset( $polylang->options ) ) {
				return null;
			}

			return $polylang;
		}

		/**
		 * The steps after the clone code: ledger, statistics, the final status and the tree.
		 *
		 * @param array $job       The checked job.
		 * @param int   $target_id The target post.
		 * @param int   $applied   Number of texts written.
		 * @param array $missing   Refs that stayed untranslated.
		 * @return array
		 */
		private static function finish( array $job, $target_id, $applied, array $missing ) {
			$tracked = self::track( $job, $target_id, $missing );

			self::store_statistics( $job, $target_id, $tracked['texts'] );

			$status = self::publish_new_target( $target_id );

			// The translations of the children of this page, made before it was translated, stand under it now.
			ATFPP_Translation_Tree::adopt_children( (int) $job['source_id'], $target_id, (string) $job['target_lang'] );

			delete_post_meta( $target_id, self::PENDING_META );

			self::save_warnings( $target_id, (array) $job['warnings'] );

			return array(
				'target_id'   => $target_id,
				'created'     => true,
				'status'      => $status,
				'edit_link'   => ATFP_Helper::get_post_review_edit_link( $target_id, $job['builder'] ),
				'permalink'   => (string) get_permalink( $target_id ),
				'applied'     => $applied,
				'missing'     => $missing,
				'ledger_rows' => $tracked['ledger_rows'],
			);
		}

		/**
		 * Write the ledger rows of the translated segments. The translation memory is not written by this plugin.
		 *
		 * @param array $job       The checked job.
		 * @param int   $target_id The target post.
		 * @param array $missing   Refs that stayed untranslated.
		 * @return array `ledger_rows` and `texts` (the translated texts).
		 */
		private static function track( array $job, $target_id, array $missing ) {
			$rows   = array();
			$texts  = array();
			$origin = in_array( $job['origin'], array( 'ai', 'browser' ), true ) ? $job['origin'] : 'browser';

			foreach ( $job['segments'] as $segment ) {
				if ( ! is_array( $segment ) || empty( $segment['ref'] ) || ! isset( $segment['source'] ) || ! isset( $job['translations'][ $segment['ref'] ] ) || in_array( $segment['ref'], $missing, true ) ) {
					continue;
				}

				$rows[]  = array(
					'ref'         => $segment['ref'],
					'source_hash' => hash( 'sha256', ATFPP_Html_Units::normalize( (string) $segment['source'] ) ),
					'tm_key'      => '',
					'field'       => ATFPP_Ledger::field_for_ref( $segment['ref'] ),
					'origin'      => $origin,
				);
				$texts[] = (string) $job['translations'][ $segment['ref'] ];
			}

			// The layout of the source when it was translated: a later change of the structure alone shows the label.
			$source = get_post( (int) $job['source_id'] );

			if ( $source instanceof WP_Post ) {
				$rows[] = array(
					'ref'         => ATFPP_Ledger::LAYOUT_REF,
					'source_hash' => self::layout_hash( $source, (array) $job['segments'], $job['builder'] ),
					'tm_key'      => '',
					'field'       => 'layout',
					'origin'      => $origin,
				);
			}

			return array(
				'ledger_rows' => ATFPP_Ledger::record( 'post', $job['source_id'], $job['target_lang'], $target_id, $rows, ! empty( $missing ) ),
				'texts'       => $texts,
			);
		}

		/**
		 * The layout of a page: a hash of its content with every text line of the segments replaced by a marker, so a change of the
		 * structure (a block moved or added, a colour or a size changed) is found when no text changed. The text is cut out where the
		 * line is found in the content; a line that is not found (a text inside the attributes of a block, for example) stays in the
		 * hash, which is harmless: such a line is also a changed text line. AutoPoly Pro computes the same hash.
		 *
		 * @param WP_Post $post     The source.
		 * @param array[] $segments The segments of the source (engine and fields).
		 * @param string  $builder  The editor of the source.
		 * @return string A sha256.
		 */
		private static function layout_hash( WP_Post $post, array $segments, $builder ) {
			$elementor = ATFPP_Editor_Detector::ELEMENTOR === $builder;
			$content   = (string) $post->post_content;

			if ( $elementor ) {
				$raw     = get_post_meta( $post->ID, '_elementor_data', true );
				$content = is_string( $raw ) ? $raw : (string) wp_json_encode( $raw );
			}

			$cursor = 0;

			foreach ( $segments as $segment ) {
				if ( ! is_array( $segment ) || empty( $segment['ref'] ) || ! isset( $segment['source'] ) || 'content' !== ATFPP_Ledger::field_for_ref( (string) $segment['ref'] ) ) {
					continue;
				}

				$needle = (string) $segment['source'];

				if ( $elementor ) {
					$needle = substr( (string) wp_json_encode( $needle ), 1, -1 );
				}

				if ( '' === $needle ) {
					continue;
				}

				$at = strpos( $content, $needle, $cursor );

				if ( false !== $at ) {
					$content = substr_replace( $content, "\x01", $at, strlen( $needle ) );
					$cursor  = $at + 1;
				}
			}

			return hash( 'sha256', $content );
		}

		/**
		 * Give a new target the status of the option `atfp_bulk_post_status` (draft or publish).
		 *
		 * The row is updated directly, as ATFPP_Posts_Clone::copy_post() does it, so Polylang does not synchronize back to
		 * the source. The slug is made unique here, because a draft is not checked when it is inserted. The status
		 * hooks (wp_transition_post_status()) are fired.
		 *
		 * @param int $target_id The new target.
		 * @return string The status the target has now.
		 */
		private static function publish_new_target( $target_id ) {
			global $wpdb;

			$status = get_option( 'atfp_bulk_post_status', 'draft' );
			$status = in_array( $status, array( 'publish', 'draft' ), true ) ? $status : 'draft';
			$post   = get_post( $target_id );

			if ( ! $post instanceof WP_Post || $post->post_status === $status ) {
				return $post instanceof WP_Post ? $post->post_status : $status;
			}

			$old  = $post->post_status;
			$slug = '' !== $post->post_name ? $post->post_name : sanitize_title( $post->post_title );
			$slug = wp_unique_post_slug( $slug, $target_id, $status, $post->post_type, $post->post_parent );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Like copy_post(): wp_update_post() would let Polylang synchronize back to the source.
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_status' => $status,
					'post_name'   => $slug,
				),
				array( 'ID' => (int) $target_id )
			);

			clean_post_cache( $target_id );

			// WordPress queues pingbacks and enclosure checks for the links of a post when it is published (publish_post). A
			// translation made by the bulk path never got that queue (Polylang's meta sync removed the markers), and a
			// bulk run must not send pingbacks to the links of every page, so the hook is left out for this one transition.
			$pings = has_action( 'publish_post', '_publish_post_hook' );

			if ( false !== $pings ) {
				remove_action( 'publish_post', '_publish_post_hook', (int) $pings );
			}

			try {
				wp_transition_post_status( $status, $old, get_post( $target_id ) );
			} finally {
				if ( false !== $pings ) {
					add_action( 'publish_post', '_publish_post_hook', (int) $pings, 1 );
				}
			}

			return $status;
		}

		/**
		 * The data for ATFPP_Posts_Clone::copy_post(), in the shape that the clone code expects.
		 *
		 * @param array $job The checked job.
		 * @return array
		 */
		public static function build_post_data( array $job ) {
			$engine    = $job['engine_result'];
			$fields    = $job['fields_result'];
			$post_data = array( 'post_meta_fields' => array() );
			$post      = isset( $fields['post'] ) && is_array( $fields['post'] ) ? $fields['post'] : array();

			if ( isset( $post['post_title'] ) && is_string( $post['post_title'] ) && '' !== trim( $post['post_title'] ) ) {
				$post_data['post_title'] = sanitize_text_field( $post['post_title'] );
				$post_data['post_name']  = sanitize_title( $post_data['post_title'] );
			}

			if ( isset( $post['post_excerpt'] ) && is_string( $post['post_excerpt'] ) && '' !== trim( $post['post_excerpt'] ) ) {
				$post_data['post_excerpt'] = wp_kses_post( $post['post_excerpt'] );
			}

			if ( isset( $fields['meta'] ) && is_array( $fields['meta'] ) ) {
				$post_data['post_meta_fields'] = $fields['meta'];
			}

			if ( ATFPP_Editor_Detector::ELEMENTOR === $job['builder'] ) {
				if ( isset( $engine['elements'] ) && is_array( $engine['elements'] ) && ! empty( $engine['elements'] ) && isset( $engine['applied'] ) && (int) $engine['applied'] > 0 ) {
					$post_data['meta_fields']['_elementor_data'] = wp_json_encode( $engine['elements'] );
				}
			} elseif ( isset( $engine['content'] ) && is_string( $engine['content'] ) && '' !== trim( $engine['content'] ) && isset( $engine['applied'] ) && (int) $engine['applied'] > 0 ) {
				$content = $engine['content'];

				// The WordPress rule: a user without unfiltered_html gets the filtered content.
				if ( ! current_user_can( 'unfiltered_html' ) ) {
					$content = wp_kses_post( $content );
				}

				$post_data['post_content'] = $content;
			}

			return $post_data;
		}

		/**
		 * Take the custom fields that have several rows in the source out of the data of the clone code: that code saves a value as
		 * one row, so each row is written by write_meta_rows() after it.
		 *
		 * @param int   $source_id The source post.
		 * @param array $post_data The data of build_post_data(). Changed.
		 * @return array Meta key => list of the translated rows.
		 */
		private static function split_meta_rows( $source_id, array &$post_data ) {
			$rows = array();

			foreach ( $post_data['post_meta_fields'] as $key => $value ) {
				if ( is_array( $value ) && array_keys( $value ) === range( 0, count( $value ) - 1 ) && count( get_post_meta( $source_id, (string) $key, false ) ) > 1 ) {
					$rows[ (string) $key ] = array_values( $value );
					unset( $post_data['post_meta_fields'][ $key ] );
				}
			}

			return $rows;
		}

		/**
		 * Write the custom fields that have several rows, one row for each translated value, in the order of the source. Only the keys
		 * that the plugin may translate are written.
		 *
		 * @param int   $target_id The new target.
		 * @param array $rows      The result of split_meta_rows().
		 * @return void
		 */
		private static function write_meta_rows( $target_id, array $rows ) {
			if ( empty( $rows ) ) {
				return;
			}

			$allowed = ATFP_Helper::get_automatic_translate_meta_fields( $target_id );

			foreach ( $rows as $key => $values ) {
				if ( empty( $allowed[ $key ]['status'] ) ) {
					continue;
				}

				delete_post_meta( $target_id, $key );

				foreach ( $values as $value ) {
					add_post_meta( $target_id, $key, wp_slash( map_deep( $value, 'wp_kses_post' ) ) );
				}
			}
		}

		/**
		 * Add the translation to the dashboard totals, with the same fields as the editor flow.
		 *
		 * @param array    $job       The checked job.
		 * @param int      $target_id The target post.
		 * @param string[] $texts     The translated texts.
		 * @return void
		 */
		private static function store_statistics( array $job, $target_id, array $texts ) {
			if ( ! is_callable( array( 'Atfp_Dashboard', 'record_event' ) ) ) {
				return;
			}

			$stats = self::statistics_data( $job, $target_id, $texts );

			Atfp_Dashboard::record_event(
				array(
					'provider'         => (string) $stats['service_provider'],
					'model'            => isset( $job['model'] ) ? (string) $job['model'] : '',
					'mode'             => 'bulk',
					'editor'           => (string) $stats['editor_type'],
					'object_type'      => (string) get_post_type( (int) $target_id ),
					'object_id'        => (int) $target_id,
					'object_kind'      => 'post',
					'source_language'  => (string) $stats['source_language'],
					'target_language'  => (string) $stats['target_language'],
					'result'           => 'succeeded',
					'characters'       => (int) $stats['character_count'],
					'words'            => (int) $stats['word_count'],
					'strings'          => (int) $stats['string_count'],
					'duration_seconds' => (int) $stats['time_taken'],
				)
			);
		}

		/**
		 * The fields of one translation for the dashboard totals.
		 *
		 * @param array    $job       The job (`segments`, `provider`, `source_lang`, `target_lang` and `builder`).
		 * @param int      $target_id The target post.
		 * @param string[] $texts     The translated texts.
		 * @return array
		 */
		public static function statistics_data( array $job, $target_id, array $texts ) {
			$measure = static function ( array $items ) {
				$characters = 0;
				$words      = 0;

				foreach ( $items as $text ) {
					$plain       = trim( wp_strip_all_tags( (string) $text ) );
					$characters += mb_strlen( $plain, 'UTF-8' );
					if ( '' !== $plain ) {
						$norm  = mb_check_encoding( $plain, 'UTF-8' ) ? str_replace( array( "\u{0085}", "\u{00A0}", "\u{1680}", "\u{180E}", "\u{2000}", "\u{2001}", "\u{2002}", "\u{2003}", "\u{2004}", "\u{2005}", "\u{2006}", "\u{2007}", "\u{2008}", "\u{2009}", "\u{200A}", "\u{2028}", "\u{2029}", "\u{202F}", "\u{205F}", "\u{3000}" ), ' ', $plain ) : $plain;
						$ws    = " \t\n\r\f\x0B";
						$nlen  = strlen( $norm );
						$npos  = 0;
						$count = 0;
						while ( $npos < $nlen ) {
							$npos += strspn( $norm, $ws, $npos );
							if ( $npos >= $nlen ) {
								break;
							}
							++$count;
							$npos += strcspn( $norm, $ws, $npos );
						}
						$words += $count;
					}
				}

				return array( count( $items ), $words, $characters );
			};

			$source_texts = array();

			foreach ( $job['segments'] as $segment ) {
				if ( is_array( $segment ) && isset( $segment['text'] ) ) {
					$source_texts[] = $segment['text'];
				}
			}

			$done   = $measure( $texts );
			$source = $measure( $source_texts );

			return array(
				'post_id'                => (int) $target_id,
				'service_provider'       => (string) $job['provider'],
				'source_language'        => $job['source_lang'],
				'target_language'        => $job['target_lang'],
				'time_taken'             => isset( $job['time_taken'] ) ? absint( $job['time_taken'] ) : 0,
				'string_count'           => $done[0],
				'word_count'             => $done[1],
				'character_count'        => $done[2],
				'source_string_count'    => $source[0],
				'source_word_count'      => $source[1],
				'source_character_count' => $source[2],
				'editor_type'            => $job['builder'],
				'date_time'              => gmdate( 'Y-m-d H:i:s' ),
			);
		}

		/**
		 * Runs a callback so that nothing of the clone code can end the request or print into it.
		 *
		 * A `wp_die()` becomes a WP_Error (the die handlers throw). Output is thrown away. Any other error that is thrown
		 * becomes a WP_Error too, with the id of a target that was already created in its data (a new post is still a
		 * draft then).
		 *
		 * @param callable $callback The callback.
		 * @param array    $job      The checked job.
		 * @return array|WP_Error The result of the callback, or an error.
		 */
		private static function guarded( callable $callback, array $job ) {
			$level    = ob_get_level();
			$handlers = array( 'wp_die_handler', 'wp_die_ajax_handler', 'wp_die_json_handler', 'wp_die_jsonp_handler', 'wp_die_xmlrpc_handler' );

			foreach ( $handlers as $handler ) {
				add_filter( $handler, array( __CLASS__, 'die_handler' ), 99999 );
			}

			ob_start();

			try {
				$result = $callback();
			} catch ( Throwable $error ) {
				$target = (int) pll_get_post( $job['source_id'], $job['target_lang'] );
				$result = new WP_Error(
					'atfpp_write_aborted',
					$target > 0 ? __( 'The translated post was only partly written. It stays a draft.', 'automatic-translations-for-polylang' ) : __( 'The translated content could not be written.', 'automatic-translations-for-polylang' ),
					array(
						'target_id' => $target,
						'exception' => get_class( $error ) . ' at ' . basename( $error->getFile() ) . ':' . $error->getLine(),
					)
				);
			} finally {
				foreach ( $handlers as $handler ) {
					remove_filter( $handler, array( __CLASS__, 'die_handler' ), 99999 );
				}

				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
			}

			return $result;
		}

		/**
		 * The filter callback that replaces the die handler while the writer runs.
		 *
		 * @return callable
		 */
		public static function die_handler() {
			return array( __CLASS__, 'abort' );
		}

		/**
		 * The replacement die handler: it throws, so guarded() can turn it into an error.
		 *
		 * @throws RuntimeException Always.
		 * @return void
		 */
		public static function abort() {
			throw new RuntimeException( 'atfpp_wp_die' );
		}

		/**
		 * The value of the option `atfp_bulk_post_status` while a new target is created.
		 *
		 * @return string
		 */
		public static function draft_status() {
			return 'draft';
		}
	}
}
