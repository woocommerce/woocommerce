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
		$location = $this->create_location( 'Shop' );
		$id       = $location->get_id();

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
	 * @testdox set_country() accepts a known code in any case, and an empty value.
	 */
	public function test_set_country_accepts_known_code_and_empty_value(): void {
		$location = new Location();

		$location->set_country( ' gb ' );
		$this->assertSame( 'GB', $location->get_country() );

		$location->set_country( '' );
		$this->assertSame( '', $location->get_country() );
	}

	/**
	 * @testdox set_country() rejects "$country" and keeps the current country.
	 *
	 * @dataProvider provide_invalid_countries
	 *
	 * @param string $country Invalid country.
	 */
	public function test_set_country_rejects_invalid_value( string $country ): void {
		$add_long_code = function ( $countries ) {
			$countries['LONG'] = 'Code that does not fit the column';
			return $countries;
		};
		$location      = new Location();
		$location->set_country( 'GB' );

		add_filter( 'woocommerce_countries', $add_long_code );
		$countries      = WC()->countries;
		WC()->countries = new \WC_Countries();
		$caught         = null;
		try {
			$location->set_country( $country );
		} catch ( \WC_Data_Exception $e ) {
			$caught = $e;
		} finally {
			WC()->countries = $countries;
			remove_filter( 'woocommerce_countries', $add_long_code );
		}

		$this->assertNotNull( $caught, 'An invalid country must throw.' );
		$this->assertSame( 'woocommerce_location_invalid_country', $caught->getErrorCode() );
		$this->assertSame( 'GB', $location->get_country() );
	}

	/**
	 * Countries that set_country() must reject.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_invalid_countries(): array {
		return array(
			'country name'                => array( 'Germany' ),
			'unknown code'                => array( 'XX' ),
			'known code that is too long' => array( 'LONG' ),
		);
	}

	/**
	 * @testdox A saved country that is no longer in the country list is kept when the location is read and saved.
	 */
	public function test_saved_country_that_is_no_longer_listed_is_kept(): void {
		global $wpdb;
		$id = $this->create_location()->get_id();
		$wpdb->update( $wpdb->prefix . 'wc_locations', array( 'country' => 'XX' ), array( 'id' => $id ) );

		$location = new Location( $id );
		$this->assertSame( 'XX', $location->get_country() );

		$location->set_name( 'Renamed' );
		$location->save();
		$this->assertSame( 'XX', ( new Location( $id ) )->get_country() );
	}

	/**
	 * @testdox get_location_ids_with_capability() returns active locations with that capability only.
	 */
	public function test_get_location_ids_with_capability(): void {
		$data_store = new LocationDataStore();

		$shop = $this->create_location( 'Shop' );

		$no_capabilities = $this->create_location( 'No capabilities', array() );

		$closed    = $this->create_location( 'Closed shop' );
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
		$location = $this->create_location( 'To Delete' );
		$id       = $location->get_id();

		$deleted_ids = array();
		$listener    = function ( $deleted_id ) use ( &$deleted_ids ) {
			$deleted_ids[] = $deleted_id;
		};
		add_action( 'woocommerce_delete_location', $listener );
		$location->delete();
		remove_action( 'woocommerce_delete_location', $listener );

		$this->assertSame( array( $id ), $deleted_ids, 'The action must fire once with the deleted id.' );
		$this->assertSame( 0, $location->get_id(), 'The object must have no id after delete.' );
		$this->assertFalse( ( new LocationDataStore() )->location_exists( $id ), 'The row must be gone.' );
		$this->assertSame( 0, $this->count_rows( 'wc_location_capabilities' ), 'The capability rows must be gone.' );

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
	 * @testdox A creation date of 1970-01-01 00:00:00 UTC, which is timestamp 0, is not lost.
	 */
	public function test_epoch_date_round_trips(): void {
		$location = new Location();
		$location->set_name( 'Shop' );
		$location->set_date_created( '1970-01-01T00:00:00Z' );
		$location->save();

		$date_created = ( new Location( $location->get_id() ) )->get_date_created();

		$this->assertInstanceOf( \WC_DateTime::class, $date_created );
		$this->assertSame( 0, $date_created->getTimestamp() );
	}

	/**
	 * @testdox Saving a changed date_created writes it to the database.
	 */
	public function test_update_saves_changed_date_created(): void {
		$location = $this->create_location( 'Backdated' );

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
	 * @testdox Saving a location that was deleted after it was loaded throws and saves nothing.
	 */
	public function test_update_of_deleted_location_throws(): void {
		$location = $this->create_location( 'Shop', array() );
		$stale    = new Location( $location->get_id() );
		$location->delete();
		$stale->set_name( 'Renamed' );
		$stale->set_capabilities( array( LocationCapability::POS ) );

		$caught = null;
		try {
			$stale->save();
		} catch ( \Exception $e ) {
			$caught = $e;
		}

		$this->assertNotNull( $caught, 'Saving a deleted location must throw.' );
		$this->assertSame( 0, $this->count_rows( 'wc_location_capabilities' ), 'No capability row may be left behind.' );
	}

	/**
	 * @testdox Saving a location does not throw when the stored values are already the same.
	 */
	public function test_save_without_changes_does_not_throw(): void {
		$now = time();
		$this->register_legacy_proxy_function_mocks(
			array(
				'time' => function () use ( $now ) {
					return $now;
				},
			)
		);
		$location = $this->create_location();

		$location->save();

		$this->assertSame( 'Shop', ( new Location( $location->get_id() ) )->get_name() );
	}

	/**
	 * @testdox Loading a location throws when its capabilities cannot be read.
	 */
	public function test_failed_capability_read_throws(): void {
		$id = $this->create_location()->get_id();

		$this->assert_query_failure_throws(
			'SELECT capability',
			'wc_location_capabilities',
			function () use ( $id ) {
				new Location( $id );
			}
		);
	}

	/**
	 * @testdox Looking up locations by capability throws when the query fails.
	 */
	public function test_failed_capability_lookup_throws(): void {
		$id         = $this->create_location()->get_id();
		$data_store = new LocationDataStore();

		$this->assert_query_failure_throws(
			'SELECT',
			'wc_location_capabilities',
			function () use ( $data_store ) {
				$data_store->get_location_ids_with_capability( LocationCapability::POS );
			}
		);
		$this->assert_query_failure_throws(
			'SELECT',
			'wc_location_capabilities',
			function () use ( $data_store, $id ) {
				$data_store->location_has_capability( $id, LocationCapability::POS );
			}
		);
	}

	/**
	 * @testdox Looking up a location or all locations throws when the query fails.
	 */
	public function test_failed_location_lookup_throws(): void {
		$id         = $this->create_location()->get_id();
		$data_store = new LocationDataStore();

		$this->assert_query_failure_throws(
			'SELECT',
			'wc_locations',
			function () use ( $data_store, $id ) {
				$data_store->location_exists( $id );
			}
		);
		$this->assert_query_failure_throws( 'SELECT', 'wc_locations', array( $data_store, 'get_location_ids' ) );
	}

	/**
	 * @testdox get_location_ids() returns existing ids and excludes deleted ones.
	 */
	public function test_get_location_ids_excludes_deleted(): void {
		$data_store = new LocationDataStore();

		$kept = $this->create_location( 'Kept' );

		$removed    = $this->create_location( 'Removed' );
		$removed_id = $removed->get_id();
		$removed->delete();

		$ids = $data_store->get_location_ids();
		$this->assertContains( $kept->get_id(), $ids );
		$this->assertNotContains( $removed_id, $ids );
	}

	/**
	 * @testdox When one query of a create fails, nothing is saved and the object has no id, so a retry makes one location.
	 * @testWith ["wc_locations"]
	 *           ["wc_location_capabilities"]
	 *
	 * @param string $table Table whose INSERT fails.
	 */
	public function test_failed_create_saves_nothing( string $table ): void {
		$location = new Location();
		$location->set_name( 'New shop' );
		$location->set_capabilities( array( LocationCapability::POS ) );

		$this->assert_query_failure_throws( 'INSERT', $table, array( $location, 'save' ) );

		$this->assertSame( 0, $location->get_id() );
		$this->assertSame( 0, $this->count_rows( 'wc_locations' ) );

		$location->save();

		$this->assertSame( 1, $this->count_rows( 'wc_locations' ) );
		$this->assertSame( array( LocationCapability::POS ), ( new Location( $location->get_id() ) )->get_capabilities() );
	}

	/**
	 * @testdox When one query of an update fails, the saved location does not change, and the save can be retried.
	 * @testWith ["UPDATE", "wc_locations"]
	 *           ["DELETE", "wc_location_capabilities"]
	 *
	 * @param string $verb  SQL verb that fails.
	 * @param string $table Table whose query fails.
	 */
	public function test_failed_update_changes_nothing( string $verb, string $table ): void {
		$location = $this->create_location( 'Old' );
		$location->set_name( 'New' );
		$location->remove_capability( LocationCapability::POS );

		$this->assert_query_failure_throws( $verb, $table, array( $location, 'save' ) );

		$stored = new Location( $location->get_id() );
		$this->assertSame( 'Old', $stored->get_name() );
		$this->assertSame( array( LocationCapability::POS ), $stored->get_capabilities() );

		$location->save();

		$stored = new Location( $location->get_id() );
		$this->assertSame( 'New', $stored->get_name() );
		$this->assertSame( array(), $stored->get_capabilities() );
	}

	/**
	 * @testdox When one query of a delete fails, the location and its capabilities stay, and the object keeps its id.
	 * @testWith ["wc_locations"]
	 *           ["wc_location_capabilities"]
	 *
	 * @param string $table Table whose DELETE fails.
	 */
	public function test_failed_delete_keeps_the_location( string $table ): void {
		$location = $this->create_location();
		$id       = $location->get_id();

		$this->assert_query_failure_throws( 'DELETE', $table, array( $location, 'delete' ) );

		$this->assertSame( $id, $location->get_id() );
		$this->assertSame( array( LocationCapability::POS ), ( new Location( $id ) )->get_capabilities() );
	}

	/**
	 * Assert that a callback throws while every query of one kind on one table fails.
	 *
	 * @param string   $verb     SQL verb to break.
	 * @param string   $table    Table to break, without the prefix.
	 * @param callable $callback Code to run.
	 */
	private function assert_query_failure_throws( string $verb, string $table, callable $callback ): void {
		global $wpdb;
		$table    = $wpdb->prefix . $table;
		$break    = function ( $query ) use ( $verb, $table ) {
			$is_match = 0 === stripos( ltrim( $query ), $verb ) && preg_match( "/\\b{$table}\\b/", $query );
			return $is_match ? 'SELECT * FROM wc_table_that_does_not_exist' : $query;
		};
		$caught   = null;
		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		try {
			$callback();
		} catch ( \Exception $e ) {
			$caught = $e;
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppress );
		}
		$this->assertNotNull( $caught, "A failed {$verb} on {$table} must throw." );
	}

	/**
	 * Count the rows of a table.
	 *
	 * @param string $table Table, without the prefix.
	 */
	private function count_rows( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name.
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
