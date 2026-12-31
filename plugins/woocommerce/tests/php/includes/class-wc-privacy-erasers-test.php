<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Internal\Utilities\OrderAnonymizationUtil;

/**
 * Tests for WC_Privacy_Erasers.
 */
class WC_Privacy_Erasers_Test extends WC_Unit_Test_Case {

	/**
	 * @testdox Removing an order's personal data should flag the order as anonymized.
	 */
	public function test_order_is_flagged_as_anonymized(): void {
		$order = WC_Helper_Order::create_order();

		WC_Privacy_Erasers::remove_order_personal_data( $order );

		$this->assertTrue(
			OrderAnonymizationUtil::is_anonymized( wc_get_order( $order->get_id() ) ),
			'The order is flagged once its personal data has been removed'
		);
	}

	/**
	 * @testdox Removing an order's personal data should remove the shopper's checkout note.
	 */
	public function test_customer_note_is_removed(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_customer_note( 'Call Jane Doe at 555-0100, 1 Main St' );
		$order->save();

		WC_Privacy_Erasers::remove_order_personal_data( $order );

		$stored_note = wc_get_order( $order->get_id() )->get_customer_note();

		$this->assertStringNotContainsString(
			'555-0100',
			$stored_note,
			'The checkout note no longer holds what the shopper typed'
		);
		$this->assertSame(
			'[deleted]',
			$stored_note,
			'The checkout note is replaced with the anonymized placeholder'
		);
	}

	/**
	 * @testdox The props that are anonymized should remain filterable.
	 */
	public function test_props_to_remove_are_filterable(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_customer_note( 'Leave at the back door' );
		$order->save();

		$drop_customer_note = function ( $props ) {
			unset( $props['customer_note'] );
			return $props;
		};

		add_filter( 'woocommerce_privacy_remove_order_personal_data_props', $drop_customer_note );
		WC_Privacy_Erasers::remove_order_personal_data( $order );
		remove_filter( 'woocommerce_privacy_remove_order_personal_data_props', $drop_customer_note );

		$this->assertSame(
			'Leave at the back door',
			wc_get_order( $order->get_id() )->get_customer_note(),
			'A store that filters the note out of the erasure keeps it'
		);
	}
}
