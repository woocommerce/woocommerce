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
			$fields['meta_value'][ (int) $ids[1] ][ (int) $ids[2] ] = $textarea->textContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode property.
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
}
