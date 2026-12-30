<?php
/**
 * The place of a translated page in the tree of the translated pages.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Translation_Tree' ) ) {

	/**
	 * Keeps the tree of the translated pages in the shape of the tree of the source pages.
	 *
	 * A page that is translated before its parent has no parent in the translation: the parent has no translation yet. When the parent is
	 * translated later, the translations of its children that stand at the top are put under it. A child that the user moved to another
	 * parent (or one that has a parent already) is never moved.
	 */
	final class ATFPP_Translation_Tree {

		/**
		 * The most children of one page that are looked at.
		 */
		const MAX_CHILDREN = 500;

		/**
		 * Put the translations of the children of a source page under the translation of that page.
		 *
		 * @param int    $source_id Source page, the parent that was just translated.
		 * @param int    $target_id Translation of the source page.
		 * @param string $lang      Language slug of the translation.
		 * @return int The number of translated pages that were moved.
		 */
		public static function adopt_children( $source_id, $target_id, $lang ) {
			$source_id = absint( $source_id );
			$target_id = absint( $target_id );
			$lang      = sanitize_key( (string) $lang );
			$type      = (string) get_post_type( $source_id );

			if ( $source_id < 1 || $target_id < 1 || $source_id === $target_id || '' === $lang || '' === $type || get_post_type( $target_id ) !== $type || ! is_post_type_hierarchical( $type ) || ! function_exists( 'pll_get_post' ) ) {
				return 0;
			}

			// phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts, WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Polylang filters this list by the language of the admin screen, but the children of the source page are in the language of the source page.
			$children = get_posts(
				array(
					'post_type'        => $type,
					'post_parent'      => $source_id,
					'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
					'fields'           => 'ids',
					'numberposts'      => self::MAX_CHILDREN,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'no_found_rows'    => true,
					'suppress_filters' => true,
				)
			);
			// phpcs:enable WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts, WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters

			$ancestors = array_map( 'intval', get_post_ancestors( $target_id ) );
			$moved     = 0;

			foreach ( $children as $child_id ) {
				$translation = (int) pll_get_post( (int) $child_id, $lang );

				if ( $translation < 1 || $translation === (int) $child_id || $translation === $target_id || in_array( $translation, $ancestors, true ) ) {
					continue;
				}

				$post = get_post( $translation );

				if ( ! $post instanceof WP_Post || $post->post_type !== $type || 0 !== (int) $post->post_parent || 'trash' === $post->post_status ) {
					continue;
				}

				$result = wp_update_post(
					array(
						'ID'          => $translation,
						'post_parent' => $target_id,
					),
					true
				);

				if ( ! is_wp_error( $result ) && $result > 0 ) {
					++$moved;
				}
			}

			return $moved;
		}
	}
}
