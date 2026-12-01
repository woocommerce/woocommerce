<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Orders;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Internal\Admin\Orders\CancelledOrderStockValidator;
use Automattic\WooCommerce\Internal\Admin\Orders\ListTable;
use WC_Helper_Product;
use WC_Order;
use WC_Product;
use WC_Unit_Test_Case;

/**
 * Tests for cancelled order completion stock checks.
 */
class CancelledOrderStockValidatorTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var CancelledOrderStockValidator
	 */
	private $sut;

	/**
	 * Admin errors queued before the test.
	 *
	 * @var array
	 */
	private $previous_errors;

	/**
	 * Set up the stock validator.
	 */
	public function setUp(): void {
		parent::setUp();
		update_option( 'woocommerce_manage_stock', 'yes' );
		$this->sut = new CancelledOrderStockValidator();
		$errors    = new \ReflectionProperty( \WC_Admin_Meta_Boxes::class, 'meta_box_errors' );
		$errors->setAccessible( true );
		$this->previous_errors = $errors->getValue();
	}

	/**
	 * Restore the admin error queue.
	 */
	public function tearDown(): void {
		$errors = new \ReflectionProperty( \WC_Admin_Meta_Boxes::class, 'meta_box_errors' );
		$errors->setAccessible( true );
		$errors->setValue( null, $this->previous_errors );
		parent::tearDown();
	}

	/**
	 * Create a stock-managed product.
	 *
	 * @param int $stock Stock quantity.
	 * @return WC_Product
	 */
	private function create_product( int $stock ): WC_Product {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock );
		$product->save();
		return $product;
	}

	/**
	 * Create a cancelled order without reducing stock.
	 *
	 * @param WC_Product $product  Ordered product.
	 * @param int        $quantity Ordered quantity.
	 * @return WC_Order
	 */
	private function create_order( WC_Product $product, int $quantity = 1 ): WC_Order {
		$order = wc_create_order();
		$order->add_product( $product, $quantity );
		$order->set_status( OrderStatus::CANCELLED );
		$order->save();
		return $order;
	}

	/**
	 * @testdox A mixed-stock cancelled order identifies the unavailable item without changing any stock.
	 */
	public function test_mixed_stock_order(): void {
		$unavailable = $this->create_product( 0 );
		$unavailable->set_name( 'Unavailable shirt' );
		$unavailable->set_sku( 'SHIRT-OUT' );
		$unavailable->save();
		$available = $this->create_product( 5 );
		$order     = $this->create_order( $unavailable );
		$item_id   = array_key_first( $order->get_items() );
		$order->add_product( $available, 2 );
		$order->save();

		$errors = $this->sut->get_item_errors( $order );

		$this->assertCount( 1, $errors, 'Only the unavailable item should be flagged.' );
		$this->assertArrayHasKey( $item_id, $errors );
		$this->assertStringContainsString( 'Unavailable shirt', $errors[ $item_id ] );
		$this->assertStringContainsString( 'SHIRT-OUT', $errors[ $item_id ] );
		$this->assertStringContainsString( 'Remove this item', $errors[ $item_id ] );
		$this->assertFalse( $this->sut->validate_status_change( $order, 'wc-' . OrderStatus::COMPLETED ) );
		$this->assertSame( OrderStatus::CANCELLED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertEquals( 5, wc_get_product( $available->get_id() )->get_stock_quantity() );
		$this->assertEquals( 0, wc_get_product( $unavailable->get_id() )->get_stock_quantity() );
	}

	/**
	 * @testdox Insufficient stock reports required and available quantities, including duplicate lines.
	 */
	public function test_duplicate_lines_share_stock(): void {
		$product = $this->create_product( 3 );
		$order   = $this->create_order( $product, 2 );
		$order->add_product( $product, 2 );
		$order->save();

		$errors = $this->sut->get_item_errors( $order );

		$this->assertCount( 2, $errors, 'Both lines draw from the same stock.' );
		foreach ( $errors as $error ) {
			$this->assertStringContainsString( 'required: 4', $error );
			$this->assertStringContainsString( 'available: 3', $error );
		}
	}

	/**
	 * @testdox Restocking or removing an unavailable item allows the merchant to retry.
	 */
	public function test_retry_after_stock_or_item_changes(): void {
		$product = $this->create_product( 0 );
		$order   = $this->create_order( $product );
		$this->assertFalse( $this->sut->validate_status_change( $order, OrderStatus::COMPLETED ) );

		wc_update_product_stock( $product, 2 );
		$this->assertTrue( $this->sut->validate_status_change( wc_get_order( $order->get_id() ), OrderStatus::COMPLETED ), 'Retry must use current stock.' );

		wc_update_product_stock( $product, 0, 'set' );
		$order->remove_item( array_key_first( $order->get_items() ) );
		$order->save();
		$this->assertTrue( $this->sut->validate_status_change( $order, OrderStatus::COMPLETED ), 'Removing the item resolves the error.' );
	}

	/**
	 * @testdox Products allowing backorders do not block completion.
	 */
	public function test_backorders_allowed(): void {
		$product = $this->create_product( 0 );
		$product->set_backorders( 'yes' );
		$product->save();
		$order = $this->create_order( $product, 2 );

		$this->assertTrue( $this->sut->validate_status_change( $order, OrderStatus::COMPLETED ) );
		$this->assertEmpty( $this->sut->get_item_errors( $order ) );
	}

	/**
	 * @testdox Explicitly out-of-stock products without quantity management are identified.
	 */
	public function test_unmanaged_out_of_stock_product(): void {
		$product = $this->create_product( 0 );
		$product->set_manage_stock( false );
		$product->set_stock_status( ProductStockStatus::OUT_OF_STOCK );
		$product->save();
		$order = $this->create_order( $product );

		$this->assertCount( 1, $this->sut->get_item_errors( $order ) );
	}

	/**
	 * @testdox Other status transitions and orders whose stock was already reduced are not blocked.
	 */
	public function test_unaffected_transitions(): void {
		$product = $this->create_product( 0 );
		$order   = $this->create_order( $product );
		$this->assertTrue( $this->sut->validate_status_change( $order, OrderStatus::PROCESSING ) );

		$item = current( $order->get_items() );
		$item->update_meta_data( '_reduced_stock', 1 );
		$item->save();
		$this->assertTrue( $this->sut->validate_status_change( $order, OrderStatus::COMPLETED ) );

		$order->set_status( OrderStatus::PENDING );
		$this->assertTrue( $this->sut->validate_status_change( $order, OrderStatus::COMPLETED ) );
	}

	/**
	 * @testdox Merchants can edit cancelled orders to remove an unavailable item.
	 */
	public function test_cancelled_order_editability(): void {
		$order = $this->create_order( $this->create_product( 0 ) );
		$this->assertTrue( $this->sut->allow_cancelled_order_editing( false, $order ) );
		$this->assertFalse( $this->sut->allow_cancelled_order_editing( false, null ) );

		$order->set_status( OrderStatus::COMPLETED );
		$this->assertFalse( $this->sut->allow_cancelled_order_editing( false, $order ) );
		$this->assertTrue( $this->sut->allow_cancelled_order_editing( true, $order ) );
	}

	/**
	 * @testdox The order editor preserves cancelled status and all stock when completion is blocked.
	 */
	public function test_order_editor_save(): void {
		$unavailable = $this->create_product( 0 );
		$available   = $this->create_product( 5 );
		$order       = $this->create_order( $unavailable );
		$bad_item_id = array_key_first( $order->get_items() );
		$order->add_product( $available, 2 );
		$order->save();
		$previous_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve the test request, not process form data.

		try {
			$_POST = array(
				'order_status'    => 'wc-' . OrderStatus::COMPLETED,
				'_payment_method' => 'other',
			);
			\WC_Meta_Box_Order_Data::save( $order->get_id() );

			$saved = wc_get_order( $order->get_id() );
			$this->assertSame( OrderStatus::CANCELLED, $saved->get_status(), 'The editor must not persist the requested completed status.' );
			$this->assertNull( $saved->get_date_completed(), 'Completion metadata must remain unchanged.' );
			$this->assertEquals( 5, wc_get_product( $available->get_id() )->get_stock_quantity(), 'A blocked transition must not partially reduce stock.' );
			$this->assertFalse( $saved->get_data_store()->get_stock_reduced( $saved->get_id() ) );

			$saved->remove_item( $bad_item_id );
			$saved->save();
			\WC_Meta_Box_Order_Data::save( $saved->get_id() );

			$this->assertSame( OrderStatus::COMPLETED, wc_get_order( $saved->get_id() )->get_status(), 'Completion should succeed after the unavailable item is removed.' );
			$this->assertEquals( 3, wc_get_product( $available->get_id() )->get_stock_quantity(), 'The successful retry must reduce stock once.' );
		} finally {
			$_POST = $previous_post;
		}
	}

	/**
	 * @testdox Variations sharing parent stock are checked together and identified individually.
	 */
	public function test_variations_sharing_parent_stock(): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_manage_stock( true );
		$parent->set_stock_quantity( 3 );
		$parent->save();
		$children = $parent->get_children();
		$first    = wc_get_product( $children[0] );
		$second   = wc_get_product( $children[1] );
		$order    = $this->create_order( $first, 2 );
		$order->add_product( $second, 2 );
		$order->save();

		$errors = $this->sut->get_item_errors( $order );

		$this->assertCount( 2, $errors, 'Both variations must be checked against their shared parent stock.' );
		$messages = implode( ' ', $errors );
		$this->assertStringContainsString( $first->get_sku(), $messages );
		$this->assertStringContainsString( $second->get_sku(), $messages );
		$this->assertStringContainsString( 'required: 4', $messages );
		$this->assertStringContainsString( 'available: 3', $messages );
	}

	/**
	 * @testdox Stock reserved by another checkout is not available to the cancelled order.
	 */
	public function test_reserved_stock(): void {
		$product = $this->create_product( 3 );
		$other   = wc_create_order();
		$other->add_product( $product, 2 );
		$other->save();
		wc_reserve_stock_for_order( $other );

		$order  = $this->create_order( $product, 2 );
		$errors = $this->sut->get_item_errors( $order );

		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'available: 1', current( $errors ) );
	}

	/**
	 * @testdox Bulk completion skips unavailable orders without counting them as updated.
	 */
	public function test_bulk_completion_skips_unavailable_orders(): void {
		$unavailable = $this->create_order( $this->create_product( 0 ) );
		$available   = $this->create_order( $this->create_product( 5 ) );
		$list_table  = new ListTable();
		$method      = new \ReflectionMethod( $list_table, 'do_bulk_action_mark_orders' );
		$method->setAccessible( true );

		$changed = $method->invoke( $list_table, array( $unavailable->get_id(), $available->get_id() ), OrderStatus::COMPLETED );

		$this->assertSame( 1, $changed, 'Only successful completions should be counted.' );
		$this->assertSame( OrderStatus::CANCELLED, wc_get_order( $unavailable->get_id() )->get_status() );
		$this->assertSame( OrderStatus::COMPLETED, wc_get_order( $available->get_id() )->get_status() );
	}

	/**
	 * @testdox Legacy bulk completion skips unavailable orders and reports only successful changes.
	 */
	public function test_legacy_bulk_completion(): void {
		$unavailable = $this->create_order( $this->create_product( 0 ) );
		$available   = $this->create_order( $this->create_product( 5 ) );
		$list_table  = new \WC_Admin_List_Table_Orders();
		$redirect    = $list_table->handle_bulk_actions(
			admin_url( 'edit.php?post_type=shop_order' ),
			'mark_' . OrderStatus::COMPLETED,
			array( $unavailable->get_id(), $available->get_id() )
		);

		$this->assertStringContainsString( 'changed=1', $redirect );
		$this->assertSame( OrderStatus::CANCELLED, wc_get_order( $unavailable->get_id() )->get_status() );
		$this->assertSame( OrderStatus::COMPLETED, wc_get_order( $available->get_id() )->get_status() );
	}

	/**
	 * @testdox The order items view highlights unavailable items and allows merchants to remove them.
	 */
	public function test_order_items_warning(): void {
		$order    = $this->create_order( $this->create_product( 0 ) );
		$callback = array( $this->sut, 'allow_cancelled_order_editing' );
		add_filter( 'wc_order_is_editable', $callback, 10, 2 );

		ob_start();
		try {
			include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
			remove_filter( 'wc_order_is_editable', $callback, 10 );
		}

		$this->assertStringContainsString( 'notice notice-error inline', $html );
		$this->assertStringContainsString( 'Remove this item from the order', $html );
		$this->assertStringContainsString( 'delete-order-item', $html, 'The merchant needs a way to remove the unavailable item.' );
	}

	/**
	 * @testdox Stock sold after cancellation prevents the original order from being completed again.
	 */
	public function test_stock_sold_after_cancellation(): void {
		$product = $this->create_product( 2 );
		$order   = wc_create_order();
		$order->add_product( $product, 2 );
		$order->update_status( OrderStatus::COMPLETED );
		$order->update_status( OrderStatus::CANCELLED );
		$this->assertEquals( 2, wc_get_product( $product->get_id() )->get_stock_quantity(), 'Cancellation must restore stock before the second purchase.' );

		$other = wc_create_order();
		$other->add_product( wc_get_product( $product->get_id() ), 1 );
		$other->update_status( OrderStatus::COMPLETED );

		$this->assertFalse( $this->sut->validate_status_change( wc_get_order( $order->get_id() ), OrderStatus::COMPLETED ) );
		$this->assertSame( OrderStatus::CANCELLED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertEquals( 1, wc_get_product( $product->get_id() )->get_stock_quantity(), 'The failed completion must leave the remaining stock alone.' );
	}
}
