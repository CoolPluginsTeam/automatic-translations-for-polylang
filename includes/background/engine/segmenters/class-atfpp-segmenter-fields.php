<?php
/**
 * Segments of the fields of a post: title, excerpt and custom fields.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Segmenter_Fields' ) ) {
	/**
	 * Reads the fields of a post (everything except its content) into segments and gives the translated values back.
	 *
	 * Every text goes through ATFPP_Segmenter_Classic::extract_text(), so links, shortcodes and entities of a field
	 * are handled like those of a classic post, and a blank line ends a unit. The fields are:
	 *
	 * - `title` and `excerpt`.
	 * - Custom fields: the keys of ATFP_Helper::get_automatic_translate_meta_fields() (the fields of the SEO plugins and
	 *   the ACF text fields), none when Polylang syncs the custom fields. A text that is only a date or only digits and
	 *   symbols is not translated, and neither is a value that is not text for a reader (see ATFPP_Meta_Rules::is_text()).
	 *
	 * Nothing is saved.
	 */
	final class ATFPP_Segmenter_Fields {

		/**
		 * Deepest level of a custom field value (an array in an array) that is read.
		 */
		const MAX_DEPTH = 10;

		/**
		 * Find the segments of the fields of a post.
		 *
		 * Each segment has `ref` (such as `title/html:0` or `meta/KEY/html:0`), `type` (text or attr), `text` (what the
		 * translator gets), `source` (the original bytes) and `label` (for a warning, such as "Field my_key, part 1").
		 *
		 * @param WP_Post $post The post.
		 * @return array `builder` (fields), `content_hash`, `segments` and `skipped`.
		 */
		public static function extract( WP_Post $post ) {
			return ATFPP_Segmenter_Classic::extract_items( 'fields', self::collect( $post ) );
		}

		/**
		 * Give the translated values of the fields of a post. The post is not saved.
		 *
		 * `post` holds `post_title` and `post_excerpt` for the fields that were written. `meta` holds, by meta key, the
		 * whole new value in the shape of the source (a string, an array, or a list of rows for a key that has several
		 * rows), for the keys with at least one written text. A translation that can not be used and a segment without a
		 * translation keep their source text and are listed in `missing`.
		 *
		 * @param WP_Post $post         The same post, with the same fields, that extract() read.
		 * @param array   $set          The result of extract().
		 * @param array   $translations Translated text by ref.
		 * @return array|WP_Error `post`, `meta`, `applied` (number of texts written) and `missing` (refs), or an error.
		 */
		public static function apply( WP_Post $post, array $set, array $translations ) {
			$items = self::collect( $post );

			if ( empty( $set['content_hash'] ) || ! hash_equals( (string) $set['content_hash'], ATFPP_Segmenter_Classic::hash_items( $items ) ) ) {
				return new WP_Error( 'atfpp_source_changed', __( 'The page changed while it was being translated. Nothing was changed.', 'automatic-translations-for-polylang' ) );
			}

			$out    = array(
				'post'    => array(),
				'meta'    => array(),
				'applied' => 0,
				'missing' => array(),
			);
			$values = array();

			foreach ( $items as $item ) {
				$result = ATFPP_Segmenter_Classic::apply_text( $item['string'], $translations, $item['prefix'] );

				if ( is_wp_error( $result ) ) {
					return $result;
				}

				foreach ( $result['missing'] as $ref ) {
					$out['missing'][] = $ref;
				}

				if ( 0 === $result['applied'] ) {
					continue;
				}

				$out['applied'] += $result['applied'];

				self::place( $item, $result['text'], $out, $values );
			}

			self::finish_meta( $post, $values, $out );

			return $out;
		}

		/**
		 * Every string of the fields that can be translated, in a fixed order.
		 *
		 * Each item has `prefix` (start of its refs), `label`, `string` (what is read), `source` (the original bytes)
		 * and `slot` (where the translation goes: array( 'post', field ) or array( 'meta', key, path )).
		 *
		 * @param WP_Post $post The post.
		 * @return array[]
		 */
		private static function collect( WP_Post $post ) {
			$items = array();

			self::add( $items, 'title', 'Title', (string) $post->post_title, array( 'post', 'post_title' ) );
			self::add( $items, 'excerpt', 'Excerpt', (string) $post->post_excerpt, array( 'post', 'post_excerpt' ) );

			self::collect_meta( $post, $items );

			return $items;
		}

		/**
		 * Add a string to the items when it has something to translate.
		 *
		 * @param array[] $items  Items. Changed.
		 * @param string  $prefix Start of the refs of the string.
		 * @param string  $label  Label for a warning.
		 * @param string  $text   The string.
		 * @param array   $slot   Where the translation goes.
		 * @return void
		 */
		private static function add( array &$items, $prefix, $label, $text, array $slot ) {
			if ( '' === trim( $text ) || self::is_plain_value( $text ) ) {
				return;
			}

			$items[] = array(
				'prefix' => $prefix,
				'label'  => $label,
				'string' => $text,
				'source' => $text,
				'slot'   => $slot,
			);
		}

		/**
		 * Whether a string is only a date or only digits and symbols, which is not translated.
		 *
		 * @param string $text The string.
		 * @return bool
		 */
		private static function is_plain_value( $text ) {
			$text = trim( (string) $text );
			$len  = strlen( $text );

			if ( $len > 0 && strspn( $text, '0123456789.- _#!$%^&*()+~`' ) === $len ) {
				return true;
			}

			$p  = 0;
			$d1 = strspn( $text, '0123456789', $p );

			if ( $d1 < 1 || $d1 > 2 || $p + $d1 >= $len || '/' !== $text[ $p + $d1 ] ) {
				return false;
			}

			$p += $d1 + 1;
			$d2 = strspn( $text, '0123456789', $p );

			if ( $d2 < 1 || $d2 > 2 || $p + $d2 >= $len || '/' !== $text[ $p + $d2 ] ) {
				return false;
			}

			$p += $d2 + 1;

			if ( 4 !== strspn( $text, '0123456789', $p ) ) {
				return false;
			}

			$p += 4;

			if ( $p === $len ) {
				return true;
			}

			$ws = strspn( $text, ATFPP_Html_Units::ASCII_SPACES, $p );

			if ( $ws < 1 ) {
				return false;
			}

			$p += $ws;
			$h  = strspn( $text, '0123456789', $p );

			if ( $h < 1 || $h > 2 || $p + $h >= $len || ':' !== $text[ $p + $h ] ) {
				return false;
			}

			$p += $h + 1;

			if ( 2 !== strspn( $text, '0123456789', $p ) ) {
				return false;
			}

			$p += 2;
			$p += strspn( $text, ATFPP_Html_Units::ASCII_SPACES, $p );

			if ( $p === $len ) {
				return true;
			}

			$rem = substr( $text, $p );

			return 0 === strcasecmp( $rem, 'AM' ) || 0 === strcasecmp( $rem, 'PM' );
		}

		/**
		 * Whether Polylang copies the custom fields to translations on its own. Then they are not translated here.
		 *
		 * @return bool
		 */
		public static function meta_is_synced() {
			return function_exists( 'PLL' ) && isset( PLL()->options['sync'] ) && in_array( 'post_meta', (array) PLL()->options['sync'], true );
		}

		/**
		 * Add the allowed custom fields of the post.
		 *
		 * @param WP_Post $post  The post.
		 * @param array[] $items Items. Changed.
		 * @return void
		 */
		private static function collect_meta( WP_Post $post, array &$items ) {
			if ( self::meta_is_synced() ) {
				return;
			}

			$allowed = ATFP_Helper::get_automatic_translate_meta_fields( $post->ID );

			if ( ! is_array( $allowed ) || ! $allowed ) {
				return;
			}

			$keys = array_values( array_intersect( array_keys( (array) get_post_meta( $post->ID ) ), array_keys( $allowed ) ) );

			sort( $keys );

			foreach ( $keys as $key ) {
				if ( ! isset( $allowed[ $key ]['status'] ) || true !== $allowed[ $key ]['status'] ) {
					continue;
				}

				$value = ATFP_Helper::get_post_meta_value_for_translation( $post->ID, $key );

				if ( empty( $value ) ) {
					continue;
				}

				self::walk_meta( $key, $value, array(), 0, $items );
			}
		}

		/**
		 * Add the texts of a custom field value, going down into arrays.
		 *
		 * @param string  $key   Meta key.
		 * @param mixed   $value The value, or a part of it.
		 * @param array   $path  Keys from the value of the meta key to this part.
		 * @param int     $depth Level of this part.
		 * @param array[] $items Items. Changed.
		 * @return void
		 */
		private static function walk_meta( $key, $value, array $path, $depth, array &$items ) {
			if ( is_string( $value ) ) {
				// A link, an email address, a number, a colour, JSON and the like are copied, not translated.
				if ( ! ATFPP_Meta_Rules::is_text( $value ) ) {
					return;
				}

				$slot   = array( 'meta', $key, $path );
				$prefix = 'meta/' . $key . ( $path ? '/' . implode( '/', $path ) : '' );
				self::add( $items, $prefix, 'Field ' . $key, $value, $slot );
				return;
			}

			if ( ! is_array( $value ) || $depth >= self::MAX_DEPTH ) {
				return;
			}

			foreach ( $value as $name => $part ) {
				self::walk_meta( $key, $part, array_merge( $path, array( $name ) ), $depth + 1, $items );
			}
		}

		/**
		 * Put the new text of an item where it belongs in the result.
		 *
		 * @param array  $item   The item.
		 * @param string $text   Its new text.
		 * @param array  $out    The result. Changed.
		 * @param array  $values New values of custom fields, by meta key. Changed.
		 * @return void
		 */
		private static function place( array $item, $text, array &$out, array &$values ) {
			$slot = $item['slot'];

			if ( 'post' === $slot[0] ) {
				$out['post'][ $slot[1] ] = $text;
				return;
			}

			if ( ! isset( $values[ $slot[1] ] ) ) {
				$values[ $slot[1] ] = array();
			}

			$values[ $slot[1] ][] = array( $slot[2], $text );
		}

		/**
		 * Build the new custom field values from the texts that were written.
		 *
		 * @param WP_Post $post   The post.
		 * @param array   $values New texts of custom fields: meta key => list of ( path, text ).
		 * @param array   $out    The result. Changed.
		 * @return void
		 */
		private static function finish_meta( WP_Post $post, array $values, array &$out ) {
			foreach ( $values as $key => $changes ) {
				$value = ATFP_Helper::get_post_meta_value_for_translation( $post->ID, $key );

				foreach ( $changes as $change ) {
					self::set_path( $value, $change[0], $change[1] );
				}

				$out['meta'][ $key ] = $value;
			}
		}

		/**
		 * Set a value in nested arrays. An empty path replaces the whole value.
		 *
		 * @param mixed $target The value. Changed.
		 * @param array $path   Keys from the value to the part to set.
		 * @param mixed $text   The new part.
		 * @return void
		 */
		private static function set_path( &$target, array $path, $text ) {
			if ( ! $path ) {
				$target = $text;
				return;
			}

			$key = array_shift( $path );

			if ( is_array( $target ) && array_key_exists( $key, $target ) ) {
				self::set_path( $target[ $key ], $path, $text );
			}
		}
	}
}
