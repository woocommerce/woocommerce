<?php
/**
 * WooCommerce fulfillments CSV importer admin controller.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Admin\Features\Fulfillments\Importer;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Internal\Admin\WCAdminAssets;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the fulfillments import screen and the ways into it.
 *
 * The screen is a hidden admin page, like the product importer's, reached from the orders list
 * and from Tools > Import. The `fulfillments-importer` script renders the wizard into the mount
 * point printed here and adds the orders-list link. The import runs through
 * FulfillmentsImporterRestController.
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
	 * Slug of the import screen, under the WooCommerce menu.
	 */
	public const PAGE_SLUG = 'wc-fulfillments-importer';

	/**
	 * Query argument naming where the merchant came from, for the Tracks event.
	 *
	 * Named for this feature because WordPress strips it from the address bar for every screen.
	 */
	private const SOURCE_QUERY_ARG = 'fulfillments_import_source';

	/**
	 * Sources the screen reports. Anything else, such as a bookmark, is reported as `direct`.
	 */
	private const SOURCE_ORDERS_LIST = 'orders_list';
	private const SOURCE_TOOLS       = 'tools_import';
	private const SOURCE_DIRECT      = 'direct';

	/**
	 * Handle of the wizard script and style.
	 */
	private const ASSET_HANDLE = 'wc-admin-fulfillments-importer';

	/**
	 * Screen ID of the import screen, as add_submenu_page() returns it.
	 *
	 * Taken from the registration rather than spelled out, so it also answers whether the screen
	 * was registered at all: add_submenu_page() returns false for a user who cannot open it.
	 *
	 * @var string
	 */
	private string $page_screen_id = '';

	/**
	 * Register hooks. Called by FulfillmentsController when the feature is enabled.
	 *
	 * @since 11.5.0
	 */
	public function register(): void {
		// After WC_Admin_Menus, which registers the parent menu at priority 9 and names this screen's hook.
		add_action( 'admin_menu', array( $this, 'handle_admin_menu' ), 10 );
		add_action( 'admin_head', array( $this, 'handle_admin_head' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'handle_admin_enqueue_scripts' ) );
		add_action( 'admin_init', array( $this, 'handle_admin_init' ) );
		add_action( 'load-importer-' . self::WP_IMPORTER_ID, array( $this, 'handle_load_importer' ) );
		add_filter( 'submenu_file', array( $this, 'handle_submenu_file' ) );
		add_filter( 'removable_query_args', array( $this, 'handle_removable_query_args' ) );
	}

	/**
	 * Let WordPress strip the source argument from the address bar.
	 *
	 * Without this a reload of the screen, or a copied link, reports its opening again.
	 *
	 * @internal
	 *
	 * @param mixed $query_args Query arguments WordPress removes from admin URLs.
	 * @return mixed
	 */
	public function handle_removable_query_args( $query_args ) {
		if ( is_array( $query_args ) ) {
			$query_args[] = self::SOURCE_QUERY_ARG;
		}

		return $query_args;
	}

	/**
	 * Register the import screen under WooCommerce.
	 *
	 * @internal
	 */
	public function handle_admin_menu(): void {
		$this->page_screen_id = (string) add_submenu_page(
			'woocommerce',
			__( 'Import fulfillments', 'woocommerce' ),
			__( 'Import fulfillments', 'woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_importer_page' )
		);
	}

	/**
	 * Take the screen out of the menu, which it is not reached from.
	 *
	 * Not on admin_menu, where WC_Admin_Importers does the same for the product importer:
	 * admin.php finds a plugin page's parent, and with it the hook its callback is attached
	 * to, by looking the slug up in the submenu. Removed any earlier, the screen stops loading.
	 *
	 * @internal
	 */
	public function handle_admin_head(): void {
		remove_submenu_page( 'woocommerce', self::PAGE_SLUG );
	}

	/**
	 * Print the import screen, which the wizard renders into.
	 *
	 * @internal
	 */
	public function render_importer_page(): void {
		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Import fulfillments', 'woocommerce' ) . '</h1>';
		echo '<hr class="wp-header-end">';
		echo '<div id="wc_fulfillments_importer_panel_container"></div>';
		echo '</div>';
	}

	/**
	 * Keep Orders highlighted in the menu, since the screen's own item was removed.
	 *
	 * @internal
	 *
	 * @param string|null $submenu_file Submenu item WordPress would highlight.
	 * @return string|null
	 */
	public function handle_submenu_file( $submenu_file ) {
		return $this->is_importer_page() ? $this->get_orders_menu_slug() : $submenu_file;
	}

	/**
	 * Enqueue the wizard on the import screen, and the script that links to it on the orders list.
	 *
	 * @internal
	 */
	public function handle_admin_enqueue_scripts(): void {
		$on_importer_page = $this->is_importer_page();
		if ( ! $on_importer_page && ! $this->is_orders_list() ) {
			return;
		}

		if ( $on_importer_page ) {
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
		}

		WCAdminAssets::register_script( 'wp-admin-scripts', 'fulfillments-importer', true );
		wp_localize_script(
			self::ASSET_HANDLE,
			'wcFulfillmentsImporterSettings',
			$on_importer_page
				? array(
					'importRoute' => '/wc/v3/fulfillments/import',
					'chunkSize'   => FulfillmentsCsvImporter::resolve_chunk_size(),
					'maxRows'     => FulfillmentsCsvImporter::MAX_IMPORT_ROWS,
					'ordersUrl'   => $this->get_orders_list_url(),
					'source'      => $this->requested_source(),
				)
				: array( 'importerUrl' => $this->get_importer_page_url( self::SOURCE_ORDERS_LIST ) )
		);
	}

	/**
	 * List the importer under Tools > Import, next to the product and tax rate importers.
	 *
	 * Only for users who can run the import and open the orders list, since the screen sends them
	 * there when they are done. Both order lists check the `edit_posts` capability of the
	 * `shop_order` post type. The screen itself asks only for `manage_woocommerce`, as the import
	 * endpoints do.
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
	 * Send "Run Importer" to the import screen.
	 *
	 * Runs on load-importer-{id}, before any output, so the redirect can still be sent.
	 *
	 * @internal
	 */
	public function handle_load_importer(): void {
		wp_safe_redirect( $this->get_importer_page_url( self::SOURCE_TOOLS ) );
		exit;
	}

	/**
	 * Print a link to the import screen, for a request the redirect did not catch.
	 *
	 * @internal
	 */
	public function render_importer_link(): void {
		printf(
			'<div class="wrap"><p><a href="%s">%s</a></p></div>',
			esc_url( $this->get_importer_page_url( self::SOURCE_TOOLS ) ),
			esc_html__( 'Open the fulfillments importer.', 'woocommerce' )
		);
	}

	/**
	 * URL of the import screen.
	 *
	 * @param string $source Where the link is shown, for the Tracks event.
	 * @return string
	 */
	private function get_importer_page_url( string $source ): string {
		return add_query_arg(
			array(
				'page'                 => self::PAGE_SLUG,
				self::SOURCE_QUERY_ARG => $source,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Orders list URL of the active order storage.
	 *
	 * @return string
	 */
	private function get_orders_list_url(): string {
		return admin_url( $this->get_orders_list_path() );
	}

	/**
	 * Orders list path of the active order storage.
	 *
	 * @return string
	 */
	private function get_orders_list_path(): string {
		return OrderUtil::custom_orders_table_usage_is_enabled() ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order';
	}

	/**
	 * Slug the orders list is registered under in the WooCommerce menu.
	 *
	 * Not the path above: PageController registers the HPOS list as a plain `wc-orders` page,
	 * while the legacy list is a post type menu whose slug is its own URL.
	 *
	 * @return string
	 */
	private function get_orders_menu_slug(): string {
		return OrderUtil::custom_orders_table_usage_is_enabled() ? 'wc-orders' : 'edit.php?post_type=shop_order';
	}

	/**
	 * Where this request says the merchant came from.
	 *
	 * @return string
	 */
	private function requested_source(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only names the Tracks source; nothing is changed.
		$value = isset( $_GET[ self::SOURCE_QUERY_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::SOURCE_QUERY_ARG ] ) ) : '';

		return in_array( $value, array( self::SOURCE_ORDERS_LIST, self::SOURCE_TOOLS ), true ) ? $value : self::SOURCE_DIRECT;
	}

	/**
	 * Whether the current screen is the import screen and the user can run the import.
	 *
	 * @return bool
	 */
	private function is_importer_page(): bool {
		// submenu_file is an admin filter, but another plugin could apply it where the screen
		// functions are not loaded. An empty screen ID means the screen was never registered,
		// which includes a user who cannot open it.
		if ( '' === $this->page_screen_id || ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();

		return $screen instanceof WP_Screen && $this->page_screen_id === $screen->id;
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
