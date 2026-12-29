<?php
/**
 * Segments of an Elementor page: what to translate, and the way back.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Segmenter_Elementor' ) ) {
	/**
	 * Reads the element tree of an Elementor page into segments and gives the translated tree back.
	 *
	 * This class is the one place that knows which Elementor settings are text for the reader. The AI framework
	 * (`Builder_Service`, the MCP abilities) calls strings() and the background engine calls extract() and apply(), so
	 * both read the same fields.
	 *
	 * A setting is text when its key names copy (a part of DYNAMIC_SUBSTRINGS, an exact key of STATIC_KEYS, or a
	 * COPY_SUFFIXES ending) and it is not a style key (CSS_PROPERTIES). Keys that start with an underscore are
	 * advanced-tab controls, such as the navigator name `_title`, and the names in ADMIN_KEYS are for the editor only; none is
	 * ever read. Values that are only a URL or an
	 * address are not read. A single word that is a builder setting (an animation, `custom`, `yes`) is listed, but
	 * flagged as not copy, and never becomes a segment. Repeaters and other nested lists and dictionaries are read down
	 * to MAX_DEPTH levels.
	 *
	 * Every text goes through ATFPP_Segmenter_Classic::extract_text(), so a text-editor, a text with links and the
	 * HTML widget keep their markup as placeholders, and `<script>`, `<style>` and `<svg>` are never read.
	 *
	 * apply() returns the new element tree. It does not save the page: saving through the Elementor document API
	 * (which also rebuilds the CSS of the page), remapping links, and keeping menus are the job of the write step.
	 */
	final class ATFPP_Segmenter_Elementor {

		/**
		 * Deepest level of repeaters and dictionaries inside a setting that is read.
		 */
		const MAX_DEPTH = 20;

		/**
		 * Parts of a setting key that mark a single-word value as a setting, not copy.
		 *
		 * Used together with a single-word ASCII value, so real copy under a key such as "title" is never caught.
		 */
		const NON_COPY_KEY_PARTS = array(
			'animation',
			'font_style',
			'typography',
			'shadow_type',
			'html_tag',
			'title_tag',
			'header_size',
			'_style',
			'_effect',
			'_transition',
			'_direction',
		);

		/**
		 * Single-word values that are builder settings wherever they appear under a non-copy key.
		 *
		 * Lowercase only: copy such as "Custom" or "Center" starts with a capital.
		 */
		const NON_COPY_VALUES = array(
			'yes',
			'no',
			'true',
			'false',
			'custom',
			'italic',
			'normal',
			'oblique',
			'inherit',
			'initial',
			'none',
			'default',
			'solid',
			'dashed',
			'dotted',
			'double',
			'block',
			'inline',
			'flex',
			'grid',
			'left',
			'right',
			'center',
			'top',
			'bottom',
			'h1',
			'h2',
			'h3',
			'h4',
			'h5',
			'h6',
			'div',
			'span',
			'p',
			'a',
		);

		/**
		 * Setting keys that always hold copy, so a value-only rule never applies to them.
		 */
		const COPY_KEYS = array(
			'title',
			'text',
			'label',
			'description',
			'editor',
			'heading',
			'sub_heading',
			'caption',
			'placeholder',
			'paragraph',
			'name',
		);

		/**
		 * Setting keys that carry styling rather than copy.
		 *
		 * Matched as substrings for a setting and as exact keys inside a repeater, so 'title_color' and 'content_width'
		 * are excluded while 'title' and 'editor' survive. Must stay lowercase.
		 */
		const CSS_PROPERTIES = array(
			'content_width',
			'title_size',
			'font_size',
			'margin',
			'padding',
			'background',
			'border',
			'color',
			'text_align',
			'font_weight',
			'font_family',
			'line_height',
			'letter_spacing',
			'text_transform',
			'border_radius',
			'box_shadow',
			'opacity',
			'width',
			'height',
			'display',
			'position',
			'z_index',
			'visibility',
			'align',
			'max_width',
			'content_typography_typography',
			'flex_justify_content',
			'title_color',
			'description_color',
			'email_content',
		);

		/**
		 * Substrings marking a setting key as translatable copy.
		 */
		const DYNAMIC_SUBSTRINGS = array( 'title', 'description', 'editor', 'text', 'content', 'label' );

		/**
		 * Setting keys that are translatable only on an exact match. `html` is the field of the HTML widget (an exact
		 * match, so `html_tag` is not caught).
		 */
		const STATIC_KEYS = array(
			'caption',
			'heading',
			'sub_heading',
			'testimonial_content',
			'testimonial_job',
			'testimonial_name',
			'name',
			'html',
			'placeholder',
			'message',
			'fallback_text',
			// Copy of Elementor Pro and Elementor widgets that the key rules above do not reach (found by listing every text control of every
			// registered widget). These names are specific to one widget, so they are safe for every widget. A name that another widget
			// can use for a choice (`button`, `period`, `prefix`) is in WIDGET_KEYS instead.
			'footer_additional_info',
			'message_after_expire',
			'bio_heading',
			'bio_about',
			'message_bubble_body',
			'contact_tooltip',
			'error_message_global',
			'error_message_payment',
			'string_comments',
			'string_no_comments',
			'string_one_comment',
			'field_html',
			'accessible_name',
			// The alternative text of an image control (`image` holds `url`, `id` and `alt`).
			'alt',
		);

		/**
		 * Setting keys that are copy only in one kind of widget, by widget type. In another widget the same name can be a choice (the
		 * `button` of the share buttons is a network such as `facebook`), so it is not copy there.
		 */
		const WIDGET_KEYS = array(
			'call-to-action'       => array( 'button' ),
			'price-table'          => array( 'period' ),
			'counter'              => array( 'prefix', 'suffix' ),
			'form'                 => array( 'previous_button', 'next_button' ),
			'paypal-button'        => array( 'product_name' ),
			'stripe-button'        => array( 'product_name' ),
			'author-box'           => array( 'author_bio' ),
			'nav-menu'             => array( 'menu_name' ),
			'mega-menu'            => array( 'menu_name' ),
			'off-canvas'           => array( 'off_canvas_name' ),
			'slides'               => array( 'slides_name' ),
			'media-carousel'       => array( 'slides_name' ),
			'testimonial-carousel' => array( 'slides_name' ),
			'reviews'              => array( 'slides_name' ),
			'image-carousel'       => array( 'carousel_name' ),
			'nested-carousel'      => array( 'carousel_name' ),
		);

		/**
		 * Endings that mark a key as copy even when it also has a style word in it (`dce_visibility_fallback_text`, and
		 * `chat_button_display_text` which has `display` in it).
		 */
		const COPY_SUFFIXES = array( '_message', '_fallback_text', '_placeholder', '_display_text', '_txt', '_desc' );

		/**
		 * Setting keys that hold a list of choices, one per line as `label|value` (or only `label`). Only the label is copy; the part after the
		 * first `|` is what the form sends and is never changed.
		 */
		const OPTION_LIST_KEYS = array( 'field_options' );

		/**
		 * Atomic (v4) prop types that always hold text for the reader, whatever the name of the setting is: `html` and `escaped-html` carry
		 * the string as the value, `html-v2` carries `content`, `html-v3` carries `content` as a typed string.
		 */
		const ATOMIC_TEXT_TYPES = array( 'html', 'escaped-html', 'html-v2', 'html-v3' );

		/**
		 * Names of the HTML attributes (the atomic `attributes` setting) whose value is read by the reader or a screen reader.
		 */
		const ATTRIBUTE_TEXT_KEYS = array( 'aria-label', 'aria-description', 'aria-roledescription', 'title', 'alt', 'placeholder' );

		/**
		 * Keys that are names for the editor only (the name of a container preset), never shown to the reader. Lowercase.
		 */
		const ADMIN_KEYS = array( 'presettitle' );

		/**
		 * Atomic-widget keys translatable regardless of the substring rules.
		 */
		const ATOMIC_KEYS = array( 'placeholder', 'paragraph' );

		/**
		 * Atomic string props that name something for the page and are never copy: `name` is the name of a form input.
		 */
		const ATOMIC_NON_COPY_KEYS = array( 'name' );

		/**
		 * Find the segments of an Elementor page.
		 *
		 * Each segment has `ref` (`elementor/el:ID/settings.KEY[.ROW.KEY]/html:N`, with the id of the element), `type`
		 * (text or attr), `text` (what the translator gets), `source` (the original bytes) and `label`. `skipped` lists
		 * the parts that could not be proven (see ATFPP_Html_Units::extract()) and the settings nested deeper than
		 * MAX_DEPTH (reason `too_deep`).
		 *
		 * @param WP_Post $post The post.
		 * @return array `builder`, `content_hash`, `segments` and `skipped`.
		 */
		public static function extract( WP_Post $post ) {
			$skipped = array();
			$items   = self::collect( self::get_elements( $post->ID ), $skipped );
			$set     = array(
				'builder'      => ATFPP_Editor_Detector::ELEMENTOR,
				'content_hash' => self::hash_of( $items ),
				'segments'     => array(),
				'skipped'      => $skipped,
			);

			foreach ( $items as $item ) {
				if ( '' !== $item['reason'] ) {
					continue;
				}

				$read = ATFPP_Segmenter_Classic::extract_text( $item['value'], $item['ref'], 'Elementor, ' . $item['widget_type'] . ' ' . $item['field'] );

				foreach ( $read['segments'] as $segment ) {
					$set['segments'][] = $segment;
				}

				foreach ( $read['skipped'] as $entry ) {
					$set['skipped'][] = $entry;
				}
			}

			return $set;
		}

		/**
		 * Write translations into the element tree of a page. The page is not saved.
		 *
		 * A translation that can not be used (see ATFPP_Html_Units::rebuild()) and a segment without a translation keep
		 * their source text and are listed in `missing`. The tree that comes back has the same keys and the same
		 * non-text values as the source, or nothing is returned but an error.
		 *
		 * @param WP_Post $post         The same post, with the same page, that extract() read.
		 * @param array   $set          The result of extract().
		 * @param array   $translations Translated text by ref.
		 * @return array|WP_Error `elements` (the new tree), `applied` (number of texts written) and `missing` (refs), or an error.
		 */
		public static function apply( WP_Post $post, array $set, array $translations ) {
			$source = self::get_elements( $post->ID );
			$items  = self::collect( $source );

			if ( empty( $set['content_hash'] ) || ! hash_equals( (string) $set['content_hash'], self::hash_of( $items ) ) ) {
				return new WP_Error( 'atfpp_source_changed', __( 'The page changed while it was being translated. Nothing was changed.', 'automatic-translations-for-polylang' ) );
			}

			$elements = $source;
			$applied  = 0;
			$missing  = array();

			foreach ( $items as $item ) {
				if ( '' !== $item['reason'] ) {
					continue;
				}

				$result = ATFPP_Segmenter_Classic::apply_text( $item['value'], $translations, $item['ref'] );

				if ( is_wp_error( $result ) ) {
					return $result;
				}

				foreach ( $result['missing'] as $ref ) {
					$missing[] = $ref;
				}

				$text = self::keep_entity_style( $item['value'], $result['text'] );

				// The label of one line of a list of choices goes back into the string that holds all the lines.
				if ( isset( $item['part'] ) ) {
					$whole = self::get_in( $elements, $item['path'] );
					$text  = is_string( $whole ) ? self::replace_option_label( $whole, (int) $item['part'], $text ) : null;
				}

				if ( 0 === $result['applied'] || null === $text || ! self::set_in( $elements, $item['path'], $text ) ) {
					continue;
				}

				$applied += $result['applied'];
			}

			if ( self::skeleton( $elements ) !== self::skeleton( $source ) ) {
				return new WP_Error( 'atfpp_structure_changed', __( 'The page structure could not be rebuilt safely. Nothing was changed.', 'automatic-translations-for-polylang' ) );
			}

			return array(
				'elements' => 0 === $applied ? $source : $elements,
				'applied'  => $applied,
				'missing'  => $missing,
			);
		}

		/**
		 * The element tree of a page.
		 *
		 * Uses the Elementor document API, which is what the editor reads, and falls back to the raw meta.
		 *
		 * @param int $post_id Post ID.
		 * @return array Element tree, empty when the post has none.
		 */
		public static function get_elements( $post_id ) {
			$post_id = absint( $post_id );

			if ( class_exists( '\Elementor\Plugin' ) && property_exists( '\Elementor\Plugin', 'instance' ) && \Elementor\Plugin::$instance->documents ) {
				$document = \Elementor\Plugin::$instance->documents->get( $post_id );

				if ( $document ) {
					$elements = $document->get_elements_data();

					if ( is_array( $elements ) ) {
						return $elements;
					}
				}
			}

			$raw = get_post_meta( $post_id, '_elementor_data', true );

			if ( is_array( $raw ) ) {
				return $raw;
			}

			$decoded = json_decode( (string) $raw, true );

			return ( is_array( $decoded ) && JSON_ERROR_NONE === json_last_error() ) ? $decoded : array();
		}

		/**
		 * Every string of an element tree that can be translated, in the order of the page.
		 *
		 * Each item has `path` (keys from the root of the tree to the string), `value`, `widget_id`,
		 * `widget_type`, `field`, `ref` (see extract()) and `reason` (empty for copy).
		 *
		 * @param array   $elements Element tree.
		 * @param array[] $skipped  Parts that were not read (too deep). Changed.
		 * @return array[]
		 */
		public static function collect( array $elements, array &$skipped = array() ) {
			$items = array();
			$seen  = array();

			foreach ( array_values( $elements ) as $index => $element ) {
				self::walk_element( $element, $index, array(), $items, $skipped, $seen );
			}

			return $items;
		}

		/**
		 * Collect the strings of one element, then of its children.
		 *
		 * @param mixed   $element Element node.
		 * @param int     $index   Place in its parent.
		 * @param array   $ids     Path segments so far.
		 * @param array[] $items   Items. Changed.
		 * @param array[] $skipped Parts that were not read. Changed.
		 * @param array   $seen    Element ids already used by a ref. Changed.
		 * @return void
		 */
		private static function walk_element( $element, $index, array $ids, array &$items, array &$skipped, array &$seen ) {
			if ( ! is_array( $element ) ) {
				return;
			}

			$ids[]     = $index;
			$widget_id = isset( $element['id'] ) ? (string) $element['id'] : '';
			$settings  = isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : array();

			$widget_type = '';

			if ( isset( $element['widgetType'] ) ) {
				$widget_type = (string) $element['widgetType'];
			} elseif ( isset( $element['elType'] ) ) {
				$widget_type = (string) $element['elType'];
			}

			$name = '' !== $widget_id ? $widget_id : 'p' . implode( '.', $ids );

			if ( isset( $seen[ $name ] ) ) {
				$name .= '~' . ( ++$seen[ $name ] );
			} else {
				$seen[ $name ] = 1;
			}

			$context = array(
				'ref'         => 'elementor/el:' . $name . '/settings',
				'widget_id'   => $widget_id,
				'widget_type' => $widget_type,
			);

			foreach ( $settings as $key => $value ) {
				$key = (string) $key;

				if ( self::is_admin_key( $key ) || self::is_css_property( $key ) ) {
					continue;
				}

				$path = array_merge( $ids, array( 'settings', $key ) );

				if ( is_string( $value ) && in_array( $key, self::OPTION_LIST_KEYS, true ) ) {
					self::add_option_lines( $context, $path, array( $key ), $value, $items );
					continue;
				}

				if ( ( self::is_translatable_key( $key ) || self::is_widget_key( $widget_type, $key ) ) && is_string( $value ) && '' !== trim( $value ) ) {
					self::add( $context, $path, array( $key ), $value, $key, $items );
					continue;
				}

				if ( is_array( $value ) && isset( $value['$$type'] ) ) {
					self::walk_atomic( $value, $path, array( $key ), $context, $items );
					continue;
				}

				if ( is_array( $value ) && ! empty( $value ) ) {
					self::walk_nested( $value, $path, array( $key ), 1, $context, $items, $skipped );
				}
			}

			if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$child_ids = array_merge( $ids, array( 'elements' ) );

				foreach ( array_values( $element['elements'] ) as $child_index => $child ) {
					self::walk_element( $child, $child_index, $child_ids, $items, $skipped, $seen );
				}
			}
		}

		/**
		 * Collect the strings inside a repeater, a list or a dictionary of a setting.
		 *
		 * Inside a repeater a key is a style key only on an exact match, as in the editor.
		 *
		 * @param array   $node    The list or dictionary.
		 * @param array   $path    Path of the node in the tree.
		 * @param array   $rel     Keys of the node below `settings`.
		 * @param int     $level   Level of nesting: one more for every key that leads into an array.
		 * @param array   $context Element context.
		 * @param array[] $items   Items. Changed.
		 * @param array[] $skipped Parts that were not read. Changed.
		 * @return void
		 */
		private static function walk_nested( array $node, array $path, array $rel, $level, array $context, array &$items, array &$skipped ) {
			if ( $level > self::MAX_DEPTH ) {
				$skipped[] = array(
					'offset'  => 0,
					'length'  => 0,
					'reason'  => 'too_deep',
					'excerpt' => '',
					'ref'     => $context['ref'] . '.' . implode( '.', $rel ),
					'label'   => 'Elementor, ' . $context['widget_type'] . ' ' . implode( '.', $rel ),
				);

				return;
			}

			foreach ( $node as $key => $value ) {
				if ( is_int( $key ) ) {
					if ( is_array( $value ) && ! isset( $value['$$type'] ) ) {
						self::walk_nested( $value, array_merge( $path, array( $key ) ), array_merge( $rel, array( $key ) ), $level, $context, $items, $skipped );
					}

					continue;
				}

				$key = (string) $key;

				if ( self::is_admin_key( $key ) || self::is_css_exact( $key ) ) {
					continue;
				}

				$child_path = array_merge( $path, array( $key ) );
				$child_rel  = array_merge( $rel, array( $key ) );

				if ( is_string( $value ) && in_array( $key, self::OPTION_LIST_KEYS, true ) ) {
					self::add_option_lines( $context, $child_path, $child_rel, $value, $items );
					continue;
				}

				if ( ( self::is_translatable_key( $key ) || self::is_widget_key( $context['widget_type'], $key ) ) && is_string( $value ) && '' !== trim( $value ) ) {
					self::add( $context, $child_path, $child_rel, $value, $key, $items );
					continue;
				}

				if ( is_array( $value ) && isset( $value['$$type'] ) ) {
					self::walk_atomic( $value, $child_path, $child_rel, $context, $items );
					continue;
				}

				if ( is_array( $value ) && ! empty( $value ) ) {
					self::walk_nested( $value, $child_path, $child_rel, $level + 1, $context, $items, $skipped );
				}
			}
		}

		/**
		 * Collect the strings carried by an atomic (v4) widget control, going down into the props that wrap other props.
		 *
		 * The types `html`, `escaped-html`, `html-v2` and `html-v3` always hold text (ATOMIC_TEXT_TYPES), so they are read under any
		 * name; a plain `string` is read only under a key that names copy. A prop that wraps another (`overridable` of a component, a list,
		 * an object, the overrides of a component instance) is walked into. The refs of the shapes that were read before stay the same.
		 *
		 * @param array   $control Atomic control value.
		 * @param array   $path    Path of the control in the tree.
		 * @param array   $rel     Keys of the control below `settings`.
		 * @param array   $context Element context.
		 * @param array[] $items   Items. Changed.
		 * @param string  $key     The setting key that names the prop (the last key of the path when empty).
		 * @param int     $level   Level of nesting.
		 * @return void
		 */
		private static function walk_atomic( array $control, array $path, array $rel, array $context, array &$items, $key = '', $level = 0 ) {
			if ( $level > self::MAX_DEPTH ) {
				return;
			}

			$key   = '' !== $key ? (string) $key : (string) end( $path );
			$type  = isset( $control['$$type'] ) ? (string) $control['$$type'] : '';
			$value = isset( $control['value'] ) ? $control['value'] : null;

			switch ( $type ) {
				case 'html-v3':
					$content = isset( $value['content'] ) && is_array( $value['content'] ) ? $value['content'] : array();

					if ( isset( $content['$$type'] ) && 'string' === $content['$$type'] && isset( $content['value'] ) && is_string( $content['value'] ) ) {
						self::add( $context, array_merge( $path, array( 'value', 'content', 'value' ) ), array_merge( $rel, array( 'value', 'content', 'value' ) ), $content['value'], $key, $items );
					}

					return;

				case 'html-v2':
					if ( is_array( $value ) && isset( $value['content'] ) && is_string( $value['content'] ) ) {
						self::add( $context, array_merge( $path, array( 'value', 'content' ) ), array_merge( $rel, array( 'value', 'content' ) ), $value['content'], $key, $items );
					}

					return;

				case 'html':
				case 'escaped-html':
					if ( is_string( $value ) ) {
						self::add( $context, array_merge( $path, array( 'value' ) ), array_merge( $rel, array( 'value' ) ), $value, $key, $items );
					}

					return;

				case 'string':
					if ( is_string( $value ) && ! in_array( $key, self::ATOMIC_NON_COPY_KEYS, true ) && ( self::is_translatable_key( $key ) || in_array( $key, self::ATOMIC_KEYS, true ) ) ) {
						self::add( $context, array_merge( $path, array( 'value' ) ), array_merge( $rel, array( 'value' ) ), $value, $key, $items );
					}

					return;

				case 'overridable':
					if ( is_array( $value ) && isset( $value['origin_value'] ) && is_array( $value['origin_value'] ) ) {
						self::walk_atomic( $value['origin_value'], array_merge( $path, array( 'value', 'origin_value' ) ), array_merge( $rel, array( 'value', 'origin_value' ) ), $context, $items, $key, $level + 1 );
					}

					return;

				case 'options':
					// A list of choices of a form field: the key is the label that the reader sees, the value is what the form sends.
					foreach ( self::typed_list( $value ) as $index => $item ) {
						$label = isset( $item['value']['key'] ) && is_array( $item['value']['key'] ) ? $item['value']['key'] : array();

						if ( isset( $label['$$type'] ) && 'string' === $label['$$type'] && isset( $label['value'] ) && is_string( $label['value'] ) ) {
							$tail = array( 'value', $index, 'value', 'key', 'value' );

							self::add( $context, array_merge( $path, $tail ), array_merge( $rel, $tail ), $label['value'], 'label', $items );
						}
					}

					return;

				case 'attributes':
					// The HTML attributes of an element: only the ones that a reader or a screen reader meets are copy.
					foreach ( self::typed_list( $value ) as $index => $item ) {
						$name = isset( $item['value']['key']['value'] ) && is_string( $item['value']['key']['value'] ) ? strtolower( $item['value']['key']['value'] ) : '';
						$text = isset( $item['value']['value'] ) && is_array( $item['value']['value'] ) ? $item['value']['value'] : array();

						if ( in_array( $name, self::ATTRIBUTE_TEXT_KEYS, true ) && isset( $text['value'] ) && is_string( $text['value'] ) ) {
							$tail = array( 'value', $index, 'value', 'value', 'value' );

							self::add( $context, array_merge( $path, $tail ), array_merge( $rel, $tail ), $text['value'], 'label', $items );
						}
					}

					return;

				case 'component-instance':
					// The values that an instance of a component overrides are typed props of their own.
					$overrides = isset( $value['overrides']['value'] ) ? self::typed_list( $value['overrides']['value'] ) : array();

					foreach ( $overrides as $index => $override ) {
						if ( isset( $override['value']['override_value'] ) && is_array( $override['value']['override_value'] ) ) {
							$tail = array( 'value', 'overrides', 'value', $index, 'value', 'override_value' );

							self::walk_atomic( $override['value']['override_value'], array_merge( $path, $tail ), array_merge( $rel, $tail ), $context, $items, 'override', $level + 1 );
						}
					}

					return;
			}

			// Any other prop that wraps typed props: a list of them (the key of the prop stays), or an object of them (each name is its key).
			if ( ! is_array( $value ) ) {
				return;
			}

			foreach ( $value as $name => $child ) {
				if ( is_array( $child ) && isset( $child['$$type'] ) ) {
					$child_key = is_int( $name ) ? $key : (string) $name;

					self::walk_atomic( $child, array_merge( $path, array( 'value', $name ) ), array_merge( $rel, array( 'value', $name ) ), $context, $items, $child_key, $level + 1 );
				}
			}
		}

		/**
		 * The typed items of a list prop, by their place in the list.
		 *
		 * @param mixed $entries The value of a list prop.
		 * @return array[]
		 */
		private static function typed_list( $entries ) {
			$found = array();

			if ( ! is_array( $entries ) ) {
				return $found;
			}

			foreach ( $entries as $index => $item ) {
				if ( is_int( $index ) && is_array( $item ) && isset( $item['$$type'] ) ) {
					$found[ $index ] = $item;
				}
			}

			return $found;
		}

		/**
		 * Record the label of each line of a list of choices (`label|value`, one per line). The part after the first `|` is never read.
		 *
		 * @param array   $context Element context.
		 * @param array   $path    Path of the string in the tree.
		 * @param array   $rel     Keys of the string below `settings`.
		 * @param string  $value   The whole list.
		 * @param array[] $items   Items. Changed.
		 * @return void
		 */
		private static function add_option_lines( array $context, array $path, array $rel, $value, array &$items ) {
			foreach ( self::split_lines( (string) $value, false ) as $index => $line ) {
				$parts = explode( '|', $line, 2 );

				if ( '' === trim( $parts[0] ) ) {
					continue;
				}

				self::add( $context, $path, array_merge( $rel, array( 'line' . $index ) ), $parts[0], 'label', $items, $index );
			}
		}

		/**
		 * Cut a text into lines at CRLF, CR and LF. With $keep, the line breaks are kept as pieces of their own, between the lines,
		 * so the pieces joined are the text again.
		 *
		 * @param string $text Text.
		 * @param bool   $keep Whether to keep the line breaks.
		 * @return string[]
		 */
		private static function split_lines( $text, $keep ) {
			$pieces = array();
			$length = strlen( $text );
			$start  = 0;
			$at     = 0;

			while ( $at < $length ) {
				$char = $text[ $at ];

				if ( "\r" !== $char && "\n" !== $char ) {
					++$at;
					continue;
				}

				$size     = ( "\r" === $char && $at + 1 < $length && "\n" === $text[ $at + 1 ] ) ? 2 : 1;
				$pieces[] = substr( $text, $start, $at - $start );

				if ( $keep ) {
					$pieces[] = substr( $text, $at, $size );
				}

				$at   += $size;
				$start = $at;
			}

			$pieces[] = substr( $text, $start );

			return $pieces;
		}
		/**
		 * Put the translated label of one line back into a list of choices. The value of the line (after the first `|`) stays as it was.
		 *
		 * @param string $whole The whole list.
		 * @param int    $index The line.
		 * @param string $label The translated label.
		 * @return string
		 */
		private static function replace_option_label( $whole, $index, $label ) {
			$pieces = self::split_lines( (string) $whole, true );
			$label  = str_replace( array( '|', "\r", "\n" ), ' ', $label );
			$line   = 0;

			for ( $i = 0, $count = count( $pieces ); $i < $count; $i += 2 ) {
				if ( $line === $index ) {
					$parts = explode( '|', $pieces[ $i ], 2 );

					// A line without a value sends its label as the value, and the conditional logic and the mails of a form compare it, so the
					// original label stays as the value: the reader sees the translation and the form sends what it always sent.
					if ( 1 === count( $parts ) ) {
						$parts[1] = $parts[0];
					}

					$parts[0]     = $label;
					$pieces[ $i ] = implode( '|', $parts );

					break;
				}

				++$line;
			}

			return implode( '', $pieces );
		}

		/**
		 * Read a place of the tree.
		 *
		 * @param array $tree The tree.
		 * @param array $path Keys from the root.
		 * @return mixed The value, or null when the place does not exist.
		 */
		private static function get_in( array $tree, array $path ) {
			$current = $tree;

			foreach ( $path as $key ) {
				if ( ! is_array( $current ) || ! array_key_exists( $key, $current ) ) {
					return null;
				}

				$current = $current[ $key ];
			}

			return $current;
		}

		/**
		 * Record one translatable string.
		 *
		 * @param array    $context Element context.
		 * @param array    $path    Path of the string in the tree.
		 * @param array    $rel     Keys of the string below `settings`.
		 * @param mixed    $value   Candidate string.
		 * @param string   $field   Setting key.
		 * @param array[]  $items   Items. Changed.
		 * @param int|null $part    The line of a list of choices when the string is only the label of one line, else null.
		 * @return void
		 */
		private static function add( array $context, array $path, array $rel, $value, $field, array &$items, $part = null ) {
			if ( ! is_string( $value ) || '' === trim( $value ) || empty( $path ) ) {
				return;
			}

			// A bare URL or address is the same in every language and must not be sent.
			if ( self::is_email_or_url( $value ) ) {
				return;
			}

			$item = array(
				'path'        => $path,
				'value'       => $value,
				'widget_id'   => $context['widget_id'],
				'widget_type' => $context['widget_type'],
				'field'       => $field,
				'ref'         => $context['ref'] . '.' . implode( '.', $rel ),
				'reason'      => self::non_copy_reason( $field, $value ),
			);

			if ( null !== $part ) {
				$item['part'] = (int) $part;
			}

			$items[] = $item;
		}

		/**
		 * Why a string must not be translated, or '' when it is copy.
		 *
		 * Deliberately narrow: wrongly flagging a real sentence would make it untranslatable, so only a single-word
		 * ASCII value is ever considered.
		 *
		 * @param string $field Setting key.
		 * @param string $value Candidate string.
		 * @return string Reason text, or '' when the string is copy.
		 */
		private static function non_copy_reason( $field, $value ) {
			$field = strtolower( (string) $field );
			$value = trim( (string) $value );

			if ( '' === $value || strspn( $value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-' ) !== strlen( $value ) ) {
				return '';
			}

			$message = __( 'This is a page-builder setting (an animation, style or yes/no value), not text. Translating it would break the widget, so leave it unchanged.', 'automatic-translations-for-polylang' );

			foreach ( self::NON_COPY_KEY_PARTS as $part ) {
				if ( false !== strpos( $field, $part ) ) {
					return $message;
				}
			}

			if ( in_array( $value, self::NON_COPY_VALUES, true ) && ! in_array( $field, self::COPY_KEYS, true ) ) {
				return $message;
			}

			return '';
		}

		/**
		 * Whether a value is nothing but an email address or a URL.
		 *
		 * @param string $value Candidate string.
		 * @return bool True when the value should not be translated.
		 */
		private static function is_email_or_url( $value ) {
			$value = trim( (string) $value );
			$len   = strlen( $value );

			if ( 0 === $len ) {
				return false;
			}

			if ( strcspn( $value, ATFPP_Html_Units::ASCII_SPACES ) === $len ) {
				$at = strpos( $value, '@' );

				if ( false !== $at && $at > 0 && false === strpos( $value, '@', $at + 1 ) ) {
					$dom = substr( $value, $at + 1 );

					if ( strlen( $dom ) >= 3 && false !== strpos( substr( $dom, 1, -1 ), '.' ) ) {
						return true;
					}
				}
			}

			$p = 0;

			if ( 0 === strncmp( $value, 'http://', 7 ) ) {
				$p = 7;
			} elseif ( 0 === strncmp( $value, 'https://', 8 ) ) {
				$p = 8;
			}

			$slash  = strpos( $value, '/', $p );
			$host   = false === $slash ? substr( $value, $p ) : substr( $value, $p, $slash - $p );
			$labels = explode( '.', $host );

			if ( count( $labels ) < 2 ) {
				return false;
			}

			$chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

			foreach ( $labels as $label ) {
				if ( '' === $label || strspn( $label, $chars ) !== strlen( $label ) ) {
					return false;
				}
			}

			if ( false !== $slash ) {
				$path = substr( $value, $slash + 1 );

				if ( strcspn( $path, ATFPP_Html_Units::ASCII_SPACES . '"<>' ) !== strlen( $path ) ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Whether a key is a control of the editor and not a text of the page: an advanced-tab control (the navigator name
		 * `_title`, `_margin`, ...) or a name in ADMIN_KEYS.
		 *
		 * @param string $key Setting key.
		 * @return bool
		 */
		private static function is_admin_key( $key ) {
			return '' !== $key && ( '_' === $key[0] || in_array( strtolower( $key ), self::ADMIN_KEYS, true ) );
		}

		/**
		 * Whether a key ends like a text that is shown to the reader, even when it also holds a style word.
		 *
		 * @param string $key Setting key.
		 * @return bool
		 */
		private static function is_copy_suffix( $key ) {
			$lower = strtolower( $key );

			foreach ( self::COPY_SUFFIXES as $suffix ) {
				if ( strlen( $lower ) >= strlen( $suffix ) && substr( $lower, -strlen( $suffix ) ) === $suffix ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Whether a setting key carries styling rather than copy (substring match, as the editor does for a setting).
		 *
		 * @param string $key Setting key.
		 * @return bool True when the key must be skipped.
		 */
		private static function is_css_property( $key ) {
			if ( self::is_copy_suffix( $key ) ) {
				return false;
			}

			$key = strtolower( $key );

			foreach ( self::CSS_PROPERTIES as $needle ) {
				if ( false !== strpos( $key, $needle ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Whether a key inside a repeater carries styling (exact match, as the editor does inside a repeater).
		 *
		 * @param string $key Key.
		 * @return bool
		 */
		private static function is_css_exact( $key ) {
			return ! self::is_copy_suffix( $key ) && in_array( strtolower( $key ), self::CSS_PROPERTIES, true );
		}

		/**
		 * Whether a key is copy in this kind of widget (WIDGET_KEYS, and the keys that a site or an add-on names with the filter).
		 *
		 * @param string $widget_type The widget type (or the element type of a container).
		 * @param string $key         Setting key.
		 * @return bool
		 */
		private static function is_widget_key( $widget_type, $key ) {
			$keys = self::WIDGET_KEYS;

			if ( has_filter( 'atfpp_elementor_widget_text_keys' ) ) {
				/**
				 * Setting keys that hold text for the reader in one kind of Elementor widget, and that the key rules do not reach.
				 *
				 * A widget of another plugin that keeps its copy in a setting such as `cta_label_2` is translated once the widget type
				 * and the key are listed here. The result is a list of keys by widget type, as in `array( 'my-widget' => array( 'cta_text' ) )`.
				 *
				 * @param array<string, string[]> $keys Setting keys by widget type.
				 */
				$filtered = apply_filters( 'atfpp_elementor_widget_text_keys', $keys );
				$keys     = is_array( $filtered ) ? $filtered : $keys;
			}

			return isset( $keys[ $widget_type ] ) && is_array( $keys[ $widget_type ] ) && in_array( $key, $keys[ $widget_type ], true );
		}

		/**
		 * Whether a setting key names translatable copy.
		 *
		 * @param string $key Setting key.
		 * @return bool True when the key holds copy.
		 */
		private static function is_translatable_key( $key ) {
			if ( self::is_copy_suffix( $key ) ) {
				return true;
			}

			$lower = strtolower( $key );

			foreach ( self::DYNAMIC_SUBSTRINGS as $needle ) {
				if ( false !== strpos( $lower, $needle ) ) {
					return true;
				}
			}

			return in_array( $key, self::STATIC_KEYS, true );
		}

		/**
		 * A fingerprint of every string that is read, to know the page did not change before it is written.
		 *
		 * @param array[] $items Items of collect().
		 * @return string
		 */
		private static function hash_of( array $items ) {
			$parts = array();

			foreach ( $items as $item ) {
				if ( '' === $item['reason'] ) {
					$parts[] = array( $item['ref'], $item['value'] );
				}
			}

			return hash( 'sha256', (string) wp_json_encode( $parts ) );
		}

		/**
		 * Give a translated text the entity style of its source.
		 *
		 * ATFPP_Html_Units writes a bare ampersand as `&amp;`, which is right in a page. A title of an Elementor widget
		 * is saved as it was typed, with a bare `&`, and the editor shows the stored text in its input, so a source with no
		 * entity keeps none.
		 *
		 * @param string $source Source text.
		 * @param string $text   Translated text.
		 * @return string
		 */
		private static function keep_entity_style( $source, $text ) {
			foreach ( array(
				'&amp;' => '&',
				'&lt;'  => '<',
				'&gt;'  => '>',
			) as $entity => $character ) {
				if ( false === strpos( $source, $entity ) ) {
					$text = str_replace( $entity, $character, $text );
				}
			}

			return $text;
		}

		/**
		 * Set a string in the tree.
		 *
		 * @param array $tree The tree. Changed.
		 * @param array $path Keys from the root to the string.
		 * @param mixed $text The new string.
		 * @return bool False when the place does not exist.
		 */
		private static function set_in( array &$tree, array $path, $text ) {
			$current = &$tree;

			foreach ( $path as $key ) {
				if ( ! is_array( $current ) || ! array_key_exists( $key, $current ) ) {
					return false;
				}

				$current = &$current[ $key ];
			}

			if ( ! is_string( $current ) ) {
				return false;
			}

			$current = $text;

			return true;
		}

		/**
		 * The shape of a tree: every key, and every value that is not a string, with the strings emptied.
		 *
		 * @param mixed $node A part of the tree.
		 * @return mixed
		 */
		private static function skeleton( $node ) {
			if ( is_array( $node ) ) {
				$shape = array();

				foreach ( $node as $key => $value ) {
					$shape[ $key ] = self::skeleton( $value );
				}

				return $shape;
			}

			return is_string( $node ) ? '' : $node;
		}
	}
}
