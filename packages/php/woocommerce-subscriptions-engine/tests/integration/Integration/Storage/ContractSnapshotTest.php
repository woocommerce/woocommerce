<?php
/**
 * Integration tests for the snapshot writes, links and reads on ContractRepository.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Tests\Integration\Integration\Storage;

use EngineIntegrationTestCase;
use InvalidArgumentException;
use RuntimeException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Contract;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Cycle;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Snapshot;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\ContractRepository;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\ContractRepository
 */
class ContractSnapshotTest extends EngineIntegrationTestCase {

	/**
	 * Owning extension of the fixture contracts.
	 */
	private const OWNER = 'acme-subs';

	/**
	 * Customer of the fixture contracts.
	 */
	private const CUSTOMER_ID = 41;

	/**
	 * Origin order of the fixture contracts, and order of the fixture cycles.
	 */
	private const ORDER_ID = 1001;

	/**
	 * Billing email of the fixture contracts.
	 */
	private const EMAIL = 'ada@example.com';

	/**
	 * The System Under Test.
	 *
	 * @var ContractRepository
	 */
	private $sut;

	/**
	 * A stored contract id of {@see self::OWNER}.
	 *
	 * @var int
	 */
	private $id;

	public function setUp(): void {
		parent::setUp();
		$this->sut = new ContractRepository();
		$this->id  = $this->insert_contract();
	}

	/**
	 * @testdox A $type snapshot round-trips, and the returned snapshot equals a fresh read.
	 * @dataProvider provide_snapshots
	 *
	 * @param string                   $type      Snapshot type.
	 * @param int|null                 $parent_id Source reference, or null.
	 * @param array<int|string, mixed> $payload   Payload.
	 */
	public function test_a_snapshot_round_trips( string $type, ?int $parent_id, array $payload ): void {
		$before = gmdate( 'Y-m-d H:i:s' );
		$stored = $this->sut->add_snapshot(
			$this->snapshot(
				array(
					'type'           => $type,
					'parent_id'      => $parent_id,
					'schema_version' => 3,
					'payload'        => $payload,
				)
			),
			$this->take_lock( $this->id, 'renew' )
		);
		$after  = gmdate( 'Y-m-d H:i:s' );

		$this->assertIsInt( $stored->get_id() );
		$this->assertSame( $this->id, $stored->get_contract_id() );
		$this->assertSame( $type, $stored->get_type() );
		$this->assertSame( $parent_id, $stored->get_parent_id() );
		$this->assertSame( 3, $stored->get_schema_version() );
		$this->assertSame( $payload, $stored->get_payload() );
		$created = (string) $stored->get_date_created_gmt();
		$this->assertGreaterThanOrEqual( $before, $created );
		$this->assertLessThanOrEqual( $after, $created );

		$this->assertEquals( array( $stored ), $this->sut->find_snapshots( $this->id, null, 20 ) );
	}

	/**
	 * @return array<string, array{0: string, 1: int|null, 2: array<int|string, mixed>}>
	 */
	public function provide_snapshots(): array {
		return array(
			'plan with a parent'     => array(
				SnapshotType::PLAN,
				7,
				array(
					'name'   => 'Café ☕ "monthly" \\ plan',
					'policy' => array(
						'interval' => 1,
						'max'      => null,
					),
				),
			),
			'items without a parent' => array( SnapshotType::ITEMS, null, array( array( 'quantity' => '2' ), array( 'quantity' => '1.5' ) ) ),
			'empty payload'          => array( SnapshotType::ITEMS, null, array() ),
		);
	}

	/**
	 * @testdox A nested object in the payload comes back as an array, as a fresh read gives it.
	 */
	public function test_the_returned_payload_matches_a_fresh_read(): void {
		$stored = $this->sut->add_snapshot(
			$this->snapshot( array( 'payload' => array( 'policy' => (object) array( 'interval' => 1 ) ) ) ),
			$this->take_lock( $this->id, 'renew' )
		);

		$this->assertSame( array( 'policy' => array( 'interval' => 1 ) ), $stored->get_payload() );
		$this->assertEquals( array( $stored ), $this->sut->find_snapshots( $this->id, null, 20 ) );
	}

	/**
	 * @testdox Under a trusted lock the add is one statement.
	 */
	public function test_an_add_is_one_statement(): void {
		// The first insert may also read the table's columns, which `$wpdb` then caches.
		$this->add_snapshot_locked( $this->id );
		$lock = $this->take_lock( $this->id, 'renew' );

		$statements = $this->statements_during(
			function () use ( $lock ): void {
				$this->sut->add_snapshot( $this->snapshot(), $lock );
			}
		);

		$this->assertCount( 1, $statements );
		$this->assertStringStartsWith( 'INSERT INTO `' . SchemaInstaller::get_table_name( SchemaInstaller::TABLE_SNAPSHOTS ) . '`', $statements[0] );
	}

	/**
	 * @testdox A payload that no longer encodes when it is written throws and writes nothing.
	 */
	public function test_a_payload_that_no_longer_encodes_writes_nothing(): void {
		// Encodes on the first call (the check in Snapshot::create()), then fails, and so does
		// wp_json_encode()'s fallback, which encodes the public properties instead.
		$payload  = new class() implements \JsonSerializable {
			/**
			 * A value JSON cannot encode.
			 *
			 * @var float
			 */
			public $unencodable = INF;

			/**
			 * Encode calls so far.
			 *
			 * @var int
			 */
			private $calls = 0;

			/**
			 * Valid on the first encode only.
			 *
			 * @return float
			 */
			#[\ReturnTypeWillChange]
			public function jsonSerialize() {
				++$this->calls;

				return 1 === $this->calls ? 1.0 : INF;
			}
		};
		$snapshot = $this->snapshot( array( 'payload' => array( 'value' => $payload ) ) );
		$lock     = $this->take_lock( $this->id, 'renew' );

		$thrown = null;
		try {
			$this->sut->add_snapshot( $snapshot, $lock );
		} catch ( RuntimeException $e ) {
			$thrown = $e;
		} finally {
			$lock->release();
		}

		$this->assertInstanceOf( RuntimeException::class, $thrown );
		$this->assertStringContainsString( 'cannot be encoded as JSON', $thrown->getMessage() );
		$this->assertSame( array(), $this->sut->find_snapshots( $this->id, null, 20 ) );
	}

	/**
	 * @testdox A released lock is refused and nothing is written.
	 */
	public function test_a_released_lock_is_refused(): void {
		$lock = $this->take_lock( $this->id, 'renew' );
		$lock->release();

		try {
			$this->sut->add_snapshot( $this->snapshot(), $lock );
			$this->fail( 'Expected the released lock to be refused.' );
		} catch ( ContractLockedException $e ) {
			$this->assertSame( array(), $this->sut->find_snapshots( $this->id, null, 20 ) );
		}
	}

	/**
	 * @testdox A lock for another contract is refused and nothing is written.
	 */
	public function test_a_lock_for_another_contract_is_refused(): void {
		$sibling = $this->insert_contract();
		$lock    = $this->take_lock( $sibling, 'renew' );

		try {
			$this->sut->add_snapshot( $this->snapshot(), $lock );
			$this->fail( 'Expected a lock for another contract to be refused.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertStringContainsString( "The lock belongs to contract {$sibling}, not contract {$this->id}.", $e->getMessage() );
		}

		$this->assertSame( array(), $this->sut->find_snapshots( $this->id, null, 20 ) );
		$this->assertSame( array(), $this->sut->find_snapshots( $sibling, null, 20 ) );
	}

	/**
	 * @testdox A failed insert throws RuntimeException and stores nothing.
	 */
	public function test_a_failed_insert_throws(): void {
		$lock = $this->take_lock( $this->id, 'renew' );

		$this->fail_next_query( '/^INSERT INTO \S*subscription_snapshots/' );
		try {
			$this->sut->add_snapshot( $this->snapshot(), $lock );
			$this->fail( 'Expected the failed insert to throw.' );
		} catch ( ContractLockedException $e ) {
			$this->fail( 'The lock is still held, so the failure is not a lock conflict.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( "Failed to add a snapshot to contract {$this->id}", $e->getMessage() );
		}

		$this->assertSame( array(), $this->sut->find_snapshots( $this->id, null, 20 ) );
	}

	/**
	 * @testdox A failed insert made with a lock lost meanwhile throws ContractLockedException.
	 */
	public function test_a_failed_insert_with_a_lost_lock_is_a_lock_conflict(): void {
		// The lock is still trusted, so the fence lets the insert run.
		$lock = $this->take_over_lock();

		$this->fail_next_query( '/^INSERT INTO \S*subscription_snapshots/' );
		try {
			$this->sut->add_snapshot( $this->snapshot(), $lock );
			$this->fail( 'Expected the lost lock to be reported.' );
		} catch ( ContractLockedException $e ) {
			$this->assertSame( 'cancel', $e->get_operation() );
		}
	}

	/**
	 * @testdox find_snapshots() reads one contract's snapshots newest first, filtered by type and limited.
	 */
	public function test_find_snapshots_reads_newest_first(): void {
		$plan_a  = (int) $this->add_snapshot_locked( $this->id )->get_id();
		$items   = (int) $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id();
		$plan_b  = (int) $this->add_snapshot_locked( $this->id )->get_id();
		$sibling = $this->insert_contract();
		$other   = (int) $this->add_snapshot_locked( $sibling )->get_id();

		$this->assertSame( array( $plan_b, $items, $plan_a ), $this->get_ids( $this->sut->find_snapshots( $this->id, null, 20 ) ) );
		$this->assertSame( array( $plan_b, $plan_a ), $this->get_ids( $this->sut->find_snapshots( $this->id, SnapshotType::PLAN, 20 ) ) );
		$this->assertSame( array( $items ), $this->get_ids( $this->sut->find_snapshots( $this->id, SnapshotType::ITEMS, 1 ) ) );
		$this->assertSame( array( $plan_b, $items ), $this->get_ids( $this->sut->find_snapshots( $this->id, null, 2 ) ) );
		$this->assertSame( array(), $this->sut->find_snapshots( $this->id, null, 0 ) );
		$this->assertSame( array( $other ), $this->get_ids( $this->sut->find_snapshots( $sibling, null, 20 ) ) );
		$this->assertSame( array(), $this->sut->find_snapshots( 999999, null, 20 ) );
	}

	/**
	 * @testdox find_snapshots() throws when the query fails.
	 */
	public function test_find_snapshots_throws_on_a_failed_read(): void {
		$this->add_snapshot_locked( $this->id );
		$this->fail_next_query( '/FROM \S*subscription_snapshots WHERE contract_id/' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( "Failed to read the snapshots of contract {$this->id}" );

		$this->sut->find_snapshots( $this->id, null, 20 );
	}

	/**
	 * @testdox find_snapshots() leaves out an unreadable snapshot, logs nothing and returns the others.
	 */
	public function test_find_snapshots_leaves_out_an_unreadable_snapshot(): void {
		$first  = (int) $this->add_snapshot_locked( $this->id )->get_id();
		$broken = (int) $this->add_snapshot_locked( $this->id )->get_id();
		$last   = (int) $this->add_snapshot_locked( $this->id )->get_id();
		$this->break_snapshot( $broken, 'unreadable' );

		$found = array();
		$logs  = $this->capture_engine_log(
			'error',
			array(),
			function () use ( &$found ): void {
				$found = $this->sut->find_snapshots( $this->id, null, 20 );
			}
		);

		$this->assertSame( array( $last, $first ), $this->get_ids( $found ) );
		$this->assertSame( array(), $logs );
	}

	/**
	 * @testdox $read throws when the query for the linked plan snapshot fails.
	 * @dataProvider provide_single_reads
	 *
	 * @param string $read Single read to call.
	 */
	public function test_a_single_read_throws_on_a_failed_snapshot_query( string $read ): void {
		$snapshot_id = $this->link_plan_snapshot( $this->id );
		$this->fail_next_query( '/FROM \S*subscription_snapshots/' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( "Failed to read snapshot {$snapshot_id}" );

		$this->read_snapshot_ids( $read );
	}

	/**
	 * @testdox $read returns a contract with a broken link without its snapshot and logs nothing.
	 * @dataProvider provide_single_reads
	 *
	 * @param string $read Single read to call.
	 */
	public function test_a_single_read_leaves_out_a_broken_snapshot( string $read ): void {
		foreach ( $this->provide_broken_links() as $case => list( $broken ) ) {
			$this->break_snapshot( $this->link_plan_snapshot( $this->id ), $broken );

			$this->assertSame( array( $this->id => null ), $this->read_snapshot_ids( $read ), $case );
		}
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_single_reads(): array {
		return array(
			'find'              => array( 'find' ),
			'find_for_customer' => array( 'find_for_customer' ),
		);
	}

	/**
	 * @testdox query() returns a contract with a broken link without its snapshot ($broken), logs nothing and keeps the others.
	 * @dataProvider provide_broken_links
	 *
	 * @param string $broken How the snapshot is broken.
	 */
	public function test_a_list_leaves_out_a_broken_snapshot( string $broken ): void {
		$healthy          = $this->insert_contract();
		$healthy_snapshot = $this->link_plan_snapshot( $healthy );
		$unlinked         = $this->insert_contract();
		$this->break_snapshot( $this->link_plan_snapshot( $this->id ), $broken );

		$this->assertSame(
			array(
				$unlinked => null,
				$healthy  => $healthy_snapshot,
				$this->id => null,
			),
			$this->read_snapshot_ids( 'query' )
		);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_broken_links(): array {
		return array(
			'missing'           => array( 'missing' ),
			'unreadable'        => array( 'unreadable' ),
			'another contract'  => array( 'another contract' ),
			'an items snapshot' => array( 'an items snapshot' ),
		);
	}

	/**
	 * @testdox $read loads every snapshot of the page in one query, also when some are broken.
	 * @dataProvider provide_list_reads
	 *
	 * @param string $read List read to call.
	 */
	public function test_a_list_reads_its_snapshots_in_one_query( string $read ): void {
		$second = $this->insert_contract();
		$third  = $this->insert_contract();
		$fourth = $this->insert_contract();
		$first  = $this->link_plan_snapshot( $this->id );
		$next   = $this->link_plan_snapshot( $second );
		$this->break_snapshot( $this->link_plan_snapshot( $third ), 'unreadable' );
		$this->break_snapshot( $this->link_plan_snapshot( $fourth ), 'missing' );

		$result     = array();
		$statements = $this->statements_during(
			function () use ( $read, &$result ): void {
				$result = $this->read_snapshot_ids( $read );
			}
		);

		$this->assertEquals(
			array(
				$this->id => $first,
				$second   => $next,
				$third    => null,
				$fourth   => null,
			),
			$result
		);
		$this->assertSame( 1, $this->count_snapshot_queries( $statements ) );
	}

	/**
	 * @testdox $read runs no snapshot query when no contract links one.
	 * @dataProvider provide_list_reads
	 *
	 * @param string $read List read to call.
	 */
	public function test_a_list_without_links_reads_no_snapshots( string $read ): void {
		$this->add_snapshot_locked( $this->id );

		$result     = array();
		$statements = $this->statements_during(
			function () use ( $read, &$result ): void {
				$result = $this->read_snapshot_ids( $read );
			}
		);

		$this->assertSame( array( $this->id => null ), $result );
		$this->assertSame( 0, $this->count_snapshot_queries( $statements ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_list_reads(): array {
		return array(
			'query'                 => array( 'query' ),
			'find_by_customer_id'   => array( 'find_by_customer_id' ),
			'find_by_origin_order'  => array( 'find_by_origin_order' ),
			'find_by_address_email' => array( 'find_by_address_email' ),
		);
	}

	/**
	 * @testdox Linking a plan snapshot with a lock taken over meanwhile throws and leaves the link as it was.
	 */
	public function test_linking_with_a_taken_over_lock_is_refused(): void {
		$linked   = $this->link_plan_snapshot( $this->id );
		$next     = (int) $this->add_snapshot_locked( $this->id )->get_id();
		$contract = $this->sut->find( $this->id );
		$this->assertInstanceOf( Contract::class, $contract );
		$contract->set_plan_snapshot_id( $next );

		// The lock is still trusted, so only the row write's own condition can refuse it.
		$lock = $this->take_over_lock();
		try {
			$this->sut->update_fields( $contract, array( 'plan_snapshot_id' ), $lock );
			$this->fail( 'Expected the lost lock to be refused.' );
		} catch ( ContractLockedException $e ) {
			$this->assertSame( 'cancel', $e->get_operation() );
		}

		$this->assertNull( $contract->get_plan_snapshot(), 'The snapshot is attached only once the link is written.' );
		$stored = $this->sut->find( $this->id );
		$this->assertInstanceOf( Contract::class, $stored );
		$this->assertSame( $linked, $stored->get_plan_snapshot_id() );
	}

	/**
	 * @testdox Two links cost append_cycle() one more query than none.
	 */
	public function test_cycle_links_are_checked_in_one_query(): void {
		$links = $this->links( (int) $this->add_snapshot_locked( $this->id )->get_id(), (int) $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id() );
		$lock  = $this->take_lock( $this->id, 'renew' );
		// The first insert may also read the table's columns, which `$wpdb` then caches.
		$this->sut->append_cycle( $this->cycle( array() ), $lock );
		$counts = array();
		foreach ( array( array(), $links ) as $cycle_links ) {
			$cycle      = $this->cycle( $cycle_links );
			$statements = $this->statements_during(
				function () use ( $cycle, $lock ): void {
					$this->sut->append_cycle( $cycle, $lock );
				}
			);
			$counts[]   = array( count( $statements ), $this->count_snapshot_queries( $statements ) );
		}

		$this->assertSame( 0, $counts[0][1] );
		$this->assertSame( array( $counts[0][0] + 1, 1 ), $counts[1] );
	}

	/**
	 * @testdox A failed link query makes append_cycle() throw and write nothing.
	 */
	public function test_a_failed_link_query_writes_no_cycle(): void {
		$cycle = $this->cycle( $this->links( (int) $this->add_snapshot_locked( $this->id )->get_id(), null ) );
		$this->fail_next_query( '/SELECT id, type FROM \S*subscription_snapshots/' );

		try {
			$this->append_cycle_locked( $cycle );
			$this->fail( 'Expected the failed query to throw.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'Failed to check the snapshots', $e->getMessage() );
		}
		$this->assertSame( array(), $this->sut->find_cycles( $this->id ) );
	}

	/**
	 * @testdox A same-status transition that writes nothing is a no-op win only while the cycle holds the items snapshot.
	 */
	public function test_a_same_status_transition_compares_the_items_snapshot(): void {
		$stored = (int) $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id();
		$other  = (int) $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id();
		$cycle  = $this->cycle( $this->links( null, $stored ) );
		$this->append_cycle_locked( $cycle );
		$status = $cycle->get_status()->get_value();

		foreach ( array( array( $stored, true ), array( $other, false ), array( null, false ) ) as list( $snapshot_id, $holds ) ) {
			$this->refuse_next_write( 'UPDATE ' . SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES ) . ' SET' );
			$won = $this->transition_cycle_row_locked( (int) $cycle->get_id(), $status, $status, array( 'items_snapshot_id' => $snapshot_id ) );
			$this->assertSame( $holds, $won );
		}
	}

	/**
	 * @testdox A failed link query after a transition that changed no row throws instead of returning false.
	 */
	public function test_a_failed_link_query_is_not_a_lost_transition(): void {
		$items = (int) $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id();
		$cycle = $this->cycle();
		$this->append_cycle_locked( $cycle );
		$this->fail_next_query( '/SELECT id, type FROM \S*subscription_snapshots/' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Failed to check the snapshots' );
		$this->transition_cycle_row_locked( (int) $cycle->get_id(), CycleStatus::FAILED, CycleStatus::BILLED, array( 'items_snapshot_id' => $items ) );
	}

	/**
	 * @testdox Both cycle reads return the snapshot ids of several cycles in one query.
	 */
	public function test_cycle_reads_run_one_query(): void {
		$plan  = (int) $this->add_snapshot_locked( $this->id )->get_id();
		$items = (int) $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id();
		foreach ( array( 1, 2, 3 ) as $sequence_no ) {
			$this->append_cycle_locked( $this->cycle( array( 'sequence_no' => $sequence_no ) + $this->links( $plan, $items ) ) );
		}

		$reads = array(
			'find_cycles'             => function (): array {
				return $this->sut->find_cycles( $this->id );
			},
			'find_cycles_by_order_id' => function (): array {
				return $this->sut->find_cycles_by_order_id( self::ORDER_ID );
			},
		);
		foreach ( $reads as $name => $read ) {
			$cycles     = array();
			$statements = $this->statements_during(
				static function () use ( $read, &$cycles ): void {
					$cycles = $read();
				}
			);

			$this->assertCount( 1, $statements, $name );
			$this->assertCount( 3, $cycles, $name );
			foreach ( $cycles as $cycle ) {
				$this->assertSame( array( $plan, $items ), array( $cycle->get_plan_snapshot_id(), $cycle->get_items_snapshot_id() ), $name );
			}
		}
	}

	/**
	 * Store a contract of {@see self::OWNER} that every list read of the tests returns, released.
	 */
	private function insert_contract(): int {
		return $this->insert_released(
			Contract::create(
				array(
					'extension_slug'  => self::OWNER,
					'customer_id'     => self::CUSTOMER_ID,
					'origin_order_id' => self::ORDER_ID,
					'addresses'       => array( Contract::ADDRESS_BILLING => array( 'email' => self::EMAIL ) ),
				)
			)
		);
	}

	/**
	 * A new plan snapshot of the fixture contract.
	 *
	 * @param array<string, mixed> $overrides Snapshot attributes to add or replace.
	 */
	private function snapshot( array $overrides = array() ): Snapshot {
		return Snapshot::create(
			array_merge(
				array(
					'contract_id'    => $this->id,
					'type'           => SnapshotType::PLAN,
					'schema_version' => 1,
					'payload'        => array( 'name' => 'Monthly' ),
				),
				$overrides
			)
		);
	}

	/**
	 * Take a lock on the fixture contract, let it expire and take it over with a `cancel` operation.
	 * It is still inside its trust window, so the fence does not check it.
	 */
	private function take_over_lock(): ContractLock {
		$this->pin_db_clock( '2035-01-01 00:00:00' );
		$lock = $this->take_lock( $this->id, 'renew' );
		$this->pin_db_clock( '2035-01-01 00:10:00' );
		$this->take_lock( $this->id, 'cancel' );

		return $lock;
	}

	/**
	 * Store a plan snapshot and link the contract to it.
	 *
	 * @param int $contract_id Contract id.
	 * @return int The snapshot id.
	 */
	private function link_plan_snapshot( int $contract_id ): int {
		$snapshot_id = (int) $this->add_snapshot_locked( $contract_id )->get_id();
		$contract    = $this->sut->find_summary( $contract_id );
		$this->assertInstanceOf( Contract::class, $contract );
		$contract->set_plan_snapshot_id( $snapshot_id );
		$lock = $this->take_lock( $contract_id, 'test' );
		try {
			$updated = $this->sut->update_fields( $contract, array( 'plan_snapshot_id' ), $lock );
		} finally {
			$lock->release();
		}
		$this->assertTrue( $updated );

		return $snapshot_id;
	}

	/**
	 * Call a contract read and assert that it logs no error. A list read returns every fixture
	 * contract, a single read {@see self::$id}.
	 *
	 * @param string $read Repository method.
	 * @return array<int, int|null> The id of the snapshot each contract came with, keyed by contract id.
	 */
	private function read_snapshot_ids( string $read ): array {
		$contracts = array();
		$logs      = $this->capture_engine_log(
			'error',
			array(),
			function () use ( $read, &$contracts ): void {
				switch ( $read ) {
					case 'find':
						$contracts = array( $this->sut->find( $this->id ) );
						return;
					case 'find_for_customer':
						$contracts = array( $this->sut->find_for_customer( $this->id, self::CUSTOMER_ID ) );
						return;
					case 'query':
						$contracts = $this->sut->query();
						return;
					case 'find_by_customer_id':
						$contracts = $this->sut->find_by_customer_id( self::CUSTOMER_ID );
						return;
					case 'find_by_origin_order':
						$contracts = $this->sut->find_by_origin_order( self::ORDER_ID );
						return;
					case 'find_by_address_email':
						$contracts = $this->sut->find_by_address_email( self::EMAIL, self::OWNER, 20, 0 );
						return;
				}
			}
		);

		$this->assertSame( array(), $logs );

		$snapshot_ids = array();
		foreach ( $contracts as $contract ) {
			$this->assertInstanceOf( Contract::class, $contract );
			$snapshot                                  = $contract->get_plan_snapshot();
			$snapshot_ids[ (int) $contract->get_id() ] = null === $snapshot ? null : $snapshot->get_id();
		}

		return $snapshot_ids;
	}

	/**
	 * Count the statements that read the snapshots table.
	 *
	 * @param array<int, string> $statements Statements.
	 */
	private function count_snapshot_queries( array $statements ): int {
		return count( (array) preg_grep( '/\bFROM \S*subscription_snapshots\b/', $statements ) );
	}

	/**
	 * A new cycle of the fixture contract, linked to {@see self::ORDER_ID}.
	 *
	 * @param array<string, mixed> $overrides Cycle attributes to add or replace.
	 */
	private function cycle( array $overrides = array() ): Cycle {
		return Cycle::create(
			array_merge(
				array(
					'contract_id'   => $this->id,
					'starts_at_gmt' => '2026-07-15 00:00:00',
					'ends_at_gmt'   => '2026-08-15 00:00:00',
					'currency'      => 'USD',
					'order_id'      => self::ORDER_ID,
				),
				$overrides
			)
		);
	}

	/**
	 * The snapshot links of a cycle.
	 *
	 * @param int|null $plan_snapshot_id  Plan snapshot id, or null.
	 * @param int|null $items_snapshot_id Items snapshot id, or null.
	 * @return array{plan_snapshot_id: int|null, items_snapshot_id: int|null}
	 */
	private function links( ?int $plan_snapshot_id, ?int $items_snapshot_id ): array {
		return array(
			'plan_snapshot_id'  => $plan_snapshot_id,
			'items_snapshot_id' => $items_snapshot_id,
		);
	}

	/**
	 * Ids of snapshots.
	 *
	 * @param array<int, Snapshot> $snapshots Snapshots.
	 * @return array<int, int|null>
	 */
	private function get_ids( array $snapshots ): array {
		return array_map(
			static function ( Snapshot $snapshot ): ?int {
				return $snapshot->get_id();
			},
			$snapshots
		);
	}
}
