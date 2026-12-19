<?php
/**
 * Order helpers.
 *
 * @package WooCommerce\Tests
 */

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Class WC_Helper_Order.
 *
 * This helper class should ONLY be used for unit tests!.
 */
class WC_Helper_Order {

	/**
	 * Delete an order.
	 *
	 * @param int $order_id ID of the order to delete.
	 */
	public static function delete_order( $order_id ) {

		$order = wc_get_order( $order_id );

		// Delete all products in the order.
		foreach ( $order->get_items() as $item ) {
			WC_Helper_Product::delete_product( $item['product_id'] );
		}

		WC_Helper_Shipping::delete_simple_flat_rate();

		// Delete the order post.
		$order->delete( true );
	}

	/**
	 * Change an order's status in the database without touching this request's cached copy of the order.
	 *
	 * Simulates another request saving the order while this one holds a copy it read earlier.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $status   New status, without the "wc-" prefix.
	 */
	public static function set_status_behind_cache( int $order_id, string $status ): void {
		global $wpdb;

		$uses_orders_table = OrderUtil::custom_orders_table_usage_is_enabled();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			OrderUtil::get_table_for_orders(),
			array( $uses_orders_table ? 'status' : 'post_status' => 'wc-' . $status ),
			array( $uses_orders_table ? 'id' : 'ID' => $order_id )
		);
	}

	/**
	 * Change an order's customer in the database without touching this request's cached copy of the order.
	 *
	 * Simulates another request saving the order for a customer, such as one registered during checkout.
	 *
	 * @param int $order_id    Order ID.
	 * @param int $customer_id New customer ID.
	 */
	public static function set_customer_behind_cache( int $order_id, int $customer_id ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->update( OrderUtil::get_table_for_orders(), array( 'customer_id' => $customer_id ), array( 'id' => $order_id ) );
		} else {
			$wpdb->update(
				$wpdb->postmeta,
				array( 'meta_value' => $customer_id ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				array(
					'post_id'  => $order_id,
					'meta_key' => '_customer_user', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Add order meta in the database without touching this request's cached copy of the order.
	 *
	 * Simulates another request saving meta, such as a gateway's payment reference, while this one holds an earlier copy.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $meta_key   Meta key.
	 * @param string $meta_value Meta value.
	 */
	public static function add_meta_behind_cache( int $order_id, string $meta_key, string $meta_value ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			OrderUtil::get_table_for_order_meta(),
			array(
				OrderUtil::custom_orders_table_usage_is_enabled() ? 'order_id' : 'post_id' => $order_id,
				'meta_key'   => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $meta_value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
	}

	/**
	 * Change an order item's meta in the database without touching this request's cached copy of the item.
	 *
	 * Simulates another request editing the item, such as its quantity, while this one holds an earlier copy.
	 *
	 * @param int    $item_id    Order item ID.
	 * @param string $meta_key   Meta key. The item must already have it.
	 * @param string $meta_value New meta value.
	 */
	public static function set_item_meta_behind_cache( int $item_id, string $meta_key, string $meta_value ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'woocommerce_order_itemmeta',
			array( 'meta_value' => $meta_value ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			array(
				'order_item_id' => $item_id,
				'meta_key'      => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);
	}

	/**
	 * Create a order.
	 *
	 * @since   2.4
	 * @version 3.0 New parameter $product.
	 *
	 * @param int        $customer_id The ID of the customer the order is for.
	 * @param WC_Product $product The product to add to the order.
	 * @param array      $order_data Order data to be passed to wc_create_order.
	 *
	 * @return WC_Order
	 */
	public static function create_order( $customer_id = 1, $product = null, $order_data = array() ) {

		if ( ! is_a( $product, 'WC_Product' ) ) {
			$product = WC_Helper_Product::create_simple_product();
		}

		WC_Helper_Shipping::create_simple_flat_rate();

		$default_order_data = array(
			'status'        => OrderStatus::PENDING,
			'customer_id'   => $customer_id,
			'customer_note' => '',
			'total'         => '',
		);
		$order_data         = wp_parse_args( $order_data, $default_order_data );

		$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; // Required, else wc_create_order throws an exception.
		$order                  = wc_create_order( $order_data );

		// Add order products.
		$item = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'product'  => $product,
				'quantity' => 4,
				'subtotal' => wc_get_price_excluding_tax( $product, array( 'qty' => 4 ) ),
				'total'    => wc_get_price_excluding_tax( $product, array( 'qty' => 4 ) ),
			)
		);
		$order->add_item( $item );

		// Set billing address.
		$order->set_billing_first_name( 'Jeroen' );
		$order->set_billing_last_name( 'Sormani' );
		$order->set_billing_company( 'WooCompany' );
		$order->set_billing_address_1( 'WooAddress' );
		$order->set_billing_address_2( '' );
		$order->set_billing_city( 'WooCity' );
		$order->set_billing_state( 'NY' );
		$order->set_billing_postcode( '12345' );
		$order->set_billing_country( 'US' );
		$order->set_billing_email( 'admin@example.org' );
		$order->set_billing_phone( '555-32123' );

		// Add shipping costs.
		$shipping_taxes = WC_Tax::calc_shipping_tax( '10', WC_Tax::get_shipping_tax_rates() );
		$rate           = new WC_Shipping_Rate( 'flat_rate_shipping', 'Flat rate shipping', '10', $shipping_taxes, 'flat_rate' );
		$item           = new WC_Order_Item_Shipping();
		$item->set_props(
			array(
				'method_title' => $rate->label,
				'method_id'    => $rate->id,
				'total'        => wc_format_decimal( $rate->cost ),
				'taxes'        => $rate->taxes,
			)
		);
		foreach ( $rate->get_meta_data() as $key => $value ) {
			$item->add_meta_data( $key, $value, true );
		}
		$order->add_item( $item );

		// Set payment gateway.
		$payment_gateways = WC()->payment_gateways->payment_gateways();
		$order->set_payment_method( $payment_gateways[ WC_Gateway_BACS::ID ] );

		// Set totals.
		$order->set_shipping_total( 10 );
		$order->set_discount_total( 0 );
		$order->set_discount_tax( 0 );
		$order->set_cart_tax( 0 );
		$order->set_shipping_tax( 0 );
		$order->set_total( 50 ); // 4 x $10 simple helper product
		$order->save();

		return $order;
	}

	/**
	 * Helper function to create order with fees and shipping objects.
	 *
	 * @param int        $customer_id The ID of the customer the order is for.
	 * @param WC_Product $product The product to add to the order.
	 *
	 * @return WC_Order
	 */
	public static function create_order_with_fees_and_shipping( $customer_id = 1, $product = null ) {
		$order = self::create_order( $customer_id, $product );

		$fee_item = new WC_Order_Item_Fee();
		$fee_item->set_order_id( $order->get_id() );
		$fee_item->set_name( 'Testing fees' );
		$fee_item->set_total( 100 );

		$shipping_item = new WC_Order_Item_Shipping();
		$shipping_item->set_order_id( $order->get_id() );
		$shipping_item->set_name( 'Flat shipping' );
		$shipping_item->set_total( 25 );

		$order->add_item( $fee_item );
		$order->add_item( $shipping_item );
		$order->save();
		$order->calculate_totals( true );

		return $order;
	}
}
