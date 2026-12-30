<?php
/**
 * Finds the segments of a post and writes translated segments back, for the editor the post was built with.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Segment_Engine' ) ) {
	/**
	 * One entry point for every editor. The editor of a post comes from ATFPP_Editor_Detector, and each editor has
	 * a segmenter class with the static methods extract( WP_Post ) and apply( WP_Post, array, array ).
	 *
	 * A post that no segmenter can read comes back as a WP_Error with the code `atfpp_builder_not_supported` and the
	 * editor in the error data, so the caller can say why the post was skipped.
	 */
	final class ATFPP_Segment_Engine {

		/**
		 * The segmenter class of each editor that can be read.
		 */
		const SEGMENTERS = array(
			ATFPP_Editor_Detector::BLOCK     => 'ATFPP_Segmenter_Gutenberg',
			ATFPP_Editor_Detector::ELEMENTOR => 'ATFPP_Segmenter_Elementor',
		);

		/**
		 * The editor whose segmenter reads a post.
		 *
		 * A post with an empty body that WordPress opens in the block editor is a block post: it has no blocks to read, but its
		 * title, excerpt and fields are translated. The detector alone would call it classic.
		 *
		 * @param WP_Post $post The post.
		 * @return string The editor, one of the constants of ATFPP_Editor_Detector.
		 */
		public static function builder_of( WP_Post $post ) {
			$builder = ATFPP_Editor_Detector::detect( $post );

			if ( ATFPP_Editor_Detector::CLASSIC === $builder && '' === trim( (string) $post->post_content ) && ATFPP_Editor_Detector::BLOCK === ATFP_Helper::get_post_editor_type( $post->ID ) ) {
				return ATFPP_Editor_Detector::BLOCK;
			}

			return $builder;
		}

		/**
		 * Find the segments of a post.
		 *
		 * @param WP_Post|int $post The post.
		 * @return array|WP_Error `builder`, `content_hash`, `segments` and `skipped`, or an error.
		 */
		public static function extract( $post ) {
			$post = get_post( $post );

			if ( ! $post instanceof WP_Post ) {
				return new WP_Error( 'atfpp_post_missing', __( 'The post could not be found.', 'automatic-translations-for-polylang' ) );
			}

			$builder = self::builder_of( $post );

			if ( ! isset( self::SEGMENTERS[ $builder ] ) ) {
				return new WP_Error(
					'atfpp_builder_not_supported',
					__( 'Background translation can not read the editor of this page yet.', 'automatic-translations-for-polylang' ),
					array( 'builder' => $builder )
				);
			}

			$segmenter = self::SEGMENTERS[ $builder ];

			return $segmenter::extract( $post );
		}

		/**
		 * Write translations into a post. The post is not saved.
		 *
		 * @param WP_Post|int $post         The post, with the same content as when extract() read it.
		 * @param array       $set          The result of extract().
		 * @param array       $translations Translated text by ref.
		 * @return array|WP_Error `content`, `applied` (number of texts written) and `missing` (refs), or an error.
		 */
		public static function apply( $post, array $set, array $translations ) {
			$post = get_post( $post );

			if ( ! $post instanceof WP_Post ) {
				return new WP_Error( 'atfpp_post_missing', __( 'The post could not be found.', 'automatic-translations-for-polylang' ) );
			}

			if ( empty( $set['builder'] ) || ! isset( self::SEGMENTERS[ $set['builder'] ] ) ) {
				return new WP_Error( 'atfpp_builder_not_supported', __( 'Background translation can not read the editor of this page yet.', 'automatic-translations-for-polylang' ) );
			}

			$segmenter = self::SEGMENTERS[ $set['builder'] ];

			return $segmenter::apply( $post, $set, $translations );
		}
	}
}
