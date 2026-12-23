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
 * Two imports that check the fulfillments of an order and then write one can both pass
 * the check. A caller takes this lock before the check and releases it after the write.
 * The value is an expiry and a random token, so only the holder can check or release it,
 * even after another import took an expired lock over. A caller that reads the order again
 * under the lock relies on the database connection reading its own site's writes, as core's
 * other option-row locks do. The methods are static because the importer is built with `new`
 * and the held locks are tracked once per PHP process for the release on shutdown.
 *
 * @internal
 *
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
	 * A holder keeps the lock for one save and it is also released on shutdown, so a row is only
	 * left behind by a killed PHP process or a release that failed. An expired row is not removed:
	 * the next acquire() for the order replaces it. This is set well above the time one save takes.
	 */
	private const TTL = 2 * MINUTE_IN_SECONDS;

	/**
	 * Seconds that must be left before the lock expires for holds() to report it as held.
	 *
	 * The caller writes right after holds() returns. Without this margin a holder that checks
	 * just before the expiry could still be writing after another import took the lock over.
	 */
	private const HOLD_MARGIN = 10;

	/**
	 * Times acquire() tries to take a lock that another import holds before it gives up.
	 */
	private const ATTEMPTS = 5;

	/**
	 * Microseconds acquire() waits between two attempts, so it waits about one second in all.
	 *
	 * @var int
	 */
	private static int $retry_delay = 250000;

	/**
	 * Locks taken by this PHP process and not released yet, keyed by lock value.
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
	 * Lock the fulfillments of an order, waiting a short time while another import holds the lock.
	 *
	 * The lock remembers the options table it was taken in, so a callback that leaves another
	 * site switched in cannot make holds() or release() look at the wrong site.
	 *
	 * @since 11.5.0
	 *
	 * @param int $order_id Order ID.
	 * @return array|false|null The lock to check and release, null while another import holds it, or false on a database error.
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
			usleep( self::$retry_delay );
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
				static function (): void {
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
	 * Whether this lock is still held: its row still has the lock's value and at least
	 * HOLD_MARGIN seconds are left before the lock expires.
	 *
	 * A lock this process did not take, or already released, is not held. A lock close to its
	 * expiry is not held either, so the caller has time to write before another import can take it over.
	 *
	 * @since 11.5.0
	 *
	 * @param array $lock Lock acquire() returned.
	 * @return bool|null True while this lock is held, false once it was released, taken over, expired or close to its expiry, or null when the row cannot be read.
	 *
	 * @phpstan-param array{table:string, name:string, value:string} $lock
	 */
	public static function holds( array $lock ): ?bool {
		global $wpdb;

		$held = self::$held[ $lock['value'] ] ?? null;
		if ( null === $held ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table is $wpdb->options as it was when the lock was taken.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$held['table']} WHERE option_name = %s", $held['name'] ) );
		if ( null === $value && '' !== $wpdb->last_error ) {
			return null;
		}
		// A holder that runs past its expiry can be taken over by the next acquire(), so some time must be left for the write.
		return $value === $held['value'] && (int) $held['value'] >= time() + self::HOLD_MARGIN;
	}

	/**
	 * Release a lock, unless another import took it over after it expired.
	 *
	 * A release whose query fails keeps the lock, so the release on shutdown tries again.
	 *
	 * @since 11.5.0
	 *
	 * @param array $lock Lock acquire() returned.
	 * @return bool True when the lock row was still this lock's and was removed, false otherwise.
	 *
	 * @phpstan-param array{table:string, name:string, value:string} $lock
	 */
	public static function release( array $lock ): bool {
		global $wpdb;

		$held = self::$held[ $lock['value'] ] ?? null;
		if ( null === $held ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table is $wpdb->options as it was when the lock was taken.
		$released = $wpdb->query( $wpdb->prepare( "DELETE FROM {$held['table']} WHERE option_name = %s AND option_value = %s", $held['name'], $held['value'] ) );
		if ( false === $released ) {
			wc_get_logger()->warning(
				sprintf( 'The fulfillments order lock %s could not be released and blocks that order until it expires.', $held['name'] ),
				array( 'source' => 'fulfillments' )
			);
			return false;
		}
		unset( self::$held[ $held['value'] ] );
		return $released > 0;
	}

	/**
	 * Try once to take the lock row, taking over a lock that has expired.
	 *
	 * @param string $table Options table.
	 * @param string $name  Option name of the lock.
	 * @param string $value Value of the new lock.
	 * @return bool|null True when the lock was taken, null while another import holds it, or false on a database error.
	 */
	private static function try_take( string $table, string $name, string $value ): ?bool {
		global $wpdb;

		// The table name in the lock queries is $wpdb->options as it was when the lock was taken.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// INSERT IGNORE affects no rows while another import holds the lock, so contention is not logged as a DB error.
		$inserted = $wpdb->query(
			$wpdb->prepare( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value )
		);
		if ( 0 !== $inserted ) {
			return false !== $inserted;
		}

		// get_row() tells a row that is gone from a row with an empty value; get_var() returns null for both.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s", $name ) );
		if ( '' !== $wpdb->last_error ) {
			return false;
		}
		if ( null === $row ) {
			// The holder released the lock after the insert found its row, so the order is free: insert once more.
			$inserted = $wpdb->query(
				$wpdb->prepare( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value )
			);
			if ( false === $inserted ) {
				return false;
			}
			return $inserted > 0 ? true : null;
		}

		// The value starts with its expiry. A value without one cannot belong to a live holder, so it counts as expired.
		$current = (string) $row->option_value;
		if ( 1 === preg_match( '/^\d+/', $current, $expiry ) && (int) $expiry[0] >= time() ) {
			return null;
		}

		// Only the value that was read is replaced, so two imports cannot both take over the same expired lock.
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
