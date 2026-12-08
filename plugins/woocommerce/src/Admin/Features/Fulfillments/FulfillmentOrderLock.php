<?php
/**
 * Per-order lock for code that changes the fulfillments of an order.
 *
 * @package Automattic\WooCommerce\Admin\Features\Fulfillments
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Admin\Features\Fulfillments;

defined( 'ABSPATH' ) || exit;

/**
 * Lock the fulfillments of one order with an option row, as WC_Install::create_lock() does.
 *
 * Two requests that check the fulfillments of an order and then write one can both pass
 * the check. A caller takes this lock before the check and releases it after the write.
 * The value is an expiry and a random token, so only the holder can check or release it,
 * even after another request took an expired lock over.
 *
 * @internal
 * @since 11.5.0
 */
final class FulfillmentOrderLock {

	/**
	 * Prefix of the option row that locks an order; the order ID follows it.
	 */
	private const OPTION_PREFIX = 'woocommerce_fulfillment_order_lock_';

	/**
	 * Seconds after which a lock that was never released can be taken over.
	 *
	 * A holder keeps the lock for one save, and it is released on shutdown too, so only a
	 * killed PHP process leaves the row behind. This is set well above the time one save takes.
	 */
	private const TTL = 2 * MINUTE_IN_SECONDS;

	/**
	 * Times acquire() tries to take a lock that another request holds before it gives up.
	 */
	private const ATTEMPTS = 5;

	/**
	 * Microseconds acquire() waits between two attempts, so it waits about one second in all.
	 */
	private const RETRY_DELAY = 250000;

	/**
	 * Locks taken by this request and not released yet, keyed by lock value.
	 *
	 * @var array<string, array{table:string, name:string, value:string}>
	 */
	private static array $held = array();

	/**
	 * Whether the shutdown function that releases the held locks is registered.
	 *
	 * @var bool
	 */
	private static bool $shutdown_registered = false;

	/**
	 * Lock the fulfillments of an order, waiting a short time while another request holds the lock.
	 *
	 * The lock remembers the options table it was taken in, so a callback that leaves another
	 * site switched in cannot make holds() or release() look at the wrong site.
	 *
	 * @since 11.5.0
	 *
	 * @param int $order_id Order ID.
	 * @return array|false|null The lock to check and release, null while another request holds it, or false on a database error.
	 *
	 * @phpstan-return array{table:string, name:string, value:string}|false|null
	 */
	public static function acquire( int $order_id ) {
		global $wpdb;

		$table = $wpdb->options;
		$name  = self::OPTION_PREFIX . $order_id;
		for ( $attempt = 1; ; ++$attempt ) {
			$value = ( time() + self::TTL ) . ':' . wp_generate_uuid4();
			$taken = self::try_take( $table, $name, $value );
			if ( null !== $taken || $attempt >= self::ATTEMPTS ) {
				break;
			}
			// The holder keeps the lock for one save, so it is usually free again soon.
			usleep( self::RETRY_DELAY );
		}
		if ( true !== $taken ) {
			return $taken;
		}

		$lock = array(
			'table' => $table,
			'name'  => $name,
			'value' => $value,
		);

		self::$held[ $value ] = $lock;
		if ( ! self::$shutdown_registered ) {
			// A fatal error, a timeout or an exit() in a hook skips the caller's finally block.
			// Without this the order would stay locked until the lock expires.
			register_shutdown_function(
				static function () {
					foreach ( self::$held as $held ) {
						self::release( $held );
					}
				}
			);
			self::$shutdown_registered = true;
		}
		return $lock;
	}

	/**
	 * Whether the lock row still holds the value of this lock.
	 *
	 * @since 11.5.0
	 *
	 * @param array $lock Lock acquire() returned.
	 * @return bool|null True while this lock is held, false once it was released or taken over, or null when the row cannot be read.
	 *
	 * @phpstan-param array{table:string, name:string, value:string} $lock
	 */
	public static function holds( array $lock ): ?bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table is $wpdb->options as it was when the lock was taken.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$lock['table']} WHERE option_name = %s", $lock['name'] ) );
		if ( null === $value && '' !== $wpdb->last_error ) {
			return null;
		}
		return $value === $lock['value'];
	}

	/**
	 * Release a lock, unless another request took it over after it expired.
	 *
	 * @since 11.5.0
	 *
	 * @param array $lock Lock acquire() returned.
	 *
	 * @phpstan-param array{table:string, name:string, value:string} $lock
	 */
	public static function release( array $lock ): void {
		global $wpdb;

		unset( self::$held[ $lock['value'] ] );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table is $wpdb->options as it was when the lock was taken.
		$released = $wpdb->query( $wpdb->prepare( "DELETE FROM {$lock['table']} WHERE option_name = %s AND option_value = %s", $lock['name'], $lock['value'] ) );
		if ( false === $released ) {
			wc_get_logger()->warning(
				sprintf( 'The fulfillments order lock %s could not be released and blocks that order until it expires.', $lock['name'] ),
				array( 'source' => 'fulfillments' )
			);
		}
	}

	/**
	 * Try once to take the lock row, taking over a lock that has expired.
	 *
	 * @param string $table Options table.
	 * @param string $name  Option name of the lock.
	 * @param string $value Value of the new lock.
	 * @return bool|null True when the lock was taken, null while another request holds it, or false on a database error.
	 */
	private static function try_take( string $table, string $name, string $value ): ?bool {
		global $wpdb;

		// The table name in the lock queries is $wpdb->options as it was when the lock was taken.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// INSERT IGNORE affects no rows while another request holds the lock, so contention is not logged as a DB error.
		$inserted = $wpdb->query(
			$wpdb->prepare( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value )
		);
		if ( 0 !== $inserted ) {
			return false !== $inserted;
		}

		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s", $name ) );
		if ( '' !== $wpdb->last_error ) {
			return false;
		}
		if ( null === $current ) {
			// The holder released the lock after the insert found its row, so the order is free: insert once more.
			$inserted = $wpdb->query(
				$wpdb->prepare( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value )
			);
			if ( false === $inserted ) {
				return false;
			}
			return $inserted > 0 ? true : null;
		}
		// The value starts with its expiry.
		if ( (int) $current >= time() ) {
			return null;
		}

		// Only the value that was read is replaced, so two requests cannot both take over the same expired lock.
		$swapped = $wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $name, $current )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $swapped ) {
			return false;
		}
		return $swapped > 0 ? true : null;
	}
}
