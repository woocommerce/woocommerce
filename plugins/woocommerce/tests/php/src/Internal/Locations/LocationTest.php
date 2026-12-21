<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Locations;

use Automattic\WooCommerce\Internal\Locations\Location;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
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
		$location->set_name( 'Shop One' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->set_city( 'Leeds' );
		$location->save();

		$id = $location->get_id();
		$this->assertGreaterThan( 0, $id );

		$read = new Location( $id );
		$this->assertEquals( 'Shop One', $read->get_name() );
		$this->assertSame( array( LocationCapability::POS ), $read->get_capabilities() );
		$this->assertEquals( 'Leeds', $read->get_city() );

		$read->set_name( 'Renamed' );
		$read->save();
		$this->assertEquals( 'Renamed', ( new Location( $id ) )->get_name() );
	}

	/**
	 * @testdox set_capabilities() rejects a value outside the allowlist.
	 */
	public function test_set_capabilities_rejects_invalid_value(): void {
		$location = new Location();
		$this->expectException( \WC_Data_Exception::class );
		$location->set_capabilities( array( LocationCapability::POS, 'teleporter' ) );
	}

	/**
	 * @testdox set_capabilities() removes duplicates, and has_capability() reflects the set.
	 */
	public function test_set_capabilities_normalizes(): void {
		$location = new Location();
		$this->assertFalse( $location->has_capability( LocationCapability::POS ), 'A new location has no capabilities.' );

		$location->set_capabilities( array( LocationCapability::POS, LocationCapability::POS ) );

		$this->assertSame( array( LocationCapability::POS ), $location->get_capabilities() );
		$this->assertTrue( $location->has_capability( LocationCapability::POS ) );
	}

	/**
	 * @testdox remove_capability() and add_capability() changes are saved.
	 */
	public function test_capability_changes_are_saved(): void {
		$location = new Location();
		$location->set_name( 'Shop' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->save();
		$id = $location->get_id();

		$read = new Location( $id );
		$read->remove_capability( LocationCapability::POS );
		$read->save();
		$this->assertSame( array(), $read->get_capabilities(), 'The object must not keep a removed capability after save.' );
		$this->assertSame( array(), ( new Location( $id ) )->get_capabilities(), 'The removal must be saved.' );

		$read->add_capability( LocationCapability::POS );
		$read->save();
		$this->assertSame( array( LocationCapability::POS ), ( new Location( $id ) )->get_capabilities(), 'The addition must be saved.' );
	}

	/**
	 * @testdox delete() also removes the location's capability rows.
	 */
	public function test_delete_removes_capability_rows(): void {
		global $wpdb;

		$location = new Location();
		$location->set_name( 'Short-lived' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->save();
		$id = $location->get_id();

		$location->delete();

		$table = wc_get_container()->get( LocationsController::class )->get_capabilities_table_name();
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE location_id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
		$this->assertSame( 0, $count );
	}

	/**
	 * @testdox get_location_ids_with_capability() returns active locations with that capability only.
	 */
	public function test_get_location_ids_with_capability(): void {
		$data_store = new LocationDataStore();

		$shop = new Location();
		$shop->set_name( 'Shop' );
		$shop->set_capabilities( array( LocationCapability::POS ) );
		$shop->save();

		$no_capabilities = new Location();
		$no_capabilities->set_name( 'No capabilities' );
		$no_capabilities->save();

		$closed = new Location();
		$closed->set_name( 'Closed shop' );
		$closed->set_capabilities( array( LocationCapability::POS ) );
		$closed->save();
		$closed_id = $closed->get_id();
		$closed->delete();

		$pos_ids = $data_store->get_location_ids_with_capability( LocationCapability::POS );
		$this->assertContains( $shop->get_id(), $pos_ids );
		$this->assertNotContains( $no_capabilities->get_id(), $pos_ids );
		$this->assertNotContains( $closed_id, $pos_ids, 'Deleted locations must be excluded.' );
	}

	/**
	 * @testdox delete() removes the row permanently and fires woocommerce_delete_location.
	 */
	public function test_delete_removes_row_and_fires_action(): void {
		$location = new Location();
		$location->set_name( 'To Delete' );
		$location->set_capabilities( array( LocationCapability::POS ) );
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
	 * @testdox Dates round-trip with their exact saved timestamps.
	 */
	public function test_dates_round_trip_exactly(): void {
		$created = 1700000000;

		$location = new Location();
		$location->set_name( 'Dated' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->set_date_created( $created );
		$location->save();
		$modified = $location->get_date_modified()->getTimestamp();

		$read = new Location( $location->get_id() );
		$this->assertSame( $created, $read->get_date_created()->getTimestamp() );
		$this->assertSame( $modified, $read->get_date_modified()->getTimestamp() );
	}

	/**
	 * @testdox Saving a changed date_created writes it to the database.
	 */
	public function test_update_saves_changed_date_created(): void {
		$location = new Location();
		$location->set_name( 'Backdated' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->save();

		$location->set_date_created( 1600000000 );
		$location->save();

		$this->assertSame( 1600000000, ( new Location( $location->get_id() ) )->get_date_created()->getTimestamp() );
	}

	/**
	 * @testdox Saving a loaded location with an empty creation date throws and keeps the saved date.
	 */
	public function test_update_rejects_empty_date_created(): void {
		$location = new Location();
		$location->set_name( 'Dated' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->set_date_created( 1700000000 );
		$location->save();

		$location->set_date_created( null );
		$caught = null;
		try {
			$location->save();
		} catch ( \Exception $e ) {
			$caught = $e;
		}

		$this->assertNotNull( $caught, 'save() must throw when the creation date was cleared.' );
		$this->assertSame( 1700000000, ( new Location( $location->get_id() ) )->get_date_created()->getTimestamp() );
	}

	/**
	 * @testdox The data store saves raw values, not values changed by woocommerce_location_get_* filters.
	 */
	public function test_save_ignores_view_filters(): void {
		$prefix = function ( $value ) {
			return 'Display ' . $value;
		};
		add_filter( 'woocommerce_location_get_name', $prefix );
		try {
			$location = new Location();
			$location->set_name( 'Depot' );
			$location->set_capabilities( array( LocationCapability::POS ) );
			$location->save();
			$this->assertSame( 'Depot', ( new Location( $location->get_id() ) )->get_name( 'edit' ), 'create() must save the raw value.' );
			$location->set_name( 'Depot 2' );
			$location->save();
		} finally {
			remove_filter( 'woocommerce_location_get_name', $prefix );
		}

		$this->assertSame( 'Depot 2', ( new Location( $location->get_id() ) )->get_name() );
	}

	/**
	 * @testdox update() writes only changed props, so it does not overwrite another object's saved edit.
	 */
	public function test_update_does_not_overwrite_unchanged_props(): void {
		$location = new Location();
		$location->set_name( 'Old' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->set_city( 'Leeds' );
		$location->save();

		$first  = new Location( $location->get_id() );
		$second = new Location( $location->get_id() );

		$first->set_name( 'New' );
		$first->save();
		$second->set_city( 'York' );
		$second->save();

		$read = new Location( $location->get_id() );
		$this->assertSame( 'New', $read->get_name() );
		$this->assertSame( 'York', $read->get_city() );
	}

	/**
	 * @testdox update() throws when the database update fails.
	 */
	public function test_update_throws_on_database_failure(): void {
		$location = new Location();
		$location->set_name( 'Stable' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->save();

		$location->set_name( 'Changed' );
		$this->expectException( \Exception::class );
		$this->with_failing_queries(
			'UPDATE',
			function () use ( $location ) {
				$location->save();
			}
		);
	}

	/**
	 * @testdox delete() throws when the database delete fails, and the object keeps its id.
	 */
	public function test_delete_throws_on_database_failure(): void {
		$location = new Location();
		$location->set_name( 'Sticky' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->save();
		$id = $location->get_id();

		$caught = null;
		try {
			$this->with_failing_queries(
				'DELETE',
				function () use ( $location ) {
					$location->delete();
				}
			);
		} catch ( \Exception $e ) {
			$caught = $e;
		}

		$this->assertNotNull( $caught, 'delete() must throw when the query fails.' );
		$this->assertSame( $id, $location->get_id() );
		$this->assertTrue( ( new LocationDataStore() )->location_exists( $id ) );
	}

	/**
	 * @testdox delete() keeps the location and its capabilities when the capabilities cannot be deleted.
	 */
	public function test_delete_rolls_back_when_capabilities_delete_fails(): void {
		$location = new Location();
		$location->set_name( 'Sticky' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->save();
		$id = $location->get_id();

		$caught = null;
		try {
			$this->with_failing_queries(
				'DELETE',
				function () use ( $location ) {
					$location->delete();
				},
				'wc_location_capabilities'
			);
		} catch ( \Exception $e ) {
			$caught = $e;
		}

		$this->assertNotNull( $caught, 'delete() must throw when the capabilities cannot be deleted.' );
		$this->assertSame( array( LocationCapability::POS ), ( new Location( $id ) )->get_capabilities() );
	}

	/**
	 * Run a callback while every query of one kind on one table fails.
	 *
	 * @param string   $verb     SQL verb to break, such as UPDATE or DELETE.
	 * @param callable $callback Code to run.
	 * @param string   $table    Table to break, without the prefix.
	 */
	private function with_failing_queries( string $verb, callable $callback, string $table = 'wc_locations' ): void {
		global $wpdb;
		$table    = $wpdb->prefix . $table;
		$break    = function ( $query ) use ( $verb, $table ) {
			if ( 0 === stripos( ltrim( $query ), $verb ) && false !== strpos( $query, $table ) ) {
				return 'SELECT * FROM wc_table_that_does_not_exist';
			}
			return $query;
		};
		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		try {
			$callback();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * @testdox get_location_ids() returns existing ids and excludes deleted ones.
	 */
	public function test_get_location_ids_excludes_deleted(): void {
		$data_store = new LocationDataStore();

		$kept = new Location();
		$kept->set_name( 'Kept' );
		$kept->set_capabilities( array( LocationCapability::POS ) );
		$kept->save();

		$removed = new Location();
		$removed->set_name( 'Removed' );
		$removed->set_capabilities( array( LocationCapability::POS ) );
		$removed->save();
		$removed_id = $removed->get_id();
		$removed->delete();

		$ids = $data_store->get_location_ids();
		$this->assertContains( $kept->get_id(), $ids );
		$this->assertNotContains( $removed_id, $ids );
	}
}
