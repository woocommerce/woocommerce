<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Locations;

use Automattic\WooCommerce\Internal\Locations\Location;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use WC_Unit_Test_Case;

/**
 * Tests for LocationsController.
 */
class LocationsControllerTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var LocationsController
	 */
	private $sut;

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
		$this->sut = wc_get_container()->get( LocationsController::class );
	}

	/**
	 * @testdox create_tables() creates wc_locations (without is_default or type) and wc_location_capabilities.
	 */
	public function test_create_tables_creates_locations_and_capabilities_tables(): void {
		global $wpdb;

		$table      = $this->sut->get_table_name();
		$create_sql = $wpdb->get_var( "SHOW CREATE TABLE {$table}", 1 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
		$this->assertStringNotContainsString( '`is_default`', $create_sql, 'is_default column must not exist.' );
		$this->assertStringNotContainsString( '`type`', $create_sql, 'The scalar type column must not exist.' );
		$this->assertStringNotContainsString( '`date_deleted_gmt`', $create_sql, 'Locations are deleted permanently, so there is no soft-delete column.' );
		$this->assertStringContainsString( '`date_modified_gmt`', $create_sql, 'Modified column must exist.' );

		$capabilities_table = $this->sut->get_capabilities_table_name();
		$capabilities_sql   = $wpdb->get_var( "SHOW CREATE TABLE {$capabilities_table}", 1 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
		$this->assertStringContainsString( 'PRIMARY KEY (`location_id`,`capability`)', $capabilities_sql );
		$this->assertStringContainsString( 'KEY `capability` (`capability`,`location_id`)', $capabilities_sql );
		$this->assertStringContainsString( '`capability` varchar(191)', $capabilities_sql, 'Capability values need room for names from extensions.' );
	}

	/**
	 * @testdox set_default_location() rejects a location that lacks the capability.
	 */
	public function test_set_default_location_rejects_location_without_capability(): void {
		$location = $this->create_location( 'No capabilities', array() );

		$this->expectException( \InvalidArgumentException::class );
		$this->sut->set_default_location( LocationCapability::POS, $location->get_id() );
	}

	/**
	 * @testdox get_default_location_id() returns 0 when the mapped location loses the capability.
	 */
	public function test_get_default_location_id_ignores_location_that_lost_capability(): void {
		$location = $this->create_location( 'Former shop' );
		$this->sut->set_default_location( LocationCapability::POS, $location->get_id() );

		$location->remove_capability( LocationCapability::POS );
		$location->save();

		$this->assertSame( 0, $this->sut->get_default_location_id( LocationCapability::POS ) );
	}

	/**
	 * @testdox set_default_location() then get_default_location_id() returns the location that was set.
	 */
	public function test_set_default_location_then_get_returns_it(): void {
		$location = $this->create_location( 'Manually Set Default' );

		$this->sut->set_default_location( LocationCapability::POS, $location->get_id() );

		$this->assertSame( $location->get_id(), $this->sut->get_default_location_id( LocationCapability::POS ) );
	}

	/**
	 * @testdox get_default_location_id() returns 0 when the mapped location was deleted.
	 */
	public function test_get_default_location_id_self_heals_dangling_entry(): void {
		$location = $this->create_location( 'Dangling Default' );

		$this->sut->set_default_location( LocationCapability::POS, $location->get_id() );
		$location->delete();

		$this->assertSame( 0, $this->sut->get_default_location_id( LocationCapability::POS ), 'A deleted default must not be returned.' );
	}




	/**
	 * @testdox set_default_location() throws when the option is not saved, and accepts an unchanged value.
	 */
	public function test_set_default_location_throws_when_option_not_saved(): void {
		$ids = array( $this->create_location( 'First' )->get_id(), $this->create_location( 'Second' )->get_id() );
		$this->sut->set_default_location( LocationCapability::POS, $ids[0] );
		$this->sut->set_default_location( LocationCapability::POS, $ids[0] );

		$block_write = function ( $value, $old_value ) {
			return $old_value;
		};
		add_filter( 'pre_update_option_' . LocationsController::DEFAULT_LOCATIONS_OPTION, $block_write, 10, 2 );
		try {
			$this->expectExceptionMessage( 'Could not save the default location' );
			$this->sut->set_default_location( LocationCapability::POS, $ids[1] );
		} finally {
			remove_filter( 'pre_update_option_' . LocationsController::DEFAULT_LOCATIONS_OPTION, $block_write, 10 );
		}
	}

	/**
	 * Create and save a location.
	 *
	 * @param string   $name         Name.
	 * @param string[] $capabilities LocationCapability values.
	 */
	private function create_location( string $name = 'Shop', array $capabilities = array( LocationCapability::POS ) ): Location {
		$location = new Location();
		$location->set_name( $name );
		$location->set_capabilities( $capabilities );
		$location->save();
		return $location;
	}
}
