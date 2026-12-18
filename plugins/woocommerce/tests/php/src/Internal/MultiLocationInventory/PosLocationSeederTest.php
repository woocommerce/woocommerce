<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Locations\Location;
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
		// Isolate the SUT: detach the bootstrap-registered listener so toggling the feature option
		// below does not auto-seed. These tests drive maybe_seed() explicitly.
		remove_all_actions( LocationsController::LOCATIONS_READY_ACTION );
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'yes' );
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

		$id = $this->locations_controller->get_default_location_id( 'pos' );
		$this->assertGreaterThan( 0, $id );

		$location = new Location( $id );
		$this->assertEquals( 'pos', $location->get_type() );
		$this->assertEquals( 'My POS', $location->get_name() );
		$this->assertEquals( '123 Test St', $location->get_address_1() );
		$this->assertEquals( 'Unit 4', $location->get_address_2() );
		$this->assertEquals( 'Testville', $location->get_city() );
		$this->assertEquals( 'TS1 1AA', $location->get_postcode() );
		$this->assertEquals( 'US', $location->get_country() );
		$this->assertEquals( 'CA', $location->get_state() );
	}

	/**
	 * @testdox maybe_seed() is idempotent and keeps the first snapshot when store settings change.
	 */
	public function test_seed_is_idempotent(): void {
		global $wpdb;

		update_option( 'woocommerce_pos_store_name', 'First name' );
		$this->sut->maybe_seed();
		$first_id = $this->locations_controller->get_default_location_id( 'pos' );

		update_option( 'woocommerce_pos_store_name', 'Second name' );
		$this->sut->maybe_seed();

		$this->assertSame( $first_id, $this->locations_controller->get_default_location_id( 'pos' ) );
		$this->assertSame( 'First name', ( new Location( $first_id ) )->get_name() );

		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$this->locations_controller->get_table_name()} WHERE type = %s", 'pos' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
		);
		$this->assertEquals( 1, $count );
	}

	/**
	 * @testdox When the default cannot be saved, maybe_seed() removes its new location, so a retry seeds exactly one.
	 */
	public function test_failed_default_write_then_retry_seeds_one_location(): void {
		global $wpdb;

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

		$this->sut->maybe_seed();

		$this->assertGreaterThan( 0, $this->locations_controller->get_default_location_id( 'pos' ) );
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$this->locations_controller->get_table_name()} WHERE type = %s", 'pos' ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
		);
		$this->assertSame( 1, $count );
	}

	/**
	 * @testdox maybe_seed() does nothing when the inventory feature is disabled.
	 */
	public function test_seed_skipped_when_feature_disabled(): void {
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'no' );

		$this->sut->maybe_seed();

		$this->assertSame( 0, $this->locations_controller->get_default_location_id( 'pos' ) );
	}

	/**
	 * @testdox The locations-ready action triggers seeding.
	 */
	public function test_locations_ready_action_triggers_seed(): void {
		$this->sut->register();

		/**
		 * Fires when the wc_locations table is ready. Defined in LocationsController.
		 *
		 * @since 11.0.0
		 */
		do_action( LocationsController::LOCATIONS_READY_ACTION );

		$this->assertGreaterThan( 0, $this->locations_controller->get_default_location_id( 'pos' ) );
	}
}
