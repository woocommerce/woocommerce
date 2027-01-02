<?php

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Proxies\LegacyProxy;

/**
 * class WC_REST_Order_V2_Controller_Test.
 * Orders controller test.
 */
class WC_REST_Order_V2_Controller_Test extends WC_REST_Unit_Test_case {

	/**
	 * Setup our test server, endpoints, and user info.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->endpoint = new WC_REST_Orders_V2_Controller();
		$this->user     = $this->factory->user->create(
			array(
				'role' => 'administrator',
			)
		);
		wp_set_current_user( $this->user );
	}

	/**
	 * Get all expected fields.
	 */
	public function get_expected_response_fields() {
		return array(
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
		);
	}

	/**
	 * Test that all expected response fields are present.
	 * Note: This has fields hardcoded intentionally instead of fetching from schema to test for any bugs in schema result. Add new fields manually when added to schema.
	 */
	public function test_orders_api_get_all_fields_v2() {
		$expected_response_fields = $this->get_expected_response_fields();

		$order    = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order( $this->user );
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v2/orders/' . $order->get_id() ) );

		$this->assertEquals( 200, $response->get_status() );

		$response_fields = array_keys( $response->get_data() );

		$this->assertEmpty( array_diff( $expected_response_fields, $response_fields ), 'These fields were expected but not present in API response: ' . print_r( array_diff( $expected_response_fields, $response_fields ), true ) );

		$this->assertEmpty( array_diff( $response_fields, $expected_response_fields ), 'These fields were not expected in the API V2 response: ' . print_r( array_diff( $response_fields, $expected_response_fields ), true ) );
	}

	/**
	 * Test that all fields are returned when requested one by one.
	 */
	public function test_orders_get_each_field_one_by_one_v2() {
		$expected_response_fields = $this->get_expected_response_fields();
		$order                    = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order( $this->user );

		foreach ( $expected_response_fields as $field ) {
			$request = new WP_REST_Request( 'GET', '/wc/v2/orders/' . $order->get_id() );
			$request->set_param( '_fields', $field );
			$response = $this->server->dispatch( $request );
			$this->assertEquals( 200, $response->get_status() );
			$response_fields = array_keys( $response->get_data() );

			$this->assertContains( $field, $response_fields, "Field $field was expected but not present in order API V2 response." );
		}
	}

	/**
	 * Test that `prepare_object_for_response` method works.
	 */
	public function test_prepare_object_for_response() {
		$order = WC_Helper_Order::create_order();
		$order->save();
		$response = ( new WC_REST_Orders_V2_Controller() )->prepare_object_for_response( $order, new WP_REST_Request() );
		$this->assertArrayHasKey( 'id', $response->data );
		$this->assertEquals( $order->get_id(), $response->data['id'] );
	}

	/**
	 * @testdox Coupon discounts in the V2 order response are rounded to the requested decimal precision.
	 *
	 * @testWith [0, "1", "0"]
	 *           [3, "1.235", "0.235"]
	 *           [5, "1.23460", "0.23460"]
	 *
	 * @param int    $dp                    Requested decimal precision.
	 * @param string $expected_discount     Expected formatted discount.
	 * @param string $expected_discount_tax Expected formatted discount tax.
	 */
	public function test_coupon_lines_respect_decimal_precision( int $dp, string $expected_discount, string $expected_discount_tax ) {
		$order  = new WC_Order();
		$coupon = new WC_Order_Item_Coupon();
		$coupon->set_code( 'precision-coupon' );
		$coupon->set_discount( '1.2346' );
		$coupon->set_discount_tax( '0.2346' );
		$order->add_item( $coupon );
		$order->save();

		$request = new WP_REST_Request( 'GET', '/wc/v2/orders/' . $order->get_id() );
		$request->set_param( 'dp', $dp );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected_discount, $data['coupon_lines'][0]['discount'] );
		$this->assertSame( $expected_discount_tax, $data['coupon_lines'][0]['discount_tax'] );
	}

	/**
	 * Test that `order_item_display_meta` keeps a variation attribute whose value only appears in the
	 * parent product name.
	 */
	public function test_order_item_display_meta_keeps_attribute_matching_the_parent_name() {
		// Three attributes keep the attribute list out of the variation title, so it is just "Vienna Black"
		// and the "black" colour must not be treated as already shown.
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Vienna Black',
			array(
				'pa_size'   => 'huge',
				'pa_number' => '1',
				'pa_colour' => 'black',
			),
			array(
				'size'   => array( 'small', 'huge' ),
				'number' => array( '0', '1' ),
				'colour' => array( 'black', 'white' ),
			)
		);

		try {
			$order = new WC_Order();
			$order->add_product( $variation, 1 );
			$order->save();

			$request = new WP_REST_Request( 'GET', '/wc/v2/orders/' . $order->get_id() );
			$request->set_param( 'order_item_display_meta', 'true' );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status() );

			$response_data = $response->get_data();
			$line_item     = current( $response_data['line_items'] );

			$this->assertSame( 'Vienna Black', $line_item['name'] );
			$this->assertSame(
				array( 'pa_size', 'pa_number', 'pa_colour' ),
				wp_list_pluck( $line_item['meta_data'], 'key' ),
				'Every selected attribute is returned when the item name shows none of them.'
			);
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * Test that `order_item_display_meta` keeps other item meta, such as an add-on field, whose value also
	 * appears in the variation name.
	 */
	public function test_order_item_display_meta_keeps_non_attribute_meta_matching_the_variation_name() {
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Gift Tee',
			array( 'pa_colour' => 'black' ),
			array( 'colour' => array( 'black', 'white' ) )
		);

		try {
			$order   = new WC_Order();
			$item_id = $order->add_product( $variation, 1 );
			$order->save();

			$item = $order->get_item( $item_id );
			$item->add_meta_data( 'Gift wrap', 'Black' );
			$item->save();

			$request = new WP_REST_Request( 'GET', '/wc/v2/orders/' . $order->get_id() );
			$request->set_param( 'order_item_display_meta', 'true' );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status() );

			$response_data = $response->get_data();
			$line_item     = current( $response_data['line_items'] );

			$this->assertSame( 'Gift Tee - black', $line_item['name'] );
			$this->assertSame(
				array( 'Gift wrap' ),
				array_values( wp_list_pluck( $line_item['meta_data'], 'key' ) ),
				'The colour is already in the item name, but the gift wrap field is not an attribute and must be kept.'
			);
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * Attribute names that contain "attribute_".
	 *
	 * @return array[]
	 */
	public function data_provider_attribute_names_containing_attribute() {
		return array(
			'"attribute_" inside the name'           => array( 'my_attribute_colour' ),
			'"attribute_" formed once it is removed' => array( 'attrattribute_ibute_colour' ),
		);
	}

	/**
	 * Test that `order_item_display_meta` still leaves out a variation attribute whose name contains
	 * "attribute_" when its value is in the item name.
	 *
	 * @dataProvider data_provider_attribute_names_containing_attribute
	 *
	 * @param string $attribute_name The attribute name.
	 */
	public function test_order_item_display_meta_leaves_out_attribute_whose_name_contains_attribute( $attribute_name ) {
		list( $product, $variation ) = $this->create_variation_with_local_attribute( 'Attr Tee', $attribute_name );

		try {
			$order = new WC_Order();
			$order->add_product( $variation, 1 );
			$order->save();

			$request = new WP_REST_Request( 'GET', '/wc/v2/orders/' . $order->get_id() );
			$request->set_param( 'order_item_display_meta', 'true' );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status() );

			$response_data = $response->get_data();
			$line_item     = current( $response_data['line_items'] );

			$this->assertSame( 'Attr Tee - Black', $line_item['name'] );
			$this->assertSame( array(), $line_item['meta_data'], 'The colour is already in the item name.' );
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * Test that `order_item_display_meta` only removes a leading "attribute_" when matching keys: an attribute
	 * saved with that prefix is left out, but a separate field whose key contains "attribute_" is kept.
	 */
	public function test_order_item_display_meta_matches_only_a_leading_attribute_prefix() {
		list( $product, $variation ) = $this->create_variation_with_local_attribute( 'Prefix Tee', 'my_colour' );

		try {
			$order   = new WC_Order();
			$item_id = $order->add_product( $variation, 1 );
			$order->save();

			$item = $order->get_item( $item_id );
			$item->add_meta_data( 'attribute_my_colour', 'Black' );
			$item->add_meta_data( 'my_attribute_colour', 'Black' );
			$item->save();

			$request = new WP_REST_Request( 'GET', '/wc/v2/orders/' . $order->get_id() );
			$request->set_param( 'order_item_display_meta', 'true' );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status() );

			$response_data = $response->get_data();
			$line_item     = current( $response_data['line_items'] );

			$this->assertSame( 'Prefix Tee - Black', $line_item['name'] );
			$this->assertSame(
				array( 'my_attribute_colour' ),
				array_values( wp_list_pluck( $line_item['meta_data'], 'key' ) ),
				'Only the separate field is kept. The colour is in the item name, with or without the "attribute_" prefix.'
			);
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * Creates a variable product with one custom (local) attribute, and its "Black" variation.
	 *
	 * @param string $product_name   The product name.
	 * @param string $attribute_name The attribute name.
	 * @return array The product and the variation.
	 */
	private function create_variation_with_local_attribute( $product_name, $attribute_name ) {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( $attribute_name );
		$attribute->set_options( array( 'Black', 'White' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( $product_name );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( sanitize_title( $attribute_name ) => 'Black' ) );
		$variation->set_regular_price( '10' );
		$variation->save();

		return array( $product, wc_get_product( $variation->get_id() ) );
	}

	/**
	 * Test that the `include_meta` param filters the `meta_data` prop correctly.
	 */
	public function test_collection_param_include_meta() {
		// Create 3 orders.
		for ( $i = 1; $i <= 3; $i ++ ) {
			$order = new \WC_Order();
			$order->add_meta_data( 'test1', 'test1', true );
			$order->add_meta_data( 'test2', 'test2', true );
			$order->save();
		}

		$request = new WP_REST_Request( 'GET', '/wc/v2/orders' );
		$request->set_param( 'include_meta', 'test1' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertCount( 3, $response_data );

		foreach ( $response_data as $order ) {
			$this->assertArrayHasKey( 'meta_data', $order );
			$this->assertEquals( 1, count( $order['meta_data'] ) );
			$meta_keys = array_map(
				function( $meta_item ) {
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
		for ( $i = 1; $i <= 3; $i ++ ) {
			$order = new \WC_Order();
			$order->add_meta_data( 'test1', 'test1', true );
			$order->add_meta_data( 'test2', 'test2', true );
			$order->save();
		}

		$request = new WP_REST_Request( 'GET', '/wc/v2/orders' );
		$request->set_param( 'include_meta', '' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertCount( 3, $response_data );

		foreach ( $response_data as $order ) {
			$this->assertArrayHasKey( 'meta_data', $order );
			$meta_keys = array_map(
				function( $meta_item ) {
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
		for ( $i = 1; $i <= 3; $i ++ ) {
			$order = new \WC_Order();
			$order->add_meta_data( 'test1', 'test1', true );
			$order->add_meta_data( 'test2', 'test2', true );
			$order->save();
		}

		$request = new WP_REST_Request( 'GET', '/wc/v2/orders' );
		$request->set_param( 'exclude_meta', 'test1' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertCount( 3, $response_data );

		foreach ( $response_data as $order ) {
			$this->assertArrayHasKey( 'meta_data', $order );
			$meta_keys = array_map(
				function( $meta_item ) {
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
		for ( $i = 1; $i <= 3; $i ++ ) {
			$order = new \WC_Order();
			$order->add_meta_data( 'test1', 'test1', true );
			$order->add_meta_data( 'test2', 'test2', true );
			$order->save();
		}

		$request = new WP_REST_Request( 'GET', '/wc/v2/orders' );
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
				function( $meta_item ) {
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
		$decoded_data_object = json_decode( $encoded_data_string, false ); // Ensure object instead of associative array.

		$this->assertIsArray( $decoded_data_object[0]->meta_data );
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

		$request = new WP_REST_Request( 'POST', '/wc/v2/orders' );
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

		$request = new WP_REST_Request( 'POST', '/wc/v2/orders' );
		$request->set_body_params( array( 'customer_id' => $customer_b->get_id() ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 400, $response->get_status(), 'The order was not created, as the specified customer does not belong to the blog.' );
		$this->assertEquals( 'woocommerce_rest_invalid_customer_id', $response->get_data()['code'], 'The returned error indicates the customer ID was invalid.' );

		// Repeat the last test, except by performing an order update (instead of order creation).
		$request = new WP_REST_Request( 'PUT', '/wc/v2/orders/' . $order_id );
		$request->set_body_params( array( 'customer_id' => $customer_b->get_id() ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 400, $response->get_status(), 'The order was not updated, as the specified customer does not belong to the blog.' );
		$this->assertEquals( 'woocommerce_rest_invalid_customer_id', $response->get_data()['code'], 'The returned error indicates the customer ID was invalid.' );
	}

	/**
	 * The /wc/v2/orders route registers its own schema args, so this confirms the reserved-meta-key
	 * guard is wired onto the live v2 endpoint, not just the shared prepare methods.
	 *
	 * @testdox PUT /wc/v2/orders/<id> rejects a serialized value under the reserved meta key of every line type.
	 * @dataProvider provide_reserved_meta_key_line_types
	 *
	 * @param string   $line_type    Request key: `line_items`, `fee_lines` or `shipping_lines`.
	 * @param callable $create_item  Builds the order item that $line_type maps to.
	 */
	public function test_v2_update_rejects_serialized_taxes_line_meta_key( string $line_type, callable $create_item ): void {
		$order = new WC_Order();
		$item  = $create_item();
		$order->add_item( $item );
		$order->save();

		$response = $this->dispatch_serialized_taxes_update( $order->get_id(), $line_type, $item->get_id() );
		$data     = $response->get_data();

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'woocommerce_rest_invalid_order_item_meta_key', $data['data']['details'][ $line_type ]['code'] );
	}

	/**
	 * Every request key that maps to an order item type accepting meta data.
	 *
	 * @return array
	 */
	public function provide_reserved_meta_key_line_types(): array {
		return array(
			'line items'     => array(
				'line_items',
				function () {
					$item = new WC_Order_Item_Product();
					$item->set_product( WC_Helper_Product::create_simple_product() );
					$item->set_quantity( 1 );
					$item->set_total( '10.00' );
					return $item;
				},
			),
			'fee lines'      => array(
				'fee_lines',
				function () {
					$item = new WC_Order_Item_Fee();
					$item->set_name( 'Test fee' );
					$item->set_total( '5.00' );
					return $item;
				},
			),
			'shipping lines' => array(
				'shipping_lines',
				function () {
					$item = new WC_Order_Item_Shipping();
					$item->set_method_id( 'flat_rate' );
					$item->set_method_title( 'Flat rate' );
					$item->set_total( '10.00' );
					return $item;
				},
			),
		);
	}

	/**
	 * @testdox PUT /wc/v2/orders/<id> with a deleted product leaves earlier new items and their stock unchanged.
	 */
	public function test_v2_update_order_with_deleted_product_saves_no_earlier_items(): void {
		$order = wc_create_order();
		$order->add_product( WC_Helper_Product::create_simple_product() );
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

		$request = new WP_REST_Request( 'PUT', '/wc/v2/orders/' . $order->get_id() );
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
	 * Dispatch a PUT that posts a serialized value under the reserved `_taxes` meta key of one order item.
	 *
	 * @param int    $order_id  Order to update.
	 * @param string $line_type Request key: `line_items`, `fee_lines` or `shipping_lines`.
	 * @param int    $item_id   Order item ID to target.
	 * @return WP_REST_Response
	 */
	private function dispatch_serialized_taxes_update( int $order_id, string $line_type, int $item_id ) {
		$request = new WP_REST_Request( 'PUT', '/wc/v2/orders/' . $order_id );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					$line_type => array(
						array(
							'id'        => $item_id,
							'meta_data' => array(
								array(
									'key'   => '_taxes',
									'value' => 'O:8:"stdClass":0:{}',
								),
							),
						),
					),
				)
			)
		);

		return $this->server->dispatch( $request );
	}
}
