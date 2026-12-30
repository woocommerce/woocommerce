<?php
/**
 * UCP Checkout Route Tests, protocol version 2026-08-25.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Runs the checkout suite with every request naming version 2026-08-25.
 */
class UcpCheckout20260825 extends UcpCheckout {
	/**
	 * Protocol version the suite runs under.
	 */
	protected const VERSION = '2026-08-25';

	/**
	 * What the version adds to a fulfillment destination in a response.
	 */
	protected const DESTINATION_TYPE = array( 'type' => 'shipping_address' );

	/**
	 * Enable the feature that serves the version.
	 */
	protected function setUp(): void {
		parent::setUp();
		update_option( 'woocommerce_feature_ucp_multi_version_enabled', 'yes' );
	}

	/**
	 * @testdox An update while a payment awaits confirmation returns the unchanged checkout with a recoverable error.
	 */
	public function test_payment_awaiting_confirmation_locks_the_checkout(): void {
		$created = $this->create_ready_checkout();
		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
		$order->update_status( OrderStatus::ON_HOLD );

		$update = $this->request( 'PUT', '/checkout-sessions/' . $created['id'], array( 'buyer' => array( 'email' => 'other@example.com' ) ) );
		$data   = $update->get_data();

		$this->assertSame( 200, $update->get_status() );
		$this->assertSame( 'success', $data['ucp']['status'] );
		$this->assertSame( 'complete_in_progress', $data['status'] );
		$this->assertSame( array( 'recoverable' ), array_column( $data['messages'], 'severity' ) );
		$this->assertSame( 'buyer@example.com', WC()->customer->get_billing_email() );

		foreach ( array( '/complete', '/cancel' ) as $path ) {
			$this->assertSame( 409, $this->request( 'POST', '/checkout-sessions/' . $created['id'] . $path )->get_status(), $path );
		}

		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::ON_HOLD ) );
	}
}
