<?php
/**
 * The random number an order is known by in WooCommerce Analytics events.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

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
	 * The order's reference, created and saved on first use. Null on 32-bit PHP, which cannot hold MAX as an int.
	 *
	 * @param WC_Order $order The order.
	 * @return int|null
	 */
	public static function for_order( WC_Order $order ) {
		if ( PHP_INT_SIZE < 8 ) {
			return null;
		}
		$reference = self::get( $order );
		if ( null !== $reference ) {
			return $reference;
		}

		$reference = wp_rand( 1, self::MAX );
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
		return self::parse( $order->get_meta( self::META_KEY, true, 'edit' ) );
	}

	/**
	 * Drop the order's reference. The caller saves the order.
	 *
	 * @param WC_Order $order The order.
	 * @return bool Whether it had one.
	 */
	public static function forget( $order ) {
		if ( ! $order instanceof WC_Order || ! $order->meta_exists( self::META_KEY ) ) {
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
		return self::erase_from_orders(
			$email_address,
			$page,
			static function ( $order ) {
				return self::forget( $order ) ? array( $order ) : array();
			},
			__( 'Removed WooCommerce Analytics order references.', 'woocommerce-analytics' )
		);
	}

	/**
	 * Run a privacy eraser over one page of a shopper's orders, saving each order or refund the callback changed.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @param string   $email_address The shopper's email address.
	 * @param int      $page          Page, from 1.
	 * @param callable $forget        Removes the data from an order without saving; returns the order and refunds it changed.
	 * @param string   $removed       Message for when any order changed.
	 * @return array Eraser response.
	 */
	public static function erase_from_orders( $email_address, $page, callable $forget, $removed ) {
		$response = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
		);

		$orders = self::orders_to_erase( $email_address, $page );
		foreach ( $orders as $order ) {
			$changed = (array) $forget( $order );
			if ( array() === $changed ) {
				continue;
			}
			$failed = false;
			foreach ( $changed as $object ) {
				// A full save bumps the modified date, so HPOS sync and storage switches see the removal.
				$object->save();
				// save() logs and swallows its exceptions. Only WooCommerce 11.2.2+ keeps the last one, so older versions report a failed save as removed.
				if ( is_callable( array( $object, 'get_last_save_error' ) ) && null !== $object->get_last_save_error() ) {
					$failed = true;
				}
			}
			if ( ! $failed ) {
				$response['items_removed'] = true;
				continue;
			}
			$response['items_retained'] = true;
			$response['messages'][]     = sprintf(
				/* translators: %s: order number. */
				__( 'Could not remove WooCommerce Analytics data from order %s.', 'woocommerce-analytics' ),
				$order->get_order_number()
			);
		}
		if ( $response['items_removed'] ) {
			$response['messages'][] = $removed;
		}
		$response['done'] = count( $orders ) < self::ERASER_BATCH_SIZE;

		return $response;
	}

	/**
	 * One page of a shopper's orders, by email and account, in any status including trash, for a privacy eraser.
	 *
	 * @param string $email_address The shopper's email address.
	 * @param int    $page          Page, from 1.
	 * @return WC_Order[]
	 */
	private static function orders_to_erase( $email_address, $page ) {
		if ( ! function_exists( 'wc_get_orders' ) || ! is_string( $email_address ) || '' === $email_address ) {
			return array();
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
				'status'   => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
			)
		);

		return is_array( $orders ) ? $orders : array();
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
		// Its own closure, so removing it cannot drop another plugin's identical `__return_false`.
		$skip_full_save = static function () {
			return false;
		};
		add_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', $skip_full_save );
		try {
			$order->save_meta_data();
		} finally {
			remove_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', $skip_full_save );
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
