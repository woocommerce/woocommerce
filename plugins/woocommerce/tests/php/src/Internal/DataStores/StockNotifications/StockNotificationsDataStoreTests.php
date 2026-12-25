<?php

declare( strict_types = 1 );
namespace Automattic\WooCommerce\Tests\Internal\DataStores\StockNotifications;

use Automattic\WooCommerce\Internal\StockNotifications\Notification;
use Automattic\WooCommerce\Internal\DataStores\StockNotifications\StockNotificationsDataStore;

use Automattic\WooCommerce\Internal\StockNotifications\Enums\NotificationCancellationSource;
use Automattic\WooCommerce\Internal\StockNotifications\Enums\NotificationStatus;
use Automattic\WooCommerce\Tests\Internal\StockNotifications\StockNotificationsFeatureTrait;

/**
 * Class StockNotificationsDataStoreTests.
 */
class StockNotificationsDataStoreTests extends \WC_Unit_Test_Case {

	use StockNotificationsFeatureTrait;

	/**
	 * The data store instance.
	 *
	 * @var StockNotificationsDataStore
	 */
	private $data_store;

	/**
	 * Set up the test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->enable_stock_notifications_feature();
		$this->data_store = wc_get_container()->get( StockNotificationsDataStore::class );
	}

	/**
	 * Tear down the test.
	 */
	public function tearDown(): void {
		// Clean up all notifications.
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}wc_stock_notificationmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}wc_stock_notifications" );
		$this->restore_stock_notifications_feature_option();
		parent::tearDown();
	}

	/**
	 * Test that the stock notification data store is registered.
	 */
	public function test_stock_notification_data_store_is_registered() {
		$store = new \WC_Data_Store( 'stock_notification' );
		$this->assertTrue( is_callable( array( $store, 'read' ) ) );
		$this->assertEquals( StockNotificationsDataStore::class, $store->get_current_class_name() );
	}

	/**
	 * Test creating a notification with all properties.
	 */
	public function test_create_notification_with_all_properties() {
		$notification = new Notification();

		// Set all properties.
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->set_user_email( 'test@test.com' );
		$notification->set_status( NotificationStatus::ACTIVE );
		$notification->set_date_created( '2024-01-01 00:00:00' );
		$notification->set_date_modified( '2024-02-01 00:00:00' );
		$notification->set_date_confirmed( '2024-04-01 00:00:00' );
		$notification->set_date_notified( '2024-05-01 00:00:00' );
		$notification->set_date_last_attempt( '2024-06-01 00:00:00' );
		$notification->set_date_cancelled( '2024-07-01 00:00:00' );
		$notification->set_cancellation_source( NotificationCancellationSource::USER );

		$notification->save();

		// Verify all properties were saved correctly.
		$this->assertGreaterThan( 0, $notification->get_id() );
		$this->assertEquals( 1, $notification->get_product_id() );
		$this->assertEquals( 1, $notification->get_user_id() );
		$this->assertEquals( 'test@test.com', $notification->get_user_email() );
		$this->assertEquals( NotificationStatus::ACTIVE, $notification->get_status() );
		$this->assertEquals( '2024-01-01 00:00:00', $notification->get_date_created()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( '2024-02-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( '2024-04-01 00:00:00', $notification->get_date_confirmed()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( '2024-05-01 00:00:00', $notification->get_date_notified()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( '2024-06-01 00:00:00', $notification->get_date_last_attempt()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( '2024-07-01 00:00:00', $notification->get_date_cancelled()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( NotificationCancellationSource::USER, $notification->get_cancellation_source() );
	}

	/**
	 * Test validation requirements for creating a notification.
	 */
	public function test_create_notification_validation() {
		$notification = new Notification();

		// Test missing product_id.
		$result = $notification->save();
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'stock_notification_validation_error', $result->get_error_code() );

		// Test missing user_id and user_email.
		$notification->set_product_id( 1 );
		$result = $notification->save();
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'stock_notification_validation_error', $result->get_error_code() );
	}

	/**
	 * Test default data.
	 */
	public function test_default_notification_data() {

		$notification = new Notification();
		$this->assertEquals( 0, $notification->get_id() );
		$this->assertEquals( null, $notification->get_product_id() );
		$this->assertEquals( null, $notification->get_user_id() );
		$this->assertEquals( null, $notification->get_user_email() );
		$this->assertEquals( NotificationStatus::PENDING, $notification->get_status() );
		$this->assertEquals( null, $notification->get_date_created() );
		$this->assertEquals( null, $notification->get_date_modified() );
		$this->assertEquals( null, $notification->get_date_confirmed() );
		$this->assertEquals( null, $notification->get_date_notified() );
		$this->assertEquals( null, $notification->get_date_last_attempt() );
		$this->assertEquals( null, $notification->get_date_cancelled() );
		$this->assertEquals( null, $notification->get_cancellation_source() );
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->save();

		$this->assertGreaterThan( 0, $notification->get_id() );
		$this->assertEquals( 1, $notification->get_product_id() );
		$this->assertEquals( 1, $notification->get_user_id() );
		$this->assertEquals( null, $notification->get_user_email() );
		$this->assertEquals( NotificationStatus::PENDING, $notification->get_status() );
		$this->assertEqualsWithDelta( 5, $notification->get_date_created()->getTimestamp(), time() );
		$this->assertEqualsWithDelta( 5, $notification->get_date_modified()->getTimestamp(), time() );
		$this->assertEquals( null, $notification->get_date_confirmed() );
		$this->assertEquals( null, $notification->get_date_notified() );
		$this->assertEquals( null, $notification->get_date_last_attempt() );
		$this->assertEquals( null, $notification->get_date_cancelled() );
		$this->assertEquals( null, $notification->get_cancellation_source() );
	}

	/**
	 * Test updating a notification with all properties.
	 */
	public function test_update_notification() {
		// Create initial notification.
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->set_user_email( 'test@test.com' );
		$notification->set_date_created( '2024-01-01 00:00:00' );
		$notification->set_date_modified( '2024-01-01 00:00:00' );
		$notification->save();

		// Verify dates.
		$this->assertEquals( '2024-01-01 00:00:00', $notification->get_date_created()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );

		// Update all properties.
		$notification->set_product_id( 2 );
		$notification->set_user_id( 2 );
		$notification->set_user_email( 'test2@test.com' );
		$notification->set_status( NotificationStatus::ACTIVE );
		$notification->set_date_confirmed( '2024-01-02 00:00:00' );
		$notification->set_date_notified( '2024-01-03 00:00:00' );
		$notification->set_date_last_attempt( '2024-01-04 00:00:00' );
		$notification->set_date_cancelled( '2024-01-05 00:00:00' );
		$notification->set_cancellation_source( NotificationCancellationSource::ADMIN );
		$notification->save();

		// Verify all properties were updated correctly.
		$this->assertEquals( 2, $notification->get_product_id() );
		$this->assertEquals( 2, $notification->get_user_id() );
		$this->assertEquals( 'test2@test.com', $notification->get_user_email() );
		$this->assertEquals( NotificationStatus::ACTIVE, $notification->get_status() );
		$this->assertEquals( '2024-01-02 00:00:00', $notification->get_date_confirmed()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( '2024-01-03 00:00:00', $notification->get_date_notified()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( '2024-01-04 00:00:00', $notification->get_date_last_attempt()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( '2024-01-05 00:00:00', $notification->get_date_cancelled()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( NotificationCancellationSource::ADMIN, $notification->get_cancellation_source() );

		// Verify modified date is updated.
		$this->assertEquals( '2024-01-01 00:00:00', $notification->get_date_created()->format( 'Y-m-d H:i:s' ) );
		$this->assertNotEquals( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Test deleting a notification.
	 */
	public function test_delete_notification() {
		// Create a notification.
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->save();

		$notification_id = $notification->get_id();
		$this->assertGreaterThan( 0, $notification_id );

		// Delete the notification.
		$notification->delete();

		// Verify the notification was deleted.
		$this->assertEquals( 0, $notification->get_id() );

		// Try to read the deleted notification.
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Stock notification not found' );
		new Notification( $notification_id );
	}

	/**
	 * @testdox Should fire woocommerce_new_stock_notification with the ID once a notification is created.
	 */
	public function test_create_fires_new_stock_notification_action(): void {
		$fired = array();
		add_action(
			'woocommerce_new_stock_notification',
			function ( $id, $notification ) use ( &$fired ) {
				$fired[] = array( $id, $notification );
			},
			10,
			2
		);

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_email( 'test@test.com' );
		$notification->save();

		$this->assertCount( 1, $fired );
		$this->assertSame( $notification->get_id(), $fired[0][0] );
		$this->assertSame( $notification, $fired[0][1] );

		// Updating the same notification does not fire it again.
		$notification->set_status( NotificationStatus::ACTIVE );
		$notification->save();
		$this->assertCount( 1, $fired );
	}

	/**
	 * @testdox Should fire woocommerce_update_stock_notification with the ID once a notification is updated.
	 */
	public function test_update_fires_update_stock_notification_action(): void {
		$fired = array();
		add_action(
			'woocommerce_update_stock_notification',
			function ( $id, $notification ) use ( &$fired ) {
				$fired[] = array( 'update', $id, $notification );
			},
			10,
			2
		);
		add_action(
			'woocommerce_stock_notification_status_changed',
			function ( $id ) use ( &$fired ) {
				$fired[] = array( 'status_changed', $id );
			}
		);

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_email( 'test@test.com' );
		$notification->save();
		$this->assertCount( 0, $fired, 'Creating does not fire an update.' );

		$notification->set_user_email( 'other@test.com' );
		$notification->save();
		$this->assertSame( array( array( 'update', $notification->get_id(), $notification ) ), $fired );

		// A status change fires the update action first, then the status change.
		$fired = array();
		$notification->set_status( NotificationStatus::ACTIVE );
		$notification->save();
		$this->assertSame( array( 'update', 'status_changed' ), array_column( $fired, 0 ) );

		// The admin list table updates through the data store directly.
		$fired = array();
		$notification->set_product_id( 2 );
		$this->data_store->update( $notification );
		$this->assertCount( 1, $fired );
		$this->assertSame( $notification->get_id(), $fired[0][1] );
	}

	/**
	 * @testdox Should fire woocommerce_stock_notification_status_changed only when a different status is persisted.
	 */
	public function test_update_fires_status_changed_action(): void {
		$fired = array();
		add_action(
			'woocommerce_stock_notification_status_changed',
			function ( $id, $from, $to, $notification ) use ( &$fired ) {
				$fired[] = array( $id, $from, $to, $notification );
			},
			10,
			4
		);

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_email( 'test@test.com' );
		$notification->save();
		$this->assertCount( 0, $fired, 'Creating does not fire a status change.' );

		// A non-status change does not fire it.
		$notification->set_product_id( 2 );
		$notification->save();
		$this->assertCount( 0, $fired );

		// Re-setting the current status does not fire it.
		$notification->set_status( NotificationStatus::PENDING );
		$notification->save();
		$this->assertCount( 0, $fired );

		$notification->set_status( NotificationStatus::ACTIVE );
		$notification->save();
		$this->assertCount( 1, $fired );
		$this->assertSame( array( $notification->get_id(), NotificationStatus::PENDING, NotificationStatus::ACTIVE, $notification ), $fired[0] );

		// The admin list table updates through the data store directly.
		$notification->set_status( NotificationStatus::CANCELLED );
		$this->data_store->update( $notification );
		$this->assertCount( 2, $fired );
		$this->assertSame( NotificationStatus::ACTIVE, $fired[1][1] );
		$this->assertSame( NotificationStatus::CANCELLED, $fired[1][2] );
		$this->assertSame( NotificationStatus::CANCELLED, $fired[1][3]->get_status() );

		// An update-action listener that changes the status in memory does not affect the persisted pair.
		add_action(
			'woocommerce_update_stock_notification',
			function ( $id, $notification ) {
				$notification->set_status( NotificationStatus::CANCELLED );
			},
			10,
			2
		);
		$notification->set_status( NotificationStatus::ACTIVE );
		$notification->save();
		$this->assertCount( 3, $fired );
		$this->assertSame( NotificationStatus::CANCELLED, $fired[2][1] );
		$this->assertSame( NotificationStatus::ACTIVE, $fired[2][2] );
	}

	/**
	 * @testdox Should fire woocommerce_delete_stock_notification with the ID once a notification is deleted.
	 */
	public function test_delete_fires_delete_stock_notification_action(): void {
		$fired = array();
		add_action(
			'woocommerce_delete_stock_notification',
			function ( $id, $notification ) use ( &$fired ) {
				$fired[] = array( $id, $notification );
			},
			10,
			2
		);

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_email( 'test@test.com' );
		$notification->save();
		$notification_id = $notification->get_id();

		$notification->delete();
		$this->assertCount( 1, $fired );
		$this->assertSame( $notification_id, $fired[0][0] );
		$this->assertSame( $notification, $fired[0][1] );

		// Deleting a row that is already gone does not fire it.
		$notification->set_id( $notification_id );
		$this->data_store->delete( $notification );
		$this->assertCount( 1, $fired );

		// The admin list table deletes through the data store directly.
		$other = new Notification();
		$other->set_product_id( 1 );
		$other->set_user_email( 'other@test.com' );
		$other->save();
		$this->data_store->delete( $other );
		$this->assertCount( 2, $fired );
		$this->assertSame( $other->get_id(), $fired[1][0] );
	}

	/**
	 * Test reading a non-existent notification.
	 */
	public function test_read_nonexistent_notification() {
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Stock notification not found' );
		new Notification( 999999 );
	}

	/**
	 * Test adding a meta to a notification.
	 */
	public function test_add_meta_to_notification() {
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->add_meta_data( 'test_meta', 'test_value' );
		$notification->save();

		$this->assertEquals( 'test_value', $notification->get_meta( 'test_meta' ) );

		// Refresh the notification.
		$notification = new Notification( $notification->get_id() );
		$this->assertEquals( 'test_value', $notification->get_meta( 'test_meta' ) );
	}

	/**
	 * Test updating a meta for a notification.
	 */
	public function test_update_meta_for_notification() {
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->save();

		// Refetch the notification.
		$notification = new Notification( $notification->get_id() );
		$notification->add_meta_data( 'test_meta', 'test_value' );
		$notification->save();

		$notification = new Notification( $notification->get_id() );
		$this->assertEquals( 'test_value', $notification->get_meta( 'test_meta' ) );
		$notification->update_meta_data( 'test_meta', 'updated_value' );
		$notification->save();

		// Refetch the notification.
		$notification = new Notification( $notification->get_id() );

		$this->assertEquals( 'updated_value', $notification->get_meta( 'test_meta' ) );
	}

	/**
	 * Test deleting a meta for a notification.
	 */
	public function test_delete_meta_for_notification() {
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->add_meta_data( 'test_meta', 'test_value' );
		$notification->save();

		$notification = new Notification( $notification->get_id() );
		$this->assertEquals( 'test_value', $notification->get_meta( 'test_meta' ) );
		$notification->delete_meta_data( 'test_meta' );
		$this->assertFalse( $notification->meta_exists( 'test_meta' ) );
		$notification->save();

		$notification = new Notification( $notification->get_id() );
		$this->assertFalse( $notification->meta_exists( 'test_meta' ) );
		$this->assertEquals( '', $notification->get_meta( 'test_meta' ) );
	}

	/**
	 * Test the modified date is updated when meta is changed.
	 */
	public function test_modified_date_is_updated_when_meta_is_added() {
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->set_date_created( '2024-01-01 00:00:00' );
		$notification->set_date_modified( '2024-01-01 00:00:00' );
		$notification->save();

		$notification = new Notification( $notification->get_id() );
		$this->assertEquals( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( '', $notification->get_meta( 'test_meta' ) );
		$notification->add_meta_data( 'test_meta', 'test_value' );
		$fired = did_action( 'woocommerce_update_stock_notification' );
		$notification->save();

		$this->assertSame( 1, did_action( 'woocommerce_update_stock_notification' ) - $fired, 'A meta-only save fires the update action once.' );
		$this->assertSame( 1, $this->count_meta_rows( $notification->get_id(), 'test_meta' ), 'The added meta is stored once.' );
		$notification = new Notification( $notification->get_id() );
		$this->assertNotEquals( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Test the modified date is updated when meta is changed.
	 */
	public function test_modified_date_is_updated_when_meta_is_changed() {
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->set_date_created( '2024-01-01 00:00:00' );
		$notification->set_date_modified( '2024-01-01 00:00:00' );
		$notification->add_meta_data( 'test_meta', 'test_value' );
		$notification->save();

		$this->assertEquals( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
		$notification = new Notification( $notification->get_id() );
		$this->assertEquals( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
		$this->assertEquals( 'test_value', $notification->get_meta( 'test_meta' ) );
		$notification->update_meta_data( 'test_meta', 'updated_value' );
		$fired = did_action( 'woocommerce_update_stock_notification' );
		$notification->save();

		$this->assertSame( 1, did_action( 'woocommerce_update_stock_notification' ) - $fired, 'A meta-only save fires the update action once.' );
		$notification = new Notification( $notification->get_id() );
		$this->assertEquals( 'updated_value', $notification->get_meta( 'test_meta' ) );
		$this->assertNotEquals( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Test the modified date is updated when meta is deleted.
	 */
	public function test_modified_date_is_updated_when_meta_is_deleted() {
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->set_date_created( '2024-01-01 00:00:00' );
		$notification->set_date_modified( '2024-01-01 00:00:00' );
		$notification->add_meta_data( 'test_meta', 'test_value' );
		$notification->save();

		$notification = new Notification( $notification->get_id() );
		$this->assertEquals( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
		$notification->delete_meta_data( 'test_meta' );
		$fired = did_action( 'woocommerce_update_stock_notification' );
		$notification->save();

		$this->assertSame( 1, did_action( 'woocommerce_update_stock_notification' ) - $fired, 'A meta-only save fires the update action once.' );
		$this->assertSame( 0, $this->count_meta_rows( $notification->get_id(), 'test_meta' ) );
		$notification = new Notification( $notification->get_id() );
		$this->assertNotEquals( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * @testdox Should save prop and meta changes together with one update action.
	 */
	public function test_prop_and_meta_changes_save_with_one_update_action(): void {
		$notification = $this->create_notification_modified_in_the_past();
		$notification->set_status( NotificationStatus::ACTIVE );
		$notification->add_meta_data( 'test_meta', 'test_value' );
		$fired = did_action( 'woocommerce_update_stock_notification' );
		$notification->save();

		$this->assertSame( 1, did_action( 'woocommerce_update_stock_notification' ) - $fired );
		$notification = new Notification( $notification->get_id() );
		$this->assertSame( NotificationStatus::ACTIVE, $notification->get_status() );
		$this->assertSame( 'test_value', $notification->get_meta( 'test_meta' ) );
		$this->assertNotEquals( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * @testdox Should keep an explicitly set modified date when meta also changes.
	 */
	public function test_explicit_modified_date_is_kept_when_meta_changes(): void {
		$notification = $this->create_notification_modified_in_the_past();
		$notification->set_date_modified( '2025-01-01 00:00:00' );
		$notification->add_meta_data( 'test_meta', 'test_value' );
		$notification->save();

		$notification = new Notification( $notification->get_id() );
		$this->assertSame( '2025-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * @testdox Should fire the update action once and leave the modified date alone when a save has no changes.
	 */
	public function test_save_without_changes_keeps_modified_date(): void {
		$notification = $this->create_notification_modified_in_the_past();
		$fired        = did_action( 'woocommerce_update_stock_notification' );
		$notification->save();

		$this->assertSame( 1, did_action( 'woocommerce_update_stock_notification' ) - $fired );
		$notification = new Notification( $notification->get_id() );
		$this->assertSame( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * @testdox Should report no meta changes when meta was never read.
	 */
	public function test_has_meta_changes_is_false_when_meta_was_never_read(): void {
		$notification = $this->create_notification_modified_in_the_past();

		$this->assertFalse( $notification->has_meta_changes() );
	}

	/**
	 * @testdox Should report no meta changes for unchanged loaded meta.
	 */
	public function test_has_meta_changes_is_false_for_unchanged_loaded_meta(): void {
		$notification = $this->create_notification_modified_in_the_past();
		$notification->add_meta_data( 'test_meta', 'test_value' );
		$notification->save();

		$notification = new Notification( $notification->get_id() );
		$notification->get_meta( 'test_meta' );

		$this->assertFalse( $notification->has_meta_changes() );
	}

	/**
	 * @testdox Should report no meta changes when meta is added and deleted before saving.
	 */
	public function test_has_meta_changes_is_false_when_meta_is_added_then_deleted_before_save(): void {
		$notification = $this->create_notification_modified_in_the_past();
		$notification->add_meta_data( 'test_meta', 'test_value' );
		$this->assertTrue( $notification->has_meta_changes() );

		$notification->delete_meta_data( 'test_meta' );
		$this->assertFalse( $notification->has_meta_changes() );

		$notification->save();
		$notification = new Notification( $notification->get_id() );
		$this->assertSame( '2024-01-01 00:00:00', $notification->get_date_modified()->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * @testdox Should store a first unsubscribe key on an existing notification once.
	 */
	public function test_first_unsubscribe_key_is_stored_once(): void {
		$notification = $this->create_notification_modified_in_the_past();
		$notification->get_unsubscribe_key( true );

		$this->assertSame( 1, $this->count_meta_rows( $notification->get_id(), 'unsubscribe_action_key' ) );
	}

	/**
	 * @testdox Should store every prop in its own column on create and update.
	 */
	public function test_every_prop_round_trips_through_its_column_on_create_and_update(): void {
		$created = array(
			'product_id'          => 1,
			'user_id'             => 1,
			'user_email'          => 'first@example.com',
			'status'              => NotificationStatus::ACTIVE,
			'date_created'        => '2024-01-01 00:00:00',
			'date_modified'       => '2024-02-01 00:00:00',
			'date_confirmed'      => '2024-03-01 00:00:00',
			'date_last_attempt'   => '2024-04-01 00:00:00',
			'date_notified'       => '2024-05-01 00:00:00',
			'date_cancelled'      => '2024-06-01 00:00:00',
			'cancellation_source' => NotificationCancellationSource::USER,
		);
		$updated = array(
			'product_id'          => 2,
			'user_id'             => 2,
			'user_email'          => 'second@example.com',
			'status'              => NotificationStatus::CANCELLED,
			'date_created'        => '2025-01-01 00:00:00',
			'date_modified'       => '2025-02-01 00:00:00',
			'date_confirmed'      => '2025-03-01 00:00:00',
			'date_last_attempt'   => '2025-04-01 00:00:00',
			'date_notified'       => '2025-05-01 00:00:00',
			'date_cancelled'      => '2025-06-01 00:00:00',
			'cancellation_source' => NotificationCancellationSource::ADMIN,
		);

		$notification = new Notification();
		$notification->set_props( $created );
		$notification->save();
		$this->assert_reloaded_props( $notification->get_id(), $created );

		$notification = new Notification( $notification->get_id() );
		$notification->set_props( $updated );
		$notification->save();
		$this->assert_reloaded_props( $notification->get_id(), $updated );
	}

	/**
	 * @testdox Should save a change to only the created date.
	 */
	public function test_update_saves_created_date_only_change(): void {
		$notification = $this->create_notification_modified_in_the_past();
		$notification->set_date_created( '2023-01-01 00:00:00' );
		$notification->save();

		$notification = new Notification( $notification->get_id() );
		$this->assertSame( '2023-01-01 00:00:00', $notification->get_date_created()->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * @testdox Should keep a column changed in the database since load when a stale object saves another prop.
	 */
	public function test_update_keeps_columns_changed_since_load(): void {
		global $wpdb;

		$notification = $this->create_notification_modified_in_the_past();
		$wpdb->update(
			$this->data_store->get_table_name(),
			array( 'date_last_attempt_gmt' => '2025-03-01 10:00:00' ),
			array( 'id' => $notification->get_id() )
		);

		$notification->set_user_email( 'new@example.com' );
		$notification->save();

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT user_email, date_last_attempt_gmt FROM {$wpdb->prefix}wc_stock_notifications WHERE id = %d", $notification->get_id() ) );
		$this->assertSame( 'new@example.com', $row->user_email, 'The changed prop should be saved.' );
		$this->assertSame( '2025-03-01 10:00:00', $row->date_last_attempt_gmt, 'A column the object did not change should keep its newer value.' );
	}

	/**
	 * @testdox Should not overwrite a status saved by another object with the stale object's value.
	 */
	public function test_update_from_stale_object_keeps_status_saved_by_another_object(): void {
		$stale = $this->create_notification_modified_in_the_past();
		$fresh = new Notification( $stale->get_id() );
		$fresh->set_status( NotificationStatus::CANCELLED );
		$fresh->save();

		$stale->set_user_email( 'new@example.com' );
		$stale->save();

		$notification = new Notification( $stale->get_id() );
		$this->assertSame( NotificationStatus::CANCELLED, $notification->get_status() );
		$this->assertSame( 'new@example.com', $notification->get_user_email() );
	}

	/**
	 * Test querying notifications.
	 */
	public function test_query_notifications() {

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->save();

		$notifications = $this->data_store->query(
			array(
				'product_id' => 1,
				'user_id'    => 1,
			)
		);
		$this->assertCount( 1, $notifications );
	}

	/**
	 * Test querying notifications with a status.
	 */
	public function test_query_notifications_with_status() {

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->set_status( NotificationStatus::ACTIVE );
		$notification->save();

		$notification_2 = new Notification();
		$notification_2->set_product_id( 1 );
		$notification_2->set_user_id( 2 );
		$notification_2->save();

		$notifications = $this->data_store->query(
			array(
				'status' => NotificationStatus::ACTIVE,
			)
		);
		$this->assertCount( 1, $notifications );
	}

	/**
	 * Test querying notifications with a product ID.
	 */
	public function test_query_notifications_with_product_id() {

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->save();

		$notification_2 = new Notification();
		$notification_2->set_product_id( 2 );
		$notification_2->set_user_id( 2 );
		$notification_2->save();

		$notifications = $this->data_store->query(
			array(
				'product_id' => 1,
			)
		);
		$this->assertCount( 1, $notifications );
	}

	/**
	 * Test querying notifications with a user ID.
	 */
	public function test_query_notifications_with_user_id() {

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->save();

		$notification_2 = new Notification();
		$notification_2->set_product_id( 1 );
		$notification_2->set_user_id( 2 );
		$notification_2->save();

		$notifications = $this->data_store->query(
			array(
				'user_id' => 1,
			)
		);
		$this->assertCount( 1, $notifications );
	}

	/**
	 * Test querying notifications with a user email.
	 */
	public function test_query_notifications_with_user_email() {

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->set_user_email( 'test@test.com' );
		$notification->save();

		$notification_2 = new Notification();
		$notification_2->set_product_id( 1 );
		$notification_2->set_user_id( 2 );
		$notification_2->set_user_email( 'test2@test.com' );
		$notification_2->save();

		$notifications = $this->data_store->query(
			array(
				'user_email' => 'test@test.com',
			)
		);
		$this->assertCount( 1, $notifications );
	}

	/**
	 * @testdox Should match sign-ups by any of the given user IDs or emails with the `customer` argument.
	 */
	public function test_query_notifications_with_customer() {

		$by_id = new Notification();
		$by_id->set_product_id( 1 );
		$by_id->set_user_id( 1 );
		$by_id->set_user_email( 'old@test.com' );
		$by_id_id = $by_id->save();

		$by_email = new Notification();
		$by_email->set_product_id( 1 );
		$by_email->set_user_email( 'new@test.com' );
		$by_email_id = $by_email->save();

		$other = new Notification();
		$other->set_product_id( 1 );
		$other->set_user_id( 2 );
		$other->set_user_email( 'other@test.com' );
		$other->save();

		$notifications = $this->data_store->query(
			array(
				'customer' => array( 'New@Test.com', 1 ),
			)
		);
		$this->assertSame( array( $by_id_id, $by_email_id ), $notifications );

		$this->assertSame( array( $by_email_id ), $this->data_store->query( array( 'customer' => array( 'new@test.com' ) ) ) );
		$this->assertSame( array( $by_id_id ), $this->data_store->query( array( 'customer' => array( 1 ) ) ) );
		$this->assertSame(
			2,
			$this->data_store->query(
				array(
					'customer' => array( 'new@test.com', 1 ),
					'return'   => 'count',
				)
			)
		);
		$this->assertSame( array(), $this->data_store->query( array( 'customer' => array( '', 0 ) ) ) );
		$this->assertSame( array( $by_id_id ), $this->data_store->query( array( 'customer' => array( '1' ) ) ) );
		$this->assertSame( array(), $this->data_store->query( array( 'customer' => array( '-1', '1.9', '1e0' ) ) ) );
	}

	/**
	 * Test querying notifications with a last attempt limit.
	 */
	public function test_query_notifications_with_last_attempt_limit() {
		$now          = time();
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->save();

		$notifications = $this->data_store->query(
			array(
				'last_attempt_limit' => $now,
			)
		);
		// First notification is returned because it has no last attempt date.
		$this->assertCount( 1, $notifications );

		$notification->set_date_last_attempt( $now );
		$notification->save();

		$notifications = $this->data_store->query(
			array(
				'last_attempt_limit' => $now,
			)
		);
		// Second notification is returned because we need to older than now.
		$this->assertCount( 0, $notifications );

		$notification->set_date_last_attempt( $now - 1000 );
		$notification->save();

		$notifications = $this->data_store->query(
			array(
				'last_attempt_limit' => $now,
			)
		);
		$this->assertCount( 1, $notifications );
	}

	/**
	 * Test querying notifications with a limit and offset.
	 */
	public function test_query_notifications_with_limit_and_offset() {

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->save();

		$notification_2 = new Notification();
		$notification_2->set_product_id( 1 );
		$notification_2->set_user_id( 2 );
		$notification_2->save();

		$notification_3 = new Notification();
		$notification_3->set_product_id( 1 );
		$notification_3->set_user_id( 3 );
		$notification_3->save();

		$notification_4 = new Notification();
		$notification_4->set_product_id( 1 );
		$notification_4->set_user_id( 4 );
		$notification_4->save();

		$notifications = $this->data_store->query(
			array(
				'limit'  => 2,
				'offset' => 1,
			)
		);

		$this->assertCount( 2, $notifications );
		$this->assertEquals( $notification_2->get_id(), $notifications[0] );
		$this->assertEquals( $notification_3->get_id(), $notifications[1] );
	}

	/**
	 * Test querying notifications with a return type of count.
	 */
	public function test_query_notifications_with_return_type_count() {

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->save();

		$notification_2 = new Notification();
		$notification_2->set_product_id( 1 );
		$notification_2->set_user_id( 2 );
		$notification_2->save();

		$count = $this->data_store->query(
			array(
				'return' => 'count',
			)
		);
		$this->assertEquals( 2, $count );
	}

	/**
	 * @testdox Should count notifications when the database runs with ONLY_FULL_GROUP_BY.
	 */
	public function test_query_notifications_with_return_type_count_under_only_full_group_by(): void {
		global $wpdb;

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->save();

		$notification_2 = new Notification();
		$notification_2->set_product_id( 1 );
		$notification_2->set_user_id( 2 );
		$notification_2->save();

		$original_sql_mode = $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
		$wpdb->query( "SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY'" );

		try {
			$count = $this->data_store->query(
				array(
					'return'   => 'count',
					'order_by' => array( 'id' => 'DESC' ),
				)
			);
		} finally {
			$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $original_sql_mode ) );
		}

		$this->assertSame( 2, $count, 'The count should ignore order_by instead of failing the query' );
	}

	/**
	 * Test querying notifications with a return type of ids.
	 */
	public function test_query_notifications_with_return_type_ids() {

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->save();

		// Check the default return type is ids.
		$notifications = $this->data_store->query(
			array(
				'product_id' => 1,
				'user_id'    => 1,
			)
		);

		$this->assertCount( 1, $notifications );
		$this->assertEquals( $notification->get_id(), $notifications[0] );

		// Check the return type is ids.
		$notifications = $this->data_store->query(
			array(
				'product_id' => 1,
				'user_id'    => 1,
				'return'     => 'ids',
			)
		);
		$this->assertCount( 1, $notifications );
		$this->assertEquals( $notification->get_id(), $notifications[0] );
	}

	/**
	 * Test querying notifications with a return type of objects.
	 */
	public function test_query_notifications_with_return_type_objects() {

		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->set_user_email( 'test@test.com' );
		$notification->save();

		$notifications = $this->data_store->query(
			array(
				'product_id' => 1,
				'user_id'    => 1,
				'user_email' => 'test@test.com',
				'return'     => 'objects',
			)
		);

		$this->assertCount( 1, $notifications );
		$this->assertInstanceOf( Notification::class, $notifications[0] );
		$this->assertEquals( 'test@test.com', $notifications[0]->get_user_email() );
	}

	/**
	 * @testdox query() returning objects should build them from the fetched rows and load all meta in one query.
	 */
	public function test_query_objects_does_not_read_each_notification(): void {
		global $wpdb;

		$ids = array();
		for ( $i = 1; $i <= 3; $i++ ) {
			$notification = new Notification();
			$notification->set_product_id( 1 );
			$notification->set_user_email( "test{$i}@test.com" );
			$notification->add_meta_data( 'test_meta', "value_{$i}" );
			$notification->save();
			$ids[] = $notification->get_id();
		}

		$queries_before = $wpdb->num_queries;
		$notifications  = $this->data_store->query(
			array(
				'product_id' => 1,
				'return'     => 'objects',
			)
		);

		$this->assertSame( 2, $wpdb->num_queries - $queries_before, 'Expected one query for the rows and one for their meta.' );
		$this->assertCount( 3, $notifications );
		foreach ( $notifications as $index => $notification ) {
			$this->assertSame( $ids[ $index ], $notification->get_id() );
			$this->assertSame( 'value_' . ( $index + 1 ), $notification->get_meta( 'test_meta' ) );
			$this->assertEquals( ( new Notification( $ids[ $index ] ) )->get_data(), $notification->get_data() );
			$this->assertEmpty( $notification->get_changes() );
		}
	}

	/**
	 * @testdox notification_exists_by_email() should match a stored lowercase row from mixed-case input.
	 */
	public function test_notification_exists_by_email_is_case_insensitive(): void {
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_email( 'foo@bar.com' );
		$notification->set_status( NotificationStatus::ACTIVE );
		$notification->save();

		$this->assertTrue( $this->data_store->notification_exists_by_email( 1, 'FOO@bar.com' ) );
		$this->assertTrue( $this->data_store->notification_exists_by_email( 1, ' Foo@Bar.COM ' ) );
		$this->assertFalse( $this->data_store->notification_exists_by_email( 1, 'other@bar.com' ) );
	}

	/**
	 * @testdox query() should match an email containing a single quote.
	 */
	public function test_query_notifications_with_quoted_user_email(): void {
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_email( "o'brien@example.com" );
		$notification->save();

		$notifications = $this->data_store->query( array( 'user_email' => "O'Brien@Example.com" ) );

		$this->assertSame( array( $notification->get_id() ), array_map( 'intval', $notifications ) );
	}

	/**
	 * Create a saved notification last modified on 2024-01-01, read back from the database.
	 *
	 * @return Notification
	 */
	private function create_notification_modified_in_the_past(): Notification {
		$notification = new Notification();
		$notification->set_product_id( 1 );
		$notification->set_user_id( 1 );
		$notification->set_date_modified( '2024-01-01 00:00:00' );
		$notification->save();

		return new Notification( $notification->get_id() );
	}

	/**
	 * Assert that a notification read again from the database has the expected props.
	 *
	 * @param int   $notification_id The notification ID.
	 * @param array $expected        Expected prop values keyed by prop, with dates as `Y-m-d H:i:s`.
	 */
	private function assert_reloaded_props( int $notification_id, array $expected ): void {
		$notification = new Notification( $notification_id );

		foreach ( $expected as $prop => $value ) {
			$actual = $notification->{"get_$prop"}();
			$actual = $actual instanceof \WC_DateTime ? $actual->format( 'Y-m-d H:i:s' ) : $actual;
			$this->assertSame( $value, $actual, "The $prop prop should round-trip through the database." );
		}
	}

	/**
	 * Count the stored meta rows for a notification and key.
	 *
	 * @param int    $notification_id The notification ID.
	 * @param string $meta_key        The meta key.
	 * @return int
	 */
	private function count_meta_rows( int $notification_id, string $meta_key ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wc_stock_notificationmeta WHERE notification_id = %d AND meta_key = %s",
				$notification_id,
				$meta_key
			)
		);
	}
}
