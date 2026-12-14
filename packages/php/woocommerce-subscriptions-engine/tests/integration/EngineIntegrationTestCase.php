<?php
/**
 * Base test case for engine integration tests.
 *
 * Schema is installed once in the bootstrap; WP_UnitTestCase wraps each test in
 * a transaction and rolls it back, so test rows do not leak between tests.
 *
 * @package Automattic\WooCommerce\SubscriptionsEngine
 */

declare( strict_types=1 );

use Automattic\WooCommerce\SubscriptionsEngine\Api\ContractLock;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Contracts;
use Automattic\WooCommerce\SubscriptionsEngine\Api\Plans;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\ContractView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\CycleView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\PlanView;
use Automattic\WooCommerce\SubscriptionsEngine\Api\View\SnapshotView;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Contract;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\ContractStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\Cycle;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\CycleStatus;
use Automattic\WooCommerce\SubscriptionsEngine\Core\Entity\SnapshotType;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\ContractLockState;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\ContractRepository;
use Automattic\WooCommerce\SubscriptionsEngine\Integration\Storage\SchemaInstaller;

/**
 * Engine integration test case.
 */
abstract class EngineIntegrationTestCase extends WP_UnitTestCase {

	/** Compare JSON objects without depending on MySQL's key order. Preserve list order and scalar types. */
	protected function assert_same_policy( array $expected, array $actual, string $message = '' ): void {
		$this->assertSame( self::sort_object_keys( $expected ), self::sort_object_keys( $actual ), $message );
	}

	private static function sort_object_keys( array $value ): array {
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $entry ) {
			if ( is_array( $entry ) ) {
				$value[ $key ] = self::sort_object_keys( $entry );
			}
		}
		return $value;
	}

	/**
	 * Owner slug of the plans {@see self::make_plan()} creates by default.
	 */
	protected const PLAN_OWNER = 'engine-tests';

	/**
	 * The `$wpdb` error suppression to restore after {@see self::fail_next_query()}.
	 *
	 * @var bool|null
	 */
	private $suppressed_errors = null;

	/**
	 * Return the session's database clock to the server clock after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

		if ( null !== $this->suppressed_errors ) {
			$wpdb->suppress_errors( $this->suppressed_errors );
			$this->suppressed_errors = null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'SET timestamp = DEFAULT' );
		parent::tear_down();
	}

	/**
	 * Pin the session's database clock: `UTC_TIMESTAMP()` returns `$utc` until the next pin
	 * or the end of the test. Contract lock expiry is measured on this clock.
	 *
	 * @param string $utc Moment (UTC, `Y-m-d H:i:s`).
	 */
	protected function pin_db_clock( string $utc ): void {
		global $wpdb;

		$timestamp = ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->getTimestamp();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'SET timestamp = %d', $timestamp ) );
	}

	/**
	 * Take a contract's lock through the facade as its owner, failing the test when the race is lost.
	 *
	 * @param int    $contract_id Contract id.
	 * @param string $operation   Operation label.
	 */
	protected function take_lock( int $contract_id, string $operation ): ContractLock {
		$lock = Contracts::lock( $contract_id, $this->get_extension_slug( $contract_id ), $operation );
		$this->assertNotNull( $lock, 'Expected to take the lock.' );

		return $lock;
	}

	/**
	 * The stored owning extension of a contract, failing the test when it does not exist.
	 *
	 * @param int $contract_id Contract id.
	 */
	protected function get_extension_slug( int $contract_id ): string {
		$contract = Contracts::get( $contract_id );
		$this->assertNotNull( $contract, 'Expected the contract to exist.' );

		return (string) $contract->get_extension_slug();
	}

	/**
	 * Store a snapshot through the facade under a lock taken for the call and released after it.
	 * Defaults to a version 1 plan snapshot of the contract's owner.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $args        `Contracts::add_snapshot()` args to add or replace.
	 */
	protected function add_snapshot_locked( int $contract_id, array $args = array() ): SnapshotView {
		$extension_slug = $this->get_extension_slug( $contract_id );
		$args           = array_merge(
			array(
				'extension_slug' => $extension_slug,
				'type'           => SnapshotType::PLAN,
				'schema_version' => 1,
				'payload'        => array( 'name' => 'Monthly' ),
			),
			$args
		);
		$lock           = Contracts::lock( $contract_id, $extension_slug, 'test' );
		$this->assertNotNull( $lock, 'Expected to take the lock.' );
		try {
			return Contracts::add_snapshot( $contract_id, $args, $lock );
		} finally {
			$lock->release();
		}
	}

	/**
	 * Break a stored snapshot past the engine's own writes.
	 *
	 * @param int    $snapshot_id Snapshot id.
	 * @param string $how         `missing`, `unreadable`, `another contract` or `an items snapshot`.
	 */
	protected function break_snapshot( int $snapshot_id, string $how ): void {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_SNAPSHOTS );
		$where = array( 'id' => $snapshot_id );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		switch ( $how ) {
			case 'missing':
				$changed = $wpdb->delete( $table, $where );
				break;
			case 'unreadable':
				$changed = $wpdb->update( $table, array( 'payload' => 'not json' ), $where );
				break;
			case 'another contract':
				$changed = $wpdb->update( $table, array( 'contract_id' => 999999 ), $where );
				break;
			case 'an items snapshot':
				$changed = $wpdb->update( $table, array( 'type' => SnapshotType::ITEMS ), $where );
				break;
			default:
				$this->fail( "Unknown case {$how}." );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$this->assertSame( 1, $changed );
	}

	/**
	 * A lock's private state, read through reflection (tests only).
	 *
	 * @param ContractLock $lock The lock.
	 */
	protected function lock_state( ContractLock $lock ): ContractLockState {
		$property = new ReflectionProperty( ContractLock::class, 'state' );
		$property->setAccessible( true );
		$state = $property->getValue( $lock );
		$this->assertInstanceOf( ContractLockState::class, $state );

		return $state;
	}

	/**
	 * End a lock's trust window without waiting (the trust clock is monotonic real time).
	 *
	 * @param ContractLock $lock The lock.
	 */
	protected function age_lock_trust( ContractLock $lock ): void {
		$property = new ReflectionProperty( ContractLockState::class, 'trusted_until' );
		$property->setAccessible( true );
		$property->setValue( $this->lock_state( $lock ), 0.0 );
	}

	/**
	 * Create a contract through the facade and release its creation lock, for fixtures that
	 * write to it without a lock.
	 *
	 * @param array<string, mixed> $args `Contracts::create()` fields.
	 */
	protected function create_released( array $args ): ContractView {
		$created = Contracts::create( $args );
		$this->assertIsArray( $created );
		$created['lock']->release();

		return $created['contract'];
	}

	/**
	 * Insert a contract through the repository and release its creation lock.
	 *
	 * @param Contract $contract Contract to insert.
	 * @return int The new contract id.
	 */
	protected function insert_released( Contract $contract ): int {
		$lock = ( new ContractRepository() )->insert( $contract, 'create' );
		$this->assertInstanceOf( ContractLock::class, $lock );
		$lock->release();

		return $lock->get_contract_id();
	}

	/**
	 * `Contracts::add_cycle()` under a lock taken for the call and released after it.
	 *
	 * @param int                  $contract_id Contract id.
	 * @param array<string, mixed> $args        Cycle fields.
	 */
	protected function add_cycle_locked( int $contract_id, array $args ): ?CycleView {
		$lock = $this->take_lock( $contract_id, 'test' );
		try {
			return Contracts::add_cycle( $contract_id, $args + array( 'extension_slug' => $this->get_extension_slug( $contract_id ) ), $lock );
		} finally {
			$lock->release();
		}
	}

	/**
	 * `Contracts::transition_cycle()` under a lock on the cycle's contract, taken for the call and released after it.
	 *
	 * @param int                  $cycle_id Cycle id.
	 * @param array<string, mixed> $args     Transition fields.
	 */
	protected function transition_cycle_locked( int $cycle_id, array $args ): bool {
		$contract_id = $this->get_cycle_contract_id( $cycle_id );
		$lock        = $this->take_lock( $contract_id, 'test' );
		try {
			return Contracts::transition_cycle( $cycle_id, $args + array( 'extension_slug' => $this->get_extension_slug( $contract_id ) ), $lock );
		} finally {
			$lock->release();
		}
	}

	/**
	 * `ContractRepository::append_cycle()` under a lock taken for the call and released after it.
	 *
	 * @param Cycle $cycle Cycle to append.
	 */
	protected function append_cycle_locked( Cycle $cycle ): void {
		$lock = $this->take_lock( $cycle->get_contract_id(), 'test' );
		try {
			( new ContractRepository() )->append_cycle( $cycle, $lock );
		} finally {
			$lock->release();
		}
	}

	/**
	 * `ContractRepository::transition_cycle()` under a lock on the cycle's contract, taken for the call and released after it.
	 *
	 * @param int                  $cycle_id    Cycle id.
	 * @param string               $from_status Status the caller read.
	 * @param string               $to_status   Status to write.
	 * @param array<string, mixed> $changes     Values to write with the status.
	 */
	protected function transition_cycle_row_locked( int $cycle_id, string $from_status, string $to_status, array $changes = array() ): bool {
		$lock = $this->take_lock( $this->get_cycle_contract_id( $cycle_id ), 'test' );
		try {
			return ( new ContractRepository() )->transition_cycle( $cycle_id, $from_status, $to_status, $changes, $lock );
		} finally {
			$lock->release();
		}
	}

	/**
	 * The contract id a stored cycle belongs to.
	 *
	 * @param int $cycle_id Cycle id.
	 */
	protected function get_cycle_contract_id( int $cycle_id ): int {
		global $wpdb;

		$table = SchemaInstaller::get_table_name( SchemaInstaller::TABLE_CYCLES );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$contract_id = $wpdb->get_var( $wpdb->prepare( "SELECT contract_id FROM {$table} WHERE id = %d", $cycle_id ) );
		$this->assertIsNumeric( $contract_id, "Cycle {$cycle_id} exists." );

		return (int) $contract_id;
	}

	/**
	 * The statements `$run` sends to the database, in order.
	 *
	 * @param callable $run Code under test.
	 * @return array<int, string>
	 */
	protected function statements_during( callable $run ): array {
		$statements = array();
		$record     = static function ( $query ) use ( &$statements ) {
			$statements[] = (string) $query;
			return $query;
		};
		add_filter( 'query', $record );
		try {
			$run();
		} finally {
			remove_filter( 'query', $record );
		}

		return $statements;
	}

	/**
	 * Assert that no statement inserts into `$table` while reading it, and that no read takes
	 * a lock: the shapes that gap-lock the index and deadlock concurrent inserts.
	 *
	 * @param array<int, string> $statements Statements sent.
	 * @param string             $table      Table name.
	 */
	protected function assert_no_self_table_insert_select( array $statements, string $table ): void {
		$name = preg_quote( $table, '/' );
		foreach ( $statements as $statement ) {
			if ( 1 === preg_match( '/^\s*INSERT\s+INTO\s+`?' . $name . '`?\s/i', $statement ) ) {
				$this->assertSame( 0, preg_match( '/\bFROM\s+`?' . $name . '`?[\s)]/i', $statement ), "An insert into {$table} reads the same table." );
			}
			$this->assertSame( 0, preg_match( '/\bFOR\s+UPDATE\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i', $statement ), 'A read takes a lock.' );
		}
	}

	/**
	 * Call a private method, for engine internals no public path reaches in the case a test needs.
	 *
	 * @param object $instance The object.
	 * @param string $method   Method name.
	 * @param mixed  ...$args  Arguments.
	 * @return mixed
	 */
	protected function call_private( object $instance, string $method, ...$args ) {
		$reflection = new ReflectionMethod( $instance, $method );
		$reflection->setAccessible( true );

		return $reflection->invoke( $instance, ...$args );
	}

	/**
	 * Whether the contract exists and who holds its lock (the repository's private holder read).
	 *
	 * @param int $contract_id Contract id.
	 * @return array{exists: bool, operation: ?string}
	 */
	protected function get_lock_holder( int $contract_id ): array {
		$holder = $this->call_private( new ContractRepository(), 'get_lock_holder', $contract_id );
		$this->assertIsArray( $holder );

		return array(
			'exists'    => (bool) ( $holder['exists'] ?? false ),
			'operation' => is_string( $holder['operation'] ?? null ) ? $holder['operation'] : null,
		);
	}

	/**
	 * Run the repository's private child-write fence on `$lock`.
	 *
	 * @param ContractLock $lock The lock.
	 */
	protected function fence_children( ContractLock $lock ): void {
		$this->call_private( new ContractRepository(), 'fence_children', $lock );
	}

	/**
	 * Make the next `$times` statements starting with `$prefix` match no row, as if their fence
	 * refused them.
	 *
	 * @param string $prefix Start of the statement to refuse.
	 * @param int    $times  How many matching statements to refuse.
	 */
	protected function refuse_next_write( string $prefix, int $times = 1 ): void {
		$refuse = static function ( $query ) use ( $prefix, &$times, &$refuse ) {
			if ( is_string( $query ) && 0 === strpos( ltrim( $query ), $prefix ) ) {
				if ( --$times < 1 ) {
					remove_filter( 'query', $refuse );
				}
				return $query . ' AND 0 = 1';
			}
			return $query;
		};
		add_filter( 'query', $refuse );
	}

	/**
	 * Replace the next statement matching `$pattern` (after `$skip` matches) with invalid SQL, so
	 * it fails with a database error. Error output is suppressed until the test ends.
	 *
	 * @param string $pattern Regex the statement to break must match.
	 * @param int    $skip    Matching statements to let through first.
	 */
	protected function fail_next_query( string $pattern, int $skip = 0 ): void {
		global $wpdb;

		$break = static function ( $query ) use ( $pattern, &$skip, &$break ) {
			if ( is_string( $query ) && 1 === preg_match( $pattern, $query ) && 0 === $skip-- ) {
				remove_filter( 'query', $break );
				return 'SELECT * FROM table_that_does_not_exist_for_tests';
			}
			return $query;
		};
		add_filter( 'query', $break );

		if ( null === $this->suppressed_errors ) {
			$this->suppressed_errors = $wpdb->suppress_errors( true );
		}
	}

	/**
	 * Create a plan through the plan facade: a monthly billing payload owned by
	 * {@see self::PLAN_OWNER} unless overridden.
	 *
	 * @param array<string, mixed> $overrides `Plans::create()` args to replace.
	 * @return int The plan id.
	 */
	protected function make_plan( array $overrides = array() ): int {
		$plan = Plans::create(
			array_merge(
				array(
					'extension_slug' => self::PLAN_OWNER,
					'name'           => 'Monthly',
					'billing_policy' => array(
						'period'   => 'month',
						'interval' => 1,
					),
				),
				$overrides
			)
		);

		return $plan->get_id();
	}

	/**
	 * Run `$run` and return the context of every engine log entry at `$level` it wrote whose
	 * context matches `$context_match` (for example a contract id). Matching on source, level and
	 * context, not message text, keeps the assertions valid when a message is reworded.
	 *
	 * @param string               $level         Log level, e.g. `warning`.
	 * @param array<string, mixed> $context_match Context keys and values every returned entry carries.
	 * @param callable             $run           Code under test.
	 * @return array<int, array<string, mixed>> Contexts of the matching entries, in log order.
	 */
	protected function capture_engine_log( string $level, array $context_match, callable $run ): array {
		$entries = array();
		$capture = static function ( $message, $entry_level, $context ) use ( &$entries, $level, $context_match ) {
			if ( $level !== $entry_level || ! is_array( $context ) || 'woocommerce-subscriptions-engine' !== ( $context['source'] ?? null ) ) {
				return $message;
			}
			foreach ( $context_match as $key => $value ) {
				if ( ! array_key_exists( $key, $context ) || $value !== $context[ $key ] ) {
					return $message;
				}
			}
			$entries[] = $context;

			return $message;
		};
		add_filter( 'woocommerce_logger_log_message', $capture, 10, 3 );

		try {
			$run();
		} finally {
			remove_filter( 'woocommerce_logger_log_message', $capture, 10 );
		}

		return $entries;
	}

	/**
	 * Read a plan through the plan facade, asserting it exists.
	 *
	 * @param int $plan_id Plan id.
	 */
	protected function plan_view( int $plan_id ): PlanView {
		$plan = Plans::get( $plan_id );
		$this->assertInstanceOf( PlanView::class, $plan );

		return $plan;
	}

	/**
	 * Sign up a contract for a paid order on `$plan` through the contracts facade, the way an
	 * extension maps its checkout: create a draft from explicit order fields,
	 * record cycle 1 (billed, linked to the order), then activate. An order without a
	 * customer gets a new one.
	 *
	 * @param WC_Order             $order     Saved, paid order.
	 * @param PlanView             $plan      Saved selling plan.
	 * @param array<string, mixed> $overrides `Contracts::create()` fields to replace; `status` is the final status.
	 * @return int The contract id.
	 */
	protected function sign_up_from_order( WC_Order $order, PlanView $plan, array $overrides = array() ): int {
		if ( $order->get_customer_id() <= 0 ) {
			$customer_id = self::factory()->user->create();
			$this->assertIsInt( $customer_id );
			$order->set_customer_id( $customer_id );
			$order->save();
		}

		$paid  = $order->get_date_paid();
		$start = null !== $paid
			? new DateTimeImmutable( '@' . $paid->getTimestamp() )
			: new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		// The engine does not read the plan's cadence, so the fixture bills monthly like make_plan().
		$next_payment = $start->setTimezone( new DateTimeZone( 'UTC' ) )->modify( '+1 month' );

		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$items[] = array(
					'item_name'    => $item->get_name(),
					'item_type'    => 'line_item',
					'product_id'   => $item->get_product_id(),
					'variation_id' => $item->get_variation_id(),
					'quantity'     => (string) $item->get_quantity(),
					'subtotal'     => (string) $item->get_subtotal(),
					'total'        => (string) $item->get_total(),
					'taxes'        => $item->get_taxes(),
				);
			}
		}

		$tokens   = $order->get_payment_tokens();
		$token_id = array() !== $tokens ? (int) end( $tokens ) : 0;

		$args = array_merge(
			array(
				'extension_slug'       => (string) $plan->get_extension_slug(),
				'customer_id'          => $order->get_customer_id(),
				'currency'             => $order->get_currency(),
				'selling_plan_id'      => $plan->get_id(),
				'origin_order_id'      => $order->get_id(),
				'payment_method'       => '' !== $order->get_payment_method() ? $order->get_payment_method() : null,
				'payment_method_title' => '' !== $order->get_payment_method_title() ? $order->get_payment_method_title() : null,
				'payment_token_id'     => $token_id > 0 ? $token_id : null,
				'start_gmt'            => $start,
				'next_payment_gmt'     => $next_payment,
				'billing_total'        => (string) $order->get_total(),
				'discount_total'       => (string) $order->get_total_discount(),
				'shipping_total'       => (string) $order->get_shipping_total(),
				'tax_total'            => (string) $order->get_total_tax(),
				'items'                => $items,
				'addresses'            => array(
					'billing'  => $order->get_address( 'billing' ),
					'shipping' => $order->get_address( 'shipping' ),
				),
			),
			$overrides
		);

		$status         = $args['status'] ?? ContractStatus::ACTIVE;
		$args['status'] = ContractStatus::DRAFT;

		$created = Contracts::create( $args );
		$this->assertIsArray( $created );
		$view = $created['contract'];
		$lock = $created['lock'];
		$id   = $view->get_id();

		Contracts::add_cycle(
			$id,
			array(
				'extension_slug' => (string) $plan->get_extension_slug(),
				'status'         => CycleStatus::BILLED,
				'count'          => 1,
				'order_id'       => $order->get_id(),
				'starts_at_gmt'  => (string) $view->get_start_gmt(),
				'ends_at_gmt'    => (string) $view->get_next_payment_gmt(),
				'expected_total' => $view->get_billing_total(),
				'currency'       => $view->get_currency(),
			),
			$lock
		);
		Contracts::update(
			$id,
			array(
				'extension_slug' => (string) $plan->get_extension_slug(),
				'status'         => $status,
			),
			$lock
		);
		$lock->release();

		return $id;
	}
}
