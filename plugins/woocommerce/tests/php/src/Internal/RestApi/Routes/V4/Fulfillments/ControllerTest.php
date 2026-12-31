<?php
declare(strict_types=1);

namespace Automattic\WooCommerce\Tests\Internal\RestApi\Routes\V4\Fulfillments;

use Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment;
use Automattic\WooCommerce\Admin\Features\Fulfillments\OrderFulfillmentsRestController;
use Automattic\WooCommerce\Internal\RestApi\Routes\V4\Fulfillments\Controller as FulfillmentsController;
use Automattic\WooCommerce\Internal\RestApi\Routes\V4\Fulfillments\Schema\FulfillmentSchema;
use Automattic\WooCommerce\Tests\Admin\Features\Fulfillments\Helpers\FulfillmentsHelper;
use WC_Helper_Order;
use WC_Order;
use WC_Unit_Test_Case;
use WP_REST_Request;

/**
 * Fulfillments Controller test class
 */
class ControllerTest extends WC_Unit_Test_Case {

	/**
	 * Controller instance
	 *
	 * @var FulfillmentsController
	 */
	private FulfillmentsController $controller;

	/**
	 * Admin user for tests, shared across all tests in the class for REST authentication.
	 *
	 * @var int
	 */
	private static int $admin_user_id;

	/**
	 * Customer user for tests, shared across all tests in the class.
	 *
	 * @var int
	 */
	private static int $customer_user_id;

	/**
	 * Test order
	 *
	 * @var WC_Order
	 */
	private WC_Order $test_order;

	/**
	 * Test fulfillment
	 *
	 * @var Fulfillment
	 */
	private Fulfillment $test_fulfillment;

	/**
	 * Set up the test environment.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		FulfillmentsHelper::create_tables();
	}

	/**
	 * Create the shared users once for the whole class.
	 *
	 * @param object $factory Factory object.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$admin_user_id = $factory->user->create(
			array(
				'role' => 'administrator',
			)
		);

		self::$customer_user_id = $factory->user->create(
			array(
				'role' => 'customer',
			)
		);
	}

	/**
	 * Setup test environment
	 */
	public function setUp(): void {
		parent::setUp();
		FulfillmentsHelper::enable_fulfillments();

		$this->controller = new FulfillmentsController();
		$this->controller->init( new FulfillmentSchema(), new OrderFulfillmentsRestController() );
		$this->create_rest_server_with_routes(
			array( array( $this->controller, 'register_routes' ) ),
			true
		);

		$this->test_order       = WC_Helper_Order::create_order( self::$customer_user_id );
		$this->test_fulfillment = FulfillmentsHelper::create_fulfillment(
			array(
				'entity_id' => $this->test_order->get_id(),
			)
		);
	}

	/**
	 * Teardown test environment
	 */
	public function tearDown(): void {
		$this->clear_rest_server();
		parent::tearDown();
	}

	/**
	 * Test route registration
	 */
	public function test_register_routes() {
		$routes = rest_get_server()->get_routes();

		$this->assertArrayHasKey( '/wc/v4/fulfillments', $routes );
		$this->assertArrayHasKey( '/wc/v4/fulfillments/(?P<fulfillment_id>[\d]+)', $routes );
	}

	/**
	 * Test get_fulfillments endpoint
	 */
	public function test_get_fulfillments_success() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments' );
		$request->set_param( 'order_id', $this->test_order->get_id() );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertIsArray( $response->get_data() );
	}

	/**
	 * Test get_fulfillments without order_id
	 */
	public function test_get_fulfillments_missing_order_id() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments' );

		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'rest_missing_callback_param', $data['code'] );
	}

	/**
	 * Test get_fulfillments with invalid order_id
	 */
	public function test_get_fulfillments_invalid_order_id() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments' );
		$request->set_param( 'order_id', 99999 );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Test create_fulfillment endpoint
	 */
	public function test_create_fulfillment_success() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'POST', '/wc/v4/fulfillments' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $this->get_test_fulfillment_data() ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	/**
	 * @testdox Creating a fulfillment with more than the order has needs skip_quantity_check.
	 *
	 * @testWith [null, 400]
	 *           ["false", 400]
	 *           [true, 201]
	 *
	 * @param mixed $skip     Value of skip_quantity_check, null to leave it out.
	 * @param int   $expected Expected HTTP status.
	 */
	public function test_create_fulfillment_with_more_than_ordered( $skip, int $expected ): void {
		wp_set_current_user( self::$admin_user_id );
		$test_data = $this->get_test_fulfillment_data( null === $skip ? array() : array( 'skip_quantity_check' => $skip ) );

		$test_data['meta_data'][2]['value'][0]['qty'] = 1000;

		$request = new WP_REST_Request( 'POST', '/wc/v4/fulfillments' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $test_data ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( $expected, $response->get_status() );
	}

	/**
	 * Test create_fulfillment without entity_id
	 */
	public function test_create_fulfillment_missing_entity_id() {
		wp_set_current_user( self::$admin_user_id );
		$test_data = $this->get_test_fulfillment_data();
		unset( $test_data['entity_id'] );

		$request = new WP_REST_Request( 'POST', '/wc/v4/fulfillments' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $test_data ) );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'rest_missing_callback_param', $data['code'] );
	}

	/**
	 * Test create_fulfillment with invalid entity_type
	 */
	public function test_create_fulfillment_invalid_entity_type() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'POST', '/wc/v4/fulfillments' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $this->get_test_fulfillment_data( array( 'entity_type' => 'invalid' ) ) ) );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_invalid_entity_type', $data['code'] );
	}

	/**
	 * Test get_fulfillment endpoint
	 */
	public function test_get_fulfillment_success() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments/' . $this->test_fulfillment->get_id() );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( $this->test_fulfillment->get_id(), $data['id'] );
	}

	/**
	 * V4 must format `_date_fulfilled` meta as ISO 8601 with 'Z' suffix in
	 * responses, matching V3 and the storage UTC contract — clients should not
	 * see the raw 'Y-m-d H:i:s' form.
	 */
	public function test_get_fulfillment_formats_date_fulfilled_meta_as_iso8601() {
		wp_set_current_user( self::$admin_user_id );

		$this->test_fulfillment->set_date_fulfilled( '2025-01-15T10:30:00Z' );
		$this->test_fulfillment->save();

		$request  = new WP_REST_Request( 'GET', '/wc/v4/fulfillments/' . $this->test_fulfillment->get_id() );
		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$data           = $response->get_data();
		$date_fulfilled = null;
		foreach ( $data['meta_data'] as $meta ) {
			if ( '_date_fulfilled' === $meta['key'] ) {
				$date_fulfilled = $meta['value'];
				break;
			}
		}
		$this->assertSame( '2025-01-15T10:30:00Z', $date_fulfilled );
	}

	/**
	 * Test get_fulfillment with invalid ID
	 */
	public function test_get_fulfillment_invalid_id() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments/99999' );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_fulfillment_invalid_id', $data['code'] );
	}

	/**
	 * Test update_fulfillment endpoint
	 */
	public function test_update_fulfillment_success() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'PUT', '/wc/v4/fulfillments/' . $this->test_fulfillment->get_id() );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $this->get_test_fulfillment_data() ) );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Test update_fulfillment with invalid ID
	 */
	public function test_update_fulfillment_invalid_id() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'PUT', '/wc/v4/fulfillments/99999' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $this->get_test_fulfillment_data() ) );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_fulfillment_invalid_id', $data['code'] );
	}

	/**
	 * @testdox PUT keeps the fulfillment on its own order and ignores a different entity_id in the body.
	 */
	public function test_update_fulfillment_does_not_reparent_via_entity_id(): void {
		wp_set_current_user( self::$admin_user_id );

		$other_order = WC_Helper_Order::create_order( self::$customer_user_id );

		$request = new WP_REST_Request( 'PUT', '/wc/v4/fulfillments/' . $this->test_fulfillment->get_id() );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				$this->get_test_fulfillment_data(
					array( 'entity_id' => (string) $other_order->get_id() )
				)
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status(), 'The update must succeed so the reparenting guard is actually exercised.' );

		$reloaded = new Fulfillment( $this->test_fulfillment->get_id() );
		$this->assertSame(
			(string) $this->test_order->get_id(),
			$reloaded->get_entity_id(),
			'A PUT must not move the fulfillment to a different order via the request body.'
		);
		$this->assertSame(
			WC_Order::class,
			$reloaded->get_entity_type(),
			'A PUT must not change the fulfillment entity type via the request body.'
		);
	}

	/**
	 * Test delete_fulfillment endpoint
	 */
	public function test_delete_fulfillment_success() {
		wp_set_current_user( self::$admin_user_id );

		$fulfillment = FulfillmentsHelper::create_fulfillment(
			array( 'entity_id' => $this->test_order->get_id() )
		);

		$request  = new WP_REST_Request( 'DELETE', '/wc/v4/fulfillments/' . $fulfillment->get_id() );
		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		// Verify the fulfillment is deleted.
		$get_request  = new WP_REST_Request( 'GET', '/wc/v4/fulfillments/' . $fulfillment->get_id() );
		$get_response = rest_get_server()->dispatch( $get_request );
		$this->assertEquals( 400, $get_response->get_status() );
	}

	/**
	 * Test delete_fulfillment with invalid ID
	 */
	public function test_delete_fulfillment_invalid_id() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'DELETE', '/wc/v4/fulfillments/99999' );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_fulfillment_invalid_id', $data['code'] );
	}

	/**
	 * Test permission check - admin user
	 */
	public function test_permission_check_admin() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments' );
		$request->set_param( 'order_id', $this->test_order->get_id() );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Test permission check - customer reading their own order
	 */
	public function test_permission_check_customer_own_order() {
		wp_set_current_user( self::$customer_user_id );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments' );
		$request->set_param( 'order_id', $this->test_order->get_id() );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Test permission check - customer trying to create fulfillment
	 */
	public function test_permission_check_customer_create() {
		wp_set_current_user( self::$customer_user_id );

		$request = new WP_REST_Request( 'POST', '/wc/v4/fulfillments' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $this->get_test_fulfillment_data() ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 403, $response->get_status() );
	}

	/**
	 * Test permission check - unauthorized user
	 */
	public function test_permission_check_unauthorized() {
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments' );
		$request->set_param( 'order_id', $this->test_order->get_id() );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Regression test for WOO13-227: an unauthenticated request must not be
	 * able to read a guest order's fulfillments. The owner-read check compares
	 * get_current_user_id() to $order->get_customer_id(); for guest orders
	 * both are 0, so the check needs a `get_current_user_id() > 0` guard.
	 */
	public function test_permission_check_unauthenticated_cannot_read_guest_order_fulfillments() {
		$guest_order       = WC_Helper_Order::create_order( 0 );
		$guest_fulfillment = FulfillmentsHelper::create_fulfillment(
			array( 'entity_id' => $guest_order->get_id() )
		);

		wp_set_current_user( 0 );

		$list_request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments' );
		$list_request->set_param( 'order_id', $guest_order->get_id() );
		$list_response = rest_get_server()->dispatch( $list_request );
		$this->assertSame( 401, $list_response->get_status() );

		$get_request  = new WP_REST_Request( 'GET', '/wc/v4/fulfillments/' . $guest_fulfillment->get_id() );
		$get_response = rest_get_server()->dispatch( $get_request );
		$this->assertSame( 401, $get_response->get_status() );

		WC_Helper_Order::delete_order( $guest_order->get_id() );
	}

	/**
	 * Test permission check - customer accessing other's order
	 */
	public function test_permission_check_customer_other_order() {
		$other_order = WC_Helper_Order::create_order();
		wp_set_current_user( self::$customer_user_id );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments' );
		$request->set_param( 'order_id', $other_order->get_id() );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 403, $response->get_status() );
	}

	/**
	 * Test schema validation for get fulfillments
	 */
	public function test_get_fulfillments_schema() {
		wp_set_current_user( self::$admin_user_id );

		$request  = new WP_REST_Request( 'OPTIONS', '/wc/v4/fulfillments' );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'endpoints', $data );
		$get_endpoint = array_filter(
			$data['endpoints'],
			function ( $endpoint ) {
				return in_array( 'GET', $endpoint['methods'], true );
			}
		);
		$this->assertNotEmpty( $get_endpoint );
		$this->assertIsArray( $get_endpoint[0] );
		$this->assertArrayHasKey( 'args', $get_endpoint[0] );
		$this->assertArrayHasKey( 'order_id', $get_endpoint[0]['args'] );
	}

	/**
	 * Test schema validation for create fulfillment
	 */
	public function test_create_fulfillment_schema() {
		wp_set_current_user( self::$admin_user_id );

		$request  = new WP_REST_Request( 'OPTIONS', '/wc/v4/fulfillments' );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'endpoints', $data );
		$post_endpoint = array_filter(
			$data['endpoints'],
			function ( $endpoint ) {
				return in_array( 'POST', $endpoint['methods'], true );
			}
		);
		$this->assertIsArray( $post_endpoint );
		$this->assertNotEmpty( $post_endpoint );
		$post_endpoint = reset( $post_endpoint );
		$this->assertArrayHasKey( 'args', $post_endpoint );
		$this->assertArrayHasKey( 'entity_type', $post_endpoint['args'] );
	}

	/**
	 * @testdox The update endpoint schema does not expose the route-derived identity fields as writable.
	 */
	public function test_update_fulfillment_schema_excludes_identity_fields(): void {
		wp_set_current_user( self::$admin_user_id );

		$request  = new WP_REST_Request( 'OPTIONS', '/wc/v4/fulfillments/' . $this->test_fulfillment->get_id() );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'endpoints', $data );
		$put_endpoint = array_filter(
			$data['endpoints'],
			function ( $endpoint ) {
				return in_array( 'PUT', $endpoint['methods'], true );
			}
		);
		$this->assertNotEmpty( $put_endpoint );
		$put_endpoint = reset( $put_endpoint );
		$this->assertArrayHasKey( 'args', $put_endpoint );
		$this->assertArrayNotHasKey( 'entity_id', $put_endpoint['args'], 'A fulfillment cannot be reparented on edit, so entity_id must not be a writable update field.' );
		$this->assertArrayNotHasKey( 'entity_type', $put_endpoint['args'], 'A fulfillment cannot be reparented on edit, so entity_type must not be a writable update field.' );
		$this->assertSame( 'boolean', $put_endpoint['args']['skip_quantity_check']['type'] );
		$this->assertArrayHasKey( 'status', $put_endpoint['args'], 'Mutable fields such as status must remain writable on edit.' );
	}

	/**
	 * Test error response format
	 */
	public function test_error_response_format() {
		wp_set_current_user( self::$admin_user_id );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments' );
		$request->set_param( 'order_id', 0 );

		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 400, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'code', $data );
		$this->assertArrayHasKey( 'message', $data );
		$this->assertArrayHasKey( 'data', $data );
		$this->assertArrayHasKey( 'status', $data['data'] );
	}

	/**
	 * Test authentication error messages
	 */
	public function test_authentication_error_messages() {
		wp_set_current_user( 0 );

		// Test GET error.
		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments' );
		$request->set_param( 'order_id', $this->test_order->get_id() );
		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 401, $response->get_status() );

		// Test POST error.
		$request = new WP_REST_Request( 'POST', '/wc/v4/fulfillments' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $this->get_test_fulfillment_data() ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 401, $response->get_status() );

		// Test DELETE error.
		$request  = new WP_REST_Request( 'DELETE', '/wc/v4/fulfillments/' . $this->test_fulfillment->get_id() );
		$response = rest_get_server()->dispatch( $request );
		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Helper to get test fulfillment data
	 *
	 * @param array $overrides Key-value pairs to override default data.
	 *
	 * @return array
	 */
	private function get_test_fulfillment_data( array $overrides = array() ): array {
		$items = $this->test_order->get_items();

		return array_merge(
			array(
				'entity_id'   => (string) $this->test_order->get_id(),
				'entity_type' => WC_Order::class,
				'status'      => 'fulfilled',
				'meta_data'   => array(
					array(
						'id'    => 0,
						'key'   => '_tracking_number',
						'value' => 'TEST123456',
					),
					array(
						'id'    => 0,
						'key'   => '_tracking_provider',
						'value' => 'Test Carrier',
					),
					array(
						'id'    => 0,
						'key'   => '_items',
						'value' => array(
							array(
								'item_id' => reset( $items )->get_id(),
								'qty'     => 1,
							),
						),
					),
				),
			),
			$overrides
		);
	}

	/**
	 * Create a second customer who owns a fresh order and fulfillment.
	 *
	 * @return array{user_id:int, order:WC_Order, fulfillment:Fulfillment}
	 */
	private function create_other_customer_with_fulfillment(): array {
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$order   = WC_Helper_Order::create_order( $user_id );
		$ff      = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => $order->get_id() ) );

		return array(
			'user_id'     => $user_id,
			'order'       => $order,
			'fulfillment' => $ff,
		);
	}

	/**
	 * @testdox The item route checks the fulfillment's own order when an order_id is passed.
	 */
	public function test_item_route_checks_fulfillment_order_when_order_id_given(): void {
		$other_customer = $this->create_other_customer_with_fulfillment();
		wp_set_current_user( $other_customer['user_id'] );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments/' . $this->test_fulfillment->get_id() );
		$request->set_query_params( array( 'order_id' => $other_customer['order']->get_id() ) );
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 403, $response->get_status() );
		$this->assertEquals( 'woocommerce_rest_api_v4_fulfillments_cannot_view', $response->get_data()['code'] );
	}

	/**
	 * @testdox The item route checks the fulfillment's own order when no order_id is passed.
	 */
	public function test_item_route_checks_fulfillment_order_without_order_id(): void {
		$other_customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $other_customer_id );

		$request  = new WP_REST_Request( 'GET', '/wc/v4/fulfillments/' . $this->test_fulfillment->get_id() );
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 403, $response->get_status() );
	}

	/**
	 * @testdox A customer can read the fulfillment on their own order.
	 */
	public function test_customer_can_read_own_fulfillment(): void {
		wp_set_current_user( self::$customer_user_id );

		$request  = new WP_REST_Request( 'GET', '/wc/v4/fulfillments/' . $this->test_fulfillment->get_id() );
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $this->test_fulfillment->get_id(), $response->get_data()['id'] );
	}

	/**
	 * @testdox The collection read checks the order_id order only.
	 */
	public function test_collection_read_ignores_fulfillment_id_param(): void {
		$other_customer = $this->create_other_customer_with_fulfillment();
		wp_set_current_user( $other_customer['user_id'] );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments' );
		$request->set_query_params(
			array(
				'order_id'       => $this->test_order->get_id(),
				'fulfillment_id' => $other_customer['fulfillment']->get_id(),
			)
		);
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 403, $response->get_status() );
	}

	/**
	 * @testdox The item route returns the fulfillment named in the URL.
	 */
	public function test_item_route_uses_fulfillment_id_from_url(): void {
		$other_customer = $this->create_other_customer_with_fulfillment();
		wp_set_current_user( $other_customer['user_id'] );

		$request = new WP_REST_Request( 'GET', '/wc/v4/fulfillments/' . $other_customer['fulfillment']->get_id() );
		$request->set_query_params( array( 'fulfillment_id' => $this->test_fulfillment->get_id() ) );
		$response = rest_get_server()->dispatch( $request );

		$data = $response->get_data();
		$this->assertNotEquals(
			$this->test_fulfillment->get_id(),
			$data['id'] ?? null,
			'The item route should return the fulfillment from the URL, not the fulfillment_id query param.'
		);
		if ( 200 === $response->get_status() ) {
			$this->assertEquals( $other_customer['fulfillment']->get_id(), $data['id'] );
		}
	}
}
