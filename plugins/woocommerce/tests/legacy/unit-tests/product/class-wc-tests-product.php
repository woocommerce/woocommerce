<?php
/**
 * Unit tests for the base product class.
 *
 * @package WooCommerce\Tests\Product
 */

/**
 * Tests for Product class.
 * @package WooCommerce\Tests\Product
 * @since 2.3
 */
class WC_Tests_Product extends WC_Unit_Test_Case {

	/**
	 * @var WC_Product
	 */
	protected $product;

	/**
	 * Runs before every test.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->product = new WC_Product();
		$this->product->save();
	}


	/**
	 * @testdox Parent sync is scheduled on save, and on delete only when the product has an ID.
	 *
	 * @testWith ["save", false, true]
	 *           ["delete", true, true]
	 *           ["delete", false, false]
	 *
	 * @param string $operation   Method to call, "save" or "delete".
	 * @param bool   $has_id      Whether the product already has an ID.
	 * @param bool   $expect_sync Whether the operation should schedule a parent sync.
	 */
	public function test_deferred_sync_on_save_and_delete( $operation, $has_id, $expect_sync ) {
		$defer_sync_invoked = false;

		$defer_product_callback = function () use ( &$defer_sync_invoked ) {
			$defer_sync_invoked = true;
		};

		$product = $this->getMockBuilder( WC_Product::class )
						->setMethods( array( 'maybe_defer_product_sync' ) )
						->getMock();

		$product->method( 'maybe_defer_product_sync' )
				->will( $this->returnCallback( $defer_product_callback ) );

		if ( $has_id ) {
			$product->set_id( $this->product->get_id() );
		}

		$product->$operation();

		$this->assertSame( $expect_sync, $defer_sync_invoked, 'Parent sync should run for save, and for delete only when the product has an ID.' );
	}

	/**
	 * @testdox Test that stock status is set to the proper value when saving, if the product manages stock levels.
	 *
	 * @testWith [5, 4, true, "instock"]
	 *           [5, 4, false, "instock"]
	 *           [4, 4, true, "onbackorder"]
	 *           [4, 4, false, "outofstock"]
	 *           [3, 4, true, "onbackorder"]
	 *           [3, 4, false, "outofstock"]
	 *
	 * @param int    $stock_quantity Current stock quantity for the product.
	 * @param int    $notify_no_stock_amount Value for the woocommerce_notify_no_stock_amount option.
	 * @param bool   $accepts_backorders Whether the product accepts backorders or not.
	 * @param string $expected_stock_status The expected stock status of the product after being saved.
	 */
	public function test_stock_status_on_save_when_managing_stock( $stock_quantity, $notify_no_stock_amount, $accepts_backorders, $expected_stock_status ) {
		update_option( 'woocommerce_notify_no_stock_amount', $notify_no_stock_amount );
		$this->product->set_backorders( $accepts_backorders ? 'yes' : 'no' );
		$this->product->set_manage_stock( 'yes' );
		$this->product->set_stock_status( '' );
		$this->product->set_stock_quantity( $stock_quantity );
		$this->product->save();

		$this->assertEquals( $expected_stock_status, $this->product->get_stock_status() );
	}

	/**
	 * @testdox Changing the global out-of-stock threshold schedules a resync that updates existing products without a manual save.
	 */
	public function test_stock_status_resync_after_threshold_change() {
		update_option( 'woocommerce_manage_stock', 'yes' );
		update_option( 'woocommerce_notify_no_stock_amount', 0 );
		$this->product->set_manage_stock( 'yes' );
		$this->product->set_backorders( 'no' );
		$this->product->set_stock_quantity( 5 );
		$this->product->save();
		$this->assertEquals( 'instock', $this->product->get_stock_status() );

		update_option( 'woocommerce_notify_no_stock_amount', 5 );

		$this->assertNotFalse(
			as_next_scheduled_action( 'woocommerce_resync_stock_status_after_threshold_change', null, 'woocommerce-stock-threshold' ),
			'Threshold change should schedule an async stock status resync.'
		);

		wc_resync_stock_status_after_threshold_change( array( $this->product->get_id() ) );
		$this->assertEquals( 'outofstock', wc_get_product( $this->product->get_id() )->get_stock_status() );

		update_option( 'woocommerce_notify_no_stock_amount', 0 );
		wc_resync_stock_status_after_threshold_change( array( $this->product->get_id() ) );
		$this->assertEquals( 'instock', wc_get_product( $this->product->get_id() )->get_stock_status() );
	}
}
