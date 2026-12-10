<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WC_Helper_Product;
use WP_Block;
use WP_HTML_Tag_Processor;
use WP_UnitTestCase;

/**
 * Tests for the Product SKU block type.
 */
class ProductSKUTest extends WP_UnitTestCase {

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
	 * @testdox Keeps the legacy classes, and adds has-font-size only with a preset font size.
	 */
	public function test_keeps_legacy_classes(): void {
		$p = $this->render_wrapper( array( 'fontSize' => 'small' ) );
		foreach ( array( 'wc-block-components-product-sku', 'product_meta', 'wp-block-post-terms', 'has-font-size' ) as $class ) {
			$this->assertTrue( $p->has_class( $class ), "The wrapper should have the {$class} class." );
		}

		$p = $this->render_wrapper( array() );
		$this->assertFalse( $p->has_class( 'has-font-size' ), 'The legacy font size class should only be added with a preset font size.' );
	}
}
