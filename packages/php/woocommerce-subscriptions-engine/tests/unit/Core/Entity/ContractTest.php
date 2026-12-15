<?php
/**
 * Unit tests for the live Contract entity.
 *
 * Covers the live source-of-truth shape: stable identity plus the live schedule,
 * the plan snapshot link, and the live config values (the four totals
 * and the four stamps). The contract holds no in-memory cycle graph and no generic
 * cycle_count (counters are per-chain and derived from the cycle rows), and
 * origin_order_id may be null.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsEngine\Tests\Unit\Core\Entity;

use PHPUnit\Framework\TestCase;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Contract;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Snapshot;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\StatusRegistry;
use Automattic\WooCommerce\SubscriptionsEngine\Core\ValueObject\PaymentInstrumentRef;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\InvalidInputException;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Support\ValidationErrorCode;
use Automattic\WooCommerce\SubscriptionsEngine\Tests\Unit\AssertsInvalidInput;

/**
 * @covers \Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Contract
 */
class ContractTest extends TestCase {

	use AssertsInvalidInput;

	protected function tearDown(): void {
		StatusRegistry::reset();
		parent::tearDown();
	}

	/**
	 * A complete, valid contract row.
	 *
	 * @return array<string, mixed>
	 */
	private function valid_row(): array {
		return array(
			'id'               => 10,
			'status'           => ContractStatus::ACTIVE,
			'customer_id'      => 1,
			'currency'         => 'USD',
			'selling_plan_id'  => 2,
			'origin_order_id'  => 3,
			'extension_slug'   => 'acme-subs',
			'start_gmt'        => '2026-01-01 00:00:00',
			'next_payment_gmt' => '2026-02-01 00:00:00',
			'plan_snapshot_id' => 11,
			'billing_total'    => '20.00',
			'discount_total'   => '0',
			'shipping_total'   => '5.00',
			'tax_total'        => '2.50',
			'last_payment_gmt' => '2026-01-01 00:00:00',
			'last_attempt_gmt' => '2026-01-01 00:00:00',
			'trial_end_gmt'    => null,
			'end_gmt'          => null,
			'schedule_source'  => Contract::SCHEDULE_SOURCE_ENGINE,
		);
	}

	private function make_contract(): Contract {
		return Contract::create(
			array(
				'status'           => ContractStatus::ACTIVE,
				'customer_id'      => 1,
				'currency'         => 'USD',
				'selling_plan_id'  => 2,
				'origin_order_id'  => 3,
				'extension_slug'   => 'acme-subs',
				'start_gmt'        => '2026-01-01 00:00:00',
				'next_payment_gmt' => '2026-02-01 00:00:00',
			)
		);
	}

	/**
	 * @testdox create() with no attributes yields a draft with no customer, currency, plan or start.
	 */
	public function test_create_with_no_args_is_an_empty_draft(): void {
		$contract = Contract::create( array( 'extension_slug' => 'acme-subs' ) );

		$this->assertSame( ContractStatus::DRAFT, $contract->get_status() );
		$this->assertNull( $contract->get_customer_id() );
		$this->assertNull( $contract->get_currency() );
		$this->assertNull( $contract->get_selling_plan_id() );
		$this->assertNull( $contract->get_start_gmt() );

		$row = $contract->to_storage();
		$this->assertNull( $row['customer_id'] );
		$this->assertNull( $row['currency'] );
		$this->assertNull( $row['selling_plan_id'] );
		$this->assertNull( $row['start_gmt'] );
	}

	/**
	 * @testdox create() rejects a non-zero total without a currency.
	 */
	public function test_create_rejects_a_non_zero_total_without_a_currency(): void {
		$e = $this->assert_invalid_input(
			static function (): void {
				Contract::create(
					array(
						'extension_slug' => 'acme-subs',
						'billing_total'  => '10',
					)
				);
			},
			ValidationErrorCode::REQUIRED,
			'currency'
		);

		$this->assertStringContainsString( 'money totals require a currency', $e->getMessage() );
	}

	/**
	 * @testdox Zero totals need no currency.
	 */
	public function test_zero_totals_need_no_currency(): void {
		$contract = Contract::create(
			array(
				'extension_slug' => 'acme-subs',
				'billing_total'  => '0',
			)
		);

		$this->assertNull( $contract->get_money_currency_error() );
		$this->assertNull( $contract->get_currency() );
	}

	/**
	 * @testdox Clearing the currency while a total is non-zero is refused.
	 */
	public function test_clearing_the_currency_with_a_non_zero_total_is_refused(): void {
		$contract = Contract::create(
			array(
				'extension_slug' => 'acme-subs',
				'currency'       => 'USD',
				'billing_total'  => '10',
			)
		);
		$contract->set_currency( null );

		$error = $contract->get_money_currency_error();
		$this->assertInstanceOf( InvalidInputException::class, $error );
		$this->assertSame( ValidationErrorCode::REQUIRED, $error->get_error_code() );
		$this->assertSame( 'currency', $error->get_field() );
	}

	/**
	 * @testdox create() reports every invalid attribute in one exception.
	 */
	public function test_create_reports_every_invalid_attribute(): void {
		$this->assert_invalid_inputs(
			static function (): void {
				Contract::create(
					array(
						'extension_slug'  => 'acme-subs',
						'status'          => 'never-registered',
						'schedule_source' => 'Not a slug',
						'billing_total'   => '10',
					)
				);
			},
			array(
				array( ValidationErrorCode::NOT_REGISTERED, 'status', array( 'value' => 'never-registered' ) ),
				array( ValidationErrorCode::INVALID_VALUE, 'schedule_source', array() ),
				array( ValidationErrorCode::REQUIRED, 'currency', array() ),
			)
		);
	}

	/**
	 * @testdox create() requires an extension_slug.
	 */
	public function test_create_requires_an_extension_slug(): void {
		$e = $this->assert_invalid_input(
			static function (): void {
				Contract::create( array() );
			},
			ValidationErrorCode::REQUIRED,
			'extension_slug'
		);

		$this->assertStringContainsString( 'Contract: extension_slug is required', $e->getMessage() );
	}

	/**
	 * @testdox create() rejects an empty extension_slug.
	 */
	public function test_create_rejects_an_empty_extension_slug(): void {
		$this->assert_invalid_input(
			static function (): void {
				Contract::create( array( 'extension_slug' => '' ) );
			},
			ValidationErrorCode::REQUIRED,
			'extension_slug'
		);
	}

	/**
	 * @testdox from_storage() hydrates a row with no extension_slug.
	 */
	public function test_from_storage_allows_a_null_extension_slug(): void {
		$contract = Contract::from_storage( array( 'id' => 1 ) );

		$this->assertNull( $contract->get_extension_slug() );
	}

	/**
	 * @testdox The facade setters round-trip their values.
	 */
	public function test_setters_round_trip(): void {
		$contract = Contract::create( array( 'extension_slug' => 'acme-subs' ) );

		$contract->set_customer_id( 7 );
		$contract->set_currency( 'EUR' );
		$contract->set_selling_plan_id( 8 );
		$contract->set_origin_order_id( 9 );
		$contract->set_start_gmt( '2026-03-01 00:00:00' );
		$contract->set_schedule_source( 'my_gateway' );
		$contract->set_items( array( array( 'item_name' => 'Coffee' ), 'skipped' ) );
		$contract->set_addresses( array( Contract::ADDRESS_BILLING => array( 'city' => 'Lisbon' ) ) );

		$this->assertSame( 7, $contract->get_customer_id() );
		$this->assertSame( 'EUR', $contract->get_currency() );
		$this->assertSame( 8, $contract->get_selling_plan_id() );
		$this->assertSame( 9, $contract->get_origin_order_id() );
		$this->assertSame( '2026-03-01 00:00:00', $contract->get_start_gmt() );
		$this->assertSame( 'my_gateway', $contract->get_schedule_source() );
		$this->assertSame( array( array( 'item_name' => 'Coffee' ) ), $contract->get_items() );
		$this->assertSame( array( 'billing' => array( 'city' => 'Lisbon' ) ), $contract->get_addresses() );

		$contract->set_customer_id( null );
		$contract->set_currency( null );
		$contract->set_selling_plan_id( null );
		$contract->set_origin_order_id( null );
		$contract->set_start_gmt( null );

		$this->assertNull( $contract->get_customer_id() );
		$this->assertNull( $contract->get_currency() );
		$this->assertNull( $contract->get_selling_plan_id() );
		$this->assertNull( $contract->get_origin_order_id() );
		$this->assertNull( $contract->get_start_gmt() );
	}

	/**
	 * @testdox set_schedule_source() refuses a source that is not a valid slug.
	 * @dataProvider provide_invalid_schedule_sources
	 *
	 * @param string $schedule_source Invalid schedule source.
	 */
	public function test_set_schedule_source_rejects_an_invalid_slug( string $schedule_source ): void {
		$contract = Contract::create( array( 'extension_slug' => 'acme-subs' ) );

		$e = $this->assert_invalid_input(
			static function () use ( $contract, $schedule_source ): void {
				$contract->set_schedule_source( $schedule_source );
			},
			ValidationErrorCode::INVALID_VALUE,
			'schedule_source'
		);

		$this->assertSame( sprintf( 'Contract: invalid schedule source "%s".', $schedule_source ), $e->getMessage() );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_invalid_schedule_sources(): array {
		return array(
			'empty'         => array( '' ),
			'uppercase'     => array( 'MyGateway' ),
			'space'         => array( 'my gateway' ),
			'dot'           => array( 'my.gateway' ),
			'markup'        => array( '<b>' ),
			'over 64 chars' => array( str_repeat( 'a', 65 ) ),
			'trailing LF'   => array( "my_gateway\n" ),
		);
	}

	/**
	 * @testdox The schedule source defaults to the engine and accepts any slug of 1-64 lowercase letters, digits, underscores or hyphens.
	 */
	public function test_set_schedule_source_accepts_an_open_slug(): void {
		$contract = Contract::create( array( 'extension_slug' => 'acme-subs' ) );

		$this->assertSame( Contract::SCHEDULE_SOURCE_ENGINE, $contract->get_schedule_source() );

		foreach ( array( 'a', 'my-gateway_2', 'woocommerce-subscriptions-lite', str_repeat( 'a', 64 ), Contract::SCHEDULE_SOURCE_ENGINE ) as $schedule_source ) {
			$contract->set_schedule_source( $schedule_source );

			$this->assertSame( $schedule_source, $contract->get_schedule_source() );
		}
	}

	/**
	 * @testdox create() builds a contract from its identity and live config.
	 */
	public function test_create_builds_a_contract_from_its_identity(): void {
		$contract = $this->make_contract();

		$this->assertNull( $contract->get_id() );
		$this->assertSame( ContractStatus::ACTIVE, $contract->get_status() );
		$this->assertSame( 1, $contract->get_customer_id() );
		$this->assertSame( 'USD', $contract->get_currency() );
		$this->assertSame( 2, $contract->get_selling_plan_id() );
		$this->assertSame( 3, $contract->get_origin_order_id() );
		$this->assertSame( 'acme-subs', $contract->get_extension_slug() );
		$this->assertSame( '2026-01-01 00:00:00', $contract->get_start_gmt() );
		$this->assertSame( '2026-02-01 00:00:00', $contract->get_next_payment_gmt() );
		$this->assertSame( Contract::SCHEDULE_SOURCE_ENGINE, $contract->get_schedule_source() );
	}

	/**
	 * @testdox create() defaults the live config to empty values.
	 */
	public function test_create_defaults_live_config(): void {
		$contract = Contract::create(
			array(
				'extension_slug'  => 'acme-subs',
				'customer_id'     => 1,
				'currency'        => 'USD',
				'selling_plan_id' => 2,
				'start_gmt'       => '2026-01-01 00:00:00',
			)
		);

		$this->assertNull( $contract->get_next_payment_gmt() );
		$this->assertNull( $contract->get_origin_order_id() );
		$this->assertNull( $contract->get_plan_snapshot_id() );
		$this->assertSame( '0.00000000', $contract->get_billing_total() );
		$this->assertSame( '0.00000000', $contract->get_discount_total() );
		$this->assertSame( '0.00000000', $contract->get_shipping_total() );
		$this->assertSame( '0.00000000', $contract->get_tax_total() );
		$this->assertNull( $contract->get_last_payment_gmt() );
		$this->assertNull( $contract->get_last_attempt_gmt() );
		$this->assertNull( $contract->get_trial_end_gmt() );
		$this->assertNull( $contract->get_end_gmt() );
	}

	/**
	 * @testdox create() normalizes the live totals to the storage scale.
	 */
	public function test_create_normalizes_live_totals(): void {
		$contract = Contract::create(
			array(
				'extension_slug'  => 'acme-subs',
				'customer_id'     => 1,
				'currency'        => 'USD',
				'selling_plan_id' => 2,
				'origin_order_id' => 3,
				'start_gmt'       => '2026-01-01 00:00:00',
				'billing_total'   => '20.00',
				'discount_total'  => '1.5',
				'shipping_total'  => '5',
				'tax_total'       => '2.345',
			)
		);

		$this->assertSame( '20.00000000', $contract->get_billing_total() );
		$this->assertSame( '1.50000000', $contract->get_discount_total() );
		$this->assertSame( '5.00000000', $contract->get_shipping_total() );
		$this->assertSame( '2.34500000', $contract->get_tax_total() );
	}

	/**
	 * @testdox create() allows a null origin_order_id (a manual/admin contract).
	 */
	public function test_create_allows_a_null_origin_order_id(): void {
		$contract = Contract::create(
			array(
				'extension_slug'  => 'acme-subs',
				'customer_id'     => 1,
				'currency'        => 'USD',
				'selling_plan_id' => 2,
				'start_gmt'       => '2026-01-01 00:00:00',
			)
		);

		$this->assertNull( $contract->get_origin_order_id() );
	}

	/**
	 * @testdox create() rejects an invalid status.
	 */
	public function test_create_rejects_an_invalid_status(): void {
		$this->assert_invalid_input(
			static function (): void {
				Contract::create(
					array(
						'extension_slug'  => 'acme-subs',
						'customer_id'     => 1,
						'currency'        => 'USD',
						'selling_plan_id' => 2,
						'origin_order_id' => 3,
						'start_gmt'       => '2026-01-01 00:00:00',
						'status'          => 'nonsense',
					)
				);
			},
			ValidationErrorCode::NOT_REGISTERED,
			'status',
			array( 'value' => 'nonsense' )
		);
	}

	/**
	 * @testdox create() rejects an invalid schedule source.
	 */
	public function test_create_rejects_an_invalid_schedule_source(): void {
		$this->assert_invalid_input(
			static function (): void {
				Contract::create(
					array(
						'extension_slug'  => 'acme-subs',
						'customer_id'     => 1,
						'currency'        => 'USD',
						'selling_plan_id' => 2,
						'origin_order_id' => 3,
						'start_gmt'       => '2026-01-01 00:00:00',
						'schedule_source' => 'Not a slug',
					)
				);
			},
			ValidationErrorCode::INVALID_VALUE,
			'schedule_source'
		);
	}

	/**
	 * @testdox The payment instrument round-trips through a PaymentInstrumentRef.
	 */
	public function test_payment_instrument_round_trips(): void {
		$contract = $this->make_contract();

		$contract->set_payment_instrument( new PaymentInstrumentRef( 99, 'dummy', 'Dummy Gateway' ) );

		$instrument = $contract->get_payment_instrument();
		$this->assertSame( 99, $instrument->get_token_id() );
		$this->assertSame( 'dummy', $instrument->get_gateway() );
		$this->assertSame( 'Dummy Gateway', $instrument->get_title() );
	}

	/**
	 * @testdox The live schedule is replaceable.
	 */
	public function test_next_payment_schedule_is_replaceable(): void {
		$contract = $this->make_contract();

		$contract->set_next_payment_gmt( '2026-03-01 00:00:00' );
		$this->assertSame( '2026-03-01 00:00:00', $contract->get_next_payment_gmt() );

		$contract->set_next_payment_gmt( null );
		$this->assertNull( $contract->get_next_payment_gmt() );
	}

	/**
	 * @testdox The plan snapshot link and stamps are settable over the contract's life.
	 */
	public function test_plan_snapshot_link_and_stamps_are_settable(): void {
		$contract = $this->make_contract();

		$contract->set_plan_snapshot_id( 11 );
		$contract->set_billing_total( '49.00' );
		$contract->set_discount_total( '1.00' );
		$contract->set_shipping_total( '5.00' );
		$contract->set_tax_total( '2.50' );
		$contract->set_last_payment_gmt( '2026-02-01 00:00:00' );
		$contract->set_last_attempt_gmt( '2026-02-01 00:00:00' );
		$contract->set_trial_end_gmt( '2026-01-15 00:00:00' );
		$contract->set_end_gmt( '2027-01-01 00:00:00' );

		$this->assertSame( 11, $contract->get_plan_snapshot_id() );
		$this->assertSame( '49.00000000', $contract->get_billing_total() );
		$this->assertSame( '1.00000000', $contract->get_discount_total() );
		$this->assertSame( '5.00000000', $contract->get_shipping_total() );
		$this->assertSame( '2.50000000', $contract->get_tax_total() );
		$this->assertSame( '2026-02-01 00:00:00', $contract->get_last_payment_gmt() );
		$this->assertSame( '2026-02-01 00:00:00', $contract->get_last_attempt_gmt() );
		$this->assertSame( '2026-01-15 00:00:00', $contract->get_trial_end_gmt() );
		$this->assertSame( '2027-01-01 00:00:00', $contract->get_end_gmt() );
	}

	/**
	 * @testdox from_storage() hydrates the identity, schedule, refs, and live config.
	 */
	public function test_from_storage_hydrates_the_live_state(): void {
		$contract = Contract::from_storage( $this->valid_row() );

		$this->assertSame( 10, $contract->get_id() );
		$this->assertSame( ContractStatus::ACTIVE, $contract->get_status() );
		$this->assertSame( 1, $contract->get_customer_id() );
		$this->assertSame( 2, $contract->get_selling_plan_id() );
		$this->assertSame( 3, $contract->get_origin_order_id() );
		$this->assertSame( 'acme-subs', $contract->get_extension_slug() );
		$this->assertSame( '2026-02-01 00:00:00', $contract->get_next_payment_gmt() );
		$this->assertSame( 11, $contract->get_plan_snapshot_id() );
		$this->assertSame( '20.00000000', $contract->get_billing_total() );
		$this->assertSame( '0.00000000', $contract->get_discount_total() );
		$this->assertSame( '5.00000000', $contract->get_shipping_total() );
		$this->assertSame( '2.50000000', $contract->get_tax_total() );
		$this->assertSame( '2026-01-01 00:00:00', $contract->get_last_payment_gmt() );
		$this->assertSame( '2026-01-01 00:00:00', $contract->get_last_attempt_gmt() );
		$this->assertNull( $contract->get_trial_end_gmt() );
		$this->assertNull( $contract->get_end_gmt() );
		$this->assertSame( Contract::SCHEDULE_SOURCE_ENGINE, $contract->get_schedule_source() );
	}

	/**
	 * @testdox from_storage() hydrates a manual/admin contract with a null origin order.
	 */
	public function test_from_storage_hydrates_a_null_origin_order(): void {
		$row                    = $this->valid_row();
		$row['origin_order_id'] = null;

		$contract = Contract::from_storage( $row );

		$this->assertNull( $contract->get_origin_order_id() );
	}

	/**
	 * @testdox from_storage() hydrates the plan snapshot, items, and addresses.
	 */
	public function test_from_storage_hydrates_children(): void {
		$snapshot  = $this->make_plan_snapshot();
		$items     = array( array( 'product_id' => 42 ) );
		$addresses = array( 'billing' => array( 'first_name' => 'Ada' ) );

		$contract = Contract::from_storage( $this->valid_row(), $snapshot, $items, $addresses );

		$this->assertSame( $snapshot, $contract->get_plan_snapshot() );
		$this->assertSame( $items, $contract->get_items() );
		$this->assertSame( $addresses, $contract->get_addresses() );
	}

	/**
	 * @testdox from_storage() leaves the plan snapshot null when none is passed.
	 */
	public function test_from_storage_defaults_to_no_plan_snapshot(): void {
		$this->assertNull( Contract::from_storage( $this->valid_row() )->get_plan_snapshot() );
	}

	/**
	 * @testdox to_storage() carries the full live column set.
	 */
	public function test_to_storage_carries_the_live_column_set(): void {
		$row = $this->make_contract()->to_storage();

		// Assert the key SET, not the insertion order: the row's column order is
		// not load-bearing, so canonicalize to avoid a brittle ordering coupling.
		$this->assertEqualsCanonicalizing(
			array(
				'status',
				'customer_id',
				'currency',
				'selling_plan_id',
				'origin_order_id',
				'extension_slug',
				'payment_method',
				'payment_method_title',
				'payment_token_id',
				'start_gmt',
				'next_payment_gmt',
				'next_event_gmt',
				'plan_snapshot_id',
				'billing_total',
				'discount_total',
				'shipping_total',
				'tax_total',
				'last_payment_gmt',
				'last_attempt_gmt',
				'trial_end_gmt',
				'end_gmt',
				'schedule_source',
				'creation_key',
			),
			array_keys( $row )
		);
	}

	/**
	 * @testdox to_storage() does not carry a generic cycle_count column.
	 */
	public function test_to_storage_has_no_generic_cycle_count(): void {
		$row = $this->make_contract()->to_storage();

		$this->assertArrayNotHasKey( 'cycle_count', $row, 'to_storage() must not carry a generic cycle_count; counters are per-chain and derived.' );
	}

	/**
	 * @testdox create() ignores a plan snapshot and its id: a contract without an id has no snapshots.
	 */
	public function test_create_ignores_a_plan_snapshot(): void {
		$contract = Contract::create(
			array(
				'extension_slug'   => 'acme-subs',
				'plan_snapshot_id' => 11,
				'plan_snapshot'    => $this->make_plan_snapshot(),
			)
		);

		$this->assertNull( $contract->get_plan_snapshot_id() );
		$this->assertNull( $contract->get_plan_snapshot() );
	}

	/**
	 * A plan snapshot of the contract of {@see self::valid_row()}.
	 */
	private function make_plan_snapshot(): Snapshot {
		return Snapshot::create(
			array(
				'contract_id'    => 10,
				'type'           => SnapshotType::PLAN,
				'schema_version' => 1,
				'payload'        => array( 'name' => 'Monthly' ),
			)
		);
	}

	/**
	 * @testdox the hydrated plan snapshot is null until set, returns what was set, and is dropped with a new id.
	 */
	public function test_plan_snapshot_hydration_round_trips(): void {
		$contract = $this->make_contract();
		$this->assertNull( $contract->get_plan_snapshot() );

		$snapshot = $this->make_plan_snapshot();
		$contract->set_plan_snapshot( $snapshot );

		$this->assertSame( $snapshot, $contract->get_plan_snapshot() );

		$contract->set_plan_snapshot_id( 99 );
		$this->assertNull( $contract->get_plan_snapshot(), 'A new id drops the snapshot of the previous one.' );
	}

	/**
	 * @testdox the hydrated plan snapshot is not a stored column.
	 */
	public function test_plan_snapshot_is_not_in_to_storage(): void {
		$contract = $this->make_contract();
		$contract->set_plan_snapshot( $this->make_plan_snapshot() );

		$this->assertArrayNotHasKey( 'plan_snapshot', $contract->to_storage(), 'plan_snapshot is a hydrated read-only field, not a stored column.' );
	}

	/**
	 * Hydrate a stored contract row with the given status.
	 *
	 * @param string $status Stored status.
	 */
	private function stored_contract( string $status ): Contract {
		$row           = $this->valid_row();
		$row['status'] = $status;

		return Contract::from_storage( $row );
	}

	/**
	 * @testdox set_status() moves between any two registered statuses (no transition table).
	 */
	public function test_set_status_moves_between_any_registered_statuses(): void {
		$cancelled = $this->stored_contract( ContractStatus::CANCELLED );
		$cancelled->set_status( ContractStatus::ACTIVE );
		$this->assertSame( ContractStatus::ACTIVE, $cancelled->get_status() );

		$pending_cancellation = $this->stored_contract( ContractStatus::PENDING_CANCELLATION );
		$pending_cancellation->set_status( ContractStatus::ON_HOLD );
		$this->assertSame( ContractStatus::ON_HOLD, $pending_cancellation->get_status() );
	}

	/**
	 * @testdox set_status() with the current status is a no-op.
	 */
	public function test_set_status_to_the_same_status_is_a_no_op(): void {
		$contract = $this->make_contract();

		$contract->set_status( ContractStatus::ACTIVE );

		$this->assertSame( ContractStatus::ACTIVE, $contract->get_status() );
	}

	/**
	 * @testdox set_status() rejects an unregistered status and leaves the status unchanged.
	 */
	public function test_set_status_rejects_an_unregistered_status(): void {
		$contract = $this->make_contract();

		try {
			$contract->set_status( 'never-registered' );
			$this->fail( 'Expected an InvalidInputException for an unregistered status.' );
		} catch ( InvalidInputException $e ) {
			$this->assertSame( ValidationErrorCode::NOT_REGISTERED, $e->get_error_code() );
			$this->assertSame( 'status', $e->get_field() );
			$this->assertSame( array( 'value' => 'never-registered' ), $e->get_params() );
			$this->assertSame( ContractStatus::ACTIVE, $contract->get_status() );
		}
	}

	/**
	 * @testdox An extension-registered status is accepted by create() and set_status().
	 */
	public function test_an_extension_registered_status_is_writable(): void {
		StatusRegistry::register( StatusRegistry::KIND_CONTRACT, 'paused-by-merchant' );

		$created = Contract::create(
			array(
				'extension_slug'  => 'acme-subs',
				'customer_id'     => 1,
				'currency'        => 'USD',
				'selling_plan_id' => 2,
				'start_gmt'       => '2026-01-01 00:00:00',
				'status'          => 'paused-by-merchant',
			)
		);
		$this->assertSame( 'paused-by-merchant', $created->get_status() );

		$contract = $this->make_contract();
		$contract->set_status( 'paused-by-merchant' );
		$this->assertSame( 'paused-by-merchant', $contract->get_status() );
	}

	/**
	 * @testdox from_storage() hydrates an unregistered stored status and to_storage() returns it verbatim.
	 */
	public function test_an_unregistered_stored_status_round_trips(): void {
		$contract = $this->stored_contract( 'legacy-paused' );

		$this->assertSame( 'legacy-paused', $contract->get_status() );
		$this->assertSame( 'legacy-paused', $contract->to_storage()['status'] );

		$contract->set_next_payment_gmt( '2026-03-01 00:00:00' );
		// Setting the same unregistered value is a no-op, not a registration failure.
		$contract->set_status( 'legacy-paused' );

		$this->assertSame( 'legacy-paused', $contract->to_storage()['status'] );
	}

	/**
	 * @testdox A creation key round-trips through create(), to_storage() and from_storage().
	 */
	public function test_creation_key_round_trips(): void {
		$contract = Contract::create(
			array(
				'extension_slug' => 'acme-subs',
				'creation_key'   => 'order:42',
			)
		);

		$this->assertSame( 'order:42', $contract->to_storage()['creation_key'] );
		$this->assertSame( 'order:42', Contract::from_storage( $contract->to_storage() )->to_storage()['creation_key'] );
		$this->assertNull( $this->make_contract()->to_storage()['creation_key'] );
	}

	/**
	 * @testdox create() trims surrounding whitespace from a creation key.
	 */
	public function test_create_trims_the_creation_key(): void {
		$contract = Contract::create(
			array(
				'extension_slug' => 'acme-subs',
				'creation_key'   => " order:42 \n",
			)
		);

		$this->assertSame( 'order:42', $contract->to_storage()['creation_key'] );
	}

	/**
	 * @testdox create() rejects an empty, over-long or non-string creation key.
	 * @dataProvider invalid_creation_keys
	 *
	 * @param mixed                $creation_key Invalid creation key.
	 * @param string               $code         Expected error code.
	 * @param array<string, mixed> $params       Expected error params.
	 */
	public function test_create_rejects_an_invalid_creation_key( $creation_key, string $code, array $params ): void {
		$this->assert_invalid_input(
			static function () use ( $creation_key ): void {
				Contract::create(
					array(
						'extension_slug' => 'acme-subs',
						'creation_key'   => $creation_key,
					)
				);
			},
			$code,
			'creation_key',
			$params
		);
	}

	/**
	 * Invalid creation keys.
	 *
	 * @return array<string, array{0: mixed, 1: string, 2: array<string, mixed>}>
	 */
	public function invalid_creation_keys(): array {
		return array(
			'empty'      => array( '', ValidationErrorCode::INVALID_VALUE, array() ),
			'only space' => array( "  \t", ValidationErrorCode::INVALID_VALUE, array() ),
			'192 chars'  => array( str_repeat( 'k', 192 ), ValidationErrorCode::INVALID_VALUE, array() ),
			'101 chars'  => array( str_repeat( 'k', 101 ), ValidationErrorCode::INVALID_VALUE, array() ),
			'non-string' => array( 42, ValidationErrorCode::INVALID_TYPE, array( 'type' => 'string' ) ),
		);
	}

	/**
	 * @testdox A 100-character multibyte creation key is accepted.
	 */
	public function test_create_accepts_a_100_character_multibyte_key(): void {
		$creation_key = str_repeat( 'é', 100 );

		$contract = Contract::create(
			array(
				'extension_slug' => 'acme-subs',
				'creation_key'   => $creation_key,
			)
		);

		$this->assertSame( $creation_key, $contract->to_storage()['creation_key'] );
	}

	/**
	 * @testdox from_storage() exposes the lock state only while the row says the lock is live.
	 */
	public function test_lock_state_follows_the_live_flag(): void {
		$row = array_merge(
			$this->valid_row(),
			array(
				'lock_token'       => 'abcdef0123456789abcdef0123456789',
				'locked_until_gmt' => '2026-02-01 00:10:00',
				'lock_operation'   => 'hold',
			)
		);

		$live = Contract::from_storage( array_merge( $row, array( 'lock_live' => '1' ) ) );
		$this->assertSame(
			array(
				'locked_until_gmt' => '2026-02-01 00:10:00',
				'operation'        => 'hold',
			),
			$live->get_lock_state()
		);

		$this->assertNull( Contract::from_storage( array_merge( $row, array( 'lock_live' => '0' ) ) )->get_lock_state() );
		$this->assertNull( Contract::from_storage( $row )->get_lock_state() );
	}

	/**
	 * @testdox The lock columns and token never reach to_storage().
	 */
	public function test_lock_columns_are_not_in_to_storage(): void {
		$row = array_merge(
			$this->valid_row(),
			array(
				'lock_live'        => 1,
				'lock_token'       => 'abcdef0123456789abcdef0123456789',
				'locked_until_gmt' => '2026-02-01 00:10:00',
				'lock_operation'   => 'hold',
			)
		);

		$stored = Contract::from_storage( $row )->to_storage();

		foreach ( array( 'lock_live', 'lock_token', 'locked_until_gmt', 'lock_operation' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $stored );
		}
		$this->assertStringNotContainsString( 'abcdef0123456789abcdef0123456789', print_r( Contract::from_storage( $row ), true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
	}

	/**
	 * @testdox create() never adopts a caller-supplied lock state.
	 */
	public function test_create_ignores_lock_state(): void {
		$contract = Contract::create(
			array(
				'extension_slug'   => 'acme-subs',
				'lock_live'        => 1,
				'locked_until_gmt' => '2026-02-01 00:10:00',
				'lock_operation'   => 'hold',
			)
		);

		$this->assertNull( $contract->get_lock_state() );
	}
}
