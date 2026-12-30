<?php
/**
 * The steps of a translation that are the same for the popup and for the queue.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Page_Source' ) ) {
	/**
	 * One place for the rules that the popup of the editor (ATFPP_Edit_Batch) and the background queue (ATFPP_Dispatcher) share:
	 * how a page is read into lines, what the lines are by ref, and which translated lines can not be put back into the page. The
	 * two callers add their own limits, messages and loops around it.
	 */
	final class ATFPP_Page_Source {

		/**
		 * Read a page into its lines: the texts of its content (the segment engine of its builder) and of its fields.
		 *
		 * @param WP_Post $post The page.
		 * @return array|WP_Error `builder`, `engine` and `fields`; the error of the engine (its data has the `builder`) when the builder is
		 *                        not read; `atfpp_ref_collision` when two lines have the same name.
		 */
		public static function read( WP_Post $post ) {
			$engine = ATFPP_Segment_Engine::extract( $post );

			if ( is_wp_error( $engine ) ) {
				return $engine;
			}

			$fields = ATFPP_Segmenter_Fields::extract( $post );

			foreach ( $fields['segments'] as $segment ) {
				foreach ( $engine['segments'] as $other ) {
					if ( $segment['ref'] === $other['ref'] ) {
						return new WP_Error( 'atfpp_ref_collision', __( 'Two texts of this page have the same name.', 'automatic-translations-for-polylang' ) );
					}
				}
			}

			return array(
				'builder' => (string) $engine['builder'],
				'engine'  => $engine,
				'fields'  => $fields,
			);
		}

		/**
		 * Every line of a payload by ref (the lines of the content and of the fields).
		 *
		 * @param array $payload A payload with `engine` and `fields`.
		 * @return array[] Segments by ref.
		 */
		public static function segment_map( array $payload ) {
			$map = array();

			foreach ( array( 'engine', 'fields' ) as $part ) {
				if ( ! isset( $payload[ $part ]['segments'] ) ) {
					continue;
				}

				foreach ( (array) $payload[ $part ]['segments'] as $segment ) {
					if ( is_array( $segment ) && isset( $segment['ref'], $segment['text'] ) ) {
						$map[ (string) $segment['ref'] ] = $segment;
					}
				}
			}

			return $map;
		}

		/**
		 * The translated lines that can not be put back into the page (a placeholder is missing, added or out of order). A trial apply()
		 * of the engine and of the fields finds them; nothing is written.
		 *
		 * @param WP_Post $post         The source page.
		 * @param array   $payload      The payload that holds `engine` and `fields` (see read()).
		 * @param array   $translations Translated text by ref.
		 * @return string[]|WP_Error The refs of the lines that do not fit, or the error of the trial apply() (the page changed).
		 */
		public static function invalid_refs( WP_Post $post, array $payload, array $translations ) {
			$engine = ATFPP_Segment_Engine::apply( $post, $payload['engine'], $translations );
			$fields = is_wp_error( $engine ) ? $engine : ATFPP_Segmenter_Fields::apply( $post, $payload['fields'], $translations );

			if ( is_wp_error( $engine ) ) {
				return $engine;
			}

			if ( is_wp_error( $fields ) ) {
				return $fields;
			}

			$bad = array();

			foreach ( array_merge( (array) $engine['missing'], (array) $fields['missing'] ) as $ref ) {
				if ( isset( $translations[ $ref ] ) ) {
					$bad[] = (string) $ref;
				}
			}

			return array_values( array_unique( $bad ) );
		}
	}
}
