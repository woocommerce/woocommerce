<?php
/**
 * Unit tests for the WC_Order_Item_Product class functionalities.
 *
 * @package WooCommerce\Tests
 */

declare( strict_types=1 );

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareUnitTestSuiteTrait;

/**
 * WC_Order_Item_Product unit tests.
 */
class WC_Order_Item_Product_Test extends WC_Unit_Test_Case {
	use CogsAwareUnitTestSuiteTrait;

	/**
	 * The product used for the tests.
	 *
	 * @var WC_Product_Simple
	 */
	private WC_Product_Simple $product;

	/**
	 * The order item used for the tests.
	 *
	 * @var WC_Order_Item_Product
	 */
	private WC_Order_Item_Product $item;

	/**
	 * The order used for the tests.
	 *
	 * @var WC_Order
	 */
	private WC_Order $order;

	/**
	 * Runs before each test.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->product = WC_Helper_Product::create_simple_product();
		$this->order   = WC_Helper_Order::create_order();

		$this->item = new WC_Order_Item_Product();
		$this->item->set_product( $this->product );
		$this->item->set_quantity( 1 );
		$this->item->set_order_id( $this->order->get_id() );
		$this->item->save();

		$this->order->add_item( $this->item );
		$this->order->save();
	}

	/**
	 * @testdox Formatting metadata preserves raw keys and values across repeated calls and saves.
	 * @testWith ["Finish%20type", "Black%2520White", "Finish type", "Black%20White"]
	 *           ["finish", "Black%20White", "finish", "Black White"]
	 *           ["count", 123, "count", "123"]
	 * @param string     $raw_key Original metadata key.
	 * @param string|int $raw_value Original metadata value.
	 * @param string     $display_key Decoded metadata key.
	 * @param string     $display_value Decoded metadata value.
	 */
	public function test_formatting_preserves_raw_metadata( string $raw_key, $raw_value, string $display_key, string $display_value ): void {
		$sut = $this->item;
		$sut->add_meta_data( $raw_key, $raw_value, true );
		$sut->save();
		$raw_meta = $sut->get_meta( $raw_key, false )[0];

		$first  = $sut->get_formatted_meta_data();
		$second = $sut->get_formatted_meta_data();

		$this->assertArrayHasKey( $raw_meta->id, $first, 'The saved metadata should be formatted.' );
		$this->assertSame( $display_key, $first[ $raw_meta->id ]->key, 'Formatted keys should remain URL-decoded.' );
		$this->assertSame( $display_value, $first[ $raw_meta->id ]->value, 'Formatted values should remain URL-decoded.' );
		$this->assertSame( $first[ $raw_meta->id ]->value, $second[ $raw_meta->id ]->value, 'Repeated formatting must not decode the value again.' );
		$this->assertSame( $raw_key, $raw_meta->key, 'Formatting must not change the live metadata key.' );
		$this->assertSame( $raw_value, $raw_meta->value, 'Formatting must not change the live metadata value or type.' );

		$sut->save();
		$reloaded = new WC_Order_Item_Product( $sut->get_id() );
		$this->assertSame( (string) $raw_value, $reloaded->get_meta( $raw_key ), 'Saving after formatting must preserve the original metadata in the database.' );
	}

	/**
	 * @testdox Display filters receive decoded metadata without changing the order item.
	 */
	public function test_formatting_filters_receive_decoded_metadata(): void {
		$sut = $this->item;
		$sut->add_meta_data( 'Finish%20type', 'Black%20White', true );
		$sut->save();
		$raw_meta = $sut->get_meta( 'Finish%20type', false )[0];
		$received = array();

		foreach ( array( 'woocommerce_order_item_display_meta_key', 'woocommerce_order_item_display_meta_value' ) as $hook ) {
			add_filter(
				$hook,
				static function ( $display, $meta, $item ) use ( &$received, $hook ) {
					$received[ $hook ] = array( $display, $meta, $item );
					return $display;
				},
				10,
				3
			);
		}

		$formatted = $sut->get_formatted_meta_data();

		$this->assertCount( 2, $received, 'Both display filters must still run.' );
		foreach ( $received as $arguments ) {
			$this->assertInstanceOf( WC_Meta_Data::class, $arguments[1], 'Display filters must still receive WC_Meta_Data.' );
			$this->assertSame( $raw_meta->id, $arguments[1]->id, 'The metadata ID must be preserved.' );
			$this->assertSame( 'Finish type', $arguments[1]->key, 'Filters must receive the decoded key.' );
			$this->assertSame( 'Black White', $arguments[1]->value, 'Filters must receive the decoded value.' );
			$this->assertSame( $sut, $arguments[2], 'Filters must receive the original order item.' );
		}
		$this->assertSame( 'Finish type', $received['woocommerce_order_item_display_meta_key'][0] );
		$this->assertSame( 'Black White', $received['woocommerce_order_item_display_meta_value'][0] );
		$this->assertSame( "<p>Black White</p>\n", $formatted[ $raw_meta->id ]->display_value, 'Rendered output should remain unchanged.' );
		$this->assertSame( 'Finish%20type', $raw_meta->key, 'Display filters must not be given the live metadata object.' );
		$this->assertSame( 'Black%20White', $raw_meta->value, 'The order item must retain its original value.' );
	}

	/**
	 * @testdox get_formatted_meta_data() backorder display label defers to the generic filter when it customized it, otherwise falls back to the deprecated filter.
	 * @dataProvider provide_display_label_scenarios
	 * @param bool   $generic_filter_customizes Whether the generic display-key filter customizes the label.
	 * @param string $expected_label Expected display_key for the backorder meta.
	 */
	public function test_get_formatted_meta_data_backorder_display_label( bool $generic_filter_customizes, string $expected_label ): void {
		add_filter(
			'woocommerce_backordered_item_meta_name',
			static function () {
				return 'Pendiente';
			}
		);

		if ( $generic_filter_customizes ) {
			add_filter(
				'woocommerce_order_item_display_meta_key',
				function ( $display_key, $meta ) {
					return WC_Order_Item_Product::BACKORDER_META_KEY === $meta->key ? 'Custom label' : $display_key;
				},
				10,
				2
			);
		} else {
			$this->setExpectedDeprecated( 'woocommerce_backordered_item_meta_name' );
		}

		$this->item->add_meta_data( WC_Order_Item_Product::BACKORDER_META_KEY, 1, true );
		$this->item->save();

		$formatted = $this->item->get_formatted_meta_data();
		$backorder = current(
			array_filter(
				$formatted,
				function ( $meta ) {
					return WC_Order_Item_Product::BACKORDER_META_KEY === $meta->key;
				}
			)
		);

		$this->assertNotFalse( $backorder, 'Backorder meta should be present in formatted meta data.' );
		$this->assertSame( $expected_label, $backorder->display_key );
	}

	/**
	 * Data provider for test_get_formatted_meta_data_backorder_display_label.
	 *
	 * @return array
	 */
	public function provide_display_label_scenarios(): array {
		return array(
			'deprecated filter sets the label when nothing else customized it' => array( false, 'Pendiente' ),
			'generic filter customization is not overwritten'                  => array( true, 'Custom label' ),
		);
	}

	/**
	 * @testdox Both set_backorder_meta() and WC_Order::update_product() remove a pre-existing legacy-keyed note instead of leaving it alongside the fixed-key one.
	 */
	public function test_backorder_meta_write_paths_reconcile_legacy_key(): void {
		add_filter(
			'woocommerce_backordered_item_meta_name',
			static function () {
				return 'Pendiente';
			}
		);

		$this->product->set_manage_stock( true );
		$this->product->set_stock_quantity( 0 );
		$this->product->set_backorders( 'notify' );
		$this->product->save();

		// set_backorder_meta() path: simulate an item that already had a legacy-keyed note before being re-touched.
		$this->item->add_meta_data( 'Pendiente', 1, true );
		$this->item->set_quantity( 1 );

		$this->setExpectedDeprecated( 'woocommerce_backordered_item_meta_name' );
		$this->item->set_backorder_meta();
		$this->item->save();

		$reloaded = new WC_Order_Item_Product( $this->item->get_id() );
		$this->assertSame( '1', $reloaded->get_meta( WC_Order_Item_Product::BACKORDER_META_KEY ), 'set_backorder_meta() should store the fixed key.' );
		$this->assertSame( '', $reloaded->get_meta( 'Pendiente' ), 'set_backorder_meta() should remove the legacy-keyed note.' );

		// update_product() path: simulate the same item regaining a legacy-keyed note before being updated again.
		$this->item->add_meta_data( 'Pendiente', 1, true );
		$this->item->save();

		$this->setExpectedDeprecated( 'WC_Order::update_product' );
		$this->order->update_product(
			$this->item->get_id(),
			$this->product,
			array(
				'qty'      => 1,
				'subtotal' => 0,
				'total'    => 0,
			)
		);

		$reloaded = new WC_Order_Item_Product( $this->item->get_id() );
		$this->assertSame( '1', $reloaded->get_meta( WC_Order_Item_Product::BACKORDER_META_KEY ), 'update_product() should store the fixed key.' );
		$this->assertSame( '', $reloaded->get_meta( 'Pendiente' ), 'update_product() should remove the legacy-keyed note.' );
	}

	/**
	 * @testdox Backorder meta stored under the fixed key, a legacy key, or both is hidden once the order is completed.
	 * @dataProvider provide_backorder_meta_keys_to_seed
	 * @param array $keys_to_seed Meta keys to seed on the order item before completing it.
	 */
	public function test_get_formatted_meta_data_excludes_backorder_on_completed( array $keys_to_seed ): void {
		$this->product->set_manage_stock( true );
		$this->product->set_stock_quantity( 0 );
		$this->product->set_backorders( 'notify' );
		$this->product->save();

		if ( in_array( 'Pendiente', $keys_to_seed, true ) ) {
			add_filter(
				'woocommerce_backordered_item_meta_name',
				static function () {
					return 'Pendiente';
				}
			);
			$this->setExpectedDeprecated( 'woocommerce_backordered_item_meta_name' );
		}

		foreach ( $keys_to_seed as $key ) {
			$this->item->add_meta_data( $key, 1, true );
		}
		$this->item->save();

		$order_item_before = $this->order->get_item( $this->item->get_id() );
		$keys_before       = wp_list_pluck( $order_item_before->get_formatted_meta_data(), 'key' );
		foreach ( $keys_to_seed as $key ) {
			$this->assertContains( $key, $keys_before, "$key should exist before order completion." );
		}

		$this->order->update_status( OrderStatus::COMPLETED );
		$this->order->save();

		$order_item_after = $this->order->get_item( $this->item->get_id() );
		$keys_after       = wp_list_pluck( $order_item_after->get_formatted_meta_data(), 'key' );
		foreach ( $keys_to_seed as $key ) {
			$this->assertNotContains( $key, $keys_after, "$key should be excluded after order completion." );
		}
	}

	/**
	 * Data provider for test_get_formatted_meta_data_excludes_backorder_on_completed.
	 *
	 * @return array
	 */
	public function provide_backorder_meta_keys_to_seed(): array {
		return array(
			'fixed key only'  => array( array( WC_Order_Item_Product::BACKORDER_META_KEY ) ),
			'legacy key only' => array( array( 'Pendiente' ) ),
			'both keys'       => array( array( 'Pendiente', WC_Order_Item_Product::BACKORDER_META_KEY ) ),
		);
	}


	/**
	 * @testdox get_formatted_meta_data keeps a variation attribute whose value only appears in the parent product name.
	 */
	public function test_get_formatted_meta_data_keeps_attribute_that_matches_the_parent_name(): void {
		// Three attributes keep the attribute list out of the variation title, so it is just "Vienna Huge".
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Vienna Huge',
			array(
				'pa_size'   => 'huge',
				'pa_number' => '1',
				'pa_colour' => 'black',
			),
			array(
				'size'   => array( 'small', 'huge' ),
				'number' => array( '0', '1' ),
				'colour' => array( 'black', 'white' ),
			)
		);

		try {
			$item_id = $this->order->add_product( $variation, 1 );
			$item    = $this->order->get_item( $item_id );

			$this->assertSame( 'Vienna Huge', $item->get_name() );
			$this->assertSame(
				array( 'huge', '1', 'black' ),
				array_values( wp_list_pluck( $item->get_formatted_meta_data(), 'value' ) ),
				'Every selected attribute is listed when the item name shows none of them.'
			);
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * @testdox get_formatted_meta_data shows other item meta, such as an add-on field, whose value also appears in the variation name.
	 */
	public function test_get_formatted_meta_data_shows_non_attribute_meta_that_matches_the_variation_name(): void {
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Gift Tee',
			array( 'pa_colour' => 'black' ),
			array( 'colour' => array( 'black', 'white' ) )
		);

		try {
			$item_id = $this->order->add_product( $variation, 1 );
			$item    = $this->order->get_item( $item_id );
			$item->add_meta_data( 'Gift wrap', 'Black' );
			$item->save();

			$this->assertSame( 'Gift Tee - black', $item->get_name() );
			$this->assertSame(
				array( 'Gift wrap' ),
				array_values( wp_list_pluck( $item->get_formatted_meta_data(), 'key' ) ),
				'The colour is already in the item name, but the gift wrap field is not an attribute and must be shown.'
			);
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * Attribute names that contain "attribute_", with the key set_variation() stores for each.
	 *
	 * @return array[]
	 */
	public function data_provider_attribute_names_containing_attribute(): array {
		return array(
			'"attribute_" inside the name'           => array( 'my_attribute_colour', 'my_colour' ),
			'"attribute_" formed once it is removed' => array( 'attrattribute_ibute_colour', 'attribute_colour' ),
		);
	}

	/**
	 * @testdox get_formatted_meta_data still hides a variation attribute whose name contains "attribute_" when its value is in the item name.
	 * @dataProvider data_provider_attribute_names_containing_attribute
	 *
	 * @param string $attribute_name The attribute name.
	 * @param string $stored_key     The item meta key set_variation() stores.
	 */
	public function test_get_formatted_meta_data_hides_attribute_whose_name_contains_attribute( string $attribute_name, string $stored_key ): void {
		list( $product, $variation ) = $this->create_variation_with_local_attribute( 'Attr Tee', $attribute_name );

		try {
			$item_id = $this->order->add_product( $variation, 1 );
			$item    = $this->order->get_item( $item_id );

			$this->assertSame( 'Attr Tee - Black', $item->get_name() );
			$this->assertSame(
				array( $stored_key ),
				array_values( wp_list_pluck( $item->get_meta_data(), 'key' ) ),
				'set_variation() stores the key without any "attribute_".'
			);
			$this->assertSame( array(), $item->get_formatted_meta_data(), 'The colour is already in the item name.' );
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * @testdox get_formatted_meta_data only removes a leading "attribute_" when matching keys: an attribute saved with that prefix is hidden, but a separate field whose key contains "attribute_" is shown.
	 */
	public function test_get_formatted_meta_data_matches_only_a_leading_attribute_prefix(): void {
		list( $product, $variation ) = $this->create_variation_with_local_attribute( 'Prefix Tee', 'my_colour' );

		try {
			$item_id = $this->order->add_product( $variation, 1 );
			$item    = $this->order->get_item( $item_id );
			$item->add_meta_data( 'attribute_my_colour', 'Black' );
			$item->add_meta_data( 'my_attribute_colour', 'Black' );
			$item->save();

			$this->assertSame( 'Prefix Tee - Black', $item->get_name() );
			$this->assertSame(
				array( 'my_attribute_colour' ),
				array_values( wp_list_pluck( $item->get_formatted_meta_data(), 'key' ) ),
				'Only the separate field is shown. The colour is in the item name, with or without the "attribute_" prefix.'
			);
		} finally {
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * Creates a variable product with one custom (local) attribute, and its "Black" variation.
	 *
	 * @param string $product_name   The product name.
	 * @param string $attribute_name The attribute name.
	 * @return array The product and the variation.
	 */
	private function create_variation_with_local_attribute( $product_name, $attribute_name ) {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( $attribute_name );
		$attribute->set_options( array( 'Black', 'White' ) );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( $product_name );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( sanitize_title( $attribute_name ) => 'Black' ) );
		$variation->set_regular_price( '10' );
		$variation->save();

		return array( $product, wc_get_product( $variation->get_id() ) );
	}

	/**
	 * @testdox 'doing it wrong' is thrown, if the Cost of Goods Sold feature is disabled.
	 */
	public function test_get_refund_html_with_cogs_disabled() {
		$this->expect_doing_it_wrong_cogs_disabled( 'WC_Order_Item::get_cogs_refund_value_html' );

		$this->item->get_cogs_refund_value_html( -12.34 );
	}

	/**
	 * @testdox Test get_cogs_refund_value_html with implicit WC_Price and order arguments.
	 *
	 * @param bool $negative_refund_argument True to pass a negative refund amount, false to pass a positive amount.
	 *
	 * @testWith [true]
	 *           [false]
	 */
	public function test_get_refund_html_with_implicit_arguments( bool $negative_refund_argument ) {
		$this->enable_cogs_feature();

		$refund_amount = 12.34;
		$actual        = $this->item->get_cogs_refund_value_html( $negative_refund_argument ? -12.34 : 12.34 );
		$expected      = sprintf( '<small class="refunded">%s</small>', wc_price( -12.34, array( 'currency' => $this->order->get_currency() ) ) );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox Test get_cogs_refund_value_html with explicit WC_Price and order arguments.
	 */
	public function test_get_refund_html_with_explicit_arguments() {
		$this->enable_cogs_feature();

		$wc_price_args = array( 'currency' => '!' );
		$actual        = $this->item->get_cogs_refund_value_html( -12.34, $wc_price_args, $this->order );
		$expected      = sprintf( '<small class="refunded">%s</small>', wc_price( -12.34, array( 'currency' => '!' ) ) );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox Test the woocommerce_order_item_cogs_refunded_html filter invoked by get_cogs_refund_value_html.
	 */
	public function test_get_refund_html_with_filter() {
		$this->enable_cogs_feature();

		$refunded_cost = -12.34;
		add_filter(
			'woocommerce_order_item_cogs_refunded_html',
			function ( $html, $refunded_cost, $item, $order ) {
				return sprintf( 'cost: %s, item: %s, order: %s', $refunded_cost, $item->get_id(), $order->get_id() );
			},
			10,
			4
		);

		$actual = $this->item->get_cogs_refund_value_html( $refunded_cost, );
		remove_all_filters( 'woocommerce_order_item_cogs_refunded_html' );
		$expected = sprintf( 'cost: %s, item: %s, order: %s', $refunded_cost, $this->item->get_id(), $this->order->get_id() );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox calculate_cogs_value_core recalculates COGS from product even for saved line items.
	 */
	public function test_calculate_cogs_value_core_recalculates_from_product() {
		$this->enable_cogs_feature();

		// Create a line item with 3 units of a product with COGS = 10.

		$this->product->set_cogs_value( 10.00 );
		$this->product->save();

		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_quantity( 3 );
		$item->set_order_id( $this->order->get_id() );
		$item->save();

		$calculated_cogs = $item->calculate_cogs_value_core();
		$this->assertEquals( 30.00, $calculated_cogs );

		// Now change the product's COGS value and recalculate COGS for the line.

		$this->product->set_cogs_value( 15.00 );
		$this->product->save();

		$reloaded_item = new WC_Order_Item_Product( $item->get_id() );

		$recalculated_cogs = $reloaded_item->calculate_cogs_value_core();
		$this->assertEquals( 45.00, $recalculated_cogs );
	}

	/**
	 * @testdox calculate_cogs_value_core calculates correctly with quantity $quantity and COGS $cogs_value.
	 *
	 * @param float $cogs_value The COGS value per unit.
	 * @param int   $quantity The quantity (positive for regular items, negative for refunds).
	 * @param float $expected The expected calculated COGS value.
	 *
	 * @testWith [12.50, 5, 62.50]
	 *           [20.00, -2, -40.00]
	 */
	public function test_calculate_cogs_value_core_with_various_quantities( float $cogs_value, int $quantity, float $expected ) {
		$this->enable_cogs_feature();

		$this->product->set_cogs_value( $cogs_value );
		$this->product->save();

		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_quantity( $quantity );
		$item->set_order_id( $this->order->get_id() );
		$item->save();

		$calculated_cogs = $item->calculate_cogs_value_core();
		$this->assertEquals( $expected, $calculated_cogs );
	}

	/**
	 * @testdox calculate_cogs_value_core returns null when product no longer exists.
	 */
	public function test_calculate_cogs_value_core_returns_null_when_product_missing() {
		$this->enable_cogs_feature();

		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_quantity( 2 );
		$item->set_order_id( $this->order->get_id() );
		$item->save();

		$product_id = $this->product->get_id();
		wp_delete_post( $product_id, true );

		$reloaded_item = new WC_Order_Item_Product( $item->get_id() );

		$calculated_cogs = $reloaded_item->calculate_cogs_value_core();
		$this->assertNull( $calculated_cogs );
	}

	/**
	 * @testdox calculate_cogs_value_core returns zero when product has no COGS value.
	 */
	public function test_calculate_cogs_value_core_with_product_without_cogs() {
		$this->enable_cogs_feature();

		$product_without_cogs = WC_Helper_Product::create_simple_product();

		$item = new WC_Order_Item_Product();
		$item->set_product( $product_without_cogs );
		$item->set_quantity( 3 );

		$calculated_cogs = $item->calculate_cogs_value_core();
		$this->assertEquals( 0.0, $calculated_cogs );

		WC_Helper_Product::delete_product( $product_without_cogs->get_id() );
	}

	/**
	 * @testdox set_variation_id throws exception with variation_id in error data for invalid ID.
	 */
	public function test_set_variation_id_throws_exception_with_data_for_invalid_id() {
		$invalid_id = 999999;
		$item       = new WC_Order_Item_Product();

		try {
			$item->set_variation_id( $invalid_id );
			$this->fail( 'Setting an invalid variation ID should have thrown an exception.' );
		} catch ( WC_Data_Exception $e ) {
			$this->assertEquals( 'order_item_product_invalid_variation_id', $e->getErrorCode() );
			$error_data = $e->getErrorData();
			$this->assertEquals( 400, $error_data['status'] );
			$this->assertArrayHasKey( 'variation_id', $error_data );
			$this->assertEquals( $invalid_id, $error_data['variation_id'] );
		}
	}

	/**
	 * @testdox set_taxes handles proper array format correctly.
	 */
	public function test_set_taxes_with_valid_array_format() {
		$item = new WC_Order_Item_Product();

		// Valid tax data format: arrays keyed by tax rate ID.
		$valid_tax_data = array(
			'total'    => array(
				1 => '24.00',
				2 => '12.00',
			),
			'subtotal' => array(
				1 => '24.00',
				2 => '12.00',
			),
		);

		$item->set_taxes( $valid_tax_data );
		$taxes = $item->get_taxes();

		$this->assertIsArray( $taxes );
		$this->assertArrayHasKey( 'total', $taxes );
		$this->assertArrayHasKey( 'subtotal', $taxes );
		$this->assertEquals( '24.00', $taxes['total'][1] );
		$this->assertEquals( '12.00', $taxes['total'][2] );
	}

	/**
	 * @testdox set_taxes handles serialized array format correctly.
	 */
	public function test_set_taxes_with_serialized_array_format() {
		$item = new WC_Order_Item_Product();

		// Serialized tax data (as it would be stored in database).
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Testing legacy serialized data format.
		$serialized_tax_data = serialize(
			array(
				'total'    => array( 1 => '24.00' ),
				'subtotal' => array( 1 => '24.00' ),
			)
		);

		$item->set_taxes( $serialized_tax_data );
		$taxes = $item->get_taxes();

		$this->assertIsArray( $taxes );
		$this->assertEquals( '24.00', $taxes['total'][1] );
	}

	/**
	 * @testdox set_taxes handles legacy float values for total/subtotal without fatal error.
	 *
	 * This test reproduces the issue from order #20924 (June 2021) where old orders
	 * may have tax data stored as floats instead of arrays, causing:
	 * "TypeError: array_map(): Argument #2 ($array) must be of type array, float given"
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/60233
	 */
	public function test_set_taxes_with_legacy_float_values_does_not_throw_error() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// Legacy/corrupted tax data: floats instead of arrays.
		// This format may exist in old orders due to data corruption or legacy data formats.
		$legacy_tax_data = array(
			'total'    => 24.00,    // Should be array( rate_id => amount ).
			'subtotal' => 24.00,    // Should be array( rate_id => amount ).
		);

		// This should NOT throw a TypeError.
		$item->set_taxes( $legacy_tax_data );

		// Taxes should be converted to arrays and values preserved.
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertIsArray( $taxes['subtotal'] );
		$this->assertCount( 1, $taxes['total'] );
		$this->assertCount( 1, $taxes['subtotal'] );
		// The tax value should be preserved (converted from float to array).
		// wc_format_decimal() may strip trailing zeros, so we compare as floats.
		// Use reset() to get first value regardless of key (rate_id may be inferred from order context).
		$this->assertEquals( 24.00, (float) reset( $taxes['total'] ) );
		$this->assertEquals( 24.00, (float) reset( $taxes['subtotal'] ) );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes handles serialized legacy float values without fatal error.
	 *
	 * Simulates the exact scenario from the production error where _line_tax_data
	 * metadata contains serialized floats instead of arrays.
	 */
	public function test_set_taxes_with_serialized_legacy_float_values_does_not_throw_error() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// Serialized legacy data with floats (as stored in wp_woocommerce_order_itemmeta).
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Testing legacy serialized data format.
		$serialized_legacy_data = serialize(
			array(
				'total'    => 144.00,
				'subtotal' => 144.00,
			)
		);

		// This should NOT throw a TypeError.
		$item->set_taxes( $serialized_legacy_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertIsArray( $taxes['subtotal'] );
		$this->assertCount( 1, $taxes['total'] );
		$this->assertCount( 1, $taxes['subtotal'] );
		// The tax value should be preserved (converted from float to array).
		// wc_format_decimal() may strip trailing zeros, so we compare as floats.
		// Use reset() to get first value regardless of key (rate_id may be inferred from order context).
		$this->assertEquals( 144.00, (float) reset( $taxes['total'] ) );
		$this->assertEquals( 144.00, (float) reset( $taxes['subtotal'] ) );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes handles mixed format (one array, one float) without fatal error.
	 */
	public function test_set_taxes_with_mixed_array_and_float_does_not_throw_error() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// Mixed format: subtotal is array, total is float.
		$mixed_tax_data = array(
			'total'    => 24.00,                        // Float.
			'subtotal' => array( 1 => '24.00' ),        // Array.
		);

		// This should NOT throw a TypeError.
		$item->set_taxes( $mixed_tax_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertIsArray( $taxes['subtotal'] );
		$this->assertCount( 1, $taxes['total'] );
		$this->assertCount( 1, $taxes['subtotal'] );
		// Float total converted to array, array subtotal preserves key.
		// wc_format_decimal() may strip trailing zeros, so we compare as floats.
		// Use reset() to get first value regardless of key (rate_id may be inferred from order context).
		$this->assertEquals( 24.00, (float) reset( $taxes['total'] ) );
		// Subtotal was already an array with key 1, so it should preserve that key.
		$this->assertEquals( 24.00, (float) $taxes['subtotal'][1] );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes handles empty/null values gracefully.
	 */
	public function test_set_taxes_with_empty_values() {
		$item = new WC_Order_Item_Product();

		// Empty tax data.
		$item->set_taxes( array() );
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertEmpty( $taxes['total'] );
		$this->assertEmpty( $taxes['subtotal'] );

		// Null value.
		$item->set_taxes( null );
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );

		// False value.
		$item->set_taxes( false );
		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
	}

	/**
	 * @testdox set_taxes handles string values for total/subtotal without fatal error.
	 */
	public function test_set_taxes_with_string_values_does_not_throw_error() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// String values instead of arrays.
		$string_tax_data = array(
			'total'    => '24.00',
			'subtotal' => '24.00',
		);

		// This should NOT throw a TypeError.
		$item->set_taxes( $string_tax_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertIsArray( $taxes['subtotal'] );
		$this->assertCount( 1, $taxes['total'] );
		$this->assertCount( 1, $taxes['subtotal'] );
		// String values converted to arrays and preserved.
		// wc_format_decimal() may strip trailing zeros, so we compare as floats.
		// Use reset() to get first value regardless of key (rate_id may be inferred from order context).
		$this->assertEquals( 24.00, (float) reset( $taxes['total'] ) );
		$this->assertEquals( 24.00, (float) reset( $taxes['subtotal'] ) );

		$order->delete( true );
	}

	/**
	 * @testdox set_taxes infers tax rate ID from order context when handling legacy data.
	 */
	public function test_set_taxes_with_legacy_data_infers_rate_id_from_order() {
		// Create a real order with a tax item.
		$order = WC_Helper_Order::create_order();
		$order->save();

		// Add a tax item to the order to provide context.
		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_rate_id( 42 );
		$tax_item->set_name( 'Test Tax' );
		$tax_item->set_tax_total( 10 );
		$order->add_item( $tax_item );
		$order->save();

		// Create a product item associated with this order.
		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// Legacy tax data as float.
		$legacy_tax_data = array(
			'total'    => 24.00,
			'subtotal' => 24.00,
		);

		$item->set_taxes( $legacy_tax_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );

		// The rate_id should be inferred from the order's tax item.
		// Key should be 42 (the rate_id from the tax item we added).
		$this->assertArrayHasKey( 42, $taxes['total'] );
		$this->assertEquals( 24.00, (float) $taxes['total'][42] );

		// Clean up.
		$order->delete( true );
	}

	/**
	 * @testdox set_taxes uses rate_id 0 when order is null or false for legacy data.
	 */
	public function test_set_taxes_with_legacy_data_uses_rate_id_zero_when_order_is_null() {
		// Create an item NOT associated with any order (get_order() will return false).
		$item = new WC_Order_Item_Product();

		// Legacy tax data as float.
		$legacy_tax_data = array(
			'total'    => 24.00,
			'subtotal' => 24.00,
		);

		// This should NOT throw an error even though order is null/false.
		$item->set_taxes( $legacy_tax_data );

		$taxes = $item->get_taxes();
		$this->assertIsArray( $taxes );
		$this->assertIsArray( $taxes['total'] );
		$this->assertIsArray( $taxes['subtotal'] );

		// Without order context, the rate_id should default to 0.
		$this->assertArrayHasKey( 0, $taxes['total'] );
		$this->assertArrayHasKey( 0, $taxes['subtotal'] );
		$this->assertEquals( 24.00, (float) $taxes['total'][0] );
		$this->assertEquals( 24.00, (float) $taxes['subtotal'][0] );
	}

	/**
	 * @testdox set_taxes filter allows plugins to customize legacy tax conversion.
	 */
	public function test_set_taxes_legacy_conversion_filter() {
		// Create an order - the filter is only called when an order context exists.
		$order = WC_Helper_Order::create_order();
		$order->save();

		$item = new WC_Order_Item_Product();
		$item->set_order_id( $order->get_id() );

		// Add a filter to customize the conversion.
		$filter_callback = function ( $converted, $value ) {
			// Custom rate ID mapping - we only need $value to create our custom conversion.
			unset( $converted );
			return array( 999 => $value );
		};
		add_filter( 'woocommerce_order_item_legacy_tax_conversion', $filter_callback, 10, 2 );

		// Legacy tax data as float.
		$legacy_tax_data = array(
			'total'    => 50.00,
			'subtotal' => 50.00,
		);

		$item->set_taxes( $legacy_tax_data );

		$taxes = $item->get_taxes();

		// The filter should have used rate ID 999.
		$this->assertArrayHasKey( 999, $taxes['total'] );
		$this->assertEquals( 50.00, (float) $taxes['total'][999] );

		// Clean up filter.
		remove_filter( 'woocommerce_order_item_legacy_tax_conversion', $filter_callback );

		// Clean up order.
		$order->delete( true );
	}

	/**
	 * @testdox Should reset variation_id to 0 when set_product() switches the item to a non-variation product.
	 */
	public function test_set_product_resets_variation_id_when_switching_to_simple_product(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Dummy Variable Product' );
		$parent->save();

		$variation = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION SKU ' . wp_generate_uuid4(),
			10,
			array()
		);

		$item = new WC_Order_Item_Product();
		$item->set_product( $variation );

		$this->assertSame( $variation->get_id(), $item->get_variation_id(), 'Precondition: the item should carry the variation ID before switching.' );

		$item->set_product( $this->product );

		$this->assertSame( 0, $item->get_variation_id(), 'variation_id should be reset to 0 when switching to a non-variation product.' );
		$this->assertSame( $this->product->get_id(), $item->get_product_id(), 'product_id should point at the newly set product.' );
		$this->assertSame( $this->product->get_id(), $item->get_product()->get_id(), 'get_product() should return the newly set product, not the stale variation.' );
	}

	/**
	 * @testdox Should update variation_id when set_product() switches the item between two variations.
	 */
	public function test_set_product_updates_variation_id_when_switching_between_variations(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Dummy Variable Product' );
		$parent->save();

		$variation_a = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION A SKU ' . wp_generate_uuid4(),
			10,
			array()
		);
		$variation_b = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION B SKU ' . wp_generate_uuid4(),
			15,
			array()
		);

		$item = new WC_Order_Item_Product();
		$item->set_product( $variation_a );
		$item->set_product( $variation_b );

		$this->assertSame( $variation_b->get_id(), $item->get_variation_id(), 'variation_id should track the most recently set variation.' );
		$this->assertSame( $parent->get_id(), $item->get_product_id(), 'product_id should remain the shared parent.' );
	}

	/**
	 * @testdox Should clear variation_id when set_product() is given the variable parent of the item's own current variation.
	 */
	public function test_set_product_clears_variation_id_when_switched_to_own_variable_parent(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'T-Shirt' );
		$parent->save();

		$variation = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION SKU ' . wp_generate_uuid4(),
			10,
			array()
		);

		$item = new WC_Order_Item_Product();
		$item->set_product( $variation );

		$this->assertSame( $variation->get_id(), $item->get_variation_id(), 'Precondition: the item should carry the variation ID before switching to the parent.' );

		$this->assertFalse( $parent->is_type( 'variation' ), 'Precondition: a WC_Product_Variable is not itself a variation.' );

		$item->set_product( $parent );

		$this->assertSame( 0, $item->get_variation_id(), 'A variable parent is not itself a sellable line item, so setting it deliberately clears variation_id rather than preserving the previously selected variation.' );
		$this->assertSame( $parent->get_id(), $item->get_product_id(), 'product_id should point at the variable parent.' );
	}

	/**
	 * @testdox Should set product_id and variation_id when set_product() switches the item from a simple product to a variation.
	 */
	public function test_set_product_sets_variation_id_when_switching_from_simple_product_to_variation(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Dummy Variable Product' );
		$parent->save();

		$variation = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION SKU ' . wp_generate_uuid4(),
			10,
			array()
		);

		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_product( $variation );

		$this->assertSame( $parent->get_id(), $item->get_product_id(), 'product_id should point at the variation\'s parent when switching from a simple product.' );
		$this->assertSame( $variation->get_id(), $item->get_variation_id(), 'variation_id should be set to the variation ID when switching from a simple product.' );
	}

	/**
	 * @testdox Should leave stale variation attribute meta in place when set_product() switches to a simple product (documents the tradeoff tracked in #66733).
	 */
	public function test_set_product_leaves_stale_variation_attribute_meta_when_switching_to_simple_product(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Dummy Variable Product' );
		$parent->save();

		$variation = WC_Helper_Product::create_product_variation_object(
			$parent->get_id(),
			'VARIATION SKU ' . wp_generate_uuid4(),
			10,
			array( 'color' => 'blue' )
		);

		$item = new WC_Order_Item_Product();
		$item->set_product( $variation );

		$this->assertSame( 'blue', $item->get_meta( 'color' ), 'Precondition: set_variation() writes the variation attribute as display meta with the attribute_ prefix stripped.' );

		$item->set_product( $this->product );

		$this->assertSame( $this->product->get_id(), $item->get_product()->get_id(), 'get_product() should resolve to the simple product once variation_id is cleared.' );
		$this->assertSame( 'blue', $item->get_meta( 'color' ), 'Accepted behavior: the stale "color" attribute meta survives the switch because clearing it blindly could delete a merchant\'s own custom meta. Removing it is tracked in #66733.' );
	}
}
