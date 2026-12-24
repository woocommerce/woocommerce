<?php

use Automattic\WooCommerce\Enums\OrderInternalStatus;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareUnitTestSuiteTrait;
use Automattic\WooCommerce\Tests\Helpers\InterleavedStatusOrdersTrait;

//phpcs:disable Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps -- Legacy class name.
/**
 * Class WC_Order_Data_Store_CPT_Test.
 *
 * @group order-query-tests
 */
class WC_Order_Data_Store_CPT_Test extends WC_Unit_Test_Case {

	use CogsAwareUnitTestSuiteTrait;
	use InterleavedStatusOrdersTrait;

	/**
	 * A modified date in the past, used to check that saving an order moves it.
	 */
	private const PAST_MODIFIED_GMT = '2020-01-01 00:00:00';

	/**
	 * Store the COT state before the test class.
	 *
	 * @var bool
	 */
	private static $previous_cot_state;

	/**
	 * Use the CPT order data store for every test in this class.
	 */
	public static function wpSetUpBeforeClass(): void {
		self::$previous_cot_state = OrderUtil::custom_orders_table_usage_is_enabled();
		OrderHelper::toggle_cot_feature_and_usage( false );
	}

	/**
	 * Restore the order data store used before this class.
	 */
	public static function wpTearDownAfterClass(): void {
		OrderHelper::toggle_cot_feature_and_usage( self::$previous_cot_state );
	}

	/**
	 * Store the COT state before the test.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
	}

	/**
	 * Restore the COT state after the test.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		$this->disable_cogs_feature();
		parent::tearDown();
	}

	/**
	 * Test that refund cache are invalidated correctly when refund is deleted.
	 */
	public function test_refund_cache_invalidation() {
		$order = WC_Helper_Order::create_order();

		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'reason'   => 'testing',
				'amount'   => 1,
			)
		);

		$this->assertNotWPError( $refund );

		// Prime cache.
		$fetched_order = wc_get_orders(
			array(
				'post__in' => array( $order->get_id() ),
				'type'     => 'shop_order',
			)
		)[0];

		$refund_cache_key  = WC_Cache_Helper::get_cache_prefix( 'orders' ) . 'refund_ids' . $order->get_id();
		$cached_refund_ids = wp_cache_get( $refund_cache_key, 'orders' );

		$this->assertEquals( $cached_refund_ids[0], $fetched_order->get_refunds()[0]->get_id() );

		$refund->delete( true );

		// Cache should be cleared now.
		$cached_refund_ids = wp_cache_get( $refund_cache_key, 'orders' );
		$this->assertEquals( false, $cached_refund_ids );
	}

	/**
	 * Test that props set by datastores can be set and get by using any of metadata, object props or from data store setters.
	 * Ideally, this should be possible only from getters and setters for objects, but for backward compatibility, earlier ways are also supported.
	 */
	public function test_internal_ds_getters_and_setters() {
		$props_to_test = array(
			'_download_permissions_granted',
			'_recorded_sales',
			'_recorded_coupon_usage_counts',
			'_new_order_email_sent',
			'_order_stock_reduced',
		);

		$ds_getter_setter_names = array(
			'_order_stock_reduced'  => 'stock_reduced',
			'_new_order_email_sent' => 'email_sent',
		);

		$order = WC_Helper_Order::create_order();

		// set everything to true via props.
		foreach ( $props_to_test as $prop ) {
			$order->{"set$prop"}( true );
			$order->save();
		}
		$this->assert_get_prop_via_ds_object_and_metadata( $props_to_test, $order, true, $ds_getter_setter_names );

		// set everything to false, via metadata.
		foreach ( $props_to_test as $prop ) {
			$order->update_meta_data( $prop, false );
			$order->save();
		}
		$this->assert_get_prop_via_ds_object_and_metadata( $props_to_test, $order, false, $ds_getter_setter_names );

		// set everything to true again, via datastore setter.
		foreach ( $props_to_test as $prop ) {
			if ( in_array( $prop, array_keys( $ds_getter_setter_names ), true ) ) {
				$setter = $ds_getter_setter_names[ $prop ];
				$order->get_data_store()->{"set_$setter"}( $order, true );
				continue;
			}
			$order->get_data_store()->{"set$prop"}( $order, true );
		}
		$this->assert_get_prop_via_ds_object_and_metadata( $props_to_test, $order, true, $ds_getter_setter_names );

		// set everything to false again, via props.
		foreach ( $props_to_test as $prop ) {
			$order->{"set$prop"}( false );
			$order->save();
		}
		$this->assert_get_prop_via_ds_object_and_metadata( $props_to_test, $order, false, $ds_getter_setter_names );
	}

	/**
	 * Helper method to assert props are set.
	 *
	 * @param array    $props List of props to test.
	 * @param WC_Order $order Order object.
	 * @param mixed    $value Value to assert.
	 * @param array    $ds_getter_setter_names List of props with custom getter/setter names.
	 */
	private function assert_get_prop_via_ds_object_and_metadata( array $props, WC_Order $order, $value, array $ds_getter_setter_names ) {
		wp_cache_flush();
		$refreshed_order = wc_get_order( $order->get_id() );
		$value           = wc_bool_to_string( $value );
		// assert via metadata.
		foreach ( $props as $prop ) {
			$this->assertEquals( $value, wc_bool_to_string( $refreshed_order->get_meta( $prop ) ), "Failed getting $prop from metadata" );
		}

		// assert via datastore object.
		foreach ( $props as $prop ) {
			if ( in_array( $prop, array_keys( $ds_getter_setter_names ), true ) ) {
				$getter = $ds_getter_setter_names[ $prop ];
				$this->assertEquals( $value, wc_bool_to_string( $refreshed_order->get_data_store()->{"get_$getter"}( $refreshed_order ) ), "Failed getting $prop from datastore" );
				continue;
			}
			$this->assertEquals( $value, wc_bool_to_string( $refreshed_order->get_data_store()->{"get$prop"}( $order ) ), "Failed getting $prop from datastore" );
		}

		// assert via order object.
		foreach ( $props as $prop ) {
			$this->assertEquals( $value, wc_bool_to_string( $refreshed_order->{"get$prop"}() ), "Failed getting $prop from object" );
		}
	}

	/**
	 * Legacy getters and setters for props migrated from data stores should be set/reset properly.
	 */
	public function test_legacy_getters_setters() {
		$order_id   = OrderHelper::create_complex_wp_post_order();
		$order      = wc_get_order( $order_id );
		$bool_props = array(
			'_download_permissions_granted' => 'download_permissions_granted',
			'_recorded_sales'               => 'recorded_sales',
			'_recorded_coupon_usage_counts' => 'recorded_coupon_usage_counts',
			'_order_stock_reduced'          => 'order_stock_reduced',
			'_new_order_email_sent'         => 'new_order_email_sent',
		);
		// This prop is special, because for backward compatibility reasons we have to store in DB as 'true'|'false' string instead of 'yes'|'no' like we do for other props.
		$special_prop      = array(
			'_new_order_email_sent' => 'new_order_email_sent',
		);
		$props_to_validate = array_diff( $bool_props, $special_prop );

		$this->set_props_via_data_store( $order, $bool_props, true );

		$this->assert_props_value_via_data_store( $order, $bool_props, true );

		$this->assert_props_value_via_order_object( $order, $bool_props, true );

		$this->assert_props_value_via_metadata( $order, $props_to_validate, 'yes' );
		$this->assert_props_value_via_metadata( $order, $special_prop, 'true' );

		// Let's repeat for false value.

		$this->set_props_via_data_store( $order, $bool_props, false );

		$this->assert_props_value_via_data_store( $order, $bool_props, false );

		$this->assert_props_value_via_order_object( $order, $bool_props, false );

		$this->assert_props_value_via_metadata( $order, $props_to_validate, 'no' );
		$this->assert_props_value_via_metadata( $order, $special_prop, 'false' );

		// Let's repeat for true value but setting via order object.

		$this->set_props_via_order_object( $order, $bool_props, true );

		$this->assert_props_value_via_data_store( $order, $bool_props, true );

		$this->assert_props_value_via_order_object( $order, $bool_props, true );

		$this->assert_props_value_via_metadata( $order, $props_to_validate, 'yes' );
		$this->assert_props_value_via_metadata( $order, $special_prop, 'true' );
	}

	/**
	 * Helper function to set prop via data store.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $props List of props and their setter names.
	 * @param mixed    $value value to set.
	 */
	private function set_props_via_data_store( $order, $props, $value ) {
		foreach ( $props as $meta_key_name => $prop_name ) {
			$order->get_data_store()->{"set_$prop_name"}( $order, $value );
		}
	}

	/**
	 * Helper function to set prop value via object.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $props List of props and their setter names.
	 * @param mixed    $value value to set.
	 */
	private function set_props_via_order_object( $order, $props, $value ) {
		foreach ( $props as $meta_key_name => $prop_name ) {
			$order->{"set_$prop_name"}( $value );
		}
		$order->save();
	}

	/**
	 * Helper function to assert prop value via data store.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $props List of props and their getter names.
	 * @param mixed    $value value to assert.
	 */
	private function assert_props_value_via_data_store( $order, $props, $value ) {
		foreach ( $props as $meta_key_name => $prop_name ) {
			$this->assertEquals( $value, $order->get_data_store()->{"get_$prop_name"}( $order ), "Prop $prop_name was not set correctly." );
		}
	}

	/**
	 * Helper function to assert prop value via order object.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $props List of props and their getter names.
	 * @param mixed    $value value to assert.
	 */
	private function assert_props_value_via_order_object( $order, $props, $value ) {
		foreach ( $props as $meta_key_name => $prop_name ) {
			$this->assertEquals( $value, $order->{"get_$prop_name"}(), "Prop $prop_name was not set correctly." );
		}
	}

	/**
	 * Helper function to assert prop value via metadata.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $props List of props and their getter names.
	 * @param mixed    $value value to assert.
	 */
	private function assert_props_value_via_metadata( $order, $props, $value ) {
		foreach ( $props as $meta_key_name => $prop_name ) {
			$this->assertEquals( $value, get_post_meta( $order->get_id(), $meta_key_name, true ), "Meta key $meta_key_name was not set correctly in the DB." );
		}
	}

	/**
	 * Test the untrashing an order works as expected when done in an agnostic way (ie, not depending directly on
	 * functions such as `wp_untrash_post()`.
	 *
	 * @return void
	 */
	public function test_untrash(): void {
		$order           = WC_Helper_Order::create_order();
		$order_id        = $order->get_id();
		$original_status = $order->get_status();

		$order->delete();
		$this->assertEquals( OrderStatus::TRASH, $order->get_status(), 'The order was successfully trashed.' );

		$order = wc_get_order( $order_id );
		$this->assertTrue( $order->untrash(), 'The order was restored from the trash.' );
		$this->assertEquals( $original_status, $order->get_status(), 'The original order status is restored following untrash.' );
	}

	/**
	 * @testdox Restoring a CPT order from trash does not re-fire transactional email dispatch, but still fires the status transition actions.
	 */
	public function test_untrash_suspends_email_dispatch_but_keeps_status_actions(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$order_id = $order->get_id();

		$order->delete();
		$this->assertEquals( OrderStatus::TRASH, $order->get_status(), 'The order was successfully trashed.' );

		// Without transactional emails the notification count below stays 0 whatever untrash() does.
		$this->enable_transactional_emails();

		$status_action_count       = 0;
		$status_notification_count = 0;
		$status_action             = function ( $id ) use ( $order_id, &$status_action_count ) {
			if ( $order_id === $id ) {
				++$status_action_count;
			}
		};
		$notification_action       = function ( $id ) use ( $order_id, &$status_notification_count ) {
			if ( $order_id === $id ) {
				++$status_notification_count;
			}
		};

		add_action( 'woocommerce_order_status_completed', $status_action );
		add_action( 'woocommerce_order_status_completed_notification', $notification_action );

		try {
			$order = wc_get_order( $order_id );
			$this->assertTrue( $order->untrash(), 'The order was restored from the trash.' );
		} finally {
			remove_action( 'woocommerce_order_status_completed', $status_action );
			remove_action( 'woocommerce_order_status_completed_notification', $notification_action );
		}

		$this->assertEquals( OrderStatus::COMPLETED, $order->get_status() );
		// The status transition action still fires so 3rd-party integrations keep working.
		$this->assertSame( 1, $status_action_count );
		// The _notification action (which transactional emails listen to) must NOT fire on restore.
		$this->assertSame( 0, $status_notification_count );
	}

	/**
	 * @testdox Restoring an order only suppresses transactional email dispatch for the restored order.
	 */
	public function test_untrash_does_not_suppress_email_dispatch_for_other_orders(): void {
		$this->enable_transactional_emails();
		$restored_order = WC_Helper_Order::create_order();
		$restored_order->set_status( OrderStatus::COMPLETED );
		$restored_order->save();
		$restored_order_id = $restored_order->get_id();

		$other_order = WC_Helper_Order::create_order();
		$other_order->set_status( OrderStatus::PENDING );
		$other_order->save();
		$other_order_id = $other_order->get_id();

		$restored_order->delete();
		$this->assertEquals( OrderStatus::TRASH, $restored_order->get_status(), 'The restored order was successfully trashed.' );

		$restored_order_notification_count = 0;
		$other_order_notification_count    = 0;
		$other_order_status_change_count   = 0;
		$status_action                     = function ( $order_id ) use ( $restored_order_id, $other_order, &$other_order_status_change_count ) {
			if ( $restored_order_id !== $order_id ) {
				return;
			}

			$other_order->set_status( OrderStatus::COMPLETED );
			$other_order->save();
			++$other_order_status_change_count;
		};
		$notification_action               = function ( $order_id ) use ( $restored_order_id, $other_order_id, &$restored_order_notification_count, &$other_order_notification_count ) {
			if ( $restored_order_id === $order_id ) {
				++$restored_order_notification_count;
			}
			if ( $other_order_id === $order_id ) {
				++$other_order_notification_count;
			}
		};

		add_action( 'woocommerce_order_status_completed', $status_action );
		add_action( 'woocommerce_order_status_completed_notification', $notification_action );

		try {
			$restored_order = wc_get_order( $restored_order_id );
			$this->assertTrue( $restored_order->untrash(), 'The order was restored from the trash.' );
		} finally {
			remove_action( 'woocommerce_order_status_completed', $status_action );
			remove_action( 'woocommerce_order_status_completed_notification', $notification_action );
		}

		$this->assertSame( 1, $other_order_status_change_count );
		$this->assertSame( 0, $restored_order_notification_count );
		$this->assertSame( 1, $other_order_notification_count );
	}

	/**
	 * No-op listener used as a stable, uniquely-identified probe by
	 * {@see test_untrash_preserves_email_hook_callback_order()}.
	 *
	 * @return void
	 */
	public static function untrash_email_hook_order_probe(): void {}

	/**
	 * @testdox Restoring an order keeps the WC_Emails dispatch listener in its original hook slot rather than removing and re-adding it.
	 */
	public function test_untrash_preserves_email_hook_callback_order(): void {
		global $wp_filter;

		$this->enable_transactional_emails();
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$order_id = $order->get_id();
		$order->delete();

		// Register a 3rd-party listener after WC_Emails dispatch, at the same priority. A
		// uniquely-named static method is used so its hook ID is a stable string that nothing
		// else collides with.
		$probe = array( self::class, 'untrash_email_hook_order_probe' );
		add_action( 'woocommerce_order_status_completed', $probe, 10 );

		// Capture the priority 10 listener order at the moment the restore transition fires.
		// A remove/re-add suspension would leave WC_Emails dispatch absent here (it would be
		// removed before save() and only re-added afterwards); the in-place wrapper keeps
		// it registered in its original slot, ahead of the 3rd-party listener.
		$keys_during = array();
		$recorder    = function () use ( &$wp_filter, &$keys_during ) {
			$keys_during = array_keys( $wp_filter['woocommerce_order_status_completed']->callbacks[10] );
		};
		add_action( 'woocommerce_order_status_completed', $recorder, 99 );

		try {
			$order = wc_get_order( $order_id );
			$this->assertTrue( $order->untrash(), 'The order was restored from the trash.' );
		} finally {
			remove_action( 'woocommerce_order_status_completed', $probe, 10 );
			remove_action( 'woocommerce_order_status_completed', $recorder, 99 );
		}

		$pos_dispatch = false;
		foreach ( array( 'WC_Emails::send_transactional_email', 'WC_Emails::queue_transactional_email' ) as $dispatch_key ) {
			$pos_dispatch = array_search( $dispatch_key, $keys_during, true );
			if ( false !== $pos_dispatch ) {
				break;
			}
		}
		$pos_listener = array_search( self::class . '::untrash_email_hook_order_probe', $keys_during, true );

		$this->assertNotFalse( $pos_dispatch, 'WC_Emails dispatch callback stays registered during the restore transition.' );
		$this->assertNotFalse( $pos_listener, 'The 3rd-party listener stays registered during the restore transition.' );
		$this->assertLessThan( $pos_listener, $pos_dispatch, 'WC_Emails dispatch keeps its original position ahead of a later listener.' );
	}

	/**
	 * @testDox A 'suppress_filters' argument can be passed to 'delete', if true no 'woocommerce_(before_)trash/delete_order' actions will be fired.
	 *
	 * @testWith [null, true]
	 *           [true, true]
	 *           [false, true]
	 *           [null, false]
	 *           [true, false]
	 *           [false, false]
	 *
	 * @param bool|null $suppress True or false to use a 'suppress_filters' argument with that value, null to not use it.
	 * @param bool      $force_delete True to delete the order, false to trash it.
	 * @return void
	 */
	public function test_filters_can_be_suppressed_when_trashing_or_deleting_an_order( ?bool $suppress, bool $force_delete ) {
		$order_id_from_before_delete = null;
		$order_id_from_after_delete  = null;
		$order_from_before_delete    = null;

		$trash_or_delete = $force_delete ? 'delete' : 'trash';

		add_action(
			"woocommerce_before_{$trash_or_delete}_order",
			function ( $order_id, $order ) use ( &$order_id_from_before_delete, &$order_from_before_delete ) {
				$order_id_from_before_delete = $order_id;
				$order_from_before_delete    = $order;
			},
			10,
			2
		);

		add_action(
			"woocommerce_{$trash_or_delete}_order",
			function ( $order_id ) use ( &$order_id_from_after_delete ) {
				$order_id_from_after_delete = $order_id;
			}
		);

		$args = array( 'force_delete' => $force_delete );
		if ( null !== $suppress ) {
			$args['suppress_filters'] = $suppress;
		}

		$order    = OrderHelper::create_order();
		$order_id = $order->get_id();

		$sut = new WC_Order_Data_Store_CPT();
		$sut->delete( $order, $args );

		if ( true === $suppress ) {
			$this->assertNull( $order_id_from_before_delete );
			$this->assertNull( $order_id_from_after_delete );
			$this->assertNull( $order_from_before_delete );
		} else {
			$this->assertEquals( $order_id, $order_id_from_before_delete );
			$this->assertEquals( $order_id, $order_id_from_after_delete );
			$this->assertSame( $order, $order_from_before_delete );
		}
	}

	/**
	 * @testDox Deleting order items should only delete items of the specified type.
	 */
	public function test_delete_items() {
		$order        = WC_Helper_Order::create_order();
		$product      = WC_Helper_Product::create_simple_product();
		$product_item = new WC_Order_Item_Product();
		$product_item->set_product( $product );
		$product_item->set_quantity( 1 );
		$product_item->save();

		$fee_item_1 = new WC_Order_Item_Fee();
		$fee_item_1->set_amount( 20 );
		$fee_item_1->save();

		$fee_item_2 = new WC_Order_Item_Fee();
		$fee_item_2->set_amount( 30 );
		$fee_item_2->save();

		$shipping_item = new WC_Order_Item_Shipping();
		$shipping_item->set_name( 'dummy shipping' );
		$shipping_item->set_total( 20 );
		$shipping_item->save();

		$order->add_item( $product_item );
		$order->add_item( $fee_item_1 );
		$order->add_item( $fee_item_2 );
		$order->add_item( $shipping_item );

		$order->save();

		$r_order = wc_get_order( $order->get_id() );
		$this->assertTrue( $r_order->get_item( $fee_item_1->get_id() )->get_id() === $fee_item_1->get_id() );
		$this->assertTrue( $r_order->get_item( $fee_item_2->get_id() )->get_id() === $fee_item_2->get_id() );
		$this->assertTrue( $r_order->get_item( $product_item->get_id() )->get_id() === $product_item->get_id() );
		$this->assertTrue( $r_order->get_item( $shipping_item->get_id() )->get_id() === $shipping_item->get_id() );

		// Deleting single item type should only delete that item type.
		$r_order->get_data_store()->delete_items( $r_order, $fee_item_1->get_type() );
		$this->assertFalse( $r_order->get_item( $fee_item_1->get_id() ) );
		$this->assertFalse( $r_order->get_item( $fee_item_2->get_id() ) );
		$this->assertTrue( $r_order->get_item( $product_item->get_id() )->get_id() === $product_item->get_id() );
		$this->assertTrue( $r_order->get_item( $shipping_item->get_id() )->get_id() === $shipping_item->get_id() );
		$this->assertSame( 0, $this->get_item_meta_count( $fee_item_1->get_id() ), 'Deleted items should not leave metadata behind.' );
		$this->assertSame( 0, $this->get_item_meta_count( $fee_item_2->get_id() ), 'Deleted items should not leave metadata behind.' );
		$this->assertGreaterThan( 0, $this->get_item_meta_count( $product_item->get_id() ), 'Metadata of items of other types should remain.' );

		// Deleting all items should all items.
		$r_order->get_data_store()->delete_items( $r_order );
		$this->assertFalse( $r_order->get_item( $fee_item_1->get_id() ) );
		$this->assertFalse( $r_order->get_item( $fee_item_2->get_id() ) );
		$this->assertFalse( $r_order->get_item( $product_item->get_id() ) );
		$this->assertFalse( $r_order->get_item( $shipping_item->get_id() ) );
		$this->assertSame( 0, $this->get_item_meta_count( $product_item->get_id() ), 'Deleted items should not leave metadata behind.' );
		$this->assertSame( 0, $this->get_item_meta_count( $shipping_item->get_id() ), 'Deleted items should not leave metadata behind.' );
	}

	/**
	 * @testdox delete_items_by_ids() should reject invalid IDs and preserve items belonging to other orders.
	 */
	public function test_delete_items_by_ids_sanitizes_and_scopes_ids_to_order() {
		$order_1         = WC_Helper_Order::create_order();
		$order_2         = WC_Helper_Order::create_order();
		$order_1_item_id = array_key_first( $order_1->get_items() );
		$order_2_item_id = array_key_first( $order_2->get_items() );
		$data_store      = $order_1->get_data_store();

		$data_store->delete_items_by_ids( $order_1, array( -$order_1_item_id, 0 ) );

		$this->assertInstanceOf( WC_Order_Item::class, WC_Order_Factory::get_order_item( $order_1_item_id ), 'Negative and zero IDs should be rejected.' );

		$data_store->delete_items_by_ids( $order_1, array( $order_1_item_id, $order_1_item_id, $order_2_item_id ) );

		$this->assertFalse( WC_Order_Factory::get_order_item( $order_1_item_id ), 'A valid item belonging to the target order should be deleted.' );
		$this->assertInstanceOf( WC_Order_Item::class, WC_Order_Factory::get_order_item( $order_2_item_id ), 'An item belonging to another order should remain.' );

		$this->assertSame( 0, $this->get_item_meta_count( $order_1_item_id ), 'The deleted item should not leave metadata behind.' );
		$this->assertGreaterThan( 0, $this->get_item_meta_count( $order_2_item_id ), 'Metadata of an item belonging to another order should remain.' );
	}

	/**
	 * Count the metadata rows stored for an order item.
	 *
	 * @param int $item_id Order item ID.
	 * @return int
	 */
	private function get_item_meta_count( int $item_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE order_item_id = %d", $item_id ) );
	}

	/**
	 * @testDox Deleting order item should delete items from only that order.
	 */
	public function test_delete_items_multi_order() {
		$order_1        = WC_Helper_Order::create_order();
		$product        = WC_Helper_Product::create_simple_product();
		$product_item_1 = new WC_Order_Item_Product();
		$product_item_1->set_product( $product );
		$product_item_1->set_quantity( 1 );
		$product_item_1->save();

		$order_2        = WC_Helper_Order::create_order();
		$product_item_2 = new WC_Order_Item_Product();
		$product_item_2->set_product( $product );
		$product_item_2->set_quantity( 1 );
		$product_item_2->save();

		$order_1->add_item( $product_item_1 );
		$order_1->save();
		$order_2->add_item( $product_item_2 );
		$order_2->save();

		$this->assertTrue( $order_1->get_item( $product_item_1->get_id() )->get_id() === $product_item_1->get_id() );
		$this->assertTrue( $order_2->get_item( $product_item_2->get_id() )->get_id() === $product_item_2->get_id() );

		$order_1->get_data_store()->delete_items( $order_1 );

		$this->assertFalse( $order_1->get_item( $product_item_1->get_id() ) );
		$this->assertTrue( $order_2->get_item( $product_item_2->get_id() )->get_id() === $product_item_2->get_id() );
		$this->assertGreaterThan( 0, $this->get_item_meta_count( $product_item_2->get_id() ), 'Metadata of items belonging to another order should remain.' );
	}

	/**
	 * @testDox Creating an order with a draft status should not trigger the "woocommerce_new_order" action.
	 */
	public function test_create_draft_order_doesnt_trigger_hook() {

		$new_count = 0;

		$callback = function () use ( &$new_count ) {
			++$new_count;
		};

		add_action( 'woocommerce_new_order', $callback );

		$draft_statuses = array( OrderStatus::AUTO_DRAFT, 'checkout-draft' );

		$order_data_store_cpt = new WC_Order_Data_Store_CPT();

		foreach ( $draft_statuses as $status ) {
			$order = new WC_Order();
			$order->set_status( $status );
			$order_data_store_cpt->create( $order );
		}

		$this->assertEquals( 0, $new_count );
	}

	/**
	 * @testDox Updating an order status correctly triggers the "woocommerce_new_order" action.
	 */
	public function test_update_order_status_correctly_triggers_new_order_hook() {

		$new_count = 0;

		$callback = function () use ( &$new_count ) {
			++$new_count;
		};

		add_action( 'woocommerce_new_order', $callback );

		$order_data_store_cpt = new WC_Order_Data_Store_CPT();

		$order = new WC_Order();
		$order->set_status( OrderStatus::DRAFT );

		$this->assertEquals( 0, $new_count );

		$order->set_status( 'checkout-draft' );
		$order_data_store_cpt->update( $order );
		$order->save();
		$this->assertEquals( 0, $new_count );

		$triggering_order_statuses = array( OrderStatus::PENDING, OrderStatus::ON_HOLD, OrderStatus::COMPLETED, OrderStatus::PROCESSING );

		foreach ( $triggering_order_statuses as $k => $status ) {
			$current_status = $order->get_status( 'edit' );
			$order->set_status( $status );
			$order_data_store_cpt->update( $order );
			$order->set_status( 'checkout-draft' ); // Revert back to draft.
			$order->save();
			$this->assertEquals(
				$k + 1,
				$new_count,
				'Failed to trigger new order hook changing status: ' . $current_status . ' -> ' . $status
			);
		}
	}

	/**
	 * @testDox Create a new order with processing status without saving and updating it should trigger the "woocommerce_new_order" action.
	 */
	public function test_update_new_processing_order_correctly_triggers_new_order_hook() {

		$new_count = 0;

		$callback = function () use ( &$new_count ) {
			++$new_count;
		};

		add_action( 'woocommerce_new_order', $callback );

		$order_data_store_cpt = new WC_Order_Data_Store_CPT();

		$order = new WC_Order();
		$order->set_status( OrderStatus::PROCESSING );

		$this->assertEquals( 0, $new_count );

		$order_data_store_cpt->update( $order );

		$this->assertEquals( 1, $new_count );
	}

	/**
	 * Test total filtering with operators works as expected for CPT storage.
	 */
	public function test_total_filtering_with_operators() {
		$order_totals_to_test = array( 5, 10, 50, 100.00, 100.00, 250.50, 250.50, 500.75, 1000.00 );
		foreach ( $order_totals_to_test as $order_total ) {
			$order = wc_create_order();
			$order->set_total( $order_total );
			$order->save();
		}

		$test_matrix = array(
			array(
				'value'          => 250.50,
				'operator'       => '=',
				'expected_count' => 2,
			),
			array(
				'value'          => 250.50,
				'operator'       => '!=',
				'expected_count' => 7,
			),
			array(
				'value'          => 250.50,
				'operator'       => '>',
				'expected_count' => 2,
			),
			array(
				'value'          => 250.50,
				'operator'       => '>=',
				'expected_count' => 4,
			),
			array(
				'value'          => 250.50,
				'operator'       => '<',
				'expected_count' => 5,
			),
			array(
				'value'          => 250.50,
				'operator'       => '<=',
				'expected_count' => 7,
			),
			array(
				'value'          => array( 100, 500 ),
				'operator'       => 'BETWEEN',
				'expected_count' => 4,
			),
			array(
				'value'          => array( 100, 500 ),
				'operator'       => 'NOT BETWEEN',
				'expected_count' => 5,
			),
		);

		foreach ( $test_matrix as $test ) {
			$orders = wc_get_orders(
				array(
					'total' => array(
						'value'    => $test['value'],
						'operator' => $test['operator'],
					),
				)
			);
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
			$this->assertCount( $test['expected_count'], $orders, print_r( $test, true ) );
		}
	}

	/**
	 * Test that order props saved by data stores are read correctly.
	 */
	public function test_reading_order_basic_props() {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'EUR' );
		$order->set_discount_tax( 2 );
		$order->set_discount_total( 3 );
		$order->set_shipping_total( 4 );
		$order->set_shipping_tax( 5 );
		$order->set_cart_tax( 6 );
		$order->set_total( 100 );
		$order->set_prices_include_tax( true );
		$order->save();
		$order_id = $order->get_id();

		$read_order = wc_get_order( $order_id );

		$this->assertEquals( 'EUR', $read_order->get_currency() );
		$this->assertEquals( 2, $read_order->get_discount_tax() );
		$this->assertEquals( 3, $read_order->get_discount_total() );
		$this->assertEquals( 4, $read_order->get_shipping_total() );
		$this->assertEquals( 5, $read_order->get_shipping_tax() );
		$this->assertEquals( 6, $read_order->get_cart_tax() );
		$this->assertEquals( 100, $read_order->get_total() );
		$this->assertEquals( WC_VERSION, $read_order->get_version() );
		$this->assertTrue( $read_order->get_prices_include_tax() );
	}

	/**
	 * @testdox An order with missing tax-mode metadata uses the filtered setting without writing during the read.
	 */
	public function test_reading_order_without_prices_include_tax_metadata_uses_effective_setting(): void {
		$order = null;

		try {
			update_option( 'woocommerce_calc_taxes', 'yes' );
			update_option( 'woocommerce_prices_include_tax', 'no' );
			add_filter( 'woocommerce_prices_include_tax', '__return_true' );

			$order = WC_Helper_Order::create_order();
			delete_post_meta( $order->get_id(), '_prices_include_tax' );
			wp_cache_flush();

			$read_order = wc_get_order( $order->get_id() );

			$this->assertTrue(
				$read_order->get_prices_include_tax(),
				'Missing metadata should use the effective price tax setting.'
			);
			$this->assertFalse( metadata_exists( 'post', $order->get_id(), '_prices_include_tax' ), 'Reading must not persist the fallback.' );
		} finally {
			remove_filter( 'woocommerce_prices_include_tax', '__return_true' );
			if ( $order ) {
				$order->delete( true );
			}
		}
	}

	/**
	 * @testdox A native order draft loads store defaults in memory and persists them on its next CRUD save.
	 * @dataProvider provide_native_draft_tax_modes
	 *
	 * @param string $tax_mode    Store tax-mode setting.
	 * @param bool   $expected    Expected order tax mode.
	 * @param string $post_status Post status when WooCommerce first loads the order.
	 */
	public function test_native_draft_loads_and_persists_store_defaults( string $tax_mode, bool $expected, string $post_status ): void {
		$order_id = 0;

		try {
			update_option( 'woocommerce_calc_taxes', 'yes' );
			update_option( 'woocommerce_prices_include_tax', $tax_mode );
			update_option( 'woocommerce_currency', 'EUR' );
			$post     = get_default_post_to_edit( 'shop_order', true );
			$order_id = $post->ID;

			if ( 'auto-draft' !== $post_status ) {
				// WordPress changes auto-draft to draft before the admin metadata save callbacks run.
				wp_update_post(
					array(
						'ID'          => $order_id,
						'post_status' => $post_status,
					)
				);
			}

			$sut = new WC_Order( $order_id );

			$this->assertSame( $expected, $sut->get_prices_include_tax( 'edit' ), 'Missing tax mode should use the store setting.' );
			$this->assertSame( 'EUR', $sut->get_currency( 'edit' ), 'Missing currency should use the store setting.' );
			$this->assertFalse( metadata_exists( 'post', $order_id, '_prices_include_tax' ), 'Loading must not persist tax metadata.' );
			$this->assertFalse( metadata_exists( 'post', $order_id, '_order_currency' ), 'Loading must not persist currency metadata.' );

			update_option( 'woocommerce_prices_include_tax', 'yes' === $tax_mode ? 'no' : 'yes' );
			update_option( 'woocommerce_currency', 'USD' );
			$this->assertSame( $expected, $sut->get_prices_include_tax(), 'The getter should return the loaded property, not reread store settings.' );
			$this->assertSame( 'EUR', $sut->get_currency(), 'The loaded currency should remain unchanged until the order is reloaded.' );

			$sut->save();

			$this->assertSame( $tax_mode, get_post_meta( $order_id, '_prices_include_tax', true ), 'Saving must write the loaded tax mode even without a setter call.' );
			$this->assertSame( 'EUR', get_post_meta( $order_id, '_order_currency', true ), 'Saving must write the loaded currency.' );

			$reloaded_order = new WC_Order( $order_id );
			$this->assertSame( $expected, $reloaded_order->get_prices_include_tax(), 'Persisted tax mode must take precedence over changed store settings.' );
			$this->assertSame( 'EUR', $reloaded_order->get_currency(), 'Persisted currency must take precedence over changed store settings.' );
		} finally {
			if ( $order_id ) {
				wp_delete_post( $order_id, true );
			}
		}
	}

	/**
	 * Provides tax modes for the initial draft load and the first native form submission.
	 *
	 * @return array<string, array{string, bool, string}>
	 */
	public static function provide_native_draft_tax_modes(): array {
		return array(
			'inclusive auto-draft'       => array( 'yes', true, 'auto-draft' ),
			'exclusive auto-draft'       => array( 'no', false, 'auto-draft' ),
			'inclusive first submission' => array( 'yes', true, 'draft' ),
			'exclusive first submission' => array( 'no', false, 'draft' ),
		);
	}

	/**
	 * @testdox A persisted tax mode is preserved when the store setting differs, including explicit false on a draft.
	 * @dataProvider provide_persisted_order_tax_modes
	 *
	 * @param string $tax_mode    Store tax-mode setting.
	 * @param bool   $saved_value Persisted order tax mode.
	 * @param string $status      Order status.
	 */
	public function test_reading_order_preserves_persisted_tax_mode( string $tax_mode, bool $saved_value, string $status ): void {
		$order = new WC_Order();

		try {
			update_option( 'woocommerce_prices_include_tax', $tax_mode );
			$order->set_status( $status );
			$order->set_prices_include_tax( $saved_value );
			$order->save();

			$sut = new WC_Order( $order->get_id() );
			$this->assertSame( $saved_value, $sut->get_prices_include_tax(), 'An existing value must not be replaced with a dynamic default.' );
			$sut->save();
			$this->assertSame( $saved_value ? 'yes' : 'no', get_post_meta( $order->get_id(), '_prices_include_tax', true ) );
		} finally {
			if ( $order->get_id() ) {
				$order->delete( true );
			}
		}
	}

	/**
	 * Provides persisted tax modes that disagree with the store setting.
	 *
	 * @return array<string, array{string, bool, string}>
	 */
	public static function provide_persisted_order_tax_modes(): array {
		return array(
			'explicit false on draft'           => array( 'yes', false, 'auto-draft' ),
			'explicit true on draft'            => array( 'no', true, 'auto-draft' ),
			'explicit false on completed order' => array( 'yes', false, 'completed' ),
			'explicit true on completed order'  => array( 'no', true, 'completed' ),
		);
	}

	/**
	 * Test that order props saved by data stores are read correctly.
	 */
	public function test_reading_complete_order_data() {
		$order = WC_Helper_Order::create_order();
		$order->set_order_key( 'wc_order_test_key_123' );
		$order->set_customer_id( 1 );

		$order->set_billing_first_name( 'John' );
		$order->set_billing_last_name( 'Doe' );
		$order->set_billing_company( 'Acme Inc' );
		$order->set_billing_address_1( '123 Main St' );
		$order->set_billing_address_2( 'Apt 4B' );
		$order->set_billing_city( 'New York' );
		$order->set_billing_state( 'NY' );
		$order->set_billing_postcode( '10001' );
		$order->set_billing_country( 'US' );
		$order->set_billing_email( 'john@example.com' );
		$order->set_billing_phone( '555-1234' );

		$order->set_shipping_first_name( 'Jane' );
		$order->set_shipping_last_name( 'Smith' );
		$order->set_shipping_company( 'Tech Corp' );
		$order->set_shipping_address_1( '456 Oak Ave' );
		$order->set_shipping_address_2( 'Suite 200' );
		$order->set_shipping_city( 'Boston' );
		$order->set_shipping_state( 'MA' );
		$order->set_shipping_postcode( '02101' );
		$order->set_shipping_country( 'US' );
		$order->set_shipping_phone( '555-5678' );

		$order->set_payment_method( 'stripe' );
		$order->set_payment_method_title( 'Credit Card (Stripe)' );
		$order->set_transaction_id( 'txn_abc123def456' );

		$order->set_customer_ip_address( '192.168.1.1' );
		$order->set_customer_user_agent( 'Mozilla/5.0' );
		$order->set_created_via( 'checkout' );

		$date_completed = '2024-01-15 10:30:00';
		$date_paid      = '2024-01-15 10:25:00';
		$order->set_date_completed( $date_completed );
		$order->set_date_paid( $date_paid );

		$order->set_cart_hash( 'cart_hash_xyz789' );

		$order->set_customer_note( 'Please ring doorbell twice' );

		$order->set_download_permissions_granted( true );

		$order->save();
		$order_id = $order->get_id();

		$read_order = wc_get_order( $order_id );

		$this->assertEquals( 'wc_order_test_key_123', $read_order->get_order_key() );
		$this->assertEquals( 1, $read_order->get_customer_id() );

		$this->assertEquals( 'John', $read_order->get_billing_first_name() );
		$this->assertEquals( 'Doe', $read_order->get_billing_last_name() );
		$this->assertEquals( 'Acme Inc', $read_order->get_billing_company() );
		$this->assertEquals( '123 Main St', $read_order->get_billing_address_1() );
		$this->assertEquals( 'Apt 4B', $read_order->get_billing_address_2() );
		$this->assertEquals( 'New York', $read_order->get_billing_city() );
		$this->assertEquals( 'NY', $read_order->get_billing_state() );
		$this->assertEquals( '10001', $read_order->get_billing_postcode() );
		$this->assertEquals( 'US', $read_order->get_billing_country() );
		$this->assertEquals( 'john@example.com', $read_order->get_billing_email() );
		$this->assertEquals( '555-1234', $read_order->get_billing_phone() );

		$this->assertEquals( 'Jane', $read_order->get_shipping_first_name() );
		$this->assertEquals( 'Smith', $read_order->get_shipping_last_name() );
		$this->assertEquals( 'Tech Corp', $read_order->get_shipping_company() );
		$this->assertEquals( '456 Oak Ave', $read_order->get_shipping_address_1() );
		$this->assertEquals( 'Suite 200', $read_order->get_shipping_address_2() );
		$this->assertEquals( 'Boston', $read_order->get_shipping_city() );
		$this->assertEquals( 'MA', $read_order->get_shipping_state() );
		$this->assertEquals( '02101', $read_order->get_shipping_postcode() );
		$this->assertEquals( 'US', $read_order->get_shipping_country() );
		$this->assertEquals( '555-5678', $read_order->get_shipping_phone() );

		$this->assertEquals( 'stripe', $read_order->get_payment_method() );
		$this->assertEquals( 'Credit Card (Stripe)', $read_order->get_payment_method_title() );
		$this->assertEquals( 'txn_abc123def456', $read_order->get_transaction_id() );

		$this->assertEquals( '192.168.1.1', $read_order->get_customer_ip_address() );
		$this->assertEquals( 'Mozilla/5.0', $read_order->get_customer_user_agent() );
		$this->assertEquals( 'checkout', $read_order->get_created_via() );

		$this->assertEquals( $date_completed, $read_order->get_date_completed()->date( 'Y-m-d H:i:s' ) );
		$this->assertEquals( $date_paid, $read_order->get_date_paid()->date( 'Y-m-d H:i:s' ) );

		$this->assertEquals( 'cart_hash_xyz789', $read_order->get_cart_hash() );

		$this->assertEquals( 'Please ring doorbell twice', $read_order->get_customer_note() );

		$this->assertTrue( $read_order->get_download_permissions_granted() );
	}

	/**
	 * Test reading refund data.
	 */
	public function test_reading_refund_data() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$refund = new WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_amount( 50.00 );
		$refund->set_refunded_by( 8 );
		$refund->set_refunded_payment( true );
		$refund->set_reason( 'Customer requested refund' );
		$refund->save();

		$read_refund = wc_get_order( $refund->get_id() );

		$this->assertEquals( 50.00, $read_refund->get_amount() );
		$this->assertEquals( 8, $read_refund->get_refunded_by() );
		$this->assertTrue( $read_refund->get_refunded_payment() );
		$this->assertEquals( 'Customer requested refund', $read_refund->get_reason() );
	}

	/**
	 * Test orderby total functionality works as expected for CPT storage.
	 */
	public function test_orderby_total() {
		// Create orders with different totals.
		$order_totals = array( 100.00, 50.00, 250.50, 75.25, 500.00 );
		$orders       = array();
		foreach ( $order_totals as $order_total ) {
			$order = OrderHelper::create_order();
			$order->set_total( $order_total );
			$order->save();
			$orders[] = $order;
		}

		// Test ascending order.
		$orders_asc = wc_get_orders(
			array(
				'orderby' => 'total',
				'order'   => 'asc',
				'return'  => 'ids',
			)
		);

		$this->assertCount( 5, $orders_asc );

		// Verify ascending order by checking totals.
		$totals_asc = array();
		foreach ( $orders_asc as $order_id ) {
			$order        = wc_get_order( $order_id );
			$totals_asc[] = $order->get_total();
		}

		$expected_totals_asc = array( 50.00, 75.25, 100.00, 250.50, 500.00 );
		$this->assertEquals( $expected_totals_asc, $totals_asc, 'Orders should be sorted by total in ascending order' );

		// Test descending order.
		$orders_desc = wc_get_orders(
			array(
				'orderby' => 'total',
				'order'   => 'desc',
				'return'  => 'ids',
			)
		);

		$this->assertCount( 5, $orders_desc );

		// Verify descending order by checking totals.
		$totals_desc = array();
		foreach ( $orders_desc as $order_id ) {
			$order         = wc_get_order( $order_id );
			$totals_desc[] = $order->get_total();
		}

		$expected_totals_desc = array( 500.00, 250.50, 100.00, 75.25, 50.00 );
		$this->assertEquals( $expected_totals_desc, $totals_desc, 'Orders should be sorted by total in descending order' );

		// Clean up.
		foreach ( $orders as $order ) {
			$order->delete( true );
		}
	}

	/**
	 * Helper method to add a product with COGS value to an order.
	 *
	 * @param WC_Order $order Order object.
	 * @param float    $cogs_value COGS value for the product.
	 * @param int      $quantity Quantity of the product.
	 */
	private function add_product_with_cogs_to_order( WC_Order $order, float $cogs_value, int $quantity ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_cogs_value( $cogs_value );
		$product->save();
		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( $quantity );
		$item->save();
		$order->add_item( $item );
	}

	/**
	 * Helper method to create a test data store with protected methods exposed as public.
	 *
	 * @return WC_Order_Data_Store_CPT Data store with public method overrides.
	 */
	private function get_test_data_store() {
		// phpcs:disable Squiz.Commenting, Generic.CodeAnalysis.UselessOverridingMethod
		return new class() extends WC_Order_Data_Store_CPT {
			public function get_internal_meta_keys() {
				return $this->internal_meta_keys;
			}

			public function update_order_meta_from_object( $order ) {
				parent::update_order_meta_from_object( $order );
			}
		};
		// phpcs:enable Squiz.Commenting, Generic.CodeAnalysis.UselessOverridingMethod
	}

	/**
	 * @testDox Saving an order does not persist its Cost of Goods Sold total value if the feature is disabled.
	 */
	public function test_saving_order_does_not_save_cogs_value_if_cogs_disabled() {
		$this->expect_doing_it_wrong_cogs_disabled( 'WC_Abstract_Order::set_cogs_total_value' );

		$order = new WC_Order();
		$order->set_cogs_total_value( 12.34 );
		$order->save();

		$this->assertFalse( metadata_exists( 'post', $order->get_id(), '_cogs_total_value' ) );
	}

	/**
	 * @testDox Saving an order does not persist its Cost of Goods Sold total value if the feature is enabled but the order doesn't manage it.
	 */
	public function test_saving_order_does_not_save_cogs_value_if_order_has_no_cogs() {
		$this->enable_cogs_feature();

		// phpcs:disable Squiz.Commenting
		$order = new class() extends WC_Order {
			public function has_cogs(): bool {
				return false;
			}
		};
		// phpcs:enable Squiz.Commenting
		$order->set_cogs_total_value( 12.34 );
		$order->save();

		$this->assertFalse( metadata_exists( 'post', $order->get_id(), '_cogs_total_value' ) );
	}

	/**
	 * @testDox Saving an order persists its Cost of Goods Sold total value if the feature is enabled and the order manages it.
	 */
	public function test_saving_order_saves_cogs_value_if_not_zero_and_cogs_enabled() {
		$this->enable_cogs_feature();

		$order = new WC_Order();
		$order->set_cogs_total_value( 12.34 );
		$order->save();

		$this->assertEquals( 12.34, (float) get_post_meta( $order->get_id(), '_cogs_total_value', true ) );

		$order->set_cogs_total_value( 56.78 );
		$order->save();

		$this->assertEquals( 56.78, (float) get_post_meta( $order->get_id(), '_cogs_total_value', true ) );

		$order->set_cogs_total_value( 0 );
		$order->save();

		$this->assertFalse( metadata_exists( 'post', $order->get_id(), '_cogs_total_value' ) );
	}

	/**
	 * @testDox Loading an order reads its Cost of Goods Sold value from the database if the feature is enabled and the order manages it.
	 *
	 * @testWith [true, false]
	 *           [false, true]
	 *           [true, true]
	 *           [false, false]
	 *
	 * @param bool $cogs_enabled True if the feature is enabled.
	 * @param bool $order_has_cogs True if the order manages COGS.
	 */
	public function test_loading_order_loads_cogs_value_if_cogs_enabled( bool $cogs_enabled, bool $order_has_cogs ) {
		if ( $cogs_enabled ) {
			$this->enable_cogs_feature();
		} elseif ( $order_has_cogs ) {
			$this->expect_doing_it_wrong_cogs_disabled( 'WC_Abstract_Order::get_cogs_total_value' );
		}

		$order = new WC_Order();
		$order->save();

		$saved_meta = get_post_meta( $order->get_id(), '_cogs_total_value', true );
		if ( $saved_meta ) {
			delete_post_meta( $order->get_id(), '_cogs_total_value' );
		}

		update_post_meta( $order->get_id(), '_cogs_total_value', '12.34' );

		if ( $order_has_cogs ) {
			$order2 = wc_get_order( $order->get_id() );
		} else {
			// phpcs:disable Squiz.Commenting
			$order2 = new class($order->get_id()) extends WC_Order {
				public function has_cogs(): bool {
					return false;
				}
			};
			// phpcs:enable Squiz.Commenting
		}
		$this->assertEquals( ( $cogs_enabled && $order_has_cogs ) ? 12.34 : 0, $order2->get_cogs_total_value() );
	}

	/**
	 * @testDox It's possible to modify the Cost of Goods Sold value that gets loaded from the database for an order using the 'woocommerce_load_order_cogs_value' filter.
	 */
	public function test_loaded_cogs_value_can_be_modified_via_filter() {
		$received_filter_cogs_value = null;
		$received_filter_item       = null;

		$this->enable_cogs_feature();

		$order = new WC_Order();
		$order->set_cogs_total_value( 12.34 );
		$order->save();

		add_filter(
			'woocommerce_load_order_cogs_value',
			function ( $cogs_value, $item ) use ( &$received_filter_cogs_value, &$received_filter_item ) {
				$received_filter_cogs_value = $cogs_value;
				$received_filter_item       = $item;
				return 56.78;
			},
			10,
			2
		);

		$order2 = wc_get_order( $order->get_id() );

		$this->assertEquals( 12.34, $received_filter_cogs_value );
		$this->assertSame( $order2, $received_filter_item );
		$this->assertEquals( 56.78, $order2->get_cogs_total_value() );
	}

	/**
	 * @testDox It's possible to modify the Cost of Goods Sold value that gets persisted for an order using the 'woocommerce_save_order_cogs_value' filter, returning null suppresses the saving.
	 *
	 * @testWith [56.78, "56.78"]
	 *           [null, "12.34"]
	 *
	 * @param mixed  $filter_return_value The value that the filter will return.
	 * @param string $expected_saved_value The value that is expected to be persisted after the save attempt.
	 */
	public function test_saved_cogs_value_can_be_altered_via_filter_with_null_meaning_dont_save( $filter_return_value, string $expected_saved_value ) {
		$received_filter_cogs_value = null;
		$received_filter_item       = null;

		$this->enable_cogs_feature();

		$order = new WC_Order();
		$order->set_cogs_total_value( 12.34 );
		$order->save();

		add_filter(
			'woocommerce_save_order_cogs_value',
			function ( $cogs_value, $item ) use ( &$received_filter_cogs_value, &$received_filter_item, $filter_return_value ) {
				$received_filter_cogs_value = $cogs_value;
				$received_filter_item       = $item;
				return $filter_return_value;
			},
			10,
			2
		);

		$order->set_cogs_total_value( 56.78 );
		$order->save();

		$this->assertEquals( 56.78, $received_filter_cogs_value );
		$this->assertSame( $order, $received_filter_item );

		$this->assertEquals( $expected_saved_value, (float) get_post_meta( $order->get_id(), '_cogs_total_value', true ) );
	}

	/**
	 * @testDox COGS total value is correctly calculated and persisted when HPOS is disabled.
	 */
	public function test_cogs_total_value_calculated_and_persisted_with_cpt() {
		$this->enable_cogs_feature();

		$product1_cost  = 12.34;
		$product1_qty   = 2;
		$product2_cost  = 5.50;
		$product2_qty   = 3;
		$expected_total = ( $product1_cost * $product1_qty ) + ( $product2_cost * $product2_qty );

		$order = new WC_Order();
		$this->add_product_with_cogs_to_order( $order, $product1_cost, $product1_qty );
		$this->add_product_with_cogs_to_order( $order, $product2_cost, $product2_qty );

		$order->calculate_cogs_total_value();
		$order->save();

		// Verify COGS is saved to database.
		$this->assertEquals( $expected_total, (float) get_post_meta( $order->get_id(), '_cogs_total_value', true ) );

		// Verify COGS is loaded correctly when order is retrieved.
		$loaded_order = wc_get_order( $order->get_id() );
		$this->assertEquals( $expected_total, $loaded_order->get_cogs_total_value() );
	}

	/**
	 * @testDox COGS total value is zero when order has no items with COGS.
	 */
	public function test_cogs_total_value_zero_when_no_cogs_items() {
		$this->enable_cogs_feature();

		$order = new WC_Order();
		$order->calculate_cogs_total_value();
		$order->save();

		// Verify no COGS meta is saved when value is zero.
		$this->assertFalse( metadata_exists( 'post', $order->get_id(), '_cogs_total_value' ) );

		// Verify COGS value is zero when order is retrieved.
		$loaded_order = wc_get_order( $order->get_id() );
		$this->assertEquals( 0, $loaded_order->get_cogs_total_value() );
	}

	/**
	 * @testDox _cogs_total_value is included in internal meta keys to prevent it from showing as custom field.
	 */
	public function test_cogs_total_value_is_internal_meta() {
		$data_store = $this->get_test_data_store();

		$this->assertContains( '_cogs_total_value', $data_store->get_internal_meta_keys(), 'COGS total value should be in internal meta keys' );
	}

	/**
	 * @testDox COGS value is synced via update_order_meta_from_object for compatibility mode.
	 */
	public function test_cogs_in_meta_key_to_props_for_sync() {
		$this->enable_cogs_feature();

		$product_cost  = 10.50;
		$product_qty   = 2;
		$initial_cogs  = $product_cost * $product_qty;
		$modified_cogs = $initial_cogs * 2;

		$order = new WC_Order();
		$this->add_product_with_cogs_to_order( $order, $product_cost, $product_qty );
		$order->calculate_cogs_total_value();
		$order->save();

		$this->assertEquals( $initial_cogs, $order->get_cogs_total_value() );
		$this->assertEquals( $initial_cogs, (float) get_post_meta( $order->get_id(), '_cogs_total_value', true ) );

		// Reload the order and modify COGS value to simulate HPOS order with different value.
		$modified_order = wc_get_order( $order->get_id() );
		$modified_order->set_cogs_total_value( $modified_cogs );

		// Delete the post meta to simulate it not being synced yet.
		delete_post_meta( $order->get_id(), '_cogs_total_value' );
		$this->assertFalse( metadata_exists( 'post', $order->get_id(), '_cogs_total_value' ) );

		// Simulate what happens during compatibility mode backfill.
		$data_store = $this->get_test_data_store();

		// Call update_order_meta_from_object which should sync COGS.
		$data_store->update_order_meta_from_object( $modified_order );

		// Verify the COGS value was synced to the database.
		$this->assertEquals( $modified_cogs, (float) get_post_meta( $order->get_id(), '_cogs_total_value', true ) );

		// Reload and verify.
		$reloaded_order = wc_get_order( $order->get_id() );
		$this->assertEquals( $modified_cogs, $reloaded_order->get_cogs_total_value() );
	}

	/**
	 * @testDox COGS value is synced during backfill via update_order_meta_from_object.
	 */
	public function test_cogs_synced_via_update_order_meta_from_object() {
		$this->enable_cogs_feature();

		$product_cost  = 15.75;
		$product_qty   = 3;
		$expected_cogs = $product_cost * $product_qty;

		$order = new WC_Order();
		$this->add_product_with_cogs_to_order( $order, $product_cost, $product_qty );
		$order->calculate_cogs_total_value();
		$order->save();

		$this->assertEquals( $expected_cogs, $order->get_cogs_total_value() );

		// Verify it's in the database.
		$this->assertEquals( $expected_cogs, (float) get_post_meta( $order->get_id(), '_cogs_total_value', true ) );

		// Delete the COGS meta to simulate it not being synced yet.
		delete_post_meta( $order->get_id(), '_cogs_total_value' );
		$this->assertFalse( metadata_exists( 'post', $order->get_id(), '_cogs_total_value' ) );

		// Reload the order to get fresh state.
		$fresh_order = wc_get_order( $order->get_id() );

		// The fresh order will have 0 COGS since we deleted the meta.
		// Set it to the expected value to simulate an HPOS order with COGS that needs to be synced.
		$fresh_order->set_cogs_total_value( $expected_cogs );

		// Create a test data store to access the protected method.
		$data_store = $this->get_test_data_store();

		// Call update_order_meta_from_object which should sync COGS.
		$data_store->update_order_meta_from_object( $fresh_order );

		// Verify COGS was synced.
		$this->assertEquals( $expected_cogs, (float) get_post_meta( $order->get_id(), '_cogs_total_value', true ) );
	}

	/**
	 * @testDox Items without saved COGS metadata can calculate COGS from products.
	 */
	public function test_items_without_saved_cogs_calculate_from_product() {
		$this->enable_cogs_feature();

		$product_cost  = 15.00;
		$product_qty   = 2;
		$expected_cogs = $product_cost * $product_qty;

		// Create an order with COGS and save it.
		$order = new WC_Order();
		$this->add_product_with_cogs_to_order( $order, $product_cost, $product_qty );
		$order->calculate_totals();
		$order->save();

		// Get the item and manually delete its _cogs_value metadata to simulate an item without saved COGS.
		$items = $order->get_items();
		$item  = reset( $items );
		delete_metadata( 'order_item', $item->get_id(), '_cogs_value' );

		// Reload the order.
		$reloaded_order = wc_get_order( $order->get_id() );

		// The item should not have a saved COGS value.
		$reloaded_items = $reloaded_order->get_items();
		$reloaded_item  = reset( $reloaded_items );

		// When we call calculate_totals, it should calculate COGS from the product.
		$reloaded_order->calculate_totals();

		// Verify the COGS was calculated correctly.
		$this->assertEquals( $expected_cogs, $reloaded_item->get_cogs_value(), 'Item without saved COGS should calculate from product' );
		$this->assertEquals( $expected_cogs, $reloaded_order->get_cogs_total_value(), 'Order total should reflect calculated item COGS' );
	}

	/**
	 * @testDox Refund items always recalculate COGS based on their negative quantity.
	 */
	public function test_refund_items_recalculate_cogs() {
		$this->enable_cogs_feature();

		$product_cost         = 20.00;
		$product_qty          = 10;
		$refund_qty           = 3;
		$expected_order_cogs  = $product_cost * $product_qty;
		$expected_refund_cogs = -( $product_cost * $refund_qty );

		// Create a product with COGS and price.
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( $product_cost );
		$product->set_cogs_value( $product_cost );
		$product->save();

		// Create an order with COGS.
		$order = new WC_Order();
		$order->add_product( $product, $product_qty );
		$order->calculate_totals();
		$order->save();

		$this->assertEquals( $expected_order_cogs, $order->get_cogs_total_value() );

		// Get the order item.
		$order_items = array_values( $order->get_items( 'line_item' ) );
		$order_item  = $order_items[0];

		// Create a refund.
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $product_cost * $refund_qty,
				'reason'     => 'testing',
				'line_items' => array(
					$order_item->get_id() => array(
						'qty'          => $refund_qty,
						'refund_total' => $product_cost * $refund_qty,
					),
				),
			)
		);

		$this->assertNotInstanceOf( 'WP_Error', $refund, 'Refund creation should not return an error' );
		$refund->save();

		// Verify the refund has the correct COGS (negative value).
		$this->assertEquals( $expected_refund_cogs, $refund->get_cogs_total_value(), 'Refund should have negative COGS' );

		// Recalculate order totals and verify COGS is adjusted for the refund.
		$order->calculate_totals();
		$expected_final_cogs = $expected_order_cogs + $expected_refund_cogs;
		$this->assertEquals( $expected_final_cogs, $order->get_cogs_total_value(), 'Order COGS should be reduced by refund amount' );
	}

	/**
	 * @testdox CPT cache priming populates refund total and tax caches with correct values.
	 */
	public function test_prime_caches_for_orders_primes_refund_totals(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );

		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '20',
				'tax_rate_name'     => 'tax',
				'tax_rate_order'    => '1',
				'tax_rate_shipping' => '1',
			)
		);

		$rate = new WC_Shipping_Rate( 'flat_rate_shipping', 'Flat rate shipping', '10', array(), 'flat_rate' );
		$item = new WC_Order_Item_Shipping();
		$item->set_props(
			array(
				'method_title' => $rate->label,
				'method_id'    => $rate->id,
				'total'        => wc_format_decimal( $rate->cost ),
				'taxes'        => $rate->taxes,
			)
		);

		$order = WC_Helper_Order::create_order();
		$order->add_item( $item );
		$order->calculate_totals();
		$order->save();

		$product_item_id  = current( $order->get_items() )->get_id();
		$shipping_item_id = current( $order->get_items( 'shipping' ) )->get_id();

		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$product_item_id  => array(
						'id'           => $product_item_id,
						'qty'          => 1,
						'refund_total' => 10,
						'refund_tax'   => array( 1 => 2 ),
					),
					$shipping_item_id => array(
						'id'           => $shipping_item_id,
						'qty'          => 1,
						'refund_total' => 10,
						'refund_tax'   => array( 1 => 3 ),
					),
				),
			)
		);

		wp_cache_flush();
		WC_Cache_Helper::invalidate_cache_group( 'orders' );

		$data_store = WC_Data_Store::load( 'order' );
		$data_store->prime_caches_for_orders(
			array( $order->get_id() ),
			array(
				'fields'    => 'all',
				'post_type' => 'shop_order',
			)
		);

		$cache_prefix = WC_Cache_Helper::get_cache_prefix( 'orders' );
		$order_id     = $order->get_id();

		$cached_total_refunded = wp_cache_get( $cache_prefix . 'total_refunded' . $order_id, 'orders' );
		$cached_tax_refunded   = wp_cache_get( $cache_prefix . 'total_tax_refunded' . $order_id, 'orders' );

		$this->assertNotFalse( $cached_total_refunded, 'Total refunded should be cached after priming' );
		$this->assertNotFalse( $cached_tax_refunded, 'Total tax refunded should be cached after priming' );
		$this->assertIsFloat( $cached_total_refunded, 'Cached total refunded should be a float' );
		$this->assertEquals( 5.0, $cached_tax_refunded, 'Cached tax refunded should equal sum of product tax (2) + shipping tax (3)' );
	}

	/**
	 * @testdox CPT cache priming populates order item meta caches so item access does not trigger additional queries.
	 */
	public function test_prime_caches_for_orders_primes_item_meta(): void {
		$order = WC_Helper_Order::create_order();

		wp_cache_flush();
		WC_Cache_Helper::invalidate_cache_group( 'orders' );

		$data_store = WC_Data_Store::load( 'order' );
		$data_store->prime_caches_for_orders(
			array( $order->get_id() ),
			array(
				'fields'    => 'all',
				'post_type' => 'shop_order',
			)
		);

		$reloaded_order = wc_get_order( $order->get_id() );
		$items          = $reloaded_order->get_items();

		$this->assertNotEmpty( $items, 'Order should have line items' );

		foreach ( $items as $item ) {
			$this->assertGreaterThan( 0, $item->get_product_id(), 'Item should have a product ID from cached meta' );
		}
	}

	/**
	 * Create an order whose stored modified date is in 2020.
	 *
	 * @return WC_Order The order, read back from the database.
	 */
	private function create_order_modified_in_the_past(): WC_Order {
		$order = OrderHelper::create_order();
		$GLOBALS['wpdb']->update(
			$GLOBALS['wpdb']->posts,
			array(
				'post_modified'     => get_date_from_gmt( self::PAST_MODIFIED_GMT ),
				'post_modified_gmt' => self::PAST_MODIFIED_GMT,
			),
			array( 'ID' => $order->get_id() )
		);
		clean_post_cache( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( strtotime( self::PAST_MODIFIED_GMT ), $order->get_date_modified()->getTimestamp(), 'The order should start with the backdated modified date.' );

		return $order;
	}

	/**
	 * Assert that both the order object and the stored order have a modified date after the backdated one.
	 *
	 * @param WC_Order $order The saved order.
	 */
	private function assert_date_modified_moved( WC_Order $order ): void {
		$this->assertGreaterThan( strtotime( self::PAST_MODIFIED_GMT ), $order->get_date_modified()->getTimestamp(), 'The order object should have the new modified date.' );

		$stored = wc_get_order( $order->get_id() );
		$this->assertGreaterThan( strtotime( self::PAST_MODIFIED_GMT ), $stored->get_date_modified()->getTimestamp(), 'The stored order should have the new modified date.' );
		$this->assertSame(
			$stored->get_date_modified()->getTimestamp(),
			strtotime( get_post_field( 'post_modified_gmt', $order->get_id(), 'raw' ) . ' UTC' ),
			'post_modified_gmt should match the order modified date.'
		);
	}

	/**
	 * @testdox Saving an order whose changes are all stored in meta, like new totals, updates its modified date.
	 */
	public function test_update_with_meta_only_changes_updates_date_modified(): void {
		$order = $this->create_order_modified_in_the_past();

		$order->set_total( (float) $order->get_total() + 5 );
		$order->save();

		$this->assert_date_modified_moved( $order );
	}

	/**
	 * @testdox Saving an order after changing only custom meta updates its modified date.
	 */
	public function test_update_with_custom_meta_only_updates_date_modified(): void {
		$order = $this->create_order_modified_in_the_past();

		$order->update_meta_data( '_test_custom_meta', 'value' );
		$order->save();

		$this->assert_date_modified_moved( $order );
		$this->assertSame( 'value', wc_get_order( $order->get_id() )->get_meta( '_test_custom_meta' ), 'The custom meta should be saved.' );
	}

	/**
	 * @testdox Saving an order after renaming one of its items updates its modified date.
	 */
	public function test_update_after_item_rename_updates_date_modified(): void {
		$order = $this->create_order_modified_in_the_past();

		$items = $order->get_items();
		$item  = reset( $items );
		$item->set_name( 'Renamed item' );
		$order->save();

		$this->assert_date_modified_moved( $order );
		$this->assertSame( 'Renamed item', WC_Order_Factory::get_order_item( $item->get_id() )->get_name(), 'The item rename should be saved.' );
	}

	/**
	 * @testdox Saving an order after adding a zero-amount fee updates its modified date.
	 */
	public function test_update_after_adding_zero_fee_updates_date_modified(): void {
		$order = $this->create_order_modified_in_the_past();

		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Free gift wrap' );
		$fee->set_total( '0' );
		$order->add_item( $fee );
		$order->save();

		$this->assert_date_modified_moved( $order );
	}

	/**
	 * @testdox Saving an order without changes updates its modified date, as the HPOS data store does.
	 */
	public function test_update_without_changes_updates_date_modified(): void {
		$order = $this->create_order_modified_in_the_past();

		$order->save();

		$this->assert_date_modified_moved( $order );
	}

	/**
	 * @testdox CPT order queries return matching orders when the "$filter" filter replaces an unknown status with a registered one.
	 *
	 * @dataProvider cpt_query_args_filter_provider
	 * @param string $filter Filter that receives the WP_Query args.
	 */
	public function test_cpt_order_queries_respect_filter_replacing_unknown_status_with_registered_one( string $filter ): void {
		$order_ids = $this->create_orders_with_interleaved_statuses( 3 );

		add_filter(
			$filter,
			function ( $wp_query_args ) {
				$wp_query_args['post_status'] = array( OrderInternalStatus::COMPLETED );
				return $wp_query_args;
			}
		);

		$queried_order_ids = wc_get_orders(
			array(
				'status' => 'foobar',
				'limit'  => -1,
				'return' => 'ids',
			)
		);

		$this->assertSame( array( $order_ids[2] ), $queried_order_ids, 'The status set by the filter should be validated instead of the original unknown one.' );
	}

	/**
	 * @testdox CPT order queries return no orders when the "$filter" filter replaces a registered status with an unknown one.
	 *
	 * @dataProvider cpt_query_args_filter_provider
	 * @param string $filter Filter that receives the WP_Query args.
	 */
	public function test_cpt_order_queries_return_empty_when_filter_replaces_registered_status_with_unknown_one( string $filter ): void {
		$this->create_orders_with_interleaved_statuses( 3 );

		add_filter(
			$filter,
			function ( $wp_query_args ) {
				$wp_query_args['post_status'] = 'foobar';
				return $wp_query_args;
			}
		);

		$queried_order_ids = wc_get_orders(
			array(
				'status' => OrderStatus::COMPLETED,
				'limit'  => -1,
				'return' => 'ids',
			)
		);

		$this->assertSame( array(), $queried_order_ids, 'An unknown status set by the filter should not make the query return every order.' );
	}

	/**
	 * @testdox CPT order queries return no orders when the "$filter" filter sets an uppercase status string, which WP_Query cannot match.
	 *
	 * @dataProvider cpt_query_args_filter_provider
	 * @param string $filter Filter that receives the WP_Query args.
	 */
	public function test_cpt_order_queries_return_empty_when_filter_sets_uppercase_status_string( string $filter ): void {
		$this->create_orders_with_interleaved_statuses( 3 );

		add_filter(
			$filter,
			function ( $wp_query_args ) {
				$wp_query_args['post_status'] = 'WC-COMPLETED';
				return $wp_query_args;
			}
		);

		$queried_order_ids = wc_get_orders(
			array(
				'status' => OrderStatus::COMPLETED,
				'limit'  => -1,
				'return' => 'ids',
			)
		);

		$this->assertSame( array(), $queried_order_ids, 'WP_Query strips uppercase letters from a status string, so the status should be validated as WP_Query sees it.' );
	}

	/**
	 * @testdox CPT order queries return matching orders when a query filter sets a status that WP_Query normalizes to a registered one.
	 *
	 * @testWith [["WC-COMPLETED"]]
	 *           ["wc-completed "]
	 *
	 * @param string|array $post_status Status value set by the filter.
	 */
	public function test_cpt_order_queries_validate_filtered_status_as_wp_query_normalizes_it( $post_status ): void {
		$order_ids = $this->create_orders_with_interleaved_statuses( 3 );

		add_filter(
			'woocommerce_order_data_store_cpt_get_orders_query',
			function ( $wp_query_args ) use ( $post_status ) {
				$wp_query_args['post_status'] = $post_status;
				return $wp_query_args;
			}
		);

		$queried_order_ids = wc_get_orders(
			array(
				'status' => 'foobar',
				'limit'  => -1,
				'return' => 'ids',
			)
		);

		$this->assertSame( array( $order_ids[2] ), $queried_order_ids, 'A status that WP_Query can match after its own normalization should not be treated as unknown.' );
	}

	/**
	 * @testdox CPT order queries with default statuses still find orders before order statuses are registered, as during upgrades.
	 */
	public function test_cpt_order_queries_find_orders_before_order_statuses_are_registered(): void {
		global $wp_post_statuses;

		$order_ids = $this->create_orders_with_interleaved_statuses( 3 );

		$registered_statuses = $wp_post_statuses;
		foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
			unset( $wp_post_statuses[ $status ] );
		}

		try {
			$queried_order_ids = wc_get_orders(
				array(
					'limit'  => -1,
					'return' => 'ids',
				)
			);
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the global changed above.
			$wp_post_statuses = $registered_statuses;
		}

		$this->assertEqualsCanonicalizing( $order_ids, $queried_order_ids, 'Default order statuses should count as known even before they are registered, so early queries such as the HPOS new-shop check still find orders.' );
	}

	/**
	 * @testdox CPT order queries for an unknown status return no orders even before order statuses are registered.
	 */
	public function test_cpt_order_queries_return_empty_for_unknown_status_before_order_statuses_are_registered(): void {
		global $wp_post_statuses;

		$this->create_orders_with_interleaved_statuses( 3 );

		$registered_statuses = $wp_post_statuses;
		foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
			unset( $wp_post_statuses[ $status ] );
		}

		try {
			$queried_order_ids = wc_get_orders(
				array(
					'status' => 'foobar',
					'limit'  => -1,
					'return' => 'ids',
				)
			);
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the global changed above.
			$wp_post_statuses = $registered_statuses;
		}

		$this->assertSame( array(), $queried_order_ids, 'The early-query fallback should only make order statuses known, not unknown ones.' );
	}

	/**
	 * @testdox CPT order queries return every order when the "$filter" filter replaces the status with "any".
	 *
	 * @dataProvider cpt_query_args_filter_provider
	 * @param string $filter Filter that receives the WP_Query args.
	 */
	public function test_cpt_order_queries_respect_filter_replacing_status_with_any( string $filter ): void {
		$order_ids = $this->create_orders_with_interleaved_statuses( 3 );

		add_filter(
			$filter,
			function ( $wp_query_args ) {
				$wp_query_args['post_status'] = 'any';
				return $wp_query_args;
			}
		);

		$queried_order_ids = wc_get_orders(
			array(
				'status' => 'foobar',
				'limit'  => -1,
				'return' => 'ids',
			)
		);

		$this->assertSame( $order_ids, $queried_order_ids, 'A special status set by the filter should not be treated as unknown.' );
	}

	/**
	 * @testdox CPT order queries do not fail when the woocommerce_order_data_store_cpt_get_orders_query filter returns a query string.
	 */
	public function test_cpt_order_queries_accept_query_string_from_filter(): void {
		$order_ids = $this->create_orders_with_interleaved_statuses( 3 );

		add_filter(
			'woocommerce_order_data_store_cpt_get_orders_query',
			function () {
				return 'post_type=shop_order&post_status=' . OrderInternalStatus::COMPLETED . '&fields=ids';
			}
		);

		$queried_order_ids = wc_get_orders(
			array(
				'status' => OrderStatus::COMPLETED,
				'limit'  => -1,
				'return' => 'ids',
			)
		);

		$this->assertSame( array( $order_ids[2] ), $queried_order_ids, 'A query string returned by the filter should still reach WP_Query.' );
	}

	/**
	 * @testdox CPT order queries return no orders for an order status that was left out of the post status registration.
	 */
	public function test_cpt_order_queries_return_empty_for_order_status_left_out_of_registration(): void {
		global $wp_post_statuses;

		$this->create_orders_with_interleaved_statuses( 3 );

		$registered_statuses = $wp_post_statuses;
		unset( $wp_post_statuses[ OrderInternalStatus::COMPLETED ] );

		try {
			$queried_order_ids = wc_get_orders(
				array(
					'status' => OrderStatus::COMPLETED,
					'limit'  => -1,
					'return' => 'ids',
				)
			);
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the global changed above.
			$wp_post_statuses = $registered_statuses;
		}

		$this->assertSame( array(), $queried_order_ids, 'A status listed by wc_get_order_statuses() but not registered as a post status should not make the query return every order.' );
	}

	/**
	 * Provides filters that can change the WP_Query args of CPT order queries.
	 *
	 * @return array<string, array{string}>
	 */
	public function cpt_query_args_filter_provider(): array {
		return array(
			'woocommerce_get_wp_query_args' => array( 'woocommerce_get_wp_query_args' ),
			'woocommerce_order_data_store_cpt_get_orders_query' => array( 'woocommerce_order_data_store_cpt_get_orders_query' ),
		);
	}

	/**
	 * @testdox Unsupported order query arguments are reported in English, with the singular or plural wording for their count, whatever the site language.
	 *
	 * @testWith [["meta_query"], "Order query argument (meta_query) is not supported on the current order datastore."]
	 *           [["meta_query", "field_query"], "Order query arguments (meta_query, field_query) are not supported on the current order datastore."]
	 *
	 * @param string[] $unsupported_args Unsupported query arguments to pass.
	 * @param string   $expected_message Expected start of the diagnostic message.
	 */
	public function test_query_reports_unsupported_args_in_english( array $unsupported_args, string $expected_message ): void {
		$this->setExpectedIncorrectUsage( WC_Order_Data_Store_CPT::class . '::query' );
		add_filter(
			'ngettext',
			function ( $translation, $single, $plural, $number, $domain ) {
				return 'woocommerce' === $domain ? 'Übersetzt: ' . ( 1 === $number ? $single : $plural ) : $translation;
			},
			10,
			5
		);
		$messages = array();
		add_action(
			'doing_it_wrong_run',
			function ( $function_name, $message ) use ( &$messages ) {
				$messages[ $function_name ] = $message;
			},
			10,
			2
		);

		$query_vars = array_fill_keys( $unsupported_args, array( array( 'key' => '_unsupported_probe' ) ) );
		( new WC_Order_Data_Store_CPT() )->query( $query_vars );

		$this->assertArrayHasKey( WC_Order_Data_Store_CPT::class . '::query', $messages, 'Unsupported arguments should raise a notice.' );
		$this->assertStringStartsWith( $expected_message, $messages[ WC_Order_Data_Store_CPT::class . '::query' ], 'The notice should use the English wording for the argument count.' );
	}

	/**
	 * @testdox Should ask the HPOS synchronizer to copy the order after the $setter operational flag setter runs.
	 * @testWith ["set_download_permissions_granted", "_download_permissions_granted", "yes"]
	 *           ["set_recorded_sales", "_recorded_sales", "yes"]
	 *           ["set_recorded_coupon_usage_counts", "_recorded_coupon_usage_counts", "yes"]
	 *           ["set_email_sent", "_new_order_email_sent", "true"]
	 *           ["set_stock_reduced", "_order_stock_reduced", "yes"]
	 *
	 * @param string $setter         Data store setter method name.
	 * @param string $meta_key       Meta key the setter writes.
	 * @param string $expected_value Value expected in the meta when the synchronizer is called.
	 */
	public function test_operational_flag_setters_sync_order_to_hpos( string $setter, string $meta_key, string $expected_value ): void {
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		$synchronizer = $this->getMockBuilder( DataSynchronizer::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'handle_updated_order' ) )
			->getMock();
		$synchronizer->expects( $this->once() )
			->method( 'handle_updated_order' )
			->willReturnCallback(
				function ( $synced_order_id ) use ( $order_id, $meta_key, $expected_value ) {
					$this->assertSame( $order_id, $synced_order_id );
					$this->assertSame( $expected_value, get_post_meta( $order_id, $meta_key, true ), 'The meta should be updated before syncing.' );
				}
			);

		$container = wc_get_container();
		$container->replace( DataSynchronizer::class, $synchronizer );
		$container->reset_all_resolved();

		try {
			( new WC_Order_Data_Store_CPT() )->$setter( $order, true );
		} finally {
			$container->reset_replacement( DataSynchronizer::class );
			$container->reset_all_resolved();
		}
	}

	/**
	 * @testdox Malformed date and customer args return no orders instead of a fatal error.
	 *
	 * @dataProvider malformed_query_arg_provider
	 * @param string $query_var The query var.
	 * @param mixed  $value     The malformed value.
	 */
	public function test_malformed_query_arg_returns_no_orders( string $query_var, $value ): void {
		$order = WC_Helper_Order::create_order( 1 );
		$order->set_date_created( '2000-01-01T10:00:00' );
		$order->set_date_paid( '2000-01-01T10:00:00' );
		$order->save();

		$valid_values = array(
			'date_created' => '2000-01-01',
			'date_paid'    => '2000-01-01',
			'customer'     => 1,
		);

		$this->assertSame(
			array( $order->get_id() ),
			wc_get_orders(
				array(
					$query_var => $valid_values[ $query_var ],
					'return'   => 'ids',
				)
			),
			'A valid value should match the order'
		);

		$queried_orders = wc_get_orders(
			array(
				$query_var => $value,
				'return'   => 'ids',
			)
		);

		$this->assertSame( array(), $queried_orders, 'A malformed value should not match any order' );
	}

	/**
	 * @testdox An empty date array applies no date filter, like an unset date arg.
	 */
	public function test_empty_date_array_applies_no_date_filter(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_date_created( '2000-01-01T10:00:00' );
		$order->save();
		$other_order = WC_Helper_Order::create_order();

		$queried_orders = wc_get_orders(
			array(
				'date_created' => array(),
				'return'       => 'ids',
			)
		);

		sort( $queried_orders );
		$this->assertSame( array( $order->get_id(), $other_order->get_id() ), $queried_orders );
	}

	/**
	 * Data provider for test_malformed_query_arg_returns_no_orders.
	 *
	 * @return array
	 */
	public function malformed_query_arg_provider(): array {
		return array(
			'date, array'                => array( 'date_created', array( '2000-01-01' ) ),
			'date, object'               => array( 'date_paid', new stdClass() ),
			'customer, object'           => array( 'customer', new stdClass() ),
			'customer, object in array'  => array( 'customer', array( 1, new stdClass() ) ),
			'customer, Stringable email' => array( 'customer', new WC_Order_Data_Store_CPT_Test_Stringable( 'admin@example.org' ) ),
		);
	}

	/**
	 * @testdox clear_recorded_coupon_usage_counts() clears a set flag once, and only while the stored status matches the order object.
	 */
	public function test_clear_recorded_coupon_usage_counts(): void {
		$sut         = new WC_Order_Data_Store_CPT();
		$order       = $this->create_cancelled_order_with_counted_coupon_usage( $sut );
		$other_order = $this->create_cancelled_order_with_counted_coupon_usage( $sut );

		$copy_with_other_status = clone $order;
		$copy_with_other_status->set_status( OrderStatus::FAILED );
		$this->assertFalse( $sut->clear_recorded_coupon_usage_counts( $copy_with_other_status ), 'The flag should not be cleared when the stored status differs' );
		$this->assertTrue( $sut->get_recorded_coupon_usage_counts( $order->get_id() ), 'The flag should stay set' );

		$this->assertTrue( $sut->clear_recorded_coupon_usage_counts( $order ), 'A set flag should be cleared' );
		$this->assertFalse( $sut->get_recorded_coupon_usage_counts( $order->get_id() ), 'The flag should read as cleared' );
		$this->assertFalse( $order->get_recorded_coupon_usage_counts(), 'The order object should be updated' );
		$this->assertTrue( $sut->get_recorded_coupon_usage_counts( $other_order->get_id() ), 'Other orders should keep their flag' );

		$this->assertFalse( $sut->clear_recorded_coupon_usage_counts( $order ), 'A cleared flag should not be cleared again' );
	}

	/**
	 * @testdox get_stored_recorded_coupon_usage_counts() reads the flag from the database, not from the cache.
	 */
	public function test_get_stored_recorded_coupon_usage_counts(): void {
		global $wpdb;

		$sut   = new WC_Order_Data_Store_CPT();
		$order = $this->create_cancelled_order_with_counted_coupon_usage( $sut );
		$this->assertFalse( $sut->get_stored_recorded_coupon_usage_counts( WC_Helper_Order::create_order() ), 'An order without the flag should read as not counted' );
		$this->assertTrue( $sut->get_stored_recorded_coupon_usage_counts( $order ), 'A set flag should read as counted' );

		$this->assertTrue( $sut->get_recorded_coupon_usage_counts( $order ), 'The cached read should see the set flag' );
		$wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => 'no' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			array(
				'post_id'  => $order->get_id(),
				'meta_key' => '_recorded_coupon_usage_counts', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);

		$this->assertTrue( $sut->get_recorded_coupon_usage_counts( $order ), 'The cached read should still see the old value' );
		$this->assertFalse( $sut->get_stored_recorded_coupon_usage_counts( $order ), 'The stored read should see the cleared flag' );
	}

	/**
	 * Create a cancelled order marked as having its coupon usage counted.
	 *
	 * @param WC_Order_Data_Store_CPT $data_store Data store to mark the order with.
	 * @return WC_Order
	 */
	private function create_cancelled_order_with_counted_coupon_usage( WC_Order_Data_Store_CPT $data_store ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::CANCELLED );
		$order->save();
		$data_store->set_recorded_coupon_usage_counts( $order, true );

		return $order;
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test double.
/**
 * A Stringable value for customer query tests.
 */
class WC_Order_Data_Store_CPT_Test_Stringable {
	/**
	 * The string value.
	 *
	 * @var string
	 */
	private $value;

	/**
	 * Constructor.
	 *
	 * @param string $value The string value.
	 */
	public function __construct( string $value ) {
		$this->value = $value;
	}

	/**
	 * @return string
	 */
	public function __toString(): string {
		return $this->value;
	}
}
