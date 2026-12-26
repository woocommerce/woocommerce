<?php
/**
 * Tests for the order items meta box view.
 *
 * @package WooCommerce\Tests\Admin
 */

declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\TaxBasedOn;

/**
 * Tests for the order items meta box view.
 */
class WC_Admin_Meta_Box_Order_Items_View_Test extends WC_Unit_Test_Case {

	/**
	 * @testdox Editable price formatting pads currency decimals without rounding stored amounts.
	 *
	 * @testWith ["3.7", 2, ".", "3.70"]
	 *           ["3.7", 2, ",", "3,70"]
	 *           ["3.7001", 2, ".", "3.7001"]
	 *           ["-3.7", 2, ".", "-3.70"]
	 *           ["0", 2, ".", "0.00"]
	 *           ["", 2, ".", ""]
	 *           ["3", 0, ".", "3"]
	 *           ["3.7", 0, ".", "3.7"]
	 *           ["3.7", 3, ".", "3.700"]
	 *           ["1.0E-5", 6, ".", "0.000010"]
	 *           ["-1.0e-7", 2, ",", "-0,00000010"]
	 *           ["1.234567890123456789e-5", 2, ".", "0.00001234567890123456789"]
	 *           ["1.2300e+0", 2, ".", "1.2300"]
	 *           ["1.234e+2", 2, ".", "123.40"]
	 *           ["1e+3", 0, ".", "1000"]
	 *           [".5e-2", 2, ".", "0.005"]
	 *           ["0e-5", 2, ".", "0.00000"]
	 *           ["1.5e3", 2, ".", "1500.00"]
	 *           [".5e1", 2, ".", "5.00"]
	 *           ["+1.5e1", 2, ",", "+15,00"]
	 *           ["1e1001", 2, ".", "1e1001"]
	 *
	 * @param string $value     Stored amount.
	 * @param int    $decimals  Currency decimals.
	 * @param string $separator Decimal separator.
	 * @param string $expected  Formatted amount.
	 */
	public function test_format_price_for_editing( string $value, int $decimals, string $separator, string $expected ): void {
		update_option( 'woocommerce_price_num_decimals', $decimals );
		update_option( 'woocommerce_price_decimal_sep', $separator );

		$this->assertSame( $expected, WC_Meta_Box_Order_Items::format_price_for_editing( $value ) );
	}

	/**
	 * @testdox A null total from an extension renders an empty price input.
	 */
	public function test_null_filtered_total_renders_empty_input(): void {
		$order   = wc_create_order();
		$item_id = $order->add_product( WC_Helper_Product::create_simple_product(), 1 );
		add_filter( 'woocommerce_order_item_get_total', '__return_null' );

		ob_start();
		include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
		$xpath = $this->get_xpath_for_html( ob_get_clean() );
		$input = $xpath->query( "//input[@name='line_total[$item_id]']" )->item( 0 );
		$this->assertSame( '', $input->getAttribute( 'value' ) );
	}

	/**
	 * @testdox A null localized price leaves the price input empty.
	 */
	public function test_null_localized_price(): void {
		add_filter( 'woocommerce_format_localized_price', '__return_null' );
		$this->assertSame( '', WC_Meta_Box_Order_Items::format_price_for_editing( '17.6' ) );
	}

	/**
	 * @testdox Filtered small numeric amounts render without losing precision.
	 *
	 * @testWith ["0.00001", 6, 2, ".", "0.000010"]
	 *           ["0.0000001", 6, 6, ".", "0.00000010"]
	 *           ["-0.0000001", 6, 2, ",", "-0,00000010"]
	 *
	 * @param string $amount    Stored amount.
	 * @param int    $decimals  Currency decimals.
	 * @param int    $precision Internal rounding precision.
	 * @param string $separator Decimal separator.
	 * @param string $expected  Formatted amount.
	 */
	public function test_editable_prices_expand_filtered_floats( string $amount, int $decimals, int $precision, string $separator, string $expected ): void {
		update_option( 'woocommerce_price_num_decimals', $decimals );
		update_option( 'woocommerce_price_decimal_sep', $separator );
		add_filter( 'woocommerce_internal_rounding_precision', static fn() => $precision );
		$order = wc_create_order();
		$item  = new WC_Order_Item_Product();
		$item->set_name( 'Sample item' );
		$item->set_subtotal( $amount );
		$item->set_total( $amount );
		$order->add_item( $item );
		$order->save();
		$product_item_id = $item->get_id();
		add_filter( 'woocommerce_order_item_get_total', 'floatval' );
		add_filter( 'woocommerce_order_item_get_subtotal', 'floatval' );

		ob_start();
		include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
		$xpath = $this->get_xpath_for_html( ob_get_clean() );

		foreach ( array( 'line_total', 'line_subtotal' ) as $field ) {
			$input = $xpath->query( "//input[@name='{$field}[{$product_item_id}]']" )->item( 0 );
			$this->assertSame( $expected, $input->getAttribute( 'value' ), "$field should expand the filtered float without rounding." );
		}
	}

	/**
	 * @testdox Editable order prices retain currency decimals when internal rounding precision is reduced.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $filter_numeric_values Whether item filters return floats instead of decimal strings.
	 */
	public function test_editable_prices_retain_currency_decimals( bool $filter_numeric_values ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_based_on', TaxBasedOn::BASE );
		update_option( 'woocommerce_price_num_decimals', 2 );
		add_filter( 'woocommerce_internal_rounding_precision', static fn() => 2 );
		$rate_id         = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '21.0000',
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_class'    => '',
			)
		);
		$product         = WC_Helper_Product::create_simple_product(
			true,
			array(
				'price'         => '21.30',
				'regular_price' => '21.30',
			)
		);
		$order           = wc_create_order();
		$product_item_id = $order->add_product( $product, 1 );
		$fee             = new WC_Order_Item_Fee();
		$fee->set_name( 'Fee' );
		$fee->set_amount( '10' );
		$fee->set_total( '10' );
		$order->add_item( $fee );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '10' );
		$order->add_item( $shipping );
		$order->calculate_totals();
		$order->save();
		$fee_id       = $fee->get_id();
		$shipping_id  = $shipping->get_id();
		$product_item = $order->get_item( $product_item_id );
		$stored_total = $product_item->get_total( 'edit' );
		$stored_taxes = $product_item->get_taxes( 'edit' );
		$fee_taxes    = ( new WC_Order_Item_Fee( $fee_id ) )->get_taxes( 'edit' );
		$ship_taxes   = ( new WC_Order_Item_Shipping( $shipping_id ) )->get_taxes( 'edit' );
		$this->assertNotSame( '2.10', $fee_taxes['total'][ $rate_id ], 'The fee tax should be stored without padding.' );
		$this->assertNotSame( '2.10', $ship_taxes['total'][ $rate_id ], 'The shipping tax should be stored without padding.' );
		if ( $filter_numeric_values ) {
			add_filter( 'woocommerce_order_item_get_total', 'floatval' );
			add_filter( 'woocommerce_order_item_get_subtotal', 'floatval' );
		}

		ob_start();
		include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
		$xpath = $this->get_xpath_for_html( ob_get_clean() );

		$fields = array();
		foreach (
			array(
				"line_subtotal[$product_item_id]"        => '17.60',
				"line_total[$product_item_id]"           => '17.60',
				"line_subtotal_tax[$product_item_id][$rate_id]" => '3.70',
				"line_tax[$product_item_id][$rate_id]"   => '3.70',
				"line_total[$fee_id]"                    => '10.00',
				"line_tax[$fee_id][$rate_id]"            => '2.10',
				"shipping_cost[$shipping_id]"            => '10.00',
				"shipping_taxes[$shipping_id][$rate_id]" => '2.10',
			) as $name => $expected
		) {
			$inputs = $xpath->query( "//input[@name='$name']" );
			$this->assertSame( 1, $inputs->length, "Expected the $name input." );
			$fields[ $name ] = $inputs->item( 0 )->getAttribute( 'value' );
			$this->assertSame( $expected, $fields[ $name ], "$name should retain currency decimals." );
		}

		$this->assertSame( $stored_total, $product_item->get_total( 'edit' ), 'Formatting must not change the stored item total.' );
		$this->assertSame( $stored_taxes, $product_item->get_taxes( 'edit' ), 'Formatting must not change stored taxes.' );

		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		parse_str( http_build_query( $fields ), $posted );
		$posted['order_item_id']      = array( $product_item_id, $fee_id );
		$posted['shipping_method_id'] = array( $shipping_id );
		$posted['shipping_method']    = array( $shipping_id => 'flat_rate' );
		wc_save_order_items( $order->get_id(), $posted );

		$saved = new WC_Order_Item_Product( $product_item_id );
		$this->assertSame( $stored_total, $saved->get_total( 'edit' ) );
		$this->assertSame( $stored_total, $saved->get_subtotal( 'edit' ) );
		$this->assertSame( $stored_taxes, $saved->get_taxes( 'edit' ) );
		$saved_fee      = new WC_Order_Item_Fee( $fee_id );
		$saved_shipping = new WC_Order_Item_Shipping( $shipping_id );
		$this->assertSame( '10', $saved_fee->get_total( 'edit' ) );
		$this->assertSame( $fee_taxes, $saved_fee->get_taxes( 'edit' ), 'An unchanged save must not pad the stored fee tax.' );
		$this->assertSame( '10', $saved_shipping->get_total( 'edit' ) );
		$this->assertSame( $ship_taxes, $saved_shipping->get_taxes( 'edit' ), 'An unchanged save must not pad the stored shipping tax.' );
	}

	/**
	 * @testdox Order item totals pass discount and refund amounts to wc_price as negative amounts.
	 */
	public function test_discount_and_refund_totals_pass_negative_amounts_to_wc_price(): void {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'price'         => 100,
				'regular_price' => 100,
			)
		);
		$order   = wc_create_order();
		$item_id = $order->add_product( $product, 1 );
		$order->set_discount_total( 10 );
		$order->set_total( 90 );
		$order->save();

		wc_create_refund(
			array(
				'amount'        => 25,
				'order_id'      => $order->get_id(),
				'line_items'    => array(
					$item_id => array(
						'qty'          => 1,
						'refund_total' => 25,
						'refund_tax'   => array(),
					),
				),
				'restock_items' => false,
			)
		);
		$order = wc_get_order( $order->get_id() );

		$price_filter = static function ( $price_html, $formatted_price, $args, $unformatted_price, $original_price ) {
			return (float) $original_price < 0 ? 'signed-price:' . $original_price . ':' . $unformatted_price : $price_html;
		};
		add_filter( 'wc_price', $price_filter, 10, 5 );

		ob_start();
		include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
		$order_items_html = ob_get_clean();

		$xpath          = $this->get_xpath_for_html( $order_items_html );
		$discount_nodes = $xpath->query( "//td[contains(concat(' ', normalize-space(@class), ' '), ' total ') and normalize-space(.) = 'signed-price:-10:-10']" );
		$refund_nodes   = $xpath->query( "//td[contains(concat(' ', normalize-space(@class), ' '), ' total ') and normalize-space(.) = 'signed-price:-25:-25']" );

		$this->assertNotFalse( $discount_nodes, 'The discount price XPath query should be valid.' );
		$this->assertNotFalse( $refund_nodes, 'The refund price XPath query should be valid.' );
		$this->assertSame( 1, $discount_nodes->length, 'The discount row should pass the discount to the wc_price filter as a negative amount.' );
		$this->assertSame( 2, $refund_nodes->length, 'Both refund total cells should pass the refunded total to the wc_price filter as a negative amount.' );
	}

	/**
	 * @testdox The refund form shows a zero refunded total without a minus sign.
	 */
	public function test_refund_form_renders_zero_refunded_total_without_sign(): void {
		$product = WC_Helper_Product::create_simple_product();
		$order   = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		$order->save();

		ob_start();
		include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
		$order_items_html = ob_get_clean();

		$xpath          = $this->get_xpath_for_html( $order_items_html );
		$refunded_nodes = $xpath->query( "//tr[td[contains(concat(' ', normalize-space(@class), ' '), ' label ') and normalize-space(.) = 'Amount already refunded:']]/td[contains(concat(' ', normalize-space(@class), ' '), ' total ')]" );

		$this->assertNotFalse( $refunded_nodes, 'The refunded total XPath query should be valid.' );
		$this->assertSame( 1, $refunded_nodes->length, 'The refund form should show the amount already refunded.' );
		$this->assertSame( '$0.00', trim( $refunded_nodes->item( 0 )->textContent ), 'A zero refunded total should render without a minus sign.' );
	}

	/**
	 * @testdox The "Paid" totals section is shown for custom paid statuses and can be hidden with a filter.
	 */
	public function test_paid_totals_render_for_custom_paid_status_and_can_be_filtered(): void {
		add_filter(
			'wc_order_statuses',
			static function ( $statuses ) {
				$statuses['wc-ready-for-pickup'] = 'Ready for pickup';
				return $statuses;
			}
		);
		add_filter(
			'woocommerce_order_is_paid_statuses',
			static function ( $statuses ) {
				$statuses[] = 'ready-for-pickup';
				return $statuses;
			}
		);

		$order = wc_create_order();
		$order->set_status( 'ready-for-pickup' );
		$order->set_date_paid( time() );
		$order->save();

		$render_order_items = function () use ( $order ): string {
			ob_start();
			include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
			return (string) ob_get_clean();
		};

		$this->assertStringContainsString( 'Paid:', $render_order_items(), 'The "Paid" totals section should show for a custom paid status.' );

		add_filter( 'woocommerce_admin_order_should_render_paid_totals', '__return_false' );

		$this->assertStringNotContainsString( 'Paid:', $render_order_items(), 'The filter should be able to hide the "Paid" totals section.' );
	}

	/**
	 * @testdox The refund quantity input's max excludes units that were already refunded.
	 */
	public function test_refund_quantity_max_excludes_refunded_units(): void {
		$order   = wc_create_order();
		$item_id = $order->add_product( WC_Helper_Product::create_simple_product(), 3 );
		$order->calculate_totals();
		$order->save();

		wc_create_refund(
			array(
				'amount'     => 10,
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$item_id => array(
						'qty'          => 1,
						'refund_total' => 10,
					),
				),
			)
		);
		$order = wc_get_order( $order->get_id() );

		ob_start();
		include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
		$order_items_html = ob_get_clean();

		$qty_inputs = $this->get_xpath_for_html( $order_items_html )->query( "//input[@name='refund_order_item_qty[{$item_id}]']" );

		$this->assertSame( 1, $qty_inputs->length, 'The line item should have one refund quantity input.' );
		$this->assertSame( '2', $qty_inputs->item( 0 )->getAttribute( 'max' ), 'The max should be the 3 ordered units less the 1 already refunded.' );
	}

	/**
	 * @testdox The refund quantity input's max keeps fractional remainders when stock amounts allow decimals.
	 */
	public function test_refund_quantity_max_keeps_fractional_remainder(): void {
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		try {
			$order   = wc_create_order();
			$item_id = $order->add_product( WC_Helper_Product::create_simple_product(), 2.3 );
			$order->calculate_totals();
			$order->save();

			wc_create_refund(
				array(
					'amount'     => 1,
					'order_id'   => $order->get_id(),
					'line_items' => array(
						$item_id => array(
							'qty'          => 0.1,
							'refund_total' => 1,
						),
					),
				)
			);
			$order = wc_get_order( $order->get_id() );

			ob_start();
			include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
			$order_items_html = ob_get_clean();
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
		}

		$qty_inputs = $this->get_xpath_for_html( $order_items_html )->query( "//input[@name='refund_order_item_qty[{$item_id}]']" );

		$this->assertSame( 1, $qty_inputs->length, 'The line item should have one refund quantity input.' );
		$this->assertSame( '2.2', $qty_inputs->item( 0 )->getAttribute( 'max' ), 'The max should be the 2.3 ordered units less the 0.1 already refunded.' );
	}

	/**
	 * @testdox Refund quantity inputs flag only the lines that refunding can return to stock.
	 */
	public function test_refund_quantity_inputs_flag_restockable_lines(): void {
		update_option( 'woocommerce_manage_stock', 'yes' );

		$reduced_product   = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);
		$unmanaged_product = WC_Helper_Product::create_simple_product( true, array( 'manage_stock' => false ) );
		$order             = wc_create_order();
		$reduced_item_id   = $order->add_product( $reduced_product, 2 );
		$unmanaged_item_id = $order->add_product( $unmanaged_product, 1 );
		$order->calculate_totals();
		$order->save();
		wc_reduce_stock_levels( $order );

		// Added after stock was reduced, so this line holds no stock to give back.
		$not_reduced_item_id = $order->add_product( $reduced_product, 1 );
		$order->save();
		$order = wc_get_order( $order->get_id() );

		ob_start();
		include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
		$order_items_html = ob_get_clean();

		$xpath = $this->get_xpath_for_html( $order_items_html );

		foreach (
			array(
				$reduced_item_id     => 'yes',
				$unmanaged_item_id   => 'no',
				$not_reduced_item_id => 'no',
			) as $item_id => $expected
		) {
			$inputs = $xpath->query( "//input[@name='refund_order_item_qty[{$item_id}]']" );
			$this->assertSame( 1, $inputs->length, "Line {$item_id} should render a refund quantity input." );
			$this->assertSame( $expected, $inputs->item( 0 )->getAttribute( 'data-can-restock' ), "Line {$item_id} should flag whether it can be restocked." );
		}

		$checkbox = $xpath->query( "//input[@id='restock_refunded_items']" )->item( 0 );
		$this->assertNotNull( $checkbox, 'The refund panel should render the restock checkbox.' );
		$this->assertSame( 'restock_refunded_items_description', $checkbox->getAttribute( 'aria-describedby' ), 'The restock checkbox should point to its help text.' );
		$this->assertSame( 1, $xpath->query( "//*[@id='restock_refunded_items_description']" )->length, 'The restock help text element should exist.' );
	}

	/**
	 * Parses an HTML fragment and returns an XPath object for it.
	 *
	 * @param string $html The HTML fragment.
	 * @return DOMXPath
	 */
	private function get_xpath_for_html( string $html ): DOMXPath {
		$document       = new DOMDocument();
		$previous_state = libxml_use_internal_errors( true );
		$loaded         = $document->loadHTML( '<!DOCTYPE html><html><body>' . $html . '</body></html>' );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_state );

		$this->assertTrue( $loaded, 'The order items output should be valid enough for DOM parsing.' );

		return new DOMXPath( $document );
	}
}
