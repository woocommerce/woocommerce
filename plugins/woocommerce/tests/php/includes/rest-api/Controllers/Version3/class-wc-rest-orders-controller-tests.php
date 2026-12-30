<?php

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Enums\OrderItemType;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\TaxBasedOn;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareUnitTestSuiteTrait;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\OrderItemCostInputs;
use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
use Automattic\WooCommerce\Proxies\LegacyProxy;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\CouponHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use Automattic\WooCommerce\Tests\Helpers\MetaDataAssertionTrait;
use Automattic\WooCommerce\Utilities\OrderUtil;

require_once __DIR__ . '/Fixtures/class-wc-rest-orders-controller-rejecting-order-item-product.php';

/**
 * class WC_REST_Orders_Controller_Tests.
 * Orders Controller tests for V3 REST API.
 */
class WC_REST_Orders_Controller_Tests extends WC_REST_Unit_Test_Case {
	use HPOSToggleTrait;
	use CogsAwareUnitTestSuiteTrait;
	use MetaDataAssertionTrait;

	/**
	 * HPOS state captured at setUp so tearDown can restore it.
	 *
	 * @var bool
	 */
	private $cot_state;

	/**
	 * Administrator ID used to authenticate requests.
	 *
	 * @var int
	 */
	protected static $administrator_id;

	/**
	 * Create immutable class fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create(
			array(
				'role' => 'administrator',
			)
		);
	}

	/**
	 * Setup our test server, endpoints, and user info.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->endpoint = new WC_REST_Orders_Controller();
		$this->user     = self::$administrator_id;
		wp_set_current_user( $this->user );

		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->cot_state = OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Tear down test environment.
	 */
	public function tearDown(): void {
		unregister_post_type( 'shop_test' );

		foreach ( array( 'test/rest-floor', 'test/rest-gift-wrap', 'test/rest-notes' ) as $field_id ) {
			__internal_woocommerce_blocks_deregister_checkout_field( $field_id );
		}

		$this->toggle_cot_feature_and_usage( $this->cot_state );

		parent::tearDown();
	}

	/**
	 * Get all expected fields.
	 *
	 * @param bool $with_cogs_enabled True to return the fields expected when the Cost of Goods Sold feature is enabled.
	 */
	public function get_expected_response_fields( bool $with_cogs_enabled ) {
		$fields = array(
			'id',
			'parent_id',
			'number',
			'order_key',
			'created_via',
			'version',
			'status',
			'currency',
			'date_created',
			'date_created_gmt',
			'date_modified',
			'date_modified_gmt',
			'discount_total',
			'discount_tax',
			'shipping_total',
			'shipping_tax',
			'cart_tax',
			'total',
			'total_tax',
			'prices_include_tax',
			'customer_id',
			'customer_ip_address',
			'customer_user_agent',
			'customer_note',
			'billing',
			'shipping',
			'payment_method',
			'payment_method_title',
			'transaction_id',
			'date_paid',
			'date_paid_gmt',
			'date_completed',
			'date_completed_gmt',
			'cart_hash',
			'meta_data',
			'line_items',
			'tax_lines',
			'shipping_lines',
			'fee_lines',
			'coupon_lines',
			'currency_symbol',
			'refunds',
			'payment_url',
			'is_editable',
			'needs_payment',
			'needs_processing',
			'additional_checkout_fields',
		);

		if ( $with_cogs_enabled ) {
			$fields[] = 'cost_of_goods_sold';
		}

		return $fields;
	}

	/**
	 * @testWith [true]
	 *           [false]
	 *
	 * Test that all expected response fields are present.
	 * Note: This has fields hardcoded intentionally instead of fetching from schema to test for any bugs in schema result. Add new fields manually when added to schema.
	 *
	 * @param bool $with_cogs_enabled True to test with the Cost of Goods Sold feature enabled.
	 */
	public function test_orders_api_get_all_fields( bool $with_cogs_enabled ) {
		if ( $with_cogs_enabled ) {
			$this->enable_cogs_feature();
		}

		$expected_response_fields = $this->get_expected_response_fields( $with_cogs_enabled );

		$order    = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order( $this->user );
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) );

		$this->assertEquals( 200, $response->get_status() );

		$response_fields = array_keys( $response->get_data() );

		$this->assertEmpty( array_diff( $expected_response_fields, $response_fields ), 'These fields were expected but not present in API response: ' . print_r( array_diff( $expected_response_fields, $response_fields ), true ) );

		$this->assertEmpty( array_diff( $response_fields, $expected_response_fields ), 'These fields were not expected in the API response: ' . print_r( array_diff( $response_fields, $expected_response_fields ), true ) );
	}

	/**
	 * @testWith [true]
	 *
	 * Test that all fields are returned when requested one by one.
	 *
	 * @param bool $with_cogs_enabled True to test with the Cost of Goods Sold feature enabled.
	 */
	public function test_orders_get_each_field_one_by_one( bool $with_cogs_enabled ) {
		if ( $with_cogs_enabled ) {
			$this->enable_cogs_feature();
		}

		$expected_response_fields = $this->get_expected_response_fields( $with_cogs_enabled );
		$order                    = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order( $this->user );

		foreach ( $expected_response_fields as $field ) {
			$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() );
			$request->set_param( '_fields', $field );
			$response = $this->server->dispatch( $request );
			$this->assertEquals( 200, $response->get_status() );
			$response_fields = array_keys( $response->get_data() );

			$this->assertContains( $field, $response_fields, "Field $field was expected but not present in order API response." );
		}
	}

	/**
	 * Tests getting all orders with the REST API.
	 *
	 * @return void
	 */
	public function test_orders_get_all(): void {
		// Create a few orders.
		foreach ( range( 1, 5 ) as $i ) {
			$order = new \WC_Order();
			$order->save();
		}

		$request  = new \WP_REST_Request( 'GET', '/wc/v3/orders' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertCount( 5, $response->get_data() );
	}

	/**
	 * Tests filtering with the 'before' and 'after' params.
	 *
	 * @return void
	 */
	public function test_orders_date_filtering(): void {
		$time_before_orders = time();

		// Create a few orders for testing.
		$order_ids = array();
		foreach ( range( 1, 5 ) as $i ) {
			$order = new \WC_Order();
			$order->save();

			$order_ids[] = $order->get_id();
		}

		$time_after_orders = time() + HOUR_IN_SECONDS;

		$request = new \WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'dates_are_gmt', 1 );

		// No date params should return all orders.
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertCount( 5, $response->get_data() );

		// There are no orders before `$time_before_orders`.
		$request->set_param( 'before', gmdate( DateTime::ATOM, $time_before_orders ) );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertCount( 0, $response->get_data() );

		// All orders are before `$time_after_orders`.
		$request->set_param( 'before', gmdate( DateTime::ATOM, $time_after_orders ) );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertCount( 5, $response->get_data() );
	}

	/**
	 * @testdox GMT date filters should treat a date with an explicit offset as the same instant on a non-UTC site.
	 *
	 * @dataProvider data_provider_gmt_date_filters_with_offset
	 *
	 * @param bool   $hpos_enabled   Whether HPOS is the authoritative order storage.
	 * @param string $param          The date filter parameter.
	 * @param string $value          The date filter value.
	 * @param bool   $expect_matched Whether the order should be returned.
	 */
	public function test_orders_gmt_date_filters_respect_explicit_offsets( bool $hpos_enabled, string $param, string $value, bool $expect_matched ): void {
		global $wpdb;

		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		update_option( 'timezone_string', 'Europe/Athens' );

		$utc_date = '2026-09-24 14:40:20';
		$order    = new WC_Order();
		$order->set_date_created( strtotime( $utc_date . ' UTC' ) );
		$order->save();

		// Saving stamps the current time as the modification date, so pin it in storage.
		if ( $hpos_enabled ) {
			$wpdb->update( OrdersTableDataStore::get_orders_table_name(), array( 'date_updated_gmt' => $utc_date ), array( 'id' => $order->get_id() ) );
		} else {
			$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $utc_date ), array( 'ID' => $order->get_id() ) );
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'include', array( $order->get_id() ) );
		$request->set_param( 'dates_are_gmt', true );
		$request->set_param( $param, $value );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			$expect_matched ? array( $order->get_id() ) : array(),
			wp_list_pluck( $response->get_data(), 'id' ),
			"Order modified and created at {$utc_date} UTC should " . ( $expect_matched ? '' : 'not ' ) . "match {$param}={$value}."
		);
	}

	/**
	 * Data provider for test_orders_gmt_date_filters_respect_explicit_offsets.
	 *
	 * @return array
	 */
	public function data_provider_gmt_date_filters_with_offset(): array {
		$cases = array(
			'after, Z'                   => array( 'after', '2026-09-24T14:39:52Z', true ),
			'before, Z'                  => array( 'before', '2026-09-24T14:39:52Z', false ),
			'modified_after, Z'          => array( 'modified_after', '2026-09-24T14:39:52Z', true ),
			'modified_before, Z'         => array( 'modified_before', '2026-09-24T14:39:52Z', false ),
			'modified_after, +02:00'     => array( 'modified_after', '2026-09-24T16:00:00+02:00', true ),
			'modified_before, +02:00'    => array( 'modified_before', '2026-09-24T16:00:00+02:00', false ),
			'modified_after, no offset'  => array( 'modified_after', '2026-09-24T14:39:52', true ),
			'modified_before, no offset' => array( 'modified_before', '2026-09-24T14:39:52', false ),
			// Boundaries between the order's UTC and local times only match when the GMT columns are compared.
			'after, Z, later'            => array( 'after', '2026-09-24T15:00:00Z', false ),
			'before, Z, later'           => array( 'before', '2026-09-24T15:00:00Z', true ),
			'modified_after, Z, later'   => array( 'modified_after', '2026-09-24T15:00:00Z', false ),
			'modified_before, Z, later'  => array( 'modified_before', '2026-09-24T15:00:00Z', true ),
		);

		$storage_modes = array(
			'HPOS'  => true,
			'posts' => false,
		);

		$data = array();
		foreach ( $storage_modes as $storage => $hpos_enabled ) {
			foreach ( $cases as $label => $case ) {
				$data[ "{$storage}: {$label}" ] = array_merge( array( $hpos_enabled ), $case );
			}
		}

		return $data;
	}

	/**
	 * @testdox GMT date filters should pass offset dates to the object query filter as UTC, and other dates unchanged.
	 *
	 * @testWith ["2026-09-24T14:39:52Z", "2026-09-24 14:39:52"]
	 *           ["2026-09-24T16:39:52+02:00", "2026-09-24 14:39:52"]
	 *           ["2026-09-24T16:39:52+02", "2026-09-24 14:39:52"]
	 *           ["2026-09-24T09:09:52-05:30", "2026-09-24 14:39:52"]
	 *           ["2026-09-24T14:39:52.750Z", "2026-09-24 14:39:52"]
	 *           ["2026-09-25T00:30:00+03:00", "2026-09-24 21:30:00"]
	 *           ["2026-09-24T14:39:52", "2026-09-24T14:39:52"]
	 *           ["2026-09-24 14:39:52", "2026-09-24 14:39:52"]
	 *           ["2026-09-24T14:39:52.123", "2026-09-24T14:39:52.123"]
	 *
	 * @param string $value    The date filter value.
	 * @param string $expected The value expected in the object query.
	 */
	public function test_orders_gmt_date_filters_pass_utc_values_to_object_query( string $value, string $expected ): void {
		update_option( 'timezone_string', 'Europe/Athens' );

		$date_query = null;
		add_filter(
			'woocommerce_rest_shop_order_object_query',
			function ( $args ) use ( &$date_query ) {
				$date_query = $args['date_query'] ?? null;
				return $args;
			}
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'dates_are_gmt', true );
		$request->set_param( 'after', $value );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains(
			array(
				'column' => 'post_date_gmt',
				'after'  => $expected,
			),
			$date_query
		);
	}

	/**
	 * Tests creating an order.
	 */
	public function test_orders_create(): void {
		$product                  = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product();
		$order_params             = array(
			'payment_method'       => WC_Gateway_BACS::ID,
			'payment_method_title' => 'Direct Bank Transfer',
			'set_paid'             => true,
			'billing'              => array(
				'first_name' => 'John',
				'last_name'  => 'Doe',
				'address_1'  => '969 Market',
				'address_2'  => '',
				'city'       => 'San Francisco',
				'state'      => 'CA',
				'postcode'   => '94103',
				'country'    => 'US',
				'email'      => 'john.doe@example.com',
				'phone'      => '(555) 555-5555',
			),
			'line_items'           => array(
				array(
					'product_id' => $product->get_id(),
					'quantity'   => 3,
				),
			),
		);
		$order_params['shipping'] = $order_params['billing'];

		$request = new \WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params( $order_params );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 201, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'id', $data );
		$this->assertEquals( OrderStatus::PROCESSING, $data['status'] );

		wp_cache_flush();

		// Fetch the order and compare some data.
		$order = wc_get_order( $data['id'] );
		$this->assertNotEmpty( $order );

		$this->assertEquals( (float) ( $product->get_price() * 3 ), (float) $order->get_total() );
		$this->assertEquals( $order_params['payment_method'], $order->get_payment_method( 'edit' ) );

		foreach ( array_keys( $order_params['billing'] ) as $address_key ) {
			$this->assertEquals( $order_params['billing'][ $address_key ], $order->{"get_billing_{$address_key}"}( 'edit' ) );
		}
	}

	/**
	 * @testdox Creating an order keeps the entered tax-inclusive price when non-base price adjustment is off.
	 * @dataProvider orders_create_non_base_location_cases
	 *
	 * @param array $extra_params  Extra order params to send.
	 * @param bool  $has_customer  Whether the order has a customer with a saved base-country address.
	 * @param float $expected_rate Tax rate the line price should exclude.
	 */
	public function test_orders_create_keeps_tax_inclusive_price_when_non_base_prices_are_not_adjusted( array $extra_params, bool $has_customer, float $expected_rate ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_default_country', 'BE' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		add_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false' );

		$rates = array(
			'BE' => '6.0000',
			'NL' => '9.0000',
		);
		foreach ( $rates as $country => $rate ) {
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => $country,
					'tax_rate'          => $rate,
					'tax_rate_name'     => "$country VAT",
					'tax_rate_priority' => 1,
					'tax_rate_class'    => '',
				)
			);
		}

		$product      = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '24',
				'price'         => '24',
			)
		);
		$order_params = array(
			'billing'    => array( 'country' => 'NL' ),
			'line_items' => array(
				array(
					'product_id' => $product->get_id(),
					'quantity'   => 1,
				),
			),
		) + $extra_params;

		if ( $has_customer ) {
			$customer = WC_Helper_Customer::create_customer( 'rest-tax-location-customer', wp_generate_password(), 'rest-tax-location@example.com' );
			$customer->set_billing_country( 'BE' );
			$customer->save();
			$order_params['customer_id'] = $customer->get_id();
		}

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params( $order_params );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 201, $response->get_status(), 'Creating the order should return HTTP 201.' );

		$order = wc_get_order( $response->get_data()['id'] );
		$item  = current( $order->get_items() );
		// The line is split into whole cents at the order location's rate: 24 less its rounded tax.
		$this->assertEqualsWithDelta( 24 - round( 24 * $expected_rate / ( 1 + $expected_rate ), 2 ), (float) $item->get_subtotal(), 0.0001, 'The line price should exclude the tax rate for the order location.' );
		$this->assertEquals( 24, (float) $order->get_total(), 'The order total should match the entered tax-inclusive price.' );
	}

	/**
	 * Cases for the non-base location price test. Billing is NL (9%), the store base is BE (6%).
	 *
	 * @return array
	 */
	public function orders_create_non_base_location_cases(): array {
		return array(
			'guest'                  => array( array(), false, 0.09 ),
			'customer saved in BE'   => array( array(), true, 0.09 ),
			'local pickup uses base' => array(
				array(
					'shipping_lines' => array(
						array(
							'method_id'    => 'local_pickup',
							'method_title' => 'Local pickup',
							'total'        => '0',
						),
					),
				),
				false,
				0.06,
			),
		);
	}

	/**
	 * Order statuses accepted when creating through the V3 route.
	 *
	 * @return array<string, array{string|null, string}>
	 */
	public function order_create_statuses(): array {
		return array(
			'default pending'     => array( null, OrderStatus::PENDING ),
			'explicit pending'    => array( OrderStatus::PENDING, OrderStatus::PENDING ),
			'explicit processing' => array( OrderStatus::PROCESSING, OrderStatus::PROCESSING ),
			'explicit on-hold'    => array( OrderStatus::ON_HOLD, OrderStatus::ON_HOLD ),
			'explicit completed'  => array( OrderStatus::COMPLETED, OrderStatus::COMPLETED ),
			'explicit cancelled'  => array( OrderStatus::CANCELLED, OrderStatus::CANCELLED ),
			'explicit refunded'   => array( OrderStatus::REFUNDED, OrderStatus::REFUNDED ),
			'explicit failed'     => array( OrderStatus::FAILED, OrderStatus::FAILED ),
		);
	}

	/**
	 * @testdox Creating an order through the V3 route returns and persists the requested status.
	 *
	 * @dataProvider order_create_statuses
	 *
	 * @param string|null $requested_status Status supplied in the request, or null for the default.
	 * @param string      $expected_status Expected response and persisted status.
	 */
	public function test_orders_create_status_matrix( $requested_status, string $expected_status ): void {
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params( null === $requested_status ? array() : array( 'status' => $requested_status ) );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status(), 'Creating the order should return HTTP 201.' );
		$this->assertIsInt( $data['id'], 'The create response should contain an integer order ID.' );
		$this->assertSame( $expected_status, $data['status'], 'The create response should contain the expected order status.' );

		wp_cache_flush();
		$persisted_order = wc_get_order( $data['id'] );
		$this->assertInstanceOf( WC_Order::class, $persisted_order, 'The created order should be persisted.' );
		$this->assertSame( $expected_status, $persisted_order->get_status(), 'The created order should persist the expected status.' );
	}

	/**
	 * Order statuses accepted when updating through the V3 route.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function order_update_statuses(): array {
		return array(
			'pending to pending'     => array( OrderStatus::PENDING, OrderStatus::PENDING ),
			'pending to processing'  => array( OrderStatus::PENDING, OrderStatus::PROCESSING ),
			'processing to on-hold'  => array( OrderStatus::PROCESSING, OrderStatus::ON_HOLD ),
			'on-hold to completed'   => array( OrderStatus::ON_HOLD, OrderStatus::COMPLETED ),
			'completed to cancelled' => array( OrderStatus::COMPLETED, OrderStatus::CANCELLED ),
			'cancelled to refunded'  => array( OrderStatus::CANCELLED, OrderStatus::REFUNDED ),
			'refunded to failed'     => array( OrderStatus::REFUNDED, OrderStatus::FAILED ),
		);
	}

	/**
	 * @testdox Updating an order through the V3 route returns and persists the requested status.
	 *
	 * @dataProvider order_update_statuses
	 *
	 * @param string $initial_status   Status persisted before the update request.
	 * @param string $requested_status Expected response and persisted status.
	 */
	public function test_orders_update_status_matrix( string $initial_status, string $requested_status ): void {
		$order = new WC_Order();
		$order->set_status( $initial_status );
		$order_id = $order->save();

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id );
		$request->set_body_params( array( 'status' => $requested_status ) );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), 'Updating the order should return HTTP 200.' );
		$this->assertSame( $order_id, $data['id'], 'The update response should retain the order ID.' );
		$this->assertSame( $requested_status, $data['status'], 'The update response should contain the requested order status.' );

		wp_cache_flush();
		$persisted_order = wc_get_order( $order_id );
		$this->assertInstanceOf( WC_Order::class, $persisted_order, 'The updated order should remain persisted.' );
		$this->assertSame( $requested_status, $persisted_order->get_status(), 'The updated order should persist the requested status.' );
	}

	/**
	 * Create an auto-draft order the same way the admin "Add order" screen does.
	 *
	 * @return int Order ID.
	 */
	private function create_admin_auto_draft_order(): int {
		$order = new WC_Order();
		$order->set_object_read( false );
		$order->set_status( OrderStatus::AUTO_DRAFT );
		$order->set_created_via( 'admin' );

		return $order->save();
	}

	/**
	 * Update an order's status through the V3 route and record the status changes it fires.
	 *
	 * @param int    $order_id         Order ID.
	 * @param string $requested_status Status supplied in the request.
	 * @return array<int, array{string, string}> The from and to statuses of each `woocommerce_order_status_changed` call.
	 */
	private function update_order_status_and_record_changes( int $order_id, string $requested_status ): array {
		$status_changes = array();
		add_action(
			'woocommerce_order_status_changed',
			function ( $changed_order_id, $from, $to ) use ( &$status_changes ) {
				$status_changes[] = array( $from, $to );
			},
			10,
			3
		);

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id );
		$request->set_body_params( array( 'status' => $requested_status ) );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'Updating the order should return HTTP 200.' );
		$this->assertSame( $requested_status, $response->get_data()['status'], 'The update response should contain the requested order status.' );

		return $status_changes;
	}

	/**
	 * @testdox Saving an auto-draft order as auto-draft again through the V3 route adds no order note and fires no status change.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled True to store orders in the HPOS tables, false to store them as posts.
	 */
	public function test_orders_update_auto_draft_order_as_auto_draft_records_no_status_change( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$order_id = $this->create_admin_auto_draft_order();

		$status_changes = $this->update_order_status_and_record_changes( $order_id, OrderStatus::AUTO_DRAFT );

		$this->assertSame( array(), $status_changes, 'An auto-draft order saved as auto-draft should not fire woocommerce_order_status_changed.' );
		$this->assertSame( array(), wc_get_order_notes( array( 'order_id' => $order_id ) ), 'An auto-draft order saved as auto-draft should not get a status change note.' );
	}

	/**
	 * @testdox Moving an auto-draft order to processing through the V3 route records the change as coming from pending.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled True to store orders in the HPOS tables, false to store them as posts.
	 */
	public function test_orders_update_auto_draft_order_to_processing_records_change_from_pending( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$order_id = $this->create_admin_auto_draft_order();

		$status_changes = $this->update_order_status_and_record_changes( $order_id, OrderStatus::PROCESSING );

		$this->assertSame( array( array( OrderStatus::PENDING, OrderStatus::PROCESSING ) ), $status_changes, 'An auto-draft order should move to processing as if it were pending.' );
		$this->assertContains(
			'Order status changed from Pending payment to Processing.',
			wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order_id ) ), 'content' ),
			'The status change note should name pending as the old status.'
		);
	}

	/**
	 * Search terms accepted by the V3 orders collection route.
	 *
	 * @return array<string, array{string|null, string, bool}>
	 */
	public function order_search_matrix(): array {
		return array(
			'billing first name'  => array( 'billing_first_name', 'S36BillingFirstName', true ),
			'billing company'     => array( 'billing_company', 'S36BillingCompany', true ),
			'billing address 1'   => array( 'billing_address_1', 'S36BillingAddressOne', true ),
			'billing address 2'   => array( 'billing_address_2', 'S36BillingAddressTwo', true ),
			'billing city'        => array( 'billing_city', 'S36BillingCity', true ),
			'billing postcode'    => array( 'billing_postcode', 'S36BillingPostcode', true ),
			'billing phone'       => array( 'billing_phone', 'S36BillingPhone', true ),
			'billing state'       => array( 'billing_state', 'S36BillingState', true ),
			'shipping first name' => array( 'shipping_first_name', 'S36ShippingFirstName', true ),
			'shipping last name'  => array( 'shipping_last_name', 'S36ShippingLastName', true ),
			'shipping address 2'  => array( 'shipping_address_2', 'S36ShippingAddressTwo', true ),
			'shipping city'       => array( 'shipping_city', 'S36ShippingCity', true ),
			'shipping postcode'   => array( 'shipping_postcode', 'S36ShippingPostcode', true ),
			'shipping state'      => array( 'shipping_state', 'S36ShippingState', true ),
			'order ID'            => array( null, 'order-id', true ),
			'no matches'          => array( null, 'S36NoOrderMatchesThisTerm', false ),
		);
	}

	/**
	 * @testdox Searching the V3 orders route returns the exact matching order.
	 *
	 * @dataProvider order_search_matrix
	 *
	 * @param string|null $field          Order field containing the search term, or null for an ID/no-match search.
	 * @param string      $search_term    Search term, replaced with the target ID for the order-ID row.
	 * @param bool        $matches_target Whether the target order should be returned.
	 */
	public function test_orders_search_matrix( ?string $field, string $search_term, bool $matches_target ): void {
		add_filter( 'pre_option_' . CustomOrdersTableController::HPOS_FTS_INDEX_OPTION, static fn() => 'no' );

		$target = new WC_Order();
		$target->set_billing_first_name( 'OrderSearchTargetControl' );
		if ( null !== $field ) {
			$target->{"set_{$field}"}( $search_term );
		}
		$target->save();

		$decoy = new WC_Order();
		$decoy->set_billing_first_name( 'OrderSearchDecoyControl' );
		$decoy->save();

		if ( $matches_target && null === $field ) {
			$search_term = (string) $target->get_id();
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'search', $search_term );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'Searching orders should return HTTP 200.' );
		$this->assertSame(
			$matches_target ? array( $target->get_id() ) : array(),
			array_column( $response->get_data(), 'id' ),
			'The search should return exactly the target order, and never the decoy.'
		);
	}

	/**
	 * @testdox The V3 collection route paginates and applies identity and parent filters exactly.
	 */
	public function test_orders_collection_pagination_and_identity_filters(): void {
		$order_ids = array();
		foreach ( range( 1, 6 ) as $day ) {
			$order = new WC_Order();
			$order->set_date_created( "2024-01-0{$day} 12:00:00" );
			$order->set_created_via( 'identity-fixture' );
			$order_ids[] = $order->save();
		}
		sort( $order_ids, SORT_NUMERIC );

		$parent_id   = $order_ids[0];
		$child_id    = $order_ids[1];
		$child_order = wc_get_order( $child_id );
		$child_order->set_parent_id( $parent_id );
		$child_order->save();

		$dispatch_page = function ( int $page, ?int $offset = null ) use ( $order_ids ): WP_REST_Response {
			$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
			$request->set_param( 'include', $order_ids );
			$request->set_param( 'orderby', 'id' );
			$request->set_param( 'order', 'asc' );
			$request->set_param( 'per_page', 2 );
			$request->set_param( 'page', $page );
			if ( null !== $offset ) {
				$request->set_param( 'offset', $offset );
			}

			return $this->server->dispatch( $request );
		};

		$page_1  = $dispatch_page( 1 );
		$headers = $page_1->get_headers();
		$this->assertSame( 200, $page_1->get_status(), 'The first page should return HTTP 200.' );
		$this->assertSame( '6', (string) $headers['X-WP-Total'], 'The total header should count all six fixtures.' );
		$this->assertSame( '3', (string) $headers['X-WP-TotalPages'], 'The total-pages header should reflect two orders per page.' );
		$this->assertSame( array_slice( $order_ids, 0, 2 ), array_column( $page_1->get_data(), 'id' ), 'Page one should contain the first two IDs.' );
		$this->assertSame( array_slice( $order_ids, 2, 2 ), array_column( $dispatch_page( 2 )->get_data(), 'id' ), 'Page two should contain the next two IDs.' );
		$this->assertSame( array_slice( $order_ids, 4, 2 ), array_column( $dispatch_page( 3 )->get_data(), 'id' ), 'Page three should contain the final two IDs.' );
		$this->assertSame( array(), $dispatch_page( 4 )->get_data(), 'A page beyond the result set should be empty.' );
		$this->assertSame( array_slice( $order_ids, 3, 2 ), array_column( $dispatch_page( 2, 3 )->get_data(), 'id' ), 'Offset should take precedence over the page-derived offset.' );

		$included_ids = array( $order_ids[4], $order_ids[1], $order_ids[3] );
		$request      = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'include', $included_ids );
		$request->set_param( 'orderby', 'include' );
		$response = $this->server->dispatch( $request );
		$this->assertSame( $included_ids, array_column( $response->get_data(), 'id' ), 'Include should return exactly the requested IDs in include order.' );

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'exclude', $included_ids );
		$request->set_param( 'created_via', 'identity-fixture' );
		$request->set_param( 'orderby', 'id' );
		$request->set_param( 'order', 'asc' );
		$response = $this->server->dispatch( $request );
		$this->assertSame( array_values( array_diff( $order_ids, $included_ids ) ), array_column( $response->get_data(), 'id' ), 'Exclude should remove every requested ID from the constrained fixture set.' );

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'include', $order_ids );
		$request->set_param( 'parent', $parent_id );
		$response = $this->server->dispatch( $request );
		$this->assertSame( array( $child_id ), array_column( $response->get_data(), 'id' ), 'Parent should return only the matching child order.' );

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'include', $order_ids );
		$request->set_param( 'parent_exclude', $parent_id );
		$request->set_param( 'orderby', 'id' );
		$request->set_param( 'order', 'asc' );
		$response = $this->server->dispatch( $request );
		$this->assertSame( array_values( array_diff( $order_ids, array( $child_id ) ) ), array_column( $response->get_data(), 'id' ), 'Parent exclusion should remove only the matching child order.' );
	}

	/**
	 * @testdox The V3 collection route applies status, customer, and product filters exactly.
	 */
	public function test_orders_collection_domain_filters(): void {
		$product    = ProductHelper::create_simple_product();
		$customer_a = WC_Helper_Customer::create_customer( 'domain-filter-a', 'password', 'domain-filter-a@example.com' );
		$customer_b = WC_Helper_Customer::create_customer( 'domain-filter-b', 'password', 'domain-filter-b@example.com' );

		$fixtures  = array(
			array( OrderStatus::COMPLETED, $customer_a->get_id(), true ),
			array( OrderStatus::PROCESSING, $customer_a->get_id(), false ),
			array( OrderStatus::COMPLETED, 0, false ),
			array( OrderStatus::PROCESSING, $customer_b->get_id(), true ),
		);
		$order_ids = array();
		foreach ( $fixtures as list( $status, $customer_id, $contains_product ) ) {
			$order = new WC_Order();
			$order->set_status( $status );
			$order->set_customer_id( $customer_id );
			if ( $contains_product ) {
				$order->add_product( $product, 1 );
			}
			$order_ids[] = $order->save();
		}

		$assert_filter = function ( array $params, array $expected_ids, string $message ) use ( $order_ids ): void {
			$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
			$request->set_param( 'include', $order_ids );
			$request->set_param( 'orderby', 'id' );
			$request->set_param( 'order', 'asc' );
			foreach ( $params as $key => $value ) {
				$request->set_param( $key, $value );
			}
			$response = $this->server->dispatch( $request );
			$this->assertSame( 200, $response->get_status(), $message . ' should return HTTP 200.' );
			$this->assertSame( $expected_ids, array_column( $response->get_data(), 'id' ), $message );
		};

		$assert_filter( array( 'status' => array( OrderStatus::COMPLETED ) ), array( $order_ids[0], $order_ids[2] ), 'Status should return only completed fixtures.' );
		$assert_filter( array( 'customer' => $customer_a->get_id() ), array( $order_ids[0], $order_ids[1] ), 'Customer should return only that customer\'s fixtures.' );
		$assert_filter( array( 'customer' => 0 ), array( $order_ids[2] ), 'Customer zero should return only guest fixtures.' );
		$assert_filter( array( 'product' => $product->get_id() ), array( $order_ids[0], $order_ids[3] ), 'Product should return only fixtures containing that product.' );
	}

	/**
	 * @testdox The V3 order route formats every monetary field at the requested precision.
	 */
	public function test_orders_collection_decimal_precision(): void {
		$product = ProductHelper::create_simple_product();

		$order = new WC_Order();
		$order->set_discount_total( '1.2345' );
		$order->set_discount_tax( '0.2345' );
		$order->set_shipping_total( '3.4567' );
		$order->set_shipping_tax( '0.4567' );
		$order->set_cart_tax( '2.3456' );
		$order->set_total( '24.6912' );

		$product_item = new WC_Order_Item_Product();
		$product_item->set_product( $product );
		$product_item->set_quantity( 1 );
		$product_item->set_subtotal( '12.3456' );
		$product_item->set_total( '10.9876' );
		$product_item->set_taxes(
			array(
				'subtotal' => array( 1 => '1.2345' ),
				'total'    => array( 1 => '1.0987' ),
			)
		);
		$order->add_item( $product_item );

		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_props(
			array(
				'rate_id'            => 1,
				'label'              => 'Precision tax',
				'tax_total'          => '2.3456',
				'shipping_tax_total' => '0.4567',
			)
		);
		$order->add_item( $tax_item );

		$shipping_item = new WC_Order_Item_Shipping();
		$shipping_item->set_method_title( 'Precision shipping' );
		$shipping_item->set_method_id( 'precision' );
		$shipping_item->set_total( '3.4567' );
		$shipping_item->set_taxes( array( 'total' => array( 1 => '0.4567' ) ) );
		$order->add_item( $shipping_item );

		$fee_item = new WC_Order_Item_Fee();
		$fee_item->set_name( 'Precision fee' );
		$fee_item->set_total( '4.5678' );
		$fee_item->set_total_tax( '0.5678' );
		$fee_item->set_taxes( array( 'total' => array( 1 => '0.5678' ) ) );
		$order->add_item( $fee_item );

		$coupon_item = new WC_Order_Item_Coupon();
		$coupon_item->set_code( 'precision-coupon' );
		$coupon_item->set_discount( '1.2345' );
		$coupon_item->set_discount_tax( '0.2345' );
		$order->add_item( $coupon_item );

		$order_id = $order->save();
		$refund   = wc_create_refund(
			array(
				'amount'         => 2.3456,
				'reason'         => 'Precision refund',
				'order_id'       => $order_id,
				'refund_payment' => false,
				'restock_items'  => false,
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund, 'The refund fixture should be created.' );

		foreach ( array( 0, 1, 3, 5, wc_get_price_decimals() ) as $precision ) {
			$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id );
			if ( wc_get_price_decimals() !== $precision ) {
				$request->set_param( 'dp', $precision );
			}
			$response = $this->server->dispatch( $request );
			$data     = $response->get_data();
			$pattern  = 0 === $precision ? '/^-?\d+$/' : '/^-?\d+\.\d{' . $precision . '}$/';

			$this->assertSame( 200, $response->get_status(), 'Reading the precision fixture should return HTTP 200.' );
			$monetary_values = array(
				'discount_total'         => $data['discount_total'],
				'discount_tax'           => $data['discount_tax'],
				'shipping_total'         => $data['shipping_total'],
				'shipping_tax'           => $data['shipping_tax'],
				'cart_tax'               => $data['cart_tax'],
				'total'                  => $data['total'],
				'total_tax'              => $data['total_tax'],
				'line_items.total'       => $data['line_items'][0]['total'],
				'line_items.total_tax'   => $data['line_items'][0]['total_tax'],
				'tax_lines.tax_total'    => $data['tax_lines'][0]['tax_total'],
				'tax_lines.shipping_tax' => $data['tax_lines'][0]['shipping_tax_total'],
				'shipping_lines.total'   => $data['shipping_lines'][0]['total'],
				'shipping_lines.tax'     => $data['shipping_lines'][0]['total_tax'],
				'fee_lines.total'        => $data['fee_lines'][0]['total'],
				'fee_lines.total_tax'    => $data['fee_lines'][0]['total_tax'],
				'coupon_lines.discount'  => $data['coupon_lines'][0]['discount'],
				'coupon_lines.tax'       => $data['coupon_lines'][0]['discount_tax'],
				'refunds.total'          => $data['refunds'][0]['total'],
			);
			foreach ( $monetary_values as $field => $value ) {
				$this->assertMatchesRegularExpression( $pattern, $value, "{$field} should use {$precision} decimals." );
			}
		}
	}

	/**
	 * @testdox The V3 collection route preserves date, ID, and include ordering.
	 */
	public function test_orders_collection_ordering(): void {
		$order_ids = array();
		foreach ( array( '2024-01-03 12:00:00', '2024-01-01 12:00:00', '2024-01-02 12:00:00' ) as $created_at ) {
			$order = new WC_Order();
			$order->set_date_created( $created_at );
			$order_ids[] = $order->save();
		}

		$date_ascending = array( $order_ids[1], $order_ids[2], $order_ids[0] );
		$include_order  = array( $order_ids[2], $order_ids[0], $order_ids[1] );

		$assert_order = function ( array $params, array $expected_ids, string $message ) use ( $order_ids ): void {
			$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
			$request->set_param( 'include', $order_ids );
			foreach ( $params as $key => $value ) {
				$request->set_param( $key, $value );
			}
			$response = $this->server->dispatch( $request );
			$this->assertSame( 200, $response->get_status(), $message . ' should return HTTP 200.' );
			$this->assertSame( $expected_ids, array_column( $response->get_data(), 'id' ), $message );
		};

		$assert_order( array(), array_reverse( $date_ascending ), 'Default ordering should be date descending.' );
		$assert_order(
			array(
				'orderby' => 'date',
				'order'   => 'asc',
			),
			$date_ascending,
			'Date ascending should use creation date.'
		);
		$assert_order(
			array(
				'orderby' => 'id',
				'order'   => 'asc',
			),
			$order_ids,
			'ID ascending should use numeric order IDs.'
		);
		$assert_order(
			array(
				'orderby' => 'id',
				'order'   => 'desc',
			),
			array_reverse( $order_ids ),
			'ID descending should reverse numeric order IDs.'
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'include', $include_order );
		$request->set_param( 'orderby', 'include' );
		$request->set_param( 'order', 'asc' );
		$response = $this->server->dispatch( $request );
		$this->assertSame( $include_order, array_column( $response->get_data(), 'id' ), 'Include ascending should preserve the requested ID order.' );

		$request->set_param( 'order', 'desc' );
		$response = $this->server->dispatch( $request );
		$this->assertSame( $include_order, array_column( $response->get_data(), 'id' ), 'Include descending should preserve the requested ID order.' );
	}

	/**
	 * Tests that the created_via parameter is properly stored when creating orders.
	 */
	public function test_order_created_via_param(): void {
		$product = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product();

		$order_params = array(
			'line_items'  => array(
				array(
					'product_id' => $product->get_id(),
					'quantity'   => 1,
				),
			),
			'created_via' => 'some_value',
		);

		$request = new \WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params( $order_params );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 201, $response->get_status() );
		$data = $response->get_data();

		wp_cache_flush();

		$order = wc_get_order( $data['id'] );
		$this->assertNotEmpty( $order );
		$this->assertEquals( $order_params['created_via'], $order->get_created_via() );
	}

	/**
	 * Tests that the created_via parameter is set to 'rest-api' when empty.
	 */
	public function test_order_empty_created_via_param_is_set_to_rest_api() {
		$product = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product();

		$order_params = array(
			'line_items'  => array(
				array(
					'product_id' => $product->get_id(),
					'quantity'   => 1,
				),
			),
			'created_via' => '',
		);

		$request = new \WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params( $order_params );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 201, $response->get_status() );
		$data = $response->get_data();

		wp_cache_flush();

		$order = wc_get_order( $data['id'] );
		$this->assertNotEmpty( $order );
		$this->assertEquals( 'rest-api', $order->get_created_via() );
	}

	/**
	 * PUT against an ID belonging to a non 'shop_order' post type must be rejected, never
	 * silently converted.
	 */
	public function test_update_rejects_non_shop_order_post_type(): void {
		wc_register_order_type( 'shop_test' );
		$post_id = wp_insert_post(
			array(
				'post_type'   => 'shop_test',
				'post_status' => 'wc-pending',
				'post_title'  => 'test',
			)
		);

		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $post_id );
		$request->set_body_params( array( 'customer_note' => 'should not apply' ) );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'code', $data );
		$this->assertSame( 'woocommerce_rest_shop_order_invalid_id', $data['code'] );

		// The persisted record must be untouched: same post type, no added customer_note.
		$this->assertSame( 'shop_test', get_post_type( $post_id ) );
		$this->assertSame( '', (string) get_post_meta( $post_id, '_customer_note', true ) );
	}

	/**
	 * PUT against an ID belonging to a 'shop_order_refund' WC order type must be rejected.
	 */
	public function test_update_rejects_shop_order_refund_under_hpos(): void {
		$this->toggle_cot_feature_and_usage( true );

		// A refund (type 'shop_order_refund') is used because it's a real in-core order type that shares the same table as orders.
		$order  = wc_create_order();
		$refund = wc_create_refund(
			array(
				'amount'   => 0,
				'order_id' => $order->get_id(),
			)
		);

		$this->assertSame( 'shop_order_refund', OrderUtil::get_order_type( $refund->get_id() ) );

		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $refund->get_id() );
		$request->set_body_params( array( 'customer_note' => 'should not apply' ) );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'code', $data );
		$this->assertSame( 'woocommerce_rest_shop_order_invalid_id', $data['code'] );

		// The persisted record must be untouched: type still 'shop_order_refund'.
		$this->assertSame( 'shop_order_refund', OrderUtil::get_order_type( $refund->get_id() ) );
	}

	/**
	 * PUT against an HPOS row whose type isn't shop_order must be rejected.
	 */
	public function test_update_rejects_non_shop_order_type_under_hpos(): void {
		global $wpdb;

		$this->toggle_cot_feature_and_usage( true );
		wc_register_order_type( 'shop_test' );

		$order = wc_create_order();
		$this->assertSame(
			1,
			$wpdb->update(
				OrdersTableDataStore::get_orders_table_name(),
				array( 'type' => 'shop_test' ),
				array( 'id' => $order->get_id() )
			)
		);

		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params( array( 'customer_note' => 'should not apply' ) );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_shop_order_invalid_id', $response->get_data()['code'] );
		$this->assertSame( 'shop_test', OrderUtil::get_order_type( $order->get_id() ) );
	}

	/**
	 * PUT against a non-existent ID returns the standard invalid-id error.
	 */
	public function test_update_rejects_nonexistent_id(): void {
		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/999999999' );
		$request->set_body_params( array( 'customer_note' => 'irrelevant' ) );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'code', $data );
		$this->assertSame( 'woocommerce_rest_shop_order_invalid_id', $data['code'] );
	}

	/**
	 * The type-mismatch override must still delegate normal shop_order updates to the
	 * parent controller and apply the request body.
	 */
	public function test_update_shop_order_passes_type_guard_and_applies_changes(): void {
		$order = new \WC_Order();
		$order->set_customer_note( 'before' );
		$order->save();

		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params( array( 'customer_note' => 'after' ) );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'after', wc_get_order( $order->get_id() )->get_customer_note() );
	}

	/**
	 * Tests that the created_via parameter cannot be updated.
	 */
	public function test_created_via_cannot_be_updated() {
		$order = new \WC_Order();
		$order->set_created_via( 'original_value' );
		$order->save();

		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params( array( 'created_via' => 'updated_value' ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEquals( 'original_value', $data['created_via'] );
	}

	/**
	 * Describes the behavior of order creation (and updates) when the provided customer ID is valid
	 * as well as when it is invalid (ie, the customer does not belong to the current blog).
	 *
	 * @return void
	 */
	public function test_valid_and_invalid_customer_ids(): void {
		$customer_a = WC_Helper_Customer::create_customer( 'bob', 'staysafe', 'bob@rest-orders-controller.email' );
		$customer_b = WC_Helper_Customer::create_customer( 'bill', 'trustno1', 'bill@rest-orders-controller.email' );

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params( array( 'customer_id' => $customer_a->get_id() ) );

		$response = $this->server->dispatch( $request );
		$order_id = $response->get_data()['id'];
		$this->assertEquals( 201, $response->get_status(), 'The order was created.' );
		$this->assertEquals( $customer_a->get_id(), $response->get_data()['customer_id'], 'The order is associated with the expected customer' );

		// Simulate a multisite network in which $customer_b is not a member of the blog.
		$legacy_proxy_mock = wc_get_container()->get( LegacyProxy::class );
		$legacy_proxy_mock->register_function_mocks(
			array(
				'is_multisite'           => function () {
					return true;
				},
				'is_user_member_of_blog' => function () {
					return false;
				},
			)
		);

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params( array( 'customer_id' => $customer_b->get_id() ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 400, $response->get_status(), 'The order was not created, as the specified customer does not belong to the blog.' );
		$this->assertEquals( 'woocommerce_rest_invalid_customer_id', $response->get_data()['code'], 'The returned error indicates the customer ID was invalid.' );

		// Repeat the last test, except by performing an order update (instead of order creation).
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id );
		$request->set_body_params( array( 'customer_id' => $customer_b->get_id() ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 400, $response->get_status(), 'The order was not updated, as the specified customer does not belong to the blog.' );
		$this->assertEquals( 'woocommerce_rest_invalid_customer_id', $response->get_data()['code'], 'The returned error indicates the customer ID was invalid.' );
	}

	/**
	 * Tests deleting an order.
	 */
	public function test_orders_delete(): void {
		$order = new \WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$order_id = $order->get_id();

		$request  = new \WP_REST_Request( 'DELETE', '/wc/v3/orders/' . $order_id );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		// Check that the response includes order data from the order (before deletion).
		$data = $response->get_data();
		$this->assertArrayHasKey( 'id', $data );
		$this->assertEquals( $data['id'], $order_id );
		$this->assertEquals( OrderStatus::COMPLETED, $data['status'] );

		wp_cache_flush();

		// Check the order was actually deleted.
		$order = wc_get_order( $order_id );
		$this->assertEquals( OrderStatus::TRASH, $order->get_status( 'edit' ) );
	}

	/**
	 * Test that the `include_meta` param filters the `meta_data` prop correctly.
	 */
	public function test_collection_param_include_meta() {
		// Create 3 orders.
		for ( $i = 1; $i <= 3; $i++ ) {
			$order = new \WC_Order();
			$order->add_meta_data( 'test1', 'test1', true );
			$order->add_meta_data( 'test2', 'test2', true );
			$order->save();
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'include_meta', 'test1' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertCount( 3, $response_data );

		foreach ( $response_data as $order ) {
			$this->assertArrayHasKey( 'meta_data', $order );
			$this->assertEquals( 1, count( $order['meta_data'] ) );
			$meta_keys = array_map(
				function ( $meta_item ) {
					return $meta_item->get_data()['key'];
				},
				$order['meta_data']
			);
			$this->assertContains( 'test1', $meta_keys );
		}
	}

	/**
	 * Test that the `include_meta` param is skipped when empty.
	 */
	public function test_collection_param_include_meta_empty() {
		// Create 3 orders.
		for ( $i = 1; $i <= 3; $i++ ) {
			$order = new \WC_Order();
			$order->add_meta_data( 'test1', 'test1', true );
			$order->add_meta_data( 'test2', 'test2', true );
			$order->save();
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'include_meta', '' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertCount( 3, $response_data );

		foreach ( $response_data as $order ) {
			$this->assertArrayHasKey( 'meta_data', $order );
			$meta_keys = array_map(
				function ( $meta_item ) {
					return $meta_item->get_data()['key'];
				},
				$order['meta_data']
			);
			$this->assertContains( 'test1', $meta_keys );
			$this->assertContains( 'test2', $meta_keys );
		}
	}

	/**
	 * Test that the `exclude_meta` param filters the `meta_data` prop correctly.
	 */
	public function test_collection_param_exclude_meta() {
		// Create 3 orders.
		for ( $i = 1; $i <= 3; $i++ ) {
			$order = new \WC_Order();
			$order->add_meta_data( 'test1', 'test1', true );
			$order->add_meta_data( 'test2', 'test2', true );
			$order->save();
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'exclude_meta', 'test1' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertCount( 3, $response_data );

		foreach ( $response_data as $order ) {
			$this->assertArrayHasKey( 'meta_data', $order );
			$meta_keys = array_map(
				function ( $meta_item ) {
					return $meta_item->get_data()['key'];
				},
				$order['meta_data']
			);
			$this->assertContains( 'test2', $meta_keys );
			$this->assertNotContains( 'test1', $meta_keys );
		}
	}

	/**
	 * Test that the `include_meta` param overrides the `exclude_meta` param.
	 */
	public function test_collection_param_include_meta_override() {
		// Create 3 orders.
		for ( $i = 1; $i <= 3; $i++ ) {
			$order = new \WC_Order();
			$order->add_meta_data( 'test1', 'test1', true );
			$order->add_meta_data( 'test2', 'test2', true );
			$order->save();
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'include_meta', 'test1' );
		$request->set_param( 'exclude_meta', 'test1' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertCount( 3, $response_data );

		foreach ( $response_data as $order ) {
			$this->assertArrayHasKey( 'meta_data', $order );
			$this->assertEquals( 1, count( $order['meta_data'] ) );
			$meta_keys = array_map(
				function ( $meta_item ) {
					return $meta_item->get_data()['key'];
				},
				$order['meta_data']
			);
			$this->assertContains( 'test1', $meta_keys );
		}
	}

	/**
	 * Test that the meta_data property contains an array, and not an object, after being filtered.
	 */
	public function test_collection_param_include_meta_returns_array() {
		$order = new \WC_Order();
		$order->add_meta_data( 'test1', 'test1', true );
		$order->add_meta_data( 'test2', 'test2', true );
		$order->save();

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'include_meta', 'test2' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data       = $this->server->response_to_data( $response, false );
		$encoded_data_string = wp_json_encode( $response_data );
		// Ensure object instead of associative array.
		$decoded_data_object = json_decode( $encoded_data_string, false );

		$this->assertIsArray( $decoded_data_object[0]->meta_data );
	}

	/**
	 * Test that the `created_via` parameter is accepted when "custom orders table" is enabled.
	 */
	public function test_created_via_param_is_filters_order_when_cot_is_enabled() {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'yes' );

		$order_checkout = wc_create_order();
		$order_checkout->set_created_via( 'checkout' );
		$order_checkout->save();

		$order_admin = wc_create_order();
		$order_admin->set_created_via( 'admin' );
		$order_admin->save();

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'created_via', array( 'checkout' ) );

		$response = rest_do_request( $request );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();

		$this->assertIsArray( $data );
		$this->assertCount( 1, $data );
	}

	/**
	 * Test filtering orders with an invalid `created_via` value when "custom orders table" is enabled.
	 */
	public function test_get_orders_by_invalid_created_via_when_cot_is_enabled() {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'yes' );

		$order_checkout = wc_create_order();
		$order_checkout->set_created_via( 'checkout' );
		$order_checkout->save();

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'created_via', array( 'invalid_source' ) );

		$response = rest_do_request( $request );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEmpty( $data );
	}

	/**
	 * Test that the `created_via` parameter is accepted when "custom orders table" is enabled.
	 */
	public function test_created_via_param_is_filters_order_when_cot_is_disabled() {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'no' );

		$order_checkout = wc_create_order();
		$order_checkout->set_created_via( 'checkout' );
		$order_checkout->save();

		$order_admin = wc_create_order();
		$order_admin->set_created_via( 'admin' );
		$order_admin->save();

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'created_via', array( 'checkout' ) );

		$response = rest_do_request( $request );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();

		$this->assertIsArray( $data );
		$this->assertCount( 1, $data );
	}

	/**
	 * Test filtering orders with an invalid `created_via` value when "custom orders table" is disabled.
	 */
	public function test_get_orders_by_invalid_created_via_when_cot_is_disabled() {
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'no' );

		$order_checkout = wc_create_order();
		$order_checkout->set_created_via( 'checkout' );
		$order_checkout->save();

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
		$request->set_param( 'created_via', array( 'invalid_source' ) );

		$response = rest_do_request( $request );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEmpty( $data );
	}

	/**
	 * @testdox When a line item quantity in an order is updated via REST API, the product's stock should also be updated.
	 */
	public function test_order_update_line_item_quantity_updates_product_stock() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params(
			array(
				'status'     => 'on-hold',
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 4,
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 201, $response->get_status() );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 6, $product->get_stock_quantity() );

		$order = wc_get_order( $response->get_data()['id'] );
		$items = $order->get_items();
		$item  = reset( $items );

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'line_items' => array(
					array(
						'id'       => $item->get_id(),
						'quantity' => 5,
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$product = wc_get_product( $product );
		$this->assertEquals( 5, $product->get_stock_quantity() );
	}

	/**
	 * @testdox When a line item quantity in an order is updated via REST API, the product's stock should
	 *          only be updated when the order is set to certain statuses.
	 */
	public function test_order_update_line_item_quantity_only_updates_product_stock_on_status_change() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params(
			array(
				'status'     => 'auto-draft',
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 4,
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 201, $response->get_status() );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 10, $product->get_stock_quantity() );

		$order = wc_get_order( $response->get_data()['id'] );

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'status' => 'processing',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$product = wc_get_product( $product );
		$this->assertEquals( 6, $product->get_stock_quantity() );
	}

	/**
	 * @testdox When a line item in an order is removed via REST API, the product's stock should also be updated.
	 */
	public function test_order_remove_line_item_updates_product_stock() {
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();

		// Initial qty of 4.
		$order = WC_Helper_Order::create_order( 1, $product, array( 'status' => OrderStatus::ON_HOLD ) );
		$items = $order->get_items();
		$item  = reset( $items );
		wc_maybe_adjust_line_item_product_stock( $item );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 6, $product->get_stock_quantity() );

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'line_items' => array(
					array(
						'id'       => $item->get_id(),
						'quantity' => 0,
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$order = wc_get_order( $order );
		$this->assertEmpty( $order->get_items() );

		$product = wc_get_product( $product );
		$this->assertEquals( 10, $product->get_stock_quantity() );
	}

	/**
	 * @testdox The retrieved order data doesn't include Cost of Goods Sold information if the feature is disabled.
	 */
	public function test_retrieved_order_does_not_include_cogs_info_if_feature_is_disabled() {
		$this->enable_cogs_feature();
		$this->toggle_cot_feature_and_usage( true );

		$order = new WC_Order();
		$this->add_product_with_cogs_to_order( $order, 12.34, 2 );
		$order->calculate_cogs_total_value();
		$order->update_meta_data( OrderItemCostInputs::REFUND_COSTS_META_KEY, array( array( 'cost' => 4 ) ) );
		$order->save();

		$this->disable_cogs_feature();

		$request  = new \WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'cost_of_goods_sold', $data );
		$this->assertNotContains( OrderItemCostInputs::REFUND_COSTS_META_KEY, wp_list_pluck( $data['meta_data'], 'key' ) );

		foreach ( $data['line_items'] as $item ) {
			$this->assertArrayNotHasKey( 'cost_of_goods_sold', $item );
		}
	}

	/**
	 * @testdox The retrieved order data includes Cost of Goods Sold information if the feature is enabled.
	 */
	public function test_retrieved_order_includes_cogs_info_if_feature_is_enabled() {
		$this->enable_cogs_feature();
		$this->toggle_cot_feature_and_usage( true );

		$order = new WC_Order();
		$this->add_product_with_cogs_to_order( $order, 12.34, 2 );
		$this->add_product_with_cogs_to_order( $order, 56.78, 3 );
		$order->calculate_cogs_total_value();
		$order->save();

		$request  = new \WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEquals( 12.34 * 2 + 56.78 * 3, (float) $data['cost_of_goods_sold']['total_value'] );

		$items = $data['line_items'];
		usort( $items, fn( $a, $b ) => $a['id'] - $b['id'] );
		$this->assertEquals( 12.34 * 2, (float) $items[0]['cost_of_goods_sold']['value'] );
		$this->assertEquals( 56.78 * 3, (float) $items[1]['cost_of_goods_sold']['value'] );
	}

	/**
	 * @testdox A REST address edit keeps an order class adjustment when shipping is present.
	 */
	public function test_rest_order_costs_on_update_with_custom_order_class(): void {
		$this->enable_cogs_feature();
		$order = new class() extends WC_Order {
			/**
			 * Include a packaging cost in each order.
			 */
			protected function calculate_cogs_total_value_core(): float {
				return parent::calculate_cogs_total_value_core() + 3;
			}
		};
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$this->add_product_with_cogs_to_order( $order, 8, 5 );
		$order->add_item( new WC_Order_Item_Shipping() );
		$order->calculate_totals();
		$this->assertSame( 43.0, $order->get_cogs_total_value() );

		add_filter( 'woocommerce_order_class', static fn() => get_class( $order ) );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_param( 'billing', array( 'city' => 'Toronto' ) );
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$this->assertSame( 43.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox REST updates preserve historical costs independently of sales amounts and still price changed items.
	 *
	 * @testWith ["v1", "billing", 40, 100]
	 *           ["v2", "shipping", 40, 100]
	 *           ["v3", "billing", 40, 100]
	 *           ["v3", "price", 40, 90]
	 *           ["v3", "add", 54, 120]
	 *           ["v3", "quantity", 28, 40]
	 *           ["v3", "configuration", 70, 100]
	 *           ["v3", "delete_meta", 70, 100]
	 *           ["v3", "repeated", 70, 100]
	 *           ["v3", "numeric", 40, 100]
	 *           ["v3", "callback", 70, 100]
	 *           ["v3", "copy", 70, 100]
	 *           ["v3", "prepare_copy", 70, 100]
	 *           ["v3", "stock", 40, 100]
	 *           ["v3", "excluded", 40, 120]
	 *           ["v3", "coupon", 40, 90]
	 *           ["v3", "coupon_add", 65, 110]
	 *           ["v3", "transition", 70, 100]
	 *           ["v3", "pending", 70, 100]
	 *
	 * @param string $version REST API version.
	 * @param string $edit    Fields sent in the update.
	 * @param int    $cost    Expected cost after the edit.
	 * @param int    $total   Expected amount charged.
	 */
	public function test_rest_order_costs_on_update( string $version, string $edit, int $cost, int $total ): void {
		// The v1 endpoint requires a shop_order post.
		if ( 'v1' === $version ) {
			$this->toggle_cot_feature_and_usage( false );
		}
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '20',
				'cogs_value'    => 8,
			)
		);
		$order   = wc_create_order( array( 'status' => 'pending' === $edit ? OrderStatus::PENDING : OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$product->set_cogs_value( 14 );
		$product->save();

		$request = new WP_REST_Request( 'PUT', '/wc/' . $version . '/orders/' . $order->get_id() );
		$address = 'shipping' === $edit ? 'shipping' : 'billing';
		$request->set_param( $address, array( 'city' => 'Toronto' ) );
		if ( in_array( $edit, array( 'numeric', 'stock', 'callback', 'copy', 'prepare_copy', 'delete_meta' ), true ) ) {
			$meta_id = wc_add_order_item_meta( $id, 'Batch', '123' );
			if ( in_array( $edit, array( 'copy', 'prepare_copy' ), true ) ) {
				$change = static function ( $current ) use ( $id ) {
					$copy = $current->get_item( $id );
					$copy->update_meta_data( 'Batch', '456' );
					$copy->save();
					return $current;
				};
				if ( 'prepare_copy' === $edit ) {
					add_filter( 'woocommerce_rest_pre_insert_shop_order_object', $change );
				} else {
					add_action( 'woocommerce_order_before_calculate_totals', static fn( $taxes, $current ) => $change( $current ), 10, 2 );
				}
			}
			if ( 'callback' === $edit ) {
				add_action(
					'woocommerce_order_before_calculate_totals',
					static function ( $taxes, $current ) use ( $id ) {
						$current->get_items()[ $id ]->update_meta_data( 'Batch', '456' );
					},
					10,
					2
				);
			}
			if ( 'stock' === $edit ) {
				$product->set_manage_stock( true );
				$product->set_stock_quantity( 20 );
				$product->save();
			}
			$line = array(
				'id'         => $id,
				'product_id' => $product->get_id(),
				'meta_data'  => array(
					array(
						'id'    => $meta_id,
						'key'   => 'Batch',
						'value' => 'stock' === $edit ? '123' : 123,
					),
				),
			);
			if ( 'delete_meta' === $edit ) {
				$line['meta_data'][0]['key']   = '';
				$line['meta_data'][0]['value'] = null;
			}
			$request->set_param( 'line_items', array( $line ) );
		} elseif ( 'repeated' === $edit ) {
			$line   = array(
				'id'         => $id,
				'product_id' => $product->get_id(),
			);
			$finish = array(
				'key'   => 'Finish',
				'value' => 'Gloss',
			);
			$batch  = array(
				'id'    => wc_add_order_item_meta( $id, 'Batch', '123' ),
				'key'   => 'Batch',
				'value' => '123',
			);
			$request->set_param(
				'line_items',
				array(
					$line + array( 'meta_data' => array( $finish ) ),
					$line + array( 'meta_data' => array( $batch ) ),
				)
			);
		} elseif ( 'excluded' === $edit ) {
			add_filter( 'woocommerce_calculated_order_item_cogs_value', '__return_null' );
			$request->set_param( 'line_items', array( array( 'product_id' => $product->get_id() ) ) );
		} elseif ( 'transition' === $edit ) {
			$request->set_param( 'status', OrderStatus::PROCESSING );
		} elseif ( in_array( $edit, array( 'coupon', 'coupon_add' ), true ) ) {
			add_filter( 'woocommerce_calculated_order_cogs_value', static fn( $cost, $sale ) => $cost + $sale->get_total() / 10, 10, 2 );
			if ( 'coupon_add' === $edit ) {
				$request->set_param( 'line_items', array( array( 'product_id' => $product->get_id() ) ) );
			}
			WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '10' ) );
			$request->set_param( 'coupon_lines', array( array( 'code' => 'discount' ) ) );
		} elseif ( in_array( $edit, array( 'price', 'add', 'quantity', 'configuration' ), true ) ) {
			$line = array( 'product_id' => $product->get_id() );
			if ( 'add' !== $edit ) {
				$line['id'] = $id;
			}
			if ( 'price' === $edit || 'quantity' === $edit ) {
				$line['quantity'] = 'price' === $edit ? 5 : 2;
				$line['subtotal'] = 'price' === $edit ? '90' : '40';
				$line['total']    = $line['subtotal'];
			} elseif ( 'configuration' === $edit ) {
				$line['meta_data'][] = array(
					'key'   => 'Finish',
					'value' => 'Gloss',
				);
			}
			$request->set_param( 'line_items', array( $line ) );
		}

		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 'Toronto', $saved->get_address( $address )['city'] );
		$this->assertEquals( $total, $saved->get_total() );
		if ( 'delete_meta' === $edit ) {
			$this->assertFalse( $saved->get_items()[ $id ]->meta_exists( 'Batch' ) );
		}
		$this->assertEquals( $cost, $saved->get_cogs_total_value() );
		$this->assertEquals( in_array( $edit, array( 'add', 'coupon_add' ), true ) ? 40 : $cost, ( new WC_Order_Item_Product( $id ) )->get_cogs_value() );
		if ( 'excluded' === $edit ) {
			remove_filter( 'woocommerce_calculated_order_item_cogs_value', '__return_null' );
			$retry = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
			$retry->set_param( 'billing', array( 'city' => 'Toronto' ) );
			$this->assertSame( 200, $this->server->dispatch( $retry )->get_status() );
			$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		}
	}

	/**
	 * @testdox Saving bookkeeping on another copy before REST writes the submitted fields keeps the final configuration.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $existing Whether the order already has this field.
	 */
	public function test_rest_cost_after_earlier_copy_save( bool $existing ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$field = array(
			'key'   => 'Batch',
			'value' => '456',
		);
		if ( $existing ) {
			$field['id'] = wc_add_order_item_meta( $id, 'Batch', '123' );
		}
		add_action(
			'woocommerce_rest_set_order_item',
			static function ( $item ) {
				$copy = $item->get_order()->get_item( $item->get_id() );
				$copy->update_meta_data( '_synced', '1' );
				$copy->save();
			}
		);
		add_filter( 'woocommerce_calculated_order_item_cogs_value', static fn( $cost, $item ) => '456' === $item->get_meta( 'Batch' ) ? 70 : $cost, 10, 2 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$line    = array(
			'id'        => $id,
			'meta_data' => array( $field ),
		);
		$request->set_param( 'line_items', array( $line ) );
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( '456', $saved->get_items()[ $id ]->get_meta( 'Batch' ) );
		$this->assertSame( 70.0, $saved->get_cogs_total_value() );
	}

	/**
	 * @testdox A converted product added with a REST coupon is priced after the discount.
	 */
	public function test_rest_converted_coupon_addition(): void {
		$this->enable_cogs_feature();
		add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $cost ) => 2 * $cost );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $cost ) => $cost / 2 );
		add_filter( 'woocommerce_calculated_order_item_cogs_value', static fn( $cost, $item ) => $item->get_total() / 2, 10, 2 );
		$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->calculate_totals();
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->save();
		WC_Helper_Coupon::create_coupon(
			'discount',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_param( 'line_items', array( array( 'product_id' => $product->get_id() ) ) );
		$request->set_param( 'coupon_lines', array( array( 'code' => 'discount' ) ) );
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertEquals( 90, $saved->get_total() );
		$this->assertSame( 90.0, $saved->get_cogs_total_value() );
	}

	/**
	 * @testdox Loading an existing coupon during a quantity change keeps the cost adjustment made during totals.
	 */
	public function test_rest_cost_with_existing_coupon(): void {
		$this->enable_cogs_feature();
		$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id    = $order->add_product( WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) ), 5 );
		$order->calculate_totals();
		WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '10' ) );
		$order->apply_coupon( 'discount' );
		$adjust = static fn( $cost ) => $cost + 5;
		add_action(
			'woocommerce_order_before_calculate_totals',
			static function () use ( $adjust ) {
				add_filter( 'woocommerce_calculated_order_cogs_value', $adjust );
			}
		);
		add_action(
			'woocommerce_order_after_calculate_totals',
			static function () use ( $adjust ) {
				remove_filter( 'woocommerce_calculated_order_cogs_value', $adjust );
			}
		);
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_param(
			'line_items',
			array(
				array(
					'id'       => $id,
					'quantity' => 3,
				),
			)
		);
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$this->assertSame( 29.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A failed calculation after removing the last coupon does not leak into the final REST save.
	 */
	public function test_rest_failed_cost_after_coupon_removal(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '10' ) );
		$order->apply_coupon( 'discount' );
		$product->set_cogs_value( 12 );
		$product->save();
		add_action(
			'woocommerce_order_removed_coupon',
			static function ( $coupon, $current ) {
				add_filter( 'woocommerce_calculated_order_cogs_value', '__return_null' );
				$current->calculate_cogs_total_value();
			},
			10,
			2
		);
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_param( 'coupon_lines', array() );
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertEmpty( $saved->get_coupons() );
		$this->assertEquals( 50, $saved->get_total() );
		$this->assertSame( 40.0, $saved->get_items()[ $id ]->get_cogs_value() );
		$this->assertSame( 40.0, $saved->get_cogs_total_value() );
	}

	/**
	 * @testdox An address update does not retry a product addition that stopped after stock was saved.
	 */
	public function test_rest_does_not_replay_interrupted_addition(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 20 );
		$product->save();
		$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->add_product( $product, 5 );
		$order->calculate_totals();

		$url     = '/wc/v3/orders/' . $order->get_id();
		$request = new WP_REST_Request( 'PUT', $url );
		$request->set_param( 'line_items', array( array( 'product_id' => $product->get_id() ), array( 'id' => 99999999 ) ) );
		$this->assertSame( 400, $this->server->dispatch( $request )->get_status() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertCount( 2, $saved->get_items() );
		$this->assertSame( 40.0, $saved->get_cogs_total_value() );

		$update = new WP_REST_Request( 'PUT', $url );
		$update->set_param( 'billing', array( 'city' => 'Toronto' ) );
		$this->assertSame( 200, $this->server->dispatch( $update )->get_status() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertEquals( 60, $saved->get_total() );
		$this->assertSame( 40.0, $saved->get_cogs_total_value() );
	}

	/**
	 * @testdox A line loaded before REST totals retains the units of a calculation before tax.
	 *
	 * @testWith ["totals"]
	 *           ["prepare"]
	 *           ["address"]
	 *           ["posted"]
	 *           ["saved"]
	 *           ["legacy"]
	 *
	 * @param string $when How the request supplies a new cost for an existing line.
	 */
	public function test_rest_converted_item_cost_during_addition( string $when ): void {
		if ( 'legacy' === $when ) {
			$this->toggle_cot_feature_and_usage( false );
		}
		$this->enable_cogs_feature();
		add_filter( 'woocommerce_load_order_item_cogs_value', static fn( $cost ) => 2 * $cost );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $cost ) => $cost / 2 );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 0 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product );
		$order->calculate_totals();
		$product->set_cogs_value( 10 );
		$product->save();
		$version = 'legacy' === $when ? 'v1' : 'v3';
		$request = new WP_REST_Request( 'PUT', '/wc/' . $version . '/orders/' . $order->get_id() );
		if ( 'totals' === $when ) {
			add_action(
				'woocommerce_order_before_calculate_totals',
				static function ( $taxes, $current ) use ( $id ) {
					$current->get_items()[ $id ]->calculate_cogs_value();
				},
				10,
				2
			);
		} elseif ( 'posted' !== $when ) {
			add_filter(
				'legacy' === $when ? 'woocommerce_rest_pre_insert_shop_order' : 'woocommerce_rest_pre_insert_shop_order_object',
				static function ( $current ) use ( $id, $when ) {
					$item = $current->get_items()[ $id ];
					$item->calculate_cogs_value();
					if ( 'saved' === $when ) {
						$item->save();
					}
					return $current;
				}
			);
		}
		$address = in_array( $when, array( 'address', 'legacy', 'saved' ), true );
		if ( $address ) {
			$request->set_param( 'billing', array( 'city' => 'Toronto' ) );
		} else {
			$lines = array( array( 'product_id' => $product->get_id() ) );
			if ( 'posted' === $when ) {
				$lines[] = array(
					'id'                 => $id,
					'cost_of_goods_sold' => array( 'value' => 10 ),
				);
			}
			$request->set_param( 'line_items', $lines );
		}
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertCount( $address ? 1 : 2, $saved->get_items() );
		foreach ( $saved->get_items() as $item ) {
			$this->assertSame( 10.0, $item->get_cogs_value() );
		}
		$this->assertSame( $address ? 10.0 : 20.0, $saved->get_cogs_total_value() );
	}

	/**
	 * @testdox A custom line can supply an explicit converted cost without a catalog product.
	 *
	 * @testWith ["plain", 47]
	 *           ["coupon", 7]
	 *           ["quantity", 27]
	 *
	 * @param string $edit     Other changes in the request.
	 * @param float  $expected Order cost after the edit.
	 */
	public function test_rest_converted_custom_cost( string $edit, float $expected ): void {
		$this->enable_cogs_feature();
		add_filter( 'woocommerce_load_order_item_cogs_value', static fn( $cost ) => 2 * $cost );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $cost ) => $cost / 2 );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 'plain' === $edit ? 8 : 0 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 'plain' === $edit ? 5 : 1 );
		$order->calculate_totals();
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$line    = array(
			'name'               => 'Engraving',
			'total'              => '10',
			'cost_of_goods_sold' => array( 'value' => 7 ),
		);
		$lines   = array( $line );
		if ( 'coupon' === $edit ) {
			WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '1' ) );
			$order->apply_coupon( 'discount' );
			$request->set_param( 'coupon_lines', array() );
		} elseif ( 'quantity' === $edit ) {
			$product->set_cogs_value( 10 );
			$product->save();
			$lines[] = array(
				'id'       => $id,
				'quantity' => 2,
			);
		}
		$request->set_param( 'line_items', $lines );
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$this->assertSame( $expected, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A v1 addition can cache the original line before a separate copy is saved.
	 *
	 * @testWith [1, "calculate"]
	 *           [2, "calculate"]
	 *           [3, "refund"]
	 *           [1, "replace"]
	 *           [2, "quantity"]
	 *           [2, "totals"]
	 *
	 * @param int    $quantity Quantity priced on the updated line.
	 * @param string $edit     How the original product changes.
	 */
	public function test_rest_legacy_cost_after_addition( int $quantity, string $edit ): void {
		$this->toggle_cot_feature_and_usage( false );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$refund  = 'refund' === $edit;
		$id      = $order->add_product( $product, $refund ? 2 : 1 );
		$order->calculate_totals();
		if ( $refund ) {
			$line = array(
				'qty'          => 1,
				'refund_total' => 10,
			);
			wc_create_refund(
				array(
					'order_id'   => $order->get_id(),
					'amount'     => 10,
					'line_items' => array( $id => $line ),
				)
			);
		}
		$product->set_cogs_value( 10 );
		$product->save();
		$added  = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$update = array(
			'id'       => $id,
			'quantity' => $quantity,
		);
		if ( 'replace' === $edit ) {
			$product->set_cogs_value( 12 );
			$product->save();
			$update['product_id'] = $added->get_id();
		} elseif ( 'totals' === $edit ) {
			add_action(
				'woocommerce_order_before_calculate_totals',
				static function ( $taxes, $current ) use ( $id ) {
					$copy = $current->get_item( $id );
					$copy->calculate_cogs_value();
					$copy->save();
				},
				10,
				2
			);
		} elseif ( 'quantity' !== $edit ) {
			add_action(
				'woocommerce_rest_set_order_item',
				static function ( $item ) use ( $id ) {
					if ( $item->get_id() === $id ) {
						$item->calculate_cogs_value();
					}
				}
			);
		}
		$request = new WP_REST_Request( 'PUT', '/wc/v1/orders/' . $order->get_id() );
		$request->set_param(
			'line_items',
			array(
				array( 'product_id' => $added->get_id() ),
				$update,
			)
		);
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( (float) $order->get_total() + (float) $added->get_price(), (float) $saved->get_total() );
		$this->assertSame( $quantity, $saved->get_items()[ $id ]->get_quantity() );
		$this->assertSame( 10.0 * $quantity, $saved->get_items()[ $id ]->get_cogs_value() );
		$this->assertSame( 10.0 * ( 1 + $quantity - (int) $refund ), $saved->get_cogs_total_value() );
	}

	/**
	 * @testdox Filtering costs does not add parent order reads when v3 restores stock for removed lines.
	 *
	 * @testWith ["woocommerce_load_order_item_cogs_value"]
	 *           ["woocommerce_order_item_get_cogs_value"]
	 *
	 * @param string $hook Filter transforming line costs.
	 */
	public function test_rest_stock_removal_filtered_cost_parent_reads( string $hook ): void {
		$this->toggle_cot_feature_and_usage( false );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 20 );
		$product->save();
		$reads = array();
		foreach ( array( false, true ) as $filtered ) {
			$order = wc_create_order( array( 'status' => OrderStatus::PROCESSING ) );
			$items = array();
			for ( $i = 0; $i < 3; ++$i ) {
				$items[] = array(
					'id'       => $order->add_product( $product ),
					'quantity' => 0,
				);
			}
			$order->calculate_totals();
			wc_reduce_stock_levels( $order );
			$this->assertSame( 17, wc_get_product( $product->get_id() )->get_stock_quantity() );
			if ( $filtered ) {
				add_filter( $hook, static fn( $cost ) => $cost * 2 );
			}
			$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
			$request->set_param( 'line_items', $items );
			$before = did_filter( 'woocommerce_order_class' );
			$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
			$reads[] = did_filter( 'woocommerce_order_class' ) - $before;
			$this->assertSame( 20, wc_get_product( $product->get_id() )->get_stock_quantity() );
		}
		$this->assertSame( $reads[0], $reads[1], 'Filtering costs should reuse the prepared order.' );
	}

	/**
	 * @testdox A filtered item cost does not cause v1 to fetch the parent order for each submitted item.
	 *
	 * @testWith [true]
	 *           [false]
	 *           [true, true]
	 *           [false, true]
	 *
	 * @param bool $completed Whether to track historical costs during this edit.
	 * @param bool $getter    Whether to transform costs with a getter instead of a load filter.
	 */
	public function test_rest_legacy_filtered_cost_parent_reads( bool $completed, bool $getter = false ): void {
		$this->toggle_cot_feature_and_usage( false );
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => $completed ? OrderStatus::COMPLETED : OrderStatus::PROCESSING ) );
		$items   = array();
		for ( $i = 0; $i < 5; ++$i ) {
			$items[] = array( 'id' => $order->add_product( $product ) );
		}
		$order->calculate_totals();
		add_filter( $getter ? 'woocommerce_order_item_get_cogs_value' : 'woocommerce_load_order_item_cogs_value', static fn( $cost ) => $cost * 2 );
		$reads = array();
		foreach ( array( array( $items[0] ), $items ) as $rows ) {
			$request = new WP_REST_Request( 'PUT', '/wc/v1/orders/' . $order->get_id() );
			$request->set_param( 'line_items', $rows );
			$before = did_filter( 'woocommerce_order_class' );
			$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
			$reads[] = did_filter( 'woocommerce_order_class' ) - $before;
		}
		$this->assertLessThanOrEqual( $reads[0], $reads[1] );
	}

	/**
	 * @testdox REST keeps an explicit recalculation saved on a separate copy of a cached line.
	 *
	 * @testWith [false]
	 *           [true]
	 *           [true, 3]
	 *
	 * @param bool $reprice Whether a second line also changes quantity.
	 * @param int  $quantity Quantity saved on the copy.
	 */
	public function test_rest_separate_item_recalculation( bool $reprice, int $quantity = 2 ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product );
		if ( $reprice ) {
			$second = $order->add_product( $product );
		}
		$order->calculate_totals();
		$product->set_cogs_value( 10 );
		$product->save();
		add_filter(
			'woocommerce_rest_pre_insert_shop_order_object',
			static function ( $current ) use ( $id, $reprice, $quantity ) {
				$copy = $current->get_item( $id );
				if ( $reprice ) {
					$copy->set_quantity( $quantity );
				}
				$copy->calculate_cogs_value();
				$copy->save();
				return $current;
			}
		);
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$line    = array(
			'id'    => $id,
			'total' => '90',
		);
		if ( 3 === $quantity ) {
			$line['quantity'] = 2;
		}
		$lines = array( $line );
		if ( $reprice ) {
			$lines[] = array(
				'id'       => $second,
				'quantity' => 3,
			);
		}
		$request->set_param( 'line_items', $lines );
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( $reprice ? 10.0 * $quantity : 10.0, $saved->get_items()[ $id ]->get_cogs_value() );
		$this->assertSame( $reprice ? 30.0 + 10.0 * $quantity : 10.0, $saved->get_cogs_total_value() );
	}

	/**
	 * @testdox REST keeps an explicitly calculated converted line cost even on a zero-cost sale.
	 *
	 * @testWith [false, false]
	 *           [true, false]
	 *           [false, true]
	 *           [true, true]
	 *
	 * @param bool $coupon Whether to apply a coupon after preparing the item.
	 * @param bool $load   Whether the conversion happens when loading instead of reading the cost.
	 */
	public function test_rest_converted_item_cost( bool $coupon, bool $load ): void {
		$this->enable_cogs_feature();
		add_filter( $load ? 'woocommerce_load_order_item_cogs_value' : 'woocommerce_order_item_get_cogs_value', static fn( $cost ) => 2 * $cost );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $cost ) => $cost / 2 );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 0 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product );
		$order->calculate_totals();
		$product->set_cogs_value( 10 );
		$product->save();
		add_action( 'woocommerce_rest_set_order_item', static fn( $item ) => $item->calculate_cogs_value() );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$line    = array(
			'id'       => $id,
			'quantity' => 1,
		);
		$request->set_param( 'line_items', array( $line ) );
		if ( $coupon ) {
			WC_Helper_Coupon::create_coupon( 'discount', array( 'coupon_amount' => '1' ) );
			$request->set_param( 'coupon_lines', array( array( 'code' => 'discount' ) ) );
		}
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$this->assertSame( $load ? 10.0 : 20.0, ( new WC_Order_Item_Product( $id ) )->get_cogs_value() );
		$this->assertSame( $load ? 10.0 : 20.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A price saved by a totals callback still contributes to the shopper's total.
	 *
	 * @testWith ["v1", false]
	 *           ["v1", true]
	 *           ["v1", true, "line_items"]
	 *           ["v1", true, "shipping_lines"]
	 *           ["v1", true, "metadata"]
	 *           ["v2", false]
	 *           ["v2", true]
	 *           ["v3", false]
	 *           ["v3", true]
	 *
	 * @param string $version Orders endpoint version.
	 * @param bool   $enabled Whether the store tracks costs.
	 * @param string $group   Optional item array included in the request.
	 */
	public function test_rest_order_costs_on_update_price_callback( string $version, bool $enabled, string $group = '' ): void {
		if ( 'v1' === $version ) {
			$this->toggle_cot_feature_and_usage( false );
		}
		if ( $enabled ) {
			$this->enable_cogs_feature();
		}
		$product = WC_Helper_Product::create_simple_product( true, $enabled ? array( 'cogs_value' => 8 ) : array() );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$price = static function ( $taxes, $current ) use ( $id ) {
			$item = $current->get_item( $id );
			$item->set_subtotal( 35 );
			$item->set_total( 35 );
			$item->save();
		};
		add_action( 'woocommerce_order_before_calculate_totals', $price, 10, 2 );
		$request = new WP_REST_Request( 'PUT', '/wc/' . $version . '/orders/' . $order->get_id() );
		$request->set_param( 'billing', array( 'city' => 'Toronto' ) );
		if ( 'metadata' === $group ) {
			$request->set_param(
				'line_items',
				array(
					array(
						'id'        => $id,
						'quantity'  => 5,
						'meta_data' => array(
							array(
								'key'   => 'Size',
								'value' => 'Medium',
							),
						),
					),
				)
			);
		} elseif ( $group ) {
			$request->set_param( $group, 'line_items' === $group ? array() : array( array( 'method_id' => 'flat_rate' ) ) );
		}
		$response = $this->server->dispatch( $request );
		remove_action( 'woocommerce_order_before_calculate_totals', $price );
		$this->assertSame( 200, $response->get_status() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 35.0, (float) $saved->get_item( $id )->get_total() );
		$this->assertSame( 35.0, (float) $saved->get_total() );
		if ( $enabled ) {
			$this->assertSame( 40.0, $saved->get_cogs_total_value() );
		}
	}

	/**
	 * @testdox Product callbacks can still change a shipping price before the REST order reads it.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $enabled Whether the store tracks costs.
	 */
	public function test_rest_order_costs_on_update_lazy_shipping( bool $enabled ): void {
		if ( $enabled ) {
			$this->enable_cogs_feature();
		}
		$order    = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_total( 5 );
		$order->add_item( $shipping );
		$order->add_product( WC_Helper_Product::create_simple_product(), 5 );
		$order->calculate_totals();
		$price  = static function ( $items, $current, $types ) use ( $shipping ) {
			if ( array( 'line_item' ) === $types ) {
				$shipping->set_total( 10 );
				$shipping->save();
			}
			return $items;
		};
		$before = static function () use ( $price ) {
			add_filter( 'woocommerce_order_get_items', $price, 10, 3 );
		};
		add_action( 'woocommerce_order_before_calculate_totals', $before );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_param( 'billing', array( 'city' => 'Toronto' ) );
		try {
			$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		} finally {
			remove_action( 'woocommerce_order_before_calculate_totals', $before );
			remove_filter( 'woocommerce_order_get_items', $price );
		}
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 10.0, (float) $saved->get_shipping_total() );
		$this->assertSame( (float) $order->get_total() + 5, (float) $saved->get_total() );
	}

	/**
	 * @testdox A failed refund check returns an order read error before changing the address.
	 */
	public function test_rest_order_costs_on_update_refund_query(): void {
		$this->enable_cogs_feature();
		$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$fail  = static function ( $result, $args ) {
			if ( 'shop_order_refund' === $args['type'] && 'ids' === $args['return'] ) {
				throw new Exception( 'Cannot verify refunds.' );
			}
			return $result;
		};
		add_filter( 'woocommerce_order_query', $fail, 10, 2 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_param( 'billing', array( 'city' => 'Toronto' ) );
		try {
			$response = $this->server->dispatch( $request );
		} finally {
			remove_filter( 'woocommerce_order_query', $fail );
		}
		$this->assertSame( 'woocommerce_unreadable_order_items', $response->get_data()['code'] );
		$this->assertSame( '', ( new WC_Order( $order->get_id() ) )->get_billing_city() );
	}

	/**
	 * @testdox A failed item read after the snapshot cannot replace the shopper's total.
	 *
	 * @testWith ["v1"]
	 *           ["v2"]
	 *           ["v3"]
	 *
	 * @param string $version Orders endpoint version.
	 */
	public function test_rest_order_costs_on_update_failed_second_read( string $version ): void {
		if ( 'v1' === $version ) {
			$this->toggle_cot_feature_and_usage( false );
		}
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$reads = 0;
		$fail  = static function ( $cost, $item ) use ( &$reads, $id ) {
			if ( $item->get_id() === $id && 2 === ++$reads ) {
				throw new Exception( 'Cannot load item.' );
			}
			return $cost;
		};
		add_filter( 'woocommerce_load_order_item_cogs_value', $fail, 10, 2 );
		$request = new WP_REST_Request( 'PUT', '/wc/' . $version . '/orders/' . $order->get_id() );
		$request->set_param( 'line_items', array( array( 'product_id' => $product->get_id() ) ) );
		$response = $this->server->dispatch( $request );
		remove_filter( 'woocommerce_load_order_item_cogs_value', $fail );
		$saved = new WC_Order( $order->get_id() );
		$this->assertCount( 1, $saved->get_items() );
		$this->assertSame( $order->get_total(), $saved->get_total(), 'HTTP ' . $response->get_status() . ', reads ' . $reads );
		$this->assertSame( 40.0, $saved->get_cogs_total_value() );
		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
	}

	/**
	 * @testdox Changing the billing country still calculates tax on the sale regardless of cost tracking.
	 *
	 * @testWith [true]
	 *           [false]
	 *           [true, true]
	 *           [false, true]
	 *           [true, false, true]
	 *           [true, false, false, true]
	 *           [false, false, false, true]
	 *           [true, false, false, false, true]
	 *           [false, false, false, false, true]
	 *
	 * @param bool $enabled    Whether the store tracks costs.
	 * @param bool $external   A tax provider saves its own tax row.
	 * @param bool $unreadable The order loses access to the tax row during calculation.
	 * @param bool $pickup     A callback saves a separate copy of the shipping line before tax.
	 * @param bool $exemption  A callback updates a submitted exemption field on a separate copy.
	 */
	public function test_rest_tax_change_independent_of_cogs( bool $enabled, bool $external = false, bool $unreadable = false, bool $pickup = false, bool $exemption = false ): void {
		if ( $enabled ) {
			$this->enable_cogs_feature();
		} else {
			$this->disable_cogs_feature();
		}
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', TaxBasedOn::BILLING );
		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'NL',
				'tax_rate'          => '9.0000',
				'tax_rate_name'     => 'NL VAT',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '100' ) );
		if ( $enabled ) {
			$product->set_cogs_value( 40 );
			$product->save();
		}
		$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->set_billing_country( $unreadable ? 'NL' : 'BE' );
		$id = $order->add_product( $product );
		if ( $pickup ) {
			update_option( 'woocommerce_default_country', 'BE' );
			$shipping = new WC_Order_Item_Shipping();
			$shipping->set_method_id( 'flat_rate' );
			$order->add_item( $shipping );
		}
		$order->calculate_totals();
		$this->assertEquals( $unreadable ? 109 : 100, $order->get_total() );
		if ( $enabled ) {
			$product->set_cogs_value( 70 );
			$product->save();
		}

		if ( $pickup ) {
			add_action(
				'woocommerce_order_before_calculate_taxes',
				static function ( $args, $current ) use ( $shipping ) {
					$copy = $current->get_item( $shipping->get_id() );
					$copy->set_method_id( 'local_pickup' );
					$copy->save();
				},
				10,
				2
			);
		}
		if ( $external ) {
			add_action(
				'woocommerce_order_before_calculate_taxes',
				static function () use ( $order, $rate_id ) {
					$tax = new WC_Order_Item_Tax();
					$tax->set_order_id( $order->get_id() );
					$tax->set_rate( $rate_id );
					$tax->set_tax_total( 9 );
					$tax->save();
				}
			);
		}
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		if ( $exemption ) {
			$field = array(
				'id'    => wc_add_order_item_meta( $id, 'Exempt', 'no' ),
				'key'   => 'Exempt',
				'value' => 'no',
			);
			$line  = array(
				'id'        => $id,
				'meta_data' => array( $field ),
			);
			$request->set_param( 'line_items', array( $line ) );
			add_action(
				'woocommerce_order_before_calculate_taxes',
				static function ( $args, $current ) use ( $id ) {
					$copy = $current->get_item( $id );
					$copy->update_meta_data( 'Exempt', 'yes' );
					$copy->save();
				},
				10,
				2
			);
			add_filter( 'woocommerce_order_item_get_tax_class', static fn( $tax_class, $item ) => 'yes' === $item->get_meta( 'Exempt' ) ? 'zero-rate' : $tax_class, 10, 2 );
		}
		if ( $unreadable ) {
			$skip = static fn( $classname, $type ) => OrderItemType::TAX === $type ? false : $classname;
			add_action( 'woocommerce_order_before_calculate_taxes', static fn() => add_filter( 'woocommerce_get_order_item_classname', $skip, 10, 2 ) );
			$request->set_param( 'billing', array( 'country' => 'BE' ) );
			$response = $this->server->dispatch( $request );
			remove_filter( 'woocommerce_get_order_item_classname', $skip );
			$this->assertGreaterThanOrEqual( 400, $response->get_status() );
			$original = new WC_Order( $order->get_id() );
			$this->assertSame( 'NL', $original->get_billing_country() );
			$this->assertEquals( 109, $original->get_total() );
			$this->assertEquals( 9, ( new WC_Order_Item_Product( $id ) )->get_total_tax() );
			return;
		}
		$request->set_param( 'billing', array( 'country' => 'NL' ) );
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertEquals( 109, $saved->get_total() );
		$this->assertEquals( 9, $saved->get_total_tax() );
		$this->assertEquals( 9, array_sum( wp_list_pluck( $saved->get_tax_totals(), 'amount' ) ) );
		$this->assertEquals( 100, ( new WC_Order_Item_Product( $id ) )->get_total() );
		if ( $enabled ) {
			$this->assertSame( $exemption ? 70.0 : 40.0, $saved->get_cogs_total_value() );
		}
	}

	/**
	 * Add a product order item with a given Cost of Goods Sold to an existing order.
	 *
	 * @param WC_Order $order The target order.
	 * @param float    $cogs_value The COGS value of the product.
	 * @param int      $quantity The quantity of the order item.
	 */
	private function add_product_with_cogs_to_order( WC_Order $order, float $cogs_value, int $quantity ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_cogs_value( $cogs_value );
		$product->save();
		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( $quantity );
		$item->save();
		$order->add_item( $item );
	}

	/**
	 * @testdox Updating an order with incomplete meta_data entries does not cause errors.
	 */
	public function test_update_meta_data_with_incomplete_entries(): void {
		$order = wc_create_order();

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'meta_data' => $this->get_incomplete_meta_data_input() ) ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$this->assert_incomplete_meta_data_handled_correctly( wc_get_order( $order->get_id() ) );
	}

	/**
	 * @testdox Updating an order accepts round-tripped line item meta_data display values with complex values.
	 */
	public function test_update_line_item_meta_data_ignores_display_values_with_complex_values(): void {
		$product            = WC_Helper_Product::create_simple_product();
		$complex_meta_value = array(
			array(
				'guid'      => 'https://example.com/wp-content/uploads/2022/03/upload.jpg',
				'file_type' => 'image/jpeg',
				'file_name' => 'upload.jpg',
				'title'     => 'upload',
				'key'       => 'file-key',
			),
		);

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params(
			array(
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
						'meta_data'  => array(
							array(
								'key'   => '_file_upload_data',
								'value' => $complex_meta_value,
							),
						),
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 201, $response->get_status() );

		$response_data  = $response->get_data();
		$line_item_data = $response_data['line_items'][0];
		$meta_data      = $line_item_data['meta_data'][0];
		$this->assertIsArray( $meta_data['display_value'] );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $response_data['id'] );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'status'     => OrderStatus::PROCESSING,
					'line_items' => array(
						array(
							'id'        => $line_item_data['id'],
							'meta_data' => array( $meta_data ),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$order      = wc_get_order( $response_data['id'] );
		$line_items = $order->get_items( 'line_item' );
		$line_item  = $line_items[ $line_item_data['id'] ];
		$this->assertEquals( $complex_meta_value, $line_item->get_meta( '_file_upload_data' ) );
	}

	/**
	 * @testdox Published order schema advertises a standard type union for meta_data value/display_value, not the non-standard 'mixed'.
	 */
	public function test_meta_data_schema_advertises_type_union(): void {
		$expected_union = array( 'null', 'object', 'string', 'number', 'boolean', 'integer', 'array' );

		$schema     = $this->endpoint->get_item_schema();
		$properties = $schema['properties'];

		// Every order meta_data value field, at every level, should advertise the union instead of 'mixed'.
		$meta_containers = array(
			$properties['meta_data']['items']['properties'],
			$properties['line_items']['items']['properties']['meta_data']['items']['properties'],
			$properties['tax_lines']['items']['properties']['meta_data']['items']['properties'],
			$properties['shipping_lines']['items']['properties']['meta_data']['items']['properties'],
			$properties['fee_lines']['items']['properties']['meta_data']['items']['properties'],
			$properties['coupon_lines']['items']['properties']['meta_data']['items']['properties'],
		);
		foreach ( $meta_containers as $meta_properties ) {
			$this->assertEquals( $expected_union, $meta_properties['value']['type'] );
		}

		// The line item block also exposes read-only display fields with the same union type.
		$line_item_meta = $properties['line_items']['items']['properties']['meta_data']['items']['properties'];
		$this->assertEquals( $expected_union, $line_item_meta['display_value']['type'] );
		$this->assertTrue( $line_item_meta['display_value']['readonly'] );
		$this->assertTrue( $line_item_meta['display_key']['readonly'] );
	}

	/**
	 * Line items that point to a missing product.
	 *
	 * @return array<string, array{callable(): array<string, int|string>}>
	 */
	public function provide_line_items_with_missing_product(): array {
		return array(
			'deleted variation' => array(
				static function (): array {
					$variable  = WC_Helper_Product::create_variation_product();
					$variation = wc_get_product( $variable->get_children()[0] );
					$line_item = array(
						'product_id'   => $variable->get_id(),
						'variation_id' => $variation->get_id(),
					);
					$variation->delete( true );

					return $line_item;
				},
			),
			'unknown SKU'       => array(
				static function (): array {
					return array( 'sku' => 'missing-sku' );
				},
			),
		);
	}

	/**
	 * @testdox POST /orders rejects a line item for a missing product ($_dataName), and creates no order.
	 * @dataProvider provide_line_items_with_missing_product
	 *
	 * @param callable $build_line_item Builds the line item payload.
	 */
	public function test_create_order_rejects_line_item_with_missing_product( callable $build_line_item ): void {
		$line_item   = $build_line_item();
		$query_args  = array(
			'return' => 'ids',
			'limit'  => -1,
		);
		$order_count = count( wc_get_orders( $query_args ) );

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'line_items' => array( $line_item ) ) ) );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status(), 'The request should be rejected.' );
		$this->assertSame( 'woocommerce_rest_invalid_product_id', $response->get_data()['code'], 'The error should name the invalid product.' );
		$this->assertCount( $order_count, wc_get_orders( $query_args ), 'No order should be created.' );
	}

	/**
	 * @testdox POST /orders adds a custom line item that has a name and total but no product.
	 */
	public function test_create_order_with_custom_line_item(): void {
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'line_items' => array(
						array(
							'name'     => 'Gift wrap',
							'quantity' => 2,
							'total'    => '5.00',
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertSame( 201, $response->get_status(), 'The order should be created.' );
		$item = current( wc_get_order( $response->get_data()['id'] )->get_items() );
		$this->assertSame( 0, $item->get_product_id(), 'The item should have no product.' );
		$this->assertSame( 'Gift wrap', $item->get_name(), 'The item should keep its name.' );
		$this->assertSame( 2, $item->get_quantity(), 'The item should keep its quantity.' );
		$this->assertSame( 5.0, (float) $item->get_total(), 'The item should keep its total.' );
	}

	/**
	 * @testdox PUT /orders with a deleted product leaves earlier new items and their stock unchanged.
	 */
	public function test_update_order_with_deleted_product_saves_no_earlier_items(): void {
		list( $order ) = $this->create_order_with_line_item();
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$stocked = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);

		$deleted    = WC_Helper_Product::create_simple_product();
		$deleted_id = $deleted->get_id();
		$deleted->delete( true );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'line_items' => array(
						array(
							'product_id' => $stocked->get_id(),
							'quantity'   => 2,
						),
						array( 'product_id' => $deleted_id ),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status(), 'The request should be rejected.' );
		$this->assertSame( 'woocommerce_rest_invalid_product_id', $response->get_data()['code'], 'The error should name the invalid product.' );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_items(), 'The order should keep only its original line item.' );
		$this->assertSame( 10, wc_get_product( $stocked->get_id() )->get_stock_quantity(), 'The stock should not change.' );
	}

	/**
	 * @testdox PUT /orders still updates an existing line item whose product was deleted.
	 */
	public function test_update_existing_line_item_with_deleted_product_succeeds(): void {
		list( $order, $item_id ) = $this->create_order_with_line_item();
		$product_id              = ( new WC_Order_Item_Product( $item_id ) )->get_product_id();
		wc_get_product( $product_id )->delete( true );

		$response = $this->dispatch_line_item_update(
			$order->get_id(),
			array(
				'id'         => $item_id,
				'product_id' => $product_id,
				'quantity'   => 2,
			)
		);

		$this->assertSame( 200, $response->get_status(), 'The update should succeed.' );
		$this->assertSame( 2, ( new WC_Order_Item_Product( $item_id ) )->get_quantity(), 'The quantity should be updated.' );
	}

	/**
	 * @testdox prepare_line_items() rejects a new line item for a deleted product, for subclasses that skip the up-front check.
	 */
	public function test_prepare_line_items_rejects_new_line_item_with_deleted_product(): void {
		$deleted    = WC_Helper_Product::create_simple_product();
		$deleted_id = $deleted->get_id();
		$deleted->delete( true );

		$controller = new class() extends WC_REST_Orders_Controller {
			/**
			 * Public wrapper for prepare_line_items().
			 *
			 * @param array $posted Line item data.
			 * @return WC_Order_Item_Product
			 */
			public function call_prepare_line_items( array $posted ) {
				return $this->prepare_line_items( $posted );
			}
		};

		$this->expectException( WC_REST_Exception::class );
		$this->expectExceptionMessage( 'Invalid product ID.' );
		$this->expectExceptionCode( 400 );

		$controller->call_prepare_line_items( array( 'product_id' => $deleted_id ) );
	}

	/**
	 * Builds a variable product with a single variation carrying a real "color" attribute.
	 *
	 * @return array Two-element array: the WC_Product_Variable parent and its WC_Product_Variation.
	 */
	private function create_variable_product_with_color_variation(): array {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'REST Switch Parent' );

		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'color' );
		$attribute->set_options( array( 'blue', 'green' ) );
		$attribute->set_variation( true );
		$parent->set_attributes( array( $attribute ) );
		$parent->save();

		$variation = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'REST-VAR-' . wp_generate_uuid4(),
			10,
			array( 'color' => 'blue' )
		);

		return array( $parent, $variation );
	}

	/**
	 * Creates an order carrying the given variation as its single line item.
	 *
	 * @param WC_Product_Variation $variation Variation to add as a line item.
	 * @return array Two-element array: the saved WC_Order and the line item ID.
	 */
	private function create_order_with_variation_line_item( $variation ): array {
		$order = new WC_Order();
		$item  = new WC_Order_Item_Product();
		$item->set_product( $variation );
		$item->set_quantity( 1 );
		$item->set_total( 10 );
		$order->add_item( $item );
		$order->save();

		return array( $order, $item->get_id() );
	}

	/**
	 * Dispatches a v3 line-item update.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $line_item Line-item payload.
	 * @return WP_REST_Response
	 */
	private function dispatch_line_item_update( int $order_id, array $line_item ): WP_REST_Response {
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'line_items' => array( $line_item ) ) ) );

		return $this->server->dispatch( $request );
	}

	/**
	 * Dispatches a v3 line-item update after deleting its variation during product resolution.
	 *
	 * @param int                       $order_id Order ID.
	 * @param int                       $item_id Line item ID.
	 * @param WC_Product_Variation      $variation Variation to delete.
	 * @param array<string, int|string> $line_item Line-item payload.
	 * @return WP_REST_Response
	 */
	private function dispatch_line_item_update_after_deleting_variation( int $order_id, int $item_id, WC_Product_Variation $variation, array $line_item ): WP_REST_Response {
		$delete_variation = static function ( $product, $order_item ) use ( $item_id, $variation ) {
			static $deleted = false;

			if ( ! $deleted && $item_id === $order_item->get_id() ) {
				$deleted = true;
				wp_delete_post( $variation->get_id(), true );
			}

			return $product;
		};
		add_filter( 'woocommerce_get_product_from_item', $delete_variation, 10, 2 );

		try {
			return $this->dispatch_line_item_update( $order_id, array_merge( array( 'id' => $item_id ), $line_item ) );
		} finally {
			remove_filter( 'woocommerce_get_product_from_item', $delete_variation, 10 );
		}
	}

	/**
	 * @testdox PUT /orders that switches a variation line item to a simple product clears variation_id over the REST round trip.
	 */
	public function test_update_line_item_to_simple_product_clears_variation_id(): void {
		$fixture                 = $this->create_variable_product_with_color_variation();
		$variation               = $fixture[1];
		list( $order, $item_id ) = $this->create_order_with_variation_line_item( $variation );
		$simple                  = WC_Helper_Product::create_simple_product();

		$this->assertSame( $variation->get_id(), (int) wc_get_order_item_meta( $item_id, '_variation_id' ), 'Precondition: the line item stored the variation ID.' );

		$response = $this->dispatch_line_item_update(
			$order->get_id(),
			array(
				'id'         => $item_id,
				'product_id' => $simple->get_id(),
			)
		);
		$this->assertSame( 200, $response->get_status(), 'The update should succeed.' );

		$reloaded = new WC_Order_Item_Product( $item_id );
		$this->assertSame( 0, $reloaded->get_variation_id(), 'variation_id should be reset to 0 after switching to a simple product over REST.' );
		$this->assertSame( 0, (int) wc_get_order_item_meta( $item_id, '_variation_id' ), 'The persisted _variation_id meta should be 0.' );
		$this->assertSame( $simple->get_id(), $reloaded->get_product()->get_id(), 'get_product() should resolve to the simple product, not the old variation.' );
	}

	/**
	 * @testdox PUT /orders with an unchanged parent preserves the variation while ignoring view-context variation ID filters.
	 */
	public function test_update_line_item_with_unchanged_parent_preserves_variation_id(): void {
		list( $parent, $variation ) = $this->create_variable_product_with_color_variation();
		$parent->set_name( 'Updated parent name' );
		$parent->set_tax_class( 'reduced-rate' );
		$parent->save();
		list( $order, $item_id ) = $this->create_order_with_variation_line_item( $variation );
		$item                    = new WC_Order_Item_Product( $item_id );
		$item->set_name( 'Historical line item name' );
		$item->set_tax_class( '' );
		$item->save();
		$variation_id_filter    = static function ( $variation_id, $order_item ) use ( $item_id ) {
			return $item_id === $order_item->get_id() ? 0 : $variation_id;
		};
		$variation_id_hook_name = 'woocommerce_order_item_get_variation_id';
		add_filter( $variation_id_hook_name, $variation_id_filter, 10, 2 );

		try {
			$response = $this->dispatch_line_item_update(
				$order->get_id(),
				array(
					'id'         => $item_id,
					'product_id' => $parent->get_id(),
				)
			);
		} finally {
			remove_filter( $variation_id_hook_name, $variation_id_filter, 10 );
		}
		$this->assertSame( 200, $response->get_status(), 'A product_id-only payload targeting the variable parent succeeds with no error.' );

		$response_item = $response->get_data()['line_items'][0];
		$reloaded      = new WC_Order_Item_Product( $item_id );
		$this->assertSame( $variation->get_id(), $reloaded->get_variation_id(), 'Omitting variation_id should preserve the existing variation.' );
		$this->assertSame( $variation->get_id(), (int) wc_get_order_item_meta( $item_id, '_variation_id' ), 'The persisted _variation_id meta should remain unchanged.' );
		$this->assertSame( $variation->get_id(), $reloaded->get_product()->get_id(), 'get_product() should continue to resolve to the variation.' );
		$this->assertSame( $parent->get_id(), $response_item['product_id'], 'The response should retain the variable parent product ID.' );
		$this->assertSame( $variation->get_id(), $response_item['variation_id'], 'The response should retain the variation ID.' );
		$this->assertSame( 'Historical line item name', $reloaded->get_name(), 'Naming the line\'s own parent should leave the name it was sold under alone.' );
		$this->assertSame( '', $reloaded->get_tax_class(), 'Naming the line\'s own parent should leave the tax class it was sold under alone.' );
	}

	/**
	 * @testdox PUT /orders naming a line's own product keeps the name and tax class it was sold with, on a completed order too.
	 */
	public function test_update_line_item_with_unchanged_product_keeps_name_and_tax_class(): void {
		$product = WC_Helper_Product::create_simple_product();
		$order   = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item           = current( $order->get_items() );
		$sold_name      = $item->get_name();
		$sold_tax_class = $item->get_tax_class();

		$product->set_name( 'Renamed after the sale' );
		$product->set_tax_class( 'reduced-rate' );
		$product->save();
		$this->assertSame( 'reduced-rate', $product->get_tax_class(), 'Precondition: the product moved to another tax class.' );

		$response = $this->dispatch_line_item_update(
			$order->get_id(),
			array(
				'id'         => $item->get_id(),
				'product_id' => $product->get_id(),
				'quantity'   => 3,
			)
		);
		$this->assertSame( 200, $response->get_status(), 'An update naming the line\'s own product should succeed.' );

		$reloaded = new WC_Order_Item_Product( $item->get_id() );
		$this->assertSame( 3, $reloaded->get_quantity(), 'The posted quantity should be applied.' );
		$this->assertSame( $sold_name, $reloaded->get_name(), 'The line should keep the name it was sold under.' );
		$this->assertSame( $sold_tax_class, $reloaded->get_tax_class(), 'The line should keep the tax class it was sold under.' );
		$this->assertSame( $sold_tax_class, $response->get_data()['line_items'][0]['tax_class'], 'The response should report the stored tax class.' );
	}

	/**
	 * @testdox PUT /orders switching a line to another product takes that product's name and tax class.
	 */
	public function test_update_line_item_with_another_product_takes_its_name_and_tax_class(): void {
		$product = WC_Helper_Product::create_simple_product();
		$order   = WC_Helper_Order::create_order( 1, $product );
		$item    = current( $order->get_items() );
		$other   = WC_Helper_Product::create_simple_product();
		$other->set_name( 'The other product' );
		$other->set_tax_class( 'reduced-rate' );
		$other->save();

		$response = $this->dispatch_line_item_update(
			$order->get_id(),
			array(
				'id'         => $item->get_id(),
				'product_id' => $other->get_id(),
			)
		);
		$this->assertSame( 200, $response->get_status(), 'Switching the line to another product should succeed.' );

		$reloaded = new WC_Order_Item_Product( $item->get_id() );
		$this->assertSame( $other->get_id(), $reloaded->get_product_id(), 'The line should point at the other product.' );
		$this->assertSame( 'The other product', $reloaded->get_name(), 'The line should take the other product\'s name.' );
		$this->assertSame( 'reduced-rate', $reloaded->get_tax_class(), 'The line should take the other product\'s tax class.' );
	}

	/**
	 * @testdox PUT /orders echoing a line's variation keeps the name and tax class it was sold with.
	 */
	public function test_update_line_item_with_echoed_variation_keeps_name_and_tax_class(): void {
		list( $parent, $variation ) = $this->create_variable_product_with_color_variation();
		list( $order, $item_id )    = $this->create_order_with_variation_line_item( $variation );
		$item                       = new WC_Order_Item_Product( $item_id );
		$item->set_name( 'Historical line item name' );
		$item->set_tax_class( '' );
		$item->save();
		$variation->set_tax_class( 'reduced-rate' );
		$variation->save();

		$response = $this->dispatch_line_item_update(
			$order->get_id(),
			array(
				'id'           => $item_id,
				'product_id'   => $parent->get_id(),
				'variation_id' => $variation->get_id(),
				'quantity'     => 2,
			)
		);
		$this->assertSame( 200, $response->get_status(), 'Echoing the line\'s own variation should succeed.' );

		$reloaded = new WC_Order_Item_Product( $item_id );
		$this->assertSame( 2, $reloaded->get_quantity(), 'The posted quantity should be applied.' );
		$this->assertSame( $variation->get_id(), $reloaded->get_variation_id(), 'The variation should be kept.' );
		$this->assertSame( 'Historical line item name', $reloaded->get_name(), 'The line should keep the name it was sold under.' );
		$this->assertSame( '', $reloaded->get_tax_class(), 'The line should keep the tax class it was sold under.' );
	}

	/**
	 * @testdox PUT /orders with an unchanged parent demotes the line item if its variation is deleted after loading.
	 */
	public function test_update_line_item_demotes_when_variation_is_deleted_after_loading(): void {
		list( $parent, $variation ) = $this->create_variable_product_with_color_variation();
		list( $order, $item_id )    = $this->create_order_with_variation_line_item( $variation );

		$response = $this->dispatch_line_item_update_after_deleting_variation(
			$order->get_id(),
			$item_id,
			$variation,
			array( 'product_id' => $parent->get_id() )
		);

		$this->assertSame( 200, $response->get_status(), 'A variation deleted after item loading should not reject the order update.' );

		$response_item = $response->get_data()['line_items'][0];
		$reloaded      = new WC_Order_Item_Product( $item_id );
		$this->assertSame( 0, $reloaded->get_variation_id(), 'The deleted variation should not be restored.' );
		$this->assertSame( 0, (int) wc_get_order_item_meta( $item_id, '_variation_id' ), 'The persisted variation ID should be cleared.' );
		$this->assertSame( $parent->get_id(), $reloaded->get_product_id(), 'The line item should retain the parent product ID.' );
		$this->assertSame( $parent->get_id(), $reloaded->get_product()->get_id(), 'The line item should resolve to the parent product.' );
		$this->assertSame( 0, $response_item['variation_id'], 'The response should expose the demoted line item.' );
	}

	/**
	 * @testdox PUT /orders with an unchanged parent leaves an existing variation alone, so an extension veto on restoring it is never consulted.
	 */
	public function test_update_line_item_with_unchanged_parent_does_not_restore_an_existing_variation(): void {
		list( $parent, $variation ) = $this->create_variable_product_with_color_variation();
		list( $order, $item_id )    = $this->create_order_with_variation_line_item( $variation );
		$extension_validation_armed = false;

		$filter_item_class  = static function ( $classname, $item_type, $filtered_item_id ) use ( $item_id ) {
			return 'line_item' === $item_type && $item_id === (int) $filtered_item_id
				? WC_REST_Orders_Controller_Rejecting_Order_Item_Product::class
				: $classname;
		};
		$reject_restoration = static function ( $product, $order_item ) use ( $item_id, &$extension_validation_armed ) {
			if ( $item_id === $order_item->get_id() && $order_item instanceof WC_REST_Orders_Controller_Rejecting_Order_Item_Product ) {
				WC_REST_Orders_Controller_Rejecting_Order_Item_Product::$reject_variation_restoration = true;
				$extension_validation_armed = true;
			}

			return $product;
		};

		add_filter( 'woocommerce_get_order_item_classname', $filter_item_class, 10, 3 );
		add_filter( 'woocommerce_get_product_from_item', $reject_restoration, 10, 2 );
		wc_get_container()->get( OrderCache::class )->remove( $order->get_id() );

		try {
			$response = $this->dispatch_line_item_update(
				$order->get_id(),
				array(
					'id'         => $item_id,
					'product_id' => $parent->get_id(),
				)
			);
		} finally {
			remove_filter( 'woocommerce_get_order_item_classname', $filter_item_class, 10 );
			remove_filter( 'woocommerce_get_product_from_item', $reject_restoration, 10 );
			WC_REST_Orders_Controller_Rejecting_Order_Item_Product::$reject_variation_restoration = false;
		}

		$this->assertSame( 'product_variation', get_post_type( $variation->get_id() ), 'Precondition: the stored variation still exists.' );
		$this->assertTrue( $extension_validation_armed, 'Precondition: the filtered order item subclass handled the update.' );
		$this->assertSame( 200, $response->get_status(), 'Nothing is restored, so the extension veto has nothing to reject.' );
		$this->assertSame( $variation->get_id(), (int) wc_get_order_item_meta( $item_id, '_variation_id' ), 'The line item should keep its variation.' );
	}

	/**
	 * @testdox PUT /orders swallows an extension veto that coincides with a deleted variation and demotes the item.
	 */
	public function test_update_line_item_swallows_extension_veto_when_variation_is_also_deleted(): void {
		list( $parent, $variation ) = $this->create_variable_product_with_color_variation();
		list( $order, $item_id )    = $this->create_order_with_variation_line_item( $variation );

		$filter_item_class = static function ( $classname, $item_type, $filtered_item_id ) use ( $item_id ) {
			return 'line_item' === $item_type && $item_id === (int) $filtered_item_id
				? WC_REST_Orders_Controller_Rejecting_Order_Item_Product::class
				: $classname;
		};
		$arm_and_delete    = static function ( $product, $order_item ) use ( $item_id, $variation ) {
			static $done = false;

			if ( ! $done && $item_id === $order_item->get_id() && $order_item instanceof WC_REST_Orders_Controller_Rejecting_Order_Item_Product ) {
				$done = true;
				WC_REST_Orders_Controller_Rejecting_Order_Item_Product::$reject_variation_restoration = true;
				wp_delete_post( $variation->get_id(), true );
			}

			return $product;
		};

		add_filter( 'woocommerce_get_order_item_classname', $filter_item_class, 10, 3 );
		add_filter( 'woocommerce_get_product_from_item', $arm_and_delete, 10, 2 );
		wc_get_container()->get( OrderCache::class )->remove( $order->get_id() );

		try {
			$response = $this->dispatch_line_item_update(
				$order->get_id(),
				array(
					'id'         => $item_id,
					'product_id' => $parent->get_id(),
				)
			);
		} finally {
			remove_filter( 'woocommerce_get_order_item_classname', $filter_item_class, 10 );
			remove_filter( 'woocommerce_get_product_from_item', $arm_and_delete, 10 );
			WC_REST_Orders_Controller_Rejecting_Order_Item_Product::$reject_variation_restoration = false;
		}

		$this->assertSame( 200, $response->get_status(), 'An extension veto for an already-deleted variation should be swallowed like the core throw.' );

		$reloaded = new WC_Order_Item_Product( $item_id );
		$this->assertSame( 0, $reloaded->get_variation_id(), 'The deleted variation should not be restored.' );
		$this->assertSame( $parent->get_id(), $reloaded->get_product_id(), 'The line item should retain the parent product ID.' );
	}

	/**
	 * @testdox PUT /orders with an echoed variation ID demotes the line item if the variation is deleted after loading.
	 */
	public function test_update_line_item_with_echoed_variation_id_demotes_when_variation_is_deleted_after_loading(): void {
		list( $parent, $variation ) = $this->create_variable_product_with_color_variation();

		$parent_sku = 'REST-V3-PARENT-' . wp_generate_uuid4();
		$parent->set_sku( $parent_sku );
		$parent->save();
		$variation->set_sku( '' );
		$variation->save();
		list( $order, $item_id ) = $this->create_order_with_variation_line_item( $variation );

		$response = $this->dispatch_line_item_update_after_deleting_variation(
			$order->get_id(),
			$item_id,
			$variation,
			array(
				'product_id'   => $parent->get_id(),
				'variation_id' => $variation->get_id(),
				'sku'          => $parent_sku,
			)
		);

		$this->assertSame( 200, $response->get_status(), 'Echoing the stored variation ID back should not reject the order update.' );

		$reloaded = new WC_Order_Item_Product( $item_id );
		$this->assertSame( 0, $reloaded->get_variation_id(), 'The deleted variation should not be restored.' );
		$this->assertSame( $parent->get_id(), $reloaded->get_product_id(), 'The line item should retain the parent product ID.' );
	}

	/**
	 * @testdox PUT /orders with an explicit zero variation ID demotes a variation even when SKU resolves to it.
	 */
	public function test_update_line_item_with_zero_variation_id_and_current_sku_switches_to_parent(): void {
		list( $parent, $variation ) = $this->create_variable_product_with_color_variation();

		$parent->set_name( 'REST V3 parent product' );
		$parent->set_tax_class( '' );
		$parent->save();
		$variation_sku = 'REST-V3-VARIATION-' . wp_generate_uuid4();
		$variation->set_sku( $variation_sku );
		$variation->set_tax_class( 'reduced-rate' );
		$variation->save();

		list( $order, $item_id ) = $this->create_order_with_variation_line_item( $variation );

		$response = $this->dispatch_line_item_update(
			$order->get_id(),
			array(
				'id'           => $item_id,
				'product_id'   => $parent->get_id(),
				'variation_id' => 0,
				'sku'          => $variation_sku,
			)
		);
		$this->assertSame( 200, $response->get_status(), 'Explicitly demoting the line item should succeed.' );

		$reloaded = new WC_Order_Item_Product( $item_id );
		$this->assertSame( 0, $reloaded->get_variation_id(), 'An explicit zero variation ID should clear the existing variation.' );
		$this->assertSame( $parent->get_id(), $reloaded->get_product_id(), 'The line item should retain the submitted parent product ID.' );
		$this->assertSame( $parent->get_id(), $reloaded->get_product()->get_id(), 'The line item should resolve to the parent product.' );
		$this->assertSame( $parent->get_name(), $reloaded->get_name(), 'The line-item name should be synchronized with the parent product.' );
		$this->assertSame( $parent->get_tax_class(), $reloaded->get_tax_class(), 'The line-item tax class should be synchronized with the parent product.' );
	}

	/**
	 * @testdox PUT /orders with the parent product as variation_id does not restore the existing variation.
	 */
	public function test_update_line_item_with_parent_as_variation_id_does_not_restore_variation(): void {
		list( $parent, $variation ) = $this->create_variable_product_with_color_variation();
		list( $order, $item_id )    = $this->create_order_with_variation_line_item( $variation );

		$response = $this->dispatch_line_item_update(
			$order->get_id(),
			array(
				'id'           => $item_id,
				'product_id'   => $parent->get_id(),
				'variation_id' => $parent->get_id(),
			)
		);
		$this->assertSame( 200, $response->get_status(), 'The update should succeed.' );

		$reloaded = new WC_Order_Item_Product( $item_id );
		$this->assertSame( 0, $reloaded->get_variation_id(), 'A parent product ID should not be restored as a variation.' );
		$this->assertSame( $parent->get_id(), $reloaded->get_product_id(), 'The line item should retain the parent product ID.' );
		$this->assertSame( $parent->get_id(), $reloaded->get_product()->get_id(), 'The line item should resolve to the parent product.' );
	}

	/**
	 * @testdox Round-tripping a variation with its inherited parent SKU preserves the variation ID.
	 */
	public function test_round_trip_line_item_with_inherited_parent_sku_preserves_variation_id(): void {
		list( $parent, $variation ) = $this->create_variable_product_with_color_variation();
		$parent_sku                 = 'REST-V3-PARENT-' . wp_generate_uuid4();
		$parent->set_sku( $parent_sku );
		$parent->save();
		$variation->set_sku( '' );
		$variation->save();
		list( $order, $item_id ) = $this->create_order_with_variation_line_item( $variation );

		$get_request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() );
		$get_response = $this->server->dispatch( $get_request );
		$this->assertSame( 200, $get_response->get_status(), 'Fetching the order should succeed.' );

		$round_trip_item = $get_response->get_data()['line_items'][0];
		$this->assertSame( $parent_sku, $round_trip_item['sku'], 'The response should expose the SKU inherited from the parent.' );

		$put_response = $this->dispatch_line_item_update( $order->get_id(), $round_trip_item );
		$this->assertSame( 200, $put_response->get_status(), 'Round-tripping the line item should succeed.' );

		$reloaded = new WC_Order_Item_Product( $item_id );
		$this->assertSame( $variation->get_id(), $reloaded->get_variation_id(), 'The inherited parent SKU should not demote the variation.' );
		$this->assertSame( $variation->get_id(), $reloaded->get_product()->get_id(), 'The line item should continue to resolve to the variation.' );
	}

	/**
	 * @testdox PUT /orders does not preserve the variation when product_id conflicts with a SKU resolving to the current parent.
	 */
	public function test_update_line_item_with_different_product_id_and_current_parent_sku_does_not_preserve_variation(): void {
		list( $parent, $variation ) = $this->create_variable_product_with_color_variation();
		$parent_sku                 = 'REST-V3-PARENT-' . wp_generate_uuid4();
		$parent->set_sku( $parent_sku );
		$parent->save();
		list( $order, $item_id ) = $this->create_order_with_variation_line_item( $variation );
		$different_product       = WC_Helper_Product::create_simple_product();

		$response = $this->dispatch_line_item_update(
			$order->get_id(),
			array(
				'id'         => $item_id,
				'product_id' => $different_product->get_id(),
				'sku'        => $parent_sku,
			)
		);
		$this->assertSame( 200, $response->get_status(), 'The SKU-selected product update should succeed.' );

		$reloaded = new WC_Order_Item_Product( $item_id );
		$this->assertSame( 0, $reloaded->get_variation_id(), 'A conflicting product ID should prevent restoring the variation.' );
		$this->assertSame( $parent->get_id(), $reloaded->get_product_id(), 'The line item should retain the product selected by SKU.' );
		$this->assertSame( $parent->get_id(), $reloaded->get_product()->get_id(), 'The line item should resolve to the product selected by SKU.' );
	}

	/**
	 * @testdox PUT /orders still switches products when SKU conflicts with the unchanged parent product_id.
	 */
	public function test_update_line_item_with_different_product_sku_switches_products(): void {
		list( $parent, $variation ) = $this->create_variable_product_with_color_variation();
		list( $order, $item_id )    = $this->create_order_with_variation_line_item( $variation );
		$simple                     = WC_Helper_Product::create_simple_product();
		$simple_sku                 = 'REST-V3-SIMPLE-' . wp_generate_uuid4();
		$simple->set_sku( $simple_sku );
		$simple->save();

		$response = $this->dispatch_line_item_update(
			$order->get_id(),
			array(
				'id'         => $item_id,
				'product_id' => $parent->get_id(),
				'sku'        => $simple_sku,
			)
		);
		$this->assertSame( 200, $response->get_status(), 'Switching by SKU should succeed.' );

		$reloaded = new WC_Order_Item_Product( $item_id );
		$this->assertSame( 0, $reloaded->get_variation_id(), 'Switching to a simple product by SKU should clear variation_id.' );
		$this->assertSame( $simple->get_id(), $reloaded->get_product()->get_id(), 'The line item should resolve to the product selected by SKU.' );
	}

	/**
	 * Create a pending order with one $100 product, optionally with its line total manually edited.
	 *
	 * @param string $billing_email Billing email (the order stays a guest order).
	 * @param float  $edited_total  Manually edited line total, 0 to keep the original price.
	 * @return WC_Order
	 */
	private function create_guest_order_with_product( string $billing_email, float $edited_total = 0 ): WC_Order {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->save();

		$order = wc_create_order();
		$order->set_billing_email( $billing_email );
		$order->add_product( $product, 1 );
		$order->calculate_totals();

		if ( $edited_total > 0 ) {
			foreach ( $order->get_items() as $item ) {
				$item->set_total( $edited_total );
				$item->save();
			}
			$order->calculate_totals();
		}
		$order->save();

		return $order;
	}

	/**
	 * Dispatch a PUT request replacing the order's coupons with the given codes.
	 *
	 * @param int      $order_id Order ID.
	 * @param string[] $codes    Coupon codes for the request's coupon_lines.
	 * @return WP_REST_Response
	 */
	private function put_coupon_lines( int $order_id, array $codes ): WP_REST_Response {
		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id );
		$request->set_body_params(
			array(
				'coupon_lines' => array_map(
					function ( $code ) {
						return array( 'code' => $code );
					},
					$codes
				),
			)
		);

		return $this->server->dispatch( $request );
	}

	/**
	 * Get the coupon codes currently applied to an order, freshly loaded from the database.
	 *
	 * @param int $order_id Order ID.
	 * @return string[]
	 */
	private function get_reloaded_coupon_codes( int $order_id ): array {
		return array_values(
			array_map(
				function ( $coupon ) {
					return $coupon->get_code();
				},
				wc_get_order( $order_id )->get_items( 'coupon' )
			)
		);
	}

	/**
	 * @testdox A coupon applied via REST calculates the discount from the stored subtotal, not a manually edited total.
	 */
	public function test_valid_coupon_applies_to_manually_edited_order(): void {
		WC_Helper_Coupon::create_coupon(
			'edited-percent',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);

		$order = $this->create_guest_order_with_product( 'edited-ok-customer@example.com', 50 );

		$response = $this->put_coupon_lines( $order->get_id(), array( 'edited-percent' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'edited-percent' ), $this->get_reloaded_coupon_codes( $order->get_id() ) );
		$this->assertEquals( 90, wc_get_order( $order->get_id() )->get_total(), 'The discount should be taken off the stored subtotal, not the edited total' );
	}

	/**
	 * @testdox Creating an order with explicitly posted line totals and a coupon keeps the posted subtotal as the pre-discount price.
	 */
	public function test_create_with_posted_line_totals_and_coupon_does_not_double_discount(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->save();
		WC_Helper_Coupon::create_coupon(
			'created-percent',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);

		$request = new \WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params(
			array(
				'billing'      => array( 'email' => 'create-coupon-customer@example.com' ),
				'line_items'   => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
						'subtotal'   => '100',
						'total'      => '95',
					),
				),
				'coupon_lines' => array( array( 'code' => 'created-percent' ) ),
			)
		);
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertEquals( 100, $data['line_items'][0]['subtotal'], 'The posted subtotal should stay the pre-discount price' );
		$this->assertEquals( 90, $data['line_items'][0]['total'], 'The total should be recalculated from the posted subtotal, not from or on top of the posted total' );
		$this->assertEquals( 10, $data['discount_total'] );
	}

	/**
	 * @testdox Updating an order with explicitly posted line totals and a coupon keeps the posted subtotal as the pre-discount price.
	 */
	public function test_update_with_posted_line_totals_and_coupon_does_not_double_discount(): void {
		WC_Helper_Coupon::create_coupon(
			'updated-percent',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);

		$order   = $this->create_guest_order_with_product( 'update-coupon-customer@example.com' );
		$item_id = key( $order->get_items() );

		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'line_items'   => array(
					array(
						'id'       => $item_id,
						'subtotal' => '100',
						'total'    => '95',
					),
				),
				'coupon_lines' => array( array( 'code' => 'updated-percent' ) ),
			)
		);
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertEquals( 100, $data['line_items'][0]['subtotal'], 'The posted subtotal should stay the pre-discount price' );
		$this->assertEquals( 90, $data['line_items'][0]['total'], 'The total should be recalculated from the posted subtotal, not from or on top of the posted total' );
		$this->assertEquals( 10, $data['discount_total'] );
	}

	/**
	 * Create an order with a single shipping line that carries known taxes.
	 *
	 * @return array{0: WC_Order, 1: int} The order and the shipping item ID.
	 */
	private function create_order_with_shipping_line(): array {
		$order = wc_create_order();
		$item  = new WC_Order_Item_Shipping();
		$item->set_method_id( 'flat_rate' );
		$item->set_method_title( 'Flat rate' );
		$item->set_total( '10.00' );
		$item->set_taxes( array( 'total' => array( 1 => '2.00' ) ) );
		$order->add_item( $item );
		$order->save();

		return array( $order, $item->get_id() );
	}

	/**
	 * Every request key whose order item carries a `taxes` data prop, against each meta key that
	 * update_meta_data() diverts to that item's set_taxes().
	 *
	 * Reading an item adds `_taxes` to its internal meta keys, so the setter resolves from the
	 * underscore-prefixed key as well as the bare one.
	 *
	 * @return array
	 */
	public function provide_reserved_meta_key_line_types(): array {
		$line_types = array(
			'line items'     => array(
				'line_items',
				'create_order_with_line_item',
				array(
					'total'    => array( 1 => '2.00' ),
					'subtotal' => array( 1 => '2.00' ),
				),
			),
			'fee lines'      => array( 'fee_lines', 'create_order_with_fee_line', array( 'total' => array( 1 => '1.00' ) ) ),
			'shipping lines' => array( 'shipping_lines', 'create_order_with_shipping_line', array( 'total' => array( 1 => '2.00' ) ) ),
		);

		$cases = array();
		foreach ( $line_types as $label => $line_type ) {
			foreach ( array( 'taxes', '_taxes' ) as $meta_key ) {
				$cases[ "$label, $meta_key" ] = array_merge( $line_type, array( $meta_key ) );
			}
		}

		return $cases;
	}

	/**
	 * @testdox PUT /orders/<id> rejects a serialized value under a reserved line meta key and leaves the taxes untouched.
	 *
	 * @dataProvider provide_reserved_meta_key_line_types
	 *
	 * @param string $line_type      Request key: `line_items`, `fee_lines` or `shipping_lines`.
	 * @param string $create_order   Factory method building an order with one line of that type.
	 * @param array  $expected_taxes Taxes the item should still carry after the update is rejected.
	 * @param string $meta_key       Reserved meta key to post the serialized value under.
	 */
	public function test_update_order_rejects_serialized_taxes_line_meta_key( string $line_type, string $create_order, array $expected_taxes, string $meta_key ): void {
		list( $order, $item_id ) = $this->$create_order();

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( $line_type => array( $this->get_order_line_with_serialized_taxes( $item_id, $meta_key ) ) ) ) );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		// Request argument validation wraps the failure in `rest_invalid_param`, under `details`.
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $data['code'] );
		$this->assertSame( 'woocommerce_rest_invalid_order_item_meta_key', $data['data']['details'][ $line_type ]['code'] );

		$item = WC_Order_Factory::get_order_item( $item_id );
		$this->assertSame( $expected_taxes, $item->get_taxes(), 'The line taxes should be unchanged.' );
	}

	/**
	 * The batch endpoint skips request argument validation, so the prepare-time check has to catch this.
	 *
	 * @testdox POST /orders/batch rejects a serialized value under a reserved line meta key and leaves the taxes untouched.
	 *
	 * @dataProvider provide_reserved_meta_key_line_types
	 *
	 * @param string $line_type      Request key: `line_items`, `fee_lines` or `shipping_lines`.
	 * @param string $create_order   Factory method building an order with one line of that type.
	 * @param array  $expected_taxes Taxes the item should still carry after the update is rejected.
	 * @param string $meta_key       Reserved meta key to post the serialized value under.
	 */
	public function test_batch_update_rejects_serialized_taxes_line_meta_key( string $line_type, string $create_order, array $expected_taxes, string $meta_key ): void {
		list( $order, $item_id ) = $this->$create_order();

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/batch' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'update' => array(
						array(
							'id'       => $order->get_id(),
							$line_type => array( $this->get_order_line_with_serialized_taxes( $item_id, $meta_key ) ),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_order_item_meta_key', $data['update'][0]['error']['code'] );

		$item = WC_Order_Factory::get_order_item( $item_id );
		$this->assertSame( $expected_taxes, $item->get_taxes(), 'The line taxes should be unchanged.' );
	}

	/**
	 * The reserved key still diverts to set_taxes(), hence the expected _doing_it_wrong notice.
	 *
	 * @testdox POST /orders only rejects serialized values, and only under the reserved meta key.
	 */
	public function test_create_order_accepts_unguarded_shipping_line_meta(): void {
		$this->setExpectedIncorrectUsage( 'is_internal_meta_key' );

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'shipping_lines' => array(
						array(
							'method_id' => 'flat_rate',
							'total'     => '10.00',
							'meta_data' => array(
								array(
									'key'   => 'taxes',
									'value' => 'not-serialized',
								),
								array(
									'key'   => 'delivery_window',
									'value' => 'morning',
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertSame( 201, $response->get_status(), 'Only serialized values should be rejected.' );

		$shipping_lines = wc_get_order( $response->get_data()['id'] )->get_items( 'shipping' );
		$shipping_line  = reset( $shipping_lines );
		$this->assertSame( 'morning', $shipping_line->get_meta( 'delivery_window' ), 'A meta key that is not reserved should be stored.' );
	}

	/**
	 * Create an order with a single line item that carries known taxes.
	 *
	 * @return array{0: WC_Order, 1: int} The order and the line item ID.
	 */
	private function create_order_with_line_item(): array {
		$order = wc_create_order();
		$item  = new WC_Order_Item_Product();
		$item->set_product( ProductHelper::create_simple_product() );
		$item->set_quantity( 1 );
		$item->set_total( '10.00' );
		$item->set_taxes(
			array(
				'total'    => array( 1 => '2.00' ),
				'subtotal' => array( 1 => '2.00' ),
			)
		);
		$order->add_item( $item );
		$order->save();

		return array( $order, $item->get_id() );
	}

	/**
	 * Create an order with a single fee line that carries known taxes.
	 *
	 * @return array{0: WC_Order, 1: int} The order and the fee item ID.
	 */
	private function create_order_with_fee_line(): array {
		$order = wc_create_order();
		$item  = new WC_Order_Item_Fee();
		$item->set_name( 'Test fee' );
		$item->set_total( '5.00' );
		$item->set_taxes( array( 'total' => array( 1 => '1.00' ) ) );
		$order->add_item( $item );
		$order->save();

		return array( $order, $item->get_id() );
	}

	/**
	 * Get an order line payload carrying a serialized object under a reserved meta key.
	 *
	 * The non-serialized decoy shares the key: `meta_data` is a list, so a key can repeat and every
	 * entry reaches the setter.
	 *
	 * @param int    $item_id  Order item ID to target.
	 * @param string $meta_key Meta key to post the serialized value under.
	 * @return array
	 */
	private function get_order_line_with_serialized_taxes( int $item_id, string $meta_key = '_taxes' ): array {
		return array(
			'id'        => $item_id,
			'meta_data' => array(
				array(
					'key'   => $meta_key,
					'value' => 'not-serialized',
				),
				array(
					'key'   => $meta_key,
					'value' => 'O:8:"stdClass":0:{}',
				),
			),
		);
	}

	/**
	 * Sending the coupons an order already counts must not change their usage counts.
	 */
	public function test_update_order_with_same_coupons_keeps_usage_counts() {
		wp_set_current_user( $this->user );

		$order = OrderHelper::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		CouponHelper::create_coupon( 'usage-coupon-a' );
		CouponHelper::create_coupon( 'usage-coupon-b' );
		$order->apply_coupon( 'usage-coupon-a' );
		$order->apply_coupon( 'usage-coupon-b' );
		$this->assertEquals( 1, ( new WC_Coupon( 'usage-coupon-a' ) )->get_usage_count() );
		$this->assertEquals( 1, ( new WC_Coupon( 'usage-coupon-b' ) )->get_usage_count() );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'coupon_lines' => array(
					array( 'code' => 'usage-coupon-a' ),
					array( 'code' => 'usage-coupon-b' ),
				),
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertCount( 2, $order->get_items( 'coupon' ) );
		$this->assertTrue( $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 1, ( new WC_Coupon( 'usage-coupon-a' ) )->get_usage_count() );
		$this->assertEquals( 1, ( new WC_Coupon( 'usage-coupon-b' ) )->get_usage_count() );
	}

	/**
	 * Register one additional checkout field of each kind used by the tests.
	 */
	private function register_additional_checkout_fields(): void {
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'test/rest-floor',
				'label'    => 'Floor',
				'location' => 'address',
				'type'     => 'select',
				'options'  => array(
					array(
						'label' => 'Ground',
						'value' => 'g',
					),
					array(
						'label' => 'First',
						'value' => '1',
					),
				),
			)
		);
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'test/rest-gift-wrap',
				'label'    => 'Gift wrap',
				'location' => 'contact',
				'type'     => 'checkbox',
			)
		);
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => 'test/rest-notes',
				'label'    => 'Delivery notes',
				'location' => 'order',
				'type'     => 'text',
			)
		);
	}

	/**
	 * Create an order with values saved for the test additional checkout fields.
	 *
	 * @param bool $gift_wrap The value saved for the checkbox field.
	 * @return WC_Order
	 */
	private function create_order_with_additional_checkout_fields( bool $gift_wrap ): WC_Order {
		$checkout_fields = Package::container()->get( CheckoutFields::class );
		$order           = OrderHelper::create_order( $this->user );
		$checkout_fields->persist_field_for_order( 'test/rest-floor', '1', $order, 'billing', false );
		$checkout_fields->persist_field_for_order( 'test/rest-floor', 'g', $order, 'shipping', false );
		$checkout_fields->persist_field_for_order( 'test/rest-gift-wrap', $gift_wrap, $order, 'other', false );
		$checkout_fields->persist_field_for_order( 'test/rest-notes', 'Leave at door', $order, 'other', false );
		$order->save();

		return $order;
	}

	/**
	 * @testdox Additional checkout fields are returned with labels, display values and stored values.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled Whether HPOS is enabled.
	 */
	public function test_order_includes_additional_checkout_fields( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$this->register_additional_checkout_fields();
		$order = $this->create_order_with_additional_checkout_fields( true );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'billing'  => array(
					array(
						'id'        => 'test/rest-floor',
						'label'     => 'Floor',
						'type'      => 'select',
						'value'     => 'First',
						'raw_value' => '1',
					),
				),
				'shipping' => array(
					array(
						'id'        => 'test/rest-floor',
						'label'     => 'Floor',
						'type'      => 'select',
						'value'     => 'Ground',
						'raw_value' => 'g',
					),
				),
				'contact'  => array(
					array(
						'id'        => 'test/rest-gift-wrap',
						'label'     => 'Gift wrap',
						'type'      => 'checkbox',
						'value'     => 'Yes',
						'raw_value' => true,
					),
				),
				'order'    => array(
					array(
						'id'        => 'test/rest-notes',
						'label'     => 'Delivery notes',
						'type'      => 'text',
						'value'     => 'Leave at door',
						'raw_value' => 'Leave at door',
					),
				),
			),
			$response->get_data()['additional_checkout_fields'],
			'Each field should have exactly the id, label, type, value and raw_value keys.'
		);
	}

	/**
	 * @testdox An unchecked checkbox field is returned as "No" with a false stored value.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled Whether HPOS is enabled.
	 */
	public function test_order_additional_checkout_fields_unchecked_checkbox( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$this->register_additional_checkout_fields();
		$order = $this->create_order_with_additional_checkout_fields( false );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) );

		$contact = $response->get_data()['additional_checkout_fields']['contact'];
		$this->assertSame( 'No', $contact[0]['value'], 'An unchecked checkbox should display as No.' );
		$this->assertFalse( $contact[0]['raw_value'], 'An unchecked checkbox should have a false stored value.' );
	}

	/**
	 * @testdox Additional checkout fields are present with empty groups when the order has no saved values.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled Whether HPOS is enabled.
	 */
	public function test_order_without_additional_checkout_field_values_has_empty_groups( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$this->register_additional_checkout_fields();
		$order = OrderHelper::create_order( $this->user );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) );

		$this->assertSame(
			array(
				'billing'  => array(),
				'shipping' => array(),
				'contact'  => array(),
				'order'    => array(),
			),
			$response->get_data()['additional_checkout_fields']
		);
	}

	/**
	 * @testdox Each order in the orders list includes its additional checkout fields.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled Whether HPOS is enabled.
	 */
	public function test_orders_list_includes_additional_checkout_fields( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$this->register_additional_checkout_fields();
		$order_with_fields    = $this->create_order_with_additional_checkout_fields( true );
		$order_without_fields = OrderHelper::create_order( $this->user );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/orders' ) );

		$this->assertSame( 200, $response->get_status() );
		$fields_by_order_id = array_column( $response->get_data(), 'additional_checkout_fields', 'id' );
		$this->assertSame( 'Leave at door', $fields_by_order_id[ $order_with_fields->get_id() ]['order'][0]['value'] );
		$this->assertSame( array(), $fields_by_order_id[ $order_without_fields->get_id() ]['order'] );
	}

	/**
	 * Data provider for the _fields parameter test, run with HPOS on and off.
	 *
	 * @return array[] Cases of HPOS enabled, `_fields` value and expected top-level keys.
	 */
	public function provide_additional_checkout_fields_param_cases(): array {
		$fields_params = array(
			'fields requested'     => array( 'id,additional_checkout_fields', array( 'id', 'additional_checkout_fields' ) ),
			'fields not requested' => array( 'id', array( 'id' ) ),
		);

		$hpos_modes = array(
			'HPOS on'  => true,
			'HPOS off' => false,
		);

		$cases = array();
		foreach ( $hpos_modes as $hpos_label => $hpos_enabled ) {
			foreach ( $fields_params as $fields_label => $fields_param ) {
				$cases[ "$hpos_label, $fields_label" ] = array_merge( array( $hpos_enabled ), $fields_param );
			}
		}

		return $cases;
	}

	/**
	 * @testdox Additional checkout fields are returned only when the _fields parameter requests them.
	 *
	 * @dataProvider provide_additional_checkout_fields_param_cases
	 *
	 * @param bool     $hpos_enabled  Whether HPOS is enabled.
	 * @param string   $fields_param  Value of the `_fields` parameter.
	 * @param string[] $expected_keys Top-level keys the response should have.
	 */
	public function test_additional_checkout_fields_follow_fields_param( bool $hpos_enabled, string $fields_param, array $expected_keys ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$this->register_additional_checkout_fields();
		$order = $this->create_order_with_additional_checkout_fields( true );

		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() );
		$request->set_param( '_fields', $fields_param );
		$response = $this->server->dispatch( $request );

		$data = $response->get_data();
		$this->assertSame( $expected_keys, array_keys( $data ) );
		if ( in_array( 'additional_checkout_fields', $expected_keys, true ) ) {
			$this->assertSame( 'First', $data['additional_checkout_fields']['billing'][0]['value'] );
		}
	}

	/**
	 * @testdox A saved value is left out once its field is no longer registered.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled Whether HPOS is enabled.
	 */
	public function test_additional_checkout_fields_leave_out_deregistered_fields( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$this->register_additional_checkout_fields();
		$order = $this->create_order_with_additional_checkout_fields( true );
		__internal_woocommerce_blocks_deregister_checkout_field( 'test/rest-notes' );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) );

		$fields = $response->get_data()['additional_checkout_fields'];
		$this->assertSame( array(), $fields['order'], 'A deregistered field should not be listed.' );
		$this->assertSame( 'test/rest-gift-wrap', $fields['contact'][0]['id'], 'Fields that are still registered should be listed.' );
	}

	/**
	 * @testdox A registered field is left out of a group where the order has no value for it.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled Whether HPOS is enabled.
	 */
	public function test_additional_checkout_fields_leave_out_fields_without_value( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$this->register_additional_checkout_fields();
		$checkout_fields = Package::container()->get( CheckoutFields::class );
		$order           = OrderHelper::create_order( $this->user );
		$checkout_fields->persist_field_for_order( 'test/rest-floor', '1', $order, 'billing', false );
		$order->save();

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) );

		$fields = $response->get_data()['additional_checkout_fields'];
		$this->assertSame( 'test/rest-floor', $fields['billing'][0]['id'], 'The field with a saved billing value should be listed.' );
		$this->assertSame( array(), $fields['shipping'], 'The same field without a shipping value should not be listed.' );
	}

	/**
	 * @testdox A field with a stored value that is not scalar is left out instead of failing the response.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled Whether HPOS is enabled.
	 */
	public function test_additional_checkout_fields_leave_out_non_scalar_values( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$this->register_additional_checkout_fields();
		$order = $this->create_order_with_additional_checkout_fields( true );
		$order->update_meta_data( CheckoutFields::get_group_key( 'billing' ) . 'test/rest-floor', array( '1' ) );
		$order->save();

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) );

		$this->assertSame( 200, $response->get_status() );
		$fields = $response->get_data()['additional_checkout_fields'];
		$this->assertSame( array(), $fields['billing'], 'A field with an array value should not be listed.' );
		$this->assertSame( 'Ground', $fields['shipping'][0]['value'], 'Fields with valid values should still be listed.' );
	}

	/**
	 * Data provider for the filtered field value test, run with HPOS on and off.
	 *
	 * @return array[] Cases of HPOS enabled, value saved on the order and expected raw_value.
	 */
	public function provide_filtered_additional_field_cases(): array {
		$saved_values = array(
			'value saved'       => array( 'Leave at door', 'Leave at door' ),
			'no value saved'    => array( null, '' ),
			'array value saved' => array( array( 'x' ), '' ),
		);

		$hpos_modes = array(
			'HPOS on'  => true,
			'HPOS off' => false,
		);

		$cases = array();
		foreach ( $hpos_modes as $hpos_label => $hpos_enabled ) {
			foreach ( $saved_values as $saved_label => $saved_value ) {
				$cases[ "$hpos_label, $saved_label" ] = array_merge( array( $hpos_enabled ), $saved_value );
			}
		}

		return $cases;
	}

	/**
	 * @testdox The value shows the filtered order meta, while raw_value keeps the value saved on the order.
	 *
	 * @dataProvider provide_filtered_additional_field_cases
	 *
	 * @param bool              $hpos_enabled       Whether HPOS is enabled.
	 * @param string|array|null $saved_value        Value saved for the text field, or null to save nothing.
	 * @param string            $expected_raw_value Expected raw_value in the response.
	 */
	public function test_additional_checkout_fields_raw_value_ignores_meta_filter( bool $hpos_enabled, $saved_value, string $expected_raw_value ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$this->register_additional_checkout_fields();
		$order = OrderHelper::create_order( $this->user );
		if ( is_array( $saved_value ) ) {
			$order->update_meta_data( CheckoutFields::get_group_key( 'other' ) . 'test/rest-notes', $saved_value );
			$order->save();
		} elseif ( null !== $saved_value ) {
			Package::container()->get( CheckoutFields::class )->persist_field_for_order( 'test/rest-notes', $saved_value, $order, 'other', false );
			$order->save();
		}

		add_filter( 'woocommerce_order_get_' . CheckoutFields::get_group_key( 'other' ) . 'test/rest-notes', fn() => 'Filtered note' );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) );

		$fields = $response->get_data()['additional_checkout_fields'];
		$this->assertSame( 'Filtered note', $fields['order'][0]['value'], 'The value should show the filtered text.' );
		$this->assertSame( $expected_raw_value, $fields['order'][0]['raw_value'], 'The raw_value should be the value saved on the order.' );
	}

	/**
	 * @testdox The value decodes HTML entities saved by checkout, while raw_value keeps them.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled Whether HPOS is enabled.
	 */
	public function test_additional_checkout_fields_value_decodes_html_entities( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$this->register_additional_checkout_fields();
		$order = OrderHelper::create_order( $this->user );
		Package::container()->get( CheckoutFields::class )->persist_field_for_order( 'test/rest-notes', 'Tom &amp; Jerry&#039;s', $order, 'other', false );
		$order->save();

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) );

		$fields = $response->get_data()['additional_checkout_fields'];
		$this->assertSame( "Tom & Jerry's", $fields['order'][0]['value'], 'The value should have HTML entities decoded.' );
		$this->assertSame( 'Tom &amp; Jerry&#039;s', $fields['order'][0]['raw_value'], 'The raw_value should keep the value as saved.' );
	}

	/**
	 * @testdox Updating an order ignores additional checkout fields sent in the request.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos_enabled Whether HPOS is enabled.
	 */
	public function test_order_update_ignores_additional_checkout_fields( bool $hpos_enabled ): void {
		$this->toggle_cot_feature_and_usage( $hpos_enabled );
		$this->register_additional_checkout_fields();
		$order        = $this->create_order_with_additional_checkout_fields( true );
		$shipping_key = CheckoutFields::get_group_key( 'shipping' ) . 'test/rest-floor';
		$order->delete_meta_data( $shipping_key );
		$order->save();
		$meta_keys     = array(
			CheckoutFields::get_group_key( 'billing' ) . 'test/rest-floor',
			$shipping_key,
			CheckoutFields::get_group_key( 'other' ) . 'test/rest-gift-wrap',
			CheckoutFields::get_group_key( 'other' ) . 'test/rest-notes',
		);
		$stored_before = array_map( fn( $key ) => $order->get_meta( $key ), $meta_keys );
		$fields_before = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) )->get_data()['additional_checkout_fields'];

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'customer_note'              => 'Updated note',
				'additional_checkout_fields' => array(
					'billing'  => array(
						array(
							'id'    => 'test/rest-floor',
							'value' => 'g',
						),
					),
					'shipping' => array(
						array(
							'id'    => 'test/rest-floor',
							'value' => '1',
						),
					),
					'contact'  => array(
						array(
							'id'    => 'test/rest-gift-wrap',
							'value' => false,
						),
					),
					'order'    => array(
						array(
							'id'    => 'test/rest-notes',
							'value' => 'Changed note',
						),
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Updated note', $response->get_data()['customer_note'], 'Writable fields should still be updated.' );
		$this->assertSame( $fields_before, $response->get_data()['additional_checkout_fields'], 'The response should show the fields as they were before the update.' );
		$reloaded_order = wc_get_order( $order->get_id() );
		$this->assertSame( $stored_before, array_map( fn( $key ) => $reloaded_order->get_meta( $key ), $meta_keys ), 'The stored field values should not change.' );
		$this->assertSame( '', $reloaded_order->get_meta( $shipping_key ), 'A field without a value should not get one.' );
	}
}
