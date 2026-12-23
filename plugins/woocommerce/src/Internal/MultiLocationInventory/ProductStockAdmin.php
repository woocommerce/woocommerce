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
 *
 * The table is built from divs with table roles. WordPress's inline edit script changes every widefat table
 * and every td inside the Quick Edit and Bulk Edit rows, which breaks a real table there.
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
	 */
	final public function init( LocationsController $locations_controller, ProductInventoryController $inventory_controller, ProductInventoryService $inventory_service, PosBackorderSetting $pos_backorders, POSProductVisibilitySync $pos_visibility ): void {
		$this->locations_controller = $locations_controller;
		$this->inventory_controller = $inventory_controller;
		$this->inventory_service    = $inventory_service;
		$this->pos_backorders       = $pos_backorders;
		$this->pos_visibility       = $pos_visibility;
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
	 * Render the stock table for the Inventory tab.
	 *
	 * @param \WC_Product $product              Product being edited.
	 * @param mixed       $default_web_quantity Web quantity to show when the product has none.
	 */
	public function render_product_table( \WC_Product $product, $default_web_quantity ): void {
		$web_quantity = $product->get_stock_quantity( 'edit' );
		$this->render_edit_table(
			$product,
			array(
				'quantity'              => '_stock',
				'original_quantity'     => '_original_stock',
				'backorders'            => '_backorders',
				'low_stock'             => '_low_stock_amount',
				'pos_quantity'          => '_pos_stock',
				'pos_original_quantity' => '_original_pos_stock',
				'pos_backorders'        => '_pos_backorders',
			),
			'',
			wc_stock_amount( $web_quantity ?? $default_web_quantity ),
			$this->get_store_low_stock_placeholder(),
			__( 'Stock quantity. If this is a variable product this value will be used to control stock for all variations, unless you define stock at variation level.', 'woocommerce' ),
			__( 'When product stock reaches this amount you will be notified by email. It is possible to define different values for each variation individually. The shop default value can be set in Settings > Products > Inventory.', 'woocommerce' )
		);
	}

	/**
	 * Render the stock table for a variation.
	 *
	 * @param \WC_Product $variation      Variation being edited.
	 * @param \WC_Product $parent_product Its parent product.
	 * @param int         $loop           Position in the loop.
	 */
	public function render_variation_table( \WC_Product $variation, \WC_Product $parent_product, int $loop ): void {
		$placeholder = $parent_product->get_manage_stock() && '' !== $parent_product->get_low_stock_amount()
			? sprintf(
				/* translators: %d: Amount of stock left */
				__( 'Parent product\'s threshold (%d)', 'woocommerce' ),
				$parent_product->get_low_stock_amount()
			)
			: $this->get_store_low_stock_placeholder();

		$this->render_edit_table(
			$variation,
			array(
				'quantity'              => 'variable_stock',
				'original_quantity'     => 'variable_original_stock',
				'backorders'            => 'variable_backorders',
				'low_stock'             => 'variable_low_stock_amount',
				'pos_quantity'          => 'variable_pos_stock',
				'pos_original_quantity' => 'variable_original_pos_stock',
				'pos_backorders'        => 'variable_pos_backorders',
			),
			(string) $loop,
			wc_stock_amount( $variation->get_stock_quantity( 'edit' ) ?? 0 ),
			$placeholder,
			__( "Enter a number to set stock quantity at the variation level. Use a variation's 'Manage stock?' check box above to enable/disable stock management at the variation level.", 'woocommerce' ),
			__( 'When variation stock reaches this amount you will be notified by email. The default value for all variations can be set in the product Inventory tab. The shop default value can be set in Settings > Products > Inventory.', 'woocommerce' )
		);
	}

	/**
	 * Render the stock table for Quick Edit. The quick edit script fills in the values.
	 */
	public function render_quick_edit_table(): void {
		?>
		<div class="wc-stock-table stock_qty_field" role="table" aria-label="<?php esc_attr_e( 'Stock', 'woocommerce' ); ?>">
			<?php $this->render_table_head(); ?>
			<div class="wc-stock-table__row" role="row">
				<div class="wc-stock-table__name" role="rowheader"><?php esc_html_e( 'Web', 'woocommerce' ); ?></div>
				<div role="cell" data-label="<?php esc_attr_e( 'Quantity', 'woocommerce' ); ?>">
					<input type="number" name="_stock" class="text stock" step="any" value="" aria-label="<?php esc_attr_e( 'Web quantity', 'woocommerce' ); ?>">
				</div>
				<div role="cell" data-label="<?php esc_attr_e( 'Backorders', 'woocommerce' ); ?>">
					<?php $this->render_select( '_backorders', '', 'backorders', __( 'Web backorders', 'woocommerce' ), wc_get_product_backorder_options() ); ?>
				</div>
			</div>
			<div class="wc-stock-table__row pos_stock_row" role="row">
				<div class="wc-stock-table__name" role="rowheader"><?php esc_html_e( 'POS', 'woocommerce' ); ?></div>
				<div role="cell" data-label="<?php esc_attr_e( 'Quantity', 'woocommerce' ); ?>">
					<input type="number" name="_pos_stock" class="text stock" step="any" value="" aria-label="<?php esc_attr_e( 'POS quantity', 'woocommerce' ); ?>">
					<input type="hidden" name="_original_pos_stock" value="">
				</div>
				<div role="cell" data-label="<?php esc_attr_e( 'Backorders', 'woocommerce' ); ?>">
					<?php $this->render_pos_backorders_switch( '_pos_backorders', false ); ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the stock table for Bulk Edit.
	 */
	public function render_bulk_edit_table(): void {
		$no_change = array( '' => __( '— No change —', 'woocommerce' ) );
		?>
		<div class="wc-stock-table" role="table" aria-label="<?php esc_attr_e( 'Stock', 'woocommerce' ); ?>">
			<?php $this->render_table_head(); ?>
			<div class="wc-stock-table__row" role="row">
				<div class="wc-stock-table__name" role="rowheader"><?php esc_html_e( 'Web', 'woocommerce' ); ?></div>
				<div role="cell" data-label="<?php esc_attr_e( 'Quantity', 'woocommerce' ); ?>">
					<?php $this->render_bulk_quantity( 'change_stock', '_stock', __( 'Change web quantity', 'woocommerce' ), __( 'Web quantity', 'woocommerce' ) ); ?>
				</div>
				<div role="cell" data-label="<?php esc_attr_e( 'Backorders', 'woocommerce' ); ?>">
					<?php $this->render_select( '_backorders', '', 'backorders', __( 'Web backorders', 'woocommerce' ), $no_change + wc_get_product_backorder_options() ); ?>
				</div>
			</div>
			<div class="wc-stock-table__row" role="row">
				<div class="wc-stock-table__name" role="rowheader"><?php esc_html_e( 'POS', 'woocommerce' ); ?></div>
				<div role="cell" data-label="<?php esc_attr_e( 'Quantity', 'woocommerce' ); ?>">
					<?php $this->render_bulk_quantity( 'change_pos_stock', '_pos_stock', __( 'Change POS quantity', 'woocommerce' ), __( 'POS quantity', 'woocommerce' ) ); ?>
				</div>
				<div role="cell" data-label="<?php esc_attr_e( 'Backorders', 'woocommerce' ); ?>">
					<?php
					$this->render_select(
						'_pos_backorders',
						'',
						'pos_backorders',
						__( 'POS backorders', 'woocommerce' ),
						$no_change + array(
							'yes' => __( 'Allow', 'woocommerce' ),
							'no'  => __( 'Do not allow', 'woocommerce' ),
						)
					);
					?>
				</div>
			</div>
		</div>
		<?php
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
	 * Get the default POS location id, or 0 when there is none.
	 */
	private function get_pos_location_id(): int {
		if ( null === $this->pos_location_id ) {
			$this->pos_location_id = $this->locations_controller->get_default_location_id( LocationCapability::POS );
		}
		return $this->pos_location_id;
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

	/**
	 * Get the low stock placeholder that shows the store-wide threshold.
	 */
	private function get_store_low_stock_placeholder(): string {
		return sprintf(
			/* translators: %d: Amount of stock left */
			__( 'Store-wide threshold (%d)', 'woocommerce' ),
			get_option( 'woocommerce_notify_low_stock_amount' )
		);
	}

	/**
	 * Render the stock table for the Inventory tab or a variation.
	 *
	 * @param \WC_Product           $product               Product or variation being edited.
	 * @param array<string, string> $fields                Field names without the loop index.
	 * @param string                $loop                  Position in the loop for a variation, or an empty string.
	 * @param int|float             $web_quantity          Web quantity to show.
	 * @param string                $low_stock_placeholder Low stock placeholder.
	 * @param string                $quantity_tip          Help text for the quantity.
	 * @param string                $low_stock_tip         Help text for the low stock threshold.
	 */
	private function render_edit_table( \WC_Product $product, array $fields, string $loop, $web_quantity, string $low_stock_placeholder, string $quantity_tip, string $low_stock_tip ): void {
		$index        = '' === $loop ? '' : "[{$loop}]";
		$pos_quantity = wc_stock_amount( $this->inventory_service->get_stock( $product->get_id(), $this->get_pos_location_id() ) );
		// The product type can change while the screen is open, so the product type script shows or hides this row.
		$show_pos_row  = '' === $loop || $this->supports_product( $product );
		$pos_row_class = '' === $loop ? 'pos_stock_row' : '';
		?>
		<div class="wc-stock-table wc-stock-table--low-stock" role="table" aria-label="<?php esc_attr_e( 'Stock', 'woocommerce' ); ?>">
			<?php $this->render_table_head( $quantity_tip, $low_stock_tip ); ?>
			<div class="wc-stock-table__row" role="row">
				<div class="wc-stock-table__name" role="rowheader"><?php esc_html_e( 'Web', 'woocommerce' ); ?></div>
				<div role="cell" data-label="<?php esc_attr_e( 'Quantity', 'woocommerce' ); ?>">
					<input type="number" class="wc_input_stock" step="any" id="<?php echo esc_attr( $fields['quantity'] . $loop ); ?>" name="<?php echo esc_attr( $fields['quantity'] . $index ); ?>" value="<?php echo esc_attr( (string) $web_quantity ); ?>" aria-label="<?php esc_attr_e( 'Web quantity', 'woocommerce' ); ?>">
					<input type="hidden" name="<?php echo esc_attr( $fields['original_quantity'] . $index ); ?>" value="<?php echo esc_attr( (string) wc_stock_amount( $product->get_stock_quantity( 'edit' ) ?? 0 ) ); ?>">
				</div>
				<div role="cell" data-label="<?php esc_attr_e( 'Backorders', 'woocommerce' ); ?>">
					<?php $this->render_select( $fields['backorders'] . $index, $fields['backorders'] . $loop, 'select', __( 'Web backorders', 'woocommerce' ), wc_get_product_backorder_options(), $product->get_backorders( 'edit' ) ); ?>
				</div>
				<div role="cell" data-label="<?php esc_attr_e( 'Low stock threshold', 'woocommerce' ); ?>">
					<input type="number" step="any" id="<?php echo esc_attr( $fields['low_stock'] . $loop ); ?>" name="<?php echo esc_attr( $fields['low_stock'] . $index ); ?>" value="<?php echo esc_attr( (string) $product->get_low_stock_amount( 'edit' ) ); ?>" placeholder="<?php echo esc_attr( $low_stock_placeholder ); ?>" title="<?php echo esc_attr( $low_stock_placeholder ); ?>" aria-label="<?php esc_attr_e( 'Web low stock threshold', 'woocommerce' ); ?>">
				</div>
			</div>
			<?php if ( $show_pos_row ) : ?>
				<div class="wc-stock-table__row <?php echo esc_attr( $pos_row_class ); ?>" role="row">
					<div class="wc-stock-table__name" role="rowheader"><?php esc_html_e( 'POS', 'woocommerce' ); ?></div>
					<div role="cell" data-label="<?php esc_attr_e( 'Quantity', 'woocommerce' ); ?>">
						<input type="number" class="wc_input_stock" step="any" id="<?php echo esc_attr( $fields['pos_quantity'] . $loop ); ?>" name="<?php echo esc_attr( $fields['pos_quantity'] . $index ); ?>" value="<?php echo esc_attr( (string) $pos_quantity ); ?>" aria-label="<?php esc_attr_e( 'POS quantity', 'woocommerce' ); ?>">
						<input type="hidden" name="<?php echo esc_attr( $fields['pos_original_quantity'] . $index ); ?>" value="<?php echo esc_attr( (string) $pos_quantity ); ?>">
					</div>
					<div role="cell" data-label="<?php esc_attr_e( 'Backorders', 'woocommerce' ); ?>">
						<?php $this->render_pos_backorders_switch( $fields['pos_backorders'] . $index, $this->pos_backorders->is_allowed( $product ) ); ?>
					</div>
					<div class="wc-stock-table__empty" role="cell"></div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the table head. The low stock column is shown only when it has help text.
	 *
	 * @param string $quantity_tip  Help text for the quantity.
	 * @param string $low_stock_tip Help text for the low stock threshold.
	 */
	private function render_table_head( string $quantity_tip = '', string $low_stock_tip = '' ): void {
		?>
		<div class="wc-stock-table__row wc-stock-table__head" role="row">
			<div role="columnheader"><?php esc_html_e( 'Stock', 'woocommerce' ); ?></div>
			<div role="columnheader"><?php esc_html_e( 'Quantity', 'woocommerce' ); ?><?php echo '' === $quantity_tip ? '' : wp_kses_post( wc_help_tip( $quantity_tip ) ); ?></div>
			<div role="columnheader"><?php esc_html_e( 'Backorders', 'woocommerce' ); ?></div>
			<?php if ( '' !== $low_stock_tip ) : ?>
				<div role="columnheader"><?php esc_html_e( 'Low stock threshold', 'woocommerce' ); ?><?php echo wp_kses_post( wc_help_tip( $low_stock_tip ) ); ?></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render a select.
	 *
	 * @param string $name       Field name.
	 * @param string $id         Field id, or an empty string for none.
	 * @param string $css_class  CSS class.
	 * @param string $aria_label Accessible name.
	 * @param array  $options    Options, value => label.
	 * @param string $selected   Selected value.
	 */
	private function render_select( string $name, string $id, string $css_class, string $aria_label, array $options, string $selected = '' ): void {
		echo '<select name="' . esc_attr( $name ) . '"' . ( '' === $id ? '' : ' id="' . esc_attr( $id ) . '"' ) . ' class="' . esc_attr( $css_class ) . '" aria-label="' . esc_attr( $aria_label ) . '">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Render the switch that allows POS backorders.
	 *
	 * @param string $name    Field name.
	 * @param bool   $checked Whether POS backorders are allowed.
	 */
	private function render_pos_backorders_switch( string $name, bool $checked ): void {
		?>
		<label class="wc-stock-table__switch-label">
			<input type="checkbox" role="switch" class="wc-stock-table__switch" name="<?php echo esc_attr( $name ); ?>" value="yes" aria-label="<?php esc_attr_e( 'Allow POS backorders', 'woocommerce' ); ?>" <?php checked( $checked ); ?>>
			<?php esc_html_e( 'Allow', 'woocommerce' ); ?>
		</label>
		<?php
	}

	/**
	 * Render the bulk edit controls that set, increase or decrease a quantity. The quick edit script shows
	 * the input when an operation is selected, and finds it by the inline-edit-group and change-input classes.
	 *
	 * @param string $operation_name  Name of the operation field.
	 * @param string $quantity_name   Name of the quantity field.
	 * @param string $operation_label Accessible name of the operation field.
	 * @param string $quantity_label  Accessible name of the quantity field.
	 */
	private function render_bulk_quantity( string $operation_name, string $quantity_name, string $operation_label, string $quantity_label ): void {
		?>
		<div class="inline-edit-group">
			<?php
			$this->render_select(
				$operation_name,
				'',
				$operation_name . ' change_to',
				$operation_label,
				array(
					''  => __( '— No change —', 'woocommerce' ),
					'1' => __( 'Change to:', 'woocommerce' ),
					'2' => __( 'Increase existing stock by:', 'woocommerce' ),
					'3' => __( 'Decrease existing stock by:', 'woocommerce' ),
				)
			);
			?>
			<span class="change-input">
				<input type="text" name="<?php echo esc_attr( $quantity_name ); ?>" class="text stock" placeholder="<?php esc_attr_e( 'Stock qty', 'woocommerce' ); ?>" value="" aria-label="<?php echo esc_attr( $quantity_label ); ?>">
			</span>
		</div>
		<?php
	}
}
