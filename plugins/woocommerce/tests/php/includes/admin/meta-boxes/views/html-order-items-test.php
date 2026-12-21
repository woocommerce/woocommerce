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
	 * @testdox The refund amount passes what is left on the lines only for an order whose total may be rounded at the store's precision.
	 * @testWith ["USD", 10, "9.90", "10.00"]
	 *           ["USD", 9.9, "9.90", "9.90"]
	 *           ["USD", 15, null, null]
	 *           ["JPY", 10, null, null]
	 *
	 * @param string      $currency           Order currency, on a JPY store with 0 decimals.
	 * @param float       $total              Stored order total for $9.00 plus $0.90 tax.
	 * @param string|null $expected_lines     Expected data-lines_left, or null when it should be left out.
	 * @param string|null $expected_remaining Expected data-remaining, or null when it should be left out.
	 */
	public function test_refund_amount_passes_lines_left_for_store_precision_totals( string $currency, float $total, ?string $expected_lines, ?string $expected_remaining ): void {
		update_option( 'woocommerce_currency', 'JPY' );
		update_option( 'woocommerce_price_num_decimals', 0 );

		$order = wc_create_order();
		$order->set_currency( $currency );
		$item = new WC_Order_Item_Product();
		$item->set_product( WC_Helper_Product::create_simple_product() );
		$item->set_quantity( 1 );
		$item->set_total( 9 );
		$item->set_subtotal( 9 );
		$item->set_taxes(
			array(
				'total'    => array( 1 => 0.9 ),
				'subtotal' => array( 1 => 0.9 ),
			)
		);
		$order->add_item( $item );
		$order->set_total( $total );
		$order->save();

		ob_start();
		include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
		$order_items_html = ob_get_clean();

		$amount = $this->get_xpath_for_html( $order_items_html )->query( "//input[@id='refund_amount']" )->item( 0 );

		$this->assertNotNull( $amount, 'The refund panel should render the refund amount input.' );
		$this->assertSame( $expected_lines, $amount->hasAttribute( 'data-lines_left' ) ? $amount->getAttribute( 'data-lines_left' ) : null, 'data-lines_left should hold what is left on the lines.' );
		$this->assertSame( $expected_remaining, $amount->hasAttribute( 'data-remaining' ) ? $amount->getAttribute( 'data-remaining' ) : null, 'data-remaining should hold what is left of the total.' );
	}

	/**
	 * @testdox A line's refund inputs carry what was refunded at the order currency's precision.
	 * @testWith ["USD", "4.5", "0.45"]
	 *           ["JPY", "5", "0"]
	 *
	 * @param string $currency       Order currency, on a JPY store with 0 decimals.
	 * @param string $expected_total Expected data-refunded_total after refunding 4.50 + 0.45 tax.
	 * @param string $expected_tax   Expected data-refunded_tax.
	 */
	public function test_refund_inputs_carry_refunded_amounts_at_order_precision( string $currency, string $expected_total, string $expected_tax ): void {
		update_option( 'woocommerce_currency', 'JPY' );
		update_option( 'woocommerce_price_num_decimals', 0 );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$rate_id = WC_Tax::_insert_tax_rate( array( 'tax_rate' => '10' ) );

		$order = wc_create_order();
		$order->set_currency( $currency );
		$item = new WC_Order_Item_Product();
		$item->set_product( WC_Helper_Product::create_simple_product() );
		$item->set_quantity( 2 );
		$item->set_total( 9 );
		$item->set_subtotal( 9 );
		$item->set_taxes(
			array(
				'total'    => array( $rate_id => 0.9 ),
				'subtotal' => array( $rate_id => 0.9 ),
			)
		);
		$order->add_item( $item );
		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_rate( $rate_id );
		$order->add_item( $tax_item );
		$order->set_total( 9.9 );
		$order->save();

		wc_create_refund(
			array(
				'amount'     => 4.95,
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$item->get_id() => array(
						'qty'          => 1,
						'refund_total' => 4.5,
						'refund_tax'   => array( $rate_id => 0.45 ),
					),
				),
			)
		);
		$order = wc_get_order( $order->get_id() );

		ob_start();
		include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
		$xpath = $this->get_xpath_for_html( (string) ob_get_clean() );

		$total_input = $xpath->query( "//input[@name='refund_line_total[{$item->get_id()}]']" )->item( 0 );
		$tax_input   = $xpath->query( "//input[@name='refund_line_tax[{$item->get_id()}][{$rate_id}]']" )->item( 0 );

		$this->assertNotNull( $total_input, 'The line should render a refund total input.' );
		$this->assertNotNull( $tax_input, 'The line should render a refund tax input.' );
		$this->assertSame( $expected_total, $total_input->getAttribute( 'data-refunded_total' ), 'The refunded total should keep the order currency\'s decimals.' );
		$this->assertSame( $expected_tax, $tax_input->getAttribute( 'data-refunded_tax' ), 'The refunded tax should keep the order currency\'s decimals.' );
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
