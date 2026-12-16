<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Tax;

use Automattic\WooCommerce\Internal\Tax\EnteredLinePrice;
use WC_Helper_Coupon;
use WC_Helper_Product;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WC_Tax;
use WC_Unit_Test_Case;

/**
 * Tests for the EnteredLinePrice class: order lines split from the price they were entered at, and the cases where other
 * code changed a line, so it is calculated as before.
 */
class EnteredLinePriceTest extends WC_Unit_Test_Case {

	/**
	 * A £9.99 product, with 20% tax included.
	 *
	 * @var WC_Product
	 */
	private $product;

	/**
	 * Set up a store that enters prices including 20% tax and rounds tax per line.
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'no' );
		update_option( 'woocommerce_default_country', 'GB' );
		update_option( 'woocommerce_tax_based_on', 'billing' );

		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'GB',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);

		$this->product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '9.99' ) );
	}

	/**
	 * @testdox Should split a line added on the order screen from the product's price, and record a snapshot.
	 */
	public function test_splits_a_line_from_the_product_price(): void {
		$item = $this->get_line( $this->create_order() );

		$this->assertSame( '8.32', $item->get_subtotal(), 'Price before tax' );
		$this->assertSame( '1.67', $this->get_tax( $item, 'subtotal' ), 'Tax on £9.99, rounded half up' );
		$this->assertIsArray( $item->get_meta( EnteredLinePrice::META_KEY ), 'Snapshot' );
	}

	/**
	 * @testdox Should split the entered price at the new quantity when the order screen scales a line's amounts.
	 */
	public function test_splits_the_entered_price_at_a_new_quantity(): void {
		$order = $this->create_order();
		$item  = $this->get_line( $order );

		$this->post_line( $order, $item, '3', '24.96', '5.01', '24.96', '5.01' );
		wc_get_order( $order->get_id() )->calculate_totals( true );
		$item = $this->get_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( '24.97', $item->get_subtotal(), '£29.97 less its tax' );
		$this->assertSame( '5.00', $this->get_tax( $item, 'subtotal' ), 'Tax on £29.97, rounded half up' );
	}

	/**
	 * @testdox Should calculate a line as before when its price before tax was typed on the order screen.
	 */
	public function test_calculates_a_typed_price_as_before(): void {
		$order = $this->create_order();
		$item  = $this->get_line( $order );

		$this->post_line( $order, $item, '1', '8.00', '1.67', '8.00', '1.67' );
		wc_get_order( $order->get_id() )->calculate_totals( true );
		$item = $this->get_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( '8.00', $item->get_subtotal(), 'Typed price before tax' );
		$this->assertSame( '1.60', $this->get_tax( $item, 'subtotal' ), 'Tax added on top' );
		$this->assertSame( '', $item->get_meta( EnteredLinePrice::META_KEY ), 'Snapshot removed' );
	}

	/**
	 * @testdox Should keep a typed total and add tax on top, as before.
	 */
	public function test_keeps_a_typed_total(): void {
		$order = $this->create_order();
		$item  = $this->get_line( $order );

		$this->post_line( $order, $item, '1', '8.32', '1.67', '5.00', '1.67' );
		wc_get_order( $order->get_id() )->calculate_totals( true );
		$item = $this->get_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( '5.00', $item->get_total(), 'Typed total' );
		$this->assertSame( '1.00', $this->get_tax( $item, 'total' ), 'Tax added on top' );
		$this->assertSame( '', $item->get_meta( EnteredLinePrice::META_KEY ), 'Snapshot removed' );
	}

	/**
	 * @testdox Should return a line to its entered price when its coupon is removed.
	 */
	public function test_returns_to_the_entered_price_when_a_coupon_is_removed(): void {
		WC_Helper_Coupon::create_coupon(
			'ten',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$order = $this->create_order();
		$order->apply_coupon( 'ten' );
		$item = $this->get_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( '7.49', $item->get_total(), '£8.99 less its tax' );
		$this->assertSame( '1.50', $this->get_tax( $item, 'total' ), 'Tax on £8.99' );

		$order = wc_get_order( $order->get_id() );
		$order->remove_coupon( 'ten' );
		$item = $this->get_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( '8.32', $item->get_total(), 'Price before tax without the coupon' );
		$this->assertSame( '1.67', $this->get_tax( $item, 'total' ), 'Tax without the coupon' );
	}

	/**
	 * @testdox Should calculate a line as before when $_dataName.
	 *
	 * @dataProvider changed_line_provider
	 *
	 * @param bool $swap_product Whether to swap the product; otherwise, copy the snapshot onto a £5.00 line.
	 */
	public function test_calculates_a_changed_line_as_before( bool $swap_product ): void {
		$order = $this->create_order();
		$item  = $this->get_line( $order );

		if ( $swap_product ) {
			$item->set_product_id( WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '20.00' ) )->get_id() );
			$item->save();
		} else {
			$copy = new WC_Order_Item_Product();
			$copy->set_props(
				array(
					'product_id' => $this->product->get_id(),
					'quantity'   => 1,
					'subtotal'   => '5.00',
					'total'      => '5.00',
				)
			);
			$copy->add_meta_data( EnteredLinePrice::META_KEY, $item->get_meta( EnteredLinePrice::META_KEY ) );
			$order->remove_item( $item->get_id() );
			$order->add_item( $copy );
			$order->save();
		}

		wc_get_order( $order->get_id() )->calculate_totals( true );
		$item = $this->get_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( $swap_product ? '8.32' : '5.00', $item->get_subtotal(), 'Price before tax as stored' );
		$this->assertSame( $swap_product ? '1.66' : '1.00', $this->get_tax( $item, 'subtotal' ), 'Tax added on top' );
		$this->assertSame( '', $item->get_meta( EnteredLinePrice::META_KEY ), 'Snapshot removed' );
	}

	/**
	 * @testdox Should keep a small coupon when recalculating, even if the discounted price before tax is unchanged.
	 */
	public function test_keeps_a_coupon_that_leaves_the_price_before_tax_unchanged(): void {
		WC_Helper_Coupon::create_coupon(
			'penny',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '0.01',
			)
		);
		// £0.99 splits into £0.82 + £0.17 (£0.165 rounded half up), and £0.98 into £0.82 + £0.16.
		$this->product->set_regular_price( '0.99' );
		$this->product->save();
		$order = $this->create_order();
		$order->apply_coupon( 'penny' );

		wc_get_order( $order->get_id() )->calculate_totals( true );
		$order = wc_get_order( $order->get_id() );
		$item  = $this->get_line( $order );

		$this->assertSame( '0.82', $item->get_total(), '£0.98 less its tax' );
		$this->assertSame( '0.16', $this->get_tax( $item, 'total' ), 'Tax on £0.98' );
		$this->assertSame( '0.98', wc_format_decimal( $order->get_total(), 2 ), 'Order total' );
	}

	/**
	 * @testdox Should discount a line whose taxes are not calculated yet once, as before, without taking the tax off twice.
	 */
	public function test_discounts_a_line_whose_taxes_are_not_calculated_yet(): void {
		WC_Helper_Coupon::create_coupon(
			'ten',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$this->product->set_regular_price( '10.00' );
		$this->product->save();
		$order = wc_create_order();
		$order->set_billing_country( 'GB' );
		$order->save();
		$order->add_product( $this->product, 1, array( 'order' => $order ) );
		$order->save();

		$order->apply_coupon( 'ten' );
		$order = wc_get_order( $order->get_id() );
		$item  = $this->get_line( $order );

		// WC_Discounts takes 10% of the line's price before its tax is calculated (£8.33), so the coupon is £0.83, as on
		// trunk. The order screen calculates taxes before it applies a coupon, which gives £9.00.
		$this->assertSame( '9.17', wc_format_decimal( (float) $item->get_total() + (float) $item->get_total_tax(), 2 ), 'Line price after the coupon' );
		$this->assertSame( '9.17', wc_format_decimal( $order->get_total(), 2 ), 'Order total' );
	}

	/**
	 * @testdox Should keep a tax typed on the order screen, then calculate the line as before when its taxes are calculated.
	 */
	public function test_keeps_a_typed_tax(): void {
		$order = $this->create_order();
		$item  = $this->get_line( $order );

		$this->post_line( $order, $item, '1', '8.32', '1.67', '8.32', '1.00' );
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals( false );
		$item = $this->get_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( '1.00', $this->get_tax( $item, 'total' ), 'Typed tax kept when only totals are calculated' );

		wc_get_order( $order->get_id() )->calculate_totals( true );
		$item = $this->get_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( '1.66', $this->get_tax( $item, 'total' ), 'Tax added on top of £8.32, as before' );
		$this->assertSame( '', $item->get_meta( EnteredLinePrice::META_KEY ), 'Snapshot removed' );
	}

	/**
	 * @testdox Should split a line that the REST API prices from its product, unless the request sets its amounts.
	 *
	 * @testWith [false, "9.99", "1.67"]
	 *           [true, "10.00", "1.67"]
	 *
	 * @param bool   $posts_total Whether the request sets the line's total and subtotal.
	 * @param string $total       Expected order total.
	 * @param string $tax         Expected line tax.
	 */
	public function test_splits_a_line_priced_by_the_rest_api( bool $posts_total, string $total, string $tax ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$line = array(
			'product_id' => $this->product->get_id(),
			'quantity'   => 1,
		);

		if ( $posts_total ) {
			// A price before tax that the request sets is kept, and tax is added on top, as before.
			$line['subtotal'] = '8.33';
			$line['total']    = '8.33';
		}

		$request = new \WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params(
			array(
				'billing'    => array( 'country' => 'GB' ),
				'line_items' => array( $line ),
			)
		);
		$data = rest_do_request( $request )->get_data();
		$item = $this->get_line( wc_get_order( $data['id'] ) );

		$this->assertSame( $total, $data['total'], 'Order total' );
		$this->assertSame( $tax, $this->get_tax( $item, 'total' ), 'Line tax' );
		$this->assertSame( ! $posts_total, $item->meta_exists( EnteredLinePrice::META_KEY ), 'Snapshot' );
	}

	/**
	 * @testdox Should calculate a line as before when its tax class changes.
	 */
	public function test_calculates_a_line_as_before_when_its_tax_class_changes(): void {
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'GB',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => 'Zero',
				'tax_rate_priority' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => 'zero-rate',
			)
		);
		$order = $this->create_order();
		$item  = $this->get_line( $order );
		$item->set_tax_class( 'zero-rate' );
		$item->save();

		wc_get_order( $order->get_id() )->calculate_totals( true );
		$item = $this->get_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( '8.32', $item->get_subtotal(), 'Price before tax kept' );
		$this->assertSame( 0.0, (float) $item->get_subtotal_tax(), 'No tax at the zero rate' );
		$this->assertSame( '', $item->get_meta( EnteredLinePrice::META_KEY ), 'Snapshot removed' );
	}

	/**
	 * @testdox Should keep a price before tax that a filter set when the line was added, instead of splitting the product price.
	 */
	public function test_keeps_a_filtered_price_before_tax(): void {
		add_filter( 'woocommerce_get_price_excluding_tax', fn() => 4.0 );
		$order = wc_create_order();
		$order->set_billing_country( 'GB' );
		$order->save();
		$order->add_product( $this->product, 1, array( 'order' => $order ) );
		remove_all_filters( 'woocommerce_get_price_excluding_tax' );

		wc_get_order( $order->get_id() )->calculate_totals( true );
		$item = $this->get_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( '4.00', wc_format_decimal( $item->get_subtotal(), 2 ), 'Filtered price before tax kept' );
		$this->assertSame( '0.80', $this->get_tax( $item, 'subtotal' ), 'Tax added on top, as before' );
		$this->assertSame( '', $item->get_meta( EnteredLinePrice::META_KEY ), 'Snapshot removed' );
	}

	/**
	 * @testdox Should keep a surcharge that other code added to a line's total.
	 */
	public function test_keeps_a_surcharge_on_the_total(): void {
		$order = $this->create_order();
		$item  = $this->get_line( $order );
		$item->set_total( '10.00' );
		$item->set_taxes(
			array(
				'subtotal' => $item->get_taxes()['subtotal'],
				'total'    => array( $this->get_rate_id( $item ) => '2.00' ),
			)
		);
		$item->save();

		wc_get_order( $order->get_id() )->calculate_totals( true );
		$item = $this->get_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( '10.00', wc_format_decimal( $item->get_total(), 2 ), 'Surcharged total kept' );
		$this->assertSame( '', $item->get_meta( EnteredLinePrice::META_KEY ), 'Snapshot removed' );
	}

	/**
	 * @testdox Should not copy the snapshot onto a refund, or show it in the REST API.
	 */
	public function test_keeps_the_snapshot_internal(): void {
		$order = $this->create_order();
		$item  = $this->get_line( $order );

		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '9.99',
				'line_items' => array(
					$item->get_id() => array(
						'qty'          => 1,
						'refund_total' => $item->get_total(),
						'refund_tax'   => $item->get_taxes()['total'],
					),
				),
			)
		);

		$this->assertFalse( current( $refund->get_items() )->meta_exists( EnteredLinePrice::META_KEY ), 'Refund line has no snapshot' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new \WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() );
		$request->set_param( 'order_item_display_meta', 'true' );
		$keys = wp_list_pluck( rest_do_request( $request )->get_data()['line_items'][0]['meta_data'], 'key' );

		$this->assertNotContains( EnteredLinePrice::META_KEY, $keys, 'REST line has no snapshot' );
	}

	/**
	 * @testdox Should cap a negative fee against a line's new price before tax when splitting raises it, staged: $staged.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $staged Whether the line and totals go through the stage methods instead of the saving ones.
	 */
	public function test_caps_a_negative_fee_against_the_split_price( bool $staged ): void {
		add_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'FR',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'TVA',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);
		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '12.00' ) );
		$order   = wc_create_order();
		$order->set_billing_country( 'GB' );
		$order->save();
		if ( $staged ) {
			$order->stage_product_item( $product, 1, array( 'order' => $order ) );
			$order->stage_totals( true );
		} else {
			$order->add_product( $product, 1, array( 'order' => $order ) );
			$order->calculate_totals( true );
		}
		$order->set_billing_country( 'FR' );

		$fee = new \WC_Order_Item_Fee();
		$fee->set_props(
			array(
				'name'       => 'Discount',
				'tax_status' => 'none',
				'total'      => '-12.00',
			)
		);
		$order->add_item( $fee );
		if ( $staged ) {
			$order->stage_totals( true );
		} else {
			$order->calculate_totals( true );
		}

		$this->assertSame( '10.91', wc_format_decimal( $this->get_line( $order )->get_total(), 2 ), 'Entered price split at 10%' );
		$this->assertSame( '-10.91', wc_format_decimal( current( $order->get_fees() )->get_total(), 2 ), 'Fee capped at the new price before tax' );
	}

	/**
	 * @testdox Should give coupons only their own discount when woocommerce_get_discounted_price changes a line's price.
	 */
	public function test_keeps_a_discounted_price_filter_out_of_coupon_records(): void {
		$coupon = WC_Helper_Coupon::create_coupon(
			'one-off',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '1',
			)
		);
		WC()->customer->set_billing_country( 'GB' );
		WC()->customer->set_shipping_country( 'GB' );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->product->get_id() );
		WC()->cart->apply_coupon( $coupon->get_code() );
		add_filter( 'woocommerce_get_discounted_price', fn( $price ) => $price - 0.5 );

		WC()->cart->calculate_totals();
		$coupon_discount = WC()->cart->get_coupon_discount_amount( $coupon->get_code(), false );
		remove_all_filters( 'woocommerce_get_discounted_price' );
		WC()->cart->empty_cart();
		WC()->cart->remove_coupons();

		$this->assertSame( '1.00', wc_format_decimal( $coupon_discount, 2 ), 'Coupon discount including tax' );
	}

	/**
	 * @testdox Should not split a checkout line whose total a filtered line object changed.
	 */
	public function test_skips_a_checkout_line_whose_total_changed(): void {
		$item = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'product' => $this->product,
				'total'   => '5.00',
			)
		);

		wc_get_container()->get( EnteredLinePrice::class )->record_cart_line(
			$item,
			array(
				'line_subtotal' => 8.33,
				'line_total'    => 8.33,
				'line_tax_data' => array(),
			),
			$this->product
		);

		$this->assertSame( '5.00', wc_format_decimal( $item->get_total(), 2 ), 'Changed total kept' );
		$this->assertSame( '', $item->get_meta( EnteredLinePrice::META_KEY ), 'No snapshot' );
	}

	/**
	 * Ways other code changes a line, for test_calculates_a_changed_line_as_before().
	 *
	 * @return array
	 */
	public function changed_line_provider(): array {
		return array(
			'its product is swapped'                    => array( true ),
			'its snapshot is copied onto other amounts' => array( false ),
		);
	}

	/**
	 * Get the ID of the line's tax rate.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 * @return int
	 */
	private function get_rate_id( WC_Order_Item_Product $item ): int {
		return (int) array_key_first( $item->get_taxes()['subtotal'] );
	}

	/**
	 * Create an order for a GB customer with the product added as on the order screen, and its totals calculated.
	 *
	 * @return WC_Order
	 */
	private function create_order(): WC_Order {
		$order = wc_create_order();
		$order->set_billing_country( 'GB' );
		$order->save();
		$order->add_product( $this->product, 1, array( 'order' => $order ) );
		$order->calculate_totals( true );

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Save a line as the order screen posts it.
	 *
	 * @param WC_Order              $order        Order.
	 * @param WC_Order_Item_Product $item         Line.
	 * @param string                $quantity     Quantity.
	 * @param string                $subtotal     Price before tax, before discounts.
	 * @param string                $subtotal_tax Tax before discounts.
	 * @param string                $total        Price before tax, after discounts.
	 * @param string                $total_tax    Tax after discounts.
	 */
	private function post_line( WC_Order $order, WC_Order_Item_Product $item, string $quantity, string $subtotal, string $subtotal_tax, string $total, string $total_tax ): void {
		$id      = $item->get_id();
		$rate_id = (string) key( $item->get_taxes()['total'] );

		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'        => array( $id ),
				'order_item_qty'       => array( $id => $quantity ),
				'order_item_tax_class' => array( $id => '' ),
				'line_subtotal'        => array( $id => $subtotal ),
				'line_total'           => array( $id => $total ),
				'line_subtotal_tax'    => array( $id => array( $rate_id => $subtotal_tax ) ),
				'line_tax'             => array( $id => array( $rate_id => $total_tax ) ),
			)
		);
	}

	/**
	 * Get an order's only product line.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order_Item_Product
	 */
	private function get_line( WC_Order $order ): WC_Order_Item_Product {
		$items = $order->get_items();

		return current( $items );
	}

	/**
	 * Get a line's tax, as a string with the price decimals.
	 *
	 * @param WC_Order_Item_Product $item  Line.
	 * @param string                $field `subtotal` or `total`.
	 * @return string
	 */
	private function get_tax( WC_Order_Item_Product $item, string $field ): string {
		return wc_format_decimal( array_sum( array_map( 'floatval', $item->get_taxes()[ $field ] ) ), 2 );
	}
}
