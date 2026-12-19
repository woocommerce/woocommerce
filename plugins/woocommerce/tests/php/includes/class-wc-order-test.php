<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\PaymentMode;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Tests for the WC_Order class.
 */
class WC_Order_Test extends WC_Unit_Test_Case {
	use HPOSToggleTrait;

	/**
	 * Ensure permanent HPOS tables exist before per-test transactions start, so the sync test can run with posts authoritative.
	 */
	public static function wpSetUpBeforeClass(): void {
		self::setup_cot_tables();
	}

	/**
	 * @testdox Should keep the payment mode a gateway sets after the order is saved and read again.
	 * @testWith ["test"]
	 *           ["live"]
	 *
	 * @param string $mode Payment mode.
	 */
	public function test_set_payment_mode_persists( string $mode ): void {
		$order = wc_create_order();

		$order->set_payment_mode( $mode );
		$order->save();

		$this->assertSame( $mode, wc_get_order( $order->get_id() )->get_payment_mode(), 'The saved payment mode should be read back' );
	}

	/**
	 * @testdox Should return an empty payment mode when the gateway didn't set one.
	 */
	public function test_get_payment_mode_is_empty_by_default(): void {
		$order = wc_create_order();

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_payment_mode(), 'WooCommerce should not set a payment mode' );
	}

	/**
	 * @testdox Should clear the payment mode when set to an empty string.
	 */
	public function test_set_payment_mode_clears_with_empty_string(): void {
		$order = wc_create_order();
		$order->set_payment_mode( PaymentMode::TEST );
		$order->save();

		$order->set_payment_mode( '' );
		$order->save();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_payment_mode(), 'The payment mode should be cleared' );
		$this->assertFalse( $order->meta_exists( '_wc_payment_mode' ), 'The payment mode meta should be deleted' );
	}

	/**
	 * @testdox Should clear the payment mode when the order switches to another gateway, and keep it otherwise.
	 */
	public function test_set_payment_method_clears_payment_mode_from_another_gateway(): void {
		$order = wc_create_order();
		$order->set_payment_method( WC_Gateway_BACS::ID );
		$order->set_payment_mode( PaymentMode::TEST );
		$order->save();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( PaymentMode::TEST, $order->get_payment_mode(), 'Loading the order should keep its payment mode' );

		$order->set_payment_method( WC_Gateway_BACS::ID );
		$this->assertSame( PaymentMode::TEST, $order->get_payment_mode(), 'Setting the same gateway should keep the payment mode' );

		$order->set_payment_method( WC_Gateway_COD::ID );
		$order->save();

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_payment_mode(), 'Switching gateway should clear the payment mode' );
	}

	/**
	 * @testdox Should keep a payment mode the gateway set on the loaded order when it then switches the gateway ID, even after saving the mode first.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $save_before_switch Whether the gateway saves the order after recording the mode and before switching its gateway ID.
	 */
	public function test_set_payment_method_keeps_payment_mode_set_on_the_loaded_order( bool $save_before_switch ): void {
		$order = wc_create_order();
		$order->set_payment_method( WC_Gateway_BACS::ID );
		$order->save();

		$order = wc_get_order( $order->get_id() );
		$order->set_payment_mode( PaymentMode::TEST );
		if ( $save_before_switch ) {
			$order->save();
		}
		$order->set_payment_method( WC_Gateway_COD::ID );
		$order->save();

		$this->assertSame( PaymentMode::TEST, wc_get_order( $order->get_id() )->get_payment_mode(), 'A mode set before the gateway switch should be kept' );

		$order->set_payment_method( WC_Gateway_BACS::ID );
		$order->save();

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_payment_mode(), 'A second gateway switch should clear the mode' );
	}

	/**
	 * @testdox Should sync a gateway switch to the backup copy of the order, keeping the mode only when the gateway recorded it before the switch.
	 * @testWith [true, "test"]
	 *           [false, ""]
	 *
	 * @param bool   $set_before_switch Whether the gateway records the mode on the loaded order before switching its gateway ID.
	 * @param string $expected_mode     The payment mode expected in the backup copy after the switch.
	 */
	public function test_payment_mode_gateway_switch_reaches_synced_copy( bool $set_before_switch, string $expected_mode ): void {
		$this->enable_cot_sync();

		$order = wc_create_order();
		$order->set_payment_method( WC_Gateway_BACS::ID );
		$order->set_payment_mode( PaymentMode::TEST );
		$order->save();
		$this->assertSame( PaymentMode::TEST, $this->get_synced_payment_mode( $order->get_id() ), 'The backup copy should receive the payment mode' );

		$order = wc_get_order( $order->get_id() );
		if ( $set_before_switch ) {
			$order->set_payment_mode( PaymentMode::TEST );
		}
		$order->set_payment_method( WC_Gateway_COD::ID );
		$order->save();

		$this->assertSame( $expected_mode, $this->get_synced_payment_mode( $order->get_id() ), 'The backup copy should match the authoritative payment mode' );
	}

	/**
	 * Read the payment mode from the backup copy of an order: the posts copy when HPOS is authoritative, the HPOS copy otherwise.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	private function get_synced_payment_mode( int $order_id ): string {
		global $wpdb;

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return (string) get_post_meta( $order_id, '_wc_payment_mode', true );
		}

		$meta_table = OrdersTableDataStore::get_meta_table_name();
		return (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM $meta_table WHERE order_id = %d AND meta_key = '_wc_payment_mode'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is provided by the data store.
				$order_id
			)
		);
	}

	/**
	 * @testdox Should reject an unknown payment mode and keep the existing one.
	 */
	public function test_set_payment_mode_rejects_unknown_value(): void {
		$order = wc_create_order();
		$order->set_payment_mode( PaymentMode::LIVE );

		try {
			$order->set_payment_mode( 'sandbox' );
			$this->fail( 'An unknown payment mode should throw' );
		} catch ( WC_Data_Exception $e ) {
			$this->assertSame( 'order_invalid_payment_mode', $e->getErrorCode(), 'The error code should name the payment mode' );
		}

		$this->assertSame( PaymentMode::LIVE, $order->get_payment_mode(), 'The existing payment mode should be kept' );
	}

	/**
	 * @testdox Should return an empty payment mode when the stored value is not a known mode.
	 */
	public function test_get_payment_mode_ignores_unknown_stored_value(): void {
		$order = wc_create_order();
		$order->update_meta_data( '_wc_payment_mode', 'sandbox' );
		$order->save();

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_payment_mode(), 'An unknown stored value should not be returned' );
	}

	/**
	 * @testdox Should fire the status hooks of a change only on the save that stores it.
	 */
	public function test_status_hooks_wait_for_the_save_that_stores_the_status(): void {
		$order = wc_create_order();
		$fired = did_action( 'woocommerce_order_status_changed' );

		$order->set_status( OrderStatus::PROCESSING );
		$this->with_failed_writes( array( $order, 'save' ) );
		$this->assertSame( 0, did_action( 'woocommerce_order_status_changed' ) - $fired, 'A failed save should fire no status hook' );

		$order->save();
		$order->save();
		$this->assertSame( 1, did_action( 'woocommerce_order_status_changed' ) - $fired, 'The save that stores the status should fire its hooks once' );
		$this->assertSame( OrderStatus::PROCESSING, wc_get_order( $order->get_id() )->get_status(), 'The status should be stored' );
	}

	/**
	 * @testdox Should fire no status hooks when a status change that failed to save is set back to the stored status.
	 */
	public function test_status_set_back_after_a_failed_save_fires_no_hooks(): void {
		$order = wc_create_order();
		$fired = did_action( 'woocommerce_order_status_changed' );

		$order->set_status( OrderStatus::PROCESSING );
		$this->with_failed_writes( array( $order, 'save' ) );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		$this->assertSame( 0, did_action( 'woocommerce_order_status_changed' ) - $fired, 'No status change was stored' );
	}

	/**
	 * @testdox Should report a stored payment when a save of the same order from $hook fails.
	 *
	 * @testWith ["woocommerce_order_status_completed"]
	 *           ["woocommerce_after_order_object_save"]
	 *           ["woocommerce_update_order"]
	 *
	 * @param string $hook The hook that saves the order again.
	 */
	public function test_payment_complete_reports_a_payment_when_a_nested_save_fails( string $hook ): void {
		$order = wc_create_order();
		$paid  = did_action( 'woocommerce_payment_complete' );
		add_action(
			$hook,
			function ( ...$args ) use ( $order ) {
				// Only while this order object saves, not while another copy of it does.
				if ( in_array( $order, $args, true ) ) {
					$this->with_failed_writes( array( $order, 'save' ) );
				}
			},
			10,
			2
		);

		$this->assertTrue( $order->payment_complete( '12345' ), 'The stored payment should be reported' );
		$this->assertSame( 1, did_action( 'woocommerce_payment_complete' ) - $paid, 'The payment hook should fire' );
		$this->assertNull( $order->get_last_save_error(), 'The stored save should report no error' );
	}

	/**
	 * @testdox Should report $method to the status the order already has as stored only when its changes were stored, when $failure throws.
	 *
	 * @testWith ["update_status", "woocommerce_before_order_object_save", false, false]
	 *           ["payment_complete", "woocommerce_before_order_object_save", false, false]
	 *           ["payment_complete", "woocommerce_before_order_item_object_save", false, true]
	 *           ["payment_complete", "woocommerce_before_order_item_object_save", true, true]
	 *
	 * @param string $method   The order method that sets the status.
	 * @param string $failure  The hook that throws: before the order is written, or while its items are saved.
	 * @param bool   $queued   Whether the order already has a paid date and the gateway sets the transaction ID before the call.
	 * @param bool   $expected Whether the call should report its changes as stored.
	 */
	public function test_failed_save_to_the_current_status_is_reported( string $method, string $failure, bool $queued, bool $expected ): void {
		$order = wc_create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order->set_billing_first_name( 'Alice' );
		if ( $queued ) {
			$order->set_date_paid( time() );
		}
		$order->save();
		if ( $queued ) {
			$order->set_transaction_id( '12345' );
		}
		// A prop set away and back stays in the changes with its stored value, which no save has to store.
		$order->set_billing_first_name( 'Bob' );
		$order->set_billing_first_name( 'Alice' );
		$order->add_item( new WC_Order_Item_Fee() );
		$paid = did_action( 'woocommerce_payment_complete' );
		add_filter(
			'woocommerce_payment_complete_order_status',
			static function () {
				return OrderStatus::ON_HOLD;
			}
		);
		add_action(
			$failure,
			static function () {
				throw new Exception( 'Refused.' );
			}
		);

		$result = 'update_status' === $method ? $order->update_status( OrderStatus::ON_HOLD ) : $order->payment_complete( '12345' );

		$this->assertSame( $expected, $result, 'Only stored changes should be reported' );
		$this->assertSame( $expected ? 1 : 0, did_action( 'woocommerce_payment_complete' ) - $paid, 'The payment hook should fire only for a stored payment' );
		if ( 'payment_complete' === $method ) {
			$this->assertSame( $expected ? '12345' : '', wc_get_order( $order->get_id() )->get_transaction_id(), 'The stored transaction ID should match the reported result' );
		}
	}

	/**
	 * @testdox Should report a status change refused when a before-save listener sets the status back to the stored one and throws.
	 */
	public function test_status_change_reverted_by_a_refusing_listener_is_reported(): void {
		$order = wc_create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order->save();
		$cancelled = did_action( 'woocommerce_order_status_cancelled' );
		add_action(
			'woocommerce_before_order_object_save',
			static function ( $saving ) use ( $order ) {
				if ( $saving === $order ) {
					$order->set_status( OrderStatus::ON_HOLD );
					throw new Exception( 'Refused.' );
				}
			}
		);

		$this->assertFalse( $order->update_status( OrderStatus::CANCELLED ), 'The refused status change should be reported' );
		$this->assertSame( 0, did_action( 'woocommerce_order_status_cancelled' ) - $cancelled, 'The refused status should fire no hooks' );
		$this->assertSame( OrderStatus::ON_HOLD, wc_get_order( $order->get_id() )->get_status(), 'The status should stay stored as on-hold' );
	}

	/**
	 * @testdox Should report a status change refused when the HPOS order table write fails.
	 */
	public function test_status_change_is_refused_when_the_orders_table_write_fails(): void {
		global $wpdb;
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'The orders table is written only when HPOS is authoritative.' );
		}
		$order     = wc_create_order();
		$completed = did_action( 'woocommerce_order_status_completed' );
		$table     = OrdersTableDataStore::get_orders_table_name();
		add_filter(
			'query',
			static function ( $query ) use ( $table ) {
				return 0 === strpos( ltrim( $query ), "INSERT INTO $table " ) ? 'INSERT INTO wc_missing_table_for_test ( id ) VALUES ( 1 )' : $query;
			}
		);
		$errors = $wpdb->suppress_errors();

		$result = $order->update_status( OrderStatus::COMPLETED );

		$wpdb->suppress_errors( $errors );
		$this->assertFalse( $result, 'The failed write should be reported' );
		$this->assertSame( 0, did_action( 'woocommerce_order_status_completed' ) - $completed, 'The status hooks should not fire' );
	}

	/**
	 * @testdox Should keep checkout on the order until its payment is stored.
	 */
	public function test_payment_complete_clears_the_awaiting_order_after_the_payment_is_stored(): void {
		$order = wc_create_order();
		WC()->session->set( 'order_awaiting_payment', $order->get_id() );
		$during_save = null;
		add_action(
			'woocommerce_order_status_completed',
			static function () use ( &$during_save ) {
				$during_save = WC()->session->get( 'order_awaiting_payment' );
			}
		);

		$this->assertTrue( $order->payment_complete( '12345' ), 'The payment should be stored' );
		$this->assertSame( $order->get_id(), $during_save, 'A request that stops during the status hooks should still find the order' );
		$this->assertFalse( WC()->session->get( 'order_awaiting_payment' ), 'The stored payment should end the wait' );
	}

	/**
	 * @testdox Should report the status $method stored when the save fails afterwards in $hook, even when a before-save listener adjusted another pending change or moved the paid date, or a status hook moved it again, and keep it stored on a later save.
	 *
	 * @testWith ["woocommerce_before_order_item_object_save", "payment_complete"]
	 *           ["woocommerce_hpos_post_record_backfilled", "payment_complete"]
	 *           ["woocommerce_before_order_item_object_save", "update_status"]
	 *
	 * @param string $hook   The hook whose listener throws after the order is written.
	 * @param string $method The order method that changes the status.
	 */
	public function test_status_stored_before_a_later_failure_is_reported( string $hook, string $method ): void {
		if ( 'woocommerce_hpos_post_record_backfilled' === $hook && ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'The backfill to posts runs only when HPOS is authoritative.' );
		}
		$this->enable_cot_sync();
		$order = wc_create_order();
		$order->add_item( new WC_Order_Item_Fee() );
		// A status still pending when the call starts, which undoing a stored payment would write back on the next save.
		$order->set_status( OrderStatus::ON_HOLD );
		// A pending change the call did not make, which a before-save listener adjusts, and a paid date it moves.
		$order->set_billing_phone( '555 0100' );
		add_action(
			'woocommerce_before_order_object_save',
			static function ( $saving ) use ( $order ) {
				if ( $saving === $order ) {
					$order->set_billing_phone( '5550100' );
					if ( $order->get_date_paid() ) {
						$order->set_date_paid( $order->get_date_paid()->getTimestamp() + 60 );
					}
				}
			}
		);
		// A status hook that changes the paid date again after the write.
		add_action(
			'woocommerce_order_status_completed',
			static function ( $order_id, $paid_order ) use ( $order ) {
				if ( $paid_order === $order && $order->get_date_paid() ) {
					$order->set_date_paid( $order->get_date_paid()->getTimestamp() + 60 );
				}
			},
			10,
			2
		);
		$completed = did_action( 'woocommerce_order_status_completed' );
		add_action(
			$hook,
			static function () {
				throw new Exception( 'Disk full.' );
			}
		);

		$result = 'payment_complete' === $method ? $order->payment_complete( '12345' ) : $order->update_status( OrderStatus::COMPLETED );

		$this->assertTrue( $result, 'The stored status should be reported' );
		$this->assertSame( 1, did_action( 'woocommerce_order_status_completed' ) - $completed, 'The status hooks should fire' );
		$this->assertSame( OrderStatus::COMPLETED, wc_get_order( $order->get_id() )->get_status(), 'The status should be stored' );

		$order->save();

		$this->assertSame( OrderStatus::COMPLETED, wc_get_order( $order->get_id() )->get_status(), 'A later save should keep the stored status' );
	}

	/**
	 * @testdox Should report a payment only when the order is stored as paid, keep checkout on the unpaid order, and report once when payment_complete() is retried.
	 */
	public function test_payment_complete_reports_a_failed_write_and_reports_the_retry_once(): void {
		$order  = wc_create_order();
		$paid   = did_action( 'woocommerce_payment_complete' );
		$status = did_action( 'woocommerce_order_status_changed' );
		WC()->session->set( 'order_awaiting_payment', $order->get_id() );

		$this->assertFalse(
			$this->with_failed_writes(
				static function () use ( $order ) {
					return $order->payment_complete( '12345' );
				}
			),
			'payment_complete() should fail when the order write fails'
		);
		$this->assertSame( 0, did_action( 'woocommerce_payment_complete' ) - $paid, 'A failed write should fire no payment hook' );
		$this->assertSame( OrderStatus::PENDING, $order->get_status(), 'The order object should be payable again' );
		$this->assertSame( $order->get_id(), WC()->session->get( 'order_awaiting_payment' ), 'Checkout should still resume the unpaid order' );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertContains( 'Payment complete.', $notes, 'The failed payment should keep its note' );

		$this->assertTrue( $order->payment_complete( '12345' ), 'The retry should succeed' );
		$order->save();

		$this->assertSame( 1, did_action( 'woocommerce_payment_complete' ) - $paid, 'The payment hook should fire once' );
		$this->assertSame( 1, did_action( 'woocommerce_order_status_changed' ) - $status, 'The status hooks should fire once' );
		$stored = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::COMPLETED, $stored->get_status(), 'The paid status should be stored' );
		$this->assertSame( '12345', $stored->get_transaction_id(), 'The transaction ID should be stored' );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertCount( 2, array_keys( $notes, 'Payment complete.', true ), 'The retry should add its own payment note' );
	}

	/**
	 * @testdox Should not fire the status hooks again when an order object whose payment failed to save is saved after a retry on another object.
	 */
	public function test_failed_payment_complete_leaves_no_status_change_on_the_object(): void {
		$order  = wc_create_order();
		$status = did_action( 'woocommerce_order_status_changed' );

		$this->with_failed_writes(
			static function () use ( $order ) {
				return $order->payment_complete( '12345' );
			}
		);
		$this->assertTrue( wc_get_order( $order->get_id() )->payment_complete( '12345' ), 'The retry on a fresh object should succeed' );
		$order->save();

		$this->assertSame( 1, did_action( 'woocommerce_order_status_changed' ) - $status, 'The status hooks should fire once' );
		$this->assertSame( OrderStatus::COMPLETED, wc_get_order( $order->get_id() )->get_status(), 'The paid status should stay stored' );
	}

	/**
	 * @testdox Should fire woocommerce_payment_complete once, after the write, and not save an order whose status payment cannot complete.
	 */
	public function test_payment_complete_fires_its_action_after_the_write(): void {
		$statuses = array();
		add_action(
			'woocommerce_payment_complete',
			static function ( $order_id, $transaction_id ) use ( &$statuses ) {
				$statuses[] = array( wc_get_order( $order_id )->get_status(), $transaction_id );
			},
			10,
			2
		);

		$order = wc_create_order();
		$this->assertTrue( $order->payment_complete( '12345' ), 'The first payment should succeed' );

		$updates = did_action( 'woocommerce_update_order' );
		$skipped = did_action( 'woocommerce_payment_complete_order_status_completed' );
		$this->assertTrue( $order->payment_complete( '67890' ), 'A payment on a paid order should report success' );

		$this->assertSame( array( array( OrderStatus::COMPLETED, '12345' ) ), $statuses, 'The payment hook should fire once and see the stored status' );
		$this->assertSame( 1, did_action( 'woocommerce_payment_complete_order_status_completed' ) - $skipped, 'The second payment should fire the status-specific hook' );
		$this->assertSame( $updates, did_action( 'woocommerce_update_order' ), 'The second payment should not save the order' );
		$this->assertSame( '12345', wc_get_order( $order->get_id() )->get_transaction_id(), 'The first transaction ID should be kept' );
	}

	/**
	 * @testdox update_taxes() changes no stored tax line when the order write fails.
	 */
	public function test_update_taxes_stores_nothing_when_the_order_write_fails(): void {
		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => '',
				'tax_rate'         => '10.0000',
				'tax_rate_name'    => 'VAT',
				'tax_rate_order'   => '1',
			)
		);

		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Fee' );
		$fee->set_total( '10' );
		$fee->set_taxes( array( 'total' => array( $rate_id => '1' ) ) );

		$order = wc_create_order();
		$order->add_item( $fee );
		$order->update_taxes();
		$tax_id = array_key_first( $order->get_taxes() );

		$fee->set_taxes( array( 'total' => array( $rate_id => '5' ) ) );
		$this->with_failed_writes( array( $order, 'update_taxes' ) );

		$this->assertSame( 1.0, (float) WC_Order_Factory::get_order_item( $tax_id )->get_tax_total(), 'The stored tax line should keep its total' );

		$order->save();

		$this->assertSame( 5.0, (float) WC_Order_Factory::get_order_item( $tax_id )->get_tax_total(), 'The next save should store the new total' );
	}

	/**
	 * Run a callback while every order write fails.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed What the callback returns.
	 */
	private function with_failed_writes( callable $callback ) {
		$fail = static function () {
			throw new Exception( 'Disk full.' );
		};
		add_action( 'woocommerce_before_order_object_save', $fail );
		try {
			return $callback();
		} finally {
			remove_action( 'woocommerce_before_order_object_save', $fail );
		}
	}
}
