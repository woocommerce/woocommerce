<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\Locations\Location;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationDataStore;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\PosLocationSeeder;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryService;
use Automattic\WooCommerce\Internal\Utilities\DatabaseUtil;
use WC_Unit_Test_Case;

/**
 * Tests for ProductInventoryController.
 */
class ProductInventoryControllerTest extends WC_Unit_Test_Case {

	private const FEATURE_OPTION = 'woocommerce_feature_multi_location_inventory_enabled';
	private const LOCK_OPTION    = 'woocommerce_multi_location_inventory_installing';

	/**
	 * The System Under Test.
	 *
	 * @var ProductInventoryController
	 */
	private $sut;

	/**
	 * Set up fixtures shared by all tests in this class.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		// DDL must run outside the per-test transaction.
		wc_get_container()->get( ProductInventoryController::class )->create_tables();
	}

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = wc_get_container()->get( ProductInventoryController::class );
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
	 * @testdox Turning the feature on installs the tables and seeds the default POS location.
	 */
	public function test_turning_feature_on_installs_and_seeds(): void {
		update_option( self::FEATURE_OPTION, 'yes' );

		$this->assertTrue( $this->sut->tables_exist() );
		$this->assertSame( 'yes', get_option( ProductInventoryController::TABLES_CREATED_OPTION ) );
		$this->assertGreaterThan( 0, wc_get_container()->get( LocationsController::class )->get_default_location_id( LocationCapability::POS ) );
	}

	/**
	 * @testdox Nothing is installed when the feature is off, or when another feature is turned on.
	 */
	public function test_does_not_install_when_feature_is_off(): void {
		$this->sut->maybe_install();
		$this->sut->on_feature_enabled_changed( 'multi_location_inventory', false );
		$this->sut->on_feature_enabled_changed( 'some_other_feature', true );

		$this->assertFalse( get_option( ProductInventoryController::TABLES_CREATED_OPTION ) );
	}

	/**
	 * @testdox A WooCommerce update applies the schema again, but does not seed again.
	 */
	public function test_update_reapplies_schema_without_seeding(): void {
		update_option( self::FEATURE_OPTION, 'yes' );
		$seeder = $this->createMock( PosLocationSeeder::class );
		$seeder->expects( $this->never() )->method( 'maybe_seed' );
		$locations = $this->createMock( LocationsController::class );
		$locations->method( 'get_table_names' )->willReturn( array() );
		$locations->expects( $this->once() )->method( 'create_tables' );
		$sut = new ProductInventoryController();
		$sut->init( $locations, $seeder, wc_get_container()->get( DatabaseUtil::class ) );
		remove_all_actions( 'woocommerce_installed' );
		$sut->register();

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Defined in WC_Install::install().
		do_action( 'woocommerce_installed' );
	}

	/**
	 * @testdox An admin page load installs only when the feature is on and not installed yet.
	 * @testWith ["yes", false, 1]
	 *           ["yes", "yes", 0]
	 *           ["no", false, 0]
	 *
	 * @param string       $feature   Feature option value.
	 * @param string|false $installed Installed option value, or false when it is not set.
	 * @param int          $expected  How many times the location is seeded.
	 */
	public function test_admin_page_load_finishes_install( string $feature, $installed, int $expected ): void {
		update_option( self::FEATURE_OPTION, $feature );
		delete_option( ProductInventoryController::TABLES_CREATED_OPTION );
		if ( $installed ) {
			update_option( ProductInventoryController::TABLES_CREATED_OPTION, $installed );
		}
		$seeder = $this->createMock( PosLocationSeeder::class );
		$seeder->expects( $this->exactly( $expected ) )->method( 'maybe_seed' );
		$sut = new ProductInventoryController();
		$sut->init( wc_get_container()->get( LocationsController::class ), $seeder, wc_get_container()->get( DatabaseUtil::class ) );

		$sut->maybe_finish_install();
	}

	/**
	 * @testdox When seeding fails with a PHP error, the option is not set, so a later call tries again.
	 */
	public function test_failed_seed_is_retried(): void {
		update_option( self::FEATURE_OPTION, 'yes' );
		delete_option( ProductInventoryController::TABLES_CREATED_OPTION );
		$seeder = $this->createMock( PosLocationSeeder::class );
		$seeder->method( 'maybe_seed' )->willThrowException( new \TypeError( 'Broken callback.' ) );
		$sut = new ProductInventoryController();
		$sut->init( wc_get_container()->get( LocationsController::class ), $seeder, wc_get_container()->get( DatabaseUtil::class ) );

		$sut->maybe_install();

		$this->assertFalse( get_option( ProductInventoryController::TABLES_CREATED_OPTION ) );
		$this->assertNull( $this->get_lock(), 'A failed install must release the lock.' );
	}

	/**
	 * @testdox Only one request installs at a time, and a lock that was never released expires.
	 * @testWith [0, 0]
	 *           [3600, 1]
	 *
	 * @param int $lock_age Age in seconds of the lock that another request holds.
	 * @param int $expected How many times the location is seeded.
	 */
	public function test_install_respects_lock( int $lock_age, int $expected ): void {
		update_option( self::FEATURE_OPTION, 'yes' );
		delete_option( ProductInventoryController::TABLES_CREATED_OPTION );
		$other_lock = (string) ( time() - $lock_age );
		add_option( self::LOCK_OPTION, $other_lock );
		$seeder = $this->createMock( PosLocationSeeder::class );
		$seeder->expects( $this->exactly( $expected ) )->method( 'maybe_seed' );
		$sut = new ProductInventoryController();
		$sut->init( wc_get_container()->get( LocationsController::class ), $seeder, wc_get_container()->get( DatabaseUtil::class ) );

		$sut->maybe_install();

		$this->assertSame( $expected ? null : $other_lock, $this->get_lock(), 'Only the request that holds the lock may release it.' );
	}

	/**
	 * Read the install lock from the database, or null when there is none.
	 */
	private function get_lock(): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) );
	}

	/**
	 * @testdox When a table is not created, nothing is seeded and the option is not set, so a later call tries again.
	 */
	public function test_failed_table_creation_is_retried(): void {
		update_option( self::FEATURE_OPTION, 'yes' );
		delete_option( ProductInventoryController::TABLES_CREATED_OPTION );
		$locations = $this->createMock( LocationsController::class );
		$locations->method( 'get_table_names' )->willReturn( array( 'missing_table_for_test' ) );
		$seeder = $this->createMock( PosLocationSeeder::class );
		$seeder->expects( $this->never() )->method( 'maybe_seed' );
		$sut = new ProductInventoryController();
		$sut->init( $locations, $seeder, wc_get_container()->get( DatabaseUtil::class ) );

		$sut->maybe_install();

		$this->assertFalse( get_option( ProductInventoryController::TABLES_CREATED_OPTION ) );
	}

	/**
	 * @testdox WC_Install::get_tables() lists the feature tables, so uninstall drops them without the controller loaded.
	 */
	public function test_uninstall_table_list_includes_feature_tables(): void {
		$this->assertSame( array(), array_diff( $this->sut->get_table_names(), \WC_Install::get_tables() ) );
	}

	/**
	 * @testdox Deleting a location without stock deletes its rows and keeps other locations' rows.
	 */
	public function test_deleting_location_without_stock_deletes_its_rows(): void {
		$service = wc_get_container()->get( ProductInventoryService::class );

		$deleted    = $this->create_location();
		$deleted_id = $deleted->get_id();
		$kept_id    = $this->create_location()->get_id();

		$service->set_stock( 42, $deleted_id, 0.0 );
		$service->set_low_stock_amount( 42, $deleted_id, 2.0 );
		$service->set_stock( 42, $kept_id, 7.0 );

		$deleted->delete();

		$this->assertFalse( ( new LocationDataStore() )->location_exists( $deleted_id ) );
		$this->assertSame( 0, $this->count_stock_rows( $deleted_id ), 'Rows for the deleted location must be removed.' );
		$this->assertEquals( 7.0, $service->get_stock( 42, $kept_id ), 'Stock for other locations must stay.' );
	}

	/**
	 * @testdox A location with stock of $quantity cannot be deleted, and nothing is removed.
	 *
	 * @testWith [5.0]
	 *           [-3.0]
	 *
	 * @param float $quantity Stock at the location.
	 */
	public function test_location_with_stock_cannot_be_deleted( float $quantity ): void {
		$service  = wc_get_container()->get( ProductInventoryService::class );
		$location = $this->create_location();
		$id       = $location->get_id();
		$service->set_stock( 42, $id, 0.0 );
		$service->set_stock( 43, $id, $quantity );

		$caught = null;
		try {
			$location->delete();
		} catch ( \Exception $e ) {
			$caught = $e;
		}

		$this->assertNotNull( $caught, 'delete() must throw when the location has stock.' );
		$this->assertStringContainsString( 'still has stock', $caught->getMessage() );
		$this->assertSame( $id, $location->get_id() );
		$this->assertSame( array( LocationCapability::POS ), ( new Location( $id ) )->get_capabilities(), 'The location must be kept.' );
		$this->assertSame( 2, $this->count_stock_rows( $id ), 'Every stock row must be kept.' );
		$this->assertEquals( $quantity, $service->get_stock( 43, $id ) );
	}

	/**
	 * @testdox A location is kept when its stock cannot be checked.
	 */
	public function test_failed_stock_check_keeps_the_location(): void {
		$this->assert_failed_query_keeps_the_location( 'SELECT' );
	}

	/**
	 * @testdox A failed stock delete keeps the location and its rows, so the delete can be retried.
	 */
	public function test_failed_stock_delete_keeps_the_location(): void {
		$location = $this->assert_failed_query_keeps_the_location( 'DELETE' );
		$id       = $location->get_id();

		$location->delete();

		$this->assertFalse( ( new LocationDataStore() )->location_exists( $id ), 'A second delete must work.' );
		$this->assertSame( 0, $this->count_stock_rows( $id ) );
	}

	/**
	 * @testdox Permanently deleting a product deletes its stock rows and its variations' rows; trashing keeps them.
	 */
	public function test_deleting_product_deletes_its_stock_rows(): void {
		$service     = wc_get_container()->get( ProductInventoryService::class );
		$location    = $this->create_location();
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
	 * @testdox create_tables() creates wc_product_inventory with one row per product and location.
	 */
	public function test_create_tables_creates_table_with_unique_product_location(): void {
		global $wpdb;

		$table      = $this->sut->get_table_name();
		$create_sql = $wpdb->get_var( "SHOW CREATE TABLE {$table}", 1 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name.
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

		$table = $this->sut->get_table_name();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Trusted table name; the test needs a table from before the column existed.
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN low_stock_amount" );
		$this->assertEmpty( $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE 'low_stock_amount'" ) );

		$this->sut->create_tables();

		$this->assertCount( 1, $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE 'low_stock_amount'" ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	/**
	 * Create and save a location.
	 */
	private function create_location(): Location {
		$location = new Location();
		$location->set_name( 'Shop' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->save();
		return $location;
	}

	/**
	 * Delete a location while one type of query on the stock table fails, and assert that nothing is deleted.
	 *
	 * @param string $verb SELECT or DELETE.
	 * @return Location The location that was kept.
	 */
	private function assert_failed_query_keeps_the_location( string $verb ): Location {
		global $wpdb;
		$location = $this->create_location();
		$id       = $location->get_id();
		wc_get_container()->get( ProductInventoryService::class )->set_stock( 42, $id, 0.0 );

		$table    = $wpdb->prefix . 'wc_product_inventory';
		$break    = function ( $query ) use ( $verb, $table ) {
			$is_match = 0 === stripos( ltrim( $query ), $verb ) && false !== strpos( $query, $table );
			return $is_match ? "{$verb} broken_query_for_test" : $query;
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

		$this->assertNotNull( $caught, "delete() must throw when the {$verb} fails." );
		$this->assertSame( $id, $location->get_id() );
		$this->assertTrue( ( new LocationDataStore() )->location_exists( $id ), 'The location must be kept.' );
		$this->assertSame( 1, $this->count_stock_rows( $id ) );
		return $location;
	}

	/**
	 * Count the stock rows of a location.
	 *
	 * @param int $location_id Location id.
	 */
	private function count_stock_rows( int $location_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_product_inventory WHERE location_id = %d", $location_id ) );
	}
}
