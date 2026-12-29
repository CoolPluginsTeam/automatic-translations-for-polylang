<?php
/**
 * Segments of a classic editor post: what to translate, and the way back.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Segmenter_Classic' ) ) {
	/**
	 * Reads a text that is written like classic content into segments and writes translated segments back. The page
	 * builder segmenters use it for the texts of their widgets. The classic editor itself is not translated by this
	 * plugin.
	 *
	 * The text is HTML with blank lines between paragraphs (wpautop) and shortcodes. ATFPP_Html_Units reads HTML
	 * only, so the content is first turned into a masked copy in which every blank line and every shortcode tag is a
	 * small HTML tag with a number (`data-atfpp-sc`). The original text of each of them is kept in a list, and after
	 * the translations are written the masked copy is turned back into the original bytes.
	 *
	 * - A blank line ends a unit. A single line break stays inside it.
	 * - A shortcode tag in the middle of a sentence is a placeholder, like an inline HTML tag, so the translator never
	 *   sees its attributes. A shortcode that wraps a whole paragraph, or a tag alone at the start or the end of one,
	 *   stays outside the unit. When only a row of whole shortcodes is left (columns), each one is a unit of its own.
	 * - The content of the shortcodes in SKIP_SHORTCODES (and a text that is only a URL) is never translated.
	 * - The attributes of a shortcode are translated only when the filter `atfpp_classic_shortcode_attributes` lists them.
	 *
	 * extract_text() and apply_text() make the same masked copy, so a ref found by extract_text() is found again by
	 * apply_text().
	 */
	final class ATFPP_Segmenter_Classic {

		/**
		 * Shortcodes whose content is not text for the reader: media, code and an address.
		 */
		const SKIP_SHORTCODES = array( 'embed', 'audio', 'video', 'playlist', 'code', 'php' );

		/**
		 * The attribute that numbers a mask tag.
		 */
		const MARKER = 'data-atfpp-sc';

		/**
		 * Find the segments of any text that is written like classic content (a field of a post, for example).
		 *
		 * The same rules as for the content of a classic post: a blank line ends a unit, shortcode tags are
		 * placeholders, JSON is not touched. A text that is only a URL, or only digits and symbols, is not a segment.
		 *
		 * @param string $text   The text.
		 * @param string $prefix Start of every ref, such as `content` or `meta/my_key`.
		 * @param string $label  Start of every label, such as `Content`.
		 * @return array `segments` and `skipped`, as in extract().
		 */
		public static function extract_text( $text, $prefix, $label ) {
			$text = (string) $text;
			$set  = array(
				'segments' => array(),
				'skipped'  => array(),
			);
			$mask = self::mask( $text );

			if ( null === $mask ) {
				$set['skipped'][] = array(
					'offset'  => 0,
					'length'  => strlen( $text ),
					'reason'  => self::is_json( $text ) ? 'not_html' : 'parse_failed',
					'excerpt' => '',
					'ref'     => $prefix,
					'label'   => $label,
				);

				return $set;
			}

			$found = ATFPP_Html_Units::extract( $mask['html'] );
			$parts = 0;
			$attrs = array();

			foreach ( self::usable_units( $found['units'] ) as $unit ) {
				if ( 'text' === $unit['type'] ) {
					$name = $label . ', part ' . ( ++$parts );
				} else {
					$attrs[ $unit['attr'] ] = isset( $attrs[ $unit['attr'] ] ) ? $attrs[ $unit['attr'] ] + 1 : 1;
					$name                   = $label . ', ' . $unit['attr'] . ' ' . $attrs[ $unit['attr'] ];
				}

				$set['segments'][] = array(
					'ref'    => $prefix . '/' . $unit['ref'],
					'type'   => $unit['type'],
					'text'   => $unit['text'],
					'source' => self::unmask( $unit['source'], $mask['raws'] ),
					'label'  => $name,
				);
			}

			foreach ( $found['skipped'] as $entry ) {
				$start = self::original_offset( $mask['spans'], $entry['offset'] );
				$end   = self::original_offset( $mask['spans'], $entry['offset'] + $entry['length'] );

				$set['skipped'][] = array_merge(
					$entry,
					array(
						'offset'  => $start,
						'length'  => max( 0, $end - $start ),
						'excerpt' => self::unmask( (string) $entry['excerpt'], $mask['raws'] ),
						'ref'     => $prefix,
						'label'   => $label,
					)
				);
			}

			return $set;
		}

		/**
		 * Write translations into a text that extract_text() read.
		 *
		 * @param string $text         The same text that extract_text() read.
		 * @param array  $translations Translated text by ref.
		 * @param string $prefix       The prefix given to extract_text().
		 * @return array|WP_Error `text`, `applied` (number of texts written) and `missing` (refs), or an error when the
		 *                        structure could not be rebuilt safely.
		 */
		public static function apply_text( $text, array $translations, $prefix ) {
			$text = (string) $text;
			$mask = self::mask( $text );

			if ( null === $mask ) {
				return array(
					'text'    => $text,
					'applied' => 0,
					'missing' => array(),
				);
			}

			$found = ATFPP_Html_Units::extract( $mask['html'] );
			$units = self::usable_units( $found['units'] );
			$given = array();

			foreach ( $units as $unit ) {
				$ref = $prefix . '/' . $unit['ref'];

				if ( isset( $translations[ $ref ] ) ) {
					$given[ $unit['ref'] ] = $translations[ $ref ];
				}
			}

			$result  = ATFPP_Html_Units::rebuild( $mask['html'], $units, $given );
			$missing = array();

			foreach ( $result['missing'] as $unit_ref ) {
				$missing[] = $prefix . '/' . $unit_ref;
			}

			if ( 0 === $result['applied'] ) {
				return array(
					'text'    => $text,
					'applied' => 0,
					'missing' => $missing,
				);
			}

			if ( self::shape( $result['html'] ) !== self::shape( $mask['html'] ) ) {
				return new WP_Error( 'atfpp_structure_changed', __( 'The page structure could not be rebuilt safely. Nothing was changed.', 'automatic-translations-for-polylang' ) );
			}

			$rebuilt = self::unmask( $result['html'], $mask['raws'] );

			if ( false !== strpos( $rebuilt, self::MARKER ) ) {
				return new WP_Error( 'atfpp_structure_changed', __( 'The page structure could not be rebuilt safely. Nothing was changed.', 'automatic-translations-for-polylang' ) );
			}

			return array(
				'text'    => $rebuilt,
				'applied' => $result['applied'],
				'missing' => $missing,
			);
		}

		/**
		 * The units that are translated: a text that is only a URL is not, and neither is an attribute inside it.
		 *
		 * @param array $units Units of ATFPP_Html_Units::extract().
		 * @return array
		 */
		private static function usable_units( array $units ) {
			$dropped = array();
			$usable  = array();

			foreach ( $units as $unit ) {
				if ( 'text' === $unit['type'] && self::is_plain_url( trim( ATFPP_Html_Units::strip_placeholders( (string) $unit['text'] ) ) ) ) {
					$dropped[ $unit['ref'] ] = true;
				}
			}

			foreach ( $units as $unit ) {
				if ( isset( $dropped[ $unit['ref'] ] ) ) {
					continue;
				}

				if ( 'attr' === $unit['type'] && isset( $dropped[ $unit['parent'] ] ) ) {
					continue;
				}

				$usable[] = $unit;
			}

			return $usable;
		}

		/**
		 * Whether the content is JSON (a form plugin keeps its form there), which is not text to translate here.
		 *
		 * @param string $content The content.
		 * @return bool
		 */
		private static function is_json( $content ) {
			$trimmed = trim( $content );

			return '' !== $trimmed && in_array( $trimmed[0], array( '{', '[' ), true ) && is_array( json_decode( $trimmed, true ) );
		}

		/**
		 * The masked copy of the content.
		 *
		 * @param string $content The content.
		 * @return array|null `html` (the masked copy), `raws` (what each mask tag stands for) and `spans` (where the mask
		 *                    tags are), or null when the content can not be read, is JSON, or already uses the mask attribute.
		 */
		private static function mask( $content ) {
			if ( false !== strpos( $content, self::MARKER ) || self::is_json( $content ) ) {
				return null;
			}

			$items = self::read_items( $content );

			if ( null === $items ) {
				return null;
			}

			self::pair( $items );
			$items = self::drop_plain_brackets( $items );
			$items = self::absorb_skipped( $items );

			self::pair( $items );
			self::classify( $items );

			return self::emit( $items );
		}

		/**
		 * Cut the content into tags, comments, text, blank lines and shortcode tags.
		 *
		 * The content is read with plain string functions, one token after the other: a comment, a CDATA section, a tag,
		 * a text without `<`, or a single `<` that starts none of them.
		 *
		 * @param string $content The content.
		 * @return array[] Items.
		 */
		private static function read_items( $content ) {
			$tokens = self::cut_html( (string) $content );
			$items  = array();
			$depth  = 0;

			foreach ( $tokens as $raw ) {
				if ( 0 === strpos( $raw, '<!--' ) || 0 === strpos( $raw, '<![' ) ) {
					$items[] = array(
						'k'   => 'comment',
						'raw' => $raw,
					);
					continue;
				}

				$tag = '<' === $raw[0] && '>' === substr( $raw, -1 ) ? self::tag_name( $raw ) : null;

				if ( null !== $tag ) {
					$name  = $tag['name'];
					$close = $tag['close'];
					$void  = in_array( $name, ATFPP_Html_Units::VOID_TAGS, true ) || self::ends_with_slash( $raw );

					if ( in_array( $name, ATFPP_Html_Units::EXCLUDED_TAGS, true ) && ! $void ) {
						$depth = $close ? max( 0, $depth - 1 ) : $depth + 1;
					}

					$items[] = array(
						'k'     => 'tag',
						'raw'   => $raw,
						'name'  => $name,
						'close' => $close,
					);
					continue;
				}

				if ( $depth > 0 ) {
					$items[] = array(
						'k'    => 'text',
						'raw'  => $raw,
						'only' => true,
					);
					continue;
				}

				foreach ( self::split_text( $raw ) as $piece ) {
					$items[] = $piece;
				}
			}

			return $items;
		}

		/**
		 * Cut an HTML string into comments, CDATA sections, tags and texts.
		 *
		 * @param string $content HTML.
		 * @return string[] Tokens, in order. Joined, they are the string again.
		 */
		private static function cut_html( $content ) {
			$tokens = array();
			$length = strlen( $content );
			$at     = 0;
			$text   = 0;

			while ( $at < $length ) {
				if ( '<' !== $content[ $at ] ) {
					++$at;
					continue;
				}

				$end = self::markup_end( $content, $at, $length );

				if ( $at > $text ) {
					$tokens[] = substr( $content, $text, $at - $text );
				}

				$tokens[] = substr( $content, $at, $end - $at );
				$at       = $end;
				$text     = $at;
			}

			if ( $length > $text ) {
				$tokens[] = substr( $content, $text );
			}

			return $tokens;
		}

		/**
		 * The byte after the markup that starts at a position: a comment, a CDATA section, a tag, or a single `<`.
		 *
		 * A tag is `<`, then any number of characters that are not `>`, `"` or `'` or of quoted strings, then `>`.
		 *
		 * @param string $content HTML.
		 * @param int    $at      Position of the `<`.
		 * @param int    $length  Length of the HTML.
		 * @return int
		 */
		private static function markup_end( $content, $at, $length ) {
			if ( '<!--' === substr( $content, $at, 4 ) ) {
				$close = strpos( $content, '-->', $at + 4 );

				if ( false !== $close ) {
					return $close + 3;
				}
			}

			if ( '<![CDATA[' === substr( $content, $at, 9 ) ) {
				$close = strpos( $content, ']]>', $at + 9 );

				if ( false !== $close ) {
					return $close + 3;
				}
			}

			$scan = $at + 1;

			while ( $scan < $length ) {
				$char = $content[ $scan ];

				if ( '>' === $char ) {
					return $scan + 1;
				}

				if ( '"' === $char || "'" === $char ) {
					$quote = strpos( $content, $char, $scan + 1 );

					if ( false === $quote ) {
						break;
					}

					$scan = $quote + 1;
					continue;
				}

				++$scan;
			}

			return $at + 1;
		}

		/**
		 * The name of a tag and whether it is a closing tag.
		 *
		 * @param string $raw A tag, from `<` to `>`.
		 * @return array|null `name` (lower case) and `close`, or null when the markup is not a tag with a name.
		 */
		private static function tag_name( $raw ) {
			$at    = 1;
			$close = isset( $raw[1] ) && '/' === $raw[1];

			if ( $close ) {
				$at = 2;
			}

			if ( ! isset( $raw[ $at ] ) || ! self::is_letter( $raw[ $at ] ) ) {
				return null;
			}

			$start = $at;
			++$at;
			$length = strlen( $raw );

			while ( $at < $length && ( self::is_letter( $raw[ $at ] ) || self::is_digit( $raw[ $at ] ) || ':' === $raw[ $at ] || '_' === $raw[ $at ] || '-' === $raw[ $at ] ) ) {
				++$at;
			}

			return array(
				'name'  => strtolower( substr( $raw, $start, $at - $start ) ),
				'close' => $close,
			);
		}

		/**
		 * Whether a tag ends with `/` and white space before its `>`.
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
		 * Whether a byte is an ASCII letter.
		 *
		 * @param string $char One byte.
		 * @return bool
		 */
		private static function is_letter( $char ) {
			return ( $char >= 'a' && $char <= 'z' ) || ( $char >= 'A' && $char <= 'Z' );
		}

		/**
		 * Whether a byte is an ASCII digit.
		 *
		 * @param string $char One byte.
		 * @return bool
		 */
		private static function is_digit( $char ) {
			return $char >= '0' && $char <= '9';
		}

		/**
		 * Whether a byte is an ASCII white space, as `\s` without the unicode flag reads it.
		 *
		 * @param string $char One byte.
		 * @return bool
		 */
		private static function is_ascii_space( $char ) {
			return ' ' === $char || "\t" === $char || "\n" === $char || "\r" === $char || "\f" === $char || "\v" === $char;
		}

		/**
		 * The length of the line break at a position: 2 for CRLF, 1 for CR or LF, 0 when there is none.
		 *
		 * @param string $text Text.
		 * @param int    $at   Position.
		 * @param int    $length Length of the text.
		 * @return int
		 */
		private static function break_length( $text, $at, $length ) {
			if ( $at >= $length ) {
				return 0;
			}

			if ( "\r" === $text[ $at ] ) {
				return ( $at + 1 < $length && "\n" === $text[ $at + 1 ] ) ? 2 : 1;
			}

			return "\n" === $text[ $at ] ? 1 : 0;
		}

		/**
		 * Cut a text into text, blank lines and shortcode tags.
		 *
		 * A blank line is a line break, then one or more groups of spaces or tabs and a line break. A single line break,
		 * CRLF as well as LF or CR, stays inside the text. The text is read with plain string functions.
		 *
		 * @param string $text The text, with no HTML tag in it.
		 * @return array[]
		 */
		private static function split_text( $text ) {
			$pieces = array();
			$length = strlen( $text );
			$cursor = 0;
			$at     = 0;

			while ( $at < $length ) {
				$found = null;
				$break = self::break_length( $text, $at, $length );

				if ( $break > 0 ) {
					$end   = $at + $break;
					$lines = 1;

					while ( true ) {
						$next = $end;

						while ( $next < $length && ( ' ' === $text[ $next ] || "\t" === $text[ $next ] ) ) {
							++$next;
						}

						$more = self::break_length( $text, $next, $length );

						if ( 0 === $more ) {
							break;
						}

						$end = $next + $more;
						++$lines;
					}

					if ( $lines > 1 ) {
						$found = array(
							'k'   => 'blank',
							'raw' => substr( $text, $at, $end - $at ),
						);
					}
				} elseif ( '[' === $text[ $at ] ) {
					$code = self::shortcode_at( $text, $at, $length );

					// A shortcode written in double brackets, [[name]], is text.
					if ( null !== $code && ! ( $at > 0 && '[' === $text[ $at - 1 ] && isset( $text[ $at + strlen( $code['raw'] ) ] ) && ']' === $text[ $at + strlen( $code['raw'] ) ] ) ) {
						$found = $code;
					}
				}

				if ( null === $found ) {
					++$at;
					continue;
				}

				if ( $at > $cursor ) {
					$pieces[] = array(
						'k'   => 'text',
						'raw' => substr( $text, $cursor, $at - $cursor ),
					);
				}

				$pieces[] = $found;
				$at      += strlen( $found['raw'] );
				$cursor   = $at;
			}

			if ( $cursor < $length ) {
				$pieces[] = array(
					'k'   => 'text',
					'raw' => substr( $text, $cursor ),
				);
			}

			return $pieces;
		}

		/**
		 * Read a shortcode tag that starts at a position: `[`, an optional `/`, a name, optional attributes, an optional `/` and `]`.
		 *
		 * @param string $text   Text.
		 * @param int    $at     Position of the `[`.
		 * @param int    $length Length of the text.
		 * @return array|null The item, or null when there is no shortcode tag here.
		 */
		private static function shortcode_at( $text, $at, $length ) {
			$scan  = $at + 1;
			$close = isset( $text[ $scan ] ) && '/' === $text[ $scan ];

			if ( $close ) {
				++$scan;
			}

			if ( $scan >= $length || ! ( self::is_letter( $text[ $scan ] ) || '_' === $text[ $scan ] ) ) {
				return null;
			}

			$start = $scan;
			++$scan;

			while ( $scan < $length && ( self::is_letter( $text[ $scan ] ) || self::is_digit( $text[ $scan ] ) || '_' === $text[ $scan ] || '-' === $text[ $scan ] ) ) {
				++$scan;
			}

			$name  = substr( $text, $start, $scan - $start );
			$attrs = '';

			if ( $scan < $length && self::is_ascii_space( $text[ $scan ] ) ) {
				$from = $scan;

				while ( $scan < $length && '[' !== $text[ $scan ] && ']' !== $text[ $scan ] ) {
					++$scan;
				}

				$attrs = substr( $text, $from, $scan - $from );
			}

			$self = isset( $text[ $scan ] ) && '/' === $text[ $scan ];

			if ( $self ) {
				++$scan;
			}

			if ( $scan >= $length || ']' !== $text[ $scan ] ) {
				return null;
			}

			$raw = substr( $text, $at, $scan + 1 - $at );

			if ( ! $self ) {
				$tail = rtrim( $attrs, " \t\n\r\f\v" );
				$self = '' !== $tail && '/' === substr( $tail, -1 );
			}

			return array(
				'k'     => 'sc',
				'raw'   => $raw,
				'name'  => $name,
				'close' => $close,
				'self'  => $self,
				'p'     => null,
				'attrs' => $attrs,
			);
		}

		/**
		 * Find the closing tag of each opening shortcode tag (`p`), nearest first. A tag with no partner has `p` null.
		 *
		 * @param array[] $items  Items. Changed.
		 * @return void
		 */
		private static function pair( array &$items ) {
			$open = array();

			foreach ( $items as $index => $item ) {
				if ( 'sc' !== $item['k'] ) {
					continue;
				}

				$items[ $index ]['p'] = null;

				if ( $item['self'] ) {
					continue;
				}

				if ( ! $item['close'] ) {
					$open[] = $index;
					continue;
				}

				for ( $at = count( $open ) - 1; $at >= 0; $at-- ) {
					if ( $items[ $open[ $at ] ]['name'] === $item['name'] ) {
						$items[ $open[ $at ] ]['p'] = $index;
						$items[ $index ]['p']       = $open[ $at ];
						array_splice( $open, $at );
						break;
					}
				}
			}
		}

		/**
		 * Turn a bracket text that is not a shortcode back into text. `[Read more]` is text. A tag is a shortcode when it
		 * has a partner, a registered name or an attribute.
		 *
		 * @param array[] $items Items, paired.
		 * @return array[]
		 */
		private static function drop_plain_brackets( array $items ) {
			foreach ( $items as $index => $item ) {
				if ( 'sc' !== $item['k'] || null !== $item['p'] ) {
					continue;
				}

				if ( $item['self'] || false !== strpos( $item['attrs'], '=' ) || shortcode_exists( $item['name'] ) ) {
					continue;
				}

				$items[ $index ] = array(
					'k'   => 'text',
					'raw' => $item['raw'],
				);
			}

			return $items;
		}

		/**
		 * Make one item of each skipped shortcode and everything inside it.
		 *
		 * @param array[] $items Items, paired.
		 * @return array[]
		 */
		private static function absorb_skipped( array $items ) {
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Prefixed hook name.
			$skip   = array_map( 'strtolower', (array) apply_filters( 'atfpp_classic_skip_shortcodes', self::SKIP_SHORTCODES ) );
			$result = array();
			$total  = count( $items );

			for ( $index = 0; $index < $total; $index++ ) {
				$item = $items[ $index ];

				if ( 'sc' === $item['k'] && ! $item['close'] && null !== $item['p'] && in_array( strtolower( $item['name'] ), $skip, true ) ) {
					$raw = '';

					for ( $inner = $index; $inner <= $item['p']; $inner++ ) {
						$raw .= $items[ $inner ]['raw'];
					}

					$result[] = array(
						'k'   => 'opaque',
						'raw' => $raw,
					);
					$index    = $item['p'];
					continue;
				}

				$result[] = $item;
			}

			return $result;
		}

		/**
		 * The part an item plays in a paragraph: `member` (text, an inline tag, a shortcode tag), `space`, `blank`
		 * (a blank line) or `boundary` (a block tag, a comment, text that is not translated).
		 *
		 * @param array $item Item.
		 * @return string
		 */
		private static function role( array $item ) {
			switch ( $item['k'] ) {
				case 'sc':
				case 'opaque':
					return 'member';
				case 'blank':
					return 'blank';
				case 'tag':
					return in_array( $item['name'], ATFPP_Html_Units::INLINE_TAGS, true ) ? 'member' : 'boundary';
				case 'text':
					if ( ! empty( $item['only'] ) ) {
						return 'boundary';
					}

					return self::is_space( $item['raw'] ) ? 'space' : 'member';
				default:
					return 'boundary';
			}
		}

		/**
		 * Whether a text has nothing but white space.
		 *
		 * @param string $text Text.
		 * @return bool
		 */
		private static function is_space( $text ) {
			$text = (string) $text;

			if ( mb_check_encoding( $text, 'UTF-8' ) ) {
				$text = str_replace( ATFPP_Html_Units::UNICODE_SPACES, ' ', $text );
			}

			return strspn( $text, ATFPP_Html_Units::ASCII_SPACES ) === strlen( $text );
		}

		/**
		 * Whether a paragraph goes on after a position: a member comes before the next boundary.
		 *
		 * @param array[] $items Items.
		 * @param int     $from  First position to look at.
		 * @return bool
		 */
		private static function member_ahead( array $items, $from ) {
			$total = count( $items );

			for ( $index = $from; $index < $total; $index++ ) {
				$role = self::role( $items[ $index ] );

				if ( 'member' === $role ) {
					return true;
				}

				if ( 'space' !== $role ) {
					return false;
				}
			}

			return false;
		}

		/**
		 * Decide which shortcode tags stay outside the units (`struct`) and which blank lines are masked.
		 *
		 * @param array[] $items Items, paired. Changed.
		 * @return void
		 */
		private static function classify( array &$items ) {
			$para = array();
			$seen = false;
			$id   = 0;

			foreach ( array_keys( $items ) as $index ) {
				$role = self::role( $items[ $index ] );

				if ( 'blank' === $role ) {
					if ( $seen && self::member_ahead( $items, $index + 1 ) ) {
						$items[ $index ]['mask'] = true;
						self::structure_of( $para, $items );
						$para = array();
						$seen = false;
						++$id;
						continue;
					}

					$role = 'space';
				}

				if ( 'boundary' === $role ) {
					self::structure_of( $para, $items );
					$para = array();
					$seen = false;
					++$id;
					continue;
				}

				$para[] = $index;

				if ( 'member' === $role ) {
					$seen                  = true;
					$items[ $index ]['id'] = $id;
				}
			}

			self::structure_of( $para, $items );
		}

		/**
		 * Find the shortcode tags of one paragraph that stay outside its units.
		 *
		 * @param int[]   $para  Positions of the items of the paragraph.
		 * @param array[] $items  Items. Changed.
		 * @return void
		 */
		private static function structure_of( array $para, array &$items ) {
			if ( ! $para ) {
				return;
			}

			self::strip_edges( $para, array_flip( $para ), $items );
		}

		/**
		 * Take the shortcode tags at the start and the end off a paragraph, and look at what is left.
		 *
		 * A shortcode that wraps all of it, and a tag that has no partner in it, are marked `struct`. When only a row of
		 * two or more whole shortcodes is left, each one is looked at in the same way.
		 *
		 * @param int[]   $run    Positions, in order.
		 * @param array   $inside Positions of the paragraph as keys.
		 * @param array[] $items  Items. Changed.
		 * @return void
		 */
		private static function strip_edges( array $run, array $inside, array &$items ) {
			while ( true ) {
				$run = self::trim_space( $run, $items );

				if ( ! $run ) {
					return;
				}

				$first = $run[0];
				$last  = $run[ count( $run ) - 1 ];

				if ( 'sc' === $items[ $first ]['k'] && ! $items[ $first ]['close'] && $first !== $last && $items[ $first ]['p'] === $last ) {
					$items[ $first ]['struct'] = true;
					$items[ $last ]['struct']  = true;
					$run                       = array_slice( $run, 1, -1 );
					continue;
				}

				if ( count( $run ) > 1 && self::is_lone( $items[ $first ], $inside ) ) {
					$items[ $first ]['struct'] = true;
					$run                       = array_slice( $run, 1 );
					continue;
				}

				if ( count( $run ) > 1 && self::is_lone( $items[ $last ], $inside ) ) {
					$items[ $last ]['struct'] = true;
					$run                      = array_slice( $run, 0, -1 );
					continue;
				}

				break;
			}

			$spans = array();
			$total = count( $run );

			for ( $at = 0; $at < $total; $at++ ) {
				$item = $items[ $run[ $at ] ];

				if ( 'text' === $item['k'] && self::is_space( $item['raw'] ) ) {
					continue;
				}

				$end = ( 'sc' === $item['k'] && ! $item['close'] && null !== $item['p'] ) ? array_search( $item['p'], $run, true ) : false;

				if ( false === $end || $end <= $at ) {
					return;
				}

				$spans[] = array_slice( $run, $at, $end - $at + 1 );
				$at      = $end;
			}

			if ( count( $spans ) < 2 ) {
				return;
			}

			foreach ( $spans as $span ) {
				self::strip_edges( $span, $inside, $items );
			}
		}

		/**
		 * Whether an item is a shortcode tag with no partner in the paragraph.
		 *
		 * @param array $item   Item.
		 * @param array $inside Positions of the paragraph as keys.
		 * @return bool
		 */
		private static function is_lone( array $item, array $inside ) {
			return 'sc' === $item['k'] && ( null === $item['p'] || ! isset( $inside[ $item['p'] ] ) );
		}

		/**
		 * Take the items that are only white space off both ends of a list.
		 *
		 * @param int[]   $positions Positions.
		 * @param array[] $items Items.
		 * @return int[]
		 */
		private static function trim_space( array $positions, array $items ) {
			while ( $positions && self::is_blank_text( $items[ reset( $positions ) ] ) ) {
				array_shift( $positions );
			}

			while ( $positions && self::is_blank_text( $items[ end( $positions ) ] ) ) {
				array_pop( $positions );
			}

			return array_values( $positions );
		}

		/**
		 * Whether an item is a text with nothing but white space.
		 *
		 * @param array $item Item.
		 * @return bool
		 */
		private static function is_blank_text( array $item ) {
			return 'text' === $item['k'] && self::is_space( $item['raw'] );
		}

		/**
		 * Build the masked copy.
		 *
		 * @param array[] $items Items, classified.
		 * @return array `html`, `raws` and `spans`.
		 */
		private static function emit( array $items ) {
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Prefixed hook name.
			$rules = (array) apply_filters( 'atfpp_classic_shortcode_attributes', array() );
			$html  = '';
			$raws  = array();
			$spans = array();

			foreach ( $items as $index => $item ) {
				$mask = '';
				$raw  = $item['raw'];

				switch ( $item['k'] ) {
					case 'blank':
						if ( ! empty( $item['mask'] ) ) {
							$mask   = self::tag( 'hr', count( $raws ), '', true );
							$raws[] = array( 'raw' => $raw );
						}
						break;
					case 'opaque':
						$mask   = self::tag( 'wbr', count( $raws ), '', true );
						$raws[] = array( 'raw' => $raw );
						break;
					case 'sc':
						$mask = self::mask_shortcode( $item, $index, $items, $rules, $raws );
						break;
				}

				if ( '' === $mask ) {
					$html .= $raw;
					continue;
				}

				$spans[] = array( strlen( $html ), strlen( $mask ), strlen( $raw ) );

				$html .= $mask;
			}

			return array(
				'html'  => $html,
				'raws'  => $raws,
				'spans' => $spans,
			);
		}

		/**
		 * The mask tag of a shortcode tag.
		 *
		 * @param array   $item  The item.
		 * @param int     $index Its position.
		 * @param array[] $items All items. The number of an opening tag is saved here for its closing tag.
		 * @param array   $rules Attribute rules by shortcode name.
		 * @param array   $raws  What each mask tag stands for. Changed.
		 * @return string
		 */
		private static function mask_shortcode( array $item, $index, array &$items, array $rules, array &$raws ) {
			$struct = ! empty( $item['struct'] );
			$paired = ! $struct && null !== $item['p'] && empty( $items[ $item['p'] ]['struct'] ) && isset( $item['id'], $items[ $item['p'] ]['id'] ) && $items[ $item['p'] ]['id'] === $item['id'];

			if ( $paired && $item['close'] ) {
				$raws[ $items[ $item['p'] ]['no'] ]['close'] = $item['raw'];

				return '</abbr>';
			}

			$number = count( $raws );
			$entry  = array( 'raw' => $item['raw'] );
			$attrs  = '';

			if ( ! $item['close'] && isset( $rules[ $item['name'] ] ) ) {
				$names = array_values( array_filter( (array) $rules[ $item['name'] ], 'is_string' ) );
				$slots = ATFPP_Html_Units::TRANSLATABLE_ATTRS;
				$used  = 0;

				$found = self::scan_shortcode_attrs( (string) $item['attrs'] );

				foreach ( $found as $pair ) {
					$value = $pair[1];

					if ( $used >= count( $slots ) ) {
						break;
					}

					if ( ! in_array( $pair[0], $names, true ) || 1 !== preg_match( '/\p{L}/u', $value ) ) {
						continue;
					}

					$slot                    = $slots[ $used++ ];
					$entry['attrs'][ $slot ] = array( $pair[0], html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					$attrs                  .= ' ' . $slot . '="' . esc_attr( $value ) . '"';
				}
			}

			$raws[] = $entry;

			if ( $paired ) {
				$items[ $index ]['no'] = $number;

				return self::tag( 'abbr', $number, $attrs, false );
			}

			return self::tag( $struct ? 'hr' : 'wbr', $number, $attrs, true );
		}

		/**
		 * A mask tag.
		 *
		 * @param string $name    Tag name.
		 * @param int    $number  Number in the list of what the tags stand for.
		 * @param string $attrs   More attributes, each with a space before it.
		 * @param bool   $no_end  True for a tag with no closing tag.
		 * @return string
		 */
		private static function tag( $name, $number, $attrs, $no_end ) {
			return '<' . $name . ' ' . self::MARKER . '="' . (int) $number . '"' . $attrs . ( $no_end ? '/>' : '>' );
		}

		/**
		 * The position in the original content of a position in the masked copy.
		 *
		 * @param array[] $spans  Spans of mask(): start in the masked copy, length there, length in the original.
		 * @param int     $offset Position in the masked copy.
		 * @return int
		 */
		private static function original_offset( array $spans, $offset ) {
			$delta = 0;

			foreach ( $spans as $span ) {
				if ( $offset >= $span[0] + $span[1] ) {
					$delta += $span[2] - $span[1];
					continue;
				}

				if ( $offset > $span[0] ) {
					return $span[0] + $delta;
				}

				break;
			}

			return $offset + $delta;
		}

		/**
		 * Turn the mask tags of a string back into what they stand for.
		 *
		 * A translated attribute of a shortcode is written into its tag. A tag that is not a mask tag stays as it is.
		 *
		 * @param string $html The masked copy, or a part of it, after translation.
		 * @param array  $raws What each mask tag stands for.
		 * @return string
		 */
		private static function unmask( $html, array $raws ) {
			$html = (string) $html;
			$len  = strlen( $html );
			$open = array();
			$out  = '';
			$pos  = 0;
			$word = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';

			while ( $pos < $len ) {
				$lt = strpos( $html, '<', $pos );

				if ( false === $lt ) {
					$out .= substr( $html, $pos );
					break;
				}

				$gt = strpos( $html, '>', $lt + 1 );

				if ( false === $gt ) {
					$out .= substr( $html, $pos );
					break;
				}

				$tag     = substr( $html, $lt, $gt - $lt + 1 );
				$matched = false;

				if ( 0 === strncasecmp( $tag, '</abbr', 6 ) ) {
					$rest = substr( $tag, 6, -1 );
					if ( strspn( $rest, ATFPP_Html_Units::ASCII_SPACES ) === strlen( $rest ) ) {
						$matched = true;
					}
				} else {
					foreach ( array( '<hr', '<wbr', '<abbr' ) as $pfx ) {
						$plen = strlen( $pfx );
						if ( 0 === strncasecmp( $tag, $pfx, $plen ) && false === strpos( $word, $tag[ $plen ] ) ) {
							$matched = true;
							break;
						}
					}
				}

				if ( ! $matched ) {
					$out .= substr( $html, $pos, $lt - $pos + 1 );
					$pos  = $lt + 1;
					continue;
				}

				$out .= substr( $html, $pos, $lt - $pos );
				$pos  = $gt + 1;

				if ( 0 === strpos( $tag, '</' ) ) {
					$key  = array_pop( $open );
					$out .= null !== $key && isset( $raws[ $key ]['close'] ) ? $raws[ $key ]['close'] : $tag;
					continue;
				}

				$number = self::find_marker_number( $tag );
				$real   = null !== $number && isset( $raws[ $number ] );

				if ( ! $real ) {
					if ( 0 === stripos( $tag, '<abbr' ) ) {
						$open[] = null;
					}
					$out .= $tag;
					continue;
				}

				if ( 0 === stripos( $tag, '<abbr' ) ) {
					$open[] = $number;
				}

				$out .= self::write_attributes( $raws[ $number ], $tag );
			}

			return $out;
		}

		/**
		 * The original text of a shortcode tag, with the translated attributes written into it.
		 *
		 * @param array  $entry What the mask tag stands for.
		 * @param string $tag   The mask tag as it is after translation.
		 * @return string
		 */
		private static function write_attributes( array $entry, $tag ) {
			$raw = $entry['raw'];

			if ( empty( $entry['attrs'] ) ) {
				return $raw;
			}

			foreach ( $entry['attrs'] as $slot => $original ) {
				$now = self::read_slot_attr( $tag, $slot );

				if ( null === $now ) {
					continue;
				}

				$value = html_entity_decode( $now, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

				if ( $value === $original[1] ) {
					continue;
				}

				$quoted = false === strpos( $value, '"' ) ? '"' . $value . '"' : ( false === strpos( $value, "'" ) ? "'" . $value . "'" : '"' . str_replace( '"', "\u{201D}", $value ) . '"' );
				$raw    = self::replace_first_attr( $raw, $original[0], $quoted );
			}

			return $raw;
		}

		/**
		 * The shape of a masked copy: its block tags and its mask tags, in order, with no text.
		 *
		 * @param string $html Masked copy.
		 * @return array
		 */
		private static function shape( $html ) {
			$shape = array();
			$html  = (string) $html;
			$len   = strlen( $html );
			$pos   = 0;

			while ( $pos < $len ) {
				$lt = strpos( $html, '<', $pos );

				if ( false === $lt ) {
					break;
				}

				$p     = $lt + 1;
				$slash = '';

				if ( $p < $len && '/' === $html[ $p ] ) {
					$slash = '/';
					++$p;
				}

				if ( $p < $len && ( ( $html[ $p ] >= 'a' && $html[ $p ] <= 'z' ) || ( $html[ $p ] >= 'A' && $html[ $p ] <= 'Z' ) ) ) {
					$nlen = 1 + strspn( $html, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789:_-', $p + 1 );
					$gt   = strpos( $html, '>', $p + $nlen );

					if ( false !== $gt ) {
						$name   = strtolower( substr( $html, $p, $nlen ) );
						$rest   = substr( $html, $p + $nlen, $gt - ( $p + $nlen ) );
						$number = self::find_marker_number( $rest );

						if ( null !== $number ) {
							$shape[] = array( $slash, $name, $number );
						} elseif ( ! in_array( $name, ATFPP_Html_Units::INLINE_TAGS, true ) ) {
							$shape[] = array( $slash, $name, 0 );
						}

						$pos = $gt + 1;
						continue;
					}
				}

				$pos = $lt + 1;
			}

			return $shape;
		}

		/**
		 * Whether a trimmed string is a single http(s) or www URL with no whitespace.
		 *
		 * @param string $text Trimmed text.
		 * @return bool
		 */
		private static function is_plain_url( $text ) {
			$len = strlen( $text );

			if ( 0 === $len || strcspn( $text, ATFPP_Html_Units::ASCII_SPACES ) !== $len ) {
				return false;
			}

			foreach ( array( 'http://', 'https://', 'www.' ) as $prefix ) {
				$plen = strlen( $prefix );

				if ( $len > $plen && 0 === strncasecmp( $text, $prefix, $plen ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Scan quoted `name="value"` or `name='value'` attributes in a shortcode attribute string.
		 *
		 * @param string $attrs Attribute substring.
		 * @return array[] Pairs of `[ name, value ]`.
		 */
		private static function scan_shortcode_attrs( $attrs ) {
			$out   = array();
			$len   = strlen( $attrs );
			$pos   = 0;
			$chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

			while ( $pos < $len ) {
				$c        = $attrs[ $pos ];
				$is_start = ( $c >= 'a' && $c <= 'z' ) || ( $c >= 'A' && $c <= 'Z' ) || '_' === $c;
				$prev_ok  = 0 === $pos || false === strpos( $chars, $attrs[ $pos - 1 ] );

				if ( $is_start && $prev_ok ) {
					$name_len = 1 + strspn( $attrs, $chars, $pos + 1 );
					$p        = $pos + $name_len;
					$p       += strspn( $attrs, ATFPP_Html_Units::ASCII_SPACES, $p );

					if ( $p < $len && '=' === $attrs[ $p ] ) {
						++$p;
						$p += strspn( $attrs, ATFPP_Html_Units::ASCII_SPACES, $p );

						if ( $p < $len && ( '"' === $attrs[ $p ] || "'" === $attrs[ $p ] ) ) {
							$quote = $attrs[ $p ];
							$end   = strpos( $attrs, $quote, $p + 1 );

							if ( false !== $end ) {
								$out[] = array( substr( $attrs, $pos, $name_len ), substr( $attrs, $p + 1, $end - $p - 1 ) );
								$pos   = $end + 1;
								continue;
							}
						}
					}

					$pos += $name_len;
					continue;
				}

				++$pos;
			}

			return $out;
		}

		/**
		 * Read the integer marker attribute (`\s` + MARKER + `="N"`) from a tag or attribute fragment.
		 *
		 * @param string $text Tag or attribute string.
		 * @return int|null
		 */
		private static function find_marker_number( $text ) {
			$needle = self::MARKER . '="';
			$nlen   = strlen( $needle );
			$len    = strlen( $text );
			$pos    = 0;

			while ( $pos < $len ) {
				$idx = strpos( $text, $needle, $pos );

				if ( false === $idx ) {
					return null;
				}

				if ( $idx > 0 && false !== strpos( ATFPP_Html_Units::ASCII_SPACES, $text[ $idx - 1 ] ) ) {
					$dstart = $idx + $nlen;
					$dlen   = strspn( $text, '0123456789', $dstart );

					if ( $dlen > 0 && $dstart + $dlen < $len && '"' === $text[ $dstart + $dlen ] ) {
						return (int) substr( $text, $dstart, $dlen );
					}
				}

				$pos = $idx + 1;
			}

			return null;
		}

		/**
		 * Read a double-quoted attribute value by exact name (not preceded by a word or hyphen char).
		 *
		 * @param string $tag  Tag string.
		 * @param string $slot Attribute name.
		 * @return string|null
		 */
		private static function read_slot_attr( $tag, $slot ) {
			$needle = $slot . '="';
			$nlen   = strlen( $needle );
			$len    = strlen( $tag );
			$pos    = 0;
			$chars  = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

			while ( $pos < $len ) {
				$idx = strpos( $tag, $needle, $pos );

				if ( false === $idx ) {
					return null;
				}

				if ( 0 === $idx || false === strpos( $chars, $tag[ $idx - 1 ] ) ) {
					$vstart = $idx + $nlen;
					$vend   = strpos( $tag, '"', $vstart );

					if ( false !== $vend ) {
						return substr( $tag, $vstart, $vend - $vstart );
					}
				}

				$pos = $idx + 1;
			}

			return null;
		}

		/**
		 * Replace the first quoted value of an attribute in a raw shortcode tag.
		 *
		 * @param string $raw    Raw shortcode tag.
		 * @param string $name   Attribute name.
		 * @param string $quoted Replacement quoted value.
		 * @return string
		 */
		private static function replace_first_attr( $raw, $name, $quoted ) {
			$nlen  = strlen( $name );
			$len   = strlen( $raw );
			$pos   = 0;
			$chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

			while ( $pos < $len ) {
				$idx = strpos( $raw, $name, $pos );

				if ( false === $idx ) {
					return $raw;
				}

				if ( 0 === $idx || false === strpos( $chars, $raw[ $idx - 1 ] ) ) {
					$p  = $idx + $nlen;
					$p += strspn( $raw, ATFPP_Html_Units::ASCII_SPACES, $p );

					if ( $p < $len && '=' === $raw[ $p ] ) {
						++$p;
						$p += strspn( $raw, ATFPP_Html_Units::ASCII_SPACES, $p );

						if ( $p < $len && ( '"' === $raw[ $p ] || "'" === $raw[ $p ] ) ) {
							$quote = $raw[ $p ];
							$end   = strpos( $raw, $quote, $p + 1 );

							if ( false !== $end ) {
								return substr( $raw, 0, $p ) . $quoted . substr( $raw, $end + 1 );
							}
						}
					}
				}

				$pos = $idx + 1;
			}

			return $raw;
		}

		/**
		 * Compute a SHA-256 fingerprint for a list of segmenter items.
		 *
		 * @param array[] $items Items with prefix and string keys.
		 * @return string
		 */
		public static function hash_items( array $items ) {
			$parts = array();

			foreach ( $items as $item ) {
				$parts[] = array( $item['prefix'], $item['string'] );
			}

			return hash( 'sha256', (string) wp_json_encode( $parts ) );
		}

		/**
		 * Extract a segment set from a list of collected field items.
		 *
		 * @param string  $builder Segmenter builder key (fields).
		 * @param array[] $items   Collected items.
		 * @return array
		 */
		public static function extract_items( $builder, array $items ) {
			$set = array(
				'builder'      => $builder,
				'content_hash' => self::hash_items( $items ),
				'segments'     => array(),
				'skipped'      => array(),
			);

			foreach ( $items as $item ) {
				$read = self::extract_text( $item['string'], $item['prefix'], $item['label'] );

				foreach ( $read['segments'] as $segment ) {
					$set['segments'][] = $segment;
				}

				foreach ( $read['skipped'] as $skipped ) {
					$set['skipped'][] = $skipped;
				}
			}

			return $set;
		}
	}
}
