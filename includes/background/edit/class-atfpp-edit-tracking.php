<?php
/**
 * What the editor popup writes when the user saves the page: the ledger of the pair, the custom fields that the editor did not take
 * and the dashboard totals.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Edit_Tracking' ) ) {
	/**
	 * Update Content writes nothing of the page. It keeps what is to be written in a small record on the target page (`stage()`), and the
	 * save of that page (`save_post`) writes it and removes the record (`on_save()`). A page without a record costs one read of its post
	 * meta, which WordPress has loaded with the page. A record that is older than a day, belongs to another user or to another language is
	 * thrown away without a write. The record has the same shape as the one of AutoPoly Pro, so a site that upgrades loses nothing.
	 */
	final class ATFPP_Edit_Tracking {

		/**
		 * The meta key of the record on the target page.
		 */
		const META = '_atfpp_edit_pending';

		/**
		 * The record is used only within this many seconds (one day), and its JSON may not be larger than this many bytes.
		 */
		const TTL       = 86400;
		const MAX_BYTES = 2000000;

		/**
		 * Register the hook. It runs late, after the editors have saved their own fields.
		 *
		 * @return void
		 */
		public static function boot() {
			add_action( 'save_post', array( __CLASS__, 'on_save' ), 99, 1 );
		}

		/**
		 * Keep the record of a popup on the target page, instead of an older one.
		 *
		 * @param array   $session      The session.
		 * @param array[] $segments     The segments of the source by ref (`source` and `text`).
		 * @param array   $translations Translation by ref that Update Content applied.
		 * @param array   $missing      The refs that stayed untranslated.
		 * @param array   $data         The data of ATFPP_Translation_Writer::build_post_data().
		 * @param string  $builder      The builder of the source page, for the dashboard totals.
		 * @return string `saved` or `skipped` (the record was too large).
		 */
		public static function stage( array $session, array $segments, array $translations, array $missing, array $data, $builder = '' ) {
			$from   = (string) $session['source_lang'];
			$to     = (string) $session['target_lang'];
			$rows   = array();
			$texts  = array();
			$origin = 'browser';

			foreach ( $segments as $ref => $segment ) {
				$ref = (string) $ref;

				if ( ! isset( $segment['source'], $translations[ $ref ] ) || in_array( $ref, $missing, true ) ) {
					continue;
				}

				$rows[]  = array(
					'ref'         => $ref,
					'source_hash' => hash( 'sha256', ATFPP_Html_Units::normalize( (string) $segment['source'] ) ),
					'tm_key'      => '',
					'field'       => ATFPP_Ledger::field_for_ref( $ref ),
					'origin'      => $origin,
				);
				$texts[] = (string) $translations[ $ref ];
			}

			// The translated custom fields (SEO and ACF text): the editor takes what it has a field for, and the save writes the rest.
			$meta = isset( $data['post_meta_fields'] ) && is_array( $data['post_meta_fields'] ) ? $data['post_meta_fields'] : array();

			$source = get_post( (int) $session['source_id'] );

			if ( $source instanceof WP_Post ) {
				$rows[] = array(
					'ref'         => ATFPP_Ledger::LAYOUT_REF,
					'source_hash' => ATFPP_Translation_Writer::layout_hash( $source, $segments, (string) $builder ),
					'tm_key'      => '',
					'field'       => 'layout',
					'origin'      => $origin,
				);
			}

			$record = array(
				'v'           => 1,
				'created'     => time(),
				'user'        => (int) $session['user'],
				'source_id'   => (int) $session['source_id'],
				'target_id'   => (int) $session['target_id'],
				'source_lang' => $from,
				'target_lang' => $to,
				'mode'        => 'new',
				'modified'    => isset( $session['modified'] ) ? (string) $session['modified'] : '',
				'provider'    => (string) $session['provider'],
				'origin'      => $origin,
				'warnings'    => ! empty( $missing ),
				'rows'        => $rows,
				'pairs'       => array(),
				'meta'        => $meta,
				'meta_before' => self::meta_hashes( (int) $session['target_id'], array_keys( $meta ) ),
				'stats'       => ATFPP_Translation_Writer::statistics_data(
					array(
						'segments'    => $segments,
						'provider'    => (string) $session['provider'],
						'source_lang' => $from,
						'target_lang' => $to,
						'builder'     => (string) $builder,
						'kind'        => 'post',
						// Seconds from the start of this popup until Update Content. Saved to the dashboard when the page is saved.
						'time_taken'  => max( 0, time() - (int) ( isset( $session['created'] ) ? $session['created'] : time() ) ),
					),
					(int) $session['target_id'],
					$texts
				),
			);

			$json = wp_json_encode( $record );

			if ( ! is_string( $json ) || strlen( $json ) > self::MAX_BYTES ) {
				delete_post_meta( (int) $session['target_id'], self::META );

				return 'skipped';
			}

			update_post_meta( (int) $session['target_id'], self::META, wp_slash( $json ) );

			return 'saved';
		}

		/**
		 * The save of a page: write what the record of the popup holds.
		 *
		 * @param int $post_id The saved page.
		 * @return void
		 */
		public static function on_save( $post_id ) {
			$post_id = (int) $post_id;

			if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
				return;
			}

			// The autosave of a draft saves the page itself (WordPress sets DOING_AUTOSAVE). The record waits for the save of the user.
			if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
				return;
			}

			$raw = get_post_meta( $post_id, self::META, true );

			if ( ! is_string( $raw ) || '' === $raw ) {
				return;
			}

			$record = json_decode( $raw, true );

			// The record goes in every case: a second save must not write it again.
			delete_post_meta( $post_id, self::META );

			if ( ! is_array( $record ) || ! self::usable( $record, $post_id ) ) {
				return;
			}

			$source_id = (int) $record['source_id'];
			$to        = (string) $record['target_lang'];

			self::link_translation( $source_id, $post_id, $to );

			// The translations of the children of this page, made before it was translated, stand under it now.
			ATFPP_Translation_Tree::adopt_children( $source_id, $post_id, $to );

			ATFPP_Ledger::record( 'post', $source_id, $to, $post_id, (array) $record['rows'], ! empty( $record['warnings'] ) );

			self::write_staged_meta( $record, $source_id, $post_id );

			// The Elementor editor decides on a marker of its own (`enqueue_elementor_translate_assets()`) whether to offer the first translation.
			if ( ATFPP_Editor_Detector::ELEMENTOR === ATFPP_Editor_Detector::detect( $source_id ) ) {
				update_post_meta( $post_id, '_atfp_elementor_translated', 'true' );
			}

			if ( ! empty( $record['stats'] ) && is_callable( array( 'Atfp_Dashboard', 'record_event' ) ) ) {
				$stats = (array) $record['stats'];

				Atfp_Dashboard::record_event(
					array(
						'provider'         => isset( $stats['service_provider'] ) ? (string) $stats['service_provider'] : '',
						'mode'             => 'single-page',
						'editor'           => isset( $stats['editor_type'] ) ? (string) $stats['editor_type'] : 'unknown',
						'object_type'      => (string) get_post_type( $post_id ),
						'object_id'        => $post_id,
						'object_kind'      => 'post',
						'source_language'  => isset( $stats['source_language'] ) ? (string) $stats['source_language'] : '',
						'target_language'  => isset( $stats['target_language'] ) ? (string) $stats['target_language'] : '',
						'result'           => 'succeeded',
						'characters'       => isset( $stats['character_count'] ) ? (int) $stats['character_count'] : 0,
						'words'            => isset( $stats['word_count'] ) ? (int) $stats['word_count'] : 0,
						'strings'          => isset( $stats['string_count'] ) ? (int) $stats['string_count'] : 0,
						'duration_seconds' => isset( $stats['time_taken'] ) ? (int) $stats['time_taken'] : 0,
					)
				);
			}
		}

		/**
		 * Write the translated custom fields that the editor did not take (a field that it has no box for, such as the SEOPress fields).
		 * Only the keys that the plugin may translate are written, and a field only while it still has the value that it had when Update
		 * Content ran: a field that the editor saved (or that the user changed) is left as it is.
		 *
		 * @param array $record    The record of Update Content (`meta` and `meta_before`).
		 * @param int   $source_id The source page.
		 * @param int   $post_id   The translation that is being saved.
		 * @return void
		 */
		private static function write_staged_meta( array $record, $source_id, $post_id ) {
			if ( empty( $record['meta'] ) || ! is_array( $record['meta'] ) || ATFPP_Segmenter_Fields::meta_is_synced() ) {
				return;
			}

			$meta    = $record['meta'];
			$before  = isset( $record['meta_before'] ) && is_array( $record['meta_before'] ) ? $record['meta_before'] : array();
			$allowed = ATFP_Helper::get_automatic_translate_meta_fields( $source_id );

			foreach ( $meta as $key => $value ) {
				$key = (string) $key;

				if ( empty( $allowed[ $key ]['status'] ) ) {
					continue;
				}

				// No hash means the key was not read when Update Content ran; it is not written then.
				if ( ! isset( $before[ $key ] ) || self::meta_hashes( $post_id, array( $key ) )[ $key ] !== (string) $before[ $key ] ) {
					continue;
				}

				$rows = is_array( $value ) && array_keys( $value ) === range( 0, count( $value ) - 1 ) && count( get_post_meta( $source_id, $key, false ) ) > 1 ? array_values( $value ) : array( $value );

				delete_post_meta( $post_id, $key );

				foreach ( $rows as $row ) {
					add_post_meta( $post_id, $key, wp_slash( map_deep( $row, 'wp_kses_post' ) ) );
				}
			}
		}

		/**
		 * A hash of the values of custom fields on a page, by meta key (every row of the key; a key without a row has a hash too).
		 *
		 * @param int      $post_id The page.
		 * @param string[] $keys    Meta keys.
		 * @return string[] Hash by meta key.
		 */
		private static function meta_hashes( $post_id, array $keys ) {
			$hashes = array();

			foreach ( $keys as $key ) {
				$hashes[ (string) $key ] = hash( 'sha256', maybe_serialize( get_post_meta( (int) $post_id, (string) $key, false ) ) );
			}

			return $hashes;
		}

		/**
		 * Put the translation into the translation group of its source. A page that the Elementor route made is not in the group yet:
		 * Polylang saves the group only with the form of its own edit screen, which that route never saves.
		 *
		 * @param int    $source_id The source page.
		 * @param int    $post_id   The translation.
		 * @param string $lang      The language slug of the translation.
		 * @return void
		 */
		private static function link_translation( $source_id, $post_id, $lang ) {
			if ( ! function_exists( 'pll_get_post_translations' ) || ! function_exists( 'pll_save_post_translations' ) ) {
				return;
			}

			$group = pll_get_post_translations( $source_id );

			// A group that already has a page in this language (this one or another) is left as it is.
			if ( '' === $lang || ! empty( $group[ $lang ] ) ) {
				return;
			}

			$group[ $lang ] = $post_id;

			pll_save_post_translations( $group );
		}

		/**
		 * Whether a record may be written for the page that is saved now: it is the right version, page, user and language, it is not too
		 * old, and the user may edit both pages.
		 *
		 * @param array $record  The record.
		 * @param int   $post_id The saved page.
		 * @return bool
		 */
		private static function usable( array $record, $post_id ) {
			if ( ! isset( $record['v'], $record['created'], $record['user'], $record['source_id'], $record['target_id'], $record['source_lang'], $record['target_lang'], $record['rows'] ) || 1 !== (int) $record['v'] ) {
				return false;
			}

			if ( $post_id !== (int) $record['target_id'] || get_current_user_id() !== (int) $record['user'] || self::TTL < time() - (int) $record['created'] ) {
				return false;
			}

			if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'edit_post', (int) $record['source_id'] ) ) {
				return false;
			}

			return function_exists( 'pll_get_post_language' ) && (string) pll_get_post_language( $post_id, 'slug' ) === (string) $record['target_lang'];
		}
	}
}
