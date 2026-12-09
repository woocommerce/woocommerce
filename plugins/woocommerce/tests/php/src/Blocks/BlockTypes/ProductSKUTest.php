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
		$product->set_sku( 'SKU-TEST-1' );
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

		$this->assertStringContainsString( 'SKU-TEST-1', $markup, 'The block should print the product SKU.' );

		$p = new WP_HTML_Tag_Processor( $markup );
		$this->assertTrue( $p->next_tag( array( 'class_name' => 'wp-block-woocommerce-product-sku' ) ), 'The block wrapper should exist.' );

		return $p;
	}

	/**
	 * @testdox Keeps the legacy classes and adds the preset font size class.
	 */
	public function test_keeps_legacy_classes_with_preset_font_size(): void {
		$p = $this->render_wrapper( array( 'fontSize' => 'small' ) );

		foreach ( array( 'wc-block-components-product-sku', 'product_meta', 'wp-block-post-terms', 'has-font-size', 'has-small-font-size' ) as $class ) {
			$this->assertTrue( $p->has_class( $class ), "The wrapper should have the {$class} class." );
		}
	}

	/**
	 * @testdox Prints border and text align styles, including radius presets, on the wrapper.
	 */
	public function test_prints_border_and_text_align_on_wrapper(): void {
		$p = $this->render_wrapper(
			array(
				'style' => array(
					'border'     => array(
						'width'  => '1px',
						'style'  => 'dashed',
						'radius' => 'var:preset|border-radius|md',
					),
					'typography' => array( 'textAlign' => 'center' ),
				),
			)
		);

		$style = (string) $p->get_attribute( 'style' );
		$this->assertStringContainsString( 'border-style:dashed', $style, 'The border style should be printed.' );
		$this->assertStringContainsString( 'border-radius:var(--wp--preset--border-radius--md)', $style, 'A radius preset should become a CSS variable.' );
		$this->assertTrue( $p->has_class( 'has-text-align-center' ), 'Text align should add its class.' );
		$this->assertFalse( $p->has_class( 'has-font-size' ), 'The legacy font size class should only be added with a preset font size.' );
	}
}
