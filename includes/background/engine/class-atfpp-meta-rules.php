<?php
/**
 * Which values of a custom field are text for a reader.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFPP_Meta_Rules' ) ) {

	/**
	 * The rule for the custom fields (SEO fields and ACF text fields) that the plugin translates.
	 *
	 * Which keys are translated is decided by ATFP_Helper::get_automatic_translate_meta_fields(). A value that is not
	 * text for a reader (a link, an email address, a phone number, a colour, a date, a number, JSON, a list of ids, a
	 * shortcode alone) is never sent to the translator, whatever the key is: see is_text().
	 */
	final class ATFPP_Meta_Rules {
		/**
		 * Whether a value is text for a reader. A link, an email address, a phone number, a colour, a date or time, a number with a unit
		 * or a currency, JSON or serialized data, a list of ids, a file name and a shortcode alone are not: they are copied, not translated.
		 *
		 * @param mixed $value The value.
		 * @return bool
		 */
		public static function is_text( $value ) {
			if ( ! is_string( $value ) ) {
				return false;
			}

			$value = trim( $value );

			if ( '' === $value ) {
				return false;
			}

			// A link, an email address, a phone number.
			if ( self::is_link_value( $value ) || false !== is_email( $value ) || self::is_phone_value( $value ) ) {
				return false;
			}

			// A colour, a date, a time, a number with a unit or a currency, a version, a UUID, a list of ids, a filename.
			if ( self::is_structured_token( $value ) || 1 === preg_match( '/^[\p{Sc}+\-]?\s*\d[\d.,\s]*\s*(?:%|px|em|rem|vh|vw|pt|ms|s|kb|mb|gb|kg|g|cm|mm|m|km|\p{Sc}|eur|usd|gbp|inr|jpy|cny|cad|aud|chf|rub|brl|mxn)?$/iu', $value ) ) {
				return false;
			}

			// JSON (an object or a list), serialized data.
			if ( '[' === $value[0] || '{' === $value[0] ) {
				$decoded = json_decode( $value, true );

				if ( null !== $decoded && is_array( $decoded ) ) {
					return false;
				}
			}

			if ( is_serialized( $value ) ) {
				return false;
			}

			// A shortcode alone, such as `[gallery ids="1,2"]`.
			if ( self::is_sole_shortcode( $value ) ) {
				return false;
			}

			// Markup without a letter in it.
			return 1 === preg_match( '/\p{L}/u', wp_strip_all_tags( $value ) );
		}

		/**
		 * Whether a trimmed value is a link (`http://`, `https://`, `ftp://`, `file://`, `mailto:`, `tel:`, `sms:`, `www.`) with no whitespace.
		 *
		 * @param string $value Trimmed value.
		 * @return bool
		 */
		private static function is_link_value( $value ) {
			$len = strlen( $value );

			if ( 0 === $len || strcspn( $value, ATFPP_Html_Units::ASCII_SPACES ) !== $len ) {
				return false;
			}

			foreach ( array( 'http://', 'https://', 'ftp://', 'file://', 'mailto:', 'tel:', 'sms:', 'www.' ) as $prefix ) {
				$plen = strlen( $prefix );

				if ( $len > $plen && 0 === strncasecmp( $value, $prefix, $plen ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Whether a trimmed value looks like a phone number (`+?[0-9][0-9\s().-]{6,}`).
		 *
		 * @param string $value Trimmed value.
		 * @return bool
		 */
		private static function is_phone_value( $value ) {
			$len = strlen( $value );
			$p   = ( $len > 0 && '+' === $value[0] ) ? 1 : 0;

			if ( $p >= $len || $value[ $p ] < '0' || $value[ $p ] > '9' ) {
				return false;
			}

			$rest = substr( $value, $p + 1 );

			return strlen( $rest ) >= 6 && strspn( $rest, '0123456789().-' . ATFPP_Html_Units::ASCII_SPACES ) === strlen( $rest );
		}

		/**
		 * Whether a trimmed value is a hex colour, date, time, version, UUID, ID list, plain symbols, or file name.
		 *
		 * @param string $value Trimmed value.
		 * @return bool
		 */
		private static function is_structured_token( $value ) {
			$len    = strlen( $value );
			$digits = '0123456789';
			$hex    = '0123456789abcdefABCDEF';

			// Plain digits/symbols.
			if ( strspn( $value, '0123456789.- _#!$%^&*()+~`' ) === $len ) {
				return true;
			}

			// Hex colour.
			if ( '#' === $value[0] && in_array( $len, array( 4, 5, 7, 9 ), true ) && strspn( $value, $hex, 1 ) === $len - 1 ) {
				return true;
			}

			// UUID.
			if ( 36 === $len && '-' === $value[8] && '-' === $value[13] && '-' === $value[18] && '-' === $value[23]
				&& 8 === strspn( $value, $hex, 0 ) && 4 === strspn( $value, $hex, 9 ) && 4 === strspn( $value, $hex, 14 )
				&& 4 === strspn( $value, $hex, 19 ) && 12 === strspn( $value, $hex, 24 ) ) {
				return true;
			}

			// Comma-separated IDs.
			if ( false !== strpos( $value, ',' ) ) {
				$parts = explode( ',', $value );
				$all   = count( $parts ) >= 2;

				foreach ( $parts as $idx => $part ) {
					$trimmed = 0 === $idx ? rtrim( $part, ATFPP_Html_Units::ASCII_SPACES ) : ( count( $parts ) - 1 === $idx ? ltrim( $part, ATFPP_Html_Units::ASCII_SPACES ) : trim( $part, ATFPP_Html_Units::ASCII_SPACES ) );
					if ( '' === $trimmed || ! ctype_digit( $trimmed ) ) {
						$all = false;
						break;
					}
				}

				if ( $all ) {
					return true;
				}
			}

			// ISO date (YYYY-MM-DD with optional time and timezone).
			if ( $len >= 10 && 4 === strspn( $value, $digits, 0 ) && '-' === $value[4] && 2 === strspn( $value, $digits, 5 ) && '-' === $value[7] && 2 === strspn( $value, $digits, 8 ) ) {
				if ( 10 === $len ) {
					return true;
				}
				if ( $len >= 16 && ( ' ' === $value[10] || 'T' === $value[10] ) && 2 === strspn( $value, $digits, 11 ) && ':' === $value[13] && 2 === strspn( $value, $digits, 14 ) ) {
					$p = 16;
					if ( $p + 3 <= $len && ':' === $value[ $p ] && 2 === strspn( $value, $digits, $p + 1 ) ) {
						$p += 3;
					}
					if ( $p === $len ) {
						return true;
					}
					if ( $p + 1 === $len && 'Z' === $value[ $p ] ) {
						return true;
					}
					if ( ( '+' === $value[ $p ] || '-' === $value[ $p ] ) && $p + 5 <= $len && 2 === strspn( $value, $digits, $p + 1, 2 ) ) {
						$q = $p + 3;
						if ( $q < $len && ':' === $value[ $q ] ) {
							++$q;
						}
						if ( $q + 2 === $len && 2 === strspn( $value, $digits, $q ) ) {
							return true;
						}
					}
				}
			}

			// Slash/dot/dash date with optional time.
			$d1 = strspn( $value, $digits, 0 );
			if ( $d1 >= 1 && $d1 <= 2 && $d1 < $len && false !== strpos( '/.-', $value[ $d1 ] ) ) {
				$p  = $d1 + 1;
				$d2 = strspn( $value, $digits, $p );
				if ( $d2 >= 1 && $d2 <= 2 && $p + $d2 < $len && false !== strpos( '/.-', $value[ $p + $d2 ] ) ) {
					$p += $d2 + 1;
					$d3 = strspn( $value, $digits, $p );
					if ( $d3 >= 2 && $d3 <= 4 ) {
						$p += $d3;
						if ( $p === $len ) {
							return true;
						}
						$ws = strspn( $value, ATFPP_Html_Units::ASCII_SPACES, $p );
						if ( $ws >= 1 ) {
							$p += $ws;
							$h  = strspn( $value, $digits, $p );
							if ( $h >= 1 && $h <= 2 && $p + $h < $len && ':' === $value[ $p + $h ] && 2 === strspn( $value, $digits, $p + $h + 1 ) ) {
								$p += $h + 3;
								$p += strspn( $value, ATFPP_Html_Units::ASCII_SPACES, $p );
								$rm = substr( $value, $p );
								if ( '' === $rm || 0 === strcasecmp( $rm, 'AM' ) || 0 === strcasecmp( $rm, 'PM' ) ) {
									return true;
								}
							}
						}
					}
				}
			}

			// Time value with optional seconds and meridiem.
			if ( $d1 >= 1 && $d1 <= 2 && $d1 < $len && ':' === $value[ $d1 ] && 2 === strspn( $value, $digits, $d1 + 1 ) ) {
				$p = $d1 + 3;
				if ( $p + 3 <= $len && ':' === $value[ $p ] && 2 === strspn( $value, $digits, $p + 1 ) ) {
					$p += 3;
				}
				$p += strspn( $value, ATFPP_Html_Units::ASCII_SPACES, $p );
				$rm = substr( $value, $p );
				if ( '' === $rm || 0 === strcasecmp( $rm, 'AM' ) || 0 === strcasecmp( $rm, 'PM' ) ) {
					return true;
				}
			}

			// Semantic version string with optional suffix.
			$vp = ( 'v' === $value[0] || 'V' === $value[0] ) ? 1 : 0;
			$vn = strspn( $value, $digits, $vp );
			if ( $vn >= 1 ) {
				$p    = $vp + $vn;
				$dots = 0;
				while ( $dots < 3 && $p < $len && '.' === $value[ $p ] ) {
					$dn = strspn( $value, $digits, $p + 1 );
					if ( 0 === $dn ) {
						break;
					}
					$p += 1 + $dn;
					++$dots;
				}
				if ( $dots >= 1 ) {
					if ( $p === $len ) {
						return true;
					}
					if ( '-' === $value[ $p ] && $p + 1 < $len && strspn( $value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.', $p + 1 ) === $len - $p - 1 ) {
						return true;
					}
				}
			}

			// File name with known extension.
			$dot = strrpos( $value, '.' );
			if ( false !== $dot && $dot >= 1 && $dot < $len - 1 ) {
				$ext         = strtolower( substr( $value, $dot + 1 ) );
				static $exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'avif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'mp3', 'mp4', 'mov', 'csv', 'txt', 'json', 'xml', 'css', 'js' );
				if ( in_array( $ext, $exts, true ) && strspn( $value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-./\ ', 0, $dot ) === $dot ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Whether a trimmed value is a single shortcode tag (optionally with an empty closing tag).
		 *
		 * @param string $value Trimmed value.
		 * @return bool
		 */
		private static function is_sole_shortcode( $value ) {
			$len   = strlen( $value );
			$chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

			if ( $len < 3 || '[' !== $value[0] ) {
				return false;
			}

			$n = strspn( $value, $chars, 1 );

			if ( $n < 1 ) {
				return false;
			}

			$p = 1 + $n;

			if ( $p < $len && false !== strpos( ATFPP_Html_Units::ASCII_SPACES, $value[ $p ] ) ) {
				++$p;
				$p += strcspn( $value, ']', $p );
			}

			if ( $p >= $len || ']' !== $value[ $p ] ) {
				return false;
			}

			++$p;

			if ( $p === $len ) {
				return true;
			}

			if ( $p + 2 >= $len || '[' !== $value[ $p ] || '/' !== $value[ $p + 1 ] ) {
				return false;
			}

			$p += 2;
			$cn = strspn( $value, $chars, $p );

			return $cn >= 1 && $p + $cn + 1 === $len && ']' === $value[ $p + $cn ];
		}
	}
}
