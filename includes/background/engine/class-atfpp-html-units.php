<?php
/**
 * Text units of an HTML string, with byte offsets on the original text.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Html_Units' ) ) {
	/**
	 * Finds the texts to translate in an HTML string and puts the translations back.
	 *
	 * The HTML is never rebuilt from a DOM. The units are found on the original string, each one with its
	 * start and length in bytes, and a translation is written over exactly those bytes, from the last unit to the
	 * first. Every byte outside a translated unit stays as it was.
	 *
	 * A unit is the inner HTML of a block (a paragraph, a heading, a list item, text between two blocks). Inline tags
	 * in it become the placeholders `<x1>...</x1>` and `<x2/>`, so the translator never sees their attributes. The
	 * text of `alt`, `title`, `aria-label`, `aria-description` and `placeholder` attributes is a unit of its own.
	 *
	 * DOMDocument is used only to prove the result: a unit is trusted only when the tags found here are the same
	 * tags, in the same order, that the DOM parser finds. Units after the first difference are listed in `skipped`.
	 */
	final class ATFPP_Html_Units {

		/**
		 * Tags that stay inside a unit and become placeholders.
		 */
		const INLINE_TAGS = array( 'a', 'abbr', 'acronym', 'b', 'bdo', 'big', 'br', 'cite', 'code', 'del', 'dfn', 'em', 'i', 'img', 'ins', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var', 'wbr' );

		/**
		 * Inline tags that only style the text. A translation that lost one of them is still used.
		 */
		const FORMATTING_TAGS = array( 'b', 'big', 'del', 'em', 'i', 'ins', 'mark', 's', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'tt', 'u' );

		/**
		 * Styling tags whose loss is reported: bold and italic. The translation is still used (see restore()).
		 */
		const EMPHASIS_TAGS = array( 'b', 'strong', 'i', 'em' );

		/**
		 * Most lines kept in `$lost_emphasis` in one request.
		 */
		const MAX_LOST = 50;

		/**
		 * The lines (text without tags) whose bold or italic tag the translation lost, since take_lost_emphasis() was called last.
		 *
		 * @var string[]
		 */
		private static $lost_emphasis = array();

		/**
		 * Tags without a closing tag.
		 */
		const VOID_TAGS = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

		/**
		 * Tags whose content is never translated.
		 */
		const EXCLUDED_TAGS = array( 'script', 'style', 'noscript', 'pre', 'textarea', 'svg', 'math', 'iframe', 'object', 'embed', 'template' );

		/**
		 * Inline tags whose whole element, content included, stays as one placeholder and is never translated.
		 */
		const OPAQUE_TAGS = array( 'code', 'kbd', 'samp' );

		/**
		 * ASCII whitespace characters, matching PCRE `\s` in ASCII mode.
		 */
		const ASCII_SPACES = " \t\n\r\f\x0B";

		/**
		 * Multibyte Unicode space characters matched by PCRE `\s` in UTF-8 mode and explicit Unicode spaces.
		 */
		const UNICODE_SPACES = array(
			"\u{0085}",
			"\u{00A0}",
			"\u{1680}",
			"\u{180E}",
			"\u{2000}",
			"\u{2001}",
			"\u{2002}",
			"\u{2003}",
			"\u{2004}",
			"\u{2005}",
			"\u{2006}",
			"\u{2007}",
			"\u{2008}",
			"\u{2009}",
			"\u{200A}",
			"\u{2028}",
			"\u{2029}",
			"\u{202F}",
			"\u{205F}",
			"\u{3000}",
		);

		/**
		 * Block tags unwrapped by normalize() when they wrap the whole unit.
		 */
		const NORMALIZE_WRAP_TAGS = array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'td', 'th', 'figcaption', 'blockquote' );

		/**
		 * Attributes whose value is text for the reader.
		 */
		const TRANSLATABLE_ATTRS = array( 'alt', 'title', 'aria-label', 'aria-description', 'placeholder' );

		/**
		 * Tags that end an open paragraph when they start.
		 */
		const PARAGRAPH_ENDERS = array( 'address', 'article', 'aside', 'blockquote', 'details', 'div', 'dl', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'main', 'menu', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul' );


		/**
		 * Find the units of an HTML string.
		 *
		 * Text units have `ref` html:N, `offset` and `length` in bytes, `source` (the original bytes), `tag` (the block
		 * they are in), `text` (what the translator gets, with placeholders) and `tag_map` (what each placeholder stands
		 * for). Attribute units have `ref` html-attr:NAME:N, `attr`, `text` (the decoded value) and `parent`, the ref of
		 * the text unit that holds the tag, or an empty string when the tag is outside every text unit.
		 *
		 * @param string $html    HTML, or any text.
		 * @param array  $options `translate_tags`: tags of EXCLUDED_TAGS whose content is translated in this call, such as `pre` for a preformatted block.
		 * @return array `units` and `skipped`. Each skipped entry has `offset`, `length`, `reason` and `excerpt`.
		 */
		public static function extract( $html, array $options = array() ) {
			$html     = (string) $html;
			$excluded = array_values( array_diff( self::EXCLUDED_TAGS, isset( $options['translate_tags'] ) ? (array) $options['translate_tags'] : array() ) );
			$result   = array(
				'units'   => array(),
				'skipped' => array(),
			);

			if ( '' === trim( $html ) ) {
				return $result;
			}

			$els = self::build_tree( $html );

			if ( null === $els ) {
				$result['skipped'][] = self::skipped( $html, 0, strlen( $html ), 'parse_failed' );

				return $result;
			}

			$trusted = self::trusted_end( $els, $html );
			$runs    = array();

			self::collect_runs( $els, 0, $runs, $excluded );

			$units      = array();
			$attr_units = array();
			$ranges     = array();

			foreach ( $runs as $run ) {
				$unit = self::run_to_unit( $els, $html, $run );

				if ( null === $unit ) {
					continue;
				}

				if ( $unit['offset'] + $unit['length'] > $trusted ) {
					$result['skipped'][] = self::skipped( $html, $unit['offset'], $unit['length'], 'markup_unproven' );
					continue;
				}

				$unit['ref'] = 'html:' . count( $units );
				$ranges[]    = array( $unit['offset'], $unit['offset'] + $unit['length'] );
				$units[]     = $unit;

				foreach ( $unit['attrs'] as $found ) {
					$attr_units[] = array_merge( $found, array( 'parent' => $unit['ref'] ) );
				}
			}

			$excluded_ranges = array();

			foreach ( $els as $el ) {
				if ( in_array( $el['tag'], $excluded, true ) ) {
					$excluded_ranges[] = array( $el['open_start'], $el['close_end'] );
				}
			}

			$in_unit     = 0;
			$in_excluded = 0;

			foreach ( $els as $index => $el ) {
				if ( 0 === $index || self::covers( $ranges, $el['open_start'], $in_unit ) || self::covers( $excluded_ranges, $el['open_start'], $in_excluded ) ) {
					continue;
				}

				foreach ( self::attributes_of( $html, $el['tag'], $el['open_start'], $el['open_end'] ) as $found ) {
					if ( $el['open_end'] > $trusted ) {
						$result['skipped'][] = self::skipped( $html, $found['offset'], $found['length'], 'markup_unproven' );
						continue;
					}

					$attr_units[] = array_merge(
						$found,
						array(
							'parent' => '',
							'tag_id' => 0,
							'rel'    => 0,
						)
					);
				}
			}

			usort(
				$attr_units,
				static function ( $a, $b ) {
					return $a['offset'] <=> $b['offset'];
				}
			);

			$counters = array();

			foreach ( $attr_units as $index => $attr_unit ) {
				$name                 = $attr_unit['attr'];
				$counters[ $name ]    = isset( $counters[ $name ] ) ? $counters[ $name ] + 1 : 0;
				$attr_unit['ref']     = 'html-attr:' . $name . ':' . $counters[ $name ];
				$attr_units[ $index ] = $attr_unit;
			}

			foreach ( $units as $index => $unit ) {
				unset( $units[ $index ]['attrs'] );
			}

			$all = array_merge( $units, $attr_units );

			usort(
				$all,
				static function ( $a, $b ) {
					return $a['offset'] <=> $b['offset'];
				}
			);

			$result['units'] = $all;

			return $result;
		}

		/**
		 * Write translations over the units of an HTML string.
		 *
		 * A translation is used only when its placeholders are valid (see restore()). The other units stay as they were
		 * and are listed in `missing`, together with the units that got no translation.
		 *
		 * @param string $html         The same HTML that extract() was given.
		 * @param array  $units        The `units` of extract().
		 * @param array  $translations Translated text by unit ref.
		 * @return array `html`, `applied` (number of units written) and `missing` (refs).
		 */
		public static function rebuild( $html, array $units, array $translations ) {
			$html    = (string) $html;
			$missing = array();
			$items   = array();
			$nested  = array();

			foreach ( $units as $unit ) {
				if ( 'attr' === $unit['type'] && '' !== $unit['parent'] ) {
					$nested[ $unit['parent'] ][] = $unit;
				}
			}

			foreach ( $units as $unit ) {
				$ref = $unit['ref'];

				if ( 'attr' === $unit['type'] && '' !== $unit['parent'] ) {
					if ( empty( $translations[ $ref ] ) || ! is_string( $translations[ $ref ] ) ) {
						$missing[] = $ref;
					}

					continue;
				}

				if ( ! isset( $translations[ $ref ] ) || ! is_string( $translations[ $ref ] ) || '' === trim( $translations[ $ref ] ) ) {
					$missing[] = $ref;
					continue;
				}

				$replacement = 'attr' === $unit['type']
					? esc_attr( $translations[ $ref ] )
					: self::restore( $unit, $translations[ $ref ], isset( $nested[ $ref ] ) ? $nested[ $ref ] : array(), $translations );

				if ( null === $replacement ) {
					$missing[] = $ref;
					continue;
				}

				$items[ $ref ] = array( $unit['offset'], $unit['length'], $replacement );
			}

			usort(
				$items,
				static function ( $a, $b ) {
					return $b[0] <=> $a[0];
				}
			);

			$length  = strlen( $html );
			$applied = 0;
			$floor   = PHP_INT_MAX;

			foreach ( $items as $item ) {
				list( $offset, $size, $replacement ) = $item;

				if ( $offset < 0 || $size < 0 || $offset + $size > $length || $offset + $size > $floor ) {
					continue;
				}

				$html  = substr_replace( $html, $replacement, $offset, $size );
				$floor = $offset;
				++$applied;
			}

			return array(
				'html'    => $html,
				'applied' => $applied,
				'missing' => $missing,
			);
		}

		/**
		 * The lines whose bold or italic tag a translation lost since the last call, and forget them. Call it once before a write to
		 * start empty, and once after it.
		 *
		 * @return string[] Text of each line, without tags.
		 */
		public static function take_lost_emphasis() {
			$lines               = self::$lost_emphasis;
			self::$lost_emphasis = array();

			return $lines;
		}

		/**
		 * The text of a unit as it is used to make a translation memory key.
		 *
		 * Entities are decoded, runs of white space become one space, the text is trimmed, and one outer block tag
		 * (p, h1 to h6, li, td, th, figcaption, blockquote) is removed. Other markup and attributes are kept.
		 *
		 * @param string $html Inner HTML of a unit, or the unit with its block tag.
		 * @return string
		 */
		public static function normalize( $html ) {
			$text = html_entity_decode( (string) $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
				return trim( self::collapse_ascii_spaces( $text ) );
			}

			$text = trim( self::collapse_ascii_spaces( str_replace( self::UNICODE_SPACES, ' ', $text ) ), ' ' );
			$len  = strlen( $text );

			if ( $len >= 7 && '<' === $text[0] && '>' === $text[ $len - 1 ] ) {
				$name_len = strspn( $text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789', 1 );
				$tag      = strtolower( substr( $text, 1, $name_len ) );

				if ( in_array( $tag, self::NORMALIZE_WRAP_TAGS, true ) ) {
					$after = 1 + $name_len;

					if ( $after < $len && ( '>' === $text[ $after ] || false !== strpos( self::ASCII_SPACES, $text[ $after ] ) ) ) {
						$open_end  = '>' === $text[ $after ] ? $after : strpos( $text, '>', $after );
						$close     = '</' . $tag . '>';
						$close_len = strlen( $close );

						if ( false !== $open_end && $open_end < $len - $close_len && 0 === strcasecmp( substr( $text, $len - $close_len ), $close ) ) {
							$inner = substr( $text, $open_end + 1, $len - $close_len - $open_end - 1 );

							if ( false === stripos( $inner, $close ) ) {
								$text = trim( $inner, ' ' );
							}
						}
					}
				}
			}

			return $text;
		}

		/**
		 * Check a translated unit and turn its placeholders back into the original tags.
		 *
		 * Every placeholder must be one the unit has. A tag that has to stay (a link, a line break, anything that is not
		 * only styling) must come back exactly once, an opening and a closing placeholder in the right order. A styling
		 * tag (see FORMATTING_TAGS) that did not come back right is dropped and the text stays. The remaining
		 * placeholders must be nested properly. The text between the placeholders is cleaned with wp_kses().
		 *
		 * @param array  $unit         A text unit of extract().
		 * @param string $translated   Translated text with placeholders.
		 * @param array  $attr_units   Attribute units inside this unit.
		 * @param array  $translations Translated text by unit ref, for those attribute units.
		 * @return string|null The HTML, or null when the translation can not be used.
		 */
		private static function restore( array $unit, $translated, array $attr_units, array $translations ) {
			$tag_map = $unit['tag_map'];
			$parts   = self::split_placeholders( (string) $translated );
			$seen    = array();

			foreach ( $parts as $position => $part ) {
				if ( 1 === $position % 2 ) {
					$found = self::parse_placeholder( $part );
					$id    = $found['id'];

					if ( ! isset( $tag_map[ $id ] ) ) {
						return null;
					}

					$kind                   = $found['close'] ? 'close' : ( $found['self'] ? 'self' : 'open' );
					$seen[ $id ][ $kind ][] = $position;
				}
			}

			$drop = array();

			foreach ( $tag_map as $id => $info ) {
				$state = self::placeholder_state( $info, isset( $seen[ $id ] ) ? $seen[ $id ] : array() );

				if ( 'bad' === $state ) {
					return null;
				}

				if ( 'drop' === $state ) {
					$drop[ $id ] = true;
				}
			}

			$stack = array();

			foreach ( $parts as $position => $part ) {
				if ( 1 !== $position % 2 ) {
					continue;
				}

				$found = self::parse_placeholder( $part );
				$id    = $found['id'];

				if ( isset( $drop[ $id ] ) || $found['self'] ) {
					continue;
				}

				if ( ! $found['close'] ) {
					$stack[] = $id;
				} elseif ( end( $stack ) === $id ) {
					array_pop( $stack );
				} else {
					return null;
				}
			}

			$tag_map = self::patch_attributes( $tag_map, $attr_units, $translations );
			$allowed = array();

			foreach ( $tag_map as $info ) {
				if ( '#raw' !== $info['tag'] ) {
					$allowed[ $info['tag'] ] = array();
				}
			}

			/**
			 * Tags that the translated text of one unit may hold besides its placeholders.
			 *
			 * @param array $allowed Tag names as keys, each with an empty array (no attributes).
			 */
			$allowed = apply_filters( 'atfp/bulk_translation/allowed_tags', $allowed ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Existing public hook, also used by the bulk translation path.
			$html    = '';

			foreach ( $parts as $position => $part ) {
				if ( 0 === $position % 2 ) {
					$html .= self::clean_text( $part, $allowed );
					continue;
				}

				$found = self::parse_placeholder( $part );
				$id    = $found['id'];

				if ( isset( $drop[ $id ] ) ) {
					continue;
				}

				$info  = $tag_map[ $id ];
				$html .= $found['close'] ? $info['close'] : $info['open'];
			}

			// A lost bold or italic tag does not stop the translation; the line is remembered, so the job can say so.
			foreach ( array_keys( $drop ) as $id ) {
				if ( in_array( $tag_map[ $id ]['tag'], self::EMPHASIS_TAGS, true ) && count( self::$lost_emphasis ) < self::MAX_LOST ) {
					self::$lost_emphasis[] = trim( self::strip_placeholders( (string) $unit['text'] ) );
					break;
				}
			}

			return $html;
		}

		/**
		 * Clean the text between two placeholders.
		 *
		 * A `<` that does not start a complete tag is text, so it is written as an entity first. Without that,
		 * wp_kses() would read `5 < 6 and 7 > 3` as one tag and remove the words inside it.
		 *
		 * @param string $text    Text from the translator.
		 * @param array  $allowed Tags that may stay, for wp_kses().
		 * @return string
		 */
		private static function clean_text( $text, array $allowed ) {
			$text = (string) $text;

			// wp_kses() turns every CRLF into LF. A CRLF of the text is kept: its CR is held in a character that the
			// text does not use, and put back after cleaning.
			$hold = '';

			if ( false !== strpos( $text, "\r\n" ) ) {
				$hold = "\u{E000}\u{E001}";

				while ( false !== strpos( $text, $hold ) ) {
					$hold .= "\u{E001}";
				}

				$text = str_replace( "\r\n", $hold . "\n", $text );
			}

			$clean = wp_kses( self::escape_lone_lt( $text ), $allowed );

			return '' === $hold ? $clean : str_replace( $hold, "\r", $clean );
		}

		/**
		 * State of one placeholder in a translation.
		 *
		 * @param array $info `tag`, `self` and `fmt` of the placeholder.
		 * @param array $seen Positions of its tokens in the translation, by `open`, `close` and `self`.
		 * @return string `ok`, `drop` (a styling tag that can be left out) or `bad`.
		 */
		private static function placeholder_state( array $info, array $seen ) {
			$open  = isset( $seen['open'] ) ? $seen['open'] : array();
			$close = isset( $seen['close'] ) ? $seen['close'] : array();
			$self  = isset( $seen['self'] ) ? $seen['self'] : array();

			if ( $info['self'] ) {
				return 1 === count( $self ) && ! $open && ! $close ? 'ok' : 'bad';
			}

			if ( 1 === count( $open ) && 1 === count( $close ) && ! $self && $open[0] < $close[0] ) {
				return 'ok';
			}

			return $info['fmt'] ? 'drop' : 'bad';
		}

		/**
		 * Put translated attribute values into the opening tags of the placeholders.
		 *
		 * @param array $tag_map      What each placeholder stands for.
		 * @param array $attr_units   Attribute units inside the unit.
		 * @param array $translations Translated text by unit ref.
		 * @return array The tag map with the new values.
		 */
		private static function patch_attributes( array $tag_map, array $attr_units, array $translations ) {
			usort(
				$attr_units,
				static function ( $a, $b ) {
					return $b['rel'] <=> $a['rel'];
				}
			);

			foreach ( $attr_units as $attr_unit ) {
				$ref = $attr_unit['ref'];

				if ( empty( $translations[ $ref ] ) || ! is_string( $translations[ $ref ] ) || ! isset( $tag_map[ $attr_unit['tag_id'] ] ) ) {
					continue;
				}

				$tag_map[ $attr_unit['tag_id'] ]['open'] = substr_replace( $tag_map[ $attr_unit['tag_id'] ]['open'], esc_attr( $translations[ $ref ] ), $attr_unit['rel'], $attr_unit['length'] );
			}

			return $tag_map;
		}

		/**
		 * Cut an HTML string into tokens: comments, tags, raw text elements and text.
		 *
		 * @param string $html HTML.
		 * @return array|null Tokens as `array( text, byte offset )`, or null when the pattern failed.
		 */
		private static function tokenize( $html ) {
			$html   = (string) $html;
			$tokens = array();
			$length = strlen( $html );
			$at     = 0;

			while ( $at < $length ) {
				if ( '<' !== $html[ $at ] ) {
					$next = strpos( $html, '<', $at );
					$end  = false === $next ? $length : $next;
				} else {
					$end = self::markup_end( $html, $at, $length );
				}

				$tokens[] = array( substr( $html, $at, $end - $at ), $at );
				$at       = $end;
			}

			return $tokens;
		}

		/**
		 * The byte after the markup that starts at a position: a comment, a CDATA section, a raw text element (script, style,
		 * textarea) with its closing tag, a declaration, a tag, or a single "<" when none of them starts there.
		 *
		 * The string is read with plain string functions, in the order the alternatives were tried before.
		 *
		 * @param string $html   HTML.
		 * @param int    $at     Position of the "<".
		 * @param int    $length Length of the HTML.
		 * @return int
		 */
		private static function markup_end( $html, $at, $length ) {
			if ( '<!--' === substr( $html, $at, 4 ) ) {
				$close = strpos( $html, '-->', $at + 4 );

				if ( false !== $close ) {
					return $close + 3;
				}
			}

			if ( '<![CDATA[' === substr( $html, $at, 9 ) ) {
				$close = strpos( $html, ']]>', $at + 9 );

				if ( false !== $close ) {
					return $close + 3;
				}
			}

			if ( null !== self::raw_name_at( $html, $at + 1, $length ) ) {
				$open = self::quoted_to_gt( $html, $at + 1, $length );

				if ( -1 !== $open ) {
					$scan = $open + 1;

					while ( $scan < $length ) {
						$close = strpos( $html, '</', $scan );

						if ( false === $close ) {
							break;
						}

						$name = self::raw_name_at( $html, $close + 2, $length );

						if ( null !== $name ) {
							$scan_close = $close + 2 + strlen( $name );

							while ( $scan_close < $length && self::is_ascii_space( $html[ $scan_close ] ) ) {
								++$scan_close;
							}

							if ( $scan_close < $length && '>' === $html[ $scan_close ] ) {
								return $scan_close + 1;
							}
						}

						$scan = $close + 2;
					}
				}
			}

			if ( $at + 1 < $length && ( '!' === $html[ $at + 1 ] || '?' === $html[ $at + 1 ] ) ) {
				$close = strpos( $html, '>', $at + 2 );

				if ( false !== $close ) {
					return $close + 1;
				}
			}

			$scan = $at + 1;

			if ( $scan < $length && '/' === $html[ $scan ] ) {
				++$scan;
			}

			if ( $scan < $length && self::is_letter( $html[ $scan ] ) ) {
				$least = $scan + 1;
				++$scan;

				while ( $scan < $length && ! self::is_ascii_space( $html[ $scan ] ) && '/' !== $html[ $scan ] && '>' !== $html[ $scan ] ) {
					++$scan;
				}

				// The name is greedy but gives characters back, so the quoted part may start earlier.
				for ( $k = $scan; $k >= $least; $k-- ) {
					$gt = self::quoted_to_gt( $html, $k, $length );

					if ( -1 !== $gt ) {
						return $gt + 1;
					}
				}
			}

			return $at + 1;
		}

		/**
		 * The position of the ">" that ends a tag, starting at a position: characters that are not ">", '"' or "'", or quoted strings.
		 * -1 when there is none, or when a quoted string is not closed.
		 *
		 * @param string $html   HTML.
		 * @param int    $scan   Start position.
		 * @param int    $length Length of the HTML.
		 * @return int
		 */
		private static function quoted_to_gt( $html, $scan, $length ) {
			while ( $scan < $length ) {
				$char = $html[ $scan ];

				if ( '>' === $char ) {
					return $scan;
				}

				if ( '"' === $char || "'" === $char ) {
					$quote = strpos( $html, $char, $scan + 1 );

					if ( false === $quote ) {
						return -1;
					}

					$scan = $quote + 1;
					continue;
				}

				++$scan;
			}

			return -1;
		}

		/**
		 * The name of a raw text element (script, style or textarea) at a position, or null.
		 *
		 * @param string $html   HTML.
		 * @param int    $at     Position.
		 * @param int    $length Length of the HTML.
		 * @return string|null
		 */
		private static function raw_name_at( $html, $at, $length ) {
			foreach ( array( 'script', 'style', 'textarea' ) as $name ) {
				$size = strlen( $name );

				if ( 0 === substr_compare( $html, $name, $at, $size, true ) && ( $at + $size >= $length || ! self::is_word( $html[ $at + $size ] ) ) ) {
					return $name;
				}
			}

			return null;
		}

		/**
		 * Whether a byte is an ASCII letter.
		 *
		 * @param string $char One byte.
		 * @return bool
		 */
		private static function is_letter( $char ) {
			return ( $char >= 'a' && $char <= 'z' ) || ( $char >= 'A' && $char <= 'Z' );
		}

		/**
		 * Whether a byte is an ASCII letter, digit or underscore.
		 *
		 * @param string $char One byte.
		 * @return bool
		 */
		private static function is_word( $char ) {
			return self::is_letter( $char ) || ( $char >= '0' && $char <= '9' ) || '_' === $char;
		}

		/**
		 * Whether a byte is a white space character of \s: space, tab, line feed, carriage return, form feed or vertical tab.
		 *
		 * @param string $char One byte.
		 * @return bool
		 */
		private static function is_ascii_space( $char ) {
			return ' ' === $char || "\t" === $char || "\n" === $char || "\r" === $char || "\f" === $char || "\v" === $char;
		}
		/**
		 * Build the list of elements, in the order their opening tags appear, with the byte range of each.
		 *
		 * Element 0 is the whole string. A paragraph, list item, definition or table cell that is not closed is
		 * ended by the tag that follows, as an HTML parser does.
		 *
		 * @param string $html HTML.
		 * @return array|null Elements, or null when the string could not be read.
		 */
		private static function build_tree( $html ) {
			$tokens = self::tokenize( $html );

			if ( null === $tokens ) {
				return null;
			}

			$length = strlen( $html );
			$els    = array(
				array(
					'tag'         => '#root',
					'open_start'  => 0,
					'open_end'    => 0,
					'close_start' => $length,
					'close_end'   => $length,
					'nodes'       => array(),
					'self'        => false,
					'closed'      => true,
				),
			);
			$stack  = array( 0 );

			foreach ( $tokens as $token ) {
				$raw = $token[0];
				$at  = $token[1];
				$end = $at + strlen( $raw );
				$top = $stack[ count( $stack ) - 1 ];

				if ( '<' !== $raw[0] || 1 === strlen( $raw ) ) {
					$els[ $top ]['nodes'][] = array(
						't' => 'text',
						's' => $at,
						'e' => $end,
					);
					continue;
				}

				if ( '!' === $raw[1] || '?' === $raw[1] ) {
					$els[ $top ]['nodes'][] = array(
						't' => 'other',
						's' => $at,
						'e' => $end,
					);
					continue;
				}

				if ( '/' === $raw[1] ) {
					$name  = strtolower( self::tag_name_of( $raw, 2 ) );
					$found = 0;

					for ( $k = count( $stack ) - 1; $k >= 1; $k-- ) {
						if ( $els[ $stack[ $k ] ]['tag'] === $name ) {
							$found = $k;
							break;
						}
					}

					if ( 0 === $found ) {
						$els[ $top ]['nodes'][] = array(
							't' => 'other',
							's' => $at,
							'e' => $end,
						);
						continue;
					}

					for ( $depth = count( $stack ); $depth - 1 > $found; $depth-- ) {
						$open                        = array_pop( $stack );
						$els[ $open ]['close_start'] = $at;
						$els[ $open ]['close_end']   = $at;
					}

					$open                        = array_pop( $stack );
					$els[ $open ]['close_start'] = $at;
					$els[ $open ]['close_end']   = $end;
					$els[ $open ]['closed']      = true;
					continue;
				}

				$name = strtolower( self::tag_name_of( $raw, 1 ) );

				$depth = count( $stack );

				while ( $depth > 1 && self::ends_open_tag( $els[ $stack[ $depth - 1 ] ]['tag'], $name ) ) {
					$open                        = array_pop( $stack );
					$els[ $open ]['close_start'] = $at;
					$els[ $open ]['close_end']   = $at;
					--$depth;
				}

				$top      = $stack[ count( $stack ) - 1 ];
				$is_raw   = self::is_raw_token( $raw );
				$open_end = $end;

				if ( $is_raw ) {
					$open_end = $at + self::quoted_to_gt( $raw, 1, strlen( $raw ) ) + 1;
				}

				$self  = $is_raw || in_array( $name, self::VOID_TAGS, true ) || self::ends_with_slash( $raw );
				$index = count( $els );
				$els[] = array(
					'tag'         => $name,
					'open_start'  => $at,
					'open_end'    => $open_end,
					'close_start' => $is_raw ? $at + strripos( $raw, '</' ) : $open_end,
					'close_end'   => $end,
					'nodes'       => array(),
					'self'        => $self && ! $is_raw,
					'closed'      => $is_raw,
				);

				$els[ $top ]['nodes'][] = array(
					't' => 'el',
					'i' => $index,
				);

				if ( ! $self ) {
					$stack[] = $index;
				}
			}

			for ( $depth = count( $stack ); $depth > 1; $depth-- ) {
				$open                        = array_pop( $stack );
				$els[ $open ]['close_start'] = $length;
				$els[ $open ]['close_end']   = $length;
			}

			return $els;
		}

		/**
		 * The name of a tag, from a position after "<" or "</": a letter, then characters that are not white space, "/" or ">".
		 *
		 * @param string $raw  A tag token.
		 * @param int    $from Position where the name starts.
		 * @return string
		 */
		private static function tag_name_of( $raw, $from ) {
			$at     = $from;
			$length = strlen( $raw );

			while ( $at < $length && ! self::is_ascii_space( $raw[ $at ] ) && '/' !== $raw[ $at ] && '>' !== $raw[ $at ] ) {
				++$at;
			}

			return substr( $raw, $from, $at - $from );
		}

		/**
		 * Whether a token is a raw text element with its closing tag: script, style or textarea as a whole word after "<", and a closing
		 * tag of script, style or textarea with white space before the ">" at the end.
		 *
		 * @param string $raw A token.
		 * @return bool
		 */
		private static function is_raw_token( $raw ) {
			$length = strlen( $raw );

			if ( $length < 2 || '<' !== $raw[0] || null === self::raw_name_at( $raw, 1, $length ) || '>' !== $raw[ $length - 1 ] ) {
				return false;
			}

			$at = $length - 2;

			while ( $at >= 0 && self::is_ascii_space( $raw[ $at ] ) ) {
				--$at;
			}

			foreach ( array( 'script', 'style', 'textarea' ) as $name ) {
				$size = strlen( $name );
				$from = $at - $size + 1;

				if ( $from >= 2 && 0 === substr_compare( $raw, $name, $from, $size, true ) && '</' === substr( $raw, $from - 2, 2 ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Whether a tag ends with "/" and white space before its ">".
		 *
		 * @param string $raw A tag.
		 * @return bool
		 */
		private static function ends_with_slash( $raw ) {
			$at = strlen( $raw ) - 2;

			while ( $at >= 0 && self::is_ascii_space( $raw[ $at ] ) ) {
				--$at;
			}

			return $at >= 0 && '/' === $raw[ $at ];
		}
		/**
		 * Whether a start tag ends the open element before it, without a closing tag.
		 *
		 * @param string $open     Tag that is open.
		 * @param string $starting Tag that starts.
		 * @return bool
		 */
		private static function ends_open_tag( $open, $starting ) {
			switch ( $open ) {
				case 'p':
					return in_array( $starting, self::PARAGRAPH_ENDERS, true );
				case 'li':
					return 'li' === $starting;
				case 'dt':
				case 'dd':
					return 'dt' === $starting || 'dd' === $starting;
				case 'tr':
					return in_array( $starting, array( 'tr', 'tbody', 'thead', 'tfoot' ), true );
				case 'td':
				case 'th':
					return in_array( $starting, array( 'td', 'th', 'tr', 'tbody', 'thead', 'tfoot' ), true );
			}

			return false;
		}

		/**
		 * The part of the string, counted in bytes from its start, that a DOM parse agrees with.
		 *
		 * The elements found here and the elements of a DOM parse are compared one by one, in the order they open.
		 * Two elements are the same when they have the same tag name and the same letters and digits inside them. At
		 * the first element that differs, or when one list is longer, nothing that starts after the last element that
		 * matched is trusted. Text that this class took for text but a parser reads as a tag (a quote that is never
		 * closed, for example) always ends up there.
		 *
		 * @param array  $els  Elements of build_tree().
		 * @param string $html HTML.
		 * @return int End of the trusted part. No limit when the two agree, or when DOMDocument is missing.
		 */
		private static function trusted_end( array $els, $html ) {
			if ( ! class_exists( 'DOMDocument' ) ) {
				return PHP_INT_MAX;
			}

			$dom      = new DOMDocument( '1.0', 'UTF-8' );
			$previous = libxml_use_internal_errors( true );
			$loaded   = $dom->loadHTML( '<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET );

			libxml_clear_errors();
			libxml_use_internal_errors( $previous );

			if ( ! $loaded ) {
				return 0;
			}

			$plain = array();

			for ( $index = count( $els ) - 1; $index >= 1; $index-- ) {
				$plain[ $index ] = self::plain_text( $els, $html, $index, $plain );
			}

			$total   = count( $els ) - 1;
			$matched = 0;
			$seen    = -1;
			$broken  = false;

			foreach ( $dom->getElementsByTagName( '*' ) as $node ) {
				++$seen;

				if ( 0 === $seen || $broken ) {
					continue;
				}

				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API property.
				$same = isset( $els[ $seen ] ) && strtolower( $node->nodeName ) === $els[ $seen ]['tag'] && self::signature( $node->textContent, false ) === self::signature( $plain[ $seen ], true );

				if ( ! $same ) {
					$broken = true;
					continue;
				}

				++$matched;
			}

			if ( ! $broken && $matched === $total && $seen === $total ) {
				return PHP_INT_MAX;
			}

			return $matched > 0 ? $els[ $matched ]['close_end'] : 0;
		}

		/**
		 * The text inside an element, without tags, from the source string.
		 *
		 * @param array  $els   Elements.
		 * @param string $html  HTML.
		 * @param int    $index Element.
		 * @param array  $done  Text of the elements that open later, by element number.
		 * @return string
		 */
		private static function plain_text( array $els, $html, $index, array $done ) {
			$el = $els[ $index ];

			if ( $el['closed'] && in_array( $el['tag'], array( 'script', 'style', 'textarea' ), true ) && $el['close_start'] >= $el['open_end'] ) {
				return substr( $html, $el['open_end'], $el['close_start'] - $el['open_end'] );
			}

			$text = '';

			foreach ( $el['nodes'] as $node ) {
				if ( 'text' === $node['t'] ) {
					$text .= substr( $html, $node['s'], $node['e'] - $node['s'] );
				} elseif ( 'el' === $node['t'] ) {
					$text .= $done[ $node['i'] ];
				}
			}

			return $text;
		}

		/**
		 * The letters and digits of a text, to compare two readings of the same HTML.
		 *
		 * @param string $text   Text.
		 * @param bool   $decode True when the text still has entities.
		 * @return string
		 */
		private static function signature( $text, $decode ) {
			if ( $decode ) {
				$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}

			return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', $text );
		}

		/**
		 * Group the content of an element into runs: text and inline tags that sit next to each other.
		 *
		 * @param array $els   Elements.
		 * @param int   $index Element to read.
		 * @param array $runs     Runs found so far. Each run is a list of nodes and the element they are in.
		 * @param array $excluded Tags whose content is not translated.
		 * @return void
		 */
		private static function collect_runs( array $els, $index, array &$runs, array $excluded ) {
			$current = array();

			foreach ( $els[ $index ]['nodes'] as $node ) {
				if ( 'el' !== $node['t'] ) {
					$current[] = $node;
					continue;
				}

				$child = $els[ $node['i'] ];

				if ( in_array( $child['tag'], $excluded, true ) ) {
					self::flush_run( $current, $index, $runs );
					continue;
				}

				if ( in_array( $child['tag'], self::INLINE_TAGS, true ) && ! self::has_block( $els, $node['i'] ) ) {
					$current[] = $node;
					continue;
				}

				self::flush_run( $current, $index, $runs );
				self::collect_runs( $els, $node['i'], $runs, $excluded );
			}

			self::flush_run( $current, $index, $runs );
		}

		/**
		 * Close the run that is being collected.
		 *
		 * @param array $current Nodes of the run. Emptied.
		 * @param int   $index   Element the run is in.
		 * @param array $runs    All runs.
		 * @return void
		 */
		private static function flush_run( array &$current, $index, array &$runs ) {
			if ( $current ) {
				$runs[] = array(
					'nodes'   => $current,
					'element' => $index,
				);
			}

			$current = array();
		}

		/**
		 * Whether an inline element holds a block or an excluded element.
		 *
		 * @param array $els   Elements.
		 * @param int   $index Element to read.
		 * @return bool
		 */
		private static function has_block( array $els, $index ) {
			foreach ( $els[ $index ]['nodes'] as $node ) {
				if ( 'el' !== $node['t'] ) {
					continue;
				}

				$child = $els[ $node['i'] ];

				if ( ! in_array( $child['tag'], self::INLINE_TAGS, true ) || self::has_block( $els, $node['i'] ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Whether a byte position is inside one of the ranges.
		 *
		 * The ranges are in the order of their start and the positions are asked for in that order too, so one
		 * cursor walks through the ranges once. A range inside an earlier range does not need to be found again.
		 *
		 * @param array $ranges   Ranges as `array( start, end )`, sorted by start.
		 * @param int   $position Byte position, not smaller than the one asked before.
		 * @param int   $cursor   Index of the first range that can still hold a position. Changed.
		 * @return bool
		 */
		private static function covers( array $ranges, $position, &$cursor ) {
			$total = count( $ranges );

			while ( $cursor < $total && $ranges[ $cursor ][1] <= $position ) {
				++$cursor;
			}

			return $cursor < $total && $ranges[ $cursor ][0] <= $position;
		}

		/**
		 * Make a text unit from a run.
		 *
		 * @param array  $els  Elements.
		 * @param string $html HTML.
		 * @param array  $run  Nodes and element of the run.
		 * @return array|null The unit, or null when the run holds no letters.
		 */
		private static function run_to_unit( array $els, $html, array $run ) {
			$first = $run['nodes'][0];
			$last  = $run['nodes'][ count( $run['nodes'] ) - 1 ];
			$start = self::node_start( $els, $first );
			$end   = self::node_end( $els, $last );

			if ( 'text' === $first['t'] ) {
				$start += self::edge_space( substr( $html, $start, $end - $start ), true );
			}

			if ( 'text' === $last['t'] && $end > $start ) {
				$end -= self::edge_space( substr( $html, $start, $end - $start ), false );
			}

			if ( $end <= $start ) {
				return null;
			}

			$state = array(
				'tag_map' => array(),
				'attrs'   => array(),
				'id'      => 0,
			);
			$text  = self::emit_nodes( $els, $html, $run['nodes'], $start, $end, $state );

			if ( ! self::has_letters( $text ) || self::is_address_only( $text, $state['tag_map'] ) ) {
				return null;
			}

			return array(
				'type'    => 'text',
				'tag'     => $els[ $run['element'] ]['tag'],
				'offset'  => $start,
				'length'  => $end - $start,
				'source'  => substr( $html, $start, $end - $start ),
				'text'    => $text,
				'tag_map' => $state['tag_map'],
				'attrs'   => $state['attrs'],
			);
		}

		/**
		 * Replace the text that must stay as it is (shortcode tags, `%%variable%%`, entities) by `<xN/>` placeholders.
		 *
		 * @param string $text  Text of one node, with no HTML tag in it.
		 * @param array  $state Placeholders and highest element number found so far. Changed.
		 * @return string
		 */
		private static function mask_protected( $text, array &$state ) {
			$text = (string) $text;
			$len  = strlen( $text );
			$out  = '';
			$pos  = 0;

			while ( $pos < $len ) {
				$skip = strcspn( $text, '[%&', $pos );

				if ( $skip > 0 ) {
					$out .= substr( $text, $pos, $skip );
					$pos += $skip;
				}

				if ( $pos >= $len ) {
					break;
				}

				$mlen = self::match_protected_at( $text, $pos, $len );

				if ( 0 === $mlen ) {
					$out .= $text[ $pos ];
					++$pos;
					continue;
				}

				$token = substr( $text, $pos, $mlen );
				$pos  += $mlen;

				if ( '[' === $token[0] && ! self::is_shortcode_tag( $token ) ) {
					$out .= $token;
					continue;
				}

				if ( '&' === $token[0] ) {
					$character = self::visible_character( $token );

					if ( '' !== $character ) {
						$out .= $character;
						continue;
					}
				}

				$id                      = ++$state['id'];
				$state['tag_map'][ $id ] = array(
					'tag'   => '#raw',
					'open'  => $token,
					'close' => '',
					'self'  => true,
					'fmt'   => false,
				);

				$out .= '<x' . $id . '/>';
			}

			return $out;
		}

		/**
		 * The character that an entity stands for, when it is one visible character that is safe to write as text.
		 *
		 * Letters, digits, punctuation, symbols, combining marks and spaces (so `&eacute;`, `&#8217;`, `&nbsp;`) qualify. Invisible
		 * characters (soft hyphen, zero width, direction marks, control characters) and the characters that mean something in markup
		 * or in a shortcode (`< > & [ ] %`) do not: those stay placeholders.
		 *
		 * @param string $entity An entity such as `&eacute;`.
		 * @return string The character, or an empty string.
		 */
		private static function visible_character( $entity ) {
			$character = html_entity_decode( $entity, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			if ( $character === $entity || in_array( $character, array( '<', '>', '&', '[', ']', '%' ), true ) ) {
				return '';
			}

			return 1 === preg_match( '/^[\p{L}\p{N}\p{P}\p{S}\p{M}\p{Zs}]$/u', $character ) ? $character : '';
		}

		/**
		 * Whether a unit holds nothing but web addresses and e-mail addresses.
		 *
		 * Such a text has nothing to translate, and a translator that touches it breaks the address. Line breaks between the
		 * addresses are allowed; any other placeholder (a shortcode, an entity that stays masked) makes the text a normal unit.
		 *
		 * @param string $text    Text of the unit, with placeholders.
		 * @param array  $tag_map What each placeholder stands for.
		 * @return bool
		 */
		private static function is_address_only( $text, array $tag_map ) {
			$parts = self::split_placeholders( (string) $text );
			$plain = '';

			foreach ( $parts as $position => $part ) {
				if ( 0 === $position % 2 ) {
					$plain .= $part;
					continue;
				}

				$found = self::parse_placeholder( $part );

				if ( ! $found['close'] && $found['self'] ) {
					$id     = $found['id'];
					$plain .= isset( $tag_map[ $id ] ) && 'br' === $tag_map[ $id ]['tag'] ? ' ' : ' @@raw@@ ';
				} else {
					$plain .= ' ';
				}
			}

			$plain = trim( html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

			if ( '' === $plain ) {
				return false;
			}

			$tokens = self::split_spaces( $plain );

			if ( empty( $tokens ) ) {
				return false;
			}

			foreach ( $tokens as $token ) {
				$token = trim( $token, '.,;:!?()<>"\'' );

				if ( ! self::is_url_token( $token ) && ! is_email( $token ) ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Whether a bracket text is a shortcode tag and not plain text such as `[Read more]`.
		 *
		 * A tag is a shortcode when it is a closing tag, self closing, has an attribute, or has a registered name.
		 *
		 * @param string $token Bracket text.
		 * @return bool
		 */
		private static function is_shortcode_tag( $token ) {
			$len = strlen( $token );

			if ( $len < 2 || '[' !== $token[0] ) {
				return false;
			}

			$pos   = 1;
			$close = false;

			if ( '/' === $token[ $pos ] ) {
				$close = true;
				++$pos;
			}

			if ( $pos >= $len || ( ! self::is_ascii_alpha( $token[ $pos ] ) && '_' !== $token[ $pos ] ) ) {
				return false;
			}

			$name_len = 1 + strspn( $token, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-', $pos + 1 );
			$name     = substr( $token, $pos, $name_len );

			return $close || false !== strpos( $token, '=' ) || '/]' === substr( $token, -2 ) || shortcode_exists( $name );
		}

		/**
		 * Text for the translator: the nodes of a run with the inline tags replaced by placeholders.
		 *
		 * @param array  $els   Elements.
		 * @param string $html  HTML.
		 * @param array  $nodes Nodes to write.
		 * @param int    $from  First byte that belongs to the unit.
		 * @param int    $to    End of the unit.
		 * @param array  $state Placeholders, attributes and highest element number found so far. Changed.
		 * @return string
		 */
		private static function emit_nodes( array $els, $html, array $nodes, $from, $to, array &$state ) {
			$text = '';

			foreach ( $nodes as $node ) {
				if ( 'text' === $node['t'] ) {
					$begin = max( $node['s'], $from );
					$stop  = min( $node['e'], $to );

					if ( $stop > $begin ) {
						$text .= self::mask_protected( substr( $html, $begin, $stop - $begin ), $state );
					}

					continue;
				}

				if ( 'other' === $node['t'] ) {
					$id                      = ++$state['id'];
					$state['tag_map'][ $id ] = array(
						'tag'   => '#raw',
						'open'  => substr( $html, $node['s'], $node['e'] - $node['s'] ),
						'close' => '',
						'self'  => true,
						'fmt'   => false,
					);
					$text                   .= '<x' . $id . '/>';
					continue;
				}

				$el = $els[ $node['i'] ];
				$id = ++$state['id'];

				if ( in_array( $el['tag'], self::OPAQUE_TAGS, true ) && $el['closed'] && ! $el['self'] ) {
					$state['tag_map'][ $id ] = array(
						'tag'   => '#raw',
						'open'  => substr( $html, $el['open_start'], $el['close_end'] - $el['open_start'] ),
						'close' => '',
						'self'  => true,
						'fmt'   => false,
					);
					$text                   .= '<x' . $id . '/>';
					continue;
				}

				$open                    = substr( $html, $el['open_start'], $el['open_end'] - $el['open_start'] );
				$has_close               = $el['closed'] && ! $el['self'];
				$state['tag_map'][ $id ] = array(
					'tag'   => $el['tag'],
					'open'  => $open,
					'close' => $has_close ? substr( $html, $el['close_start'], $el['close_end'] - $el['close_start'] ) : '',
					'self'  => ! $has_close,
					'fmt'   => in_array( $el['tag'], self::FORMATTING_TAGS, true ),
				);

				foreach ( self::attributes_of( $html, $el['tag'], $el['open_start'], $el['open_end'] ) as $found ) {
					$found['tag_id']  = $id;
					$found['rel']     = $found['offset'] - $el['open_start'];
					$state['attrs'][] = $found;
				}

				if ( ! $has_close ) {
					$text .= '<x' . $id . '/>' . self::emit_nodes( $els, $html, $el['nodes'], $from, $to, $state );
					continue;
				}

				$text .= '<x' . $id . '>' . self::emit_nodes( $els, $html, $el['nodes'], $from, $to, $state ) . '</x' . $id . '>';
			}

			return $text;
		}

		/**
		 * Attributes of an opening tag that hold text for the reader.
		 *
		 * @param string $html  HTML.
		 * @param string $tag   Tag name.
		 * @param int    $start Start of the opening tag.
		 * @param int    $end   End of the opening tag.
		 * @return array Attribute units without `ref` and `parent`.
		 */
		private static function attributes_of( $html, $tag, $start, $end ) {
			$found = array();
			$open  = substr( $html, $start, $end - $start );

			if ( '' === $open ) {
				return $found;
			}

			$matches = self::scan_tag_attributes( $open );

			foreach ( $matches as $match ) {
				$name = strtolower( $match['name'] );

				if ( ! in_array( $name, self::TRANSLATABLE_ATTRS, true ) ) {
					continue;
				}

				$text = html_entity_decode( $match['val'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );

				if ( ! self::has_letters( $text ) ) {
					continue;
				}

				$found[] = array(
					'type'   => 'attr',
					'attr'   => $name,
					'tag'    => $tag,
					'offset' => $start + $match['off'],
					'length' => strlen( $match['val'] ),
					'source' => $match['val'],
					'text'   => $text,
					'tag_id' => 0,
					'rel'    => $match['off'],
				);
			}

			return $found;
		}

		/**
		 * Whether a text has a letter, ignoring placeholders and shortcodes.
		 *
		 * @param string $text Text.
		 * @return bool
		 */
		private static function has_letters( $text ) {
			$plain = html_entity_decode( self::strip_bracketed( self::strip_placeholders( (string) $text ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			return 1 === preg_match( '/\p{L}/u', $plain ) || false !== strpbrk( $plain, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ' );
		}

		/**
		 * Collapse runs of ASCII whitespace into a single ASCII space.
		 *
		 * @param string $text Input text.
		 * @return string
		 */
		private static function collapse_ascii_spaces( $text ) {
			$len = strlen( $text );
			$out = '';
			$pos = 0;

			while ( $pos < $len ) {
				$run = strcspn( $text, self::ASCII_SPACES, $pos );

				if ( $run > 0 ) {
					$out .= substr( $text, $pos, $run );
					$pos += $run;
				}

				if ( $pos < $len ) {
					$out .= ' ';
					$pos += strspn( $text, self::ASCII_SPACES, $pos );
				}
			}

			return $out;
		}

		/**
		 * Split text on runs of ASCII or Unicode whitespace, omitting empty pieces.
		 *
		 * @param string $text Input text.
		 * @return string[]
		 */
		private static function split_spaces( $text ) {
			if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
				return array();
			}

			$normalized = str_replace( self::UNICODE_SPACES, ' ', $text );
			$tokens     = array();
			$len        = strlen( $normalized );
			$pos        = 0;

			while ( $pos < $len ) {
				$pos += strspn( $normalized, self::ASCII_SPACES, $pos );

				if ( $pos >= $len ) {
					break;
				}

				$run      = strcspn( $normalized, self::ASCII_SPACES, $pos );
				$tokens[] = substr( $normalized, $pos, $run );
				$pos     += $run;
			}

			return $tokens;
		}

		/**
		 * Split text into alternating plain-text and placeholder (`<xN>`, `</xN>`, `<xN/>`) parts.
		 *
		 * @param string $text Input text.
		 * @return string[]
		 */
		private static function split_placeholders( $text ) {
			$parts     = array();
			$len       = strlen( $text );
			$pos       = 0;
			$buf_start = 0;

			while ( $pos < $len ) {
				$lt = strpos( $text, '<', $pos );

				if ( false === $lt ) {
					break;
				}

				$p = $lt + 1;

				if ( $p < $len && '/' === $text[ $p ] ) {
					++$p;
				}

				if ( $p < $len && 'x' === $text[ $p ] ) {
					++$p;
					$digits = strspn( $text, '0123456789', $p );

					if ( $digits > 0 ) {
						$p += $digits;

						if ( $p < $len && '/' === $text[ $p ] ) {
							++$p;
						}

						if ( $p < $len && '>' === $text[ $p ] ) {
							$parts[]   = substr( $text, $buf_start, $lt - $buf_start );
							$parts[]   = substr( $text, $lt, $p - $lt + 1 );
							$pos       = $p + 1;
							$buf_start = $pos;
							continue;
						}
					}
				}

				$pos = $lt + 1;
			}

			$parts[] = substr( $text, $buf_start );

			return $parts;
		}

		/**
		 * Parse a placeholder token returned by split_placeholders().
		 *
		 * @param string $token Placeholder token such as `<x1>`, `</x1>`, or `<x2/>`.
		 * @return array{close: bool, self: bool, id: int}
		 */
		private static function parse_placeholder( $token ) {
			$close = '/' === $token[1];
			$self  = '/' === $token[ strlen( $token ) - 2 ];
			$start = $close ? 3 : 2;
			$end   = strlen( $token ) - ( $self ? 2 : 1 );

			return array(
				'close' => $close,
				'self'  => $self,
				'id'    => (int) substr( $token, $start, $end - $start ),
			);
		}

		/**
		 * Remove all placeholder tokens (`</?x\d+/?>`) from a string.
		 *
		 * @param string $text Input text.
		 * @return string
		 */
		public static function strip_placeholders( $text ) {
			$parts = self::split_placeholders( (string) $text );
			$out   = '';

			foreach ( $parts as $position => $part ) {
				if ( 0 === $position % 2 ) {
					$out .= $part;
				}
			}

			return $out;
		}

		/**
		 * Escape every `<` that does not start a complete tag (`<[a-zA-Z/][^<>]*>`).
		 *
		 * @param string $text Input text.
		 * @return string
		 */
		private static function escape_lone_lt( $text ) {
			if ( false === strpos( $text, '<' ) ) {
				return $text;
			}

			$len = strlen( $text );
			$out = '';
			$pos = 0;

			while ( $pos < $len ) {
				$lt = strpos( $text, '<', $pos );

				if ( false === $lt ) {
					$out .= substr( $text, $pos );
					break;
				}

				$out .= substr( $text, $pos, $lt - $pos );
				$ok   = false;

				if ( $lt + 1 < $len ) {
					$next = $text[ $lt + 1 ];

					if ( '/' === $next || self::is_ascii_alpha( $next ) ) {
						$after = $lt + 2;
						$span  = strcspn( $text, '<>', $after );

						if ( $after + $span < $len && '>' === $text[ $after + $span ] ) {
							$ok = true;
						}
					}
				}

				$out .= $ok ? '<' : '&lt;';
				$pos  = $lt + 1;
			}

			return $out;
		}

		/**
		 * Whether a single byte is an ASCII letter.
		 *
		 * @param string $c Single byte.
		 * @return bool
		 */
		private static function is_ascii_alpha( $c ) {
			return ( $c >= 'a' && $c <= 'z' ) || ( $c >= 'A' && $c <= 'Z' );
		}

		/**
		 * Length of a protected token (shortcode, `%%var%%`, `%var%`, or entity) at `$pos`, or 0.
		 *
		 * @param string $text Input text.
		 * @param int    $pos  Current byte offset.
		 * @param int    $len  Length of `$text`.
		 * @return int
		 */
		private static function match_protected_at( $text, $pos, $len ) {
			$c = $text[ $pos ];

			if ( '[' === $c ) {
				$p = $pos + 1;

				if ( $p < $len && '/' === $text[ $p ] ) {
					++$p;
				}

				if ( $p < $len && ( self::is_ascii_alpha( $text[ $p ] ) || '_' === $text[ $p ] ) ) {
					++$p;
					$p += strspn( $text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-', $p );

					if ( $p < $len && false !== strpos( self::ASCII_SPACES, $text[ $p ] ) ) {
						++$p;
						$p += strcspn( $text, '[]', $p );
					}

					if ( $p < $len && '/' === $text[ $p ] ) {
						++$p;
					}

					if ( $p < $len && ']' === $text[ $p ] ) {
						return $p - $pos + 1;
					}
				}

				return 0;
			}

			if ( '%' === $c ) {
				if ( $pos + 1 < $len && '%' === $text[ $pos + 1 ] ) {
					$p = $pos + 2;
					$n = strspn( $text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-', $p );

					if ( $n > 0 && $p + $n + 1 < $len && '%' === $text[ $p + $n ] && '%' === $text[ $p + $n + 1 ] ) {
						return $n + 4;
					}
				}

				$prev_word = $pos > 0 && ( self::is_ascii_alpha( $text[ $pos - 1 ] ) || ( $text[ $pos - 1 ] >= '0' && $text[ $pos - 1 ] <= '9' ) || '_' === $text[ $pos - 1 ] );

				if ( ! $prev_word ) {
					$p = $pos + 1;

					if ( $p < $len && self::is_ascii_alpha( $text[ $p ] ) ) {
						++$p;
						$p += strspn( $text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_', $p );

						if ( $p < $len && '(' === $text[ $p ] ) {
							++$p;
							$arg = strcspn( $text, '()%', $p );

							if ( $arg <= 60 && $p + $arg < $len && ')' === $text[ $p + $arg ] ) {
								$p += $arg + 1;
							} else {
								return 0;
							}
						}

						if ( $p < $len && '%' === $text[ $p ] ) {
							return $p - $pos + 1;
						}
					}
				}

				return 0;
			}

			if ( '&' === $c ) {
				$p = $pos + 1;

				if ( $p >= $len ) {
					return 0;
				}

				if ( '#' === $text[ $p ] ) {
					++$p;

					if ( $p < $len && ( 'x' === $text[ $p ] || 'X' === $text[ $p ] ) ) {
						++$p;
						$n = strspn( $text, '0123456789abcdefABCDEF', $p );

						if ( $n >= 1 && $n <= 6 && $p + $n < $len && ';' === $text[ $p + $n ] ) {
							return ( $p + $n ) - $pos + 1;
						}
					} else {
						$n = strspn( $text, '0123456789', $p );

						if ( $n >= 1 && $n <= 7 && $p + $n < $len && ';' === $text[ $p + $n ] ) {
							return ( $p + $n ) - $pos + 1;
						}
					}
				} elseif ( self::is_ascii_alpha( $text[ $p ] ) ) {
					$n = strspn( $text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789', $p + 1 );

					if ( $n >= 1 && $n <= 31 && $p + 1 + $n < $len && ';' === $text[ $p + 1 + $n ] ) {
						$name = substr( $text, $p, 1 + $n );

						if ( 'amp' !== $name && 'lt' !== $name && 'gt' !== $name && 'quot' !== $name ) {
							return $n + 3;
						}
					}
				}
			}

			return 0;
		}

		/**
		 * Whether a token is a web or FTP address with no whitespace.
		 *
		 * @param string $token Token.
		 * @return bool
		 */
		private static function is_url_token( $token ) {
			$len = strlen( $token );

			if ( 0 === $len || strcspn( $token, self::ASCII_SPACES ) !== $len ) {
				return false;
			}

			foreach ( array( 'http://', 'https://', 'ftp://', 'www.' ) as $prefix ) {
				$plen = strlen( $prefix );

				if ( $len > $plen && 0 === strncasecmp( $token, $prefix, $plen ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Scan quoted attributes of an opening tag with byte offsets of each value.
		 *
		 * @param string $open Opening tag substring.
		 * @return array[]
		 */
		private static function scan_tag_attributes( $open ) {
			$out      = array();
			$len      = strlen( $open );
			$pos      = 0;
			$bad_name = self::ASCII_SPACES . "\"'<>/=";

			while ( $pos < $len ) {
				$pos += strcspn( $open, self::ASCII_SPACES, $pos );

				if ( $pos >= $len ) {
					break;
				}

				$name_start = $pos + strspn( $open, self::ASCII_SPACES, $pos );

				if ( $name_start >= $len ) {
					break;
				}

				$name_len = strcspn( $open, $bad_name, $name_start );

				if ( 0 === $name_len ) {
					$pos = $name_start + 1;
					continue;
				}

				$p  = $name_start + $name_len;
				$p += strspn( $open, self::ASCII_SPACES, $p );

				if ( $p < $len && '=' === $open[ $p ] ) {
					++$p;
					$p += strspn( $open, self::ASCII_SPACES, $p );

					if ( $p < $len && ( '"' === $open[ $p ] || "'" === $open[ $p ] ) ) {
						$quote     = $open[ $p ];
						$val_start = $p + 1;
						$val_end   = strpos( $open, $quote, $val_start );

						if ( false !== $val_end ) {
							$out[] = array(
								'name' => substr( $open, $name_start, $name_len ),
								'val'  => substr( $open, $val_start, $val_end - $val_start ),
								'off'  => $val_start,
							);
							$pos   = $val_end + 1;
							continue;
						}
					}
				}

				$pos = $name_start + $name_len;
			}

			return $out;
		}

		/**
		 * Remove `[...]` bracketed segments from a string.
		 *
		 * @param string $text Input text.
		 * @return string
		 */
		private static function strip_bracketed( $text ) {
			$out = '';
			$len = strlen( $text );
			$pos = 0;

			while ( $pos < $len ) {
				$lb = strpos( $text, '[', $pos );

				if ( false === $lb ) {
					$out .= substr( $text, $pos );
					break;
				}

				$rb = strpos( $text, ']', $lb + 1 );

				if ( false === $rb ) {
					$out .= substr( $text, $pos );
					break;
				}

				$out .= substr( $text, $pos, $lb - $pos );
				$pos  = $rb + 1;
			}

			return $out;
		}

		/**
		 * First byte of a node.
		 *
		 * @param array $els  Elements.
		 * @param array $node Node.
		 * @return int
		 */
		private static function node_start( array $els, array $node ) {
			return 'el' === $node['t'] ? $els[ $node['i'] ]['open_start'] : $node['s'];
		}

		/**
		 * Byte after the last byte of a node.
		 *
		 * @param array $els  Elements.
		 * @param array $node Node.
		 * @return int
		 */
		private static function node_end( array $els, array $node ) {
			return 'el' === $node['t'] ? $els[ $node['i'] ]['close_end'] : $node['e'];
		}

		/**
		 * Number of ASCII white space bytes at the start or at the end of a text.
		 *
		 * @param string $text  Text.
		 * @param bool   $start True for the start, false for the end.
		 * @return int
		 */
		private static function edge_space( $text, $start ) {
			return strlen( $text ) - strlen( $start ? ltrim( $text, " \t\r\n\f" ) : rtrim( $text, " \t\r\n\f" ) );
		}

		/**
		 * Entry of the list of skipped units.
		 *
		 * @param string $html   HTML.
		 * @param int    $offset Start of the unit in bytes.
		 * @param int    $length Length of the unit in bytes.
		 * @param string $reason Why it was skipped.
		 * @return array
		 */
		private static function skipped( $html, $offset, $length, $reason ) {
			$slice   = substr( $html, $offset, min( $length, 400 ) );
			$excerpt = wp_html_excerpt( $slice, 80, '...' );

			return array(
				'offset'  => $offset,
				'length'  => $length,
				'reason'  => $reason,
				'excerpt' => '' !== $excerpt ? $excerpt : mb_substr( $slice, 0, 80 ),
			);
		}
	}
}
