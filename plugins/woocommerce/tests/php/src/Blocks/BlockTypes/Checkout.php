<?php
declare( strict_types = 1 );
namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use Automattic\WooCommerce\Blocks\Assets\Api;
use Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\StoreApi\Utilities\LocalPickupUtils;
use Automattic\WooCommerce\Tests\Blocks\Mocks\AssetDataRegistryMock;
use Automattic\WooCommerce\Tests\Blocks\Mocks\CheckoutMock;

/**
 * Tests for the Checkout block type
 *
 * @since $VID:$
 */
class Checkout extends \WC_Unit_Test_Case {
	/**
	 * @var AssetDataRegistryMock The asset data registry mock.
	 */
	private $registry;

	/**
	 * @var IntegrationRegistry The integration registry, not used, but required to set up a Checkout block.
	 */
	private $integration_registry;

	/**
	 * @var Api The asset API, not used, but required to set up a Checkout block.
	 */
	private $asset_api;

	/**
	 * Mock logger instance.
	 *
	 * @var \WC_Logger_Interface $mock_logger
	 */
	private $mock_logger;

	/**
	 * Set up the test. Creates a AssetDataRegistryMock.
	 *
	 * @return void
	 * @throws \Exception If the API class is not registered with container.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->asset_api            = Package::container()->get( API::class );
		$this->registry             = new AssetDataRegistryMock( $this->asset_api );
		$this->integration_registry = new IntegrationRegistry();
		$this->mock_logger          = $this->getMockBuilder( \WC_Logger_Interface::class )->getMock();
		add_filter(
			'woocommerce_logging_class',
			array( $this, 'override_wc_logger' )
		);
	}

	/**
	 * Tear down after test.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		parent::tearDown();

		// A test sets an admin screen so is_admin() is true.
		unset( $GLOBALS['current_screen'] );
	}

	/**
	 * @testdox The local pickup title is updated when the Checkout block is saved.
	 * @return void
	 */
	public function test_local_pickup_title_change() {
		$page = array(
			'name'    => 'blocks-page',
			'title'   => 'Checkout',
			'content' => '',
		);

		// Sets the page as the checkout page so the code to update the setting correctly processes it.
		$page_id         = wc_create_page( $page['name'], 'woocommerce_checkout_page_id', $page['title'], $page['content'] );
		$updated_content = '<!-- wp:woocommerce/checkout {"showOrderNotes":false} --> <div class="wp-block-woocommerce-checkout is-loading"> <!-- wp:woocommerce/checkout-shipping-method-block {"localPickupText":"Changed pickup"} --> <div class="wp-block-woocommerce-checkout-shipping-method-block"></div> <!-- /wp:woocommerce/checkout-shipping-method-block --></div> <!-- /wp:woocommerce/checkout -->';
		wp_update_post(
			[
				'ID'           => $page_id,
				'post_content' => $updated_content,
			]
		);

		// Now the post was saved with an updated localPickupText attribute, the title on Local Pickup settings should be updated.
		$pickup_location_settings = LocalPickupUtils::get_local_pickup_settings( 'edit' );
		$this->assertEquals( 'Changed pickup', $pickup_location_settings['title'] );

		// Updates the pickup title with the default value.
		$updated_content = '<!-- wp:woocommerce/checkout {"showOrderNotes":false} --> <div class="wp-block-woocommerce-checkout is-loading"> <!-- wp:woocommerce/checkout-shipping-method-block {"localPickupText":"Pickup"} --> <div class="wp-block-woocommerce-checkout-shipping-method-block"></div> <!-- /wp:woocommerce/checkout-shipping-method-block --></div> <!-- /wp:woocommerce/checkout -->';
		wp_update_post(
			[
				'ID'           => $page_id,
				'post_content' => $updated_content,
			]
		);

		// Now the post was saved with an updated localPickupText attribute, the title on Local Pickup settings should be updated.
		$pickup_location_settings = LocalPickupUtils::get_local_pickup_settings( 'edit' );
		$this->assertEquals( 'Pickup', $pickup_location_settings['title'] );

		// Updates the pickup title with an empty value.
		$updated_content = '<!-- wp:woocommerce/checkout {"showOrderNotes":false} --> <div class="wp-block-woocommerce-checkout is-loading"> <!-- wp:woocommerce/checkout-shipping-method-block {"localPickupText":""} --> <div class="wp-block-woocommerce-checkout-shipping-method-block"></div> <!-- /wp:woocommerce/checkout-shipping-method-block --></div> <!-- /wp:woocommerce/checkout -->';
		wp_update_post(
			[
				'ID'           => $page_id,
				'post_content' => $updated_content,
			]
		);

		// Now the post was saved with an updated localPickupText attribute, the title on Local Pickup settings should be updated.
		$pickup_location_settings = LocalPickupUtils::get_local_pickup_settings( 'edit' );
		$this->assertEquals( 'Pickup', $pickup_location_settings['title'] );

		// Updates the pickup title back to "Changed pickup" to test AssetDataRegistry.
		$updated_content = '<!-- wp:woocommerce/checkout {"showOrderNotes":false} --> <div class="wp-block-woocommerce-checkout is-loading"> <!-- wp:woocommerce/checkout-shipping-method-block {"localPickupText":"Changed pickup"} --> <div class="wp-block-woocommerce-checkout-shipping-method-block"></div> <!-- /wp:woocommerce/checkout-shipping-method-block --></div> <!-- /wp:woocommerce/checkout -->';
		wp_update_post(
			[
				'ID'           => $page_id,
				'post_content' => $updated_content,
			]
		);

		// Create a new Checkout block class with the mocked AssetDataRegistry. This is so we can inspect it after the change.
		$checkout = new CheckoutMock( $this->asset_api, $this->registry, $this->integration_registry, 'checkout-mock' );
		$checkout->mock_enqueue_data();

		$data_from_registry = $this->registry->get();
		$this->assertEquals( 'Changed pickup', $data_from_registry['localPickupText'] );
	}

	/**
	 * @testdox The local pickup title and cost are sent to the page as they are stored.
	 */
	public function test_enqueue_data_sends_local_pickup_title_and_cost_as_text(): void {
		update_option(
			'woocommerce_pickup_location_settings',
			array(
				'enabled'    => 'yes',
				'title'      => 'time',
				'cost'       => 'time',
				'tax_status' => 'taxable',
			)
		);
		$checkout = new CheckoutMock( $this->asset_api, $this->registry, $this->integration_registry, 'checkout-mock' );

		$checkout->mock_enqueue_data();
		$this->registry->execute_lazy_data();

		$data = $this->registry->get();
		$this->assertSame( 'time', $data['localPickupText'], 'The pickup title should be sent as text' );
		$this->assertSame( 'time', $data['localPickupCost'], 'The pickup cost should be sent as text' );
	}

	/**
	 * @testdox Checkout is told whether woocommerce_checkout_show_terms hides the terms.
	 */
	public function test_enqueue_data_exposes_checkout_show_terms(): void {
		$checkout = new CheckoutMock( $this->asset_api, $this->registry, $this->integration_registry, 'checkout-mock' );

		$checkout->mock_enqueue_data();
		$this->assertTrue( $this->registry->get()['checkoutShowTerms'], 'Terms are shown by default' );

		add_filter( 'woocommerce_checkout_show_terms', '__return_false' );
		\WP_Block_Type_Registry::get_instance()->unregister( 'woocommerce/checkout-mock' );
		$registry = new AssetDataRegistryMock( $this->asset_api );
		$checkout = new CheckoutMock( $this->asset_api, $registry, $this->integration_registry, 'checkout-mock' );
		$checkout->mock_enqueue_data();
		$this->assertFalse( $registry->get()['checkoutShowTerms'], 'The filter should hide terms' );
	}

	/**
	 * @testdox The editor does not run woocommerce_checkout_show_terms, because callbacks may expect a loaded cart.
	 */
	public function test_enqueue_data_skips_checkout_show_terms_in_admin(): void {
		set_current_screen( 'page' );
		$filter = function () {
			// Mirrors a callback written for the frontend, where the cart is loaded.
			return WC()->cart->get_total() > 0;
		};
		add_filter( 'woocommerce_checkout_show_terms', $filter );
		$cart      = WC()->cart;
		WC()->cart = null;

		try {
			$checkout = new CheckoutMock( $this->asset_api, $this->registry, $this->integration_registry, 'checkout-mock' );
			$checkout->mock_enqueue_data();
		} finally {
			WC()->cart = $cart;
			remove_filter( 'woocommerce_checkout_show_terms', $filter );
		}

		$this->assertArrayNotHasKey( 'checkoutShowTerms', $this->registry->get(), 'The editor should not run the filter' );
	}

	/**
	 * @testdox New Checkout pages put terms on the Actions block instead of a Terms and Conditions block.
	 */
	public function test_default_checkout_page_content_uses_actions_terms(): void {
		$method = new \ReflectionMethod( \WC_Install::class, 'get_checkout_block_content' );
		$method->setAccessible( true );
		$fields = parse_blocks( $method->invoke( null ) )[0]['innerBlocks'][0];
		$attrs  = array_column( $fields['innerBlocks'], 'attrs', 'blockName' );

		$this->assertArrayNotHasKey( 'woocommerce/checkout-terms-block', $attrs, 'No Terms and Conditions block' );
		$this->assertTrue( $attrs['woocommerce/checkout-actions-block']['showTerms'] ?? null, 'Actions block shows terms' );
	}

	/**
	 * @testdox A classic theme prints queued notices above the Checkout block and clears them.
	 */
	public function test_render_prints_queued_notices_in_classic_theme(): void {
		wc_add_notice( 'You cannot add another "Test" to your cart.', 'error' );

		$output = $this->render_checkout_with_theme( 'storefront' );

		$this->assertStringContainsString( 'You cannot add another "Test" to your cart.', $output, 'The notice should be printed above the block.' );
		$this->assertSame( 0, wc_notice_count(), 'Printed notices should be cleared from the session.' );
	}

	/**
	 * @testdox A block theme leaves queued notices for the Store Notices block.
	 */
	public function test_render_leaves_queued_notices_in_block_theme(): void {
		wc_add_notice( 'You cannot add another "Test" to your cart.', 'error' );

		$output = $this->render_checkout_with_theme( 'twentytwentytwo' );

		$this->assertStringNotContainsString( 'You cannot add another', $output, 'The block should not print notices in a block theme.' );
		$this->assertSame( 1, wc_notice_count(), 'The notice should stay queued for the Store Notices block.' );
	}

	/**
	 * Render the Checkout block with the given theme active.
	 *
	 * @param string $theme Theme slug.
	 * @return string
	 */
	private function render_checkout_with_theme( string $theme ): string {
		$previous_theme = get_stylesheet();
		switch_theme( $theme );

		try {
			$checkout = new CheckoutMock( $this->asset_api, $this->registry, $this->integration_registry, 'checkout-mock' );
			return $checkout->mock_render( '<div class="wp-block-woocommerce-checkout"></div>' );
		} finally {
			switch_theme( $previous_theme );
		}
	}

	/**
	 * Overrides the WC logger.
	 *
	 * @return mixed
	 */
	public function override_wc_logger() {
		return $this->mock_logger;
	}
}
