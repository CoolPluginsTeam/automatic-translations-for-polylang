<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName -- File name kept; the class is shared with AutoPoly Pro under a different prefix.
/**
 * Re-translation status helpers.
 *
 * @package ATFP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Re_Translation' ) ) {

	/**
	 * ATFPP_Re_Translation class
	 *
	 * @package Autopoly
	 * @subpackage Autopoly_Translation_For_Polylang_Pro
	 * @since 1.0.0
	 */
	class ATFPP_Re_Translation {

		/**
		 * Current post id
		 *
		 * @var int|null
		 */
		private static $current_post_id;

		/**
		 * Get the retranslation status.
		 *
		 * @param int $post_id The post id.
		 *
		 * @return array|false
		 */
		public static function retranslation_status( $post_id ) {

			if ( isset( $post_id ) && $post_id > 0 ) {
				self::$current_post_id = $post_id;
			}

			$retranslation_post_ids = self::atfp_translated_post_ids_data();

			if ( ! empty( $retranslation_post_ids ) && in_array( $post_id, $retranslation_post_ids ) ) { // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- Ids can be int or numeric string here; a strict match would change the result.
				return true;
			}

			return false;
		}

		/**
		 * Get the translation data
		 *
		 * @return array
		 */
		private static function atfp_translated_post_ids_data() {
			if ( ! isset( self::$current_post_id ) || false === self::$current_post_id ) {
				return array();
			}

			$cache_key   = 'atfp_translation_data_post_ids';
			$cache_group = 'atfp_translation_info';

			/* 1️⃣ Try object cache (fastest) */
			$data = wp_cache_get( $cache_key, $cache_group );
			if ( false !== $data ) {
				return $data;
			}

			/* 2️⃣ Fallback to transient (persistent) */
			$data = get_transient( $cache_key );

			if ( false !== $data ) {
				// Re-prime object cache for this request.
				wp_cache_set( $cache_key, $data, $cache_group, DAY_IN_SECONDS );
				return $data;
			}

			/* 3️⃣ Build fresh data from the marker of each translated post (and the old statistics only while they are not moved yet) */
			global $wpdb;

			$meta_key = class_exists( 'Atfp_Dashboard' ) ? Atfp_Dashboard::OBJECT_META : '_atfpp_translated_by_autopoly';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cached directly below in object cache and transient.
			$meta_ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", $meta_key ) );
			$post_ids = is_array( $meta_ids ) ? array_map( 'intval', $meta_ids ) : array();

			$legacy = get_option( 'cpt_dashboard_data', false );
			if ( is_array( $legacy ) && ! empty( $legacy['atfp'] ) && is_array( $legacy['atfp'] ) ) {
				$post_ids = array_merge( $post_ids, array_map( 'intval', array_column( $legacy['atfp'], 'post_id' ) ) );
			}

			$post_ids = array_filter( $post_ids );

			if ( empty( $post_ids ) ) {
				return array();
			}

			$data = array_values( array_keys( array_flip( $post_ids ) ) );

			/* 4️⃣ Store in both caches */
			wp_cache_set( $cache_key, array_values( $data ), $cache_group, DAY_IN_SECONDS );
			set_transient( $cache_key, array_values( $data ), DAY_IN_SECONDS );

			return $data;
		}

		/**
		 * Check if the post is an old untranslated post.
		 *
		 * @param int $post_id The post id.
		 *
		 * @return bool
		 */
		public static function is_old_untranslated_post( $post_id ) {
			self::$current_post_id = $post_id;
			$default_language      = pll_default_language();
			$post_language_slug    = pll_get_post_language( $post_id, 'slug' );

			if ( $post_language_slug === $default_language ) {
				return false;
			}

			$translated_post_ids = self::atfp_translated_post_ids_data();

			if ( in_array( $post_id, $translated_post_ids ) ) { // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- Ids can be int or numeric string here; a strict match would change the result.
				return false;
			}

			$parent_post_language_slug = PLL()->model->post->get_translation( $post_id, $default_language );

			if ( $parent_post_language_slug ) {
				return absint( $parent_post_language_slug );
			}

			return false;
		}
	}

	new ATFPP_Re_Translation();
}
