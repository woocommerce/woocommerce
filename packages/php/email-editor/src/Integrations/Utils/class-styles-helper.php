<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare( strict_types = 1 );
namespace Automattic\WooCommerce\EmailEditor\Integrations\Utils;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preset_Variable_Resolver;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use WP_Style_Engine;

/**
 * This class should guarantee that our work with the DOMDocument is unified and safe.
 */
class Styles_Helper {
	/**
	 * Default empty styles block structure.
	 *
	 * @var array
	 */
	public static $empty_block_styles = array(
		'css'          => '',
		'declarations' => array(),
		'classnames'   => '',
	);
	/**
	 * Parse number value from a string.
	 *
	 * @param string|float|int $value String with value and unit or integer value.
	 * @return float
	 */
	public static function parse_value( $value ): float {
		// Handle numeric values.
		if ( is_numeric( $value ) ) {
			return (float) $value;
		}

		// Handle string values.
		if ( is_string( $value ) ) {
			if ( preg_match( '/^\s*(-?\d+(?:\.\d+)?)/', $value, $m ) ) {
				return (float) $m[1];
			}
		}

		return 0.0;
	}

	/**
	 * Parse styles string to array.
	 *
	 * @param string $styles Styles string.
	 * @return array
	 */
	public static function parse_styles_to_array( string $styles ): array {
		$styles = explode( ';', $styles );

		$parsed_styles = array();
		foreach ( $styles as $style ) {
			$style = explode( ':', $style, 2 );
			if ( count( $style ) === 2 ) {
				$parsed_styles[ trim( $style[0] ) ] = trim( $style[1] );
			}
		}
		return $parsed_styles;
	}

	/**
	 * Whether a value is a literal color rather than a palette slug.
	 *
	 * Only a value a slug could never be counts: a complete hex value, or functional notation of any
	 * name, since a slug contains neither `#` nor a bracket. A bare word is a slug, including one
	 * that names a CSS color -- classic themes register those, and the email cannot see their color.
	 *
	 * @param string $value Value of a color block attribute.
	 * @return bool
	 */
	public static function is_color_literal( string $value ): bool {
		$value = strtolower( trim( $value ) );

		// #rgb, #rgba, #rrggbb, #rrggbbaa. A bare `#` or a stray `#zz` is not a color.
		if ( 1 === preg_match( '/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value ) ) {
			return true;
		}

		// Any function name, so CSS color functions need no list here. The bracket has to close:
		// `rgb(` is not a color either.
		return 1 === preg_match( '/^[a-z][a-z0-9-]*\(.*\)$/', $value );
	}

	/**
	 * Whether email clients can render a color value.
	 *
	 * Hex, a color keyword, and rgb() or hsl() with plain arguments are safe. Any other CSS function,
	 * such as color-mix(), light-dark() or var(), is not: clients drop the whole declaration.
	 *
	 * @param mixed $color CSS color value. Untyped, because theme data arrives through filters.
	 * @return bool
	 */
	public static function is_email_safe_color( $color ): bool {
		if ( ! is_string( $color ) ) {
			return false;
		}

		$color = strtolower( trim( $color ) );

		if ( false !== strpos( $color, '(' ) ) {
			// Nothing nested: rgb(var(--red), 0, 0) is as unusable as var() alone.
			return 1 === preg_match( '/^(rgb|hsl)a?\([^()]+\)$/', $color );
		}

		// Hex, or a keyword such as `white`. Keywords are not checked against the CSS color names.
		return self::is_color_literal( $color ) || 1 === preg_match( '/^[a-z]+$/', $color );
	}

	/**
	 * Every color the palette defines, one entry per slug, highest priority origin first.
	 *
	 * `WP_Theme_JSON` layers origins so a later one wins, so they are read in reverse of that order.
	 * One entry per slug matters because a lookup reads the first and the stylesheet's cascade reads
	 * the last, which would give a block a different color by route. An entry needs a usable slug
	 * and color to be kept, and an incomplete one does not claim its slug.
	 *
	 * @param array $settings Theme settings array, as `WP_Theme_JSON::get_settings()` returns it.
	 * @return array Flat list of color definitions, one per slug, each with a usable slug and color.
	 */
	public static function palette_definitions( array $settings ): array {
		$palette = $settings['color']['palette'] ?? array();

		// The palette arrives through a filter, and a non-array origin is a TypeError in
		// array_merge() rather than a warning.
		$definitions = array();
		foreach ( array( 'custom', 'theme', 'blocks', 'default' ) as $origin ) {
			if ( isset( $palette[ $origin ] ) && is_array( $palette[ $origin ] ) ) {
				$definitions = array_merge( $definitions, $palette[ $origin ] );
			}
		}

		$by_slug = array();
		foreach ( $definitions as $definition ) {
			if ( ! is_array( $definition ) ) {
				continue;
			}

			$slug  = $definition['slug'] ?? null;
			$color = $definition['color'] ?? null;

			// An entry has to be usable to claim the slug, or it shuts out an origin that defines
			// the same slug properly.
			if ( ! is_string( $slug ) || '' === $slug || ! is_string( $color ) || '' === trim( $color ) ) {
				continue;
			}

			// First origin wins, so a slug already seen is a lower-priority duplicate.
			if ( ! array_key_exists( $slug, $by_slug ) ) {
				$by_slug[ $slug ] = $definition;
			}
		}

		return array_values( $by_slug );
	}

	/**
	 * Resolve a color slug against the palette.
	 *
	 * Searches every origin, highest priority first: a slug the user defined in the email's own
	 * global styles (`custom`) beats the theme's, which beats core's.
	 *
	 * A slug no origin defines returns an empty string, so callers omit the declaration and the
	 * block keeps the surrounding color. A literal color passes through.
	 *
	 * @param array  $settings   Theme settings array, as `WP_Theme_JSON::get_settings()` returns it.
	 * @param string $color_slug Color slug, or a literal color.
	 * @return string The color value, or an empty string for a slug the palette does not define.
	 */
	public static function resolve_color_from_palette( array $settings, string $color_slug ): string {
		foreach ( self::palette_definitions( $settings ) as $color_definition ) {
			if ( $color_definition['slug'] === $color_slug ) {
				return strtolower( (string) $color_definition['color'] );
			}
		}

		// Not lowercased the way a palette color is: a custom property name inside `var()` is
		// case-sensitive.
		return self::is_color_literal( $color_slug ) ? trim( $color_slug ) : '';
	}

	/**
	 * Get normalized block styles by translating color slugs to actual color values.
	 *
	 * This method handles the normalization of color-related attributes like backgroundColor,
	 * textColor, borderColor, and linkColor by translating them from slugs to actual color values
	 * using the rendering context.
	 *
	 * @param array             $block_attributes Block attributes containing color slugs.
	 * @param Rendering_Context $rendering_context Rendering context for color translation.
	 * @return array Normalized block styles with translated color values.
	 */
	public static function get_normalized_block_styles( array $block_attributes, Rendering_Context $rendering_context ): array {
		$normalized_colors = array_filter(
			array(
				'color'  => array_filter(
					array(
						'background' => isset( $block_attributes['backgroundColor'] ) && $block_attributes['backgroundColor']
							? $rendering_context->translate_slug_to_color( $block_attributes['backgroundColor'] )
							: null,
						'text'       => isset( $block_attributes['textColor'] ) && $block_attributes['textColor']
							? $rendering_context->translate_slug_to_color( $block_attributes['textColor'] )
							: null,
					)
				),
				'border' => array_filter(
					array(
						'color' => isset( $block_attributes['borderColor'] ) && $block_attributes['borderColor']
							? $rendering_context->translate_slug_to_color( $block_attributes['borderColor'] )
							: null,
					)
				),
			)
		);

		$block_style = $block_attributes['style'] ?? array();

		// Some third-party blocks store a string here (e.g. Calendly's "style":"inline"), which is not a style object.
		return array_replace_recursive(
			$normalized_colors,
			is_array( $block_style ) ? $block_style : array()
		);
	}

	/**
	 * Wrapper for wp_style_engine_get_styles which ensures all values are returned.
	 *
	 * @param array $block_styles Array of block styles.
	 * @param bool  $skip_convert_vars If true, --wp_preset--spacing--x type values will be left in the original var:preset:spacing:x format.
	 * @return array {
	 *     @type string   $css          A CSS ruleset or declarations block
	 *                                  formatted to be placed in an HTML `style` attribute or tag.
	 *     @type string[] $declarations An associative array of CSS definitions,
	 *                                  e.g. `array( "$property" => "$value", "$property" => "$value" )`.
	 *     @type string   $classnames   Classnames separated by a space.
	 * }
	 */
	public static function get_styles_from_block( array $block_styles, $skip_convert_vars = false ) {
		$unsupported_props = array(
			'margin' => array( 'spacing', 'margin' ),
		);
		$unsupported_props = apply_filters( 'woocommerce_email_editor_styles_unsupported_props', $unsupported_props );
		foreach ( $unsupported_props as $path ) {
			if ( ! is_array( $path ) || count( $path ) === 0 ) {
				continue;
			}

			$pointer  = & $block_styles;
			$last_key = array_pop( $path );

			foreach ( $path as $segment ) {
				if ( ! is_string( $segment ) && ! is_int( $segment ) ) {
					continue 2;
				}
				if ( ! array_key_exists( $segment, $pointer ) || ! is_array( $pointer[ $segment ] ) ) {
					continue 2;
				}
				$pointer = & $pointer[ $segment ];
			}

			if ( ( is_string( $last_key ) || is_int( $last_key ) ) && array_key_exists( $last_key, $pointer ) ) {
				unset( $pointer[ $last_key ] );
			}
		}
		return wp_parse_args(
			wp_style_engine_get_styles( $block_styles, array( 'convert_vars_to_classnames' => $skip_convert_vars ) ),
			self::$empty_block_styles
		);
	}

	/**
	 * Extend block styles with CSS declarations.
	 *
	 * @param array $block_styles WP_Style_Engine styles array (must contain 'declarations' and 'css' keys).
	 * @param array $css_declarations An associative array of CSS definitions,
	 *                                e.g. `array( "$property" => "$value", "$property" => "$value" )`.
	 * @return array {
	 *     @type string   $css          A CSS ruleset or declarations block
	 *                                  formatted to be placed in an HTML `style` attribute or tag.
	 *     @type string[] $declarations An associative array of CSS definitions,
	 *                                  e.g. `array( "$property" => "$value", "$property" => "$value" )`.
	 *     @type string   $classnames   Classnames separated by a space.
	 * }
	 */
	public static function extend_block_styles( array $block_styles, array $css_declarations ) {
		// Ensure block_styles has the required WP_Style_Engine structure.
		if ( ! isset( $block_styles['declarations'] ) || ! is_array( $block_styles['declarations'] ) ) {
			$block_styles = self::$empty_block_styles;
		}

		$block_styles['declarations'] = array_merge( $block_styles['declarations'], $css_declarations );
		$block_styles['css']          = WP_Style_Engine::compile_css( $block_styles['declarations'], '' );

		return $block_styles;
	}

	/**
	 * Adds the background size and position WordPress uses for a background image.
	 *
	 * The size defaults to cover, and an image set to contain without a position is centered.
	 *
	 * @internal Only for this package's own block renderers; not a public API, so it can change without a deprecation.
	 *
	 * @param array $block_styles WP_Style_Engine styles array with 'declarations'.
	 * @return array The styles with the defaults added, unchanged when there is no background image.
	 */
	public static function add_background_image_defaults( array $block_styles ): array {
		$declarations = $block_styles['declarations'] ?? array();
		if ( empty( $declarations['background-image'] ) ) {
			return $block_styles;
		}

		$size = $declarations['background-size'] ?? 'cover';
		return self::extend_block_styles(
			$block_styles,
			array_filter(
				array(
					'background-size'     => $size,
					'background-position' => 'contain' === $size && '' === ( $declarations['background-position'] ?? '' ) ? '50% 50%' : null,
				)
			)
		);
	}

	/**
	 * Get block styles.
	 *
	 * @param array             $block_attributes   Block attributes.
	 * @param Rendering_Context $rendering_context  Rendering context.
	 * @param array             $properties         List of style properties to include. Supported values:
	 *                                              'spacing', 'padding', 'margin',
	 *                                              'border', 'border-width', 'border-style', 'border-radius', 'border-color',
	 *                                              'background', 'background-color', 'color',
	 *                                              'typography', 'font-size', 'font-family', 'font-weight', 'text-align'.
	 * @return array {
	 *     @type string   $css          A CSS ruleset or declarations block
	 *                                  formatted to be placed in an HTML `style` attribute or tag.
	 *     @type string[] $declarations An associative array of CSS definitions,
	 *                                  e.g. `array( "$property" => "$value", "$property" => "$value" )`.
	 *     @type string   $classnames   Classnames separated by a space.
	 * }
	 */
	public static function get_block_styles( array $block_attributes, Rendering_Context $rendering_context, array $properties ) {
		$styles          = self::get_normalized_block_styles( $block_attributes, $rendering_context );
		$filtered_styles = array();
		$style_mappings  = array(
			'spacing'          => array( 'spacing' ),
			'padding'          => array( 'spacing', 'padding' ),
			'margin'           => array( 'spacing', 'margin' ),
			'border'           => array( 'border' ),
			'border-width'     => array( 'border', 'width' ),
			'border-style'     => array( 'border', 'style' ),
			'border-radius'    => array( 'border', 'radius' ),
			'border-color'     => array( 'border', 'color' ),
			'background'       => array( 'background' ),
			'background-color' => array( 'color', 'background' ),
			'color'            => array( 'color', 'text' ),
			'typography'       => array( 'typography' ),
			'font-size'        => array( 'typography', 'fontSize' ),
			'font-family'      => array( 'typography', 'fontFamily' ),
			'font-weight'      => array( 'typography', 'fontWeight' ),
		);

		foreach ( $properties as $property ) {
			if ( ! isset( $style_mappings[ $property ] ) ) {
				continue;
			}

			$style_pointer = $styles;
			foreach ( $style_mappings[ $property ] as $path_segment ) {
				if ( ! isset( $style_pointer[ $path_segment ] ) ) {
					continue 2;
				}

				$style_pointer = $style_pointer[ $path_segment ];
			}

			/**
			 * Pointer to filtered styles.
			 *
			 * @var array<string, mixed> $filtered_styles_pointer
			 */
			$filtered_styles_pointer = & $filtered_styles;

			foreach ( $style_mappings[ $property ] as $path_index => $path_segment ) {
				if ( count( $style_mappings[ $property ] ) - 1 === $path_index ) {
					$filtered_styles_pointer[ $path_segment ] = $style_pointer;
					break;
				}

				if ( ! isset( $filtered_styles_pointer[ $path_segment ] ) || ! is_array( $filtered_styles_pointer[ $path_segment ] ) ) {
					$filtered_styles_pointer[ $path_segment ] = array();
				}

				$filtered_styles_pointer = & $filtered_styles_pointer[ $path_segment ];
			}
		}

		$additional_css_declarations = array_filter(
			array_intersect_key(
				array(
					'text-align' => $block_attributes['textAlign'] ?? null,
				),
				array_flip( $properties )
			)
		);

		$styles = count( $filtered_styles ) > 0 ? self::get_styles_from_block( $filtered_styles ) : self::$empty_block_styles;

		return self::extend_block_styles( $styles, $additional_css_declarations );
	}

	/**
	 * Convert a CSS value to a static px value for email clients.
	 *
	 * This is mostly for use in font size, spacing, etc.
	 *
	 * @param string $input The CSS value to convert.
	 * @param bool   $use_fallback Whether to use the fallback value if the input is not a valid CSS value.
	 * @param ?int   $base_font_size The base font size to use for conversion.
	 * @return ?string The static pixel value (e.g., 30px).
	 */
	public static function convert_to_px( string $input, bool $use_fallback = true, ?int $base_font_size = 16 ): ?string {
		$fallback = $use_fallback ? $base_font_size . 'px' : null;

		if ( ! $input ) {
			return $fallback;
		}

		$input = trim( $input );

		// Validate input against potentially malicious values.
		if ( preg_match( '/[<>"\']/', $input ) ) {
			return $fallback;
		}

		if ( str_ends_with( $input, 'px' ) ) {
			// If already in px, return as is.
			return $input;
		}
		if ( str_ends_with( $input, 'rem' ) || str_ends_with( $input, 'em' ) ) {
			// Convert rem/em to px (assuming 16px base).
			$value = (float) str_replace( array( 'rem', 'em' ), '', $input );
			return round( $value * $base_font_size ) . 'px';
		}
		if ( str_ends_with( $input, '%' ) ) {
			// Convert percentage to px (assuming 16px base).
			$value = (float) str_replace( '%', '', $input );
			return round( ( $value / 100 ) * $base_font_size ) . 'px';
		}
		if ( is_numeric( $input ) ) {
			// If it's just a number, assume px.
			return $input . 'px';
		}

		return $fallback;
	}

	/**
	 * Converts a font size to a plain px length that email clients read, flattening clamp().
	 *
	 * @param string $font_size Font size, such as 32px, 2rem or clamp(…).
	 * @return string|null The px length, or null when the value isn't a single readable size.
	 */
	public static function get_static_font_size( string $font_size ): ?string {
		$px = self::convert_to_px( (string) self::clamp_to_static_px( $font_size ), false );
		return null !== $px && preg_match( '/^\d+(\.\d+)?px$/', $px ) ? $px : null;
	}

	/**
	 * Resolve a percentage length, such as padding, against the width of its containing block, as CSS does.
	 *
	 * @param string $value CSS length.
	 * @param float  $containing_width Width of the containing block in pixels.
	 * @return float|null The length in pixels, or null when the value isn't a percentage.
	 */
	public static function resolve_percentage_to_px( string $value, float $containing_width ): ?float {
		$value = trim( $value );
		if ( '%' !== substr( $value, -1 ) ) {
			return null;
		}
		$number = substr( $value, 0, -1 );
		return is_numeric( $number ) ? $containing_width * (float) $number / 100 : 0.0;
	}

	/**
	 * Get the width left inside a box's padding and border.
	 *
	 * When they use up the whole width (e.g. 50% padding on each side), the box's own width is returned instead,
	 * so the content still has a size to fit rather than shrinking to nothing.
	 *
	 * @param float $width Width of the box in pixels.
	 * @param float $box_width Its horizontal padding and border in pixels.
	 * @return float
	 */
	public static function get_width_inside_box( float $width, float $box_width ): float {
		$inner_width = $width - $box_width;
		return $inner_width < 1 ? $width : $inner_width;
	}

	/**
	 * Remove the CSS unit from a string.
	 *
	 * @param string $input The string to remove the unit from.
	 * @return string The string without the unit.
	 */
	public static function remove_css_unit( string $input ): string {
		$units = array( 'px', 'pt', 'pc', 'rem', 'em', 'vmin', 'vmax', '%', 'vh', 'vw', 'ex', 'ch', 'fr' );
		return str_ireplace( $units, '', $input );
	}

	/**
	 * Convert a CSS clamp() value to a static px value for email clients.
	 *
	 * @param string $clamp_str The clamp() CSS string (e.g., "clamp(30px, 5vw, 50px)").
	 * @param string $strategy "min"|"max"|"avg" — which strategy to use.
	 * @return ?string The static pixel value (e.g., 30px).
	 */
	public static function clamp_to_static_px( $clamp_str, $strategy = 'min' ): ?string {
		if ( stripos( $clamp_str, 'clamp(' ) === false ) {
			return $clamp_str;
		}

		$value_array = explode( ',', $clamp_str );

		if ( count( $value_array ) < 2 ) {
			return $clamp_str; // Invalid clamp format.
		}

		$first_element = $value_array[0];
		$min           = trim( str_ireplace( array( 'clamp(', 'min(', 'max(' ), '', $first_element ) );

		$last_element = $value_array[ count( $value_array ) - 1 ];
		$max          = trim( rtrim( $last_element, ')' ) );

		$min_px = self::convert_to_px( $min, false );
		$max_px = self::convert_to_px( $max, false );

		// Determine which value to use.
		if ( 'min' === $strategy && ! is_null( $min_px ) ) {
			return $min_px;
		}
		if ( 'max' === $strategy && ! is_null( $max_px ) ) {
			return $max_px;
		}
		if ( 'avg' === $strategy && ! is_null( $min_px ) && ! is_null( $max_px ) ) {
			$avg = ( self::parse_value( $min_px ) + self::parse_value( $max_px ) ) / 2;
			return $avg . 'px';
		}
		// Default.
		return $min_px ?? $max_px ?? $clamp_str;
	}

	/**
	 * Get the block's own left and right padding plus border width, in pixels.
	 *
	 * The block's email width includes these, so its content gets what's left. Percentages resolve against the block's email width, as CSS padding does.
	 *
	 * @internal Only for this package's own block renderers; not a public API, so it can change without a deprecation.
	 *
	 * @param array             $block_attrs Block attributes.
	 * @param float             $email_width Block's email width in pixels.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return float
	 */
	public static function get_horizontal_box_width( array $block_attrs, float $email_width, Rendering_Context $rendering_context ): float {
		$padding = $block_attrs['style']['spacing']['padding'] ?? array();
		$border  = $block_attrs['style']['border'] ?? array();
		$padding = is_array( $padding ) ? $padding : array();
		$border  = is_array( $border ) ? $border : array();

		$values = array( $padding['left'] ?? '0px', $padding['right'] ?? '0px' );
		foreach ( array( 'left', 'right' ) as $side ) {
			$side_border = is_array( $border[ $side ] ?? null ) ? $border[ $side ] : array();
			$values[]    = $side_border['width'] ?? $border['width'] ?? '0px';
		}

		$variables_map = null;
		$total         = 0.0;
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
				continue;
			}
			$value = (string) $value;
			if ( Preset_Variable_Resolver::is_preset_reference( $value ) ) {
				$variables_map = $variables_map ?? Preset_Variable_Resolver::get_variables_map( $rendering_context->get_theme_json() );
				$value         = Preset_Variable_Resolver::resolve( $value, $variables_map );
			}
			$percentage_px = self::resolve_percentage_to_px( $value, $email_width );
			if ( null !== $percentage_px ) {
				$total += $percentage_px;
				continue;
			}
			$px     = self::convert_to_px( $value, false );
			$total += self::parse_value( $px ?? $value );
		}

		return $total;
	}

	/**
	 * Lets the WordPress style engine keep rgb() and hsl() colors, which it drops by default.
	 *
	 * Without this a theme color written that way vanishes from the email. The opaque color
	 * postprocessor later turns these colors into hex that every email client reads.
	 *
	 * @return bool Whether this call added the filter, so the caller removes it. A nested render
	 *              leaves it to the outer one.
	 */
	public static function start_allowing_color_functions(): bool {
		if ( has_filter( 'safecss_filter_attr_allow_css', array( self::class, 'allow_color_functions' ) ) ) {
			return false;
		}
		add_filter( 'safecss_filter_attr_allow_css', array( self::class, 'allow_color_functions' ), 10, 2 );
		return true;
	}

	/**
	 * Removes the filter added by start_allowing_color_functions().
	 */
	public static function stop_allowing_color_functions(): void {
		remove_filter( 'safecss_filter_attr_allow_css', array( self::class, 'allow_color_functions' ), 10 );
	}

	/**
	 * Allows a CSS declaration whose only functions are rgb(), rgba(), hsl() or hsla() with plain numbers.
	 *
	 * @param mixed $allow_css Whether the declaration is allowed so far.
	 * @param mixed $css_test_string The declaration being checked.
	 * @return mixed
	 */
	public static function allow_color_functions( $allow_css, $css_test_string ) {
		if ( $allow_css || ! is_string( $css_test_string ) ) {
			return $allow_css;
		}
		$without_colors = preg_replace( '/\b(?:rgb|hsl)a?\([\d.%\s,\/]*+(?:deg)?+[\d.%\s,\/]*+\)/i', '', $css_test_string );
		// The same check safecss_filter_attr() runs once its own allowed functions are removed.
		return is_string( $without_colors ) && ! preg_match( '%[\\\\(&=}]|/\*%', $without_colors );
	}
}
