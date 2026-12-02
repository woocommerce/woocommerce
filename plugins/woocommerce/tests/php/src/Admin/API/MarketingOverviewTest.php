<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API;

use WC_REST_Unit_Test_Case;
use WP_REST_Request;

/**
 * Tests for the MarketingOverview REST API controller.
 */
class MarketingOverviewTest extends WC_REST_Unit_Test_Case {

	private const INSTALLED_PLUGINS_ENDPOINT = '/wc-admin/marketing/overview/installed-plugins';

	/**
	 * @testdox Should return the installed marketing extensions to a shop manager, who can open Marketing > Overview.
	 */
	public function test_installed_plugins_are_returned_to_shop_manager(): void {
		wp_cache_set(
			'plugins',
			array(
				'' => array(
					'mailchimp-for-woocommerce/mailchimp-woocommerce.php' => array(
						'Name'        => 'Mailchimp for WooCommerce',
						'Description' => 'Connects WooCommerce to Mailchimp.',
					),
					'not-a-marketing-extension/plugin.php' => array(
						'Name'        => 'Not a marketing extension',
						'Description' => 'Something else.',
					),
				),
			),
			'plugins'
		);
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'shop_manager' ) ) );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', self::INSTALLED_PLUGINS_ENDPOINT ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertCount( 1, $data, 'Only known marketing extensions should be listed.' );
		$this->assertSame( 'mailchimp-for-woocommerce', $data[0]['slug'] );
		$this->assertSame( 'installed', $data[0]['status'] );
		$this->assertSame( 'Mailchimp for WooCommerce', $data[0]['name'] );
		$this->assertSame( 'Connects WooCommerce to Mailchimp.', $data[0]['description'] );
	}

	/**
	 * @testdox Should not return the installed marketing extensions to a user who cannot manage WooCommerce.
	 */
	public function test_installed_plugins_are_not_returned_without_permission(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'customer' ) ) );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', self::INSTALLED_PLUGINS_ENDPOINT ) );

		$this->assertSame( 403, $response->get_status() );
	}
}
