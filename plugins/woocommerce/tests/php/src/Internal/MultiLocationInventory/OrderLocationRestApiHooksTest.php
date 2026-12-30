<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Locations\Location;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\OrderLocationRestApiHooks;
use Automattic\WooCommerce\Internal\MultiLocationInventory\PosLocationSeeder;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryController;
use Automattic\WooCommerce\Internal\Orders\PointOfSaleOrderUtil;
use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_REST_Unit_Test_Case;

/**
 * Tests for the location field in order REST requests.
 */
class OrderLocationRestApiHooksTest extends WC_REST_Unit_Test_Case {
	use HPOSToggleTrait;

	/**
	 * Default POS location id.
	 *
	 * @var int
	 */
	private $location_id;

	/**
	 * HPOS state at setUp, restored in tearDown.
	 *
	 * @var bool
	 */
	private $hpos_state;

	/**
	 * REST fields registered at setUp, restored in tearDown. The REST server registers more fields while the
	 * feature is on, such as location_stock on products, and later tests must not see them.
	 *
	 * @var array
	 */
	private $rest_fields;

	/**
	 * Create the tables outside the per-test transaction.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		wc_get_container()->get( LocationsController::class )->register();
		wc_get_container()->get( ProductInventoryController::class )->create_tables();
	}

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->hpos_state  = OrderUtil::custom_orders_table_usage_is_enabled();
		$this->rest_fields = $GLOBALS['wp_rest_additional_fields'] ?? array();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'yes' );
		wc_get_container()->get( PosLocationSeeder::class )->maybe_seed();
		$this->location_id = wc_get_container()->get( LocationsController::class )->get_default_location_id( LocationCapability::POS );

		// The field may not have been registered at bootstrap, when the feature was off.
		$this->unregister_field();
		wc_get_container()->get( OrderLocationRestApiHooks::class )->register_field();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		try {
			$GLOBALS['wp_rest_additional_fields'] = $this->rest_fields;
			$this->toggle_cot_feature_and_usage( $this->hpos_state );
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox A requested location is saved on the order with its name, and shown in the response.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos Whether orders are stored in the HPOS tables.
	 */
	public function test_requested_location_is_saved( bool $hpos ): void {
		$this->toggle_cot_feature_and_usage( $hpos );
		$location = $this->create_location( 'Market stall', array( LocationCapability::POS ) );

		$response = $this->do_rest_post_request( 'orders', array( 'location' => $location->get_id() ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( $location->get_id(), $response->get_data()['location'] );
		$order = wc_get_order( $response->get_data()['id'] );
		$this->assertSame( $location->get_id(), (int) $order->get_meta( OrderLocationRestApiHooks::LOCATION_ID_META_KEY ) );
		$this->assertSame( 'Market stall', $order->get_meta( OrderLocationRestApiHooks::LOCATION_NAME_META_KEY ) );
	}

	/**
	 * @testdox A POS order that doesn't send a location gets the default POS location.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos Whether orders are stored in the HPOS tables.
	 */
	public function test_pos_order_gets_default_location( bool $hpos ): void {
		$this->toggle_cot_feature_and_usage( $hpos );

		$response = $this->do_rest_post_request( 'orders', array( 'created_via' => PointOfSaleOrderUtil::CREATED_VIA ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( $this->location_id, $response->get_data()['location'] );
		$order = wc_get_order( $response->get_data()['id'] );
		$this->assertSame( ( new Location( $this->location_id ) )->get_name(), $order->get_meta( OrderLocationRestApiHooks::LOCATION_NAME_META_KEY ) );
	}

	/**
	 * @testdox An order that isn't from POS and doesn't send a location gets none.
	 */
	public function test_other_order_gets_no_location(): void {
		$response = $this->do_rest_post_request( 'orders', array() );

		$this->assertSame( 201, $response->get_status() );
		$this->assertNull( $response->get_data()['location'] );
		$this->assertSame( '', wc_get_order( $response->get_data()['id'] )->get_meta( OrderLocationRestApiHooks::LOCATION_ID_META_KEY ) );
	}

	/**
	 * @testdox The location is on the order when the status set in the same request triggers stock reduction.
	 */
	public function test_location_is_saved_before_status_hooks(): void {
		$seen   = null;
		$record = function ( $order_id ) use ( &$seen ) {
			$seen = wc_get_order( $order_id )->get_meta( OrderLocationRestApiHooks::LOCATION_ID_META_KEY );
		};
		add_action( 'woocommerce_order_status_processing', $record );

		$this->do_rest_post_request(
			'orders',
			array(
				'created_via' => PointOfSaleOrderUtil::CREATED_VIA,
				'status'      => 'processing',
			)
		);

		remove_action( 'woocommerce_order_status_processing', $record );
		$this->assertSame( $this->location_id, (int) $seen );
	}

	/**
	 * @testdox A location that doesn't exist is refused and no order is created.
	 */
	public function test_missing_location_is_refused(): void {
		$before = $this->count_orders();

		$response = $this->do_rest_post_request( 'orders', array( 'location' => 999999 ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_location', $response->get_data()['code'] );
		$this->assertSame( $before, $this->count_orders() );
	}

	/**
	 * @testdox A location without the POS capability is accepted, because the location is where the stock comes from.
	 */
	public function test_location_without_pos_capability_is_accepted(): void {
		$warehouse = $this->create_location( 'Warehouse', array() );

		$response = $this->do_rest_post_request( 'orders', array( 'location' => $warehouse->get_id() ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( $warehouse->get_id(), $response->get_data()['location'] );
	}

	/**
	 * @testdox When the requested location can't be read, the request fails with a server error and no order is created.
	 */
	public function test_failed_read_is_a_server_error(): void {
		global $wpdb;
		$before = $this->count_orders();
		$break  = function ( $query ) use ( $wpdb ) {
			return false !== strpos( $query, $wpdb->prefix . 'wc_location_capabilities' ) ? 'SELECT * FROM table_that_does_not_exist' : $query;
		};
		add_filter( 'query', $break );

		$response = $this->do_rest_post_request( 'orders', array( 'location' => $this->location_id ) );

		remove_filter( 'query', $break );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_location_read_failed', $response->get_data()['code'] );
		$this->assertSame( $before, $this->count_orders() );
	}

	/**
	 * @testdox A POS order is still created, without a location, when there is no default POS location.
	 */
	public function test_pos_order_without_default_location(): void {
		update_option( LocationsController::DEFAULT_LOCATIONS_OPTION, array() );

		$response = $this->do_rest_post_request( 'orders', array( 'created_via' => PointOfSaleOrderUtil::CREATED_VIA ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertNull( $response->get_data()['location'] );
	}

	/**
	 * @testdox The location can change until the order's stock is reduced, and after that only the same value is accepted.
	 */
	public function test_location_cannot_change_after_stock_is_reduced(): void {
		$other    = $this->create_location( 'Market stall', array( LocationCapability::POS ) );
		$order_id = $this->do_rest_post_request( 'orders', array( 'location' => $this->location_id ) )->get_data()['id'];

		$changed = $this->do_rest_put_request( 'orders/' . $order_id, array( 'location' => $other->get_id() ) );
		$this->assertSame( 200, $changed->get_status() );
		$this->assertSame( $other->get_id(), $changed->get_data()['location'] );

		$order = wc_get_order( $order_id );
		$order->set_order_stock_reduced( true );
		$order->save();

		$refused = $this->do_rest_put_request( 'orders/' . $order_id, array( 'location' => $this->location_id ) );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'woocommerce_rest_location_cannot_change', $refused->get_data()['code'] );

		$same = $this->do_rest_put_request( 'orders/' . $order_id, array( 'location' => $other->get_id() ) );
		$this->assertSame( 200, $same->get_status() );
		$this->assertSame( $other->get_id(), (int) wc_get_order( $order_id )->get_meta( OrderLocationRestApiHooks::LOCATION_ID_META_KEY ) );
	}

	/**
	 * @testdox Updating a POS order that has no location doesn't add the default.
	 */
	public function test_update_does_not_add_default_location(): void {
		$order = wc_create_order( array( 'created_via' => PointOfSaleOrderUtil::CREATED_VIA ) );

		$response = $this->do_rest_put_request( 'orders/' . $order->get_id(), array( 'customer_note' => 'Gift wrap' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $response->get_data()['location'] );
	}

	/**
	 * @testdox With the feature off, there is no field in responses or the schema, and a sent location is ignored.
	 */
	public function test_feature_off(): void {
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'no' );
		$this->unregister_field();
		wc_get_container()->get( OrderLocationRestApiHooks::class )->register_field();

		$response = $this->do_rest_post_request(
			'orders',
			array(
				'location'    => $this->location_id,
				'created_via' => PointOfSaleOrderUtil::CREATED_VIA,
			)
		);
		$schema   = $this->do_rest_request( 'orders', 'OPTIONS' )->get_data()['schema'];

		$this->assertSame( 201, $response->get_status() );
		$this->assertArrayNotHasKey( 'location', $response->get_data() );
		$this->assertArrayNotHasKey( 'location', $schema['properties'] );
		$this->assertSame( '', wc_get_order( $response->get_data()['id'] )->get_meta( OrderLocationRestApiHooks::LOCATION_ID_META_KEY ) );
	}

	/**
	 * @testdox The schema describes the field as a nullable integer.
	 */
	public function test_schema(): void {
		$schema = $this->do_rest_request( 'orders', 'OPTIONS' )->get_data()['schema'];

		$this->assertSame( array( 'integer', 'null' ), $schema['properties']['location']['type'] );
		$this->assertArrayNotHasKey( 'readonly', $schema['properties']['location'] );
	}

	/**
	 * @testdox Reading the field in an order list runs no more queries for more orders.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $hpos Whether orders are stored in the HPOS tables.
	 */
	public function test_list_queries_do_not_grow_with_orders( bool $hpos ): void {
		$this->toggle_cot_feature_and_usage( $hpos );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->do_rest_post_request( 'orders', array( 'location' => $this->location_id ) );
		}

		$this->assertSame( $this->count_field_queries( 2 ), $this->count_field_queries( 6 ) );
	}

	/**
	 * Count the queries that the field runs during an order list request, with empty caches.
	 *
	 * @param int $per_page Page size.
	 */
	private function count_field_queries( int $per_page ): int {
		wp_cache_flush();
		$count   = 0;
		$capture = function ( $query ) use ( &$count ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- Finds the queries the SUT runs.
			if ( false !== strpos( wp_debug_backtrace_summary(), 'MultiLocationInventory\\OrderLocationRestApiHooks->' ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $capture );
		try {
			$this->do_rest_get_request( 'orders', array( 'per_page' => $per_page ) );
		} finally {
			remove_filter( 'query', $capture );
		}
		return $count;
	}

	/**
	 * Create a location.
	 *
	 * @param string   $name         Name.
	 * @param string[] $capabilities Capabilities.
	 */
	private function create_location( string $name, array $capabilities ): Location {
		$location = new Location();
		$location->set_name( $name );
		$location->set_capabilities( $capabilities );
		$location->save();
		return $location;
	}

	/**
	 * Count all orders.
	 */
	private function count_orders(): int {
		return count(
			wc_get_orders(
				array(
					'limit'  => -1,
					'return' => 'ids',
					'status' => array_merge( array_keys( wc_get_order_statuses() ), array( 'checkout-draft' ) ),
				)
			)
		);
	}

	/**
	 * Remove the field, which register_rest_field() keeps in a global for the whole run.
	 */
	private function unregister_field(): void {
		global $wp_rest_additional_fields;
		unset( $wp_rest_additional_fields['shop_order'][ OrderLocationRestApiHooks::FIELD_NAME ] );
	}
}
