<?php
/**
 * Segments of a block editor post: what to translate, and the way back.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Segmenter_Gutenberg' ) ) {
	/**
	 * Reads a post with blocks into segments and writes translated segments back.
	 *
	 * Text comes from two places in a block. The attributes named by the translation rules (ATFP_Helper rules, from
	 * the bundled and the active plugins' and theme's wpml-config.xml and the custom block rules) and the visible text
	 * of the HTML of the block (innerContent), for every block that is not in the skip list, with or without a rule.
	 * The `xpaths` of a rule are not used: all visible text of the block is translated. An attribute of a block
	 * that has no rule is never translated. The HTML is read with ATFPP_Html_Units.
	 *
	 * When an attribute holds the same text as a part of the HTML of its block (a button text, for example), both
	 * are one segment, so the block stays valid in the editor. The segment lists the attribute in `also`.
	 *
	 * extract() and apply() walk the blocks in the same way, so a ref found by extract() is found again by apply().
	 */
	final class ATFPP_Segmenter_Gutenberg {

		/**
		 * Blocks that are not translated: media, code and a list that WordPress builds on its own.
		 */
		const SKIP_BLOCKS = array( 'core/embed', 'core/video', 'core/audio', 'core/file', 'core/shortcode', 'core/code', 'core/page-list' );

		/**
		 * Blocks whose text is in a `pre` element. The HTML of other blocks never has its `pre` content translated.
		 */
		const PRE_BLOCKS = array( 'core/preformatted', 'core/verse' );

		/**
		 * Find the segments of a post.
		 *
		 * Each segment has `ref`, `type` (text or attr), `text` (what the translator gets), `source` (the original
		 * bytes), `label` (for a warning, such as "Content, block 3") and, when an attribute has the same text,
		 * `also`. `skipped` lists the parts of the HTML that could not be proven (see ATFPP_Html_Units::extract()).
		 *
		 * @param WP_Post $post The post.
		 * @return array `builder`, `content_hash`, `segments` and `skipped`.
		 */
		public static function extract( WP_Post $post ) {
			$content = (string) $post->post_content;
			$blocks  = parse_blocks( $content );
			$out     = self::new_output();

			self::walk( $blocks, array(), self::context( null ), $out );

			return array(
				'builder'      => ATFPP_Editor_Detector::BLOCK,
				'content_hash' => hash( 'sha256', $content ),
				'segments'     => $out['segments'],
				'skipped'      => $out['skipped'],
			);
		}

		/**
		 * Write translations into the blocks of a post. The post is not saved.
		 *
		 * A translation that can not be used (see ATFPP_Html_Units::rebuild()) and a segment without a translation
		 * keep their source text and are listed in `missing`. When the rebuilt post does not have the same blocks,
		 * in the same tree, as the original, nothing is returned but an error.
		 *
		 * @param WP_Post $post         The same post, with the same content, that extract() read.
		 * @param array   $set          The result of extract().
		 * @param array   $translations Translated text by ref.
		 * @return array|WP_Error `content`, `applied` (number of texts written) and `missing` (refs), or an error.
		 */
		public static function apply( WP_Post $post, array $set, array $translations ) {
			$content = (string) $post->post_content;

			if ( empty( $set['content_hash'] ) || ! hash_equals( (string) $set['content_hash'], hash( 'sha256', $content ) ) ) {
				return new WP_Error( 'atfpp_source_changed', __( 'The page changed while it was being translated. Nothing was changed.', 'automatic-translations-for-polylang' ) );
			}

			$blocks = parse_blocks( $content );
			$out    = self::new_output();

			self::walk( $blocks, array(), self::context( $translations ), $out );

			if ( 0 === $out['applied'] ) {
				return array(
					'content' => $content,
					'applied' => 0,
					'missing' => $out['missing'],
				);
			}

			$rebuilt = serialize_blocks( $blocks );

			if ( self::shape( parse_blocks( $rebuilt ) ) !== self::shape( parse_blocks( $content ) ) ) {
				return new WP_Error( 'atfpp_structure_changed', __( 'The page structure could not be rebuilt safely. Nothing was changed.', 'automatic-translations-for-polylang' ) );
			}

			return array(
				'content' => $rebuilt,
				'applied' => $out['applied'],
				'missing' => $out['missing'],
			);
		}

		/**
		 * The lists that a walk fills.
		 *
		 * @return array
		 */
		private static function new_output() {
			return array(
				'segments' => array(),
				'skipped'  => array(),
				'applied'  => 0,
				'missing'  => array(),
				'done'     => array(),
			);
		}

		/**
		 * The text inside a tag that wraps all of it, as in `<x1>Buy now</x1>`. Any other text is returned as it is.
		 *
		 * @param string $text Text with placeholders.
		 * @return string
		 */
		private static function unwrap( $text ) {
			$length = strlen( $text );

			// "<x", digits, ">", then anything, then "</x", the same digits and ">" at the end.
			if ( $length < 7 || '<x' !== substr( $text, 0, 2 ) ) {
				return $text;
			}

			$at = 2;

			while ( $at < $length && $text[ $at ] >= '0' && $text[ $at ] <= '9' ) {
				++$at;
			}

			if ( 2 === $at || $at >= $length || '>' !== $text[ $at ] ) {
				return $text;
			}

			$digits = substr( $text, 2, $at - 2 );
			$close  = '</x' . $digits . '>';
			$size   = strlen( $close );

			$stop = $length;

			// The end of the pattern also matches before a line feed at the very end.
			if ( "\n" === $text[ $length - 1 ] ) {
				--$stop;
			}

			if ( $at + 1 + $size > $stop || substr( $text, $stop - $size, $size ) !== $close ) {
				return $text;
			}

			return substr( $text, $at + 1, $stop - $size - $at - 1 );
		}

		/**
		 * What a walk needs: the translation rules, the skip list and, when writing, the translations.
		 *
		 * @param array|null $translations Translated text by ref, or null when reading.
		 * @return array
		 */
		private static function context( $translations ) {
			$parsed = ATFP_Helper::get_instance()->get_translatable_block_parse_rules();

			/**
			 * Block types that are not translated.
			 *
			 * @param string[] $blocks Block names, such as core/code.
			 */
			$skip = apply_filters( 'atfpp_gutenberg_skip_block_types', self::SKIP_BLOCKS );

			return array(
				'rules'        => isset( $parsed['AtfpBlockParseRules'] ) ? $parsed['AtfpBlockParseRules'] : array(),
				'defaults'     => isset( $parsed['AtfpBlockDefaults'] ) ? $parsed['AtfpBlockDefaults'] : array(),
				'skip'         => is_array( $skip ) ? $skip : self::SKIP_BLOCKS,
				'translations' => $translations,
			);
		}

		/**
		 * Go through a list of blocks and the blocks inside them.
		 *
		 * @param array $blocks  Blocks. The list is changed when writing.
		 * @param int[] $path    Position of the list inside its parents.
		 * @param array $context The result of context().
		 * @param array $out     The lists to fill. Changed.
		 * @return void
		 */
		private static function walk( array &$blocks, array $path, array $context, array &$out ) {
			foreach ( $blocks as $index => &$block ) {
				$here    = array_merge( $path, array( $index ) );
				$name    = $block['blockName'];
				$numbers = array();

				foreach ( $here as $position ) {
					$numbers[] = $position + 1;
				}

				$label = sprintf(
					/* translators: %s: position of the block in the post, such as 3 or 3.1. */
					__( 'Content, block %s', 'automatic-translations-for-polylang' ),
					implode( '.', $numbers )
				);

				if ( null === $name || ! in_array( $name, $context['skip'], true ) ) {
					self::block( $block, $context, 'content/blk:' . implode( '.', $here ), $label, $out );
				}

				if ( ! empty( $block['innerBlocks'] ) ) {
					self::walk( $block['innerBlocks'], $here, $context, $out );
				}
			}

			unset( $block );
		}

		/**
		 * Read or write the text of one block, without its inner blocks.
		 *
		 * @param array  $block   The block. Changed when writing.
		 * @param array  $context The result of context().
		 * @param string $ref     Ref of the block.
		 * @param string $label   Label of the block.
		 * @param array  $out     The lists to fill. Changed.
		 * @return void
		 */
		private static function block( array &$block, array $context, $ref, $label, array &$out ) {
			$writing   = null !== $context['translations'];
			$counters  = array(
				'text' => 0,
				'attr' => array(),
			);
			$chunks    = array();
			$text_refs = array();

			if ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
				foreach ( $block['innerContent'] as $index => $chunk ) {
					if ( ! is_string( $chunk ) || '' === trim( $chunk ) ) {
						continue;
					}

					$found = ATFPP_Html_Units::extract( $chunk, self::units_options( $block['blockName'] ) );
					$refs  = self::unit_refs( $found['units'], $ref, $counters );

					self::add_skipped( $found['skipped'], $ref, $label, $writing, $out );

					$chunks[ $index ] = array(
						'units' => $found['units'],
						'refs'  => $refs,
					);

					foreach ( $found['units'] as $position => $unit ) {
						if ( 'text' !== $unit['type'] ) {
							continue;
						}

						$inner = self::unwrap( $unit['text'] );

						if ( ! isset( $text_refs[ $unit['text'] ] ) ) {
							$text_refs[ $unit['text'] ] = array(
								'ref'   => $refs[ $position ],
								'strip' => false,
							);
						}

						if ( $inner !== $unit['text'] && ! isset( $text_refs[ $inner ] ) ) {
							$text_refs[ $inner ] = array(
								'ref'   => $refs[ $position ],
								'strip' => true,
							);
						}
					}
				}
			}

			$attributes = self::attribute_segments( $block, $context, $ref, $text_refs, $writing, $label, $out );

			if ( $writing ) {
				self::write_block( $block, $context['translations'], $chunks, $attributes, $out );
				return;
			}

			$also = array();

			foreach ( $attributes as $attribute ) {
				if ( '' !== $attribute['alias'] ) {
					$also[ $attribute['alias'] ][] = $attribute['refs'][0];
				}
			}

			foreach ( $chunks as $chunk ) {
				foreach ( $chunk['units'] as $position => $unit ) {
					$ref_of_unit = $chunk['refs'][ $position ];

					$out['segments'][] = self::segment( $unit, $ref_of_unit, $label, isset( $also[ $ref_of_unit ] ) ? $also[ $ref_of_unit ] : array() );
				}
			}

			foreach ( $attributes as $attribute ) {
				if ( '' !== $attribute['alias'] ) {
					continue;
				}

				foreach ( $attribute['units'] as $position => $unit ) {
					$out['segments'][] = self::segment(
						$unit,
						$attribute['refs'][ $position ],
						sprintf(
							/* translators: 1: label of the block, such as "Content, block 3". 2: name of the block attribute. */
							__( '%1$s, attribute %2$s', 'automatic-translations-for-polylang' ),
							$label,
							implode( '.', $attribute['path'] )
						),
						array()
					);
				}
			}
		}

		/**
		 * The texts of the attributes of a block that its rule names.
		 *
		 * @param array  $block     The block.
		 * @param array  $context   The result of context().
		 * @param string $ref       Ref of the block.
		 * @param array  $text_refs Ref of each text of the HTML of the block, by the text, and `strip`: whether a tag that wraps the text is cut off.
		 * @param bool   $writing   True when writing.
		 * @param string $label     Label of the block.
		 * @param array  $out       The lists to fill. Changed.
		 * @return array Each has `path`, `value`, `units`, `refs`, `alias` (the ref of the text in the HTML that is the same text, or an empty string) and `strip`.
		 */
		private static function attribute_segments( array $block, array $context, $ref, array $text_refs, $writing, $label, array &$out ) {
			$name = $block['blockName'];

			if ( null === $name || empty( $context['rules'][ $name ] ) || ! is_array( $context['rules'][ $name ] ) ) {
				return array();
			}

			$rule = $context['rules'][ $name ];

			unset( $rule['xpaths'] );

			$attrs    = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			$defaults = isset( $context['defaults'][ $name ] ) ? $context['defaults'][ $name ] : array();
			$result   = array();

			foreach ( self::attribute_values( $rule, $attrs, $defaults ) as $found ) {
				$prefix = $ref . '/attr:' . implode( '.', $found['path'] );
				$units  = ATFPP_Html_Units::extract( $found['value'] );

				self::add_skipped( $units['skipped'], $ref, $label, $writing, $out );

				$single = 1 === count( $units['units'] ) && 'text' === $units['units'][0]['type'];
				$local  = array(
					'text' => 0,
					'attr' => array(),
				);

				$same = $single && isset( $text_refs[ $units['units'][0]['text'] ] ) ? $text_refs[ $units['units'][0]['text'] ] : array(
					'ref'   => '',
					'strip' => false,
				);

				$result[] = array(
					'path'  => $found['path'],
					'value' => $found['value'],
					'units' => $units['units'],
					'refs'  => $single ? array( $prefix ) : self::unit_refs( $units['units'], $prefix, $local ),
					'alias' => $same['ref'],
					'strip' => $same['strip'],
				);
			}

			return $result;
		}

		/**
		 * The options that ATFPP_Html_Units::extract() gets for the HTML of a block.
		 *
		 * @param string|null $name Block name.
		 * @return array
		 */
		private static function units_options( $name ) {
			return in_array( $name, self::PRE_BLOCKS, true ) ? array( 'translate_tags' => array( 'pre' ) ) : array();
		}

		/**
		 * The attribute values that a rule names.
		 *
		 * A top level attribute that is missing or empty and has a default in the block type is read with that default
		 * (WordPress leaves an attribute out of the comment while it has its default).
		 *
		 * @param array $rule     The rule without `xpaths`: attribute names with true, or a rule for a nested value.
		 * @param array $attrs    The attributes of the block.
		 * @param array $defaults Default text by attribute name.
		 * @return array Each has `path` and `value`.
		 */
		private static function attribute_values( array $rule, array $attrs, array $defaults ) {
			$found = array();

			foreach ( $rule as $key => $sub ) {
				$has = array_key_exists( $key, $attrs ) && null !== $attrs[ $key ] && '' !== $attrs[ $key ];

				if ( true === $sub && ! $has && isset( $defaults[ $key ] ) && is_string( $defaults[ $key ] ) && '' !== $defaults[ $key ] ) {
					$found[] = array(
						'path'  => array( $key ),
						'value' => $defaults[ $key ],
					);

					continue;
				}

				if ( array_key_exists( $key, $attrs ) ) {
					self::values_by_rule( $sub, $attrs[ $key ], array( $key ), $found );
				}
			}

			return $found;
		}

		/**
		 * Follow a rule down into a value.
		 *
		 * `true` takes a text. A list rule (`array( rule )`) applies its rule to every item of a list. A map rule names
		 * the keys to follow; when the value is a list, the map is applied to every item.
		 *
		 * @param mixed $rule  true, or an array.
		 * @param mixed $value The value of the attribute at this place.
		 * @param array $path  Keys from the attributes of the block to this place.
		 * @param array $found The texts found. Changed.
		 * @return void
		 */
		private static function values_by_rule( $rule, $value, array $path, array &$found ) {
			if ( true === $rule ) {
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					$found[] = array(
						'path'  => $path,
						'value' => $value,
					);
				}

				return;
			}

			if ( ! is_array( $rule ) || ! is_array( $value ) ) {
				return;
			}

			if ( isset( $rule[0] ) && array_keys( $rule ) === range( 0, count( $rule ) - 1 ) ) {
				foreach ( $value as $key => $item ) {
					self::values_by_rule( $rule[0], $item, array_merge( $path, array( $key ) ), $found );
				}

				return;
			}

			// A map rule on a list (a repeater such as the tabs of a block) applies to every item of the list.
			if ( ! empty( $value ) && array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
				foreach ( $value as $key => $item ) {
					self::values_by_rule( $rule, $item, array_merge( $path, array( $key ) ), $found );
				}

				return;
			}

			foreach ( $rule as $key => $sub ) {
				if ( array_key_exists( $key, $value ) ) {
					self::values_by_rule( $sub, $value[ $key ], array_merge( $path, array( $key ) ), $found );
				}
			}
		}

		/**
		 * Write the translations into one block.
		 *
		 * @param array $block        The block. Changed.
		 * @param array $translations Translated text by ref.
		 * @param array $chunks       The parts of innerContent with their units and refs, by position.
		 * @param array $attributes   The result of attribute_segments().
		 * @param array $out          The lists to fill. Changed.
		 * @return void
		 */
		private static function write_block( array &$block, array $translations, array $chunks, array $attributes, array &$out ) {
			$changed = false;

			foreach ( $chunks as $index => $chunk ) {
				$rebuilt = self::rebuild( $block['innerContent'][ $index ], $chunk['units'], $chunk['refs'], $translations, true, $out );

				if ( $rebuilt !== $block['innerContent'][ $index ] ) {
					$block['innerContent'][ $index ] = $rebuilt;
					$changed                         = true;
				}
			}

			foreach ( $attributes as $attribute ) {
				// The attribute gets the translation of the same text in the HTML, but only when that text was written.
				if ( '' !== $attribute['alias'] && isset( $out['done'][ $attribute['alias'] ] ) ) {
					$translations[ $attribute['refs'][0] ] = $attribute['strip'] ? self::unwrap( $translations[ $attribute['alias'] ] ) : $translations[ $attribute['alias'] ];
				}

				$rebuilt = self::rebuild( $attribute['value'], $attribute['units'], $attribute['refs'], $translations, '' === $attribute['alias'], $out );

				if ( $rebuilt !== $attribute['value'] ) {
					self::set_value( $block['attrs'], $attribute['path'], $rebuilt );
				}
			}

			if ( $changed ) {
				$block['innerHTML'] = implode( '', array_filter( $block['innerContent'], 'is_string' ) );
			}
		}

		/**
		 * Write the translations into one string.
		 *
		 * @param string $html         The string.
		 * @param array  $units        Its units (ATFPP_Html_Units::extract()).
		 * @param array  $refs         The ref of each unit, by position.
		 * @param array  $translations Translated text by ref.
		 * @param bool   $report       True to list the texts that were not written in `missing`.
		 * @param array  $out          The lists to fill. Changed.
		 * @return string
		 */
		private static function rebuild( $html, array $units, array $refs, array $translations, $report, array &$out ) {
			$given = array();
			$mine  = array();

			foreach ( $units as $position => $unit ) {
				$mine[ $unit['ref'] ] = $refs[ $position ];

				if ( isset( $translations[ $refs[ $position ] ] ) ) {
					$given[ $unit['ref'] ] = $translations[ $refs[ $position ] ];
				}
			}

			$result = ATFPP_Html_Units::rebuild( $html, $units, $given );

			$out['applied'] += $result['applied'];
			$lost            = array_flip( $result['missing'] );

			foreach ( array_keys( $given ) as $unit_ref ) {
				if ( ! isset( $lost[ $unit_ref ] ) ) {
					$out['done'][ $mine[ $unit_ref ] ] = true;
				}
			}

			if ( $report ) {
				foreach ( $result['missing'] as $unit_ref ) {
					$out['missing'][] = $mine[ $unit_ref ];
				}
			}

			return $result['html'];
		}

		/**
		 * Set a value in nested arrays. A key that is not there is made only at the top level.
		 *
		 * @param array $target The arrays. Changed.
		 * @param array $path   Keys from the first array to the value.
		 * @param mixed $value  The value.
		 * @return void
		 */
		private static function set_value( array &$target, array $path, $value ) {
			$key = array_shift( $path );

			if ( ! $path ) {
				$target[ $key ] = $value;
				return;
			}

			if ( isset( $target[ $key ] ) && is_array( $target[ $key ] ) ) {
				self::set_value( $target[ $key ], $path, $value );
			}
		}

		/**
		 * Refs for the units of one string, in the order they appear.
		 *
		 * @param array  $units    Units (ATFPP_Html_Units::extract()).
		 * @param string $prefix   Start of every ref.
		 * @param array  $counters Number of texts, and of attributes by name, given a ref so far. Changed.
		 * @return string[] Refs by position.
		 */
		private static function unit_refs( array $units, $prefix, array &$counters ) {
			$refs = array();

			foreach ( $units as $position => $unit ) {
				if ( 'text' === $unit['type'] ) {
					$refs[ $position ] = $prefix . '/html:' . $counters['text']++;
					continue;
				}

				$name = $unit['attr'];

				$counters['attr'][ $name ] = isset( $counters['attr'][ $name ] ) ? $counters['attr'][ $name ] + 1 : 0;
				$refs[ $position ]         = $prefix . '/html-attr:' . $name . ':' . $counters['attr'][ $name ];
			}

			return $refs;
		}

		/**
		 * A segment of the result of extract().
		 *
		 * @param array    $unit  Unit.
		 * @param string   $ref   Ref.
		 * @param string   $label Label.
		 * @param string[] $also  Refs of attributes that have the same text.
		 * @return array
		 */
		private static function segment( array $unit, $ref, $label, array $also ) {
			$segment = array(
				'ref'    => $ref,
				'type'   => $unit['type'],
				'text'   => $unit['text'],
				'source' => $unit['source'],
				'label'  => $label,
			);

			if ( $also ) {
				$segment['also'] = $also;
			}

			return $segment;
		}

		/**
		 * Add the parts that could not be proven to the result, once, while reading.
		 *
		 * @param array  $skipped Skipped entries of ATFPP_Html_Units::extract().
		 * @param string $ref     Ref of the block.
		 * @param string $label   Label of the block.
		 * @param bool   $writing True when writing: nothing is added.
		 * @param array  $out     The lists to fill. Changed.
		 * @return void
		 */
		private static function add_skipped( array $skipped, $ref, $label, $writing, array &$out ) {
			if ( $writing ) {
				return;
			}

			foreach ( $skipped as $entry ) {
				$out['skipped'][] = array_merge(
					$entry,
					array(
						'ref'   => $ref,
						'label' => $label,
					)
				);
			}
		}

		/**
		 * The shape of a list of blocks: names, and the places of the inner blocks, with no text.
		 *
		 * @param array $blocks Blocks from parse_blocks().
		 * @return array
		 */
		private static function shape( array $blocks ) {
			$shape = array();

			foreach ( $blocks as $block ) {
				$shape[] = array(
					$block['blockName'],
					array_map( 'is_null', $block['innerContent'] ),
					self::shape( $block['innerBlocks'] ),
				);
			}

			return $shape;
		}
	}
}
