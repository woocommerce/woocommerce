<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

/**
 * Regression tests for the Mini-Cart button renderers.
 */
class MiniCartButtonsTest extends \WC_Unit_Test_Case {
	/**
	 * Mini-Cart button blocks and their existing attributes.
	 *
	 * @return array
	 */
	public function provider_buttons(): array {
		return array(
			'cart'     => array( 'mini-cart-cart-button-block', 'cartButtonLabel', 'wc-block-mini-cart__footer-cart' ),
			'checkout' => array( 'mini-cart-checkout-button-block', 'checkoutButtonLabel', 'wc-block-mini-cart__footer-checkout' ),
			'shopping' => array( 'mini-cart-shopping-button-block', 'startShoppingButtonLabel', 'wc-block-mini-cart__shopping-button' ),
		);
	}

	/**
	 * @testdox Existing button labels and CSS hooks survive the added Core Button wrapper.
	 *
	 * @dataProvider provider_buttons
	 * @param string $name Block name.
	 * @param string $label Label attribute.
	 * @param string $button_class Existing button class.
	 */
	public function test_existing_customizations( string $name, string $label, string $button_class ): void {
		$attributes = array(
			$label      => 'My custom button',
			'className' => 'is-style-outline merchant-button',
		);
		$saved      = sprintf(
			'<!-- wp:woocommerce/%1$s %2$s --><div class="wp-block-woocommerce-%1$s is-style-outline merchant-button"></div><!-- /wp:woocommerce/%1$s -->',
			$name,
			wp_json_encode( $attributes )
		);
		$output     = do_blocks( $saved );
		$processor  = new \WP_HTML_Tag_Processor( $output );

		$this->assertTrue( $processor->next_tag( array( 'class_name' => 'wp-block-button' ) ) );
		$this->assertTrue( $processor->has_class( 'is-style-outline' ), 'Outline styles must be available on the Core Button wrapper.' );
		$this->assertTrue( $processor->next_tag( 'a' ) );
		$this->assertTrue( $processor->has_class( $button_class ), 'Keep the existing WooCommerce CSS hook on the link.' );
		$this->assertTrue( $processor->has_class( 'merchant-button' ), 'Keep merchant CSS classes on the link.' );
		$this->assertTrue( $processor->has_class( 'wp-block-button__link' ) );
		$this->assertStringContainsString( 'My custom button', $output );
		$this->assertTrue( wp_style_is( 'wp-block-button', 'enqueued' ) );
	}

	/**
	 * @testdox The cart button remains outlined by default but respects an explicit fill style.
	 */
	public function test_cart_button_default_style(): void {
		$styles = array(
			''              => true,
			'is-style-fill' => false,
		);
		foreach ( $styles as $style => $expected_outline ) {
			$output    = do_blocks( '<!-- wp:woocommerce/mini-cart-cart-button-block ' . wp_json_encode( array( 'className' => $style ) ) . ' /-->' );
			$processor = new \WP_HTML_Tag_Processor( $output );
			$processor->next_tag( array( 'class_name' => 'wp-block-button' ) );

			$this->assertSame( $expected_outline, $processor->has_class( 'is-style-outline' ) );
		}
	}

	/**
	 * @testdox Checkout retains its cart-update protection on the link.
	 */
	public function test_checkout_update_protection(): void {
		$output    = render_block( parse_blocks( '<!-- wp:woocommerce/mini-cart-checkout-button-block /-->' )[0] );
		$processor = new \WP_HTML_Tag_Processor( $output );
		$processor->next_tag( 'a' );

		$this->assertSame( 'woocommerce/mini-cart::state.isCartUpdating', $processor->get_attribute( 'data-wp-bind--aria-disabled' ) );
		$this->assertSame( 'woocommerce/mini-cart::actions.preventCheckoutWhileUpdating', $processor->get_attribute( 'data-wp-on--click' ) );
	}
}
