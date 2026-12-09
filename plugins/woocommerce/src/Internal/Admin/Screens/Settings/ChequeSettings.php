<?php
/**
 * Form layout for the experimental cheque settings screen.
 *
 * @package WooCommerce\Internal\Admin\Screens\Settings
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Admin\Screens\Settings;

use Automattic\WooCommerce\Admin\Features\Features;
use Automattic\WooCommerce\Internal\Admin\Screens\AdminScreens;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies the cheque example's layout through WordPress View Config.
 *
 * @internal
 */
final class ChequeSettings {

	/**
	 * Register the fields and the layout.
	 *
	 * @internal
	 */
	public function __construct() {
		add_action( 'wp_entity_fields_api_init', array( $this, 'handle_wp_entity_fields_api_init' ) );
		add_filter( 'get_entity_view_config_woo_settings_payments_cheque', array( $this, 'handle_get_entity_view_config_woo_settings_payments_cheque' ) );
		add_filter( SettingsScreen::PRELOAD_PATHS_FILTER, array( $this, 'handle_preload_paths' ) );
	}

	/**
	 * Register the cheque fields with the Entity fields API, from the collection wp-build copies
	 * out of `admin-screens/packages/entity-fields`.
	 *
	 * @internal
	 *
	 * @since 11.4.0
	 */
	public function handle_wp_entity_fields_api_init(): void {
		$directory = $this->get_fields_directory();
		if ( ! Features::is_enabled( AdminScreens::FEATURE_FLAG ) || ! function_exists( 'wp_register_entity_field_collection' ) || ! is_dir( $directory ) ) {
			return;
		}
		wp_register_entity_field_collection( $directory );
	}

	/**
	 * Path to the built cheque field collection.
	 *
	 * @return string
	 */
	private function get_fields_directory(): string {
		return WC_ABSPATH . 'assets/client/routes/scripts/entity-fields/cheque';
	}

	/**
	 * Set the fields shown by the cheque form.
	 *
	 * @internal
	 *
	 * @since 11.3.0
	 * @param mixed $config View Config object supplied by WordPress.
	 * @return mixed
	 */
	public function handle_get_entity_view_config_woo_settings_payments_cheque( $config ) {
		if ( ! Features::is_enabled( AdminScreens::FEATURE_FLAG ) || ! is_object( $config ) || ! is_callable( array( $config, 'merge' ) ) ) {
			return $config;
		}
		return $config->merge(
			array(
				'form' => array(
					'fields' => array(
						array(
							'id'       => 'general',
							'label'    => __( 'General', 'woocommerce' ),
							'layout'   => array(
								'type'          => 'card',
								'isCollapsible' => false,
							),
							'children' => array( 'enabled', 'title', 'description', 'instructions' ),
						),
					),
				),
			),
			1
		);
	}

	/**
	 * Preload the cheque gateway record when opening the cheque settings route.
	 *
	 * @internal
	 *
	 * @since 11.5.0
	 *
	 * @param mixed $preload_paths REST paths queued for preloading.
	 * @return mixed
	 */
	public function handle_preload_paths( $preload_paths ) {
		if ( ! is_array( $preload_paths ) || ! Features::is_enabled( AdminScreens::FEATURE_FLAG ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return $preload_paths;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only checks the route path to preload a read-only GET request.
		$route_path = isset( $_GET['p'] ) && is_string( $_GET['p'] ) ? sanitize_text_field( wp_unslash( $_GET['p'] ) ) : '';
		$route_path = rtrim( explode( '?', $route_path, 2 )[0], '/' );

		if ( '/settings/payments/cheque' === $route_path ) {
			$preload_paths[] = '/wc/v3/payment_gateways/cheque';
		}

		return $preload_paths;
	}
}
