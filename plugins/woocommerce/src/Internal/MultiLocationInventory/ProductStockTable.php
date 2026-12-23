<?php
/**
 * ProductStockTable class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

defined( 'ABSPATH' ) || exit;

/**
 * Draws the web and POS stock table for the WP-Admin product screens. It does not read or save POS stock:
 * ProductStockAdmin passes in the values.
 *
 * The table is built from divs with table roles. WordPress's inline edit script changes every widefat table
 * and every td inside the Quick Edit and Bulk Edit rows, which breaks a real table there.
 *
 * @internal
 */
class ProductStockTable {

	/**
	 * Render the stock table for the Inventory tab.
	 *
	 * @param \WC_Product $product              Product being edited.
	 * @param mixed       $default_web_quantity Web quantity to show when the product has none.
	 * @param array       $pos                  POS values, see render_edit_table().
	 * @phpstan-param array{quantity: int|float, allow_backorders: bool} $pos
	 */
	public function render_product_table( \WC_Product $product, $default_web_quantity, array $pos ): void {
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
			$default_web_quantity,
			$pos,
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
	 * @param array|null  $pos            POS values, see render_edit_table().
	 * @phpstan-param array{quantity: int|float, allow_backorders: bool}|null $pos
	 */
	public function render_variation_table( \WC_Product $variation, \WC_Product $parent_product, int $loop, ?array $pos ): void {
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
			0,
			$pos,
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
	 * Render the stock table for the Inventory tab or a variation.
	 *
	 * @param \WC_Product           $product               Product or variation being edited.
	 * @param array<string, string> $fields                Field names without the loop index.
	 * @param string                $loop                  Position in the loop for a variation, or an empty string.
	 * @param mixed                 $default_web_quantity  Web quantity to show when the product has none.
	 * @param array|null            $pos                   POS values, or null to leave out the POS row.
	 * @param string                $low_stock_placeholder Low stock placeholder.
	 * @param string                $quantity_tip          Help text for the quantity.
	 * @param string                $low_stock_tip         Help text for the low stock threshold.
	 * @phpstan-param array{quantity: int|float, allow_backorders: bool}|null $pos
	 */
	private function render_edit_table( \WC_Product $product, array $fields, string $loop, $default_web_quantity, ?array $pos, string $low_stock_placeholder, string $quantity_tip, string $low_stock_tip ): void {
		$index        = '' === $loop ? '' : "[{$loop}]";
		$web_quantity = $product->get_stock_quantity( 'edit' );
		?>
		<div class="wc-stock-table wc-stock-table--low-stock" role="table" aria-label="<?php esc_attr_e( 'Stock', 'woocommerce' ); ?>">
			<?php $this->render_table_head( $quantity_tip, $low_stock_tip ); ?>
			<div class="wc-stock-table__row" role="row">
				<div class="wc-stock-table__name" role="rowheader"><?php esc_html_e( 'Web', 'woocommerce' ); ?></div>
				<div role="cell" data-label="<?php esc_attr_e( 'Quantity', 'woocommerce' ); ?>">
					<input type="number" class="wc_input_stock" step="any" id="<?php echo esc_attr( $fields['quantity'] . $loop ); ?>" name="<?php echo esc_attr( $fields['quantity'] . $index ); ?>" value="<?php echo esc_attr( (string) wc_stock_amount( $web_quantity ?? $default_web_quantity ) ); ?>" aria-label="<?php esc_attr_e( 'Web quantity', 'woocommerce' ); ?>">
					<input type="hidden" name="<?php echo esc_attr( $fields['original_quantity'] . $index ); ?>" value="<?php echo esc_attr( (string) wc_stock_amount( $web_quantity ?? 0 ) ); ?>">
				</div>
				<div role="cell" data-label="<?php esc_attr_e( 'Backorders', 'woocommerce' ); ?>">
					<?php $this->render_select( $fields['backorders'] . $index, $fields['backorders'] . $loop, 'select', __( 'Web backorders', 'woocommerce' ), wc_get_product_backorder_options(), $product->get_backorders( 'edit' ) ); ?>
				</div>
				<div role="cell" data-label="<?php esc_attr_e( 'Low stock threshold', 'woocommerce' ); ?>">
					<input type="number" step="any" id="<?php echo esc_attr( $fields['low_stock'] . $loop ); ?>" name="<?php echo esc_attr( $fields['low_stock'] . $index ); ?>" value="<?php echo esc_attr( (string) $product->get_low_stock_amount( 'edit' ) ); ?>" placeholder="<?php echo esc_attr( $low_stock_placeholder ); ?>" title="<?php echo esc_attr( $low_stock_placeholder ); ?>" aria-label="<?php esc_attr_e( 'Web low stock threshold', 'woocommerce' ); ?>">
				</div>
			</div>
			<?php if ( null !== $pos ) : ?>
				<div class="wc-stock-table__row <?php echo '' === $loop ? 'pos_stock_row' : ''; ?>" role="row">
					<div class="wc-stock-table__name" role="rowheader"><?php esc_html_e( 'POS', 'woocommerce' ); ?></div>
					<div role="cell" data-label="<?php esc_attr_e( 'Quantity', 'woocommerce' ); ?>">
						<input type="number" class="wc_input_stock" step="any" id="<?php echo esc_attr( $fields['pos_quantity'] . $loop ); ?>" name="<?php echo esc_attr( $fields['pos_quantity'] . $index ); ?>" value="<?php echo esc_attr( (string) $pos['quantity'] ); ?>" aria-label="<?php esc_attr_e( 'POS quantity', 'woocommerce' ); ?>">
						<input type="hidden" name="<?php echo esc_attr( $fields['pos_original_quantity'] . $index ); ?>" value="<?php echo esc_attr( (string) $pos['quantity'] ); ?>">
					</div>
					<div role="cell" data-label="<?php esc_attr_e( 'Backorders', 'woocommerce' ); ?>">
						<?php $this->render_pos_backorders_switch( $fields['pos_backorders'] . $index, $pos['allow_backorders'] ); ?>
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
}
