<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\PosLocationSeeder;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryController;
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
		$sut->init( $locations, $seeder );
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
		$sut->init( wc_get_container()->get( LocationsController::class ), $seeder );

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
		$sut->init( wc_get_container()->get( LocationsController::class ), $seeder );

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
		$sut->init( wc_get_container()->get( LocationsController::class ), $seeder );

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
		$sut->init( $locations, $seeder );

		$sut->maybe_install();

		$this->assertFalse( get_option( ProductInventoryController::TABLES_CREATED_OPTION ) );
	}

	/**
	 * @testdox WC_Install::get_tables() lists the feature tables, so uninstall drops them without the controller loaded.
	 */
	public function test_uninstall_table_list_includes_feature_tables(): void {
		$this->assertSame( array(), array_diff( $this->sut->get_table_names(), \WC_Install::get_tables() ) );
	}
}
