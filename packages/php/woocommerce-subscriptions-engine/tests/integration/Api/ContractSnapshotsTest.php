<?php
/**
 * Integration tests for the snapshot methods and links of the Contracts facade.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Tests\Integration\Api;

use EngineIntegrationTestCase;
use InvalidArgumentException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLockedException;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ArgumentValidator;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ValidationErrorCode;
use Automattic\WooCommerce\SubscriptionsEngine\Tests\Integration\AssertsValidationErrors;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts
 */
class ContractSnapshotsTest extends EngineIntegrationTestCase {

	use AssertsValidationErrors;

	private const EXTENSION_SLUG = 'acme-subs';

	/**
	 * A stored contract id of {@see self::EXTENSION_SLUG}.
	 *
	 * @var int
	 */
	private $id;

	public function setUp(): void {
		parent::setUp();
		$this->id = $this->create_contract();
	}

	/**
	 * @testdox add_snapshot() returns a view that matches a fresh read.
	 */
	public function test_add_snapshot_returns_the_stored_snapshot(): void {
		$view = Contracts::add_snapshot(
			$this->id,
			$this->snapshot_args(
				array(
					'parent_id'      => '7',
					'schema_version' => 2,
				)
			),
			$this->take_lock( $this->id, 'renew' )
		);

		$this->assertSame( $this->id, $view->get_contract_id() );
		$this->assertSame( SnapshotType::PLAN, $view->get_type() );
		$this->assertSame( 7, $view->get_parent_id(), 'A digit-string id is cast.' );
		$this->assertSame( 2, $view->get_schema_version() );
		$this->assertSame( array( 'name' => 'Monthly' ), $view->get_payload() );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $view->get_date_created_gmt() );
		$this->assertEquals( array( $view ), Contracts::get_snapshots( $this->id ) );
	}

	/**
	 * @testdox add_snapshot() reports every shape error at once and writes nothing.
	 */
	public function test_every_shape_error_is_reported_at_once(): void {
		$lock = $this->take_lock( $this->id, 'renew' );

		$this->assert_validation_errors(
			function () use ( $lock ): void {
				Contracts::add_snapshot(
					$this->id,
					array(
						'extension_slug' => 'Acme',
						'type'           => 5,
						'payload'        => 'text',
						'schema_version' => 'x',
						'parent_id'      => array(),
					),
					$lock
				);
			},
			array(
				array( ValidationErrorCode::INVALID_PATTERN, 'extension_slug', array( 'pattern' => ArgumentValidator::SLUG_PATTERN ) ),
				array( ValidationErrorCode::INVALID_TYPE, 'type', array( 'type' => 'string' ) ),
				array( ValidationErrorCode::INVALID_TYPE, 'payload', array( 'type' => 'object' ) ),
				array( ValidationErrorCode::INVALID_TYPE, 'schema_version', array( 'type' => 'integer' ) ),
				array( ValidationErrorCode::INVALID_TYPE, 'parent_id', array( 'type' => 'integer' ) ),
			)
		);

		$this->assertSame( array(), Contracts::get_snapshots( $this->id ) );
	}

	/**
	 * @testdox add_snapshot() reports the entity's errors together and writes nothing: an unknown type and a payload that cannot be JSON-encoded.
	 */
	public function test_entity_errors_are_reported_together(): void {
		$lock = $this->take_lock( $this->id, 'renew' );

		$this->assert_validation_errors(
			function () use ( $lock ): void {
				Contracts::add_snapshot(
					$this->id,
					$this->snapshot_args(
						array(
							'type'    => 'order',
							'payload' => array( 'name' => "\xB1\x31" ),
						)
					),
					$lock
				);
			},
			array(
				array( ValidationErrorCode::NOT_IN_ENUM, 'type', array( 'allowed' => array( SnapshotType::PLAN, SnapshotType::ITEMS ) ) ),
				array( ValidationErrorCode::INVALID_VALUE, 'payload' ),
			)
		);

		$this->assertSame( array(), Contracts::get_snapshots( $this->id ) );
	}

	/**
	 * @testdox add_snapshot() reports a missing payload and version with the other shape errors.
	 */
	public function test_payload_and_version_are_required(): void {
		$lock = $this->take_lock( $this->id, 'renew' );

		$this->assert_validation_errors(
			function () use ( $lock ): void {
				Contracts::add_snapshot(
					$this->id,
					array(
						'extension_slug' => self::EXTENSION_SLUG,
						'type'           => 5,
					),
					$lock
				);
			},
			array(
				array( ValidationErrorCode::INVALID_TYPE, 'type', array( 'type' => 'string' ) ),
				array( ValidationErrorCode::REQUIRED, 'payload' ),
				array( ValidationErrorCode::REQUIRED, 'schema_version' ),
			)
		);
	}

	/**
	 * @testdox add_snapshot() refuses a version outside 1 to 65535 with the same error on both sides.
	 */
	public function test_the_version_bounds_are_reported_alike(): void {
		$lock   = $this->take_lock( $this->id, 'renew' );
		$bounds = array(
			'min' => 1,
			'max' => 65535,
		);

		foreach ( array( 0, 65536 ) as $version ) {
			$this->assert_validation_errors(
				function () use ( $lock, $version ): void {
					Contracts::add_snapshot( $this->id, $this->snapshot_args( array( 'schema_version' => $version ) ), $lock );
				},
				array( array( ValidationErrorCode::OUT_OF_BOUNDS, 'schema_version', $bounds ) )
			);
		}
	}

	/**
	 * @testdox add_snapshot() ignores unknown keys with a notice.
	 */
	public function test_add_snapshot_ignores_unknown_keys(): void {
		$this->setExpectedIncorrectUsage( Contracts::class . '::add_snapshot' );

		$view = Contracts::add_snapshot( $this->id, $this->snapshot_args( array( 'contract_id' => 999999 ) ), $this->take_lock( $this->id, 'renew' ) );

		$this->assertSame( $this->id, $view->get_contract_id() );
	}

	/**
	 * @testdox add_snapshot() refuses a lock of another extension.
	 */
	public function test_a_lock_of_another_extension_is_refused(): void {
		$other = $this->create_contract( 'another-extension' );
		$lock  = $this->take_lock( $other, 'renew' );

		try {
			Contracts::add_snapshot( $other, $this->snapshot_args(), $lock );
			$this->fail( 'Expected the lock of another extension to be refused.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertStringContainsString( 'another extension', $e->getMessage() );
		}

		$this->assertSame( array(), Contracts::get_snapshots( $other ) );
	}

	/**
	 * @testdox get_snapshots() filters by type, limits, and reads across extensions.
	 */
	public function test_get_snapshots_filters_and_limits(): void {
		$plan  = $this->add_snapshot_locked( $this->id )->get_id();
		$items = $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id();
		$other = $this->create_contract( 'another-extension' );
		$third = $this->add_snapshot_locked( $other, array( 'extension_slug' => 'another-extension' ) )->get_id();

		$this->assertSame( array( $items, $plan ), $this->get_ids( Contracts::get_snapshots( $this->id ) ) );
		$this->assertSame( array( $items, $plan ), $this->get_ids( Contracts::get_snapshots( $this->id, array( 'type' => null ) ) ) );
		$this->assertSame( array( $plan ), $this->get_ids( Contracts::get_snapshots( $this->id, array( 'type' => SnapshotType::PLAN ) ) ) );
		$this->assertSame( array( $items ), $this->get_ids( Contracts::get_snapshots( $this->id, array( 'limit' => '1' ) ) ) );
		$this->assertSame( array( $third ), $this->get_ids( Contracts::get_snapshots( $other ) ) );
	}

	/**
	 * @testdox get_snapshots() returns the 20 newest snapshots by default, and none for a limit of 0.
	 */
	public function test_get_snapshots_default_and_zero_limit(): void {
		$ids = array();
		for ( $i = 0; $i < 21; $i++ ) {
			$ids[] = $this->add_snapshot_locked( $this->id )->get_id();
		}

		$this->assertSame( array_slice( array_reverse( $ids ), 0, 20 ), $this->get_ids( Contracts::get_snapshots( $this->id ) ) );
		$this->assertSame( array(), Contracts::get_snapshots( $this->id, array( 'limit' => 0 ) ) );
	}

	/**
	 * @testdox get_snapshots() reports an unknown type and a negative limit together.
	 */
	public function test_get_snapshots_reports_invalid_args(): void {
		$this->assert_validation_errors(
			function (): void {
				Contracts::get_snapshots(
					$this->id,
					array(
						'type'  => 'order',
						'limit' => -1,
					)
				);
			},
			array(
				array( ValidationErrorCode::NOT_IN_ENUM, 'type', array( 'allowed' => array( SnapshotType::PLAN, SnapshotType::ITEMS ) ) ),
				array( ValidationErrorCode::OUT_OF_BOUNDS, 'limit', array( 'min' => 0 ) ),
			)
		);
	}

	/**
	 * @testdox get_snapshots() ignores unknown keys with a notice.
	 */
	public function test_get_snapshots_ignores_unknown_keys(): void {
		$this->setExpectedIncorrectUsage( Contracts::class . '::get_snapshots' );

		$this->assertSame( array(), Contracts::get_snapshots( $this->id, array( 'offset' => 5 ) ) );
	}

	/**
	 * @testdox update() links a plan snapshot and returns it, with the caller's lock and with an internal one.
	 * @dataProvider provide_lock_modes
	 *
	 * @param bool $locked Whether the caller passes its lock.
	 */
	public function test_update_links_a_plan_snapshot( bool $locked ): void {
		$snapshot = $this->add_snapshot_locked(
			$this->id,
			array(
				'parent_id'      => 7,
				'schema_version' => 2,
			)
		);

		$updated = Contracts::update(
			$this->id,
			array(
				'extension_slug'   => self::EXTENSION_SLUG,
				'plan_snapshot_id' => (string) $snapshot->get_id(),
			),
			$locked ? $this->take_lock( $this->id, 'renew' ) : null
		);

		$this->assertInstanceOf( ContractView::class, $updated );
		$this->assertEquals( $snapshot, $updated->get_plan_snapshot() );
		$this->assertEquals( $updated, Contracts::get( $this->id ) );
		$listed = Contracts::list();
		$this->assertCount( 1, $listed );
		$this->assertEquals( $snapshot, $listed[0]->get_plan_snapshot() );
	}

	/**
	 * @return array<string, array{0: bool}>
	 */
	public function provide_lock_modes(): array {
		return array(
			"caller's lock" => array( true ),
			'internal lock' => array( false ),
		);
	}

	/**
	 * @testdox Replacing a plan snapshot keeps the first one stored; another field's update keeps the link; null clears it.
	 */
	public function test_a_plan_snapshot_is_replaced_kept_and_cleared(): void {
		$first  = $this->add_snapshot_locked( $this->id );
		$second = $this->add_snapshot_locked( $this->id, array( 'payload' => array( 'name' => 'Yearly' ) ) );
		$this->update( array( 'plan_snapshot_id' => $first->get_id() ) );

		$this->assertEquals( $second, $this->update( array( 'plan_snapshot_id' => $second->get_id() ) )->get_plan_snapshot() );
		$this->assertEquals( array( $second, $first ), Contracts::get_snapshots( $this->id ) );

		$this->assertEquals( $second, $this->update( array( 'customer_id' => 5 ) )->get_plan_snapshot() );

		$this->assertNull( $this->update( array( 'plan_snapshot_id' => null ) )->get_plan_snapshot() );
		$this->assertNull( $this->get_contract()->get_plan_snapshot() );
		$this->assertCount( 2, Contracts::get_snapshots( $this->id ) );
	}

	/**
	 * @testdox update() refuses a snapshot that is not a readable plan snapshot of the contract, writes no field and releases its lock.
	 */
	public function test_update_refuses_a_foreign_link(): void {
		$linked = $this->add_snapshot_locked( $this->id );
		$this->update( array( 'plan_snapshot_id' => $linked->get_id() ) );
		// Only update() decodes the snapshot it links; add_cycle() and transition_cycle() accept an unreadable one.
		$unreadable = $this->add_snapshot_locked( $this->id )->get_id();
		$this->break_snapshot( $unreadable, 'unreadable' );
		$refused = $this->create_refused_snapshots( SnapshotType::PLAN ) + array( 'an unreadable snapshot' => $unreadable );

		foreach ( $refused as $case => $snapshot_id ) {
			foreach ( array( true, false ) as $locked ) {
				$this->assert_link_refused(
					function () use ( $snapshot_id, $locked ): void {
						$this->update(
							array(
								'plan_snapshot_id' => $snapshot_id,
								'customer_id'      => 5,
							),
							$locked
						);
					},
					$snapshot_id,
					$case
				);
				$this->assertNull( $this->get_lock_holder( $this->id )['operation'], $case );
				$contract = $this->get_contract();
				$this->assertEquals( $linked, $contract->get_plan_snapshot(), $case );
				$this->assertNull( $contract->get_customer_id(), $case );
			}
		}
	}

	/**
	 * @testdox update() with a lost lock throws and leaves the link as it was.
	 */
	public function test_update_with_a_lost_lock_changes_no_link(): void {
		$snapshot = $this->add_snapshot_locked( $this->id );
		$lock     = $this->take_lock( $this->id, 'renew' );
		$lock->release();

		try {
			Contracts::update(
				$this->id,
				array(
					'extension_slug'   => self::EXTENSION_SLUG,
					'plan_snapshot_id' => $snapshot->get_id(),
				),
				$lock
			);
			$this->fail( 'Expected the lost lock to be refused.' );
		} catch ( ContractLockedException $e ) {
			$this->assertNull( $this->get_contract()->get_plan_snapshot() );
		}
	}

	/**
	 * @testdox A contract with a broken link ($broken) loads without its snapshot, can be updated, and its link replaced or cleared.
	 * @dataProvider provide_broken_links
	 *
	 * @param string $broken `missing` or `unreadable`.
	 */
	public function test_a_broken_link_can_be_repaired( string $broken ): void {
		$good = $this->add_snapshot_locked( $this->id );

		$this->link_broken_snapshot( $broken );
		$this->assertNull( $this->get_contract()->get_plan_snapshot() );
		$this->assertNull( $this->update( array( 'status' => ContractStatus::CANCELLED ) )->get_plan_snapshot() );
		$this->assertSame( ContractStatus::CANCELLED, $this->get_contract()->get_status() );

		$this->assertEquals( $good, $this->update( array( 'plan_snapshot_id' => $good->get_id() ) )->get_plan_snapshot() );
		$this->assertEquals( $good, $this->get_contract()->get_plan_snapshot() );

		$this->link_broken_snapshot( $broken );
		$this->assertNull( $this->update( array( 'plan_snapshot_id' => null ) )->get_plan_snapshot() );
		$this->assertNull( $this->get_contract()->get_plan_snapshot() );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_broken_links(): array {
		return array(
			'missing'    => array( 'missing' ),
			'unreadable' => array( 'unreadable' ),
		);
	}

	/**
	 * @testdox Linking a first plan snapshot runs one snapshot query.
	 */
	public function test_linking_reads_the_snapshot_once(): void {
		$snapshot_id = $this->add_snapshot_locked( $this->id )->get_id();

		$statements = $this->statements_during(
			function () use ( $snapshot_id ): void {
				$this->update( array( 'plan_snapshot_id' => $snapshot_id ) );
			}
		);

		$this->assertCount( 1, (array) preg_grep( '/subscription_snapshots/', $statements ) );
	}

	/**
	 * @testdox update() refuses an invalid plan_snapshot_id with its field.
	 */
	public function test_update_validates_the_snapshot_id(): void {
		$this->assert_validation_errors(
			function (): void {
				$this->update( array( 'plan_snapshot_id' => 0 ) );
			},
			array( array( ValidationErrorCode::OUT_OF_BOUNDS, 'plan_snapshot_id', array( 'min' => 1 ) ) )
		);
	}

	/**
	 * @testdox add_cycle() links both snapshots, or either one, and every cycle read gives their ids.
	 */
	public function test_add_cycle_links_snapshots(): void {
		$plan  = $this->add_snapshot_locked( $this->id )->get_id();
		$items = $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id();

		foreach ( array( array( $plan, $items ), array( $plan, null ), array( null, $items ) ) as $index => $links ) {
			$order_id = 100 + $index;
			$cycle    = $this->add_cycle(
				array(
					'order_id'          => $order_id,
					'plan_snapshot_id'  => $links[0],
					'items_snapshot_id' => $links[1],
				)
			);
			$this->assertInstanceOf( CycleView::class, $cycle );
			$this->assertSame( $links, $this->get_links( $cycle ) );
			$this->assertSame( $links, $this->get_links( Contracts::get_cycles( $this->id, 1 )[0] ) );
			$this->assertSame( $links, $this->get_links( Contracts::find_cycles_by_order( $order_id )[0] ) );
		}
	}

	/**
	 * @testdox add_cycle() refuses a $key that is not the contract's snapshot of that type, also at a taken position.
	 * @dataProvider provide_cycle_links
	 *
	 * @param string $key  Link key.
	 * @param string $type Type the link needs.
	 */
	public function test_add_cycle_refuses_a_foreign_link( string $key, string $type ): void {
		$this->add_cycle( array( 'sequence_no' => 1 ) );

		foreach ( $this->create_refused_snapshots( $type ) as $case => $snapshot_id ) {
			foreach ( array( array(), array( 'sequence_no' => 1 ) ) as $position ) {
				$this->assert_link_refused(
					function () use ( $key, $snapshot_id, $position ): void {
						$this->add_cycle( array( $key => $snapshot_id ) + $position );
					},
					$snapshot_id,
					$case
				);
				$this->assertCount( 1, Contracts::get_cycles( $this->id ), $case );
			}
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function provide_cycle_links(): array {
		return array(
			'plan snapshot'  => array( 'plan_snapshot_id', SnapshotType::PLAN ),
			'items snapshot' => array( 'items_snapshot_id', SnapshotType::ITEMS ),
		);
	}

	/**
	 * @testdox add_cycle() with valid links at a taken position returns null.
	 */
	public function test_a_taken_position_with_valid_links_returns_null(): void {
		$links = array(
			'sequence_no'       => 1,
			'plan_snapshot_id'  => $this->add_snapshot_locked( $this->id )->get_id(),
			'items_snapshot_id' => $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id(),
		);

		$this->assertInstanceOf( CycleView::class, $this->add_cycle( $links ) );
		$this->assertNull( $this->add_cycle( $links ) );
	}

	/**
	 * @testdox A cycle keeps its plan snapshot when the contract's is replaced.
	 */
	public function test_a_cycle_keeps_its_plan_snapshot(): void {
		$first  = $this->add_snapshot_locked( $this->id )->get_id();
		$second = $this->add_snapshot_locked( $this->id )->get_id();
		$this->update( array( 'plan_snapshot_id' => $first ) );
		$this->add_cycle( array( 'plan_snapshot_id' => $first ) );

		$this->update( array( 'plan_snapshot_id' => $second ) );

		$this->assertSame( $first, Contracts::get_cycles( $this->id )[0]->get_plan_snapshot_id() );
	}

	/**
	 * @testdox transition_cycle() writes the status, order, total and items snapshot in one statement.
	 */
	public function test_a_transition_writes_everything_in_one_statement(): void {
		$cycle_id = $this->add_pending_cycle();
		$items    = $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id();
		$lock     = $this->take_lock( $this->id, 'renew' );

		$won        = false;
		$statements = $this->statements_during(
			function () use ( $cycle_id, $items, $lock, &$won ): void {
				$won = Contracts::transition_cycle(
					$cycle_id,
					array(
						'extension_slug'    => self::EXTENSION_SLUG,
						'from_status'       => CycleStatus::PENDING,
						'to_status'         => CycleStatus::BILLED,
						'order_id'          => 77,
						'expected_total'    => '20',
						'items_snapshot_id' => $items,
					),
					$lock
				);
			}
		);

		$this->assertTrue( $won );
		$this->assertCount( 1, $statements );
		$this->assertStringStartsWith( 'UPDATE', ltrim( $statements[0] ) );
		$this->assert_cycle( CycleStatus::BILLED, 77, '20.00000000', $items );
	}

	/**
	 * @testdox transition_cycle() keeps an omitted total and items snapshot; null clears the link and makes the total 0.
	 */
	public function test_a_transition_keeps_omitted_fields(): void {
		$items    = $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id();
		$cycle_id = $this->add_pending_cycle( array( 'items_snapshot_id' => $items ) );

		$this->assertTrue( $this->transition( $cycle_id, CycleStatus::PENDING, CycleStatus::BILLED ) );
		$this->assert_cycle( CycleStatus::BILLED, null, '5.00000000', $items );

		$cleared = array(
			'items_snapshot_id' => null,
			'expected_total'    => null,
		);
		$this->assertTrue( $this->transition( $cycle_id, CycleStatus::BILLED, CycleStatus::BILLED, $cleared ) );
		$this->assert_cycle( CycleStatus::BILLED, null, '0.00000000', null );
	}

	/**
	 * @testdox transition_cycle() refuses a link that is not the contract's items snapshot and changes nothing: $label.
	 * @dataProvider provide_transitions
	 *
	 * @param string $from  Status the caller read.
	 * @param string $to    Status to write.
	 * @param string $label Case label.
	 */
	public function test_a_transition_refuses_a_foreign_link( string $from, string $to, string $label ): void {
		$cycle_id = $this->add_pending_cycle();

		foreach ( $this->create_refused_snapshots( SnapshotType::ITEMS ) as $case => $snapshot_id ) {
			$this->assert_link_refused(
				function () use ( $cycle_id, $from, $to, $snapshot_id ): void {
					$this->transition(
						$cycle_id,
						$from,
						$to,
						array(
							'order_id'          => 77,
							'expected_total'    => '20',
							'items_snapshot_id' => $snapshot_id,
						)
					);
				},
				$snapshot_id,
				"{$label}, {$case}"
			);
			$this->assert_cycle( CycleStatus::PENDING, null, '5.00000000', null );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function provide_transitions(): array {
		return array(
			'matching status' => array( CycleStatus::PENDING, CycleStatus::BILLED, 'a matching status' ),
			'moved status'    => array( CycleStatus::FAILED, CycleStatus::BILLED, 'a status that has moved' ),
			'same status'     => array( CycleStatus::PENDING, CycleStatus::PENDING, 'a same-status call' ),
		);
	}

	/**
	 * @testdox transition_cycle() with a valid items snapshot returns false when the status has moved, and writes nothing.
	 */
	public function test_a_moved_status_with_a_valid_link_returns_false(): void {
		$cycle_id = $this->add_pending_cycle();
		$items    = $this->add_snapshot_locked( $this->id, array( 'type' => SnapshotType::ITEMS ) )->get_id();

		$this->assertFalse( $this->transition( $cycle_id, CycleStatus::FAILED, CycleStatus::BILLED, array( 'items_snapshot_id' => $items ) ) );
		$this->assert_cycle( CycleStatus::PENDING, null, '5.00000000', null );
	}

	/**
	 * @testdox add_cycle() and transition_cycle() refuse invalid snapshot ids and totals with their fields.
	 */
	public function test_cycle_writes_validate_the_new_fields(): void {
		$cycle_id = $this->add_pending_cycle();

		$this->assert_validation_errors(
			function (): void {
				$this->add_cycle(
					array(
						'plan_snapshot_id'  => 0,
						'items_snapshot_id' => 0,
					)
				);
			},
			array(
				array( ValidationErrorCode::OUT_OF_BOUNDS, 'plan_snapshot_id', array( 'min' => 1 ) ),
				array( ValidationErrorCode::OUT_OF_BOUNDS, 'items_snapshot_id', array( 'min' => 1 ) ),
			)
		);
		$this->assert_validation_errors(
			function () use ( $cycle_id ): void {
				$this->transition(
					$cycle_id,
					CycleStatus::PENDING,
					CycleStatus::BILLED,
					array(
						'items_snapshot_id' => 0,
						'expected_total'    => 'free',
					)
				);
			},
			array(
				array( ValidationErrorCode::OUT_OF_BOUNDS, 'items_snapshot_id', array( 'min' => 1 ) ),
				array( ValidationErrorCode::INVALID_TYPE, 'expected_total' ),
			)
		);
		$this->assert_cycle( CycleStatus::PENDING, null, '5.00000000', null );
	}

	/**
	 * Create a contract with a currency, released.
	 *
	 * @param string $extension_slug Owning extension.
	 */
	private function create_contract( string $extension_slug = self::EXTENSION_SLUG ): int {
		$contract = $this->create_released(
			array(
				'extension_slug' => $extension_slug,
				'currency'       => 'USD',
			)
		);

		return $contract->get_id();
	}

	/**
	 * Valid plan snapshot args.
	 *
	 * @param array<string, mixed> $overrides Args to add or replace.
	 * @return array<string, mixed>
	 */
	private function snapshot_args( array $overrides = array() ): array {
		return array_merge(
			array(
				'extension_slug' => self::EXTENSION_SLUG,
				'type'           => SnapshotType::PLAN,
				'schema_version' => 1,
				'payload'        => array( 'name' => 'Monthly' ),
			),
			$overrides
		);
	}

	/**
	 * The fixture contract, read through the facade.
	 */
	private function get_contract(): ContractView {
		$contract = Contracts::get( $this->id );
		$this->assertInstanceOf( ContractView::class, $contract );

		return $contract;
	}

	/**
	 * Update the fixture contract.
	 *
	 * @param array<string, mixed> $fields Fields to write.
	 * @param bool                 $locked Whether to pass a lock, taken for the call and released after it.
	 */
	private function update( array $fields, bool $locked = false ): ContractView {
		$lock = $locked ? $this->take_lock( $this->id, 'test' ) : null;
		try {
			$updated = Contracts::update( $this->id, array( 'extension_slug' => self::EXTENSION_SLUG ) + $fields, $lock );
		} finally {
			if ( null !== $lock ) {
				$lock->release();
			}
		}
		$this->assertInstanceOf( ContractView::class, $updated );

		return $updated;
	}

	/**
	 * Create snapshots the fixture contract cannot link as `$type`; return their ids and an unknown one.
	 *
	 * @param string $type Type the link needs.
	 * @return array<string, int>
	 */
	private function create_refused_snapshots( string $type ): array {
		$other_type = SnapshotType::PLAN === $type ? SnapshotType::ITEMS : SnapshotType::PLAN;

		return array(
			'a snapshot of another contract' => $this->add_snapshot_locked( $this->create_contract(), array( 'type' => $type ) )->get_id(),
			'a snapshot of the other type'   => $this->add_snapshot_locked( $this->id, array( 'type' => $other_type ) )->get_id(),
			'an unknown id'                  => 999999,
		);
	}

	/**
	 * Assert that a write is refused because of its snapshot link.
	 *
	 * @param callable $write       Write to run.
	 * @param int      $snapshot_id The refused snapshot id.
	 * @param string   $case_name   Case, for the failure message.
	 */
	private function assert_link_refused( callable $write, int $snapshot_id, string $case_name ): void {
		try {
			$write();
		} catch ( InvalidArgumentException $e ) {
			$this->assertStringContainsString( "Contract {$this->id} has no snapshot {$snapshot_id} of type", $e->getMessage(), $case_name );
			return;
		}

		$this->fail( "Expected the link to be refused: {$case_name}." );
	}

	/**
	 * Link a new plan snapshot, then delete it or make it unreadable, past the engine's own writes.
	 *
	 * @param string $broken `missing` or `unreadable`.
	 */
	private function link_broken_snapshot( string $broken ): void {
		$snapshot_id = $this->add_snapshot_locked( $this->id )->get_id();
		$this->update( array( 'plan_snapshot_id' => $snapshot_id ) );

		$this->break_snapshot( $snapshot_id, $broken );
	}

	/**
	 * Add a billed cycle to the fixture contract.
	 *
	 * @param array<string, mixed> $overrides Cycle fields to add or replace.
	 */
	private function add_cycle( array $overrides = array() ): ?CycleView {
		return $this->add_cycle_locked(
			$this->id,
			array_merge(
				array(
					'status'        => CycleStatus::BILLED,
					'starts_at_gmt' => '2026-01-01 00:00:00',
					'ends_at_gmt'   => '2026-02-01 00:00:00',
					'currency'      => 'USD',
				),
				$overrides
			)
		);
	}

	/**
	 * Add a pending cycle with a total of 5 to the fixture contract and return its id.
	 *
	 * @param array<string, mixed> $overrides Cycle fields to add or replace.
	 */
	private function add_pending_cycle( array $overrides = array() ): int {
		$cycle = $this->add_cycle(
			$overrides + array(
				'status'         => CycleStatus::PENDING,
				'expected_total' => '5',
			)
		);
		$this->assertInstanceOf( CycleView::class, $cycle );

		return $cycle->get_id();
	}

	/**
	 * Transition a cycle.
	 *
	 * @param int                  $cycle_id Cycle id.
	 * @param string               $from     Status the caller read.
	 * @param string               $to       Status to write.
	 * @param array<string, mixed> $fields   Other fields to write.
	 */
	private function transition( int $cycle_id, string $from, string $to, array $fields = array() ): bool {
		return $this->transition_cycle_locked(
			$cycle_id,
			array(
				'from_status' => $from,
				'to_status'   => $to,
			) + $fields
		);
	}

	/**
	 * Assert the stored values of the fixture contract's newest cycle.
	 *
	 * @param string   $status            Expected status.
	 * @param int|null $order_id          Expected order id.
	 * @param string   $expected_total    Expected total, at the stored scale.
	 * @param int|null $items_snapshot_id Expected items snapshot id.
	 */
	private function assert_cycle( string $status, ?int $order_id, string $expected_total, ?int $items_snapshot_id ): void {
		$cycle = Contracts::get_cycles( $this->id, 1 )[0];
		$this->assertSame(
			array( $status, $order_id, $expected_total, $items_snapshot_id ),
			array( $cycle->get_status(), $cycle->get_order_id(), $cycle->get_expected_total(), $cycle->get_items_snapshot_id() )
		);
	}

	/**
	 * The plan and items snapshot ids of a cycle.
	 *
	 * @param CycleView $cycle Cycle.
	 * @return array{0: int|null, 1: int|null}
	 */
	private function get_links( CycleView $cycle ): array {
		return array( $cycle->get_plan_snapshot_id(), $cycle->get_items_snapshot_id() );
	}

	/**
	 * Ids of snapshot views.
	 *
	 * @param array<int, SnapshotView> $views Snapshot views.
	 * @return array<int, int>
	 */
	private function get_ids( array $views ): array {
		return array_map(
			static function ( SnapshotView $view ): int {
				return $view->get_id();
			},
			$views
		);
	}
}
