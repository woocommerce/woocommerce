<?php

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\EmailEditor;

use Automattic\WooCommerce\EmailEditor\Engine\Assets_Manager;
use Automattic\WooCommerce\EmailEditor\Engine\Templates\Template;
use Automattic\WooCommerce\EmailEditor\Engine\Templates\Templates_Registry;
use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\Internal\Admin\WCAdminAssets;

defined( 'ABSPATH' ) || exit;

/**
 * Class responsible for rendering the email editor page.
 */
class PageRenderer {
	/**
	 * Template registry instance.
	 *
	 * @var Templates_Registry
	 */
	private Templates_Registry $template_registry;

	/**
	 * Assets manager instance.
	 *
	 * @var Assets_Manager
	 */
	private Assets_Manager $assets_manager;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$editor_container        = Email_Editor_Container::container();
		$this->template_registry = $editor_container->get( Templates_Registry::class );

		$assets_manager = $editor_container->get( Assets_Manager::class );
		$assets_manager->set_assets_path( WC_ABSPATH . WC_ADMIN_DIST_JS_FOLDER . 'email-editor/' );
		$assets_manager->set_assets_url( WC()->plugin_url() . '/' . WC_ADMIN_DIST_JS_FOLDER . 'email-editor/' );
		$this->assets_manager = $assets_manager;
	}

	/**
	 * Render the email editor page.
	 */
	public function render() {
		$post_id     = isset( $_GET['post'] ) ? intval( $_GET['post'] ) : 0;  // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- We are not verifying the nonce here because we are not using the nonce in the function and the data is okay in this context (WP-admin errors out gracefully).
		$template_id = isset( $_GET['template'] ) ? sanitize_text_field( wp_unslash( $_GET['template'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- We are not verifying the nonce here because we are not using the nonce in the function and the data is okay in this context (WP-admin errors out gracefully).
		$post_type   = $template_id ? 'wp_template' : Integration::EMAIL_POST_TYPE;
		$post_id     = $template_id ? $template_id : $post_id;

		$edited_item = $this->get_edited_item( $post_id, $post_type );

		if ( ! $edited_item ) {
			return;
		}

		add_filter( 'woocommerce_email_editor_script_localization_data', array( $this, 'update_localized_data' ) );
		// Load the email editor integration script.
		// The JS file is located in plugins/woocommerce/client/admin/client/wp-admin-scripts/email-editor-integration/index.ts.
		WCAdminAssets::register_script( 'wp-admin-scripts', 'email-editor-integration', true );
		WCAdminAssets::register_style( 'email-editor-integration', 'style', true );

		$this->assets_manager->load_editor_assets( $edited_item, 'wc-admin-email-editor-integration' );
		$this->assets_manager->render_email_editor_html();

		remove_filter(
			'woocommerce_email_editor_script_localization_data',
			array( $this, 'update_localized_data' ),
			10
		);
	}

	/**
	 * Load the experimental email editor plugin into the standard post editor.
	 *
	 * @param \WP_Post $post The edited email post.
	 */
	public function load_editor_plugin( \WP_Post $post ): void {
		$this->with_editor_plugin_data(
			function () use ( $post ) {
				$this->assets_manager->load_editor_plugin_assets( $post, 'wc-admin-email-editor-integration' );
			}
		);
	}

	/**
	 * Get the email template the request asks to edit. The post editor screen can't open templates,
	 * because their IDs are strings, so in plugin mode they open on the email editor page.
	 *
	 * @return \WP_Block_Template|null The requested email template, or null when the request is for the email.
	 */
	public function get_editor_plugin_template(): ?\WP_Block_Template {
		$template_id = isset( $_GET['template'] ) ? sanitize_text_field( wp_unslash( $_GET['template'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request to open the editor; WP-admin checks the user can edit the post.
		if ( '' === $template_id ) {
			return null;
		}
		$template = $this->get_edited_item( $template_id, 'wp_template' );
		return $template instanceof \WP_Block_Template ? $template : null;
	}

	/**
	 * Get the template page link for a saved email template, or null when the post is not one.
	 * The link opens the template through an email post, like the "Edit template" link on the email listing.
	 *
	 * @param \WP_Post $post The post the request asks to edit.
	 * @return string|null The template page link.
	 */
	public function get_editor_plugin_template_url( \WP_Post $post ): ?string {
		if ( 'wp_template' !== $post->post_type ) {
			return null;
		}
		$template = $this->get_edited_item( get_stylesheet() . '//' . $post->post_name, 'wp_template' );
		if ( ! $template instanceof \WP_Block_Template || $template->wp_id !== $post->ID ) {
			return null;
		}

		$email_post_ids = get_posts(
			array(
				'post_type'   => Integration::EMAIL_POST_TYPE,
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		if ( empty( $email_post_ids ) ) {
			return null;
		}

		return add_query_arg(
			array(
				'post'     => $email_post_ids[0],
				'action'   => 'edit',
				'template' => rawurlencode( $template->id ),
			),
			admin_url( 'post.php' )
		);
	}

	/**
	 * Render the standard post editor with the experimental email editor plugin for an email template.
	 *
	 * @param \WP_Block_Template $template The email template to edit.
	 */
	public function render_editor_plugin_template( \WP_Block_Template $template ): void {
		$this->with_editor_plugin_data(
			function () use ( $template ) {
				$this->assets_manager->load_editor_plugin_page_assets( $template, 'wc-admin-email-editor-integration' );
				$this->assets_manager->render_email_editor_html();
			}
		);
	}

	/**
	 * Register the integration script and run the callback with the Woo editor data, and with
	 * the flag that tells the integration script to start the email editor plugin.
	 *
	 * @param callable $load_assets Loads the email editor plugin assets.
	 */
	private function with_editor_plugin_data( callable $load_assets ): void {
		$add_plugin_mode_flag = static function ( $localized_data ) {
			if ( is_array( $localized_data ) ) {
				$localized_data['editor_plugin_mode'] = true;
			}
			return $localized_data;
		};
		add_filter( 'woocommerce_email_editor_script_localization_data', array( $this, 'update_localized_data' ) );
		add_filter( 'woocommerce_email_editor_script_localization_data', $add_plugin_mode_flag );
		// The JS file is located in plugins/woocommerce/client/admin/client/wp-admin-scripts/email-editor-integration/index.ts.
		WCAdminAssets::register_script( 'wp-admin-scripts', 'email-editor-integration', true );
		WCAdminAssets::register_style( 'email-editor-integration', 'style' );

		$load_assets();

		remove_filter( 'woocommerce_email_editor_script_localization_data', $add_plugin_mode_flag );
		remove_filter( 'woocommerce_email_editor_script_localization_data', array( $this, 'update_localized_data' ) );
	}

	/**
	 * Update localized script data.
	 *
	 * @param array $localized_data Original localized data.
	 * @return array
	 */
	public function update_localized_data( array $localized_data ): array {
		// Fetch all email types from WooCommerce including those added by other plugins.
		$wc_emails   = \WC_Emails::instance();
		$email_types = $wc_emails->get_emails();
		$email_types = array_values(
			array_map(
				function ( $email ) {
					return array(
						'value' => $email->id,
						'label' => $email->title,
						'id'    => get_class( $email ),
					);
				},
				$email_types
			)
		);

		$localized_data['email_types'] = $email_types;
		// Modify email editor settings.
		$localized_data['editor_settings']['isFullScreenForced']         = true;
		$localized_data['editor_settings']['displaySendEmailButton']     = false;
		$localized_data['editor_settings']['readOnlySiteIdentityBlocks'] = true;

		return $localized_data;
	}

	/**
	 * Check if the post can be edited in the email editor.
	 *
	 * @param int|string $id   The post ID.
	 * @param string     $type The post type.
	 * @return \WP_Post|\WP_Block_Template|null Edited item or null if the item is not found.
	 */
	private function get_edited_item( $id, string $type ) {
		// When we pass template we need to verify that the template is registered in the email template registry.
		if ( 'wp_template' === $type ) {
			$wp_template = get_block_template( $id );
			if ( ! $wp_template ) {
				return null;
			}
			$email_template = $this->template_registry->get_by_slug( $wp_template->slug );
			return $email_template instanceof Template ? $wp_template : null;
		}

		// For post we need to verify that the post is of the email type.
		$post = get_post( $id );
		if ( $post instanceof \WP_Post && $type === $post->post_type ) {
			return $post;
		}

		return null;
	}
}
