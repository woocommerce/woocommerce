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
	 * Woo Ads overwrites `order_id` with its own reference, so on its stores the events carry this one.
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
	 * The order a reference names, if any.
	 *
	 * @param int|string $reference The reference.
	 * @return WC_Order|null
	 */
	public static function find( $reference ) {
		$orders = self::find_many( array( $reference ) );

		return empty( $orders ) ? null : reset( $orders );
	}

	/**
	 * The orders a list of references names, keyed by reference. Unknown references are left out.
	 *
	 * Also matches Woo Ads' reference, the value its stores send in place of the package's.
	 *
	 * @param array $references References.
	 * @return array<int, WC_Order>
	 */
	public static function find_many( array $references ) {
		$references = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'parse' ), $references ) ) ) );
		if ( empty( $references ) || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$meta_query = array(
			'key'         => array( self::META_KEY, self::WOO_ADS_META_KEY ),
			'compare_key' => 'IN',
			'value'       => array_map( 'strval', $references ),
			'compare'     => 'IN',
		);
		$args       = array(
			'limit'  => count( $references ),
			'type'   => 'shop_order',
			'status' => 'any',
		);

		if ( class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$args['meta_query'] = array( $meta_query ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Exact values on the indexed meta_key/meta_value pair.
			$orders             = wc_get_orders( $args );
		} else {
			// The posts datastore ignores a `meta_query` argument; it has to go into the WP_Query it builds.
			$add_meta_query = static function ( $query ) use ( $meta_query ) {
				$query['meta_query']   = isset( $query['meta_query'] ) && is_array( $query['meta_query'] ) ? $query['meta_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				$query['meta_query'][] = $meta_query;
				return $query;
			};
			add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add_meta_query );
			try {
				$orders = wc_get_orders( $args );
			} finally {
				remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add_meta_query );
			}
		}

		$found = array();
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			foreach ( array( self::META_KEY, self::WOO_ADS_META_KEY ) as $key ) {
				$reference = self::parse( $order->get_meta( $key, true ) );
				if ( null !== $reference && in_array( $reference, $references, true ) ) {
					$found[ $reference ] = $order;
				}
			}
		}

		return $found;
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
		if ( is_int( $value ) ) {
			return $value > 0 && $value <= self::MAX ? $value : null;
		}
		if ( ! is_string( $value ) || ! ctype_digit( $value ) || strlen( $value ) > 16 ) {
			return null;
		}
		$reference = (int) $value;

		return $reference > 0 && $reference <= self::MAX ? $reference : null;
	}
}
