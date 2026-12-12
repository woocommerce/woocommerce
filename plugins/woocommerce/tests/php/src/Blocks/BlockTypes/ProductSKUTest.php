<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WC_Helper_Product;
use WP_Block;
use WP_HTML_Tag_Processor;
use WC_Unit_Test_Case;

/**
 * Tests for the Product SKU block type.
 */
class ProductSKUTest extends WC_Unit_Test_Case {

	/**
	 * Render the Product SKU block for a product with a SKU and return its wrapper.
	 *
	 * @param array $attributes Block attributes.
	 * @return WP_HTML_Tag_Processor Processor placed on the block wrapper.
	 */
	private function render_wrapper( array $attributes ): WP_HTML_Tag_Processor {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'SKU-TEST-' . $product->get_id() );
		$product->save();

		$block  = new WP_Block(
			array(
				'blockName'    => 'woocommerce/product-sku',
				'attrs'        => $attributes,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
			array( 'postId' => $product->get_id() )
		);
		$markup = $block->render();

		$this->assertStringContainsString( 'SKU-TEST-' . $product->get_id(), $markup, 'The block should print the product SKU.' );

		$p = new WP_HTML_Tag_Processor( $markup );
		$this->assertTrue( $p->next_tag( array( 'class_name' => 'wp-block-woocommerce-product-sku' ) ), 'The block wrapper should exist.' );

		return $p;
	}

	/**
	 * @testdox Adds the legacy has-font-size class only with a preset font size.
	 */
	public function test_adds_has_font_size_only_with_preset_font_size(): void {
		$this->assertTrue( $this->render_wrapper( array( 'fontSize' => 'small' ) )->has_class( 'has-font-size' ), 'The wrapper should have has-font-size with a preset font size.' );
		$this->assertFalse( $this->render_wrapper( array() )->has_class( 'has-font-size' ), 'The wrapper should not have has-font-size without a preset font size.' );
	}
}
