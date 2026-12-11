<?php

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Admin\Features\Fulfillments\DataStore;

use Automattic\WooCommerce\Admin\Features\Fulfillments\DataStore\FulfillmentsDataStore;
use Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment;
use Automattic\WooCommerce\Tests\Admin\Features\Fulfillments\Helpers\FulfillmentsHelper;
use WC_Meta_Data;

/**
 * Tests for the WC_Order_Fulfillment_Data_Store_Test class.
 *
 * @package WooCommerce\Tests\Order_Fulfillment
 */
class FulfillmentsDataStoreTest extends \WC_Unit_Test_Case {
	/**
	 * The instance of the order fulfillment data store to use.
	 *
	 * @var FulfillmentsDataStore
	 */
	private FulfillmentsDataStore $data_store;

	/**
	 * Runs before all the tests of the class.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		FulfillmentsHelper::create_tables();
	}

	/**
	 * Set up the test case.
	 */
	public function setUp(): void {
		parent::setUp();
		FulfillmentsHelper::enable_fulfillments();
		$this->data_store = wc_get_container()->get( FulfillmentsDataStore::class );
	}

	/**
	 * Tear down the test case.
	 */
	public function tearDown(): void {
		global $wpdb;
		// Clean up the fulfillment meta table.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}wc_order_fulfillment_meta" );
		// Clean up the fulfillment table.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}wc_order_fulfillments" );
		parent::tearDown();
	}

	/**
	 * Tests the create method of the order fulfillment data store.
	 */
	public function test_create_fulfillment() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
				array(
					'item_id' => 2,
					'qty'     => 3,
				),
			)
		);

		$this->data_store->create( $fulfillment );
		$this->assertFulfillmentRecordInDB( $fulfillment );
		$this->assertFulfillmentMetaInDB( $fulfillment );
	}

	/**
	 * Tests that creating a fulfilled fulfillment sets the date_fulfilled metadata
	 * consistently between the object and the database.
	 */
	public function test_create_fulfilled_fulfillment_sets_date_fulfilled() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'fulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
			)
		);

		$this->data_store->create( $fulfillment );

		$this->assertNotNull( $fulfillment->get_id() );
		$this->assertTrue( $fulfillment->get_is_fulfilled() );
		$this->assertNotNull( $fulfillment->get_date_fulfilled() );

		// Read back from DB and verify the date_fulfilled matches.
		$read_fulfillment = new Fulfillment( $fulfillment->get_id() );

		$this->assertEquals( $fulfillment->get_date_fulfilled(), $read_fulfillment->get_date_fulfilled() );
	}

	/**
	 * Tests that updating a fulfilled fulfillment preserves the original date_fulfilled value
	 * and does not change it to the current time.
	 */
	public function test_update_fulfilled_fulfillment_preserves_date_fulfilled() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
			)
		);
		$this->data_store->create( $fulfillment );

		// Mark as fulfilled and save.
		$fulfillment->set_status( 'fulfilled' );
		$this->data_store->update( $fulfillment );
		$this->assertNotNull( $fulfillment->get_date_fulfilled() );

		// Set a known fixed date_fulfilled to make the assertion deterministic.
		// Pass an explicit UTC marker so the setter's timezone normalization is a no-op.
		$fulfillment->set_date_fulfilled( '2025-01-15 10:30:00 UTC' );
		$fulfillment->set_entity_id( '456' );
		$this->data_store->update( $fulfillment );

		// Verify in-memory value is the normalized UTC 'Y-m-d H:i:s' form.
		$this->assertEquals( '2025-01-15 10:30:00', $fulfillment->get_date_fulfilled() );

		// Verify persisted value matches after reloading from DB.
		$read_fulfillment = new Fulfillment( $fulfillment->get_id() );
		$this->assertEquals( '2025-01-15 10:30:00', $read_fulfillment->get_date_fulfilled() );
	}

	/**
	 * Tests that setters normalize datetime inputs to UTC regardless of the site timezone.
	 */
	public function test_setters_normalize_to_utc_under_non_utc_site_timezone() {
		update_option( 'timezone_string', 'America/Los_Angeles' );
		update_option( 'gmt_offset', '' );

		$fulfillment = new Fulfillment();

		// A bare MySQL string is interpreted as site-local (LA, UTC-8 in January).
		$fulfillment->set_date_fulfilled( '2025-01-15 10:30:00' );
		$this->assertSame( '2025-01-15 18:30:00', $fulfillment->get_date_fulfilled() );

		// An ISO string with explicit Z is respected as UTC.
		$fulfillment->set_date_fulfilled( '2025-01-15T10:30:00Z' );
		$this->assertSame( '2025-01-15 10:30:00', $fulfillment->get_date_fulfilled() );

		// The same normalization applies to date_updated and date_deleted setters.
		$fulfillment->set_date_updated( '2025-01-15 10:30:00' );
		$this->assertSame( '2025-01-15 18:30:00', $fulfillment->get_date_updated() );

		$fulfillment->set_date_deleted( '2025-01-15T10:30:00+00:00' );
		$this->assertSame( '2025-01-15 10:30:00', $fulfillment->get_date_deleted() );
	}

	/**
	 * Tests that the date setters reject malformed and whitespace-only inputs
	 * instead of silently storing a normalized but unintended value.
	 */
	public function test_setters_reject_malformed_date_input() {
		$fulfillment = new Fulfillment();

		// PHP's DateTime would silently roll Feb 30 into March; setter must reject it.
		$fulfillment->set_date_fulfilled( '2025-02-30 10:00:00' );
		$this->assertNull( $fulfillment->get_date_fulfilled() );

		// Whitespace-only input must not be parsed as "now".
		$fulfillment->set_date_updated( '   ' );
		$this->assertNull( $fulfillment->get_date_updated() );

		$fulfillment->set_date_deleted( 'not a date' );
		$this->assertNull( $fulfillment->get_date_deleted() );
	}

	/**
	 * Tests that the data store persists datetimes as UTC even when the site
	 * timezone is not UTC, and that the value survives a DB round-trip unchanged.
	 */
	public function test_data_store_persists_dates_in_utc_under_non_utc_site_timezone() {
		update_option( 'timezone_string', 'America/Los_Angeles' );
		update_option( 'gmt_offset', '' );

		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '789' );
		$fulfillment->set_status( 'fulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 1,
				),
			)
		);

		$before_utc = gmdate( 'Y-m-d H:i:s' );
		$this->data_store->create( $fulfillment );
		$after_utc = gmdate( 'Y-m-d H:i:s' );

		// Persisted date_updated should be a UTC value within the create window.
		$stored_date_updated = $fulfillment->get_date_updated();
		$this->assertNotNull( $stored_date_updated );
		$this->assertGreaterThanOrEqual( $before_utc, $stored_date_updated );
		$this->assertLessThanOrEqual( $after_utc, $stored_date_updated );

		// Same for date_fulfilled (set automatically on create when is_fulfilled=true).
		$stored_date_fulfilled = $fulfillment->get_date_fulfilled();
		$this->assertNotNull( $stored_date_fulfilled );
		$this->assertGreaterThanOrEqual( $before_utc, $stored_date_fulfilled );
		$this->assertLessThanOrEqual( $after_utc, $stored_date_fulfilled );

		// Values must survive a DB round-trip unchanged (no re-normalization on read).
		$read_fulfillment = new Fulfillment( $fulfillment->get_id() );
		$this->assertSame( $stored_date_updated, $read_fulfillment->get_date_updated() );
		$this->assertSame( $stored_date_fulfilled, $read_fulfillment->get_date_fulfilled() );
	}

	/**
	 * Tests the create method of the order fulfillment data store with invalid entity type.
	 */
	public function test_create_fulfillment_throws_error_on_invalid_entity_type() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( '' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
			)
		);

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Invalid entity type.' );

		$this->data_store->create( $fulfillment );
	}

	/**
	 * Tests the create method of the order fulfillment data store with invalid entity ID.
	 */
	public function test_create_fulfillment_throws_error_on_invalid_entity_id() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
			)
		);

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Invalid entity ID.' );

		$this->data_store->create( $fulfillment );
	}

	/**
	 * Tests the create method of the order fulfillment data store with invalid items.
	 */
	public function test_create_fulfillment_throws_error_on_invalid_items() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_props( array( 'meta_data' => array( '_items' => null ) ) );

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'The fulfillment should contain at least one item.' );

		$this->data_store->create( $fulfillment );
	}

	/**
	 * Tests the create method of the order fulfillment data store with no items.
	 */
	public function test_create_fulfillment_throws_error_on_empty_items() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items( array() );

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'The fulfillment should contain at least one item.' );

		$this->data_store->create( $fulfillment );
	}

	/**
	 * Tests the create method of the order fulfillment data store with invalid item.
	 */
	public function test_create_fulfillment_throws_error_on_invalid_item() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
				array(
					'item_id' => 2,
					// Missing qty.
				),
			)
		);

		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Invalid item.' );

		$this->data_store->create( $fulfillment );
	}

	/**
	 * Tests the read method of the order fulfillment data store.
	 */
	public function test_read_fulfillment() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
				array(
					'item_id' => 2,
					'qty'     => 3,
				),
			)
		);
		$this->data_store->create( $fulfillment );

		$this->assertNotNull( $fulfillment->get_id() );

		$new_fulfillment = new Fulfillment();
		$new_fulfillment->set_id( $fulfillment->get_id() );

		$this->data_store->read( $new_fulfillment );

		$this->assertFulfillmentRecordInDB( $new_fulfillment );
		$this->assertFulfillmentMetaInDB( $new_fulfillment );
	}

	/**
	 * Tests the update method of the order fulfillment data store.
	 */
	public function test_update_fulfillment() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_id( 1 );
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
				array(
					'item_id' => 2,
					'qty'     => 3,
				),
			)
		);
		$this->data_store->create( $fulfillment );

		$fulfillment->set_entity_id( '456' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 3,
					'qty'     => 4,
				),
				array(
					'item_id' => 4,
					'qty'     => 5,
				),
			)
		);

		$this->data_store->update( $fulfillment );

		$this->assertFulfillmentRecordInDB( $fulfillment );
		$this->assertFulfillmentMetaInDB( $fulfillment );
	}

	/**
	 * Tests the delete method of the order fulfillment data store.
	 */
	public function test_delete_fulfillment() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_id( 1 );
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
				array(
					'item_id' => 2,
					'qty'     => 3,
				),
			)
		);
		$this->data_store->create( $fulfillment );

		$this->assertNotNull( $fulfillment->get_id() );
		$this->assertNull( $fulfillment->get_date_deleted() );

		// Cache the metadata before deletion.
		$metadata = $fulfillment->get_meta_data();

		// Cache the ID before deletion.
		$fulfillment_id = $fulfillment->get_id();

		$this->data_store->delete( $fulfillment );
		// The fulfillment should be reset to it's initial state.
		$this->assertEquals( 0, $fulfillment->get_id() );
		$this->assertEquals( null, $fulfillment->get_entity_type() );
		$this->assertEquals( null, $fulfillment->get_entity_id() );
		$this->assertEquals( array(), $fulfillment->get_items() );
		$this->assertEquals( array(), $fulfillment->get_meta_data() );
		$this->assertEquals( null, $fulfillment->get_date_updated() );
		$this->assertEquals( null, $fulfillment->get_date_deleted() );
		$this->assertFulfillmentRecordInDB( $fulfillment, $fulfillment_id, true );
		$this->assertFulfillmentMetaInDB( $fulfillment, $fulfillment_id, $metadata );
	}

	/**
	 * Tests the read_meta method of the order fulfillment data store.
	 */
	public function test_read_fulfillment_meta() {
		$items = array(
			array(
				'item_id' => 1,
				'qty'     => 2,
			),
			array(
				'item_id' => 2,
				'qty'     => 3,
			),
		);

		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items( $items );
		$fulfillment->save();

		$this->assertNotEquals( 0, $fulfillment->get_id() );

		$result = $this->data_store->read_meta( $fulfillment );

		$this->assertIsArray( $result );
		$this->assertCount( 1, $result );
		$this->assertIsObject( $result[0] );
		$this->assertEquals( $items, $result[0]->meta_value );
		$this->assertEquals( '_items', $result[0]->meta_key );
		$this->assertEquals( $fulfillment->get_id(), $result[0]->fulfillment_id );
	}

	/**
	 * Tests the delete_meta method of the order fulfillment data store.
	 */
	public function test_delete_fulfillment_meta() {
		$items = array(
			array(
				'item_id' => 1,
				'qty'     => 2,
			),
			array(
				'item_id' => 2,
				'qty'     => 3,
			),
		);

		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items( $items );
		$fulfillment->save();

		$this->assertNotEquals( 0, $fulfillment->get_id() );

		$meta = $fulfillment->get_meta_data();
		$this->assertCount( 1, $meta );
		$this->assertEquals( '_items', $meta[0]->key );
		$this->assertEquals( $items, $meta[0]->value );
		$this->assertNotNull( $meta[0]->id );

		$this->data_store->delete_meta( $fulfillment, $meta[0] ); // phpcs:ignore

		global $wpdb;
		$db_metadata = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wc_order_fulfillment_meta WHERE fulfillment_id = %d",
				$fulfillment->get_id()
			)
		);
		$this->assertCount( 0, $db_metadata );
	}

	/**
	 * Tests the add_meta method of the order fulfillment data store.
	 */
	public function test_add_fulfillment_meta() {
		$items = array(
			array(
				'item_id' => 1,
				'qty'     => 2,
			),
			array(
				'item_id' => 2,
				'qty'     => 3,
			),
		);

		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items( $items );
		$fulfillment->save();

		$this->assertNotEquals( 0, $fulfillment->get_id() );

		$this->data_store->add_meta(
			$fulfillment,
			new WC_Meta_Data(
				array(
					'key'   => '_new_meta_key',
					'value' => 'new_meta_value',
				)
			)
		);

		global $wpdb;
		$db_metadata = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wc_order_fulfillment_meta WHERE fulfillment_id = %d",
				$fulfillment->get_id()
			)
		);
		foreach ( $db_metadata as $meta ) {
			if ( '_new_meta_key' === $meta->meta_key ) {
				break;
			}
		}

		if ( ! isset( $meta ) ) {
			self::fail( 'Meta not found in database.' );
			return;
		}

		self::assertEquals( 'new_meta_value', json_decode( $meta->meta_value ) );
	}

	/**
	 * Tests the update_meta method of the order fulfillment data store.
	 */
	public function test_update_fulfillment_meta() {
		$items = array(
			array(
				'item_id' => 1,
				'qty'     => 2,
			),
			array(
				'item_id' => 2,
				'qty'     => 3,
			),
		);

		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items( $items );
		$fulfillment->save();

		$this->assertNotEquals( 0, $fulfillment->get_id() );
		$new_items = array(
			array(
				'item_id' => 3,
				'qty'     => 4,
			),
			array(
				'item_id' => 4,
				'qty'     => 5,
			),
		);
		$fulfillment->set_items( $new_items );
		$new_metadata = $fulfillment->get_meta_data();
		$this->assertCount( 1, $new_metadata );
		$this->assertEquals( '_items', $new_metadata[0]->key );

		$result = $this->data_store->update_meta( $fulfillment, $new_metadata[0] );

		$this->assertEquals( 1, $result );
	}

	/**
	 * Tests reading multiple fulfillments.
	 */
	public function test_read_fulfillments() {
		$this->prepare_db_for_test();
		$fulfillments = $this->data_store->read_fulfillments( 'order-fulfillment', '123' );
		$this->assertCount( 2, $fulfillments );
		$this->assertEquals( '123', $fulfillments[0]->get_entity_id() );
		$this->assertEquals( 'order-fulfillment', $fulfillments[0]->get_entity_type() );
		$this->assertEquals(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),

			),
			$fulfillments[0]->get_items(),
		);
		$this->assertEquals( '123', $fulfillments[1]->get_entity_id() );
		$this->assertEquals( 'order-fulfillment', $fulfillments[1]->get_entity_type() );
		$this->assertEquals(
			array(
				array(
					'item_id' => 4,
					'qty'     => 5,
				),
			),
			$fulfillments[1]->get_items(),
		);
	}

	/**
	 * @testdox Reading fulfillments throws when a database query fails.
	 * @testWith ["wc_order_fulfillments"]
	 *           ["wc_order_fulfillment_meta"]
	 *
	 * @param string $table The table whose SELECT query should fail.
	 */
	public function test_read_fulfillments_throws_when_a_query_fails( string $table ): void {
		global $wpdb;
		$this->prepare_db_for_test();

		$break_query = function ( $query ) use ( $table ) {
			if ( 0 === strpos( $query, 'SELECT' ) ) {
				return preg_replace( "/{$table}\b/", "{$table}_missing", $query );
			}
			return $query;
		};
		add_filter( 'query', $break_query );
		$suppress = $wpdb->suppress_errors( true );

		try {
			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'Failed to read fulfillment data.' );

			$this->data_store->read_fulfillments( 'order-fulfillment', '123' );
		} finally {
			remove_filter( 'query', $break_query );
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * @testdox Reading a saved fulfillment reports a failed query instead of a missing fulfillment.
	 */
	public function test_read_throws_when_the_query_fails(): void {
		global $wpdb;
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
			)
		);
		$this->data_store->create( $fulfillment );

		$break_query = function ( $query ) {
			if ( 0 === strpos( $query, 'SELECT' ) ) {
				return preg_replace( '/wc_order_fulfillments\b/', 'wc_order_fulfillments_missing', $query );
			}
			return $query;
		};
		add_filter( 'query', $break_query );
		$suppress = $wpdb->suppress_errors( true );

		try {
			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'Failed to read fulfillment data.' );

			new Fulfillment( $fulfillment->get_id() );
		} finally {
			remove_filter( 'query', $break_query );
			$wpdb->suppress_errors( $suppress );
		}
	}

	/**
	 * Tests that deleted fulfillments can be read by ID.
	 */
	public function test_read_deleted_fulfillment_by_id() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
			)
		);
		$this->data_store->create( $fulfillment );

		$fulfillment_id = $fulfillment->get_id();
		$this->assertNotNull( $fulfillment_id );

		// Delete the fulfillment.
		$this->data_store->delete( $fulfillment );

		// Create a new fulfillment object and try to read the deleted one.
		$deleted_fulfillment = new Fulfillment();
		$deleted_fulfillment->set_id( $fulfillment_id );

		// Should be able to read deleted fulfillment by ID.
		$this->data_store->read( $deleted_fulfillment );

		$this->assertEquals( $fulfillment_id, $deleted_fulfillment->get_id() );
		$this->assertEquals( 'order-fulfillment', $deleted_fulfillment->get_entity_type() );
		$this->assertEquals( '123', $deleted_fulfillment->get_entity_id() );
		$this->assertNotNull( $deleted_fulfillment->get_date_deleted() );
	}

	/**
	 * Tests that deleted fulfillments cannot be updated.
	 */
	public function test_update_deleted_fulfillment_fails() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
			)
		);
		$this->data_store->create( $fulfillment );

		$fulfillment_id = $fulfillment->get_id();
		$this->assertNotNull( $fulfillment_id );

		// Delete the fulfillment.
		$this->data_store->delete( $fulfillment );

		// Create a new fulfillment object and read the deleted one.
		$deleted_fulfillment = new Fulfillment();
		$deleted_fulfillment->set_id( $fulfillment_id );
		$this->data_store->read( $deleted_fulfillment );

		// Try to update the deleted fulfillment - should not affect any rows.
		$deleted_fulfillment->set_entity_id( '456' );
		$deleted_fulfillment->set_status( 'fulfilled' );

		// Update should not throw an error but should not affect any rows.
		$this->data_store->update( $deleted_fulfillment );

		// Verify the database record was not updated.
		global $wpdb;
		$record = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wc_order_fulfillments WHERE fulfillment_id = %d",
				$fulfillment_id
			)
		);

		$this->assertNotNull( $record );
		$this->assertEquals( '123', $record->entity_id ); // Should still be original value.
		$this->assertEquals( 'unfulfilled', $record->status ); // Should still be original value.
		$this->assertNotNull( $record->date_deleted ); // Should still be deleted.
	}

	/**
	 * Tests that deleting an already deleted fulfillment returns early without side effects.
	 */
	public function test_delete_already_deleted_fulfillment_returns_early() {
		$fulfillment = new Fulfillment();
		$fulfillment->set_entity_type( 'order-fulfillment' );
		$fulfillment->set_entity_id( '123' );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
			)
		);
		$this->data_store->create( $fulfillment );

		$fulfillment_id = $fulfillment->get_id();
		$this->assertNotNull( $fulfillment_id );

		// Delete the fulfillment the first time.
		$this->data_store->delete( $fulfillment );

		// At this point, the fulfillment object should be reset.
		$this->assertEquals( 0, $fulfillment->get_id() );

		// Read the deleted fulfillment back.
		$deleted_fulfillment = new Fulfillment();
		$deleted_fulfillment->set_id( $fulfillment_id );
		$this->data_store->read( $deleted_fulfillment );

		$first_deletion_time = $deleted_fulfillment->get_date_deleted();
		$this->assertNotNull( $first_deletion_time );

		// Track action calls to verify hooks are not called on second delete.
		$before_delete_called = false;
		$after_delete_called  = false;

		add_action(
			'woocommerce_fulfillment_before_delete',
			function () use ( &$before_delete_called ) {
				$before_delete_called = true;
			}
		);

		add_action(
			'woocommerce_fulfillment_after_delete',
			function () use ( &$after_delete_called ) {
				$after_delete_called = true;
			}
		);

		// Try to delete the already deleted fulfillment - should return early.
		$this->data_store->delete( $deleted_fulfillment );

		// Verify hooks were not called.
		$this->assertFalse( $before_delete_called );
		$this->assertFalse( $after_delete_called );

		// Verify the fulfillment object was not reset again.
		$this->assertEquals( $fulfillment_id, $deleted_fulfillment->get_id() );
		$this->assertEquals( 'order-fulfillment', $deleted_fulfillment->get_entity_type() );
		$this->assertEquals( '123', $deleted_fulfillment->get_entity_id() );
		$this->assertEquals( $first_deletion_time, $deleted_fulfillment->get_date_deleted() );

		// Verify the database record was not modified.
		global $wpdb;
		$record = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wc_order_fulfillments WHERE fulfillment_id = %d",
				$fulfillment_id
			)
		);

		$this->assertNotNull( $record );
		$this->assertEquals( $first_deletion_time, $record->date_deleted );
	}

	/**
	 * Create a test fulfillment and save it to the database.
	 *
	 * @param string $entity_type The entity type.
	 * @param string $entity_id The entity ID.
	 * @param array  $items The items to fulfill.
	 *
	 * @return Fulfillment The created fulfillment object.
	 */
	private function create_test_fulfillment( string $entity_type, string $entity_id, array $items ) {
		$fulfillment = new Fulfillment();
		$fulfillment->set_id( 0 );
		$fulfillment->set_entity_type( $entity_type );
		$fulfillment->set_entity_id( $entity_id );
		$fulfillment->set_status( 'unfulfilled' );
		$fulfillment->set_items( $items );
		$fulfillment->save();

		$this->assertNotEquals( 0, $fulfillment->get_id() );

		$this->assertFulfillmentRecordInDB( $fulfillment );
		$this->assertFulfillmentMetaInDB( $fulfillment );

		return $fulfillment;
	}

	/**
	 * Creates fulfillment records in the database for testing.
	 */
	private function prepare_db_for_test() {
		$this->create_test_fulfillment(
			'order-fulfillment',
			'123',
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
			)
		);
		$this->create_test_fulfillment(
			'order-fulfillment',
			'456',
			array(
				array(
					'item_id' => 2,
					'qty'     => 3,
				),
			)
		);
		$this->create_test_fulfillment(
			'order-fulfillment',
			'789',
			array(
				array(
					'item_id' => 3,
					'qty'     => 4,
				),
			)
		);
		$this->create_test_fulfillment(
			'order-fulfillment',
			'123',
			array(
				array(
					'item_id' => 4,
					'qty'     => 5,
				),
			)
		);
		$this->create_test_fulfillment(
			'order-fulfillment',
			'456',
			array(
				array(
					'item_id' => 5,
					'qty'     => 6,
				),
			)
		);
	}

	/**
	 * Asserts that a fulfillment record exists in the database.
	 *
	 * @param Fulfillment $fulfillment The fulfillment object.
	 * @param int         $deleted_id  The ID of the deleted record.
	 * @param bool        $is_deleted  Whether the record is deleted.
	 */
	private function assertFulfillmentRecordInDB( Fulfillment $fulfillment, int $deleted_id = 0, bool $is_deleted = false ) {
		global $wpdb;

		$fulfillment_id = $is_deleted ? $deleted_id : $fulfillment->get_id();
		$record         = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wc_order_fulfillments WHERE fulfillment_id = %d",
				$fulfillment_id
			)
		);

		if ( ! $is_deleted ) {
			$this->assertNotNull( $record );
			$this->assertEquals( $fulfillment->get_entity_type(), $record->entity_type );
			$this->assertEquals( $fulfillment->get_entity_id(), $record->entity_id );
			$this->assertEquals( $fulfillment->get_date_updated(), $record->date_updated );
			$this->assertEquals( $fulfillment->get_date_deleted(), $record->date_deleted );
		} else {
			$this->assertNotNull( $record );
			$this->assertNotEquals( $fulfillment->get_id(), $record->fulfillment_id );
			$this->assertNotEquals( null, $record->date_deleted );
		}
	}

	/**
	 * Asserts that a fulfillment record metadata matches the expected value.
	 *
	 * @param Fulfillment $fulfillment The fulfillment object.
	 * @param int         $deleted_id  The ID of the deleted record, if deleted.
	 * @param array|null  $metadata    The metadata to check.
	 */
	private function assertFulfillmentMetaInDB( Fulfillment $fulfillment, int $deleted_id = 0, ?array $metadata = null ) {
		global $wpdb;

		$fulfillment_id = 0 === $deleted_id ? $fulfillment->get_id() : $deleted_id;

		if ( null === $metadata ) {
			$metadata = $fulfillment->get_meta_data();
		}

		$records = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wc_order_fulfillment_meta WHERE fulfillment_id = %d",
				$fulfillment_id,
			),
			OBJECT
		);

		foreach ( $metadata as $meta ) {
			$meta_key   = $meta->key;
			$meta_value = $meta->value;
			$record     = array_filter(
				$records,
				function ( $record ) use ( $meta_key ) {
					return $record->meta_key === $meta_key;
				}
			);

			$this->assertNotEmpty( $record, "$meta_key is empty" );
			$this->assertEquals( $meta_value, json_decode( reset( $record )->meta_value, true ) );
		}
	}

	/**
	 * @testdox Should hard-delete all fulfillment records and metadata for a given entity.
	 */
	public function test_delete_by_entity(): void {
		global $wpdb;

		$entity_id   = '999';
		$entity_type = 'order-fulfillment';

		$fulfillment1 = new Fulfillment();
		$fulfillment1->set_entity_type( $entity_type );
		$fulfillment1->set_entity_id( (string) $entity_id );
		$fulfillment1->set_status( 'unfulfilled' );
		$fulfillment1->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 2,
				),
			)
		);
		$fulfillment1->save();

		$fulfillment2 = new Fulfillment();
		$fulfillment2->set_entity_type( $entity_type );
		$fulfillment2->set_entity_id( (string) $entity_id );
		$fulfillment2->set_status( 'fulfilled' );
		$fulfillment2->set_items(
			array(
				array(
					'item_id' => 3,
					'qty'     => 1,
				),
			)
		);
		$fulfillment2->save();

		$this->assertGreaterThan( 0, $fulfillment1->get_id() );
		$this->assertGreaterThan( 0, $fulfillment2->get_id() );

		$rows_deleted = $this->data_store->delete_by_entity( $entity_type, $entity_id );

		$this->assertSame( 2, $rows_deleted, 'Should have deleted 2 fulfillment records' );

		$remaining = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_fulfillments WHERE entity_type = %s AND entity_id = %s",
				$entity_type,
				$entity_id
			)
		);
		$this->assertSame( '0', $remaining, 'No fulfillment records should remain' );

		$remaining_meta = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_fulfillment_meta WHERE fulfillment_id IN (%d, %d)",
				$fulfillment1->get_id(),
				$fulfillment2->get_id()
			)
		);
		$this->assertSame( '0', $remaining_meta, 'No fulfillment metadata should remain' );
	}

	/**
	 * @testdox Should not affect fulfillments belonging to other entities.
	 */
	public function test_delete_by_entity_does_not_affect_other_entities(): void {
		global $wpdb;

		$entity_type = 'order-fulfillment';

		$fulfillment_to_delete = new Fulfillment();
		$fulfillment_to_delete->set_entity_type( $entity_type );
		$fulfillment_to_delete->set_entity_id( '100' );
		$fulfillment_to_delete->set_status( 'unfulfilled' );
		$fulfillment_to_delete->set_items(
			array(
				array(
					'item_id' => 1,
					'qty'     => 1,
				),
			)
		);
		$fulfillment_to_delete->save();

		$fulfillment_to_keep = new Fulfillment();
		$fulfillment_to_keep->set_entity_type( $entity_type );
		$fulfillment_to_keep->set_entity_id( '200' );
		$fulfillment_to_keep->set_status( 'unfulfilled' );
		$fulfillment_to_keep->set_items(
			array(
				array(
					'item_id' => 2,
					'qty'     => 1,
				),
			)
		);
		$fulfillment_to_keep->save();

		$this->data_store->delete_by_entity( $entity_type, '100' );

		$remaining = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_fulfillments WHERE entity_type = %s AND entity_id = %s",
				$entity_type,
				'200'
			)
		);
		$this->assertSame( '1', $remaining, 'Fulfillments for other entities should not be affected' );
	}

	/**
	 * @testdox Should return zero when no fulfillments exist for the entity.
	 */
	public function test_delete_by_entity_returns_zero_when_no_records(): void {
		$rows_deleted = $this->data_store->delete_by_entity( 'order-fulfillment', '12345' );

		$this->assertSame( 0, $rows_deleted );
	}
}
