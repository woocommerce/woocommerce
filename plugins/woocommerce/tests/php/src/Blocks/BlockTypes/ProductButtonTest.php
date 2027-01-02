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
	 * @testdox Should print gradient, border, shadow and font size on the button only, not also on the block wrapper.
	 */
	public function test_render_prints_style_supports_on_the_button_only(): void {
		$product = WC_Helper_Product::create_simple_product();
		$style   = array(
			'color'      => array( 'gradient' => 'linear-gradient(red,blue)' ),
			'border'     => array( 'width' => '1px' ),
			'shadow'     => 'var:preset|shadow|natural',
			'typography' => array( 'fontSize' => '1.5em' ),
		);

		$markup = do_blocks(
			'<!-- wp:woocommerce/single-product {"productId":' . $product->get_id() . '} -->' .
			'<!-- wp:woocommerce/product-button ' . wp_json_encode( array( 'style' => $style ) ) . ' /-->' .
			'<!-- /wp:woocommerce/single-product -->'
		);

		$processor = new \WP_HTML_Tag_Processor( $markup );
		$this->assertTrue( $processor->next_tag( array( 'class_name' => 'wc-block-components-product-button' ) ), 'The block wrapper should render.' );
		$wrapper_style = (string) $processor->get_attribute( 'style' );
		$this->assertTrue( $processor->next_tag( array( 'class_name' => 'wc-block-components-product-button__button' ) ), 'The button should render.' );
		$button_style = (string) $processor->get_attribute( 'style' );

		foreach ( array( 'background:', 'border-width:', 'box-shadow:', 'font-size:' ) as $property ) {
			$this->assertStringContainsString( $property, $button_style, "{$property} should print on the button." );
			$this->assertStringNotContainsString( $property, $wrapper_style, "{$property} should not also print on the wrapper." );
		}
	}
}
