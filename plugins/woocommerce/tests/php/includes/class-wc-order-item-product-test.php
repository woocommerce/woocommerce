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
	 * @testdox set_product() records the product's tax status on the line.
	 */
	public function test_set_product_records_the_tax_status(): void {
		$this->product->set_tax_status( ProductTaxStatus::NONE );
		$this->product->save();

		$sut = new WC_Order_Item_Product();
		$sut->set_product( $this->product );

		$this->assertSame( ProductTaxStatus::NONE, $sut->get_recorded_tax_status() );
		$this->assertSame( ProductTaxStatus::NONE, $sut->get_tax_status() );
	}

	/**
	 * @testdox The recorded tax status is saved in internal item meta, out of the item's meta data and data.
	 */
	public function test_recorded_tax_status_is_stored_as_internal_meta(): void {
		$this->product->set_tax_status( ProductTaxStatus::SHIPPING );
		$this->product->save();
		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_order_id( $this->order->get_id() );
		$item->save();

		$sut = new WC_Order_Item_Product( $item->get_id() );

		$this->assertSame( ProductTaxStatus::SHIPPING, wc_get_order_item_meta( $item->get_id(), '_product_tax_status' ), 'The status is stored in the item meta table.' );
		$this->assertSame( ProductTaxStatus::SHIPPING, $sut->get_recorded_tax_status(), 'The status is read back with the item.' );
		$this->assertNotContains( '_product_tax_status', wp_list_pluck( $item->get_meta_data(), 'key' ), 'The status stays out of the meta data of the item that recorded it.' );
		$this->assertNotContains( '_product_tax_status', wp_list_pluck( $sut->get_meta_data(), 'key' ), 'The status stays out of the meta data of a loaded item.' );
		$this->assertArrayNotHasKey( 'product_tax_status', $sut->get_data(), 'The status is not part of the item data.' );
	}

	/**
	 * @testdox A line keeps the tax status it was sold with when the product's status changes or the product is deleted.
	 */
	public function test_recorded_tax_status_survives_product_change_and_deletion(): void {
		$this->product->set_tax_status( ProductTaxStatus::NONE );
		$this->product->save();
		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_order_id( $this->order->get_id() );
		$item->save();

		$this->product->set_tax_status( ProductTaxStatus::TAXABLE );
		$this->product->save();
		$this->assertSame( ProductTaxStatus::NONE, ( new WC_Order_Item_Product( $item->get_id() ) )->get_tax_status(), 'Changing the product does not change the sold line.' );

		$this->product->delete( true );
		$this->assertSame( ProductTaxStatus::NONE, ( new WC_Order_Item_Product( $item->get_id() ) )->get_tax_status(), 'Deleting the product does not make the sold line taxable.' );
	}

	/**
	 * Saves a product line with the given taxes, then removes its recorded tax status, as on a line saved before
	 * statuses were recorded.
	 *
	 * @param array $taxes Line taxes, as passed to set_taxes().
	 * @return int The order item ID.
	 */
	private function save_line_without_recorded_tax_status( array $taxes ): int {
		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_quantity( 1 );
		$item->set_taxes( $taxes );
		$item->set_order_id( $this->order->get_id() );
		$item->save();
		delete_metadata( 'order_item', $item->get_id(), '_product_tax_status' );

		return $item->get_id();
	}

	/**
	 * @testdox A line saved before statuses were recorded is taxable when it carries $carried, whatever its product says and whether or not its order is paid.
	 *
	 * @testWith ["a tax amount", {"total": {"1": "2.00"}, "subtotal": {"1": "2.00"}}]
	 *           ["tax before a full discount", {"total": {"1": "0"}, "subtotal": {"1": "2.00"}}]
	 *           ["a refunded tax amount", {"total": {"1": "-2.00"}, "subtotal": {"1": "-2.00"}}]
	 *           ["a 0% rate", {"total": {"1": "0.00"}, "subtotal": {"1": "0.00"}}]
	 *
	 * @param string $carried Description of the tax the line carries.
	 * @param array  $taxes   Line taxes at sale.
	 */
	public function test_line_without_recorded_tax_status_that_carries_tax_is_taxable( string $carried, array $taxes ): void {
		$item_id = $this->save_line_without_recorded_tax_status( $taxes );
		$this->product->set_tax_status( ProductTaxStatus::NONE );
		$this->product->save();

		$this->assertSame( ProductTaxStatus::TAXABLE, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status(), "A line with $carried does not follow the product while its order is unpaid." );

		$this->order->set_status( OrderStatus::PROCESSING );
		$this->order->save();
		$this->assertSame( ProductTaxStatus::TAXABLE, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status(), "A line with $carried does not follow the product once its order is paid." );

		$this->product->delete( true );
		$this->assertSame( ProductTaxStatus::TAXABLE, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status(), "A line with $carried does not change when its product is deleted." );
	}

	/**
	 * @testdox A line saved before statuses were recorded that carries no tax is not taxable once its order is $order_status, whatever its product says.
	 *
	 * @testWith ["processing"]
	 *           ["completed"]
	 *
	 * @param string $order_status A paid order status.
	 */
	public function test_line_without_recorded_tax_status_or_tax_is_not_taxable_once_its_order_is_paid( string $order_status ): void {
		$item_id = $this->save_line_without_recorded_tax_status( array() );
		$this->order->set_status( $order_status );
		$this->order->set_date_paid( null );
		$this->order->save();

		$this->assertNull( wc_get_order( $this->order->get_id() )->get_date_paid(), 'Precondition: the order is paid by its status alone.' );
		$this->assertSame( ProductTaxStatus::TAXABLE, $this->product->get_tax_status(), 'Precondition: the product is taxable.' );
		$this->assertSame( ProductTaxStatus::NONE, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status(), 'The line was charged no tax, and its product is not read.' );

		$this->product->delete( true );
		$this->assertSame( ProductTaxStatus::NONE, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status(), 'Deleting the product does not make the line taxable.' );
	}

	/**
	 * @testdox A line saved before statuses were recorded that carries no tax stays not taxable when its paid order becomes $later_status.
	 *
	 * @testWith ["refunded"]
	 *           ["cancelled"]
	 *
	 * @param string $later_status The status the order takes after it was paid.
	 */
	public function test_line_without_recorded_tax_status_or_tax_stays_not_taxable_after_its_order_was_paid( string $later_status ): void {
		$item_id = $this->save_line_without_recorded_tax_status( array() );
		$this->order->set_status( OrderStatus::PROCESSING );
		$this->order->save();
		$this->order->set_status( $later_status );
		$this->order->save();

		$this->assertFalse( $this->order->is_paid(), 'Precondition: the order no longer has a paid status.' );
		$this->assertNotNull( $this->order->get_date_paid(), 'Precondition: the order keeps its paid date.' );
		$this->assertSame( ProductTaxStatus::NONE, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status() );
	}

	/**
	 * @testdox A line saved before statuses were recorded that carries no tax follows its product while its order is $order_status.
	 *
	 * @testWith ["pending"]
	 *           ["on-hold"]
	 *           ["failed"]
	 *
	 * @param string $order_status An order status that is not a paid one.
	 */
	public function test_line_without_recorded_tax_status_or_tax_follows_its_product_until_its_order_is_paid( string $order_status ): void {
		$item_id = $this->save_line_without_recorded_tax_status( array() );
		$this->order->set_status( $order_status );
		$this->order->save();

		foreach ( array( ProductTaxStatus::NONE, ProductTaxStatus::SHIPPING, ProductTaxStatus::TAXABLE ) as $product_status ) {
			$this->product->set_tax_status( $product_status );
			$this->product->save();

			$this->assertSame( $product_status, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status(), "The line follows its product when the product is $product_status." );
		}

		$item = new WC_Order_Item_Product( $item_id );
		$item->get_tax_status();
		$item->save();
		$this->assertFalse( metadata_exists( 'order_item', $item_id, '_product_tax_status' ), 'Nothing is recorded while the line follows its product.' );

		$this->product->delete( true );
		$this->assertSame( ProductTaxStatus::TAXABLE, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status(), 'A line whose product is gone is taxable, as it was before statuses were recorded.' );
	}

	/**
	 * @testdox The status found for a line that carries no tax in a paid order is saved with it.
	 */
	public function test_status_found_from_a_paid_order_is_saved_with_the_line(): void {
		$item_id = $this->save_line_without_recorded_tax_status( array() );
		$this->order->set_status( OrderStatus::PROCESSING );
		$this->order->save();

		$item = new WC_Order_Item_Product( $item_id );
		$item->get_tax_status();
		$item->save();

		$this->assertSame( ProductTaxStatus::NONE, wc_get_order_item_meta( $item_id, '_product_tax_status' ) );
	}

	/**
	 * @testdox A line saved before statuses were recorded that is taxed while its order is unpaid stays taxable when the order is paid in the same request.
	 */
	public function test_line_taxed_while_its_order_was_unpaid_stays_taxable_once_the_order_is_paid(): void {
		$item_id = $this->save_line_without_recorded_tax_status( array() );
		$order   = wc_get_order( $this->order->get_id() );
		$line    = $order->get_item( $item_id );
		$this->assertInstanceOf( WC_Order_Item_Product::class, $line );
		$this->assertSame( ProductTaxStatus::TAXABLE, $line->get_tax_status(), 'Precondition: the line follows its taxable product.' );

		// A recalculation taxes the line, the order is paid, and the product stops being taxable.
		$line->set_taxes(
			array(
				'total'    => array( 1 => '2.00' ),
				'subtotal' => array( 1 => '2.00' ),
			)
		);
		$order->set_status( OrderStatus::PROCESSING );
		$this->product->set_tax_status( ProductTaxStatus::NONE );
		$this->product->save();

		$this->assertSame( ProductTaxStatus::TAXABLE, $line->get_tax_status() );
	}

	/**
	 * Gives the shipping of the test order a tax amount, as on an order whose shipping was taxed.
	 */
	private function charge_tax_on_shipping(): void {
		foreach ( $this->order->get_shipping_methods() as $shipping ) {
			$shipping->set_taxes( array( 'total' => array( 1 => '1.00' ) ) );
			$shipping->save();
		}
	}

	/**
	 * @testdox A line saved before statuses were recorded that carries no tax is "shipping only" when its paid order charged tax on shipping and on no line, whatever its product says.
	 *
	 * @testWith ["none"]
	 *           ["taxable"]
	 *
	 * @param string $product_status The product's tax status now.
	 */
	public function test_line_without_recorded_tax_status_or_tax_is_shipping_only_when_only_shipping_was_taxed( string $product_status ): void {
		$item_id = $this->save_line_without_recorded_tax_status( array() );
		$this->charge_tax_on_shipping();
		$this->order->set_status( OrderStatus::PROCESSING );
		$this->order->save();
		$this->product->set_tax_status( $product_status );
		$this->product->save();

		$item = new WC_Order_Item_Product( $item_id );
		$this->assertSame( ProductTaxStatus::SHIPPING, $item->get_tax_status(), 'Shipping is only taxed when a line is taxable or "shipping only", and the line carries no tax.' );

		$item->save();
		$this->assertSame( ProductTaxStatus::SHIPPING, wc_get_order_item_meta( $item_id, '_product_tax_status' ), 'The status found is saved with the line.' );
	}

	/**
	 * @testdox A line saved before statuses were recorded that carries no tax is "shipping only" when only a later shipping line of its paid order was taxed.
	 */
	public function test_line_without_recorded_tax_status_or_tax_is_shipping_only_when_a_later_shipping_line_was_taxed(): void {
		$item_id = $this->save_line_without_recorded_tax_status( array() );
		$express = new WC_Order_Item_Shipping();
		$express->set_props(
			array(
				'method_title' => 'Express',
				'method_id'    => 'flat_rate',
				'total'        => '5',
			)
		);
		$express->set_taxes( array( 'total' => array( 1 => '1.00' ) ) );
		$this->order->add_item( $express );
		$this->order->set_status( OrderStatus::PROCESSING );
		$this->order->save();
		$taxed = array_map( fn( $shipping ) => array() !== $shipping->get_taxes()['total'], array_values( $this->order->get_shipping_methods() ) );
		$this->assertSame( array( false, true ), $taxed, 'Precondition: the first shipping line was not taxed, the second was.' );

		$this->assertSame( ProductTaxStatus::SHIPPING, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status() );
	}

	/**
	 * @testdox A line saved before statuses were recorded that carries no tax is not taxable when another line of its paid order carries tax, even if shipping was taxed.
	 */
	public function test_line_without_recorded_tax_status_or_tax_is_not_taxable_when_another_line_was_taxed(): void {
		$item_id = $this->save_line_without_recorded_tax_status( array() );
		$this->save_line_without_recorded_tax_status(
			array(
				'total'    => array( 1 => '2.00' ),
				'subtotal' => array( 1 => '2.00' ),
			)
		);
		$this->charge_tax_on_shipping();
		$this->order->set_status( OrderStatus::PROCESSING );
		$this->order->save();

		$this->assertSame( ProductTaxStatus::NONE, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status(), 'The taxed line is the one shipping takes its tax class from.' );
	}

	/**
	 * @testdox A line saved before statuses were recorded that carries no tax follows its product while its order is unpaid, even if shipping carries tax.
	 */
	public function test_line_without_recorded_tax_status_or_tax_follows_its_product_in_an_unpaid_order_with_taxed_shipping(): void {
		$item_id = $this->save_line_without_recorded_tax_status( array() );
		$this->charge_tax_on_shipping();
		$this->product->set_tax_status( ProductTaxStatus::NONE );
		$this->product->save();

		$this->assertSame( ProductTaxStatus::NONE, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status() );
	}

	/**
	 * Refunds part of a line of the test order, once the order is paid.
	 *
	 * @param int   $item_id    ID of the line to refund.
	 * @param array $refund_tax Refunded tax amounts, by tax rate ID.
	 * @return int The ID of the refund's line.
	 */
	private function refund_line_of_paid_order( int $item_id, array $refund_tax = array() ): int {
		$this->order->set_status( OrderStatus::PROCESSING );
		$this->order->save();

		$refund = wc_create_refund(
			array(
				'order_id'   => $this->order->get_id(),
				'amount'     => 1,
				'line_items' => array(
					$item_id => array(
						'qty'          => 1,
						'refund_total' => 1,
						'refund_tax'   => $refund_tax,
					),
				),
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );
		$refund_lines = $refund->get_items();
		$this->assertCount( 1, $refund_lines );

		return current( $refund_lines )->get_id();
	}

	/**
	 * @testdox A refund of a line saved before statuses were recorded is $expected when $carried, whatever the product says.
	 *
	 * @testWith ["the line carries no tax", {}, {}, "taxable", "none"]
	 *           ["the line carries a tax amount", {"total": {"1": "2.00"}, "subtotal": {"1": "2.00"}}, {}, "none", "taxable"]
	 *           ["the refund gives tax back", {}, {"1": "0.50"}, "none", "taxable"]
	 *
	 * @param string $carried        Description of the tax the refunded line or the refund carries.
	 * @param array  $taxes          Line taxes at sale.
	 * @param array  $refund_tax     Refunded tax amounts, by tax rate ID.
	 * @param string $product_status The product's tax status now.
	 * @param string $expected       Expected tax status of the refund's line.
	 */
	public function test_refund_of_a_line_without_recorded_tax_status_keeps_what_the_line_carries( string $carried, array $taxes, array $refund_tax, string $product_status, string $expected ): void {
		$item_id = $this->save_line_without_recorded_tax_status( $taxes );
		$this->product->set_tax_status( $product_status );
		$this->product->save();

		$refund_line_id = $this->refund_line_of_paid_order( $item_id, $refund_tax );

		$this->assertSame( $expected, wc_get_order_item_meta( $refund_line_id, '_product_tax_status' ), "When $carried, the refund's line does not read the product." );
	}

	/**
	 * @testdox A refund's line saved before statuses were recorded that carries no tax is not taxable, whatever its product says.
	 */
	public function test_refund_line_without_recorded_tax_status_or_tax_is_not_taxable(): void {
		$refund_line_id = $this->refund_line_of_paid_order( $this->save_line_without_recorded_tax_status( array() ) );
		delete_metadata( 'order_item', $refund_line_id, '_product_tax_status' );

		$this->assertSame( ProductTaxStatus::TAXABLE, $this->product->get_tax_status(), 'Precondition: the product is taxable.' );
		$this->assertSame( ProductTaxStatus::NONE, ( new WC_Order_Item_Product( $refund_line_id ) )->get_tax_status() );
	}

	/**
	 * @testdox The status found for a line saved before statuses were recorded with $carried is saved with it, so losing that tax later does not change it.
	 *
	 * @testWith ["a tax amount", {"total": {"1": "2.00"}, "subtotal": {"1": "2.00"}}]
	 *           ["a 0% rate", {"total": {"1": "0.00"}, "subtotal": {"1": "0.00"}}]
	 *
	 * @param string $carried Description of the tax the line carries.
	 * @param array  $taxes   Line taxes at sale.
	 */
	public function test_status_found_from_charged_tax_is_saved_with_the_line( string $carried, array $taxes ): void {
		$item_id = $this->save_line_without_recorded_tax_status( $taxes );
		$this->order->set_status( OrderStatus::PROCESSING );
		$this->order->save();

		// A recalculation for an address without tax rates, or for a tax exempt customer, removes the line's tax.
		$item = new WC_Order_Item_Product( $item_id );
		$item->set_taxes( false );
		$item->save();

		$this->assertSame( ProductTaxStatus::TAXABLE, wc_get_order_item_meta( $item_id, '_product_tax_status' ), "A line sold with $carried is recorded as taxable." );
		$this->assertSame( ProductTaxStatus::TAXABLE, ( new WC_Order_Item_Product( $item_id ) )->get_tax_status() );
	}

	/**
	 * @testdox A line built by setting its props, without set_product(), records its product's tax status when it is first saved.
	 */
	public function test_line_built_from_props_records_the_tax_status_when_created(): void {
		$this->product->set_tax_status( ProductTaxStatus::NONE );
		$this->product->save();
		$item = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'product_id' => $this->product->get_id(),
				'quantity'   => 1,
			)
		);
		$item->set_order_id( $this->order->get_id() );

		$this->assertSame( ProductTaxStatus::NONE, $item->get_tax_status(), 'A line being created follows its product.' );

		$item->save();
		$this->product->set_tax_status( ProductTaxStatus::TAXABLE );
		$this->product->save();

		$this->assertSame( ProductTaxStatus::NONE, wc_get_order_item_meta( $item->get_id(), '_product_tax_status' ) );
		$this->assertSame( ProductTaxStatus::NONE, $item->get_tax_status(), 'The saved line no longer follows its product.' );
	}

	/**
	 * @testdox A line that is being created follows its product, in a paid order too.
	 */
	public function test_line_being_created_in_a_paid_order_follows_its_product(): void {
		$this->order->set_status( OrderStatus::PROCESSING );
		$this->order->save();
		$item = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'product_id' => $this->product->get_id(),
				'quantity'   => 1,
			)
		);
		$item->set_order_id( $this->order->get_id() );

		$this->assertSame( ProductTaxStatus::TAXABLE, $item->get_tax_status(), 'A line being created follows its product.' );

		$item->save();
		$this->assertSame( ProductTaxStatus::TAXABLE, wc_get_order_item_meta( $item->get_id(), '_product_tax_status' ) );
	}

	/**
	 * @testdox A new line without a product is recorded as taxable.
	 */
	public function test_new_line_without_a_product_is_recorded_as_taxable(): void {
		$item = new WC_Order_Item_Product();
		$item->set_name( 'Custom line' );
		$item->set_order_id( $this->order->get_id() );
		$item->save();

		$this->assertSame( ProductTaxStatus::TAXABLE, wc_get_order_item_meta( $item->get_id(), '_product_tax_status' ) );
	}

	/**
	 * @testdox Clearing the recorded tax status removes the stored value, and the line is then read like one saved before statuses were recorded.
	 */
	public function test_clearing_the_recorded_tax_status_deletes_the_stored_value(): void {
		$this->product->set_tax_status( ProductTaxStatus::SHIPPING );
		$this->product->save();
		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_order_id( $this->order->get_id() );
		$item->save();

		$item->set_recorded_tax_status( '' );
		$item->save();
		$this->order->set_status( OrderStatus::PROCESSING );
		$this->order->save();
		$sut = new WC_Order_Item_Product( $item->get_id() );

		$this->assertFalse( metadata_exists( 'order_item', $item->get_id(), '_product_tax_status' ) );
		$this->assertSame( ProductTaxStatus::NONE, $sut->get_tax_status(), 'The line carries no tax in a paid order, and its product is not read.' );
	}

	/**
	 * @testdox add_product() records the tax status of the product object it is given, including unsaved changes.
	 */
	public function test_add_product_records_the_tax_status(): void {
		$this->product->set_tax_status( ProductTaxStatus::NONE );

		$item_id = $this->order->add_product( $this->product, 1 );

		$this->assertSame( ProductTaxStatus::NONE, wc_get_order_item_meta( $item_id, '_product_tax_status' ) );
	}

	/**
	 * @testdox Checkout records the tax status of each cart product, including changes made to the cart product only.
	 */
	public function test_checkout_records_the_tax_status(): void {
		WC()->cart->empty_cart();
		$cart_item_key = WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		WC()->cart->get_cart_item( $cart_item_key )['data']->set_tax_status( ProductTaxStatus::NONE );
		$order = new WC_Order();

		WC()->checkout()->create_order_line_items( $order, WC()->cart );
		$items = $order->get_items();
		WC()->cart->empty_cart();

		$this->assertCount( 1, $items );
		$this->assertSame( ProductTaxStatus::NONE, current( $items )->get_recorded_tax_status() );
	}

	/**
	 * @testdox Recalculating an order's taxes uses the tax status each line was sold with (#70045).
	 */
	public function test_calculate_totals_uses_the_recorded_tax_status(): void {
		$this->insert_tax_rate();
		$taxable = WC_Helper_Product::create_simple_product();
		$exempt  = WC_Helper_Product::create_simple_product();
		$exempt->set_tax_status( ProductTaxStatus::NONE );
		$exempt->save();

		$order = new WC_Order();
		$order->add_product( $taxable, 1 );
		$order->add_product( $exempt, 1 );
		$order->calculate_totals();
		$order->save();
		$tax_at_sale = (float) $order->get_total_tax();

		// The store later swaps the two products' tax statuses.
		$taxable->set_tax_status( ProductTaxStatus::NONE );
		$taxable->save();
		$exempt->set_tax_status( ProductTaxStatus::TAXABLE );
		$exempt->save();

		$sut = wc_get_order( $order->get_id() );
		$sut->calculate_totals();

		$this->assertGreaterThan( 0.0, $tax_at_sale, 'Precondition: the taxable line was taxed at sale.' );
		$this->assertSame( $tax_at_sale, (float) $sut->get_total_tax() );
		foreach ( $sut->get_items() as $line ) {
			$was_taxable = $line->get_product_id() === $taxable->get_id();
			$this->assertSame( $was_taxable ? ProductTaxStatus::TAXABLE : ProductTaxStatus::NONE, $line->get_tax_status() );
			$this->assertSame( $was_taxable, array() !== $line->get_taxes()['total'], 'The tax stays on the line that was taxed at sale.' );
		}
	}

	/**
	 * Adds a tax rate for every location, 20% for the standard class by default, and returns its ID.
	 *
	 * @param string $tax_class Tax class slug, the standard class by default.
	 * @param string $rate      Rate, as a percentage.
	 * @param bool   $shipping  Whether the rate applies to shipping.
	 * @return int The tax rate ID.
	 */
	private function insert_tax_rate( string $tax_class = '', string $rate = '20.0000', bool $shipping = false ): int {
		update_option( 'woocommerce_calc_taxes', 'yes' );

		return WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => $rate,
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => $shipping ? '1' : '0',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => $tax_class,
			)
		);
	}

	/**
	 * Creates an order with one line that was taxed at sale and one that was not, then removes the lines' recorded
	 * tax statuses, as on an order saved before statuses were recorded.
	 *
	 * @param string $order_status The order's status.
	 * @return array{order: WC_Order, taxed: WC_Product, untaxed: WC_Product, tax_at_sale: float}
	 */
	private function create_order_saved_without_recorded_tax_statuses( string $order_status ): array {
		$this->insert_tax_rate();
		$taxed   = WC_Helper_Product::create_simple_product();
		$untaxed = WC_Helper_Product::create_simple_product();
		$untaxed->set_tax_status( ProductTaxStatus::NONE );
		$untaxed->save();

		$order = new WC_Order();
		$order->add_product( $taxed, 1 );
		$order->add_product( $untaxed, 1 );
		$order->calculate_totals();
		$order->set_status( $order_status );
		$order->save();
		foreach ( $order->get_items() as $line ) {
			delete_metadata( 'order_item', $line->get_id(), '_product_tax_status' );
		}

		return array(
			'order'       => $order,
			'taxed'       => $taxed,
			'untaxed'     => $untaxed,
			'tax_at_sale' => (float) $order->get_total_tax(),
		);
	}

	/**
	 * @testdox Recalculating a paid order saved before statuses were recorded keeps what each line was charged (#70045).
	 */
	public function test_calculate_totals_keeps_what_lines_without_recorded_tax_status_were_charged(): void {
		$sale = $this->create_order_saved_without_recorded_tax_statuses( OrderStatus::PROCESSING );

		// The store later makes the untaxed product taxable and deletes the taxed one.
		$sale['untaxed']->set_tax_status( ProductTaxStatus::TAXABLE );
		$sale['untaxed']->save();
		$sale['taxed']->delete( true );

		$sut = wc_get_order( $sale['order']->get_id() );
		$sut->calculate_totals();

		$this->assertGreaterThan( 0.0, $sale['tax_at_sale'], 'Precondition: one line was taxed at sale.' );
		$this->assertSame( $sale['tax_at_sale'], (float) $sut->get_total_tax() );
		foreach ( $sut->get_items() as $line ) {
			if ( $line->get_product_id() === $sale['untaxed']->get_id() ) {
				$this->assertSame( array(), $line->get_taxes()['total'], 'The line charged no tax gets no tax rate row, not a 0.00 one.' );
				$this->assertSame( ProductTaxStatus::NONE, wc_get_order_item_meta( $line->get_id(), '_product_tax_status' ) );
			} else {
				$this->assertSame( ProductTaxStatus::TAXABLE, wc_get_order_item_meta( $line->get_id(), '_product_tax_status' ) );
			}
		}
	}

	/**
	 * @testdox Recalculating an unpaid order saved before statuses were recorded taxes a line that carries no tax as its product says now, and keeps a taxed line taxed.
	 */
	public function test_calculate_totals_follows_the_product_of_an_untaxed_line_without_recorded_tax_status_in_an_unpaid_order(): void {
		$sale = $this->create_order_saved_without_recorded_tax_statuses( OrderStatus::PENDING );

		// The store later swaps the two products' tax statuses.
		$sale['untaxed']->set_tax_status( ProductTaxStatus::TAXABLE );
		$sale['untaxed']->save();
		$sale['taxed']->set_tax_status( ProductTaxStatus::NONE );
		$sale['taxed']->save();

		$sut = wc_get_order( $sale['order']->get_id() );
		$sut->calculate_totals();

		$this->assertGreaterThan( 0.0, $sale['tax_at_sale'], 'Precondition: one line was taxed at sale.' );
		$this->assertSame( 2 * $sale['tax_at_sale'], (float) $sut->get_total_tax(), 'Both lines are taxed: one as it was charged, one as its product says now.' );
		foreach ( wc_get_order( $sut->get_id() )->get_items() as $line ) {
			$this->assertSame( ProductTaxStatus::TAXABLE, $line->get_tax_status(), 'A line that carries tax is taxable from then on.' );
		}
	}

	/**
	 * @testdox Recalculating an order saved before statuses were recorded keeps a 0% rate a line was sold with (#70045).
	 */
	public function test_calculate_totals_keeps_the_zero_rate_of_a_line_without_recorded_tax_status(): void {
		$rate_id = $this->insert_tax_rate( 'zero-rate', '0.0000' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_tax_class( 'zero-rate' );
		$product->save();

		$order = new WC_Order();
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$line_id = current( $order->get_items() )->get_id();
		delete_metadata( 'order_item', $line_id, '_product_tax_status' );
		$this->assertSame( array( $rate_id ), array_keys( current( $order->get_items() )->get_taxes()['total'] ), 'Precondition: the line was sold with the 0% rate.' );
		$this->assertSame( array( $rate_id ), array_values( array_map( fn( $tax ) => $tax->get_rate_id(), $order->get_taxes() ) ), 'Precondition: the order has a tax row for the 0% rate.' );

		// The store later makes the product not taxable.
		$product->set_tax_status( ProductTaxStatus::NONE );
		$product->save();

		$sut = wc_get_order( $order->get_id() );
		$sut->calculate_totals();

		$this->assertSame( array( $rate_id ), array_keys( $sut->get_item( $line_id )->get_taxes()['total'] ), 'The line keeps its 0% rate.' );
		$this->assertSame( array( $rate_id ), array_values( array_map( fn( $tax ) => $tax->get_rate_id(), $sut->get_taxes() ) ), 'The order keeps its tax row for the 0% rate.' );
		$this->assertSame( 0.0, (float) $sut->get_total_tax() );
		$this->assertSame( ProductTaxStatus::TAXABLE, wc_get_order_item_meta( $line_id, '_product_tax_status' ) );
	}

	/**
	 * Adds a flat rate shipping line of 10.00 to the order.
	 *
	 * @param WC_Order $order The order.
	 * @return void
	 */
	private function add_flat_rate_shipping( WC_Order $order ): void {
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_props(
			array(
				'method_title' => 'Flat rate',
				'method_id'    => 'flat_rate',
				'total'        => '10',
			)
		);
		$order->add_item( $shipping );
	}

	/**
	 * Marks the order as paid and removes its lines' recorded tax statuses, as on an order saved before statuses
	 * were recorded.
	 *
	 * @param WC_Order $order The order.
	 * @return void
	 */
	private function save_as_paid_without_recorded_tax_statuses( WC_Order $order ): void {
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		foreach ( $order->get_items() as $line ) {
			delete_metadata( 'order_item', $line->get_id(), '_product_tax_status' );
		}
	}

	/**
	 * @testdox Recalculating a paid order saved before statuses were recorded keeps the shipping tax an order of $lines "shipping only" line(s) was charged (#70045).
	 *
	 * @testWith [1]
	 *           [2]
	 *           [3]
	 *
	 * @param int $lines Number of lines in the order.
	 */
	public function test_calculate_totals_keeps_the_shipping_tax_of_shipping_only_lines_without_recorded_tax_status( int $lines ): void {
		$this->insert_tax_rate( '', '10.0000', true );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		$order    = new WC_Order();
		$products = array();
		for ( $i = 0; $i < $lines; $i++ ) {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_tax_status( ProductTaxStatus::SHIPPING );
			$product->save();
			$order->add_product( $product, 1 );
			$products[] = $product;
		}
		$this->add_flat_rate_shipping( $order );
		$order->calculate_totals();
		$this->save_as_paid_without_recorded_tax_statuses( $order );
		$this->assertSame( 1.0, (float) $order->get_shipping_tax(), 'Precondition: shipping was charged tax.' );
		$this->assertSame( 0.0, (float) $order->get_cart_tax(), 'Precondition: no line was charged tax.' );

		// The store later makes the products not taxable.
		foreach ( $products as $product ) {
			$product->set_tax_status( ProductTaxStatus::NONE );
			$product->save();
		}

		$sut = wc_get_order( $order->get_id() );
		$sut->calculate_totals();

		$this->assertSame( 1.0, (float) $sut->get_shipping_tax(), 'Shipping keeps the tax it was charged.' );
		foreach ( $sut->get_items() as $line ) {
			$this->assertSame( array(), $line->get_taxes()['total'], 'The line is still charged no tax, and gets no tax rate.' );
			$this->assertSame( ProductTaxStatus::SHIPPING, wc_get_order_item_meta( $line->get_id(), '_product_tax_status' ) );
		}
	}

	/**
	 * @testdox Recalculating a paid order saved before statuses were recorded keeps the shipping tax and the untaxed line when another line was taxed (#70045).
	 */
	public function test_calculate_totals_keeps_the_shipping_tax_of_an_order_with_a_taxed_and_an_untaxed_line(): void {
		$this->insert_tax_rate( '', '10.0000', true );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		$taxed   = WC_Helper_Product::create_simple_product();
		$untaxed = WC_Helper_Product::create_simple_product();
		$untaxed->set_tax_status( ProductTaxStatus::NONE );
		$untaxed->save();

		$order = new WC_Order();
		$order->add_product( $taxed, 1 );
		$order->add_product( $untaxed, 1 );
		$this->add_flat_rate_shipping( $order );
		$order->calculate_totals();
		$this->save_as_paid_without_recorded_tax_statuses( $order );
		$cart_tax_at_sale = (float) $order->get_cart_tax();
		$this->assertSame( 1.0, (float) $order->get_shipping_tax(), 'Precondition: shipping was charged tax.' );
		$this->assertGreaterThan( 0.0, $cart_tax_at_sale, 'Precondition: one line was charged tax.' );

		// The store later makes the untaxed product taxable.
		$untaxed->set_tax_status( ProductTaxStatus::TAXABLE );
		$untaxed->save();

		$sut = wc_get_order( $order->get_id() );
		$sut->calculate_totals();

		$this->assertSame( 1.0, (float) $sut->get_shipping_tax(), 'Shipping keeps the tax it was charged.' );
		$this->assertSame( $cart_tax_at_sale, (float) $sut->get_cart_tax(), 'The lines keep the tax they were charged.' );
		foreach ( $sut->get_items() as $line ) {
			if ( $line->get_product_id() === $untaxed->get_id() ) {
				$this->assertSame( array(), $line->get_taxes()['total'], 'The line charged no tax gets no tax rate.' );
				$this->assertSame( ProductTaxStatus::NONE, wc_get_order_item_meta( $line->get_id(), '_product_tax_status' ) );
			}
		}
	}

	/**
	 * Creates a paid order of a "shipping only" product in the reduced rate class and a not taxable product in the
	 * standard class, with shipping taxed at the reduced rate, then removes the lines' recorded tax statuses.
	 *
	 * @return array{order: WC_Order, shipping_only: WC_Product, exempt: WC_Product, reduced_rate_id: int}
	 */
	private function create_paid_order_with_untaxed_lines_in_two_tax_classes(): array {
		$this->insert_tax_rate( '', '20.0000', true );
		$reduced_rate_id = $this->insert_tax_rate( 'reduced-rate', '5.0000', true );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		$shipping_only = WC_Helper_Product::create_simple_product();
		$shipping_only->set_tax_status( ProductTaxStatus::SHIPPING );
		$shipping_only->set_tax_class( 'reduced-rate' );
		$shipping_only->save();
		$exempt = WC_Helper_Product::create_simple_product();
		$exempt->set_tax_status( ProductTaxStatus::NONE );
		$exempt->save();

		$order = new WC_Order();
		$order->add_product( $shipping_only, 1 );
		$order->add_product( $exempt, 1 );
		$this->add_flat_rate_shipping( $order );
		$order->calculate_totals();
		$this->save_as_paid_without_recorded_tax_statuses( $order );
		$this->assertSame( 0.5, (float) $order->get_shipping_tax(), 'Precondition: shipping was charged the reduced rate.' );

		return array(
			'order'           => $order,
			'shipping_only'   => $shipping_only,
			'exempt'          => $exempt,
			'reduced_rate_id' => $reduced_rate_id,
		);
	}

	/**
	 * @testdox Recalculating a paid order saved before statuses were recorded keeps the shipping tax when its untaxed lines are in different tax classes (#70045).
	 */
	public function test_calculate_totals_keeps_the_shipping_tax_when_untaxed_lines_are_in_different_tax_classes(): void {
		$sale = $this->create_paid_order_with_untaxed_lines_in_two_tax_classes();

		$sut = wc_get_order( $sale['order']->get_id() );
		$sut->calculate_totals();

		$this->assertSame( 0.5, (float) $sut->get_shipping_tax(), 'Shipping keeps the reduced rate it was charged, not the standard rate of the other line.' );
		foreach ( $sut->get_items() as $line ) {
			$expected = $line->get_product_id() === $sale['shipping_only']->get_id() ? ProductTaxStatus::SHIPPING : ProductTaxStatus::NONE;
			$this->assertSame( $expected, wc_get_order_item_meta( $line->get_id(), '_product_tax_status' ), 'Only the line in the tax class shipping was charged in is "shipping only".' );
			$this->assertSame( array(), $line->get_taxes()['total'] );
		}
	}

	/**
	 * @testdox Recalculating a paid order saved before statuses were recorded keeps the shipping tax charged in the tax class of an untaxed line when the taxed line is in another class (#70045).
	 */
	public function test_calculate_totals_keeps_the_shipping_tax_charged_in_the_tax_class_of_an_untaxed_line(): void {
		$this->insert_tax_rate( '', '20.0000', true );
		$this->insert_tax_rate( 'reduced-rate', '5.0000', true );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		$taxed = WC_Helper_Product::create_simple_product();
		$taxed->set_tax_class( 'reduced-rate' );
		$taxed->save();
		$shipping_only = WC_Helper_Product::create_simple_product();
		$shipping_only->set_tax_status( ProductTaxStatus::SHIPPING );
		$shipping_only->save();

		$order = new WC_Order();
		$order->add_product( $taxed, 1 );
		$order->add_product( $shipping_only, 1 );
		$this->add_flat_rate_shipping( $order );
		$order->calculate_totals();
		$this->save_as_paid_without_recorded_tax_statuses( $order );
		$cart_tax_at_sale = (float) $order->get_cart_tax();
		$this->assertSame( 2.0, (float) $order->get_shipping_tax(), 'Precondition: shipping was charged the standard rate, the class of the "shipping only" line.' );
		$this->assertGreaterThan( 0.0, $cart_tax_at_sale, 'Precondition: the other line was charged the reduced rate.' );

		$sut = wc_get_order( $order->get_id() );
		$sut->calculate_totals();

		$this->assertSame( 2.0, (float) $sut->get_shipping_tax(), 'Shipping keeps the standard rate it was charged, not the reduced rate of the taxed line.' );
		$this->assertSame( $cart_tax_at_sale, (float) $sut->get_cart_tax() );
		foreach ( $sut->get_items() as $line ) {
			$expected = $line->get_product_id() === $taxed->get_id() ? ProductTaxStatus::TAXABLE : ProductTaxStatus::SHIPPING;
			$this->assertSame( $expected, wc_get_order_item_meta( $line->get_id(), '_product_tax_status' ) );
		}
	}

	/**
	 * @testdox A line saved before statuses were recorded that carries no tax is "shipping only" whatever its tax class when the rate shipping was charged no longer exists.
	 */
	public function test_line_without_recorded_tax_status_or_tax_is_shipping_only_when_the_shipping_rate_is_gone(): void {
		$sale = $this->create_paid_order_with_untaxed_lines_in_two_tax_classes();
		WC_Tax::_delete_tax_rate( $sale['reduced_rate_id'] );

		foreach ( wc_get_order( $sale['order']->get_id() )->get_items() as $sut ) {
			$this->assertSame( ProductTaxStatus::SHIPPING, $sut->get_tax_status() );
		}
	}

	/**
	 * @testdox Recalculating a paid order saved before statuses were recorded keeps the tax a negative fee was charged (#70045).
	 */
	public function test_calculate_totals_keeps_the_tax_of_a_negative_fee(): void {
		$sale  = $this->create_order_saved_without_recorded_tax_statuses( OrderStatus::PENDING );
		$order = $sale['order'];
		$fee   = new WC_Order_Item_Fee();
		$fee->set_props(
			array(
				'name'       => 'Discount',
				'total'      => '-5',
				'tax_status' => ProductTaxStatus::TAXABLE,
			)
		);
		$order->add_item( $fee );
		$order->calculate_totals();
		$this->save_as_paid_without_recorded_tax_statuses( $order );
		$fee_tax_at_sale = (float) current( $order->get_fees() )->get_total_tax();
		$tax_at_sale     = (float) $order->get_total_tax();
		$this->assertLessThan( 0.0, $fee_tax_at_sale, 'Precondition: the fee took part of the tax off.' );

		// The store later makes the untaxed product taxable.
		$sale['untaxed']->set_tax_status( ProductTaxStatus::TAXABLE );
		$sale['untaxed']->save();

		$sut = wc_get_order( $order->get_id() );
		$sut->calculate_totals();

		$this->assertSame( $fee_tax_at_sale, (float) current( $sut->get_fees() )->get_total_tax(), 'The fee keeps the tax it was charged.' );
		$this->assertSame( $tax_at_sale, (float) $sut->get_total_tax() );
	}
}
