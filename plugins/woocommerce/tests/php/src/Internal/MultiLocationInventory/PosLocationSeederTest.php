<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Locations\Location;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationDataStore;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\PosLocationSeeder;
use WC_Unit_Test_Case;

/**
 * Tests for PosLocationSeeder.
 */
class PosLocationSeederTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var PosLocationSeeder
	 */
	private $sut;

	/**
	 * Locations controller.
	 *
	 * @var LocationsController
	 */
	private $locations_controller;

	/**
	 * Set up fixtures shared by the whole test class.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$controller = wc_get_container()->get( LocationsController::class );
		// Registers the 'location' data store filter.
		$controller->register();
		// DDL outside the per-test transaction.
		$controller->create_tables();
	}

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->locations_controller = wc_get_container()->get( LocationsController::class );
		$this->sut                  = wc_get_container()->get( PosLocationSeeder::class );
	}

	/**
	 * @testdox maybe_seed() creates a single pos location from store settings.
	 */
	public function test_seed_creates_single_pos_location_from_store_settings(): void {
		update_option( 'woocommerce_store_address', '123 Test St' );
		update_option( 'woocommerce_store_address_2', 'Unit 4' );
		update_option( 'woocommerce_store_city', 'Testville' );
		update_option( 'woocommerce_store_postcode', 'TS1 1AA' );
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_pos_store_name', 'My POS' );

		$this->sut->maybe_seed();

		$id = $this->locations_controller->get_default_location_id( LocationCapability::POS );
		$this->assertGreaterThan( 0, $id );

		$location = new Location( $id );
		$this->assertSame( array( LocationCapability::POS ), $location->get_capabilities() );
		$this->assertEquals( 'My POS', $location->get_name() );
		$this->assertEquals( '123 Test St', $location->get_address_1() );
		$this->assertEquals( 'Unit 4', $location->get_address_2() );
		$this->assertEquals( 'Testville', $location->get_city() );
		$this->assertEquals( 'TS1 1AA', $location->get_postcode() );
		$this->assertEquals( 'US', $location->get_country() );
		$this->assertEquals( 'CA', $location->get_state() );
	}

	/**
	 * @testdox maybe_seed() leaves the country empty when WooCommerce does not know the store country.
	 */
	public function test_seed_with_unknown_store_country_leaves_country_empty(): void {
		update_option( 'woocommerce_store_city', 'Testville' );
		update_option( 'woocommerce_default_country', 'XX' );

		$this->sut->maybe_seed();

		$id = $this->locations_controller->get_default_location_id( LocationCapability::POS );
		$this->assertGreaterThan( 0, $id );

		$location = new Location( $id );
		$this->assertSame( '', $location->get_country() );
		$this->assertSame( 'Testville', $location->get_city() );
	}

	/**
	 * @testdox maybe_seed() is idempotent and keeps the first snapshot when store settings change.
	 */
	public function test_seed_is_idempotent(): void {
		update_option( 'woocommerce_pos_store_name', 'First name' );
		$this->sut->maybe_seed();
		$first_id = $this->locations_controller->get_default_location_id( 'pos' );

		update_option( 'woocommerce_pos_store_name', 'Second name' );
		$this->sut->maybe_seed();

		$this->assertSame( $first_id, $this->locations_controller->get_default_location_id( 'pos' ) );
		$this->assertSame( 'First name', ( new Location( $first_id ) )->get_name() );

		$pos_ids = ( new LocationDataStore() )->get_location_ids_with_capability( LocationCapability::POS );
		$this->assertCount( 1, $pos_ids );
	}

	/**
	 * @testdox When the default cannot be saved, a retry of maybe_seed() uses the location that the first attempt created.
	 */
	public function test_failed_default_write_then_retry_seeds_one_location(): void {
		$block_write = function ( $value, $old_value ) {
			return $old_value;
		};
		add_filter( 'pre_update_option_' . LocationsController::DEFAULT_LOCATIONS_OPTION, $block_write, 10, 2 );
		$caught = null;
		try {
			$this->sut->maybe_seed();
		} catch ( \Exception $e ) {
			$caught = $e;
		} finally {
			remove_filter( 'pre_update_option_' . LocationsController::DEFAULT_LOCATIONS_OPTION, $block_write, 10 );
		}

		$this->assertNotNull( $caught, 'maybe_seed() must throw when the default is not saved.' );
		$this->assertSame( 0, $this->locations_controller->get_default_location_id( 'pos' ) );

		$this->assert_retry_seeds_one_location();
	}

	/**
	 * @testdox When a callback throws after the location is saved, a retry of maybe_seed() uses that location.
	 */
	public function test_failed_save_callback_then_retry_seeds_one_location(): void {
		$throw_error = function () {
			throw new \TypeError( 'Broken callback.' );
		};
		add_action( 'woocommerce_after_location_object_save', $throw_error );
		$caught = null;
		try {
			$this->sut->maybe_seed();
		} catch ( \TypeError $e ) {
			$caught = $e;
		} finally {
			remove_action( 'woocommerce_after_location_object_save', $throw_error );
		}

		$this->assertNotNull( $caught, 'maybe_seed() must not hide the error.' );
		$this->assert_retry_seeds_one_location();
	}

	/**
	 * Run maybe_seed() again, and assert that there is one pos location and it is the default.
	 */
	private function assert_retry_seeds_one_location(): void {
		$first_ids = ( new LocationDataStore() )->get_location_ids_with_capability( LocationCapability::POS );
		$this->assertCount( 1, $first_ids, 'The failed attempt must leave its location.' );

		$this->sut->maybe_seed();

		$pos_ids = ( new LocationDataStore() )->get_location_ids_with_capability( LocationCapability::POS );
		$this->assertSame( $first_ids, $pos_ids, 'The retry must reuse the first location.' );
		$this->assertSame( $pos_ids[0], $this->locations_controller->get_default_location_id( 'pos' ) );
	}
}
