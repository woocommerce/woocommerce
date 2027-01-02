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
	 * @testdox Block classes belong to the outer wrapper and button classes belong to the link.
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
		$this->assertSame( 'DIV', $processor->get_tag() );
		$this->assertTrue( $processor->has_class( 'wp-block-woocommerce-' . $name ) );
		$this->assertTrue( $processor->has_class( 'is-style-outline' ), 'Outline styles must be available on the Core Button wrapper.' );
		$this->assertTrue( $processor->has_class( 'merchant-button' ), 'Merchant CSS classes belong to the block wrapper.' );
		$this->assertNull( $processor->get_attribute( 'style' ), 'The wrapper must not use display: contents.' );
		$this->assertNull( $processor->get_attribute( 'href' ) );
		$this->assertTrue( $processor->next_tag( 'a' ) );
		$this->assertTrue( $processor->has_class( $button_class ), 'Keep the existing WooCommerce CSS hook on the link.' );
		$this->assertFalse( $processor->has_class( 'merchant-button' ) );
		$this->assertFalse( $processor->has_class( 'wp-block-woocommerce-' . $name ) );
		$this->assertTrue( $processor->has_class( 'wp-block-button__link' ) );
		$this->assertStringContainsString( 'My custom button', $output );
		$this->assertTrue( wp_style_is( 'wp-block-button', 'enqueued' ) );
	}

	/**
	 * @testdox Individual colors, typography, borders and padding are applied to the link, not the wrapper.
	 *
	 * @dataProvider provider_buttons
	 * @param string $name Block name.
	 * @param string $label Label attribute.
	 * @param string $button_class Existing button class.
	 */
	public function test_styles_on_inner_link( string $name, string $label, string $button_class ): void {
		$attributes = array(
			$label            => 'Styled button',
			'backgroundColor' => 'base',
			'textColor'       => 'contrast',
			'fontSize'        => 'small',
			'style'           => array(
				'border'     => array(
					'radius' => '12px',
					'width'  => '3px',
					'style'  => 'solid',
					'color'  => '#123456',
				),
				'spacing'    => array(
					'padding' => array(
						'top'    => '10px',
						'bottom' => '10px',
					),
				),
				'typography' => array( 'lineHeight' => '1.5' ),
			),
		);
		$output     = do_blocks( '<!-- wp:woocommerce/' . $name . ' ' . wp_json_encode( $attributes ) . ' /-->' );
		$processor  = new \WP_HTML_Tag_Processor( $output );

		$this->assertTrue( $processor->next_tag() );
		$this->assertNull( $processor->get_attribute( 'style' ) );
		$this->assertFalse( $processor->has_class( 'has-background' ) );
		$this->assertFalse( $processor->has_class( 'has-small-font-size' ) );
		$this->assertTrue( $processor->next_tag( 'a' ) );
		$this->assertTrue( $processor->has_class( $button_class ) );
		$this->assertTrue( $processor->has_class( 'has-base-background-color' ) );
		$this->assertTrue( $processor->has_class( 'has-contrast-color' ) );
		$this->assertTrue( $processor->has_class( 'has-small-font-size' ) );
		$this->assertStringContainsString( 'border-radius:12px', $processor->get_attribute( 'style' ) );
		$this->assertStringContainsString( 'border-width:3px', $processor->get_attribute( 'style' ) );
		$this->assertStringContainsString( 'padding-top:10px', $processor->get_attribute( 'style' ) );
		$this->assertStringContainsString( 'line-height:1.5', $processor->get_attribute( 'style' ) );
	}

	/**
	 * @testdox Default, filled, and custom Cart button styles use Core Button rendering with the selected variation.
	 */
	public function test_core_button_rendering(): void {
		$rendered_styles    = array();
		$record_core_button = static function ( $content, $block ) use ( &$rendered_styles ) {
			$rendered_styles[] = $block['attrs']['className'] ?? '';
			return $content;
		};
		add_filter( 'render_block_core/button', $record_core_button, 10, 2 );

		try {
			foreach ( array( '', 'is-style-fill', 'is-style-theme-button' ) as $style ) {
				do_blocks( '<!-- wp:woocommerce/mini-cart-cart-button-block ' . wp_json_encode( array( 'className' => $style ) ) . ' /-->' );
			}
			$this->assertCount( 3, $rendered_styles );
			$this->assertStringContainsString( 'is-style-outline', $rendered_styles[0] );
			$this->assertStringContainsString( 'is-style-fill', $rendered_styles[1] );
			$this->assertStringContainsString( 'is-style-theme-button', $rendered_styles[2] );
		} finally {
			remove_filter( 'render_block_core/button', $record_core_button );
		}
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
