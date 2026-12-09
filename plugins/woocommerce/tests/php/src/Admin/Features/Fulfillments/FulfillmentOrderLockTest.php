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
	 * Option name of the lock of the test order.
	 */
	private const LOCK_NAME = 'woocommerce_fulfillment_order_lock_4242';

	/**
	 * A token for lock values that another import holds.
	 */
	private const OTHER_TOKEN = '00000000-0000-4000-8000-000000000000';

	/**
	 * Locks the test took, released in tearDown.
	 *
	 * @var array<int, array{table:string, name:string, value:string}>
	 */
	private array $locks = array();

	/**
	 * Lock statements seen by the query filter of count_lock_statements(), by verb.
	 *
	 * @var array<string, int>
	 */
	private array $statements = array();

	/**
	 * Retry delay of the lock class before the test, put back in tearDown.
	 *
	 * @var int
	 */
	private int $retry_delay;

	/**
	 * Make acquire() retry without waiting, so a test of a held lock does not sleep.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->retry_delay = $this->retry_delay_property()->getValue();
		$this->retry_delay_property()->setValue( null, 0 );
	}

	/**
	 * Release the locks the test took and put the retry delay back.
	 */
	public function tearDown(): void {
		try {
			foreach ( $this->locks as $lock ) {
				FulfillmentOrderLock::release( $lock );
			}
			$this->locks = array();
			$this->retry_delay_property()->setValue( null, $this->retry_delay );
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * The private static property that holds the retry delay of the lock class.
	 *
	 * @return \ReflectionProperty
	 */
	private function retry_delay_property(): \ReflectionProperty {
		$property = new \ReflectionProperty( FulfillmentOrderLock::class, 'retry_delay' );
		$property->setAccessible( true );
		return $property;
	}

	/**
	 * Take the lock of the test order and remember it for tearDown.
	 *
	 * @param int $order_id Order ID.
	 * @return array|false|null What acquire() returned.
	 */
	private function acquire( int $order_id = self::ORDER_ID ) {
		$lock = FulfillmentOrderLock::acquire( $order_id );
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
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_NAME )
		);
	}

	/**
	 * Write the lock row of the test order, as another import holding the lock would.
	 *
	 * @param string $value Lock value.
	 */
	private function set_lock_row( string $value ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
				self::LOCK_NAME,
				$value
			)
		);
	}

	/**
	 * Delete the lock row of the test order, as a holder that releases its lock would.
	 */
	private function delete_lock_row(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_NAME ) );
	}

	/**
	 * Whether a query is a statement of the lock class on the test order's lock row.
	 *
	 * @param string $query SQL query.
	 * @param string $verb  First word of the statement.
	 * @return bool
	 */
	private static function is_lock_statement( string $query, string $verb ): bool {
		return 0 === strpos( $query, $verb ) && false !== strpos( $query, self::LOCK_NAME );
	}

	/**
	 * Count the statements the lock class sends for the test order, by verb.
	 *
	 * Registered first, so a query filter a test adds later sees the counted statement.
	 */
	private function count_lock_statements(): void {
		$this->statements = array(
			'INSERT' => 0,
			'SELECT' => 0,
			'UPDATE' => 0,
			'DELETE' => 0,
		);
		add_filter(
			'query',
			function ( $query ) {
				foreach ( array_keys( $this->statements ) as $verb ) {
					if ( self::is_lock_statement( $query, $verb ) ) {
						++$this->statements[ $verb ];
					}
				}
				return $query;
			},
			1
		);
	}

	/**
	 * Run a callback with database errors suppressed, putting the setting back afterwards.
	 *
	 * @param callable $callback Callback.
	 * @return mixed What the callback returned.
	 */
	private function without_db_errors( callable $callback ) {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			return $callback();
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * @testdox The lock waits five attempts 250 milliseconds apart and expires after two minutes.
	 */
	public function test_retry_and_expiry_defaults(): void {
		$class = new \ReflectionClass( FulfillmentOrderLock::class );

		$this->assertSame( 5, $class->getConstant( 'ATTEMPTS' ) );
		// setUp() keeps the delay it found before setting it to 0; every test class that changes it puts it back.
		$this->assertSame( 250000, $this->retry_delay, 'The retry delay outside tests' );
		$this->assertSame( 2 * MINUTE_IN_SECONDS, $class->getConstant( 'TTL' ) );
	}

	/**
	 * @testdox acquire() writes a lock row with an expiry two minutes ahead, the holder can check and release it, and release() removes it.
	 */
	public function test_acquire_then_release_leaves_no_row(): void {
		$lock = $this->acquire();

		$this->assertIsArray( $lock );
		$this->assertSame( $lock['value'], $this->lock_row_value(), 'The row holds the value of this lock' );
		$this->assertMatchesRegularExpression( '/^\d+:[0-9a-f-]{36}$/', $lock['value'], 'The value is the expiry and a random token' );
		$this->assertEqualsWithDelta( time() + 2 * MINUTE_IN_SECONDS, (int) $lock['value'], 1, 'The lock expires two minutes after it is taken' );
		$this->assertTrue( FulfillmentOrderLock::holds( $lock ) );

		$this->assertTrue( FulfillmentOrderLock::release( $lock ), 'The release removed the row of this lock' );

		$this->assertNull( $this->lock_row_value() );
		$this->assertFalse( FulfillmentOrderLock::holds( $lock ), 'A released lock is reported as not held, not as a read error' );
		$this->assertFalse( FulfillmentOrderLock::release( $lock ), 'A second release removes nothing' );
	}

	/**
	 * @testdox The locks of two orders carry different tokens.
	 */
	public function test_locks_of_two_orders_carry_different_tokens(): void {
		$first  = $this->acquire();
		$second = $this->acquire( self::ORDER_ID + 1 );

		$this->assertNotSame( explode( ':', $first['value'] )[1], explode( ':', $second['value'] )[1] );
	}

	/**
	 * @testdox A second acquire() while the lock is held tries five times and then reports the lock as held.
	 */
	public function test_second_acquire_while_held_reports_held(): void {
		$first = $this->acquire();
		$this->count_lock_statements();

		$second = $this->acquire();

		$this->assertNull( $second, 'Null means another import holds the lock' );
		$this->assertSame( 5, $this->statements['INSERT'], 'One insert per attempt' );
		$this->assertSame( 5, $this->statements['SELECT'], 'One read per attempt' );
		$this->assertTrue( FulfillmentOrderLock::holds( $first ), 'The first holder keeps the lock' );
		$this->assertSame( $first['value'], $this->lock_row_value() );
	}

	/**
	 * @testdox acquire() takes the lock on a later attempt when the holder releases it during the wait.
	 */
	public function test_acquire_succeeds_on_a_later_attempt_after_the_holder_releases(): void {
		$this->set_lock_row( ( time() + 60 ) . ':' . self::OTHER_TOKEN );
		$this->count_lock_statements();
		add_filter(
			'query',
			function ( $query ) {
				if ( 2 === $this->statements['INSERT'] && self::is_lock_statement( $query, 'INSERT' ) ) {
					$this->delete_lock_row();
				}
				return $query;
			}
		);

		$lock = $this->acquire();

		$this->assertIsArray( $lock );
		$this->assertSame( 2, $this->statements['INSERT'], 'Taken by the insert of the second attempt' );
		$this->assertSame( $lock['value'], $this->lock_row_value() );
	}

	/**
	 * @testdox An expired lock is taken over.
	 */
	public function test_expired_lock_is_taken_over(): void {
		$old_value = ( time() - 10 ) . ':' . self::OTHER_TOKEN;
		$this->set_lock_row( $old_value );

		$lock = $this->acquire();

		$this->assertIsArray( $lock, 'An expired lock is taken over' );
		$this->assertNotSame( $old_value, $lock['value'] );
		$this->assertSame( $lock['value'], $this->lock_row_value() );
	}

	/**
	 * @testdox A lock row with an empty value or a value without an expiry is taken over, not reported as busy.
	 * @testWith [""]
	 *           ["not-a-lock"]
	 *
	 * @param string $value Value left in the lock row.
	 */
	public function test_lock_row_without_an_expiry_is_taken_over( string $value ): void {
		$this->set_lock_row( $value );

		$lock = $this->acquire();

		$this->assertIsArray( $lock );
		$this->assertSame( $lock['value'], $this->lock_row_value() );
	}

	/**
	 * @testdox A holder whose lock another import took over can neither check nor release the new lock.
	 */
	public function test_lock_taken_over_by_another_import_is_not_held(): void {
		$lock  = $this->acquire();
		$other = ( time() + 60 ) . ':' . self::OTHER_TOKEN;
		$this->set_lock_row( $other );

		$this->assertFalse( FulfillmentOrderLock::holds( $lock ) );
		$this->assertFalse( FulfillmentOrderLock::release( $lock ), 'The release finds no row of its own' );
		$this->assertSame( $other, $this->lock_row_value(), 'The lock of the other import is kept' );
	}

	/**
	 * @testdox A lock this process did not take is not held and is not released, even when its value matches the row.
	 */
	public function test_lock_not_taken_by_this_process_is_not_held(): void {
		global $wpdb;
		$value = ( time() + 60 ) . ':' . self::OTHER_TOKEN;
		$this->set_lock_row( $value );
		$lock = array(
			'table' => $wpdb->options,
			'name'  => self::LOCK_NAME,
			'value' => $value,
		);

		$this->assertFalse( FulfillmentOrderLock::holds( $lock ) );
		$this->assertFalse( FulfillmentOrderLock::release( $lock ) );
		$this->assertSame( $value, $this->lock_row_value(), 'The row is left alone' );
	}

	/**
	 * Track a lock that expires at the given time as taken by this process, and write its row.
	 *
	 * @param int $expiry Unix time at which the lock expires.
	 * @return array{table:string, name:string, value:string} The lock.
	 */
	private function track_lock_expiring_at( int $expiry ): array {
		global $wpdb;
		$value = $expiry . ':' . self::OTHER_TOKEN;
		$lock  = array(
			'table' => $wpdb->options,
			'name'  => self::LOCK_NAME,
			'value' => $value,
		);
		$held  = new \ReflectionProperty( FulfillmentOrderLock::class, 'held' );
		$held->setAccessible( true );
		$held->setValue( null, $held->getValue() + array( $value => $lock ) );
		$this->locks[] = $lock;
		$this->set_lock_row( $value );
		return $lock;
	}

	/**
	 * @testdox A lock that ran past its expiry is not held, even while nobody has taken it over yet.
	 */
	public function test_expired_lock_is_not_held(): void {
		// A lock this process took earlier and kept past its expiry.
		$lock = $this->track_lock_expiring_at( time() - 1 );

		$this->assertFalse( FulfillmentOrderLock::holds( $lock ) );
	}

	/**
	 * @testdox holds() requires a 10 second margin before the expiry.
	 */
	public function test_hold_margin_is_ten_seconds(): void {
		$class = new \ReflectionClass( FulfillmentOrderLock::class );

		$this->assertSame( 10, $class->getConstant( 'HOLD_MARGIN' ) );
	}

	/**
	 * @testdox A lock with less than the margin left before its expiry is not held, so the caller does not write while it can be taken over.
	 */
	public function test_lock_close_to_its_expiry_is_not_held(): void {
		$lock = $this->track_lock_expiring_at( time() + 5 );

		$this->assertFalse( FulfillmentOrderLock::holds( $lock ) );
		$this->assertSame( $lock['value'], $this->lock_row_value(), 'The row is still this lock, only the time left is too short' );
	}

	/**
	 * @testdox A lock with a little more than the margin left before its expiry is held.
	 */
	public function test_lock_just_above_the_margin_is_held(): void {
		// Two seconds above the margin, so a second that passes during the test does not change the result.
		$lock = $this->track_lock_expiring_at( time() + 12 );

		$this->assertTrue( FulfillmentOrderLock::holds( $lock ) );
	}

	/**
	 * @testdox A database error while taking the lock is reported as false, not as a lock another import holds.
	 */
	public function test_database_error_is_reported_as_an_error(): void {
		add_filter(
			'query',
			function ( $query ) {
				return false !== strpos( $query, self::LOCK_NAME ) ? 'SELECT 1 FROM wc_no_such_table' : $query;
			}
		);

		$lock = $this->without_db_errors( fn() => $this->acquire() );

		$this->assertFalse( $lock );
	}

	/**
	 * @testdox A database error while reading a lock row that exists is reported as false, not as a held lock.
	 */
	public function test_failed_read_of_a_held_lock_is_reported_as_an_error(): void {
		$this->set_lock_row( ( time() + 60 ) . ':' . self::OTHER_TOKEN );
		add_filter(
			'query',
			function ( $query ) {
				return self::is_lock_statement( $query, 'SELECT' ) ? 'SELECT 1 FROM wc_no_such_table' : $query;
			}
		);

		$lock = $this->without_db_errors( fn() => $this->acquire() );

		$this->assertFalse( $lock );
	}

	/**
	 * @testdox A database error on the insert that follows a release between the insert and the read is reported as false.
	 */
	public function test_failed_insert_after_a_release_is_reported_as_an_error(): void {
		$this->set_lock_row( ( time() + 60 ) . ':' . self::OTHER_TOKEN );
		$this->count_lock_statements();
		add_filter(
			'query',
			function ( $query ) {
				if ( self::is_lock_statement( $query, 'SELECT' ) ) {
					$this->delete_lock_row();
				}
				if ( 2 === $this->statements['INSERT'] && self::is_lock_statement( $query, 'INSERT' ) ) {
					return 'SELECT 1 FROM wc_no_such_table';
				}
				return $query;
			}
		);

		$lock = $this->without_db_errors( fn() => $this->acquire() );

		$this->assertFalse( $lock );
		$this->assertSame( 2, $this->statements['INSERT'], 'The error ends the attempts' );
	}

	/**
	 * @testdox A database error on the takeover of an expired lock is reported as false, not as a held lock.
	 */
	public function test_failed_takeover_is_reported_as_an_error(): void {
		$this->set_lock_row( ( time() - 10 ) . ':' . self::OTHER_TOKEN );
		$this->count_lock_statements();
		add_filter(
			'query',
			function ( $query ) {
				return self::is_lock_statement( $query, 'UPDATE' ) ? 'SELECT 1 FROM wc_no_such_table' : $query;
			}
		);

		$lock = $this->without_db_errors( fn() => $this->acquire() );

		$this->assertFalse( $lock );
		$this->assertSame( 1, $this->statements['UPDATE'], 'The error ends the attempts' );
	}

	/**
	 * @testdox A release whose query fails logs a warning and keeps the lock, so the release on shutdown tries again.
	 */
	public function test_failed_release_logs_and_keeps_the_lock(): void {
		$lock   = $this->acquire();
		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->expects( $this->once() )
			->method( 'warning' )
			->with( $this->stringContains( self::LOCK_NAME ), $this->arrayHasKey( 'source' ) );
		add_filter(
			'woocommerce_logging_class',
			function () use ( $logger ) {
				return $logger;
			}
		);
		$fail_delete = function ( $query ) {
			return self::is_lock_statement( $query, 'DELETE' ) ? 'SELECT 1 FROM wc_no_such_table' : $query;
		};
		add_filter( 'query', $fail_delete );

		$released = $this->without_db_errors( fn() => FulfillmentOrderLock::release( $lock ) );

		remove_filter( 'query', $fail_delete );
		$this->assertFalse( $released );
		$this->assertTrue( FulfillmentOrderLock::holds( $lock ), 'The lock is still tracked for the release on shutdown' );
		$this->assertTrue( FulfillmentOrderLock::release( $lock ), 'A later release removes the row' );
		$this->assertNull( $this->lock_row_value() );
	}

	/**
	 * @testdox holds() returns null when the lock row cannot be read, so a database error is not reported as a lost lock.
	 */
	public function test_holds_returns_null_when_the_read_fails(): void {
		$lock = $this->acquire();
		add_filter(
			'query',
			function ( $query ) {
				return self::is_lock_statement( $query, 'SELECT' ) ? 'SELECT 1 FROM wc_no_such_table' : $query;
			}
		);

		$holds = $this->without_db_errors( fn() => FulfillmentOrderLock::holds( $lock ) );

		$this->assertNull( $holds );
	}

	/**
	 * @testdox A lock released between the insert and the read of the last attempt is taken at once, not reported as busy.
	 */
	public function test_lock_released_between_insert_and_read_is_taken_at_once(): void {
		$this->set_lock_row( ( time() + 60 ) . ':' . self::OTHER_TOKEN );
		$this->count_lock_statements();
		// The holder keeps the lock through four attempts and releases it right after the fifth insert found its row.
		add_filter(
			'query',
			function ( $query ) {
				if ( 5 === $this->statements['SELECT'] && self::is_lock_statement( $query, 'SELECT' ) ) {
					$this->delete_lock_row();
				}
				return $query;
			}
		);

		$lock = $this->acquire();

		$this->assertIsArray( $lock, 'A free order is not reported as busy' );
		$this->assertSame( 6, $this->statements['INSERT'], 'The fifth attempt inserts again right after its read found no row' );
		$this->assertSame( 5, $this->statements['SELECT'] );
		$this->assertSame( $lock['value'], $this->lock_row_value() );
	}

	/**
	 * @testdox An expired lock that another import takes over first is not taken over a second time.
	 */
	public function test_expired_lock_taken_over_by_another_import_first_is_left_alone(): void {
		$this->set_lock_row( ( time() - 10 ) . ':' . self::OTHER_TOKEN );
		$other = ( time() + 60 ) . ':11111111-1111-4111-8111-111111111111';
		$this->count_lock_statements();
		// The other import swaps in its own value just before this import's takeover runs.
		add_filter(
			'query',
			function ( $query ) use ( $other ) {
				if ( 1 === $this->statements['UPDATE'] && self::is_lock_statement( $query, 'UPDATE' ) ) {
					$this->set_lock_row( $other );
				}
				return $query;
			}
		);

		$lock = $this->acquire();

		$this->assertSame( 1, $this->statements['UPDATE'], 'The takeover was attempted once' );
		$this->assertNull( $lock, 'The lock the other import took is held, not taken again' );
		$this->assertSame( $other, $this->lock_row_value(), 'The value of the other import is kept' );
	}

	/**
	 * @testdox The lock is checked and released in the options table it was taken in, whatever table a callback leaves switched in.
	 */
	public function test_lock_is_released_in_the_table_it_was_taken_in(): void {
		global $wpdb;
		$lock          = $this->acquire();
		$options_table = $wpdb->options;
		$wpdb->options = $wpdb->prefix . 'options_of_another_site';
		try {
			$holds    = FulfillmentOrderLock::holds( $lock );
			$released = FulfillmentOrderLock::release( $lock );
		} finally {
			$wpdb->options = $options_table;
		}

		$this->assertTrue( $holds );
		$this->assertTrue( $released );
		$this->assertNull( $this->lock_row_value() );
	}

	/**
	 * @testdox A caller cannot point holds() or release() at another table or row through the lock array.
	 */
	public function test_lock_array_cannot_redirect_the_check_or_release(): void {
		$lock     = $this->acquire();
		$redirect = array(
			'table' => 'wc_no_such_table',
			'name'  => 'another_option',
			'value' => $lock['value'],
		);

		$this->assertTrue( FulfillmentOrderLock::holds( $redirect ), 'The table and name come from the lock this process took' );
		$this->assertTrue( FulfillmentOrderLock::release( $redirect ) );
		$this->assertNull( $this->lock_row_value() );
	}
}
