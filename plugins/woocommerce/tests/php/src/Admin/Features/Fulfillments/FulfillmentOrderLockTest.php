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
	 * Locks the test took, released in tearDown.
	 *
	 * @var array<int, array{table:string, name:string, value:string}>
	 */
	private array $locks = array();

	/**
	 * Release the locks the test took, so none stays in the lock class for later tests.
	 */
	public function tearDown(): void {
		try {
			foreach ( $this->locks as $lock ) {
				FulfillmentOrderLock::release( $lock );
			}
			$this->locks = array();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * Take the lock of the test order and remember it for tearDown.
	 *
	 * @return array|false|null What acquire() returned.
	 */
	private function acquire() {
		$lock = FulfillmentOrderLock::acquire( self::ORDER_ID );
		if ( is_array( $lock ) ) {
			$this->locks[] = $lock;
		}
		return $lock;
	}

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
		$lock = $this->acquire();

		$this->assertIsArray( $lock );
		$this->assertSame( $lock['value'], $this->lock_row_value(), 'The row holds the value of this lock' );
		$this->assertMatchesRegularExpression( '/^\d+:[0-9a-f-]{36}$/', $lock['value'], 'The value is the expiry and a random token' );
		$this->assertTrue( FulfillmentOrderLock::holds( $lock ) );

		FulfillmentOrderLock::release( $lock );

		$this->assertNull( $this->lock_row_value() );
		$this->assertFalse( FulfillmentOrderLock::holds( $lock ), 'A released lock is reported as not held, not as a read error' );
	}

	/**
	 * @testdox A second acquire() while the lock is held waits a short, bounded time and then reports the lock as held.
	 */
	public function test_second_acquire_while_held_reports_held(): void {
		$first = $this->acquire();
		$start = microtime( true );

		$second = $this->acquire();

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

		$lock = $this->acquire();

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

		$lock = $this->acquire();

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

		$lock = $this->acquire();

		$wpdb->suppress_errors( $suppressed );
		$this->assertFalse( $lock );
	}

	/**
	 * @testdox The lock is checked and released in the options table it was taken in, whatever table a callback leaves switched in.
	 */
	public function test_lock_is_released_in_the_table_it_was_taken_in(): void {
		global $wpdb;
		$lock          = $this->acquire();
		$options_table = $wpdb->options;
		$wpdb->options = $wpdb->prefix . 'options_of_another_site';

		$holds = FulfillmentOrderLock::holds( $lock );
		FulfillmentOrderLock::release( $lock );

		$wpdb->options = $options_table;
		$this->assertTrue( $holds );
		$this->assertNull( $this->lock_row_value() );
	}

	/**
	 * @testdox holds() returns null when the lock row cannot be read, so a database error is not reported as a lost lock.
	 */
	public function test_holds_returns_null_when_the_read_fails(): void {
		global $wpdb;
		$lock = $this->acquire();
		add_filter(
			'query',
			function ( $query ) {
				$is_lock_read = 0 === strpos( $query, 'SELECT' ) && false !== strpos( $query, 'woocommerce_fulfillment_order_lock_' );
				return $is_lock_read ? 'SELECT 1 FROM wc_no_such_table' : $query;
			}
		);
		$suppressed = $wpdb->suppress_errors( true );

		$holds = FulfillmentOrderLock::holds( $lock );

		$wpdb->suppress_errors( $suppressed );
		$this->assertNull( $holds );
	}

	/**
	 * @testdox A lock released between the insert and the read is taken at once, without waiting for another attempt.
	 */
	public function test_lock_released_between_insert_and_read_is_taken_at_once(): void {
		global $wpdb;
		$this->set_lock_row( ( time() + 60 ) . ':00000000-0000-4000-8000-000000000000' );
		$released = false;
		// The holder releases its lock right after this request's insert found the row.
		add_filter(
			'query',
			function ( $query ) use ( $wpdb, &$released ) {
				if ( ! $released && 0 === strpos( $query, 'SELECT' ) && false !== strpos( $query, 'woocommerce_fulfillment_order_lock_' ) ) {
					$released = true;
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", 'woocommerce_fulfillment_order_lock_' . self::ORDER_ID ) );
				}
				return $query;
			}
		);
		$start = microtime( true );

		$lock = $this->acquire();

		$this->assertTrue( $released, 'The row was released between the insert and the read' );
		$this->assertIsArray( $lock, 'A free order is not reported as busy' );
		$this->assertLessThan( 0.2, microtime( true ) - $start, 'The lock is taken without waiting for the next attempt' );
		$this->assertSame( $lock['value'], $this->lock_row_value() );
	}

	/**
	 * @testdox An expired lock that another request takes over first is not taken over a second time.
	 */
	public function test_expired_lock_taken_over_by_another_request_first_is_left_alone(): void {
		global $wpdb;
		$this->set_lock_row( ( time() - 10 ) . ':00000000-0000-4000-8000-000000000000' );
		$other    = ( time() + 60 ) . ':11111111-1111-4111-8111-111111111111';
		$replaced = false;
		// Another request swaps in its own value just before this request's takeover runs.
		add_filter(
			'query',
			function ( $query ) use ( $other, &$replaced ) {
				if ( ! $replaced && 0 === strpos( $query, 'UPDATE' ) && false !== strpos( $query, 'woocommerce_fulfillment_order_lock_' ) ) {
					$replaced = true;
					$this->set_lock_row( $other );
				}
				return $query;
			}
		);

		$lock = $this->acquire();

		$this->assertTrue( $replaced, 'The takeover was attempted' );
		$this->assertNull( $lock, 'The lock the other request took is held, not taken again' );
		$this->assertSame( $other, $this->lock_row_value(), 'The value of the other request is kept' );
	}
}
