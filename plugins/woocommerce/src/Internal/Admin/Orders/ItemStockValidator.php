<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Orders;

use Automattic\WooCommerce\Enums\OrderStatus;
use WC_Admin_Meta_Boxes;
use WC_Data_Store;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

/**
 * Checks item stock before admin order status changes that deduct stock.
 */
class ItemStockValidator {

	/**
	 * Allow merchants to remove unavailable items without reactivating the order.
	 *
	 * @since 11.5.0
	 * @param mixed $editable Whether the order is editable.
	 * @param mixed $order    Order being edited.
	 * @return bool
	 */
	public function filter_order_editability( $editable, $order ): bool {
		return (bool) $editable || ( $order instanceof WC_Order && $order->has_status( array( OrderStatus::CANCELLED, OrderStatus::FAILED ) ) );
	}

	/**
	 * Get stock errors keyed by line item ID, without changing stock or order data.
	 *
	 * @since 11.5.0
	 * @param WC_Order $order Order to check.
	 * @return array<int, string>
	 */
	public function get_item_stock_errors( WC_Order $order ): array {
		/**
		 * This filter is documented in includes/wc-stock-functions.php.
		 *
		 * @since 11.5.0
		 */
		if ( ! apply_filters( 'woocommerce_can_reduce_order_stock', true, $order ) ) {
			return array();
		}

		if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) || WC_Data_Store::load( 'order' )->get_stock_reduced( $order->get_id() ) ) {
			return array();
		}

		$items       = $order->get_items();
		$product_ids = array();
		foreach ( $items as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$product_ids[] = $item->get_product_id();
				$product_ids[] = $item->get_variation_id();
			}
		}
		$product_ids = array_filter( array_unique( $product_ids ) );
		if ( ! empty( $product_ids ) ) {
			// Prime caches to reduce future queries.
			_prime_post_caches( $product_ids );
		}

		$quantities      = array();
		$quantity_counts = array();
		$pending         = array();
		foreach ( $items as $item_id => $item ) {
			// Skip items that are not products or have already had stock reduced.
			if ( ! $item instanceof WC_Order_Item_Product || $item->get_meta( '_reduced_stock', true ) ) {
				continue;
			}

			$product = $item->get_product();
			// Skip items whose product is no longer available.
			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			/**
			 * This filter is documented in includes/wc-stock-functions.php.
			 *
			 * @since 3.0.0
			 */
			$quantity = apply_filters( 'woocommerce_order_item_quantity', $item->get_quantity(), $order, $item );
			$quantity = is_numeric( $quantity ) ? max( 0.0, (float) $quantity ) : max( 0.0, (float) $item->get_quantity() );

			// Skip items that have no quantity.
			if ( 0.0 === $quantity ) {
				continue;
			}

			$stock_id                     = $product->get_stock_managed_by_id();
			$quantities[ $stock_id ]      = ( $quantities[ $stock_id ] ?? 0 ) + $quantity;
			$quantity_counts[ $stock_id ] = ( $quantity_counts[ $stock_id ] ?? 0 ) + 1;
			if ( ! $product->backorders_allowed() ) {
				$pending[ $item_id ] = $product;
			}
		}

		$stock_quantities = array();
		$held_quantities  = array();
		$errors           = array();

		foreach ( $pending as $item_id => $product ) {
			$stock_id = $product->get_stock_managed_by_id();
			if ( ! array_key_exists( $stock_id, $stock_quantities ) ) {
				$stock_product                 = $stock_id === $product->get_id() ? $product : wc_get_product( $stock_id );
				$stock_quantities[ $stock_id ] = null;
				$held_quantities[ $stock_id ]  = 0.0;
				if ( $stock_product instanceof WC_Product && $product->managing_stock() ) {
					$stock_quantities[ $stock_id ] = (float) $stock_product->get_stock_quantity();
					$held_quantities[ $stock_id ]  = (float) wc_get_held_stock_quantity( $stock_product, $order->get_id() );
				}
			}

			$stock           = $stock_quantities[ $stock_id ];
			$demand          = $held_quantities[ $stock_id ] + $quantities[ $stock_id ];
			$operation_count = $quantity_counts[ $stock_id ] + 1;
			$magnitude       = null === $stock ? 1.0 : max( abs( $demand ), abs( $stock ), 1.0 );
			$tolerance       = PHP_FLOAT_EPSILON * $magnitude * $operation_count;

			// Allow only floating-point noise from accumulating quantities, not a meaningful fractional stock shortage.
			if ( $product->is_in_stock() && ( null === $stock || $demand <= $stock || abs( $demand - $stock ) <= $tolerance ) ) {
				continue;
			}

			$available = null === $stock ? null : max( 0.0, $stock - $held_quantities[ $stock_id ] );
			$name      = wp_strip_all_tags( $product->get_formatted_name() );
			if ( ! $product->is_in_stock() || 0.0 === $available ) {
				/* translators: %s: Product name, including SKU or ID and variation attributes. */
				$errors[ $item_id ] = sprintf( __( '“%s” is out of stock. Remove this item from the order or replenish its stock, then try again.', 'woocommerce' ), $name );
			} else {
				$errors[ $item_id ] = sprintf(
					/* translators: 1: Product name, 2: Total quantity required from this stock, 3: Available quantity. */
					__( '“%1$s” has insufficient stock (required: %2$s, available: %3$s). Reduce the quantity, remove this item from the order, or replenish its stock, then try again.', 'woocommerce' ),
					$name,
					wc_format_localized_decimal( wc_format_decimal( $quantities[ $stock_id ] ) ),
					wc_format_localized_decimal( wc_format_decimal( $available ?? 0 ) )
				);
			}
		}

		/**
		 * Filters item stock errors before displaying warnings or validating admin order status changes.
		 *
		 * Extensions with custom stock calculations, including fractional quantities, can replace
		 * these errors. Return an empty array to allow the order without changing stock reduction.
		 * Not applied when stock management or reduction is disabled, or stock was already reduced.
		 *
		 * @param array<int, string> $errors Stock error messages keyed by order line item ID.
		 * @param WC_Order           $order  Order being checked.
		 *
		 * @since 11.5.0
		 */
		$filtered_errors = apply_filters( 'woocommerce_admin_order_item_stock_errors', $errors, $order );
		if ( ! is_array( $filtered_errors ) ) {
			return $errors;
		}

		foreach ( $filtered_errors as $item_id => $message ) {
			if ( ! is_int( $item_id ) || ! is_string( $message ) ) {
				return $errors;
			}
		}

		return $filtered_errors;
	}

	/**
	 * Validate an admin status change and queue an actionable error if it is blocked.
	 *
	 * @since 11.5.0
	 * @param WC_Order $order      Order being updated.
	 * @param string   $new_status Requested status.
	 * @return bool Whether the status change may proceed.
	 */
	public function validate_status_change( WC_Order $order, string $new_status ): bool {
		$new_status = str_replace( 'wc-', '', $new_status );
		if ( $order->has_status( $new_status ) || ! in_array( $new_status, array( OrderStatus::ON_HOLD, OrderStatus::PROCESSING, OrderStatus::COMPLETED ), true ) ) {
			return true;
		}

		$errors = $this->get_item_stock_errors( $order );
		if ( empty( $errors ) ) {
			return true;
		}

		WC_Admin_Meta_Boxes::add_error(
			esc_html(
				sprintf(
					/* translators: 1: Order number, 2: Requested order status. */
					__( 'Order #%1$s could not be changed to “%2$s”.', 'woocommerce' ),
					$order->get_order_number(),
					wc_get_order_status_name( $new_status )
				) . ' ' . implode( ' ', array_unique( $errors ) )
			)
		);

		return false;
	}
}
