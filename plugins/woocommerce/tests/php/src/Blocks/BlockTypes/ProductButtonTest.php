<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the ProductButton block type.
 */
class ProductButtonTest extends WC_Unit_Test_Case {

	/**
	 * @testdox Should escape an external product's button text.
	 */
	public function test_render_escapes_external_product_button_text(): void {
		$product = WC_Helper_Product::create_external_product();
		$product->set_button_text( 'Buy now<style>.hidden { display: none; }</style>' );
		$product->save();

		$markup = do_blocks(
			'<!-- wp:woocommerce/single-product {"productId":' . $product->get_id() . '} -->' .
			'<!-- wp:woocommerce/product-button /-->' .
			'<!-- /wp:woocommerce/single-product -->'
		);

		$this->assertStringContainsString( 'Buy now&lt;style&gt;.hidden { display: none; }&lt;/style&gt;', $markup, 'The button text should be escaped.' );
		$this->assertStringNotContainsString( 'Buy now<style>.hidden { display: none; }</style>', $markup, 'The button text should not render as HTML.' );

		$product->delete( true );
	}

	/**
	 * @testdox Should print gradient, border and shadow styles on the button, not on the block wrapper.
	 */
	public function test_render_prints_style_supports_on_the_button(): void {
		$product = WC_Helper_Product::create_simple_product();
		$style   = array(
			'color'  => array( 'gradient' => 'linear-gradient(135deg,rgb(255,0,0) 0%,rgb(0,0,255) 100%)' ),
			'border' => array(
				'width' => '1px',
				'style' => 'solid',
				'color' => '#123456',
			),
			'shadow' => 'var:preset|shadow|natural',
		);

		$markup = do_blocks(
			'<!-- wp:woocommerce/single-product {"productId":' . $product->get_id() . '} -->' .
			'<!-- wp:woocommerce/product-button ' . wp_json_encode( array( 'style' => $style ) ) . ' /-->' .
			'<!-- /wp:woocommerce/single-product -->'
		);

		$processor = new \WP_HTML_Tag_Processor( $markup );
		$this->assertTrue( $processor->next_tag( array( 'class_name' => 'wc-block-components-product-button' ) ), 'The block wrapper should render.' );
		$this->assertStringNotContainsString( 'box-shadow', (string) $processor->get_attribute( 'style' ), 'The shadow should not print on the wrapper.' );
		$this->assertStringNotContainsString( 'gradient', (string) $processor->get_attribute( 'style' ), 'The gradient should not print on the wrapper.' );

		$this->assertTrue( $processor->next_tag( array( 'class_name' => 'wc-block-components-product-button__button' ) ), 'The button should render.' );
		$button_style = (string) $processor->get_attribute( 'style' );
		$this->assertStringContainsString( 'background:linear-gradient(135deg,rgb(255,0,0) 0%,rgb(0,0,255) 100%)', $button_style );
		$this->assertStringContainsString( 'border-width:1px', $button_style );
		$this->assertStringContainsString( 'border-style:solid', $button_style );
		$this->assertStringContainsString( 'border-color:#123456', $button_style );
		$this->assertStringContainsString( 'box-shadow:var(--wp--preset--shadow--natural)', $button_style );
		$this->assertTrue( $processor->has_class( 'has-background' ), 'A custom gradient should add has-background, so the Outline style keeps it.' );

		$product->delete( true );
	}
}
