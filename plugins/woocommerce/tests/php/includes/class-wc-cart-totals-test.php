<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\TaxBasedOn;

/**
 * Class WC_Cart_Totals_Tests. Tests for WC_Cart_Total class.
 */
class WC_Cart_Totals_Tests extends WC_Unit_Test_Case {

	/**
	 * Shipping enabled state before the test.
	 *
	 * @var bool
	 */
	private $shipping_was_enabled;

	/**
	 * Set up non-shipping cart total tests.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->shipping_was_enabled = WC()->shipping()->enabled;
		WC()->shipping()->enabled   = false;

		// The tax rates these tests insert have no country of their own, and
		// WC_Tax::find_rates() finds nothing for a customer whose taxable address has no
		// country, so give the customer one.
		WC()->customer->set_billing_country( 'US' );
		WC()->customer->set_shipping_country( 'US' );
	}

	/**
	 * tearDown.
	 */
	public function tearDown(): void {
		parent::tearDown();
		WC()->shipping()->enabled = $this->shipping_was_enabled;
	}

	/**
	 * Tests whether discount tax is rounded properly in cart.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/23916.
	 */
	public function test_discount_tax_rounding() {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );

		WC()->cart->empty_cart();

		$tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '27.0000',
			'tax_rate_name'     => 'TAX27',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '0',
			'tax_rate_order'    => '1',
		);

		WC_Tax::_insert_tax_rate( $tax_rate );
		$product_240  = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 240 ) );
		$product_1250 = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 1250 ) );
		$product_1990 = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 1990 ) );
		$product_3390 = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 3390 ) );
		$product_6200 = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 6200 ) );
		$coupon       = WC_Helper_Coupon::create_coupon( 'flat2000', array( 'coupon_amount' => 2000 ) );

		WC()->cart->add_to_cart( $product_240->get_id(), 1 );
		WC()->cart->add_to_cart( $product_1250->get_id(), 1 );
		WC()->cart->add_to_cart( $product_1990->get_id(), 1 );
		WC()->cart->add_to_cart( $product_3390->get_id(), 1 );
		WC()->cart->add_to_cart( $product_6200->get_id(), 1 );
		WC()->cart->apply_coupon( $coupon->get_code() );

		$this->assert_discount_tax_rounding_when_rounding_at_subtotal();
		$this->assert_discount_tax_rounding_when_rounding_at_line();
	}

	/**
	 * Helper method for assertions when prices are rounded at line.
	 */
	private function assert_discount_tax_rounding_when_rounding_at_line() {
		update_option( 'woocommerce_tax_round_at_subtotal', 'no' );
		$decimal_precision = wc_get_price_decimals();
		update_option( 'woocommerce_price_num_decimals', 0 );

		WC()->cart->calculate_totals();
		update_option( 'woocommerce_price_num_decimals', $decimal_precision );

		$this->assertEquals( '1575', wc_format_decimal( WC()->cart->get_discount_total(), 0 ) );
		$this->assertEquals( '425', wc_format_decimal( WC()->cart->get_discount_tax(), 0 ) );
		$this->assertEquals( '11070', wc_format_decimal( WC()->cart->get_total( 'edit' ), 0 ) );
	}

	/**
	 * Helper method for assertions when prices are rounded at line.
	 */
	private function assert_discount_tax_rounding_when_rounding_at_subtotal() {
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		$decimal_precision = wc_get_price_decimals();
		update_option( 'woocommerce_price_num_decimals', 0 );

		WC()->cart->calculate_totals();
		update_option( 'woocommerce_price_num_decimals', $decimal_precision );

		$this->assertEquals( '1575', wc_format_decimal( WC()->cart->get_discount_total(), 0 ) );
		$this->assertEquals( '425', wc_format_decimal( WC()->cart->get_discount_tax(), 0 ) );
		$this->assertEquals( '11070', wc_format_decimal( WC()->cart->get_total( 'edit' ), 0 ) );
	}

	/**
	 * Tests whether subtotal is properly rounded, when prices entered have higher precision than displayed.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/28292.
	 */
	public function test_subtotal_rounding_with_changing_precision() {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		$decimal_precision = wc_get_price_decimals();
		update_option( 'woocommerce_price_num_decimals', 0 );

		WC()->cart->empty_cart();

		$tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '23.0000',
			'tax_rate_name'     => 'TAX23',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '0',
			'tax_rate_order'    => '1',
		);

		WC_Tax::_insert_tax_rate( $tax_rate );
		$product_301_90909 = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 301.90909 ) );

		WC()->cart->add_to_cart( $product_301_90909->get_id() );
		WC()->cart->calculate_totals();
		update_option( 'woocommerce_price_num_decimals', $decimal_precision );

		// Notice how subtotal + tax does not equate to total here.
		// This is feature of round at subtotal property, where since we are not rounding, displayed components of price may not add up to displayed total price.
		$this->assertEquals( '245', wc_format_decimal( WC()->cart->get_subtotal(), 0 ) );
		$this->assertEquals( '302', wc_format_decimal( WC()->cart->get_total( 'edit' ), 0 ) );
		$this->assertEquals( '56', wc_format_decimal( WC()->cart->get_total_tax(), 0 ) );
	}

	/**
	 * Test subtotal and total are rounded correctly when values are entered with more precision.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/24184#issue-469311323.
	 */
	public function test_total_rounding_with_price_entered_has_high_precision() {
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );

		WC()->cart->empty_cart();

		$tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '20.0000',
			'tax_rate_name'     => 'TAX20',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '0',
			'tax_rate_order'    => '1',
		);
		WC_Tax::_insert_tax_rate( $tax_rate );
		$product_30_82500 = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 30.82500 ) );

		WC()->cart->add_to_cart( $product_30_82500->get_id() );

		WC()->cart->calculate_totals();
		// Since prices entered have higher precision, subtotal + tax will not equal to total.
		$this->assertEquals( '30.83', wc_format_decimal( WC()->cart->get_subtotal(), 2 ) );
		$this->assertEquals( '36.99', WC()->cart->get_total( 'edit' ) );
		$this->assertEquals( '6.17', WC()->cart->get_total_tax() );
	}

	/**
	 * A fixed_cart $5 coupon on a $20 product yields a $5 discount and $15 total.
	 */
	public function test_fixed_cart_coupon_discounts_cart_total() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'fixed-cart-off',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '5',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();

		$this->assertEqualsWithDelta( 5.0, WC()->cart->get_discount_total(), 0.001, 'fixed_cart $5 should discount $5' );
		$this->assertEquals( '15.00', wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ), 'fixed_cart $5 on $20 should total $15' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$coupon->delete( true );
	}

	/**
	 * A percent 50% coupon on a $20 product yields a $10 discount and $10 total.
	 */
	public function test_percent_coupon_discounts_cart_total() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'percent-off',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '50',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();

		$this->assertEqualsWithDelta( 10.0, WC()->cart->get_discount_total(), 0.001, 'percent 50% should discount $10' );
		$this->assertEquals( '10.00', wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ), 'percent 50% on $20 should total $10' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$coupon->delete( true );
	}

	/**
	 * @testdox Coupon sorting should preserve priority and sequential application-order behavior.
	 * @dataProvider data_provider_test_coupon_sorting_preserves_priority_contract
	 *
	 * @param string     $product_price      Product price.
	 * @param string     $sequential_setting Sequential discount setting value.
	 * @param array      $coupon_data         Coupon data keyed by fixture name.
	 * @param array      $application_order   Coupon fixture names in application order.
	 * @param array      $expected_discounts  Expected per-coupon discounts.
	 * @param string     $expected_cart_total Expected cart total.
	 * @param array|null $sort_priorities     Optional filtered priorities keyed by discount type.
	 */
	public function test_coupon_sorting_preserves_priority_contract(
		string $product_price,
		string $sequential_setting,
		array $coupon_data,
		array $application_order,
		array $expected_discounts,
		string $expected_cart_total,
		?array $sort_priorities = null
	): void {
		$result = $this->calculate_cart_coupon_scenario( $product_price, $sequential_setting, $coupon_data, $application_order, $sort_priorities );

		$this->assertSame( $expected_discounts, $result['discounts'], 'Each coupon should receive the discount implied by its effective calculation order.' );
		$this->assertSame( $expected_cart_total, $result['cart_total'], 'The cart total should reflect the expected coupon calculation order.' );
	}

	/**
	 * Data provider for coupon sorting priorities.
	 *
	 * @return array
	 */
	public function data_provider_test_coupon_sorting_preserves_priority_contract(): array {
		return array(
			'sequential 20% then 10%'          => array(
				'100.00',
				'yes',
				array(
					'high' => array(
						'discount_type' => 'percent',
						'coupon_amount' => '20',
					),
					'low'  => array(
						'discount_type' => 'percent',
						'coupon_amount' => '10',
					),
				),
				array( 'high', 'low' ),
				array(
					'high' => '20.00',
					'low'  => '8.00',
				),
				'72.00',
			),
			'sequential 10% then 20%'          => array(
				'100.00',
				'yes',
				array(
					'high' => array(
						'discount_type' => 'percent',
						'coupon_amount' => '20',
					),
					'low'  => array(
						'discount_type' => 'percent',
						'coupon_amount' => '10',
					),
				),
				array( 'low', 'high' ),
				array(
					'high' => '18.00',
					'low'  => '10.00',
				),
				'72.00',
			),
			// The 100.00 fixtures above hold the cart total steady in both orders, so these two prove
			// the calculation order also moves the total once intermediate rounding is in play.
			'sequential rounding 20% then 10%' => array(
				'12.34',
				'yes',
				array(
					'high' => array(
						'discount_type' => 'percent',
						'coupon_amount' => '20',
					),
					'low'  => array(
						'discount_type' => 'percent',
						'coupon_amount' => '10',
					),
				),
				array( 'high', 'low' ),
				array(
					'high' => '2.47',
					'low'  => '0.99',
				),
				'8.88',
			),
			'sequential rounding 10% then 20%' => array(
				'12.34',
				'yes',
				array(
					'high' => array(
						'discount_type' => 'percent',
						'coupon_amount' => '20',
					),
					'low'  => array(
						'discount_type' => 'percent',
						'coupon_amount' => '10',
					),
				),
				array( 'low', 'high' ),
				array(
					'high' => '2.22',
					'low'  => '1.23',
				),
				'8.89',
			),
			'non-sequential amount fallback'   => array(
				'100.00',
				'no',
				array(
					'large' => array(
						'discount_type' => 'fixed_cart',
						'coupon_amount' => '80',
					),
					'small' => array(
						'discount_type' => 'fixed_cart',
						'coupon_amount' => '30',
					),
				),
				array( 'large', 'small' ),
				array(
					'large' => '70.00',
					'small' => '30.00',
				),
				'0.00',
			),
			'standard coupon type priority'    => array(
				'100.00',
				'yes',
				array(
					'fixed'   => array(
						'discount_type' => 'fixed_cart',
						'coupon_amount' => '30',
					),
					'percent' => array(
						'discount_type' => 'percent',
						'coupon_amount' => '10',
					),
				),
				array( 'fixed', 'percent' ),
				array(
					'fixed'   => '30.00',
					'percent' => '10.00',
				),
				'60.00',
			),
			'usage-limit priority'             => array(
				'100.00',
				'yes',
				array(
					'broad'  => array(
						'discount_type'          => 'percent',
						'coupon_amount'          => '20',
						'limit_usage_to_x_items' => 2,
					),
					'narrow' => array(
						'discount_type'          => 'percent',
						'coupon_amount'          => '10',
						'limit_usage_to_x_items' => 1,
					),
				),
				array( 'broad', 'narrow' ),
				array(
					'broad'  => '18.00',
					'narrow' => '10.00',
				),
				'72.00',
			),
			'distinct filtered priorities'     => array(
				'100.00',
				'yes',
				array(
					'percent' => array(
						'discount_type' => 'percent',
						'coupon_amount' => '10',
					),
					'fixed'   => array(
						'discount_type' => 'fixed_cart',
						'coupon_amount' => '30',
					),
				),
				array( 'percent', 'fixed' ),
				array(
					'percent' => '7.00',
					'fixed'   => '30.00',
				),
				'63.00',
				array(
					'fixed_cart' => 1,
					'percent'    => 2,
				),
			),
			'equal filtered priorities'        => array(
				'100.00',
				'yes',
				array(
					'fixed'   => array(
						'discount_type' => 'fixed_cart',
						'coupon_amount' => '30',
					),
					'percent' => array(
						'discount_type' => 'percent',
						'coupon_amount' => '10',
					),
				),
				array( 'fixed', 'percent' ),
				array(
					'fixed'   => '30.00',
					'percent' => '7.00',
				),
				'63.00',
				array(
					'fixed_cart' => 5,
					'percent'    => 5,
				),
			),
		);
	}

	/**
	 * Calculate normalized totals for a cart coupon scenario.
	 *
	 * @param string     $product_price      Product price.
	 * @param string     $sequential_setting Sequential discount setting value.
	 * @param array      $coupon_data         Coupon data keyed by fixture name.
	 * @param array      $application_order   Coupon fixture names in application order.
	 * @param array|null $sort_priorities     Optional filtered priorities keyed by discount type.
	 * @return array
	 */
	private function calculate_cart_coupon_scenario( string $product_price, string $sequential_setting, array $coupon_data, array $application_order, ?array $sort_priorities ): array {
		update_option( 'woocommerce_calc_discounts_sequentially', $sequential_setting );
		update_option( 'woocommerce_calc_taxes', 'no' );

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => $product_price ) );
		$coupons = array();
		foreach ( $coupon_data as $coupon_key => $data ) {
			$coupons[ $coupon_key ] = WC_Helper_Coupon::create_coupon( 'test-' . $coupon_key, $data );
		}

		$sort_filter = null;
		if ( null !== $sort_priorities ) {
			$sort_filter = static function ( $sort, $coupon ) use ( $sort_priorities ) {
				return $sort_priorities[ $coupon->get_discount_type() ] ?? $sort;
			};
			add_filter( 'woocommerce_coupon_sort', $sort_filter, 10, 2 );
		}

		WC()->cart->add_to_cart( $product->get_id() );
		foreach ( $application_order as $coupon_key ) {
			WC()->cart->apply_coupon( $coupons[ $coupon_key ]->get_code() );
		}
		WC()->cart->calculate_totals();

		if ( null !== $sort_filter ) {
			remove_filter( 'woocommerce_coupon_sort', $sort_filter, 10 );
		}

		$discounts = array();
		foreach ( $coupons as $coupon_key => $coupon ) {
			$discounts[ $coupon_key ] = wc_format_decimal( WC()->cart->get_coupon_discount_amount( $coupon->get_code() ), 2 );
		}

		return array(
			'discounts'  => $discounts,
			'cart_total' => wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ),
		);
	}

	/**
	 * A fixed_product $7 coupon on a $20 product yields a $7 discount and $13 total.
	 */
	public function test_fixed_product_coupon_discounts_cart_total() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'fixed-product-off',
			array(
				'discount_type' => 'fixed_product',
				'coupon_amount' => '7',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();

		$this->assertEqualsWithDelta( 7.0, WC()->cart->get_discount_total(), 0.001, 'fixed_product $7 should discount $7' );
		$this->assertEquals( '13.00', wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ), 'fixed_product $7 on $20 should total $13' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$coupon->delete( true );
	}

	/**
	 * Removing an applied coupon restores the cart to its undiscounted total.
	 */
	public function test_cart_total_restored_after_coupon_removed() {
		update_option( 'woocommerce_calc_taxes', 'no' );
		WC()->cart->empty_cart();

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$coupon  = WC_Helper_Coupon::create_coupon(
			'fixed-cart-restore',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '5',
			)
		);

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();

		// Sanity: coupon is applied.
		$this->assertEquals( '15.00', wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ), 'coupon should reduce total to $15' );

		// Act: remove the coupon.
		WC()->cart->remove_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();

		// Assert: total restored to base, discount cleared.
		$this->assertEqualsWithDelta( 0.0, WC()->cart->get_discount_total(), 0.001, 'discount total should be cleared after removal' );
		$this->assertEquals( '20.00', wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ), 'total should return to $20 after coupon removed' );

		WC()->cart->empty_cart();
		$product->delete( true );
		$coupon->delete( true );
	}

	/**
	 * @testdox A fee's taxes are rounded per line, so the order's tax rows match its fee lines.
	 */
	public function test_fee_taxes_are_rounded_per_line(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'no' );
		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '5.0000',
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => '1',
				'tax_rate_order'    => '1',
			)
		);
		// 5% of 1.11 is 0.0555.
		add_action( 'woocommerce_cart_calculate_fees', fn( $cart ) => $cart->add_fee( 'Handling', 1.11, true ) );
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '10' ) );

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$this->assertEqualsWithDelta( 0.06, WC()->cart->get_fee_taxes()[ $rate_id ], 0.000001, 'Fee tax rounded to a whole cent' );
		$this->assertEqualsWithDelta( 0.06, current( WC()->cart->get_fees() )->tax_data[ $rate_id ], 0.000001, 'Fee line tax rounded to a whole cent' );
	}

	/**
	 * @testdox A fixed cart coupon larger than the cart stops at the line price when removing the base tax leaves half a cent.
	 */
	public function test_fixed_cart_coupon_stops_at_line_price_with_half_cent_price(): void {
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_tax_based_on', TaxBasedOn::SHIPPING );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'no' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '0',
				'tax_rate_order'    => '1',
			)
		);
		add_filter( 'woocommerce_customer_taxable_address', fn() => array( 'FR', '', '75001', 'Paris' ) );
		// The fee keeps the cart total above zero, where it is floored, so line totals show in it.
		add_action( 'woocommerce_cart_calculate_fees', fn( $cart ) => $cart->add_fee( 'Handling', 10 ) );

		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 9.99,
				'price'         => 9.99,
			)
		);
		$coupon  = WC_Helper_Coupon::create_coupon(
			'fixed-cart-25',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '25',
			)
		);

		WC()->cart->empty_cart();
		$item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();

		$this->assertNotEmpty( WC_Tax::get_base_tax_rates(), 'The base country should have a tax rate' );
		$this->assertEmpty( WC_Tax::get_rates( '', WC()->customer ), 'The customer location should have no tax rate' );
		// £9.99 less the 20% base tax: the £1.665 tax rounds half up, so the line price is £8.32.
		$this->assertEquals( '8.32', wc_format_decimal( WC()->cart->get_discount_total(), 2 ), 'The discount should stop at the line price' );
		$this->assertEqualsWithDelta( 0.0, WC()->cart->get_cart()[ $item_key ]['line_total'], 0.001, 'The line total should not go below zero' );
		$this->assertEquals( '10.00', wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ), 'Only the fee should remain to pay' );
	}

	/**
	 * @testdox A $discount_type coupon of $amount discounts only the positive line and leaves the negative-priced line at its price.
	 * @testWith ["fixed_cart", "1", "24.00"]
	 *           ["fixed_cart", "100", "5.00"]
	 *           ["percent", "10", "23.00"]
	 *           ["fixed_product", "1", "24.00"]
	 *
	 * @param string $discount_type  Coupon discount type.
	 * @param string $amount         Coupon amount.
	 * @param string $expected_total Expected cart total.
	 */
	public function test_coupon_leaves_negative_priced_line_at_its_price( string $discount_type, string $amount, string $expected_total ): void {
		update_option( 'woocommerce_calc_taxes', 'no' );
		// The fee keeps the cart total above zero, where it is floored, so line totals show in it.
		add_action( 'woocommerce_cart_calculate_fees', fn( $cart ) => $cart->add_fee( 'Handling', 10 ) );

		$product          = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 20,
				'price'         => 20,
			)
		);
		$negative_product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => -5,
				'price'         => -5,
			)
		);
		$coupon           = WC_Helper_Coupon::create_coupon(
			'negative-line-coupon',
			array(
				'discount_type' => $discount_type,
				'coupon_amount' => $amount,
			)
		);

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$negative_item_key = WC()->cart->add_to_cart( $negative_product->get_id(), 1 );
		WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();

		$this->assertEqualsWithDelta( -5.0, WC()->cart->get_cart()[ $negative_item_key ]['line_total'], 0.001, 'The negative-priced line should keep its price' );
		$this->assertEquals( $expected_total, wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ), 'The coupon should discount only the positive line' );
	}

	/**
	 * @testdox A negative fee takes $expected_fee_tax tax off inherit shipping charging $shipping_tax tax when no product in the cart is taxable.
	 * @testWith ["0.00", "0.00"]
	 *           ["2.00", "-1.00"]
	 *
	 * @param string $shipping_tax     Tax the shipping rate charges; per-item shipping can tax an untaxed product's shipping.
	 * @param string $expected_fee_tax Expected fee tax.
	 */
	public function test_negative_fee_tax_on_inherit_shipping_without_taxable_products( string $shipping_tax, string $expected_fee_tax ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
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

		WC()->shipping()->enabled = true;
		WC_Helper_Shipping::create_simple_flat_rate( 10 );
		add_filter(
			'woocommerce_package_rates',
			function ( $rates ) use ( $shipping_tax, $tax_rate_id ) {
				foreach ( $rates as $rate ) {
					$rate->set_taxes( (float) $shipping_tax ? array( $tax_rate_id => (float) $shipping_tax ) : array() );
				}
				return $rates;
			}
		);
		add_action( 'woocommerce_cart_calculate_fees', fn( $cart ) => $cart->add_fee( 'Discount', -10, true ) );

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );
		$product->set_tax_status( \Automattic\WooCommerce\Enums\ProductTaxStatus::NONE );
		$product->save();

		try {
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate' ) );
			WC()->cart->calculate_totals();
		} finally {
			WC_Helper_Shipping::delete_simple_flat_rate();
		}

		$this->assertEquals( '10.00', wc_format_decimal( WC()->cart->get_shipping_total(), 2 ), 'Shipping should be added to the cart' );
		$this->assertEquals( $shipping_tax, wc_format_decimal( WC()->cart->get_shipping_tax(), 2 ), 'Shipping should keep the tax its rate charges' );
		$this->assertEquals( $expected_fee_tax, wc_format_decimal( WC()->cart->get_fee_tax(), 2 ), 'The fee should only take tax off shipping that is taxed' );
	}

	/**
	 * @testdox A negative fee spreads over inherit shipping with the class the cart taxes shipping with, when the shipping rate is $shipping_rate_class.
	 * @testWith ["standard", "2.00", "-0.75"]
	 *           ["reduced-rate", "0.00", "-0.41"]
	 *
	 * The cart has a reduced-rate product added before a standard one, and only one of the two rates applies to shipping.
	 * The cart taxes shipping as standard (standard comes first), so the fee should spread over it the same way, as orders do.
	 * Standard rate shipping: each line takes a third of the fee, at 5% + 20% + 20% (-0.08 - 0.67).
	 * Reduced rate shipping: standard shipping is untaxed, so only the products count (-0.08 - 0.33).
	 *
	 * @param string $shipping_rate_class   Class of the only rate whose Shipping box is checked.
	 * @param string $expected_shipping_tax Expected shipping tax.
	 * @param string $expected_fee_tax      Expected fee tax.
	 */
	public function test_negative_fee_tax_on_inherit_shipping_with_mixed_product_classes( string $shipping_rate_class, string $expected_shipping_tax, string $expected_fee_tax ): void {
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
					'tax_rate_state'    => '',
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

		WC()->shipping()->enabled = true;
		WC_Helper_Shipping::create_simple_flat_rate( 10 );
		add_action( 'woocommerce_cart_calculate_fees', fn( $cart ) => $cart->add_fee( 'Discount', -5, true ) );

		$reduced_product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );
		$reduced_product->set_tax_class( 'reduced-rate' );
		$reduced_product->save();
		$standard_product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 10 ) );

		try {
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $reduced_product->get_id(), 1 );
			WC()->cart->add_to_cart( $standard_product->get_id(), 1 );
			WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate' ) );
			WC()->cart->calculate_totals();
		} finally {
			WC_Helper_Shipping::delete_simple_flat_rate();
		}

		$this->assertEquals( $expected_shipping_tax, wc_format_decimal( WC()->cart->get_shipping_tax(), 2 ), 'Shipping should use the standard class rate that applies to shipping' );
		$this->assertEquals( $expected_fee_tax, wc_format_decimal( WC()->cart->get_fee_tax(), 2 ), 'The fee should spread over shipping the same way the cart taxes it' );
	}

	/**
	 * @testdox A negative fee only takes tax off Standard class shipping when the standard rate applies to shipping: $rate_applies_to_shipping.
	 * @testWith [false, "0.00", "-0.27"]
	 *           [true, "0.60", "-0.47"]
	 *
	 * The "Shipping tax class" setting is Standard and the product is in Reduced rate (4%), with Standard at 6%.
	 * The product (20) takes 2/3 of the -10 fee at 4% (-0.27). Shipping (10) takes 1/3 at 6% (-0.20), but only when it's taxed.
	 *
	 * @param bool   $rate_applies_to_shipping Whether the standard rate's Shipping box is checked.
	 * @param string $expected_shipping_tax    Expected shipping tax.
	 * @param string $expected_fee_tax         Expected fee tax.
	 */
	public function test_negative_fee_tax_on_standard_class_shipping( bool $rate_applies_to_shipping, string $expected_shipping_tax, string $expected_fee_tax ): void {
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

		WC()->shipping()->enabled = true;
		WC_Helper_Shipping::create_simple_flat_rate( 10 );
		add_action( 'woocommerce_cart_calculate_fees', fn( $cart ) => $cart->add_fee( 'Discount', -10, true ) );

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) );
		$product->set_tax_class( 'reduced-rate' );
		$product->save();

		try {
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate' ) );
			WC()->cart->calculate_totals();
		} finally {
			WC_Helper_Shipping::delete_simple_flat_rate();
		}

		$this->assertEquals( $expected_shipping_tax, wc_format_decimal( WC()->cart->get_shipping_tax(), 2 ), 'Shipping should only be taxed when the standard rate applies to shipping' );
		$this->assertEquals( $expected_fee_tax, wc_format_decimal( WC()->cart->get_fee_tax(), 2 ), 'The fee should only take tax off shipping that is taxed' );
	}
}
