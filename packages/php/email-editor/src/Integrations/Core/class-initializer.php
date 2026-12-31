<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare( strict_types = 1 );
namespace Automattic\WooCommerce\EmailEditor\Integrations\Core;

use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Layout\Flex_Layout_Renderer;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Abstract_Block_Renderer;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Audio;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Button;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Buttons;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Column;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Columns;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Cover;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Embed;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Fallback;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Gallery;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Group;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Image;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\List_Block;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\List_Item;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Media_Text;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Post_Content;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Post_Template;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Pullquote;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Quote;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Separator;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Video;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Social_Link;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Social_Links;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Table;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Text;

/**
 * Initializes the core blocks renderers.
 */
class Initializer {
	/**
	 * List of supported WordPress core blocks in the email editor.
	 */
	const ALLOWED_BLOCK_TYPES = array(
		'core/button',
		'core/buttons',
		'core/column',
		'core/columns',
		'core/embed',
		'core/group',
		'core/heading',
		'core/image',
		'core/list',
		'core/list-item',
		'core/paragraph',
		'core/preformatted',
		'core/quote',
		'core/separator',
		'core/spacer',
		'core/social-link',
		'core/social-links',
		'core/site-logo',
		'core/site-title',
		'core/table',
	);

	/**
	 * List of blocks that only need rendering capabilities (not available in email editor).
	 *
	 * To add a new render-only block:
	 * 1. Add the block name to this array
	 * 2. Optionally create a specific renderer in the Renderer/Blocks directory
	 * 3. Add the renderer case in the get_block_renderer method
	 */
	const RENDER_ONLY_BLOCK_TYPES = array(
		'core/gallery',
		'core/media-text',
		'core/audio',
		'core/cover',
		'core/video',
		'core/post-title',
		'core/post-template',
		'core/pullquote',
	);

	/**
	 * Cache renderers by block name.
	 *
	 * @var array<string, Abstract_Block_Renderer>
	 */
	private array $renderers = array();

	/**
	 * Whether hooks have already been registered.
	 *
	 * @var bool
	 */
	private bool $initialized = false;

	/**
	 * Initializes the core blocks renderers.
	 */
	public function initialize(): void {
		if ( $this->initialized ) {
			return;
		}
		$this->initialized = true;

		// Block settings go first, so that other callbacks of the filter can change them.
		add_filter( 'woocommerce_email_editor_theme_json', array( $this, 'add_block_settings' ), 0, 1 );
		add_filter( 'woocommerce_email_editor_theme_json', array( $this, 'adjust_theme_json' ), 10, 1 );
		add_filter( 'safe_style_css', array( $this, 'allow_styles' ) );
		add_action( 'woocommerce_email_editor_render_start', array( $this, 'reset_renderers' ) );
		add_action( 'woocommerce_email_editor_render_start', array( $this, 'disable_web_image_attributes' ) );
		add_action( 'woocommerce_email_editor_render_end', array( $this, 'restore_web_image_attributes' ) );
	}

	/**
	 * Clear cached renderer instances so stateful renderers reset between emails.
	 */
	public function reset_renderers(): void {
		$this->renderers = array();
	}

	/**
	 * Stop WordPress from adding loading, decoding, srcset and sizes to images in the email.
	 *
	 * Apple Mail never loads images marked loading="lazy".
	 */
	public function disable_web_image_attributes(): void {
		add_filter( 'wp_get_loading_optimization_attributes', array( $this, 'get_no_image_attributes' ), PHP_INT_MAX );
		add_filter( 'wp_calculate_image_srcset_meta', array( $this, 'get_no_image_attributes' ), PHP_INT_MAX );
	}

	/**
	 * Filter callback that gives WordPress no image attributes or srcset data to work with.
	 *
	 * @return array Empty array.
	 */
	public function get_no_image_attributes(): array {
		return array();
	}

	/**
	 * Let WordPress add its image attributes again once the email has rendered.
	 */
	public function restore_web_image_attributes(): void {
		remove_filter( 'wp_get_loading_optimization_attributes', array( $this, 'get_no_image_attributes' ), PHP_INT_MAX );
		remove_filter( 'wp_calculate_image_srcset_meta', array( $this, 'get_no_image_attributes' ), PHP_INT_MAX );
	}

	/**
	 * Adds the settings for core blocks to the editor's theme.
	 *
	 * @param \WP_Theme_JSON $editor_theme_json Editor theme JSON.
	 */
	public function add_block_settings( \WP_Theme_JSON $editor_theme_json ): \WP_Theme_JSON {
		$editor_theme_json->merge( $this->get_theme_json_part( 'settings' ) );
		return $editor_theme_json;
	}

	/**
	 * Adds the styles for core blocks to the editor's theme.
	 *
	 * @param \WP_Theme_JSON $editor_theme_json Editor theme JSON.
	 */
	public function adjust_theme_json( \WP_Theme_JSON $editor_theme_json ): \WP_Theme_JSON {
		$editor_theme_json->merge( $this->get_theme_json_part( 'styles' ) );
		return $editor_theme_json;
	}

	/**
	 * Gets one top-level part of this integration's theme.json, such as its settings or styles.
	 *
	 * @param string $part The top-level key of theme.json.
	 */
	private function get_theme_json_part( string $part ): \WP_Theme_JSON {
		$theme_json = json_decode( (string) file_get_contents( __DIR__ . '/theme.json' ), true );
		/**
		 * Loaded theme json.
		 *
		 * @var array $theme_json
		 */
		return new \WP_Theme_JSON(
			array(
				'version' => $theme_json['version'],
				$part     => $theme_json[ $part ],
			),
			'default'
		);
	}

	/**
	 * Allow styles for the email editor.
	 *
	 * @param array|null $allowed_styles Allowed styles.
	 */
	public function allow_styles( ?array $allowed_styles ): array {
		// The styles can be null in some cases.
		if ( ! is_array( $allowed_styles ) ) {
			$allowed_styles = array();
		}
		$allowed_styles[] = 'display';
		$allowed_styles[] = 'mso-padding-alt';
		$allowed_styles[] = 'mso-font-width';
		$allowed_styles[] = 'mso-text-raise';
		$allowed_styles[] = 'word-break';
		return $allowed_styles;
	}

	/**
	 * Configure block settings for email editor support and rendering.
	 *
	 * This method handles three types of blocks:
	 * 1. Editor-available blocks: Set supports.email = true and render_email_callback
	 * 2. Render-only blocks: Only set render_email_callback (not available in editor)
	 * 3. Special blocks: Custom handling (e.g., core/post-content stateless renderer)
	 *
	 * @param array $settings Block settings.
	 * @return array Modified block settings.
	 */
	public function update_block_settings( array $settings ): array {
		if ( ! isset( $settings['name'] ) ) {
			return $settings;
		}

		// Enable blocks in email editor and set rendering callback.
		if ( in_array( $settings['name'], self::ALLOWED_BLOCK_TYPES, true ) ) {
			$settings['supports']['email']     = true;
			$settings['render_email_callback'] = array( $this, 'render_block' );
		}

		// Set rendering callback for render-only blocks (without enabling in editor).
		if ( in_array( $settings['name'], self::RENDER_ONLY_BLOCK_TYPES, true ) ) {
			$settings['render_email_callback'] = array( $this, 'render_block' );
		}

		return $settings;
	}

	/**
	 * Returns the block content rendered by the block renderer.
	 *
	 * @param string            $block_content Block content.
	 * @param array             $parsed_block Parsed block settings.
	 * @param Rendering_Context $rendering_context Rendering context.
	 * @return string
	 */
	public function render_block( string $block_content, array $parsed_block, Rendering_Context $rendering_context ): string {
		if ( isset( $parsed_block['blockName'] ) ) {
			$block_renderer = $this->get_block_renderer( $parsed_block['blockName'] );
			return $block_renderer->render( $block_content, $parsed_block, $rendering_context );
		}

		return $block_content;
	}

	/**
	 * Return an instance of Abstract_Block_Renderer by the block name.
	 *
	 * @param string $block_name Block name.
	 * @return Abstract_Block_Renderer
	 */
	private function get_block_renderer( string $block_name ): Abstract_Block_Renderer {
		if ( isset( $this->renderers[ $block_name ] ) ) {
			return $this->renderers[ $block_name ];
		}

		switch ( $block_name ) {
			case 'core/heading':
			case 'core/paragraph':
			case 'core/preformatted':
			case 'core/site-title':
			case 'core/post-title':
				$renderer = new Text();
				break;
			case 'core/column':
				$renderer = new Column();
				break;
			case 'core/columns':
				$renderer = new Columns();
				break;
			case 'core/list':
				$renderer = new List_Block();
				break;
			case 'core/list-item':
				$renderer = new List_Item();
				break;
			case 'core/image':
				$renderer = new Image();
				break;
			case 'core/button':
				$renderer = new Button();
				break;
			case 'core/buttons':
				$renderer = new Buttons( new Flex_Layout_Renderer() );
				break;
			case 'core/group':
				$renderer = new Group();
				break;
			case 'core/pullquote':
				$renderer = new Pullquote();
				break;
			case 'core/quote':
				$renderer = new Quote();
				break;
			case 'core/separator':
				$renderer = new Separator();
				break;
			case 'core/social-link':
				$renderer = new Social_Link();
				break;
			case 'core/social-links':
				$renderer = new Social_Links();
				break;
			case 'core/table':
				$renderer = new Table();
				break;
			case 'core/gallery':
				$renderer = new Gallery();
				break;
			case 'core/post-template':
				$renderer = new Post_Template();
				break;
			case 'core/media-text':
				$renderer = new Media_Text();
				break;
			case 'core/audio':
				$renderer = new Audio();
				break;
			case 'core/embed':
				$renderer = new Embed();
				break;
			case 'core/cover':
				$renderer = new Cover();
				break;
			case 'core/video':
				$renderer = new Video();
				break;
			default:
				$renderer = new Fallback();
				break;
		}

		$this->renderers[ $block_name ] = $renderer;
		return $renderer;
	}
}
