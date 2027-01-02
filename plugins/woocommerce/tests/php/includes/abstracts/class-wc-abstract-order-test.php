<?php
/**
 * Class WC_Abstract_Order file.
 *
 * @package WooCommerce\Tests\Abstracts
 */

use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareUnitTestSuiteTrait;
use Automattic\WooCommerce\Testing\Tools\CodeHacking\Hacks\FunctionsMockerHack;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Enums\TaxBasedOn;

// phpcs:disable Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps -- Backward compatibility.
/**
 * Class WC_Abstract_Order.
 */
class WC_Abstract_Order_Test extends WC_Unit_Test_Case {

	use CogsAwareUnitTestSuiteTrait;

	/**
	 * Post statuses registered during a test, to clean up on tear down.
	 *
	 * @var string[]
	 */
	private $registered_order_statuses = array();

	/**
	 * @testdox Order coupon amounts and totals respect the filtered VAT exemption when applied and recalculated.
	 * @testWith ["yes", "yes", null, true]
	 *           ["no", "yes", null, true]
	 *           ["yes", "no", true, true]
	 *           ["no", "no", true, true]
	 *           ["yes", "yes", false, false]
	 *           ["no", "yes", false, false]
	 *           ["yes", "no", null, false]
	 *           ["no", "no", null, false]
	 *
	 * @param string    $prices_include_tax Whether store prices include tax.
	 * @param string    $exemption_meta     Stored order VAT exemption.
	 * @param bool|null $filtered_exemption Optional filter override.
	 * @param bool      $is_exempt          Expected effective exemption.
	 */
	public function test_coupon_amounts_respect_order_vat_exemption( string $prices_include_tax, string $exemption_meta, ?bool $filtered_exemption, bool $is_exempt ): void {
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'base' );

		WC_Tax::_insert_tax_rate(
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

		$product = WC_Helper_Product::create_simple_product();
		$order   = wc_create_order();
		$order->update_meta_data( 'is_vat_exempt', $exemption_meta );
		$order->add_product(
			$product,
			1,
			array(
				'subtotal' => 100,
				'total'    => 100,
			)
		);

		if ( null !== $filtered_exemption ) {
			add_filter(
				'woocommerce_order_is_vat_exempt',
				static function ( $exempt, $filtered_order ) use ( $order, $filtered_exemption ) {
					return $filtered_order->get_id() === $order->get_id() ? $filtered_exemption : $exempt;
				},
				10,
				2
			);
		}

		$order->calculate_totals();
		$coupon = new WC_Coupon();
		$coupon->set_code( 'vat-exemption-coupon' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 20 );
		$coupon->save();

		$this->assertTrue( $order->apply_coupon( $coupon ), 'The percentage coupon should apply successfully.' );

		foreach ( array( 'applied', 'recalculated' ) as $operation ) {
			if ( 'recalculated' === $operation ) {
				$order = wc_get_order( $order->get_id() );
				$order->recalculate_coupons();
			}

			$coupon_items = $order->get_items( 'coupon' );
			$coupon_item  = reset( $coupon_items );
			$this->assertEquals( 20, $coupon_item->get_discount(), "The $operation coupon should discount the net subtotal by 20%." );
			$this->assertEquals( $is_exempt ? 0 : 4, $coupon_item->get_discount_tax(), "The $operation coupon tax should respect the effective exemption." );
			$this->assertEquals( 20, $order->get_discount_total(), "The $operation order should retain the complete discount." );
			$this->assertEquals( $is_exempt ? 0 : 4, $order->get_discount_tax(), "The $operation order discount tax should match the coupon." );
			$this->assertEquals( $is_exempt ? 80 : 96, $order->get_total(), "The $operation order should have the correct discounted total." );
		}
	}

	/**
	 * @testdox Recalculating coupons reuses an unsaved coupon item instead of adding a duplicate.
	 */
	public function test_recalculate_coupons_reuses_unsaved_coupon_item(): void {
		$product = WC_Helper_Product::create_simple_product();
		$order   = wc_create_order();
		$order->add_product(
			$product,
			1,
			array(
				'subtotal' => 100,
				'total'    => 100,
			)
		);
		$order->save();

		$coupon = new WC_Coupon();
		$coupon->set_code( 'unsaved-coupon-item' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();

		$coupon_item = new WC_Order_Item_Coupon();
		$coupon_item->set_code( 'unsaved-coupon-item' );
		$order->add_item( $coupon_item );

		$order->recalculate_coupons();

		$coupon_items = $order->get_items( 'coupon' );
		$this->assertCount( 1, $coupon_items, 'The unsaved coupon item should not be duplicated.' );
		$this->assertEquals( 10, reset( $coupon_items )->get_discount(), 'The coupon discount should be set on the existing item.' );
	}

	/**
	 * @testdox A reused unsaved coupon item keeps its coupon definition after the coupon is deleted.
	 */
	public function test_recalculate_coupons_stores_coupon_info_on_reused_unsaved_item(): void {
		$product = WC_Helper_Product::create_simple_product();
		$order   = wc_create_order();
		$order->add_product(
			$product,
			1,
			array(
				'subtotal' => 100,
				'total'    => 100,
			)
		);
		$order->save();

		$coupon = new WC_Coupon();
		$coupon->set_code( 'unsaved-coupon-info' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();

		$coupon_item = new WC_Order_Item_Coupon();
		$coupon_item->set_code( 'unsaved-coupon-info' );
		$order->add_item( $coupon_item );
		$order->recalculate_coupons();
		$order->save();

		$coupon->delete( true );
		$line_item = current( $order->get_items() );
		$line_item->set_subtotal( 200 );
		$line_item->set_total( 200 );
		$line_item->save();

		$order = wc_get_order( $order->get_id() );
		$order->recalculate_coupons();

		$this->assertCount( 1, $order->get_items( 'coupon' ), 'The coupon item should not be duplicated.' );
		$this->assertEquals( 20, $order->get_discount_total(), 'The deleted percentage coupon should still apply 10% from its stored definition.' );
	}

	/**
	 * @testdox Recalculating coupons keeps the coupon definition already stored on an unsaved coupon item.
	 */
	public function test_recalculate_coupons_keeps_existing_coupon_info_on_unsaved_item(): void {
		$product = WC_Helper_Product::create_simple_product();
		$order   = wc_create_order();
		$order->add_product(
			$product,
			1,
			array(
				'subtotal' => 100,
				'total'    => 100,
			)
		);
		$order->save();

		$coupon = new WC_Coupon();
		$coupon->set_code( 'unsaved-existing-info' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		$original_info = $coupon->get_short_info();

		$coupon->set_amount( 25 );
		$coupon->save();

		$coupon_item = new WC_Order_Item_Coupon();
		$coupon_item->set_code( 'unsaved-existing-info' );
		$coupon_item->add_meta_data( 'coupon_info', $original_info );
		$order->add_item( $coupon_item );
		$order->recalculate_coupons();

		$coupon_item = current( $order->get_items( 'coupon' ) );
		$this->assertCount( 1, $coupon_item->get_meta( 'coupon_info', false ), 'Only one coupon_info entry should be stored.' );
		$this->assertSame( $original_info, $coupon_item->get_meta( 'coupon_info' ), 'The stored coupon definition should not be replaced.' );
	}

	/**
	 * @testdox Recalculating coupons discounts each unsaved line item without failing.
	 */
	public function test_recalculate_coupons_with_unsaved_line_items(): void {
		$product = WC_Helper_Product::create_simple_product();
		$coupon  = new WC_Coupon();
		$coupon->set_code( 'unsaved-line-items' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();

		$order = new WC_Order();
		foreach ( array( 100, 50 ) as $total ) {
			$line_item = new WC_Order_Item_Product();
			$line_item->set_product( $product );
			$line_item->set_quantity( 1 );
			$line_item->set_subtotal( $total );
			$line_item->set_total( $total );
			$order->add_item( $line_item );
		}
		$coupon_item = new WC_Order_Item_Coupon();
		$coupon_item->set_code( 'unsaved-line-items' );
		$order->add_item( $coupon_item );

		$order->recalculate_coupons();

		$line_totals = array_map(
			fn( $item ) => (float) $item->get_total(),
			array_values( $order->get_items() )
		);
		$this->assertEqualsCanonicalizing( array( 90.0, 45.0 ), $line_totals, 'Each unsaved line item should get its own discount.' );
		$this->assertCount( 1, $order->get_items( 'coupon' ), 'The coupon item should not be duplicated.' );
		$this->assertEquals( 15, $order->get_discount_total() );
	}

	/**
	 * @testdox Order and refund defaults capture the store tax mode without pending changes.
	 * @dataProvider provide_order_tax_defaults
	 *
	 * @param string $order_class Order class.
	 * @param string $tax_mode Store tax mode.
	 * @param bool   $expected Expected order tax mode.
	 * @phpstan-param class-string<WC_Abstract_Order> $order_class
	 */
	public function test_constructor_initializes_prices_include_tax( string $order_class, string $tax_mode, bool $expected ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', $tax_mode );
		$sut = new $order_class();

		$this->assertSame( $expected, $sut->get_prices_include_tax( 'edit' ) );
		$this->assertArrayNotHasKey( 'prices_include_tax', $sut->get_changes(), 'Initialization must not be a pending edit.' );

		update_option( 'woocommerce_prices_include_tax', 'yes' === $tax_mode ? 'no' : 'yes' );
		$this->assertSame( $expected, $sut->get_prices_include_tax( 'edit' ), 'The default must be captured at construction, not at read time.' );
	}

	/**
	 * Provides order classes and store tax modes.
	 *
	 * @return array<string, array{class-string<WC_Abstract_Order>, string, bool}>
	 */
	public static function provide_order_tax_defaults(): array {
		return array(
			'inclusive order'  => array( WC_Order::class, 'yes', true ),
			'exclusive order'  => array( WC_Order::class, 'no', false ),
			'inclusive refund' => array( WC_Order_Refund::class, 'yes', true ),
			'exclusive refund' => array( WC_Order_Refund::class, 'no', false ),
		);
	}

	/**
	 * @testdox CRUD persists the initial tax mode or explicit override independently of later store settings.
	 * @dataProvider provide_order_tax_persistence
	 *
	 * @param string    $tax_mode Store tax mode at construction.
	 * @param bool|null $override Explicit tax mode, or null to leave the default untouched.
	 * @param bool      $expected Expected persisted tax mode.
	 */
	public function test_prices_include_tax_persists_initial_value( string $tax_mode, ?bool $override, bool $expected ): void {
		$sut = null;

		try {
			update_option( 'woocommerce_calc_taxes', 'yes' );
			update_option( 'woocommerce_prices_include_tax', $tax_mode );
			$sut = new WC_Order();
			if ( null !== $override ) {
				$sut->set_prices_include_tax( $override );
			}
			update_option( 'woocommerce_prices_include_tax', $expected ? 'no' : 'yes' );
			$sut->save();

			$reloaded_order = new WC_Order( $sut->get_id() );
			$this->assertSame( $expected, $reloaded_order->get_prices_include_tax( 'edit' ), 'Saving and loading must preserve the order value, not use the current store setting.' );
			$this->assertArrayNotHasKey( 'prices_include_tax', $reloaded_order->get_changes(), 'Loading a persisted value must not mark it as changed.' );
		} finally {
			if ( $sut ) {
				$sut->delete( true );
			}
		}
	}

	/**
	 * Provides tax defaults and explicit overrides.
	 *
	 * @return array<string, array{string, bool|null, bool}>
	 */
	public static function provide_order_tax_persistence(): array {
		return array(
			'inclusive default' => array( 'yes', null, true ),
			'exclusive default' => array( 'no', null, false ),
			'explicit false'    => array( 'yes', false, false ),
			'explicit true'     => array( 'no', true, true ),
		);
	}

	/**
	 * @testdox Refund creation preserves the parent order tax mode despite a different store default.
	 * @dataProvider provide_order_tax_persistence
	 *
	 * @param string    $tax_mode Store tax mode at parent construction.
	 * @param bool|null $override Explicit parent tax mode, or null for the default.
	 * @param bool      $expected Expected refund tax mode.
	 */
	public function test_refund_inherits_parent_prices_include_tax( string $tax_mode, ?bool $override, bool $expected ): void {
		$order = null;
		$sut   = null;

		// This persistence test must not leave email logs for subsequent logging tests.
		add_filter( 'woocommerce_email_log_enabled', '__return_false' );

		try {
			update_option( 'woocommerce_calc_taxes', 'yes' );
			update_option( 'woocommerce_prices_include_tax', $tax_mode );
			$order = new WC_Order();
			if ( null !== $override ) {
				$order->set_prices_include_tax( $override );
			}
			$order->set_total( '10' );
			$order->save();
			update_option( 'woocommerce_prices_include_tax', $expected ? 'no' : 'yes' );

			$sut = wc_create_refund(
				array(
					'order_id' => $order->get_id(),
					'amount'   => 1,
				)
			);
			$this->assertInstanceOf( WC_Order_Refund::class, $sut );
			$reloaded_refund = new WC_Order_Refund( $sut->get_id() );
			$this->assertSame( $expected, $reloaded_refund->get_prices_include_tax( 'edit' ) );
			$this->assertArrayNotHasKey( 'prices_include_tax', $reloaded_refund->get_changes() );
		} finally {
			if ( $sut instanceof WC_Order_Refund ) {
				$sut->delete( true );
			}
			if ( $order ) {
				$order->delete( true );
			}
		}
	}

	/**
	 * Runs after each test.
	 */
	public function tearDown(): void {
		// register_post_status() mutates the global registry, which WP_UnitTestCase does not restore.
		foreach ( $this->registered_order_statuses as $status ) {
			unset( $GLOBALS['wp_post_statuses'][ $status ] );
		}
		$this->registered_order_statuses = array();

		parent::tearDown();
	}

	/**
	 * Test when rounding is different when doing per line and in subtotal.
	 */
	public function test_order_calculate_26582() {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '15.0000',
			'tax_rate_name'     => 'tax',
			'tax_rate_priority' => '1',
			'tax_rate_order'    => '1',
		);
		WC_Tax::_insert_tax_rate( $tax_rate );

		$product1 = WC_Helper_Product::create_simple_product();
		$product1->set_regular_price( 99.48 );
		$product1->save();

		$product2 = WC_Helper_Product::create_simple_product();
		$product2->set_regular_price( 108.68 );
		$product2->save();

		$order = new WC_Order();
		$order->add_product( $product1, 6 );
		$order->add_product( $product2, 6 );
		$order->save();

		$this->order_calculate_rounding_line( $order );
		$this->order_calculate_rounding_subtotal( $order );
	}

	/**
	 * Helper method to test rounding per line for `test_order_calculate_26582`.
	 *
	 * @param WC_Order $order Order object.
	 */
	private function order_calculate_rounding_line( $order ) {
		update_option( 'woocommerce_tax_round_at_subtotal', 'no' );

		$order->calculate_totals( true );

		$this->assertEquals( 1086.06, $order->get_subtotal() );
		$this->assertEquals( 162.90, $order->get_total_tax() );
		$this->assertEquals( 1248.96, $order->get_total() );
	}

	/**
	 * Helper method to test rounding at subtotal for `test_order_calculate_26582`.
	 *
	 * @param WC_Order $order Order object.
	 */
	private function order_calculate_rounding_subtotal( $order ) {
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );

		$order->calculate_totals( true );

		$this->assertEquals( 1086.05, $order->get_subtotal() );
		$this->assertEquals( 162.91, $order->get_total_tax() );
		$this->assertEquals( 1248.96, $order->get_total() );
	}

	/**
	 * Test that coupon taxes are not affected by logged in admin user.
	 */
	public function test_apply_coupon_for_correct_location_taxes() {
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		update_option( 'woocommerce_calc_taxes', 'yes' );

		$password = wp_generate_password( 8, false, false );
		$admin_id = wp_insert_user(
			array(
				'user_login' => "test_admin$password",
				'user_pass'  => $password,
				'user_email' => "admin$password@example.com",
				'role'       => 'administrator',
			)
		);

		update_user_meta( $admin_id, 'billing_country', 'MV' );
		// Different than customer's address and base location.
		wp_set_current_user( $admin_id );
		WC()->customer = null;
		WC()->initialize_cart();

		update_option( 'woocommerce_default_country', 'IN:AP' );

		$tax_rate = array(
			'tax_rate_country' => 'IN',
			'tax_rate_state'   => '',
			'tax_rate'         => '25.0000',
			'tax_rate_name'    => 'tax',
			'tax_rate_order'   => '1',
			'tax_rate_class'   => '',
		);
		WC_Tax::_insert_tax_rate( $tax_rate );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->save();

		$order = wc_create_order();
		$order->set_billing_country( 'IN' );
		$order->add_product( $product, 1 );
		$order->save();
		$order->calculate_totals();

		$this->assertEquals( 100, $order->get_total() );
		$this->assertEquals( 80, $order->get_subtotal() );
		$this->assertEquals( 20, $order->get_total_tax() );

		$coupon = new WC_Coupon();
		$coupon->set_code( '10off' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();

		$order->apply_coupon( '10off' );

		$this->assertEquals( 8, $order->get_discount_total() );
		$this->assertEquals( 90, $order->get_total() );
		$this->assertEquals( 18, $order->get_total_tax() );
		$this->assertEquals( 2, $order->get_discount_tax() );
	}

	/**
	 * @testdox A fixed cart coupon applied to an order records no more than the line price when removing the base tax leaves half a cent.
	 */
	public function test_apply_fixed_cart_coupon_records_line_price_with_half_cent_price(): void {
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_tax_based_on', TaxBasedOn::SHIPPING );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'no' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'US',
				'tax_rate_state'   => '',
				'tax_rate'         => '20.0000',
				'tax_rate_name'    => 'VAT',
				'tax_rate_order'   => '1',
				'tax_rate_class'   => '',
			)
		);
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 9.99,
				'price'         => 9.99,
			)
		);
		WC_Helper_Coupon::create_coupon(
			'fixed-cart-25',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '25',
			)
		);

		$order = wc_create_order();
		$order->set_billing_country( 'FR' );
		$order->set_shipping_country( 'FR' );
		$order->add_product( $product, 1 );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_total( 10 );
		$order->add_item( $shipping );
		$order->calculate_totals();

		$this->assertTrue( $order->apply_coupon( 'fixed-cart-25' ), 'The coupon should apply to the order' );
		$coupon_items = array_values( $order->get_items( 'coupon' ) );
		// £9.99 less the 20% base tax: the £1.665 tax rounds half up, so the line price is £8.32.
		$this->assertEquals( 8.32, $coupon_items[0]->get_discount(), 'The coupon should record no more than the line price' );
		$this->assertEquals( 10, $order->get_total(), 'Only shipping should remain to pay' );
	}

	/**
	 * @testdox 'add_product' passes the order supplied in '$args' to 'wc_get_price_excluding_tax', and uses the obtained price as total and subtotal for the line item.
	 */
	public function test_add_product_passes_order_to_wc_get_price_excluding_tax() {
		$product_passed_to_get_price = false;
		$args_passed_to_get_price    = false;

		FunctionsMockerHack::add_function_mocks(
			array(
				'wc_get_price_excluding_tax' => function ( $product, $args = array() ) use ( &$product_passed_to_get_price, &$args_passed_to_get_price ) {
						$product_passed_to_get_price = $product;
						$args_passed_to_get_price    = $args;

						return 1234;
				},
			)
		);

		//phpcs:disable Squiz.Commenting
		$order_item = new class() extends WC_Order_Item_Product {
			public $passed_props;

			public function set_props( $args, $context = 'set' ) {
				$this->passed_props = $args;
			}
		};
		//phpcs:enable Squiz.Commenting

		$this->register_legacy_proxy_class_mocks(
			array( 'WC_Order_Item_Product' => $order_item )
		);

		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->save();

		$order = wc_create_order();

		$order->add_product( $product, 1, array( 'order' => $order ) );

		$this->assertSame( $product, $product_passed_to_get_price );
		$this->assertSame( $order, $args_passed_to_get_price['order'] );
		$this->assertEquals( 1234, $order_item->passed_props['total'] );
		$this->assertEquals( 1234, $order_item->passed_props['subtotal'] );
	}

	/**
	 * Test get coupon usage count across statuses.
	 */
	public function test_apply_coupon_across_status() {
		$coupon_code = 'coupon_test_count_across_status';
		$coupon      = WC_Helper_Coupon::create_coupon( $coupon_code );
		$this->assertEquals( 0, $coupon->get_usage_count() );

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$order->apply_coupon( $coupon_code );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );

		// Change order status to anything other than cancelled should not change coupon count.
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );

		// Cancelling order should reduce coupon count.
		$order->set_status( OrderStatus::CANCELLED );
		$order->save();
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );

		// Failed order should reduce coupon count.
		$order->set_status( OrderStatus::FAILED );
		$order->save();
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );

		// Trashed order should reduce coupon count.
		$order->delete();
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );
	}

	/**
	 * Test get multiple coupon usage count across statuses.
	 */
	public function test_apply_coupon_multiple_across_status() {
		$coupon_code_1 = 'coupon_test_count_across_status_1';
		$coupon_code_2 = 'coupon_test_count_across_status_2';
		$coupon_code_3 = 'coupon_test_count_across_status_3';
		WC_Helper_Coupon::create_coupon( $coupon_code_1 );
		WC_Helper_Coupon::create_coupon( $coupon_code_2 );
		WC_Helper_Coupon::create_coupon( $coupon_code_3 );

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$order->apply_coupon( $coupon_code_1 );
		$order->apply_coupon( $coupon_code_2 );
		$order->apply_coupon( $coupon_code_3 );

		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code_1 ) )->get_usage_count() );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code_2 ) )->get_usage_count() );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code_3 ) )->get_usage_count() );

		// Change order status to anything other than cancelled should not change coupon count.
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code_1 ) )->get_usage_count() );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code_2 ) )->get_usage_count() );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code_3 ) )->get_usage_count() );

		// Cancelling order should reduce coupon count.
		$order->set_status( OrderStatus::CANCELLED );
		$order->save();
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code_1 ) )->get_usage_count() );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code_2 ) )->get_usage_count() );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code_3 ) )->get_usage_count() );

		// Failed order should reduce coupon count.
		$order->set_status( OrderStatus::FAILED );
		$order->save();
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code_1 ) )->get_usage_count() );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code_2 ) )->get_usage_count() );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code_3 ) )->get_usage_count() );

		// Trashed order should reduce coupon count.
		$order->delete();
		$order->save();
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code_1 ) )->get_usage_count() );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code_2 ) )->get_usage_count() );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code_3 ) )->get_usage_count() );
	}

	/**
	 * Test apply_coupon() stores coupon meta data.
	 * See: https://github.com/woocommerce/woocommerce/issues/28166.
	 */
	public function test_apply_coupon_stores_meta_data() {
		$coupon_code = 'coupon_test_meta_data';
		$coupon      = WC_Helper_Coupon::create_coupon( $coupon_code );
		$order       = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$order->apply_coupon( $coupon_code );

		$coupon_items = $order->get_items( 'coupon' );
		$this->assertCount( 1, $coupon_items );

		$coupon_info = ( current( $coupon_items ) )->get_meta( 'coupon_info' );
		$this->assertNotEmpty( $coupon_info, 'WC_Order_Item_Coupon missing `coupon_info` meta.' );
		$coupon_info = json_decode( $coupon_info, true );
		$this->assertEquals( $coupon->get_id(), $coupon_info[0] );
		$this->assertEquals( $coupon_code, $coupon_info[1] );
	}

	/**
	 * Data provider for refund coupon tests.
	 *
	 * @return array
	 */
	public function provide_refund_parent_customer_ids(): array {
		return array(
			'guest parent order'      => array( 0 ),
			'registered parent order' => array( 1 ),
		);
	}

	/**
	 * Create a refund for one line item of a new order.
	 *
	 * @param int $customer_id Customer ID of the parent order.
	 * @return WC_Order_Refund
	 */
	private function create_line_item_refund( int $customer_id ): WC_Order_Refund {
		$order = WC_Helper_Order::create_order( $customer_id );
		$item  = current( $order->get_items() );

		return wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $item->get_total(),
				'line_items' => array(
					$item->get_id() => array(
						'qty'          => $item->get_quantity(),
						'refund_total' => $item->get_total(),
					),
				),
			)
		);
	}

	/**
	 * @testdox Applying a coupon to a refund returns an error and records no coupon usage.
	 * @dataProvider provide_refund_parent_customer_ids
	 *
	 * @param int $customer_id Customer ID of the parent order.
	 */
	public function test_apply_coupon_on_refund_returns_error( int $customer_id ) {
		$coupon_code = 'coupon_test_refund_' . $customer_id;
		WC_Helper_Coupon::create_coupon( $coupon_code );
		$refund = $this->create_line_item_refund( $customer_id );

		$result = $refund->apply_coupon( $coupon_code );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_coupon', $result->get_error_code() );
		$this->assertCount( 0, $refund->get_items( 'coupon' ) );
		$this->assertSame( 0, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );
	}

	/**
	 * @testdox A refund uses the tax location of its parent order.
	 */
	public function test_refund_get_taxable_location_returns_parent_tax_location() {
		$refund       = $this->create_line_item_refund( 1 );
		$parent_order = wc_get_order( $refund->get_parent_id() );

		$this->assertSame( 'US', $parent_order->get_taxable_location()['country'] );
		$this->assertSame( $parent_order->get_taxable_location(), $refund->get_taxable_location() );
	}

	/**
	 * @testdox A refund without a parent order uses the store base address as its tax location.
	 */
	public function test_refund_get_taxable_location_without_parent_returns_base_address() {
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_store_city', 'San Francisco' );
		update_option( 'woocommerce_store_postcode', '94110' );

		$refund = new WC_Order_Refund();

		$this->assertSame(
			array(
				'country'  => 'US',
				'state'    => 'CA',
				'postcode' => '94110',
				'city'     => 'San Francisco',
			),
			$refund->get_taxable_location()
		);
	}

	/**
	 * @testdox A coupon can be applied to a custom order type that has no customer ID or billing email.
	 */
	public function test_apply_coupon_on_custom_order_type_without_customer() {
		$coupon_code = 'coupon_test_custom_order_type';
		WC_Helper_Coupon::create_coupon( $coupon_code );
		$order = $this->create_custom_order();

		$this->assertFalse( is_callable( array( $order, 'get_customer_id' ) ) );
		$this->assertFalse( is_callable( array( $order, 'get_billing_email' ) ) );

		$result = $order->apply_coupon( $coupon_code );

		$this->assertTrue( $result );
		$this->assertCount( 1, $order->get_items( 'coupon' ) );
	}

	/**
	 * Create and save a CustomerlessTestOrder with one line item.
	 *
	 * @param string|null $billing_email When set, the order type also has get_billing_email() returning this.
	 * @return CustomerlessTestOrder
	 */
	private function create_custom_order( ?string $billing_email = null ): CustomerlessTestOrder {
		// A custom order type registers its own data store, as WC_Order's store expects WC_Order methods.
		$data_store = new class() extends Abstract_WC_Order_Data_Store_CPT {
		};
		add_filter(
			'woocommerce_data_stores',
			function ( $stores ) use ( $data_store ) {
				$stores['test-custom-order'] = $data_store;
				return $stores;
			}
		);

		if ( null === $billing_email ) {
			$order = new CustomerlessTestOrder();
		} else {
			$order = new class() extends CustomerlessTestOrder {
				/**
				 * Billing email returned by get_billing_email().
				 *
				 * @var string
				 */
				public $test_billing_email = '';

				/**
				 * Get the billing email.
				 *
				 * @return string
				 */
				public function get_billing_email() {
					return $this->test_billing_email;
				}
			};

			$order->test_billing_email = $billing_email;
		}
		$order->add_product( WC_Helper_Product::create_simple_product(), 1 );
		$order->save();

		return $order;
	}

	/**
	 * @testdox The per-email coupon usage limit applies to a custom order type that has a billing email but no customer ID.
	 */
	public function test_apply_coupon_enforces_email_usage_limit_on_custom_order_type_without_customer_id() {
		$coupon_code = 'coupon_test_custom_order_type_email_limit';
		$coupon      = WC_Helper_Coupon::create_coupon( $coupon_code, array( 'usage_limit_per_user' => '1' ) );
		$coupon->increase_usage_count( 'guest@example.com' );
		$order = $this->create_custom_order( 'guest@example.com' );

		$this->assertFalse( is_callable( array( $order, 'get_customer_id' ) ) );

		$result = $order->apply_coupon( $coupon_code );

		$this->assertWPError( $result );
		$this->assertSame( $coupon->get_coupon_error( 106 ), $result->get_error_message() );
		$this->assertCount( 0, $order->get_items( 'coupon' ) );
	}

	/**
	 * Test remove_coupon fires woocommerce_order_removed_coupon hook with WC_Coupon object.
	 */
	public function test_remove_coupon_fires_order_removed_coupon_hook() {
		$coupon_code = 'remove_hook_test';
		$coupon      = WC_Helper_Coupon::create_coupon( $coupon_code );
		$order       = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		$order->apply_coupon( $coupon_code );
		$this->assertCount( 1, $order->get_items( 'coupon' ) );

		$hook_fired  = false;
		$hook_coupon = null;
		$hook_order  = null;

		add_action(
			'woocommerce_order_removed_coupon',
			function ( $coupon_obj, $order_obj ) use ( &$hook_fired, &$hook_coupon, &$hook_order ) {
				$hook_fired  = true;
				$hook_coupon = $coupon_obj;
				$hook_order  = $order_obj;
			},
			10,
			2
		);

		$result = $order->remove_coupon( $coupon_code );

		$this->assertTrue( $result );
		$this->assertTrue( $hook_fired, 'woocommerce_order_removed_coupon hook did not fire.' );
		$this->assertInstanceOf( WC_Coupon::class, $hook_coupon, 'First parameter should be a WC_Coupon instance.' );
		$this->assertEquals( $coupon->get_code(), $hook_coupon->get_code(), 'Hook coupon code should match.' );
		$this->assertSame( $order, $hook_order, 'Second parameter should be the same WC_Order instance.' );
		$this->assertCount( 0, $order->get_items( 'coupon' ) );
	}

	/**
	 * @testdox Removing a coupon from an order that never recorded usage leaves the coupon usage count alone.
	 */
	public function test_remove_coupon_keeps_usage_count_when_order_did_not_record_it() {
		$coupon_code = 'remove_unrecorded_test';
		WC_Helper_Coupon::create_coupon( $coupon_code );

		$counted_order = WC_Helper_Order::create_order();
		$counted_order->set_status( OrderStatus::PENDING );
		$counted_order->save();
		$counted_order->apply_coupon( $coupon_code );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$item = new WC_Order_Item_Coupon();
		$item->set_code( $coupon_code );
		$order->add_item( $item );
		$order->save();
		$this->assertFalse( $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );

		$this->assertTrue( $order->remove_coupon( $coupon_code ) );

		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );
	}

	/**
	 * @testdox Removing the last coupon from a recorded order releases its usage, clears the flag, and lets a later coupon be counted.
	 */
	public function test_remove_coupon_from_recorded_order_releases_usage_and_clears_flag() {
		$coupon_code = 'remove_recorded_test';
		WC_Helper_Coupon::create_coupon( $coupon_code );

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$order->apply_coupon( $coupon_code );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );
		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );

		$this->assertTrue( $order->remove_coupon( $coupon_code ) );

		$reloaded = wc_get_order( $order->get_id() );
		$this->assertCount( 0, $reloaded->get_items( 'coupon' ) );
		$this->assertFalse( $reloaded->get_data_store()->get_recorded_coupon_usage_counts( $reloaded ) );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );

		$item = new WC_Order_Item_Coupon();
		$item->set_code( $coupon_code );
		$reloaded->add_item( $item );
		$reloaded->save();
		$reloaded->set_status( OrderStatus::ON_HOLD );
		$reloaded->save();

		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );
	}

	/**
	 * @testdox Removing a coupon right after applying it on the same order instance clears the stored flag.
	 */
	public function test_remove_coupon_after_apply_on_same_instance_clears_stored_flag() {
		$coupon_code = 'remove_same_instance_test';
		WC_Helper_Coupon::create_coupon( $coupon_code );

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$order->apply_coupon( $coupon_code );
		$this->assertTrue( $order->remove_coupon( $coupon_code ) );

		$reloaded = wc_get_order( $order->get_id() );
		$this->assertFalse( $reloaded->get_data_store()->get_recorded_coupon_usage_counts( $reloaded ) );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );

		$item = new WC_Order_Item_Coupon();
		$item->set_code( $coupon_code );
		$reloaded->add_item( $item );
		$reloaded->save();
		$reloaded->set_status( OrderStatus::ON_HOLD );
		$reloaded->save();

		$this->assertEquals( 1, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );
	}

	/**
	 * @testdox Removing a coupon from a recorded guest order removes the billing email that was recorded as a user.
	 */
	public function test_remove_coupon_from_recorded_guest_order_removes_billing_email() {
		$coupon_code = 'remove_guest_test';
		$email       = 'guest-remove-coupon@example.com';
		WC_Helper_Coupon::create_coupon( $coupon_code );

		$order = WC_Helper_Order::create_order( 0 );
		$order->set_billing_email( $email );
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$order->apply_coupon( $coupon_code );

		$this->assertContains( $email, ( new WC_Coupon( $coupon_code ) )->get_used_by() );

		$order->remove_coupon( $coupon_code );

		$this->assertNotContains( $email, ( new WC_Coupon( $coupon_code ) )->get_used_by() );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon_code ) )->get_usage_count() );
	}

	/**
	 * @testdox Removing a coupon after the billing email changed releases the row this order added, not another order's row.
	 */
	public function test_remove_coupon_releases_identity_recorded_before_billing_email_changed() {
		$coupon_code = 'remove_changed_email_test';
		WC_Helper_Coupon::create_coupon( $coupon_code );

		$order_a = WC_Helper_Order::create_order( 0 );
		$order_a->set_billing_email( 'reserve@example.com' );
		$order_a->set_status( OrderStatus::PENDING );
		$order_a->save();
		$order_a->apply_coupon( $coupon_code );

		$order_b = WC_Helper_Order::create_order( 0 );
		$order_b->set_billing_email( 'buyer@example.com' );
		$order_b->set_status( OrderStatus::PENDING );
		$order_b->save();
		$order_b->apply_coupon( $coupon_code );

		$order_a = wc_get_order( $order_a->get_id() );
		$order_a->set_billing_email( 'buyer@example.com' );
		$order_a->save();

		$this->assertTrue( $order_a->remove_coupon( $coupon_code ) );

		$coupon = new WC_Coupon( $coupon_code );
		$this->assertSame( array( 'buyer@example.com' ), array_values( $coupon->get_used_by() ) );
		$this->assertEquals( 1, $coupon->get_usage_count() );
		$this->assertSame( '', (string) wc_get_order( $order_a->get_id() )->get_meta( '_coupon_usage_identities' ) );
	}

	/**
	 * @testdox Removing a coupon after the order moved to another customer releases the original customer row, not the new customer's row.
	 */
	public function test_remove_coupon_after_order_moved_to_another_customer_releases_original_customer() {
		$coupon_code = 'remove_moved_customer_test';
		WC_Helper_Coupon::create_coupon( $coupon_code );
		$customer_a = WC_Helper_Customer::create_customer( 'movedcustomera', 'hunter2', 'movedcustomera@example.com' );
		$customer_b = WC_Helper_Customer::create_customer( 'movedcustomerb', 'hunter2', 'movedcustomerb@example.com' );

		$order_a = WC_Helper_Order::create_order( $customer_a->get_id() );
		$order_a->set_status( OrderStatus::PENDING );
		$order_a->save();
		$order_a->apply_coupon( $coupon_code );

		$order_b = WC_Helper_Order::create_order( $customer_b->get_id() );
		$order_b->set_status( OrderStatus::PENDING );
		$order_b->save();
		$order_b->apply_coupon( $coupon_code );

		$order_a = wc_get_order( $order_a->get_id() );
		$order_a->set_customer_id( $customer_b->get_id() );
		$order_a->save();

		$this->assertTrue( $order_a->remove_coupon( $coupon_code ) );

		$coupon = new WC_Coupon( $coupon_code );
		$this->assertSame( array( (string) $customer_b->get_id() ), array_values( $coupon->get_used_by() ) );
		$this->assertEquals( 1, $coupon->get_usage_count() );
	}

	/**
	 * @testdox Two copies of one order that both remove the same coupon give its use back only once.
	 */
	public function test_remove_coupon_from_two_copies_of_order_gives_use_back_once(): void {
		$order       = $this->create_pending_order_with_counted_coupons( array( 'two-copies', 'two-copies-kept' ) );
		$first_copy  = wc_get_order( $order->get_id() );
		$second_copy = wc_get_order( $order->get_id() );
		$this->assertCount( 2, $first_copy->get_items( 'coupon' ), 'The first copy should load both coupon lines' );
		$this->assertCount( 2, $second_copy->get_items( 'coupon' ), 'The second copy should load both coupon lines before the first one removes a coupon' );
		$decreases_before = did_action( 'woocommerce_decrease_coupon_usage_count' );
		$removals_before  = did_action( 'woocommerce_order_removed_coupon' );
		$deletes_before   = did_action( 'woocommerce_delete_order_item' );

		$this->assertTrue( $first_copy->remove_coupon( 'two-copies' ), 'The first copy should remove the coupon' );
		$this->assertSame( 1, did_action( 'woocommerce_delete_order_item' ) - $deletes_before, 'The coupon line should be deleted once, not again on save' );
		$this->assertTrue( $second_copy->remove_coupon( 'two-copies' ), 'The second copy should also report the coupon as removed' );

		$this->assertSame( 1, did_action( 'woocommerce_decrease_coupon_usage_count' ) - $decreases_before, 'The use should be given back once' );
		$this->assertSame( 2, did_action( 'woocommerce_order_removed_coupon' ) - $removals_before, 'Both copies should fire the removed coupon hook' );
		$this->assertSame( 5, ( new WC_Coupon( 'two-copies' ) )->get_usage_count(), 'The removed coupon should be back at its count before this order' );
		$this->assertSame( 6, ( new WC_Coupon( 'two-copies-kept' ) )->get_usage_count(), 'The kept coupon should stay counted' );
		$stored = wc_get_order( $order->get_id() );
		$this->assertSame( array( 'two-copies-kept' ), $stored->get_coupon_codes(), 'Only the kept coupon should stay on the order' );
		$this->assertTrue( $stored->get_data_store()->get_recorded_coupon_usage_counts( $stored ), 'The order should stay counted for the kept coupon' );
	}

	/**
	 * @testdox Removing two coupons one after the other gives each use back and clears the counted flag after the last one.
	 */
	public function test_remove_coupons_one_after_another_gives_each_use_back(): void {
		$order = $this->create_pending_order_with_counted_coupons( array( 'sequence-first', 'sequence-second' ) );

		$this->assertTrue( $order->remove_coupon( 'sequence-first' ) );
		$this->assertSame( 5, ( new WC_Coupon( 'sequence-first' ) )->get_usage_count(), 'The first coupon should be given back' );
		$this->assertSame( 6, ( new WC_Coupon( 'sequence-second' ) )->get_usage_count(), 'The second coupon should stay counted' );
		$this->assertTrue( $order->get_data_store()->get_recorded_coupon_usage_counts( $order->get_id() ), 'The order should stay counted while a coupon remains' );

		$this->assertTrue( $order->remove_coupon( 'sequence-second' ) );
		$this->assertSame( 5, ( new WC_Coupon( 'sequence-second' ) )->get_usage_count(), 'The second coupon should be given back' );
		$this->assertFalse( $order->get_data_store()->get_recorded_coupon_usage_counts( $order->get_id() ), 'The order should no longer be counted' );
	}

	/**
	 * @testdox Removing a coupon gives the use back once when the coupon line's data store does not report deleted rows, and keeps it when the first delete fails.
	 *
	 * @testWith [null, false, 5]
	 *           [false, false, 6]
	 *           [null, true, 5]
	 *
	 * @param bool|null $first_result     What the coupon line data store's first delete() call returns.
	 * @param bool      $cancel_meanwhile Whether a cancellation gives the use back while the line is being deleted.
	 * @param int       $expected_count   Coupon usage count expected after the removal.
	 */
	public function test_remove_coupon_with_item_data_store_that_does_not_report_rows( ?bool $first_result, bool $cancel_meanwhile, int $expected_count ): void {
		$order = $this->create_pending_order_with_counted_coupons( array( 'custom-item-store' ) );
		$store = new class() extends WC_Order_Item_Coupon_Data_Store {
			/**
			 * What the first delete() call returns: null deletes the row and reports nothing, false fails like a database error.
			 *
			 * @var bool|null
			 */
			public $first_result;

			/**
			 * Number of delete() calls.
			 *
			 * @var int
			 */
			private $calls = 0;

			/**
			 * Delete the item and report nothing, failing the first call when set up to.
			 *
			 * @param WC_Order_Item $item Order item.
			 * @param array         $args Delete arguments.
			 * @return bool|null
			 */
			public function delete( &$item, $args = array() ) {
				++$this->calls;
				if ( 1 === $this->calls && false === $this->first_result ) {
					return false;
				}
				parent::delete( $item, $args );
				return null;
			}
		};

		$store->first_result = $first_result;
		add_filter(
			'woocommerce_data_stores',
			function ( $stores ) use ( $store ) {
				$stores['order-item-coupon'] = $store;
				return $stores;
			}
		);

		$removing_copy = wc_get_order( $order->get_id() );
		if ( $cancel_meanwhile ) {
			$has_run = false;
			add_action(
				'woocommerce_before_delete_order_item',
				function () use ( $order, &$has_run ) {
					if ( ! $has_run ) {
						$has_run = true;
						wc_get_order( $order->get_id() )->update_status( OrderStatus::CANCELLED );
					}
				}
			);
		}

		$this->assertTrue( $removing_copy->remove_coupon( 'custom-item-store' ), 'The coupon should be removed' );

		$this->assertSame( array(), $order->get_data_store()->get_item_ids( $order, 'coupon' ), 'The coupon line should be deleted, by the save when the first delete failed' );
		$this->assertSame( $expected_count, ( new WC_Coupon( 'custom-item-store' ) )->get_usage_count(), 'The use should be given back once when the store reports nothing, and kept when the first delete failed' );
	}

	/**
	 * Create a pending order that counted a use of each coupon. Each coupon starts at 5 uses, so 6 with this order.
	 *
	 * The count starts above 1 because WC_Coupon::decrease_usage_count() skips a coupon whose loaded count is 0,
	 * which would hide a second release.
	 *
	 * @param string[] $codes Coupon codes to create and apply.
	 * @return WC_Order
	 */
	private function create_pending_order_with_counted_coupons( array $codes ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		foreach ( $codes as $code ) {
			WC_Helper_Coupon::create_coupon( $code, array( 'usage_count' => 5 ) );
			$order->apply_coupon( $code );
			$this->assertSame( 6, ( new WC_Coupon( $code ) )->get_usage_count(), 'The order should count its coupon use' );
		}
		$this->assertTrue( $order->get_data_store()->get_recorded_coupon_usage_counts( $order->get_id() ), 'The order should be marked as counted' );

		return $order;
	}

	/**
	 * Create a pending order with one $100 product whose line total was manually edited to $50.
	 *
	 * @return WC_Order
	 */
	private function create_order_with_manually_edited_total() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->set_status( OrderStatus::PENDING );
		$order->calculate_totals();

		foreach ( $order->get_items() as $item ) {
			$item->set_total( 50 );
			$item->save();
		}
		$order->calculate_totals();
		$order->save();

		return $order;
	}

	/**
	 * @testdox Applying a coupon calculates the discount from a manually edited line total instead of the original price.
	 */
	public function test_apply_coupon_uses_manually_edited_line_total() {
		$coupon = WC_Helper_Coupon::create_coupon(
			'percent_coupon_28591',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$order  = $this->create_order_with_manually_edited_total();

		$this->assertTrue( $order->apply_coupon_using_edited_totals( $coupon->get_code() ) );

		$item = current( $order->get_items() );
		$this->assertEquals( 50, $item->get_subtotal(), 'Edited line total should become the new pre-discount price' );
		$this->assertEquals( 45, $item->get_total(), 'Discount should be taken off the edited price' );
		$this->assertEquals( 5, $order->get_discount_total(), 'Discount should be 10% of the edited price' );
		$this->assertEquals( 45, $order->get_total() );
	}

	/**
	 * @testdox Plain apply_coupon() calculates the discount from the stored subtotal, leaving edited totals alone.
	 */
	public function test_apply_coupon_keeps_stored_subtotals() {
		$coupon = WC_Helper_Coupon::create_coupon(
			'percent_coupon_no_sync',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$order  = $this->create_order_with_manually_edited_total();

		$this->assertTrue( $order->apply_coupon( $coupon->get_code() ) );

		$item = current( $order->get_items() );
		$this->assertEquals( 100, $item->get_subtotal(), 'apply_coupon() should not adopt the edited total as a new subtotal' );
		$this->assertEquals( 90, $item->get_total(), 'The discount should be calculated from the stored subtotal' );
		$this->assertEquals( 10, $order->get_discount_total() );
	}

	/**
	 * @testdox A failed coupon application leaves manually edited line items unchanged.
	 */
	public function test_apply_coupon_failure_keeps_manually_edited_line_items() {
		WC_Helper_Coupon::create_coupon(
			'expired_coupon_28591',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
				'expiry_date'   => gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ),
			)
		);
		$order = $this->create_order_with_manually_edited_total();

		$this->assertWPError( $order->apply_coupon_using_edited_totals( 'expired_coupon_28591' ) );

		$item = current( $order->get_items() );
		$this->assertEquals( 100, $item->get_subtotal(), 'Failed coupon application should not change the subtotal' );
		$this->assertEquals( 50, $item->get_total(), 'Failed coupon application should not change the total' );
	}

	/**
	 * @testdox A nonexistent coupon code is rejected before validation and leaves manually edited line items unchanged.
	 */
	public function test_apply_coupon_unknown_code_keeps_manually_edited_line_items() {
		$order = $this->create_order_with_manually_edited_total();

		$this->assertWPError( $order->apply_coupon_using_edited_totals( 'no_such_coupon_28591' ) );

		$item = current( $order->get_items() );
		$this->assertEquals( 100, $item->get_subtotal(), 'A rejected unknown code should not change the subtotal' );
		$this->assertEquals( 50, $item->get_total(), 'A rejected unknown code should not change the total' );
	}

	/**
	 * @testdox Removing a coupon restores the manually edited line total, not the original price.
	 */
	public function test_remove_coupon_restores_manually_edited_line_total() {
		$coupon = WC_Helper_Coupon::create_coupon(
			'percent_coupon_28591_remove',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$order  = $this->create_order_with_manually_edited_total();

		$this->assertTrue( $order->apply_coupon_using_edited_totals( $coupon->get_code() ) );
		$this->assertTrue( $order->remove_coupon( $coupon->get_code() ) );

		$item = current( $order->get_items() );
		$this->assertEquals( 50, $item->get_subtotal() );
		$this->assertEquals( 50, $item->get_total(), 'Removing the coupon should restore the edited price, not the original one' );
		$this->assertEquals( 50, $order->get_total() );
	}

	/**
	 * @testdox A guest usage-limit rejection leaves manually edited line items unchanged.
	 */
	public function test_apply_coupon_usage_limit_rejection_keeps_manually_edited_line_items() {
		$guest_email = 'guest28591@example.com';
		$coupon      = WC_Helper_Coupon::create_coupon(
			'limited_coupon_28591',
			array(
				'discount_type'        => 'percent',
				'coupon_amount'        => '10',
				'usage_limit_per_user' => '1',
			)
		);
		$coupon->increase_usage_count( $guest_email );

		$order = $this->create_order_with_manually_edited_total();
		$order->set_billing_email( $guest_email );
		$order->save();

		$this->assertWPError( $order->apply_coupon_using_edited_totals( $coupon->get_code() ) );

		$item = current( $order->get_items() );
		$this->assertEquals( 100, $item->get_subtotal(), 'Usage-limit rejection should not change the subtotal' );
		$this->assertEquals( 50, $item->get_total(), 'Usage-limit rejection should not change the total' );
	}

	/**
	 * @testdox A second coupon stacks on the manually edited price without re-syncing subtotals.
	 */
	public function test_apply_second_coupon_stacks_on_manually_edited_line_total() {
		$percent_coupon = WC_Helper_Coupon::create_coupon(
			'percent_coupon_28591_stack',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$fixed_coupon   = WC_Helper_Coupon::create_coupon(
			'fixed_coupon_28591_stack',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '5',
			)
		);
		$order          = $this->create_order_with_manually_edited_total();

		$this->assertTrue( $order->apply_coupon_using_edited_totals( $percent_coupon->get_code() ) );
		$this->assertTrue( $order->apply_coupon_using_edited_totals( $fixed_coupon->get_code() ) );

		$item = current( $order->get_items() );
		$this->assertEquals( 50, $item->get_subtotal(), 'Second coupon application should not re-sync the subtotal' );
		$this->assertEquals( 40, $item->get_total(), 'Both discounts should be taken off the edited price' );
		$this->assertEquals( 10, $order->get_discount_total() );
		$this->assertEquals( 40, $order->get_total() );
	}

	/**
	 * Create a pending order with a 10% tax rate and one $100 product whose line total was
	 * manually edited to $50.
	 *
	 * @return WC_Order
	 */
	private function create_taxed_order_with_manually_edited_total() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_order'    => '1',
			)
		);

		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->set_status( OrderStatus::PENDING );
		$order->calculate_totals( true );

		foreach ( $order->get_items() as $item ) {
			$item->set_total( 50 );
			$item->save();
		}
		$order->calculate_totals( true );
		$order->save();

		return $order;
	}

	/**
	 * @testdox Applying a coupon syncs the per-rate subtotal taxes with the manually edited total.
	 */
	public function test_apply_coupon_syncs_line_item_taxes_with_manually_edited_total() {
		$coupon = WC_Helper_Coupon::create_coupon(
			'percent_coupon_28591_tax',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$order  = $this->create_taxed_order_with_manually_edited_total();

		$this->assertTrue( $order->apply_coupon_using_edited_totals( $coupon->get_code() ) );

		$item  = current( $order->get_items() );
		$taxes = $item->get_taxes();
		$this->assertEquals( 50, $item->get_subtotal() );
		$this->assertEquals( 5, $item->get_subtotal_tax(), 'Subtotal tax should follow the edited price' );
		$this->assertEquals( 5, array_sum( $taxes['subtotal'] ), 'Per-rate subtotal taxes should match the subtotal tax total' );
		$this->assertEquals( 45, $item->get_total() );
		$this->assertEquals( 4.5, $item->get_total_tax() );
		$this->assertEquals( 49.5, $order->get_total() );
	}

	/**
	 * @testdox A failed coupon application restores the per-rate taxes of manually edited line items.
	 */
	public function test_apply_coupon_failure_keeps_manually_edited_line_item_taxes() {
		WC_Helper_Coupon::create_coupon(
			'expired_coupon_28591_tax',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
				'expiry_date'   => gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ),
			)
		);
		$order = $this->create_taxed_order_with_manually_edited_total();

		$original_taxes = current( $order->get_items() )->get_taxes();

		$this->assertWPError( $order->apply_coupon_using_edited_totals( 'expired_coupon_28591_tax' ) );

		$item = current( $order->get_items() );
		$this->assertEquals( 100, $item->get_subtotal() );
		$this->assertEquals( 10, $item->get_subtotal_tax(), 'Failed coupon application should not change the subtotal tax' );
		$this->assertEquals( 50, $item->get_total() );
		$this->assertEquals( 5, $item->get_total_tax(), 'Failed coupon application should not change the total tax' );
		$this->assertEquals( $original_taxes, $item->get_taxes(), 'Failed coupon application should restore the per-rate taxes' );
	}

	/**
	 * Test for get_discount_to_display which must return a value
	 * with and without tax whatever the setting of the options.
	 *
	 * Issue :https://github.com/woocommerce/woocommerce/issues/36794
	 */
	public function test_get_discount_to_display() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'woocommerce_tax_display_cart', 'incl' );

		// Set dummy data.
		$tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate_state'    => '',
			'tax_rate'          => '20.0000',
			'tax_rate_name'     => 'tax',
			'tax_rate_priority' => '1',
			'tax_rate_order'    => '1',
		);
		WC_Tax::_insert_tax_rate( $tax_rate );

		$coupon  = WC_Helper_Coupon::create_coupon();
		$product = WC_Helper_Product::create_simple_product( true, array( 'price' => 10 ) );

		$order = new WC_Order();
		$order->add_product( $product );
		$order->apply_coupon( $coupon );
		$order->calculate_totals();
		$order->save();

		$this->assertEquals( wc_price( 1, array( 'currency' => 'USD' ) ), $order->get_discount_to_display( 'excl' ) );
		$this->assertEquals( wc_price( 1.20, array( 'currency' => 'USD' ) ), $order->get_discount_to_display( 'incl' ) );
	}

	/**
	 * @testDox Cache does not interfere if wc_get_order returns a different class than WC_Order.
	 */
	public function test_cache_does_not_interferes_with_order_object() {
		add_action(
			'woocommerce_new_order',
			function ( $order_id ) {
				// this makes the cache store a specific order class instance, but it's quickly replaced by a generic one
				// as we're in the middle of a save and this gets executed before the logic in WC_Abstract_Order.
				$order = wc_get_order( $order_id );
			}
		);
		$order = new WC_Order();
		$order->save();

		$order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( Automattic\WooCommerce\Admin\Overrides\Order::class, $order );
	}

	/**
	 * @testDox When a taxonomy with a default term is set on the order, it's inserted when a new order is created.
	 */
	public function test_default_term_for_custom_taxonomy() {
		$custom_taxonomy = register_taxonomy(
			'custom_taxonomy',
			'shop_order',
			array(
				'default_term' => 'new_term',
			),
		);

		// Set user who has access to create term.
		$current_user_id = get_current_user_id();
		$user            = new WP_User( wp_create_user( 'test', '' ) );
		$user->set_role( 'administrator' );
		wp_set_current_user( $user->ID );

		$order = wc_create_order();

		wp_set_current_user( $current_user_id );
		$order_terms = wp_list_pluck( wp_get_object_terms( $order->get_id(), $custom_taxonomy->name ), 'name' );
		$this->assertContains( 'new_term', $order_terms );
	}

	/**
	 * @testDox Test that order items are not mixed when order_id is zero.
	 */
	public function test_order_items_should_not_mix_with_zero_id() {
		$order1 = new WC_Order();
		$order2 = new WC_Order();

		$product1_for_order1 = WC_Helper_Product::create_simple_product();
		$product2_for_order1 = WC_Helper_Product::create_simple_product();
		$product_for_order2  = WC_Helper_Product::create_simple_product();

		$item1_1 = new WC_Order_Item_Product();
		$item1_1->set_product( $product1_for_order1 );
		$item1_1->set_quantity( 1 );
		$item1_1->save();

		$item1_2 = new WC_Order_Item_Product();
		$item1_2->set_product( $product2_for_order1 );
		$item1_2->set_quantity( 1 );
		$item1_2->save();

		$item2 = new WC_Order_Item_Product();
		$item2->set_product( $product_for_order2 );
		$item2->set_quantity( 1 );
		$item2->save();

		$order1->add_item( $item1_1 );
		$order2->add_item( $item2 );
		$order1->add_item( $item1_2 );

		$this->assertCount( 1, $order2->get_items( 'line_item' ) );
		$this->assertCount( 2, $order1->get_items( 'line_item' ) );

		$order1_items = array_keys( $order1->get_items( 'line_item' ) );

		$this->assertContains( $item1_1->get_id(), $order1_items );
		$this->assertContains( $item1_1->get_id(), $order1_items );

		$this->assertEquals( $item2->get_id(), array_keys( $order2->get_items( 'line_item' ) )[0] );
	}

	/**
	 * @testdox Abstract order classes don't manage Cost of Goods Sold by default.
	 */
	public function test_abstract_orders_dont_have_cogs_by_default() {
		$order = new class() extends WC_Abstract_Order {
		};

		$this->assertFalse( $order->has_cogs() );
	}

	/**
	 * @testdox The regular order class manages a Cost of Goods Sold value.
	 */
	public function test_orders_have_cogs() {
		$order = new WC_Order();

		$this->assertTrue( $order->has_cogs() );
	}

	/**
	 * @testdox 'calculate_cogs_total_value' returns zero, and 'doing it wrong' is thrown, if the Cost of Goods Sold feature is disabled.
	 */
	public function test_calculate_total_cogs_simply_returns_false_if_cogs_disabled() {
		$order = new WC_Order();

		$this->expect_doing_it_wrong_cogs_disabled( 'WC_Abstract_Order::calculate_cogs_total_value' );
		$this->assertEquals( 0, $order->calculate_cogs_total_value() );
	}

	/**
	 * @testdox 'calculate_cogs_total_value' returns false if the Cost of Goods Sold feature is enabled but the class doesn't manage it.
	 */
	public function test_calculate_cogs_simply_returns_false_if_cogs_enabled_but_class_has_no_cogs() {
		$this->enable_cogs_feature();

		// phpcs:disable Squiz.Commenting
		$order = new class() extends WC_Order {
			public function has_cogs(): bool {
				return false;
			}
		};
		// phpcs:enable Squiz.Commenting
		$this->add_product_with_cogs_to_order( $order, 12.34, 1 );

		$this->assertEquals( 0, $order->calculate_cogs_total_value() );
	}

	/**
	 * @testdox 'calculate_cogs_total_value' calculates the value from the prices and the quantities of all the items with a Cost of Goods Sold value.
	 */
	public function test_calculate_cogs_uses_product_info_and_sets_the_value() {
		$this->enable_cogs_feature();

		$order = new WC_Order();
		$this->add_product_with_cogs_to_order( $order, 12.34, 2 );
		$this->add_product_with_cogs_to_order( $order, 56.78, 3 );

		$fee = new WC_Order_Item_Fee();
		// Example of line item without COGS.
		$order->add_item( $fee );

		$calculated_value = $order->calculate_cogs_total_value();
		$this->assertEquals( 12.34 * 2 + 56.78 * 3, $calculated_value );
		$this->assertEquals( $calculated_value, $order->get_cogs_total_value() );
	}

	/**
	 * @testdox The 'calculate_cogs_total_value_core' method can be overridden in derived classes.
	 */
	public function test_calculate_cogs_core_can_be_overridden() {
		$this->enable_cogs_feature();

		// phpcs:disable Squiz.Commenting
		$order = new class() extends WC_Order {
			protected function calculate_cogs_total_value_core(): float {
				return 999.34;
			}
		};
		// phpcs:enable Squiz.Commenting
		$this->add_product_with_cogs_to_order( $order, 12.34, 2 );

		$calculated_value = $order->calculate_cogs_total_value();
		$this->assertEquals( 999.34, $calculated_value );
		$this->assertEquals( $calculated_value, $order->get_cogs_total_value() );
	}

	/**
	 * @testdox The calculated value for Cost of Goods Sold can be modified using the 'woocommerce_calculated_order_cogs_value' filter.
	 */
	public function test_filter_can_be_used_to_alter_calculated_cogs_value() {
		$filter_received_value = null;
		$filter_received_order = null;

		$this->enable_cogs_feature();

		$order = new WC_Order();
		$this->add_product_with_cogs_to_order( $order, 12.34, 2 );
		$this->add_product_with_cogs_to_order( $order, 56.78, 3 );

		add_filter(
			'woocommerce_calculated_order_cogs_value',
			function ( $value, $order ) use ( &$filter_received_value, &$filter_received_order ) {
				$filter_received_value = $value;
				$filter_received_order = $order;
				return 999.34;
			},
			10,
			2
		);

		$calculate_method_result = $order->calculate_cogs_total_value();

		$this->assertEquals( 12.34 * 2 + 56.78 * 3, $filter_received_value );
		$this->assertEquals( 999.34, $calculate_method_result );
		$this->assertEquals( $calculate_method_result, $order->get_cogs_total_value() );
		$this->assertSame( $order, $filter_received_order );
	}

	/**
	 * Add a product order item with a given Cost of Goods Sold to an existing order.
	 *
	 * @param WC_Order $order The target order.
	 * @param float    $cogs_value The COGS value of the product.
	 * @param int      $quantity The quantity of the order item.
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
	 * @testdox get_cogs_total_value_html throws 'doing it wrong' if the Cost of Goods Sold feature is disabled.
	 */
	public function test_get_cogs_total_value_html_with_cogs_disabled() {
		$order = new WC_Order();

		$this->expect_doing_it_wrong_cogs_disabled( 'WC_Abstract_Order::get_cogs_total_value_html' );

		$order->get_cogs_total_value_html();
	}

	/**
	 * @testdox Test get_cogs_total_value_html with implicit WC_Price argument value.
	 */
	public function test_get_cogs_total_value_html_with_implicit_arguments() {
		$this->enable_cogs_feature();

		$order = $this->get_order_with_fixed_cogs_total_value();

		$actual   = $order->get_cogs_total_value_html();
		$expected = wc_price( 12.34, array( 'currency' => $order->get_currency() ) );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox Test get_cogs_total_value_html with explicit WC_Price argument value.
	 */
	public function test_get_cogs_total_value_html_with_explicit_arguments() {
		$this->enable_cogs_feature();

		$order = $this->get_order_with_fixed_cogs_total_value();

		$actual   = $order->get_cogs_total_value_html( array( 'currency' => '!' ) );
		$expected = wc_price( 12.34, array( 'currency' => '!' ) );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox Test the woocommerce_order_cogs_total_value_html filter invoked by get_cogs_total_value_html.
	 */
	public function test_get_cogs_total_value_html_with_filter() {
		$this->enable_cogs_feature();

		$order = $this->get_order_with_fixed_cogs_total_value();

		add_filter(
			'woocommerce_order_cogs_total_value_html',
			function ( $html, $amount, $the_order ) {
				return sprintf( 'amount: %s, order: %s', $amount, $the_order->get_id() );
			},
			10,
			3
		);

		$actual = $order->get_cogs_total_value_html();
		remove_all_filters( 'woocommerce_order_cogs_total_value_html' );
		$expected = sprintf( 'amount: %s, order: %s', 12.34, $order->get_id() );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox update_taxes persists cart and shipping tax totals as order tax items, and updates existing items in-place on a second call.
	 */
	public function test_update_taxes_persists_cart_and_shipping_tax_totals(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );

		// German standard 19% non-compound VAT rate.
		$tax_rate    = array(
			'tax_rate_country'  => 'DE',
			'tax_rate_state'    => '',
			'tax_rate'          => '19.0000',
			'tax_rate_name'     => 'VAT',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);
		$tax_rate_id = WC_Tax::_insert_tax_rate( $tax_rate );

		$product = WC_Helper_Product::create_simple_product();
		$order   = new WC_Order();

		// Line item carrying $1.00 cart tax for the rate.
		// WC_Order_Item_Product::set_taxes() requires both 'total' and 'subtotal' to be non-empty.
		$line_item = new WC_Order_Item_Product();
		$line_item->set_product( $product );
		$line_item->set_taxes(
			array(
				'total'    => array( $tax_rate_id => '1.00' ),
				'subtotal' => array( $tax_rate_id => '1.00' ),
			)
		);
		$order->add_item( $line_item );

		// Shipping item carrying $0.50 shipping tax for the rate.
		$shipping_item = new WC_Order_Item_Shipping();
		$shipping_item->set_taxes( array( 'total' => array( $tax_rate_id => '0.50' ) ) );
		$order->add_item( $shipping_item );

		$order->save();
		$order->update_taxes();

		$tax_items = $order->get_taxes();
		$this->assertCount( 1, $tax_items );

		/** @var WC_Order_Item_Tax $tax_item */
		$tax_item = reset( $tax_items );
		// Confirm the German 19% VAT rate is correctly associated with the tax item.
		$this->assertSame( 19.0, (float) $tax_item->get_rate_percent() );
		// Cart and shipping taxes are accumulated from line items and persisted on the tax item.
		$this->assertSame( 1.00, (float) $tax_item->get_tax_total() );
		$this->assertSame( 0.50, (float) $tax_item->get_shipping_tax_total() );
		// Order-level totals are rolled up from all tax items.
		$this->assertSame( 1.00, (float) $order->get_cart_tax() );
		$this->assertSame( 0.50, (float) $order->get_shipping_tax() );

		// Second call: update line item taxes and verify existing tax item is updated in-place, not duplicated.
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$item->set_taxes(
					array(
						'total'    => array( $tax_rate_id => '2.00' ),
						'subtotal' => array( $tax_rate_id => '2.00' ),
					)
				);
				$item->save();
			}
		}

		$order->update_taxes();

		$tax_items_after = $order->get_taxes();
		$this->assertCount( 1, $tax_items_after, 'update_taxes() must update the existing tax item, not create a duplicate.' );

		$tax_item_after = reset( $tax_items_after );
		$this->assertSame( 2.00, (float) $tax_item_after->get_tax_total() );
		$this->assertSame( 0.50, (float) $tax_item_after->get_shipping_tax_total() );
	}

	/**
	 * @testdox calculate_taxes handles inherited shipping tax when no taxable product class is available.
	 * @dataProvider inherited_shipping_tax_without_taxable_products_provider
	 *
	 * @param bool  $add_non_taxable_product Whether to add a non-taxable product to the order.
	 * @param bool  $add_non_taxable_fee     Whether to add a non-taxable fee to the order.
	 * @param float $expected_shipping_tax   Expected shipping tax total.
	 */
	public function test_calculate_taxes_handles_inherited_shipping_tax_without_taxable_products( bool $add_non_taxable_product, bool $add_non_taxable_fee, float $expected_shipping_tax ): void {
		$original_calc_taxes         = get_option( 'woocommerce_calc_taxes', 'no' );
		$original_shipping_tax_class = get_option( 'woocommerce_shipping_tax_class', 'inherit' );
		$order                       = new WC_Order();
		$product                     = null;

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		$tax_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Standard tax',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);

		try {
			if ( $add_non_taxable_product ) {
				$product = WC_Helper_Product::create_simple_product();
				$product->set_tax_status( ProductTaxStatus::NONE );
				$product->save();
				$order->add_product( $product );
			}

			if ( $add_non_taxable_fee ) {
				$fee_item = new WC_Order_Item_Fee();
				$fee_item->set_name( 'Manual fee' );
				$fee_item->set_amount( '5' );
				$fee_item->set_total( '5' );
				$fee_item->set_tax_status( ProductTaxStatus::NONE );
				$order->add_item( $fee_item );
			}

			$shipping_item = new WC_Order_Item_Shipping();
			$shipping_item->set_method_title( 'Manual shipping' );
			$shipping_item->set_total( '10' );
			$order->add_item( $shipping_item );

			$order->calculate_totals();

			$this->assertSame( $expected_shipping_tax, (float) $order->get_shipping_tax() );
		} finally {
			WC_Tax::_delete_tax_rate( $tax_rate_id );
			update_option( 'woocommerce_calc_taxes', $original_calc_taxes );
			update_option( 'woocommerce_shipping_tax_class', $original_shipping_tax_class );
			$order->delete( true );
			if ( $product ) {
				$product->delete( true );
			}
		}
	}

	/**
	 * Data provider for inherited shipping tax calculations without taxable products.
	 *
	 * @return array<string, array{bool, bool, float}>
	 */
	public function inherited_shipping_tax_without_taxable_products_provider(): array {
		return array(
			'shipping-only order'           => array( false, false, 1.0 ),
			'non-taxable product'           => array( true, false, 0.0 ),
			'non-taxable fee with shipping' => array( false, true, 1.0 ),
		);
	}

	/**
	 * Get an order object with a fixed total COGS value.
	 *
	 * @return WC_Order
	 */
	private function get_order_with_fixed_cogs_total_value(): WC_Order {
		// phpcs:disable Squiz.Commenting
		return new class() extends WC_Order {
			public function get_cogs_total_value(): float {
				return 12.34;
			}
		};
		// phpcs:enable Squiz.Commenting
	}

	/**
	 * @testdox Should defer bulk item deletion until save() is called.
	 */
	public function test_remove_order_items_defers_db_deletion_until_save() {
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		$this->assertGreaterThan( 0, count( wc_get_order( $order_id )->get_items() ), 'Precondition: order should have line items in the DB.' );
		$this->assertGreaterThan( 0, count( wc_get_order( $order_id )->get_items( 'shipping' ) ), 'Precondition: order should have shipping items in the DB.' );

		$order->remove_order_items();

		$reloaded_before_save = wc_get_order( $order_id );
		$this->assertNotEmpty( $reloaded_before_save->get_items(), 'Line items should still be present in the DB before save().' );
		$this->assertNotEmpty( $reloaded_before_save->get_items( 'shipping' ), 'Shipping items should still be present in the DB before save().' );

		$order->save();

		$reloaded_after_save = wc_get_order( $order_id );
		$this->assertCount( 0, $reloaded_after_save->get_items(), 'Line items should be removed from the DB after save().' );
		$this->assertCount( 0, $reloaded_after_save->get_items( 'shipping' ), 'Shipping items should be removed from the DB after save().' );
	}

	/**
	 * @testdox remove_order_items() should surface a failed item ID snapshot query.
	 */
	public function test_remove_order_items_throws_when_snapshot_query_fails() {
		global $wpdb;

		$order          = WC_Helper_Order::create_order();
		$query_fragment = "SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_items";
		$query_filter   = static function ( $query ) use ( $query_fragment ) {
			return false !== strpos( $query, $query_fragment ) ? 'INVALID SQL' : $query;
		};

		$logger = $this->createMock( WC_Logger_Interface::class );
		$logger->expects( $this->once() )
			->method( 'error' )
			->with(
				'Failed to retrieve persisted order item IDs.',
				$this->callback(
					static function ( $context ) use ( $order ) {
						return 'order-data-store' === ( $context['source'] ?? null )
							&& $order->get_id() === ( $context['order_id'] ?? null )
							&& ! empty( $context['error'] );
					}
				)
			);
		$logger_filter = static function () use ( $logger ) {
			return $logger;
		};

		$previous_suppress_errors = $wpdb->suppress_errors( true );
		$caught_exception         = null;

		add_filter( 'query', $query_filter );
		add_filter( 'woocommerce_logging_class', $logger_filter );
		try {
			$order->remove_order_items();
		} catch ( Exception $exception ) {
			$caught_exception = $exception;
		} finally {
			remove_filter( 'query', $query_filter );
			remove_filter( 'woocommerce_logging_class', $logger_filter );
			$wpdb->suppress_errors( $previous_suppress_errors );
		}

		$this->assertInstanceOf( Exception::class, $caught_exception );
		$this->assertSame( 'Unable to retrieve persisted order item IDs.', $caught_exception->getMessage() );
		$this->assertNotEmpty( wc_get_order( $order->get_id() )->get_items(), 'A failed snapshot must leave persisted items unchanged.' );
	}

	/**
	 * @testdox save() should retain the deferred deletion queue after a database delete fails.
	 * @dataProvider provide_failed_order_item_delete_queries
	 *
	 * @param string $query_fragment SQL fragment identifying the query to fail.
	 */
	public function test_remove_order_items_retries_after_delete_query_fails( $query_fragment ) {
		global $wpdb;

		$order          = WC_Helper_Order::create_order();
		$query_fragment = str_replace( '{prefix}', $wpdb->prefix, $query_fragment );
		$query_filter   = static function ( $query ) use ( $query_fragment ) {
			return false !== strpos( $query, $query_fragment ) ? 'INVALID SQL' : $query;
		};

		$order->remove_order_items( 'line_item' );

		$previous_suppress_errors = $wpdb->suppress_errors( true );
		add_filter( 'query', $query_filter );
		try {
			$order->save();
		} finally {
			remove_filter( 'query', $query_filter );
			$wpdb->suppress_errors( $previous_suppress_errors );
		}

		$persisted_item_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id = %d AND order_item_type = 'line_item'",
				$order->get_id()
			)
		);
		$this->assertGreaterThan( 0, $persisted_item_count, 'A failed delete must leave the item row available for retry.' );

		$order->save();

		$persisted_item_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id = %d AND order_item_type = 'line_item'",
				$order->get_id()
			)
		);
		$this->assertSame( 0, $persisted_item_count, 'A subsequent save should retry and complete the queued deletion.' );
	}

	/**
	 * Provides metadata and item-row deletion queries to fail.
	 *
	 * @return array<string, array{string}>
	 */
	public static function provide_failed_order_item_delete_queries(): array {
		return array(
			'item ID lookup'       => array( 'SELECT order_item_id FROM {prefix}woocommerce_order_items WHERE order_id' ),
			'item metadata delete' => array( 'DELETE FROM {prefix}woocommerce_order_itemmeta' ),
			'item row delete'      => array( 'DELETE FROM {prefix}woocommerce_order_items' ),
		);
	}

	/**
	 * @testdox add_item() must not overwrite an earlier unsaved item when items are removed and re-added before save().
	 */
	public function test_add_item_keeps_unsaved_items_after_remove_and_readd() {
		$make_fee = function ( $name ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_name( $name );
			$fee->set_amount( '1' );
			$fee->set_total( '1' );
			$fee->set_tax_status( 'none' );
			return $fee;
		};

		$order = new WC_Order();
		$order->add_item( $make_fee( 'Existing 1' ) );
		$order->add_item( $make_fee( 'Existing 2' ) );
		$order->save();

		$find = function ( $name ) use ( $order ) {
			foreach ( $order->get_items( 'fee' ) as $item ) {
				if ( $name === $item->get_name() ) {
					return $item;
				}
			}
			return null;
		};

		// Remove an existing fee and add a fresh one, twice, all before saving.
		// With count()-based temporary keys the two fresh fees collide on the same
		// 'new:fee_lines<N>' key and the first ('Fresh A') is silently dropped.
		$order->remove_item( $find( 'Existing 1' )->get_id() );
		$order->add_item( $make_fee( 'Fresh A' ) );
		$order->remove_item( $find( 'Existing 2' )->get_id() );
		$order->add_item( $make_fee( 'Fresh B' ) );
		$order->save();

		$names = array_map( fn( $item ) => $item->get_name(), wc_get_order( $order->get_id() )->get_items( 'fee' ) );
		$this->assertContains( 'Fresh A', $names, 'Earlier unsaved fee must survive a later add_item().' );
		$this->assertContains( 'Fresh B', $names );
		$this->assertCount( 2, $names );
	}

	/**
	 * @testdox add_item() should preserve a persisted item re-added after deferred removal.
	 * @dataProvider provide_deferred_removal_types
	 *
	 * @param string|null $type Item type to remove, or null to remove every type.
	 */
	public function test_add_item_keeps_persisted_item_after_remove_and_readd( $type ) {
		$order            = WC_Helper_Order::create_order();
		$item             = current( $order->get_items() );
		$item_id          = $item->get_id();
		$updated_quantity = 5;

		$order->add_product( $item->get_product(), 1 );
		$order->save();

		$order->remove_order_items( $type );
		$item->set_quantity( $updated_quantity );
		$item->add_meta_data( '_readded_item', 'preserved', true );
		$order->add_item( $item );
		$order->save();

		$persisted_items = wc_get_order( $order->get_id() )->get_items();
		$this->assertCount( 1, $persisted_items, 'Only the explicitly re-added line item should remain.' );
		$this->assertArrayHasKey( $item_id, $persisted_items, 'The re-added item should retain its ID.' );
		$this->assertSame( $updated_quantity, $persisted_items[ $item_id ]->get_quantity(), 'The re-added item should retain its updated quantity.' );
		$this->assertSame( 'preserved', $persisted_items[ $item_id ]->get_meta( '_readded_item' ), 'The re-added item should retain its metadata.' );
	}

	/**
	 * Provides full and typed deferred removal cases.
	 *
	 * @return array<string, array{string|null}>
	 */
	public static function provide_deferred_removal_types(): array {
		return array(
			'all item types' => array( null ),
			'line items'     => array( 'line_item' ),
		);
	}

	/**
	 * Create an unsaved order item of the given type.
	 *
	 * @param string $type Order item type.
	 * @param string $name Item name (the code for coupons).
	 * @return WC_Order_Item
	 */
	private function create_unsaved_order_item( string $type, string $name = 'Unsaved item' ): WC_Order_Item {
		$classes = array(
			'line_item' => WC_Order_Item_Product::class,
			'fee'       => WC_Order_Item_Fee::class,
			'shipping'  => WC_Order_Item_Shipping::class,
			'coupon'    => WC_Order_Item_Coupon::class,
			'tax'       => WC_Order_Item_Tax::class,
		);

		$item = new $classes[ $type ]();
		$item->set_name( $name );
		return $item;
	}

	/**
	 * Provides order item types.
	 *
	 * @return array<string, array{string}>
	 */
	public static function provide_order_item_types(): array {
		return array(
			'line item' => array( 'line_item' ),
			'fee'       => array( 'fee' ),
			'shipping'  => array( 'shipping' ),
			'coupon'    => array( 'coupon' ),
			'tax'       => array( 'tax' ),
		);
	}

	/**
	 * @testdox remove_item() should remove an unsaved item by its temporary key, so it is not saved with the order.
	 * @dataProvider provide_order_item_types
	 *
	 * @param string $type Order item type.
	 */
	public function test_remove_item_removes_unsaved_item( string $type ): void {
		$order = new WC_Order();
		$order->add_item( $this->create_unsaved_order_item( $type ) );
		$item_key = array_key_first( $order->get_items( $type ) );

		$order->remove_item( $item_key );

		$this->assertEmpty( $order->get_items( $type ), 'The unsaved item should be removed from the order straight away.' );

		$order->save();

		$this->assertEmpty( wc_get_order( $order->get_id() )->get_items( $type ), 'The removed item should not be saved.' );
	}

	/**
	 * @testdox remove_item() should remove only the requested entry when the same unsaved item is added twice.
	 * @dataProvider provide_order_item_types
	 *
	 * @param string $type Order item type.
	 */
	public function test_remove_item_preserves_other_entry_for_same_unsaved_object( string $type ): void {
		$order = new WC_Order();
		$item  = $this->create_unsaved_order_item( $type );
		$order->add_item( $item );
		$order->add_item( $item );
		$item_keys = array_keys( $order->get_items( $type ) );

		$order->remove_item( $item_keys[1] );

		$this->assertSame( array( $item_keys[0] => $item ), $order->get_items( $type ), 'Only the entry at the requested key should be removed.' );

		$order->save();

		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_items( $type ), 'The remaining entry should still be saved.' );
	}

	/**
	 * @testdox remove_item() should remove an unsaved item from a woocommerce_before_order_object_save callback.
	 */
	public function test_remove_item_removes_unsaved_item_during_before_save_hook(): void {
		$order = new WC_Order();
		$order->add_item( $this->create_unsaved_order_item( 'line_item', 'Original' ) );

		add_action(
			'woocommerce_before_order_object_save',
			function ( $order ) {
				foreach ( $order->get_items() as $item_id => $item ) {
					if ( 'Original' === $item->get_name() ) {
						$order->remove_item( $item_id );
						$order->add_item( $this->create_unsaved_order_item( 'line_item', 'Replacement' ) );
					}
				}
			}
		);

		$order->save();

		$names = array_map( fn( $item ) => $item->get_name(), wc_get_order( $order->get_id() )->get_items() );
		$this->assertSame( array( 'Replacement' ), array_values( $names ), 'Only the replacement item should be saved.' );
	}

	/**
	 * @testdox remove_item() should still defer deleting saved items, removed by int or numeric string ID, until the order is saved.
	 * @dataProvider provide_order_item_types
	 *
	 * @param string $type Order item type.
	 */
	public function test_remove_item_defers_deleting_saved_items_until_save( string $type ): void {
		$order = new WC_Order();
		$order->add_item( $this->create_unsaved_order_item( $type, 'first' ) );
		$order->add_item( $this->create_unsaved_order_item( $type, 'second' ) );
		$order->save();
		list( $first_id, $second_id ) = array_keys( $order->get_items( $type ) );

		$order->remove_item( $first_id );
		$order->remove_item( (string) $second_id );

		$this->assertEmpty( $order->get_items( $type ), 'The saved items should be removed from the order straight away.' );
		$this->assertInstanceOf( WC_Order_Item::class, WC_Order_Factory::get_order_item( $first_id ), 'The item removed by int ID should stay in the database until the order is saved.' );
		$this->assertInstanceOf( WC_Order_Item::class, WC_Order_Factory::get_order_item( $second_id ), 'The item removed by string ID should stay in the database until the order is saved.' );

		$order->save();

		$this->assertFalse( WC_Order_Factory::get_order_item( $first_id ), 'The item removed by int ID should be deleted when the order is saved.' );
		$this->assertFalse( WC_Order_Factory::get_order_item( $second_id ), 'The item removed by string ID should be deleted when the order is saved.' );
	}

	/**
	 * @testdox remove_item() should not remove a saved item when given its ID with a leading zero, a decimal or an exponent.
	 * @testWith ["0%d"]
	 *           ["%d.5"]
	 *           ["%de0"]
	 *
	 * @param string $format sprintf() format that turns the item ID into the string to pass.
	 */
	public function test_remove_item_ignores_non_canonical_numeric_string_ids( string $format ): void {
		$order = new WC_Order();
		$order->add_item( $this->create_unsaved_order_item( 'fee' ) );
		$order->save();
		$item_id = array_key_first( $order->get_items( 'fee' ) );

		$this->assertFalse( $order->remove_item( sprintf( $format, $item_id ) ) );
		$this->assertArrayHasKey( $item_id, $order->get_items( 'fee' ), 'The item should stay on the order.' );

		$order->save();

		$this->assertArrayHasKey( $item_id, wc_get_order( $order->get_id() )->get_items( 'fee' ), 'The item should stay in the database.' );
	}

	/**
	 * @testdox remove_item() should remove the item it resolves when a woocommerce_order_get_items filter changes the keys.
	 */
	public function test_remove_item_removes_resolved_item_when_filter_swaps_keys(): void {
		$order = new WC_Order();
		$order->add_item( $this->create_unsaved_order_item( 'fee', 'First' ) );
		$order->add_item( $this->create_unsaved_order_item( 'fee', 'Second' ) );
		$order->save();
		list( $first_id, $second_id ) = array_keys( $order->get_items( 'fee' ) );

		add_filter(
			'woocommerce_order_get_items',
			function ( $items ) use ( $first_id, $second_id ) {
				if ( isset( $items[ $first_id ], $items[ $second_id ] ) ) {
					list( $items[ $first_id ], $items[ $second_id ] ) = array( $items[ $second_id ], $items[ $first_id ] );
				}
				return $items;
			}
		);

		// A freshly loaded order resolves the key through the filtered list, so the first key returns the second fee.
		wp_cache_flush();
		$reloaded = wc_get_order( $order->get_id() );
		$reloaded->remove_item( $first_id );
		$remaining_ids = array_map( fn( $item ) => $item->get_id(), $reloaded->get_items( 'fee' ) );
		$reloaded->save();

		$this->assertSame( array( $first_id ), array_values( $remaining_ids ), 'The resolved item should be removed from the order.' );
		$this->assertFalse( WC_Order_Factory::get_order_item( $second_id ), 'The resolved item should be deleted.' );
		$this->assertInstanceOf( WC_Order_Item_Fee::class, WC_Order_Factory::get_order_item( $first_id ), 'The other item should be kept.' );
	}

	/**
	 * @testdox remove_coupon() should remove an unsaved coupon line.
	 */
	public function test_remove_coupon_removes_unsaved_coupon_line(): void {
		$order = new WC_Order();
		$order->add_item( $this->create_unsaved_order_item( 'coupon', 'unsaved-coupon' ) );

		$this->assertTrue( $order->remove_coupon( 'unsaved-coupon' ) );
		$this->assertEmpty( $order->get_coupon_codes(), 'The coupon line should be removed from the order straight away.' );

		$order->save();

		$this->assertEmpty( wc_get_order( $order->get_id() )->get_coupon_codes(), 'The removed coupon line should not be saved.' );
	}

	/**
	 * @testdox remove_coupon() should remove only the matching coupon when a woocommerce_order_get_items filter renumbers the keys.
	 */
	public function test_remove_coupon_removes_matching_coupon_when_filter_renumbers_keys(): void {
		$order = new WC_Order();
		$order->add_item( $this->create_unsaved_order_item( 'coupon', 'first-coupon' ) );
		$order->add_item( $this->create_unsaved_order_item( 'coupon', 'second-coupon' ) );
		$order->save();

		add_filter( 'woocommerce_order_get_items', 'array_values' );

		$order->remove_coupon( 'second-coupon' );
		$order->save();

		$this->assertSame( array( 'first-coupon' ), wc_get_order( $order->get_id() )->get_coupon_codes() );
	}

	/**
	 * @testdox update_taxes() should remove an unsaved tax line that duplicates the rate of a saved one.
	 */
	public function test_update_taxes_removes_unsaved_duplicate_tax_line(): void {
		$tax_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => '1',
				'tax_rate_order'    => '1',
			)
		);
		$fee         = $this->create_unsaved_order_item( 'fee' );
		$fee->set_taxes( array( 'total' => array( $tax_rate_id => '1' ) ) );

		$order = new WC_Order();
		$order->add_item( $fee );
		$order->update_taxes();
		$saved_tax_id = array_key_first( $order->get_taxes() );

		$duplicate = new WC_Order_Item_Tax();
		$duplicate->set_rate_id( $tax_rate_id );
		$order->add_item( $duplicate );
		$order->update_taxes();

		$this->assertSame( array( $saved_tax_id ), array_keys( $order->get_taxes() ), 'Only the saved tax line should remain on the order.' );
		$this->assertSame( array( $saved_tax_id ), array_keys( wc_get_order( $order->get_id() )->get_taxes() ), 'The duplicate tax line should not be saved.' );
	}

	/**
	 * @testdox update_taxes() should remove an unsaved tax line whose rate is no longer used by the order.
	 */
	public function test_update_taxes_removes_obsolete_unsaved_tax_line(): void {
		$order = new WC_Order();
		$order->add_item( $this->create_unsaved_order_item( 'tax' ) );

		$order->update_taxes();

		$this->assertEmpty( $order->get_taxes(), 'The obsolete tax line should be removed from the order.' );
		$this->assertEmpty( wc_get_order( $order->get_id() )->get_taxes(), 'The obsolete tax line should not be saved.' );
	}

	/**
	 * Create a product item for deferred deletion tests.
	 *
	 * @param WC_Product $product Product object.
	 * @param string     $name    Item name.
	 * @return WC_Order_Item_Product
	 */
	private function create_deferred_deletion_test_item( WC_Product $product, string $name ): WC_Order_Item_Product {
		$item = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'product'  => $product,
				'quantity' => 1,
				'subtotal' => 10,
				'total'    => 10,
			)
		);
		$item->set_name( $name );
		return $item;
	}

	/**
	 * @testdox Should preserve replacement items saved while bulk deletion is pending.
	 */
	public function test_remove_order_items_preserves_replacement_items_saved_before_order_save() {
		$order          = WC_Helper_Order::create_order();
		$original_items = $order->get_items();
		$product        = current( $original_items )->get_product();

		$order->remove_order_items();

		$early_saved_item_ids = array();
		$expected_item_names  = array();
		for ( $index = 1; $index <= 5; $index++ ) {
			$item_name             = 'Replacement ' . $index;
			$expected_item_names[] = $item_name;
			$item                  = $this->create_deferred_deletion_test_item( $product, $item_name );
			$item->add_meta_data( '_replacement_index', (string) $index, true );
			$order->add_item( $item );

			if ( $index <= 4 ) {
				$item->set_order_id( $order->get_id() );
				$early_saved_item_ids[] = $item->save();
			}
		}

		$order->save();

		$persisted_items = wc_get_order( $order->get_id() )->get_items();
		$this->assertEqualsCanonicalizing(
			$expected_item_names,
			array_map( static fn( $item ) => $item->get_name(), $persisted_items ),
			'Every replacement, and no original line item, should survive the deferred deletion.'
		);
		foreach ( $early_saved_item_ids as $item_id ) {
			$this->assertArrayHasKey( $item_id, $persisted_items, 'An early-saved replacement should retain its original item ID.' );
			$this->assertNotEmpty( $persisted_items[ $item_id ]->get_meta( '_replacement_index' ), 'An early-saved replacement should retain its metadata.' );
		}
	}

	/**
	 * @testdox Item-read filters should not control deletion snapshots, and deleted item caches should be cleared.
	 */
	public function test_remove_order_items_uses_unfiltered_snapshot_and_clears_item_cache() {
		$order                      = WC_Helper_Order::create_order();
		$original_line_item_ids     = array_keys( $order->get_items() );
		$original_shipping_item_ids = array_keys( $order->get_items( 'shipping' ) );
		$hide_items                 = static function () {
			return array();
		};

		add_filter( 'woocommerce_order_get_items', $hide_items );
		try {
			$order->remove_order_items();
		} finally {
			remove_filter( 'woocommerce_order_get_items', $hide_items );
		}

		$order->save();

		$persisted_order = wc_get_order( $order->get_id() );
		$this->assertNotEmpty( $original_line_item_ids, 'The test order should initially contain line items.' );
		$this->assertNotEmpty( $original_shipping_item_ids, 'The test order should initially contain shipping items.' );
		$this->assertCount( 0, $persisted_order->get_items(), 'The read filter should not prevent persisted line items from being deleted.' );
		$this->assertCount( 0, $persisted_order->get_items( 'shipping' ), 'The read filter should not prevent persisted shipping items from being deleted.' );

		foreach ( array_merge( $original_line_item_ids, $original_shipping_item_ids ) as $item_id ) {
			$this->assertFalse(
				WC_Order_Factory::get_order_item( $item_id ),
				'Deleted items should not remain available from the item cache.'
			);
		}
	}

	/**
	 * @testdox Should delete persisted items whose types are not registered with the order object.
	 * @dataProvider provide_unregistered_item_removal_types
	 *
	 * @param string|null $type Item type to remove, or null for every type.
	 */
	public function test_remove_order_items_deletes_unregistered_persisted_item_types( $type ) {
		global $wpdb;

		$order = WC_Helper_Order::create_order();
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_order_items',
			array(
				'order_item_name' => 'Extension item',
				'order_item_type' => 'extension_item',
				'order_id'        => $order->get_id(),
			),
			array( '%s', '%s', '%d' )
		);
		$extension_item_id = (int) $wpdb->insert_id;
		wc_add_order_item_meta( $extension_item_id, '_extension_item_test', 'present' );

		$this->assertGreaterThan( 0, $extension_item_id, 'Precondition: an extension item should be persisted.' );
		$this->assertSame( 'present', wc_get_order_item_meta( $extension_item_id, '_extension_item_test', true ), 'Precondition: extension item metadata should be persisted.' );

		$order->remove_order_items( $type );
		$order->save();

		$this->assertNull(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_items WHERE order_item_id = %d",
					$extension_item_id
				)
			),
			'An unregistered persisted item should be deleted.'
		);
		$this->assertNull(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_id FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE order_item_id = %d",
					$extension_item_id
				)
			),
			'Metadata for an unregistered persisted item should be deleted.'
		);
	}

	/**
	 * Provide full and typed removal requests for unregistered persisted items.
	 *
	 * @return array<string, array{string|null}>
	 */
	public static function provide_unregistered_item_removal_types(): array {
		return array(
			'full removal'  => array( null ),
			'typed removal' => array( 'extension_item' ),
		);
	}

	/**
	 * @testdox Should preserve replacement items saved while deletion by type is pending.
	 */
	public function test_remove_order_items_by_type_preserves_replacement_items_saved_before_order_save() {
		$order                 = WC_Helper_Order::create_order();
		$original_items        = $order->get_items();
		$product               = current( $original_items )->get_product();
		$original_shipping_ids = array_keys( $order->get_items( 'shipping' ) );

		$order->remove_order_items( 'line_item' );

		$early_saved_item = $this->create_deferred_deletion_test_item( $product, 'Early-saved replacement' );
		$early_saved_item->add_meta_data( '_typed_removal_test', 'preserved', true );
		$order->add_item( $early_saved_item );
		$early_saved_item->set_order_id( $order->get_id() );
		$early_saved_item_id = $early_saved_item->save();

		$unsaved_item = $this->create_deferred_deletion_test_item( $product, 'Unsaved replacement' );
		$order->add_item( $unsaved_item );

		$order->save();

		$persisted_order = wc_get_order( $order->get_id() );
		$persisted_items = $persisted_order->get_items();
		$this->assertEqualsCanonicalizing(
			array( 'Early-saved replacement', 'Unsaved replacement' ),
			array_map( static fn( $item ) => $item->get_name(), $persisted_items ),
			'Both replacements, and no original line item, should survive the typed deferred deletion.'
		);
		$this->assertArrayHasKey( $early_saved_item_id, $persisted_items, 'The early-saved replacement should retain its item ID.' );
		$this->assertSame( 'preserved', $persisted_items[ $early_saved_item_id ]->get_meta( '_typed_removal_test' ), 'The early-saved replacement should retain its metadata.' );
		$this->assertSame( $original_shipping_ids, array_keys( $persisted_order->get_items( 'shipping' ) ), 'Items of other types should remain unchanged.' );
	}

	/**
	 * @testdox Repeated removal requests should combine their persisted item snapshots.
	 * @dataProvider provide_repeated_remove_order_items_sequences
	 *
	 * @param string|null $first_type              First removal type.
	 * @param string|null $second_type             Second removal type.
	 * @param bool        $should_preserve_shipping Whether shipping should survive.
	 */
	public function test_repeated_remove_order_items_combines_snapshots( $first_type, $second_type, $should_preserve_shipping ) {
		$order                 = WC_Helper_Order::create_order();
		$original_items        = $order->get_items();
		$original_item_ids     = array_keys( $original_items );
		$product               = current( $original_items )->get_product();
		$original_shipping_ids = array_keys( $order->get_items( 'shipping' ) );

		$order->remove_order_items( $first_type );

		$intermediate_item = $this->create_deferred_deletion_test_item( $product, 'Intermediate replacement' );
		$order->add_item( $intermediate_item );
		$intermediate_item->set_order_id( $order->get_id() );
		$intermediate_item_id = $intermediate_item->save();

		$order->remove_order_items( $second_type );

		$final_item = $this->create_deferred_deletion_test_item( $product, 'Final replacement' );
		$order->add_item( $final_item );
		$order->save();

		$persisted_order = wc_get_order( $order->get_id() );
		$persisted_items = $persisted_order->get_items();
		$this->assertSame(
			array( 'Final replacement' ),
			array_values( array_map( static fn( $item ) => $item->get_name(), $persisted_items ) ),
			'Only the item added after the final removal should survive.'
		);
		$this->assertArrayNotHasKey( $intermediate_item_id, $persisted_items, 'The intermediate item should be deleted by the second removal.' );
		foreach ( $original_item_ids as $original_item_id ) {
			$this->assertArrayNotHasKey( $original_item_id, $persisted_items, 'Items captured by the first removal should still be deleted.' );
		}

		if ( $should_preserve_shipping ) {
			$this->assertSame( $original_shipping_ids, array_keys( $persisted_order->get_items( 'shipping' ) ), 'Typed removals should preserve other item types.' );
		} else {
			$this->assertCount( 0, $persisted_order->get_items( 'shipping' ), 'A full removal should remove other item types.' );
		}
	}

	/**
	 * Provide repeated removal sequences.
	 *
	 * @return array<string, array{string|null, string|null, bool}>
	 */
	public static function provide_repeated_remove_order_items_sequences(): array {
		return array(
			'typed then typed' => array( 'line_item', 'line_item', true ),
			'full then typed'  => array( null, 'line_item', false ),
			'typed then full'  => array( 'line_item', null, false ),
		);
	}

	/**
	 * @testdox Should synchronously invoke custom data store item deletion behavior.
	 * @testWith [null]
	 *           ["line_item"]
	 *
	 * @param string|null $type Item type, or null for every type.
	 */
	public function test_remove_order_items_invokes_custom_data_store_delete_items( $type ) {
		$order                 = WC_Helper_Order::create_order();
		$original_data_store   = $order->get_data_store();
		$line_item_ids         = array_keys( $order->get_items() );
		$shipping_item_ids     = array_keys( $order->get_items( 'shipping' ) );
		$expected_deleted_ids  = null === $type ? array_merge( $line_item_ids, $shipping_item_ids ) : $line_item_ids;
		$expected_retained_ids = null === $type ? array() : $shipping_item_ids;

		// phpcs:disable Squiz.Commenting -- Anonymous test double methods are self-explanatory.
		$custom_data_store = new class( $original_data_store ) extends WC_Order_Data_Store_CPT {
			public $deleted_item_types = array();

			private $delegate;

			public function __construct( $delegate ) {
				$this->delegate = $delegate;
			}

			public function update( &$order ) {
				return $this->delegate->update( $order );
			}

			public function delete_items( $order, $type = null ) {
				$this->deleted_item_types[] = $type;
				return $this->delegate->delete_items( $order, $type );
			}
		};
		// phpcs:enable Squiz.Commenting

		$data_store_filter  = static function () use ( $custom_data_store ) {
			return $custom_data_store;
		};
		$removed_item_types = array();
		$removed_hook       = static function ( $hook_order, $hook_type ) use ( &$removed_item_types ) {
			$removed_item_types[] = $hook_type;
		};
		add_filter( 'woocommerce_order_data_store', $data_store_filter, PHP_INT_MAX );
		add_action( 'woocommerce_removed_order_items', $removed_hook, 10, 2 );

		$reflection = new ReflectionProperty( WC_Data::class, 'data_store' );
		$reflection->setAccessible( true );
		$reflection->setValue( $order, new WC_Data_Store( 'order' ) );

		$order->remove_order_items( $type );

		$this->assertSame( array( $type ), $custom_data_store->deleted_item_types, 'The custom delete_items() implementation should run synchronously with the requested type.' );
		$this->assertSame( array( $type ), $removed_item_types, 'The post-removal hook should run synchronously with the requested type.' );
		foreach ( $expected_deleted_ids as $item_id ) {
			$this->assertFalse( WC_Order_Factory::get_order_item( $item_id ), 'Items selected for removal should be deleted synchronously.' );
		}
		foreach ( $expected_retained_ids as $item_id ) {
			$this->assertInstanceOf( WC_Order_Item::class, WC_Order_Factory::get_order_item( $item_id ), 'Items of other types should be retained.' );
		}

		$order->save();

		$this->assertSame( array( $type ), $custom_data_store->deleted_item_types, 'Saving should not invoke the custom delete_items() implementation again.' );
		$this->assertSame( array( $type ), $removed_item_types, 'Saving should not fire the post-removal hook again.' );
	}

	/**
	 * @testdox Should defer deletion when a custom data store opts in to ID-based deletion.
	 */
	public function test_remove_order_items_defers_custom_data_store_id_deletion() {
		$order               = WC_Helper_Order::create_order();
		$original_items      = $order->get_items();
		$product             = current( $original_items )->get_product();
		$original_data_store = $order->get_data_store();
		$original_item_ids   = array_merge( array_keys( $original_items ), array_keys( $order->get_items( 'shipping' ) ) );

		// phpcs:disable Squiz.Commenting -- Anonymous test double methods are self-explanatory.
		$custom_data_store = new class( $original_data_store ) extends WC_Order_Data_Store_CPT {
			public $delete_items_call_count = 0;

			public $deleted_item_id_batches = array();

			private $delegate;

			public function __construct( $delegate ) {
				$this->delegate = $delegate;
			}

			public function update( &$order ) {
				return $this->delegate->update( $order );
			}

			public function delete_items( $order, $type = null ) {
				++$this->delete_items_call_count;
				return $this->delegate->delete_items( $order, $type );
			}

			public function delete_items_by_ids( $order, $ids ) {
				$this->deleted_item_id_batches[] = $ids;
				return $this->delegate->delete_items_by_ids( $order, $ids );
			}
		};
		// phpcs:enable Squiz.Commenting

		$data_store_filter = static function () use ( $custom_data_store ) {
			return $custom_data_store;
		};
		add_filter( 'woocommerce_order_data_store', $data_store_filter, PHP_INT_MAX );

		try {
			$reflection = new ReflectionProperty( WC_Data::class, 'data_store' );
			$reflection->setAccessible( true );
			$reflection->setValue( $order, new WC_Data_Store( 'order' ) );

			$order->remove_order_items();

			$this->assertSame( 0, $custom_data_store->delete_items_call_count, 'The legacy deletion override should not run when custom ID-based deletion is available.' );
			$this->assertSame( array(), $custom_data_store->deleted_item_id_batches, 'ID-based deletion should remain deferred until save().' );
			foreach ( $original_item_ids as $item_id ) {
				$this->assertInstanceOf( WC_Order_Item::class, WC_Order_Factory::get_order_item( $item_id ), 'Items should remain persisted until save().' );
			}

			$replacement_item = $this->create_deferred_deletion_test_item( $product, 'Early-saved replacement' );
			$replacement_item->add_meta_data( '_custom_id_deletion_test', 'preserved', true );
			$order->add_item( $replacement_item );
			$replacement_item->set_order_id( $order->get_id() );
			$replacement_item_id = $replacement_item->save();

			$order->save();
		} finally {
			remove_filter( 'woocommerce_order_data_store', $data_store_filter, PHP_INT_MAX );
		}

		$this->assertSame( 0, $custom_data_store->delete_items_call_count, 'The legacy deletion override should not run during save().' );
		$this->assertCount( 1, $custom_data_store->deleted_item_id_batches, 'The custom ID-based deletion override should run once during save().' );
		$this->assertEqualsCanonicalizing( $original_item_ids, $custom_data_store->deleted_item_id_batches[0], 'The custom ID-based deletion override should receive the snapshotted item IDs.' );
		foreach ( $original_item_ids as $item_id ) {
			$this->assertFalse( WC_Order_Factory::get_order_item( $item_id ), 'Snapshotted items should be deleted during save().' );
		}
		$persisted_replacement = WC_Order_Factory::get_order_item( $replacement_item_id );
		$this->assertInstanceOf( WC_Order_Item::class, $persisted_replacement, 'An item saved after removal should not be deleted during save().' );
		$this->assertSame( 'preserved', $persisted_replacement->get_meta( '_custom_id_deletion_test' ), 'The replacement item metadata should be preserved.' );
	}

	/**
	 * @testdox Should preserve replacement items with a legacy custom data store lacking ID snapshot and deletion methods.
	 */
	public function test_remove_order_items_preserves_replacements_with_custom_data_store_fallback() {
		$order             = WC_Helper_Order::create_order();
		$original_items    = $order->get_items();
		$original_item_ids = array_merge( array_keys( $original_items ), array_keys( $order->get_items( 'shipping' ) ) );
		$product           = current( $original_items )->get_product();

		$original_data_store = $order->get_data_store();
		// phpcs:disable Squiz.Commenting -- Anonymous test double methods are self-explanatory.
		$custom_data_store = new class( $original_data_store ) extends WC_Data_Store {
			private $delegate;

			public function __construct( $delegate ) {
				parent::__construct( 'order' );
				$this->delegate = $delegate;
			}

			public function has_callable( string $method ): bool {
				return in_array( $method, array( 'delete_items', 'get_item_ids', 'delete_items_by_ids' ), true ) ? false : $this->delegate->has_callable( $method );
			}

			public function update( &$data ) {
				return $this->delegate->update( $data );
			}

			public function get_current_class_name() {
				return get_class( $this );
			}

			public function __call( $method, $parameters ) {
				return $this->delegate->{$method}( ...$parameters );
			}
		};
		// phpcs:enable Squiz.Commenting

		$reflection = new ReflectionProperty( WC_Data::class, 'data_store' );
		$reflection->setAccessible( true );
		$reflection->setValue( $order, $custom_data_store );

		$order->remove_order_items();

		foreach ( $original_item_ids as $item_id ) {
			$this->assertInstanceOf( WC_Order_Item::class, WC_Order_Factory::get_order_item( $item_id ), 'Items should remain persisted until save().' );
		}

		$early_saved_item = $this->create_deferred_deletion_test_item( $product, 'Early-saved replacement' );
		$early_saved_item->add_meta_data( '_fallback_test', 'preserved', true );
		$order->add_item( $early_saved_item );
		$early_saved_item->set_order_id( $order->get_id() );
		$early_saved_item_id = $early_saved_item->save();

		$unsaved_item = $this->create_deferred_deletion_test_item( $product, 'Unsaved replacement' );
		$order->add_item( $unsaved_item );
		$order->save();

		$persisted_items = wc_get_order( $order->get_id() )->get_items();
		$this->assertEqualsCanonicalizing(
			array( 'Early-saved replacement', 'Unsaved replacement' ),
			array_map( static fn( $item ) => $item->get_name(), $persisted_items ),
			'Both replacements, and no original item, should survive the custom data store fallback.'
		);
		$this->assertArrayHasKey( $early_saved_item_id, $persisted_items, 'The early-saved replacement should retain its item ID.' );
		$this->assertSame( 'preserved', $persisted_items[ $early_saved_item_id ]->get_meta( '_fallback_test' ), 'The early-saved replacement should retain its metadata.' );
	}

	/**
	 * @testdox Should keep original items in the DB if save() never runs after remove_order_items().
	 */
	public function test_remove_order_items_preserves_db_items_if_save_not_called() {
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		$original_line_item_ids = array_keys( $order->get_items() );
		$original_shipping_ids  = array_keys( $order->get_items( 'shipping' ) );

		$order->remove_order_items();

		unset( $order );
		wp_cache_flush();

		$reloaded = wc_get_order( $order_id );
		$this->assertSame(
			$original_line_item_ids,
			array_keys( $reloaded->get_items() ),
			'Line items should remain intact when remove_order_items() is not followed by save().'
		);
		$this->assertSame(
			$original_shipping_ids,
			array_keys( $reloaded->get_items( 'shipping' ) ),
			'Shipping items should remain intact when remove_order_items() is not followed by save().'
		);
	}

	/**
	 * @testdox Should only remove items of the requested type when a type is passed.
	 */
	public function test_remove_order_items_by_type_defers_db_deletion() {
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		$order->remove_order_items( 'line_item' );

		$before_save = wc_get_order( $order_id );
		$this->assertNotEmpty( $before_save->get_items(), 'Line items should still be in the DB before save().' );
		$this->assertNotEmpty( $before_save->get_items( 'shipping' ), 'Shipping items should still be in the DB before save().' );

		$order->save();

		$after_save = wc_get_order( $order_id );
		$this->assertCount( 0, $after_save->get_items(), 'Line items should be removed after save().' );
		$this->assertNotEmpty( $after_save->get_items( 'shipping' ), 'Shipping items should not be removed when only line_item was requested.' );
	}

	/**
	 * @testdox Pre-hook fires immediately and post-hook fires after the deferred DB delete during save.
	 */
	public function test_remove_order_items_action_hooks_fire_at_correct_times() {
		$order = WC_Helper_Order::create_order();

		$pre_calls    = array();
		$post_calls   = array();
		$expected_log = array(
			array(
				'order_id' => $order->get_id(),
				'type'     => 'line_item',
			),
		);

		$pre_callback  = function ( $fired_order, $type ) use ( &$pre_calls ) {
			$pre_calls[] = array(
				'order_id' => $fired_order->get_id(),
				'type'     => $type,
			);
		};
		$post_callback = function ( $fired_order, $type ) use ( &$post_calls ) {
			$post_calls[] = array(
				'order_id' => $fired_order->get_id(),
				'type'     => $type,
			);
		};

		add_action( 'woocommerce_remove_order_items', $pre_callback, 10, 2 );
		add_action( 'woocommerce_removed_order_items', $post_callback, 10, 2 );

		$order->remove_order_items( 'line_item' );

		$this->assertSame(
			$expected_log,
			$pre_calls,
			'woocommerce_remove_order_items should fire once when removal is requested.'
		);
		$this->assertSame(
			array(),
			$post_calls,
			'woocommerce_removed_order_items should not fire until the deferred DB delete runs in save().'
		);

		$order->save();

		$this->assertSame(
			$expected_log,
			$post_calls,
			'woocommerce_removed_order_items should fire once with the requested type after save() commits the delete.'
		);
	}

	/**
	 * @testdox Post-hook fires once with null type after save() commits a full removal.
	 */
	public function test_remove_order_items_post_hook_for_all_types_fires_with_null_after_save() {
		$order = WC_Helper_Order::create_order();

		$post_calls    = array();
		$post_callback = function ( $fired_order, $type ) use ( &$post_calls ) {
			$post_calls[] = array(
				'order_id' => $fired_order->get_id(),
				'type'     => $type,
			);
		};

		add_action( 'woocommerce_removed_order_items', $post_callback, 10, 2 );

		try {
			$order->remove_order_items();

			$this->assertSame( array(), $post_calls, 'Post-hook should not fire before save().' );

			$order->save();
		} finally {
			remove_action( 'woocommerce_removed_order_items', $post_callback, 10 );
		}

		$this->assertSame(
			array(
				array(
					'order_id' => $order->get_id(),
					'type'     => null,
				),
			),
			$post_calls,
			'Post-hook should fire once with a null type after a full remove_order_items() commits in save().'
		);
	}

	/**
	 * @testdox Should retain queued item types when a post-hook callback throws so a subsequent save() can drain them.
	 */
	public function test_save_items_preserves_queued_types_when_post_hook_throws() {
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		$order->remove_order_items( 'line_item' );
		$order->remove_order_items( 'shipping' );

		$hook_calls = array();
		$callback   = function ( $fired_order, $type ) use ( &$hook_calls ) {
			$hook_calls[] = $type;
			if ( 'line_item' === $type ) {
				throw new RuntimeException( 'simulated hook failure' );
			}
		};

		add_action( 'woocommerce_removed_order_items', $callback, 10, 2 );

		try {
			$order->save();

			// Intermediate checkpoint: line_item was processed (its post-hook threw),
			// shipping should remain queued. Reload from the data store so we're
			// asserting persisted state rather than the in-memory order.
			$after_first_save = wc_get_order( $order_id );
			$this->assertCount( 0, $after_first_save->get_items(), 'Line items should be removed from the DB after the first save().' );
			$this->assertNotEmpty( $after_first_save->get_items( 'shipping' ), 'Shipping items should remain in the DB until the retry save() drains them.' );
			$this->assertSame( array( 'line_item' ), $hook_calls, 'Only the line_item post-hook should have fired during the first save().' );

			$order->save();
		} finally {
			remove_action( 'woocommerce_removed_order_items', $callback, 10 );
		}

		$reloaded = wc_get_order( $order_id );
		$this->assertCount( 0, $reloaded->get_items(), 'Line items should be removed from the DB across the two saves.' );
		$this->assertCount( 0, $reloaded->get_items( 'shipping' ), 'Shipping items should be removed from the DB on the retry save after the first hook threw.' );
		$this->assertSame(
			array( 'line_item', 'shipping' ),
			$hook_calls,
			'Post-hook should fire for each type exactly once across the two saves, even though the first call threw.'
		);
	}

	/**
	 * @testdox Should ignore non-string item types and trigger _doing_it_wrong.
	 */
	public function test_remove_order_items_rejects_non_string_type() {
		$order = WC_Helper_Order::create_order();

		$this->setExpectedIncorrectUsage( 'WC_Abstract_Order::remove_order_items' );

		$pre_calls = array();
		$pre_hook  = function ( $fired_order, $type ) use ( &$pre_calls ) {
			$pre_calls[] = $type;
		};
		add_action( 'woocommerce_remove_order_items', $pre_hook, 10, 2 );

		try {
			$order->remove_order_items( array( 'line_item' ) );
		} finally {
			remove_action( 'woocommerce_remove_order_items', $pre_hook, 10 );
		}

		$this->assertSame(
			array(),
			$pre_calls,
			'Pre-hook should not fire for a non-string type — the guard returns before the hook.'
		);
		$this->assertNotEmpty( $order->get_items(), 'Line items should remain in memory since the guard ignored the malformed type.' );
	}

	/**
	 * @testdox Should clear in-memory items for extension-registered groups when remove_order_items() is called without a type.
	 */
	public function test_remove_order_items_clears_custom_filter_groups() {
		$order   = WC_Helper_Order::create_order();
		$adjust  = function ( $type_to_group ) {
			$type_to_group['custom_unit_test_type'] = 'custom_unit_test_lines';
			return $type_to_group;
		};
		$reflect = new ReflectionClass( $order );

		add_filter( 'woocommerce_order_type_to_group', $adjust );

		$items_prop = $reflect->getProperty( 'items' );
		$items_prop->setAccessible( true );
		$items = $items_prop->getValue( $order );

		$items['custom_unit_test_lines'] = array( 'sentinel' );
		$items_prop->setValue( $order, $items );

		$order->remove_order_items();

		$items_after = $items_prop->getValue( $order );
		$this->assertArrayHasKey(
			'custom_unit_test_lines',
			$items_after,
			'Filter-registered groups should be present as keys after the in-memory clear.'
		);
		$this->assertSame(
			array(),
			$items_after['custom_unit_test_lines'],
			'Filter-registered group should be cleared to an empty array — not left with stale entries.'
		);
	}

	/**
	 * Register a custom order status so it survives set_status() and is prefixed on save.
	 *
	 * Registers it in the valid order statuses (so set_status keeps it) and as a post status
	 * (so get_post_status adds the wc- prefix, which is what pushes it over the column limit).
	 *
	 * @param string $status Unprefixed order status key.
	 */
	private function register_custom_order_status( string $status ): void {
		$prefixed = 'wc-' . $status;

		add_filter(
			'wc_order_statuses',
			function ( $statuses ) use ( $prefixed ) {
				$statuses[ $prefixed ] = 'Custom status for testing';
				return $statuses;
			}
		);
		register_post_status( $prefixed );
		$this->registered_order_statuses[] = $prefixed;
	}

	/**
	 * @testdox Should warn when an order is saved with a status that exceeds the storage limit.
	 */
	public function test_saving_an_order_with_a_too_long_status_warns() {
		$this->setExpectedIncorrectUsage( 'Abstract_WC_Order_Data_Store_CPT::get_post_status' );

		// 'wc-' + 18 characters = 21, one over the 20-character storage limit.
		$status = str_repeat( 'a', 18 );
		$this->register_custom_order_status( $status );

		$order = WC_Helper_Order::create_order();
		$order->set_status( $status );
		$order->save();
	}

	/**
	 * @testdox Should not warn when an order is saved with a status at the storage limit.
	 */
	public function test_saving_an_order_with_a_status_at_the_limit_does_not_warn() {
		// 'wc-' + 17 characters = 20, exactly the storage limit.
		$status = str_repeat( 'a', 17 );
		$this->register_custom_order_status( $status );

		$order = WC_Helper_Order::create_order();
		$order->set_status( $status );
		$order->save();

		$this->assertSame( $status, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * @testdox Should keep a paid order's status, payment state and stock when given an unregistered status.
	 * @testWith ["not-a-status"]
	 *           ["wc-not-a-status"]
	 *           [""]
	 *
	 * @param string $invalid_status A status that isn't registered.
	 */
	public function test_unregistered_status_leaves_a_paid_order_unchanged( string $invalid_status ): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();

		// The helper adds 4 of the product; completing payment reduces stock through the real hook.
		$order = WC_Helper_Order::create_order( 1, $product );
		$order->payment_complete();

		$paid_date = $order->get_date_paid();
		$this->assertSame( OrderStatus::PROCESSING, $order->get_status(), 'Payment should move the order to processing.' );
		$this->assertNotNull( $paid_date, 'Payment should record a paid date.' );
		$this->assertSame( 6, wc_get_product( $product->get_id() )->get_stock_quantity(), 'Payment should reduce stock.' );

		$pending_actions = did_action( 'woocommerce_order_status_pending' );
		$changed_actions = did_action( 'woocommerce_order_status_changed' );

		$this->setExpectedIncorrectUsage( 'WC_Abstract_Order::set_status' );
		$order->update_status( $invalid_status );

		$reloaded_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PROCESSING, $reloaded_order->get_status(), 'The order should keep its status.' );

		$reloaded_paid_date = $reloaded_order->get_date_paid();
		$this->assertNotNull( $reloaded_paid_date, 'The paid date should remain set.' );
		$this->assertSame( $paid_date->getTimestamp(), $reloaded_paid_date->getTimestamp(), 'The paid date should be unchanged.' );

		$this->assertFalse( $reloaded_order->needs_payment(), 'The order should not ask for payment again.' );
		$this->assertSame( 6, wc_get_product( $product->get_id() )->get_stock_quantity(), 'Stock should not be restored.' );
		$this->assertSame( $pending_actions, did_action( 'woocommerce_order_status_pending' ), 'No transition to pending should fire.' );
		$this->assertSame( $changed_actions, did_action( 'woocommerce_order_status_changed' ), 'No status change should fire.' );
	}

	/**
	 * @testdox Should keep a paid order's stored status when a filter changes its displayed status and an unregistered status is set.
	 */
	public function test_unregistered_status_keeps_the_stored_status_when_the_displayed_status_is_filtered(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->payment_complete();
		$this->assertSame( OrderStatus::PROCESSING, $order->get_status( 'edit' ), 'Payment should store the processing status.' );
		$this->assertFalse( $order->needs_payment(), 'A paid order should not need payment.' );
		$this->assertSame( 6, wc_get_product( $product->get_id() )->get_stock_quantity(), 'Payment should reduce stock.' );

		$pending_actions = did_action( 'woocommerce_order_status_pending' );
		$changed_actions = did_action( 'woocommerce_order_status_changed' );

		$show_as_pending = static function () {
			return OrderStatus::PENDING;
		};
		add_filter( 'woocommerce_order_get_status', $show_as_pending );

		$this->setExpectedIncorrectUsage( 'WC_Abstract_Order::set_status' );
		$order->update_status( 'not-a-status' );

		$this->assertSame( OrderStatus::PROCESSING, wc_get_order( $order->get_id() )->get_status( 'edit' ), 'The stored status should stay processing, not the filtered pending.' );

		remove_filter( 'woocommerce_order_get_status', $show_as_pending );

		$reloaded_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PROCESSING, $reloaded_order->get_status(), 'The order should keep its status.' );
		$this->assertFalse( $reloaded_order->needs_payment(), 'The order should not ask for payment again.' );
		$this->assertSame( 6, wc_get_product( $product->get_id() )->get_stock_quantity(), 'Stock should not be restored.' );
		$this->assertSame( $pending_actions, did_action( 'woocommerce_order_status_pending' ), 'No transition to pending should fire.' );
		$this->assertSame( $changed_actions, did_action( 'woocommerce_order_status_changed' ), 'No status change should fire.' );
	}

	/**
	 * @testdox Should keep a custom status whose plugin is no longer active when given an unregistered status.
	 */
	public function test_unregistered_status_keeps_a_custom_status_that_is_no_longer_registered(): void {
		$add_custom_status = static function ( $statuses ) {
			$statuses['wc-legacy-status'] = 'Legacy status';
			return $statuses;
		};
		add_filter( 'wc_order_statuses', $add_custom_status );
		register_post_status( 'wc-legacy-status', array( 'label' => 'Legacy status' ) );

		$order = WC_Helper_Order::create_order();
		$order->set_status( 'legacy-status' );
		$order->save();

		// Simulate deactivating the plugin that registered the status.
		remove_filter( 'wc_order_statuses', $add_custom_status );
		unset( $GLOBALS['wp_post_statuses']['wc-legacy-status'] );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'legacy-status', $order->get_status( 'edit' ), 'The order should be stored with the custom status.' );

		$pending_actions = did_action( 'woocommerce_order_status_pending' );
		$changed_actions = did_action( 'woocommerce_order_status_changed' );

		$this->setExpectedIncorrectUsage( 'WC_Abstract_Order::set_status' );
		$order->update_status( 'not-a-status' );

		$this->assertSame( 'legacy-status', wc_get_order( $order->get_id() )->get_status( 'edit' ), 'The order should keep its custom status.' );
		$this->assertSame( $pending_actions, did_action( 'woocommerce_order_status_pending' ), 'No transition to pending should fire.' );
		$this->assertSame( $changed_actions, did_action( 'woocommerce_order_status_changed' ), 'No status change should fire.' );
	}

	/**
	 * @testdox Should still fall back to pending, without a warning, when the current status is empty or a special status.
	 * @testWith ["auto-draft"]
	 *           ["draft"]
	 *           ["trash"]
	 *           [""]
	 *
	 * @param string $current_status An empty or special current status.
	 */
	public function test_unregistered_status_falls_back_to_pending_when_current_status_is_empty_or_special( string $current_status ): void {
		$order = new WC_Order();
		$order->set_object_read( false );
		$order->set_status( $current_status );
		$order->set_object_read( true );

		$order->set_status( 'not-a-status' );

		$this->assertSame( OrderStatus::PENDING, $order->get_status(), 'An order with an empty or special status should fall back to pending.' );
	}

	/**
	 * @testdox save() records the exception when the order could not be persisted, and a later successful save() clears it.
	 */
	public function test_get_last_save_error_reports_a_failed_save_until_the_next_successful_one(): void {
		$order = wc_create_order();
		$this->assertNull( $order->get_last_save_error(), 'A successful save should report no error.' );

		$fail = function () {
			throw new Exception( 'Forced save failure' );
		};
		add_action( 'woocommerce_before_order_object_save', $fail );
		$order->set_total( '5.00' );
		$order->save();
		remove_action( 'woocommerce_before_order_object_save', $fail );

		$this->assertInstanceOf( Exception::class, $order->get_last_save_error() );
		$this->assertSame( 'Forced save failure', $order->get_last_save_error()->getMessage() );

		$order->save();

		$this->assertNull( $order->get_last_save_error(), 'A later successful save should clear the error.' );
		$this->assertSame( '5.00', wc_get_order( $order->get_id() )->get_total() );
	}

	/**
	 * @testdox save() does not report a failure when only a woocommerce_after_order_object_save callback throws, since the order was already persisted.
	 */
	public function test_get_last_save_error_ignores_exceptions_from_after_save_callbacks(): void {
		$order = wc_create_order();

		$fail = function () {
			throw new Exception( 'After-save callback failure' );
		};
		add_action( 'woocommerce_after_order_object_save', $fail );
		$order->set_total( '7.00' );
		$order->save();
		remove_action( 'woocommerce_after_order_object_save', $fail );

		$this->assertNull( $order->get_last_save_error() );
		$this->assertSame( '7.00', wc_get_order( $order->get_id() )->get_total() );
	}

	/**
	 * @testdox update_status() returns false when the order could not be saved.
	 */
	public function test_update_status_returns_false_when_the_save_fails(): void {
		$order = wc_create_order();

		$fail = function () {
			throw new Exception( 'Forced save failure' );
		};
		add_action( 'woocommerce_before_order_object_save', $fail );
		$result = $order->update_status( OrderStatus::PROCESSING );
		remove_action( 'woocommerce_before_order_object_save', $fail );

		$this->assertFalse( $result );
		$this->assertTrue( $order->update_status( OrderStatus::PROCESSING ), 'update_status() should return true once the save succeeds.' );
	}

	/**
	 * Try to hold the per-user coupon allowance for a new, unsaved order, as the checkout does.
	 *
	 * @param string $code          Coupon code in the cart.
	 * @param string $billing_email Billing email of the checkout.
	 * @return string|null The error message, or null when the hold was taken.
	 */
	private function try_hold_coupon( string $code, string $billing_email ): ?string {
		WC()->cart->set_applied_coupons( array( $code ) );
		$order = new WC_Order();
		$order->set_billing_email( $billing_email );
		try {
			$order->hold_applied_coupons( $billing_email );
			return null;
		} catch ( Exception $e ) {
			return $e->getMessage();
		}
	}

	/**
	 * @testdox A guest cannot hold a per-user coupon that the account owning the billing email already used.
	 */
	public function test_hold_applied_coupons_counts_use_of_account_that_owns_guest_email(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'owner@example.com' ) );
		WC_Helper_Coupon::create_coupon( 'hold_owner_use', array( 'usage_limit_per_user' => '1' ) );
		add_post_meta( ( new WC_Coupon( 'hold_owner_use' ) )->get_id(), '_used_by', (string) $user_id );
		wp_set_current_user( 0 );

		$this->assertStringContainsString( 'You have used this coupon', (string) $this->try_hold_coupon( 'hold_owner_use', 'owner@example.com' ), 'A use stored under the owner ID, with no email record, is found by email' );
		$this->assertNull( $this->try_hold_coupon( 'hold_owner_use', 'someone-else@example.com' ), 'An unrelated guest keeps their allowance' );
	}

	/**
	 * @testdox A logged in customer cannot take a second hold while their first hold is still active.
	 */
	public function test_hold_applied_coupons_counts_own_active_hold(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'parallel@example.com' ) );
		WC_Helper_Coupon::create_coupon( 'hold_parallel', array( 'usage_limit_per_user' => '1' ) );
		wp_set_current_user( $user_id );

		$this->assertNull( $this->try_hold_coupon( 'hold_parallel', 'parallel@example.com' ), 'The first checkout takes the hold' );
		$this->assertStringContainsString( 'You have used this coupon', (string) $this->try_hold_coupon( 'hold_parallel', 'parallel@example.com' ), 'The second checkout sees the first hold' );
	}

	/**
	 * @testdox A per-user limit of two still lets the same customer take two holds.
	 */
	public function test_hold_applied_coupons_allows_uses_up_to_limit(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'twice@example.com' ) );
		WC_Helper_Coupon::create_coupon( 'hold_limit_two', array( 'usage_limit_per_user' => '2' ) );
		wp_set_current_user( $user_id );

		$this->assertNull( $this->try_hold_coupon( 'hold_limit_two', 'twice@example.com' ), 'First hold' );
		$this->assertNull( $this->try_hold_coupon( 'hold_limit_two', 'twice@example.com' ), 'Second hold, still within the limit' );
		$this->assertStringContainsString( 'You have used this coupon', (string) $this->try_hold_coupon( 'hold_limit_two', 'twice@example.com' ), 'Third hold is over the limit' );
	}

	/**
	 * @testdox A guest cannot hold a per-user coupon with an email whose owner used it, after the owner changes their account email.
	 */
	public function test_hold_applied_coupons_counts_use_after_account_email_change(): void {
		$user_id = $this->factory->user->create( array( 'user_email' => 'before@example.com' ) );
		WC_Helper_Coupon::create_coupon( 'hold_email_change', array( 'usage_limit_per_user' => '1' ) );
		( new WC_Coupon( 'hold_email_change' ) )->increase_usage_count( (string) $user_id );
		wp_update_user(
			array(
				'ID'         => $user_id,
				'user_email' => 'after@example.com',
			)
		);
		wp_set_current_user( 0 );

		$this->assertStringContainsString( 'You have used this coupon', (string) $this->try_hold_coupon( 'hold_email_change', 'before@example.com' ), 'The use is found through the email recorded with it' );
	}

	/**
	 * @testdox apply_coupon() counts the coupon once when its own save also changes the order status.
	 *
	 * @testWith ["processing", "completed"]
	 *           ["pending", "on-hold"]
	 *
	 * @param string $stored_status Status that the order is saved with.
	 * @param string $new_status    Status set in memory before the coupon is applied.
	 */
	public function test_apply_coupon_counts_once_when_its_save_changes_the_status( string $stored_status, string $new_status ): void {
		WC_Helper_Coupon::create_coupon( 'count-once' );
		$order = WC_Helper_Order::create_order();
		$order->set_status( $stored_status );
		$order->save();
		$order = wc_get_order( $order->get_id() );

		$order->set_status( $new_status );
		$order->apply_coupon( 'count-once' );
		$this->assertSame( 1, ( new WC_Coupon( 'count-once' ) )->get_usage_count(), 'The coupon should be counted once.' );

		$order->remove_coupon( 'count-once' );
		$this->assertSame( 0, ( new WC_Coupon( 'count-once' ) )->get_usage_count(), 'Removing the coupon should give the use back.' );
	}

	/**
	 * @testdox Deleting an order that was never saved returns false.
	 */
	public function test_delete_returns_false_for_unsaved_order(): void {
		$order = new WC_Order();

		$this->assertFalse( $order->delete(), 'Trashing an unsaved order should report failure.' );
		$this->assertFalse( $order->delete( true ), 'Permanently deleting an unsaved order should report failure.' );
	}

	/**
	 * @testdox Permanently deleting an order through the object that trashed it returns false and leaves the order in the trash.
	 */
	public function test_force_delete_after_trash_returns_false(): void {
		$order = wc_create_order();
		$id    = $order->get_id();

		$this->assertTrue( $order->delete(), 'Trashing should succeed.' );
		$this->assertSame( 0, $order->get_id(), 'Trashing should clear the object ID.' );

		$this->assertFalse( $order->delete( true ), 'Deleting through an object without an ID should report failure.' );
		$this->assertSame( OrderStatus::TRASH, wc_get_order( $id )->get_status(), 'The order should stay in the trash.' );
	}

	/**
	 * @testdox A trashed order can be permanently deleted after loading it again.
	 */
	public function test_force_delete_after_trash_with_reloaded_order(): void {
		$order = wc_create_order();
		$id    = $order->get_id();
		$order->delete();

		$this->assertTrue( wc_get_order( $id )->delete( true ), 'Permanently deleting the reloaded order should succeed.' );
		$this->assertFalse( wc_get_order( $id ), 'The order should no longer exist.' );
	}

	/**
	 * @testdox A coupon can be applied by its code without raising a deprecation.
	 */
	public function test_apply_coupon_by_code_raises_no_deprecation(): void {
		WC_Helper_Coupon::create_coupon( 'code-only' );
		$order = WC_Helper_Order::create_order();

		$deprecations = array();
		// The test bootstrap hides deprecations, and PHP 8.6 deprecates is_a() with a string unless $allow_string is true.
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function ( int $severity, string $message ) use ( &$deprecations ): bool {
				unset( $severity ); // Avoid parameter not used PHPCS errors.
				$deprecations[] = $message;
				return true;
			},
			E_DEPRECATED
		);

		try {
			$applied = $order->apply_coupon( 'code-only' );
		} finally {
			restore_error_handler();
		}

		$this->assertTrue( $applied, 'The coupon should apply to the order.' );
		$this->assertSame( array(), $deprecations, 'Applying a coupon by its code must not raise a deprecation.' );
	}
}
