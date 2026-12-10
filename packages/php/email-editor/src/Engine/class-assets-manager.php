<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types=1);
namespace Automattic\WooCommerce\EmailEditor\Engine;

use Automattic\WooCommerce\EmailEditor\Engine\Logger\Email_Editor_Logger;

/**
 * Class responsible for managing email editor assets.
 */
class Assets_Manager {
	/**
	 * Post editor settings that the email editor plugin replaces with the email editor ones.
	 */
	private const EDITOR_PLUGIN_SETTINGS = array(
		'__experimentalFeatures',
		'__unstableResolvedAssets',
		'__unstableIsBlockBasedTheme',
		'styles',
		'codeEditingEnabled',
		'supportsLayout',
		'alignWide',
		'enableCustomUnits',
	);

	/**
	 * Settings controller instance.
	 *
	 * @var Settings_Controller
	 */
	private Settings_Controller $settings_controller;

	/**
	 * Theme controller instance.
	 *
	 * @var Theme_Controller
	 */
	private Theme_Controller $theme_controller;

	/**
	 * User theme instance.
	 *
	 * @var User_Theme
	 */
	private User_Theme $user_theme;

	/**
	 * Email editor assets path.
	 *
	 * @var string
	 */
	private string $assets_path = '';

	/**
	 * Email editor assets URL.
	 *
	 * @var string
	 */
	private string $assets_url = '';

	/**
	 * Logger instance.
	 *
	 * @var Email_Editor_Logger
	 */
	private Email_Editor_Logger $logger;

	/**
	 * Whether the email editor HTML has been rendered.
	 *
	 * @var bool
	 */
	private bool $editor_html_rendered = false;

	/**
	 * Assets Manager constructor with all dependencies.
	 *
	 * @param Settings_Controller $settings_controller Settings controller instance.
	 * @param Theme_Controller    $theme_controller Theme controller instance.
	 * @param User_Theme          $user_theme User theme instance.
	 * @param Email_Editor_Logger $logger Email editor logger instance.
	 */
	public function __construct(
		Settings_Controller $settings_controller,
		Theme_Controller $theme_controller,
		User_Theme $user_theme,
		Email_Editor_Logger $logger
	) {
		$this->settings_controller = $settings_controller;
		$this->theme_controller    = $theme_controller;
		$this->user_theme          = $user_theme;
		$this->logger              = $logger;
	}

	/**
	 * Sets the path for the email editor assets.
	 *
	 * @param string $assets_path The path to the email editor assets directory.
	 * @return void
	 */
	public function set_assets_path( string $assets_path ): void {
		$this->assets_path = $assets_path;
	}

	/**
	 *  Sets the URL for the email editor assets.
	 *
	 * @param string $assets_url The URL to the email editor assets directory.
	 * @return void
	 */
	public function set_assets_url( string $assets_url ): void {
		$this->assets_url = $assets_url;
	}

	/**
	 * Initialize the assets manager.
	 */
	public function initialize(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_styles' ) );
	}

	/**
	 * Enqueue admin styles that are needed by the email editor.
	 */
	public function enqueue_admin_styles(): void {
		// Calling action that loads registered blockTypes. The standard post editor has already called it.
		if ( ! did_action( 'enqueue_block_editor_assets' ) ) {
			do_action( 'enqueue_block_editor_assets' );
		}

		// Load CSS from Post Editor.
		wp_enqueue_style( 'wp-edit-post' );
		// Print the personalization tag chip styles right after core's editor styles by attaching them to the wp-edit-post handle.
		wp_add_inline_style( 'wp-edit-post', (string) file_get_contents( __DIR__ . '/rich-text-comment.css' ) );
		// Load CSS for the format library - used for example in popover.
		wp_enqueue_style( 'wp-format-library' );
		// Enqueue CSS containing --wp--preset variables.
		wp_enqueue_global_styles_css_custom_properties();

		// Enqueue media library scripts.
		wp_enqueue_media();
	}

	/**
	 * Render the email editor's required HTML and admin header.
	 *
	 * Renders at most once per instance; repeated calls are no-ops.
	 *
	 * @param string $element_id Optional. The ID of the main container element. Default is 'woocommerce-email-editor'.
	 */
	public function render_email_editor_html( string $element_id = 'woocommerce-email-editor' ): void {
		// Integrations render from the `replace_editor` filter, which re-fires while
		// admin-header.php runs whenever a plugin calls WP_Screen::get() from
		// admin_enqueue_scripts; a second container echoed inside <head> breaks the page.
		if ( $this->editor_html_rendered ) {
			return;
		}
		$this->editor_html_rendered = true;
		// @phpstan-ignore-next-line -- PHPStan tried to check if the file exists.
		require_once ABSPATH . 'wp-admin/admin-header.php';
		echo '<div id="' . esc_attr( $element_id ) . '" class="block-editor block-editor__container hide-if-no-js"></div>';
	}

	/**
	 * Load editor assets.
	 *
	 * @param \WP_Post|\WP_Block_Template $edited_item The edited post or template.
	 * @param string                      $script_name The name of the registered script.
	 */
	public function load_editor_assets( $edited_item, string $script_name ): void {
		$this->load_editor_page_assets( $edited_item, $script_name, array() );
	}

	/**
	 * Load the assets for starting the standard post editor with the email editor plugin on the email editor page.
	 * The post editor screen can't open templates, because their IDs are strings, so templates open on this page.
	 *
	 * Experimental: the plugin covers only a part of the email editor.
	 *
	 * @param \WP_Block_Template $template    The edited email template.
	 * @param string             $script_name The name of the registered script that calls experimentalInitializeEmailEditorPlugin().
	 */
	public function load_editor_plugin_page_assets( \WP_Block_Template $template, string $script_name ): void {
		wp_enqueue_script( 'wp-edit-post' );
		$this->load_editor_page_assets( $template, $script_name, array( 'post_editor_settings' => $this->get_post_editor_settings() ) );
	}

	/**
	 * Load the assets for the email editor page.
	 *
	 * @param \WP_Post|\WP_Block_Template $edited_item The edited post or template.
	 * @param string                      $script_name The name of the registered script.
	 * @param array                       $extra_data  Data to pass to the script on top of the email editor data.
	 */
	private function load_editor_page_assets( $edited_item, string $script_name, array $extra_data ): void {
		$post_type = $edited_item instanceof \WP_Post ? $edited_item->post_type : 'wp_template';
		$post_id   = $edited_item instanceof \WP_Post ? $edited_item->ID : $edited_item->id;

		$this->enqueue_editor_style();

		// The get_block_categories() function expects a WP_Post or WP_Block_Editor_Context object.
		// Therefore, we need to create an instance of WP_Block_Editor_Context when $edited_item is an instance of WP_Block_Template.
		if ( $edited_item instanceof \WP_Block_Template ) {
			$context = new \WP_Block_Editor_Context(
				array(
					'post' => $edited_item,
				)
			);
		} else {
			$context = $edited_item;
		}
		// The email editor needs to load block categories to avoid warning and missing category names.
		// See: https://github.com/WordPress/WordPress/blob/753817d462955eb4e40a89034b7b7c375a1e43f3/wp-admin/edit-form-blocks.php#L116-L120.
		wp_add_inline_script(
			'wp-blocks',
			sprintf( 'wp.blocks.setCategories( %s );', wp_json_encode( get_block_categories( $context ), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) ),
			'after'
		);

		// Preload server-registered block schemas to avoid warning about missing block titles.
		// See: https://github.com/WordPress/WordPress/blob/753817d462955eb4e40a89034b7b7c375a1e43f3/wp-admin/edit-form-blocks.php#L144C1-L148C3.
		wp_add_inline_script(
			'wp-blocks',
			sprintf( 'wp.blocks.unstable__bootstrapServerSideBlockDefinitions( %s );', wp_json_encode( get_block_editor_server_block_settings(), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) )
		);

		$this->localize_editor_script( $script_name, $post_type, $post_id, $extra_data );
		$this->preload_rest_api_data( $post_id, $post_type );
	}

	/**
	 * Load the assets for the email editor plugin, which runs inside the standard post editor
	 * instead of the editor app that load_editor_assets() renders.
	 *
	 * Experimental: the plugin covers only a part of the email editor.
	 * Call it before the post editor builds its settings, for example from the `replace_editor` filter.
	 *
	 * @param \WP_Post $post        The edited email post.
	 * @param string   $script_name The name of the registered script that calls experimentalRegisterEmailEditorPlugin().
	 */
	public function load_editor_plugin_assets( \WP_Post $post, string $script_name ): void {
		$this->enqueue_editor_style();
		$this->localize_editor_script( $script_name, $post->post_type, $post->ID );

		add_filter(
			'block_editor_settings_all',
			function ( $settings, $context ) use ( $post ) {
				if ( ! is_array( $settings ) || ! $context instanceof \WP_Block_Editor_Context || ! $context->post instanceof \WP_Post || $context->post->ID !== $post->ID ) {
					return $settings;
				}
				return $this->add_email_editor_settings( $settings );
			},
			10,
			2
		);

		add_filter(
			'block_editor_rest_api_preload_paths',
			function ( $paths, $context ) use ( $post ) {
				if ( ! is_array( $paths ) || ! $context instanceof \WP_Block_Editor_Context || ! $context->post instanceof \WP_Post || $context->post->ID !== $post->ID ) {
					return $paths;
				}
				// The post editor renders the default template until this list loads, then switches to the email's template.
				// Keep per_page=-1: the preloaded response is matched before api-fetch splits the request into pages of 100.
				$paths[] = '/wp/v2/templates?context=edit&per_page=-1';
				return $paths;
			},
			10,
			2
		);
	}

	/**
	 * Replace the post editor settings that set up the editing canvas and block controls with the email editor ones.
	 * Other settings, such as post locking and autosave, stay as the post editor sets them.
	 *
	 * @param array $settings The post editor settings.
	 * @return array
	 */
	private function add_email_editor_settings( array $settings ): array {
		$email_settings = $this->settings_controller->get_settings();
		foreach ( self::EDITOR_PLUGIN_SETTINGS as $key ) {
			if ( array_key_exists( $key, $email_settings ) ) {
				$settings[ $key ] = $email_settings[ $key ];
			}
		}
		// Emails always render in a template, also with classic themes.
		$settings['supportsTemplateMode'] = true;
		return $settings;
	}

	/**
	 * Build the settings for starting the post editor on the email editor page, the way the post editor screen
	 * builds them, with the email editor settings on top.
	 *
	 * @return array
	 */
	private function get_post_editor_settings(): array {
		$settings = get_block_editor_settings(
			array(
				'richEditingEnabled' => user_can_richedit(),
				'autosaveInterval'   => 60,
			),
			new \WP_Block_Editor_Context( array( 'name' => 'core/edit-post' ) )
		);
		return $this->add_email_editor_settings( $settings );
	}

	/**
	 * Enqueue the email editor stylesheet.
	 */
	private function enqueue_editor_style(): void {
		$assets_file = rtrim( $this->assets_path, '/' ) . '/style.asset.php';
		if ( ! file_exists( $assets_file ) ) {
			$this->logger->error( 'Email editor assets file does not exist.', array( 'path' => $assets_file ) );
			return;
		}
		$assets_file = require $assets_file;
		wp_enqueue_style(
			'wc-admin-email-editor-integration',
			rtrim( $this->assets_url, '/' ) . '/style.css',
			array(),
			$assets_file['version']
		);
	}

	/**
	 * Pass the email editor data to the editor script as window.WooCommerceEmailEditor.
	 *
	 * @param string     $script_name The name of the registered script.
	 * @param string     $post_type   The edited post type.
	 * @param int|string $post_id     The edited post ID, or template ID.
	 * @param array      $extra_data  Data to pass to the script on top of the email editor data.
	 */
	private function localize_editor_script( string $script_name, string $post_type, $post_id, array $extra_data = array() ): void {
		$localization_data = $extra_data + array(
			'current_post_type'     => $post_type,
			'current_post_id'       => $post_id,
			'current_wp_user_email' => wp_get_current_user()->user_email,
			'editor_settings'       => $this->settings_controller->get_settings(),
			'editor_theme'          => $this->theme_controller->get_base_theme()->get_raw_data(),
			'user_theme_post_id'    => $this->user_theme->get_user_theme_post()->ID,
			'urls'                  => array(
				'listings'     => admin_url( 'admin.php?page=wc-settings&tab=email' ),
				'send'         => admin_url( 'admin.php?page=wc-settings&tab=email' ),
				'back'         => admin_url( 'admin.php?page=wc-settings&tab=email' ),
				'createCoupon' => admin_url( 'post-new.php?post_type=shop_coupon' ),
			),
		);

		wp_localize_script(
			$script_name,
			'WooCommerceEmailEditor',
			apply_filters( 'woocommerce_email_editor_script_localization_data', $localization_data )
		);
	}

	/**
	 * Preload REST API data for the email editor.
	 *
	 * @param int|string $post_id  The post ID.
	 * @param string     $post_type The post type.
	 */
	private function preload_rest_api_data( $post_id, string $post_type ): void {
		$email_post_type    = $post_type;
		$user_theme_post_id = $this->user_theme->get_user_theme_post()->ID;
		$post               = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;
		$template_slug      = get_post_meta( (int) $post_id, '_wp_page_template', true );
		$routes             = array(
			"/wp/v2/{$email_post_type}/" . intval( $post_id ) . '?context=edit',
			"/wp/v2/types/{$email_post_type}?context=edit",
			'/wp/v2/global-styles/' . intval( $user_theme_post_id ) . '?context=view', // Global email styles.
			'/wp/v2/block-patterns/patterns',
			'/wp/v2/templates?context=view',
			'/wp/v2/block-patterns/categories',
			'/wp/v2/settings',
			'/wp/v2/types?context=view',
			'/wp/v2/taxonomies?context=view',
		);

		if ( is_string( $template_slug ) && '' !== $template_slug ) {
			$routes[] = '/wp/v2/templates/lookup?slug=' . $template_slug;
		}

		// Recent emails listed by the template selection modal, which opens on emails with no content.
		if ( $post instanceof \WP_Post && '' === $post->post_content ) {
			$routes[] = "/wp/v2/{$email_post_type}?context=edit&per_page=30&status=publish,sent";
		}

		/**
		 * Filters the REST API routes preloaded for the email editor.
		 *
		 * @param string[]   $routes    The routes to preload.
		 * @param string     $post_type The edited post type.
		 * @param int|string $post_id   The edited post ID.
		 *
		 * @since 11.2.0
		 */
		$routes = apply_filters( 'woocommerce_email_editor_preload_rest_api_routes', $routes, $post_type, $post_id );

		if ( ! is_array( $routes ) ) {
			$routes = array();
		}

		$preload_data = array_reduce(
			$routes,
			'rest_preload_api_request',
			array()
		);

		// Add inline script to set up preloading middleware.
		wp_add_inline_script(
			'wp-blocks',
			sprintf(
				'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( %s ) );',
				wp_json_encode( $preload_data, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES )
			)
		);
	}
}
