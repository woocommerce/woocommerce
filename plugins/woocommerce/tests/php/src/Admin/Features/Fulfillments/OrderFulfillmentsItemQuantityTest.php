<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\Features\Fulfillments;

use Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment;
use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentOrderLock;
use Automattic\WooCommerce\Admin\Features\Fulfillments\OrderFulfillmentsRestController;
use Automattic\WooCommerce\Tests\Admin\Features\Fulfillments\Helpers\FulfillmentsHelper;
use WC_Helper_Order;
use WC_Order;
use WC_REST_Unit_Test_Case;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Tests that the fulfillments REST API only accepts items the order still has left to fulfill.
 */
class OrderFulfillmentsItemQuantityTest extends WC_REST_Unit_Test_Case {

	/**
	 * Each test registers its own controller's routes.
	 *
	 * @var bool
	 */
	protected static $reuse_rest_server = false;

	/**
	 * Order with 4 of one product.
	 *
	 * @var WC_Order
	 */
	private WC_Order $order;

	/**
	 * Line item ID of the product.
	 *
	 * @var int
	 */
	private int $item_id;

	/**
	 * Create the fulfillments tables.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		FulfillmentsHelper::create_tables();
	}

	/**
	 * Set up an order and the routes.
	 */
	public function setUp(): void {
		parent::setUp();
		FulfillmentsHelper::enable_fulfillments();
		( new OrderFulfillmentsRestController() )->register_routes();
		wp_set_current_user( 1 );

		$this->order   = WC_Helper_Order::create_order();
		$this->item_id = (int) current( $this->order->get_items() )->get_id();
	}

	/**
	 * @testdox Creating a fulfillment accepts up to what is left and rejects more.
	 * @dataProvider create_provider
	 *
	 * @param float[] $existing Quantities of the order's other fulfillments.
	 * @param int     $refunded Refunded quantity.
	 * @param float[] $rows     Quantities to send, one row each.
	 * @param int     $expected Expected HTTP status.
	 */
	public function test_create( array $existing, int $refunded, array $rows, int $expected ): void {
		foreach ( $existing as $qty ) {
			$this->store_fulfillment( $qty );
		}
		$this->refund( $refunded );

		$response = $this->send( 'POST', '', $this->rows( ...$rows ) );

		$this->assertSame( $expected, $response->get_status() );
		$this->assertCount( count( $existing ) + ( 201 === $expected ? 1 : 0 ), $this->stored_fulfillments() );
	}

	/**
	 * Cases for test_create(). The order has 4 of the product.
	 *
	 * @return array<string, array>
	 */
	public function create_provider(): array {
		return array(
			'everything'                     => array( array(), 0, array( 4 ), 201 ),
			'more than ordered'              => array( array(), 0, array( 5 ), 400 ),
			'the rest'                       => array( array( 3 ), 0, array( 1 ), 201 ),
			'more than the rest'             => array( array( 3 ), 0, array( 2 ), 400 ),
			'nothing left'                   => array( array( 4 ), 0, array( 1 ), 400 ),
			'same item twice, together fits' => array( array(), 0, array( 2, 2 ), 201 ),
			'same item twice, together over' => array( array(), 0, array( 3, 3 ), 400 ),
			'what is left after a refund'    => array( array(), 1, array( 3 ), 201 ),
			'refunded'                       => array( array(), 1, array( 4 ), 400 ),
			'refunded and fulfilled'         => array( array( 2 ), 1, array( 2 ), 400 ),
			'tiny quantity over the limit'   => array( array( 4 ), 0, array( 0.001 ), 400 ),
			'fractions that add up exactly'  => array( array( 3.7, 0.1, 0.1 ), 0, array( 0.1 ), 201 ),
		);
	}

	/**
	 * @testdox Sending the same create request again does not fulfill the items twice.
	 */
	public function test_retried_create_is_rejected(): void {
		$this->assertSame( 201, $this->send( 'POST', '', $this->rows( 4 ) )->get_status() );

		$response = $this->send( 'POST', '', $this->rows( 4 ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_fulfillment_error', $response->get_data()['code'] );
		$this->assertCount( 1, $this->stored_fulfillments() );
	}

	/**
	 * @testdox skip_quantity_check accepts more than is left, but never an item that is not on the order.
	 * @dataProvider skip_provider
	 *
	 * @param string $method   HTTP method.
	 * @param string $path     Path after the fulfillment ID.
	 * @param mixed  $skip     Value of skip_quantity_check.
	 * @param bool   $on_order Whether the item is on the order.
	 * @param int    $expected Expected HTTP status.
	 */
	public function test_skip_quantity_check( string $method, string $path, $skip, bool $on_order, int $expected ): void {
		$fulfillment = $this->store_fulfillment( 4 );
		$path        = 'POST' === $method ? '' : '/' . $fulfillment->get_id() . $path;
		$items       = $this->rows( 5 );
		if ( ! $on_order ) {
			$items[0]['item_id'] = 99999999;
		}

		$response = $this->send( $method, $path, $items, false, array( 'skip_quantity_check' => $skip ) );

		$this->assertSame( $expected, $response->get_status() );
		$quantities = array_map(
			function ( $stored ) {
				return $stored->get_item_count();
			},
			$this->stored_fulfillments()
		);
		sort( $quantities );
		$after_success = 'POST' === $method ? array( 4, 5 ) : array( 5 );
		$this->assertEquals( 400 === $expected ? array( 4 ) : $after_success, $quantities );
	}

	/**
	 * Cases for test_skip_quantity_check(). The order's 4 are already fulfilled.
	 *
	 * @return array<string, array>
	 */
	public function skip_provider(): array {
		$cases = array();
		foreach ( $this->write_provider() as $name => list( $method, $path ) ) {
			$cases[ "$name, on" ]                = array( $method, $path, true, true, 'POST' === $method ? 201 : 200 );
			$cases[ "$name, off as a string" ]   = array( $method, $path, 'false', true, 400 );
			$cases[ "$name, item not on order" ] = array( $method, $path, true, false, 400 );
		}
		return $cases;
	}

	/**
	 * @testdox The items of a deleted fulfillment can be fulfilled again.
	 */
	public function test_deleted_fulfillment_frees_its_items(): void {
		$this->store_fulfillment( 4 )->delete();

		$this->assertSame( 201, $this->send( 'POST', '', $this->rows( 4 ) )->get_status() );
	}

	/**
	 * @testdox An item that is not on the order is rejected.
	 * @dataProvider write_provider
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path after the fulfillment ID.
	 */
	public function test_item_of_another_order_is_rejected( string $method, string $path ): void {
		$fulfillment   = $this->store_fulfillment( 1 );
		$other_item_id = (int) current( WC_Helper_Order::create_order()->get_items() )->get_id();
		$path          = 'POST' === $method ? '' : '/' . $fulfillment->get_id() . $path;

		$rejected = array( array( $other_item_id, 1 ), array( 99999999, 1 ), array( $other_item_id, 0.0000001 ) );

		foreach ( $rejected as list( $item_id, $qty ) ) {
			$items    = array(
				array(
					'item_id' => $item_id,
					'qty'     => $qty,
				),
			);
			$response = $this->send( $method, $path, $items );
			$this->assertSame( 400, $response->get_status() );
		}
		$this->assertCount( 1, $this->stored_fulfillments() );
		$this->assertEquals( $this->rows( 1 ), ( new Fulfillment( $fulfillment->get_id() ) )->get_items() );
	}

	/**
	 * @testdox Splitting a fractional quantity over rows does not count as an increase.
	 */
	public function test_split_fraction_is_not_an_increase(): void {
		$fulfillment = $this->store_fulfillment( 0.3 );
		$this->store_fulfillment( 4 );

		$response = $this->send( 'PUT', '/' . $fulfillment->get_id(), $this->rows( 0.1, 0.2 ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * @testdox Updating a fulfillment only limits quantities that go up, on both endpoints.
	 * @dataProvider update_provider
	 *
	 * @param string $path     Path after the fulfillment ID.
	 * @param int    $other    Quantity of another fulfillment, 0 for none.
	 * @param int    $refunded Refunded quantity.
	 * @param int    $qty      Quantity to send for a fulfillment that has 3.
	 * @param int    $expected Expected HTTP status.
	 */
	public function test_update( string $path, int $other, int $refunded, int $qty, int $expected ): void {
		$fulfillment = $this->store_fulfillment( 3 );
		if ( $other ) {
			$this->store_fulfillment( $other );
		}
		$this->refund( $refunded );

		$response = $this->send( 'PUT', '/' . $fulfillment->get_id() . $path, $this->rows( $qty ) );

		$this->assertSame( $expected, $response->get_status() );
		$stored = new Fulfillment( $fulfillment->get_id() );
		$this->assertEquals( 200 === $expected ? $qty : 3, $stored->get_item_count() );
	}

	/**
	 * Cases for test_update(). The order has 4 of the product.
	 *
	 * @return array<string, array>
	 */
	public function update_provider(): array {
		$cases = array();
		foreach ( array( '', '/metadata' ) as $path ) {
			$cases[ "up to what is left $path" ]     = array( $path, 0, 0, 4, 200 );
			$cases[ "more than what is left $path" ] = array( $path, 1, 0, 4, 400 );
			$cases[ "unchanged after refund $path" ] = array( $path, 0, 3, 3, 200 );
			$cases[ "lower after refund $path" ]     = array( $path, 0, 3, 2, 200 );
			$cases[ "higher after refund $path" ]    = array( $path, 0, 1, 4, 400 );
		}
		return $cases;
	}

	/**
	 * @testdox A request is told to try again while another one is changing the order.
	 * @dataProvider write_provider
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path after the fulfillment ID.
	 */
	public function test_locked_order_returns_conflict( string $method, string $path ): void {
		$path        = 'POST' === $method ? '' : '/' . $this->store_fulfillment( 1 )->get_id() . $path;
		$retry_delay = new \ReflectionProperty( FulfillmentOrderLock::class, 'retry_delay' );
		$retry_delay->setAccessible( true );
		$original = $retry_delay->getValue();
		$retry_delay->setValue( null, 0 );
		$lock = FulfillmentOrderLock::acquire( $this->order->get_id() );

		try {
			$response = $this->send( $method, $path, $this->rows( 2 ) );
		} finally {
			FulfillmentOrderLock::release( $lock );
			$retry_delay->setValue( null, $original );
		}

		$this->assertSame( 409, $response->get_status() );
		$this->assertContains( $this->send( $method, $path, $this->rows( 2 ) )->get_status(), array( 200, 201 ) );
	}

	/**
	 * @testdox The order is locked during the save and free again for the notification.
	 */
	public function test_lock_is_released_before_the_notification(): void {
		$locked = array();
		add_filter(
			'woocommerce_fulfillment_before_create',
			function ( $fulfillment ) use ( &$locked ) {
				$locked['save'] = $this->is_locked();
				return $fulfillment;
			}
		);
		add_action(
			'woocommerce_fulfillment_created_notification',
			function () use ( &$locked ) {
				$locked['notification'] = $this->is_locked();
			},
			1
		);

		$response = $this->send( 'POST', '', $this->rows( 1 ), true );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			array(
				'save'         => true,
				'notification' => false,
			),
			$locked
		);
	}

	/**
	 * @testdox A callback that throws during the save leaves no lock behind.
	 * @dataProvider write_provider
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path after the fulfillment ID.
	 * @param string $hook   Filter that throws.
	 */
	public function test_lock_is_released_when_a_callback_throws( string $method, string $path, string $hook ): void {
		$fulfillment = $this->store_fulfillment( 1 );
		$locked      = false;
		add_filter(
			$hook,
			function () use ( &$locked ) {
				$locked = $this->is_locked();
				throw new \RuntimeException( 'Callback failed.' );
			}
		);

		$path     = 'POST' === $method ? '' : '/' . $fulfillment->get_id() . $path;
		$response = $this->send( $method, $path, $this->rows( 2 ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertTrue( $locked );
		$this->assertFalse( $this->is_locked() );
	}

	/**
	 * Requests that save items.
	 *
	 * @return array<string, array>
	 */
	public function write_provider(): array {
		return array(
			'create'          => array( 'POST', '', 'woocommerce_fulfillment_before_create' ),
			'update'          => array( 'PUT', '', 'woocommerce_fulfillment_before_update' ),
			'update metadata' => array( 'PUT', '/metadata', 'woocommerce_fulfillment_before_update' ),
		);
	}

	/**
	 * Build item rows for the order's product.
	 *
	 * @param float ...$quantities Quantity of each row.
	 * @return array<int, array>
	 */
	private function rows( float ...$quantities ): array {
		return array_map(
			function ( $qty ) {
				return array(
					'item_id' => $this->item_id,
					'qty'     => $qty,
				);
			},
			$quantities
		);
	}

	/**
	 * Save a fulfilled fulfillment without the REST API.
	 *
	 * @param float $qty Quantity.
	 * @return Fulfillment
	 */
	private function store_fulfillment( float $qty ): Fulfillment {
		return FulfillmentsHelper::create_fulfillment(
			array(
				'entity_id'    => (string) $this->order->get_id(),
				'status'       => 'fulfilled',
				'is_fulfilled' => true,
			),
			array( '_items' => $this->rows( $qty ) )
		);
	}

	/**
	 * Refund some of the product.
	 *
	 * @param int $qty Quantity, 0 for no refund.
	 */
	private function refund( int $qty ): void {
		if ( 0 === $qty ) {
			return;
		}
		$refund = wc_create_refund(
			array(
				'order_id'   => $this->order->get_id(),
				'amount'     => 10 * $qty,
				'line_items' => array(
					$this->item_id => array(
						'qty'          => $qty,
						'refund_total' => 10 * $qty,
					),
				),
			)
		);
		$this->assertNotWPError( $refund );
	}

	/**
	 * Send a write request.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path after the collection.
	 * @param array  $items  Item rows.
	 * @param bool   $notify Whether to notify the customer.
	 * @param array  $extra  More body params.
	 * @return WP_REST_Response
	 */
	private function send( string $method, string $path, array $items, bool $notify = false, array $extra = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/wc/v3/orders/' . $this->order->get_id() . '/fulfillments' . $path );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				$extra + array(
					'status'          => 'fulfilled',
					'is_fulfilled'    => true,
					'notify_customer' => $notify,
					'meta_data'       => array(
						array(
							'key'   => '_items',
							'value' => $items,
						),
					),
				)
			)
		);
		return $this->server->dispatch( $request );
	}

	/**
	 * Read the order's fulfillments.
	 *
	 * @return Fulfillment[]
	 */
	private function stored_fulfillments(): array {
		return \WC_Data_Store::load( 'order-fulfillment' )->read_fulfillments( WC_Order::class, (string) $this->order->get_id() );
	}

	/**
	 * Whether the order's fulfillments are locked.
	 *
	 * @return bool
	 */
	private function is_locked(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE option_name = %s", 'woocommerce_fulfillment_order_lock_' . $this->order->get_id() ) );
	}
}
