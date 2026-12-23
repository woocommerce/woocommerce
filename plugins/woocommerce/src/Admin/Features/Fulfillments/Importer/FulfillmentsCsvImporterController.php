<?php
/**
 * WooCommerce fulfillments CSV importer admin controller.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Admin\Features\Fulfillments\Importer;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\Admin\WCAdminAssets;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the fulfillments import wizard on the orders list and lists it under Tools > Import.
 *
 * The `fulfillments-importer` script adds the "Import fulfillments" button and renders the wizard
 * into the mount point printed here. The import runs through FulfillmentsImporterRestController.
 *
 * @internal
 * @since 11.5.0
 */
class FulfillmentsCsvImporterController {

	/**
	 * Importer ID listed under Tools > Import.
	 */
	private const WP_IMPORTER_ID = 'woocommerce_fulfillment_csv';

	/**
	 * Query argument that opens the wizard when the orders list loads.
	 */
	private const OPEN_QUERY_ARG = 'fulfillments_importer';

	/**
	 * Handle of the wizard script and style.
	 */
	private const ASSET_HANDLE = 'wc-admin-fulfillments-importer';

	/**
	 * Register hooks. Called by FulfillmentsController when the feature is enabled.
	 *
	 * @since 11.5.0
	 */
	public function register(): void {
		add_action( 'admin_footer', array( $this, 'handle_admin_footer' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'handle_admin_enqueue_scripts' ) );
		add_action( 'admin_init', array( $this, 'handle_admin_init' ) );
		add_action( 'load-importer-' . self::WP_IMPORTER_ID, array( $this, 'handle_load_importer' ) );
		add_filter( 'removable_query_args', array( $this, 'handle_removable_query_args' ) );
	}

	/**
	 * Print the element the wizard is rendered into.
	 *
	 * @internal
	 */
	public function handle_admin_footer(): void {
		if ( $this->is_orders_list() ) {
			echo '<div id="wc_fulfillments_importer_panel_container"></div>';
		}
	}

	/**
	 * Enqueue the wizard script and style on the orders list.
	 *
	 * @internal
	 */
	public function handle_admin_enqueue_scripts(): void {
		if ( ! $this->is_orders_list() ) {
			return;
		}

		// Not WCAdminAssets::register_style(): its handle comes from the file name ('wc-admin-style'),
		// which the fulfillments drawer already uses on this screen, so this file would not load.
		$style_assets_filename = WCAdminAssets::get_script_asset_filename( 'fulfillments-importer', 'style' );
		$style_assets          = require WC_ADMIN_ABSPATH . WC_ADMIN_DIST_CSS_FOLDER . 'fulfillments-importer/' . $style_assets_filename;
		wp_enqueue_style(
			self::ASSET_HANDLE,
			WCAdminAssets::get_url( 'fulfillments-importer/style', 'css' ),
			array( 'wp-components' ),
			WCAdminAssets::get_file_version( 'css', $style_assets['version'] )
		);
		wp_style_add_data( self::ASSET_HANDLE, 'rtl', 'replace' );

		$auto_open = $this->is_auto_open_requested();
		if ( $auto_open && isset( $_SERVER['REQUEST_URI'] ) ) {
			// The list table builds its sort links and the bulk action referer from the request URI.
			// With the argument left in, the wizard would open again after a sort or a bulk action.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Written back as it came, minus one argument, like wp-admin/edit.php does for its notice arguments.
			$_SERVER['REQUEST_URI'] = remove_query_arg( self::OPEN_QUERY_ARG, $_SERVER['REQUEST_URI'] );
		}

		WCAdminAssets::register_script( 'wp-admin-scripts', 'fulfillments-importer', true );
		wp_localize_script(
			self::ASSET_HANDLE,
			'wcFulfillmentsImporterSettings',
			array(
				'importRoute' => '/wc/v3/fulfillments/import',
				'chunkSize'   => FulfillmentsCsvImporter::resolve_chunk_size(),
				'maxRows'     => FulfillmentsCsvImporter::MAX_IMPORT_ROWS,
				'autoOpen'    => $auto_open,
			)
		);
	}

	/**
	 * List the importer under Tools > Import, next to the product and tax rate importers.
	 *
	 * Only for users who can run the import and open the orders list, so "Run Importer" never
	 * leads to an orders list without the wizard or to a permission error. Both order lists check
	 * the `edit_posts` capability of the `shop_order` post type.
	 *
	 * @internal
	 */
	public function handle_admin_init(): void {
		if ( ! Constants::is_defined( 'WP_LOAD_IMPORTERS' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$orders_type = get_post_type_object( 'shop_order' );
		if ( ! $orders_type instanceof \WP_Post_Type || ! current_user_can( $orders_type->cap->edit_posts ) ) {
			return;
		}

		register_importer(
			self::WP_IMPORTER_ID,
			__( 'WooCommerce fulfillments (CSV)', 'woocommerce' ),
			__( 'Import <strong>order fulfillments</strong> to your store via a CSV file.', 'woocommerce' ),
			array( $this, 'render_importer_link' )
		);
	}

	/**
	 * Send "Run Importer" to the orders list, where the wizard lives.
	 *
	 * Runs on load-importer-{id}, before any output, so the redirect can still be sent.
	 *
	 * @internal
	 */
	public function handle_load_importer(): void {
		wp_safe_redirect( $this->get_importer_url() );
		exit;
	}

	/**
	 * Print a link to the wizard as the importer page, for a request the redirect did not catch.
	 *
	 * @internal
	 */
	public function render_importer_link(): void {
		printf(
			'<div class="wrap"><p><a href="%s">%s</a></p></div>',
			esc_url( $this->get_importer_url() ),
			esc_html__( 'Open the fulfillments importer on the orders screen.', 'woocommerce' )
		);
	}

	/**
	 * Let WordPress strip the auto-open argument from the address bar and from the pagination links.
	 *
	 * @internal
	 *
	 * @param mixed $query_args Query arguments WordPress removes from admin URLs.
	 * @return mixed
	 */
	public function handle_removable_query_args( $query_args ) {
		if ( is_array( $query_args ) ) {
			$query_args[] = self::OPEN_QUERY_ARG;
		}

		return $query_args;
	}

	/**
	 * Orders list URL that opens the wizard.
	 *
	 * @return string
	 */
	private function get_importer_url(): string {
		$orders_list = OrderUtil::custom_orders_table_usage_is_enabled() ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order';

		return add_query_arg( self::OPEN_QUERY_ARG, 'open', admin_url( $orders_list ) );
	}

	/**
	 * Whether this request asked for the wizard to open.
	 *
	 * WordPress strips the argument from the address bar before the script runs, so the script
	 * gets the answer through its settings.
	 *
	 * @return bool
	 */
	private function is_auto_open_requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only opens the wizard; nothing is changed.
		$value = isset( $_GET[ self::OPEN_QUERY_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::OPEN_QUERY_ARG ] ) ) : '';

		return 'open' === $value;
	}

	/**
	 * Whether the current screen is the orders list and the user can run the import.
	 *
	 * @return bool
	 */
	private function is_orders_list(): bool {
		return current_user_can( 'manage_woocommerce' ) && OrderUtil::is_order_list_table_screen();
	}
}
