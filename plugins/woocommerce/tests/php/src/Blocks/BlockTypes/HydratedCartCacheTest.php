<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry;
use Automattic\WooCommerce\Blocks\Package;

/**
 * Tests that pages with blocks that preload the Store API cart aren't cached with a customer's data.
 *
 * Each test runs in a separate process because DONOTCACHEPAGE can't be undefined once another test defines it.
 */
class HydratedCartCacheTest extends \WC_Unit_Test_Case {

	/**
	 * Billing email of the session customer.
	 */
	private const EMAIL = 'shopper@example.com';

	/**
	 * Set up each test.
	 */
	public function setUp(): void {
		parent::setUp();

		WC()->session = new \WC_Session_Handler();
		WC()->session->init();
	}

	/**
	 * @testdox A page with a block that preloads the cart is non-cacheable only when the visitor has a session or cart items.
	 *
	 * @testWith ["all-products", "none", false]
	 *           ["all-products", "cookie", true]
	 *           ["all-products", "item-added", true]
	 *           ["all-products", "item-without-session", true]
	 *           ["cart", "none", false]
	 *           ["cart", "cookie", true]
	 *           ["cart", "item-added", true]
	 *           ["cart", "item-without-session", true]
	 *           ["checkout", "none", false]
	 *           ["checkout", "cookie", true]
	 *           ["checkout", "item-added", true]
	 *           ["checkout", "item-without-session", true]
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param string $block         Block name, without the namespace.
	 * @param string $session       No session, a session cookie with an empty cart, an item added in this request, or an item without a session.
	 * @param bool   $non_cacheable Whether the page should be marked non-cacheable.
	 */
	public function test_page_is_not_cacheable_when_the_visitor_has_a_session_or_cart_items( string $block, string $session, bool $non_cacheable ): void {
		if ( 'cookie' === $session ) {
			WC()->customer->set_billing_email( self::EMAIL );
			WC()->session->set_customer_session_cookie( true );
		} elseif ( 'item-added' === $session ) {
			WC()->cart->add_to_cart( \WC_Helper_Product::create_simple_product()->get_id() );
		} elseif ( 'item-without-session' === $session ) {
			// As when an item is added after the headers are sent, so WooCommerce can't set the session cookie.
			remove_action( 'woocommerce_set_cart_cookies', array( WC()->session, 'set_customer_session_cookie' ) );
			WC()->cart->add_to_cart( \WC_Helper_Product::create_simple_product()->get_id() );
		}
		$had_session = WC()->session->has_session();

		$this->render( $block );

		$cart = $this->get_registry_property( 'preloaded_api_requests' )['/wc/store/v1/cart']['body'];
		$this->assertSame( 'cookie' === $session ? self::EMAIL : '', $cart['billing_address']->email ?? '', 'The page should preload the cart of the session customer.' );
		$this->assertSame( $non_cacheable, $this->is_page_non_cacheable(), 'Only a visitor with a session or a cart with items should get a non-cacheable page.' );
		$this->assertSame( $had_session, WC()->session->has_session(), 'Rendering the block should not start a session.' );
	}

	/**
	 * @testdox A Checkout page that prints checkoutData and the customer's saved payment methods is non-cacheable.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_checkout_data_and_saved_payment_methods_are_not_cacheable(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		\WC_Helper_Payment_Token::create_cc_token( $user_id );
		WC()->cart->add_to_cart( \WC_Helper_Product::create_simple_product()->get_id() );

		$this->render( 'checkout' );

		$this->assertArrayHasKey( 'customerPaymentMethods', $this->get_registry_property( 'data' ) );
		$this->assertArrayHasKey( 'checkoutData', $this->get_registry_property( 'lazy_data' ) );
		$this->assertTrue( $this->is_page_non_cacheable(), 'A page with the customer\'s checkout data should not be cacheable.' );
	}

	/**
	 * @testdox The check runs again when the cart was already preloaded before the visitor got a session.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_session_started_after_the_cart_was_preloaded(): void {
		$this->render( 'all-products' );
		$this->assertFalse( $this->is_page_non_cacheable(), 'A page for a visitor without a session should stay cacheable.' );

		WC()->session->set_customer_session_cookie( true );
		$this->render( 'checkout' );

		$this->assertTrue( $this->is_page_non_cacheable(), 'Checkout should make the page non-cacheable once there is a session.' );
	}

	/**
	 * @testdox Preloading a path other than the cart doesn't change whether the page can be cached.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_other_paths_do_not_prevent_caching(): void {
		WC()->session->set_customer_session_cookie( true );

		Package::container()->get( AssetDataRegistry::class )->hydrate_api_request( '/wc/store/v1/products' );

		$this->assertFalse( $this->is_page_non_cacheable(), 'Only the cart path should prevent caching.' );
	}

	/**
	 * Render a WooCommerce block.
	 *
	 * @param string $block Block name, without the namespace.
	 */
	private function render( string $block ): void {
		do_blocks( "<!-- wp:woocommerce/{$block} --><div class=\"wp-block-woocommerce-{$block}\"></div><!-- /wp:woocommerce/{$block} -->" );
	}

	/**
	 * Whether the page has been marked non-cacheable.
	 *
	 * @return bool
	 */
	private function is_page_non_cacheable(): bool {
		return defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE;
	}

	/**
	 * Read a private property of the asset data registry that the blocks use.
	 *
	 * @param string $name Property name.
	 * @return array
	 */
	private function get_registry_property( string $name ): array {
		$property = new \ReflectionProperty( AssetDataRegistry::class, $name );
		$property->setAccessible( true );

		return $property->getValue( Package::container()->get( AssetDataRegistry::class ) );
	}
}
