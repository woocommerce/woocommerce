<?php
/**
 * Integration tests for the per-contract lock primitives in ContractRepository.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Tests\Integration\Integration\Storage;

use EngineIntegrationTestCase;
use InvalidArgumentException;
use RuntimeException;
use ReflectionProperty;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Contract;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Cycle;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Snapshot;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\ContractLockState;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\ContractRepository;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\ContractRepository
 * @covers \Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock
 */
class ContractLockTest extends EngineIntegrationTestCase {

	/**
	 * Owning extension of the fixture contracts.
	 */
	private const OWNER = 'engine-tests';

	/**
	 * The System Under Test.
	 *
	 * @var ContractRepository
	 */
	private $sut;

	public function setUp(): void {
		parent::setUp();
		$this->sut = new ContractRepository();
	}

	private function insert_contract( ?string $next_payment_gmt = '2026-06-15 00:00:00' ): int {
		return $this->insert_released(
			Contract::create(
				array(
					'extension_slug'   => self::OWNER,
					'status'           => ContractStatus::ACTIVE,
					'next_payment_gmt' => $next_payment_gmt,
				)
			)
		);
	}

	/**
	 * The raw lock columns of a contract row.
	 *
	 * @param int $id Contract id.
	 * @return array<mixed>
	 */
	private function lock_columns( int $id ): array {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT lock_token, locked_until_gmt, lock_operation FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		$this->assertIsArray( $row );

		return $row;
	}

	/**
	 * End a lock's trust window and make its local expiry estimate read as near.
	 *
	 * @param ContractLock $lock The lock.
	 */
	private function age_to_near_expiry( ContractLock $lock ): void {
		$estimate = new ReflectionProperty( ContractLockState::class, 'expires_estimate' );
		$estimate->setAccessible( true );
		$estimate->setValue( $this->lock_state( $lock ), 0.0 );
		$this->age_lock_trust( $lock );
	}

	private function acquire( int $id, string $operation = 'hold' ): ContractLock {
		$lock = $this->sut->acquire_lock( $id, self::OWNER, $operation );
		$this->assertInstanceOf( ContractLock::class, $lock );

		return $lock;
	}

	/**
	 * @testdox A lock is acquired once; a second acquire returns null while it lives.
	 */
	public function test_acquire_wins_once(): void {
		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );

		$lock = $this->acquire( $id );

		$this->assertSame( $id, $lock->get_contract_id() );
		$this->assertSame( 'hold', $lock->get_operation() );
		$this->assertNull( $this->sut->acquire_lock( $id, self::OWNER, 'cancel' ) );
		$this->assertSame( '2035-01-01 00:10:00', $this->lock_columns( $id )['locked_until_gmt'] );
		$this->assertSame(
			array(
				'exists'    => true,
				'operation' => 'hold',
			),
			$this->get_lock_holder( $id )
		);
	}

	/**
	 * @testdox An expired lock is taken over, and the old holder's row writes are then refused.
	 */
	public function test_an_expired_lock_is_taken_over(): void {
		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$old = $this->acquire( $id );

		$this->pin_db_clock( '2035-01-01 00:09:59' );
		$this->assertNull( $this->sut->acquire_lock( $id, self::OWNER, 'cancel' ), 'Still live one second before expiry.' );

		$this->pin_db_clock( '2035-01-01 00:10:00' );
		$new = $this->acquire( $id, 'cancel' );
		$this->assertSame( 'cancel', $this->get_lock_holder( $id )['operation'] );

		$contract = $this->sut->find( $id );
		$this->assertInstanceOf( Contract::class, $contract );
		$contract->set_status( ContractStatus::SUSPENDED );

		try {
			$this->sut->update_fields( $contract, array( 'status' ), $old );
			$this->fail( 'Expected the taken-over lock to be refused.' );
		} catch ( ContractLockedException $e ) {
			$this->assertSame( 'cancel', $e->get_operation() );
		}

		$this->assertTrue( $this->sut->update_fields( $contract, array( 'status' ), $new ) );
	}

	/**
	 * @testdox An acquire conditioned on a column value fails once the column moved.
	 */
	public function test_acquire_with_an_equality_condition(): void {
		$id = $this->insert_contract( '2026-06-20 00:00:00' );

		$this->assertNull( $this->sut->acquire_lock( $id, self::OWNER, 'engine_due_dispatch', array( 'next_payment_gmt' => '2026-06-15 00:00:00' ) ) );
		$this->assertNull( $this->get_lock_holder( $id )['operation'] );
		$this->assertInstanceOf( ContractLock::class, $this->sut->acquire_lock( $id, self::OWNER, 'engine_due_dispatch', array( 'next_payment_gmt' => '2026-06-20 00:00:00' ) ) );
	}

	/**
	 * @testdox A null condition matches only a NULL column.
	 */
	public function test_acquire_with_a_null_condition(): void {
		$set = $this->insert_contract( '2026-06-20 00:00:00' );
		$this->assertNull( $this->sut->acquire_lock( $set, self::OWNER, 'engine_due_dispatch', array( 'next_payment_gmt' => null ) ) );
		$this->assertNull( $this->get_lock_holder( $set )['operation'] );

		$cleared = $this->insert_contract( null );
		$this->assertInstanceOf( ContractLock::class, $this->sut->acquire_lock( $cleared, self::OWNER, 'engine_due_dispatch', array( 'next_payment_gmt' => null ) ) );
	}

	/**
	 * @testdox Every condition must hold for the lock to land.
	 */
	public function test_acquire_requires_every_condition(): void {
		$id = $this->insert_contract( '2026-06-20 00:00:00' );

		$this->assertNull(
			$this->sut->acquire_lock(
				$id,
				self::OWNER,
				'engine_due_dispatch',
				array(
					'next_payment_gmt' => '2026-06-20 00:00:00',
					'status'           => ContractStatus::SUSPENDED,
				)
			)
		);
		$this->assertNull( $this->get_lock_holder( $id )['operation'] );
		$this->assertInstanceOf(
			ContractLock::class,
			$this->sut->acquire_lock(
				$id,
				self::OWNER,
				'engine_due_dispatch',
				array(
					'next_payment_gmt' => '2026-06-20 00:00:00',
					'status'           => ContractStatus::ACTIVE,
				)
			)
		);
	}

	/**
	 * @testdox A condition on an unlisted column or with a non-scalar value throws and locks nothing.
	 */
	public function test_invalid_conditions_throw(): void {
		$id = $this->insert_contract();

		foreach ( array( array( 'lock_token' => null ), array( 'customer_id' => 1 ), array( 'status' => array( ContractStatus::ACTIVE ) ) ) as $conditions ) {
			try {
				$this->sut->acquire_lock( $id, self::OWNER, 'engine_due_dispatch', $conditions );
				$this->fail( 'Expected an invalid condition to throw.' );
			} catch ( InvalidArgumentException $e ) {
				$this->assertNull( $this->get_lock_holder( $id )['operation'] );
			}
		}
	}

	/**
	 * @testdox A contract of another extension cannot be locked, and its lock columns are untouched.
	 */
	public function test_a_foreign_contract_cannot_be_locked(): void {
		$id     = $this->insert_contract();
		$before = $this->lock_columns( $id );

		$this->assertNull( $this->sut->acquire_lock( $id, 'other-extension', 'hold' ) );
		$this->assertSame( $before, $this->lock_columns( $id ) );
		$this->assertNull( $this->sut->acquire_lock( $id, 'other-extension', 'engine_due_dispatch', array( 'next_payment_gmt' => '2026-06-15 00:00:00' ) ), 'A met condition does not lift the owner scope.' );
		$this->assertInstanceOf( ContractLock::class, $this->sut->acquire_lock( $id, self::OWNER, 'hold' ) );
	}

	/**
	 * @testdox The internal lock reads a contract of another extension as missing, also while another operation holds its lock.
	 */
	public function test_the_internal_lock_reads_a_foreign_contract_as_missing(): void {
		$id = $this->insert_contract();

		$this->assertNull( $this->sut->acquire_internal_lock( $id, 'other-extension' ) );
		$this->assertInstanceOf( ContractLock::class, $this->sut->acquire_lock( $id, self::OWNER, 'hold' ) );
		$this->assertNull( $this->sut->acquire_internal_lock( $id, 'other-extension' ), 'No ContractLockedException for a foreign row.' );

		$this->expectException( ContractLockedException::class );
		$this->sut->acquire_internal_lock( $id, self::OWNER );
	}

	/**
	 * @testdox An unknown contract cannot be locked and reads as missing.
	 */
	public function test_unknown_contract(): void {
		$this->assertNull( $this->sut->acquire_lock( 999999, self::OWNER, 'hold' ) );
		$this->assertFalse( $this->get_lock_holder( 999999 )['exists'] );
	}

	/**
	 * @testdox A failed lock holder read throws instead of reading as a missing contract.
	 */
	public function test_a_failed_lock_holder_read_throws(): void {
		$id = $this->insert_contract();

		$this->fail_next_query( '/AS live, lock_operation/' );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Failed to read the lock on contract' );
		$this->get_lock_holder( $id );
	}

	/**
	 * @testdox Operation labels must be 1-64 lowercase letters, digits, underscores or hyphens.
	 */
	public function test_operation_label_is_validated(): void {
		$id = $this->insert_contract();

		foreach ( array( '', str_repeat( 'o', 65 ), 'Hold', 'hold now', '<b>hold</b>', "hold\n", 'hôld' ) as $operation ) {
			try {
				$this->sut->acquire_lock( $id, self::OWNER, $operation );
				$this->fail( 'Expected an invalid label to be refused.' );
			} catch ( InvalidArgumentException $e ) {
				$this->assertNull( $this->get_lock_holder( $id )['operation'] );
			}
		}

		$this->assertInstanceOf( ContractLock::class, $this->sut->acquire_lock( $id, self::OWNER, str_repeat( 'o', 64 ) ) );
		$this->assertInstanceOf( ContractLock::class, $this->sut->acquire_lock( $this->insert_contract(), self::OWNER, 'renewal_retry-2' ) );
	}

	/**
	 * @testdox Release clears the token and operation and keeps the release moment; it is idempotent.
	 */
	public function test_release_records_the_release_moment(): void {
		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$lock = $this->acquire( $id );

		$this->pin_db_clock( '2035-01-01 00:02:00' );
		$lock->release();
		$lock->release();

		$this->assertSame(
			array(
				'lock_token'       => null,
				'locked_until_gmt' => '2035-01-01 00:02:00',
				'lock_operation'   => null,
			),
			$this->lock_columns( $id )
		);
		$this->assertTrue( $this->lock_state( $lock )->is_released() );
		$this->assertInstanceOf( ContractLock::class, $this->sut->acquire_lock( $id, self::OWNER, 'cancel' ), 'A released contract can be locked again at once.' );
	}

	/**
	 * @testdox Releasing a taken-over lock does not clear the new holder.
	 */
	public function test_release_is_token_guarded(): void {
		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$old = $this->acquire( $id );

		$this->pin_db_clock( '2035-01-01 00:10:00' );
		$this->acquire( $id, 'cancel' );
		$old->release();

		$holder = $this->get_lock_holder( $id );
		$this->assertNotNull( $holder['operation'] );
		$this->assertSame( 'cancel', $holder['operation'] );
	}

	/**
	 * @testdox The fence extends a lock near expiry even in the second it was acquired.
	 */
	public function test_fence_extends_in_the_acquire_second(): void {
		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$lock = $this->acquire( $id );
		$this->age_to_near_expiry( $lock );

		$this->fence_children( $lock );

		$this->assertTrue( $this->lock_state( $lock )->has_extended() );
		$this->assertSame( 'hold', $this->get_lock_holder( $id )['operation'] );
	}

	/**
	 * @testdox The fence's extend of a lost lock throws ContractLockedException.
	 */
	public function test_fence_extend_of_a_lost_lock_throws(): void {
		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$lock = $this->acquire( $id );
		$this->age_to_near_expiry( $lock );

		$this->pin_db_clock( '2035-01-01 00:10:00' );

		$this->expectException( ContractLockedException::class );
		$this->fence_children( $lock );
	}

	/**
	 * @testdox The child fence trusts a fresh lock without a query, extends once past the window, then verifies.
	 */
	public function test_fence_children_trust_extend_verify(): void {
		global $wpdb;

		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$lock = $this->acquire( $id );

		$queries = $wpdb->num_queries;
		$this->fence_children( $lock );
		$this->assertSame( $queries, $wpdb->num_queries, 'A trusted lock costs no query.' );

		$this->pin_db_clock( '2035-01-01 00:09:30' );
		$this->age_lock_trust( $lock );
		$this->fence_children( $lock );
		$this->assertTrue( $this->lock_state( $lock )->has_extended(), 'Past the window the fence extends once.' );
		$this->assertSame( '2035-01-01 00:19:30', $this->lock_columns( $id )['locked_until_gmt'] );
		$this->assertTrue( $this->lock_state( $lock )->is_trusted() );

		$this->pin_db_clock( '2035-01-01 00:15:00' );
		$this->age_lock_trust( $lock );
		$this->fence_children( $lock );
		$this->assertTrue( $this->lock_state( $lock )->is_trusted(), 'With 270 s left the verify trusts it again.' );

		$this->pin_db_clock( '2035-01-01 00:18:31' );
		$this->age_lock_trust( $lock );
		$this->expectException( ContractLockedException::class );
		$this->fence_children( $lock );
	}

	/**
	 * @testdox The child fence refuses an extended lock whose stored lock expired.
	 */
	public function test_fence_children_refuses_an_expired_lock(): void {
		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$lock = $this->acquire( $id );
		$this->age_to_near_expiry( $lock );
		$this->fence_children( $lock );
		$this->assertTrue( $this->lock_state( $lock )->has_extended() );

		$this->pin_db_clock( '2035-01-01 00:10:00' );
		$this->age_lock_trust( $lock );

		$this->expectException( ContractLockedException::class );
		$this->fence_children( $lock );
	}

	/**
	 * @testdox The child fence refuses a released lock.
	 */
	public function test_fence_children_refuses_a_released_lock(): void {
		$lock = $this->acquire( $this->insert_contract() );
		$lock->release();

		$this->expectException( ContractLockedException::class );
		$this->fence_children( $lock );
	}

	/**
	 * @testdox Past the window, a lock near expiry by the local estimate is extended without a verify read.
	 */
	public function test_fence_children_extends_a_lock_near_expiry_by_the_local_estimate(): void {
		global $wpdb;

		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$lock = $this->acquire( $id );
		$this->age_to_near_expiry( $lock );

		$this->pin_db_clock( '2035-01-01 00:08:30' );
		$queries = $wpdb->num_queries;
		$this->fence_children( $lock );

		$this->assertSame( 1, $wpdb->num_queries - $queries, 'One extend write, no verify read.' );
		$this->assertTrue( $this->lock_state( $lock )->has_extended() );
		$this->assertSame( '2035-01-01 00:18:30', $this->lock_columns( $id )['locked_until_gmt'] );
	}

	/**
	 * @testdox A lock taken over after expiry is refused on its first child write past the trust window.
	 */
	public function test_a_taken_over_lock_is_refused_on_the_first_child_write_past_the_window(): void {
		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$old = $this->acquire( $id );

		$this->pin_db_clock( '2035-01-01 00:10:00' );
		$this->acquire( $id, 'cancel' );
		$this->age_lock_trust( $old );

		try {
			$this->sut->add_meta( $id, self::OWNER, '_stale', 'x', false, $old );
			$this->fail( 'Expected the taken-over lock to be refused.' );
		} catch ( ContractLockedException $e ) {
			$this->assertSame( 'cancel', $e->get_operation() );
		}

		$this->assertSame( array(), $this->sut->get_meta( $id, '_stale' ) );
	}

	/**
	 * @testdox A lock built outside the engine repository gets a doing-it-wrong notice and is still built.
	 */
	public function test_a_lock_built_outside_the_repository_is_doing_it_wrong(): void {
		$this->setExpectedIncorrectUsage( ContractLock::class . '::__construct' );

		$lock = new ContractLock( 7, self::OWNER, 'hold', str_repeat( 'a', 32 ) );

		$this->assertSame( 7, $lock->get_contract_id() );
	}

	/**
	 * @testdox Reading a lock's state outside the engine repository gets a doing-it-wrong notice and still returns it.
	 */
	public function test_lock_state_outside_the_repository_is_doing_it_wrong(): void {
		$lock = $this->acquire( $this->insert_contract() );

		$this->setExpectedIncorrectUsage( ContractLock::class . '::get_state' );

		$this->assertFalse( $lock->get_state()->is_released() );
	}

	/**
	 * @testdox Locks the repository builds, and fenced writes that read their state, raise no notice.
	 */
	public function test_repository_locks_raise_no_notice(): void {
		$notices = 0;
		$count   = static function () use ( &$notices ): void {
			++$notices;
		};
		add_action( 'doing_it_wrong_run', $count );
		try {
			$id   = $this->insert_contract();
			$lock = $this->acquire( $id );
			$this->age_lock_trust( $lock );
			$contract = $this->sut->find( $id );
			$this->assertInstanceOf( Contract::class, $contract );
			$contract->set_status( ContractStatus::SUSPENDED );
			$this->assertTrue( $this->sut->update_fields( $contract, array( 'status' ), $lock ) );
			$this->assertIsInt( $this->sut->add_meta( $id, self::OWNER, 'note', 'x', false, $lock ) );
			$lock->release();
			$this->assertNotNull( $this->sut->insert( Contract::create( array( 'extension_slug' => self::OWNER ) ), 'checkout' ) );
		} finally {
			remove_action( 'doing_it_wrong_run', $count );
		}

		$this->assertSame( 0, $notices );
	}

	/**
	 * @testdox A lock built from a forged token cannot write child rows once its trust is checked.
	 */
	public function test_a_forged_lock_cannot_write_child_rows_past_a_verify(): void {
		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$this->acquire( $id );

		$this->setExpectedIncorrectUsage( ContractLock::class . '::__construct' );
		$forged = new ContractLock( $id, self::OWNER, 'forged', str_repeat( 'f', 32 ) );
		$this->age_lock_trust( $forged );

		try {
			$this->sut->add_meta( $id, self::OWNER, '_forged', 'x', false, $forged );
			$this->fail( 'Expected the forged lock to be refused.' );
		} catch ( ContractLockedException $e ) {
			$this->assertSame( 'hold', $e->get_operation() );
		}

		$this->assertSame( array(), $this->sut->get_meta( $id, '_forged' ) );
	}

	/**
	 * @testdox An unlocked row write the fence refuses throws, naming the internal lock that is held while the write is classified.
	 */
	public function test_a_refused_unlocked_update_throws(): void {
		$id = $this->insert_contract();
		$this->refuse_next_write( 'UPDATE `' . SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CONTRACTS ) . '` SET' );

		try {
			Contracts::update(
				$id,
				array(
					'extension_slug' => self::OWNER,
					'status'         => ContractStatus::SUSPENDED,
				)
			);
			$this->fail( 'Expected the refused write to throw.' );
		} catch ( ContractLockedException $e ) {
			$this->assertSame( 'engine_contract_update', $e->get_operation() );
		}
	}

	/**
	 * @testdox Unlocked meta writes take and release the internal lock, are refused while another operation holds the lock, and keep their missing-contract results.
	 */
	public function test_unlocked_meta_writes_use_the_internal_lock(): void {
		$id = $this->insert_contract();

		$acquires = 0;
		$count    = static function ( $query ) use ( &$acquires ) {
			if ( is_string( $query ) && 1 === preg_match( "/lock_operation = 'engine_contract_update'/", $query ) ) {
				++$acquires;
			}
			return $query;
		};
		add_filter( 'query', $count );
		try {
			$this->assertIsInt( $this->sut->add_meta( $id, self::OWNER, '_note', 'a' ) );
			$this->assertTrue( $this->sut->update_meta( $id, self::OWNER, '_note', 'b' ) );
			$this->assertFalse( $this->sut->update_meta( $id, self::OWNER, '_note', 'b' ), 'The stored value: nothing to change.' );
			$this->assertTrue( $this->sut->delete_meta( $id, self::OWNER, '_note' ) );
			$this->assertFalse( $this->sut->delete_meta( $id, self::OWNER, '_absent' ) );
		} finally {
			remove_filter( 'query', $count );
		}
		$this->assertSame( 5, $acquires, 'Each write takes the internal lock.' );
		$this->assertNull( $this->get_lock_holder( $id )['operation'], 'Each write releases it.' );

		$this->sut->add_meta( $id, self::OWNER, '_anchor', 'a' );
		$this->acquire( $id, 'renewal' );
		$writes = array(
			'add_meta'    => function () use ( $id ): void {
				$this->sut->add_meta( $id, self::OWNER, '_anchor', 'b' );
			},
			'update_meta' => function () use ( $id ): void {
				$this->sut->update_meta( $id, self::OWNER, '_anchor', 'b' );
			},
			'delete_meta' => function () use ( $id ): void {
				$this->sut->delete_meta( $id, self::OWNER, '_anchor' );
			},
		);
		foreach ( $writes as $name => $write ) {
			try {
				$write();
				$this->fail( "Expected {$name} to be refused." );
			} catch ( ContractLockedException $e ) {
				$this->assertSame( 'renewal', $e->get_operation(), "{$name} names the holder." );
			}
		}
		$this->assertSame( array( 'a' ), $this->sut->get_meta( $id, '_anchor' ) );

		$this->assertFalse( $this->sut->delete_meta( 999999, self::OWNER, '_anchor' ), 'A delete on a missing contract deletes nothing.' );
		foreach ( array( 'add_meta', 'update_meta' ) as $method ) {
			try {
				$this->sut->$method( 999999, self::OWNER, '_anchor', 'x' );
				$this->fail( "Expected {$method} on a missing contract to throw." );
			} catch ( InvalidArgumentException $e ) {
				$this->assertStringContainsString( '999999', $e->getMessage() );
			}
		}
	}

	/**
	 * @testdox Every child write fences its lock: a lock lost past the trust window is refused by meta, cycle, snapshot, item and address writes, which then change nothing.
	 */
	public function test_child_writes_refuse_a_lost_lock(): void {
		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$lock = $this->acquire( $id );
		$this->pin_db_clock( '2035-01-01 00:10:00' );
		$this->acquire( $id, 'cancel' );
		$this->age_lock_trust( $lock );

		$writes = array(
			'update_meta'       => function () use ( $id, $lock ): void {
				$this->sut->update_meta( $id, self::OWNER, '_note', 'x', null, $lock );
			},
			'delete_meta'       => function () use ( $id, $lock ): void {
				$this->sut->delete_meta( $id, self::OWNER, '_note', null, $lock );
			},
			'replace_items'     => function () use ( $id, $lock ): void {
				$this->call_private( $this->sut, 'replace_items', $id, array( array( 'item_name' => 'Changed' ) ), $lock );
			},
			'replace_addresses' => function () use ( $id, $lock ): void {
				$this->call_private( $this->sut, 'replace_addresses', $id, array( 'billing' => array( 'first_name' => 'Changed' ) ), $lock );
			},
			'append_cycle'      => function () use ( $id, $lock ): void {
				$this->sut->append_cycle(
					Cycle::create(
						array(
							'contract_id'   => $id,
							'starts_at_gmt' => '2026-07-15 00:00:00',
							'ends_at_gmt'   => '2026-08-15 00:00:00',
							'currency'      => 'USD',
						)
					),
					$lock
				);
			},
			'add_snapshot'      => function () use ( $id, $lock ): void {
				$this->sut->add_snapshot(
					Snapshot::create(
						array(
							'contract_id'    => $id,
							'type'           => SnapshotType::PLAN,
							'schema_version' => 1,
							'payload'        => array(),
						)
					),
					$lock
				);
			},
		);
		foreach ( $writes as $name => $write ) {
			try {
				$write();
				$this->fail( "Expected {$name} with a lost lock to be refused." );
			} catch ( ContractLockedException $e ) {
				$this->assertSame( 'cancel', $e->get_operation(), "{$name} names the new holder." );
			}
		}

		$stored = $this->sut->find( $id );
		$this->assertInstanceOf( Contract::class, $stored );
		$this->assertSame( array(), $stored->get_items(), 'No item row is written.' );
		$this->assertSame( array(), $stored->get_addresses(), 'No address row is written.' );
		$this->assertSame( array(), $this->sut->find_cycles( $id ), 'No cycle row is written.' );
		$this->assertSame( array(), $this->sut->find_snapshots( $id, null, 20 ), 'No snapshot row is written.' );
	}

	/**
	 * @testdox Reads expose the lock state only while the lock lives, and never the token.
	 */
	public function test_reads_expose_lock_state_not_token(): void {
		$id = $this->insert_contract();
		$this->pin_db_clock( '2035-01-01 00:00:00' );

		$unlocked = $this->sut->find( $id );
		$this->assertInstanceOf( Contract::class, $unlocked );
		$this->assertNull( $unlocked->get_lock_state() );

		$this->acquire( $id );
		$token = $this->lock_columns( $id )['lock_token'];
		$this->assertIsString( $token );

		$reads = array(
			$this->sut->find( $id ),
			$this->sut->find_summary( $id ),
			$this->sut->query( array( 'search' => (string) $id ) )[0] ?? null,
		);
		foreach ( $reads as $contract ) {
			$this->assertInstanceOf( Contract::class, $contract );
			$this->assertSame(
				array(
					'locked_until_gmt' => '2035-01-01 00:10:00',
					'operation'        => 'hold',
				),
				$contract->get_lock_state()
			);
			$this->assertStringNotContainsString( $token, print_r( $contract, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
			$this->assertStringNotContainsString( $token, (string) wp_json_encode( $contract->to_storage() ) );
		}

		$this->pin_db_clock( '2035-01-01 00:10:00' );
		$expired = $this->sut->find( $id );
		$this->assertInstanceOf( Contract::class, $expired );
		$this->assertNull( $expired->get_lock_state(), 'An expired lock reads as unlocked.' );
	}
}
