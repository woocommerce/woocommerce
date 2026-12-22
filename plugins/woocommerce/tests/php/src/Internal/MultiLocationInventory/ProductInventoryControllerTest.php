<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\Locations\Location;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationDataStore;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryService;
use WC_Unit_Test_Case;

/**
 * Tests for multi-location inventory feature registration and controller wiring.
 */
class ProductInventoryControllerTest extends WC_Unit_Test_Case {

	/**
	 * Set up fixtures shared by all tests in this class.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$locations_controller = wc_get_container()->get( LocationsController::class );
		// Registers the 'location' data store filter.
		$locations_controller->register();
		// DDL must run outside the per-test transaction.
		$locations_controller->create_tables();
		wc_get_container()->get( ProductInventoryController::class )->create_tables();
	}

	/**
	 * @testdox Deleting a location deletes its stock rows and keeps other locations' rows.
	 */
	public function test_deleting_location_deletes_its_stock_rows(): void {
		$service = wc_get_container()->get( ProductInventoryService::class );

		$deleted = new Location();
		$deleted->set_name( 'Closing shop' );
		$deleted->set_capabilities( array( LocationCapability::POS ) );
		$deleted->save();
		$deleted_id = $deleted->get_id();

		$kept = new Location();
		$kept->set_name( 'Staying shop' );
		$kept->set_capabilities( array( LocationCapability::POS ) );
		$kept->save();

		$service->set_stock( 42, $deleted_id, 5.0 );
		$service->set_stock( 42, $kept->get_id(), 7.0 );

		$deleted->delete();

		$this->assertEquals( 0.0, $service->get_stock( 42, $deleted_id ), 'Stock for the deleted location must be removed.' );
		$this->assertEquals( 7.0, $service->get_stock( 42, $kept->get_id() ), 'Stock for other locations must stay.' );
	}

	/**
	 * @testdox A failed stock delete keeps the location and its stock, so the delete can be retried.
	 */
	public function test_failed_stock_delete_keeps_the_location(): void {
		global $wpdb;
		$service  = wc_get_container()->get( ProductInventoryService::class );
		$location = new Location();
		$location->set_name( 'Closing shop' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->save();
		$id = $location->get_id();
		$service->set_stock( 42, $id, 5.0 );

		$table    = $wpdb->prefix . 'wc_product_inventory';
		$break    = function ( $query ) use ( $table ) {
			$is_stock_delete = 0 === stripos( ltrim( $query ), 'DELETE' ) && false !== strpos( $query, $table );
			return $is_stock_delete ? 'DELETE FROM missing_table_for_test' : $query;
		};
		$caught   = null;
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', $break );
		try {
			$location->delete();
		} catch ( \Exception $e ) {
			$caught = $e;
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppress );
		}

		$this->assertNotNull( $caught, 'delete() must throw when the stock rows cannot be deleted.' );
		$this->assertSame( $id, $location->get_id() );
		$this->assertTrue( ( new LocationDataStore() )->location_exists( $id ), 'The location must be restored.' );
		$this->assertEquals( 5.0, $service->get_stock( 42, $id ) );

		$location->delete();

		$this->assertFalse( ( new LocationDataStore() )->location_exists( $id ), 'A second delete must work.' );
		$this->assertEquals( 0.0, $service->get_stock( 42, $id ) );
	}

	/**
	 * @testdox Permanently deleting a product deletes its stock rows and its variations' rows; trashing keeps them.
	 */
	public function test_deleting_product_deletes_its_stock_rows(): void {
		$service  = wc_get_container()->get( ProductInventoryService::class );
		$location = new Location();
		$location->set_name( 'Shop' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->save();
		$location_id = $location->get_id();

		$simple       = \WC_Helper_Product::create_simple_product();
		$variable     = \WC_Helper_Product::create_variation_product();
		$variation_id = $variable->get_children()[0];
		$kept         = \WC_Helper_Product::create_simple_product();
		$simple_id    = $simple->get_id();

		$service->set_stock( $simple_id, $location_id, 5.0 );
		$service->set_stock( $variation_id, $location_id, 3.0 );
		$service->set_stock( $kept->get_id(), $location_id, 7.0 );

		$simple->delete();
		$this->assertEquals( 5.0, $service->get_stock( $simple_id, $location_id ), 'A trashed product can be restored, so its stock must stay.' );

		wc_get_product( $simple_id )->delete( true );
		$variable->delete( true );

		$this->assertEquals( 0.0, $service->get_stock( $simple_id, $location_id ), 'Stock for the deleted product must be removed.' );
		$this->assertEquals( 0.0, $service->get_stock( $variation_id, $location_id ), 'Stock for a deleted variable product\'s variation must be removed.' );
		$this->assertEquals( 7.0, $service->get_stock( $kept->get_id(), $location_id ), 'Stock for other products must stay.' );
	}

	/**
	 * @testdox multi_location_inventory feature is registered, non-experimental, and off by default.
	 */
	public function test_feature_is_registered_non_experimental_and_off_by_default(): void {
		$controller = wc_get_container()->get( FeaturesController::class );
		$definition = $controller->get_feature_definition( 'multi_location_inventory' );

		$this->assertIsArray( $definition, 'Feature definition should be registered.' );
		$this->assertFalse( (bool) $definition['is_experimental'], 'Feature must not be experimental.' );
		$this->assertTrue( (bool) $definition['disable_ui'], 'Feature must hide its Features-screen UI.' );
		$this->assertFalse( $controller->feature_is_enabled( 'multi_location_inventory' ), 'Feature must be off by default.' );
	}

	/**
	 * @testdox create_tables() creates wc_product_inventory with one row per product and location.
	 */
	public function test_create_tables_creates_table_with_unique_product_location(): void {
		global $wpdb;

		$controller = wc_get_container()->get( ProductInventoryController::class );
		$controller->create_tables();

		$this->assertTrue( $controller->tables_exist() );

		$table      = $controller->get_table_name();
		$create_sql = $wpdb->get_var( "SHOW CREATE TABLE {$table}", 1 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
		$this->assertStringContainsString( 'UNIQUE KEY `product_location` (`product_id`,`location_id`)', $create_sql );
		$this->assertStringNotContainsString( '`variation_id`', $create_sql, 'Stock is keyed by the id that manages it, as in wc_reserved_stock.' );
		$this->assertStringContainsString( '`low_stock_amount` decimal(19,6) DEFAULT NULL', $create_sql );
	}

	/**
	 * @testdox create_tables() adds a column that is missing from an existing table.
	 *
	 * @ddlInTransaction The test is about dbDelta adding a column; it writes no rows before the ALTER.
	 */
	public function test_create_tables_adds_missing_column_to_existing_table(): void {
		global $wpdb;

		$controller = wc_get_container()->get( ProductInventoryController::class );
		$controller->create_tables();
		$table = $controller->get_table_name();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Trusted table name; the test needs a table from before the column existed.
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN low_stock_amount" );
		$this->assertEmpty( $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE 'low_stock_amount'" ) );

		$controller->create_tables();

		$this->assertCount( 1, $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE 'low_stock_amount'" ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	/**
	 * @testdox It registers multi_location_inventory as a location consumer.
	 */
	public function test_registers_as_location_consumer(): void {
		$controller = wc_get_container()->get( ProductInventoryController::class );
		$ids        = $controller->register_as_location_consumer( array() );
		$this->assertContains( 'multi_location_inventory', $ids );
	}

	/**
	 * @testdox Enabling this feature installs the inventory table (latch set).
	 */
	public function test_on_feature_enabled_changed_installs_for_this_feature(): void {
		$controller = wc_get_container()->get( ProductInventoryController::class );
		delete_option( ProductInventoryController::TABLES_CREATED_OPTION );
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'yes' );

		// Idempotent explicit call (post-bootstrap the option write above also auto-fires this).
		$controller->on_feature_enabled_changed( 'multi_location_inventory', true );

		$this->assertEquals( 'yes', get_option( ProductInventoryController::TABLES_CREATED_OPTION ) );
	}

	/**
	 * @testdox on_feature_enabled_changed ignores unrelated features.
	 */
	public function test_on_feature_enabled_changed_ignores_other_features(): void {
		$controller = wc_get_container()->get( ProductInventoryController::class );
		delete_option( ProductInventoryController::TABLES_CREATED_OPTION );
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'no' );

		$controller->on_feature_enabled_changed( 'some_other_feature', true );

		$this->assertFalse( (bool) get_option( ProductInventoryController::TABLES_CREATED_OPTION ) );
	}
}
