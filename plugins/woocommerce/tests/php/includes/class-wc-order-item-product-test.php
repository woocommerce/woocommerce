<?php
/**
 * Unit tests for the WC_Order_Item_Product class functionalities.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareUnitTestSuiteTrait;

/**
 * WC_Order_Item_Product unit tests.
 */
class WC_Order_Item_Product_Test extends WC_Unit_Test_Case {
	use CogsAwareUnitTestSuiteTrait;

	/**
	 * The product used for the tests.
	 *
	 * @var WC_Product_Simple
	 */
	private WC_Product_Simple $product;

	/**
	 * The order item used for the tests.
	 *
	 * @var WC_Order_Item_Product
	 */
	private WC_Order_Item_Product $item;

	/**
	 * The order used for the tests.
	 *
	 * @var WC_Order
	 */
	private WC_Order $order;

	/**
	 * Runs before each test.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->product = WC_Helper_Product::create_simple_product();
		$this->order   = WC_Helper_Order::create_order();

		$this->item = new WC_Order_Item_Product();
		$this->item->set_product( $this->product );
		$this->item->set_quantity( 1 );
		$this->item->set_order_id( $this->order->get_id() );
		$this->item->save();

		$this->order->add_item( $this->item );
		$this->order->save();
	}

	/**
	 * @testdox Formatting metadata preserves raw keys and values across repeated calls and saves.
	 * @testWith ["Finish%20type", "Black%2520White", "Finish type", "Black%20White"]
	 *           ["finish", "Black%20White", "finish", "Black White"]
	 *           ["count", 123, "count", "123"]
	 * @param string     $raw_key Original metadata key.
	 * @param string|int $raw_value Original metadata value.
	 * @param string     $display_key Decoded metadata key.
	 * @param string     $display_value Decoded metadata value.
	 */
	public function test_formatting_preserves_raw_metadata( string $raw_key, $raw_value, string $display_key, string $display_value ): void {
		$sut = $this->item;
		$sut->add_meta_data( $raw_key, $raw_value, true );
		$sut->save();
		$raw_meta = $sut->get_meta( $raw_key, false )[0];

		$first  = $sut->get_formatted_meta_data();
		$second = $sut->get_formatted_meta_data();

		$this->assertArrayHasKey( $raw_meta->id, $first, 'The saved metadata should be formatted.' );
		$this->assertSame( $display_key, $first[ $raw_meta->id ]->key, 'Formatted keys should remain URL-decoded.' );
		$this->assertSame( $display_value, $first[ $raw_meta->id ]->value, 'Formatted values should remain URL-decoded.' );
		$this->assertSame( $first[ $raw_meta->id ]->value, $second[ $raw_meta->id ]->value, 'Repeated formatting must not decode the value again.' );
		$this->assertSame( $raw_key, $raw_meta->key, 'Formatting must not change the live metadata key.' );
		$this->assertSame( $raw_value, $raw_meta->value, 'Formatting must not change the live metadata value or type.' );

		$sut->save();
		$reloaded = new WC_Order_Item_Product( $sut->get_id() );
		$this->assertSame( (string) $raw_value, $reloaded->get_meta( $raw_key ), 'Saving after formatting must preserve the original metadata in the database.' );
	}

	/**
	 * @testdox Display filters receive decoded metadata without changing the order item.
	 */
	public function test_formatting_filters_receive_decoded_metadata(): void {
		$sut = $this->item;
		$sut->add_meta_data( 'Finish%20type', 'Black%20White', true );
		$sut->save();
		$raw_meta = $sut->get_meta( 'Finish%20type', false )[0];
		$received = array();

		foreach ( array( 'woocommerce_order_item_display_meta_key', 'woocommerce_order_item_display_meta_value' ) as $hook ) {
			add_filter(
				$hook,
				static function ( $display, $meta, $item ) use ( &$received, $hook ) {
					$received[ $hook ] = array( $display, $meta, $item );
					return $display;
				},
				10,
				3
			);
		}

		$formatted = $sut->get_formatted_meta_data();

		$this->assertCount( 2, $received, 'Both display filters must still run.' );
		foreach ( $received as $arguments ) {
			$this->assertInstanceOf( WC_Meta_Data::class, $arguments[1], 'Display filters must still receive WC_Meta_Data.' );
			$this->assertSame( $raw_meta->id, $arguments[1]->id, 'The metadata ID must be preserved.' );
			$this->assertSame( 'Finish type', $arguments[1]->key, 'Filters must receive the decoded key.' );
			$this->assertSame( 'Black White', $arguments[1]->value, 'Filters must receive the decoded value.' );
			$this->assertSame( $sut, $arguments[2], 'Filters must receive the original order item.' );
		}
		$this->assertSame( 'Finish type', $received['woocommerce_order_item_display_meta_key'][0] );
		$this->assertSame( 'Black White', $received['woocommerce_order_item_display_meta_value'][0] );
		$this->assertSame( "<p>Black White</p>\n", $formatted[ $raw_meta->id ]->display_value, 'Rendered output should remain unchanged.' );
		$this->assertSame( 'Finish%20type', $raw_meta->key, 'Display filters must not be given the live metadata object.' );
		$this->assertSame( 'Black%20White', $raw_meta->value, 'The order item must retain its original value.' );
	}

	/**
	 * @testdox get_formatted_meta_data() backorder display label defers to the generic filter when it customized it, otherwise falls back to the deprecated filter.
	 * @dataProvider provide_display_label_scenarios
	 * @param bool   $generic_filter_customizes Whether the generic display-key filter customizes the label.
	 * @param string $expected_label Expected display_key for the backorder meta.
	 */
	public function test_get_formatted_meta_data_backorder_display_label( bool $generic_filter_customizes, string $expected_label ): void {
		add_filter(
			'woocommerce_backordered_item_meta_name',
			static function () {
				return 'Pendiente';
			}
		);

		if ( $generic_filter_customizes ) {
			add_filter(
				'woocommerce_order_item_display_meta_key',
				function ( $display_key, $meta ) {
					return WC_Order_Item_Product::BACKORDER_META_KEY === $meta->key ? 'Custom label' : $display_key;
				},
				10,
				2
			);
		} else {
			$this->setExpectedDeprecated( 'woocommerce_backordered_item_meta_name' );
		}

		$this->item->add_meta_data( WC_Order_Item_Product::BACKORDER_META_KEY, 1, true );
		$this->item->save();

		$formatted = $this->item->get_formatted_meta_data();
		$backorder = current(
			array_filter(
				$formatted,
				function ( $meta ) {
					return WC_Order_Item_Product::BACKORDER_META_KEY === $meta->key;
				}
			)
		);

		$this->assertNotFalse( $backorder, 'Backorder meta should be present in formatted meta data.' );
		$this->assertSame( $expected_label, $backorder->display_key );
	}

	/**
	 * Data provider for test_get_formatted_meta_data_backorder_display_label.
	 *
	 * @return array
	 */
	public function provide_display_label_scenarios(): array {
		return array(
			'deprecated filter sets the label when nothing else customized it' => array( false, 'Pendiente' ),
			'generic filter customization is not overwritten'                  => array( true, 'Custom label' ),
		);
	}

	/**
	 * @testdox Both set_backorder_meta() and WC_Order::update_product() remove a pre-existing legacy-keyed note instead of leaving it alongside the fixed-key one.
	 */
	public function test_backorder_meta_write_paths_reconcile_legacy_key(): void {
		add_filter(
			'woocommerce_backordered_item_meta_name',
			static function () {
				return 'Pendiente';
			}
		);

		$this->product->set_manage_stock( true );
		$this->product->set_stock_quantity( 0 );
		$this->product->set_backorders( 'notify' );
		$this->product->save();

		// set_backorder_meta() path: simulate an item that already had a legacy-keyed note before being re-touched.
		$this->item->add_meta_data( 'Pendiente', 1, true );
		$this->item->set_quantity( 1 );

		$this->setExpectedDeprecated( 'woocommerce_backordered_item_meta_name' );
		$this->item->set_backorder_meta();
		$this->item->save();

		$reloaded = new WC_Order_Item_Product( $this->item->get_id() );
		$this->assertSame( '1', $reloaded->get_meta( WC_Order_Item_Product::BACKORDER_META_KEY ), 'set_backorder_meta() should store the fixed key.' );
		$this->assertSame( '', $reloaded->get_meta( 'Pendiente' ), 'set_backorder_meta() should remove the legacy-keyed note.' );

		// update_product() path: simulate the same item regaining a legacy-keyed note before being updated again.
		$this->item->add_meta_data( 'Pendiente', 1, true );
		$this->item->save();

		$this->setExpectedDeprecated( 'WC_Order::update_product' );
		$this->order->update_product(
			$this->item->get_id(),
			$this->product,
			array(
				'qty'      => 1,
				'subtotal' => 0,
				'total'    => 0,
			)
		);

		$reloaded = new WC_Order_Item_Product( $this->item->get_id() );
		$this->assertSame( '1', $reloaded->get_meta( WC_Order_Item_Product::BACKORDER_META_KEY ), 'update_product() should store the fixed key.' );
		$this->assertSame( '', $reloaded->get_meta( 'Pendiente' ), 'update_product() should remove the legacy-keyed note.' );
	}

	/**
	 * @testdox Backorder meta stored under the fixed key, a legacy key, or both is hidden once the order is completed.
	 * @dataProvider provide_backorder_meta_keys_to_seed
	 * @param array $keys_to_seed Meta keys to seed on the order item before completing it.
	 */
	public function test_get_formatted_meta_data_excludes_backorder_on_completed( array $keys_to_seed ): void {
		$this->product->set_manage_stock( true );
		$this->product->set_stock_quantity( 0 );
		$this->product->set_backorders( 'notify' );
		$this->product->save();

		if ( in_array( 'Pendiente', $keys_to_seed, true ) ) {
			add_filter(
				'woocommerce_backordered_item_meta_name',
				static function () {
					return 'Pendiente';
				}
			);
			$this->setExpectedDeprecated( 'woocommerce_backordered_item_meta_name' );
		}

		foreach ( $keys_to_seed as $key ) {
			$this->item->add_meta_data( $key, 1, true );
		}
		$this->item->save();

		$order_item_before = $this->order->get_item( $this->item->get_id() );
		$keys_before       = wp_list_pluck( $order_item_before->get_formatted_meta_data(), 'key' );
		foreach ( $keys_to_seed as $key ) {
			$this->assertContains( $key, $keys_before, "$key should exist before order completion." );
		}

		$this->order->update_status( OrderStatus::COMPLETED );
		$this->order->save();

		$order_item_after = $this->order->get_item( $this->item->get_id() );
		$keys_after       = wp_list_pluck( $order_item_after->get_formatted_meta_data(), 'key' );
		foreach ( $keys_to_seed as $key ) {
			$this->assertNotContains( $key, $keys_after, "$key should be excluded after order completion." );
		}
	}

	/**
	 * Data provider for test_get_formatted_meta_data_excludes_backorder_on_completed.
	 *
	 * @return array
	 */
	public function provide_backorder_meta_keys_to_seed(): array {
		return array(
			'fixed key only'  => array( array( WC_Order_Item_Product::BACKORDER_META_KEY ) ),
			'legacy key only' => array( array( 'Pendiente' ) ),
			'both keys'       => array( array( 'Pendiente', WC_Order_Item_Product::BACKORDER_META_KEY ) ),
		);
	}


	/**
	 * @testdox get_formatted_meta_data keeps a variation attribute whose value only appears in the parent product name.
	 */
	public function test_get_formatted_meta_data_keeps_attribute_that_matches_the_parent_name(): void {
		// Three attributes keep the attribute list out of the variation title, so it is just "Vienna Huge".
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Vienna Huge',
			array(
				'pa_size'   => 'huge',
				'pa_number' => '1',
				'pa_colour' => 'black',
			),
			array(
				'size'   => array( 'small', 'huge' ),
				'number' => array( '0', '1' ),
				'colour' => array( 'black', 'white' ),
			)
		);

		try {
			$item_id = $this->order->add_product( $variation, 1 );
			$item    = $this->order->get_item( $item_id );

			$this->assertSame( 'Vienna Huge', $item->get_name() );
			$this->assertSame(
				array( 'huge', '1', 'black' ),
				array_values( wp_list_pluck( $item->get_formatted_meta_data(), 'value' ) ),
				'Every selected attribute is listed when the item name shows none of them.'
			);
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * @testdox 'doing it wrong' is thrown, if the Cost of Goods Sold feature is disabled.
	 */
	public function test_get_refund_html_with_cogs_disabled() {
		$this->expect_doing_it_wrong_cogs_disabled( 'WC_Order_Item::get_cogs_refund_value_html' );

		$this->item->get_cogs_refund_value_html( -12.34 );
	}

	/**
	 * @testdox Test get_cogs_refund_value_html with implicit WC_Price and order arguments.
	 *
	 * @param bool $negative_refund_argument True to pass a negative refund amount, false to pass a positive amount.
	 *
	 * @testWith [true]
	 *           [false]
	 */
	public function test_get_refund_html_with_implicit_arguments( bool $negative_refund_argument ) {
		$this->enable_cogs_feature();

		$refund_amount = 12.34;
		$actual        = $this->item->get_cogs_refund_value_html( $negative_refund_argument ? -12.34 : 12.34 );
		$expected      = sprintf( '<small class="refunded">%s</small>', wc_price( -12.34, array( 'currency' => $this->order->get_currency() ) ) );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox Test get_cogs_refund_value_html with explicit WC_Price and order arguments.
	 */
	public function test_get_refund_html_with_explicit_arguments() {
		$this->enable_cogs_feature();

		$wc_price_args = array( 'currency' => '!' );
		$actual        = $this->item->get_cogs_refund_value_html( -12.34, $wc_price_args, $this->order );
		$expected      = sprintf( '<small class="refunded">%s</small>', wc_price( -12.34, array( 'currency' => '!' ) ) );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox Test the woocommerce_order_item_cogs_refunded_html filter invoked by get_cogs_refund_value_html.
	 */
	public function test_get_refund_html_with_filter() {
		$this->enable_cogs_feature();

		$refunded_cost = -12.34;
		add_filter(
			'woocommerce_order_item_cogs_refunded_html',
			function ( $html, $refunded_cost, $item, $order ) {
				return sprintf( 'cost: %s, item: %s, order: %s', $refunded_cost, $item->get_id(), $order->get_id() );
			},
			10,
			4
		);

		$actual = $this->item->get_cogs_refund_value_html( $refunded_cost, );
		remove_all_filters( 'woocommerce_order_item_cogs_refunded_html' );
		$expected = sprintf( 'cost: %s, item: %s, order: %s', $refunded_cost, $this->item->get_id(), $this->order->get_id() );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox calculate_cogs_value_core recalculates COGS from product even for saved line items.
	 */
	public function test_calculate_cogs_value_core_recalculates_from_product() {
		$this->enable_cogs_feature();

		// Create a line item with 3 units of a product with COGS = 10.

		$this->product->set_cogs_value( 10.00 );
		$this->product->save();

		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_quantity( 3 );
		$item->set_order_id( $this->order->get_id() );
		$item->save();

		$calculated_cogs = $item->calculate_cogs_value_core();
		$this->assertEquals( 30.00, $calculated_cogs );

		// Now change the product's COGS value and recalculate COGS for the line.

		$this->product->set_cogs_value( 15.00 );
		$this->product->save();

		$reloaded_item = new WC_Order_Item_Product( $item->get_id() );

		$recalculated_cogs = $reloaded_item->calculate_cogs_value_core();
		$this->assertEquals( 45.00, $recalculated_cogs );
	}

	/**
	 * @testdox calculate_cogs_value_core calculates correctly with quantity $quantity and COGS $cogs_value.
	 *
	 * @param float $cogs_value The COGS value per unit.
	 * @param int   $quantity The quantity (positive for regular items, negative for refunds).
	 * @param float $expected The expected calculated COGS value.
	 *
	 * @testWith [12.50, 5, 62.50]
	 *           [20.00, -2, -40.00]
	 */
	public function test_calculate_cogs_value_core_with_various_quantities( float $cogs_value, int $quantity, float $expected ) {
		$this->enable_cogs_feature();

		$this->product->set_cogs_value( $cogs_value );
		$this->product->save();

		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_quantity( $quantity );
		$item->set_order_id( $this->order->get_id() );
		$item->save();

		$calculated_cogs = $item->calculate_cogs_value_core();
		$this->assertEquals( $expected, $calculated_cogs );
	}

	/**
	 * @testdox calculate_cogs_value_core returns null when product no longer exists.
	 */
	public function test_calculate_cogs_value_core_returns_null_when_product_missing() {
		$this->enable_cogs_feature();

		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_quantity( 2 );
		$item->set_order_id( $this->order->get_id() );
		$item->save();

		$product_id = $this->product->get_id();
		wp_delete_post( $product_id, true );

		$reloaded_item = new WC_Order_Item_Product( $item->get_id() );

		$calculated_cogs = $reloaded_item->calculate_cogs_value_core();
		$this->assertNull( $calculated_cogs );
	}

	/**
	 * @testdox calculate_cogs_value_core returns zero when product has no COGS value.
	 */
	public function test_calculate_cogs_value_core_with_product_without_cogs() {
		$this->enable_cogs_feature();

		$product_without_cogs = WC_Helper_Product::create_simple_product();

		$item = new WC_Order_Item_Product();
		$item->set_product( $product_without_cogs );
		$item->set_quantity( 3 );

		$calculated_cogs = $item->calculate_cogs_value_core();
		$this->assertEquals( 0.0, $calculated_cogs );

		WC_Helper_Product::delete_product( $product_without_cogs->get_id() );
	}

	/**
	 * @testdox set_variation_id throws exception with variation_id in error data for invalid ID.
	 */
	public function test_set_variation_id_throws_exception_with_data_for_invalid_id() {
		$invalid_id = 999999;
		$item       = new WC_Order_Item_Product();

		try {
			$item->set_variation_id( $invalid_id );
			$this->fail( 'Setting an invalid variation ID should have thrown an exception.' );
		} catch ( WC_Data_Exception $e ) {
			$this->assertEquals( 'order_item_product_invalid_variation_id', $e->getErrorCode() );
			$error_data = $e->getErrorData();
			$this->assertEquals( 400, $error_data['status'] );
			$this->assertArrayHasKey( 'variation_id', $error_data );
			$this->assertEquals( $invalid_id, $error_data['variation_id'] );
		}
	}

	/**
	 * @testdox set_taxes handles proper array format correctly.
	 */
	public function test_set_taxes_with_valid_array_format() {
		$item = new WC_Order_Item_Product();

		// Valid tax data format: arrays keyed by tax rate ID.
		$valid_tax_data = array(
			'total'    => array(
				1 => '24.00',
				2 => '12.00',
			),
			'subtotal' => array(
				1 => '24.00',
				2 => '12.00',
			),
		);

		$item->set_taxes( $valid_tax_data );
		$taxes = $item->get_taxes();

		$this->assertIsArray( $taxes );
		$this->assertArrayHasKey( 'total', $taxes );
		$this->assertArrayHasKey( 'subtotal', $taxes );
		$this->assertEquals( '24.00', $taxes['total'][1] );
		$this->assertEquals( '12.00', $taxes['total'][2] );
	}

	/**
	 * @testdox set_taxes handles serialized array format correctly.
	 */
	public function test_set_taxes_with_serialized_array_format() {
		$item = new WC_Order_Item_Product();

		// Serialized tax data (as it would be stored in database).
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Testing legacy serialized data format.
		$serialized_tax_data = serialize(
			array(
				'total'    => array( 1 => '24.00' ),
				'subtotal' => array( 1 => '24.00' ),
			)
		);

		$item->set_taxes( $serialized_tax_data );
		$taxes = $item->get_taxes();

		$this->assertIsArray( $taxes );
		$this->assertEquals( '24.00', $taxes['total'][1] );
	}

	/**
	 * @testdox set_taxes handles legacy float values for total/subtotal without fatal error.
	 *
	 * This test reproduces the issue from order #20924 (June 2021) where old orders
	 * may have tax data stored as floats instead of arrays, causing:
	 * "TypeError: array_map(): Argument #2 ($array) must be of type array, float given"
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/60233
	 */
	public function test_set_taxes_with_legacy_float_values_does_not_throw_error() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// Legacy/corrupted tax data: floats instead of arrays.
		// This format may exist in old orders due to data corruption or legacy data formats.
		$legacy_tax_data = array(
			'total'    => 24.00,    // Should be array( rate_id => amount ).
			'subtotal' => 24.00,    // Should be array( rate_id => amount ).
		);

		// This should NOT throw a TypeError.
		$item->set_taxes( $legacy_tax_data );

		// Taxes should be converted to arrays and values preserved.
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertIsArray( $taxes['subtotal'] );
		$this->assertCount( 1, $taxes['total'] );
		$this->assertCount( 1, $taxes['subtotal'] );
		// The tax value should be preserved (converted from float to array).
		// wc_format_decimal() may strip trailing zeros, so we compare as floats.
		// Use reset() to get first value regardless of key (rate_id may be inferred from order context).
		$this->assertEquals( 24.00, (float) reset( $taxes['total'] ) );
		$this->assertEquals( 24.00, (float) reset( $taxes['subtotal'] ) );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes handles serialized legacy float values without fatal error.
	 *
	 * Simulates the exact scenario from the production error where _line_tax_data
	 * metadata contains serialized floats instead of arrays.
	 */
	public function test_set_taxes_with_serialized_legacy_float_values_does_not_throw_error() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// Serialized legacy data with floats (as stored in wp_woocommerce_order_itemmeta).
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Testing legacy serialized data format.
		$serialized_legacy_data = serialize(
			array(
				'total'    => 144.00,
				'subtotal' => 144.00,
			)
		);

		// This should NOT throw a TypeError.
		$item->set_taxes( $serialized_legacy_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertIsArray( $taxes['subtotal'] );
		$this->assertCount( 1, $taxes['total'] );
		$this->assertCount( 1, $taxes['subtotal'] );
		// The tax value should be preserved (converted from float to array).
		// wc_format_decimal() may strip trailing zeros, so we compare as floats.
		// Use reset() to get first value regardless of key (rate_id may be inferred from order context).
		$this->assertEquals( 144.00, (float) reset( $taxes['total'] ) );
		$this->assertEquals( 144.00, (float) reset( $taxes['subtotal'] ) );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes handles mixed format (one array, one float) without fatal error.
	 */
	public function test_set_taxes_with_mixed_array_and_float_does_not_throw_error() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// Mixed format: subtotal is array, total is float.
		$mixed_tax_data = array(
			'total'    => 24.00,                        // Float.
			'subtotal' => array( 1 => '24.00' ),        // Array.
		);

		// This should NOT throw a TypeError.
		$item->set_taxes( $mixed_tax_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertIsArray( $taxes['subtotal'] );
		$this->assertCount( 1, $taxes['total'] );
		$this->assertCount( 1, $taxes['subtotal'] );
		// Float total converted to array, array subtotal preserves key.
		// wc_format_decimal() may strip trailing zeros, so we compare as floats.
		// Use reset() to get first value regardless of key (rate_id may be inferred from order context).
		$this->assertEquals( 24.00, (float) reset( $taxes['total'] ) );
		// Subtotal was already an array with key 1, so it should preserve that key.
		$this->assertEquals( 24.00, (float) $taxes['subtotal'][1] );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes handles empty/null values gracefully.
	 */
	public function test_set_taxes_with_empty_values() {
		$item = new WC_Order_Item_Product();

		// Empty tax data.
		$item->set_taxes( array() );
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertEmpty( $taxes['total'] );
		$this->assertEmpty( $taxes['subtotal'] );

		// Null value.
		$item->set_taxes( null );
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );

		// False value.
		$item->set_taxes( false );
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
	}

	/**
	 * @testdox set_taxes handles string values for total/subtotal without fatal error.
	 */
	public function test_set_taxes_with_string_values_does_not_throw_error() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// String values instead of arrays.
		$string_tax_data = array(
			'total'    => '24.00',
			'subtotal' => '24.00',
		);

		// This should NOT throw a TypeError.
		$item->set_taxes( $string_tax_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertIsArray( $taxes['subtotal'] );
		$this->assertCount( 1, $taxes['total'] );
		$this->assertCount( 1, $taxes['subtotal'] );
		// String values converted to arrays and preserved.
		// wc_format_decimal() may strip trailing zeros, so we compare as floats.
		// Use reset() to get first value regardless of key (rate_id may be inferred from order context).
		$this->assertEquals( 24.00, (float) reset( $taxes['total'] ) );
		$this->assertEquals( 24.00, (float) reset( $taxes['subtotal'] ) );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes infers tax rate ID from order context when handling legacy data.
	 */
	public function test_set_taxes_with_legacy_data_infers_rate_id_from_order() {
		// Create a real order with a tax item.
		$order = WC_Helper_Order::create_order();
		$order->save();

		// Add a tax item to the order to provide context.
		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_rate_id( 42 );
		$tax_item->set_name( 'Test Tax' );
		$tax_item->set_tax_total( 10 );
		$order->add_item( $tax_item );
		$order->save();

		// Create a product item associated with this order.
		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// Legacy tax data as float.
		$legacy_tax_data = array(
			'total'    => 24.00,
			'subtotal' => 24.00,
		);

		$item->set_taxes( $legacy_tax_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );

		// The rate_id should be inferred from the order's tax item.
		// Key should be 42 (the rate_id from the tax item we added).
		$this->assertArrayHasKey( 42, $taxes['total'] );
		$this->assertEquals( 24.00, (float) $taxes['total'][42] );

		// Clean up.
		$order->delete( true );
	}

	/**
	 * @testdox set_taxes uses rate_id 0 when order is null or false for legacy data.
	 */
	public function test_set_taxes_with_legacy_data_uses_rate_id_zero_when_order_is_null() {
		// Create an item NOT associated with any order (get_order() will return false).
		$item = new WC_Order_Item_Product();

		// Legacy tax data as float.
		$legacy_tax_data = array(
			'total'    => 24.00,
			'subtotal' => 24.00,
		);

		// This should NOT throw an error even though order is null/false.
		$item->set_taxes( $legacy_tax_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertIsArray( $taxes['subtotal'] );

		// Without order context, the rate_id should default to 0.
		$this->assertArrayHasKey( 0, $taxes['total'] );
		$this->assertArrayHasKey( 0, $taxes['subtotal'] );
		$this->assertEquals( 24.00, (float) $taxes['total'][0] );
		$this->assertEquals( 24.00, (float) $taxes['subtotal'][0] );
	}

	/**
	 * @testdox set_taxes filter allows plugins to customize legacy tax conversion.
	 */
	public function test_set_taxes_legacy_conversion_filter() {
		// Create an order - the filter is only called when an order context exists.
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// Add a filter to customize the conversion.
		$filter_callback = function ( $converted, $value ) {
			// Custom rate ID mapping - we only need $value to create our custom conversion.
			unset( $converted );
			return array( 999 => $value );
		};
		add_filter( 'woocommerce_order_item_legacy_tax_conversion', $filter_callback, 10, 2 );

		// Legacy tax data as float.
		$legacy_tax_data = array(
			'total'    => 50.00,
			'subtotal' => 50.00,
		);

		$item->set_taxes( $legacy_tax_data );

		$taxes = $item->get_taxes();

		// The filter should have used rate ID 999.
		$this->assertArrayHasKey( 999, $taxes['total'] );
		$this->assertEquals( 50.00, (float) $taxes['total'][999] );

		// Clean up filter.
		remove_filter( 'woocommerce_order_item_legacy_tax_conversion', $filter_callback );

		// Clean up order.
		$order->delete( true );
	}

	/**
	 * @testdox Should reset variation_id to 0 when set_product() switches the item to a non-variation product.
	 */
	public function test_set_product_resets_variation_id_when_switching_to_simple_product(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Dummy Variable Product' );
		$parent->save();

		$variation = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION SKU ' . wp_generate_uuid4(),
			10,
			array()
		);

		$item = new WC_Order_Item_Product();
		$item->set_product( $variation );

		$this->assertSame( $variation->get_id(), $item->get_variation_id(), 'Precondition: the item should carry the variation ID before switching.' );

		$item->set_product( $this->product );

		$this->assertSame( 0, $item->get_variation_id(), 'variation_id should be reset to 0 when switching to a non-variation product.' );
		$this->assertSame( $this->product->get_id(), $item->get_product_id(), 'product_id should point at the newly set product.' );
		$this->assertSame( $this->product->get_id(), $item->get_product()->get_id(), 'get_product() should return the newly set product, not the stale variation.' );
	}

	/**
	 * @testdox Should update variation_id when set_product() switches the item between two variations.
	 */
	public function test_set_product_updates_variation_id_when_switching_between_variations(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Dummy Variable Product' );
		$parent->save();

		$variation_a = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION A SKU ' . wp_generate_uuid4(),
			10,
			array()
		);
		$variation_b = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION B SKU ' . wp_generate_uuid4(),
			15,
			array()
		);

		$item = new WC_Order_Item_Product();
		$item->set_product( $variation_a );
		$item->set_product( $variation_b );

		$this->assertSame( $variation_b->get_id(), $item->get_variation_id(), 'variation_id should track the most recently set variation.' );
		$this->assertSame( $parent->get_id(), $item->get_product_id(), 'product_id should remain the shared parent.' );
	}

	/**
	 * @testdox Should clear variation_id when set_product() is given the variable parent of the item's own current variation.
	 */
	public function test_set_product_clears_variation_id_when_switched_to_own_variable_parent(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'T-Shirt' );
		$parent->save();

		$variation = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION SKU ' . wp_generate_uuid4(),
			10,
			array()
		);

		$item = new WC_Order_Item_Product();
		$item->set_product( $variation );

		$this->assertSame( $variation->get_id(), $item->get_variation_id(), 'Precondition: the item should carry the variation ID before switching to the parent.' );

		$this->assertFalse( $parent->is_type( 'variation' ), 'Precondition: a WC_Product_Variable is not itself a variation.' );

		$item->set_product( $parent );

		$this->assertSame( 0, $item->get_variation_id(), 'A variable parent is not itself a sellable line item, so setting it deliberately clears variation_id rather than preserving the previously selected variation.' );
		$this->assertSame( $parent->get_id(), $item->get_product_id(), 'product_id should point at the variable parent.' );
	}

	/**
	 * @testdox Should set product_id and variation_id when set_product() switches the item from a simple product to a variation.
	 */
	public function test_set_product_sets_variation_id_when_switching_from_simple_product_to_variation(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Dummy Variable Product' );
		$parent->save();

		$variation = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION SKU ' . wp_generate_uuid4(),
			10,
			array()
		);

		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_product( $variation );

		$this->assertSame( $parent->get_id(), $item->get_product_id(), 'product_id should point at the variation\'s parent when switching from a simple product.' );
		$this->assertSame( $variation->get_id(), $item->get_variation_id(), 'variation_id should be set to the variation ID when switching from a simple product.' );
	}

	/**
	 * @testdox Should leave stale variation attribute meta in place when set_product() switches to a simple product (documents the tradeoff tracked in #66733).
	 */
	public function test_set_product_leaves_stale_variation_attribute_meta_when_switching_to_simple_product(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Dummy Variable Product' );
		$parent->save();

		$variation = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION SKU ' . wp_generate_uuid4(),
			10,
			array( 'color' => 'blue' )
		);

		$item = new WC_Order_Item_Product();
		$item->set_product( $variation );

		$this->assertSame( 'blue', $item->get_meta( 'color' ), 'Precondition: set_variation() writes the variation attribute as display meta with the attribute_ prefix stripped.' );

		$item->set_product( $this->product );

		$this->assertSame( $this->product->get_id(), $item->get_product()->get_id(), 'get_product() should resolve to the simple product once variation_id is cleared.' );
		$this->assertSame( 'blue', $item->get_meta( 'color' ), 'Accepted behavior: the stale "color" attribute meta survives the switch because clearing it blindly could delete a merchant\'s own custom meta. Removing it is tracked in #66733.' );
	}

	/**
	 * @testdox A line keeps the tax status it was added with when the product's status changes later.
	 */
	public function test_new_line_keeps_tax_status_after_product_changes(): void {
		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::TAXABLE, '' );
		$order   = wc_create_order();
		$order->add_product( $product, 1 );
		$order = $this->save_and_reload( $order, OrderStatus::PENDING );

		$product->set_tax_status( ProductTaxStatus::NONE );
		$product->save();
		$order->calculate_totals( true );

		$item = $this->get_line_for_product( $order, $product );
		$this->assertSame( ProductTaxStatus::TAXABLE, $item->get_tax_status(), 'The line should keep the status the product had when it was added.' );
		$this->assertSame( array( $rates['standard'] => '20' ), $item->get_taxes()['total'], 'The line should still be taxed at the standard rate.' );
	}

	/**
	 * @testdox set_product() records the product's tax status, and the data store saves and reads it.
	 */
	public function test_set_product_records_tax_status(): void {
		$product = $this->create_taxed_product( ProductTaxStatus::SHIPPING, '' );
		$item    = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->save();

		$this->assertSame( ProductTaxStatus::SHIPPING, get_metadata( 'order_item', $item->get_id(), '_tax_status', true ), 'The status should be saved in the _tax_status meta.' );

		$product->set_tax_status( ProductTaxStatus::TAXABLE );
		$product->save();

		$reloaded = new WC_Order_Item_Product( $item->get_id() );
		$this->assertSame( ProductTaxStatus::SHIPPING, $reloaded->get_tax_status(), 'The saved status should be read back instead of the product status.' );
		$this->assertNotContains( '_tax_status', array_map( fn( $meta ) => $meta->key, $reloaded->get_meta_data() ), 'The _tax_status meta should be internal.' );
	}

	/**
	 * @testdox A new line keeps its tax status when its product is deleted.
	 */
	public function test_new_line_keeps_tax_status_after_product_is_deleted(): void {
		$this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::NONE, '' );
		$order   = wc_create_order();
		$order->add_product( $product, 1 );
		$order   = $this->save_and_reload( $order, OrderStatus::PENDING );
		$item_id = $this->get_line_for_product( $order, $product )->get_id();

		$product->delete( true );
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals( true );

		$item = $order->get_item( $item_id );
		$this->assertSame( ProductTaxStatus::NONE, $item->get_tax_status(), 'The line should keep the status the product had when it was added.' );
		$this->assertSame( array(), $item->get_taxes()['total'], 'The line should still have no tax.' );
	}

	/**
	 * @testdox On a paid order where only shipping was taxed, an older untaxed line stays untaxed and shipping keeps its tax.
	 */
	public function test_paid_order_older_untaxed_line_keeps_shipping_tax(): void {
		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::NONE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$this->add_shipping_line( $order, 5, array( $rates['standard'] => '1' ) );
		$order = $this->save_and_reload( $order, OrderStatus::PROCESSING );

		$product->set_tax_status( ProductTaxStatus::TAXABLE );
		$product->save();
		$order->calculate_totals( true );

		$item = $this->get_line_for_product( $order, $product );
		$this->assertSame( ProductTaxStatus::SHIPPING, $item->get_tax_status(), 'The line should be read as "Shipping only" so the shipping tax is kept.' );
		$this->assertSame( array(), $item->get_taxes()['total'], 'The line should still have no tax rate.' );
		$this->assertEquals( 0, $item->get_total_tax(), 'The line should still have no tax.' );
		$this->assertEquals( 1, $order->get_shipping_tax(), 'The shipping tax should be kept.' );
		$this->assertFalse( metadata_exists( 'order_item', $item->get_id(), '_tax_status' ), 'Nothing should be stored for an older line.' );
	}

	/**
	 * @testdox On a paid order, an older untaxed line next to a taxed line stays untaxed and shipping tax is unchanged.
	 */
	public function test_paid_order_older_untaxed_line_next_to_taxed_line(): void {
		$rates          = $this->enable_taxes();
		$taxed_product  = $this->create_taxed_product( ProductTaxStatus::TAXABLE, '' );
		$exempt_product = $this->create_taxed_product( ProductTaxStatus::NONE, '' );
		$order          = wc_create_order();
		$this->add_older_line( $order, $taxed_product, array( $rates['standard'] => '20' ) );
		$this->add_older_line( $order, $exempt_product, array() );
		$this->add_shipping_line( $order, 10, array( $rates['standard'] => '2' ) );
		$order = $this->save_and_reload( $order, OrderStatus::PROCESSING );

		$exempt_product->set_tax_status( ProductTaxStatus::TAXABLE );
		$exempt_product->save();
		$order->calculate_totals( true );

		$exempt_item = $this->get_line_for_product( $order, $exempt_product );
		$this->assertSame( ProductTaxStatus::NONE, $exempt_item->get_tax_status(), 'The untaxed line should be read as "no tax charged".' );
		$this->assertSame( array(), $exempt_item->get_taxes()['total'], 'The untaxed line should still have no tax rate.' );
		$this->assertSame( array( $rates['standard'] => '20' ), $this->get_line_for_product( $order, $taxed_product )->get_taxes()['total'], 'The taxed line should keep its tax.' );
		$this->assertEquals( 2, $order->get_shipping_tax(), 'The shipping tax should be unchanged.' );
	}

	/**
	 * @testdox On a paid order with several older untaxed lines, shipping keeps its tax.
	 */
	public function test_paid_order_several_older_untaxed_lines_keep_shipping_tax(): void {
		$rates    = $this->enable_taxes();
		$products = array(
			$this->create_taxed_product( ProductTaxStatus::NONE, '' ),
			$this->create_taxed_product( ProductTaxStatus::SHIPPING, '' ),
		);
		$order    = wc_create_order();
		foreach ( $products as $product ) {
			$this->add_older_line( $order, $product, array() );
		}
		$this->add_shipping_line( $order, 10, array( $rates['standard'] => '2' ) );
		$order = $this->save_and_reload( $order, OrderStatus::COMPLETED );

		foreach ( $products as $product ) {
			$product->set_tax_status( ProductTaxStatus::TAXABLE );
			$product->save();
		}
		$order->calculate_totals( true );

		foreach ( $products as $product ) {
			$this->assertSame( array(), $this->get_line_for_product( $order, $product )->get_taxes()['total'], 'Each untaxed line should still have no tax rate.' );
		}
		$this->assertEquals( 2, $order->get_shipping_tax(), 'The shipping tax should be unchanged.' );
	}

	/**
	 * @testdox On a paid order, an older line with a 0% rate keeps that rate.
	 */
	public function test_paid_order_older_line_keeps_zero_rate(): void {
		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::TAXABLE, 'zero-rate' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array( $rates['zero'] => '0' ) );
		$order = $this->save_and_reload( $order, OrderStatus::PROCESSING );

		$product->set_tax_status( ProductTaxStatus::NONE );
		$product->save();
		$order->calculate_totals( true );

		$item = $this->get_line_for_product( $order, $product );
		$this->assertSame( ProductTaxStatus::TAXABLE, $item->get_tax_status(), 'A line with a rate should be taxable.' );
		$this->assertSame( array( $rates['zero'] => '0' ), $item->get_taxes()['total'], 'The 0% rate should stay on the line.' );
	}

	/**
	 * @testdox On a paid order, an older untaxed line stays untaxed when the admin order screen saves the items before recalculating.
	 */
	public function test_paid_order_older_untaxed_line_stays_untaxed_after_admin_items_save(): void {
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::SHIPPING, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$this->add_shipping_line( $order, 5, array( $rates['standard'] => '1' ) );
		$order       = $this->save_and_reload( $order, OrderStatus::PROCESSING );
		$item_id     = $this->get_line_for_product( $order, $product )->get_id();
		$shipping_id = current( $order->get_shipping_methods() )->get_id();

		// The screen has one tax input per rate of the order on every row, so the line posts an empty amount for the shipping rate.
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'        => array( $item_id ),
				'order_item_name'      => array( $item_id => $product->get_name() ),
				'order_item_qty'       => array( $item_id => '1' ),
				'order_item_tax_class' => array( $item_id => '' ),
				'line_total'           => array( $item_id => '100' ),
				'line_subtotal'        => array( $item_id => '100' ),
				'line_tax'             => array( $item_id => array( $rates['standard'] => '' ) ),
				'line_subtotal_tax'    => array( $item_id => array( $rates['standard'] => '' ) ),
				'shipping_method_id'   => array( $shipping_id ),
				'shipping_method'      => array( $shipping_id => 'flat_rate' ),
				'shipping_cost'        => array( $shipping_id => '5' ),
				'shipping_taxes'       => array( $shipping_id => array( $rates['standard'] => '1' ) ),
			)
		);

		$order = wc_get_order( $order->get_id() );
		$item  = $this->get_line_for_product( $order, $product );
		$this->assertSame( array( $rates['standard'] => '' ), $item->get_taxes()['total'], 'Precondition: the save stores the empty amount under the shipping rate.' );

		$order->calculate_taxes();
		$order->calculate_totals( false );

		$item = $this->get_line_for_product( $order, $product );
		$this->assertSame( ProductTaxStatus::SHIPPING, $item->get_tax_status(), 'A rate with an empty amount should not make the line taxable.' );
		$this->assertEquals( 0, $item->get_total_tax(), 'The line should still have no tax.' );
		$this->assertEquals( 1, $order->get_shipping_tax(), 'The shipping tax should be kept.' );
	}

	/**
	 * @testdox On an unpaid order, an older line follows the product's tax status on every recalculation.
	 */
	public function test_unpaid_order_older_line_follows_product_on_every_recalculation(): void {
		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::NONE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$order = $this->save_and_reload( $order, OrderStatus::PENDING );

		$product->set_tax_status( ProductTaxStatus::TAXABLE );
		$product->save();
		$order->calculate_totals( true );
		$order = $this->save_and_reload( $order, OrderStatus::PENDING );

		$this->assertSame( array( $rates['standard'] => '20' ), $this->get_line_for_product( $order, $product )->get_taxes()['total'], 'The first recalculation should tax the line like the product.' );

		$product->set_tax_status( ProductTaxStatus::NONE );
		$product->save();
		$order->calculate_totals( true );

		$item = $this->get_line_for_product( $order, $product );
		$this->assertSame( array(), $item->get_taxes()['total'], 'The second recalculation should follow the product again.' );
		$this->assertFalse( metadata_exists( 'order_item', $item->get_id(), '_tax_status' ), 'Nothing should be stored for an older line while the order is unpaid.' );
	}

	/**
	 * @testdox On a paid order, shipping keeps the rate of the class it was charged in when a line in another class has a rate.
	 */
	public function test_paid_order_shipping_keeps_tax_class_of_untaxed_line(): void {
		$rates           = $this->enable_taxes();
		$reduced_product = $this->create_taxed_product( ProductTaxStatus::TAXABLE, 'reduced-rate' );
		$shipping_only   = $this->create_taxed_product( ProductTaxStatus::SHIPPING, '' );
		$order           = wc_create_order();
		$this->add_older_line( $order, $reduced_product, array( $rates['reduced'] => '5' ) );
		$this->add_older_line( $order, $shipping_only, array() );
		$this->add_shipping_line( $order, 10, array( $rates['standard'] => '2' ) );
		$order = $this->save_and_reload( $order, OrderStatus::PROCESSING );

		$order->calculate_totals( true );

		$this->assertSame( ProductTaxStatus::SHIPPING, $this->get_line_for_product( $order, $shipping_only )->get_tax_status(), 'The untaxed standard line should be read as "Shipping only".' );
		$this->assertEquals( 2, $order->get_shipping_tax(), 'Shipping should stay taxed at the standard rate, not the reduced one.' );
		$this->assertSame( array( $rates['reduced'] => '5' ), $this->get_line_for_product( $order, $reduced_product )->get_taxes()['total'], 'The reduced line should keep its tax.' );
	}

	/**
	 * @testdox On a paid order, an older untaxed line is "no tax charged" when shipping was taxed in another class.
	 */
	public function test_paid_order_untaxed_line_is_none_when_shipping_taxed_in_other_class(): void {
		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::TAXABLE, 'reduced-rate' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$this->add_shipping_line( $order, 10, array( $rates['standard'] => '2' ) );
		$order = $this->save_and_reload( $order, OrderStatus::PROCESSING );

		$this->assertSame( ProductTaxStatus::NONE, $this->get_line_for_product( $order, $product )->get_tax_status() );
	}

	/**
	 * @testdox On a paid order, a shipping rate deleted since the sale counts as the untaxed line's class.
	 */
	public function test_paid_order_deleted_shipping_rate_counts_as_line_class(): void {
		$this->enable_taxes();
		$deleted_rate_id = WC_Tax::_insert_tax_rate( $this->get_tax_rate_args( '10.0000', '' ) );
		WC_Tax::_delete_tax_rate( $deleted_rate_id );

		$product = $this->create_taxed_product( ProductTaxStatus::NONE, 'reduced-rate' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$this->add_shipping_line( $order, 10, array( $deleted_rate_id => '1' ) );
		$order = $this->save_and_reload( $order, OrderStatus::PROCESSING );

		$this->assertSame( ProductTaxStatus::SHIPPING, $this->get_line_for_product( $order, $product )->get_tax_status() );
	}

	/**
	 * @testdox On a paid order, an older line without tax is "no tax charged" when shipping has no tax either.
	 */
	public function test_paid_order_untaxed_line_without_shipping_tax_is_none(): void {
		$this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::TAXABLE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$this->add_shipping_line( $order, 10, array() );
		$order = $this->save_and_reload( $order, OrderStatus::PROCESSING );

		$order->calculate_totals( true );

		$item = $this->get_line_for_product( $order, $product );
		$this->assertSame( ProductTaxStatus::NONE, $item->get_tax_status(), 'The line should be read as "no tax charged".' );
		$this->assertSame( array(), $item->get_taxes()['total'], 'The line should still have no tax rate.' );
	}

	/**
	 * @testdox On a paid order, an older line with a tax amount stays taxed after its product stops being taxable.
	 */
	public function test_paid_order_older_line_with_tax_amount_stays_taxed(): void {
		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::TAXABLE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array( $rates['standard'] => '20' ) );
		$order = $this->save_and_reload( $order, OrderStatus::PROCESSING );

		$product->set_tax_status( ProductTaxStatus::NONE );
		$product->save();
		$order->calculate_totals( true );

		$item = $this->get_line_for_product( $order, $product );
		$this->assertSame( ProductTaxStatus::TAXABLE, $item->get_tax_status(), 'A line with a tax amount should be taxable.' );
		$this->assertSame( array( $rates['standard'] => '20' ), $item->get_taxes()['total'], 'The line should keep its tax.' );
	}

	/**
	 * @testdox On a paid order, an older line taxed before a full discount is taxable.
	 */
	public function test_paid_order_older_line_taxed_before_full_discount_is_taxable(): void {
		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::NONE, '' );
		$order   = wc_create_order();
		$item    = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_tax_status( '' );
		$item->set_subtotal( 100 );
		$item->set_total( 0 );
		$item->set_taxes(
			array(
				'total'    => array( $rates['standard'] => '0' ),
				'subtotal' => array( $rates['standard'] => '20' ),
			)
		);
		$order->add_item( $item );
		$order = $this->save_and_reload( $order, OrderStatus::PROCESSING );

		$this->assertSame( ProductTaxStatus::TAXABLE, $this->get_line_for_product( $order, $product )->get_tax_status() );
	}

	/**
	 * @testdox On a paid order, an older untaxed line is "Shipping only" when only a later shipping line was taxed.
	 */
	public function test_paid_order_older_untaxed_line_with_only_a_later_shipping_line_taxed(): void {
		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::TAXABLE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$this->add_shipping_line( $order, 5, array() );
		$this->add_shipping_line( $order, 10, array( $rates['standard'] => '2' ) );
		$order = $this->save_and_reload( $order, OrderStatus::PROCESSING );

		$this->assertSame( ProductTaxStatus::SHIPPING, $this->get_line_for_product( $order, $product )->get_tax_status() );
	}

	/**
	 * @testdox On a paid order, an older line does not change when its product is deleted.
	 */
	public function test_paid_order_older_line_does_not_change_when_product_is_deleted(): void {
		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::NONE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$this->add_shipping_line( $order, 5, array( $rates['standard'] => '1' ) );
		$order   = $this->save_and_reload( $order, OrderStatus::PROCESSING );
		$item_id = $this->get_line_for_product( $order, $product )->get_id();

		$product->delete( true );
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals( true );

		$item = $order->get_item( $item_id );
		$this->assertSame( ProductTaxStatus::SHIPPING, $item->get_tax_status(), 'The line should still be read from what the order charged.' );
		$this->assertEquals( 0, $item->get_total_tax(), 'The line should still have no tax.' );
		$this->assertEquals( 1, $order->get_shipping_tax(), 'The shipping tax should be kept.' );
		$this->assertFalse( metadata_exists( 'order_item', $item_id, '_tax_status' ), 'Nothing should be stored for an older line.' );
	}

	/**
	 * @testdox An order with a paid status and no paid date counts as paid for an older line.
	 */
	public function test_order_paid_by_status_alone_counts_as_paid(): void {
		$this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::TAXABLE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$order = $this->pay_order_by_status_alone( $order, OrderStatus::PROCESSING );

		$this->assertSame( ProductTaxStatus::NONE, $this->get_line_for_product( $order, $product )->get_tax_status(), 'The line should be read from the order, not from its taxable product.' );
	}

	/**
	 * @testdox An order refunded after it was paid still counts as paid for an older line.
	 */
	public function test_order_refunded_after_payment_counts_as_paid(): void {
		$this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::TAXABLE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$order = $this->pay_order_then_set_status( $order, OrderStatus::REFUNDED );

		$this->assertSame( ProductTaxStatus::NONE, $this->get_line_for_product( $order, $product )->get_tax_status(), 'The line should be read from the order, not from its taxable product.' );
	}

	/**
	 * @testdox On an unpaid order, an older line with a tax amount follows its product.
	 */
	public function test_unpaid_order_older_line_with_tax_amount_follows_product(): void {
		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::NONE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array( $rates['standard'] => '20' ) );
		$order = $this->save_and_reload( $order, OrderStatus::PENDING );

		$this->assertSame( ProductTaxStatus::NONE, $this->get_line_for_product( $order, $product )->get_tax_status() );
	}

	/**
	 * @testdox On an on-hold order that was never paid, an older line follows its product.
	 */
	public function test_on_hold_order_older_line_follows_product(): void {
		$this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::NONE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$order = $this->save_and_reload( $order, OrderStatus::ON_HOLD );

		$product->set_tax_status( ProductTaxStatus::SHIPPING );
		$product->save();

		$this->assertSame( ProductTaxStatus::SHIPPING, $this->get_line_for_product( wc_get_order( $order->get_id() ), $product )->get_tax_status() );
	}

	/**
	 * @testdox On an unpaid order, an older line is taxable when its product is deleted.
	 */
	public function test_unpaid_order_older_line_is_taxable_when_product_is_deleted(): void {
		$this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::NONE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$order   = $this->save_and_reload( $order, OrderStatus::PENDING );
		$item_id = $this->get_line_for_product( $order, $product )->get_id();

		$product->delete( true );

		$this->assertSame( ProductTaxStatus::TAXABLE, wc_get_order( $order->get_id() )->get_item( $item_id )->get_tax_status(), 'A line whose product is gone should be taxable, as before the status was stored.' );
	}

	/**
	 * @testdox An older line taxed while its order was unpaid stays taxable when the order is paid in the same request.
	 */
	public function test_older_line_taxed_while_unpaid_stays_taxable_once_paid(): void {
		$rates   = $this->enable_taxes();
		$product = $this->create_taxed_product( ProductTaxStatus::TAXABLE, '' );
		$order   = wc_create_order();
		$this->add_older_line( $order, $product, array() );
		$order = $this->save_and_reload( $order, OrderStatus::PENDING );
		$line  = $this->get_line_for_product( $order, $product );
		$this->assertSame( ProductTaxStatus::TAXABLE, $line->get_tax_status(), 'Precondition: the line follows its taxable product.' );

		// A recalculation taxes the line, the order is paid, and the product stops being taxable.
		$line->set_taxes(
			array(
				'total'    => array( $rates['standard'] => '20' ),
				'subtotal' => array( $rates['standard'] => '20' ),
			)
		);
		$order->set_status( OrderStatus::PROCESSING );
		$product->set_tax_status( ProductTaxStatus::NONE );
		$product->save();

		$this->assertSame( ProductTaxStatus::TAXABLE, $line->get_tax_status() );
	}

	/**
	 * Give the order a paid status and no paid date.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status A paid order status.
	 * @return WC_Order
	 */
	private function pay_order_by_status_alone( WC_Order $order, string $status ): WC_Order {
		$order = $this->save_and_reload( $order, $status );
		$order->set_date_paid( null );
		$order->save();

		$order = wc_get_order( $order->get_id() );
		$this->assertNull( $order->get_date_paid(), 'Precondition: the order is paid by its status alone.' );

		return $order;
	}

	/**
	 * Pay the order, then give it a status that is not a paid one.
	 *
	 * @param WC_Order $order        Order.
	 * @param string   $later_status The status the order takes after it was paid.
	 * @return WC_Order
	 */
	private function pay_order_then_set_status( WC_Order $order, string $later_status ): WC_Order {
		$order = $this->save_and_reload( $order, OrderStatus::PROCESSING );
		$order->set_status( $later_status );
		$order->save();

		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->is_paid(), 'Precondition: the order no longer has a paid status.' );
		$this->assertNotNull( $order->get_date_paid(), 'Precondition: the order keeps its paid date.' );

		return $order;
	}

	/**
	 * Turn taxes on and add a standard 20%, a reduced 5% and a 0% rate, all applying to shipping.
	 *
	 * @return array<string, int> Rate IDs keyed by standard, reduced and zero.
	 */
	private function enable_taxes(): array {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'base' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		update_option( 'woocommerce_prices_include_tax', 'no' );

		$tax_classes = array(
			'reduced-rate' => 'Reduced rate',
			'zero-rate'    => 'Zero rate',
		);
		foreach ( $tax_classes as $slug => $name ) {
			if ( ! in_array( $slug, WC_Tax::get_tax_class_slugs(), true ) ) {
				WC_Tax::create_tax_class( $name, $slug );
			}
		}

		return array(
			'standard' => WC_Tax::_insert_tax_rate( $this->get_tax_rate_args( '20.0000', '' ) ),
			'reduced'  => WC_Tax::_insert_tax_rate( $this->get_tax_rate_args( '5.0000', 'reduced-rate' ) ),
			'zero'     => WC_Tax::_insert_tax_rate( $this->get_tax_rate_args( '0.0000', 'zero-rate' ) ),
		);
	}

	/**
	 * Arguments for a tax rate that applies everywhere and to shipping.
	 *
	 * @param string $rate      Rate percent.
	 * @param string $tax_class Tax class slug.
	 * @return array
	 */
	private function get_tax_rate_args( string $rate, string $tax_class ): array {
		return array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => $rate,
			'tax_rate_name'     => 'Tax',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => $tax_class,
		);
	}

	/**
	 * Create a product priced 100 with the given tax status and class.
	 *
	 * @param string $tax_status Tax status.
	 * @param string $tax_class  Tax class slug.
	 * @return WC_Product_Simple
	 */
	private function create_taxed_product( string $tax_status, string $tax_class ): WC_Product_Simple {
		return WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 100,
				'tax_status'    => $tax_status,
				'tax_class'     => $tax_class,
			)
		);
	}

	/**
	 * Add a line priced 100 with the given taxes and no stored tax status, as saved before the status was stored.
	 *
	 * @param WC_Order   $order   Order.
	 * @param WC_Product $product Product.
	 * @param array      $taxes   Line taxes keyed by rate ID.
	 */
	private function add_older_line( WC_Order $order, WC_Product $product, array $taxes ): void {
		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_tax_status( '' );
		$item->set_quantity( 1 );
		$item->set_subtotal( 100 );
		$item->set_total( 100 );
		$item->set_taxes(
			array(
				'total'    => $taxes,
				'subtotal' => $taxes,
			)
		);
		$order->add_item( $item );
	}

	/**
	 * Add a flat rate shipping line.
	 *
	 * @param WC_Order $order Order.
	 * @param float    $total Shipping cost.
	 * @param array    $taxes Shipping taxes keyed by rate ID.
	 */
	private function add_shipping_line( WC_Order $order, float $total, array $taxes ): void {
		$item = new WC_Order_Item_Shipping();
		$item->set_method_title( 'Flat rate' );
		$item->set_method_id( 'flat_rate' );
		$item->set_total( $total );
		$item->set_taxes( array( 'total' => $taxes ) );
		$order->add_item( $item );
	}

	/**
	 * Save the order with the given status and read it back from the database.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status Order status.
	 * @return WC_Order
	 */
	private function save_and_reload( WC_Order $order, string $status ): WC_Order {
		$order->set_status( $status );
		$order->update_taxes();
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Find the order's line for a product.
	 *
	 * @param WC_Order   $order   Order.
	 * @param WC_Product $product Product.
	 * @return WC_Order_Item_Product
	 */
	private function get_line_for_product( WC_Order $order, WC_Product $product ): WC_Order_Item_Product {
		foreach ( $order->get_items() as $item ) {
			if ( $item->get_product_id() === $product->get_id() ) {
				return $item;
			}
		}
		$this->fail( 'The order has no line for the product.' );
	}
}
