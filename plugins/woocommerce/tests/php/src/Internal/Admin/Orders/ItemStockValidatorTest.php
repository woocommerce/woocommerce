<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Orders;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Internal\Admin\Orders\ItemStockValidator;
use Automattic\WooCommerce\Internal\Admin\Orders\ListTable;
use WC_Helper_Product;
use WC_Order;
use WC_Product;
use WC_Unit_Test_Case;

require_once WC_ABSPATH . 'includes/admin/list-tables/class-wc-admin-list-table-orders.php';

/**
 * Tests for stock checks before admin order status changes.
 */
class ItemStockValidatorTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var ItemStockValidator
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
		$this->sut = new ItemStockValidator();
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
	 * Create an order in a status that does not deduct stock.
	 *
	 * @param WC_Product $product  Ordered product.
	 * @param int        $quantity Ordered quantity.
	 * @param string     $status   Initial order status.
	 * @return WC_Order
	 */
	private function create_order( WC_Product $product, int $quantity = 1, string $status = OrderStatus::CANCELLED ): WC_Order {
		$order = wc_create_order();
		$order->add_product( $product, $quantity );
		$order->set_status( $status );
		$order->save();
		return $order;
	}

	/**
	 * Core statuses that deduct stock.
	 *
	 * @return array<string, array{string}>
	 */
	public static function stock_deducting_statuses(): array {
		return array(
			'on hold'    => array( OrderStatus::ON_HOLD ),
			'processing' => array( OrderStatus::PROCESSING ),
			'completed'  => array( OrderStatus::COMPLETED ),
		);
	}

	/**
	 * Transitions from stock-releasing statuses to stock-deducting statuses.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function stock_deducting_transitions(): array {
		$transitions = array();
		foreach ( array( OrderStatus::PENDING, OrderStatus::FAILED, OrderStatus::CANCELLED ) as $from_status ) {
			foreach ( self::stock_deducting_statuses() as list( $to_status ) ) {
				$transitions[ $from_status . ' to ' . $to_status ] = array( $from_status, $to_status );
			}
		}
		return $transitions;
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

		$errors = $this->sut->get_item_stock_errors( $order );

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

		$errors = $this->sut->get_item_stock_errors( $order );

		$this->assertCount( 2, $errors, 'Both lines draw from the same stock.' );
		foreach ( $errors as $error ) {
			$this->assertStringContainsString( 'required: 4', $error );
			$this->assertStringContainsString( 'available: 3', $error );
		}
	}

	/**
	 * Shared-stock quantities with fractional stock enabled.
	 *
	 * @return array<string, array{float, float, float, bool}>
	 */
	public static function fractional_stock_quantities(): array {
		return array(
			'equal fractional total'      => array( 0.3, 0.1, 0.2, true ),
			'sufficient fractional stock' => array( 0.4, 0.1, 0.2, true ),
			'fractional shortage'         => array( 0.3, 0.1, 0.201, false ),
			'small fractional shortage'   => array( 0.3, 0.1, 0.200001, false ),
			'tiny quantities shortage'    => array( 0.0003, 0.0001, 0.000201, false ),
			'integer shortage'            => array( 3.0, 1.0, 3.0, false ),
			'zero available stock'        => array( 0.0, 0.1, 0.2, false ),
		);
	}

	/**
	 * @testdox Shared fractional stock ignores floating-point noise but still rejects real shortages.
	 *
	 * @dataProvider fractional_stock_quantities
	 * @param float $stock      Available stock.
	 * @param float $first      First line quantity.
	 * @param float $second     Second line quantity.
	 * @param bool  $can_change Whether the status change should be allowed.
	 */
	public function test_fractional_shared_stock( float $stock, float $first, float $second, bool $can_change ): void {
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		try {
			$product = $this->create_product( 1 );
			$product->set_stock_quantity( $stock );
			$product->save();
			$order = wc_create_order();
			$order->add_product( $product, $first );
			$order->add_product( $product, $second );
			$order->set_status( OrderStatus::CANCELLED );
			$order->save();

			$this->assertCount( $can_change ? 0 : 2, $this->sut->get_item_stock_errors( $order ) );
			$this->assertSame( $can_change, $this->sut->validate_status_change( $order, OrderStatus::COMPLETED ) );
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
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
		$this->assertEmpty( $this->sut->get_item_stock_errors( $order ) );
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

		$this->assertCount( 1, $this->sut->get_item_stock_errors( $order ) );
	}

	/**
	 * @testdox Other status transitions and orders whose stock was already reduced are not blocked.
	 */
	public function test_unaffected_transitions(): void {
		$product = $this->create_product( 0 );
		$order   = $this->create_order( $product );
		$this->assertTrue( $this->sut->validate_status_change( $order, OrderStatus::PENDING ) );

		$item = current( $order->get_items() );
		$item->update_meta_data( '_reduced_stock', 1 );
		$item->save();
		$this->assertTrue( $this->sut->validate_status_change( $order, OrderStatus::COMPLETED ) );

		$order->set_status( OrderStatus::PENDING );
		$this->assertTrue( $this->sut->validate_status_change( $order, OrderStatus::COMPLETED ) );
	}

	/**
	 * @testdox Merchants can edit cancelled and failed orders to remove an unavailable item.
	 */
	public function test_cancelled_order_editability(): void {
		$order = $this->create_order( $this->create_product( 0 ) );
		$this->assertTrue( $this->sut->filter_order_editability( false, $order ) );
		$this->assertFalse( $this->sut->filter_order_editability( false, null ) );

		$order->set_status( OrderStatus::FAILED );
		$this->assertTrue( $this->sut->filter_order_editability( false, $order ) );

		$order->set_status( OrderStatus::COMPLETED );
		$this->assertFalse( $this->sut->filter_order_editability( false, $order ) );
		$this->assertTrue( $this->sut->filter_order_editability( true, $order ) );
	}

	/**
	 * @testdox The order editor preserves the original status and all stock when a stock-deducting transition is blocked.
	 *
	 * @dataProvider stock_deducting_transitions
	 * @param string $from_status Initial status.
	 * @param string $to_status   Requested status.
	 */
	public function test_order_editor_save( string $from_status, string $to_status ): void {
		$unavailable = $this->create_product( 0 );
		$available   = $this->create_product( 5 );
		$order       = $this->create_order( $unavailable, 1, $from_status );
		$bad_item_id = array_key_first( $order->get_items() );
		$order->add_product( $available, 2 );
		$order->save();
		$previous_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve the test request, not process form data.

		try {
			$_POST = array(
				'order_status'    => 'wc-' . $to_status,
				'_payment_method' => 'other',
			);
			\WC_Meta_Box_Order_Data::save( $order->get_id() );

			$saved = wc_get_order( $order->get_id() );
			$this->assertSame( $from_status, $saved->get_status(), 'A rejected transition must preserve the original status.' );
			$this->assertNull( $saved->get_date_completed(), 'Completion metadata must remain unchanged.' );
			$this->assertNull( $saved->get_date_paid(), 'A rejected transition must not mark the order paid.' );
			$this->assertEquals( 5, wc_get_product( $available->get_id() )->get_stock_quantity(), 'A blocked transition must not partially reduce stock.' );
			$this->assertFalse( $saved->get_data_store()->get_stock_reduced( $saved->get_id() ) );
			$errors = new \ReflectionProperty( \WC_Admin_Meta_Boxes::class, 'meta_box_errors' );
			$errors->setAccessible( true );
			$this->assertStringContainsString( wc_get_order_status_name( $to_status ), implode( ' ', $errors->getValue() ), 'The error must identify the requested status.' );

			$saved->remove_item( $bad_item_id );
			$saved->save();
			\WC_Meta_Box_Order_Data::save( $saved->get_id() );

			$this->assertSame( $to_status, wc_get_order( $saved->get_id() )->get_status(), 'The transition should succeed after the unavailable item is removed.' );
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

		$errors = $this->sut->get_item_stock_errors( $order );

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
		$errors = $this->sut->get_item_stock_errors( $order );

		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'available: 1', current( $errors ) );
	}

	/**
	 * @testdox Bulk stock-deducting transitions skip unavailable orders without counting them as updated.
	 *
	 * @dataProvider stock_deducting_transitions
	 * @param string $from_status Initial status.
	 * @param string $to_status   Requested status.
	 */
	public function test_bulk_status_changes_skip_unavailable_orders( string $from_status, string $to_status ): void {
		$unavailable = $this->create_order( $this->create_product( 0 ), 1, $from_status );
		$available   = $this->create_order( $this->create_product( 5 ), 1, $from_status );
		$list_table  = new ListTable();
		$method      = new \ReflectionMethod( $list_table, 'do_bulk_action_mark_orders' );
		$method->setAccessible( true );

		$changed = $method->invoke( $list_table, array( $unavailable->get_id(), $available->get_id() ), $to_status );

		$this->assertSame( 1, $changed, 'Only successful transitions should be counted.' );
		$this->assertSame( $from_status, wc_get_order( $unavailable->get_id() )->get_status() );
		$this->assertSame( $to_status, wc_get_order( $available->get_id() )->get_status() );
	}

	/**
	 * @testdox Legacy bulk stock-deducting transitions skip unavailable orders and report only successful changes.
	 *
	 * @dataProvider stock_deducting_transitions
	 * @param string $from_status Initial status.
	 * @param string $to_status   Requested status.
	 */
	public function test_legacy_bulk_status_changes( string $from_status, string $to_status ): void {
		$unavailable = $this->create_order( $this->create_product( 0 ), 1, $from_status );
		$available   = $this->create_order( $this->create_product( 5 ), 1, $from_status );
		$list_table  = new \WC_Admin_List_Table_Orders();
		$redirect    = $list_table->handle_bulk_actions(
			admin_url( 'edit.php?post_type=shop_order' ),
			'mark_' . $to_status,
			array( $unavailable->get_id(), $available->get_id() )
		);

		$this->assertStringContainsString( 'changed=1', $redirect );
		$this->assertSame( $from_status, wc_get_order( $unavailable->get_id() )->get_status() );
		$this->assertSame( $to_status, wc_get_order( $available->get_id() )->get_status() );
	}

	/**
	 * @testdox The order items view highlights unavailable items and allows merchants to remove them.
	 */
	public function test_order_items_warning(): void {
		$order    = $this->create_order( $this->create_product( 0 ) );
		$callback = array( $this->sut, 'filter_order_editability' );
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
	 * @testdox Disabling stock reduction suppresses item warnings and allows stock-deducting transitions.
	 *
	 * @dataProvider stock_deducting_statuses
	 * @param string $status Requested status.
	 */
	public function test_stock_reduction_disabled( string $status ): void {
		$order = $this->create_order( $this->create_product( 0 ) );
		add_filter( 'woocommerce_can_reduce_order_stock', '__return_false' );

		ob_start();
		try {
			$this->assertEmpty( $this->sut->get_item_stock_errors( $order ) );
			$this->assertTrue( $this->sut->validate_status_change( $order, $status ) );

			include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-items.php';
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
			remove_filter( 'woocommerce_can_reduce_order_stock', '__return_false' );
		}

		$this->assertStringNotContainsString( 'Remove this item from the order', $html );
		$this->assertStringNotContainsString( 'replenish its stock', $html );
		$this->assertCount( 1, $this->sut->get_item_stock_errors( $order ), 'Warnings must return when stock reduction is enabled again.' );
		$this->assertFalse( $this->sut->validate_status_change( $order, $status ) );
	}

	/**
	 * @testdox Stock sold after being released prevents the original order from deducting it again.
	 *
	 * @dataProvider stock_deducting_transitions
	 * @param string $from_status Stock-releasing status.
	 * @param string $to_status   Requested stock-deducting status.
	 */
	public function test_stock_sold_after_release( string $from_status, string $to_status ): void {
		$product = $this->create_product( 2 );
		$order   = wc_create_order();
		$order->add_product( $product, 2 );
		$order->update_status( OrderStatus::COMPLETED );
		$order->update_status( $from_status );
		$this->assertEquals( 2, wc_get_product( $product->get_id() )->get_stock_quantity(), 'The source status must restore stock before the second purchase.' );

		$other = wc_create_order();
		$other->add_product( wc_get_product( $product->get_id() ), 1 );
		$other->update_status( OrderStatus::COMPLETED );

		$this->assertFalse( $this->sut->validate_status_change( wc_get_order( $order->get_id() ), $to_status ) );
		$this->assertSame( $from_status, wc_get_order( $order->get_id() )->get_status() );
		$this->assertEquals( 1, wc_get_product( $product->get_id() )->get_stock_quantity(), 'The rejected transition must leave the remaining stock alone.' );
	}

	/**
	 * @testdox An unchanged status does not trigger a stock check.
	 *
	 * @dataProvider stock_deducting_statuses
	 * @param string $status Current and requested status.
	 */
	public function test_unchanged_status( string $status ): void {
		$order = $this->create_order( $this->create_product( 0 ) );
		$order->set_status( $status );

		$this->assertTrue( $this->sut->validate_status_change( $order, 'wc-' . $status ) );
	}

	/**
	 * @testdox Orders with already-deducted stock do not need available stock for another paid status.
	 *
	 * @dataProvider stock_deducting_statuses
	 * @param string $status Requested status.
	 */
	public function test_already_deducted_stock( string $status ): void {
		$product = $this->create_product( 1 );
		$order   = wc_create_order();
		$order->add_product( $product );
		$order->update_status( OrderStatus::ON_HOLD );
		$this->assertEquals( 0, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertTrue( $order->get_data_store()->get_stock_reduced( $order->get_id() ) );

		$this->assertTrue( $this->sut->validate_status_change( $order, $status ) );
		$this->assertEmpty( $this->sut->get_item_stock_errors( $order ) );

		$item = current( $order->get_items() );
		$item->delete_meta_data( '_reduced_stock' );
		$item->save();
		$this->assertTrue( $this->sut->validate_status_change( $order, $status ), 'The order-level flag must also prevent unnecessary validation.' );
	}

	/**
	 * @testdox A pending order can use its own reservation when moving to a stock-deducting status.
	 *
	 * @dataProvider stock_deducting_statuses
	 * @param string $status Requested status.
	 */
	public function test_own_reservation( string $status ): void {
		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1, OrderStatus::PENDING );
		wc_reserve_stock_for_order( $order );

		$this->assertEquals( 1, wc_get_held_stock_quantity( $product ), 'The pending order must reserve the available stock.' );
		$this->assertTrue( $this->sut->validate_status_change( $order, $status ), 'The order must not compete with its own reservation.' );
		$order->update_status( $status );
		$this->assertEquals( 0, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	/**
	 * @testdox New draft orders are checked before moving to a stock-deducting status.
	 *
	 * @dataProvider stock_deducting_statuses
	 * @param string $status Requested status.
	 */
	public function test_draft_order( string $status ): void {
		$order = $this->create_order( $this->create_product( 0 ), 1, OrderStatus::AUTO_DRAFT );

		$this->assertFalse( $this->sut->validate_status_change( $order, $status ) );
		$this->assertSame( OrderStatus::AUTO_DRAFT, wc_get_order( $order->get_id() )->get_status() );
	}
}
