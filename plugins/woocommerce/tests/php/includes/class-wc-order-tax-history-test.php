<?php
/**
 * Tests for historical tax rate details on orders and refunds.
 *
 * Behavioural contract (woocommerce/woocommerce#30365): saving, editing or
 * refunding an existing order keeps the tax rate details it was placed with,
 * unless taxes are explicitly recalculated.
 *
 * @package WooCommerce\Tests
 */

declare(strict_types=1);

use Automattic\WooCommerce\Internal\Tax\TaxRateDataStore;

/**
 * Class WC_Order_Tax_History_Test.
 */
class WC_Order_Tax_History_Test extends WC_Unit_Test_Case {

	const ORIGINAL_LABEL = 'Original-VAT';
	const CURRENT_LABEL  = 'Updated-VAT';

	/**
	 * Setup.
	 */
	public function setUp(): void {
		parent::setUp();
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'base' );
		update_option( 'woocommerce_default_country', 'US:CA' );
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" );
		wp_cache_flush();
	}

	/**
	 * Insert the original 10% rate.
	 *
	 * @return int Rate ID.
	 */
	private function insert_original_rate() {
		return WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => self::ORIGINAL_LABEL,
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '0',
				'tax_rate_class'    => '',
			)
		);
	}

	/**
	 * Change the rate to 20% under a new name, preserving its ID.
	 *
	 * @param int $rate_id Rate ID.
	 */
	private function change_rate_to_20( $rate_id ) {
		WC_Tax::_update_tax_rate(
			$rate_id,
			array(
				'tax_rate'      => '20.0000',
				'tax_rate_name' => self::CURRENT_LABEL,
			)
		);
		$this->simulate_new_request();
	}

	/**
	 * Model the production request boundary. Order creation, the settings
	 * change and the later save/refund are separate HTTP requests in
	 * production, and TaxRateDataStore documents its cache as request-level;
	 * a new request starts with an empty cache. Persisted state is untouched.
	 */
	private function simulate_new_request() {
		wp_cache_flush();
		$store = wc_get_container()->get( TaxRateDataStore::class );
		$prop  = new ReflectionProperty( $store, 'rate_objects_cache' );
		$prop->setAccessible( true );
		$prop->setValue( $store, array() );
	}

	/**
	 * Create an order of 2 x 50.00 taxed at the current configuration.
	 *
	 * @return WC_Order
	 */
	private function create_order() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 50.00 );
		$product->set_tax_status( 'taxable' );
		$product->save();

		$order = new WC_Order();
		$order->set_status( 'completed' );
		$order->set_billing_country( 'US' );
		$order->set_billing_state( 'CA' );
		$order->add_product( $product, 2 );
		$order->calculate_taxes();
		$order->calculate_totals();
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * The order's single tax item, freshly loaded.
	 *
	 * @param int $order_id Order or refund ID.
	 * @return WC_Order_Item_Tax
	 */
	private function get_tax_item( $order_id ) {
		wp_cache_flush();
		$order = wc_get_order( $order_id );
		$taxes = $order->get_taxes();
		$this->assertCount( 1, $taxes, 'Expected exactly one tax item.' );
		return reset( $taxes );
	}

	/**
	 * Admin items payload as the order edit screen posts it.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function admin_items_payload( $order ) {
		$items = array( 'order_item_id' => array() );
		foreach ( $order->get_items() as $item_id => $item ) {
			$items['order_item_id'][]                  = $item_id;
			$items['order_item_name'][ $item_id ]      = $item->get_name();
			$items['order_item_qty'][ $item_id ]       = $item->get_quantity();
			$items['order_item_tax_class'][ $item_id ] = $item->get_tax_class();
			$items['line_total'][ $item_id ]           = $item->get_total();
			$items['line_subtotal'][ $item_id ]        = $item->get_subtotal();
			$taxes                                     = $item->get_taxes();
			$items['line_tax'][ $item_id ]             = isset( $taxes['total'] ) ? $taxes['total'] : array();
			$items['line_subtotal_tax'][ $item_id ]    = isset( $taxes['subtotal'] ) ? $taxes['subtotal'] : array();
		}
		return $items;
	}

	/**
	 * Refund one unit (50.00 + 5.00 tax) through wc_create_refund.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $rate_id Rate ID.
	 * @return WC_Order_Refund
	 */
	private function refund_one_unit( $order, $rate_id ) {
		$item_id = 0;
		foreach ( $order->get_items() as $id => $item ) {
			$item_id = $id;
			break;
		}
		$refund = wc_create_refund(
			array(
				'amount'         => 55.00,
				'order_id'       => $order->get_id(),
				'line_items'     => array(
					$item_id => array(
						'qty'          => 1,
						'refund_total' => 50.00,
						'refund_tax'   => array( $rate_id => 5.00 ),
					),
				),
				'refund_payment' => false,
			)
		);
		$this->assertNotWPError( $refund );
		return $refund;
	}

	/**
	 * Refund one unit (50.00, no tax amounts) through wc_create_refund, so
	 * the refund is created without any tax line.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order_Refund
	 */
	private function refund_one_unit_without_tax( $order ) {
		$item_id = 0;
		foreach ( $order->get_items() as $id => $item ) {
			$item_id = $id;
			break;
		}
		$refund = wc_create_refund(
			array(
				'amount'         => 50.00,
				'order_id'       => $order->get_id(),
				'line_items'     => array(
					$item_id => array(
						'qty'          => 1,
						'refund_total' => 50.00,
					),
				),
				'refund_payment' => false,
			)
		);
		$this->assertNotWPError( $refund );
		return $refund;
	}

	/**
	 * Raw persisted meta rows for one order item, keyed by meta_key.
	 *
	 * @param int $item_id Order item ID.
	 * @return array
	 */
	private function raw_item_meta( $item_id ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE order_item_id = %d",
				$item_id
			),
			OBJECT_K
		);
		$out  = array();
		foreach ( (array) $rows as $key => $row ) {
			$out[ $key ] = $row->meta_value;
		}
		return $out;
	}

	/**
	 * @testdox An ordinary admin save after a same-ID rate change preserves the order's historical tax percent and label while keeping the monetary tax total.
	 */
	public function test_admin_save_preserves_historical_tax_metadata_after_rate_change(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		$this->change_rate_to_20( $rate_id );
		wc_save_order_items( $order->get_id(), $this->admin_items_payload( $order ) );

		$tax = $this->get_tax_item( $order->get_id() );
		$this->assertSame( 10.0, (float) $tax->get_rate_percent(), 'Historical rate_percent must survive an ordinary save.' );
		$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ), 'Historical label must survive an ordinary save.' );
		$this->assertSame( 10.0, (float) $tax->get_tax_total(), 'Monetary tax total is unchanged by the save.' );
	}

	/**
	 * @testdox A refund created after a rate change, without any intervening save of the parent order, carries the historical rate metadata with the refunded tax amount.
	 */
	public function test_refund_without_parent_save_uses_historical_tax_metadata(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		$this->change_rate_to_20( $rate_id );
		$refund = $this->refund_one_unit( $order, $rate_id );

		$tax = $this->get_tax_item( $refund->get_id() );
		$this->assertSame( -5.0, (float) $tax->get_tax_total(), 'Refund tax amount is the historical amount.' );
		$this->assertSame( 10.0, (float) $tax->get_rate_percent(), 'Refund tax line must carry the historical rate_percent.' );
		$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ), 'Refund tax line must carry the historical label.' );

		$parent_tax = $this->get_tax_item( $order->get_id() );
		$this->assertSame( 10.0, (float) $parent_tax->get_rate_percent(), 'Parent order remains untouched.' );
	}

	/**
	 * @testdox Two equivalent refunds of the same order created either side of a rate change carry the same historical tax identity.
	 */
	public function test_paired_refunds_keep_same_historical_tax_identity(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		$this->simulate_new_request();
		$refund1 = $this->refund_one_unit( $order, $rate_id );

		$this->change_rate_to_20( $rate_id );
		$order   = wc_get_order( $order->get_id() );
		$refund2 = $this->refund_one_unit( $order, $rate_id );

		$tax1 = $this->get_tax_item( $refund1->get_id() );
		$tax2 = $this->get_tax_item( $refund2->get_id() );
		$this->assertSame( -5.0, (float) $tax1->get_tax_total() );
		$this->assertSame( -5.0, (float) $tax2->get_tax_total() );
		$this->assertSame( 10.0, (float) $tax2->get_rate_percent(), 'Second refund must not adopt the changed rate percent.' );
		$this->assertSame( $tax1->get_rate_percent(), $tax2->get_rate_percent(), 'Equivalent refunds must share one historical percent.' );
		$this->assertSame( $tax1->get_label( 'edit' ), $tax2->get_label( 'edit' ), 'Equivalent refunds must share one historical label.' );
	}

	/**
	 * @testdox An ordinary admin save after the original rate was deleted preserves the order's historical tax percent and label.
	 */
	public function test_admin_save_after_rate_deletion_preserves_tax_metadata(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		WC_Tax::_delete_tax_rate( $rate_id );
		$this->simulate_new_request();
		wc_save_order_items( $order->get_id(), $this->admin_items_payload( $order ) );

		$tax = $this->get_tax_item( $order->get_id() );
		$this->assertSame( 10.0, (float) $tax->get_rate_percent(), 'Deleting the rate must not zero the historical percent on save.' );
		$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ), 'Deleting the rate must not degrade the historical label on save.' );
		$this->assertSame( 10.0, (float) $tax->get_tax_total() );
	}

	/**
	 * @testdox A refund created after the original rate was deleted inherits the parent order's historical tax metadata.
	 */
	public function test_refund_after_rate_deletion_uses_historical_tax_metadata(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		WC_Tax::_delete_tax_rate( $rate_id );
		$this->simulate_new_request();
		$refund = $this->refund_one_unit( $order, $rate_id );

		$tax = $this->get_tax_item( $refund->get_id() );
		$this->assertSame( -5.0, (float) $tax->get_tax_total() );
		$this->assertSame( 10.0, (float) $tax->get_rate_percent(), 'Refund after rate deletion must inherit the historical percent.' );
		$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ), 'Refund after rate deletion must inherit the historical label.' );
	}

	/**
	 * @testdox A refund issued after the parent order's items were saved following a rate change still carries the historical tax metadata.
	 */
	public function test_refund_after_parent_save_post_change_uses_historical_tax_metadata(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		$this->change_rate_to_20( $rate_id );
		wc_save_order_items( $order->get_id(), $this->admin_items_payload( $order ) );
		$order  = wc_get_order( $order->get_id() );
		$refund = $this->refund_one_unit( $order, $rate_id );

		$tax = $this->get_tax_item( $refund->get_id() );
		$this->assertSame( 10.0, (float) $tax->get_rate_percent(), 'Refund must inherit the preserved historical percent.' );
		$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ) );
	}

	/**
	 * @testdox Repeated admin saves after a rate change do not progressively mutate the preserved historical metadata.
	 */
	public function test_repeated_saves_preserve_historical_tax_metadata(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		$this->change_rate_to_20( $rate_id );
		for ( $i = 0; $i < 3; $i++ ) {
			$order = wc_get_order( $order->get_id() );
			wc_save_order_items( $order->get_id(), $this->admin_items_payload( $order ) );
			$this->simulate_new_request();
		}

		$tax = $this->get_tax_item( $order->get_id() );
		$this->assertSame( 10.0, (float) $tax->get_rate_percent() );
		$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ) );
		$this->assertSame( 10.0, (float) $tax->get_tax_total() );
	}

	/**
	 * @testdox A new order created after the rate change is taxed with the current rate details (control: preservation must not leak into new orders).
	 */
	public function test_new_order_after_rate_change_uses_current_tax_metadata(): void {
		$rate_id = $this->insert_original_rate();
		$this->change_rate_to_20( $rate_id );

		$order = $this->create_order();
		$tax   = $this->get_tax_item( $order->get_id() );
		$this->assertSame( 20.0, (float) $tax->get_rate_percent(), 'New orders adopt the current percent.' );
		$this->assertSame( self::CURRENT_LABEL, $tax->get_label( 'edit' ), 'New orders adopt the current label.' );
		$this->assertSame( 20.0, (float) $tax->get_tax_total() );
	}

	/**
	 * @testdox Explicit tax recalculation intentionally adopts the current rate (control: passes before and after any preservation fix).
	 */
	public function test_explicit_recalculation_adopts_current_rate(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		$this->change_rate_to_20( $rate_id );
		$order->calculate_taxes();
		$order->calculate_totals();
		$order->save();

		$tax = $this->get_tax_item( $order->get_id() );
		$this->assertSame( 20.0, (float) $tax->get_rate_percent(), 'Explicit recalculation adopts the current percent.' );
		$this->assertSame( 20.0, (float) $tax->get_tax_total(), 'Explicit recalculation recomputes the tax amount.' );
	}

	/**
	 * @testdox With unchanged configuration, paired refunds carry the original rate identity (control: passes before and after any preservation fix).
	 */
	public function test_paired_refunds_unchanged_configuration(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		$this->simulate_new_request();
		$refund1 = $this->refund_one_unit( $order, $rate_id );
		$this->simulate_new_request();
		$order   = wc_get_order( $order->get_id() );
		$refund2 = $this->refund_one_unit( $order, $rate_id );

		foreach ( array( $refund1, $refund2 ) as $refund ) {
			$tax = $this->get_tax_item( $refund->get_id() );
			$this->assertSame( 10.0, (float) $tax->get_rate_percent() );
			$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ) );
			$this->assertSame( -5.0, (float) $tax->get_tax_total() );
		}
	}

	/**
	 * @testdox An exception thrown during explicit recalculation does not leave the reused order instance refreshing historical tax metadata.
	 */
	public function test_exception_during_recalculation_does_not_leave_order_refreshing_metadata(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();
		$this->change_rate_to_20( $rate_id );
		$order = wc_get_order( $order->get_id() );

		$armed   = true;
		$thrower = function ( $items, $order_obj, $types ) use ( &$armed ) {
			if ( $armed && array( 'tax' ) === $types ) {
				$armed = false;
				throw new Exception( 'Injected failure inside update_taxes' );
			}
			return $items;
		};
		add_filter( 'woocommerce_order_get_items', $thrower, 999, 3 );
		$caught = false;
		try {
			$order->calculate_taxes();
		} catch ( Exception $e ) {
			$caught = true;
		} finally {
			remove_filter( 'woocommerce_order_get_items', $thrower, 999 );
		}
		$this->assertTrue( $caught, 'The injected exception must propagate to the caller.' );

		// Reuse the same instance for ordinary aggregation.
		$order->update_taxes();

		$tax = $this->get_tax_item( $order->get_id() );
		$this->assertSame( 10.0, (float) $tax->get_rate_percent(), 'After an aborted recalculation, ordinary aggregation must keep the historical percent.' );
		$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ), 'After an aborted recalculation, ordinary aggregation must keep the historical label.' );
	}

	/**
	 * @testdox An exception inside a nested recalculation restores the outer recalculation state.
	 */
	public function test_nested_exception_during_recalculation_restores_outer_state(): void {
		$rate_a = $this->insert_original_rate();
		$rate_b = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '5.0000',
				'tax_rate_name'     => 'Second-Original',
				'tax_rate_priority' => '2',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '0',
				'tax_rate_class'    => '',
			)
		);
		$order  = $this->create_order();
		$this->assertCount( 2, $order->get_taxes(), 'Fixture must produce two tax items.' );
		$this->change_rate_to_20( $rate_a );
		WC_Tax::_update_tax_rate(
			$rate_b,
			array(
				'tax_rate'      => '7.0000',
				'tax_rate_name' => 'Second-Updated',
			)
		);
		$this->simulate_new_request();
		$order = wc_get_order( $order->get_id() );

		$nested_armed = false;
		$thrower      = function ( $items, $order_obj, $types ) use ( &$nested_armed ) {
			if ( $nested_armed && array( 'tax' ) === $types ) {
				$nested_armed = false;
				throw new Exception( 'Injected nested failure inside update_taxes' );
			}
			return $items;
		};
		add_filter( 'woocommerce_order_get_items', $thrower, 999, 3 );

		$fired       = false;
		$thrown_rate = null;
		$hook        = function ( $item ) use ( $order, &$fired, &$nested_armed, &$thrown_rate ) {
			if ( $fired || ! $item instanceof WC_Order_Item_Tax || (int) $item->get_order_id() !== $order->get_id() ) {
				return;
			}
			$fired        = true;
			$thrown_rate  = (int) $item->get_rate_id();
			$nested_armed = true;
			$order->calculate_taxes();
		};
		add_action( 'woocommerce_before_order_item_object_save', $hook, 999, 1 );

		$caught = false;
		try {
			$order->calculate_taxes();
		} catch ( Exception $e ) {
			$caught = true;
		} finally {
			remove_filter( 'woocommerce_order_get_items', $thrower, 999 );
			remove_action( 'woocommerce_before_order_item_object_save', $hook, 999 );
		}
		$this->assertTrue( $fired, 'The nested invocation must have been reached.' );
		$this->assertTrue( $caught, 'The nested exception must propagate to the caller.' );

		// Reuse the same instance for ordinary aggregation. The item whose save
		// threw already carried the recalculation's staged values; the item the
		// aborted invocation never reached must keep its historical values.
		$order->update_taxes();

		$historical = array(
			$rate_a => 10.0,
			$rate_b => 5.0,
		);
		wp_cache_flush();
		$reloaded = wc_get_order( $order->get_id() );
		foreach ( $reloaded->get_taxes() as $tax ) {
			if ( (int) $tax->get_rate_id() === $thrown_rate ) {
				continue;
			}
			$this->assertSame( $historical[ $tax->get_rate_id() ], (float) $tax->get_rate_percent(), 'After a nested exception the instance must not be left refreshing metadata.' );
		}
	}

	/**
	 * @testdox A nested recalculation that completes inside an outer recalculation leaves the instance in the outer refresh state.
	 */
	public function test_nested_recalculation_completion_keeps_outer_refresh_state(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();
		$this->change_rate_to_20( $rate_id );
		$order = wc_get_order( $order->get_id() );

		$fired = false;
		$hook  = function ( $item ) use ( $order, &$fired ) {
			if ( $fired || ! $item instanceof WC_Order_Item_Tax || (int) $item->get_order_id() !== $order->get_id() ) {
				return;
			}
			$fired = true;
			$order->calculate_taxes();
		};
		add_action( 'woocommerce_before_order_item_object_save', $hook, 999, 1 );
		try {
			$order->calculate_taxes();
			$order->calculate_totals();
			$order->save();
		} finally {
			remove_action( 'woocommerce_before_order_item_object_save', $hook, 999 );
		}
		$this->assertTrue( $fired, 'The nested invocation must have run.' );

		$tax = $this->get_tax_item( $order->get_id() );
		$this->assertSame( 20.0, (float) $tax->get_rate_percent(), 'The explicit recalculation, including its nested completion, adopts the current percent.' );

		// The completed recalculation must not leak refresh state into later
		// aggregation. The aggregation runs on the SAME instance that
		// recalculated: a reloaded order starts with the refresh state
		// disabled, so it could not exhibit a leaked state. Only the tax
		// item is reloaded, to assert what was persisted.
		WC_Tax::_update_tax_rate(
			$rate_id,
			array(
				'tax_rate'      => '30.0000',
				'tax_rate_name' => 'Thirty-VAT',
			)
		);
		$this->simulate_new_request();
		$order->update_taxes();
		$tax = $this->get_tax_item( $order->get_id() );
		$this->assertSame( 20.0, (float) $tax->get_rate_percent(), 'Later ordinary aggregation on the recalculating instance must preserve the values the completed recalculation set.' );
		$this->assertSame( self::CURRENT_LABEL, $tax->get_label( 'edit' ), 'Later ordinary aggregation on the recalculating instance must preserve the label the completed recalculation set.' );
	}

	/**
	 * @testdox View-context presentation filters cannot contaminate the persisted refund tax snapshot.
	 */
	public function test_view_filters_do_not_contaminate_refund_tax_snapshot(): void {
		global $wpdb;
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();
		$this->simulate_new_request();

		$percent_filter  = function () {
			return 99.0;
		};
		$compound_filter = function () {
			return true;
		};
		add_filter( 'woocommerce_order_item_get_rate_percent', $percent_filter, 999, 1 );
		add_filter( 'woocommerce_order_item_get_compound', $compound_filter, 999, 1 );
		try {
			$parent_tax = $this->get_tax_item( $order->get_id() );
			$this->assertSame( 99.0, (float) $parent_tax->get_rate_percent(), 'View filters must remain active for consumers.' );
			$refund = $this->refund_one_unit( $order, $rate_id );
		} finally {
			remove_filter( 'woocommerce_order_item_get_rate_percent', $percent_filter, 999 );
			remove_filter( 'woocommerce_order_item_get_compound', $compound_filter, 999 );
		}

		// Raw persisted meta, read directly from the item meta table.
		$refund_tax = $this->get_tax_item( $refund->get_id() );
		$raw        = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_key, meta_value FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE order_item_id = %d AND meta_key IN ('rate_percent','compound','label')",
				$refund_tax->get_id()
			),
			OBJECT_K
		);
		$this->assertSame( '10', $raw['rate_percent']->meta_value, 'Persisted refund percent must be the historical value, not the view-filter value.' );
		$this->assertSame( '', $raw['compound']->meta_value, 'Persisted refund compound flag must be the historical value, not the view-filter value.' );
		$this->assertSame( self::ORIGINAL_LABEL, $raw['label']->meta_value, 'Persisted refund label must be the historical value.' );
		$this->assertSame( 10.0, (float) $refund_tax->get_rate_percent(), 'Unfiltered reads of the refund show the historical percent.' );
	}

	/**
	 * @testdox A refund inherits historical tax details when the parent order holds duplicate tax items for the rate that agree with each other.
	 */
	public function test_refund_inherits_from_identical_duplicate_parent_tax_items(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		// Duplicate the parent's tax item with identical stored details.
		$original_tax = $this->get_tax_item( $order->get_id() );
		$duplicate    = new WC_Order_Item_Tax();
		$duplicate->set_rate_id( $rate_id );
		$duplicate->set_rate_code( $original_tax->get_rate_code( 'edit' ) );
		$duplicate->set_label( $original_tax->get_label( 'edit' ) );
		$duplicate->set_compound( $original_tax->get_compound( 'edit' ) );
		$duplicate->set_rate_percent( $original_tax->get_rate_percent( 'edit' ) );
		$duplicate->set_tax_total( 0 );
		$duplicate->set_shipping_tax_total( 0 );
		$order->add_item( $duplicate );
		$order->save();
		$this->assertCount( 2, wc_get_order( $order->get_id() )->get_taxes(), 'Fixture must hold two parent tax items for the rate.' );

		$this->change_rate_to_20( $rate_id );
		$order  = wc_get_order( $order->get_id() );
		$refund = $this->refund_one_unit( $order, $rate_id );

		$tax = $this->get_tax_item( $refund->get_id() );
		$this->assertSame( 10.0, (float) $tax->get_rate_percent(), 'Duplicates that agree on the historical values identify the historical record unambiguously.' );
		$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ) );
	}

	/**
	 * @testdox A tax line created on a refund by explicit recalculation takes the current rate details, not the parent order's historical details.
	 */
	public function test_recalculation_creating_refund_tax_row_uses_current_tax_metadata(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		$this->change_rate_to_20( $rate_id );
		$refund = $this->refund_one_unit_without_tax( $order );

		wp_cache_flush();
		$refund = wc_get_order( $refund->get_id() );
		$this->assertCount( 0, $refund->get_taxes(), 'Fixture: a refund created without tax amounts has no tax line.' );

		$this->simulate_new_request();
		$refund = wc_get_order( $refund->get_id() );
		$refund->calculate_taxes();

		$tax = $this->get_tax_item( $refund->get_id() );
		$this->assertSame( -10.0, (float) $tax->get_tax_total(), 'Recalculation prices the new tax line at the current rate.' );
		$this->assertSame( 20.0, (float) $tax->get_rate_percent(), 'A tax line created by explicit recalculation takes the current percent, like an existing line refreshed by the same recalculation.' );
		$this->assertSame( self::CURRENT_LABEL, $tax->get_label( 'edit' ), 'A tax line created by explicit recalculation takes the current label.' );
	}

	/**
	 * @testdox A refund does not record a rate percent when the parent tax item has none stored, while still inheriting the stored label.
	 */
	public function test_refund_does_not_persist_percent_when_parent_has_none_stored(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		// Remove the stored percent from the parent tax item: the historical
		// record carries no percentage (legacy data can present this way).
		$parent_tax = $this->get_tax_item( $order->get_id() );
		delete_metadata( 'order_item', $parent_tax->get_id(), 'rate_percent' );
		$this->simulate_new_request();

		$parent_tax = $this->get_tax_item( $order->get_id() );
		$this->assertSame( 0.0, (float) $parent_tax->get_rate_percent( 'edit' ), 'An absent stored percent presents as 0.0 through the item API.' );
		$this->assertArrayNotHasKey( 'rate_percent', $this->raw_item_meta( $parent_tax->get_id() ), 'Fixture: the parent has no stored percent.' );

		$order  = wc_get_order( $order->get_id() );
		$refund = $this->refund_one_unit( $order, $rate_id );

		$tax = $this->get_tax_item( $refund->get_id() );
		$this->assertSame( -5.0, (float) $tax->get_tax_total() );
		$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ), 'The stored label is still inherited.' );
		$stored_percent = $this->raw_item_meta( $tax->get_id() )['rate_percent'] ?? null;
		$this->assertNull( $stored_percent, 'Inheritance must not record a percentage the parent does not have stored.' );
	}

	/**
	 * @testdox A refund does not record a rate percent when the parent tax item's stored percent is empty.
	 */
	public function test_refund_does_not_persist_percent_when_parent_percent_is_empty(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		// An empty stored percent is a different record from a genuine 0%:
		// the meta row exists but holds no value.
		$parent_tax = $this->get_tax_item( $order->get_id() );
		update_metadata( 'order_item', $parent_tax->get_id(), 'rate_percent', '' );
		$this->simulate_new_request();

		$parent_tax = $this->get_tax_item( $order->get_id() );
		$raw_parent = $this->raw_item_meta( $parent_tax->get_id() );
		$this->assertSame( '', $raw_parent['rate_percent'] ?? null, 'Fixture: the parent percent meta row exists but is empty.' );
		$this->assertSame( 0.0, (float) $parent_tax->get_rate_percent( 'edit' ), 'An empty stored percent also presents as 0.0 through the item API.' );

		$order  = wc_get_order( $order->get_id() );
		$refund = $this->refund_one_unit( $order, $rate_id );

		$tax            = $this->get_tax_item( $refund->get_id() );
		$stored_percent = $this->raw_item_meta( $tax->get_id() )['rate_percent'] ?? null;
		$this->assertNull( $stored_percent, 'Inheritance must not turn an empty stored percent into a recorded 0%.' );
		$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ), 'The stored label is still inherited.' );
	}

	/**
	 * @testdox A refund inherits a genuine stored 0% rate percent from the parent tax item (control: a stored zero is a real percentage, not a missing one).
	 */
	public function test_refund_inherits_genuine_zero_percent(): void {
		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => 'Zero-VAT',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '0',
				'tax_rate_class'    => '',
			)
		);
		$order   = $this->create_order();

		$parent_tax = $this->get_tax_item( $order->get_id() );
		$this->assertSame( '0', (string) ( $this->raw_item_meta( $parent_tax->get_id() )['rate_percent'] ?? '' ), 'Fixture: the parent has a genuine stored 0%.' );

		$this->simulate_new_request();
		$order  = wc_get_order( $order->get_id() );
		$refund = $this->refund_one_unit( $order, $rate_id );

		$tax = $this->get_tax_item( $refund->get_id() );
		$this->assertSame( '0', (string) ( $this->raw_item_meta( $tax->get_id() )['rate_percent'] ?? '' ), 'A genuine stored 0% must be inherited and recorded as 0.' );
		$this->assertSame( 'Zero-VAT', $tax->get_label( 'edit' ) );
	}

	/**
	 * @testdox Explicit recalculation of a refund refreshes an existing refund tax line to the current rate details (control: existing lines already refresh; only newly created lines were inconsistent).
	 */
	public function test_recalculation_refreshes_existing_refund_tax_row(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		$refund = $this->refund_one_unit( $order, $rate_id );
		$tax    = $this->get_tax_item( $refund->get_id() );
		$this->assertSame( 10.0, (float) $tax->get_rate_percent(), 'Fixture: the refund tax line starts with the historical percent.' );

		$this->change_rate_to_20( $rate_id );
		$refund = wc_get_order( $refund->get_id() );
		$refund->calculate_taxes();

		$tax = $this->get_tax_item( $refund->get_id() );
		$this->assertSame( -10.0, (float) $tax->get_tax_total(), 'Recalculation reprices the existing tax line at the current rate.' );
		$this->assertSame( 20.0, (float) $tax->get_rate_percent(), 'An existing tax line refreshed by explicit recalculation takes the current percent.' );
		$this->assertSame( self::CURRENT_LABEL, $tax->get_label( 'edit' ), 'An existing tax line refreshed by explicit recalculation takes the current label.' );
	}

	/**
	 * @testdox A view-context filter on the rate ID getter does not break refund tax inheritance.
	 */
	public function test_rate_id_view_filter_does_not_break_refund_tax_inheritance(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();
		$this->change_rate_to_20( $rate_id );
		$order = wc_get_order( $order->get_id() );

		$filter = function ( $value ) {
			return is_numeric( $value ) ? (int) $value + 100000 : $value;
		};
		add_filter( 'woocommerce_order_item_get_rate_id', $filter, 999, 1 );
		try {
			$parent_tax = $this->get_tax_item( $order->get_id() );
			$this->assertSame( $rate_id + 100000, (int) $parent_tax->get_rate_id(), 'Fixture: the view filter shifts the presented rate ID.' );
			$this->assertSame( $rate_id, (int) $parent_tax->get_rate_id( 'edit' ), 'Fixture: edit context bypasses the view filter.' );
			$refund = $this->refund_one_unit( $order, $rate_id );
		} finally {
			remove_filter( 'woocommerce_order_item_get_rate_id', $filter, 999 );
		}

		$tax = $this->get_tax_item( $refund->get_id() );
		$this->assertSame( -5.0, (float) $tax->get_tax_total() );
		$this->assertSame( 10.0, (float) $tax->get_rate_percent(), 'Inheritance reads the stored rate ID, so a presentation filter cannot divert the refund to the current configuration.' );
		$this->assertSame( self::ORIGINAL_LABEL, $tax->get_label( 'edit' ) );
	}

	/**
	 * @testdox Duplicate parent tax items whose stored percents disagree — one absent, one a genuine 0% — do not identify a historical record, so the refund falls back to the current configuration.
	 */
	public function test_refund_falls_back_when_duplicate_parent_percents_disagree_on_stored_value(): void {
		$rate_id = $this->insert_original_rate();
		$order   = $this->create_order();

		// One duplicate with a genuine stored 0%; the original loses its
		// stored percent. Absent and 0% are different stored records.
		$original_tax = $this->get_tax_item( $order->get_id() );
		$duplicate    = new WC_Order_Item_Tax();
		$duplicate->set_rate_id( $rate_id );
		$duplicate->set_rate_code( $original_tax->get_rate_code( 'edit' ) );
		$duplicate->set_label( $original_tax->get_label( 'edit' ) );
		$duplicate->set_compound( $original_tax->get_compound( 'edit' ) );
		$duplicate->set_rate_percent( 0.0 );
		$duplicate->set_tax_total( 0 );
		$duplicate->set_shipping_tax_total( 0 );
		$order->add_item( $duplicate );
		$order->save();
		delete_metadata( 'order_item', $original_tax->get_id(), 'rate_percent' );
		$this->simulate_new_request();
		$this->assertCount( 2, wc_get_order( $order->get_id() )->get_taxes(), 'Fixture must hold two parent tax items for the rate.' );

		$this->change_rate_to_20( $rate_id );
		$order  = wc_get_order( $order->get_id() );
		$refund = $this->refund_one_unit( $order, $rate_id );

		$tax = $this->get_tax_item( $refund->get_id() );
		$this->assertSame( 20.0, (float) $tax->get_rate_percent(), 'Duplicates that disagree on the stored percent fall back to the current configuration.' );
		$this->assertSame( self::CURRENT_LABEL, $tax->get_label( 'edit' ) );
	}

	/**
	 * @testdox A nested recalculation whose exception is caught inside the outer recalculation leaves the outer refresh state in place for the tax lines that follow.
	 */
	public function test_nested_exception_caught_inside_outer_recalculation_keeps_refresh_state(): void {
		$rate_a = $this->insert_original_rate();
		$rate_b = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '5.0000',
				'tax_rate_name'     => 'Second-Original',
				'tax_rate_priority' => '2',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '0',
				'tax_rate_class'    => '',
			)
		);
		$order  = $this->create_order();
		$this->assertCount( 2, $order->get_taxes(), 'Fixture must produce two tax items.' );
		$this->change_rate_to_20( $rate_a );
		WC_Tax::_update_tax_rate(
			$rate_b,
			array(
				'tax_rate'      => '7.0000',
				'tax_rate_name' => 'Second-Updated',
			)
		);
		$this->simulate_new_request();
		$order = wc_get_order( $order->get_id() );

		$nested_armed  = false;
		$nested_caught = false;
		$thrown_rate   = null;
		$thrower       = function ( $items, $order_obj, $types ) use ( &$nested_armed ) {
			if ( $nested_armed && array( 'tax' ) === $types ) {
				$nested_armed = false;
				throw new Exception( 'Injected nested failure inside update_taxes' );
			}
			return $items;
		};
		add_filter( 'woocommerce_order_get_items', $thrower, 999, 3 );

		$fired = false;
		$hook  = function ( $item ) use ( $order, &$fired, &$nested_armed, &$nested_caught, &$thrown_rate ) {
			if ( $fired || ! $item instanceof WC_Order_Item_Tax || (int) $item->get_order_id() !== $order->get_id() ) {
				return;
			}
			$fired        = true;
			$thrown_rate  = (int) $item->get_rate_id();
			$nested_armed = true;
			try {
				$order->calculate_taxes();
			} catch ( Exception $e ) {
				// Caught inside the hook: the outer recalculation continues.
				$nested_caught = true;
			}
		};
		add_action( 'woocommerce_before_order_item_object_save', $hook, 999, 1 );

		try {
			$order->calculate_taxes();
			// Totals without a second tax pass: calculate_totals() with taxes
			// would run calculate_taxes() again and repair any tax line the
			// outer recalculation left unrefreshed, masking a lost refresh state.
			$order->calculate_totals( false );
			$order->save();
		} finally {
			remove_filter( 'woocommerce_order_get_items', $thrower, 999 );
			remove_action( 'woocommerce_before_order_item_object_save', $hook, 999 );
		}
		$this->assertTrue( $fired, 'The nested invocation must have been reached.' );
		$this->assertTrue( $nested_caught, 'The nested exception must have been thrown and caught inside the hook.' );

		// Both tax lines must remain present, each carrying the current rate
		// details. The line whose save triggered the nested call was already
		// staged by the outer recalculation; the decisive line is the OTHER
		// one, saved after the nested exception unwound. It can only carry
		// the current values if the nested finally restored the outer refresh
		// state instead of clearing it.
		$expected = array(
			$rate_a => array( 20.0, self::CURRENT_LABEL ),
			$rate_b => array( 7.0, 'Second-Updated' ),
		);
		wp_cache_flush();
		$reloaded = wc_get_order( $order->get_id() );
		$taxes    = $reloaded->get_taxes();
		$this->assertCount( 2, $taxes, 'Both expected tax rows must remain present.' );
		$by_rate = array();
		foreach ( $taxes as $tax ) {
			$by_rate[ (int) $tax->get_rate_id() ] = $tax;
		}
		$actual_rate_ids = array_keys( $by_rate );
		sort( $actual_rate_ids );
		$expected_rate_ids = array_keys( $expected );
		sort( $expected_rate_ids );
		$this->assertSame( $expected_rate_ids, $actual_rate_ids, 'Both expected tax rows must remain present, identified by their stored rate IDs.' );
		foreach ( $expected as $rate_id => list( $percent, $label ) ) {
			$tax     = $by_rate[ $rate_id ];
			$message = ( (int) $rate_id === $thrown_rate )
				? 'The tax line whose save triggered the nested call was staged by the outer recalculation and must keep the current rate details.'
				: 'A tax line saved after a caught nested exception must still be refreshed by the outer recalculation.';
			$this->assertSame( $percent, (float) $tax->get_rate_percent(), $message );
			$this->assertSame( $label, $tax->get_label( 'edit' ), $message );
		}
	}
}
