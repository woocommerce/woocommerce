<?php
/**
 * Unit tests for the WC_Order_Item_Fee class functionalities.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

/**
 * WC_Order_Item_Fee unit tests.
 */
class WC_Order_Item_Fee_Test extends WC_Unit_Test_Case {

	/**
	 * @testdox set_taxes handles valid array format correctly.
	 */
	public function test_set_taxes_with_valid_array_format() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Fee();
		$item->set_order_id( $order->get_id() );

		$valid_tax_data = array(
			'total' => array(
				1 => '24.00',
				2 => '12.00',
			),
		);

		$item->set_taxes( $valid_tax_data );
		$taxes = $item->get_taxes();

		$this->assertIsArray( $taxes );
		$this->assertArrayHasKey( 'total', $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertEquals( '24.00', $taxes['total'][1] );
		$this->assertEquals( '12.00', $taxes['total'][2] );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes handles serialized array format correctly.
	 */
	public function test_set_taxes_with_serialized_array_format() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Fee();
		$item->set_order_id( $order->get_id() );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Testing legacy serialized data format.
		$serialized_tax_data = serialize(
			array(
				'total' => array( 1 => '24.00' ),
			)
		);

		$item->set_taxes( $serialized_tax_data );
		$taxes = $item->get_taxes();

		$this->assertIsArray( $taxes );
		$this->assertEquals( '24.00', $taxes['total'][1] );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes handles legacy float values for total without fatal error.
	 *
	 * This test reproduces the issue where old orders may have tax data stored
	 * as floats instead of arrays, causing:
	 * "TypeError: array_map(): Argument #2 ($array) must be of type array, float given"
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/60233
	 */
	public function test_set_taxes_with_legacy_float_values_does_not_throw_error() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Fee();
		$item->set_order_id( $order->get_id() );

		// Legacy/corrupted tax data: float instead of array.
		// This format may exist in old orders due to data corruption or legacy data formats.
		$legacy_tax_data = array(
			'total' => 24.00,    // Should be array( rate_id => amount ).
		);

		// This should NOT throw a TypeError.
		$item->set_taxes( $legacy_tax_data );

		// Taxes should be converted to arrays and values preserved.
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertCount( 1, $taxes['total'] );
		// The tax value should be preserved (converted from float to array).
		// wc_format_decimal() may strip trailing zeros, so we compare as floats.
		// Use reset() to get first value regardless of key (rate_id may be inferred from order context).
		$this->assertEquals( 24.00, (float) reset( $taxes['total'] ) );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes handles serialized legacy float values without fatal error.
	 *
	 * Simulates the exact scenario from the production error where tax data
	 * metadata contains serialized floats instead of arrays.
	 */
	public function test_set_taxes_with_serialized_legacy_float_values_does_not_throw_error() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Fee();
		$item->set_order_id( $order->get_id() );

		// Serialized legacy data with float (as stored in wp_woocommerce_order_itemmeta).
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Testing legacy serialized data format.
		$serialized_legacy_data = serialize(
			array(
				'total' => 144.00,
			)
		);

		// This should NOT throw a TypeError.
		$item->set_taxes( $serialized_legacy_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertCount( 1, $taxes['total'] );
		// The tax value should be preserved (converted from float to array).
		// wc_format_decimal() may strip trailing zeros, so we compare as floats.
		// Use reset() to get first value regardless of key (rate_id may be inferred from order context).
		$this->assertEquals( 144.00, (float) reset( $taxes['total'] ) );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes handles string values for total without fatal error.
	 */
	public function test_set_taxes_with_string_values_does_not_throw_error() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Fee();
		$item->set_order_id( $order->get_id() );

		// String value instead of array.
		$string_tax_data = array(
			'total' => '24.00',
		);

		// This should NOT throw a TypeError.
		$item->set_taxes( $string_tax_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertCount( 1, $taxes['total'] );
		// String values converted to arrays and preserved.
		// wc_format_decimal() may strip trailing zeros, so we compare as floats.
		// Use reset() to get first value regardless of key (rate_id may be inferred from order context).
		$this->assertEquals( 24.00, (float) reset( $taxes['total'] ) );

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

		// Create a fee item associated with this order.
		$item = new WC_Order_Item_Fee();
		$item->set_order_id( $order->get_id() );

		// Legacy tax data as float.
		$legacy_tax_data = array(
			'total' => 24.00,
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
		$item = new WC_Order_Item_Fee();

		// Legacy tax data as float.
		$legacy_tax_data = array(
			'total' => 24.00,
		);

		// This should NOT throw an error even though order is null/false.
		$item->set_taxes( $legacy_tax_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );

		// Without order context, the rate_id should default to 0.
		$this->assertArrayHasKey( 0, $taxes['total'] );
		$this->assertEquals( 24.00, (float) $taxes['total'][0] );
	}

	/**
	 * @testdox set_taxes filter allows plugins to customize legacy tax conversion.
	 */
	public function test_set_taxes_legacy_conversion_filter() {
		// Create an order - the filter is only called when an order context exists.
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Fee();
		$item->set_order_id( $order->get_id() );

		// Add a filter to customize the conversion.
		$filter_callback = function ( $converted, $value ) {
			// Custom rate ID mapping.
			unset( $converted );
			return array( 999 => $value );
		};
		add_filter( 'woocommerce_order_item_legacy_tax_conversion', $filter_callback, 10, 2 );

		// Legacy tax data as float.
		$legacy_tax_data = array(
			'total' => 50.00,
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
	 * @testdox calculate_taxes treats a blank fee total as 0 instead of throwing a TypeError.
	 *
	 * Regression test for the fatal reported when an order has a fee stored with an empty-string
	 * total and calculate_totals() is called with taxes enabled:
	 * "TypeError: Unsupported operand types: float * string".
	 *
	 * Repro steps from the issue: enable taxes with a standard rate, create an order with a fee,
	 * blank out the fee value (empty string, not 0), then run calculate_totals().
	 *
	 */
	public function test_calculate_taxes_with_blank_fee_total_is_treated_as_zero() {
		// Enable taxes and add a standard rate.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$tax_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);

		$order = WC_Helper_Order::create_order();

		// Add a fee with a blank (empty string) total, mirroring the errant DB state.
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Blank fee' );
		$fee->set_total( '' );
		$fee->set_tax_status( \Automattic\WooCommerce\Enums\ProductTaxStatus::TAXABLE );
		$order->add_item( $fee );
		$order->save();

		// Before the fix this threw "Unsupported operand types: float * string".
		$order->calculate_totals();

		// A blank fee contributes nothing to tax.
		$this->assertEquals( 0.0, (float) $fee->get_total_tax() );

		WC_Tax::_delete_tax_rate( $tax_rate_id );
		update_option( 'woocommerce_calc_taxes', 'no' );
		$order->delete( true );
	}

	/**
	 * @testdox calculate_taxes apportions taxes for a negative fee across taxable order costs.
	 *
	 * Exercises the negative-fee branch of calculate_taxes(), where the (coerced) fee total is
	 * distributed across the order's taxable costs by tax class. The helper order contains a $40
	 * taxable line item and $10 taxable shipping (both standard rate), so a -$10 fee is apportioned
	 * in full and taxed at 20%, yielding -$2 of fee tax.
	 */
	public function test_calculate_taxes_apportions_negative_fee_across_taxable_costs() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$tax_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);

		$order = WC_Helper_Order::create_order();

		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Negative fee' );
		$fee->set_total( '-10' );
		$fee->set_tax_status( \Automattic\WooCommerce\Enums\ProductTaxStatus::TAXABLE );
		$order->add_item( $fee );
		$order->save();

		$order->calculate_totals();

		$this->assertEquals( -2.0, (float) $fee->get_total_tax() );

		WC_Tax::_delete_tax_rate( $tax_rate_id );
		update_option( 'woocommerce_calc_taxes', 'no' );
		$order->delete( true );
	}

	/**
	 * @testdox calculate_taxes splits a negative fee by tax class when shipping uses a tax class no product line uses.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/71373
	 */
	public function test_calculate_taxes_negative_fee_with_shipping_tax_class_not_used_by_products() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_shipping_tax_class', '' );
		$standard_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Standard',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);
		$reduced_rate_id  = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '5.0000',
				'tax_rate_name'     => 'Reduced',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => 'reduced-rate',
			)
		);

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$product->set_tax_class( 'reduced-rate' );
		$product->save();

		$order = wc_create_order();
		$order->set_billing_country( 'US' );
		$order->add_product( $product, 1 );

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_total( '10' );
		$order->add_item( $shipping );

		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Discount' );
		$fee->set_total( '-10' );
		$fee->set_tax_status( \Automattic\WooCommerce\Enums\ProductTaxStatus::TAXABLE );
		$order->add_item( $fee );
		$order->save();

		// Before the fix this logged "Undefined array key" for the shipping tax class.
		$order->calculate_taxes();

		// The product (20) gets 2/3 of the fee at 5%, shipping (10) gets 1/3 at 10%.
		$fee_taxes = $fee->get_taxes()['total'];
		$this->assertEqualsWithDelta( -0.3333, (float) $fee_taxes[ $reduced_rate_id ], 0.0001, 'Reduced rate share of the fee tax' );
		$this->assertEqualsWithDelta( -0.3333, (float) $fee_taxes[ $standard_rate_id ], 0.0001, 'Standard rate share of the fee tax' );
	}

	/**
	 * @testdox calculate_taxes spreads a negative fee over inherit shipping as $shipping_counts_as when the order has $product_lines and the rate applies to shipping: $rate_applies_to_shipping.
	 * @testWith ["untaxed product lines", true, "non-taxable", 0.0]
	 *           ["no product lines", true, "standard", -0.1]
	 *           ["no product lines", false, "non-taxable", 0.0]
	 *           ["taxable product lines", false, "non-taxable", -0.07]
	 *
	 * With a taxable product line, the product (10) takes 10/14.99 of the fee at 20% (-0.0667, rounded to -0.07) and shipping (4.99) takes none.
	 *
	 * @param string $product_lines            Which product lines the order has.
	 * @param bool   $rate_applies_to_shipping Whether the standard rate's Shipping box is checked.
	 * @param string $shipping_counts_as       How the inherit shipping line is expected to be taxed.
	 * @param float  $expected_fee_tax         Expected fee tax.
	 */
	public function test_calculate_taxes_negative_fee_with_inherit_shipping( string $product_lines, bool $rate_applies_to_shipping, string $shipping_counts_as, float $expected_fee_tax ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => $rate_applies_to_shipping ? '1' : '0',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);

		$order = wc_create_order();
		$order->set_billing_country( 'US' );

		if ( 'no product lines' !== $product_lines ) {
			$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );
			if ( 'untaxed product lines' === $product_lines ) {
				$product->set_tax_status( \Automattic\WooCommerce\Enums\ProductTaxStatus::NONE );
				$product->save();
			}
			$order->add_product( $product, 1 );
		}

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_total( '4.99' );
		$order->add_item( $shipping );

		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Discount' );
		$fee->set_total( '-0.50' );
		$fee->set_tax_status( \Automattic\WooCommerce\Enums\ProductTaxStatus::TAXABLE );
		$order->add_item( $fee );
		$order->save();

		// Before the fix, untaxed product lines logged "Undefined array key 0".
		$order->calculate_taxes();

		$this->assertSame( 'non-taxable' === $shipping_counts_as, empty( $shipping->get_taxes()['total'] ), "Shipping should be taxed as $shipping_counts_as" );
		$this->assertEqualsWithDelta( $expected_fee_tax, (float) $fee->get_total_tax(), 0.001, 'The fee tax should match how the shipping line is taxed' );
	}

	/**
	 * @testdox calculate_taxes resolves inherit shipping to the class the order taxes shipping with, when the shipping rate is $shipping_rate_class.
	 * @testWith ["standard", "2.00", -0.75]
	 *           ["reduced-rate", "0.00", -0.41]
	 *
	 * The order lists a reduced-rate product before a standard one, and only one of the two rates applies to shipping.
	 * The order taxes shipping as standard (standard comes first), so the fee should spread over it the same way.
	 * Standard rate shipping: each line takes a third of the fee, at 5% + 20% + 20% (-0.08 - 0.67).
	 * Reduced rate shipping: standard shipping is untaxed, so only the products count (-0.08 - 0.33).
	 *
	 * @param string $shipping_rate_class   Class of the only rate whose Shipping box is checked.
	 * @param string $expected_shipping_tax Expected shipping tax.
	 * @param float  $expected_fee_tax      Expected fee tax.
	 */
	public function test_calculate_taxes_negative_fee_with_inherit_shipping_and_mixed_product_classes( string $shipping_rate_class, string $expected_shipping_tax, float $expected_fee_tax ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		$rates = array(
			''             => '20.0000',
			'reduced-rate' => '5.0000',
		);
		foreach ( $rates as $tax_class => $rate ) {
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => '',
					'tax_rate'          => $rate,
					'tax_rate_name'     => 'VAT',
					'tax_rate_priority' => '1',
					'tax_rate_compound' => '0',
					'tax_rate_shipping' => ( 'standard' === $shipping_rate_class ? '' : $shipping_rate_class ) === $tax_class ? '1' : '0',
					'tax_rate_order'    => '1',
					'tax_rate_class'    => $tax_class,
				)
			);
		}

		$order = wc_create_order();
		$order->set_billing_country( 'US' );

		$reduced_product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );
		$reduced_product->set_tax_class( 'reduced-rate' );
		$reduced_product->save();
		$order->add_product( $reduced_product, 1 );
		$order->add_product( WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) ), 1 );

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_total( '10' );
		$order->add_item( $shipping );

		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Discount' );
		$fee->set_total( '-5' );
		$fee->set_tax_status( \Automattic\WooCommerce\Enums\ProductTaxStatus::TAXABLE );
		$order->add_item( $fee );
		$order->save();

		$order->calculate_taxes();

		$this->assertEquals( $expected_shipping_tax, wc_format_decimal( $order->get_shipping_tax(), 2 ), 'Shipping should use the standard class rate that applies to shipping' );
		$this->assertEqualsWithDelta( $expected_fee_tax, (float) $fee->get_total_tax(), 0.001, 'The fee should spread over shipping the same way the order taxes it' );
	}

	/**
	 * @testdox calculate_taxes only takes negative fee tax off Standard class shipping when the standard rate applies to shipping: $rate_applies_to_shipping.
	 * @testWith [false, "0.00", -0.27]
	 *           [true, "0.60", -0.47]
	 *
	 * The "Shipping tax class" setting is Standard and the product is in Reduced rate (4%), with Standard at 6%.
	 * The product (20) takes 2/3 of the -10 fee at 4% (-0.27). Shipping (10) takes 1/3 at 6% (-0.20), but only when it's taxed.
	 *
	 * @param bool   $rate_applies_to_shipping Whether the standard rate's Shipping box is checked.
	 * @param string $expected_shipping_tax    Expected shipping tax.
	 * @param float  $expected_fee_tax         Expected fee tax.
	 */
	public function test_calculate_taxes_negative_fee_with_standard_class_shipping( bool $rate_applies_to_shipping, string $expected_shipping_tax, float $expected_fee_tax ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_shipping_tax_class', '' );
		$rates = array(
			''             => array( '6.0000', $rate_applies_to_shipping ),
			'reduced-rate' => array( '4.0000', false ),
		);
		foreach ( $rates as $tax_class => list( $rate, $shipping ) ) {
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => '',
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

		$order = wc_create_order();
		$order->set_billing_country( 'US' );

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$product->set_tax_class( 'reduced-rate' );
		$product->save();
		$order->add_product( $product, 1 );

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_total( '10' );
		$order->add_item( $shipping );

		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Discount' );
		$fee->set_total( '-10' );
		$fee->set_tax_status( \Automattic\WooCommerce\Enums\ProductTaxStatus::TAXABLE );
		$order->add_item( $fee );
		$order->save();

		$order->calculate_taxes();

		$this->assertEquals( $expected_shipping_tax, wc_format_decimal( $order->get_shipping_tax(), 2 ), 'Shipping should only be taxed when the standard rate applies to shipping' );
		$this->assertEqualsWithDelta( $expected_fee_tax, (float) $fee->get_total_tax(), 0.001, 'The fee should only take tax off shipping that is taxed' );
	}

	/**
	 * @testdox set_taxes handles empty/null values gracefully.
	 */
	public function test_set_taxes_with_empty_values() {
		$item = new WC_Order_Item_Fee();

		// Empty tax data.
		$item->set_taxes( array() );
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertEmpty( $taxes['total'] );

		// Null value.
		$item->set_taxes( null );
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );

		// False value.
		$item->set_taxes( false );
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
	}
}
