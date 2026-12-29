<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Tests for the order item meta rows rendered inside the order items meta box.
 *
 * @package WooCommerce\Tests\Admin
 */
class Html_Order_Item_Meta_Test extends WC_Unit_Test_Case {

	/**
	 * Render the meta rows for an order item.
	 *
	 * @param WC_Order_Item $item The order item to render.
	 * @return string The rendered markup.
	 */
	private function render_item_meta( WC_Order_Item $item ): string {
		$item_id = $item->get_id();

		ob_start();
		include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-order-item-meta.php';

		return (string) ob_get_clean();
	}

	/**
	 * Collect the meta fields the order form posts when the merchant clicks Update.
	 *
	 * @param string $markup Rendered meta rows.
	 * @param int    $item_id Order item ID.
	 * @return array<string, array<int, array<int, string>>>
	 */
	private function get_posted_meta_fields( string $markup, int $item_id ): array {
		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8"?>' . $markup, LIBXML_NOERROR );
		$xpath  = new DOMXPath( $document );
		$fields = array(
			'order_item_id' => array( $item_id ),
			'meta_key'      => array(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin form field name, not a query.
			'meta_value'    => array(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Admin form field name, not a query.
		);

		foreach ( $xpath->query( '//input[starts-with(@name, "meta_key[")]' ) as $input ) {
			preg_match( '/\[(\d+)\]\[(\d+)\]/', $input->getAttribute( 'name' ), $ids );
			$fields['meta_key'][ (int) $ids[1] ][ (int) $ids[2] ] = $input->getAttribute( 'value' );
		}

		foreach ( $xpath->query( '//textarea[starts-with(@name, "meta_value[")]' ) as $textarea ) {
			preg_match( '/\[(\d+)\]\[(\d+)\]/', $textarea->getAttribute( 'name' ), $ids );
			// Browsers discard the first newline in a textarea. DOMDocument retains it.
			$fields['meta_value'][ (int) $ids[1] ][ (int) $ids[2] ] = preg_replace( '/^\r?\n/', '', $textarea->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode property.
		}

		return $fields;
	}

	/**
	 * @testdox Updating an order in the admin keeps percent escapes in custom attribute values, so Order again restores the variation.
	 */
	public function test_admin_update_preserves_percent_escapes_for_order_again(): void {
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );

		$product   = new WC_Product_Variable();
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Finish' );
		$attribute->set_options( array( 'Black%20White', 'Gloss' ) );
		$attribute->set_variation( true );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'finish' => 'Black%20White' ) );
		$variation->set_regular_price( '10' );
		$variation->save();

		$order = wc_create_order( array( 'customer_id' => $user_id ) );
		$order->add_product( $variation, 1, array( 'variation' => array( 'finish' => 'Black%20White' ) ) );
		$order->save();

		$items  = $order->get_items();
		$item   = reset( $items );
		$markup = $this->render_item_meta( $item );

		$this->assertStringContainsString( 'Black White', $markup, 'The read-only view should show the decoded value.' );

		wc_save_order_items( $order->get_id(), $this->get_posted_meta_fields( $markup, $item->get_id() ) );

		$order = wc_get_order( $order->get_id() );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$items = $order->get_items();
		$this->assertSame( 'Black%20White', reset( $items )->get_meta( 'finish' ), 'Saving the admin form must not decode the stored value.' );

		$sut    = new WC_Cart_Session( WC()->cart );
		$method = new ReflectionMethod( WC_Cart_Session::class, 'populate_cart_from_order' );
		$method->setAccessible( true );
		$cart = $method->invoke( $sut, $order->get_id(), array() );

		$this->assertCount( 1, $cart, 'Order again should restore the ordered variation.' );
		$this->assertSame( 'Black%20White', reset( $cart )['variation']['attribute_finish'], 'Order again must keep the selected custom value.' );
	}

	/**
	 * Non-scalar meta values that extensions add back to the formatted meta, keyed by meta ID.
	 *
	 * @return array<string, array{0: mixed, 1: string}>
	 */
	public function provide_non_scalar_meta_values(): array {
		return array(
			'object' => array(
				(object) array(
					'zone' => 'EU',
					'cost' => 5,
				),
				'Zone: EU',
			),
			'array'  => array( array( 'Mug', 'Box' ), 'Mug, Box' ),
		);
	}

	/**
	 * @testdox Edit fields use the extension's formatted value when the stored meta value is not scalar.
	 * @dataProvider provide_non_scalar_meta_values
	 *
	 * @param mixed  $stored_value    Stored meta value.
	 * @param string $formatted_value Value the extension shows for it.
	 */
	public function test_edit_fields_use_formatted_value_for_non_scalar_meta( $stored_value, string $formatted_value ): void {
		$order = wc_create_order();
		$item  = new WC_Order_Item_Shipping();
		$item->set_method_title( 'Table rate' );
		$item->add_meta_data( 'rate_details', $stored_value );
		$order->add_item( $item );
		$order->save();

		add_filter(
			'woocommerce_order_item_get_formatted_meta_data',
			function ( $formatted_meta, $order_item ) use ( $formatted_value ) {
				foreach ( $order_item->get_meta_data() as $meta ) {
					if ( 'rate_details' === $meta->key ) {
						$formatted_meta[ $meta->id ] = (object) array(
							'key'           => $meta->key,
							'value'         => $formatted_value,
							'display_key'   => 'Rate details',
							'display_value' => $formatted_value,
						);
					}
				}
				return $formatted_meta;
			},
			10,
			2
		);

		$item_id = $item->get_id();
		$meta_id = $item->get_meta_data()[0]->id;
		$fields  = $this->get_posted_meta_fields( $this->render_item_meta( $item ), $item_id );

		$this->assertSame( 'rate_details', $fields['meta_key'][ $item_id ][ $meta_id ] ?? null, 'The edit field should keep the meta key.' );
		$this->assertSame( $formatted_value, $fields['meta_value'][ $item_id ][ $meta_id ] ?? null, 'The edit field should hold the formatted value, not a cast of the stored value.' );
	}

	/**
	 * @testdox Updating an order saves the keys an extension changed for both scalar and array meta, and leaves unchanged values as stored.
	 */
	public function test_admin_update_saves_filtered_keys_for_scalar_and_array_meta(): void {
		$item = $this->create_item_with_meta(
			array(
				'foo' => 'Black%20White',
				'bar' => array( 'A1', 'B2' ),
			)
		);

		add_filter(
			'woocommerce_order_item_get_formatted_meta_data',
			function ( $formatted_meta, $order_item ) {
				foreach ( $order_item->get_meta_data() as $meta ) {
					if ( 'foo' === $meta->key ) {
						$formatted_meta[ $meta->id ]->key = 'Foo';
					} elseif ( 'bar' === $meta->key ) {
						$formatted_meta[ $meta->id ] = (object) array(
							'key'           => 'Bar',
							'value'         => implode( ', ', $meta->value ),
							'display_key'   => 'Bar',
							'display_value' => implode( ', ', $meta->value ),
						);
					}
				}
				return $formatted_meta;
			},
			10,
			2
		);

		$this->assertSame(
			array(
				'Foo' => 'Black%20White',
				'Bar' => 'A1, B2',
			),
			$this->update_item_in_admin( $item ),
			'Both keys should be renamed, and the value the extension left alone should keep its percent escape.'
		);
	}

	/**
	 * @testdox A leading newline in a custom field survives an order update.
	 */
	public function test_admin_update_preserves_leading_newlines(): void {
		$meta = array(
			'First'  => "\nSam",
			'Second' => "\r\nSam",
		);
		$item = $this->create_item_with_meta( $meta );

		$this->assertSame( $meta, $this->update_item_in_admin( $item ) );
	}

	/**
	 * @testdox Updating an order preserves literal HTML entities in item field names.
	 */
	public function test_admin_update_preserves_entities_in_meta_keys(): void {
		$meta = array( 'Size &amp; fit' => 'Medium' );
		$item = $this->create_item_with_meta( $meta );

		$this->assertSame( $meta, $this->update_item_in_admin( $item ) );
	}

	/**
	 * @testdox Updating an order posts back the text an extension shows for a scalar value, so the extension can convert it before saving.
	 */
	public function test_admin_update_posts_filtered_value_for_scalar_meta(): void {
		$stored_value = '{"my_json_key":"my_json_value"}';
		$item         = $this->create_item_with_meta( array( 'foo' => $stored_value ) );

		add_filter(
			'woocommerce_order_item_get_formatted_meta_data',
			function ( $formatted_meta ) {
				foreach ( $formatted_meta as $meta ) {
					$meta->value = 'Value: ' . json_decode( $meta->value, true )['my_json_key'];
				}
				return $formatted_meta;
			}
		);

		$posted_value = null;
		add_action(
			'woocommerce_before_save_order_item',
			function ( $order_item ) use ( &$posted_value ) {
				$posted_value = $order_item->get_meta( 'foo' );
				$order_item->update_meta_data( 'foo', wp_json_encode( array( 'my_json_key' => str_replace( 'Value: ', '', $posted_value ) ) ) );
			}
		);

		$saved_meta = $this->update_item_in_admin( $item );

		$this->assertSame( 'Value: my_json_value', $posted_value, 'The extension should get back the text it supplied for editing.' );
		$this->assertSame( array( 'foo' => $stored_value ), $saved_meta, 'An unedited value should survive Update.' );
	}

	/**
	 * Stored meta values for which an extension returns a formatted value that can't be shown as text.
	 *
	 * @return array<string, array{0: mixed, 1: mixed, 2: string|null}>
	 */
	public function provide_formatted_values_that_are_not_text(): array {
		return array(
			'stored text, formatted array'    => array( '["A1","B2"]', array( 'A1', 'B2' ), '["A1","B2"]' ),
			'stored text, formatted object'   => array( '{"zone":"EU"}', (object) array( 'zone' => 'EU' ), '{"zone":"EU"}' ),
			'stored array, formatted array'   => array( array( 'A1', 'B2' ), array( 'A1', 'B2' ), null ),
			'stored object, formatted object' => array( (object) array( 'zone' => 'EU' ), (object) array( 'zone' => 'EU' ), null ),
		);
	}

	/**
	 * @testdox Updating an order keeps the stored value when an extension's formatted value is not text.
	 * @dataProvider provide_formatted_values_that_are_not_text
	 *
	 * @param mixed       $stored_value    Stored meta value.
	 * @param mixed       $formatted_value Value the extension returns for editing.
	 * @param string|null $expected_field  Expected edit field value, or null when there should be no field.
	 */
	public function test_admin_update_keeps_stored_value_when_formatted_value_is_not_text( $stored_value, $formatted_value, ?string $expected_field ): void {
		$item    = $this->create_item_with_meta( array( 'foo' => $stored_value ) );
		$meta_id = $item->get_meta_data()[0]->id;

		add_filter(
			'woocommerce_order_item_get_formatted_meta_data',
			function ( $formatted_meta ) use ( $meta_id, $formatted_value ) {
				$formatted_meta[ $meta_id ] = (object) array(
					'key'           => 'foo',
					'value'         => $formatted_value,
					'display_key'   => 'Foo',
					'display_value' => 'Shown to the merchant',
				);
				return $formatted_meta;
			}
		);

		$fields = $this->get_posted_meta_fields( $this->render_item_meta( $item ), $item->get_id() );

		$this->assertSame( $expected_field, $fields['meta_value'][ $item->get_id() ][ $meta_id ] ?? null, 'Only a value that can be shown as text should be editable.' );
		$this->assertEquals( array( 'foo' => $stored_value ), $this->update_item_in_admin( $item ), 'Update should not change the stored value.' );
	}

	/**
	 * Create an order with one product line item holding the given meta.
	 *
	 * @param array<string, mixed> $meta Meta values by key.
	 * @return WC_Order_Item_Product The saved line item.
	 */
	private function create_item_with_meta( array $meta ): WC_Order_Item_Product {
		$order = wc_create_order();
		$item  = new WC_Order_Item_Product();
		$item->set_name( 'Mug' );
		foreach ( $meta as $key => $value ) {
			$item->add_meta_data( $key, $value );
		}
		$order->add_item( $item );
		$order->save();

		return $item;
	}

	/**
	 * Render the edit fields for an item and post them back unchanged, like clicking Update.
	 *
	 * @param WC_Order_Item_Product $item Order item.
	 * @return array<string, mixed> Meta values by key, as stored after the save.
	 */
	private function update_item_in_admin( WC_Order_Item_Product $item ): array {
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

		wc_save_order_items( $item->get_order_id(), $this->get_posted_meta_fields( $this->render_item_meta( $item ), $item->get_id() ) );

		return wp_list_pluck( ( new WC_Order_Item_Product( $item->get_id() ) )->get_meta_data(), 'value', 'key' );
	}
}
