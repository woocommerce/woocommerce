<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Reports\Orders\Stats;

use Automattic\WooCommerce\Admin\API\Reports\Customers\DataStore as CustomersDataStore;
use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as OrdersStatsDataStore;
use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Enums\OrderInternalStatus;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Admin\Schedulers\OrdersScheduler;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Helper_Order;
use WC_Unit_Test_Case;
use WP_Error;

/**
 * Tests for Orders Stats DataStore.
 */
class DataStoreTest extends WC_Unit_Test_Case {

	/**
	 * Previous woocommerce_db_version for restore.
	 *
	 * @var mixed
	 */
	private $previous_db_version;

	/**
	 * Previous woocommerce_analytics_uses_old_full_refund_data for restore.
	 *
	 * @var mixed
	 */
	private $previous_old_full_refund_flag;

	/**
	 * Post status registered by a test, unregistered in tearDown() so a failed assertion does not leak it.
	 *
	 * @var string|null
	 */
	private $registered_post_status = null;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->previous_db_version           = get_option( 'woocommerce_db_version' );
		$this->previous_old_full_refund_flag = get_option( 'woocommerce_analytics_uses_old_full_refund_data' );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		if ( false !== $this->previous_db_version ) {
			update_option( 'woocommerce_db_version', $this->previous_db_version );
		} else {
			delete_option( 'woocommerce_db_version' );
		}
		if ( false !== $this->previous_old_full_refund_flag ) {
			update_option( 'woocommerce_analytics_uses_old_full_refund_data', $this->previous_old_full_refund_flag );
		} else {
			delete_option( 'woocommerce_analytics_uses_old_full_refund_data' );
		}
		if ( null !== $this->registered_post_status ) {
			unset( $GLOBALS['wp_post_statuses'][ $this->registered_post_status ] );
			$this->registered_post_status = null;
		}
		parent::tearDown();
	}

	/**
	 * @testdox Lump-sum full refund without _refund_type stores parent product net in order stats.
	 */
	public function test_lump_sum_full_refund_without_refund_type_uses_parent_net_total(): void {
		update_option( 'woocommerce_db_version', '10.2.0' );
		update_option( 'woocommerce_analytics_uses_old_full_refund_data', 'no' );

		$order = WC_Helper_Order::create_order();
		// Add cart tax so we assert tax and shipping are both stripped from net, not only shipping.
		$order->set_cart_tax( 5.00 );
		$order->set_total( 55.00 );
		$order->save();
		$order->update_status( 'completed' );

		$remaining = (float) wc_format_decimal( $order->get_total() - $order->get_total_refunded() );
		$refund    = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $remaining,
				'line_items' => array(),
			)
		);

		$this->assertNotInstanceOf( WP_Error::class, $refund );

		global $wpdb;
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->delete(
				$wpdb->prefix . 'wc_orders_meta',
				array(
					'order_id' => $refund->get_id(),
					'meta_key' => '_refund_type', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Test fixture: clear refund type meta.
				),
				array( '%d', '%s' )
			);
		} else {
			delete_post_meta( $refund->get_id(), '_refund_type' );
		}

		if ( OrderUtil::orders_cache_usage_is_enabled() ) {
			wc_get_container()->get( OrderCache::class )->remove( $refund->get_id() );
		}

		$refund_after_clear = wc_get_order( $refund->get_id() );
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund_after_clear );
		$this->assertEmpty( $refund_after_clear->get_meta( '_refund_type', true ) );

		OrdersStatsDataStore::sync_order( $refund->get_id() );

		$net_total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT net_total FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d",
				$refund->get_id()
			)
		);

		$expected_net = -1 * ( $order->get_total() - $order->get_total_tax() - $order->get_shipping_total() );

		$this->assertEqualsWithDelta( $expected_net, $net_total, 0.02 );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * @testdox A partial refund followed by a full refund does not double-count the returns amount.
	 *
	 * Regression test for https://github.com/woocommerce/woocommerce/issues/66217: the full-refund
	 * row used to store the whole parent order total again, ignoring the amount an earlier partial
	 * refund had already recorded, so the Revenue report over-counted returns.
	 */
	public function test_partial_then_full_refund_does_not_double_count_returns(): void {
		update_option( 'woocommerce_db_version', '10.2.0' );
		update_option( 'woocommerce_analytics_uses_old_full_refund_data', 'no' );

		// Order: net 40 (4 x $10 product) + tax 5 + shipping 10 = 55 gross.
		$order = WC_Helper_Order::create_order();
		$order->set_cart_tax( 5.00 );
		$order->set_total( 55.00 );
		$order->save();
		$order->update_status( 'completed' );

		$product_item_id = array_key_first( $order->get_items() );

		// Partial refund: 2 of the 4 product units ($20) with a real line-item breakdown.
		$partial = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 20.00,
				'line_items' => array(
					$product_item_id => array(
						'qty'          => 2,
						'refund_total' => 20.00,
					),
				),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $partial );

		// Full refund of the remainder as a lump sum (no line items), flagged as a full refund.
		$remaining = (float) wc_format_decimal( $order->get_total() - $order->get_total_refunded() );
		$full      = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $remaining,
				'line_items' => array(),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $full );
		$full->update_meta_data( '_refund_type', 'full' );
		$full->save_meta_data();
		if ( OrderUtil::orders_cache_usage_is_enabled() ) {
			wc_get_container()->get( OrderCache::class )->remove( $full->get_id() );
		}

		OrdersStatsDataStore::sync_order( $order->get_id() );
		OrdersStatsDataStore::sync_order( $partial->get_id() );
		OrdersStatsDataStore::sync_order( $full->get_id() );

		global $wpdb;

		// Reported returns = absolute gross (net + tax + shipping) summed over the refund rows.
		$returns = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ABS( SUM( net_total + tax_total + shipping_total ) ) FROM {$wpdb->prefix}wc_order_stats WHERE parent_id = %d",
				$order->get_id()
			)
		);
		// Once (the order gross), not the partial refund counted twice ($75 before the fix).
		$this->assertEqualsWithDelta( 55.00, $returns, 0.02 );

		// The net portion across refunds should reconstruct the order net exactly once.
		$refunded_net = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT SUM( net_total ) FROM {$wpdb->prefix}wc_order_stats WHERE parent_id = %d",
				$order->get_id()
			)
		);
		$this->assertEqualsWithDelta( -40.00, $refunded_net, 0.02 );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * @testdox A lump-sum refund of a never-paid order stores no paid or completed date, so date-filtered reports exclude it with its parent.
	 *
	 * Regression test for https://github.com/woocommerce/woocommerce/issues/37065: a failed
	 * (never-paid) order manually set to "refunded" produced a refund stats row with
	 * date_paid and date_completed backfilled from its own creation date. The parent row
	 * (both dates NULL) was excluded from date-filtered Revenue reports while the refund row
	 * was included, so the pair no longer cancelled out: Returns, Net sales and Taxes all
	 * showed amounts for money that was never collected.
	 */
	public function test_refund_of_never_paid_order_has_null_date_paid(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_status( 'failed' );
		$order->save();
		$this->assertNull( $order->get_date_paid(), 'Fixture order must never have been paid.' );

		// Setting the status to "refunded" fires wc_order_fully_refunded(), creating the lump-sum refund.
		$order->update_status( 'refunded' );
		$refunds = $order->get_refunds();
		$this->assertCount( 1, $refunds, 'Marking the order refunded should create one lump-sum refund.' );
		$refund = reset( $refunds );

		OrdersStatsDataStore::sync_order( $order->get_id() );
		OrdersStatsDataStore::sync_order( $refund->get_id() );

		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT order_id, date_paid, date_completed FROM {$wpdb->prefix}wc_order_stats WHERE order_id IN (%d, %d)",
				$order->get_id(),
				$refund->get_id()
			),
			OBJECT_K
		);

		$this->assertCount( 2, $rows, 'Both the order and its refund should have stats rows.' );
		$this->assertNull( $rows[ $order->get_id() ]->date_paid, 'A never-paid order should carry no paid date.' );
		$this->assertNull( $rows[ $refund->get_id() ]->date_paid, 'A refund of a never-paid order should carry no paid date.' );
		$this->assertNull( $rows[ $refund->get_id() ]->date_completed, 'A refund of a never-completed order should carry no completed date.' );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * @testdox A refund of a paid order keeps its own creation date as the stats row paid and completed dates.
	 */
	public function test_refund_of_paid_order_keeps_own_date_paid(): void {
		$order = WC_Helper_Order::create_order();
		$order->update_status( 'completed' );
		$this->assertNotNull( $order->get_date_paid(), 'Fixture order must have been paid.' );

		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => (float) wc_format_decimal( $order->get_total() - $order->get_total_refunded() ),
				'line_items' => array(),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $refund );

		OrdersStatsDataStore::sync_order( $refund->get_id() );

		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT date_paid, date_completed, date_created FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d",
				$refund->get_id()
			)
		);

		$this->assertNotNull( $row, 'The refund should have a stats row.' );
		$this->assertSame( $row->date_created, $row->date_paid, 'A refund of a paid order should keep its creation date as the paid date.' );
		$this->assertSame( $row->date_created, $row->date_completed, 'A refund of a completed order should keep its creation date as the completed date.' );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * @testdox A refund of a paid-but-never-completed order backfills only the paid date and keeps the completed date empty.
	 */
	public function test_refund_of_paid_uncompleted_order_backfills_only_date_paid(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_date_paid( time() );
		$order->set_status( 'processing' );
		$order->save();
		$this->assertNotNull( $order->get_date_paid(), 'Fixture order must have been paid.' );
		$this->assertNull( $order->get_date_completed(), 'Fixture order must never have been completed.' );

		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => (float) wc_format_decimal( $order->get_total() - $order->get_total_refunded() ),
				'line_items' => array(),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $refund );

		OrdersStatsDataStore::sync_order( $refund->get_id() );

		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT date_paid, date_completed, date_created FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d",
				$refund->get_id()
			)
		);

		$this->assertNotNull( $row, 'The refund should have a stats row.' );
		$this->assertSame( $row->date_created, $row->date_paid, 'A refund of a paid order should keep its creation date as the paid date.' );
		$this->assertNull( $row->date_completed, 'A refund of a never-completed order should carry no completed date.' );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * @testdox Deleting a refund removes its analytics rows while keeping the parent order's rows.
	 *
	 * Regression test for HPOS refund deletion leaving orphaned analytics rows:
	 * OrdersTableRefundDataStore::delete() fired no hooks, so the refund's
	 * wc_order_stats and wc_order_product_lookup rows survived the deletion and
	 * permanently skewed Revenue, Orders and Products reports.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/48955
	 */
	public function test_deleting_refund_removes_analytics_rows(): void {
		global $wpdb;

		$order = WC_Helper_Order::create_order();
		$order->update_status( 'completed' );
		$order_id = $order->get_id();

		$items  = array_values( $order->get_items() );
		$refund = wc_create_refund(
			array(
				'order_id'   => $order_id,
				'amount'     => 10,
				'line_items' => array(
					$items[0]->get_id() => array(
						'qty'          => 1,
						'refund_total' => 10,
					),
				),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $refund );
		$refund_id = $refund->get_id();

		// Import both records, as the woocommerce_update_order and
		// woocommerce_refund_created flows would.
		OrdersScheduler::import( $order_id );
		OrdersScheduler::import( $refund_id );

		$stats_rows  = static function ( $id ) use ( $wpdb ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $id )
			);
		};
		$lookup_rows = static function ( $id ) use ( $wpdb ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_product_lookup WHERE order_id = %d", $id )
			);
		};

		$this->assertSame( 1, $stats_rows( $order_id ), 'Parent order should have a stats row after import.' );
		$this->assertSame( 1, $stats_rows( $refund_id ), 'Refund should have a stats row after import.' );
		$this->assertGreaterThan( 0, $lookup_rows( $refund_id ), 'Refund should have product lookup rows after import.' );

		// Delete the refund the way the admin UI and REST API do.
		$refund->delete( true );

		$this->assertSame( 0, $stats_rows( $refund_id ), 'Deleting a refund should remove its stats row.' );
		$this->assertSame( 0, $lookup_rows( $refund_id ), 'Deleting a refund should remove its product lookup rows.' );
		$this->assertSame( 1, $stats_rows( $order_id ), 'Deleting a refund should keep the parent order stats row.' );

		WC_Helper_Order::delete_order( $order_id );
	}

	/**
	 * @testdox delete_refund still runs the cleanup cascade when no stats row exists.
	 *
	 * Imports are not atomic, so lookup rows can outlive the stats row. Gating on it
	 * would orphan them, so the cascade runs regardless, with a customer ID of 0.
	 */
	public function test_delete_refund_runs_cascade_when_no_stats_row_exists(): void {
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'delete_refund() only runs when HPOS is authoritative; CPT is cleaned via delete_post.' );
		}

		$fired         = 0;
		$seen_ids      = array();
		$seen_customer = null;
		$callback      = function ( $order_id, $customer_id ) use ( &$fired, &$seen_ids, &$seen_customer ) {
			++$fired;
			$seen_ids[]    = $order_id;
			$seen_customer = $customer_id;
		};
		add_action( 'woocommerce_analytics_delete_order_stats', $callback, 10, 2 );

		OrdersStatsDataStore::delete_refund( 987654321 );

		remove_action( 'woocommerce_analytics_delete_order_stats', $callback, 10 );

		$this->assertSame( 1, $fired, 'delete_refund should fire the delete-stats cascade even when no stats row exists.' );
		$this->assertSame( array( 987654321 ), $seen_ids, 'The cascade should carry the refund ID.' );
		$this->assertSame( 0, $seen_customer, 'A missing stats row should yield customer ID 0.' );
	}

	/**
	 * @testdox delete_refund removes orphaned product lookup rows left by a partial import.
	 *
	 * Stats and product lookups sync in separate, non-transactional steps, so the
	 * lookup rows can outlive a failed stats sync.
	 */
	public function test_delete_refund_removes_orphaned_lookup_rows_without_stats_row(): void {
		global $wpdb;

		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'delete_refund() only runs when HPOS is authoritative; the CPT equivalent is covered below.' );
		}

		$refund_id = 987654322;

		// Simulate a partial import: product lookup row present, stats row absent.
		$wpdb->insert(
			$wpdb->prefix . 'wc_order_product_lookup',
			array(
				'order_item_id'         => 987654322,
				'order_id'              => $refund_id,
				'product_id'            => 1,
				'variation_id'          => 0,
				'customer_id'           => 0,
				'date_created'          => '2026-01-01 00:00:00',
				'product_qty'           => -1,
				'product_net_revenue'   => -10,
				'product_gross_revenue' => -10,
			)
		);

		$lookup_rows = static function ( $id ) use ( $wpdb ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_product_lookup WHERE order_id = %d", $id )
			);
		};
		$stats_rows  = static function ( $id ) use ( $wpdb ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $id )
			);
		};

		$this->assertSame( 1, $lookup_rows( $refund_id ), 'Fixture should leave a product lookup row.' );
		$this->assertSame( 0, $stats_rows( $refund_id ), 'Fixture should leave no stats row.' );

		OrdersStatsDataStore::delete_refund( $refund_id );

		$this->assertSame( 0, $lookup_rows( $refund_id ), 'Deleting a refund should clear orphaned product lookup rows.' );
	}

	/**
	 * @testdox Deleting a CPT refund fires the analytics delete cascade exactly once.
	 *
	 * The CPT store deletes the post — running the cascade via delete_post — before
	 * firing woocommerce_delete_order_refund, so delete_refund() must stand down or
	 * listeners see two events for one deletion.
	 */
	public function test_deleting_cpt_refund_fires_delete_cascade_once(): void {
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'Test requires CPT to be the authoritative store.' );
		}

		$order = WC_Helper_Order::create_order();
		$order->update_status( 'completed' );
		$order_id = $order->get_id();

		$items  = array_values( $order->get_items() );
		$refund = wc_create_refund(
			array(
				'order_id'   => $order_id,
				'amount'     => 10,
				'line_items' => array(
					$items[0]->get_id() => array(
						'qty'          => 1,
						'refund_total' => 10,
					),
				),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $refund );
		$refund_id = $refund->get_id();

		OrdersScheduler::import( $order_id );
		OrdersScheduler::import( $refund_id );

		$fired    = 0;
		$callback = function ( $deleted_id ) use ( &$fired, $refund_id ) {
			if ( (int) $deleted_id === $refund_id ) {
				++$fired;
			}
		};
		add_action( 'woocommerce_analytics_delete_order_stats', $callback );

		$refund->delete( true );

		remove_action( 'woocommerce_analytics_delete_order_stats', $callback );

		$this->assertSame( 1, $fired, 'The delete cascade should fire exactly once per CPT refund deletion.' );

		WC_Helper_Order::delete_order( $order_id );
	}

	/**
	 * @testdox Deleting a CPT refund clears orphaned lookup rows left by a partial import.
	 *
	 * This is what makes the HPOS gate safe: delete_order() has no stats-row guard, so
	 * it clears the lookup rows whether or not a stats row survived.
	 */
	public function test_deleting_cpt_refund_clears_orphaned_lookup_rows(): void {
		global $wpdb;

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'Test requires CPT to be the authoritative store.' );
		}

		$order = WC_Helper_Order::create_order();
		$order->update_status( 'completed' );
		$order_id = $order->get_id();

		$items  = array_values( $order->get_items() );
		$refund = wc_create_refund(
			array(
				'order_id'   => $order_id,
				'amount'     => 10,
				'line_items' => array(
					$items[0]->get_id() => array(
						'qty'          => 1,
						'refund_total' => 10,
					),
				),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $refund );
		$refund_id = $refund->get_id();

		OrdersScheduler::import( $order_id );
		OrdersScheduler::import( $refund_id );

		// Simulate a partial import: drop the stats row but leave the lookup rows.
		$wpdb->delete( $wpdb->prefix . 'wc_order_stats', array( 'order_id' => $refund_id ) );

		$lookup_rows = static function ( $id ) use ( $wpdb ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_product_lookup WHERE order_id = %d", $id )
			);
		};
		$this->assertGreaterThan( 0, $lookup_rows( $refund_id ), 'Fixture should leave orphaned product lookup rows.' );

		$refund->delete( true );

		$this->assertSame(
			0,
			$lookup_rows( $refund_id ),
			'delete_post -> delete_order() should clear orphaned lookup rows under CPT, so gating delete_refund() to HPOS loses nothing.'
		);

		WC_Helper_Order::delete_order( $order_id );
	}

	/**
	 * @testdox Changing the first order to an excluded custom status longer than the 20-char storage limit reassigns the first-order role and marks the customer as returning.
	 */
	public function test_returning_customer_recalculated_for_long_excluded_status(): void {
		global $wpdb;

		$long_status                  = 'competition-completed';
		$this->registered_post_status = 'wc-' . $long_status;
		register_post_status( $this->registered_post_status, array( 'public' => true ) );
		$add_status = function ( $statuses ) use ( $long_status ) {
			$statuses[ 'wc-' . $long_status ] = 'Competition Completed';
			return $statuses;
		};
		add_filter( 'wc_order_statuses', $add_status );
		update_option( 'woocommerce_excluded_report_order_statuses', array( 'pending', 'failed', 'cancelled', $long_status ) );

		$customer = \WC_Helper_Customer::create_customer( 'cust_long_status', 'pwd', 'long_status_customer@mail.com' );

		$order_1 = WC_Helper_Order::create_order( $customer->get_id() );
		$order_1->set_date_created( time() - 2 * HOUR_IN_SECONDS );
		$order_1->set_status( 'processing' );
		$order_1->save();

		$order_2 = WC_Helper_Order::create_order( $customer->get_id() );
		$order_2->set_date_created( time() - HOUR_IN_SECONDS );
		$order_2->set_status( 'processing' );
		$order_2->save();

		OrdersStatsDataStore::sync_order( $order_1->get_id() );
		OrdersStatsDataStore::sync_order( $order_2->get_id() );

		$returning_flag = static function ( $id ) use ( $wpdb ) {
			return $wpdb->get_var(
				$wpdb->prepare( "SELECT returning_customer FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $id )
			);
		};
		$this->assertSame( '0', $returning_flag( $order_1->get_id() ), 'Oldest order should start as the non-returning first order.' );
		$this->assertSame( '1', $returning_flag( $order_2->get_id() ), 'Second order should start as returning.' );

		// Saving the long status stores nothing: WordPress refuses to shorten an
		// overlength value for the posts table, and the orders table only keeps a
		// truncated one while strict SQL mode is off. Write the truncated status
		// the reports are meant to read.
		$truncated_status = mb_substr( 'wc-' . $long_status, 0, 20 );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->update(
				$wpdb->prefix . 'wc_orders',
				array( 'status' => $truncated_status ),
				array( 'id' => $order_1->get_id() ),
				array( '%s' ),
				array( '%d' )
			);
			wc_get_container()->get( OrdersTableDataStore::class )->clear_cached_data( array( $order_1->get_id() ) );
		} else {
			$wpdb->update(
				$wpdb->posts,
				array( 'post_status' => $truncated_status ),
				array( 'ID' => $order_1->get_id() ),
				array( '%s' ),
				array( '%d' )
			);
			clean_post_cache( $order_1->get_id() );
		}

		if ( OrderUtil::orders_cache_usage_is_enabled() ) {
			wc_get_container()->get( OrderCache::class )->remove( $order_1->get_id() );
		}

		// Reload so the order reports the truncated status actually stored in the database.
		$order_1 = wc_get_order( $order_1->get_id() );

		$this->assertTrue(
			OrdersStatsDataStore::is_returning_customer( $order_1 ),
			'An order moved to an excluded long custom status should be reported as returning.'
		);
		$this->assertSame(
			'0',
			$returning_flag( $order_2->get_id() ),
			'The next oldest order should be reassigned as the customer\'s first order.'
		);
	}

	/**
	 * @testdox get_order_stats_row_data() returns the same row that update() writes for an order and its refund.
	 */
	public function test_get_order_stats_row_data_matches_stored_row(): void {
		global $wpdb;

		$order = WC_Helper_Order::create_order();
		$order->update_status( OrderStatus::COMPLETED );
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 10,
			)
		);

		// The fixture has 4 items at 10 plus 10 shipping. Check it independently of the shared builder.
		$order_data = OrdersStatsDataStore::get_order_stats_row_data( $order );
		foreach ( array( 'order_id', 'date_created', 'date_created_gmt', 'num_items_sold', 'total_sales', 'net_total', 'status', 'customer_id', 'returning_customer' ) as $column ) {
			$this->assertArrayHasKey( $column, $order_data, "The row should include {$column}." );
		}
		$this->assertSame( 4, (int) $order_data['num_items_sold'], 'The row should count the fixture items.' );
		$this->assertEquals( 50, (float) $order_data['total_sales'], 'The row should carry the fixture total.' );
		$this->assertEquals( 40, (float) $order_data['net_total'], 'The net total should leave out shipping.' );
		$this->assertSame(
			(int) CustomersDataStore::get_customer_id_by_user_id( $order->get_customer_id() ),
			(int) $order_data['customer_id'],
			'The row should carry the customer lookup ID of the order\'s customer.'
		);
		$this->assertNotEmpty( $order_data['customer_id'], 'The order\'s customer should be in the customer lookup table.' );
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund, 'wc_create_refund() returns a plain refund, so the parent lookup runs.' );
		$this->assertSame(
			(int) $order_data['customer_id'],
			(int) OrdersStatsDataStore::get_order_stats_row_data( $refund )['customer_id'],
			'A refund row should carry its parent order\'s customer.'
		);

		foreach ( array( $order, $refund ) as $object ) {
			$data = OrdersStatsDataStore::get_order_stats_row_data( $object );
			$this->assertIsArray( $data, 'A saved, non-test order should produce a row.' );

			OrdersStatsDataStore::update( $object );
			$row = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $object->get_id() ),
				ARRAY_A
			);

			foreach ( $data as $column => $value ) {
				if ( is_numeric( $value ) ) {
					$value          = (float) $value;
					$row[ $column ] = (float) $row[ $column ];
				}
				$this->assertEquals( $value, $row[ $column ], "Column {$column} should match the stored row for #{$object->get_id()}." );
			}
		}

		$refund_data = OrdersStatsDataStore::get_order_stats_row_data( $refund );
		$this->assertSame( $order->get_id(), $refund_data['parent_id'], 'A refund row should point at its parent order.' );
		$this->assertSame( OrderInternalStatus::COMPLETED, $refund_data['status'], 'A refund row should carry the parent order status.' );
	}

	/**
	 * @testdox get_order_stats_row_data() does not write to the stats table.
	 */
	public function test_get_order_stats_row_data_does_not_write(): void {
		global $wpdb;

		$order = WC_Helper_Order::create_order();
		$wpdb->delete( "{$wpdb->prefix}wc_order_stats", array( 'order_id' => $order->get_id() ) );

		OrdersStatsDataStore::get_order_stats_row_data( $order );

		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $order->get_id() )
		);
		$this->assertSame( 0, $count, 'Building the row should not store it.' );
	}

	/**
	 * @testdox get_order_stats_row_data() does not change the returning-customer flags of the customer's other orders.
	 */
	public function test_get_order_stats_row_data_does_not_reassign_first_order(): void {
		global $wpdb;

		$customer_id = $this->factory->user->create( array( 'role' => 'customer' ) );
		$first_order = WC_Helper_Order::create_order( $customer_id );
		$first_order->set_date_created( '2024-01-10 10:00:00' );
		$first_order->set_status( OrderStatus::PROCESSING );
		$first_order->save();
		OrdersStatsDataStore::sync_order( $first_order->get_id() );

		// An older order that analytics has not imported yet.
		$older_order = WC_Helper_Order::create_order( $customer_id );
		$older_order->set_date_created( '2024-01-01 10:00:00' );
		$older_order->set_status( OrderStatus::PROCESSING );
		$older_order->save();
		$wpdb->delete( "{$wpdb->prefix}wc_order_stats", array( 'order_id' => $older_order->get_id() ) );

		$returning_flag = static function ( $id ) use ( $wpdb ) {
			return $wpdb->get_var(
				$wpdb->prepare( "SELECT returning_customer FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $id )
			);
		};
		$this->assertSame( '0', $returning_flag( $first_order->get_id() ), 'The imported order should start as the first order.' );

		$data = OrdersStatsDataStore::get_order_stats_row_data( $older_order );

		$this->assertFalse( $data['returning_customer'], 'The older order should be reported as the first order.' );
		$this->assertSame( '0', $returning_flag( $first_order->get_id() ), 'Building a row should not change other stats rows.' );

		OrdersStatsDataStore::update( $older_order );

		$this->assertSame( '1', $returning_flag( $first_order->get_id() ), 'update() should still mark the later order as returning.' );
	}

	/**
	 * @testdox get_order_stats_row_data() uses unsaved changes on the order passed in.
	 */
	public function test_get_order_stats_row_data_uses_unsaved_changes(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_total( 123.45 );

		$data = OrdersStatsDataStore::get_order_stats_row_data( $order );

		$this->assertEquals( 123.45, $data['total_sales'], 'The row should use the in-memory total.' );
	}

	/**
	 * @testdox get_order_stats_row_data() returns false when the order stats data filter returns a non-array.
	 */
	public function test_get_order_stats_row_data_returns_false_for_non_array_filter_result(): void {
		$order = WC_Helper_Order::create_order();
		$order->update_status( OrderStatus::COMPLETED );
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 10,
			)
		);
		add_filter( 'woocommerce_analytics_update_order_stats_data', '__return_null' );

		$this->assertFalse( OrdersStatsDataStore::get_order_stats_row_data( $order ), 'A non-array order row should be returned as false.' );
		$this->assertFalse( OrdersStatsDataStore::get_order_stats_row_data( $refund ), 'A non-array refund row should be returned as false.' );
	}

	/**
	 * @testdox get_order_stats_row_data() applies the woocommerce_analytics_update_order_stats_data filter.
	 */
	public function test_get_order_stats_row_data_applies_filter(): void {
		$order = WC_Helper_Order::create_order();
		add_filter(
			'woocommerce_analytics_update_order_stats_data',
			static function ( $data ) {
				$data['num_items_sold'] = 99;
				return $data;
			}
		);

		$data = OrdersStatsDataStore::get_order_stats_row_data( $order );

		$this->assertSame( 99, $data['num_items_sold'], 'The filtered value should be returned.' );
	}

	/**
	 * @testdox get_order_stats_row_data() returns false for unsaved and test orders, and update() then skips them.
	 */
	public function test_get_order_stats_row_data_returns_false_for_untracked_orders(): void {
		$this->assertFalse( OrdersStatsDataStore::get_order_stats_row_data( new \WC_Order() ), 'An unsaved order has no row.' );
		$this->assertSame( -1, OrdersStatsDataStore::update( new \WC_Order() ), 'update() should skip an unsaved order.' );

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_mode', 'test' );
		$order->save();

		$this->assertFalse( OrdersStatsDataStore::get_order_stats_row_data( $order ), 'A test order has no row.' );
		$this->assertSame( -1, OrdersStatsDataStore::update( $order ), 'update() should skip a test order.' );
	}

	/**
	 * @testdox get_order_stats_row_data() returns false for a record the import conditions exclude, as update() skips it.
	 */
	public function test_get_order_stats_row_data_returns_false_for_excluded_record(): void {
		global $wpdb;

		$order = WC_Helper_Order::create_order();
		// A record Analytics already holds is never excluded, so start without its row.
		$wpdb->delete( "{$wpdb->prefix}wc_order_stats", array( 'order_id' => $order->get_id() ) );
		add_filter(
			'woocommerce_analytics_orders_import_where_clauses',
			static function ( $clauses ) {
				$clauses[] = '0';
				return $clauses;
			}
		);

		$this->assertFalse( OrdersStatsDataStore::get_order_stats_row_data( $order ), 'An excluded record has no row.' );
		$this->assertSame( -1, OrdersStatsDataStore::update( $order ), 'update() should skip an excluded record.' );
	}

	/**
	 * @testdox get_order_stats_row_data() returns false when the import exclusion check fails, as update() then writes nothing.
	 */
	public function test_get_order_stats_row_data_returns_false_when_exclusion_check_fails(): void {
		global $wpdb;

		$order = WC_Helper_Order::create_order();
		$wpdb->delete( "{$wpdb->prefix}wc_order_stats", array( 'order_id' => $order->get_id() ) );
		add_filter(
			'woocommerce_analytics_orders_import_where_clauses',
			static function ( $clauses ) {
				$clauses[] = 'no_such_column_for_this_test = 1';
				return $clauses;
			}
		);

		$suppress = $wpdb->suppress_errors();
		$data     = OrdersStatsDataStore::get_order_stats_row_data( $order );
		$updated  = OrdersStatsDataStore::update( $order );
		$wpdb->suppress_errors( $suppress );

		$this->assertFalse( $data, 'A failed exclusion check should not produce a row.' );
		$this->assertFalse( $updated, 'update() should report the failed check and write nothing.' );
	}

	/**
	 * @testdox get_order_stats_row_data() returns false for a trashed order Analytics does not hold yet.
	 */
	public function test_get_order_stats_row_data_returns_false_for_trashed_order_not_imported(): void {
		global $wpdb;

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::TRASH );
		$order->save();
		$wpdb->delete( "{$wpdb->prefix}wc_order_stats", array( 'order_id' => $order->get_id() ) );
		$trashed = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $trashed, 'The trashed order should still load.' );
		$this->assertSame( OrderStatus::TRASH, $trashed->get_status(), 'The order should be in the trash.' );

		$this->assertFalse( OrdersStatsDataStore::get_order_stats_row_data( $trashed ), 'The import skips this order, so it has no row.' );
	}

	/**
	 * @testdox get_order_stats_row_data() does not add a customer for a guest order without a billing email.
	 */
	public function test_get_order_stats_row_data_does_not_add_customer_for_guest_without_email(): void {
		global $wpdb;

		$order = WC_Helper_Order::create_order( 0 );
		$order->set_billing_email( '' );
		$order->save();
		$wpdb->delete( "{$wpdb->prefix}wc_order_stats", array( 'order_id' => $order->get_id() ) );

		$customer_count = static function () use ( $wpdb ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_customer_lookup" );
		};

		$before = $customer_count();

		$first  = OrdersStatsDataStore::get_order_stats_row_data( wc_get_order( $order->get_id() ) );
		$second = OrdersStatsDataStore::get_order_stats_row_data( wc_get_order( $order->get_id() ) );

		$this->assertSame( $before, $customer_count(), 'Reading the row should not add a customer that nothing could find again.' );
		$this->assertEmpty( $first['customer_id'], 'The row should have no customer before the import.' );
		$this->assertEmpty( $second['customer_id'], 'A second read should not add one either.' );

		OrdersStatsDataStore::update( wc_get_order( $order->get_id() ) );

		$this->assertSame( $before + 1, $customer_count(), 'The import should add the one customer.' );
		$this->assertNotEmpty( OrdersStatsDataStore::get_order_stats_row_data( wc_get_order( $order->get_id() ) )['customer_id'], 'After the import, the row should use that customer.' );
	}

	/**
	 * @testdox get_order_stats_row_data() takes the customer from the saved order, not from unsaved changes on an Analytics order.
	 */
	public function test_get_order_stats_row_data_ignores_unsaved_customer_changes(): void {
		global $wpdb;

		$order = WC_Helper_Order::create_order( 0 );
		$order->set_billing_email( '' );
		$order->save();
		$wpdb->delete( "{$wpdb->prefix}wc_order_stats", array( 'order_id' => $order->get_id() ) );

		$customer_count = static function () use ( $wpdb ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_customer_lookup" );
		};

		$before    = $customer_count();
		$analytics = new \Automattic\WooCommerce\Admin\Overrides\Order( $order->get_id() );
		$analytics->set_billing_email( 'unsaved@example.com' );
		$data = OrdersStatsDataStore::get_order_stats_row_data( $analytics );

		$this->assertIsArray( $data, 'The order should still produce a row.' );
		$this->assertEmpty( $data['customer_id'], 'The saved guest order has no email, so no customer should be resolved.' );
		$this->assertSame( $before, $customer_count(), 'No customer should be created from the unsaved email.' );
	}

	/**
	 * @testdox get_order_stats_row_data() returns false for an order deleted after the caller loaded it.
	 */
	public function test_get_order_stats_row_data_returns_false_for_deleted_order(): void {
		$order = WC_Helper_Order::create_order();
		$held  = new \WC_Order( $order->get_id() );
		$order->delete( true );

		$this->assertFalse( OrdersStatsDataStore::get_order_stats_row_data( $held ), 'A deleted order has no row, and reading it should not throw.' );
	}
}
