<?php
/**
 * OrderRefundLock class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Locks the refunds of one order with an option row, as WC_Install::create_lock() does, taking over a stale lock.
 * The atomic queries keep two refund calls from both passing the duplicate and amount checks.
 */
class OrderRefundLock {

	/**
	 * Option that locks the refunds of one order, followed by the order ID.
	 */
	private const OPTION_PREFIX = 'woocommerce_ability_order_refund_lock_';

	/**
	 * Seconds after which a lock is stale, longer than a gateway call takes, so a crashed request cannot block the order.
	 */
	private const TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Take the lock of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return string|false|null The lock value to release it with, null when another call holds the lock, or false on a database error.
	 */
	public function lock( int $order_id ) {
		global $wpdb;

		$name    = self::OPTION_PREFIX . $order_id;
		$expires = time() + self::TTL;

		// INSERT IGNORE affects no rows while another call holds the lock, so contention is not logged as a DB error.
		$locked = $wpdb->query(
			$wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')", $name, $expires )
		);
		if ( 0 === $locked ) {
			$locked = $wpdb->query(
				$wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND option_value < %d", $expires, $name, time() )
			);
		}
		if ( false === $locked ) {
			return false;
		}

		return $locked ? (string) $expires : null;
	}

	/**
	 * Whether the lock row of the order still holds the value of this call.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $lock     Value that lock() returned.
	 * @return bool|null Null on a database error.
	 */
	public function holds( int $order_id, string $lock ): ?bool {
		global $wpdb;

		$value = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_PREFIX . $order_id )
		);
		if ( null === $value && '' !== $wpdb->last_error ) {
			return null;
		}

		return $value === $lock;
	}

	/**
	 * Release the lock of an order, unless another call took it over as stale.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $lock     Value that lock() returned.
	 */
	public function unlock( int $order_id, string $lock ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::OPTION_PREFIX . $order_id, $lock )
		);
	}
}
