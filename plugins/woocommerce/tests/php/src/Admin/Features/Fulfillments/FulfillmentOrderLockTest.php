<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\Features\Fulfillments;

use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentOrderLock;
use WC_Unit_Test_Case;

/**
 * Tests for the FulfillmentOrderLock class.
 */
class FulfillmentOrderLockTest extends WC_Unit_Test_Case {

	/**
	 * Order ID the tests lock. No order is needed: the lock only names the order.
	 */
	private const ORDER_ID = 4242;

	/**
	 * Read the lock row of the test order.
	 *
	 * @return string|null Null when there is no lock row.
	 */
	private function lock_row_value(): ?string {
		global $wpdb;
		return $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'woocommerce_fulfillment_order_lock_' . self::ORDER_ID )
		);
	}

	/**
	 * Write the lock row of the test order, as another request holding the lock would.
	 *
	 * @param string $value Lock value.
	 */
	private function set_lock_row( string $value ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
				'woocommerce_fulfillment_order_lock_' . self::ORDER_ID,
				$value
			)
		);
	}

	/**
	 * @testdox acquire() writes a lock row the holder can check and release, and release() removes it.
	 */
	public function test_acquire_then_release_leaves_no_row(): void {
		$lock = FulfillmentOrderLock::acquire( self::ORDER_ID );

		$this->assertIsArray( $lock );
		$this->assertSame( $lock['value'], $this->lock_row_value(), 'The row holds the value of this lock' );
		$this->assertMatchesRegularExpression( '/^\d+:[0-9a-f-]{36}$/', $lock['value'], 'The value is the expiry and a random token' );
		$this->assertTrue( FulfillmentOrderLock::holds( $lock ) );

		FulfillmentOrderLock::release( $lock );

		$this->assertNull( $this->lock_row_value() );
		$this->assertFalse( FulfillmentOrderLock::holds( $lock ) );
	}

	/**
	 * @testdox A second acquire() while the lock is held waits a short, bounded time and then reports the lock as held.
	 */
	public function test_second_acquire_while_held_reports_held(): void {
		$first = FulfillmentOrderLock::acquire( self::ORDER_ID );
		$start = microtime( true );

		$second = FulfillmentOrderLock::acquire( self::ORDER_ID );

		$waited = microtime( true ) - $start;
		$this->assertNull( $second, 'Null means another request holds the lock' );
		$this->assertGreaterThan( 0.5, $waited, 'acquire() retries before it gives up' );
		$this->assertLessThan( 3, $waited, 'The wait is bounded' );
		$this->assertTrue( FulfillmentOrderLock::holds( $first ), 'The first holder keeps the lock' );
		$this->assertSame( $first['value'], $this->lock_row_value() );
	}

	/**
	 * @testdox An expired lock is taken over, and the old holder can neither check nor release the new holder's lock.
	 */
	public function test_expired_lock_is_taken_over(): void {
		global $wpdb;
		$old_value = ( time() - 10 ) . ':00000000-0000-4000-8000-000000000000';
		$this->set_lock_row( $old_value );
		$old_lock = array(
			'table' => $wpdb->options,
			'name'  => 'woocommerce_fulfillment_order_lock_' . self::ORDER_ID,
			'value' => $old_value,
		);

		$lock = FulfillmentOrderLock::acquire( self::ORDER_ID );

		$this->assertIsArray( $lock, 'An expired lock is taken over' );
		$this->assertNotSame( $old_value, $lock['value'] );
		$this->assertFalse( FulfillmentOrderLock::holds( $old_lock ), 'The old holder sees that it lost the lock' );

		FulfillmentOrderLock::release( $old_lock );

		$this->assertSame( $lock['value'], $this->lock_row_value(), 'A release with the old value does not remove the new lock' );
		$this->assertTrue( FulfillmentOrderLock::holds( $lock ) );
	}

	/**
	 * @testdox A database error while taking the lock is reported as false, not as a lock held by someone else.
	 */
	public function test_database_error_is_reported_as_an_error(): void {
		global $wpdb;
		add_filter(
			'query',
			function ( $query ) {
				return false !== strpos( $query, 'woocommerce_fulfillment_order_lock_' ) ? 'SELECT 1 FROM wc_no_such_table' : $query;
			}
		);
		$suppressed = $wpdb->suppress_errors( true );

		$lock = FulfillmentOrderLock::acquire( self::ORDER_ID );

		$wpdb->suppress_errors( $suppressed );
		$this->assertFalse( $lock );
	}

	/**
	 * @testdox A database error while reading a lock row that exists is reported as false, not as a held lock.
	 */
	public function test_failed_read_of_a_held_lock_is_reported_as_an_error(): void {
		global $wpdb;
		$this->set_lock_row( ( time() + 60 ) . ':00000000-0000-4000-8000-000000000000' );
		add_filter(
			'query',
			function ( $query ) {
				$is_lock_read = 0 === strpos( $query, 'SELECT' ) && false !== strpos( $query, 'woocommerce_fulfillment_order_lock_' );
				return $is_lock_read ? 'SELECT 1 FROM wc_no_such_table' : $query;
			}
		);
		$suppressed = $wpdb->suppress_errors( true );

		$lock = FulfillmentOrderLock::acquire( self::ORDER_ID );

		$wpdb->suppress_errors( $suppressed );
		$this->assertFalse( $lock );
	}

	/**
	 * @testdox The lock is checked and released in the options table it was taken in, whatever table a callback leaves switched in.
	 */
	public function test_lock_is_released_in_the_table_it_was_taken_in(): void {
		global $wpdb;
		$lock          = FulfillmentOrderLock::acquire( self::ORDER_ID );
		$options_table = $wpdb->options;
		$wpdb->options = $wpdb->prefix . 'options_of_another_site';

		$holds = FulfillmentOrderLock::holds( $lock );
		FulfillmentOrderLock::release( $lock );

		$wpdb->options = $options_table;
		$this->assertTrue( $holds );
		$this->assertNull( $this->lock_row_value() );
	}
}
