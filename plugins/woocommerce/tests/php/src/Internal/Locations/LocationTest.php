<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Locations;

use Automattic\WooCommerce\Internal\Locations\Location;
use Automattic\WooCommerce\Internal\Locations\LocationDataStore;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use WC_Unit_Test_Case;

/**
 * Tests for the Location WC_Data object and its data store.
 */
class LocationTest extends WC_Unit_Test_Case {

	/**
	 * Set up fixtures shared by the whole test class.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$controller = wc_get_container()->get( LocationsController::class );
		// Registers the 'location' data store filter.
		$controller->register();
		// DDL must run outside the per-test transaction.
		$controller->create_tables();
	}

	/**
	 * @testdox A Location round-trips through create, read-by-id, and update.
	 */
	public function test_location_create_read_update_round_trip(): void {
		$location = new Location();
		$location->set_name( 'Warehouse One' );
		$location->set_type( 'pos' );
		$location->set_city( 'Leeds' );
		$location->save();

		$id = $location->get_id();
		$this->assertGreaterThan( 0, $id );

		$read = new Location( $id );
		$this->assertEquals( 'Warehouse One', $read->get_name() );
		$this->assertEquals( 'pos', $read->get_type() );
		$this->assertEquals( 'Leeds', $read->get_city() );

		$read->set_name( 'Renamed' );
		$read->save();
		$this->assertEquals( 'Renamed', ( new Location( $id ) )->get_name() );
	}

	/**
	 * @testdox set_type() rejects a value outside the allowlist.
	 */
	public function test_set_type_rejects_invalid_value(): void {
		$location = new Location();
		$this->expectException( \WC_Data_Exception::class );
		$location->set_type( 'warehouse' );
	}

	/**
	 * @testdox delete() removes the row permanently and fires woocommerce_delete_location.
	 */
	public function test_delete_removes_row_and_fires_action(): void {
		$location = new Location();
		$location->set_name( 'To Delete' );
		$location->set_type( 'pos' );
		$location->save();
		$id = $location->get_id();

		$deleted_ids = array();
		$listener    = function ( $deleted_id ) use ( &$deleted_ids ) {
			$deleted_ids[] = $deleted_id;
		};
		add_action( LocationDataStore::DELETED_ACTION, $listener );
		$location->delete();
		remove_action( LocationDataStore::DELETED_ACTION, $listener );

		$this->assertSame( array( $id ), $deleted_ids, 'The action must fire once with the deleted id.' );
		$this->assertSame( 0, $location->get_id(), 'The object must have no id after delete.' );
		$this->assertFalse( ( new LocationDataStore() )->location_exists( $id ), 'The row must be gone.' );

		$this->expectException( \Exception::class );
		new Location( $id );
	}

	/**
	 * @testdox Dates round-trip as WC_DateTime objects and date_modified is populated on save.
	 */
	public function test_dates_round_trip_as_wc_datetime(): void {
		$location = new Location();
		$location->set_name( 'Dated' );
		$location->set_type( 'pos' );
		$location->save();

		$read = new Location( $location->get_id() );
		$this->assertInstanceOf( \WC_DateTime::class, $read->get_date_created() );
		$this->assertInstanceOf( \WC_DateTime::class, $read->get_date_modified() );
	}

	/**
	 * @testdox get_location_ids() returns existing ids and excludes deleted ones.
	 */
	public function test_get_location_ids_excludes_deleted(): void {
		$data_store = new LocationDataStore();

		$kept = new Location();
		$kept->set_name( 'Kept' );
		$kept->set_type( 'pos' );
		$kept->save();

		$removed = new Location();
		$removed->set_name( 'Removed' );
		$removed->set_type( 'pos' );
		$removed->save();
		$removed_id = $removed->get_id();
		$removed->delete();

		$ids = $data_store->get_location_ids();
		$this->assertContains( $kept->get_id(), $ids );
		$this->assertNotContains( $removed_id, $ids );
	}
}
