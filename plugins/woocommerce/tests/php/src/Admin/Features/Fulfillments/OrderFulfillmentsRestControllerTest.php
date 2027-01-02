<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\Features\Fulfillments;

use Automattic\WooCommerce\Admin\Features\Fulfillments\DataStore\FulfillmentsDataStore;
use Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment;
use Automattic\WooCommerce\Admin\Features\Fulfillments\OrderFulfillmentsRestController;
use Automattic\WooCommerce\Tests\Admin\Features\Fulfillments\Helpers\FulfillmentsHelper;
use WC_Helper_Order;
use WC_Order;
use WC_REST_Unit_Test_Case;
use WP_Http;
use WP_REST_Request;

/**
 * Class OrderFulfillmentsRestControllerTest
 *
 * @package Automattic\WooCommerce\Tests\Internal\Orders
 */
class OrderFulfillmentsRestControllerTest extends WC_REST_Unit_Test_Case {

	/**
	 * Tests register their own controller's routes, which a reused server would keep serving from the first test.
	 *
	 * @var bool
	 */
	protected static $reuse_rest_server = false;

	/**
	 * @var OrderFulfillmentsRestController
	 */
	private OrderFulfillmentsRestController $controller;

	/**
	 * Array of created orders' ID's. Keeping it to be deleted in tearDownAfterClass.
	 *
	 * @var array
	 */
	private static array $created_order_ids = array();

	/**
	 * Import action IDs created for shared order fixtures.
	 *
	 * @var int[]
	 */
	private static array $created_import_action_ids = array();

	/**
	 * Created user ID for testing purposes.
	 *
	 * @var int
	 */
	private static int $created_user_id = -1;

	/**
	 * Order ID for an order owned by the created test user (non-admin customer).
	 *
	 * @var int
	 */
	private static int $customer_order_id = -1;

	/**
	 * Fulfillment IDs keyed by order ID, populated during setup so tests don't
	 * need a preflight GET request to resolve them.
	 *
	 * @var array<int, int[]>
	 */
	private static array $created_fulfillment_ids = array();

	/**
	 * Setup test case.
	 */
	public function setUp(): void {
		parent::setUp();
		FulfillmentsHelper::enable_fulfillments();

		$this->controller = new OrderFulfillmentsRestController();
		$this->controller->register_routes();
	}

	/**
	 * Initializes the test environment before all tests on this file are run.
	 */
	public static function setupBeforeClass(): void {
		parent::setupBeforeClass();
		self::enable_direct_product_attribute_lookup_updates();

		FulfillmentsHelper::create_tables();

		self::$created_user_id = wp_create_user( 'test_user', 'password', 'nonadmin@example.com' );
		add_action( 'action_scheduler_stored_action', array( self::class, 'track_import_action' ) );

		for ( $order_number = 1; $order_number <= 10; $order_number++ ) {
			$order                     = WC_Helper_Order::create_order( get_current_user_id() );
			self::$created_order_ids[] = $order->get_id();
			for ( $fulfillment = 1; $fulfillment <= 10; $fulfillment++ ) {
				$f = FulfillmentsHelper::create_fulfillment(
					array(
						'entity_type' => WC_Order::class,
						'entity_id'   => $order->get_id(),
					)
				);
				self::$created_fulfillment_ids[ $order->get_id() ][] = $f->get_id();
			}
		}

		// Create an order owned by the non-admin test user for customer permission tests.
		$customer_order            = WC_Helper_Order::create_order( self::$created_user_id );
		self::$customer_order_id   = $customer_order->get_id();
		self::$created_order_ids[] = $customer_order->get_id();
		for ( $fulfillment = 1; $fulfillment <= 10; $fulfillment++ ) {
			$f = FulfillmentsHelper::create_fulfillment(
				array(
					'entity_type' => WC_Order::class,
					'entity_id'   => $customer_order->get_id(),
				)
			);
			self::$created_fulfillment_ids[ $customer_order->get_id() ][] = $f->get_id();
		}
		remove_action( 'action_scheduler_stored_action', array( self::class, 'track_import_action' ) );
		self::disable_direct_product_attribute_lookup_updates();
	}

	/**
	 * Track import actions created for shared order fixtures.
	 *
	 * @param int $action_id Action ID.
	 */
	public static function track_import_action( $action_id ): void {
		$action = \ActionScheduler_Store::instance()->fetch_action( $action_id );
		if ( 'wc-admin_import_orders' === $action->get_hook() ) {
			self::$created_import_action_ids[] = (int) $action_id;
		}
	}

	/**
	 * Destroys the test environment after all tests on this file are run.
	 */
	public static function tearDownAfterClass(): void {
		remove_action( 'action_scheduler_stored_action', array( self::class, 'track_import_action' ) );
		self::enable_direct_product_attribute_lookup_updates();
		try {
			$fulfillments_data_store = new FulfillmentsDataStore();
			$action_store            = \ActionScheduler_Store::instance();
			foreach ( self::$created_import_action_ids as $action_id ) {
				$action_store->delete_action( $action_id );
			}

			// Delete the created orders and their fulfillments.
			foreach ( self::$created_order_ids as $order_id ) {
				$fulfillments_data_store->delete_by_entity( WC_Order::class, (string) $order_id );
				WC_Helper_Order::delete_order( $order_id );
			}

			// Delete the created user.
			wp_delete_user( self::$created_user_id );
		} finally {
			try {
				parent::tearDownAfterClass();
			} finally {
				self::$created_order_ids         = array();
				self::$created_import_action_ids = array();
				self::$created_fulfillment_ids   = array();
				self::$created_user_id           = -1;
				self::$customer_order_id         = -1;
				self::disable_direct_product_attribute_lookup_updates();
			}
		}
	}

	/**
	 * Test the get_items method.
	 */
	public function test_get_fulfillments_nominal() {
		// Set the current user to the non-admin customer who owns the order.
		$current_user = wp_get_current_user();
		wp_set_current_user( self::$created_user_id );

		// Do the request for an order which the current user owns.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . self::$customer_order_id . '/fulfillments' );
		$response = $this->server->dispatch( $request );

		// Check the response.
		$this->assertEquals( 200, $response->get_status() );
		$this->assertIsArray( $response->get_data() );

		$fulfillments = $response->get_data();
		$this->assertIsArray( $fulfillments );
		$this->assertCount( 10, $fulfillments );
		$this->assertEquals( 10, count( $fulfillments ) );

		foreach ( $fulfillments as $fulfillment ) {
			$this->assertEquals( WC_Order::class, $fulfillment['entity_type'] );
			$this->assertEquals( self::$customer_order_id, $fulfillment['entity_id'] );
		}

		// Clean up the test environment.
		wp_set_current_user( $current_user->ID );
	}

	/**
	 * Test the get_items method with an invalid order ID.
	 */
	public function test_get_fulfillments_invalid_order_id() {
		// Do the request with an invalid order ID.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/999999/fulfillments' );
		$response = $this->server->dispatch( $request );

		// Check the response.
		$this->assertEquals( WP_Http::NOT_FOUND, $response->get_status() );
		$this->assertEquals( 'Invalid order ID.', $response->get_data()['message'] );
	}

	/**
	 * Test the get_items method with a non-matching user.
	 */
	public function test_get_fulfillments_invalid_user() {
		// Prepare the test environment.
		$current_user = wp_get_current_user();
		$this->assertEquals( 0, $current_user->ID );
		wp_set_current_user( self::$created_user_id );
		$this->assertEquals( self::$created_user_id, get_current_user_id() );
		$this->assertFalse( current_user_can( 'manage_woocommerce' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown

		// Do the request as a non-admin user, for another user's order.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . self::$created_order_ids[0] . '/fulfillments' );
		$response = $this->server->dispatch( $request );

		// Check the response.
		$this->assertEquals( WP_Http::FORBIDDEN, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_cannot_view', $data['code'] );
		$this->assertEquals( 'Sorry, you cannot view resources.', $data['message'] );
		$this->assertEquals( WP_Http::FORBIDDEN, $data['data']['status'] );

		// Clean up the test environment.
		wp_set_current_user( $current_user->ID );
	}

	/**
	 * Test that unauthenticated users cannot access guest order fulfillments.
	 *
	 * Guest orders have customer_id = 0, and unauthenticated users have user_id = 0.
	 * Without proper validation, 0 === 0 would grant access to any guest order's fulfillments.
	 */
	public function test_get_fulfillments_guest_order_unauthenticated() {
		wp_set_current_user( 0 );

		// Verify we are not logged in (user ID = 0).
		$this->assertEquals( 0, get_current_user_id() );

		// The pre-created orders have customer_id = 0 (guest orders).
		$order = wc_get_order( self::$created_order_ids[0] );
		$this->assertEquals( 0, $order->get_customer_id() );

		// An unauthenticated request to a guest order should be denied.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . self::$created_order_ids[0] . '/fulfillments' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( WP_Http::UNAUTHORIZED, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_cannot_view', $data['code'] );
	}

	/**
	 * Test the get_items method with an administrator.
	 */
	public function test_get_fulfillments_with_admin() {
		// Prepare the test environment.
		$current_user = wp_get_current_user();
		$this->assertEquals( 0, $current_user->ID );
		$this->assertFalse( current_user_can( 'manage_woocommerce' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		wp_set_current_user( 1 );
		$this->assertTrue( current_user_can( 'manage_woocommerce' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		$this->assertEquals( 1, get_current_user_id() );

		// Do the request as an admin user, for another user's order.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . self::$created_order_ids[0] . '/fulfillments' );
		$response = $this->server->dispatch( $request );

		// Check the response.
		$this->assertEquals( WP_Http::OK, $response->get_status() );
		$this->assertIsArray( $response->get_data() );

		$this->assertArrayHasKey( 'entity_id', $response->get_data()[0] );
		$this->assertEquals( self::$created_order_ids[0], $response->get_data()[0]['entity_id'] );

		// Clean up the test environment.
		wp_set_current_user( $current_user->ID );
	}

	/**
	 * Test creating a fulfillment (user doesn't have rights).
	 */
	public function test_create_fulfillment_non_admin() {
		// Create a new order.
		$order = WC_Helper_Order::create_order( get_current_user_id() );
		$this->assertInstanceOf( WC_Order::class, $order );

		// Create a fulfillment for the order.
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/fulfillments' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'entity_type'  => WC_Order::class,
					'entity_id'    => '' . $order->get_id(),
					'status'       => 'unfulfilled',
					'is_fulfilled' => false,
					'meta_data'    => array(
						array(
							'key'   => 'test_meta_key',
							'value' => 'test_meta_value',
						),
						array(
							'key'   => 'test_meta_key_2',
							'value' => 'test_meta_value_2',
						),
						array(
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
								array(
									'item_id' => 2,
									'qty'     => 3,
								),
							),
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that a regular user cannot create a fulfillment.
		$this->assertEquals( WP_Http::UNAUTHORIZED, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_cannot_create', $data['code'] );
		$this->assertEquals( 'Sorry, you cannot create resources.', $data['message'] );
		$this->assertEquals( WP_Http::UNAUTHORIZED, $data['data']['status'] );
	}

	/**
	 * @testdox Create ignores an id in the body: it inserts a new fulfillment and applies metadata to it, not to the supplied id.
	 */
	public function test_create_fulfillment_ignores_body_id(): void {
		wp_set_current_user( 1 );

		$order_a           = WC_Helper_Order::create_order();
		$order_b           = WC_Helper_Order::create_order();
		$other_fulfillment = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $order_b->get_id() ) );

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order_a->get_id() . '/fulfillments' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'id'           => $other_fulfillment->get_id(),
					'status'       => 'unfulfilled',
					'is_fulfilled' => false,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => 'request_create_meta',
							'value' => 'new_fulfillment',
						),
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( WP_Http::CREATED, $response->get_status() );

		$created = $response->get_data();
		$this->assertNotEquals( $other_fulfillment->get_id(), $created['id'], 'Create must insert a new fulfillment, not reuse the id from the body.' );
		$this->assertEquals( (string) $order_a->get_id(), (string) $created['entity_id'], 'The new fulfillment must belong to the routed order.' );

		$response_meta_keys = wp_list_pluck( $created['meta_data'], 'key' );
		$this->assertContains( 'request_create_meta', $response_meta_keys, 'Request metadata must be applied to the new fulfillment.' );
		$this->assertNotContains( 'test_meta_key', $response_meta_keys, 'The new fulfillment must not inherit metadata from the fulfillment whose id was supplied in the body.' );

		// The metadata must persist on the saved row, not just appear in the response.
		$created_reloaded = new Fulfillment( (int) $created['id'] );
		$this->assertSame( 'new_fulfillment', $created_reloaded->get_meta( 'request_create_meta' ), 'Request metadata must be saved on the new fulfillment row.' );

		$other_reloaded = new Fulfillment( $other_fulfillment->get_id() );
		$this->assertSame( (string) $order_b->get_id(), $other_reloaded->get_entity_id(), 'The fulfillment whose id was supplied in the body must be untouched.' );
	}

	/**
	 * Test creating a fulfillment (user is admin).
	 */
	public function test_create_fulfillment_as_admin() {
		// Create a new order.
		$order = WC_Helper_Order::create_order( get_current_user_id() );
		$this->assertInstanceOf( WC_Order::class, $order );

		// Create a fulfillment for the order.
		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/fulfillments' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'entity_type'  => WC_Order::class,
					'entity_id'    => '' . $order->get_id(),
					'status'       => 'unfulfilled',
					'is_fulfilled' => false,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => 'test_meta_key',
							'value' => 'test_meta_value',
						),
						array(
							'id'    => 0,
							'key'   => 'test_meta_key_2',
							'value' => 'test_meta_value_2',
						),
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
								array(
									'item_id' => 2,
									'qty'     => 3,
								),
							),
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be ok.
		$this->assertEquals( WP_Http::CREATED, $response->get_status() );
		$this->assertIsArray( $response->get_data() );
		$fulfillment = $response->get_data();
		$this->assertIsArray( $fulfillment );
		$this->assertArrayHasKey( 'id', $fulfillment );
		$this->assertNotNull( $fulfillment['id'] );
		$this->assertEquals( WC_Order::class, $fulfillment['entity_type'] );
		$this->assertEquals( $order->get_id(), $fulfillment['entity_id'] );
		$this->assertEquals( 'unfulfilled', $fulfillment['status'] );
		$this->assertEquals( false, $fulfillment['is_fulfilled'] );
		$this->assertIsArray( $fulfillment['meta_data'] );
		$this->assertCount( 3, $fulfillment['meta_data'] );
		$this->assertEquals( 'test_meta_value', $fulfillment['meta_data'][0]['value'] );
		$this->assertEquals( 'test_meta_value_2', $fulfillment['meta_data'][1]['value'] );
		$this->assertEquals( 'test_meta_key', $fulfillment['meta_data'][0]['key'] );
		$this->assertEquals( 'test_meta_key_2', $fulfillment['meta_data'][1]['key'] );
		$this->assertEquals( '_items', $fulfillment['meta_data'][2]['key'] );
		$this->assertEquals(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
				array(
					'item_id' => 2,
					'qty'     => 3,
				),
			),
			$fulfillment['meta_data'][2]['value']
		);

		// Clean up the test environment.
		wp_set_current_user( 0 );
	}

	/**
	 * Test creating a fulfillment without items.
	 */
	public function test_create_fulfillment_without_items() {
		// Create a new order.
		$order = WC_Helper_Order::create_order( get_current_user_id() );
		$this->assertInstanceOf( WC_Order::class, $order );

		// Set the current user to an admin.
		wp_set_current_user( 1 );

		// Create a fulfillment for the order.
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/fulfillments' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'entity_type'  => WC_Order::class,
					'entity_id'    => '' . $order->get_id(),
					'status'       => 'unfulfilled',
					'is_fulfilled' => false,
					'meta_data'    => array(
						array(
							'key'   => 'test_meta_key',
							'value' => 'test_meta_value',
						),
						array(
							'key'   => 'test_meta_key_2',
							'value' => 'test_meta_value_2',
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that a fulfillment should contain at least one item.
		$this->assertEquals( WP_Http::BAD_REQUEST, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 0, $data['code'] );
		$this->assertEquals( 'The fulfillment should contain at least one item.', $data['message'] );
		$this->assertEquals( WP_Http::BAD_REQUEST, $data['data']['status'] );
	}

	/**
	 * Test creating a fulfillment with invalid items.
	 *
	 * @param array $items Invalid items to test.
	 *
	 * @dataProvider invalid_items_provider
	 */
	public function test_create_fulfillment_with_invalid_items( $items ) {
		// Create a new order.
		$order = WC_Helper_Order::create_order( get_current_user_id() );
		$this->assertInstanceOf( WC_Order::class, $order );

		// Set the current user to an admin.
		wp_set_current_user( 1 );

		// Create a fulfillment for the order with invalid items.
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/fulfillments' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'entity_type'  => WC_Order::class,
					'entity_id'    => '' . $order->get_id(),
					'status'       => 'unfulfilled',
					'is_fulfilled' => false,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => $items,
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the items are invalid.
		$this->assertEquals( WP_Http::BAD_REQUEST, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 0, $data['code'] );
		$this->assertEquals( 'Invalid item.', $data['message'] );
		$this->assertEquals( WP_Http::BAD_REQUEST, $data['data']['status'] );
	}

	/**
	 * Test creating a fulfillment with an invalid order ID.
	 */
	public function test_create_fulfillment_invalid_order_id() {
		// Create a new order.
		$order = WC_Helper_Order::create_order( get_current_user_id() );
		$this->assertInstanceOf( WC_Order::class, $order );

		// Set the current user to an admin.
		wp_set_current_user( 1 );

		// Create a fulfillment for the order with an invalid order ID.
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/999999/fulfillments' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'entity_type'  => WC_Order::class,
					'entity_id'    => '' . $order->get_id(),
					'status'       => 'unfulfilled',
					'is_fulfilled' => false,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => 'test_meta_key',
							'value' => 'test_meta_value',
						),
						array(
							'id'    => 0,
							'key'   => 'test_meta_key_2',
							'value' => 'test_meta_value_2',
						),
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
								array(
									'item_id' => 2,
									'qty'     => 3,
								),
							),
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the order ID is invalid.
		$this->assertEquals( WP_Http::NOT_FOUND, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_order_invalid_id', $data['code'] );
		$this->assertEquals( 'Invalid order ID.', $data['message'] );
		$this->assertEquals( WP_Http::NOT_FOUND, $data['data']['status'] );
	}

	/**
	 * Test getting a single fulfillment for a regular user.
	 */
	public function test_get_fulfillment_for_regular_user() {
		// Set the current user to the non-admin customer who owns the order.
		$current_user = wp_get_current_user();
		wp_set_current_user( self::$created_user_id );

		// Get a previously created order owned by the test customer.
		$order_id = self::$customer_order_id;
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id . '/fulfillments' );
		$response = $this->server->dispatch( $request );

		$fulfillments = $response->get_data();
		$this->assertIsArray( $fulfillments );
		$this->assertCount( 10, $fulfillments );

		$fulfillment_id = $fulfillments[0]['id'];

		// Get the fulfillment for the order.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id );
		$response = $this->server->dispatch( $request );

		// Check if $fulfillments[0] is the same as $response.
		$this->assertEquals( WP_Http::OK, $response->get_status() );
		$this->assertIsArray( $response->get_data() );
		$fulfillment = $response->get_data();
		$this->assertEquals( $fulfillments[0]['id'], $fulfillment['id'] );
		$this->assertEquals( $fulfillments[0]['entity_type'], $fulfillment['entity_type'] );
		$this->assertEquals( $fulfillments[0]['entity_id'], $fulfillment['entity_id'] );
		$this->assertEquals( $fulfillments[0]['status'], $fulfillment['status'] );
		$this->assertEquals( $fulfillments[0]['is_fulfilled'], $fulfillment['is_fulfilled'] );
		$this->assertEquals( $fulfillments[0]['meta_data'], $fulfillment['meta_data'] );
		$this->assertEquals( $fulfillments[0]['date_updated'], $fulfillment['date_updated'] );

		// Clean up the test environment.
		wp_set_current_user( $current_user->ID );
	}

	/**
	 * Test getting a single fulfillment for an admin user.
	 */
	public function test_get_fulfillment_for_admin_user() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		// Set the current user to an admin.
		wp_set_current_user( 1 );

		// Get the fulfillment for the order.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( WP_Http::OK, $response->get_status() );
		$this->assertIsArray( $response->get_data() );
		$fulfillment = $response->get_data();
		$this->assertEquals( $fulfillment_id, $fulfillment['id'] );
	}

	/**
	 * Test getting a single fulfillment with an invalid order ID.
	 */
	public function test_get_fulfillment_invalid_order_id() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		// Get the fulfillment for the order with an invalid order ID.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/999999/fulfillments/' . $fulfillment_id );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the order ID is invalid.
		$this->assertEquals( WP_Http::NOT_FOUND, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_order_invalid_id', $data['code'] );
		$this->assertEquals( 'Invalid order ID.', $data['message'] );
		$this->assertEquals( WP_Http::NOT_FOUND, $data['data']['status'] );
	}

	/**
	 * Test getting a single fulfillment with an invalid fulfillment ID.
	 */
	public function test_get_fulfillment_invalid_fulfillment_id() {
		$order_id = self::$created_order_ids[0];

		wp_set_current_user( 1 );

		// Get the fulfillment for the order with an invalid fulfillment ID.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id . '/fulfillments/999999' );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the fulfillment ID is invalid.
		$this->assertEquals( WP_Http::BAD_REQUEST, $response->get_status() );

		$data = $response->get_data();
		$this->assertEquals( 0, $data['code'] );
		$this->assertEquals( 'Fulfillment not found.', $data['message'] );
		$this->assertEquals( WP_Http::BAD_REQUEST, $data['data']['status'] );

		wp_set_current_user( 0 );
	}

	/**
	 * Test getting a single fulfillment for a non-matching user.
	 */
	public function test_get_fulfillment_invalid_user() {
		// Prepare the test environment.
		$current_user = wp_get_current_user();

		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( self::$created_user_id );

		// Get the fulfillment for the order, with a different user.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that a regular user cannot view a fulfillment.
		$this->assertEquals( WP_Http::FORBIDDEN, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_cannot_view', $data['code'] );
		$this->assertEquals( 'Sorry, you cannot view resources.', $data['message'] );
		$this->assertEquals( WP_Http::FORBIDDEN, $data['data']['status'] );

		wp_set_current_user( $current_user->ID );
	}

	/**
	 * Test updating a fulfillment for a regular user.
	 */
	public function test_update_fulfillment_for_regular_user() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		// Update the fulfillment for the order.
		wp_set_current_user( self::$created_user_id );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'status'       => 'fulfilled',
					'is_fulfilled' => true,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => 'test_meta_key',
							'value' => 'test_meta_value',
						),
						array(
							'id'    => 0,
							'key'   => 'test_meta_key_2',
							'value' => 'test_meta_value_2',
						),
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
								array(
									'item_id' => 2,
									'qty'     => 3,
								),
							),
						),
					),
				)
			)
		);
		wp_set_current_user( self::$created_user_id );
		wp_set_current_user( self::$created_user_id );
		$response = $this->server->dispatch( $request );
		// Check the response. It should be an error saying that a regular user cannot update a fulfillment.
		$this->assertEquals( WP_Http::FORBIDDEN, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'rest_forbidden', $data['code'] );
		$this->assertEquals( 'Sorry, you are not allowed to do that.', $data['message'] );
		$this->assertEquals( WP_Http::FORBIDDEN, $data['data']['status'] );
	}

	/**
	 * Test updating a fulfillment for an admin user.
	 */
	public function test_update_fulfillment_for_admin_user() {
		// Use a dedicated order to avoid mutating shared state used by other tests.
		$order_id       = self::$created_order_ids[8];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		// Update the fulfillment for the order.
		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'status'       => 'fulfilled',
					'is_fulfilled' => true,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => 'test_meta_key_ok',
							'value' => 'test_meta_value_ok',
						),
						// Test new value.
						array(
							'id'    => 0,
							'key'   => 'test_meta_key_2',
							'value' => 'test_meta_value_2_ok',
						),
						// Test items update.
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 10,
									'qty'     => 20,
								),
								array(
									'item_id' => 20,
									'qty'     => 30,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );

		// Check the response. It should be ok.
		$this->assertEquals( WP_Http::OK, $response->get_status() );

		$this->assertIsArray( $response->get_data() );

		$fulfillment = $response->get_data();
		$this->assertIsArray( $fulfillment );

		$this->assertArrayHasKey( 'id', $fulfillment );
		$this->assertNotNull( $fulfillment['id'] );

		$this->assertEquals( WC_Order::class, $fulfillment['entity_type'] );
		$this->assertEquals( $order_id, $fulfillment['entity_id'] );
		$this->assertEquals( 'fulfilled', $fulfillment['status'] );
		$this->assertEquals( true, $fulfillment['is_fulfilled'] );

		$this->assertIsArray( $fulfillment['meta_data'] );
		$this->assertCount( 5, $fulfillment['meta_data'] ); // _date_fulfilled is added automatically.

		// Test updated meta data.
		$this->assertContains( 'test_meta_key', wp_list_pluck( $fulfillment['meta_data'], 'key' ), 'Metadata that is not in the request should be kept' );
		foreach ( $fulfillment['meta_data'] as $meta ) {
			$this->assertArrayHasKey( 'id', $meta );
			$this->assertArrayHasKey( 'key', $meta );
			$this->assertArrayHasKey( 'value', $meta );
			switch ( $meta['key'] ) {
				case 'test_meta_key_ok':
					$this->assertEquals( 'test_meta_value_ok', $meta['value'] );
					break;
				case 'test_meta_key_2':
					$this->assertEquals( 'test_meta_value_2_ok', $meta['value'] );
					break;
				case '_items':
					$this->assertEquals(
						array(
							array(
								'item_id' => 10,
								'qty'     => 20,
							),
							array(
								'item_id' => 20,
								'qty'     => 30,
							),
						),
						$meta['value']
					);
					break;
			}
		}

		wp_set_current_user( self::$created_user_id );
	}

	/**
	 * Data provider with the path suffix of each endpoint that updates metadata.
	 *
	 * @return array<string, array{string}>
	 */
	public function metadata_update_paths(): array {
		return array(
			'fulfillment endpoint' => array( '' ),
			'metadata endpoint'    => array( '/metadata' ),
		);
	}

	/**
	 * @testdox Updating metadata keeps the keys and the fulfilled date that are not in the request.
	 *
	 * @dataProvider metadata_update_paths
	 *
	 * @param string $path Path suffix of the endpoint.
	 */
	public function test_metadata_update_keeps_keys_not_in_request( string $path ): void {
		$fulfillment   = $this->create_fulfilled_fulfillment();
		$fulfill_count = did_action( 'woocommerce_fulfillment_after_fulfill' );

		$response = $this->put_fulfillment(
			$fulfillment,
			array(
				'meta_data' => array(
					array(
						'key'   => '_tracking_number',
						'value' => 'NEW',
					),
					array(
						'key'   => '_items',
						'value' => $fulfillment->get_items(),
					),
				),
			),
			$path
		);

		$this->assertSame( WP_Http::OK, $response->get_status() );
		$saved = new Fulfillment( $fulfillment->get_id() );
		$this->assertSame( 'NEW', $saved->get_meta( '_tracking_number' ) );
		$this->assertSame( array( 'label' => 99 ), $saved->get_meta( '_extension_data' ), 'Extension metadata should be kept' );
		$this->assertSame( '2025-01-15 10:30:00', $saved->get_date_fulfilled(), 'The fulfilled date should be kept' );
		$this->assertSame( $fulfill_count, did_action( 'woocommerce_fulfillment_after_fulfill' ), 'Editing should not count as fulfilling again' );
	}

	/**
	 * @testdox Sending null for a metadata key removes only that key.
	 *
	 * @dataProvider metadata_update_paths
	 *
	 * @param string $path Path suffix of the endpoint.
	 */
	public function test_metadata_update_removes_null_keys( string $path ): void {
		$fulfillment = $this->create_fulfilled_fulfillment();

		$response = $this->put_fulfillment(
			$fulfillment,
			array(
				'meta_data' => array(
					array(
						'key'   => '_extension_data',
						'value' => null,
					),
				),
			),
			$path
		);

		$this->assertSame( WP_Http::OK, $response->get_status() );
		$response_meta = '' === $path ? $response->get_data()['meta_data'] : $response->get_data();
		$this->assertNotContains( '_extension_data', wp_list_pluck( $response_meta, 'key' ) );
		$saved = new Fulfillment( $fulfillment->get_id() );
		$this->assertFalse( $saved->meta_exists( '_extension_data' ) );
		$this->assertSame( 'OLD', $saved->get_meta( '_tracking_number' ) );
	}

	/**
	 * @testdox An empty metadata list changes nothing.
	 *
	 * @dataProvider metadata_update_paths
	 *
	 * @param string $path Path suffix of the endpoint.
	 */
	public function test_metadata_update_with_empty_list_changes_nothing( string $path ): void {
		$fulfillment = $this->create_fulfilled_fulfillment();

		$response = $this->put_fulfillment( $fulfillment, array( 'meta_data' => array() ), $path );

		$this->assertSame( WP_Http::OK, $response->get_status() );
		$saved = new Fulfillment( $fulfillment->get_id() );
		$this->assertEquals( $fulfillment->get_raw_meta_data(), $saved->get_raw_meta_data() );
	}

	/**
	 * @testdox Removing the items with null is rejected and changes nothing.
	 *
	 * @dataProvider metadata_update_paths
	 *
	 * @param string $path Path suffix of the endpoint.
	 */
	public function test_metadata_update_cannot_remove_items( string $path ): void {
		$fulfillment = $this->create_fulfilled_fulfillment();

		$response = $this->put_fulfillment(
			$fulfillment,
			array(
				'meta_data' => array(
					array(
						'key'   => '_tracking_number',
						'value' => 'NEW',
					),
					array(
						'key'   => '_items',
						'value' => null,
					),
				),
			),
			$path
		);

		$this->assertSame( WP_Http::BAD_REQUEST, $response->get_status() );
		$saved = new Fulfillment( $fulfillment->get_id() );
		$this->assertSame( $fulfillment->get_items(), $saved->get_items() );
		$this->assertSame( 'OLD', $saved->get_meta( '_tracking_number' ) );
	}

	/**
	 * @testdox Fulfilling again after un-fulfilling sets a new date and runs the fulfill hooks.
	 */
	public function test_fulfilling_again_after_unfulfilling_sets_new_date(): void {
		$fulfillment = $this->create_fulfilled_fulfillment();

		$this->put_fulfillment(
			$fulfillment,
			array(
				'status'    => 'unfulfilled',
				'meta_data' => array(
					array(
						'key'   => '_tracking_number',
						'value' => 'NEW',
					),
				),
			)
		);
		$unfulfilled   = new Fulfillment( $fulfillment->get_id() );
		$fulfill_count = did_action( 'woocommerce_fulfillment_after_fulfill' );
		$response      = $this->put_fulfillment(
			$fulfillment,
			array(
				'status'    => 'fulfilled',
				'meta_data' => array(),
			)
		);
		$refulfilled   = new Fulfillment( $fulfillment->get_id() );

		$this->assertSame( WP_Http::OK, $response->get_status() );
		$this->assertFalse( $unfulfilled->get_is_fulfilled() );
		$this->assertNull( $unfulfilled->get_date_fulfilled(), 'An unfulfilled fulfillment should not keep the old date' );
		$this->assertNotNull( $refulfilled->get_date_fulfilled() );
		$this->assertNotSame( '2025-01-15 10:30:00', $refulfilled->get_date_fulfilled() );
		$this->assertSame( $fulfill_count + 1, did_action( 'woocommerce_fulfillment_after_fulfill' ) );
	}

	/**
	 * @testdox Fulfilling through the API replaces a date left behind by code that un-fulfilled without clearing it.
	 */
	public function test_fulfilling_replaces_leftover_date(): void {
		$fulfillment = $this->create_fulfilled_fulfillment();
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->save();
		$fulfill_count = did_action( 'woocommerce_fulfillment_after_fulfill' );

		$response = $this->put_fulfillment(
			$fulfillment,
			array(
				'status'    => 'fulfilled',
				'meta_data' => array(),
			)
		);

		$this->assertSame( WP_Http::OK, $response->get_status() );
		$saved = new Fulfillment( $fulfillment->get_id() );
		$this->assertNotNull( $saved->get_date_fulfilled() );
		$this->assertNotSame( '2025-01-15 10:30:00', $saved->get_date_fulfilled() );
		$this->assertSame( $fulfill_count + 1, did_action( 'woocommerce_fulfillment_after_fulfill' ) );
	}

	/**
	 * @testdox The metadata endpoint saves metadata sent as form data.
	 */
	public function test_metadata_endpoint_accepts_form_data(): void {
		$fulfillment = $this->create_fulfilled_fulfillment();
		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $fulfillment->get_entity_id() . '/fulfillments/' . $fulfillment->get_id() . '/metadata' );
		$request->set_body_params(
			array(
				'meta_data' => array(
					array(
						'key'   => '_tracking_number',
						'value' => 'NEW',
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertSame( WP_Http::OK, $response->get_status() );
		$saved = new Fulfillment( $fulfillment->get_id() );
		$this->assertSame( 'NEW', $saved->get_meta( '_tracking_number' ) );
	}

	/**
	 * @testdox An update that changes nothing is not tracked as added tracking information.
	 */
	public function test_update_without_changes_does_not_track_tracking_added(): void {
		update_option( 'woocommerce_allow_tracking', 'yes' );
		// WC_Tracks skips events for the users of the test suite, so the controller is called directly.
		wp_set_current_user( 0 );
		$fulfillment = $this->create_fulfilled_fulfillment();
		$request     = new WP_REST_Request( 'PUT' );
		$request->set_url_params(
			array(
				'order_id'       => $fulfillment->get_entity_id(),
				'fulfillment_id' => $fulfillment->get_id(),
			)
		);
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'meta_data' => array() ) ) );
		$events = array();
		add_filter(
			'woocommerce_tracks_event_properties',
			function ( $properties, $event_name ) use ( &$events ) {
				$events[] = $event_name;
				return $properties;
			},
			10,
			2
		);

		$response = $this->controller->update_fulfillment( $request );
		$this->clear_tracks_events();

		$this->assertSame( WP_Http::OK, $response->get_status() );
		$this->assertContains( 'wcadmin_fulfillment_updated', $events );
		$this->assertNotContains( 'wcadmin_fulfillment_tracking_added', $events );
	}

	/**
	 * Data provider with dates sent while un-fulfilling and the date that should be stored.
	 *
	 * @return array<string, array{string|null, string|null}>
	 */
	public function unfulfilling_date_provider(): array {
		return array(
			'valid date'   => array( '2025-02-01T00:00:00Z', '2025-02-01 00:00:00' ),
			'null'         => array( null, null ),
			'empty date'   => array( '', null ),
			'invalid date' => array( '2025-02-30', null ),
		);
	}

	/**
	 * @testdox Un-fulfilling keeps only a valid date sent in the request.
	 *
	 * @dataProvider unfulfilling_date_provider
	 *
	 * @param string|null $sent     The date sent in the request.
	 * @param string|null $expected The date that should be stored.
	 */
	public function test_unfulfilling_keeps_only_a_valid_sent_date( ?string $sent, ?string $expected ): void {
		$fulfillment = $this->create_fulfilled_fulfillment();

		$response = $this->put_fulfillment(
			$fulfillment,
			array(
				'status'    => 'unfulfilled',
				'meta_data' => array(
					array(
						'key'   => '_date_fulfilled',
						'value' => $sent,
					),
				),
			)
		);

		$this->assertSame( WP_Http::OK, $response->get_status() );
		$saved = new Fulfillment( $fulfillment->get_id() );
		$this->assertFalse( $saved->get_is_fulfilled() );
		$this->assertSame( $expected, $saved->get_date_fulfilled() );
	}

	/**
	 * Create a fulfillment that was fulfilled in the past and carries extension metadata.
	 *
	 * @return Fulfillment
	 */
	private function create_fulfilled_fulfillment(): Fulfillment {
		$fulfillment = FulfillmentsHelper::create_fulfillment(
			array(
				'entity_id' => self::$created_order_ids[0],
				'status'    => 'fulfilled',
			),
			array(
				'_items'           => array(
					array(
						'item_id' => 1,
						'qty'     => 2,
					),
				),
				'_tracking_number' => 'OLD',
				'_extension_data'  => array( 'label' => 99 ),
			)
		);
		// Creating a fulfilled fulfillment always sets the date to now.
		$fulfillment->set_date_fulfilled( '2025-01-15T10:30:00Z' );
		$fulfillment->save();

		return new Fulfillment( $fulfillment->get_id() );
	}

	/**
	 * Send an update request for a fulfillment as an admin.
	 *
	 * @param Fulfillment $fulfillment The fulfillment to update.
	 * @param array       $body        The request body.
	 * @param string      $path        Path suffix of the endpoint.
	 * @return \WP_REST_Response
	 */
	private function put_fulfillment( Fulfillment $fulfillment, array $body, string $path = '' ): \WP_REST_Response {
		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $fulfillment->get_entity_id() . '/fulfillments/' . $fulfillment->get_id() . $path );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		return $this->server->dispatch( $request );
	}

	/**
	 * @testdox The v3 update route keeps the fulfillment on its own order and ignores entity_id in the body.
	 */
	public function test_update_fulfillment_does_not_reparent_via_entity_id(): void {
		wp_set_current_user( 1 );

		$order_a     = WC_Helper_Order::create_order();
		$order_b     = WC_Helper_Order::create_order();
		$fulfillment = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $order_a->get_id() ) );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_a->get_id() . '/fulfillments/' . $fulfillment->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'entity_id'    => (string) $order_b->get_id(),
					'entity_type'  => WC_Order::class,
					'status'       => 'fulfilled',
					'is_fulfilled' => true,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( WP_Http::OK, $response->get_status(), 'The update must succeed so the reparenting guard is actually exercised.' );

		$reloaded = new Fulfillment( $fulfillment->get_id() );
		$this->assertSame(
			(string) $order_a->get_id(),
			$reloaded->get_entity_id(),
			'A v3 PUT must not move the fulfillment to a different order via the request body.'
		);
	}

	/**
	 * @testdox The v3 update route ignores an id in the body and never writes to a different fulfillment row.
	 */
	public function test_update_fulfillment_ignores_body_id(): void {
		wp_set_current_user( 1 );

		$order_a       = WC_Helper_Order::create_order();
		$order_b       = WC_Helper_Order::create_order();
		$fulfillment_a = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $order_a->get_id() ) );
		$fulfillment_b = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $order_b->get_id() ) );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_a->get_id() . '/fulfillments/' . $fulfillment_a->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'id'           => $fulfillment_b->get_id(),
					'status'       => 'fulfilled',
					'is_fulfilled' => true,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( WP_Http::OK, $response->get_status(), 'The update targeted by the route must succeed.' );

		$other_reloaded = new Fulfillment( $fulfillment_b->get_id() );
		$this->assertSame(
			(string) $order_b->get_id(),
			$other_reloaded->get_entity_id(),
			'A body id must not redirect the update onto a different fulfillment row.'
		);
		$this->assertNotSame(
			'fulfilled',
			$other_reloaded->get_status(),
			'A body id must not change the other fulfillment status.'
		);
	}

	/**
	 * @testdox The v3 update route resolves the order from the URL and ignores a different order_id in the body.
	 */
	public function test_update_fulfillment_ignores_body_order_id(): void {
		wp_set_current_user( 1 );

		$order_a     = WC_Helper_Order::create_order();
		$order_b     = WC_Helper_Order::create_order();
		$fulfillment = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $order_a->get_id() ) );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_a->get_id() . '/fulfillments/' . $fulfillment->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'order_id'     => $order_b->get_id(),
					'status'       => 'fulfilled',
					'is_fulfilled' => true,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( WP_Http::OK, $response->get_status(), 'The update must resolve order_id from the URL, not from the body param.' );

		$reloaded = new Fulfillment( $fulfillment->get_id() );
		$this->assertSame(
			(string) $order_a->get_id(),
			$reloaded->get_entity_id(),
			'A different order_id in the body must not change which order the fulfillment belongs to.'
		);
	}

	/**
	 * @testdox The v3 update route ignores a nested props.id payload and never writes to a different fulfillment row.
	 */
	public function test_update_fulfillment_ignores_nested_props_id(): void {
		wp_set_current_user( 1 );

		$order_a       = WC_Helper_Order::create_order();
		$order_b       = WC_Helper_Order::create_order();
		$fulfillment_a = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $order_a->get_id() ) );
		$fulfillment_b = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $order_b->get_id() ) );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_a->get_id() . '/fulfillments/' . $fulfillment_a->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'props'        => array( 'id' => $fulfillment_b->get_id() ),
					'status'       => 'fulfilled',
					'is_fulfilled' => true,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( WP_Http::OK, $response->get_status(), 'The update targeted by the route must succeed.' );

		$other_reloaded = new Fulfillment( $fulfillment_b->get_id() );
		$this->assertSame(
			(string) $order_b->get_id(),
			$other_reloaded->get_entity_id(),
			'A nested props.id must not redirect the update onto a different fulfillment row.'
		);
		$this->assertNotSame(
			'fulfilled',
			$other_reloaded->get_status(),
			'A nested props.id must not change the other fulfillment status.'
		);
	}

	/**
	 * @testdox The v3 update route ignores a props_from_storage payload and does not reparent the fulfillment.
	 */
	public function test_update_fulfillment_ignores_props_from_storage_entity(): void {
		wp_set_current_user( 1 );

		$order_a     = WC_Helper_Order::create_order();
		$order_b     = WC_Helper_Order::create_order();
		$fulfillment = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $order_a->get_id() ) );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_a->get_id() . '/fulfillments/' . $fulfillment->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'props_from_storage' => array(
						'entity_id'   => (string) $order_b->get_id(),
						'entity_type' => WC_Order::class,
					),
					'status'             => 'fulfilled',
					'is_fulfilled'       => true,
					'meta_data'          => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( WP_Http::OK, $response->get_status(), 'The update must succeed so the re-pin is exercised.' );

		$reloaded = new Fulfillment( $fulfillment->get_id() );
		$this->assertSame(
			(string) $order_a->get_id(),
			$reloaded->get_entity_id(),
			'A props_from_storage payload must not reparent the fulfillment to another order.'
		);
	}

	/**
	 * @testdox The v3 update route ignores a props_from_storage id in the body and reports the routed fulfillment id everywhere.
	 */
	public function test_update_fulfillment_ignores_props_from_storage_id(): void {
		wp_set_current_user( 1 );

		$order_a           = WC_Helper_Order::create_order();
		$order_b           = WC_Helper_Order::create_order();
		$fulfillment_a     = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $order_a->get_id() ) );
		$other_fulfillment = FulfillmentsHelper::create_fulfillment( array( 'entity_id' => (string) $order_b->get_id() ) );

		$hook_id = null;
		add_action(
			'woocommerce_fulfillment_after_update',
			function ( $fulfillment ) use ( &$hook_id ) {
				$hook_id = $fulfillment->get_id();
			}
		);

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_a->get_id() . '/fulfillments/' . $fulfillment_a->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'props_from_storage' => array( 'id' => $other_fulfillment->get_id() ),
					'status'             => 'fulfilled',
					'is_fulfilled'       => true,
					'meta_data'          => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( WP_Http::OK, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame(
			$fulfillment_a->get_id(),
			$data['id'],
			'The response must report the routed fulfillment id, not an id supplied through props_from_storage.'
		);
		$this->assertSame(
			$fulfillment_a->get_id(),
			$hook_id,
			'The after_update hook must receive the routed fulfillment, not the id supplied through props_from_storage.'
		);

		$other_reloaded = new Fulfillment( $other_fulfillment->get_id() );
		$this->assertNotSame(
			'fulfilled',
			$other_reloaded->get_status(),
			'The other fulfillment must not be modified.'
		);
	}

	/**
	 * Test updating a fulfillment with an invalid order ID.
	 */
	public function test_update_fulfillment_invalid_order_id() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		// Update the fulfillment for the order with an invalid order ID.
		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/999999/fulfillments/' . $fulfillment_id );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'status'       => 'fulfilled',
					'is_fulfilled' => true,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => 'test_meta_key',
							'value' => 'test_meta_value',
						),
						array(
							'id'    => 0,
							'key'   => 'test_meta_key_2',
							'value' => 'test_meta_value_2',
						),
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
								array(
									'item_id' => 2,
									'qty'     => 3,
								),
							),
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );
		// Check the response. It should be an error saying that the order ID is invalid.
		$this->assertEquals( WP_Http::NOT_FOUND, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_order_invalid_id', $data['code'] );
		$this->assertEquals( 'Invalid order ID.', $data['message'] );
		$this->assertEquals( WP_Http::NOT_FOUND, $data['data']['status'] );

		// Clean up the test environment.
		wp_set_current_user( 0 );
	}

	/**
	 * Test updating a fulfillment with an invalid fulfillment ID.
	 */
	public function test_update_fulfillment_invalid_fulfillment_id() {
		// Get a previously created order.
		$order_id = self::$created_order_ids[0];

		// Update the fulfillment for the order with an invalid fulfillment ID.
		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id . '/fulfillments/999999' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'status'       => 'fulfilled',
					'is_fulfilled' => true,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => 'test_meta_key',
							'value' => 'test_meta_value',
						),
						array(
							'id'    => 0,
							'key'   => 'test_meta_key_2',
							'value' => 'test_meta_value_2',
						),
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' =>
								array(
									array(
										'item_id' => 1,
										'qty'     => 2,
									),
									array(
										'item_id' => 2,
										'qty'     => 3,
									),

								),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		// Check the response. It should be an error saying that the fulfillment ID is invalid.
		$this->assertEquals( WP_Http::BAD_REQUEST, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 0, $data['code'] );
		$this->assertEquals( 'Fulfillment not found.', $data['message'] );
		$this->assertEquals( WP_Http::BAD_REQUEST, $data['data']['status'] );

		// Clean up the test environment.
		wp_set_current_user( 0 );
	}

	/**
	 * Test updating a fulfillment without items.
	 */
	public function test_update_fulfillment_without_items() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		// Update the fulfillment for the order with an invalid fulfillment ID.
		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'status'       => 'fulfilled',
					'is_fulfilled' => true,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => 'test_meta_key',
							'value' => 'test_meta_value',
						),
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		// Check the response. It should be an error saying that a fulfillment should contain at least one item.
		$this->assertEquals( WP_Http::BAD_REQUEST, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 0, $data['code'] );
		$this->assertEquals( 'The fulfillment should contain at least one item.', $data['message'] );
		$this->assertEquals( WP_Http::BAD_REQUEST, $data['data']['status'] );

		// Clean up the test environment.
		wp_set_current_user( 0 );
	}

	/**
	 * Test updating a fulfillment with invalid items.
	 *
	 * @param array $items Invalid items to test.
	 *
	 * @dataProvider invalid_items_provider
	 */
	public function test_update_fulfillment_with_invalid_items( $items ) {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( 1 );

		// Update the fulfillment for the order with an invalid fulfillment ID.
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'status'       => 'fulfilled',
					'is_fulfilled' => true,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => $items,
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );
		// Check the response. It should be an error saying that the item quantity is invalid.
		$this->assertEquals( WP_Http::BAD_REQUEST, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 0, $data['code'] );
		$this->assertEquals( 'Invalid item.', $data['message'] );
		$this->assertEquals( WP_Http::BAD_REQUEST, $data['data']['status'] );
		// Clean up the test environment.
		wp_set_current_user( 0 );
	}

	/**
	 * Data provider for test_update_fulfillment_with_invalid_items.
	 *
	 * @return array
	 */
	public function invalid_items_provider() {
		return array(
			// Invalid item ID.
			array(
				array(
					array(
						'item_id' => 0,
						'qty'     => 2,
					),
					array(
						'item_id' => 2,
						'qty'     => 3,
					),
				),
			),
			// Invalid item quantity.
			array(
				array(
					array(
						'item_id' => 1,
						'qty'     => -2,
					),
					array(
						'item_id' => 2,
						'qty'     => 3,
					),
				),
			),
			// Invalid numeric format.
			array(
				array(
					array(
						'item_id' => '1',
						'qty'     => '2',
					),
					array(
						'item_id' => '2',
						'qty'     => '3',
					),
				),
			),
			// Invalid item format.
			array(
				array( 'invalid_item_format' ),
			),
		);
	}

	/**
	 * Test deleting a fulfillment for a regular user.
	 */
	public function test_delete_fulfillment_for_regular_user() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( self::$created_user_id );

		// Delete the fulfillment for the order.
		$request  = new WP_REST_Request( 'DELETE', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that a regular user cannot delete a fulfillment.
		$this->assertEquals( WP_Http::FORBIDDEN, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_cannot_delete', $data['code'] );
		$this->assertEquals( 'Sorry, you cannot delete resources.', $data['message'] );
		$this->assertEquals( WP_Http::FORBIDDEN, $data['data']['status'] );
	}

	/**
	 * Test deleting a fulfillment for an admin user.
	 */
	public function test_delete_fulfillment_for_admin_user() {
		// Use a dedicated order to avoid mutating shared state used by other tests.
		$order_id       = self::$created_order_ids[9];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( 1 );

		// Delete the fulfillment for the order.
		$request  = new WP_REST_Request( 'DELETE', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be ok.
		$this->assertEquals( WP_Http::OK, $response->get_status() );
	}

	/**
	 * Test deleting a fulfillment with an invalid order ID.
	 */
	public function test_delete_fulfillment_invalid_order_id() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( 1 );

		// Delete the fulfillment for the order with an invalid order ID.
		$request  = new WP_REST_Request( 'DELETE', '/wc/v3/orders/999999/fulfillments/' . $fulfillment_id );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the order ID is invalid.
		$this->assertEquals( WP_Http::NOT_FOUND, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_order_invalid_id', $data['code'] );
		$this->assertEquals( 'Invalid order ID.', $data['message'] );
		$this->assertEquals( WP_Http::NOT_FOUND, $data['data']['status'] );
	}

	/**
	 * Test deleting a fulfillment with an invalid fulfillment ID.
	 */
	public function test_delete_fulfillment_invalid_fulfillment_id() {
		// Get a previously created order.
		$order_id = self::$created_order_ids[0];

		wp_set_current_user( 1 );

		// Delete the fulfillment for the order with an invalid fulfillment ID.
		$request  = new WP_REST_Request( 'DELETE', '/wc/v3/orders/' . $order_id . '/fulfillments/999999' );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the fulfillment ID is invalid.
		$this->assertEquals( WP_Http::BAD_REQUEST, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 0, $data['code'] );
		$this->assertEquals( 'Fulfillment not found.', $data['message'] );
		$this->assertEquals( WP_Http::BAD_REQUEST, $data['data']['status'] );
	}

	/**
	 * Test deleting a fulfillment for a non-matching user.
	 */
	public function test_delete_fulfillment_invalid_user() {
		// Prepare the test environment.
		$current_user = wp_get_current_user();

		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( self::$created_user_id );

		// Delete the fulfillment for the order, with a different user.
		$request  = new WP_REST_Request( 'DELETE', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that a regular user cannot delete a fulfillment.
		$this->assertEquals( WP_Http::FORBIDDEN, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_cannot_delete', $data['code'] );
		$this->assertEquals( 'Sorry, you cannot delete resources.', $data['message'] );
		$this->assertEquals( WP_Http::FORBIDDEN, $data['data']['status'] );

		wp_set_current_user( $current_user->ID );
	}

	/**
	 * Test getting fulfillment meta data for a regular user.
	 */
	public function test_get_fulfillment_meta_data_for_regular_user() {
		// Set the current user to the non-admin customer who owns the order.
		$current_user = wp_get_current_user();
		wp_set_current_user( self::$created_user_id );

		$order_id       = self::$customer_order_id;
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		// Get the fulfillment meta data for the order.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id . '/metadata' );
		$response = $this->server->dispatch( $request );

		// Check the response.
		$this->assertEquals( WP_Http::OK, $response->get_status() );
		$this->assertEquals(
			array(
				array(
					'key'   => 'test_meta_key',
					'value' => 'test_meta_value',
				),
				array(
					'key'   => '_items',
					'value' =>
						array(
							array(
								'item_id' => 1,
								'qty'     => 2,
							),
							array(
								'item_id' => 2,
								'qty'     => 3,
							),
						),
				),
			),
			array_map(
				function ( $meta ) {
					unset( $meta['id'] );
					return $meta;
				},
				$response->get_data()
			)
		);

		// Clean up the test environment.
		wp_set_current_user( $current_user->ID );
	}

	/**
	 * Test getting fulfillment meta data for an admin user.
	 */
	public function test_get_fulfillment_meta_data_for_admin_user() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( 1 );

		// Get the fulfillment meta data for the order.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id . '/metadata' );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be ok.
		$this->assertEquals( WP_Http::OK, $response->get_status() );
		$this->assertEquals(
			array(
				array(
					'key'   => 'test_meta_key',
					'value' => 'test_meta_value',
				),
				array(
					'key'   => '_items',
					'value' => array(
						array(
							'item_id' => 1,
							'qty'     => 2,
						),
						array(
							'item_id' => 2,
							'qty'     => 3,
						),
					),
				),
			),
			array_map(
				function ( $meta ) {
					unset( $meta['id'] );
					return $meta;
				},
				$response->get_data()
			)
		);
	}

	/**
	 * Test getting fulfillment meta data with an invalid order ID.
	 */
	public function test_get_fulfillment_meta_data_invalid_order_id() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( 1 );

		// Get the fulfillment meta data for the order with an invalid order ID.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/999999/fulfillments/' . $fulfillment_id . '/metadata' );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the order ID is invalid.
		$this->assertEquals( WP_Http::NOT_FOUND, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_order_invalid_id', $data['code'] );
		$this->assertEquals( 'Invalid order ID.', $data['message'] );
		$this->assertEquals( WP_Http::NOT_FOUND, $data['data']['status'] );
	}

	/**
	 * Test getting fulfillment meta data with an invalid fulfillment ID.
	 */
	public function test_get_fulfillment_meta_data_invalid_fulfillment_id() {
		// Get a previously created order.
		$order_id = self::$created_order_ids[0];

		wp_set_current_user( 1 );

		// Get the fulfillment meta data for the order with an invalid fulfillment ID.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id . '/fulfillments/999999/metadata' );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the fulfillment ID is invalid.
		$this->assertEquals( WP_Http::BAD_REQUEST, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 0, $data['code'] );
		$this->assertEquals( 'Fulfillment not found.', $data['message'] );
		$this->assertEquals( WP_Http::BAD_REQUEST, $data['data']['status'] );
	}

	/**
	 * Test getting fulfillment meta data for a non-matching user.
	 */
	public function test_get_fulfillment_meta_data_invalid_user() {
		// Prepare the test environment.
		$current_user = wp_get_current_user();

		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( self::$created_user_id );

		// Get the fulfillment meta data for the order, with a different user.
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id . '/metadata' );
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that a regular user cannot view a fulfillment.
		$this->assertEquals( WP_Http::FORBIDDEN, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_cannot_view', $data['code'] );
		$this->assertEquals( 'Sorry, you cannot view resources.', $data['message'] );
		$this->assertEquals( WP_Http::FORBIDDEN, $data['data']['status'] );

		wp_set_current_user( $current_user->ID );
	}

	/**
	 * Test updating fulfillment meta data for a regular user.
	 */
	public function test_update_fulfillment_meta_data_for_regular_user() {
		$order_id       = self::$created_order_ids[1];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][1];

		// Update the fulfillment meta data for the order.
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id . '/metadata' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'meta_data' => array(
						array(
							array(
								'id'    => 0,
								'key'   => 'test_meta_key',
								'value' => 'test_meta_value_updated',
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that a regular user cannot update a fulfillment.
		$this->assertEquals( WP_Http::UNAUTHORIZED, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'rest_forbidden', $data['code'] );
		$this->assertEquals( 'Sorry, you are not allowed to do that.', $data['message'] );
		$this->assertEquals( WP_Http::UNAUTHORIZED, $data['data']['status'] );
	}

	/**
	 * Test updating fulfillment meta data for an admin user.
	 */
	public function test_update_fulfillment_meta_data_for_admin_user() {
		$order_id       = self::$created_order_ids[2];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][2];

		wp_set_current_user( 1 );

		// Update the fulfillment meta data for the order.
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id . '/metadata' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'meta_data' => array(
						array(
							'id'    => 0,
							'key'   => 'test_meta_key',
							'value' => 'test_meta_value_updated',
						),
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 2,
								),
								array(
									'item_id' => 2,
									'qty'     => 3,
								),
							),
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be ok.
		$this->assertEquals( WP_Http::OK, $response->get_status() );
		$this->assertEquals(
			array(
				array(
					'key'   => 'test_meta_key',
					'value' => 'test_meta_value_updated',
				),
				array(
					'key'   => '_items',
					'value' => array(
						array(
							'item_id' => 1,
							'qty'     => 2,
						),
						array(
							'item_id' => 2,
							'qty'     => 3,
						),
					),
				),
			),
			array_map(
				function ( $meta ) {
					unset( $meta['id'] );
					return $meta;
				},
				$response->get_data()
			)
		);

		// Clean up the test environment.
		wp_set_current_user( 0 );
	}

	/**
	 * Test updating fulfillment meta data with an invalid order ID.
	 */
	public function test_update_fulfillment_meta_data_invalid_order_id() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( 1 );

		// Update the fulfillment meta data for the order with an invalid order ID.
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/999999/fulfillments/' . $fulfillment_id . '/metadata' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'meta_data' => array(
						array(
							array(
								'id'    => 0,
								'key'   => 'test_meta_key',
								'value' => 'test_meta_value_updated',
							),
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the order ID is invalid.
		$this->assertEquals( WP_Http::NOT_FOUND, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_order_invalid_id', $data['code'] );
		$this->assertEquals( 'Invalid order ID.', $data['message'] );
		$this->assertEquals( WP_Http::NOT_FOUND, $data['data']['status'] );

		// Clean up the test environment.
		wp_set_current_user( 0 );
	}

	/**
	 * Test updating fulfillment meta data with an invalid fulfillment ID.
	 */
	public function test_update_fulfillment_meta_data_invalid_fulfillment_id() {
		// Get a previously created order.
		$order_id = self::$created_order_ids[0];

		wp_set_current_user( 1 );

		// Update the fulfillment meta data for the order with an invalid fulfillment ID.
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id . '/fulfillments/999999/metadata' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'meta_data' => array(
						array(
							array(
								'id'    => 0,
								'key'   => 'test_meta_key',
								'value' => 'test_meta_value_updated',
							),
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the fulfillment ID is invalid.
		$this->assertEquals( WP_Http::BAD_REQUEST, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 0, $data['code'] );
		$this->assertEquals( 'Fulfillment not found.', $data['message'] );
		$this->assertEquals( WP_Http::BAD_REQUEST, $data['data']['status'] );

		// Clean up the test environment.
		wp_set_current_user( 0 );
	}

	/**
	 * Test updating fulfillment meta data for a non-matching user.
	 */
	public function test_update_fulfillment_meta_data_invalid_user() {
		// Prepare the test environment.
		$current_user = wp_get_current_user();

		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( self::$created_user_id );

		// Update the fulfillment meta data for the order, with a different user.
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id . '/metadata' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'meta_data' => array(
						array(
							array(
								'id'    => 0,
								'key'   => 'test_meta_key',
								'value' => 'test_meta_value_updated',
							),
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that a regular user cannot update a fulfillment.
		$this->assertEquals( WP_Http::FORBIDDEN, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'rest_forbidden', $data['code'] );
		$this->assertEquals( 'Sorry, you are not allowed to do that.', $data['message'] );
		$this->assertEquals( WP_Http::FORBIDDEN, $data['data']['status'] );

		// Clean up the test environment.
		wp_set_current_user( $current_user->ID );
	}

	/**
	 * Test deleting fulfillment meta data for a regular user.
	 */
	public function test_delete_fulfillment_meta_data_for_regular_user() {
		$order_id       = self::$created_order_ids[4];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][4];

		// Delete the fulfillment meta data for the order.
		$request = new WP_REST_Request( 'DELETE', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id . '/metadata' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'meta_key' => 'test_meta_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				),
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that a regular user cannot delete a fulfillment.
		$this->assertEquals( WP_Http::UNAUTHORIZED, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_cannot_delete', $data['code'] );
		$this->assertEquals( 'Sorry, you cannot delete resources.', $data['message'] );
		$this->assertEquals( WP_Http::UNAUTHORIZED, $data['data']['status'] );
	}

	/**
	 * Test deleting fulfillment meta data for an admin user.
	 */
	public function test_delete_fulfillment_meta_data_for_admin_user() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( 1 );

		// Delete the fulfillment meta data for the order.
		$request = new WP_REST_Request( 'DELETE', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id . '/metadata' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'meta_key' => 'test_meta_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				),
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be ok.
		$this->assertEquals( WP_Http::OK, $response->get_status() );
		// Clean up the test environment.
		wp_set_current_user( 0 );
	}

	/**
	 * Test deleting fulfillment meta data with an invalid order ID.
	 */
	public function test_delete_fulfillment_meta_data_invalid_order_id() {
		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( 1 );

		// Delete the fulfillment meta data for the order with an invalid order ID.
		$request = new WP_REST_Request( 'DELETE', '/wc/v3/orders/999999/fulfillments/' . $fulfillment_id . '/metadata' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'meta_key' => 'test_meta_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				),
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the order ID is invalid.
		$this->assertEquals( WP_Http::NOT_FOUND, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_order_invalid_id', $data['code'] );
		$this->assertEquals( 'Invalid order ID.', $data['message'] );
		$this->assertEquals( WP_Http::NOT_FOUND, $data['data']['status'] );
		// Clean up the test environment.
		wp_set_current_user( 0 );
	}

	/**
	 * Test deleting fulfillment meta data with an invalid fulfillment ID.
	 */
	public function test_delete_fulfillment_meta_data_invalid_fulfillment_id() {
		// Get a previously created order.
		$order_id = self::$created_order_ids[0];

		wp_set_current_user( 1 );

		// Delete the fulfillment meta data for the order with an invalid fulfillment ID.
		$request = new WP_REST_Request( 'DELETE', '/wc/v3/orders/' . $order_id . '/fulfillments/999999/metadata' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'meta_key' => 'test_meta_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				),
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that the fulfillment ID is invalid.
		$this->assertEquals( WP_Http::BAD_REQUEST, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 0, $data['code'] );
		$this->assertEquals( 'Fulfillment not found.', $data['message'] );
		$this->assertEquals( WP_Http::BAD_REQUEST, $data['data']['status'] );
		// Clean up the test environment.
		wp_set_current_user( 0 );
	}

	/**
	 * Test deleting fulfillment meta data for a non-matching user.
	 */
	public function test_delete_fulfillment_meta_data_invalid_user() {
		// Prepare the test environment.
		$current_user = wp_get_current_user();

		$order_id       = self::$created_order_ids[0];
		$fulfillment_id = self::$created_fulfillment_ids[ $order_id ][0];

		wp_set_current_user( self::$created_user_id );

		// Delete the fulfillment meta data for the order, with a different user.
		$request = new WP_REST_Request( 'DELETE', '/wc/v3/orders/' . $order_id . '/fulfillments/' . $fulfillment_id . '/metadata' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'meta_key' => 'test_meta_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				),
			)
		);
		$response = $this->server->dispatch( $request );

		// Check the response. It should be an error saying that a regular user cannot delete a fulfillment.
		$this->assertEquals( WP_Http::FORBIDDEN, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'woocommerce_rest_cannot_delete', $data['code'] );
		$this->assertEquals( 'Sorry, you cannot delete resources.', $data['message'] );
		$this->assertEquals( WP_Http::FORBIDDEN, $data['data']['status'] );

		wp_set_current_user( $current_user->ID );
	}

	/**
	 * @testdox maybe_track_tracking_added method exists on the controller.
	 */
	public function test_maybe_track_tracking_added_method_exists(): void {
		$reflection = new \ReflectionClass( OrderFulfillmentsRestController::class );
		$this->assertTrue(
			$reflection->hasMethod( 'maybe_track_tracking_added' ),
			'maybe_track_tracking_added method should exist on OrderFulfillmentsRestController'
		);

		$method = $reflection->getMethod( 'maybe_track_tracking_added' );
		$this->assertTrue( $method->isPrivate(), 'maybe_track_tracking_added should be private' );
	}

	/**
	 * @testdox check_request_source returns fulfillments_modal when UI header is present.
	 */
	public function test_check_request_source_returns_modal_for_ui_header(): void {
		$reflection = new \ReflectionClass( OrderFulfillmentsRestController::class );
		$method     = $reflection->getMethod( 'check_request_source' );
		$method->setAccessible( true );

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/1/fulfillments' );
		$request->set_header( 'X-WC-Fulfillments-UI', 'true' );

		$result = $method->invoke( $this->controller, $request );
		$this->assertSame( 'fulfillments_modal', $result );
	}

	/**
	 * @testdox check_request_source returns api when no UI header is present.
	 */
	public function test_check_request_source_returns_api_without_ui_header(): void {
		$reflection = new \ReflectionClass( OrderFulfillmentsRestController::class );
		$method     = $reflection->getMethod( 'check_request_source' );
		$method->setAccessible( true );

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/1/fulfillments' );

		$result = $method->invoke( $this->controller, $request );
		$this->assertSame( 'api', $result );
	}

	/**
	 * @testdox Creating a fulfillment with tracking info succeeds and includes tracking metadata.
	 */
	public function test_create_fulfillment_with_tracking_info_succeeds(): void {
		$order = WC_Helper_Order::create_order( get_current_user_id() );
		$this->assertInstanceOf( WC_Order::class, $order );

		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/fulfillments' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'entity_type'  => WC_Order::class,
					'entity_id'    => '' . $order->get_id(),
					'status'       => 'fulfilled',
					'is_fulfilled' => true,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 1,
								),
							),
						),
						array(
							'id'    => 0,
							'key'   => '_tracking_number',
							'value' => '1Z999AA10123456784',
						),
						array(
							'id'    => 0,
							'key'   => '_shipment_provider',
							'value' => 'ups',
						),
						array(
							'id'    => 0,
							'key'   => '_tracking_url',
							'value' => 'https://www.ups.com/track?tracknum=1Z999AA10123456784',
						),
						array(
							'id'    => 0,
							'key'   => '_shipping_option',
							'value' => 'tracking-number',
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertEquals( WP_Http::CREATED, $response->get_status() );
		$fulfillment = $response->get_data();
		$this->assertIsArray( $fulfillment );
		$this->assertArrayHasKey( 'id', $fulfillment );

		$meta_keys = array_column( $fulfillment['meta_data'], 'key' );
		$this->assertContains( '_tracking_number', $meta_keys, 'Fulfillment should have tracking number metadata' );
		$this->assertContains( '_shipment_provider', $meta_keys, 'Fulfillment should have shipping provider metadata' );
		$this->assertContains( '_tracking_url', $meta_keys, 'Fulfillment should have tracking URL metadata' );

		wp_set_current_user( 0 );
	}

	/**
	 * @testdox Creating a fulfillment without tracking info succeeds without tracking metadata.
	 */
	public function test_create_fulfillment_without_tracking_info_succeeds(): void {
		$order = WC_Helper_Order::create_order( get_current_user_id() );
		$this->assertInstanceOf( WC_Order::class, $order );

		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/fulfillments' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'entity_type'  => WC_Order::class,
					'entity_id'    => '' . $order->get_id(),
					'status'       => 'unfulfilled',
					'is_fulfilled' => false,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 1,
								),
							),
						),
						array(
							'id'    => 0,
							'key'   => '_shipping_option',
							'value' => 'no-info',
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertEquals( WP_Http::CREATED, $response->get_status() );
		$fulfillment = $response->get_data();
		$this->assertIsArray( $fulfillment );
		$this->assertArrayHasKey( 'id', $fulfillment );

		$meta_keys = array_column( $fulfillment['meta_data'], 'key' );
		$this->assertNotContains( '_tracking_number', $meta_keys, 'Fulfillment without tracking should not have tracking number metadata' );

		wp_set_current_user( 0 );
	}

	/**
	 * @testdox Should accept customer_note in update request and forward sanitized value to notification hook.
	 */
	public function test_update_fulfillment_with_customer_note_fires_notification_with_sanitized_note(): void {
		$order = WC_Helper_Order::create_order( get_current_user_id() );
		$this->assertInstanceOf( WC_Order::class, $order );

		$fulfillment = FulfillmentsHelper::create_fulfillment(
			array(
				'entity_type'  => WC_Order::class,
				'entity_id'    => $order->get_id(),
				'status'       => 'fulfilled',
				'is_fulfilled' => true,
			)
		);

		$captured_note = null;
		$callback      = function ( $order_id, $fulfillment_obj, $order_obj, $customer_note ) use ( &$captured_note ) {
			unset( $order_id, $fulfillment_obj, $order_obj );
			$captured_note = $customer_note;
		};
		add_action( 'woocommerce_fulfillment_updated_notification', $callback, 10, 4 );

		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() . '/fulfillments/' . $fulfillment->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'status'          => 'fulfilled',
					'is_fulfilled'    => true,
					'notify_customer' => true,
					'customer_note'   => "Hello customer!\n<script>alert('xss')</script>",
					'meta_data'       => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 1,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals( WP_Http::OK, $response->get_status(), 'Update with customer_note should succeed' );
		$this->assertNotNull( $captured_note, 'Notification hook should have been fired with customer_note' );
		$this->assertStringNotContainsString( '<script>', $captured_note, 'Script tags should be stripped by wp_kses_post' );
		$this->assertStringContainsString( 'Hello customer!', $captured_note, 'Legitimate note text should be preserved' );

		remove_action( 'woocommerce_fulfillment_updated_notification', $callback, 10 );
		wp_set_current_user( 0 );
	}

	/**
	 * @testdox Should preserve safe HTML (links, bold, italic) in customer_note.
	 */
	public function test_update_fulfillment_preserves_safe_html_in_customer_note(): void {
		$order = WC_Helper_Order::create_order( get_current_user_id() );
		$this->assertInstanceOf( WC_Order::class, $order );

		$fulfillment = FulfillmentsHelper::create_fulfillment(
			array(
				'entity_type'  => WC_Order::class,
				'entity_id'    => $order->get_id(),
				'status'       => 'fulfilled',
				'is_fulfilled' => true,
			)
		);

		$captured_note = null;
		$callback      = function ( $order_id, $fulfillment_obj, $order_obj, $customer_note ) use ( &$captured_note ) {
			unset( $order_id, $fulfillment_obj, $order_obj );
			$captured_note = $customer_note;
		};
		add_action( 'woocommerce_fulfillment_updated_notification', $callback, 10, 4 );

		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() . '/fulfillments/' . $fulfillment->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'status'          => 'fulfilled',
					'is_fulfilled'    => true,
					'notify_customer' => true,
					'customer_note'   => 'Please <strong>call us</strong> at <a href="https://example.com">our site</a>.',
					'meta_data'       => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 1,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals( WP_Http::OK, $response->get_status(), 'Update with HTML customer_note should succeed' );
		$this->assertNotNull( $captured_note, 'Notification hook should have been fired with customer_note' );
		$this->assertStringContainsString( '<strong>call us</strong>', $captured_note, 'Safe bold markup should be preserved' );
		$this->assertStringContainsString( '<a href="https://example.com">our site</a>', $captured_note, 'Safe link markup should be preserved' );

		remove_action( 'woocommerce_fulfillment_updated_notification', $callback, 10 );
		wp_set_current_user( 0 );
	}

	/**
	 * @testdox Should fire notification with empty customer_note when parameter is omitted.
	 */
	public function test_update_fulfillment_without_customer_note_fires_notification_with_empty_note(): void {
		$order = WC_Helper_Order::create_order( get_current_user_id() );
		$this->assertInstanceOf( WC_Order::class, $order );

		$fulfillment = FulfillmentsHelper::create_fulfillment(
			array(
				'entity_type'  => WC_Order::class,
				'entity_id'    => $order->get_id(),
				'status'       => 'fulfilled',
				'is_fulfilled' => true,
			)
		);

		$captured_note = null;
		$callback      = function ( $order_id, $fulfillment_obj, $order_obj, $customer_note ) use ( &$captured_note ) {
			unset( $order_id, $fulfillment_obj, $order_obj );
			$captured_note = $customer_note;
		};
		add_action( 'woocommerce_fulfillment_updated_notification', $callback, 10, 4 );

		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() . '/fulfillments/' . $fulfillment->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'status'          => 'fulfilled',
					'is_fulfilled'    => true,
					'notify_customer' => true,
					'meta_data'       => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 1,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals( WP_Http::OK, $response->get_status(), 'Update without customer_note should succeed' );
		$this->assertNotNull( $captured_note, 'Notification hook should have been fired' );
		$this->assertSame( '', $captured_note, 'Customer note should be empty when not provided' );

		remove_action( 'woocommerce_fulfillment_updated_notification', $callback, 10 );
		wp_set_current_user( 0 );
	}

	/**
	 * @testdox Should not fire notification hook when notify_customer is false even with customer_note.
	 */
	public function test_update_fulfillment_with_note_but_no_notification_does_not_fire_hook(): void {
		$order = WC_Helper_Order::create_order( get_current_user_id() );
		$this->assertInstanceOf( WC_Order::class, $order );

		$fulfillment = FulfillmentsHelper::create_fulfillment(
			array(
				'entity_type'  => WC_Order::class,
				'entity_id'    => $order->get_id(),
				'status'       => 'fulfilled',
				'is_fulfilled' => true,
			)
		);

		$hook_fired = false;
		$callback   = function () use ( &$hook_fired ) {
			$hook_fired = true;
		};
		add_action( 'woocommerce_fulfillment_updated_notification', $callback );

		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() . '/fulfillments/' . $fulfillment->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'status'          => 'fulfilled',
					'is_fulfilled'    => true,
					'notify_customer' => false,
					'customer_note'   => 'This should not be sent',
					'meta_data'       => array(
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 1,
								),
							),
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals( WP_Http::OK, $response->get_status(), 'Update should succeed' );
		$this->assertFalse( $hook_fired, 'Notification hook should not fire when notify_customer is false' );

		remove_action( 'woocommerce_fulfillment_updated_notification', $callback );
		wp_set_current_user( 0 );
	}

	/**
	 * A `_date_fulfilled` value supplied via meta_data on create must be routed
	 * through the UTC normalization contract (set_date_fulfilled), and the
	 * response must surface it as ISO 8601 with a 'Z' suffix.
	 */
	public function test_create_fulfillment_normalizes_date_fulfilled_meta_to_utc() {
		$original_timezone = get_option( 'timezone_string' );
		$original_offset   = get_option( 'gmt_offset' );

		update_option( 'timezone_string', 'America/Los_Angeles' );
		update_option( 'gmt_offset', '' );

		$date_fulfilled = $this->dispatch_create_with_date_fulfilled_meta( '2025-01-15 10:30:00' );

		update_option( 'timezone_string', $original_timezone );
		update_option( 'gmt_offset', $original_offset );

		// Bare MySQL string is treated as site-local (LA, UTC-8 in January) and
		// surfaced as ISO 8601 with explicit 'Z'.
		$this->assertSame( '2025-01-15T18:30:00Z', $date_fulfilled );
	}

	/**
	 * Dispatches a create-fulfillment REST request with a `_date_fulfilled` meta
	 * value and returns the value the API surfaces back for that key.
	 *
	 * @param string $date_fulfilled Value to send in `meta_data['_date_fulfilled']`.
	 * @return string|null
	 */
	private function dispatch_create_with_date_fulfilled_meta( string $date_fulfilled ): ?string {
		$order = WC_Helper_Order::create_order( get_current_user_id() );

		// Use is_fulfilled=false so the data store does not unconditionally overwrite
		// date_fulfilled with current_time() during create; this isolates the test to
		// the meta-data normalization path under test.
		wp_set_current_user( 1 );
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/fulfillments' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'entity_type'  => WC_Order::class,
					'entity_id'    => '' . $order->get_id(),
					'status'       => 'unfulfilled',
					'is_fulfilled' => false,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => '_date_fulfilled',
							'value' => $date_fulfilled,
						),
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 1,
								),
							),
						),
					),
				)
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( WP_Http::CREATED, $response->get_status() );

		$data = $response->get_data();
		$this->assertIsArray( $data );
		wp_set_current_user( 0 );

		foreach ( $data['meta_data'] as $meta ) {
			if ( '_date_fulfilled' === $meta['key'] ) {
				return $meta['value'];
			}
		}
		return null;
	}

	/**
	 * The /metadata endpoints must format `_date_fulfilled` as ISO 8601 with 'Z'
	 * suffix instead of leaking the raw 'Y-m-d H:i:s' UTC storage form.
	 */
	public function test_get_fulfillment_meta_formats_date_fulfilled_as_iso8601() {
		$order = WC_Helper_Order::create_order( get_current_user_id() );

		wp_set_current_user( 1 );

		// Use is_fulfilled=false so the data store does not overwrite the
		// _date_fulfilled meta value with current_time() during create.
		$create = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $order->get_id() . '/fulfillments' );
		$create->set_header( 'content-type', 'application/json' );
		$create->set_body(
			wp_json_encode(
				array(
					'entity_type'  => WC_Order::class,
					'entity_id'    => '' . $order->get_id(),
					'status'       => 'unfulfilled',
					'is_fulfilled' => false,
					'meta_data'    => array(
						array(
							'id'    => 0,
							'key'   => '_date_fulfilled',
							'value' => '2025-01-15T10:30:00Z',
						),
						array(
							'id'    => 0,
							'key'   => '_items',
							'value' => array(
								array(
									'item_id' => 1,
									'qty'     => 1,
								),
							),
						),
					),
				)
			)
		);
		$create_response = $this->server->dispatch( $create );
		$this->assertEquals( WP_Http::CREATED, $create_response->get_status() );
		$fulfillment_id = $create_response->get_data()['id'];

		$get          = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() . '/fulfillments/' . $fulfillment_id . '/metadata' );
		$get_response = $this->server->dispatch( $get );
		$this->assertEquals( WP_Http::OK, $get_response->get_status() );

		$get_meta = null;
		foreach ( $get_response->get_data() as $meta ) {
			if ( '_date_fulfilled' === $meta['key'] ) {
				$get_meta = $meta['value'];
				break;
			}
		}
		$this->assertSame( '2025-01-15T10:30:00Z', $get_meta );

		wp_set_current_user( 0 );
	}
}
