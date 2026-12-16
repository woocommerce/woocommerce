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
 * Turns rgb(), rgba(), hsl(), hsla() and see-through hex colors into plain 6-digit hex.
 *
 * Outlook on Windows drops a color it can't read, so a button with a see-through background shows
 * light text on a white page. A see-through color is blended onto the email background, not onto a
 * parent block's background, which the postprocessor can't see.
 */
class Opaque_Color_Postprocessor implements Postprocessor {
	/**
	 * Declarations whose colors are converted. Shadows and gradients keep their transparency, since
	 * Outlook ignores them anyway and other clients would lose the fade.
	 */
	private const COLOR_PROPERTIES = 'color|background-color|border(?:-(?:top|right|bottom|left))?(?:-color)?|outline(?:-color)?';

	/**
	 * Theme controller.
	 *
	 * @var Theme_Controller
	 */
	private Theme_Controller $theme_controller;

	/**
	 * Constructor.
	 *
	 * @param Theme_Controller $theme_controller Theme controller.
	 */
	public function __construct( Theme_Controller $theme_controller ) {
		$this->theme_controller = $theme_controller;
	}

	/**
	 * Postprocess the HTML.
	 *
	 * @param string $html HTML to postprocess.
	 * @return string
	 */
	public function postprocess( string $html ): string {
		$background = null;
		$processor  = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag() ) {
			$style = $processor->get_attribute( 'style' );
			if ( ! is_string( $style ) || ! preg_match( '/rgba?\(|hsla?\(|#[0-9a-f]{4}\b|#[0-9a-f]{8}\b/i', $style ) ) {
				continue;
			}
			$background = $background ?? $this->get_email_background();

			// A value runs to the next `;` outside brackets, so url(data:…;base64,…) stays whole.
			$processed = preg_replace_callback(
				'/(^|;)(\s*(?:' . self::COLOR_PROPERTIES . ')\s*:)((?:[^;()]|\([^()]*\))*)/i',
				function ( array $matches ) use ( $background ): string {
					return $matches[1] . $matches[2] . $this->convert_colors( $matches[3], $background );
				},
				$style
			);

			if ( null !== $processed && $processed !== $style ) {
				$processor->set_attribute( 'style', $processed );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Replaces every convertible color in a declaration value.
	 *
	 * @param string  $value Declaration value.
	 * @param float[] $background Email background as [ red, green, blue ].
	 */
	private function convert_colors( string $value, array $background ): string {
		return (string) preg_replace_callback(
			'/(?:rgba?|hsla?)\([^()]*\)|#(?:[0-9a-f]{8}|[0-9a-f]{4})\b/i',
			function ( array $matches ) use ( $background ): string {
				$rgba = self::parse_color( $matches[0] );
				return null === $rgba ? $matches[0] : self::to_hex( $rgba, $background );
			},
			$value
		);
	}

	/**
	 * Returns the email background as [ red, green, blue ], white when it can't be read.
	 *
	 * @return float[]
	 */
	private function get_email_background(): array {
		$styles = $this->theme_controller->get_styles();
		$rgba   = self::parse_color( (string) ( $styles['color']['background'] ?? '' ) ) ?? array( 255.0, 255.0, 255.0, 1.0 );
		return self::blend( $rgba, array( 255.0, 255.0, 255.0 ) );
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
				8 === strlen( $hex ) ? hexdec( substr( $hex, 6, 2 ) ) / 255 : 1.0,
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
