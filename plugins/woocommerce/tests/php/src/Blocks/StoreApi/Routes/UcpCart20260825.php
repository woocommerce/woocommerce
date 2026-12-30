<?php
/**
 * UCP Cart Route Tests, protocol version 2026-08-25.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

/**
 * Runs the cart suite with every request naming version 2026-08-25.
 */
class UcpCart20260825 extends UcpCart {
	/**
	 * Protocol version the suite runs under.
	 */
	protected const VERSION = '2026-08-25';

	/**
	 * Enable the feature that serves the version.
	 */
	protected function setUp(): void {
		parent::setUp();
		update_option( 'woocommerce_feature_ucp_multi_version_enabled', 'yes' );
	}

	/**
	 * @testdox The checkout routes refuse the version while only the catalog and cart serve it.
	 */
	public function test_the_checkout_routes_refuse_the_version(): void {
		$response = $this->request( 'POST', '/checkout-sessions', array( 'line_items' => array( $this->line_item( 0, 1 ) ) ) );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'version_unsupported', $response->get_data()['messages'][0]['code'] );
	}

	/**
	 * @testdox A line asserting anything but whole items at scale 0 is refused, and one asserting whole items is accepted.
	 */
	public function test_quantity_unit(): void {
		$line                          = $this->line_item( 0, 2 );
		$line['item']['quantity_unit'] = array(
			'unit'         => 'KGM',
			'scale'        => 2,
			'display_text' => 'kg',
		);

		$refused = $this->request( 'POST', '/carts', array( 'line_items' => array( $line ) ) );

		$this->assertSame( 200, $refused->get_status() );
		$this->assertSame( 'quantity_unit_mismatch', $refused->get_data()['messages'][0]['code'] );
		$this->assertSame( '$.line_items[0].item.quantity_unit', $refused->get_data()['messages'][0]['path'] );

		$line['item']['quantity_unit'] = array(
			'unit'         => 'C62',
			'scale'        => 2,
			'display_text' => 'each',
		);

		$scaled = $this->request( 'POST', '/carts', array( 'line_items' => array( $line ) ) );

		$this->assertSame( 'quantity_unit_mismatch', $scaled->get_data()['messages'][0]['code'] );

		$line['item']['quantity_unit'] = 'C62';

		$malformed = $this->request( 'POST', '/carts', array( 'line_items' => array( $line ) ) );

		$this->assertSame( 400, $malformed->get_status() );
		$this->assertSame( '$.line_items[0].item.quantity_unit', $malformed->get_data()['messages'][0]['path'] );

		$line['item']['quantity_unit'] = array(
			'unit'         => 'C62',
			'display_text' => 'each',
		);

		$accepted = $this->request( 'POST', '/carts', array( 'line_items' => array( $line ) ) );

		$this->assertSame( 2, $accepted->get_data()['line_items'][0]['quantity'] );
	}
}
