<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Customers;

use Automattic\WooCommerce\Internal\Customers\SearchService as CustomersSearchService;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\CustomerHelper;
use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Tests for `\Automattic\WooCommerce\Internal\Customers\SearchService` class.
 */
class SearchServiceTest extends \WC_Unit_Test_Case {
	use HPOSToggleTrait;

	/**
	 * Ensure permanent HPOS tables exist before per-test transactions start.
	 */
	public static function wpSetUpBeforeClass(): void {
		self::setup_cot_tables();
	}

	/**
	 * Service instance.
	 *
	 * @var CustomersSearchService;
	 */
	private CustomersSearchService $service;

	/**
	 * Original HPOS status.
	 *
	 * @var bool
	 */
	private bool $original_hpos_status;

	/**
	 * Modify the testing environment.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->service = wc_get_container()->get( CustomersSearchService::class );

		$this->original_hpos_status = OrderUtil::custom_orders_table_usage_is_enabled();
		if ( ! $this->original_hpos_status ) {
			remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
			remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
			$this->toggle_cot_feature_and_usage( true );
		}
	}

	/**
	 * Restore the testing environment.
	 */
	public function tearDown(): void {
		$this->toggle_cot_feature_and_usage( $this->original_hpos_status );

		parent::tearDown();
	}

	/**
	 * Test search when NOT looking up the HPOS order table.
	 *
	 * @return void
	 */
	public function test_find_user_ids_by_billing_email(): void {
		$this->toggle_cot_feature_and_usage( false );

		$customer1 = $this->create_customer( 'customer1', '', 'customer1@example.com' );
		$customer2 = $this->create_customer( 'customer2', '', 'customer2@example.com' );

		$this->assertSame(
			array( $customer1->get_id() ),
			$this->service->find_user_ids_by_billing_email_for_coupons_usage_lookup( array( $customer1->get_billing_email() ) )
		);
		$this->assertSame(
			array( $customer1->get_id(), $customer2->get_id() ),
			$this->service->find_user_ids_by_billing_email_for_coupons_usage_lookup( array( $customer1->get_billing_email(), $customer2->get_billing_email() ) )
		);

		$customer1->delete( true );
		$customer2->delete( true );
	}

	/**
	 * Test search when looking up the HPOS order table.
	 *
	 * @return void
	 */
	public function test_find_user_ids_by_billing_email_with_have_orders_flag(): void {
		$this->toggle_cot_feature_and_usage( true );

		$customer1 = $this->create_customer( 'customer1', '', 'customer1@example.com' );
		$customer2 = $this->create_customer( 'customer2', '', 'customer2@example.com' );
		$order     = $this->create_order_for( $customer1 );

		$this->assertSame(
			array( $customer1->get_id() ),
			$this->service->find_user_ids_by_billing_email_for_coupons_usage_lookup( array( $customer1->get_billing_email() ) )
		);
		$this->assertSame(
			array( $customer1->get_id() ),
			$this->service->find_user_ids_by_billing_email_for_coupons_usage_lookup( array( $customer1->get_billing_email(), $customer2->get_billing_email() ) )
		);

		$order->delete( true );
		$customer1->delete( true );
		$customer2->delete( true );
	}

	/**
	 * @testdox Input without a valid email matches no users, even when blank or invalid billing emails are stored.
	 *
	 * @testWith [true, []]
	 *           [true, [""]]
	 *           [true, ["not-an-email"]]
	 *           [true, ["alice@%-example.com"], "alice@-example.com"]
	 *           [false, []]
	 *           [false, [""]]
	 *           [false, ["not-an-email"]]
	 *           [false, ["alice@%-example.com"], "alice@-example.com"]
	 *
	 * @param bool     $hpos_enabled         Whether HPOS is enabled.
	 * @param string[] $emails               Emails to search for.
	 * @param string   $stored_billing_email Billing email stored for the customer and order.
	 */
	public function test_find_user_ids_by_billing_email_without_valid_emails( bool $hpos_enabled, array $emails, string $stored_billing_email = '' ): void {
		global $wpdb;
		$this->toggle_cot_feature_and_usage( $hpos_enabled );

		$customer = $this->create_customer( 'customer1', '', 'customer1@example.com' );
		if ( $hpos_enabled ) {
			// Saving an order fills a blank billing email from the account, so set it directly.
			$order = $this->create_order_for( $customer );
			$wpdb->update( OrdersTableDataStore::get_orders_table_name(), array( 'billing_email' => $stored_billing_email ), array( 'id' => $order->get_id() ) );
		}
		update_user_meta( $customer->get_id(), 'billing_email', $stored_billing_email );

		$this->assertSame( array(), $this->service->find_user_ids_by_billing_email_for_coupons_usage_lookup( $emails ) );

		if ( $hpos_enabled ) {
			$order->delete( true );
		}
	}

	/**
	 * @testdox Invalid values and string keys in the input do not affect matching of valid emails.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled Whether HPOS is enabled.
	 */
	public function test_find_user_ids_by_billing_email_with_associative_input( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );

		$customer = $this->create_customer( 'customer1', '', 'customer1@example.com' );
		if ( $hpos_enabled ) {
			$order = $this->create_order_for( $customer );
		}

		$this->assertSame(
			array( $customer->get_id() ),
			$this->service->find_user_ids_by_billing_email_for_coupons_usage_lookup(
				array(
					'invalid' => 'not-an-email',
					'primary' => $customer->get_billing_email(),
				)
			)
		);

		if ( $hpos_enabled ) {
			$order->delete( true );
		}
	}

	/**
	 * Wrapper around the helper, as injecting the billing in there cause some tests to fail.
	 *
	 * @param string $username Username.
	 * @param string $password Password.
	 * @param string $email    Email.
	 * @return \WC_Customer
	 */
	private function create_customer( string $username, string $password, string $email ): \WC_Customer {
		$customer = CustomerHelper::create_customer( $username, $password, $email );
		$customer->set_billing_email( $email );
		$customer->save();
		return $customer;
	}

	/**
	 * Wrapper around the helper, as injecting the billing in there cause some tests to fail.
	 *
	 * @param \WC_Customer $customer Customer object.
	 * @return \WC_Order
	 */
	private function create_order_for( \WC_Customer $customer ): \WC_Order {
		$order = new \WC_Order();
		$order->set_customer_id( $customer->get_id() );
		$order->set_billing_email( $customer->get_billing_email( 'edit' ) );
		$order->save();
		return $order;
	}
}
