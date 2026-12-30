<?php
/**
 * The rules for the HTML of a source page that is copied to a translation.
 *
 * @package ATFP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFP_Sanitized_Content' ) ) :
	/**
	 * Which tags and attributes of the source HTML are never copied (used by ATFP_Posts_Clone).
	 */
	final class ATFP_Sanitized_Content {

		/**
		 * Tags that must never be allowed because they appear in the source HTML.
		 *
		 * @return string[]
		 */
		public static function get_disallowed_source_tags(): array {
			return array(
				'script',
				'iframe',
				'frame',
				'frameset',
				'object',
				'embed',
				'applet',
				'link',
				'meta',
				'base',
				'noscript',
				'noembed',
				'noframes',
				'xmp',
				'plaintext',
				'template',
				'portal',
			);
		}

		/**
		 * Whether an attribute found in the source HTML must not be allow-listed.
		 *
		 * Blocks all event handlers (on*), attributes that load or embed active
		 * content, and non data-* namespaced attributes (e.g. xlink:href).
		 *
		 * @param string $attr Lower-cased attribute name.
		 * @return bool
		 */
		public static function is_unsafe_source_attribute( string $attr ): bool {
			$attr = strtolower( trim( $attr ) );

			if ( '' === $attr || 0 === strpos( $attr, 'on' ) ) {
				return true;
			}

			if ( false !== strpos( $attr, ':' ) && 0 !== strpos( $attr, 'data-' ) && 0 !== strpos( $attr, 'aria-' ) ) {
				return true;
			}

			return in_array(
				$attr,
				array( 'srcdoc', 'formaction', 'http-equiv', 'background', 'dynsrc', 'lowsrc', 'fscommand', 'seeksegmenttime' ),
				true
			);
		}
	}
endif;
