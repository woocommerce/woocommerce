<?php
/**
 * Tests for the order items meta box view.
 *
 * @package WooCommerce\Tests\Admin
 */

declare( strict_types = 1 );

/**
 * Tests for the order items meta box view.
 */
class WC_Admin_Meta_Box_Order_Items_View_Test extends WC_Unit_Test_Case {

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
	 * @testdox Refund inputs expose PHP-rounded amounts and previous refunds without changing edit inputs.
	 */
	public function test_refund_inputs_expose_rounded_totals_and_refunded_amounts(): void {
		$original_tax_enabled = get_option( 'woocommerce_calc_taxes' );
		$original_rounding    = get_option( 'woocommerce_tax_round_at_subtotal' );
		$original_prices      = get_option( 'woocommerce_prices_include_tax' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'no' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );

		try {
			$order   = wc_create_order();
			$item_id = $order->add_product( WC_Helper_Product::create_simple_product(), 2 );
			$item    = $order->get_item( $item_id );
			$item->set_total( '12.26' );
			$item->set_subtotal( '12.26' );
			$item->set_taxes(
				array(
					'total'    => array( 1 => '2.452' ),
					'subtotal' => array( 1 => '2.452' ),
				)
			);
			$item->save();
			$tax = new WC_Order_Item_Tax();
			$tax->set_rate_id( 1 );
			$tax->set_tax_total( '2.45' );
			$order->add_item( $tax );
			$order->set_total( '14.71' );
			$order->save();

			$refund = wc_create_refund(
				array(
					'amount'     => 7.36,
					'order_id'   => $order->get_id(),
					'line_items' => array(
						$item_id => array(
							'qty'          => 1,
							'refund_total' => 6.13,
							'refund_tax'   => array( 1 => 1.23 ),
						),
					),
				)
			);
			$this->assertInstanceOf( WC_Order_Refund::class, $refund, 'The first refund should succeed.' );
			$order = wc_get_order( $order->get_id() );

			ob_start();
			include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
			$xpath = $this->get_xpath_for_html( ob_get_clean() );

			$total_input = $xpath->query( "//input[@name='refund_line_total[{$item_id}]']" )->item( 0 );
			$tax_input   = $xpath->query( "//input[@name='refund_line_tax[{$item_id}][1]']" )->item( 0 );
			$edit_input  = $xpath->query( "//input[@name='line_tax[{$item_id}][1]']" )->item( 0 );
			$this->assertSame( '12.26', $total_input->getAttribute( 'data-total' ), 'The original line total should be available.' );
			$this->assertSame( '6.13', $total_input->getAttribute( 'data-refunded' ), 'The refunded line total should be positive.' );
			$this->assertSame( '2.45', $tax_input->getAttribute( 'data-total' ), 'Refund taxes should use PHP tax rounding.' );
			$this->assertSame( '1.23', $tax_input->getAttribute( 'data-refunded' ), 'The refunded tax should be positive.' );
			$this->assertSame( '2.452', $edit_input->getAttribute( 'data-total_tax' ), 'Editing should retain the unrounded tax.' );

			$final_refund = wc_create_refund(
				array(
					'amount'     => 7.35,
					'order_id'   => $order->get_id(),
					'line_items' => array(
						$item_id => array(
							'qty'          => 1,
							'refund_total' => 6.13,
							'refund_tax'   => array( 1 => 1.22 ),
						),
					),
				)
			);
			$this->assertInstanceOf( WC_Order_Refund::class, $final_refund, 'The final refund should succeed with the remaining tax.' );
			$order = wc_get_order( $order->get_id() );
			$this->assertEquals( 14.71, $order->get_total_refunded(), 'The two refunds should exactly match the amount paid.' );
			$this->assertEquals( 2.45, $order->get_tax_refunded_for_item( $item_id, 1 ), 'The refunded tax should match the rounded original tax.' );
		} finally {
			update_option( 'woocommerce_calc_taxes', $original_tax_enabled );
			update_option( 'woocommerce_tax_round_at_subtotal', $original_rounding );
			update_option( 'woocommerce_prices_include_tax', $original_prices );
		}
	}

	/**
	 * @testdox Refund taxes honor PHP tax filters and retain raw precision for subtotal rounding.
	 */
	public function test_refund_inputs_preserve_tax_filters_and_subtotal_rounding(): void {
		$original_tax_enabled = get_option( 'woocommerce_calc_taxes' );
		$original_rounding    = get_option( 'woocommerce_tax_round_at_subtotal' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$tax_filter = static function ( $tax ) {
			return $tax > 0 ? 1.21 : $tax;
		};
		add_filter( 'wc_round_tax_total', $tax_filter );

		try {
			$order   = wc_create_order();
			$item_id = $order->add_product( WC_Helper_Product::create_simple_product(), 1 );
			$item    = $order->get_item( $item_id );
			$item->set_total( '6.125' );
			$item->set_subtotal( '6.125' );
			$item->set_taxes(
				array(
					'total'    => array( 1 => '1.225' ),
					'subtotal' => array( 1 => '1.225' ),
				)
			);
			$item->save();
			$tax = new WC_Order_Item_Tax();
			$tax->set_rate_id( 1 );
			$order->add_item( $tax );
			$order->save();
			$order = wc_get_order( $order->get_id() );

			$expected_taxes = array(
				'no'  => '1.21',
				'yes' => '1.225',
			);
			foreach ( $expected_taxes as $rounding => $expected_tax ) {
				update_option( 'woocommerce_tax_round_at_subtotal', $rounding );
				ob_start();
				include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
				$xpath = $this->get_xpath_for_html( ob_get_clean() );

				$tax_input   = $xpath->query( "//input[@name='refund_line_tax[{$item_id}][1]']" )->item( 0 );
				$total_input = $xpath->query( "//input[@name='refund_line_total[{$item_id}]']" )->item( 0 );
				$this->assertSame( $expected_tax, $tax_input->getAttribute( 'data-total' ), 'Only per-line rounding should use the filtered tax.' );
				$this->assertSame( 'no' === $rounding ? '6.13' : '6.125', $total_input->getAttribute( 'data-total' ), 'Subtotal rounding should retain the original precision.' );
			}
		} finally {
			remove_filter( 'wc_round_tax_total', $tax_filter );
			update_option( 'woocommerce_calc_taxes', $original_tax_enabled );
			update_option( 'woocommerce_tax_round_at_subtotal', $original_rounding );
		}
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
