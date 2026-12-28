<?php
/**
 * ProductStockAdmin class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\ProductFeed\Integrations\POSCatalog\POSProductVisibilitySync;

defined( 'ABSPATH' ) || exit;

/**
 * Shows and saves web and POS stock in one table on the WP-Admin product screens.
 *
 * The admin views call the render methods in place of their own stock fields when is_active() is true.
 * The web fields keep their names, so core saves them as usual. This class saves only the POS fields.
 * ProductStockTable draws the table.
 *
 * @internal
 */
class ProductStockAdmin {

	/**
	 * Locations controller.
	 *
	 * @var LocationsController
	 */
	private $locations_controller;

	/**
	 * Inventory controller.
	 *
	 * @var ProductInventoryController
	 */
	private $inventory_controller;

	/**
	 * Inventory service.
	 *
	 * @var ProductInventoryService
	 */
	private $inventory_service;

	/**
	 * POS backorder setting.
	 *
	 * @var PosBackorderSetting
	 */
	private $pos_backorders;

	/**
	 * POS product visibility, which defines the products that POS supports.
	 *
	 * @var POSProductVisibilitySync
	 */
	private $pos_visibility;

	/**
	 * Stock table.
	 *
	 * @var ProductStockTable
	 */
	private $stock_table;

	/**
	 * The default POS location id, or null when not looked up yet.
	 *
	 * @var int|null
	 */
	private $pos_location_id = null;

	/**
	 * POS stock for the products on the current list table page, keyed by product id, or null when not loaded yet.
	 *
	 * @var array<int, float>|null
	 */
	private $list_table_stock = null;

	/**
	 * Dependency injection.
	 *
	 * @internal
	 *
	 * @param LocationsController        $locations_controller Locations controller.
	 * @param ProductInventoryController $inventory_controller Inventory controller.
	 * @param ProductInventoryService    $inventory_service    Inventory service.
	 * @param PosBackorderSetting        $pos_backorders       POS backorder setting.
	 * @param POSProductVisibilitySync   $pos_visibility       POS product visibility.
	 * @param ProductStockTable          $stock_table          Stock table.
	 */
	final public function init( LocationsController $locations_controller, ProductInventoryController $inventory_controller, ProductInventoryService $inventory_service, PosBackorderSetting $pos_backorders, POSProductVisibilitySync $pos_visibility, ProductStockTable $stock_table ): void {
		$this->locations_controller = $locations_controller;
		$this->inventory_controller = $inventory_controller;
		$this->inventory_service    = $inventory_service;
		$this->pos_backorders       = $pos_backorders;
		$this->pos_visibility       = $pos_visibility;
		$this->stock_table          = $stock_table;
	}

	/**
	 * Register hooks. Called once from the bootstrap.
	 */
	public function register(): void {
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'handle_woocommerce_admin_process_product_object' ) );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'handle_woocommerce_admin_process_variation_object' ), 10, 2 );
		add_action( 'woocommerce_product_quick_edit_save', array( $this, 'handle_woocommerce_product_quick_edit_save' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( $this, 'handle_woocommerce_product_bulk_edit_save' ) );
	}

	/**
	 * Whether the stock table replaces the standard stock fields.
	 */
	public function is_active(): bool {
		return 'yes' === get_option( 'woocommerce_manage_stock' )
			&& $this->inventory_controller->is_enabled()
			&& $this->get_pos_location_id() > 0;
	}

	/**
	 * Render the stock table for the Inventory tab. It always includes the POS row, because the product type can
	 * change while the screen is open. The product type script shows or hides the row.
	 *
	 * @param \WC_Product $product              Product being edited.
	 * @param mixed       $default_web_quantity Web quantity to show when the product has none.
	 */
	public function render_product_table( \WC_Product $product, $default_web_quantity ): void {
		$this->stock_table->render_product_table( $product, $default_web_quantity, $this->get_pos_values( $product ) );
	}

	/**
	 * Render the stock table for a variation, with a POS row only when POS supports it.
	 *
	 * @param \WC_Product $variation      Variation being edited.
	 * @param \WC_Product $parent_product Its parent product.
	 * @param int         $loop           Position in the loop.
	 */
	public function render_variation_table( \WC_Product $variation, \WC_Product $parent_product, int $loop ): void {
		$pos = $this->supports_product( $variation ) ? $this->get_pos_values( $variation ) : null;
		$this->stock_table->render_variation_table( $variation, $parent_product, $loop, $pos );
	}

	/**
	 * Render the stock table for Quick Edit.
	 */
	public function render_quick_edit_table(): void {
		$this->stock_table->render_quick_edit_table();
	}

	/**
	 * Render the stock table for Bulk Edit.
	 */
	public function render_bulk_edit_table(): void {
		$this->stock_table->render_bulk_edit_table();
	}

	/**
	 * Render the hidden values that the quick edit script reads for one row of the product list.
	 *
	 * @param \WC_Product $product Product in the row.
	 */
	public function render_inline_data( \WC_Product $product ): void {
		if ( ! $this->supports_product( $product ) || ! $this->is_active() ) {
			return;
		}
		echo '<div class="hidden" id="woocommerce_inline_pos_' . absint( $product->get_id() ) . '">
			<div class="pos_stock">' . esc_html( (string) wc_stock_amount( $this->get_list_table_stock( $product->get_id() ) ) ) . '</div>
			<div class="pos_backorders">' . esc_html( wc_bool_to_string( $this->pos_backorders->is_allowed( $product ) ) ) . '</div>
		</div>';
	}

	// phpcs:disable WordPress.Security.NonceVerification -- Core checks the nonce before these hooks.

	/**
	 * Save the POS fields of the Inventory tab. Core saves the product after this hook.
	 *
	 * @internal
	 *
	 * @param mixed $product Product being saved.
	 */
	public function handle_woocommerce_admin_process_product_object( $product ): void {
		if ( ! isset( $_POST['_pos_stock'], $_POST['_original_pos_stock'] ) || ! $this->can_save( $product ) ) {
			return;
		}
		$this->save_edited_stock( $product, wc_clean( wp_unslash( $_POST['_pos_stock'] ) ), wc_clean( wp_unslash( $_POST['_original_pos_stock'] ) ) );
		$this->pos_backorders->set_allowed( $product, ! empty( $_POST['_pos_backorders'] ) );
	}

	/**
	 * Save the POS fields of a variation. Core saves the variation after this hook.
	 *
	 * @internal
	 *
	 * @param mixed $variation Variation being saved.
	 * @param mixed $loop      Position in the loop.
	 */
	public function handle_woocommerce_admin_process_variation_object( $variation, $loop ): void {
		if ( ! isset( $_POST['variable_pos_stock'][ $loop ], $_POST['variable_original_pos_stock'][ $loop ] ) || ! $this->can_save( $variation ) ) {
			return;
		}
		$this->save_edited_stock( $variation, wc_clean( wp_unslash( $_POST['variable_pos_stock'][ $loop ] ) ), wc_clean( wp_unslash( $_POST['variable_original_pos_stock'][ $loop ] ) ) );
		$this->pos_backorders->set_allowed( $variation, ! empty( $_POST['variable_pos_backorders'][ $loop ] ) );
	}

	/**
	 * Save the POS fields of Quick Edit. Core has already saved the product.
	 *
	 * Like web stock in Quick Edit, an edited quantity overwrites the current one. An unedited quantity is not
	 * written, so a sale made while the form was open is kept.
	 *
	 * @internal
	 *
	 * @param mixed $product Product being saved.
	 */
	public function handle_woocommerce_product_quick_edit_save( $product ): void {
		if ( ! isset( $_REQUEST['_pos_stock'], $_REQUEST['_original_pos_stock'] ) || ! $this->can_save( $product ) ) {
			return;
		}
		$quantity = wc_clean( wp_unslash( $_REQUEST['_pos_stock'] ) );
		if ( wc_clean( wp_unslash( $_REQUEST['_original_pos_stock'] ) ) !== $quantity ) {
			$this->write_stock( $product, 'set', $quantity );
		}
		$this->pos_backorders->set_allowed( $product, ! empty( $_REQUEST['_pos_backorders'] ) );
		$product->save_meta_data();
	}

	/**
	 * Save the POS fields of Bulk Edit for one product. Core has already saved the product.
	 *
	 * @internal
	 *
	 * @param mixed $product Product being saved.
	 */
	public function handle_woocommerce_product_bulk_edit_save( $product ): void {
		if ( ! isset( $_REQUEST['change_pos_stock'], $_REQUEST['_pos_stock'], $_REQUEST['_pos_backorders'] ) || ! $this->can_save( $product ) ) {
			return;
		}

		$operations = array(
			1 => 'set',
			2 => 'increase',
			3 => 'decrease',
		);
		$operation  = $operations[ absint( $_REQUEST['change_pos_stock'] ) ] ?? null;
		$quantity   = wc_clean( wp_unslash( $_REQUEST['_pos_stock'] ) );
		if ( null !== $operation && is_numeric( $quantity ) ) {
			$this->write_stock( $product, $operation, $quantity );
		}

		$backorders = wc_clean( wp_unslash( $_REQUEST['_pos_backorders'] ) );
		if ( in_array( $backorders, array( 'yes', 'no' ), true ) ) {
			$this->pos_backorders->set_allowed( $product, 'yes' === $backorders );
			$product->save_meta_data();
		}
	}

	// phpcs:enable WordPress.Security.NonceVerification

	/**
	 * Whether POS can sell a product. A variation follows its parent.
	 *
	 * @param \WC_Product $product Product or variation to check.
	 */
	private function supports_product( \WC_Product $product ): bool {
		if ( $product->is_type( ProductType::VARIATION ) ) {
			$product = wc_get_product( $product->get_parent_id() );
		}
		return $product instanceof \WC_Product && $this->pos_visibility->is_product_supported( $product );
	}

	/**
	 * Whether to save POS fields for a product that came from a hook.
	 *
	 * @param mixed $product Product to check.
	 * @phpstan-assert-if-true \WC_Product $product
	 */
	private function can_save( $product ): bool {
		return $product instanceof \WC_Product
			&& $this->supports_product( $product )
			&& true === $product->get_manage_stock( 'edit' )
			&& $this->is_active();
	}

	/**
	 * Save a quantity from an edit screen, unless it was not edited or the stock changed after the screen was opened.
	 *
	 * @param \WC_Product $product  Product or variation that manages the stock.
	 * @param mixed       $quantity Submitted quantity.
	 * @param mixed       $original Quantity when the screen was opened.
	 */
	private function save_edited_stock( \WC_Product $product, $quantity, $original ): void {
		$original = (float) wc_stock_amount( $original );
		if ( (float) wc_stock_amount( $quantity ) === $original ) {
			return;
		}

		$current = $this->inventory_service->get_stock( $product->get_id(), $this->get_pos_location_id() );
		if ( $current !== $original ) {
			\WC_Admin_Meta_Boxes::add_error(
				sprintf(
					/* translators: 1: product ID 2: quantity in stock */
					__( 'The POS stock has not been updated because the value has changed since editing. Product %1$d has %2$s units in POS stock.', 'woocommerce' ),
					$product->get_id(),
					wc_stock_amount( $current )
				)
			);
			return;
		}

		if ( ! $this->write_stock( $product, 'set', $quantity ) ) {
			/* translators: %d: product ID */
			\WC_Admin_Meta_Boxes::add_error( sprintf( __( 'The POS stock for product %d could not be saved. Please try again.', 'woocommerce' ), $product->get_id() ) );
		}
	}

	/**
	 * Write POS stock. A failure is logged, so that it does not stop the rest of the product from saving.
	 *
	 * @param \WC_Product $product   Product or variation that manages the stock.
	 * @param string      $operation One of set, increase or decrease.
	 * @param mixed       $quantity  Quantity.
	 * @return bool Whether the stock was written.
	 */
	private function write_stock( \WC_Product $product, string $operation, $quantity ): bool {
		$quantity    = (float) wc_stock_amount( $quantity );
		$product_id  = $product->get_id();
		$location_id = $this->get_pos_location_id();

		try {
			switch ( $operation ) {
				case 'increase':
					$this->inventory_service->increase_stock( $product_id, $location_id, $quantity );
					break;
				case 'decrease':
					$this->inventory_service->decrease_stock( $product_id, $location_id, $quantity );
					break;
				default:
					$this->inventory_service->set_stock( $product_id, $location_id, $quantity );
			}
		} catch ( \Exception $e ) {
			wc_get_logger()->error(
				sprintf( 'Could not save the POS stock of product %d: %s', $product_id, $e->getMessage() ),
				array( 'source' => 'multi-location-inventory' )
			);
			return false;
		}
		return true;
	}

	/**
	 * Get the default POS location id, or 0 when there is none. A failed lookup is logged and also
	 * gives 0, so that the product screens still load, without the POS fields.
	 */
	private function get_pos_location_id(): int {
		if ( null === $this->pos_location_id ) {
			try {
				$this->pos_location_id = $this->locations_controller->get_default_location_id( LocationCapability::POS );
			} catch ( \Exception $e ) {
				wc_get_logger()->error( 'Could not find the default POS location: ' . $e->getMessage(), array( 'source' => 'multi-location-inventory' ) );
				$this->pos_location_id = 0;
			}
		}
		return $this->pos_location_id;
	}

	/**
	 * Get the POS values that the stock table shows for a product or variation.
	 *
	 * @param \WC_Product $product Product or variation that manages the stock.
	 * @return array{quantity: int|float, allow_backorders: bool}
	 */
	private function get_pos_values( \WC_Product $product ): array {
		return array(
			'quantity'         => wc_stock_amount( $this->inventory_service->get_stock( $product->get_id(), $this->get_pos_location_id() ) ),
			'allow_backorders' => $this->pos_backorders->is_allowed( $product ),
		);
	}

	/**
	 * Get POS stock for a row of the product list. Loads the whole page of products with one query.
	 *
	 * @param int $product_id Product id.
	 */
	private function get_list_table_stock( int $product_id ): float {
		global $wp_query;

		if ( null === $this->list_table_stock ) {
			$ids                    = $wp_query instanceof \WP_Query && is_array( $wp_query->posts ) ? wp_list_pluck( $wp_query->posts, 'ID' ) : array();
			$ids[]                  = $product_id;
			$this->list_table_stock = $this->inventory_service->get_stock_for_products( $ids, $this->get_pos_location_id() );
		}
		return $this->list_table_stock[ $product_id ] ?? $this->inventory_service->get_stock( $product_id, $this->get_pos_location_id() );
	}
}
