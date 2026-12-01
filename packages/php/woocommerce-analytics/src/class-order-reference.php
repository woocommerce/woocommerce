<?php
/**
 * The random number an order is known by in WooCommerce Analytics events.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;

/**
 * Names an order on purchase events with a random number instead of its id. Only the order's meta
 * maps the number back to the order, and erasing the shopper's personal data removes it.
 *
 * @since 0.20.0
 */
class Order_Reference {

	/**
	 * Order meta key holding the reference.
	 */
	const META_KEY = '_wc_analytics_order_ref';

	/**
	 * Woo Ads overwrites `order_id` with its own reference, so on its stores a lookup has to check this key too.
	 */
	const WOO_ADS_META_KEY = '_woo_ads_order_ref';

	/**
	 * Largest reference handed out: 2^53 - 1, so it stays exact through any JSON reader.
	 */
	const MAX = 9007199254740991;

	/**
	 * Orders the privacy eraser handles per page.
	 */
	const ERASER_BATCH_SIZE = 10;

	/**
	 * Register the hooks that keep the reference unique to its order and remove it on erasure.
	 */
	public static function init_hooks() {
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( __CLASS__, 'forget' ) );
		add_filter( 'wc_subscriptions_object_data', array( __CLASS__, 'exclude_from_copy' ) );
	}

	/**
	 * Keep WooCommerce Subscriptions from copying the reference onto subscriptions and renewal orders.
	 *
	 * @param array $data Meta to copy, keyed by meta key.
	 * @return array
	 */
	public static function exclude_from_copy( $data ) {
		if ( is_array( $data ) ) {
			unset( $data[ self::META_KEY ] );
		}

		return $data;
	}

	/**
	 * The order's reference, created and saved on first use.
	 *
	 * @param WC_Order $order The order.
	 * @return int
	 */
	public static function for_order( WC_Order $order ) {
		$reference = self::get( $order );
		if ( null !== $reference ) {
			return $reference;
		}

		$reference = random_int( 1, self::MAX );
		$order->update_meta_data( self::META_KEY, (string) $reference );
		self::save_meta( $order );

		return $reference;
	}

	/**
	 * The reference stored on the order, if any.
	 *
	 * @param WC_Order $order The order.
	 * @return int|null
	 */
	public static function get( WC_Order $order ) {
		return self::parse( $order->get_meta( self::META_KEY, true ) );
	}

	/**
	 * Drop the order's reference. The caller saves the order.
	 *
	 * @param WC_Order $order The order.
	 * @return bool Whether it had one.
	 */
	public static function forget( $order ) {
		if ( ! $order instanceof WC_Order || null === self::get( $order ) ) {
			return false;
		}
		$order->delete_meta_data( self::META_KEY );

		return true;
	}

	/**
	 * Add the eraser that removes references from a shopper's orders.
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		if ( ! is_array( $erasers ) || ! function_exists( 'wc_get_orders' ) ) {
			return $erasers;
		}
		$erasers['woocommerce-analytics-order-reference'] = array(
			'eraser_friendly_name' => __( 'WooCommerce Analytics order references', 'woocommerce-analytics' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Remove the references from one page of a shopper's orders.
	 *
	 * Runs whether or not the store removes personal data from orders, since the reference is
	 * what ties the shopper's events in WooCommerce Analytics to the order.
	 *
	 * @param string $email_address The shopper's email address.
	 * @param int    $page          Page, from 1.
	 * @return array Eraser response.
	 */
	public static function erase( $email_address, $page = 1 ) {
		$response = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		if ( ! function_exists( 'wc_get_orders' ) || ! is_string( $email_address ) || '' === $email_address ) {
			return $response;
		}

		$customers = array( $email_address );
		$user      = get_user_by( 'email', $email_address );
		if ( $user instanceof \WP_User ) {
			$customers[] = (int) $user->ID;
		}

		$orders = wc_get_orders(
			array(
				'limit'    => self::ERASER_BATCH_SIZE,
				'page'     => max( 1, (int) $page ),
				'customer' => $customers,
			)
		);
		$orders = is_array( $orders ) ? $orders : array();

		foreach ( $orders as $order ) {
			if ( self::forget( $order ) ) {
				self::save_erasure( $order );
				$response['items_removed'] = true;
			}
		}
		if ( $response['items_removed'] ) {
			$response['messages'][] = __( 'Removed WooCommerce Analytics order references.', 'woocommerce-analytics' );
		}
		$response['done'] = count( $orders ) < self::ERASER_BATCH_SIZE;

		return $response;
	}

	/**
	 * Save an order whose reference was erased. With posts authoritative and HPOS sync on, only a full
	 * save syncs a meta deletion to the orders table; saving the meta alone would leave it there.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function save_erasure( WC_Order $order ) {
		$posts_sync_to_orders_table = class_exists( OrderUtil::class )
			&& ! OrderUtil::custom_orders_table_usage_is_enabled()
			&& 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled' );

		if ( $posts_sync_to_orders_table ) {
			$order->save();
			return;
		}
		self::save_meta( $order );
	}

	/**
	 * Save the order's meta only, so its modified date and update hooks are left alone.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function save_meta( WC_Order $order ) {
		if ( $order->get_id() <= 0 ) {
			return;
		}
		add_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', '__return_false' );
		try {
			$order->save_meta_data();
		} finally {
			remove_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', '__return_false' );
		}
	}

	/**
	 * A stored or passed-in reference as a positive integer, or null.
	 *
	 * @param mixed $value The value.
	 * @return int|null
	 */
	private static function parse( $value ) {
		if ( is_string( $value ) && ctype_digit( $value ) ) {
			$value = (int) $value;
		}

		return is_int( $value ) && $value > 0 && $value <= self::MAX ? $value : null;
	}
}
