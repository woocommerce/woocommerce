<?php
/**
 * Shows an order item
 *
 * @package WooCommerce\Admin
 * @var WC_Order_Item $item The item being displayed
 * @var int $item_id The id of the item being displayed
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Internal\Admin\Orders\ItemQuantityLimits;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CostOfGoodsSoldController;
use Automattic\WooCommerce\Utilities\NumberUtil;

$product      = $item->get_product();
$product_link = $product ? admin_url( 'post.php?post=' . $item->get_product_id() . '&action=edit' ) : '';

$original_thumbnail = $product
	? $product->get_image( 'thumbnail', array( 'title' => '' ), false )
	: '';

$thumbnail = $product
	? apply_filters(
		'woocommerce_admin_order_item_thumbnail',
		$original_thumbnail,
		$item_id,
		$item
	)
	: '';

if (
	$product &&
	is_string( $thumbnail ) &&
	'' !== $thumbnail &&
	$thumbnail === $original_thumbnail
) {
	$image_id = (int) $product->get_image_id();

	if ( $image_id > 0 ) {
		$expected_thumbnail_url = wp_get_attachment_image_url(
			$image_id,
			'thumbnail'
		);

		$full_image = wp_get_attachment_image_url(
			$image_id,
			'full'
		);

		if ( is_string( $full_image ) && '' !== $full_image ) {
			$image_path = wp_parse_url( $full_image, PHP_URL_PATH );

			$extension = is_string( $image_path )
				? strtolower( pathinfo( $image_path, PATHINFO_EXTENSION ) )
				: '';

			$allowed = array(
				'jpg',
				'jpeg',
				'png',
				'gif',
				'bmp',
				'webp',
				'avif',
			);

			$processor = new WP_HTML_Tag_Processor( $thumbnail );

			$has_link = false;
			$img_src  = '';

			while ( $processor->next_tag() ) {
				if ( 'A' === $processor->get_tag() ) {
					$has_link = true;
					break;
				}

				if ( 'IMG' === $processor->get_tag() && '' === $img_src ) {
					$src = $processor->get_attribute( 'src' );

					if ( is_string( $src ) && '' !== $src ) {
						$img_src = $src;
					}
				}
			}

			if (
				! $has_link &&
				'' !== $img_src &&
				is_string( $expected_thumbnail_url ) &&
				$img_src === $expected_thumbnail_url &&
				in_array( $extension, $allowed, true )
			) {
				$thumbnail = sprintf(
					'<a href="%1$s" class="thickbox wc-order-item-image-preview" title="%2$s">%3$s</a>',
					esc_url( $full_image ),
					esc_attr( $item->get_name() ),
					$thumbnail
				);
			}
		}
	}
}

    if ( is_string( $full_image ) && '' !== $full_image ) {
        $full_image = explode( '#', $full_image, 2 )[0];
			$image_path = wp_parse_url( $full_image, PHP_URL_PATH );
			$extension  = is_string( $image_path ) ? strtolower( pathinfo( $image_path, PATHINFO_EXTENSION ) ) : '';
			$allowed    = array( 'jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'avif' );

			$processor = new WP_HTML_Tag_Processor( $thumbnail );
			$has_link  = false;
			$img_src   = '';

			while ( $processor->next_tag() ) {
				if ( 'A' === $processor->get_tag() ) {
					$has_link = true;
					break;
				}

				if ( 'IMG' === $processor->get_tag() && '' === $img_src ) {
					$src = $processor->get_attribute( 'src' );
					if ( is_string( $src ) && '' !== $src ) {
						$img_src = $src;
					}
				}
			}

			if (
    ! $has_link &&
    '' !== $img_src &&
    is_string( $expected_thumbnail_url ) &&
    $img_src === $expected_thumbnail_url &&
    $thumbnail === $original_thumbnail &&
    in_array( $extension, $allowed, true )
) {
				$thumbnail = sprintf(
					'<a href="%1$s" class="wc-order-item-image-preview">%2$s</a>',
					esc_url( $full_image ),
					$thumbnail
				);
			}
		}
	}
}

$row_class    = apply_filters( 'woocommerce_admin_html_order_item_class', ! empty( $class ) ? $class : '', $item, $order );
$wc_price_arg = array( 'currency' => $order->get_currency() );
$is_visible   = $product && $product->is_visible();

// Mirrors the checks in wc_restock_refunded_items(), so the refund panel only offers restocking that will happen.
$can_restock = $product && $product->managing_stock() && $item->get_meta( '_reduced_stock', true );

/**
 * Filter the order item name.
 *
 * @since 9.9.0
 * @param string $item_name The order item's name.
 * @param WC_Order_Item $item The order item object.
 * @param bool $is_visible Item's product visibility in the catalog.
 */
$item_name = apply_filters( 'woocommerce_order_item_name', $item->get_name(), $item, $is_visible );

?>
<tr class="item <?php echo esc_attr( $row_class ); ?>" data-order_item_id="<?php echo esc_attr( $item_id ); ?>">
	<td class="thumb">
		<?php echo '<div class="wc-order-item-thumbnail">' . wp_kses_post( $thumbnail ) . '</div>'; ?>
	</td>
	<td class="name" data-sort-value="<?php echo esc_attr( $item_name ); ?>">
		<?php
		echo $product_link ? '<a href="' . esc_url( $product_link ) . '" class="wc-order-item-name">' . wp_kses_post( $item_name ) . '</a>' : '<div class="wc-order-item-name">' . wp_kses_post( $item_name ) . '</div>';

		if ( $product && $product->get_sku() ) {
			echo '<div class="wc-order-item-sku"><strong>' . esc_html__( 'SKU:', 'woocommerce' ) . '</strong> ' . esc_html( $product->get_sku() ) . '</div>';
		}

		if ( $item->get_variation_id() ) {
			echo '<div class="wc-order-item-variation"><strong>' . esc_html__( 'Variation ID:', 'woocommerce' ) . '</strong> ';
			if ( 'product_variation' === get_post_type( $item->get_variation_id() ) ) {
				echo esc_html( $item->get_variation_id() );
			} else {
				/* translators: %s: variation id */
				printf( esc_html__( '%s (No longer exists)', 'woocommerce' ), esc_html( $item->get_variation_id() ) );
			}
			echo '</div>';
		}
		?>
		<input type="hidden" class="order_item_id" name="order_item_id[]" value="<?php echo esc_attr( $item_id ); ?>" />
		<input type="hidden" name="order_item_tax_class[<?php echo absint( $item_id ); ?>]" value="<?php echo esc_attr( $item->get_tax_class() ); ?>" />

		<?php do_action( 'woocommerce_before_order_itemmeta', $item_id, $item, $product ); ?>
		<?php require __DIR__ . '/html-order-item-meta.php'; ?>
		<?php do_action( 'woocommerce_after_order_itemmeta', $item_id, $item, $product ); ?>
		<?php if ( ! empty( $stock_errors[ $item_id ] ) ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $stock_errors[ $item_id ] ); ?></p></div>
		<?php endif; ?>
	</td>

	<?php do_action( 'woocommerce_admin_order_item_values', $product, $item, absint( $item_id ) ); ?>

	<?php if ( wc_get_container()->get( CostOfGoodsSoldController::class )->feature_is_enabled() ) : ?>
		<td class="item_cost_of_goods" width="1%" data-sort-value="<?php echo esc_attr( $item->get_cogs_value() ); ?>">
			<?php $tooltip_text = $item->get_cogs_value_per_unit_tooltip_text(); ?>
			<div class="view"
			<?php
			if ( $tooltip_text ) {
				echo " title='" . esc_attr( $tooltip_text ) . "'"; }
			?>
			>
				<?php
				echo wp_kses_post( $item->get_cogs_value_html() );

				$refunded_cost = $order->get_cogs_refunded_for_item( $item_id );
				echo wp_kses_post( $item->get_cogs_refund_value_html( $refunded_cost, $wc_price_arg, $order ) );
				?>
			</div>
		</td>
	<?php endif; ?>
	<td class="item_cost" width="1%" data-sort-value="<?php echo esc_attr( $order->get_item_subtotal( $item, false, true ) ); ?>">
		<div class="view">
			<?php
			echo wc_price( $order->get_item_subtotal( $item, false, true ), $wc_price_arg ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			?>
		</div>
	</td>
	<td class="quantity" width="1%">
		<div class="view">
			<?php
			echo '<small class="times">&times;</small> ' . esc_html( $item->get_quantity() );

			$refunded_qty = -1 * $order->get_qty_refunded_for_item( $item_id );

			if ( $refunded_qty ) {
				echo '<small class="refunded">' . esc_html( $refunded_qty * -1 ) . '</small>';
			}
			?>
		</div>
		<?php
			$step = $product ? $product->get_purchase_quantity_step() : 1;

			/**
			* Filter to change the product quantity stepping in the order editor of the admin area.
			*
			* In the 'edit' context the input accepts any quantity, instead of the returned
			* step, when the item's stored quantity does not match that step, or when the
			* step is 1 and the store allows decimal quantities.
			*
			* @since   5.8.0
			* @param   int|float|string $step    The current step amount to be used in the quantity editor, or 'any' to accept any quantity.
			* @param   WC_Product       $product The product that is being edited.
			* @param   string           $context The context in which the quantity editor is shown, 'edit' or 'refund'.
			*/
			$step_edit   = apply_filters( 'woocommerce_quantity_input_step_admin', $step, $product, 'edit' );
			$step_refund = apply_filters( 'woocommerce_quantity_input_step_admin', $step, $product, 'refund' );

			/**
			* Filter to change the product quantity minimum in the order editor of the admin area.
			*
			* In the 'edit' context the default is 0, floored at the item's current
			* quantity when that is already negative (so orders created with negative
			* quantities via the API remain editable). Since 11.2.0 the filter also
			* runs with the 'add' context when products are added to an order.
			*
			* @since   5.8.0
			* @param   string      $min     The current minimum amount to be used in the quantity editor.
			* @param   WC_Product  $product The product that is being edited.
			* @param   string      $context The context in which the quantity editor is shown, 'edit', 'refund' or 'add'.
			*/
			$min_refund = apply_filters( 'woocommerce_quantity_input_min_admin', '0', $product, 'refund' );
			$min_edit   = wc_get_container()->get( ItemQuantityLimits::class )->get_quantity_input_min( $item, $product );
			$step_edit  = wc_get_container()->get( ItemQuantityLimits::class )->get_quantity_input_step( $step_edit, (float) $item->get_quantity(), $min_edit );
		?>
		<div class="edit" style="display: none;">
			<input type="number" step="<?php echo esc_attr( null === $step_edit ? 'any' : (string) $step_edit ); ?>" min="<?php echo esc_attr( $min_edit ); ?>" autocomplete="off" name="order_item_qty[<?php echo absint( $item_id ); ?>]" placeholder="0" value="<?php echo esc_attr( $item->get_quantity() ); ?>" data-qty="<?php echo esc_attr( $item->get_quantity() ); ?>" size="4" class="quantity" />
		</div>
		<div class="refund" style="display: none;">
			<input type="number" step="<?php echo esc_attr( $step_refund ); ?>" min="<?php echo esc_attr( $min_refund ); ?>" max="<?php echo esc_attr( (string) max( 0, NumberUtil::round( abs( $item->get_quantity() ) - abs( $refunded_qty ), WC_ROUNDING_PRECISION ) ) ); ?>" autocomplete="off" name="refund_order_item_qty[<?php echo absint( $item_id ); ?>]" placeholder="0" size="4" class="refund_order_item_qty" data-can-restock="<?php echo esc_attr( wc_bool_to_string( $can_restock ) ); ?>" data-refunded_qty="<?php echo esc_attr( (string) abs( $refunded_qty ) ); ?>" />
		</div>
	</td>
	<td class="line_cost" width="1%" data-sort-value="<?php echo esc_attr( $item->get_total() ); ?>">
		<div class="view">
			<?php
			echo wc_price( $item->get_total(), $wc_price_arg ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

			if ( $item->get_subtotal() !== $item->get_total() ) {
				/* translators: %s: discount amount */
				echo '<span class="wc-order-item-discount">' . sprintf( esc_html__( '%s discount', 'woocommerce' ), wc_price( wc_format_decimal( $item->get_subtotal() - $item->get_total(), '' ), $wc_price_arg ) ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}

			$refunded = -1 * $order->get_total_refunded_for_item( $item_id );

			if ( $refunded ) {
				echo '<small class="refunded">' . wc_price( $refunded, $wc_price_arg ) . '</small>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			?>
		</div>
		<div class="edit" style="display: none;">
			<div class="split-input">
				<div class="input">
					<label><?php esc_attr_e( 'Before discount', 'woocommerce' ); ?></label>
					<input type="text" name="line_subtotal[<?php echo absint( $item_id ); ?>]" placeholder="<?php echo esc_attr( wc_format_localized_price( 0 ) ); ?>" value="<?php echo esc_attr( wc_format_localized_price( $item->get_subtotal() ) ); ?>" class="line_subtotal wc_input_price" data-subtotal="<?php echo esc_attr( wc_format_localized_price( $item->get_subtotal() ) ); ?>" />
				</div>
				<div class="input">
					<label><?php esc_attr_e( 'Total', 'woocommerce' ); ?></label>
					<input type="text" name="line_total[<?php echo absint( $item_id ); ?>]" placeholder="<?php echo esc_attr( wc_format_localized_price( 0 ) ); ?>" value="<?php echo esc_attr( wc_format_localized_price( $item->get_total() ) ); ?>" class="line_total wc_input_price" data-tip="<?php esc_attr_e( 'After pre-tax discounts.', 'woocommerce' ); ?>" data-total="<?php echo esc_attr( wc_format_localized_price( $item->get_total() ) ); ?>" />
				</div>
			</div>
		</div>
		<div class="refund" style="display: none;">
			<input type="text" name="refund_line_total[<?php echo absint( $item_id ); ?>]" placeholder="<?php echo esc_attr( wc_format_localized_price( 0 ) ); ?>" class="refund_line_total wc_input_price" data-refunded_total="<?php echo esc_attr( wc_format_localized_price( wc_format_decimal( abs( $refunded ) ) ) ); ?>" />
		</div>
	</td>

	<?php
	$tax_data = wc_tax_enabled() ? $item->get_taxes() : false;

	if ( $tax_data ) {
		foreach ( $order_taxes as $tax_item ) {
			$tax_item_id       = $tax_item->get_rate_id();
			$tax_item_total    = isset( $tax_data['total'][ $tax_item_id ] ) ? $tax_data['total'][ $tax_item_id ] : '';
			$tax_item_subtotal = isset( $tax_data['subtotal'][ $tax_item_id ] ) ? $tax_data['subtotal'][ $tax_item_id ] : '';

			?>
			<td class="line_tax" width="1%">
				<div class="view">
					<?php
					if ( '' !== $tax_item_total ) {
						echo wc_price( wc_round_tax_total( $tax_item_total ), $wc_price_arg ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					} else {
						echo '&ndash;';
					}

					$refunded = -1 * $order->get_tax_refunded_for_item( $item_id, $tax_item_id );

					if ( $refunded ) {
						echo '<small class="refunded">' . wc_price( $refunded, $wc_price_arg ) . '</small>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}
					?>
				</div>
				<div class="edit" style="display: none;">
					<div class="split-input">
						<div class="input">
							<label><?php esc_attr_e( 'Before discount', 'woocommerce' ); ?></label>
							<input type="text" name="line_subtotal_tax[<?php echo absint( $item_id ); ?>][<?php echo esc_attr( $tax_item_id ); ?>]" placeholder="<?php echo esc_attr( wc_format_localized_price( 0 ) ); ?>" value="<?php echo esc_attr( wc_format_localized_price( $tax_item_subtotal ) ); ?>" class="line_subtotal_tax wc_input_price" data-subtotal_tax="<?php echo esc_attr( wc_format_localized_price( $tax_item_subtotal ) ); ?>" data-tax_id="<?php echo esc_attr( $tax_item_id ); ?>" />
						</div>
						<div class="input">
							<label><?php esc_attr_e( 'Total', 'woocommerce' ); ?></label>
							<input type="text" name="line_tax[<?php echo absint( $item_id ); ?>][<?php echo esc_attr( $tax_item_id ); ?>]" placeholder="<?php echo esc_attr( wc_format_localized_price( 0 ) ); ?>" value="<?php echo esc_attr( wc_format_localized_price( $tax_item_total ) ); ?>" class="line_tax wc_input_price" data-total_tax="<?php echo esc_attr( wc_format_localized_price( $tax_item_total ) ); ?>" data-tax_id="<?php echo esc_attr( $tax_item_id ); ?>" />
						</div>
					</div>
				</div>
				<div class="refund" style="display: none;">
					<input type="text" name="refund_line_tax[<?php echo absint( $item_id ); ?>][<?php echo esc_attr( $tax_item_id ); ?>]" placeholder="<?php echo esc_attr( wc_format_localized_price( 0 ) ); ?>" class="refund_line_tax wc_input_price" data-tax_id="<?php echo esc_attr( $tax_item_id ); ?>" data-refunded_tax="<?php echo esc_attr( wc_format_localized_price( wc_format_decimal( abs( $refunded ) ) ) ); ?>" />
				</div>
			</td>
			<?php
		}
	}
	?>
	<td class="wc-order-edit-line-item" width="1%">
		<div class="wc-order-edit-line-item-actions">
			<?php if ( $order->is_editable() ) : ?>
				<a class="edit-order-item tips" href="#" data-tip="<?php esc_attr_e( 'Edit item', 'woocommerce' ); ?>" aria-label="<?php esc_attr_e( 'Edit item', 'woocommerce' ); ?>"></a><a class="delete-order-item tips" href="#" data-tip="<?php esc_attr_e( 'Delete item', 'woocommerce' ); ?>" aria-label="<?php esc_attr_e( 'Delete item', 'woocommerce' ); ?>"></a>
			<?php endif; ?>
		</div>
	</td>
</tr>
