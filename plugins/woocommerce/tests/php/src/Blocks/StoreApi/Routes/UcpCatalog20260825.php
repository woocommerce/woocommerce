<?php
/**
 * UCP Catalog Route Tests, protocol version 2026-08-25.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

/**
 * Runs the catalog suite with every request naming version 2026-08-25.
 */
class UcpCatalog20260825 extends UcpCatalog {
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
	 * @testdox The cart routes refuse the version while only the catalog serves it.
	 */
	public function test_the_cart_routes_refuse_the_version(): void {
		$response = $this->post( '/carts', array( 'line_items' => array() ) );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'version_unsupported', $response->get_data()['messages'][0]['code'] );
	}

	/**
	 * @testdox A price filter bound above the largest amount the version allows is refused.
	 */
	public function test_price_filter_bound_above_the_amount_limit_is_refused(): void {
		$body = array(
			'ids'     => array( '1' ),
			'filters' => array( 'price' => array( 'max' => 9007199254740991 ) ),
		);

		$this->assertSame( 200, $this->post( '/catalog/lookup', $body )->get_status() );

		$body['filters']['price']['max'] = 9007199254740992;

		$this->assertSame( 400, $this->post( '/catalog/lookup', $body )->get_status() );
	}
}
