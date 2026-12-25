<?php
/**
 * This file is part of the WooCommerce Email Editor package.
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Css_Selector_Normalizer;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Preset_Variable_Resolver;
use Automattic\WooCommerce\EmailEditor\Integrations\Utils\Styles_Helper;
use WP_Block_Template;
use WP_Post;
use WP_Theme_JSON;
use WP_Theme_JSON_Resolver;

/**
 * E-mail editor works with own theme.json which defines settings for the editor and styles for the e-mail.
 * This class is responsible for accessing data defined by the theme.json.
 */
class Theme_Controller {
	/**
	 * Core theme loaded from the WordPress core.
	 *
	 * @var WP_Theme_JSON
	 */
	private WP_Theme_JSON $core_theme;

	/**
	 * Base theme loaded from a file in the package directory.
	 *
	 * @var WP_Theme_JSON
	 */
	private WP_Theme_JSON $base_theme;

	/**
	 * User theme contains user custom styles and settings
	 *
	 * @var User_Theme
	 */
	private User_Theme $user_theme;

	/**
	 * Site style sync controller
	 *
	 * @var Site_Style_Sync_Controller
	 */
	private Site_Style_Sync_Controller $site_style_sync_controller;

	/**
	 * Number of renders in progress. The theme is only cached while this is above zero.
	 *
	 * @var int
	 */
	private int $render_depth = 0;

	/**
	 * Theme built for the render in progress.
	 *
	 * @var WP_Theme_JSON|null
	 */
	private ?WP_Theme_JSON $render_theme = null;

	/**
	 * CSS variables map built for the render in progress.
	 *
	 * @var array|null
	 */
	private ?array $render_variables_map = null;

	/**
	 * Theme_Controller constructor.
	 */
	public function __construct() {
		$this->core_theme                 = WP_Theme_JSON_Resolver::get_core_data();
		$this->base_theme                 = new WP_Theme_JSON( (array) json_decode( (string) file_get_contents( __DIR__ . '/theme.json' ), true ), 'default' );
		$this->user_theme                 = new User_Theme();
		$this->site_style_sync_controller = new Site_Style_Sync_Controller();
	}

	/**
	 * Gets combined theme data from the core and base theme, merged with the user .
	 *
	 * @return WP_Theme_JSON
	 */
	public function get_theme(): WP_Theme_JSON {
		if ( 0 === $this->render_depth ) {
			return $this->build_theme();
		}
		if ( null === $this->render_theme ) {
			$this->render_theme = $this->build_theme();
		}
		// A clone, so a caller that merges into its copy can't change the theme the rest of the render uses.
		return clone $this->render_theme;
	}

	/**
	 * Builds the theme once per render until {@see self::end_render_cache()}, instead of on every call.
	 *
	 * Nothing is kept between renders: a process can render emails for several sites
	 * (switch_to_blog()), and theme filters can depend on the email being rendered.
	 *
	 * @internal Only for this package's renderers; not a public API.
	 */
	public function begin_render_cache(): void {
		++$this->render_depth;
		$this->clear_render_cache();
	}

	/**
	 * Ends the render started with {@see self::begin_render_cache()} and drops its theme.
	 *
	 * @internal Only for this package's renderers; not a public API.
	 */
	public function end_render_cache(): void {
		$this->render_depth = max( 0, $this->render_depth - 1 );
		$this->clear_render_cache();
	}

	/**
	 * Drops the theme and variables map cached for the render, so the next call builds them again.
	 *
	 * @internal Only for this package's renderers; not a public API.
	 */
	public function clear_render_cache(): void {
		$this->render_theme         = null;
		$this->render_variables_map = null;
	}

	/**
	 * Builds the base theme merged with the user theme.
	 *
	 * @return WP_Theme_JSON
	 */
	private function build_theme(): WP_Theme_JSON {
		$theme = $this->get_base_theme();
		$theme->merge( $this->user_theme->get_theme() );

		return $theme;
	}

	/**
	 * Gets combined theme data from the core and base theme and some handpicked settings from the site theme.
	 *
	 * @return WP_Theme_JSON
	 */
	public function get_base_theme(): WP_Theme_JSON {
		$theme = new WP_Theme_JSON();
		$theme->merge( $this->core_theme );
		$theme->merge( $this->base_theme );

		// Merge synced styles from current active theme.
		if ( $this->site_style_sync_controller->is_sync_enabled() ) {
			/** @var WP_Theme_JSON $site_theme */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
			$site_theme = $this->site_style_sync_controller->get_theme( $theme );
			$theme->merge( $site_theme );
		}

		return apply_filters( 'woocommerce_email_editor_theme_json', $theme );
	}

	/**
	 * Replace preset variables with their values.
	 *
	 * @param array $values Styles array.
	 * @param array $presets Presets array.
	 * @return array
	 */
	private function recursive_replace_presets( $values, $presets ) {
		foreach ( $values as $key => $value ) {
			if ( is_array( $value ) ) {
				$values[ $key ] = $this->recursive_replace_presets( $value, $presets );
			} elseif ( is_string( $value ) ) {
				$values[ $key ] = preg_replace( array_keys( $presets ), array_values( $presets ), $value );
			} else {
				$values[ $key ] = $value;
			}
		}
		return $values;
	}

	/**
	 * Replace preset variables with their values.
	 *
	 * @param array $styles Styles array.
	 * @return array
	 */
	private function recursive_extract_preset_variables( $styles ) {
		foreach ( $styles as $key => $style_value ) {
			if ( is_array( $style_value ) ) {
				$styles[ $key ] = $this->recursive_extract_preset_variables( $style_value );
			} elseif ( is_string( $style_value ) && Preset_Variable_Resolver::is_preset_reference( $style_value ) ) {
				$styles[ $key ] = Preset_Variable_Resolver::to_css_var( $style_value );
			} else {
				$styles[ $key ] = $style_value;
			}
		}
		return $styles;
	}

	/**
	 * Get styles for the e-mail.
	 *
	 * @return array{
	 *   spacing: array{
	 *     blockGap: string,
	 *     padding: array{bottom: string, left: string, right: string, top: string}
	 *   },
	 *   color: array{
	 *     background: string
	 *   },
	 *   typography: array{
	 *     fontFamily: string
	 *   }
	 * }
	 */
	public function get_styles(): array {
		$theme_styles = $this->get_theme()->get_data()['styles'];

		// Extract preset variables.
		$theme_styles = $this->recursive_extract_preset_variables( $theme_styles );

		// Replace preset values.
		$variables = $this->get_variables_values_map();
		$presets   = array();

		foreach ( $variables as $name => $value ) {
			$pattern             = '/var\(' . preg_quote( $name, '/' ) . '\)/i';
			$presets[ $pattern ] = $value;
		}

		/* @phpstan-ignore-next-line Return type defined above. */
		return $this->recursive_replace_presets( $theme_styles, $presets );
	}

	/**
	 * Get settings from the theme.
	 *
	 * @return array
	 */
	public function get_settings(): array {
		return $this->get_theme()->get_settings();
	}

	/**
	 * Get layout settings from the theme.
	 *
	 * @return array{contentSize: string, wideSize?: string, allowEditing?: bool, allowCustomContentAndWideSize?: bool}
	 */
	public function get_layout_settings(): array {
		return $this->get_theme()->get_settings()['layout'];
	}

	/**
	 * Get stylesheet from context.
	 *
	 * @param string $context Context.
	 * @param array  $options Options.
	 * @return string
	 */
	public function get_stylesheet_from_context( $context, $options = array() ): string {
		return function_exists( 'gutenberg_style_engine_get_stylesheet_from_context' ) ? gutenberg_style_engine_get_stylesheet_from_context( $context, $options ) : wp_style_engine_get_stylesheet_from_context( $context, $options );
	}

	/**
	 * Get stylesheet for rendering.
	 *
	 * @param WP_Post|null           $post Unused. Kept for backward compatibility.
	 * @param WP_Block_Template|null $template Unused. Kept for backward compatibility.
	 * @return string
	 */
	public function get_stylesheet_for_rendering( ?WP_Post $post = null, $template = null ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Unused parameters kept for backward compatibility.
		$email_theme_settings = $this->get_settings();

		$css_presets = '';
		// Font family classes.
		foreach ( $email_theme_settings['typography']['fontFamilies']['default'] as $font_family ) {
			$css_presets .= ".has-{$font_family['slug']}-font-family { font-family: {$font_family['fontFamily']}; } \n";
		}
		// Font size classes.
		foreach ( $email_theme_settings['typography']['fontSizes']['default'] as $font_size ) {
			$css_presets .= ".has-{$font_size['slug']}-font-size { font-size: {$font_size['size']}; } \n";
		}
		// Color palette classes.
		$color_definitions = Styles_Helper::palette_definitions( $email_theme_settings );
		foreach ( $color_definitions as $color ) {
			$css_presets .= ".has-{$color['slug']}-color { color: {$color['color']}; } \n";
			$css_presets .= ".has-{$color['slug']}-background-color { background-color: {$color['color']}; } \n";
			$css_presets .= ".has-{$color['slug']}-border-color { border-color: {$color['color']}; } \n";
		}

		// Block specific styles.
		$css_blocks = '';
		$theme      = $this->get_theme();
		foreach ( $theme->get_styles_block_nodes() as $block_metadata ) {
			$css_blocks .= $theme->get_styles_for_block( $block_metadata );
		}
		$css_blocks = Css_Selector_Normalizer::normalize( $css_blocks );

		// Element specific styles.
		$elements_styles = $theme->get_raw_data()['styles']['elements'] ?? array();

		$css_elements = '';
		foreach ( $elements_styles as $key => $elements_style ) {
			$selector = $key;

			if ( 'button' === $key ) {
				$selector      = '.wp-block-button';
				$css_elements .= wp_style_engine_get_styles( $elements_style, array( 'selector' => '.wp-block-button' ) )['css'] ?? '';
				// Add color to link element.
				$css_elements .= wp_style_engine_get_styles( array( 'color' => array( 'text' => $elements_style['color']['text'] ?? '' ) ), array( 'selector' => '.wp-block-button a' ) )['css'] ?? '';
				continue;
			}

			switch ( $key ) {
				case 'heading':
					$selector = 'h1, h2, h3, h4, h5, h6';
					break;
				case 'link':
					$selector = 'a:not(.button-link)';
					break;
				case 'caption':
					// Captions render as elements carrying core's caption class, never as a `<caption>` tag.
					$selector = '.wp-element-caption';
					break;
			}

			$css_elements .= wp_style_engine_get_styles( $elements_style, array( 'selector' => $selector ) )['css'] ?? '';
		}

		$result = $css_presets . $css_blocks . $css_elements;
		// Because font-size can by defined by the clamp() function that is not supported in the e-mail clients, we need to replace it to the value.
		// Regular expression to match clamp() function and capture its max value.
		$pattern = '/clamp\([^,]+,\s*[^,]+,\s*([^)]+)\)/';
		// Replace clamp() with its maximum value.
		$result = (string) preg_replace( $pattern, '$1', $result );
		return $result;
	}

	/**
	 * Translate font family slug to font family name.
	 *
	 * @param string $font_size Font size slug.
	 * @return string
	 */
	public function translate_slug_to_font_size( string $font_size ): string {
		$settings = $this->get_settings();
		foreach ( $settings['typography']['fontSizes']['default'] as $font_size_definition ) {
			if ( $font_size_definition['slug'] === $font_size ) {
				return $font_size_definition['size'];
			}
		}
		return $font_size;
	}

	/**
	 * Translate a color slug to the color the palette gives it.
	 *
	 * A slug can be missing from the palette because the post was written under a different theme,
	 * or came from a palette the email does not carry. {@see Styles_Helper::resolve_color_from_palette()}.
	 *
	 * @param string $color_slug Color slug, or a literal color.
	 * @return string The color value, or an empty string for a slug the palette does not define.
	 */
	public function translate_slug_to_color( string $color_slug ): string {
		return Styles_Helper::resolve_color_from_palette( $this->get_settings(), $color_slug );
	}

	/**
	 * Returns the map of CSS variables and their values from the theme.
	 *
	 * @return array
	 */
	public function get_variables_values_map(): array {
		if ( 0 === $this->render_depth ) {
			return Preset_Variable_Resolver::get_variables_map( $this->get_theme() );
		}
		if ( null === $this->render_variables_map ) {
			$this->render_variables_map = Preset_Variable_Resolver::get_variables_map( $this->get_theme() );
		}
		return $this->render_variables_map;
	}
}
