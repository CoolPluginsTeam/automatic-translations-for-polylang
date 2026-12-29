<?php
/**
 * Single editor detection for the plugin.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Editor_Detector' ) ) {
	/**
	 * Finds out which editor or page builder a post was built with.
	 *
	 * Two layers:
	 * - builder_slug(), is_elementor() and has_divi_flag() keep the exact answers the
	 *   plugin has always given (Elementor first, Divi second, plugin-active checks kept).
	 * - detect() gives the full answer for the background engine.
	 *
	 * Elementor and Divi are only reported while their plugin or theme is active. The
	 * other builders (Beaver, Bricks, Oxygen, WPBakery, Avada, Brizy, Thrive, SiteOrigin,
	 * Visual Composer) are skip-only for the background engine: they are detected from
	 * post meta and content alone, with no plugin-active check, so a page is skipped
	 * with a message even when its builder plugin has been deactivated.
	 */
	final class ATFPP_Editor_Detector {

		const BLOCK           = 'block';
		const CLASSIC         = 'classic';
		const ELEMENTOR       = 'elementor';
		const DIVI            = 'divi';
		const DIVI5           = 'divi5';
		const DIVI4           = 'divi4';
		const WPBAKERY        = 'wpbakery';
		const BRICKS          = 'bricks';
		const OXYGEN          = 'oxygen';
		const BEAVER          = 'beaver';
		const AVADA           = 'avada';
		const BRIZY           = 'brizy';
		const THRIVE          = 'thrive';
		const SITEORIGIN      = 'siteorigin';
		const VISUAL_COMPOSER = 'visual_composer';
		const UNKNOWN_BUILDER = 'unknown_builder';

		/**
		 * Whether the post is an Elementor page.
		 *
		 * Needs the Elementor edit mode, an active Elementor and real widget data. A page
		 * left over from a deactivated Elementor is therefore not an Elementor page.
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		public static function is_elementor( $post_id ) {
			$post_id = (int) $post_id;

			return 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true )
				&& defined( 'ELEMENTOR_VERSION' )
				&& ATFP_Helper::has_elementor_data( $post_id );
		}

		/**
		 * Whether the post has the Divi builder switched on and Divi is active.
		 *
		 * It does not tell Divi 4 from Divi 5. Use detect() for that.
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		public static function has_divi_flag( $post_id ) {
			return 'on' === get_post_meta( (int) $post_id, '_et_pb_use_builder', true ) && defined( 'ET_CORE' );
		}

		/**
		 * The builder the plugin has always reported for a post.
		 *
		 * Elementor wins when both Elementor and Divi flags are set.
		 *
		 * @param int $post_id Post ID.
		 * @return string ATFPP_Editor_Detector::ELEMENTOR, ATFPP_Editor_Detector::DIVI or ''.
		 */
		public static function builder_slug( $post_id ) {
			if ( self::is_elementor( $post_id ) ) {
				return self::ELEMENTOR;
			}

			if ( self::has_divi_flag( $post_id ) ) {
				return self::DIVI;
			}

			return '';
		}

		/**
		 * Full editor detection, used by the background engine.
		 *
		 * Order: Elementor, Divi (5 or 4), Beaver Builder, Bricks, Oxygen, WPBakery,
		 * Avada, Brizy, Thrive Architect, SiteOrigin, Visual Composer, then block or classic.
		 *
		 * Elementor and Divi need their plugin or theme to be active. Every other builder is
		 * detected from meta and content only, without a plugin-active check.
		 *
		 * Strict input: only a WP_Post or a positive post ID is looked at. An empty value
		 * (null, 0, '' or a non numeric string), a negative number or a missing post gives
		 * unknown_builder. The global $post is never used.
		 *
		 * @param int|WP_Post $post Post object or positive post ID.
		 * @return string One of the class constants BLOCK, CLASSIC, ELEMENTOR, DIVI5, DIVI4,
		 *                WPBAKERY, BRICKS, OXYGEN, BEAVER, AVADA, BRIZY, THRIVE, SITEORIGIN,
		 *                VISUAL_COMPOSER or UNKNOWN_BUILDER.
		 */
		public static function detect( $post ) {
			if ( is_numeric( $post ) && (int) $post > 0 ) {
				$post = get_post( (int) $post );
			}

			if ( ! $post instanceof WP_Post || (int) $post->ID < 1 ) {
				return self::UNKNOWN_BUILDER;
			}

			$post_id = (int) $post->ID;

			if ( self::is_elementor( $post_id ) ) {
				return self::ELEMENTOR;
			}

			$has_divi5_blocks = false !== strpos( $post->post_content, '<!-- wp:divi/' );

			// Divi 5 blocks in the content of a page saved with the Divi builder are read even when the Divi theme is off:
			// the text is in the content, not in Divi code.
			if ( $has_divi5_blocks && 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true ) ) {
				return self::DIVI5;
			}

			if ( self::has_divi_flag( $post_id ) ) {
				return $has_divi5_blocks ? self::DIVI5 : self::DIVI4;
			}

			if ( self::has_beaver_marker( $post_id ) ) {
				return self::BEAVER;
			}

			if ( self::has_bricks_marker( $post_id ) ) {
				return self::BRICKS;
			}

			if ( self::has_oxygen_marker( $post_id ) ) {
				return self::OXYGEN;
			}

			if ( self::has_wpbakery_marker( $post_id, $post->post_content ) ) {
				return self::WPBAKERY;
			}

			$meta_builder = self::meta_builder( $post_id );

			if ( '' !== $meta_builder ) {
				return $meta_builder;
			}

			if ( self::has_visual_composer_marker( $post_id ) ) {
				return self::VISUAL_COMPOSER;
			}

			return has_blocks( $post->post_content ) ? self::BLOCK : self::CLASSIC;
		}

		/**
		 * Beaver Builder: the "builder enabled" flag, read the same way in Beaver Builder's
		 * own code (class-fl-builder-config.php). Polylang Pro copies the same key
		 * (polylang-pro/src/integrations/beaver-builder). No plugin-active check.
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		private static function has_beaver_marker( $post_id ) {
			return (bool) get_post_meta( $post_id, '_fl_builder_enabled', true );
		}

		/**
		 * Bricks: editor mode 'bricks' AND stored Bricks content. A post set to "Render with
		 * WordPress" keeps its Bricks data but is not a Bricks page, so it falls through to
		 * block or classic. No plugin-active check.
		 *
		 * Sources: _bricks_page_content_2 is documented in the Bricks Academy (developer
		 * schema, content area: https://academy.bricksbuilder.io/developer/schema/general/content-area/).
		 * _bricks_editor_mode and its value 'bricks' come from third party notes only; they
		 * were not found in the official Bricks documentation.
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		private static function has_bricks_marker( $post_id ) {
			if ( 'bricks' !== get_post_meta( $post_id, '_bricks_editor_mode', true ) ) {
				return false;
			}

			$content = get_post_meta( $post_id, '_bricks_page_content_2', true );

			return ! empty( $content );
		}

		/**
		 * Oxygen: any non empty builder data meta. No plugin-active check.
		 *
		 * Oxygen 4.8.3 renamed its keys with a leading underscore (_ct_builder_json,
		 * _ct_builder_shortcodes) according to third party reports and a Wordfence advisory
		 * about the old keys; older sites keep ct_builder_json and ct_builder_shortcodes.
		 * _oxygen_data is the Oxygen 6 (Breakdance engine) key according to third party
		 * integration notes (the WPMCP Oxygen integration page). None of these keys was
		 * checked against Oxygen's own documentation or code.
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		private static function has_oxygen_marker( $post_id ) {
			$meta_keys = array( '_ct_builder_json', '_ct_builder_shortcodes', 'ct_builder_json', 'ct_builder_shortcodes', '_oxygen_data' );

			foreach ( $meta_keys as $meta_key ) {
				$value = get_post_meta( $post_id, $meta_key, true );

				if ( ! empty( $value ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * WPBakery: editor flag 'true' AND a row shortcode AND no [vc_gutenberg element in the
		 * content. A pasted [vc_row without the flag is not a WPBakery page. No plugin-active
		 * check.
		 *
		 * Source: the WPML page builders add-on, WPBakery/Hooks/GutenbergUpdate.php
		 * (EDITOR_STATUS_META_KEY, ROW_OPENING_TAG, GUTENBERG_ELEMENT_OPENING_TAG). This is
		 * WPML's rule, not a rule from WPBakery's own documentation.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $content Post content.
		 * @return bool
		 */
		private static function has_wpbakery_marker( $post_id, $content ) {
			return 'true' === get_post_meta( $post_id, '_wpb_vc_js_status', true )
				&& false !== strpos( $content, '[vc_row' )
				&& false === strpos( $content, '[vc_gutenberg' );
		}

		/**
		 * Builders that are known by one post meta key and one exact value.
		 *
		 * - Avada: fusion_builder_status is 'active'. Read the same way by the open source
		 *   SureRank plugin (inc/third-party-integrations/avada-fusion-builder.php). Avada's
		 *   own code is closed source and was not read.
		 * - Brizy: brizy_enabled is 1 (ThemeFuse/Brizy, editor/entity.php, isBrizyEnabled()).
		 * - Thrive Architect: tcb_editor_enabled is 1 (Thrive Themes REST API documentation).
		 * - SiteOrigin Page Builder: a stored panels_data row (siteorigin-panels, inc/).
		 *
		 * @param int $post_id Post ID.
		 * @return string Builder slug or ''.
		 */
		private static function meta_builder( $post_id ) {
			$markers = array(
				self::AVADA  => array( 'fusion_builder_status', 'active' ),
				self::BRIZY  => array( 'brizy_enabled', '1' ),
				self::THRIVE => array( 'tcb_editor_enabled', '1' ),
			);

			foreach ( $markers as $slug => $marker ) {
				$value = get_post_meta( $post_id, $marker[0], true );

				if ( $marker[1] === $value ) {
					return $slug;
				}
			}

			return get_post_meta( $post_id, 'panels_data', true ) ? self::SITEORIGIN : '';
		}

		/**
		 * Visual Composer Website Builder: vcv-pageContent holds URL encoded JSON with
		 * elements (VisualComposer/builder, visualcomposer/Helpers/Frontend.php, isVcvPost()).
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		private static function has_visual_composer_marker( $post_id ) {
			$content = get_post_meta( $post_id, 'vcv-pageContent', true );

			if ( ! is_string( $content ) || '' === $content ) {
				return false;
			}

			$decoded = json_decode( rawurldecode( $content ), true );

			return is_array( $decoded ) && ! empty( $decoded['elements'] );
		}
	}
}
