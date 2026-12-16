<?php
/**
 * Customer delete tests.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AfterSaveContext;
use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Abilities\ValidationContext;
use Automattic\WooCommerce\Admin\API\Reports\Customers\DataStore as CustomersDataStore;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Abilities\Domain\CustomerDelete;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Tests the customer-delete ability.
 */
class CustomerDeleteTest extends \WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;
	use HPOSToggleTrait;

	/**
	 * The order storage that was active before the test.
	 *
	 * @var bool|null
	 */
	private ?bool $original_hpos = null;

	/**
	 * An administrator, who may delete users.
	 *
	 * @var int
	 */
	private static $user_id;

	/**
	 * Create the HPOS tables outside the test transaction, since DDL commits implicitly.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$user_id = $factory->user->create( array( 'role' => 'administrator' ) );

		$previous_hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		try {
			self::setup_cot_tables();
			if ( OrderUtil::custom_orders_table_usage_is_enabled() !== $previous_hpos ) {
				OrderHelper::toggle_cot_feature_and_usage( $previous_hpos );
			}
		} finally {
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}

	/**
	 * Log in as the administrator.
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$user_id );
	}

	/**
	 * Restore the order storage a test switched.
	 */
	public function tearDown(): void {
		try {
			if ( null !== $this->original_hpos ) {
				$this->toggle_cot_feature_and_usage( $this->original_hpos );
				$this->original_hpos = null;
			}
		} finally {
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			parent::tearDown();
		}
	}

	/**
	 * Storage modes.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public function storage_modes(): array {
		return array(
			'posts storage' => array( false ),
			'HPOS storage'  => array( true ),
		);
	}

	/**
	 * Run the ability as it is registered.
	 *
	 * @param array $input Ability input.
	 * @return mixed
	 */
	private function execute( array $input ) {
		return wp_get_ability( CustomerDelete::ABILITY_NAME )->execute( $input );
	}

	/**
	 * The customer ID of an order as stored, since the delete unlinks orders with a query that leaves the order caches as they were.
	 *
	 * @param int $order_id Order ID.
	 * @return int
	 */
	private function stored_customer_id( int $order_id ): int {
		global $wpdb;

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$table = OrdersTableDataStore::get_orders_table_name();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT customer_id FROM {$table} WHERE id = %d", $order_id ) );
		}

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_customer_user'", $order_id ) );
	}

	/**
	 * Create a registered user in the Analytics lookup table.
	 *
	 * @param string $role Role of the user.
	 * @return array{0: int, 1: int} Analytics customer ID and user ID.
	 */
	private function registered_customer( string $role = 'customer' ): array {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		CustomersDataStore::update_registered_customer( $user_id );
		return array( (int) CustomersDataStore::get_customer_id_by_user_id( $user_id ), $user_id );
	}

	/**
	 * @testdox Should delete the account, keep its orders as guest orders and count them, trashed orders included.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use the custom orders table.
	 */
	public function test_deletes_customer_and_unlinks_orders( bool $hpos ): void {
		$this->original_hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->toggle_cot_feature_and_usage( $hpos );

		list( $id, $user_id ) = $this->registered_customer();
		$orders               = array();
		foreach ( array( OrderStatus::COMPLETED, OrderStatus::PROCESSING, OrderStatus::PENDING ) as $status ) {
			$order = wc_create_order(
				array(
					'customer_id' => $user_id,
					'status'      => $status,
				)
			);
			$order->set_billing_email( 'ana@example.test' );
			$order->save();
			$orders[] = $order->get_id();
		}
		wc_get_order( $orders[2] )->delete( false );
		wc_create_order( array( 'customer_id' => self::$user_id ) );

		$result = $this->execute( array( 'id' => $id ) );

		$this->assertSame( $id, $result['customer']['id'] );
		$this->assertSame( $user_id, $result['customer']['user_id'] );
		$this->assertSame( 3, $result['customer']['orders_unlinked'], 'Only the orders of the deleted customer count.' );
		$this->assertStringNotContainsString( 'ana@example.test', (string) wp_json_encode( $result ) );
		$this->assertFalse( get_userdata( $user_id ) );
		foreach ( $orders as $order_id ) {
			$this->assertSame( 0, $this->stored_customer_id( $order_id ), 'The order becomes a guest order.' );
			$this->assertSame( 'ana@example.test', wc_get_order( $order_id )->get_billing_email(), 'The order keeps its billing details.' );
		}

		$replay = $this->execute( array( 'id' => $id ) );
		$this->assertSame( 'woocommerce_ability_customer_not_found', $replay->get_error_code(), 'The delete removes the Analytics row, so a repeated call finds nothing.' );
	}

	/**
	 * @testdox Should delete the saved payment methods of the customer.
	 */
	public function test_deletes_saved_payment_methods(): void {
		list( $id, $user_id ) = $this->registered_customer();
		$token                = \WC_Helper_Payment_Token::create_cc_token( $user_id );

		$this->execute( array( 'id' => $id ) );

		$this->assertNull( \WC_Payment_Tokens::get( $token->get_id() ) );
	}

	/**
	 * @testdox Should delete a subscriber, refuse an administrator and a customer who is also one, and delete roles that the REST API filter allows.
	 */
	public function test_role_allowlist(): void {
		add_filter( 'woocommerce_analytics_customer_roles', static fn() => array( 'customer', 'subscriber', 'administrator', 'editor' ) );

		list( $subscriber ) = $this->registered_customer( 'subscriber' );
		$this->assertIsArray( $this->execute( array( 'id' => $subscriber ) ) );

		list( $admin, $admin_user_id ) = $this->registered_customer( 'administrator' );
		$result                        = $this->execute( array( 'id' => $admin ) );
		$this->assertSame( 'woocommerce_ability_customer_role_not_allowed', $result->get_error_code() );
		$this->assertInstanceOf( \WP_User::class, get_userdata( $admin_user_id ) );

		list( $both, $both_user_id ) = $this->registered_customer();
		( new \WP_User( $both_user_id ) )->add_role( 'administrator' );
		$result = $this->execute( array( 'id' => $both ) );
		$this->assertSame( 'woocommerce_ability_customer_role_not_allowed', $result->get_error_code(), 'A customer who is also an administrator is refused.' );
		$this->assertStringContainsString( 'administrator role', $result->get_error_message() );
		$this->assertInstanceOf( \WP_User::class, get_userdata( $both_user_id ) );

		list( $editor ) = $this->registered_customer( 'editor' );
		add_filter( 'woocommerce_rest_customer_allowed_roles', static fn( $roles ) => array_merge( $roles, array( 'editor' ) ) );
		$this->assertIsArray( $this->execute( array( 'id' => $editor ) ) );
	}

	/**
	 * @testdox Should refuse a shop manager by default, and let one with delete_users delete customers only.
	 */
	public function test_shop_manager(): void {
		list( $customer )   = $this->registered_customer();
		list( $subscriber ) = $this->registered_customer( 'subscriber' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );

		$this->assertFalse( CustomerDelete::can_delete_customer( array( 'id' => $customer ) ), 'Shop managers lack delete_users.' );

		add_filter(
			'user_has_cap',
			static function ( $allcaps ) {
				$allcaps['delete_users'] = true;
				return $allcaps;
			}
		);
		$this->assertTrue( CustomerDelete::can_delete_customer( array( 'id' => $customer ) ) );
		$this->assertFalse( CustomerDelete::can_delete_customer( array( 'id' => $subscriber ) ), 'Shop managers manage customers only.' );
	}

	/**
	 * @testdox Should refuse a guest and an unknown customer, and a user who may not delete users.
	 */
	public function test_refuses_guests_unknown_ids_and_users_without_access(): void {
		$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->set_billing_email( 'guest@example.test' );
		$order->save();
		\WC_Helper_Queue::run_all_pending( 'wc-admin-data' );
		$guest = (int) CustomersDataStore::get_guest_id_by_email( 'guest@example.test' );

		$this->assertSame( 'woocommerce_ability_customer_guest', $this->execute( array( 'id' => $guest ) )->get_error_code() );
		$this->assertSame( 'woocommerce_ability_customer_not_found', $this->execute( array( 'id' => $guest + 1000 ) )->get_error_code() );

		list( $id ) = $this->registered_customer();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->assertFalse( CustomerDelete::can_delete_customer( array( 'id' => $id ) ) );
		$this->assertFalse( CustomerDelete::can_delete_customer( array( 'id' => $guest ) ) );
	}

	/**
	 * @testdox Should refuse to run while Analytics is off.
	 */
	public function test_refuses_without_analytics(): void {
		list( $id, $user_id ) = $this->registered_customer();
		update_option( 'woocommerce_analytics_enabled', 'no' );

		$this->assertSame( 'woocommerce_ability_customer_analytics_disabled', $this->execute( array( 'id' => $id ) )->get_error_code() );
		$this->assertInstanceOf( \WP_User::class, get_userdata( $user_id ) );
	}

	/**
	 * @testdox Should let a validator refuse the delete, with the customer marked as deleting.
	 */
	public function test_validator_refuses_delete(): void {
		$deleting = null;
		$this->enable_extensible_abilities(
			static function () use ( &$deleting ) {
				ExtensibleAbilities::register_validator(
					array(
						'resource'  => 'customer',
						'namespace' => 'test-ext',
						'callback'  => static function ( ValidationContext $context ) use ( &$deleting ) {
							$deleting = $context->deleting();
							return new \WP_Error( 'has_subscription', 'The customer has an active subscription.' );
						},
					)
				);
			}
		);
		list( $id, $user_id ) = $this->registered_customer();

		$result = $this->execute( array( 'id' => $id ) );

		$this->assertSame( 'test-ext:has_subscription', $result->get_error_code() );
		$this->assertTrue( $deleting );
		$this->assertInstanceOf( \WP_User::class, get_userdata( $user_id ) );
	}

	/**
	 * @testdox Should give the after-save callbacks the deleted customer, and restore it with a clean cache when one refuses.
	 */
	public function test_refused_after_save_callback_restores_customer(): void {
		$deleted = array();
		$this->enable_extensible_abilities(
			static function () use ( &$deleted ) {
				ExtensibleAbilities::register_after_save(
					array(
						'resource'  => 'customer',
						'namespace' => 'test-ext',
						'callback'  => static function ( AfterSaveContext $context ) use ( &$deleted ) {
							$deleted = array_map( static fn( \WC_Customer $customer ) => $customer->get_id(), $context->deleted() );
							return new \WP_Error( 'test_refused', 'Refused.' );
						},
					)
				);
			}
		);
		list( $id, $user_id ) = $this->registered_customer();
		$order                = wc_create_order( array( 'customer_id' => $user_id ) );

		$result = $this->execute( array( 'id' => $id ) );

		$this->assertWPError( $result );
		$this->assertSame( array( $user_id ), $deleted );
		$this->assertInstanceOf( \WP_User::class, get_userdata( $user_id ), 'The rollback restores the user, and the cache does not hide it.' );
		$this->assertSame( $user_id, $this->stored_customer_id( $order->get_id() ), 'The rollback relinks the order.' );
	}
}
