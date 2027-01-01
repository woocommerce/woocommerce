<?php
/**
 * Class WC_Tests_Report_Taxes_By_Date file.
 *
 * @package WooCommerce\Tests\Admin\Reports
 */

declare(strict_types=1);

/**
 * Tests for the WC_Report_Taxes_By_Date class.
 */
class WC_Tests_Report_Taxes_By_Date extends WC_Unit_Test_Case {

	/**
	 * Load the necessary files including the mock subclass.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		include_once WC_Unit_Tests_Bootstrap::instance()->plugin_dir . '/includes/admin/reports/class-wc-admin-report.php';
		include_once WC_Unit_Tests_Bootstrap::instance()->plugin_dir . '/includes/admin/reports/class-wc-report-taxes-by-date.php';

		// Mock must be included after the parent class is loaded so the class declaration succeeds.
		include_once __DIR__ . '/class-wc-report-taxes-by-date-mock.php';
	}

	/**
	 * @testdox Renders partial refund rows on dates without orders in chronological order.
	 */
	public function test_output_report_with_partial_refund_on_uninitialized_date(): void {
		$report                = new WC_Report_Taxes_By_Date_Mock();
		$report->chart_groupby = 'day';

		// Call 0: $tax_rows_orders — orders on 2026-09-01 and 2026-09-03.
		$order_row_sep1 = (object) array(
			'post_date'           => '2026-09-01 10:00:00',
			'total_orders'        => 1,
			'tax_amount'          => 10.0,
			'shipping_tax_amount' => 2.0,
			'total_sales'         => 100.0,
			'total_shipping'      => 10.0,
		);
		$order_row_sep3 = (object) array(
			'post_date'           => '2026-09-03 10:00:00',
			'total_orders'        => 1,
			'tax_amount'          => 20.0,
			'shipping_tax_amount' => 0.0,
			'total_sales'         => 200.0,
			'total_shipping'      => 0.0,
		);

		// Call 1: $tax_rows_full_refunds — none.
		$full_refunds = array();

		// Call 2: $tax_rows_partial_refunds — partial refund on 2026-09-02 (between the two orders).
		$partial_refund_row = (object) array(
			'post_date'           => '2026-09-02 12:00:00',
			'total_orders'        => 0,
			'tax_amount'          => -5.0,
			'shipping_tax_amount' => 0.0,
			'total_sales'         => -50.0,
			'total_shipping'      => 0.0,
		);

		$report->mock_query_results = array(
			array( $order_row_sep1, $order_row_sep3 ),
			$full_refunds,
			array( $partial_refund_row ),
		);

		ob_start();
		$report->output_report();
		$output = (string) ob_get_clean();

		// Report must produce HTML output without fatal errors.
		$this->assertNotEmpty( $output );
		$this->assertStringContainsString( '<table class="widefat">', $output );

		$date_format = get_option( 'date_format' );
		$sep1        = date_i18n( $date_format, strtotime( '2026-09-01' ) );
		$sep2        = date_i18n( $date_format, strtotime( '2026-09-02' ) );
		$sep3        = date_i18n( $date_format, strtotime( '2026-09-03' ) );

		$pos_sep1 = strpos( $output, $sep1 );
		$pos_sep2 = strpos( $output, $sep2 );
		$pos_sep3 = strpos( $output, $sep3 );

		$this->assertNotFalse( $pos_sep1 );
		$this->assertNotFalse( $pos_sep2 );
		$this->assertNotFalse( $pos_sep3 );
		$this->assertLessThan( $pos_sep2, $pos_sep1 );
		$this->assertLessThan( $pos_sep3, $pos_sep2 );

		// Refund tax amount (-5) must appear, confirming the refund row was processed.
		$this->assertStringContainsString( wc_price( -5.0 ), $output );
	}

	/**
	 * @testdox Adds a partial refund to an existing order row when both occur on the same date.
	 */
	public function test_output_report_merges_partial_refund_on_same_date_as_order(): void {
		$report                = new WC_Report_Taxes_By_Date_Mock();
		$report->chart_groupby = 'day';

		$order_row = (object) array(
			'post_date'           => '2026-09-01 10:00:00',
			'total_orders'        => 1,
			'tax_amount'          => 10.0,
			'shipping_tax_amount' => 2.0,
			'total_sales'         => 100.0,
			'total_shipping'      => 10.0,
		);

		$partial_refund_row = (object) array(
			'post_date'           => '2026-09-01 14:00:00',
			'total_orders'        => 0,
			'tax_amount'          => -3.0,
			'shipping_tax_amount' => -1.0,
			'total_sales'         => -20.0,
			'total_shipping'      => -5.0,
		);

		$report->mock_query_results = array(
			array( $order_row ),
			array(),
			array( $partial_refund_row ),
		);

		ob_start();
		$report->output_report();
		$output = (string) ob_get_clean();

		$sep1 = date_i18n( get_option( 'date_format' ), strtotime( '2026-09-01' ) );
		$this->assertSame( 1, substr_count( $output, $sep1 ) );

		// Combined: total_sales=80, total_shipping=5 => gross=75; total_tax=8; net_profit=67.
		$this->assertStringContainsString( wc_price( 75.0 ), $output );
		$this->assertStringContainsString( wc_price( 5.0 ), $output );
		$this->assertStringContainsString( wc_price( 8.0 ), $output );
		$this->assertStringContainsString( wc_price( 67.0 ), $output );
	}

	/**
	 * @testdox Groups orders and partial refunds by month when chart_groupby is month.
	 */
	public function test_output_report_groups_by_month(): void {
		$report                = new WC_Report_Taxes_By_Date_Mock();
		$report->chart_groupby = 'month';

		$order_sep = (object) array(
			'post_date'           => '2026-09-01 10:00:00',
			'total_orders'        => 1,
			'tax_amount'          => 10.0,
			'shipping_tax_amount' => 0.0,
			'total_sales'         => 100.0,
			'total_shipping'      => 0.0,
		);
		$order_nov = (object) array(
			'post_date'           => '2026-11-05 10:00:00',
			'total_orders'        => 1,
			'tax_amount'          => 20.0,
			'shipping_tax_amount' => 0.0,
			'total_sales'         => 200.0,
			'total_shipping'      => 0.0,
		);

		$partial_refund_sep = (object) array(
			'post_date'           => '2026-09-25 12:00:00',
			'total_orders'        => 0,
			'tax_amount'          => -2.0,
			'shipping_tax_amount' => 0.0,
			'total_sales'         => -20.0,
			'total_shipping'      => 0.0,
		);
		$partial_refund_oct = (object) array(
			'post_date'           => '2026-10-15 12:00:00',
			'total_orders'        => 0,
			'tax_amount'          => -5.0,
			'shipping_tax_amount' => 0.0,
			'total_sales'         => -50.0,
			'total_shipping'      => 0.0,
		);

		$report->mock_query_results = array(
			array( $order_sep, $order_nov ),
			array(),
			array( $partial_refund_sep, $partial_refund_oct ),
		);

		ob_start();
		$report->get_main_chart();
		$output = (string) ob_get_clean();

		$sep = date_i18n( 'F', strtotime( '20260901' ) );
		$oct = date_i18n( 'F', strtotime( '20261001' ) );
		$nov = date_i18n( 'F', strtotime( '20261101' ) );

		// Same-month order and partial refund must merge into a single row.
		$this->assertSame( 1, substr_count( $output, $sep ) );

		$pos_sep = strpos( $output, $sep );
		$pos_oct = strpos( $output, $oct );
		$pos_nov = strpos( $output, $nov );

		$this->assertNotFalse( $pos_sep );
		$this->assertNotFalse( $pos_oct );
		$this->assertNotFalse( $pos_nov );
		$this->assertLessThan( $pos_oct, $pos_sep );
		$this->assertLessThan( $pos_nov, $pos_oct );

		// Merged September tax (10 - 2 = 8) and October refund tax (-5).
		$this->assertStringContainsString( wc_price( 8.0 ), $output );
		$this->assertStringContainsString( wc_price( -5.0 ), $output );
	}

	/**
	 * @testdox Subtracts parent order totals for full refunds on dates without orders.
	 */
	public function test_output_report_with_full_refund(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_cart_tax( '8.00' );
		$order->set_shipping_tax( '2.00' );
		$order->set_shipping_total( '15.00' );
		$order->set_total( '100.00' );
		$order->save();

		try {
			$report                = new WC_Report_Taxes_By_Date_Mock();
			$report->chart_groupby = 'day';

			$order_row = (object) array(
				'post_date'           => '2026-09-01 10:00:00',
				'total_orders'        => 1,
				'tax_amount'          => 10.0,
				'shipping_tax_amount' => 2.0,
				'total_sales'         => 100.0,
				'total_shipping'      => 10.0,
			);

			$full_refund_row = (object) array(
				'post_date'   => '2026-09-04 10:00:00',
				'post_parent' => $order->get_id(),
			);

			$report->mock_query_results = array(
				array( $order_row ),
				array( $full_refund_row ),
				array(),
			);

			ob_start();
			$report->output_report();
			$output = (string) ob_get_clean();
		} finally {
			WC_Helper_Order::delete_order( $order->get_id() );
		}

		$date_format = get_option( 'date_format' );
		$this->assertStringContainsString( date_i18n( $date_format, strtotime( '2026-09-01' ) ), $output );
		$this->assertStringContainsString( date_i18n( $date_format, strtotime( '2026-09-04' ) ), $output );

		// Negated parent order: total_sales=-100, total_shipping=-15 => gross=-85; total_tax=-10; net_profit=-75.
		$this->assertStringContainsString( wc_price( -85.0 ), $output );
		$this->assertStringContainsString( wc_price( -15.0 ), $output );
		$this->assertStringContainsString( wc_price( -10.0 ), $output );
		$this->assertStringContainsString( wc_price( -75.0 ), $output );
	}
}
