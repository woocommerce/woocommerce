<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Postprocessors;

use Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller;

/**
 * Turns colors Outlook on Windows can't read into plain hex.
 *
 * Outlook drops rgb(), hsl() and hex with alpha, so a button with a see-through background showed
 * light text on a white page. A see-through color is blended onto the background behind it: the
 * nearest parent background, or the email background. A fully transparent background becomes
 * `transparent`. The result looks the same in every client, so no fallback copy is needed, which
 * WooCommerce's second CSS inlining pass would merge away.
 */
class Opaque_Color_Postprocessor implements Postprocessor {
	/**
	 * Declarations whose colors are converted. Shadows and gradients keep their transparency, since
	 * Outlook ignores them anyway and other clients would lose the fade.
	 */
	private const COLOR_PROPERTIES = 'color|background-color|border(?:-(?:top|right|bottom|left))?(?:-color)?|outline(?:-color)?';

	/**
	 * Start of a conditional comment for Outlook, such as `[if mso | IE]>`.
	 */
	private const OUTLOOK_CONDITION = '\\[if [^\\]]*mso[^\\]]*\\]>';

	/**
	 * Colors Outlook can't read.
	 */
	private const COLOR_PATTERN = '/(?:rgba?|hsla?)\([^()]*\)|#(?:[0-9a-f]{8}|[0-9a-f]{4})\b/i';

	/**
	 * Theme controller.
	 *
	 * @var Theme_Controller|null
	 */
	private ?Theme_Controller $theme_controller;

	/**
	 * Constructor.
	 *
	 * @param Theme_Controller|null $theme_controller Theme controller. When not given, one is made for each email that needs it.
	 */
	public function __construct( ?Theme_Controller $theme_controller = null ) {
		$this->theme_controller = $theme_controller;
	}

	/**
	 * The page behind the email.
	 */
	private const WHITE = array( 255.0, 255.0, 255.0 );

	/**
	 * Elements that never have a closing tag.
	 */
	private const VOID_ELEMENTS = array( 'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'SOURCE', 'TRACK', 'WBR' );

	/**
	 * Postprocess the HTML.
	 *
	 * @param string $html HTML to postprocess.
	 * @return string
	 */
	public function postprocess( string $html ): string {
		if ( ! preg_match( self::COLOR_PATTERN, $html ) ) {
			return $html;
		}
		$email_background = $this->get_email_background();
		// Open elements with the background behind their content, so a color blends onto what is behind it.
		$open = array( array( '', $email_background ) );
		// Background behind each comment only Outlook reads, in document order.
		$comment_backgrounds = array();
		$processor           = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_token() ) {
			$parent_background = $open[ count( $open ) - 1 ][1];
			if ( '#comment' === $processor->get_token_type() ) {
				if ( preg_match( '/^' . self::OUTLOOK_CONDITION . '/i', (string) $processor->get_modifiable_text() ) ) {
					$comment_backgrounds[] = $parent_background;
				}
				continue;
			}
			if ( '#tag' !== $processor->get_token_type() ) {
				continue;
			}

			$tag = (string) $processor->get_tag();
			if ( $processor->is_tag_closer() ) {
				// Close up to the matching element; a stray closer is ignored.
				for ( $i = count( $open ) - 1; $i > 0; $i-- ) {
					if ( $open[ $i ][0] === $tag ) {
						array_splice( $open, $i );
						break;
					}
				}
				continue;
			}

			$background = $parent_background;
			$style      = $processor->get_attribute( 'style' );
			// A body with its own background paints the email background onto the white page.
			if ( 'BODY' === $tag && is_string( $style ) && null !== $this->get_own_background( $this->process_style( $style, self::WHITE, true ) ) ) {
				$parent_background = self::WHITE;
			}
			if ( is_string( $style ) ) {
				list( $processed, $background ) = $this->convert_style( $style, $parent_background );
				if ( $processed !== $style ) {
					$processor->set_attribute( 'style', $processed );
				}
			}

			if ( ! in_array( $tag, self::VOID_ELEMENTS, true ) && ! $processor->has_self_closing_flag() ) {
				$open[] = array( $tag, $background );
			}
		}
		$html = $processor->get_updated_html();

		// The tag processor can't change a comment, so markup only Outlook reads is converted here,
		// onto the background around each comment. The comment ends at the first `-->`, matched without
		// backtracking. A regex that still fails returns null, and the HTML is kept rather than emptied.
		return preg_replace_callback(
			'/<!--' . self::OUTLOOK_CONDITION . '(?:[^-]++|-(?!->))*+-->/i',
			function ( array $comment ) use ( &$comment_backgrounds, $email_background ): string {
				$parent_background = array_shift( $comment_backgrounds ) ?? $email_background;
				return preg_replace_callback(
					'/(\sstyle=")([^"]*+)/i',
					function ( array $attribute ) use ( $parent_background ): string {
						return $attribute[1] . $this->convert_style( $attribute[2], $parent_background )[0];
					},
					$comment[0]
				) ?? $comment[0];
			},
			$html
		) ?? $html;
	}

	/**
	 * Converts the colors in a style: the background onto the parent background, the rest onto the
	 * element's own background.
	 *
	 * @param string  $style Style attribute value.
	 * @param float[] $parent_background Background behind the element, as [ red, green, blue ].
	 * @return array{0: string, 1: float[]} The converted style, and the background behind the element's content.
	 */
	private function convert_style( string $style, array $parent_background ): array {
		$style      = $this->process_style( $style, $parent_background, true );
		$background = $this->get_own_background( $style ) ?? $parent_background;
		return array( $this->process_style( $style, $background, false ), $background );
	}

	/**
	 * Converts the colors of either the background-color declarations or all other color declarations.
	 *
	 * @param string  $style Style attribute value.
	 * @param float[] $background Background behind the colors, as [ red, green, blue ].
	 * @param bool    $background_color Whether to convert background-color, or every other color property.
	 */
	private function process_style( string $style, array $background, bool $background_color ): string {
		if ( ! preg_match( self::COLOR_PATTERN, $style ) ) {
			return $style;
		}
		// A value runs to the next `;` outside brackets, so url(data:…;base64,…) stays whole.
		return preg_replace_callback(
			'/(^|;)(\s*(' . self::COLOR_PROPERTIES . ')\s*:)((?:[^;()]++|\([^()]*+\))*+)/i',
			function ( array $matches ) use ( $background, $background_color ): string {
				if ( ( 'background-color' === strtolower( $matches[3] ) ) !== $background_color ) {
					return $matches[0];
				}
				return $matches[1] . $matches[2] . ( preg_replace_callback(
					self::COLOR_PATTERN,
					function ( array $color ) use ( $background, $background_color ): string {
						$rgba = self::parse_color( $color[0] );
						if ( null === $rgba ) {
							return $color[0];
						}
						// Only a background is safe as `transparent`: Outlook draws a transparent border dark.
						return $background_color && 0.0 === $rgba[3] ? 'transparent' : self::to_hex( $rgba, $background );
					},
					$matches[4]
				) ?? $matches[4] );
			},
			$style
		) ?? $style;
	}

	/**
	 * Returns the background an element's style sets, or null when it sets none that is opaque.
	 *
	 * @param string $style Style attribute value, with its background already converted.
	 * @return float[]|null
	 */
	private function get_own_background( string $style ): ?array {
		if ( ! preg_match_all( '/(?:^|;)\s*background-color\s*:\s*([^;]+)/i', $style, $matches ) ) {
			return null;
		}
		$rgba = self::parse_color( (string) preg_replace( '/\s*!important\s*$/i', '', (string) end( $matches[1] ) ) );
		return null !== $rgba && 1.0 === $rgba[3] ? array( $rgba[0], $rgba[1], $rgba[2] ) : null;
	}

	/**
	 * Returns the email background as [ red, green, blue ], white when it can't be read.
	 *
	 * @return float[]
	 */
	private function get_email_background(): array {
		// A controller made here is not kept: it starts after `init`, so it never hears a theme or site switch.
		$styles = ( $this->theme_controller ?? new Theme_Controller() )->get_styles();
		$rgba   = self::parse_color( (string) ( $styles['color']['background'] ?? '' ) ) ?? array( 255.0, 255.0, 255.0, 1.0 );
		return self::blend( $rgba, self::WHITE );
	}

	/**
	 * Blends a color onto the background and returns it as #rrggbb.
	 *
	 * @param array{0: float, 1: float, 2: float, 3: float} $rgba Color.
	 * @param float[]                                       $background Background as [ red, green, blue ].
	 */
	private static function to_hex( array $rgba, array $background ): string {
		return vsprintf( '#%02x%02x%02x', array_map( 'round', self::blend( $rgba, $background ) ) );
	}

	/**
	 * Blends a color onto the background.
	 *
	 * @param array{0: float, 1: float, 2: float, 3: float} $rgba Color.
	 * @param float[]                                       $background Background as [ red, green, blue ].
	 * @return float[] Blended color as [ red, green, blue ].
	 */
	private static function blend( array $rgba, array $background ): array {
		$blended = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$blended[] = $rgba[ $i ] * $rgba[3] + $background[ $i ] * ( 1 - $rgba[3] );
		}
		return $blended;
	}

	/**
	 * Reads a hex, rgb()/rgba() or hsl()/hsla() color as [ red, green, blue, alpha ], or null for anything else.
	 *
	 * Both the comma syntax and the space syntax with a `/ alpha` part are read.
	 *
	 * @param string $color Color.
	 * @return array{0: float, 1: float, 2: float, 3: float}|null
	 */
	private static function parse_color( string $color ): ?array {
		$color = strtolower( trim( $color ) );

		if ( preg_match( '/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $color, $matches ) ) {
			$hex = strlen( $matches[1] ) <= 4 ? (string) preg_replace( '/(.)/', '$1$1', $matches[1] ) : $matches[1];
			return array(
				(float) hexdec( substr( $hex, 0, 2 ) ),
				(float) hexdec( substr( $hex, 2, 2 ) ),
				(float) hexdec( substr( $hex, 4, 2 ) ),
				8 === strlen( $hex ) ? (float) hexdec( substr( $hex, 6, 2 ) ) / 255 : 1.0,
			);
		}

		if ( ! preg_match( '/^(rgb|hsl)a?\(([^()]*)\)$/', $color, $matches ) ) {
			return null;
		}
		$parts = preg_split( '/\s*[,\/]\s*|\s+/', trim( $matches[2] ) );
		if ( ! is_array( $parts ) || count( $parts ) < 3 || count( $parts ) > 4 ) {
			return null;
		}
		foreach ( $parts as $part ) {
			if ( ! preg_match( '/^(\d*\.?\d+)(%|deg)?$/', $part ) ) {
				return null;
			}
		}
		$alpha = isset( $parts[3] ) ? self::read_number( $parts[3], 1 ) : 1.0;

		if ( 'rgb' === $matches[1] ) {
			return array( self::read_number( $parts[0], 255 ), self::read_number( $parts[1], 255 ), self::read_number( $parts[2], 255 ), $alpha );
		}

		// HSL to RGB, as in the CSS Color specification.
		$hue        = fmod( (float) $parts[0], 360 );
		$saturation = self::read_number( $parts[1], 1, true );
		$lightness  = self::read_number( $parts[2], 1, true );
		$rgb        = array();
		foreach ( array( 0, 8, 4 ) as $n ) {
			$k     = fmod( $n + $hue / 30, 12 );
			$rgb[] = 255 * ( $lightness - $saturation * min( $lightness, 1 - $lightness ) * max( -1, min( $k - 3, 9 - $k, 1 ) ) );
		}
		return array( $rgb[0], $rgb[1], $rgb[2], $alpha );
	}

	/**
	 * Reads a number or percentage, clamped to 0..max.
	 *
	 * @param string $value Number, or a percentage of max.
	 * @param float  $max Largest value.
	 * @param bool   $percent_only Whether a plain number is a percentage too, as for hsl() saturation and lightness.
	 */
	private static function read_number( string $value, float $max, bool $percent_only = false ): float {
		$number = (float) $value;
		if ( $percent_only || '%' === substr( $value, -1 ) ) {
			$number = $number / 100 * $max;
		}
		return max( 0.0, min( $max, $number ) );
	}
}
