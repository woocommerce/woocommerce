<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\TaxBasedOn;
use Automattic\WooCommerce\Internal\Tax\InclusiveTaxSplit;
use Automattic\WooCommerce\StoreApi\SchemaController;
use Automattic\WooCommerce\StoreApi\StoreApi;

/**
 * Expected tax and discount rounding outcomes, as a matrix of store setups, customers and amounts.
 *
 * Rules: prices entered with tax are rounded once per line and each tax is rounded half up, so £9.99 with 20% tax is
 * £8.32 + £1.67. A customer at another rate pays the store's price before tax plus their own tax; a customer at the same
 * rate pays the entered price; a VAT-exempt customer, or one with no tax rate, pays the store's price before tax.
 * Prices entered without tax round their price before tax and each tax. Discounts round half down.
 */
class WC_Tax_Rounding_Matrix_Test extends WC_Unit_Test_Case {

	/**
	 * Tax rates by customer country, besides the store's own GB rates.
	 */
	private const CUSTOMER_RATES = array(
		'NL' => '21.0000',
		'DE' => '19.0000',
		'FR' => '20.0000',
		'JE' => '0.0000',
	);

	/**
	 * @testdox Should charge, store and show $_dataName as expected, in the cart, the placed order, a recalculated order and the Store API.
	 *
	 * @dataProvider price_including_tax_provider
	 * @dataProvider other_customer_provider
	 * @dataProvider price_excluding_tax_provider
	 * @dataProvider several_rates_provider
	 * @dataProvider coupon_provider
	 * @dataProvider shipping_and_fee_provider
	 *
	 * @param array $setup    Store and cart: `prices_include_tax`, `items` (price, quantity), `store_rates` (percent,
	 *                        compound), `customer` (country), `exempt`, `adjust`, `coupons`, `shipping`, `fees`, `decimals`,
	 *                        `currency`.
	 * @param array $expected Expected amounts, keyed by what they are.
	 */
	public function test_cart( array $setup, array $expected ): void {
		$products = $this->set_up_cart( $setup );
		$cart     = WC()->cart;
		$item     = current( $cart->get_cart() );
		$actual   = array(
			'line_net'     => $item['line_subtotal'],
			'line_tax'     => $item['line_subtotal_tax'],
			'subtotal'     => $cart->get_subtotal(),
			'total'        => $cart->get_total( 'edit' ),
			'total_tax'    => $cart->get_total_tax(),
			'discount'     => $cart->get_discount_total(),
			'discount_tax' => $cart->get_discount_tax(),
			'items_total'  => $cart->get_cart_contents_total(),
			'items_tax'    => $cart->get_cart_contents_tax(),
			'shipping_tax' => $cart->get_shipping_tax(),
			'fee_tax'      => $cart->get_fee_tax(),
		);

		foreach ( array_intersect_key( $actual, $expected ) as $key => $value ) {
			$this->assertSame( $expected[ $key ], $this->money( $value ), "Cart $key" );
		}

		foreach ( array( 'incl', 'excl' ) as $display ) {
			update_option( 'woocommerce_tax_display_shop', $display );
			update_option( 'woocommerce_tax_display_cart', $display );

			if ( isset( $expected[ "page_$display" ] ) ) {
				$this->assertSame( wc_price( $expected[ "page_$display" ] ), $products[0]->get_price_html(), "Product page price shown $display. tax" );
			}

			if ( isset( $expected[ "line_$display" ] ) ) {
				$this->assertStringStartsWith( wc_price( $expected[ "line_$display" ] ), $cart->get_product_subtotal( $products[0], $item['quantity'] ), "Cart line shown $display. tax" );
			}
		}

		if ( isset( $expected['line_net'] ) ) {
			$line   = StoreApi::container()->get( SchemaController::class )->get( 'cart-item' )->get_item_response( $item );
			$totals = (array) $line['totals'];

			$this->assertSame( $this->minor_units( $expected['line_net'] ), (int) $totals['line_subtotal'], 'Store API line price before tax' );
			$this->assertSame( $this->minor_units( $expected['line_tax'] ), (int) $totals['line_subtotal_tax'], 'Store API line tax' );
		}

		if ( isset( $expected['total'] ) ) {
			$cart_totals = (array) StoreApi::container()->get( SchemaController::class )->get( 'cart' )->get_item_response( $cart )['totals'];

			$this->assertSame( $this->minor_units( $expected['total'] ), (int) $cart_totals['total_price'], 'Store API total' );
		}

		$country = $setup['customer'] ?? 'GB';
		$order   = wc_get_order(
			WC()->checkout()->create_order(
				array(
					'billing_country'  => $country,
					'shipping_country' => $country,
					'payment_method'   => '',
				)
			)
		);

		$this->assertSame( $this->money( $cart->get_total( 'edit' ) ), $this->money( $order->get_total() ), 'Order total' );
		$this->assertSame( $this->money( $cart->get_total_tax() ), $this->money( $order->get_total_tax() ), 'Order tax' );
		$this->assertSame( $this->money( $cart->get_discount_total() ), $this->money( $order->get_discount_total() ), 'Order discount' );
		$this->assertSame( $this->money( $cart->get_discount_tax() ), $this->money( $order->get_discount_tax() ), 'Order discount tax' );

		$order->calculate_totals( true );

		$this->assertSame( $this->money( $cart->get_total( 'edit' ) ), $this->money( $order->get_total() ), 'Recalculated order total' );
		$this->assertSame( $this->money( $cart->get_total_tax() ), $this->money( $order->get_total_tax() ), 'Recalculated order tax' );
	}


	/**
	 * @testdox Should give the Store API a unit price before tax that matches the line, for a price entered with tax.
	 */
	public function test_store_api_unit_price_before_tax_matches_the_line(): void {
		$this->set_up_cart( array( 'items' => array( array( '9.99', 1 ) ) ) );
		update_option( 'woocommerce_tax_display_cart', 'excl' );

		$line = StoreApi::container()->get( SchemaController::class )->get( 'cart-item' )->get_item_response( current( WC()->cart->get_cart() ) );
		$raw  = ( (array) $line['prices'] )['raw_prices'];

		$this->assertSame( '832', ( (array) $line['totals'] )['line_subtotal'], 'Line price before tax' );
		$this->assertSame( '832', ( (array) $line['prices'] )['price'], 'Unit price before tax' );
		$this->assertSame( 832 * 10 ** ( $raw['precision'] - 2 ), (int) $raw['price'], 'Raw unit price before tax' );
	}

	/**
	 * @testdox Should take only the tax in prices that include it off a coupon's discount, when a filter makes one line's price exclude tax.
	 */
	public function test_coupon_on_a_line_whose_price_a_filter_makes_exclude_tax(): void {
		$this->set_up_store( array() );
		$included = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '9.99' ) );
		$excluded = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '10.00' ) );
		$exclude  = function ( $rates, $item ) use ( $excluded ) {
			if ( $item->product->get_id() === $excluded->get_id() ) {
				$item->price_includes_tax = false;
			}
			return $rates;
		};
		add_filter( 'woocommerce_cart_totals_get_item_tax_rates', $exclude, 10, 2 );
		WC_Helper_Coupon::create_coupon(
			'matrix-coupon',
			array(
				'discount_type' => 'fixed_product',
				'coupon_amount' => '0.50',
				'product_ids'   => array( $excluded->get_id() ),
			)
		);

		WC()->cart->add_to_cart( $included->get_id(), 1 );
		WC()->cart->add_to_cart( $excluded->get_id(), 1 );
		WC()->cart->apply_coupon( 'matrix-coupon' );
		WC()->cart->calculate_totals();
		$discount     = WC()->cart->get_coupon_discount_amount( 'matrix-coupon' );
		$discount_tax = WC()->cart->get_coupon_discount_tax_amount( 'matrix-coupon' );

		remove_filter( 'woocommerce_cart_totals_get_item_tax_rates', $exclude, 10 );

		$this->assertSame( '0.50', $this->money( $discount ), 'Coupon discount: the line price excludes tax, so no tax is taken off it' );
		$this->assertSame( '0.10', $this->money( $discount_tax ), 'Coupon discount tax' );
		$this->assertSame( '0.50', $this->money( WC()->cart->get_discount_total() ), 'Cart discount total, as the coupon\'s' );
	}

	/**
	 * @testdox Should keep an order line's price including tax when it holds two taxes that each round up.
	 */
	public function test_order_screen_line_with_two_rates(): void {
		$order = $this->create_order(
			array(
				'items'       => array( array( '0.66', 1 ) ),
				'store_rates' => array( array( '10', false ), array( '10', false ) ),
			)
		);

		$order->calculate_totals( true );

		$this->assertSame( '0.12', $this->money( $order->get_total_tax() ), 'Each tax rounds on its own' );
		$this->assertSame( '0.66', $this->money( $order->get_total() ), 'Total' );
	}

	/**
	 * @testdox Should keep a price before tax typed into an order line, and tax it, when the order is recalculated.
	 */
	public function test_typed_price_before_tax_is_kept(): void {
		$order = $this->create_order( array( 'items' => array( array( '9.99', 10 ) ) ) );
		$item  = current( $order->get_items() );
		$item->set_subtotal( '83.00' );
		$item->set_total( '83.00' );

		$order->calculate_totals( true );

		$this->assertSame( '83.00', $this->money( $item->get_total() ), 'Typed price before tax' );
		$this->assertSame( '16.60', $this->money( $order->get_total_tax() ), 'Tax on the typed price' );
		$this->assertSame( '99.60', $this->money( $order->get_total() ), 'Total' );
	}

	/**
	 * @testdox Should keep a price before tax typed into an order line with two taxes, and round each tax.
	 *
	 * @testWith ["0.55", "0.06", "0.67"]
	 *           ["4.15", "0.42", "4.99"]
	 *
	 * @param string $typed    Price before tax typed into the line.
	 * @param string $each_tax Each 10% tax: half a penny or more rounds up.
	 * @param string $total    Order total.
	 */
	public function test_typed_price_before_tax_with_two_rates_is_kept( string $typed, string $each_tax, string $total ): void {
		$order = $this->create_order(
			array(
				'items'       => array( array( '0.66', 1 ) ),
				'store_rates' => array( array( '10', false ), array( '10', false ) ),
			)
		);
		$item  = current( $order->get_items() );
		$item->set_subtotal( $typed );
		$item->set_total( $typed );
		$item->set_taxes( false );

		$order->calculate_totals( true );

		$this->assertSame( $typed, $this->money( $item->get_total() ), 'Typed price before tax' );
		$this->assertSame( array( $each_tax, $each_tax ), array_map( array( $this, 'money' ), array_values( $item->get_taxes()['total'] ) ), 'Each tax' );
		$this->assertSame( $total, $this->money( $order->get_total() ), 'Total' );
	}

	/**
	 * @testdox Should return the exact price before tax, and show it as the cart charges it.
	 *
	 * @testWith [1, 8.325, "8.32"]
	 *           [3, 24.975, "24.97"]
	 *
	 * @param int    $quantity Quantity of the £9.99 product.
	 * @param float  $exact    Expected price from wc_get_price_excluding_tax().
	 * @param string $shown    Expected price before tax shown.
	 */
	public function test_price_excluding_tax_is_exact( int $quantity, float $exact, string $shown ): void {
		$this->set_up_store( array() );
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '9.99' ) );
		$price   = wc_get_price_excluding_tax( $product, array( 'qty' => $quantity ) );

		$this->assertEqualsWithDelta( $exact, $price, 0.0001, 'Exact price before tax' );
		$this->assertSame( $shown, $this->money( wc_get_price_excluding_tax( $product, array( 'qty' => $quantity ) + array( 'round_tax' => true ) ) ), 'Price before tax shown' );
	}

	/**
	 * @testdox Should charge the same for a line whose amounts the caller sets, through add_product() and the REST API.
	 *
	 * @testWith [1, "8.325", "9.99"]
	 *           [3, "24.975", "29.97"]
	 *           [1, "8.32", "9.98"]
	 *
	 * @param int    $quantity Quantity of the £9.99 product.
	 * @param string $amount   Subtotal and total the caller sets, such as the exact price from wc_get_price_excluding_tax().
	 * @param string $total    Expected order total: an exact price before tax gives the product's price, a typed one gets tax added.
	 */
	public function test_line_amounts_set_by_caller( int $quantity, string $amount, string $total ): void {
		$this->set_up_store( array() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '9.99' ) );
		$order   = wc_create_order();
		$order->set_billing_country( 'GB' );
		$order->add_product(
			$product,
			$quantity,
			array(
				'subtotal' => $amount,
				'total'    => $amount,
			)
		);
		$order->calculate_totals( true );

		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params(
			array(
				'billing'    => array( 'country' => 'GB' ),
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => $quantity,
						'subtotal'   => $amount,
						'total'      => $amount,
					),
				),
			)
		);
		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertSame( $total, $this->money( $order->get_total() ), 'add_product()' );
		$this->assertSame( $total, $this->money( $data['total'] ), 'REST API' );
	}

	/**
	 * @testdox Should charge a line copied to a new order with its meta, as Subscriptions copies lines to renewal orders, like the line it was copied from.
	 */
	public function test_order_line_copied_to_a_new_order(): void {
		$order     = $this->create_order( array( 'items' => array( array( '9.99', 3 ) ) ) );
		$from_item = current( $order->get_items() );
		$renewal   = wc_create_order();
		$renewal->set_billing_country( 'GB' );
		$to_item = new WC_Order_Item_Product();

		foreach ( $from_item->get_meta_data() as $meta ) {
			$to_item->update_meta_data( $meta->key, $meta->value );
		}
		$to_item->set_props(
			array(
				'product_id' => $from_item->get_product_id(),
				'quantity'   => $from_item->get_quantity(),
				'subtotal'   => $from_item->get_subtotal(),
				'total'      => $from_item->get_total(),
				'taxes'      => $from_item->get_taxes(),
			)
		);
		$renewal->add_item( $to_item );
		$renewal->calculate_totals( true );

		$this->assertSame( '29.97', $this->money( $renewal->get_total() ), 'Total' );
		$this->assertSame( '5.00', $this->money( $renewal->get_total_tax() ), 'Tax' );
	}

	/**
	 * @testdox Should take a coupon off a line's price including tax when other code set the exact price before tax over its split amounts, as Subscriptions does when switching.
	 */
	public function test_exact_price_set_over_a_split_line(): void {
		$order = $this->create_order( array( 'items' => array( array( '9.99', 1 ) ) ) );
		$item  = current( $order->get_items() );
		$exact = wc_get_price_excluding_tax( $item->get_product() );

		$item->set_props(
			array(
				'subtotal' => $exact,
				'total'    => $exact,
			)
		);
		$item->save();
		$this->create_coupon( 'percent', '10' );

		$order->apply_coupon( 'matrix-coupon' );
		$coupon_line = current( $order->get_items( 'coupon' ) );

		$this->assertSame( '8.99', $this->money( $order->get_total() ), 'Total' );
		$this->assertSame( '0.83', $this->money( $coupon_line->get_discount() ), 'Coupon line discount' );
		$this->assertSame( '0.17', $this->money( $coupon_line->get_discount_tax() ), 'Coupon line discount tax' );
	}

	/**
	 * @testdox Should keep the product's price in the subtotal when add_product() is given only a line total.
	 */
	public function test_add_product_with_only_a_total_keeps_the_subtotal(): void {
		$this->set_up_store( array() );
		$order = wc_create_order();
		$order->set_billing_country( 'GB' );
		$item_id = $order->add_product( WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '9.99' ) ), 1, array( 'total' => '4.16' ) );
		$order->calculate_totals( true );
		$item = $order->get_item( $item_id );

		$this->assertSame( '9.99', $this->money( $order->get_line_subtotal( $item, true ) ), 'Line subtotal including tax' );
		$this->assertSame( '4.99', $this->money( $order->get_total() ), 'Total' );
	}

	/**
	 * @testdox Should split a line's price including tax again when the order screen changes its quantity, and keep amounts typed by hand.
	 *
	 * @testWith ["16.64", "16.65", "3.33", "19.98"]
	 *           ["17.00", "17.00", "3.34", "20.34"]
	 *
	 * @param string $posted_total   Line total posted at quantity 2: £8.32 doubled by the order screen, or typed.
	 * @param string $expected_total Line total saved.
	 * @param string $expected_tax   Line tax saved. The order screen posts £3.34: £1.67 doubled.
	 * @param string $order_total    Order total saved.
	 */
	public function test_quantity_change_on_the_order_screen( string $posted_total, string $expected_total, string $expected_tax, string $order_total ): void {
		$order   = $this->create_order( array( 'items' => array( array( '9.99', 1 ) ) ) );
		$item    = current( $order->get_items() );
		$item_id = $item->get_id();
		$rate_id = current( $order->get_taxes() )->get_rate_id();

		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'        => array( $item_id ),
				'order_item_name'      => array( $item_id => $item->get_name() ),
				'order_item_qty'       => array( $item_id => '2' ),
				'order_item_tax_class' => array( $item_id => '' ),
				'line_total'           => array( $item_id => $posted_total ),
				'line_subtotal'        => array( $item_id => $posted_total ),
				'line_tax'             => array( $item_id => array( $rate_id => '3.34' ) ),
				'line_subtotal_tax'    => array( $item_id => array( $rate_id => '3.34' ) ),
			)
		);

		$saved = new WC_Order_Item_Product( $item_id );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $expected_total, $this->money( $saved->get_total() ), 'Line total' );
		$this->assertSame( $expected_tax, $this->money( $saved->get_total_tax() ), 'Line tax' );
		$this->assertSame( $expected_total, $this->money( $saved->get_subtotal() ), 'Line subtotal' );
		$this->assertSame( $expected_tax, $this->money( $saved->get_subtotal_tax() ), 'Line subtotal tax' );
		$this->assertSame( $order_total, $this->money( $order->get_total() ), 'Order total' );
		$this->assertSame( '0.00', $this->money( $order->get_discount_tax() ), 'No discount tax without a coupon' );
	}

	/**
	 * @testdox Should keep a line's price before tax and tax edited by hand on the order screen when they add up to its price and its quantity is the same.
	 */
	public function test_split_edited_by_hand_on_the_order_screen(): void {
		$order   = $this->create_order( array( 'items' => array( array( '9.99', 1 ) ) ) );
		$item    = current( $order->get_items() );
		$item_id = $item->get_id();
		$rate_id = current( $order->get_taxes() )->get_rate_id();

		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'        => array( $item_id ),
				'order_item_name'      => array( $item_id => $item->get_name() ),
				'order_item_qty'       => array( $item_id => '1' ),
				'order_item_tax_class' => array( $item_id => '' ),
				'line_total'           => array( $item_id => '8.33' ),
				'line_subtotal'        => array( $item_id => '8.33' ),
				'line_tax'             => array( $item_id => array( $rate_id => '1.66' ) ),
				'line_subtotal_tax'    => array( $item_id => array( $rate_id => '1.66' ) ),
			)
		);

		$saved = new WC_Order_Item_Product( $item_id );
		$this->assertSame( '8.33', $this->money( $saved->get_total() ), 'Line total as edited' );
		$this->assertSame( '1.66', $this->money( $saved->get_total_tax() ), 'Line tax as edited' );
		$this->assertSame( '9.99', $this->money( wc_get_order( $order->get_id() )->get_total() ), 'Order total' );
	}

	/**
	 * @testdox Should create an order line from a product already split, and charge it like the cart: once created, and once the order's taxes are calculated.
	 *
	 * @testWith ["9.99", "GB", true, false, "8.32", "1.67", "9.99"]
	 *           ["6.03", "GB", true, false, "5.02", "1.01", "6.03"]
	 *           ["9.98", "GB", true, false, "8.32", "1.66", "9.98"]
	 *           ["9.99", "NL", true, false, "8.32", "1.75", "10.07"]
	 *           ["9.99", "FR", true, false, "8.32", "1.67", "9.99"]
	 *           ["9.99", "US", true, false, "8.32", "0.00", "8.32"]
	 *           ["9.99", "GB", true, true, "8.32", "0.00", "8.32"]
	 *           ["9.99", "NL", false, false, "8.26", "1.73", "9.99"]
	 *           ["9.99", "NL", false, true, "8.26", "0.00", "8.26"]
	 *
	 * @param string $price            Product price entered with tax.
	 * @param string $country          Billing country: GB (the store's 20%), NL 21%, FR 20%, US no rate.
	 * @param bool   $adjust_prices    Whether prices are adjusted for the customer's location.
	 * @param bool   $exempt           Whether the order is exempt from VAT.
	 * @param string $price_before_tax Line price before tax as created: the price split at the store's rates, or at the
	 *                                 order's when prices are not adjusted.
	 * @param string $tax              Line tax as created: at the order's rates.
	 * @param string $total            Order total, as created and once its taxes are calculated.
	 */
	public function test_order_line_created_from_a_product( string $price, string $country, bool $adjust_prices, bool $exempt, string $price_before_tax, string $tax, string $total ): void {
		$this->set_up_store( array( 'adjust' => $adjust_prices ) );
		$order = wc_create_order();
		$order->set_billing_country( $country );
		if ( $exempt ) {
			$order->update_meta_data( 'is_vat_exempt', 'yes' );
		}
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => $price ) );

		$item = $order->get_item( $order->add_product( $product, 1, array( 'order' => $order ) ) );

		$this->assertSame( $price_before_tax, $this->money( $item->get_total() ), 'Line price before tax as created' );
		$this->assertSame( $tax, $this->money( $item->get_total_tax() ), 'Line tax as created' );
		$this->assertSame( $total, $this->money( (float) $item->get_total() + (float) $item->get_total_tax() ), 'Line price as created' );

		$order->calculate_totals( true );

		$this->assertSame( $total, $this->money( $order->get_total() ), 'Total once taxes are calculated' );
	}

	/**
	 * @testdox Should tax the price before tax a woocommerce_get_price_excluding_tax filter returns, when an order line is created from a product.
	 */
	public function test_order_line_created_with_a_filtered_price_before_tax(): void {
		$this->set_up_store( array() );
		$order = wc_create_order();
		$order->set_billing_country( 'GB' );
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '120.00' ) );
		$halve   = function ( $price ) {
			return $price / 2;
		};
		add_filter( 'woocommerce_get_price_excluding_tax', $halve );

		$item = $order->get_item( $order->add_product( $product, 1, array( 'order' => $order ) ) );
		$order->calculate_totals( true );

		remove_filter( 'woocommerce_get_price_excluding_tax', $halve );

		$this->assertSame( '50.00', $this->money( $item->get_total() ), 'Line price before tax, as the filter returns it' );
		$this->assertSame( '', $item->get_meta( InclusiveTaxSplit::SPLIT_META_KEY ), 'No split of the product price recorded' );
		$this->assertSame( '10.00', $this->money( $order->get_total_tax() ), 'Tax on the filtered price' );
		$this->assertSame( '60.00', $this->money( $order->get_total() ), 'Total' );
	}

	/**
	 * @testdox Should keep a line's price before tax and add the new rate when the store's rate changes after the order is placed.
	 */
	public function test_tax_rate_changed_after_the_order(): void {
		$order = $this->create_order( array( 'items' => array( array( '9.99', 1 ) ) ) );
		WC_Tax::_update_tax_rate( current( $order->get_taxes() )->get_rate_id(), array( 'tax_rate' => '21.0000' ) );

		$order->calculate_totals( true );

		$this->assertSame( '1.75', $this->money( $order->get_total_tax() ), '£8.32 at 21%' );
		$this->assertSame( '10.07', $this->money( $order->get_total() ), 'Total' );
	}

	/**
	 * @testdox Should charge a line like the cart does when the order moves to another country.
	 *
	 * @testWith ["DE", true, "9.90"]
	 *           ["FR", true, "9.99"]
	 *           ["NL", false, "9.99"]
	 *
	 * @param string $country       New billing country: DE 19%, FR 20% (the store's rate), NL 21%.
	 * @param bool   $adjust_prices Whether prices are adjusted for the customer's location.
	 * @param string $total         Expected total.
	 */
	public function test_order_moved_to_another_country( string $country, bool $adjust_prices, string $total ): void {
		$order = $this->create_order(
			array(
				'items'  => array( array( '9.99', 1 ) ),
				'adjust' => $adjust_prices,
			)
		);

		$order->set_billing_country( $country );
		$order->calculate_totals( true );

		$this->assertSame( $total, $this->money( $order->get_total() ), 'Total' );
	}

	/**
	 * @testdox Should charge the price before tax when an order line loses its tax, and the entered price when the tax comes back.
	 *
	 * @testWith ["US"]
	 *           ["exempt"]
	 *
	 * @param string $how How the tax is removed: a country with no tax rate, or making the order VAT-exempt.
	 */
	public function test_order_line_untaxed_and_taxed_again( string $how ): void {
		$order = $this->create_order( array( 'items' => array( array( '9.99', 1 ) ) ) );

		if ( 'US' === $how ) {
			$order->set_billing_country( 'US' );
		} else {
			$order->update_meta_data( 'is_vat_exempt', 'yes' );
		}
		$order->calculate_totals( true );
		$untaxed = $this->money( $order->get_total() );

		$order->set_billing_country( 'GB' );
		$order->update_meta_data( 'is_vat_exempt', 'no' );
		$order->calculate_totals( true );

		$this->assertSame( '8.32', $untaxed, 'Without tax: the price before tax' );
		$this->assertSame( '9.99', $this->money( $order->get_total() ), 'Taxed again: the entered price' );
	}

	/**
	 * @testdox Should charge the entered price again when an order moves to another country and back, with or without a coupon.
	 *
	 * @testWith ["NL", "", "10.07", "9.99"]
	 *           ["DE", "", "9.90", "9.99"]
	 *           ["JE", "", "8.32", "9.99"]
	 *           ["NL", "50", "5.05", "5.00"]
	 *
	 * @param string $country Country the order moves to: NL 21%, DE 19%, JE 0%.
	 * @param string $percent Percentage coupon applied before the move, or empty for none.
	 * @param string $moved   Expected total in that country.
	 * @param string $back    Expected total back in GB.
	 */
	public function test_order_moved_to_another_country_and_back( string $country, string $percent, string $moved, string $back ): void {
		$order = $this->create_order( array( 'items' => array( array( '9.99', 1 ) ) ) );
		if ( $percent ) {
			$this->create_coupon( 'percent', $percent );
			$order->apply_coupon( 'matrix-coupon' );
		}

		$order->set_billing_country( $country );
		$order->calculate_totals( true );
		$moved_total = $this->money( $order->get_total() );

		$order->set_billing_country( 'GB' );
		$order->calculate_totals( true );

		$this->assertSame( $moved, $moved_total, 'Total in the other country' );
		$this->assertSame( $back, $this->money( $order->get_total() ), 'Total back in GB' );
	}

	/**
	 * @testdox Should charge the entered price when an order created for a customer at other rates moves to the store's rates.
	 *
	 * @testWith ["add_product", "NL", false, true, "10.07"]
	 *           ["checkout", "NL", false, true, "10.07"]
	 *           ["checkout", "GB", true, true, "8.32"]
	 *           ["checkout", "NL", true, false, "8.26"]
	 *
	 * @param string $how           How the order is created: on the order screen with add_product(), or through checkout.
	 * @param string $country       Customer country: NL 21%, or GB (the store's 20%).
	 * @param bool   $exempt        Whether the customer is exempt from VAT, and the order stops being exempt.
	 * @param bool   $adjust        Whether prices are adjusted for the customer's location.
	 * @param string $created_total Expected total as created.
	 */
	public function test_order_created_at_other_rates_moved_to_the_store_rates( string $how, string $country, bool $exempt, bool $adjust, string $created_total ): void {
		if ( 'checkout' === $how ) {
			$this->set_up_cart(
				array(
					'items'    => array( array( '9.99', 1 ) ),
					'customer' => $country,
					'exempt'   => $exempt,
					'adjust'   => $adjust,
				)
			);
			$order = wc_get_order(
				WC()->checkout()->create_order(
					array(
						'billing_country'  => $country,
						'shipping_country' => $country,
						'payment_method'   => '',
					)
				)
			);
		} else {
			$this->set_up_store( array( 'adjust' => $adjust ) );
			$order = wc_create_order();
			$order->set_billing_country( $country );
			$order->add_product( WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '9.99' ) ), 1, array( 'order' => $order ) );
			$order->calculate_totals( true );
		}
		$this->assertSame( $created_total, $this->money( $order->get_total() ), 'Total as created' );

		$order->set_billing_country( 'GB' );
		$order->update_meta_data( 'is_vat_exempt', 'no' );
		$order->calculate_totals( true );

		$this->assertSame( '9.99', $this->money( $order->get_total() ), 'Total at the store\'s rate' );
	}

	/**
	 * @testdox Should take out the tax of the country an order is in when it becomes exempt, without location price adjustment.
	 */
	public function test_order_made_exempt_without_location_price_adjustment(): void {
		$order = $this->create_order(
			array(
				'items'  => array( array( '9.99', 1 ) ),
				'adjust' => false,
			)
		);
		$order->set_billing_country( 'NL' );
		$order->calculate_totals( true );
		$order->update_meta_data( 'is_vat_exempt', 'yes' );
		$order->calculate_totals( true );
		$exempt_total = $this->money( $order->get_total() );

		$order->update_meta_data( 'is_vat_exempt', 'no' );
		$order->calculate_totals( true );

		$this->assertSame( '8.26', $exempt_total, 'Exempt in NL: £9.99 less 21%, as the cart charges' );
		$this->assertSame( '9.99', $this->money( $order->get_total() ), 'No longer exempt: the entered price' );
	}

	/**
	 * @testdox Should split each tax again when the order screen changes the quantity of a line with two taxes.
	 */
	public function test_quantity_change_on_a_line_with_two_rates(): void {
		$order = $this->create_order(
			array(
				'items'       => array( array( '0.18', 1 ) ),
				'store_rates' => array( array( '9', false ), array( '10', false ) ),
			)
		);
		$order->save();
		$item_id = current( $order->get_items() )->get_id();

		// £0.18 is £0.15 + 1p + 2p. The order screen doubles each amount: £0.30 + 2p + 4p.
		wc_save_order_items( $order->get_id(), $this->post_order_items( $order, array( $item_id => 2 ) ) );
		$taxes = current( wc_get_order( $order->get_id() )->get_items() )->get_taxes()['total'];

		$this->assertSame( array( '0.03', '0.03' ), array_map( array( $this, 'money' ), array_values( $taxes ) ), 'Taxes split from £0.36' );
	}

	/**
	 * @testdox Should show an order line placed before the update with a whole price before tax as that price plus its rounded taxes.
	 */
	public function test_old_order_line_with_a_whole_price_before_tax(): void {
		$order = $this->create_order(
			array(
				'items'       => array( array( '0.66', 1 ) ),
				'store_rates' => array( array( '10', false ), array( '10', false ) ),
			)
		);
		$item  = current( $order->get_items() );
		$taxes = array();

		foreach ( $order->get_taxes() as $tax_item ) {
			$taxes[ $tax_item->get_rate_id() ] = '0.055';
		}

		// Rounded half down, as before the update, £0.66 with two 10% taxes charged £0.55 + 5p + 5p.
		$item->set_subtotal( '0.55' );
		$item->set_total( '0.55' );
		$item->set_taxes(
			array(
				'total'    => $taxes,
				'subtotal' => $taxes,
			)
		);
		$item->set_subtotal_tax( '0.10' );
		$item->set_total_tax( '0.10' );
		$item->delete_meta_data( InclusiveTaxSplit::SPLIT_META_KEY );
		$item->save();

		$this->assertSame( wc_price( 0.65 ), $order->get_formatted_line_subtotal( $item, 'incl' ) );
	}

	/**
	 * @testdox Should store the taxes a customer at three other rates pays, in the cart, the placed order and the order screen.
	 */
	public function test_customer_at_three_other_rates(): void {
		foreach ( array( '5.0000', '7.0000', '0.5000' ) as $index => $rate ) {
			$this->insert_rate( 'US', $rate, $index + 1, false );
		}

		// £1.08 with 20% is £0.90 before tax. The US customer adds 4.5p, 6.3p and 0.45p, rounded to 5p, 6p and 0p.
		$this->set_up_cart(
			array(
				'items'    => array( array( '1.08', 1 ) ),
				'customer' => 'US',
			)
		);
		$item  = current( WC()->cart->get_cart() );
		$order = wc_get_order(
			WC()->checkout()->create_order(
				array(
					'billing_country' => 'US',
					'payment_method'  => '',
				)
			)
		);

		$this->assertSame( '0.90', $this->money( $item['line_subtotal'] ), 'Cart line price before tax' );
		$this->assertSame( array( '0.05', '0.06', '0.00' ), array_map( array( $this, 'money' ), array_values( $item['line_tax_data']['total'] ) ), 'Cart line taxes' );
		$this->assertSame( '1.01', $this->money( WC()->cart->get_total( 'edit' ) ), 'Cart total' );

		$order->calculate_totals( true );
		$order_item = current( $order->get_items() );

		$this->assertSame( '0.90', $this->money( $order_item->get_total() ), 'Recalculated order line price before tax' );
		$this->assertSame( '1.01', $this->money( $order->get_total() ), 'Recalculated order total' );

		$admin_order = wc_create_order();
		$admin_order->set_billing_country( 'US' );
		$admin_order->add_product( $order_item->get_product(), 1 );
		$admin_order->calculate_totals( true );

		$this->assertSame( '0.90', $this->money( current( $admin_order->get_items() )->get_total() ), 'Order screen line price before tax' );
		$this->assertSame( '1.01', $this->money( $admin_order->get_total() ), 'Order screen total' );
	}

	/**
	 * @testdox Should keep an order line's entered price when its quantity changes in another country, and charge it again back in GB.
	 */
	public function test_quantity_changed_in_another_country(): void {
		$order = $this->create_order( array( 'items' => array( array( '9.99', 1 ) ) ) );
		$order->set_billing_country( 'NL' );
		$order->calculate_totals( true );
		$order->save();
		$item    = current( $order->get_items() );
		$item_id = $item->get_id();
		$rate_id = current( $order->get_taxes() )->get_rate_id();

		// The order screen doubles the line: £8.32 + £1.75.
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'        => array( $item_id ),
				'order_item_name'      => array( $item_id => $item->get_name() ),
				'order_item_qty'       => array( $item_id => '2' ),
				'order_item_tax_class' => array( $item_id => '' ),
				'line_total'           => array( $item_id => '16.64' ),
				'line_subtotal'        => array( $item_id => '16.64' ),
				'line_tax'             => array( $item_id => array( $rate_id => '3.50' ) ),
				'line_subtotal_tax'    => array( $item_id => array( $rate_id => '3.50' ) ),
			)
		);
		$order = wc_get_order( $order->get_id() );
		$saved = $this->money( $order->get_total() );

		$order->set_billing_country( 'GB' );
		$order->calculate_totals( true );

		$this->assertSame( '20.14', $saved, 'Total for two in NL' );
		$this->assertSame( '19.98', $this->money( $order->get_total() ), 'Total for two back in GB: £9.99 each' );
	}

	/**
	 * @testdox Should keep a price before tax typed into an order line in another country, and tax it back in GB.
	 */
	public function test_line_edited_in_another_country(): void {
		$order = $this->create_order( array( 'items' => array( array( '9.99', 1 ) ) ) );
		$order->set_billing_country( 'NL' );
		$order->calculate_totals( true );
		$order->save();
		$item    = current( $order->get_items() );
		$item_id = $item->get_id();
		$rate_id = current( $order->get_taxes() )->get_rate_id();

		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'        => array( $item_id ),
				'order_item_name'      => array( $item_id => $item->get_name() ),
				'order_item_qty'       => array( $item_id => '1' ),
				'order_item_tax_class' => array( $item_id => '' ),
				'line_total'           => array( $item_id => '9.00' ),
				'line_subtotal'        => array( $item_id => '9.00' ),
				'line_tax'             => array( $item_id => array( $rate_id => '1.89' ) ),
				'line_subtotal_tax'    => array( $item_id => array( $rate_id => '1.89' ) ),
			)
		);
		$order = wc_get_order( $order->get_id() );

		$order->set_billing_country( 'GB' );
		$order->calculate_totals( true );

		$this->assertSame( '10.80', $this->money( $order->get_total() ), 'Typed £9.00 plus 20% tax' );
	}

	/**
	 * @testdox Should charge the cart's price, and store coupon lines that add up, when the order screen applies a coupon to a line with two taxes.
	 */
	public function test_order_coupon_on_line_with_two_rates(): void {
		$order = $this->create_order(
			array(
				'items'       => array( array( '237.18', 1 ) ),
				'store_rates' => array( array( '9', false ), array( '9', false ) ),
			)
		);
		$this->create_coupon( 'percent', '50' );

		$order->apply_coupon( 'matrix-coupon' );
		$coupon_line = current( $order->get_items( 'coupon' ) );

		$this->assertSame( '118.59', $this->money( $order->get_total() ), 'Total, as the cart charges it' );
		$this->assertSame( $this->money( $order->get_discount_total() ), $this->money( $coupon_line->get_discount() ), 'Coupon line discount' );
		$this->assertSame( $this->money( $order->get_discount_tax() ), $this->money( $coupon_line->get_discount_tax() ), 'Coupon line discount tax' );
	}

	/**
	 * @testdox Should store a coupon line's discount and tax that add up to the order's discount totals.
	 *
	 * @testWith [true, [["9.99", 1]], "10", "8.99", "0.83", "0.17"]
	 *           [true, [["0.49", 2]], "10", "0.88", "0.09", "0.01"]
	 *           [false, [["9.99", 2], ["0.99", 3]], "50", "13.78", "11.47", "2.29"]
	 *
	 * @param bool   $prices_include_tax Whether prices are entered with tax.
	 * @param array  $items              Prices and quantities.
	 * @param string $percent            Coupon percentage.
	 * @param string $total              Expected order total.
	 * @param string $discount           Expected discount before tax.
	 * @param string $discount_tax       Expected discount tax.
	 */
	public function test_order_coupon_line_adds_up( bool $prices_include_tax, array $items, string $percent, string $total, string $discount, string $discount_tax ): void {
		$order = $this->create_order(
			array(
				'prices_include_tax' => $prices_include_tax,
				'items'              => $items,
			)
		);
		$this->create_coupon( 'percent', $percent );

		$order->apply_coupon( 'matrix-coupon' );
		$coupon_line = current( $order->get_items( 'coupon' ) );

		$this->assertSame( $total, $this->money( $order->get_total() ), 'Total' );
		$this->assertSame( $discount, $this->money( $order->get_discount_total() ), 'Order discount' );
		$this->assertSame( $discount_tax, $this->money( $order->get_discount_tax() ), 'Order discount tax' );
		$this->assertSame( $discount, $this->money( $coupon_line->get_discount() ), 'Coupon line discount' );
		$this->assertSame( $discount_tax, $this->money( $coupon_line->get_discount_tax() ), 'Coupon line discount tax' );
	}

	/**
	 * @testdox Should charge a line's full price including tax again once its last coupon is removed.
	 */
	public function test_removing_the_last_coupon(): void {
		$order = $this->create_order( array( 'items' => array( array( '9.99', 1 ) ) ) );
		$this->create_coupon( 'percent', '50' );

		$order->apply_coupon( 'matrix-coupon' );

		$this->assertSame( '5.00', $this->money( $order->get_total() ), 'Total with the coupon' );

		$order->remove_coupon( 'matrix-coupon' );

		$this->assertSame( '1.67', $this->money( $order->get_total_tax() ), 'Tax on the full price' );
		$this->assertSame( '9.99', $this->money( $order->get_total() ), 'Full price' );
		$this->assertSame( '0.00', $this->money( $order->get_discount_tax() ), 'No discount tax left behind' );
	}

	/**
	 * @testdox Should keep a line's subtotal when a coupon leaves it with two taxes that round down, and charge its full price once the coupon is removed.
	 */
	public function test_removing_a_coupon_from_a_line_with_two_rates(): void {
		$order = $this->create_order(
			array(
				'items'       => array( array( '0.99', 1 ) ),
				'store_rates' => array( array( '9', false ), array( '9', false ) ),
			)
		);
		$this->create_coupon( 'fixed_cart', '0.01' );

		$order->apply_coupon( 'matrix-coupon' );
		$item = current( $order->get_items() );

		$this->assertSame( '0.98', $this->money( $order->get_total() ), 'Total with the coupon' );
		$this->assertSame( '0.83', $this->money( $item->get_subtotal() ), 'Line subtotal, as split from £0.99' );

		$order->remove_coupon( 'matrix-coupon' );

		$this->assertSame( '0.99', $this->money( $order->get_total() ), 'Full price once the coupon is removed' );
	}

	/**
	 * @testdox Should show an order placed before the update as it was charged, whether or not its line is a whole price.
	 *
	 * @testWith ["9.99", "8.325", "1.665", "1.66"]
	 *           ["0.20", "0.1725", "0.0345", "0.03"]
	 *
	 * @param string $price            Price paid.
	 * @param string $price_before_tax Stored line price before tax.
	 * @param string $tax              Stored line tax.
	 * @param string $tax_charged      Tax recorded on the order.
	 */
	public function test_old_order_is_shown_as_charged( string $price, string $price_before_tax, string $tax, string $tax_charged ): void {
		$order = $this->create_old_order( $price, $price_before_tax, $tax, $tax_charged );

		$this->assertSame( wc_price( (float) $price ), $order->get_formatted_line_subtotal( current( $order->get_items() ), 'incl' ), 'Line' );
		$this->assertSame( wc_price( (float) $price ), $order->get_subtotal_to_display( false, 'incl' ), 'Subtotal' );
		$this->assertSame( $price, $this->money( $order->get_total() ), 'Total' );
		$this->assertSame( $tax_charged, $this->money( $order->get_total_tax() ), 'Tax' );
	}

	/**
	 * @testdox Should split an old order's lines and keep its total when its taxes are worked out again.
	 */
	public function test_old_order_taxes_updated(): void {
		$order = $this->create_old_order( '9.99', '8.325', '1.665', '1.66' );

		$order->update_taxes();
		$order->calculate_totals( false );
		$order = wc_get_order( $order->get_id() );

		$this->assertSame( '9.99', $this->money( $order->get_total() ), 'Total' );
		$this->assertSame( '1.67', $this->money( $order->get_total_tax() ), 'Tax: £1.665 rounded half up' );
		$this->assertSame( '8.32', $this->money( current( $order->get_items() )->get_total() ), 'Line price before tax split' );
	}

	/**
	 * @testdox Should keep an old order as it was charged when the order screen posts its lines unchanged on update.
	 * @testWith ["1.66", "9.99"]
	 *           ["1.67", "10.00"]
	 *
	 * @param string $tax_charged Tax row as stored: £1.66 with the old half-down default, £1.67 where a store rounded half up.
	 * @param string $total       Total the order screen works out, as it did before the update.
	 */
	public function test_old_order_updated_on_the_order_screen( string $tax_charged, string $total ): void {
		$order = $this->create_old_order( '9.99', '8.325', '1.665', $tax_charged );

		$this->save_old_order_line( $order, '1', '8.325', '1.665' );
		$order = wc_get_order( $order->get_id() );

		$this->assertSame( $total, $this->money( $order->get_total() ), 'Total' );
		$this->assertSame( $tax_charged, $this->money( $order->get_total_tax() ), 'Tax as charged' );
		$this->assertSame( '8.325', wc_format_decimal( current( $order->get_items() )->get_total(), 3 ), 'Line price before tax as stored' );
	}

	/**
	 * @testdox Should split an old order's line when its quantity is changed on the order screen.
	 */
	public function test_old_order_edited_on_the_order_screen(): void {
		$order = $this->create_old_order( '9.99', '8.325', '1.665', '1.66' );

		// The order screen multiplies the stored amounts by the change in quantity.
		$this->save_old_order_line( $order, '2', '16.65', '3.33' );
		$order = wc_get_order( $order->get_id() );

		$this->assertSame( '19.98', $this->money( $order->get_total() ), 'Total' );
		$this->assertSame( '3.33', $this->money( $order->get_total_tax() ), 'Tax' );
	}

	/**
	 * @testdox Should keep an old order's total when it is recalculated on the order screen, with its tax rounded half up.
	 */
	public function test_old_order_recalculated(): void {
		$order = $this->create_old_order( '9.99', '8.325', '1.665', '1.66' );

		$order->calculate_totals( true );

		$this->assertSame( '9.99', $this->money( $order->get_total() ), 'Total' );
		$this->assertSame( '1.67', $this->money( $order->get_total_tax() ), 'Tax: £1.665 rounded half up' );
	}

	/**
	 * @testdox Should take a coupon applied again to an old order off the line's price including tax.
	 */
	public function test_old_order_coupon_applied_again(): void {
		$order = $this->create_old_order( '9.99', '8.325', '1.665', '1.66' );
		$this->create_coupon( 'percent', '10' );

		$order->apply_coupon( 'matrix-coupon' );
		$coupon_line = current( $order->get_items( 'coupon' ) );

		$this->assertSame( '8.99', $this->money( $order->get_total() ), 'Total' );
		$this->assertSame( '0.83', $this->money( $coupon_line->get_discount() ), 'Coupon line discount' );
		$this->assertSame( '0.17', $this->money( $coupon_line->get_discount_tax() ), 'Coupon line discount tax' );
	}

	/**
	 * @testdox Should keep the old arithmetic for an old order line whose price had more decimals than the currency.
	 */
	public function test_old_order_line_with_more_decimals(): void {
		$order = $this->create_old_order( '4.99', '4.1625', '0.8325', '0.83' );

		$order->calculate_totals( true );

		$this->assertSame( '4.99', $this->money( $order->get_total() ), 'Total as charged' );
		$this->assertSame( '4.1625', wc_format_decimal( current( wc_get_order( $order->get_id() )->get_items() )->get_total(), 4 ), 'Line price before tax kept' );
	}

	/**
	 * @testdox Should keep an old order line's arithmetic when its tax row doesn't record the rate, as rows saved before WooCommerce 3.7 don't.
	 */
	public function test_old_order_line_without_a_recorded_rate(): void {
		$order = $this->create_old_order( '4.99', '4.1625', '0.8325', '0.83' );
		wc_delete_order_item_meta( current( $order->get_taxes() )->get_id(), 'rate_percent' );
		$order = wc_get_order( $order->get_id() );

		$order->calculate_totals( true );

		$this->assertSame( '4.99', $this->money( $order->get_total() ), 'Total as charged' );
		$this->assertSame( '4.1625', wc_format_decimal( current( wc_get_order( $order->get_id() )->get_items() )->get_total(), 4 ), 'Line price before tax kept' );
	}

	/**
	 * @testdox Should keep each line's price and tax when an order with lines at different rates is saved on the order screen, with its quantity changed or not, and recalculated.
	 *
	 * @testWith [1, "8.32", "1.67", "14.99"]
	 *           [2, "16.65", "3.33", "24.98"]
	 *
	 * @param int    $quantity    Quantity the £9.99 line is saved with.
	 * @param string $line_total  Expected £9.99 line price before tax.
	 * @param string $line_tax    Expected £9.99 line tax.
	 * @param string $order_total Expected order total, with the £5.00 line at 5%.
	 */
	public function test_order_with_lines_at_different_rates_saved_on_the_order_screen( int $quantity, string $line_total, string $line_tax, string $order_total ): void {
		$order = $this->create_order( array( 'items' => array( array( '9.99', 1 ) ) ) );
		$this->insert_rate( 'GB', '5', 1, false, 'reduced-rate' );
		$reduced = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '5.00',
				'tax_class'     => 'reduced-rate',
			)
		);
		$order->add_product( $reduced, 1 );
		$order->calculate_totals( true );
		$line_id = array_key_first( $order->get_items() );

		wc_save_order_items( $order->get_id(), $this->post_order_items( wc_get_order( $order->get_id() ), array( $line_id => $quantity ) ) );
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals( true );
		$line = $order->get_item( $line_id );

		$this->assertSame( $line_total, $this->money( $line->get_total() ), 'Line price before tax' );
		$this->assertSame( $line_tax, $this->money( $line->get_total_tax() ), 'Line tax' );
		$this->assertCount( 1, array_filter( $line->get_taxes()['total'], 'is_numeric' ), 'The line is taxed at its own rate only' );
		$this->assertSame( $order_total, $this->money( $order->get_total() ), 'Order total' );
	}

	/**
	 * @testdox Should tax a line at another rate as before when tax is rounded at subtotal level and the order moves to another location.
	 */
	public function test_order_moved_to_another_rate_when_tax_is_rounded_at_subtotal_level(): void {
		$order = $this->create_order( array( 'items' => array( array( '12.00', 1 ), array( '12.00', 1 ) ) ) );
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		$this->insert_rate( 'US', '7.25', 1, false );

		$order->set_billing_country( 'US' );
		$order->calculate_totals( true );

		$this->assertSame( '21.45', $this->money( $order->get_total() ), 'Total' );
	}

	/**
	 * Set up the store, tax rates and customer for a case.
	 *
	 * @param array $setup Case setup, as described on test_cart().
	 */
	private function set_up_store( array $setup ): void {
		$prices_include_tax = $setup['prices_include_tax'] ?? true;

		update_option( 'woocommerce_default_country', 'GB' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', wc_bool_to_string( $prices_include_tax ) );
		update_option( 'woocommerce_tax_round_at_subtotal', 'no' );
		update_option( 'woocommerce_tax_based_on', TaxBasedOn::BILLING );
		update_option( 'woocommerce_price_num_decimals', (string) ( $setup['decimals'] ?? 2 ) );
		update_option( 'woocommerce_currency', $setup['currency'] ?? 'GBP' );

		foreach ( $setup['store_rates'] ?? array( array( '20', false ) ) as $index => list( $rate, $compound ) ) {
			$this->insert_rate( 'GB', $rate, $index + 1, $compound );
		}
		foreach ( self::CUSTOMER_RATES as $country => $rate ) {
			$this->insert_rate( $country, $rate, 1, false );
		}

		if ( ! ( $setup['adjust'] ?? true ) ) {
			add_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false' );
		}

		WC()->customer->set_billing_country( $setup['customer'] ?? 'GB' );
		WC()->customer->set_shipping_country( $setup['customer'] ?? 'GB' );
		WC()->customer->set_is_vat_exempt( $setup['exempt'] ?? false );
	}

	/**
	 * Set up a case and fill the cart, with its coupons, shipping and fees.
	 *
	 * @param array $setup Case setup, as described on test_cart().
	 * @return WC_Product[] The products, one per line.
	 */
	private function set_up_cart( array $setup ): array {
		$this->set_up_store( $setup );
		$products = array();

		foreach ( $setup['items'] as list( $price, $quantity ) ) {
			$product    = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => $price ) );
			$products[] = $product;
			WC()->cart->add_to_cart( $product->get_id(), $quantity );
		}

		foreach ( $setup['coupons'] ?? array() as $index => list( $type, $amount ) ) {
			$this->create_coupon( $type, $amount, "matrix-coupon-$index" );
			WC()->cart->apply_coupon( "matrix-coupon-$index" );
		}

		if ( isset( $setup['shipping'] ) ) {
			WC_Helper_Shipping::create_simple_flat_rate( $setup['shipping'] );
			WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate' ) );
		}

		if ( isset( $setup['fees'] ) ) {
			add_action(
				'woocommerce_cart_calculate_fees',
				function ( $cart ) use ( $setup ) {
					foreach ( $setup['fees'] as $index => list( $amount, $taxable ) ) {
						$cart->add_fee( "Fee $index", $amount, $taxable );
					}
				}
			);
		}

		WC()->cart->calculate_totals();

		return $products;
	}

	/**
	 * Create an order on the order screen for a GB customer, with its totals and taxes calculated.
	 *
	 * @param array $setup Case setup, as described on test_cart().
	 * @return WC_Order
	 */
	private function create_order( array $setup ): WC_Order {
		$this->set_up_store( $setup );
		$order = wc_create_order();
		$order->set_billing_country( 'GB' );

		foreach ( $setup['items'] as list( $price, $quantity ) ) {
			$order->add_product( WC_Helper_Product::create_simple_product( true, array( 'regular_price' => $price ) ), $quantity );
		}

		$order->calculate_totals( true );

		return $order;
	}

	/**
	 * Create an order stored the way orders were before the update: a line with unrounded amounts, charged with its tax
	 * rounded half down.
	 *
	 * @param string $price            Price paid.
	 * @param string $price_before_tax Stored line price before tax.
	 * @param string $tax              Stored line tax.
	 * @param string $tax_charged      Tax recorded on the order.
	 * @return WC_Order
	 */
	private function create_old_order( string $price, string $price_before_tax, string $tax, string $tax_charged ): WC_Order {
		$order      = $this->create_order( array( 'items' => array( array( $price, 1 ) ) ) );
		$item       = current( $order->get_items() );
		$tax_item   = current( $order->get_taxes() );
		$rate_id    = $tax_item->get_rate_id();
		$item_taxes = array(
			'total'    => array( $rate_id => $tax ),
			'subtotal' => array( $rate_id => $tax ),
		);

		$item->set_subtotal( $price_before_tax );
		$item->set_total( $price_before_tax );
		$item->set_taxes( $item_taxes );
		$item->delete_meta_data( InclusiveTaxSplit::SPLIT_META_KEY );
		$item->save();
		$tax_item->set_tax_total( $tax_charged );
		$tax_item->save();
		$order->set_cart_tax( $tax_charged );
		$order->set_total( $price );
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Save an old order's only line the way the order screen posts it on update.
	 *
	 * @param WC_Order $order            Order from create_old_order().
	 * @param string   $quantity         Posted quantity.
	 * @param string   $price_before_tax Posted line total and subtotal.
	 * @param string   $tax              Posted line tax.
	 */
	private function save_old_order_line( WC_Order $order, string $quantity, string $price_before_tax, string $tax ): void {
		$line_id = key( $order->get_items() );
		$rate_id = current( $order->get_taxes() )->get_rate_id();

		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'        => array( $line_id ),
				'order_item_name'      => array( $line_id => 'Old line' ),
				'order_item_qty'       => array( $line_id => $quantity ),
				'order_item_tax_class' => array( $line_id => '' ),
				'line_total'           => array( $line_id => $price_before_tax ),
				'line_subtotal'        => array( $line_id => $price_before_tax ),
				'line_tax'             => array( $line_id => array( $rate_id => $tax ) ),
				'line_subtotal_tax'    => array( $line_id => array( $rate_id => $tax ) ),
			)
		);
	}

	/**
	 * Insert a tax rate.
	 *
	 * @param string $country   Country code.
	 * @param string $rate      Percentage.
	 * @param int    $priority  Priority.
	 * @param bool   $compound  Whether the rate is compound.
	 * @param string $tax_class Tax class slug, empty for the standard class.
	 */
	private function insert_rate( string $country, string $rate, int $priority, bool $compound, string $tax_class = '' ): void {
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => $country,
				'tax_rate'          => $rate,
				'tax_rate_name'     => "Tax $country $priority",
				'tax_rate_priority' => (string) $priority,
				'tax_rate_compound' => $compound ? '1' : '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => (string) $priority,
				'tax_rate_class'    => $tax_class,
			)
		);
	}

	/**
	 * Post an order's items the way the order screen does: every tax column for every line, empty where the line has no
	 * tax at that rate, and a changed quantity's amounts multiplied by the change.
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $quantities New quantities keyed by item ID.
	 * @return array Items as `wc_save_order_items()` takes them.
	 */
	private function post_order_items( WC_Order $order, array $quantities ): array {
		$rate_ids = array_map( fn( $tax ) => $tax->get_rate_id(), array_values( $order->get_taxes() ) );
		$items    = array( 'order_item_id' => array() );

		foreach ( $order->get_items() as $id => $item ) {
			$quantity = $quantities[ $id ] ?? $item->get_quantity();
			$scale    = $quantity / $item->get_quantity();
			$taxes    = $item->get_taxes();

			$items['order_item_id'][]             = $id;
			$items['order_item_name'][ $id ]      = $item->get_name();
			$items['order_item_qty'][ $id ]       = (string) $quantity;
			$items['order_item_tax_class'][ $id ] = $item->get_tax_class();
			$items['line_total'][ $id ]           = wc_format_decimal( (float) $item->get_total() * $scale, 2 );
			$items['line_subtotal'][ $id ]        = wc_format_decimal( (float) $item->get_subtotal() * $scale, 2 );
			$items['line_tax'][ $id ]             = array();
			$items['line_subtotal_tax'][ $id ]    = array();

			foreach ( $rate_ids as $rate_id ) {
				$items['line_tax'][ $id ][ $rate_id ]          = isset( $taxes['total'][ $rate_id ] ) ? wc_format_decimal( $taxes['total'][ $rate_id ] * $scale, 2 ) : '';
				$items['line_subtotal_tax'][ $id ][ $rate_id ] = isset( $taxes['subtotal'][ $rate_id ] ) ? wc_format_decimal( $taxes['subtotal'][ $rate_id ] * $scale, 2 ) : '';
			}
		}

		return $items;
	}

	/**
	 * Create a coupon.
	 *
	 * @param string $type   Discount type.
	 * @param string $amount Amount.
	 * @param string $code   Coupon code.
	 */
	private function create_coupon( string $type, string $amount, string $code = 'matrix-coupon' ): void {
		WC_Helper_Coupon::create_coupon(
			$code,
			array(
				'discount_type' => $type,
				'coupon_amount' => $amount,
			)
		);
	}

	/**
	 * Format an amount to the store's decimals.
	 *
	 * @param mixed $amount Amount.
	 * @return string
	 */
	private function money( $amount ): string {
		return wc_format_decimal( $amount, wc_get_price_decimals() );
	}

	/**
	 * Convert an amount to minor units, as the Store API returns it.
	 *
	 * @param string $amount Amount.
	 * @return int
	 */
	private function minor_units( string $amount ): int {
		return (int) round( (float) $amount * pow( 10, wc_get_price_decimals() ) );
	}

	/**
	 * Prices entered with tax, UK customer.
	 *
	 * @return array
	 */
	public function price_including_tax_provider(): array {
		// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One case per line, so the matrix reads as a table.
		return array(
			'£9.99 × 1, UK customer'   => array( array( 'items' => array( array( '9.99', 1 ) ) ), array( 'line_net' => '8.32', 'line_tax' => '1.67', 'total' => '9.99', 'page_incl' => '9.99', 'page_excl' => '8.32', 'line_incl' => '9.99', 'line_excl' => '8.32' ) ),
			'£9.99 × 2, UK customer'   => array( array( 'items' => array( array( '9.99', 2 ) ) ), array( 'line_net' => '16.65', 'line_tax' => '3.33', 'total' => '19.98', 'page_incl' => '9.99', 'page_excl' => '8.32', 'line_incl' => '19.98', 'line_excl' => '16.65' ) ),
			'£9.99 × 3, UK customer'   => array( array( 'items' => array( array( '9.99', 3 ) ) ), array( 'line_net' => '24.97', 'line_tax' => '5.00', 'total' => '29.97', 'page_incl' => '9.99', 'page_excl' => '8.32', 'line_incl' => '29.97', 'line_excl' => '24.97' ) ),
			'£6.03 × 1, UK customer'   => array( array( 'items' => array( array( '6.03', 1 ) ) ), array( 'line_net' => '5.02', 'line_tax' => '1.01', 'total' => '6.03', 'page_incl' => '6.03', 'page_excl' => '5.02', 'line_incl' => '6.03', 'line_excl' => '5.02' ) ),
			'£6.03 × 2, UK customer'   => array( array( 'items' => array( array( '6.03', 2 ) ) ), array( 'line_net' => '10.05', 'line_tax' => '2.01', 'total' => '12.06', 'page_incl' => '6.03', 'page_excl' => '5.02', 'line_incl' => '12.06', 'line_excl' => '10.05' ) ),
			'£6.03 × 3, UK customer'   => array( array( 'items' => array( array( '6.03', 3 ) ) ), array( 'line_net' => '15.07', 'line_tax' => '3.02', 'total' => '18.09', 'page_incl' => '6.03', 'page_excl' => '5.02', 'line_incl' => '18.09', 'line_excl' => '15.07' ) ),
			'£0.99 × 1, UK customer'   => array( array( 'items' => array( array( '0.99', 1 ) ) ), array( 'line_net' => '0.82', 'line_tax' => '0.17', 'total' => '0.99', 'page_incl' => '0.99', 'page_excl' => '0.82', 'line_incl' => '0.99', 'line_excl' => '0.82' ) ),
			'£0.99 × 2, UK customer'   => array( array( 'items' => array( array( '0.99', 2 ) ) ), array( 'line_net' => '1.65', 'line_tax' => '0.33', 'total' => '1.98', 'page_incl' => '0.99', 'page_excl' => '0.82', 'line_incl' => '1.98', 'line_excl' => '1.65' ) ),
			'£0.99 × 3, UK customer'   => array( array( 'items' => array( array( '0.99', 3 ) ) ), array( 'line_net' => '2.47', 'line_tax' => '0.50', 'total' => '2.97', 'page_incl' => '0.99', 'page_excl' => '0.82', 'line_incl' => '2.97', 'line_excl' => '2.47' ) ),
			'£1.41 × 1, UK customer'   => array( array( 'items' => array( array( '1.41', 1 ) ) ), array( 'line_net' => '1.17', 'line_tax' => '0.24', 'total' => '1.41', 'page_incl' => '1.41', 'page_excl' => '1.17', 'line_incl' => '1.41', 'line_excl' => '1.17' ) ),
			'£1.41 × 2, UK customer'   => array( array( 'items' => array( array( '1.41', 2 ) ) ), array( 'line_net' => '2.35', 'line_tax' => '0.47', 'total' => '2.82', 'page_incl' => '1.41', 'page_excl' => '1.17', 'line_incl' => '2.82', 'line_excl' => '2.35' ) ),
			'£1.41 × 3, UK customer'   => array( array( 'items' => array( array( '1.41', 3 ) ) ), array( 'line_net' => '3.52', 'line_tax' => '0.71', 'total' => '4.23', 'page_incl' => '1.41', 'page_excl' => '1.17', 'line_incl' => '4.23', 'line_excl' => '3.52' ) ),
			'£9.98 × 1, UK customer'   => array( array( 'items' => array( array( '9.98', 1 ) ) ), array( 'line_net' => '8.32', 'line_tax' => '1.66', 'total' => '9.98', 'page_incl' => '9.98', 'page_excl' => '8.32', 'line_incl' => '9.98', 'line_excl' => '8.32' ) ),
			'£9.98 × 2, UK customer'   => array( array( 'items' => array( array( '9.98', 2 ) ) ), array( 'line_net' => '16.63', 'line_tax' => '3.33', 'total' => '19.96', 'page_incl' => '9.98', 'page_excl' => '8.32', 'line_incl' => '19.96', 'line_excl' => '16.63' ) ),
			'£9.98 × 3, UK customer'   => array( array( 'items' => array( array( '9.98', 3 ) ) ), array( 'line_net' => '24.95', 'line_tax' => '4.99', 'total' => '29.94', 'page_incl' => '9.98', 'page_excl' => '8.32', 'line_incl' => '29.94', 'line_excl' => '24.95' ) ),
			'£480.00 × 1, UK customer' => array( array( 'items' => array( array( '480.00', 1 ) ) ), array( 'line_net' => '400.00', 'line_tax' => '80.00', 'total' => '480.00', 'page_incl' => '480.00', 'page_excl' => '400.00', 'line_incl' => '480.00', 'line_excl' => '400.00' ) ),
			'£4.995 × 1, UK customer'  => array( array( 'items' => array( array( '4.995', 1 ) ) ), array( 'line_net' => '4.17', 'line_tax' => '0.83', 'total' => '5.00', 'page_incl' => '5.00', 'page_excl' => '4.17', 'line_incl' => '5.00', 'line_excl' => '4.17' ) ),
			'£4.995 × 2, UK customer'  => array( array( 'items' => array( array( '4.995', 2 ) ) ), array( 'line_net' => '8.32', 'line_tax' => '1.67', 'total' => '9.99', 'page_incl' => '5.00', 'page_excl' => '4.17', 'line_incl' => '9.99', 'line_excl' => '8.32' ) ),
			'£4.995 × 3, UK customer'  => array( array( 'items' => array( array( '4.995', 3 ) ) ), array( 'line_net' => '12.49', 'line_tax' => '2.50', 'total' => '14.99', 'page_incl' => '5.00', 'page_excl' => '4.17', 'line_incl' => '14.99', 'line_excl' => '12.49' ) ),
			'£0.125 × 1, UK customer'  => array( array( 'items' => array( array( '0.125', 1 ) ) ), array( 'line_net' => '0.11', 'line_tax' => '0.02', 'total' => '0.13', 'page_incl' => '0.13', 'page_excl' => '0.11', 'line_incl' => '0.13', 'line_excl' => '0.11' ) ),
			'£0.125 × 2, UK customer'  => array( array( 'items' => array( array( '0.125', 2 ) ) ), array( 'line_net' => '0.21', 'line_tax' => '0.04', 'total' => '0.25', 'page_incl' => '0.13', 'page_excl' => '0.11', 'line_incl' => '0.25', 'line_excl' => '0.21' ) ),
			'£0.125 × 3, UK customer'  => array( array( 'items' => array( array( '0.125', 3 ) ) ), array( 'line_net' => '0.32', 'line_tax' => '0.06', 'total' => '0.38', 'page_incl' => '0.13', 'page_excl' => '0.11', 'line_incl' => '0.38', 'line_excl' => '0.32' ) ),
			'£2.345 × 1, UK customer'  => array( array( 'items' => array( array( '2.345', 1 ) ) ), array( 'line_net' => '1.96', 'line_tax' => '0.39', 'total' => '2.35', 'page_incl' => '2.35', 'page_excl' => '1.96', 'line_incl' => '2.35', 'line_excl' => '1.96' ) ),
			'£2.345 × 2, UK customer'  => array( array( 'items' => array( array( '2.345', 2 ) ) ), array( 'line_net' => '3.91', 'line_tax' => '0.78', 'total' => '4.69', 'page_incl' => '2.35', 'page_excl' => '1.96', 'line_incl' => '4.69', 'line_excl' => '3.91' ) ),
			'£2.345 × 3, UK customer'  => array( array( 'items' => array( array( '2.345', 3 ) ) ), array( 'line_net' => '5.87', 'line_tax' => '1.17', 'total' => '7.04', 'page_incl' => '2.35', 'page_excl' => '1.96', 'line_incl' => '7.04', 'line_excl' => '5.87' ) ),
			'£12.505 × 1, UK customer' => array( array( 'items' => array( array( '12.505', 1 ) ) ), array( 'line_net' => '10.42', 'line_tax' => '2.09', 'total' => '12.51', 'page_incl' => '12.51', 'page_excl' => '10.42', 'line_incl' => '12.51', 'line_excl' => '10.42' ) ),
			'£12.505 × 2, UK customer' => array( array( 'items' => array( array( '12.505', 2 ) ) ), array( 'line_net' => '20.84', 'line_tax' => '4.17', 'total' => '25.01', 'page_incl' => '12.51', 'page_excl' => '10.42', 'line_incl' => '25.01', 'line_excl' => '20.84' ) ),
			'£12.505 × 3, UK customer' => array( array( 'items' => array( array( '12.505', 3 ) ) ), array( 'line_net' => '31.27', 'line_tax' => '6.25', 'total' => '37.52', 'page_incl' => '12.51', 'page_excl' => '10.42', 'line_incl' => '37.52', 'line_excl' => '31.27' ) ),
			'£0.207 × 1, UK customer'  => array( array( 'items' => array( array( '0.207', 1 ) ) ), array( 'line_net' => '0.17', 'line_tax' => '0.04', 'total' => '0.21', 'page_incl' => '0.21', 'page_excl' => '0.17', 'line_incl' => '0.21', 'line_excl' => '0.17' ) ),
			'£0.207 × 2, UK customer'  => array( array( 'items' => array( array( '0.207', 2 ) ) ), array( 'line_net' => '0.34', 'line_tax' => '0.07', 'total' => '0.41', 'page_incl' => '0.21', 'page_excl' => '0.17', 'line_incl' => '0.41', 'line_excl' => '0.34' ) ),
			'£0.207 × 3, UK customer'  => array( array( 'items' => array( array( '0.207', 3 ) ) ), array( 'line_net' => '0.52', 'line_tax' => '0.10', 'total' => '0.62', 'page_incl' => '0.21', 'page_excl' => '0.17', 'line_incl' => '0.62', 'line_excl' => '0.52' ) ),
			'£1.995 × 1, UK customer'  => array( array( 'items' => array( array( '1.995', 1 ) ) ), array( 'line_net' => '1.67', 'line_tax' => '0.33', 'total' => '2.00', 'page_incl' => '2.00', 'page_excl' => '1.67', 'line_incl' => '2.00', 'line_excl' => '1.67' ) ),
			'£1.995 × 2, UK customer'  => array( array( 'items' => array( array( '1.995', 2 ) ) ), array( 'line_net' => '3.32', 'line_tax' => '0.67', 'total' => '3.99', 'page_incl' => '2.00', 'page_excl' => '1.67', 'line_incl' => '3.99', 'line_excl' => '3.32' ) ),
			'£1.995 × 3, UK customer'  => array( array( 'items' => array( array( '1.995', 3 ) ) ), array( 'line_net' => '4.99', 'line_tax' => '1.00', 'total' => '5.99', 'page_incl' => '2.00', 'page_excl' => '1.67', 'line_incl' => '5.99', 'line_excl' => '4.99' ) ),
			'£1.41 × 7, UK customer'   => array( array( 'items' => array( array( '1.41', 7 ) ) ), array( 'line_net' => '8.22', 'line_tax' => '1.65', 'total' => '9.87', 'page_incl' => '1.41', 'page_excl' => '1.17', 'line_incl' => '9.87', 'line_excl' => '8.22' ) ),
		);
		// phpcs:enable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	/**
	 * Customers taxed at another rate, not taxed, or with the same price everywhere.
	 *
	 * @return array
	 */
	public function other_customer_provider(): array {
		// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One case per line, so the matrix reads as a table.
		return array(
			'£9.99, NL customer'                           => array( array( 'items' => array( array( '9.99', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '8.32', 'line_tax' => '1.75', 'total' => '10.07', 'page_incl' => '10.07', 'page_excl' => '8.32', 'line_incl' => '10.07', 'line_excl' => '8.32' ) ),
			'£9.99, US customer'                           => array( array( 'items' => array( array( '9.99', 1 ) ), 'customer' => 'US' ), array( 'line_net' => '8.32', 'line_tax' => '0.00', 'total' => '8.32', 'page_incl' => '8.32', 'page_excl' => '8.32', 'line_incl' => '8.32', 'line_excl' => '8.32' ) ),
			'£9.99, VAT-exempt'                            => array( array( 'items' => array( array( '9.99', 1 ) ), 'exempt' => true ), array( 'line_net' => '8.32', 'line_tax' => '0.00', 'total' => '8.32', 'page_incl' => '8.32', 'page_excl' => '8.32', 'line_incl' => '8.32', 'line_excl' => '8.32' ) ),
			'£6.03, NL customer'                           => array( array( 'items' => array( array( '6.03', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '5.02', 'line_tax' => '1.05', 'total' => '6.07', 'page_incl' => '6.07', 'page_excl' => '5.02', 'line_incl' => '6.07', 'line_excl' => '5.02' ) ),
			'£0.99, NL customer'                           => array( array( 'items' => array( array( '0.99', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '0.82', 'line_tax' => '0.17', 'total' => '0.99', 'page_incl' => '0.99', 'page_excl' => '0.82', 'line_incl' => '0.99', 'line_excl' => '0.82' ) ),
			'£1.41, NL customer'                           => array( array( 'items' => array( array( '1.41', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '1.17', 'line_tax' => '0.25', 'total' => '1.42', 'page_incl' => '1.42', 'page_excl' => '1.17', 'line_incl' => '1.42', 'line_excl' => '1.17' ) ),
			'£4.995, NL customer'                          => array( array( 'items' => array( array( '4.995', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '4.17', 'line_tax' => '0.88', 'total' => '5.05', 'page_incl' => '5.05', 'page_excl' => '4.17', 'line_incl' => '5.05', 'line_excl' => '4.17' ) ),
			'£4.995, US customer'                          => array( array( 'items' => array( array( '4.995', 1 ) ), 'customer' => 'US' ), array( 'line_net' => '4.17', 'line_tax' => '0.00', 'total' => '4.17', 'page_incl' => '4.17', 'page_excl' => '4.17', 'line_incl' => '4.17', 'line_excl' => '4.17' ) ),
			'£4.995, VAT-exempt'                           => array( array( 'items' => array( array( '4.995', 1 ) ), 'exempt' => true ), array( 'line_net' => '4.17', 'line_tax' => '0.00', 'total' => '4.17', 'page_incl' => '4.17', 'page_excl' => '4.17', 'line_incl' => '4.17', 'line_excl' => '4.17' ) ),
			'£12.505, NL customer'                         => array( array( 'items' => array( array( '12.505', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '10.42', 'line_tax' => '2.19', 'total' => '12.61', 'page_incl' => '12.61', 'page_excl' => '10.42', 'line_incl' => '12.61', 'line_excl' => '10.42' ) ),
			'£0.207, NL customer'                          => array( array( 'items' => array( array( '0.207', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '0.17', 'line_tax' => '0.04', 'total' => '0.21', 'page_incl' => '0.21', 'page_excl' => '0.17', 'line_incl' => '0.21', 'line_excl' => '0.17' ) ),
			'£1.995, NL customer'                          => array( array( 'items' => array( array( '1.995', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '1.67', 'line_tax' => '0.35', 'total' => '2.02', 'page_incl' => '2.02', 'page_excl' => '1.67', 'line_incl' => '2.02', 'line_excl' => '1.67' ) ),
			'£9.99 × 3, NL customer'                       => array( array( 'items' => array( array( '9.99', 3 ) ), 'customer' => 'NL' ), array( 'line_net' => '24.97', 'line_tax' => '5.24', 'total' => '30.21', 'page_incl' => '10.07', 'page_excl' => '8.32', 'line_incl' => '30.21', 'line_excl' => '24.97' ) ),
			'£9.99, DE customer'                           => array( array( 'items' => array( array( '9.99', 1 ) ), 'customer' => 'DE' ), array( 'line_net' => '8.32', 'line_tax' => '1.58', 'total' => '9.90', 'page_incl' => '9.90', 'page_excl' => '8.32', 'line_incl' => '9.90', 'line_excl' => '8.32' ) ),
			'£9.99, customer in another country at the same 20% rate' => array( array( 'items' => array( array( '9.99', 1 ) ), 'customer' => 'FR' ), array( 'line_net' => '8.32', 'line_tax' => '1.67', 'total' => '9.99', 'page_incl' => '9.99', 'page_excl' => '8.32', 'line_incl' => '9.99', 'line_excl' => '8.32' ) ),
			'£24.99, customer in a country with a 0% rate' => array( array( 'items' => array( array( '24.99', 1 ) ), 'customer' => 'JE' ), array( 'line_net' => '20.82', 'line_tax' => '0.00', 'total' => '20.82', 'page_incl' => '20.82', 'page_excl' => '20.82', 'line_incl' => '20.82', 'line_excl' => '20.82' ) ),
			'£9.99, NL customer, same price everywhere'    => array( array( 'items' => array( array( '9.99', 1 ) ), 'customer' => 'NL', 'adjust' => false ), array( 'line_net' => '8.26', 'line_tax' => '1.73', 'total' => '9.99', 'page_incl' => '9.99', 'page_excl' => '8.26', 'line_incl' => '9.99', 'line_excl' => '8.26' ) ),
			'£9.99, VAT-exempt NL customer, same price everywhere' => array( array( 'items' => array( array( '9.99', 1 ) ), 'customer' => 'NL', 'exempt' => true, 'adjust' => false ), array( 'line_net' => '8.26', 'line_tax' => '0.00', 'total' => '8.26', 'page_incl' => '8.26', 'page_excl' => '8.26', 'line_incl' => '8.26', 'line_excl' => '8.26' ) ),
		);
		// phpcs:enable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	/**
	 * Prices entered without tax.
	 *
	 * @return array
	 */
	public function price_excluding_tax_provider(): array {
		// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One case per line, so the matrix reads as a table.
		return array(
			'£9.99 × 1 without tax, UK customer'  => array( array( 'prices_include_tax' => false, 'items' => array( array( '9.99', 1 ) ) ), array( 'line_net' => '9.99', 'line_tax' => '2.00', 'total' => '11.99', 'page_incl' => '11.99', 'page_excl' => '9.99', 'line_incl' => '11.99', 'line_excl' => '9.99' ) ),
			'£9.99 × 3 without tax, UK customer'  => array( array( 'prices_include_tax' => false, 'items' => array( array( '9.99', 3 ) ) ), array( 'line_net' => '29.97', 'line_tax' => '5.99', 'total' => '35.96', 'page_incl' => '11.99', 'page_excl' => '9.99', 'line_incl' => '35.96', 'line_excl' => '29.97' ) ),
			'£9.99 without tax, VAT-exempt'       => array( array( 'prices_include_tax' => false, 'items' => array( array( '9.99', 1 ) ), 'exempt' => true ), array( 'line_net' => '9.99', 'line_tax' => '0.00', 'total' => '9.99', 'page_incl' => '9.99', 'page_excl' => '9.99', 'line_incl' => '9.99', 'line_excl' => '9.99' ) ),
			'£9.99 without tax, NL customer'      => array( array( 'prices_include_tax' => false, 'items' => array( array( '9.99', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '9.99', 'line_tax' => '2.10', 'total' => '12.09', 'page_incl' => '12.09', 'page_excl' => '9.99', 'line_incl' => '12.09', 'line_excl' => '9.99' ) ),
			'£1.995 × 1 without tax, UK customer' => array( array( 'prices_include_tax' => false, 'items' => array( array( '1.995', 1 ) ) ), array( 'line_net' => '2.00', 'line_tax' => '0.40', 'total' => '2.40', 'page_incl' => '2.40', 'page_excl' => '2.00', 'line_incl' => '2.40', 'line_excl' => '2.00' ) ),
			'£1.995 × 3 without tax, UK customer' => array( array( 'prices_include_tax' => false, 'items' => array( array( '1.995', 3 ) ) ), array( 'line_net' => '5.99', 'line_tax' => '1.20', 'total' => '7.19', 'page_incl' => '2.40', 'page_excl' => '2.00', 'line_incl' => '7.19', 'line_excl' => '5.99' ) ),
			'£1.995 without tax, NL customer'     => array( array( 'prices_include_tax' => false, 'items' => array( array( '1.995', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '2.00', 'line_tax' => '0.42', 'total' => '2.42', 'page_incl' => '2.42', 'page_excl' => '2.00', 'line_incl' => '2.42', 'line_excl' => '2.00' ) ),
			'£6.70 × 1 without tax, UK customer'  => array( array( 'prices_include_tax' => false, 'items' => array( array( '6.70', 1 ) ) ), array( 'line_net' => '6.70', 'line_tax' => '1.34', 'total' => '8.04', 'page_incl' => '8.04', 'page_excl' => '6.70', 'line_incl' => '8.04', 'line_excl' => '6.70' ) ),
			'£6.70 × 3 without tax, UK customer'  => array( array( 'prices_include_tax' => false, 'items' => array( array( '6.70', 3 ) ) ), array( 'line_net' => '20.10', 'line_tax' => '4.02', 'total' => '24.12', 'page_incl' => '8.04', 'page_excl' => '6.70', 'line_incl' => '24.12', 'line_excl' => '20.10' ) ),
			'£6.70 without tax, NL customer'      => array( array( 'prices_include_tax' => false, 'items' => array( array( '6.70', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '6.70', 'line_tax' => '1.41', 'total' => '8.11', 'page_incl' => '8.11', 'page_excl' => '6.70', 'line_incl' => '8.11', 'line_excl' => '6.70' ) ),
			'£0.125 × 1 without tax, UK customer' => array( array( 'prices_include_tax' => false, 'items' => array( array( '0.125', 1 ) ) ), array( 'line_net' => '0.13', 'line_tax' => '0.03', 'total' => '0.16', 'page_incl' => '0.16', 'page_excl' => '0.13', 'line_incl' => '0.16', 'line_excl' => '0.13' ) ),
			'£0.125 × 3 without tax, UK customer' => array( array( 'prices_include_tax' => false, 'items' => array( array( '0.125', 3 ) ) ), array( 'line_net' => '0.38', 'line_tax' => '0.08', 'total' => '0.46', 'page_incl' => '0.16', 'page_excl' => '0.13', 'line_incl' => '0.46', 'line_excl' => '0.38' ) ),
			'£0.125 without tax, NL customer'     => array( array( 'prices_include_tax' => false, 'items' => array( array( '0.125', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '0.13', 'line_tax' => '0.03', 'total' => '0.16', 'page_incl' => '0.16', 'page_excl' => '0.13', 'line_incl' => '0.16', 'line_excl' => '0.13' ) ),
			'£4.995 × 1 without tax, UK customer' => array( array( 'prices_include_tax' => false, 'items' => array( array( '4.995', 1 ) ) ), array( 'line_net' => '5.00', 'line_tax' => '1.00', 'total' => '6.00', 'page_incl' => '6.00', 'page_excl' => '5.00', 'line_incl' => '6.00', 'line_excl' => '5.00' ) ),
			'£4.995 × 3 without tax, UK customer' => array( array( 'prices_include_tax' => false, 'items' => array( array( '4.995', 3 ) ) ), array( 'line_net' => '14.99', 'line_tax' => '3.00', 'total' => '17.99', 'page_incl' => '6.00', 'page_excl' => '5.00', 'line_incl' => '17.99', 'line_excl' => '14.99' ) ),
			'£4.995 without tax, NL customer'     => array( array( 'prices_include_tax' => false, 'items' => array( array( '4.995', 1 ) ), 'customer' => 'NL' ), array( 'line_net' => '5.00', 'line_tax' => '1.05', 'total' => '6.05', 'page_incl' => '6.05', 'page_excl' => '5.00', 'line_incl' => '6.05', 'line_excl' => '5.00' ) ),
		);
		// phpcs:enable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	/**
	 * Several rates, compound rates and other decimals.
	 *
	 * @return array
	 */
	public function several_rates_provider(): array {
		// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One case per line, so the matrix reads as a table.
		return array(
			'£0.66 with two 10% rates'                  => array( array( 'items' => array( array( '0.66', 1 ) ), 'store_rates' => array( array( '10', false ), array( '10', false ) ) ), array( 'subtotal' => '0.54', 'total_tax' => '0.12', 'total' => '0.66' ) ),
			'£10.00 with two 10% rates'                 => array( array( 'items' => array( array( '10.00', 1 ) ), 'store_rates' => array( array( '10', false ), array( '10', false ) ) ), array( 'subtotal' => '8.34', 'total_tax' => '1.66', 'total' => '10.00' ) ),
			'£12.10 with 10% and a compound 10%'        => array( array( 'items' => array( array( '12.10', 1 ) ), 'store_rates' => array( array( '10', false ), array( '10', true ) ) ), array( 'subtotal' => '10.00', 'total_tax' => '2.10', 'total' => '12.10' ) ),
			'€46.00 + €22.50 at 22%'                    => array( array( 'items' => array( array( '46.00', 1 ), array( '22.50', 1 ) ), 'store_rates' => array( array( '22', false ) ) ), array( 'subtotal' => '56.14', 'total_tax' => '12.36', 'total' => '68.50' ) ),
			'€69 + €43 at 22%'                          => array( array( 'items' => array( array( '69.00', 1 ), array( '43.00', 1 ) ), 'store_rates' => array( array( '22', false ) ) ), array( 'subtotal' => '91.81', 'total_tax' => '20.19', 'total' => '112.00' ) ),
			'€69 + €43 + €27 + €100 at 22%'             => array( array( 'items' => array( array( '69.00', 1 ), array( '43.00', 1 ), array( '27.00', 1 ), array( '100.00', 1 ) ), 'store_rates' => array( array( '22', false ) ) ), array( 'subtotal' => '195.91', 'total_tax' => '43.09', 'total' => '239.00' ) ),
			'£79 without tax at 0.25% + 6% + 1.5% + 1%' => array( array( 'prices_include_tax' => false, 'items' => array( array( '79', 1 ) ), 'store_rates' => array( array( '0.25', false ), array( '6', false ), array( '1.5', false ), array( '1', false ) ) ), array( 'subtotal' => '79.00', 'total_tax' => '6.92', 'total' => '85.92' ) ),
			'£54.1666667 + £41.6666667 without tax'     => array( array( 'prices_include_tax' => false, 'items' => array( array( '54.1666667', 1 ), array( '41.6666667', 1 ) ) ), array( 'subtotal' => '95.84', 'total_tax' => '19.16', 'total' => '115.00' ) ),
			'£54.1666667 + £41.6666667 without tax, VAT-exempt' => array( array( 'prices_include_tax' => false, 'items' => array( array( '54.1666667', 1 ), array( '41.6666667', 1 ) ), 'exempt' => true ), array( 'subtotal' => '95.84', 'total_tax' => '0.00', 'total' => '95.84' ) ),
			'Four lines without tax at 5.5%, one with quantity 0.5' => array( array( 'prices_include_tax' => false, 'items' => array( array( '2.13', 1 ), array( '2.55', 0.5 ), array( '39', 1 ), array( '1.76', 1 ) ), 'store_rates' => array( array( '5.5', false ) ) ), array( 'subtotal' => '44.17', 'total_tax' => '2.44', 'total' => '46.61' ) ),
			'¥999 at 10%, no decimals'                  => array( array( 'items' => array( array( '999', 1 ) ), 'store_rates' => array( array( '10', false ) ), 'decimals' => 0, 'currency' => 'JPY' ), array( 'subtotal' => '908', 'total_tax' => '91', 'total' => '999' ) ),
		);
		// phpcs:enable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	/**
	 * Coupons.
	 *
	 * @return array
	 */
	public function coupon_provider(): array {
		// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One case per line, so the matrix reads as a table.
		return array(
			'£9.99, 10% off'                             => array( array( 'items' => array( array( '9.99', 1 ) ), 'coupons' => array( array( 'percent', '10' ) ) ), array( 'subtotal' => '8.32', 'discount' => '0.83', 'discount_tax' => '0.17', 'total' => '8.99' ) ),
			'£9.99, 50% off'                             => array( array( 'items' => array( array( '9.99', 1 ) ), 'coupons' => array( array( 'percent', '50' ) ) ), array( 'subtotal' => '8.32', 'discount' => '4.15', 'discount_tax' => '0.84', 'total' => '5.00' ) ),
			'£9.99, 100% off'                            => array( array( 'items' => array( array( '9.99', 1 ) ), 'coupons' => array( array( 'percent', '100' ) ) ), array( 'subtotal' => '8.32', 'discount' => '8.32', 'discount_tax' => '1.67', 'total' => '0.00' ) ),
			'£9.99 × 3, £0.61 off the cart'              => array( array( 'items' => array( array( '9.99', 3 ) ), 'coupons' => array( array( 'fixed_cart', '0.61' ) ) ), array( 'discount' => '0.50', 'discount_tax' => '0.11', 'total' => '29.36' ) ),
			'£480, £50 off the cart'                     => array( array( 'items' => array( array( '480', 1 ) ), 'coupons' => array( array( 'fixed_cart', '50' ) ) ), array( 'discount' => '41.67', 'discount_tax' => '8.33', 'total' => '430.00' ) ),
			'£0.49 × 2, 10% off'                         => array( array( 'items' => array( array( '0.49', 2 ) ), 'coupons' => array( array( 'percent', '10' ) ) ), array( 'discount' => '0.09', 'discount_tax' => '0.01', 'total' => '0.88', 'total_tax' => '0.15' ) ),
			'Eight lines at 19%, 50% off'                => array( array( 'items' => array( array( '5.17', 1 ), array( '3.32', 1 ), array( '1.25', 1 ), array( '3.50', 1 ), array( '5.01', 1 ), array( '3.34', 1 ), array( '5.99', 1 ), array( '5.51', 1 ) ), 'store_rates' => array( array( '19', false ) ), 'coupons' => array( array( 'percent', '50' ) ) ), array( 'discount' => '13.90', 'discount_tax' => '2.64', 'total' => '16.55' ) ),
			'Eight lines at 19%, 50% off, VAT-exempt'    => array( array( 'items' => array( array( '5.17', 1 ), array( '3.32', 1 ), array( '1.25', 1 ), array( '3.50', 1 ), array( '5.01', 1 ), array( '3.34', 1 ), array( '5.99', 1 ), array( '5.51', 1 ) ), 'store_rates' => array( array( '19', false ) ), 'exempt' => true, 'coupons' => array( array( 'percent', '50' ) ) ), array( 'total' => '13.90' ) ),
			'£29.95 at 10%, 10% off'                     => array( array( 'items' => array( array( '29.95', 1 ) ), 'store_rates' => array( array( '10', false ) ), 'coupons' => array( array( 'percent', '10' ) ) ), array( 'items_total' => '24.51', 'items_tax' => '2.45', 'total' => '26.96' ) ),
			'£51.86 without tax at 8.25%, 40% off'       => array( array( 'prices_include_tax' => false, 'items' => array( array( '51.86', 1 ) ), 'store_rates' => array( array( '8.25', false ) ), 'coupons' => array( array( 'percent', '40' ) ) ), array( 'items_total' => '31.12', 'items_tax' => '2.57', 'total' => '33.69' ) ),
			'£9.99 × 2 + £0.99 × 3 without tax, 50% off' => array( array( 'prices_include_tax' => false, 'items' => array( array( '9.99', 2 ), array( '0.99', 3 ) ), 'coupons' => array( array( 'percent', '50' ) ) ), array( 'discount' => '11.47', 'discount_tax' => '2.29', 'total' => '13.78' ) ),
			'£9.99 × 2 + £0.99 × 3 with tax, 50% off'    => array( array( 'items' => array( array( '9.99', 2 ), array( '0.99', 3 ) ), 'coupons' => array( array( 'percent', '50' ) ) ), array( 'discount' => '9.56', 'discount_tax' => '1.91', 'total' => '11.48' ) ),
			'₹480 at 9% + 9%, ₹50 off the cart'          => array( array( 'items' => array( array( '480', 1 ) ), 'store_rates' => array( array( '9', false ), array( '9', false ) ), 'coupons' => array( array( 'fixed_cart', '50' ) ), 'currency' => 'INR' ), array( 'discount' => '42.38', 'discount_tax' => '7.62', 'total' => '430.00' ) ),
			'£237.18 at 9% + 9%, 50% off'                => array( array( 'items' => array( array( '237.18', 1 ) ), 'store_rates' => array( array( '9', false ), array( '9', false ) ), 'coupons' => array( array( 'percent', '50' ) ) ), array( 'total' => '118.59' ) ),
		);
		// phpcs:enable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	/**
	 * Shipping and fees.
	 *
	 * @return array
	 */
	public function shipping_and_fee_provider(): array {
		// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One case per line, so the matrix reads as a table.
		return array(
			'£149.14 + £4.12 shipping at 19%'             => array( array( 'items' => array( array( '149.14', 1 ) ), 'store_rates' => array( array( '19', false ) ), 'shipping' => '4.12' ), array( 'total_tax' => '24.59', 'total' => '154.04' ) ),
			'£149.14 + £4.12 shipping at 19%, VAT-exempt' => array( array( 'items' => array( array( '149.14', 1 ) ), 'store_rates' => array( array( '19', false ) ), 'exempt' => true, 'shipping' => '4.12' ), array( 'total_tax' => '0.00', 'total' => '129.45' ) ),
			'£242 + £75.10 shipping at 25%'               => array( array( 'items' => array( array( '242', 1 ) ), 'store_rates' => array( array( '25', false ) ), 'shipping' => '75.10' ), array( 'shipping_tax' => '18.78', 'total_tax' => '67.18', 'total' => '335.88' ) ),
			'£10 + £10 taxable fee without tax at 10%'    => array( array( 'prices_include_tax' => false, 'items' => array( array( '10', 1 ) ), 'store_rates' => array( array( '10', false ) ), 'fees' => array( array( '10', true ) ) ), array( 'total_tax' => '2.00', 'total' => '22.00' ) ),
			'£10 + £10 taxable fee without tax at 10%, VAT-exempt' => array( array( 'prices_include_tax' => false, 'items' => array( array( '10', 1 ) ), 'store_rates' => array( array( '10', false ) ), 'exempt' => true, 'fees' => array( array( '10', true ) ) ), array( 'total_tax' => '0.00', 'total' => '20.00' ) ),
			'£15 − £10 taxable fee without tax at 10%'    => array( array( 'prices_include_tax' => false, 'items' => array( array( '15', 1 ) ), 'store_rates' => array( array( '10', false ) ), 'fees' => array( array( '-10', true ) ) ), array( 'total' => '5.50' ) ),
			'Three lines without tax, 10% off, £10 shipping, three fees' => array( array( 'prices_include_tax' => false, 'items' => array( array( '10', 1 ), array( '10', 2 ), array( '10', 1 ) ), 'coupons' => array( array( 'percent', '10' ) ), 'shipping' => '10', 'fees' => array( array( '10', true ), array( '20', true ), array( '10', false ) ) ), array( 'items_total' => '36.00', 'items_tax' => '7.20', 'discount' => '4.00', 'discount_tax' => '0.80', 'fee_tax' => '6.00', 'shipping_tax' => '2.00', 'total' => '101.20' ) ),
			'Same, VAT-exempt'                            => array( array( 'prices_include_tax' => false, 'items' => array( array( '10', 1 ), array( '10', 2 ), array( '10', 1 ) ), 'exempt' => true, 'coupons' => array( array( 'percent', '10' ) ), 'shipping' => '10', 'fees' => array( array( '10', true ), array( '20', true ), array( '10', false ) ) ), array( 'total_tax' => '0.00', 'total' => '86.00' ) ),
			'£9.99, NL customer, £4.50 shipping at 21%'   => array( array( 'items' => array( array( '9.99', 1 ) ), 'customer' => 'NL', 'shipping' => '4.50' ), array( 'shipping_tax' => '0.95', 'total' => '15.52' ) ),
			'£9.99, NL customer, £4.50 fee at 21%'        => array( array( 'items' => array( array( '9.99', 1 ) ), 'customer' => 'NL', 'fees' => array( array( '4.50', true ) ) ), array( 'fee_tax' => '0.95', 'total' => '15.52' ) ),
		);
		// phpcs:enable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}
}
