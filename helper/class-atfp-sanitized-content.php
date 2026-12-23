<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ATFP_Sanitized_Content' ) ) :
	class ATFP_Sanitized_Content {

		/**
	 * The HTML to sanitize.
	 *
	 * @var string
	 */
	private $source_html;

	/**
	 * The target HTML.
	 *
	 * @var string
	 */
	private $translated_html;

	/**
	 * The sanitized HTML.
	 *
	 * @var string
	 */
	private $sanitized_html;

	/**
	 * The allowed styles.
	 *
	 * @var array
	 */
	private $allowed_styles;

	/**
	 * Constructor.
	 *
	 * @param string $html The source HTML to sanitize.
	 */
	public function __construct( string $html ) {
		$this->source_html = $html;
	}

	/**
	 * Checks if the string has HTML.
	 *
	 * @param string $string The string to check.
	 * @return bool True if the string has HTML, false otherwise.
	 */
	private function string_has_html( string $string ): bool {
		return wp_strip_all_tags( $string ) !== $string;
	}

	/**
	 * Extracts the allowed HTML from the string.
	 *
	 * @param string $html The source HTML to extract the allowed HTML from.
	 * @return array The allowed HTML.
	 */
	private function extract_allowed_html_from_string( string $html ): array {

		// Start from the core post allow-list. Tags/attributes found in the source
		// are only added on top of it, and never replace core attribute rules.
		$allowed_html = wp_kses_allowed_html( 'post' );

		if ( empty( $html ) ) {
			return $allowed_html;
		}

		preg_match_all(
			'/<([a-z0-9\-]+)(\s[^>]*?)?>/i',
			$html,
			$tag_matches,
			PREG_SET_ORDER
		);

		foreach ( $tag_matches as $tag_match ) {

			$tag = strtolower( $tag_match[1] );

			// Never let the source introduce executable/embedding tags.
			if ( in_array( $tag, self::get_disallowed_source_tags(), true ) ) {
				continue;
			}

			if ( ! isset( $allowed_html[ $tag ] ) || ! is_array( $allowed_html[ $tag ] ) ) {
				$allowed_html[ $tag ] = array();
			}

			if ( empty( $tag_match[2] ) ) {
				continue;
			}

			$attr_string = trim( $tag_match[2] );

			// Attribute names follow the HTML/core rules: "_" is part of the name,
			// so "data-x_ontoggle" is one data attribute, not "data-x" + "ontoggle".
			preg_match_all(
				'/(?:^|\s|\/)([_a-z][-_a-z0-9:.]*)(\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'>]+))?/i',
				$attr_string,
				$attr_matches,
				PREG_SET_ORDER
			);

			foreach ( $attr_matches as $attr_match ) {

				$attr = strtolower( $attr_match[1] );

				if ( $attr === $tag ) {
					continue;
				}

				// Block every event handler and other attributes that can execute code.
				if ( self::is_unsafe_source_attribute( $attr ) ) {
					continue;
				}

				$allowed_html[ $tag ][ $attr ] = true;
			}
		}

		return $allowed_html;
	}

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

	/**
	 * Allow-list for translated block markup.
	 *
	 * Same as the HTML allow-list, but keeps the attributes WordPress core puts on
	 * block <svg> icons (details, social links, file, ...). Inline SVG from the
	 * source is otherwise left out.
	 *
	 * @param array $allowed_html Allow-list used for HTML content.
	 * @return array
	 */
	private function get_block_allowed_html( array $allowed_html ): array {
		$svg_attrs = array(
			'xmlns'       => true,
			'width'       => true,
			'height'      => true,
			'viewbox'     => true,
			'viewBox'     => true,
			'aria-hidden' => true,
			'focusable'   => true,
			'role'        => true,
			'class'       => true,
			'style'       => true,
			'fill'        => true,
		);

		foreach ( array( 'svg', 'path', 'g', 'polygon', 'rect', 'circle' ) as $svg_tag ) {
			$existing                 = isset( $allowed_html[ $svg_tag ] ) && is_array( $allowed_html[ $svg_tag ] ) ? $allowed_html[ $svg_tag ] : array();
			$allowed_html[ $svg_tag ] = array_merge( $existing, $svg_attrs );
		}

		return $allowed_html;
	}

	/**
	 * Gets the boolean attributes without value.
	 *
	 * @param string $html The source HTML to get the boolean attributes without value from.
	 * @return array The boolean attributes without value.
	 */
	private function get_boolean_attrs_without_value( string $html ): array {

		$boolean_attrs = array(
			'required',
			'disabled',
			'checked',
			'selected',
			'readonly',
			'multiple',
			'autofocus',
			'novalidate',
			'formnovalidate',
			'hidden',
		);

		$found_attrs = array();

		foreach ( $boolean_attrs as $attr ) {

			if ( preg_match( '/\s' . $attr . '(\s|>|\/)/i', $html ) &&
			! preg_match( '/\s' . $attr . '\s*=/i', $html ) ) {
				$found_attrs[] = $attr;
			}
		}

		return $found_attrs;
	}

	/**
	 * Normalizes the boolean attributes conditionally.
	 *
	 * @param string $translated_html The translated HTML to normalize the boolean attributes conditionally.
	 * @param array  $boolean_attrs_to_fix The boolean attributes to fix.
	 * @return string The normalized HTML.
	 */
	private function normalize_boolean_attributes_conditionally(
		string $translated_html,
		array $boolean_attrs_to_fix
	): string {

		if ( empty( $boolean_attrs_to_fix ) ) {
			return $translated_html;
		}

		foreach ( $boolean_attrs_to_fix as $attr ) {
			$translated_html = preg_replace(
				'/\s' . $attr . '=""/i',
				' ' . $attr,
				$translated_html
			);
		}

		return $translated_html;
	}

	/**
	 * Gets the sanitized content.
	 *
	 * @param string $translated_html The translated HTML to sanitize.
	 * @return string The sanitized content.
	 */
	public function get_sanitized_content(string $translated_html): string {
		$this->translated_html = $translated_html;

		if ( ! $this->string_has_html( $this->translated_html ) ) {
			return wp_kses_post( $this->translated_html );
		}

		$this->sanitize_html();
		return $this->sanitized_html;
	}

	private function extract_allowed_styles_from_string( string $html ): array {

		$allowed_styles = array();
	
		if ( empty( $html ) ) {
			return $allowed_styles;
		}
	
		// 1. Get all style="..." attributes
		preg_match_all( '/style\s*=\s*["\']([^"\']*)["\']/i', $html, $matches );
	
		if ( empty( $matches[1] ) ) {
			return $allowed_styles;
		}
	
		foreach ( $matches[1] as $style_string ) {
	
			// 2. Split CSS declarations
			$declarations = explode( ';', $style_string );
	
			foreach ( $declarations as $declaration ) {
	
				if ( strpos( $declaration, ':' ) === false ) {
					continue;
				}
	
				// 3. Extract property name before colon
				list( $property ) = explode( ':', $declaration, 2 );
	
				$property = strtolower( trim( $property ) );
	
				if ( ! empty( $property ) ) {
					$allowed_styles[] = sanitize_text_field(wp_unslash($property));
				}
			}
		}
	
		// 4. Remove duplicates & reindex
		$allowed_styles = array_values( array_unique( $allowed_styles ) );
	
		return $allowed_styles;
	}	

		/**
		 * Sanitize a parsed block tree and serialize it.
		 *
		 * Sanitizing the serialized document means handing block delimiters to
		 * `wp_kses()`, which rewrites the inside of HTML comments: it normalizes
		 * entities and collapses runs of dashes. `serialize_blocks()` escapes `&`,
		 * `<` and `--` as unicode sequences, so core's own output survives that
		 * intact -- but nothing guarantees it for delimiters written by hand, by a
		 * migration, or by another tool, and a rewritten delimiter means the block
		 * no longer matches what its `save()` regenerates.
		 *
		 * Sanitizing per fragment removes the exposure entirely: the HTML that
		 * actually lands in the document -- `innerHTML` and the `innerContent`
		 * chunks -- gets the same allow-list it always did, and the delimiters are
		 * never passed to kses at all.
		 *
		 * Block attributes are deliberately left alone. `serialize_blocks()` writes
		 * them as JSON rather than as markup, and sanitizing them is precisely what
		 * broke the delimiters; blocks that render an attribute escape it themselves.
		 *
		 * @param array $blocks Parsed blocks, as returned by `parse_blocks()`.
		 * @return string Serialized, sanitized block markup.
		 */
		public function get_sanitized_blocks( array $blocks ): string {

			if ( ! isset( $this->allowed_styles ) || empty( $this->allowed_styles ) ) {
				$this->allowed_styles = $this->extract_allowed_styles_from_string( $this->source_html );
			}

			add_filter( 'safe_style_css', array( $this, 'autopoly_allow_flex_styles' ), 10, 1 );

			$allowed_html_tags    = $this->extract_allowed_html_from_string( $this->source_html );
			$boolean_attrs_to_fix = $this->get_boolean_attrs_without_value( $this->source_html );

			$sanitized = $this->sanitize_block_list( $blocks, $this->get_block_allowed_html( $allowed_html_tags ), $boolean_attrs_to_fix );

			remove_filter( 'safe_style_css', array( $this, 'autopoly_allow_flex_styles' ), 10 );

			return serialize_blocks( $sanitized );
		}

		/**
		 * Sanitize the markup carried by each block, innerBlocks included.
		 *
		 * @param array $blocks               Parsed blocks.
		 * @param array $allowed_html_tags    Allow-list derived from the source post.
		 * @param array $boolean_attrs_to_fix Boolean attributes written without a value.
		 * @return array The blocks, with their markup sanitized.
		 */
		private function sanitize_block_list( array $blocks, array $allowed_html_tags, array $boolean_attrs_to_fix ): array {

			foreach ( $blocks as $index => $block ) {

				if ( ! is_array( $block ) ) {
					continue;
				}

				if ( isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) && '' !== $block['innerHTML'] ) {
					$blocks[ $index ]['innerHTML'] = $this->sanitize_fragment( $block['innerHTML'], $allowed_html_tags, $boolean_attrs_to_fix );
				}

				if ( isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
					foreach ( $block['innerContent'] as $chunk_index => $chunk ) {
						// A null entry marks where an inner block belongs and has to stay null.
						if ( is_string( $chunk ) && '' !== $chunk ) {
							$blocks[ $index ]['innerContent'][ $chunk_index ] = $this->sanitize_fragment( $chunk, $allowed_html_tags, $boolean_attrs_to_fix );
						}
					}
				}

				if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && ! empty( $block['innerBlocks'] ) ) {
					$blocks[ $index ]['innerBlocks'] = $this->sanitize_block_list( $block['innerBlocks'], $allowed_html_tags, $boolean_attrs_to_fix );
				}
			}

			return $blocks;
		}

		/**
		 * Sanitize one piece of block markup.
		 *
		 * @param string $html                 Markup fragment.
		 * @param array  $allowed_html_tags    Allow-list derived from the source post.
		 * @param array  $boolean_attrs_to_fix Boolean attributes written without a value.
		 * @return string
		 */
		private function sanitize_fragment( string $html, array $allowed_html_tags, array $boolean_attrs_to_fix ): string {
			$sanitized = wp_kses( $html, $allowed_html_tags );

			return $this->normalize_boolean_attributes_conditionally( $sanitized, $boolean_attrs_to_fix );
		}

	/**
	 * Sanitizes the HTML.
	 *
	 * @return void
	 */
	private function sanitize_html(): void {

		if(!isset($this->allowed_styles) || empty($this->allowed_styles)){
			$this->allowed_styles = $this->extract_allowed_styles_from_string( $this->source_html );
		}

		// Add the filter to allow the flex styles
		add_filter( 'safe_style_css', array( $this, 'autopoly_allow_flex_styles' ), 10, 1 );

		// Extract allowed tags + attributes from source HTML.
		$allowed_html_tags = $this->extract_allowed_html_from_string( $this->source_html );

		// Detect boolean attributes used in source without value.
		$boolean_attrs_to_fix = $this->get_boolean_attrs_without_value( $this->source_html );

		$this->sanitized_html = wp_kses( $this->translated_html, $allowed_html_tags );

		$this->sanitized_html = $this->normalize_boolean_attributes_conditionally( $this->sanitized_html, $boolean_attrs_to_fix );

		remove_filter( 'safe_style_css', array( $this, 'autopoly_allow_flex_styles' ), 10 );
	}

	public function autopoly_allow_flex_styles( array $styles ): array {
		if(isset($this->allowed_styles) && !empty($this->allowed_styles)){
			$styles = array_merge($styles, $this->allowed_styles);
		}

		return $styles;
	}
	}
endif;
